<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

/**
 * The matches finance found for a receipt nobody vouched for, and what a
 * treasurer made of them (`finance_receipt_match_proposals`, #1526).
 *
 * **A proposal is not an association.** It names a receipt and a movement
 * and nothing joins them until it is confirmed: the receipt stays where it
 * was filed, is linked to no movement, and lends that movement nothing of
 * what it says. One row per pair, kept once decided, so a refused pair is
 * never proposed again.
 *
 * **Live** is what the screens and the matcher mean by « pending »: still
 * `proposed`, on an active receipt linked to no movement yet, which is in
 * the sorting pile or on the movement's own account. A receipt somebody has
 * since associated by hand, archived or moved to another account makes its
 * proposal moot, and it stops showing without anything having to clean it.
 */
class ReceiptMatchProposalRepository
{
    public const STATUS_PROPOSED = 'proposed';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_REFUSED = 'refused';

    public const METHOD_RULES = 'rules';
    public const METHOD_AI = 'ai';

    /** The conditions that make a `proposed` row live, on aliases p, a, t. */
    private const LIVE = "p.status = 'proposed'
                AND a.status = 'active'
                AND (a.account_id IS NULL OR a.account_id = t.account_id)
                AND NOT EXISTS (
                    SELECT 1 FROM finance_transaction_attachments fta WHERE fta.attachment_id = a.id
                )";

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Records that the matcher proposes this movement for this receipt.
     * False when the pair is already known, whatever was decided about it:
     * a refused pair stays refused.
     */
    public function propose(int $attachmentId, int $transactionId, string $method): bool
    {
        if ($this->isKnown($attachmentId, $transactionId)) {
            return false;
        }

        try {
            $this->pdo->prepare(
                'INSERT INTO finance_receipt_match_proposals
                    (attachment_id, transaction_id, method, status, proposed_at)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([
                $attachmentId,
                $transactionId,
                mb_substr($method, 0, 10),
                self::STATUS_PROPOSED,
                (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ]);
        } catch (\PDOException $e) {
            // Two passes over the same receipt at once: the other one wrote
            // the row, which is all this one wanted.
            if (!$this->isKnown($attachmentId, $transactionId)) {
                throw $e;
            }

            return false;
        }

        return true;
    }

    /**
     * Impure: another pass can write the row between two calls.
     *
     * @phpstan-impure
     */
    private function isKnown(int $attachmentId, int $transactionId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM finance_receipt_match_proposals WHERE attachment_id = ? AND transaction_id = ?'
        );
        $stmt->execute([$attachmentId, $transactionId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The movements a treasurer refused for this receipt: never proposed
     * to it again.
     *
     * @return list<int>
     */
    public function refusedTransactionIdsFor(int $attachmentId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT transaction_id FROM finance_receipt_match_proposals WHERE attachment_id = ? AND status = ?'
        );
        $stmt->execute([$attachmentId, self::STATUS_REFUSED]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Whether this receipt has a live proposal waiting for a treasurer. */
    public function hasLivePending(int $attachmentId): bool
    {
        return $this->livePendingAmong([$attachmentId]) !== [];
    }

    /**
     * Which of these receipts have a live proposal waiting.
     *
     * @param int[] $attachmentIds
     * @return array<int, true> keyed by receipt id
     */
    public function livePendingAmong(array $attachmentIds): array
    {
        $attachmentIds = array_values(array_unique(array_map('intval', $attachmentIds)));
        if ($attachmentIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($attachmentIds), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT p.attachment_id
               FROM finance_receipt_match_proposals p
               JOIN finance_attachments a ON a.id = p.attachment_id
               JOIN finance_transactions t ON t.id = p.transaction_id
              WHERE p.attachment_id IN (' . $placeholders . ') AND ' . self::LIVE
        );
        $stmt->execute($attachmentIds);

        $found = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $found[(int) $id] = true;
        }

        return $found;
    }

    /**
     * The live proposals a session may answer, oldest first: the movement on
     * an account it sees, the receipt either filed (on that same account, by
     * the definition of live) or still in the pile when it may sort the pile.
     *
     * The scoping is in the query, ahead of the limit: filtered afterwards,
     * fifty older proposals on other accounts would hide every one of its own.
     *
     * @param int[] $visibleAccountIds
     * @return list<array{id: int, attachment_id: int, transaction_id: int, method: string, proposed_at: string}>
     */
    public function findLivePending(array $visibleAccountIds, bool $maySortThePile, int $limit = 50): array
    {
        $accountIds = array_values(array_unique(array_map('intval', $visibleAccountIds)));
        if ($accountIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($accountIds), '?'));

        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.attachment_id, p.transaction_id, p.method, p.proposed_at
               FROM finance_receipt_match_proposals p
               JOIN finance_attachments a ON a.id = p.attachment_id
               JOIN finance_transactions t ON t.id = p.transaction_id
              WHERE ' . self::LIVE . '
                AND t.account_id IN (' . $placeholders . ')'
                . ($maySortThePile ? '' : ' AND a.account_id IS NOT NULL') . '
           ORDER BY p.proposed_at ASC, p.id ASC
              LIMIT ' . max(1, $limit)
        );
        $stmt->execute($accountIds);

        return array_map(self::hydrate(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * One proposal, if it is live.
     *
     * @return array{id: int, attachment_id: int, transaction_id: int, method: string, proposed_at: string}|null
     */
    public function findLive(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.attachment_id, p.transaction_id, p.method, p.proposed_at
               FROM finance_receipt_match_proposals p
               JOIN finance_attachments a ON a.id = p.attachment_id
               JOIN finance_transactions t ON t.id = p.transaction_id
              WHERE p.id = ? AND ' . self::LIVE
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::hydrate($row);
    }

    /**
     * Takes the decision on a proposal still open — true for the one
     * request that did. The status changes on every row it matches, so
     * the count of changed rows and of matched rows agree on both engines.
     */
    public function decide(int $id, string $status, ?int $decidedBy): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE finance_receipt_match_proposals SET status = ?, decided_at = ?, decided_by = ?
              WHERE id = ? AND status = ?'
        );
        $stmt->execute([
            $status,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $decidedBy,
            $id,
            self::STATUS_PROPOSED,
        ]);

        return $stmt->rowCount() === 1;
    }

    /** Puts back a confirmation that could not be carried out. */
    public function reopen(int $id): void
    {
        $this->pdo->prepare(
            'UPDATE finance_receipt_match_proposals SET status = ?, decided_at = NULL, decided_by = NULL WHERE id = ?'
        )->execute([self::STATUS_PROPOSED, $id]);
    }

    /**
     * What a proposal row says — for a test, or a screen explaining itself.
     *
     * @return array{status: string, decided_by: int|null}|null
     */
    public function decisionOf(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT status, decided_by FROM finance_receipt_match_proposals WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'status' => (string) $row['status'],
            'decided_by' => $row['decided_by'] === null ? null : (int) $row['decided_by'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, attachment_id: int, transaction_id: int, method: string, proposed_at: string}
     */
    private static function hydrate(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'attachment_id' => (int) $row['attachment_id'],
            'transaction_id' => (int) $row['transaction_id'],
            'method' => (string) $row['method'],
            'proposed_at' => (string) $row['proposed_at'],
        ];
    }
}
