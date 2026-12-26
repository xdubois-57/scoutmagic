<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

use Core\Security\EncryptionService;

class AccountRepository
{
    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * @return Account[]
     */
    public function findAllOrdered(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM finance_accounts ORDER BY name ASC');
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        return array_map([$this, 'hydrate'], $rows);
    }

    public function findById(int $id): ?Account
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_accounts WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * Finds the account whose IBAN blind index matches — used at import
     * time to verify a bank statement's source IBAN against the target
     * account without ever decrypting on a WHERE clause (module spec
     * follow-up "itération 3").
     */
    public function findByIbanBlindIndex(string $blindIndex): ?Account
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_accounts WHERE iban_blind_index = ?');
        $stmt->execute([$blindIndex]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * Every account carrying this IBAN — nothing in the schema makes it
     * unique, and an archived account and the one that replaced it can
     * legitimately share it. Service\ImportService decides among them.
     *
     * @return Account[] oldest first
     */
    public function findAllByIbanBlindIndex(string $blindIndex): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_accounts WHERE iban_blind_index = ? ORDER BY id');
        $stmt->execute([$blindIndex]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function create(
        string $name,
        string $accountType,
        ?int $sectionId,
        ?string $iban,
        ?string $holderName,
        string $roleMinView,
        bool $isDefault = false
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO finance_accounts (name, account_type, section_id, iban, iban_blind_index, holder_name, '
                . 'role_min_view, is_default)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $name,
            $accountType,
            $sectionId,
            $iban !== null ? $this->encryption->encrypt($iban, 'finance_accounts.iban') : null,
            $iban !== null ? $this->encryption->blindIndex($iban, 'finance_iban') : null,
            $holderName !== null ? $this->encryption->encrypt($holderName, 'finance_accounts.holder_name') : null,
            $roleMinView,
            $isDefault ? 1 : 0,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Writes exactly what it is given: a null $iban/$holderName clears the
     * column rather than preserving whatever was there.
     *
     * This used to mean "leave unchanged", which read as prudent but made
     * an IBAN impossible to remove: the config form always posts both
     * fields, and Service\FinanceService::normalizeBankFields() turns a
     * blanked-out one into null, so clearing the IBAN on a bank account
     * silently kept the old encrypted value and its blind index — and with
     * them the account's "Virement <compte>" system rule. Deciding what to
     * preserve is the service's job (it is the layer that knows whether a
     * field was omitted or emptied); the repository just persists.
     */
    public function update(
        int $id,
        string $name,
        string $accountType,
        ?int $sectionId,
        ?string $iban,
        ?string $holderName,
        string $roleMinView
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE finance_accounts
             SET name = ?, account_type = ?, section_id = ?, iban = ?, iban_blind_index = ?, holder_name = ?, '
                . 'role_min_view = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $name,
            $accountType,
            $sectionId,
            $iban !== null ? $this->encryption->encrypt($iban, 'finance_accounts.iban') : null,
            $iban !== null ? $this->encryption->blindIndex($iban, 'finance_iban') : null,
            $holderName !== null ? $this->encryption->encrypt($holderName, 'finance_accounts.holder_name') : null,
            $roleMinView,
            $id,
        ]);
    }

    /**
     * $work holding the account's row (issue #1544): the comparison of its
     * payment details, the write and the journal line that says what
     * changed happen as one. Two updates racing — a rename that read the
     * old IBAN while another request saved a new one — would otherwise let
     * the rename put the old IBAN back unseen; and a journal line that
     * could not be written would leave a changed IBAN with no trace that a
     * retry would no longer see as a change.
     *
     * One transaction at READ COMMITTED, the row taken with `SELECT … FOR
     * UPDATE` so the reads under it see what was committed before (SQLite,
     * the suite's engine, serialises writers on its own and has no `FOR
     * UPDATE`). Whatever $work throws rolls everything back. Joins a
     * transaction already open rather than nesting one.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withAccountLocked(int $id, callable $work): mixed
    {
        $isSqlite = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            if (!$isSqlite) {
                $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
            $this->pdo->beginTransaction();
        }

        try {
            $this->lockRow($id);

            $result = $work();
            if ($ownTransaction) {
                $this->pdo->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Holds each account's row until the open transaction ends, in ascending
     * id order so that two callers naming the same accounts never wait on
     * each other in a circle. Call it before the transaction's first read:
     * what is read afterwards is then what the previous holder committed.
     *
     * While it is held, nothing can be created on the account: every insert
     * naming it waits. So it is for a short transaction — the retention
     * purge, which must let receivables be created meanwhile, takes none.
     *
     * @param list<int> $ids
     */
    public function lockAll(array $ids): void
    {
        sort($ids);
        foreach (array_unique($ids) as $id) {
            $this->lockRow($id);
        }
    }

    private function lockRow(int $id): void
    {
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }

        $lock = $this->pdo->prepare('SELECT id FROM finance_accounts WHERE id = ? FOR UPDATE');
        $lock->execute([$id]);
        $lock->fetchAll();
    }

    public function updateStatus(int $id, string $status): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_accounts SET status = ? WHERE id = ?');
        $stmt->execute([$status, $id]);
    }

    /**
     * Used only by Service\FinanceService's one-time-per-account backfill
     * for an account created before is_default existed — see
     * backfillDefaultAccountFlag().
     */
    public function markDefault(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_accounts SET is_default = 1 WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Account
    {
        return new Account(
            id: (int) $row['id'],
            name: (string) $row['name'],
            accountType: (string) $row['account_type'],
            sectionId: $row['section_id'] !== null ? (int) $row['section_id'] : null,
            iban: $row['iban'] !== null ? $this->encryption->decrypt($row['iban'], 'finance_accounts.iban') : null,
            holderName: $row['holder_name'] !== null
                ? $this->encryption->decrypt($row['holder_name'], 'finance_accounts.holder_name')
                : null,
            roleMinView: (string) $row['role_min_view'],
            status: (string) $row['status'],
            isDefault: (bool) $row['is_default']
        );
    }
}
