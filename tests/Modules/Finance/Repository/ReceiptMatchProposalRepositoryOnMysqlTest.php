<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Repository;

use Modules\Finance\Repository\ReceiptMatchProposalRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * ReceiptMatchProposalRepository (#1526) decides on `rowCount()` after an
 * UPDATE — whether THIS request took the decision on a proposal — and reads
 * « live » proposals through a `NOT EXISTS` subquery: both shapes AGENTS.md
 * § Database asks to see on the engine production runs, on the schema as
 * the migration builds it (its unique pair, its foreign keys).
 */
#[Group('database')]
final class ReceiptMatchProposalRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private ReceiptMatchProposalRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->repository = new ReceiptMatchProposalRepository($this->pdo);
    }

    public function testADecisionIsTakenOnceOnTheProductionEngine(): void
    {
        [$receipt, $movement] = $this->receiptAndMovement();
        $this->assertTrue($this->repository->propose($receipt, $movement, 'rules'));
        $this->assertFalse($this->repository->propose($receipt, $movement, 'rules'));
        $id = (int) $this->pdo->query('SELECT id FROM finance_receipt_match_proposals')->fetchColumn();

        // The premise: this engine counts the rows an UPDATE CHANGED. A
        // second, identical UPDATE changes nothing and must say 0 — the day
        // it says 1, the decision below is no longer taken once.
        $premise = $this->pdo->prepare('UPDATE finance_receipt_match_proposals SET method = ? WHERE id = ?');
        $premise->execute(['rules', $id]);
        $this->assertSame(0, $premise->rowCount());

        $this->assertTrue($this->repository->decide($id, ReceiptMatchProposalRepository::STATUS_CONFIRMED, null));
        $this->assertFalse($this->repository->decide($id, ReceiptMatchProposalRepository::STATUS_REFUSED, null));
        $this->assertSame('confirmed', $this->repository->decisionOf($id)['status'] ?? null);
    }

    public function testLiveProposalsAreReadOnTheProductionEngine(): void
    {
        [$receipt, $movement] = $this->receiptAndMovement();
        $this->repository->propose($receipt, $movement, 'ai');

        $this->assertSame([$receipt => true], $this->repository->livePendingAmong([$receipt]));
        $this->assertCount(1, $this->repository->findLivePending($this->accountIdOf($movement), true));

        $this->pdo->prepare('INSERT INTO finance_transaction_attachments (transaction_id, attachment_id) VALUES (?, ?)')
            ->execute([$movement, $receipt]);
        $this->assertSame([], $this->repository->findLivePending($this->accountIdOf($movement), true), 'associated since: no longer a question');

        // A movement purged with its fiscal year takes its proposals along.
        $this->pdo->prepare('DELETE FROM finance_transaction_attachments WHERE attachment_id = ?')->execute([$receipt]);
        $this->pdo->prepare('DELETE FROM finance_transactions WHERE id = ?')->execute([$movement]);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receipt_match_proposals')->fetchColumn());
    }

    /** @return list<int> */
    private function accountIdOf(int $movement): array
    {
        $stmt = $this->pdo->prepare('SELECT account_id FROM finance_transactions WHERE id = ?');
        $stmt->execute([$movement]);

        return [(int) $stmt->fetchColumn()];
    }

    /** @return array{0: int, 1: int} */
    private function receiptAndMovement(): array
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2026-2027', '2026-09-01', '2027-08-31')");
        $yearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO finance_accounts (name, account_type) VALUES ('Compte', 'bank')");
        $accountId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, module_id)
             VALUES ('finance/receipts/a.pdf.enc', 'a.pdf', 'application/pdf', 100, 'intendant', 'finance')"
        );
        $fileId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO finance_attachments (account_id, file_id, mime_type, original_filename, match_requires_confirmation)
             VALUES (NULL, ?, 'application/pdf', 'a.pdf', 1)"
        )->execute([$fileId]);
        $receipt = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO finance_transactions (account_id, fiscal_year_id, bank_reference, transaction_date, label, amount, source)
             VALUES (?, ?, 'r1', '2026-10-02', 'x', -42.00, 'import')"
        )->execute([$accountId, $yearId]);

        return [$receipt, (int) $this->pdo->lastInsertId()];
    }
}
