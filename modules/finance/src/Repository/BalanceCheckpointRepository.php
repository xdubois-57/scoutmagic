<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

class BalanceCheckpointRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * @return BalanceCheckpoint[]
     */
    public function findByAccountId(int $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_balance_checkpoints WHERE account_id = ? ORDER BY '
            . 'checkpoint_date ASC, id ASC');
        $stmt->execute([$accountId]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The most recent checkpoint at or before $date — Service\BalanceService's
     * starting point for a balance-at-date calculation.
     */
    public function findClosestBefore(int $accountId, string $date): ?BalanceCheckpoint
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_balance_checkpoints
             WHERE account_id = ? AND checkpoint_date <= ?
             ORDER BY checkpoint_date DESC, id DESC LIMIT 1'
        );
        $stmt->execute([$accountId, $date]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /** The date of the newest reference balance, whatever its source; null when the account has none. */
    public function latestDate(int $accountId): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT MAX(checkpoint_date) FROM finance_balance_checkpoints WHERE account_id = ?'
        );
        $stmt->execute([$accountId]);
        $date = $stmt->fetchColumn();

        return $date === false || $date === null ? null : (string) $date;
    }

    /**
     * The very earliest checkpoint on record — Service\BalanceService's
     * fallback anchor for a "lowest balance over the last N months" query
     * when no checkpoint reaches that far back: it starts from whatever
     * the oldest known reference point is instead of returning null.
     */
    public function findEarliestForAccount(int $accountId): ?BalanceCheckpoint
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_balance_checkpoints WHERE account_id = ? ORDER BY checkpoint_date ASC, id ASC '
                . 'LIMIT 1'
        );
        $stmt->execute([$accountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    public function hasAnyForAccount(int $accountId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM finance_balance_checkpoints WHERE account_id = ? LIMIT 1');
        $stmt->execute([$accountId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * The balances typed by hand, oldest first — the ones a movement whose
     * date changes takes along ({@see adjust()}). Whatever a file states is
     * the bank's own word and is never returned.
     *
     * The one of a first import older than the 'typed' source was written
     * 'import': it is recognised as the account's first checkpoint, when the
     * import that wrote it was in $bankCode, a format that states no balance.
     * Not once the retention purge consolidated the account (its checkpoint
     * is the only 'manual' one), since it deleted that balance.
     *
     * @return list<BalanceCheckpoint>
     */
    public function findTyped(int $accountId, string $bankCode): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT c.* FROM finance_balance_checkpoints c
             WHERE c.account_id = ?
               AND (c.source = 'typed' OR (
                   c.source = 'import'
                   AND c.id = (SELECT MIN(f.id) FROM finance_balance_checkpoints f WHERE f.account_id = c.account_id)
                   AND NOT EXISTS (SELECT 1 FROM finance_balance_checkpoints m
                                   WHERE m.account_id = c.account_id AND m.source = 'manual')
                   AND (SELECT i.bank_code FROM finance_statement_imports i
                        WHERE i.account_id = c.account_id AND i.imported_at >= c.created_at
                        ORDER BY i.id LIMIT 1) = ?))
             ORDER BY c.checkpoint_date, c.id"
        );
        $stmt->execute([$accountId, $bankCode]);

        return array_values(array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC)));
    }

    /**
     * A typed balance is what the account holds on its date from now on
     * (issue #2113). It takes the place of the one typed for that date
     * before, never of one a file stated or the purge consolidated: that row
     * stays, as the evidence of what the bank said, and the typed one is
     * written after it — the latest of a date is the one that is read.
     *
     * In the row already there when it can, so that the account's first
     * checkpoint stays the first: findTyped() reads an older opening balance
     * from that. $bankCode is findTyped()'s. Call it inside a transaction.
     */
    public function replaceWithTyped(int $accountId, string $date, float $balance, string $bankCode): void
    {
        $typedIds = [];
        foreach ($this->findTyped($accountId, $bankCode) as $typed) {
            if ($typed->checkpointDate === $date) {
                $typedIds[] = $typed->id;
            }
        }

        $latest = $this->findClosestBefore($accountId, $date);
        $delete = $this->pdo->prepare('DELETE FROM finance_balance_checkpoints WHERE id = ?');
        if ($latest === null || !in_array($latest->id, $typedIds, true)) {
            foreach ($typedIds as $id) {
                $delete->execute([$id]);
            }
            $this->create($accountId, $date, $balance, BalanceCheckpoint::SOURCE_TYPED);

            return;
        }

        foreach (array_diff($typedIds, [$latest->id]) as $id) {
            $delete->execute([$id]);
        }
        $this->pdo->prepare('UPDATE finance_balance_checkpoints SET balance = ?, source = ? WHERE id = ?')
            ->execute([$balance, BalanceCheckpoint::SOURCE_TYPED, $latest->id]);
    }

    /** Adds $amount, negative included, to a typed balance ({@see findTyped()}). */
    public function adjust(int $id, float $amount): void
    {
        $this->pdo->prepare('UPDATE finance_balance_checkpoints SET balance = balance + ? WHERE id = ?')
            ->execute([$amount, $id]);
    }

    public function create(int $accountId, string $checkpointDate, float $balance, string $source): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO finance_balance_checkpoints (account_id, checkpoint_date, balance, source, created_at)'
            . ' VALUES (?, ?, ?, ?, ?)'
        );
        // PHP's clock, like the import's own row: findTyped() compares
        // the two, and the database server's may run a second ahead.
        $stmt->execute([$accountId, $checkpointDate, $balance, $source, date('Y-m-d H:i:s')]);
        return (int) $this->pdo->lastInsertId();
    }

    public function deleteAllForAccount(int $accountId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM finance_balance_checkpoints WHERE account_id = ?');
        $stmt->execute([$accountId]);
        return $stmt->rowCount();
    }

    /**
     * Used by Task\PurgeOldMovementsHandler right after inserting a
     * consolidated checkpoint at the purge cutoff — every checkpoint
     * that predates it is now redundant (nothing to reference it since
     * the transactions it covered have been purged too).
     */
    public function deleteBeforeOrAt(int $accountId, string $date): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM finance_balance_checkpoints WHERE account_id = ? AND checkpoint_date '
            . '<= ?');
        $stmt->execute([$accountId, $date]);
        return $stmt->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): BalanceCheckpoint
    {
        return new BalanceCheckpoint(
            id: (int) $row['id'],
            accountId: (int) $row['account_id'],
            checkpointDate: (string) $row['checkpoint_date'],
            balance: (float) $row['balance'],
            source: (string) $row['source']
        );
    }
}
