<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

/**
 * finance_receivable_allocations. Nothing here is encrypted: an
 * allocation is two foreign keys and an integer — who paid and what for
 * live in the movement and the receivable it points at, both of which
 * encrypt their own free text.
 */
class ReceivableAllocationRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * @return ReceivableAllocation[]
     */
    public function findByReceivableId(int $receivableId, bool $current = false): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_receivable_allocations WHERE receivable_id = ? ORDER BY id ASC'
            . $this->currentRead($current)
        );
        $stmt->execute([$receivableId]);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Every allocation for a set of receivables at once, keyed by
     * receivable id — the campaign and reconciliation screens read a few
     * hundred rows in one go and must not run a query per line.
     *
     * @param int[] $receivableIds
     * @return array<int, ReceivableAllocation[]>
     */
    public function findByReceivableIds(array $receivableIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $receivableIds)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM finance_receivable_allocations WHERE receivable_id IN ($placeholders) ORDER BY id ASC"
        );
        $stmt->execute($ids);

        $byReceivable = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $allocation = $this->hydrate($row);
            $byReceivable[$allocation->receivableId][] = $allocation;
        }

        return $byReceivable;
    }

    /**
     * @return ReceivableAllocation[]
     */
    public function findByTransactionId(int $transactionId, bool $current = false): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_receivable_allocations WHERE transaction_id = ? ORDER BY id ASC'
            . $this->currentRead($current)
        );
        $stmt->execute([$transactionId]);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param int[] $transactionIds
     * @return array<int, ReceivableAllocation[]>
     */
    public function findByTransactionIds(array $transactionIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $transactionIds)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM finance_receivable_allocations WHERE transaction_id IN ($placeholders) ORDER BY id ASC"
        );
        $stmt->execute($ids);

        $byTransaction = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $allocation = $this->hydrate($row);
            $byTransaction[$allocation->transactionId][] = $allocation;
        }

        return $byTransaction;
    }

    public function findPair(int $transactionId, int $receivableId, bool $current = false): ?ReceivableAllocation
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM finance_receivable_allocations WHERE transaction_id = ? AND receivable_id = ?'
            . $this->currentRead($current)
        );
        $stmt->execute([$transactionId, $receivableId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    public function create(
        int $transactionId,
        int $receivableId,
        int $amountCents,
        string $source,
        ?int $createdBy,
        bool $byTreasurer = false
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO finance_receivable_allocations (transaction_id, receivable_id, amount_cents, source, '
                . 'by_treasurer, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $transactionId,
            $receivableId,
            $amountCents,
            $source,
            $byTreasurer ? 1 : 0,
            $createdBy,
            // Written from PHP rather than left to the column default:
            // SQLite's CURRENT_TIMESTAMP is UTC and the rest of the
            // application is on Europe/Brussels (docs/module-development.md
            // § Timestamps).
            date('Y-m-d H:i:s'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Moves an existing pair to a new amount and provenance — used when a
     * human corrects an automatic allocation, and when the automatic pass
     * revises one of its own after the receivable's amount changed.
     */
    public function update(
        int $id,
        int $amountCents,
        string $source,
        ?int $updatedBy,
        bool $byTreasurer = false
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE finance_receivable_allocations SET amount_cents = ?, source = ?, by_treasurer = ?, '
                . 'created_by = ?, created_at = ? WHERE id = ?'
        );
        $stmt->execute([$amountCents, $source, $byTreasurer ? 1 : 0, $updatedBy, date('Y-m-d H:i:s'), $id]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM finance_receivable_allocations WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * What the allocations on the movements the purge of one year takes
     * from one account settle and refund, per receivable — the share Task\
     * PurgeOldMovementsHandler freezes on each receivable before deleting
     * those movements (issue #1442). A zero-amount tombstone carries
     * nothing and names no receivable here. Refunds come back as a
     * positive number.
     *
     * `unvouched` is the part of `allocated` a person without a treasurer's
     * rights attached by hand (issue #2018).
     *
     * @return array<int, array{allocated: int, refunded: int, unvouched: int}> receivable id => shares
     */
    public function sharesOnPurgeable(int $accountId, string $periodEnd): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.receivable_id,
                    SUM(CASE WHEN a.amount_cents > 0 THEN a.amount_cents ELSE 0 END) AS allocated,
                    SUM(CASE WHEN a.amount_cents < 0 THEN -a.amount_cents ELSE 0 END) AS refunded,
                    SUM(CASE WHEN a.amount_cents > 0 AND a.source = \'manual\' AND a.by_treasurer = 0
                        THEN a.amount_cents ELSE 0 END) AS unvouched
             FROM finance_receivable_allocations a
             JOIN finance_transactions t ON t.id = a.transaction_id
             WHERE t.account_id = ? AND ' . TransactionRepository::PURGEABLE . ' AND a.amount_cents <> 0
             GROUP BY a.receivable_id
             ORDER BY a.receivable_id ASC'
        );
        $stmt->execute([$accountId, $periodEnd, $periodEnd]);

        $shares = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $shares[(int) $row['receivable_id']] = [
                'allocated' => (int) $row['allocated'],
                'refunded' => (int) $row['refunded'],
                'unvouched' => (int) $row['unvouched'],
            ];
        }

        return $shares;
    }

    /**
     * Deletes the allocations on the movements the purge of one year takes
     * from one account, once sharesOnPurgeable() has been frozen on the receivables
     * (issue #1442). `fk_fra_transaction` would cascade anyway on a real
     * installation; saying it here keeps the purge from depending on a
     * constraint for what it means — a receivable must never count a
     * share both frozen and still on file.
     */
    public function deletePurgeable(int $accountId, string $periodEnd): int
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM finance_receivable_allocations WHERE transaction_id IN '
            . '(SELECT id FROM finance_transactions WHERE account_id = ? AND ' . TransactionRepository::PURGEABLE . ')'
        );
        $stmt->execute([$accountId, $periodEnd, $periodEnd]);

        return $stmt->rowCount();
    }

    public function findById(int $id): ?ReceivableAllocation
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finance_receivable_allocations WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ReceivableAllocation
    {
        return new ReceivableAllocation(
            id: (int) $row['id'],
            transactionId: (int) $row['transaction_id'],
            receivableId: (int) $row['receivable_id'],
            amountCents: (int) $row['amount_cents'],
            source: (string) $row['source'],
            createdBy: $row['created_by'] !== null ? (int) $row['created_by'] : null,
            createdAt: (string) $row['created_at'],
            byTreasurer: (bool) ($row['by_treasurer'] ?? false)
        );
    }

    /**
     * `$current` asks for what is committed now rather than what the
     * transaction's snapshot holds (issue #1118): a shared locking read,
     * which a REPEATABLE READ transaction opened elsewhere needs once it
     * has waited on a movement's lock. SQLite has no such clause and
     * serialises writers anyway.
     */
    private function currentRead(bool $current): string
    {
        return $current && $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            ? ' LOCK IN SHARE MODE'
            : '';
    }
}
