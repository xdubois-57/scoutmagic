<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\ReceivableAllocation;
use Modules\Finance\Repository\ReceivableAllocationRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Service\ReceivableAllocationService;
use Modules\Finance\Service\ReceivableSettlement;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ReceivableAllocationServiceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private ExpectedReceivableRepository $receivables;
    private ReceivableAllocationRepository $allocations;
    private TransactionRepository $transactions;
    private ReceivableAllocationService $service;
    private int $accountId;
    private int $otherAccountId;
    private int $fiscalYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->receivables = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $this->allocations = new ReceivableAllocationRepository($this->pdo);
        $this->transactions = new TransactionRepository($this->pdo, $this->encryption);
        $this->service = FinanceTestHelper::allocationService($this->pdo, $this->encryption, $this->receivables);

        $this->pdo->exec("INSERT INTO finance_accounts (name, account_type, status) VALUES ('Compte Unité', 'bank', 'active')");
        $this->accountId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO finance_accounts (name, account_type, status) VALUES ('Compte Louveteaux', 'bank', 'active')");
        $this->otherAccountId = (int) $this->pdo->lastInsertId();

        $this->fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
    }

    // ── the automatic pass ──────────────────────────────────────────────

    public function testAMatchingCreditIsAllocatedToItsReceivable(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $this->credit('Virement +++123/4567/89012+++', 45.00);

        $this->service->reconcileAccount($this->accountId);

        $written = $this->allocations->findByReceivableId($id);
        $this->assertCount(1, $written);
        $this->assertSame(4500, $written[0]->amountCents);
        $this->assertSame(ReceivableAllocation::SOURCE_AUTO, $written[0]->source);
    }

    /**
     * A format that carries the structured communication in a field of its
     * own (CODA, issue #511) needs nothing in the label for the credit to
     * find its receivable.
     */
    public function testACommunicationCarriedInItsOwnFieldIsMatchedToo(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $this->transactions->create(
            $this->accountId, $this->fiscalYearId, 'coda-1', '2026-02-18', 'Famille Dupont', 45.00,
            null, null, 'import', null, structuredCommunication: '123456789012'
        );

        $this->service->reconcileAccount($this->accountId);

        $this->assertCount(1, $this->allocations->findByReceivableId($id));
    }

    /**
     * On a reconciled account, the stored-allocations-only read reports
     * the same allocated/remaining/refunded/status as the full read — it
     * is what the home payment band relies on. Only amountDesignated may
     * differ (it needs the credit scan), which its docblock says.
     */
    public function testStoredSettlementsMatchTheFullReadOnceReconciled(): void
    {
        $paid = $this->receivable(4500, '+++123/4567/89012+++');
        $open = $this->receivable(3000, '+++123/4567/89013+++');
        $this->credit('Virement +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);

        $receivables = $this->receivables->findByIds([$paid, $open]);
        $full = $this->service->settlementsFor($receivables);
        $stored = $this->service->storedSettlementsFor($receivables);

        foreach ([$paid, $open] as $id) {
            $this->assertSame($full[$id]->amountAllocatedCents, $stored[$id]->amountAllocatedCents);
            $this->assertSame($full[$id]->amountRemainingCents(), $stored[$id]->amountRemainingCents());
            $this->assertSame($full[$id]->amountRefundedCents, $stored[$id]->amountRefundedCents);
            $this->assertSame($full[$id]->status, $stored[$id]->status);
        }
        $this->assertSame(0, $stored[$open]->amountAllocatedCents);
        $this->assertSame(3000, $stored[$open]->amountRemainingCents());
    }

    /**
     * The single rule behind "paid too much", "paid in instalments that
     * overshoot" and "paid twice a month apart": a receivable never
     * absorbs more than it is worth. The surplus stays unallocated
     * instead of hiding inside a line that reads paid.
     */
    public function testAReceivableNeverAbsorbsMoreThanItIsDue(): void
    {
        $id = $this->receivable(3825, '+++123/4567/89012+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);

        $this->service->reconcileAccount($this->accountId);

        $settlement = $this->settlement($id);
        $this->assertSame(3825, $settlement->amountAllocatedCents);
        $this->assertSame(4500, $settlement->amountDesignatedCents);
        $this->assertSame(675, $settlement->amountOverpaidCents);
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $settlement->status);
    }

    /**
     * Two instalments of 30 € for a receivable of 45 €. No single
     * transaction shows an excess — the first is allocated whole, the
     * second only halfway. The surplus exists only in the sum, and that
     * is the number the screens have to show.
     */
    public function testTheOverpaymentBelongsToTheReceivableNotToAnyTransaction(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $this->credit('Premier versement +++123/4567/89012+++', 30.00);
        $this->credit('Second versement +++123/4567/89012+++', 30.00);

        $this->service->reconcileAccount($this->accountId);

        $written = $this->allocations->findByReceivableId($id);
        $this->assertSame([3000, 1500], array_map(static fn($a) => $a->amountCents, $written));

        $settlement = $this->settlement($id);
        $this->assertSame(4500, $settlement->amountAllocatedCents);
        $this->assertSame(6000, $settlement->amountDesignatedCents);
        $this->assertSame(1500, $settlement->amountOverpaidCents);
    }

    public function testRunningTheAutomaticPassTwiceWritesNothingTheSecondTime(): void
    {
        $this->receivable(4500, '+++123/4567/89012+++');
        $this->credit('Virement +++123/4567/89012+++', 45.00);

        $this->assertSame(1, $this->service->reconcileAccount($this->accountId));
        $this->assertSame(0, $this->service->reconcileAccount($this->accountId));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receivable_allocations')->fetchColumn());
    }

    /**
     * Re-importing an overlapping statement is a no-op one level down:
     * finance_transactions refuses a line whose (account, bank reference)
     * it already knows, so there is no second movement to allocate.
     */
    public function testReimportingTheSameStatementLineDoublesNothing(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');

        foreach ([1, 2] as $unusedImportRun) {
            $this->transactions->insertOrSkip(
                $this->accountId,
                $this->fiscalYearId,
                'REF-0001',
                '2026-02-18',
                'Virement +++123/4567/89012+++',
                45.00,
                null,
                null,
                null,
                null
            );
            $this->service->reconcileAccount($this->accountId);
        }

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
        $this->assertSame(4500, $this->settlement($id)->amountAllocatedCents);
    }

    public function testADebitNeverSettlesAReceivable(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $this->credit('Paiement sortant +++123/4567/89012+++', -45.00);

        $this->service->reconcileAccount($this->accountId);

        $this->assertSame(ReceivableSettlement::STATUS_UNPAID, $this->settlement($id)->status);
    }

    public function testACreditIsSpreadOverTheReceivablesItNamesUntilItRunsOut(): void
    {
        // One transfer of 60 € carrying two communications, for two
        // receivables of 45 €: the first is filled, the second gets the
        // remainder.
        $first = $this->receivable(4500, '+++123/4567/89012+++');
        $second = $this->receivable(4500, '+++123/4567/89025+++');
        $this->credit('Virement +++123/4567/89012+++ et +++123/4567/89025+++', 60.00);

        $this->service->reconcileAccount($this->accountId);

        $this->assertSame(4500, $this->settlement($first)->amountAllocatedCents);
        $this->assertSame(1500, $this->settlement($second)->amountAllocatedCents);
    }

    // ── the automatic pass never overrules a human ──────────────────────

    public function testTheAutomaticPassLeavesAManualAllocationAlone(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('Virement +++123/4567/89012+++', 45.00);

        $this->service->allocate($transactionId, $id, 2000, Role::INTENDANT, 7);
        $this->service->reconcileAccount($this->accountId);

        $written = $this->allocations->findPair($transactionId, $id);
        $this->assertNotNull($written);
        $this->assertSame(2000, $written->amountCents);
        $this->assertSame(ReceivableAllocation::SOURCE_MANUAL, $written->source);
        $this->assertSame(7, $written->createdBy);
    }

    /**
     * Removing an automatic allocation writes a zero-amount manual row
     * rather than deleting it. A deletion leaves no trace, and the next
     * import would put the allocation straight back — which is the whole
     * point of provenance.
     */
    public function testRemovingAnAutomaticAllocationSurvivesTheNextPass(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('Virement +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);

        $this->service->allocate($transactionId, $id, 0, Role::INTENDANT, 7);
        $this->service->reconcileAccount($this->accountId);

        $this->assertSame(0, $this->settlement($id)->amountAllocatedCents);
        $this->assertSame(ReceivableSettlement::STATUS_UNPAID, $this->settlement($id)->status);
    }

    /**
     * And a movement a treasurer has ruled out is not "arrived and
     * unabsorbed" either: it must not resurface as a trop-perçu.
     */
    public function testARuledOutMovementIsNotATropPercuEither(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('Virement +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);

        $this->service->allocate($transactionId, $id, 0, Role::INTENDANT, 7);

        $settlement = $this->settlement($id);
        $this->assertSame(0, $settlement->amountDesignatedCents);
        $this->assertSame(0, $settlement->amountOverpaidCents);
        $this->assertSame(ReceivableSettlement::REFUND_NONE, $settlement->refundState);
    }

    // ── splitting one transfer over a household ─────────────────────────

    public function testOneTransferIsSplitOverThreeReceivablesOfTheSameHousehold(): void
    {
        $lucie = $this->receivable(4500, '+++123/4567/89012+++');
        $antoine = $this->receivable(4500, '+++123/4567/89025+++');
        $margaux = $this->receivable(3825, '+++123/4567/89038+++');
        // The communication names Lucie's receivable; the amount is the
        // household's total. This is the most frequent real case.
        $transactionId = $this->credit('VANDENBRANDE M +++123/4567/89012+++', 128.25);

        $this->service->split(
            $transactionId,
            [$lucie => 4500, $antoine => 4500, $margaux => 3825],
            Role::INTENDANT,
            7
        );

        $this->assertSame(4500, $this->settlement($lucie)->amountAllocatedCents);
        $this->assertSame(4500, $this->settlement($antoine)->amountAllocatedCents);
        $this->assertSame(3825, $this->settlement($margaux)->amountAllocatedCents);
        // Nothing is left over, so nobody carries a trop-perçu — least of
        // all Lucie, whose communication the transfer happened to name.
        $this->assertSame(0, $this->settlement($lucie)->amountOverpaidCents);
    }

    public function testASplitCannotHandOutMoreThanTheTransferCarries(): void
    {
        $first = $this->receivable(4500, '+++123/4567/89012+++');
        $second = $this->receivable(4500, '+++123/4567/89025+++');
        $transactionId = $this->credit('Virement groupé', 60.00);

        $this->service->allocate($transactionId, $first, 4500, Role::INTENDANT, 7);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessageMatches('/à répartir/');
        $this->service->allocate($transactionId, $second, 4500, Role::INTENDANT, 7);
    }

    /**
     * « Répartir » is all or nothing (issue #1118): the second line asks
     * more than its receivable still expects, so the first one — valid,
     * and written first — is rolled back with it, and the message names
     * the line that failed by its communication.
     */
    public function testASplitWithOneRefusedLineWritesNoneOfIt(): void
    {
        $lucie = $this->receivables->create('finance', 1, $this->accountId, 4500, '+++123/4567/89012+++', 'Lucie');
        $antoine = $this->receivables->create('finance', 2, $this->accountId, 3000, '+++123/4567/89025+++', 'Antoine');
        $transactionId = $this->credit('VANDENBRANDE M +++123/4567/89012+++', 90.00);

        try {
            $this->service->split($transactionId, [$lucie => 4500, $antoine => 4500], Role::INTENDANT, 7);
            $this->fail('a split with a refused line was accepted');
        } catch (FinanceException $e) {
            $this->assertStringStartsWith(
                "Rien n'a été réparti. Ligne « +++123/4567/89025+++ » :",
                $e->getMessage()
            );
            $this->assertStringContainsString("n'attend plus que 30,00", $e->getMessage());
            // The label often carries a member's name: never in an exception.
            $this->assertStringNotContainsString('Antoine', $e->getMessage());
        }

        $this->assertSame([], $this->allocations->findByTransactionId($transactionId));
        $this->assertFalse($this->pdo->inTransaction(), 'the refused split left its transaction open');
    }

    /**
     * A surplus moves only between two receivables of the same account
     * (issue #1118): the transfer reaches the allocation without
     * requirePair(), so the invariant is held under the locks too.
     */
    public function testASurplusIsNeverMovedToAReceivableOnAnotherAccount(): void
    {
        $from = $this->receivable(3825, '+++123/4567/89012+++');
        $elsewhere = $this->receivable(4500, '+++123/4567/89025+++', $this->otherAccountId);
        $credit = $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);
        $this->assertSame(675, $this->settlement($from)->amountOverpaidCents);

        try {
            $this->service->transferOverpayment($from, $elsewhere, 675, Role::INTENDANT, 7);
            $this->fail('a surplus was moved onto another account');
        } catch (FinanceException $e) {
            $this->assertStringContainsString('même compte', $e->getMessage());
        }

        $this->assertNull($this->allocations->findPair($credit, $elsewhere));
        $this->assertSame(675, $this->settlement($from)->amountOverpaidCents);
    }

    /**
     * Moving a surplus is all or nothing too (issue #1118). The surplus
     * here is 20 €: 15 € from an insurer's credit attached whole, beyond
     * what is due — money lying on no movement the transfer can draw on —
     * and 5 € left on a transfer naming the receivable. The 5 € are moved
     * first, then the rest cannot be placed and the gesture is refused:
     * the 5 € go back with it.
     */
    public function testATransferRefusedHalfWayLeavesNothingMoved(): void
    {
        $from = $this->receivable(4500, '+++123/4567/89012+++');
        $to = $this->receivable(5000, '+++123/4567/89025+++');
        $insurer = $this->credit('ETHIAS SA Sinistre', 60.00);
        $receivable = $this->receivables->findById($from);
        $this->assertNotNull($receivable);
        // Attached whole beyond the due, as a manager could before #1930:
        // such a row exists on sites that were running, so the guard no
        // longer takes it through paymentFromCandidate().
        $this->allocations->create($insurer, $from, 6000, ReceivableAllocation::SOURCE_MANUAL, 7);
        $rest = $this->credit('Virement +++123/4567/89012+++', 5.00);
        $this->service->reconcileAccount($this->accountId);
        $this->assertSame(2000, $this->settlement($from)->amountOverpaidCents);

        try {
            $this->service->transferOverpayment($from, $to, 2000, Role::INTENDANT, 7);
            $this->fail('a surplus that could not be placed in full was accepted');
        } catch (FinanceException $e) {
            $this->assertStringContainsString("n'a pas pu être imputé en entier", $e->getMessage());
        }

        $this->assertNull($this->allocations->findPair($rest, $to), 'the 5 € moved first stayed moved');
        $this->assertSame(0, $this->settlement($to)->amountAllocatedCents);
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testAllocatingMoreThanIsStillDueIsRefused(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('Virement', 100.00);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessageMatches('/n\'absorbe jamais plus/');
        $this->service->allocate($transactionId, $id, 10000, Role::INTENDANT, 7);
    }

    /**
     * A credit no communication matched, attached by hand — the "non
     * imputés" case. Nothing about the movement's text has to agree.
     */
    public function testACreditNoCommunicationMatchedCanBeAttachedByHand(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('DUPONT J « cotisation Léa »', 45.00);

        $this->service->allocate($transactionId, $id, 4500, Role::INTENDANT, 7);

        $this->assertSame(ReceivableSettlement::STATUS_PAID, $this->settlement($id)->status);
    }

    // ── the invariant: never across two accounts ────────────────────────

    public function testAnAllocationNeverJoinsTwoAccounts(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('Virement +++123/4567/89012+++', 45.00, $this->otherAccountId);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessageMatches('/même compte/');
        $this->service->allocate($transactionId, $id, 4500, Role::INTENDANT, 7);
    }

    public function testACreditOnAnotherAccountIsNeverMatchedAutomaticallyEither(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $this->credit('Virement +++123/4567/89012+++', 45.00, $this->otherAccountId);

        $this->service->reconcileAccount($this->accountId);
        $this->service->reconcileAccount($this->otherAccountId);

        $this->assertSame(ReceivableSettlement::STATUS_UNPAID, $this->settlement($id)->status);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receivable_allocations')->fetchColumn());
    }

    // ── abandon ─────────────────────────────────────────────────────────

    public function testAbandoningAReceivableSettlesItWithoutAnyMoneyComingIn(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');

        $this->service->waive($id, Role::INTENDANT, 7);

        $settlement = $this->settlement($id);
        $this->assertSame(ReceivableSettlement::STATUS_WAIVED, $settlement->status);
        $this->assertSame(0, $settlement->amountAllocatedCents);
        $this->assertTrue($settlement->isSettled());
        $this->assertFalse($settlement->needsAttention());
    }

    public function testLiftingAnAbandonPutsTheReceivableBackWhereItWas(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $this->service->waive($id, Role::INTENDANT, 7);

        $this->service->cancelWaiver($id, Role::INTENDANT);

        $this->assertSame(ReceivableSettlement::STATUS_UNPAID, $this->settlement($id)->status);
    }

    // ── the refund cycle ────────────────────────────────────────────────

    public function testASurplusIsNeutralUntilSomebodyDecidesOtherwise(): void
    {
        $id = $this->receivable(3825, '+++123/4567/89012+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);

        $this->assertSame(ReceivableSettlement::REFUND_OPEN, $this->settlement($id)->refundState);
    }

    public function testDeclaringASurplusOwedBackChangesNothingAboutTheMoney(): void
    {
        $id = $this->receivable(3825, '+++123/4567/89012+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);

        $this->service->requestRefund($id, Role::INTENDANT, 7);

        $settlement = $this->settlement($id);
        $this->assertSame(ReceivableSettlement::REFUND_REQUESTED, $settlement->refundState);
        $this->assertSame(675, $settlement->amountOverpaidCents);
    }

    public function testAReceivableWithoutASurplusCannotBeDeclaredOwedBack(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $this->credit('Virement +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessageMatches('/trop-per/');
        $this->service->requestRefund($id, Role::INTENDANT, 7);
    }

    /**
     * The cycle closes on the bank statement: the state becomes
     * "remboursé" because a debit left the account, never because a box
     * was ticked.
     */
    public function testARefundIsCompleteBecauseTheDebitExists(): void
    {
        $id = $this->receivable(3825, '+++123/4567/89012+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);
        $this->service->requestRefund($id, Role::INTENDANT, 7);

        $debitId = $this->credit('Remboursement trop-perçu', -6.75);
        $this->service->allocateRefund($debitId, $id, 675, Role::INTENDANT, 7);

        $settlement = $this->settlement($id);
        $this->assertSame(ReceivableSettlement::REFUND_DONE, $settlement->refundState);
        $this->assertSame(0, $settlement->amountOverpaidCents);
        $this->assertSame(675, $settlement->amountRefundedCents);
        $this->assertFalse($settlement->needsAttention());
    }

    public function testARefundCannotExceedTheSurplus(): void
    {
        $id = $this->receivable(3825, '+++123/4567/89012+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);
        $debitId = $this->credit('Remboursement', -45.00);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessageMatches('/trop-perçu/');
        $this->service->allocateRefund($debitId, $id, 4500, Role::INTENDANT, 7);
    }

    public function testACreditIsNeverAcceptedAsARefund(): void
    {
        $id = $this->receivable(3825, '+++123/4567/89012+++');
        $creditId = $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessageMatches('/débit/');
        $this->service->allocateRefund($creditId, $id, 675, Role::INTENDANT, 7);
    }

    /**
     * A paid receivable carrying a surplus nobody has settled still needs
     * a treasurer — which is what the campaign screen's default filter
     * leans on.
     */
    public function testAPaidReceivableCarryingASurplusStillNeedsAttention(): void
    {
        $id = $this->receivable(3825, '+++123/4567/89012+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);

        $settlement = $this->settlement($id);
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $settlement->status);
        $this->assertTrue($settlement->needsAttention());
    }

    // ── the account partition applies here too ──────────────────────────

    public function testAReceivableOnAnAccountTheViewerCannotSeeIsNotEvenAcknowledged(): void
    {
        // role_min_view = 'admin' on the account, viewer is an intendant:
        // the answer must be the same as for a receivable that does not
        // exist, rather than telling the caller which ones do.
        $this->pdo->exec("UPDATE finance_accounts SET role_min_view = 'admin' WHERE id = {$this->accountId}");
        $id = $this->receivable(4500, '+++123/4567/89012+++');

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessageMatches("/n'existe pas/");
        $this->service->waive($id, Role::INTENDANT, 7);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * Issue #1442: a surplus that arrived on a purged movement lies on no
     * movement any more. A transfer, which draws on movements, is refused
     * up front for that part — with the reason — and still moves what
     * lies on a live credit.
     */
    public function testATransferCannotDrawOnASurplusFrozenByThePurge(): void
    {
        $from = $this->receivable(4500, '+++123/4567/89012+++');
        $to = $this->receivable(5000, '+++123/4567/89025+++');
        $this->receivables->addPurgedAllocations($from, 4500, 500, 0);
        $this->credit('Virement +++123/4567/89012+++', 3.00);
        $this->service->reconcileAccount($this->accountId);
        $this->assertSame(800, $this->settlement($from)->amountOverpaidCents);
        $this->assertSame(300, $this->settlement($from)->transferableSurplusCents());

        try {
            $this->service->transferOverpayment($from, $to, 500, Role::INTENDANT, 7);
            $this->fail('a frozen surplus was accepted for a transfer');
        } catch (FinanceException $e) {
            $this->assertStringContainsString('Seuls 3,00 €', $e->getMessage());
            $this->assertStringContainsString('purge automatique', $e->getMessage());
        }
        $this->assertSame(0, $this->settlement($to)->amountAllocatedCents);

        $this->service->transferOverpayment($from, $to, 300, Role::INTENDANT, 7);

        $this->assertSame(300, $this->settlement($to)->amountAllocatedCents);
        $this->assertSame(500, $this->settlement($from)->amountOverpaidCents, 'the frozen part stays, refundable');
    }

    /**
     * A refund purged with its surplus gave that surplus back: what is
     * left of a later live surplus is transferable in full.
     */
    public function testAFrozenSurplusAlreadyRefundedDoesNotHoldBackALiveOne(): void
    {
        $from = $this->receivable(4500, '+++123/4567/89012+++');
        $this->receivables->addPurgedAllocations($from, 4500, 500, 500);
        $this->credit('Virement +++123/4567/89012+++', 45.00);
        $this->service->reconcileAccount($this->accountId);

        $settlement = $this->settlement($from);
        $this->assertSame(4500, $settlement->amountOverpaidCents);
        $this->assertSame(4500, $settlement->transferableSurplusCents());
    }

    /**
     * Issue #1442, review of #1592: before a purge, raising the amount due
     * lets the pass absorb what was lying on the credit; after it, the
     * frozen surplus is absorbed the same way, and given back when the
     * amount is lowered again. The frozen refunds are never touched.
     */
    public function testRaisingTheAmountAfterAPurgeAbsorbsTheFrozenSurplusAndLoweringGivesItBack(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $this->receivables->addPurgedAllocations($id, 4500, 800, 300);
        $receivableService = FinanceTestHelper::receivableService($this->pdo, $this->encryption, $this->receivables);
        $before = $this->settlement($id);
        $this->assertSame(500, $before->amountOverpaidCents);

        $receivableService->updateReceivableAmount($id, 5000);

        $raised = $this->receivables->findById($id);
        $this->assertNotNull($raised);
        $this->assertSame([5000, 300, 300], [$raised->purgedAllocatedCents, $raised->purgedSurplusCents, $raised->purgedRefundedCents]);
        $settlement = $this->settlement($id);
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $settlement->status);
        $this->assertSame(0, $settlement->amountRemainingCents(), 'no false balance');
        $this->assertSame(5300, $settlement->amountDesignatedCents, 'what arrived has not moved');
        $this->assertSame(0, $settlement->amountOverpaidCents);
        $stored = $this->service->storedSettlementsFor([$raised])[$id];
        $this->assertSame(0, $stored->amountRemainingCents(), 'the stored reading agrees');

        $receivableService->updateReceivableAmount($id, 4500, true);

        $lowered = $this->receivables->findById($id);
        $this->assertNotNull($lowered);
        $this->assertSame([4500, 800, 300], [$lowered->purgedAllocatedCents, $lowered->purgedSurplusCents, $lowered->purgedRefundedCents]);
        $again = $this->settlement($id);
        $this->assertSame(
            [$before->amountAllocatedCents, $before->amountDesignatedCents, $before->amountOverpaidCents, $before->refundState],
            [$again->amountAllocatedCents, $again->amountDesignatedCents, $again->amountOverpaidCents, $again->refundState]
        );
    }

    /**
     * Review of #1592: 45 € absorbed, 8 € of surplus, 3 € of it refunded —
     * 50 € kept. Raised to 53 €, the frozen surplus is absorbed only up to
     * what was kept: 3 € remain due, the 3 € refunded stay refunded
     * against the 3 € of surplus left. Raised to 50 €, it is paid; lowered
     * back, it reads as before.
     */
    public function testARaisedAmountNeverAbsorbsWhatTheFrozenRefundsGaveBack(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $this->receivables->addPurgedAllocations($id, 4500, 800, 300);
        $receivableService = FinanceTestHelper::receivableService($this->pdo, $this->encryption, $this->receivables);
        $before = $this->settlement($id);

        $receivableService->updateReceivableAmount($id, 5300);

        $raised = $this->receivables->findById($id);
        $this->assertNotNull($raised);
        $this->assertSame([5000, 300, 300], [$raised->purgedAllocatedCents, $raised->purgedSurplusCents, $raised->purgedRefundedCents]);
        $settlement = $this->settlement($id);
        $this->assertSame(ReceivableSettlement::STATUS_PARTIAL, $settlement->status);
        $this->assertSame(300, $settlement->amountRemainingCents(), 'the 3 € that went back are still due');
        $this->assertSame(0, $settlement->amountOverpaidCents);
        $this->assertSame(ReceivableSettlement::REFUND_DONE, $settlement->refundState, 'the refund stays a refund');
        $stored = $this->service->storedSettlementsFor([$raised])[$id];
        $this->assertSame(300, $stored->amountRemainingCents());
        $this->assertSame(ReceivableSettlement::REFUND_DONE, $stored->refundState);
        $this->service->reconcileAccount($this->accountId);
        $again = $this->receivables->findById($id);
        $this->assertNotNull($again);
        $this->assertSame(5000, $again->purgedAllocatedCents, 'a second pass computes the same split');

        $receivableService->updateReceivableAmount($id, 5000, true);
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $this->settlement($id)->status);

        $receivableService->updateReceivableAmount($id, 4500, true);
        $after = $this->settlement($id);
        $this->assertSame(
            [$before->amountAllocatedCents, $before->amountDesignatedCents, $before->amountRefundedCents,
                $before->amountOverpaidCents, $before->status, $before->refundState],
            [$after->amountAllocatedCents, $after->amountDesignatedCents, $after->amountRefundedCents,
                $after->amountOverpaidCents, $after->status, $after->refundState]
        );
    }

    /**
     * Review of #1592: the surplus goes only to the receivables the purge
     * holds. One created after its lock — here, left out of the set — is
     * given nothing, and is no second claimant either: the remainder of a
     * credit naming it and a held receivable goes to the held one.
     */
    public function testSharesToFreezeGiveNoSurplusToAReceivableThePurgeDoesNotHold(): void
    {
        $a = \Modules\Finance\Service\StructuredCommunicationService::format('1000000001');
        $b = \Modules\Finance\Service\StructuredCommunicationService::format('1000000002');
        $held = $this->receivable(4500, $a);
        $this->credit('Virement ' . $a, 50.00);
        $this->service->reconcileAccount($this->accountId);
        $late = $this->receivable(1000, $b);
        $this->credit('Virement ' . $b, 20.00);
        $this->credit('Virement ' . $a . ' et ' . $b, 5.00);

        $this->assertSame(
            [$held => ['allocated' => 4500, 'surplus' => 1000, 'refunded' => 0, 'held' => 0, 'unvouched' => 0]],
            $this->service->sharesToFreeze($this->accountId, $this->fiscalYearId, [$held])
        );
    }

    /**
     * Review of #1592: the movements a consuming module adds up against
     * what arrived. What purged movements paid and refunded comes first,
     * as one entry each, flagged and carrying nothing of a bank movement;
     * the live ones follow, unchanged.
     */
    public function testTheMovementsOfAReceivableBeginWithWhatPurgedMovementsPaidAndRefunded(): void
    {
        $id = $this->receivable(9000, '+++123/4567/89012+++');
        $this->receivables->addPurgedAllocations($id, 4500, 800, 300);
        $this->credit('Virement +++123/4567/89012+++', 20.00);
        $this->service->reconcileAccount($this->accountId);
        $receivable = $this->receivables->findById($id);
        $this->assertNotNull($receivable);

        $movements = $this->service->movementsFor($receivable);

        $this->assertSame(
            // 50 € absorbed: 45 € frozen as absorbed, plus the 5 € of frozen
            // surplus the 90 € due let the pass absorb (8 € less 3 € refunded).
            [[5000, true, null, ''], [-300, true, null, ''], [2000, false, true, 'Virement +++123/4567/89012+++']],
            array_map(
                static fn($m): array => [$m->amountCents, $m->purged, $m->purged ? null : $m->transactionId !== null, $m->label],
                $movements
            )
        );
        $this->assertFalse($movements[0]->detachable);
        $this->assertTrue($movements[1]->isRefund());
    }

    /**
     * Review of #1592: the frozen money is absorbed around what a person's
     * live rows settle — rows the pass never revises. 30 € frozen as
     * absorbed and 5 € of frozen surplus, 15 € attached by hand to a
     * receivable of 45 €: it is paid exactly, the 5 € stay a frozen
     * surplus, and none of it is transferable.
     */
    public function testTheFrozenMoneyIsAbsorbedAroundAPersonsLiveAttachment(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $handed = $this->credit('Virement Dupont', 15.00);
        $this->service->allocate($handed, $id, 1500, Role::INTENDANT, 7);
        // Then a purge freezes what an old credit had given it: 30 €
        // absorbed — all the room the person's row left — and 5 € beyond.
        $this->receivables->addPurgedAllocations($id, 3000, 500, 0);

        $this->assertAbsorbedAround($id, 3000, 500);
    }

    /**
     * The same with the person's row written by a surplus moved over from
     * another receivable of the household (transferOverpayment() writes
     * manual rows).
     */
    public function testTheFrozenMoneyIsAbsorbedAroundASurplusTransferredIn(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $sibling = $this->receivable(1000, '+++123/4567/89025+++');
        $this->credit('Virement +++123/4567/89025+++', 25.00);
        $this->service->reconcileAccount($this->accountId);
        $this->assertSame(1500, $this->settlement($sibling)->amountOverpaidCents);
        $this->service->transferOverpayment($sibling, $id, 1500, Role::INTENDANT, 7);
        // Then a purge freezes what an old credit had given it: 30 €
        // absorbed — all the room the transfer left — and 5 € beyond.
        $this->receivables->addPurgedAllocations($id, 3000, 500, 0);

        $this->assertAbsorbedAround($id, 3000, 500);
    }

    /**
     * Raising the amount around the person's row absorbs the frozen
     * surplus into the room it opens, and lowering it back gives exactly
     * that back.
     */
    public function testRaisingAndLoweringAroundAPersonsAttachmentMovesOnlyTheFrozenSurplus(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $handed = $this->credit('Virement Dupont', 15.00);
        $this->service->allocate($handed, $id, 1500, Role::INTENDANT, 7);
        // Then a purge freezes what an old credit had given it: 30 €
        // absorbed — all the room the person's row left — and 5 € beyond.
        $this->receivables->addPurgedAllocations($id, 3000, 500, 0);
        $receivableService = FinanceTestHelper::receivableService($this->pdo, $this->encryption, $this->receivables);

        $receivableService->updateReceivableAmount($id, 5000);

        $raised = $this->receivables->findById($id);
        $this->assertNotNull($raised);
        $this->assertSame([3500, 0], [$raised->purgedAllocatedCents, $raised->purgedSurplusCents]);
        $this->assertSame(5000, $this->settlement($id)->amountAllocatedCents);
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $this->settlement($id)->status);

        $receivableService->updateReceivableAmount($id, 4500, true);

        $this->assertAbsorbedAround($id, 3000, 500);
    }

    private function assertAbsorbedAround(int $id, int $frozenAbsorbed, int $frozenSurplus): void
    {
        $this->service->reconcileAccount($this->accountId);
        $this->service->reconcileAccount($this->accountId); // a second pass computes the same split
        $receivable = $this->receivables->findById($id);
        $this->assertNotNull($receivable);
        $this->assertSame(
            [$frozenAbsorbed, $frozenSurplus],
            [$receivable->purgedAllocatedCents, $receivable->purgedSurplusCents],
            'the frozen surplus is intact'
        );
        $settlement = $this->service->refreshAndSettle([$receivable])[$id];
        $this->assertSame(4500, $settlement->amountAllocatedCents, 'allocated is exactly what is due');
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $settlement->status);
        $this->assertSame($frozenSurplus, $settlement->amountOverpaidCents);
        $this->assertSame(0, $settlement->transferableSurplusCents(), 'frozen money is never transferable');
        $this->assertSame(
            $frozenSurplus,
            $this->service->storedSettlementsFor([$receivable])[$id]->amountOverpaidCents
        );
    }

    /**
     * What the purge freezes (issue #1442) is what settlementsFor() reads
     * from those movements: the settled and refunded shares, and the
     * surplus left on a credit naming the receivable — but not the rest
     * of a credit naming two receivables, nobody's in particular, nor a
     * credit a person ruled out for a receivable.
     */
    public function testSharesToFreezeMeasureTheSurplusTheWaySettlementsDo(): void
    {
        $a = \Modules\Finance\Service\StructuredCommunicationService::format('1000000001');
        $b = \Modules\Finance\Service\StructuredCommunicationService::format('1000000002');
        $c = \Modules\Finance\Service\StructuredCommunicationService::format('1000000003');
        $first = $this->receivable(4500, $a);
        $second = $this->receivable(1000, $b);
        $third = $this->receivable(2000, $c);
        $this->credit('Virement ' . $a, 50.00);
        $this->credit('Virement ' . $a . ' et ' . $b, 30.00);
        $ruledOut = $this->credit('Virement ' . $c, 25.00);
        $this->allocations->create($ruledOut, $third, 0, ReceivableAllocation::SOURCE_MANUAL, 7);
        $this->service->reconcileAccount($this->accountId);
        $otherYear = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $this->transactions->create(
            $this->accountId, $otherYear, null, '2026-10-01', 'Virement ' . $c, 20.00, null, null, 'import', null
        );

        $shares = $this->service->sharesToFreeze($this->accountId, $this->fiscalYearId, [$first, $second, $third]);

        $this->assertSame(
            [
                $first => ['allocated' => 4500, 'surplus' => 500, 'refunded' => 0, 'held' => 0, 'unvouched' => 0],
                $second => ['allocated' => 1000, 'surplus' => 0, 'refunded' => 0, 'held' => 0, 'unvouched' => 0],
            ],
            $shares
        );
        $this->assertSame(5000, $this->settlement($first)->amountDesignatedCents, 'what the full read says too');
    }

    // ── a movement much older than the receivable (issue #2019) ─────────

    /** The fixtures raise receivables on 1 September 2025: the floor is 1 September 2024. */
    public function testAMovementDatedMoreThanOneScoutYearEarlierSettlesNothingOnItsOwn(): void
    {
        $early = $this->receivable(4500, '+++123/4567/89012+++');
        $onTheFloor = $this->receivable(4500, '+++123/4567/89013+++');
        $this->datedMovement('2024-08-31', 'Virement +++123/4567/89012+++', 45.00);
        $this->datedMovement('2024-09-01', 'Virement +++123/4567/89013+++', 45.00);

        $this->service->reconcileAccount($this->accountId);

        $this->assertSame(ReceivableSettlement::STATUS_UNPAID, $this->settlement($early)->status);
        $this->assertSame(0, $this->settlement($early)->amountDesignatedCents, 'nor is it a surplus of it');
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $this->settlement($onTheFloor)->status);
    }

    public function testATreasurerMayStillAttachAnEarlierMovementByHand(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $movement = $this->datedMovement('2015-03-15', 'Virement +++123/4567/89012+++', 45.00);

        $this->service->allocate($movement, $id, 4500, Role::ADMIN, 1);
        $this->service->reconcileAccount($this->accountId);

        $this->assertSame(ReceivableSettlement::STATUS_PAID, $this->settlement($id)->status);
    }

    public function testAnEarlierDebitGivesNothingBackOnItsOwn(): void
    {
        $id = $this->receivable(3825, '+++123/4567/89012+++');
        $this->credit('Virement +++123/4567/89012+++', 45.00);
        $debit = $this->datedMovement('2015-03-15', 'Remboursement +++123/4567/89012+++', -6.75);

        $this->service->reconcileAccount($this->accountId);

        $this->assertNull($this->allocations->findPair($debit, $id));
        $this->assertSame(675, $this->settlement($id)->amountOverpaidCents);
    }

    /**
     * The purge freezes what arrived on a movement naming a receivable and
     * was not absorbed, and the frozen surplus is absorbed later: an earlier
     * credit must therefore not be frozen at all.
     */
    public function testAnEarlierCreditIsNotFrozenAsSurplusByThePurge(): void
    {
        $id = $this->receivable(4500, '+++123/4567/89012+++');
        $this->datedMovement('2024-08-31', 'Virement +++123/4567/89012+++', 45.00);

        $shares = $this->service->sharesToFreeze($this->accountId, $this->fiscalYearId, [$id]);

        $this->assertSame([], $shares);
    }

    public function testASurplusIsNeverMovedFromAnEarlierCredit(): void
    {
        $from = $this->receivable(5000, '+++123/4567/89012+++');
        $to = $this->receivable(3000, '+++123/4567/89013+++');
        $earlier = $this->datedMovement('2015-03-15', 'Virement +++123/4567/89012+++', 50.00);
        $recent = $this->credit('Virement +++123/4567/89012+++', 60.00);
        $this->service->reconcileAccount($this->accountId);

        $this->service->transferOverpayment($from, $to, 1000, Role::ADMIN, 1);

        $this->assertNull($this->allocations->findPair($earlier, $to));
        $this->assertSame(1000, $this->allocations->findPair($recent, $to)?->amountCents);
    }

    private function datedMovement(string $date, string $label, float $amount): int
    {
        return $this->transactions->create(
            $this->accountId,
            $this->fiscalYearId,
            null,
            $date,
            $label,
            $amount,
            null,
            null,
            'import',
            null
        );
    }

    private function receivable(int $amountCents, string $communication, ?int $accountId = null): int
    {
        return $this->receivables->create(
            'finance',
            1,
            $accountId ?? $this->accountId,
            $amountCents,
            $communication,
            null
        );
    }

    private function credit(string $label, float $amount, ?int $accountId = null): int
    {
        return $this->transactions->create(
            $accountId ?? $this->accountId,
            $this->fiscalYearId,
            null,
            '2026-02-18',
            $label,
            $amount,
            null,
            null,
            'import',
            null
        );
    }

    private function settlement(int $receivableId): ReceivableSettlement
    {
        $receivable = $this->receivables->findById($receivableId);
        self::assertNotNull($receivable);

        return $this->service->settlementFor($receivable);
    }
}
