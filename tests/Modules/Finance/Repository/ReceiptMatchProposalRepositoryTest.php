<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Repository;

use Modules\Finance\Repository\ReceiptMatchProposalRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * The proposals finance keeps for receipts nobody vouched for (#1526): one
 * row per pair, a refusal remembered, a decision taken once, and « live »
 * meaning a question still worth asking.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class ReceiptMatchProposalRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private ReceiptMatchProposalRepository $repository;
    private int $accountId;
    private int $otherAccountId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);
        $this->repository = new ReceiptMatchProposalRepository($this->pdo);
        $this->pdo->exec("INSERT INTO finance_accounts (name, account_type) VALUES ('A', 'bank'), ('B', 'bank')");
        $this->accountId = 1;
        $this->otherAccountId = 2;
        FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
    }

    public function testAPairIsProposedOnceWhateverWasDecided(): void
    {
        $receipt = $this->receipt(null);
        $movement = $this->movement($this->accountId);

        $this->assertTrue($this->repository->propose($receipt, $movement, 'rules'));
        $this->assertFalse($this->repository->propose($receipt, $movement, 'ai'));

        $id = $this->idOf($receipt, $movement);
        $this->assertTrue($this->repository->decide($id, ReceiptMatchProposalRepository::STATUS_REFUSED, 3));
        $this->assertFalse($this->repository->propose($receipt, $movement, 'rules'), 'a refused pair stays refused');
        $this->assertSame([$movement], $this->repository->refusedTransactionIdsFor($receipt));
    }

    public function testADecisionIsTakenOnce(): void
    {
        $receipt = $this->receipt(null);
        $this->repository->propose($receipt, $this->movement($this->accountId), 'rules');
        $id = $this->idOf($receipt);

        $this->assertTrue($this->repository->decide($id, ReceiptMatchProposalRepository::STATUS_CONFIRMED, 3));
        $this->assertFalse($this->repository->decide($id, ReceiptMatchProposalRepository::STATUS_REFUSED, 4));
        $this->assertSame(['status' => 'confirmed', 'decided_by' => 3], $this->repository->decisionOf($id));

        $this->repository->reopen($id);
        $this->assertSame(['status' => 'proposed', 'decided_by' => null], $this->repository->decisionOf($id));
        $this->assertNotNull($this->repository->findLive($id));
    }

    /** Live: still proposed, on an active receipt linked to nothing, in the pile or on the movement's account. */
    public function testOnlyAQuestionStillWorthAskingIsLive(): void
    {
        $live = $this->receipt(null);
        $onItsAccount = $this->receipt($this->accountId);
        $movedElsewhere = $this->receipt($this->otherAccountId);
        $archived = $this->receipt(null, 'archived');
        $associated = $this->receipt(null);
        $movement = $this->movement($this->accountId);
        foreach ([$live, $onItsAccount, $movedElsewhere, $archived, $associated] as $receipt) {
            $this->repository->propose($receipt, $movement, 'rules');
        }
        $this->pdo->prepare('INSERT INTO finance_transaction_attachments (transaction_id, attachment_id) VALUES (?, ?)')
            ->execute([$this->movement($this->accountId), $associated]);

        $this->assertSame(
            [$live, $onItsAccount],
            array_column($this->repository->findLivePending([$this->accountId], true), 'attachment_id')
        );
        $this->assertSame(
            [$live => true, $onItsAccount => true],
            $this->repository->livePendingAmong([$live, $onItsAccount, $movedElsewhere, $archived, $associated])
        );
        $this->assertTrue($this->repository->hasLivePending($live));
        $this->assertFalse($this->repository->hasLivePending($movedElsewhere));
        $this->assertNull($this->repository->findLive($this->idOf($archived)));
        $this->assertSame([], $this->repository->livePendingAmong([]));
    }

    /** Scoped in the query, before the limit: older proposals elsewhere hide nothing (#1526). */
    public function testOtherAccountsProposalsDoNotCrowdOutTheSessionsOwn(): void
    {
        $elsewhere = $this->movement($this->otherAccountId);
        for ($i = 0; $i < 3; $i++) {
            $this->repository->propose($this->receipt(null), $elsewhere, 'rules');
        }
        $inThePile = $this->receipt(null);
        $filed = $this->receipt($this->accountId);
        $mine = $this->movement($this->accountId);
        $this->repository->propose($inThePile, $mine, 'rules');
        $this->repository->propose($filed, $mine, 'rules');

        $this->assertSame(
            [$inThePile, $filed],
            array_column($this->repository->findLivePending([$this->accountId], true, 2), 'attachment_id'),
            'the limit applies to what the session may see'
        );
        $this->assertSame(
            [$filed],
            array_column($this->repository->findLivePending([$this->accountId], false), 'attachment_id'),
            'the pile stays out of reach of who may not sort it'
        );
        $this->assertSame([], $this->repository->findLivePending([], true));
    }

    private function receipt(?int $accountId, string $status = 'active'): int
    {
        $this->pdo->prepare(
            "INSERT INTO finance_attachments (account_id, file_id, mime_type, original_filename, status)
             VALUES (?, 1, 'application/pdf', 'f.pdf', ?)"
        )->execute([$accountId, $status]);

        return (int) $this->pdo->lastInsertId();
    }

    private function movement(int $accountId): int
    {
        $this->pdo->prepare(
            "INSERT INTO finance_transactions (account_id, fiscal_year_id, bank_reference, transaction_date, label,
                                               amount, source)
             VALUES (?, 1, ?, '2026-10-02', 'x', -42, 'import')"
        )->execute([$accountId, uniqid('', true)]);

        return (int) $this->pdo->lastInsertId();
    }

    private function idOf(int $receipt, ?int $movement = null): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM finance_receipt_match_proposals WHERE attachment_id = ?'
            . ($movement === null ? '' : ' AND transaction_id = ?')
        );
        $stmt->execute($movement === null ? [$receipt] : [$receipt, $movement]);

        return (int) $stmt->fetchColumn();
    }
}
