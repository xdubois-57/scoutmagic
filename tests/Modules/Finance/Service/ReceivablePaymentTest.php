<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Api\PaymentCandidate;
use Modules\Finance\Api\ReceivableMovement;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\ReceivableAllocation;
use Modules\Finance\Repository\ReceivableAllocationRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\ExpectedReceivableService;
use Modules\Finance\Service\ReceivableAllocationService;
use Modules\Finance\Service\StructuredCommunicationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * The incoming side of a receivable (chantier #980, §2.6): the module that
 * raised it finds the credit that paid it without its communication — a
 * renter's insurer — among a deliberately narrow list, attaches it whole
 * (the written exception to rule 1 of ARCHITECTURE.md §8.81), and detaches
 * it again when it picked the wrong one; through
 * Api\ExpectedReceivableInterface only, and seeing nothing of any other
 * receivable.
 */
#[Group('database')]
final class ReceivablePaymentTest extends TestCase
{
    private \PDO $pdo;
    private ExpectedReceivableRepository $receivables;
    private ReceivableAllocationRepository $allocations;
    private TransactionRepository $transactions;
    private ReceivableAllocationService $allocationService;
    private ExpectedReceivableService $api;
    private int $accountId;
    private int $otherAccountId;
    private int $fiscalYearId;
    private int $categoryId;
    private \DateTimeImmutable $since;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->receivables = new ExpectedReceivableRepository($this->pdo, $encryption);
        $this->allocations = new ReceivableAllocationRepository($this->pdo);
        $this->transactions = new TransactionRepository($this->pdo, $encryption);
        $this->allocationService = FinanceTestHelper::allocationService($this->pdo, $encryption, $this->receivables);
        $this->api = FinanceTestHelper::receivableService($this->pdo, $encryption, $this->receivables);

        $this->pdo->exec(
            "INSERT INTO finance_accounts (name, account_type, status) VALUES ('Locations', 'bank', 'active')"
        );
        $this->accountId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO finance_accounts (name, account_type, status) VALUES ('Unité', 'bank', 'active')"
        );
        $this->otherAccountId = (int) $this->pdo->lastInsertId();
        $this->fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $this->categoryId = FinanceTestHelper::createCategory($this->pdo, 'Locations');
        $this->since = new \DateTimeImmutable('2027-03-01');
    }

    // ── the candidates ──────────────────────────────────────────────────

    /**
     * Only the unreconciled credits of the receivable's account, of exactly
     * that amount, since the date, and carrying no receivable's
     * communication — each with its date and amount, and no name when none
     * was typed (issue #1930).
     */
    public function testTheCandidatesAreTheUnreconciledCreditsOfItsAccountOfThatAmountSinceTheDate(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $other = $this->receivable(30000, '1230000001');
        $this->receivable(30000, '1230000002', 'finance', $this->otherAccountId);
        $match = $this->movement('2027-03-14', 300.00, 'Sinistre 2027/118', 'ETHIAS SA');
        $this->movement('2027-02-27', 300.00, 'Avant la date', 'TROP TÔT');
        $this->movement('2027-03-15', 300.01, 'Un centime de plus', 'PRESQUE');
        $this->movement('2027-03-15', -300.00, 'Un débit', 'DÉBIT');
        $this->movement('2027-03-15', 300.00, 'Autre compte', 'AUTRE COMPTE', $this->otherAccountId);
        $this->movement('2027-03-16', 300.00, 'Virement ' . $this->comm('1230000001'), 'UNE FAMILLE');
        $this->movement('2027-03-16', 300.00, 'Mauvais compte ' . $this->comm('1230000002'), 'UNE AUTRE');
        $taken = $this->movement('2027-03-17', 300.00, 'Déjà rattaché', 'DÉJÀ PRIS');
        $this->allocationService->allocate($taken, $other, 30000, Role::INTENDANT, 7);
        $declared = $this->movement('2027-03-18', 300.00, 'Don', 'UN DONATEUR');
        $this->transactions->markNotAReceivable($declared, 7);
        $later = $this->movement('2027-03-20', 300.00, 'Pour la location', 'J. LAMBERT');

        $candidates = $this->api->findPaymentCandidates('rental', $id, 30000, null, $this->since, announcedCents: 100000);

        $this->assertEquals([
            new PaymentCandidate($match, '2027-03-14', 30000, null),
            new PaymentCandidate($later, '2027-03-20', 30000, null),
        ], $candidates);
    }

    /** Partly attached elsewhere is reconciled: never offered, not even for its remainder. */
    public function testACreditPartlyPayingAnotherReceivableIsNotACandidate(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $other = $this->receivable(10000, '1230000001');
        $shared = $this->movement('2027-03-14', 300.00, 'Sans communication', 'ETHIAS SA');
        $this->allocationService->allocate($shared, $other, 10000, Role::INTENDANT, 7);

        $this->assertSame([], $this->api->findPaymentCandidates('rental', $id, 30000, null, $this->since, announcedCents: 100000));
    }

    /** A credit a person already said pays nothing here is not offered again. */
    public function testACreditRuledOutForThisReceivableIsNotACandidate(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 300.00, 'Sans communication', 'ETHIAS SA');
        $this->allocations->create($credit, $id, 0, ReceivableAllocation::SOURCE_MANUAL, 7);

        $this->assertSame([], $this->api->findPaymentCandidates('rental', $id, 30000, null, $this->since, announcedCents: 100000));
    }

    /**
     * The payer's name does not narrow the list (issue #1930): every credit
     * stays, and the name of one is given only when it concords with the one
     * typed — case, accents and punctuation ignored, every word of three
     * letters or more a whole word of the counterparty's — compared after
     * decryption, since it is encrypted at rest.
     *
     * @return array<string, array{?string, list<?string>}>
     */
    public static function counterpartyFilters(): array
    {
        $none = [null, null, null];

        return [
            'no name' => [null, $none],
            'blank' => ['   ', $none],
            'case and accents' => ['ethias', ['ÉTHIAS SA', null, null]],
            'a whole word of the name' => ['DUPRE', [null, 'J. Lambert-Dupré', null]],
            'every word, in any order' => ['dupre lambert', [null, 'J. Lambert-Dupré', null]],
            'punctuation ignored' => ['lambert dupre', [null, 'J. Lambert-Dupré', null]],
            'one word of two is not enough' => ['lambert martin', $none],
            'a fragment of a word' => ['dup', $none],
            'a letter or two names nobody' => ['SA', $none],
            'short words are not looked for' => ['J SA', $none],
            'nobody' => ['AG Insurance', $none],
        ];
    }

    /** @param list<?string> $expected */
    #[DataProvider('counterpartyFilters')]
    public function testTheCounterpartyNameIsGivenOnlyWhenItConcordsWithTheNameTyped(
        ?string $typed,
        array $expected
    ): void {
        $id = $this->receivable(62200, '0909337554');
        $this->movement('2027-03-14', 300.00, 'Sinistre', 'ÉTHIAS SA');
        $this->movement('2027-03-15', 300.00, 'Virement', 'J. Lambert-Dupré');
        $this->movement('2027-03-16', 300.00, 'Sans nom');

        $candidates = $this->api->findPaymentCandidates('rental', $id, 30000, $typed, $this->since, announcedCents: 100000);

        $names = array_map(static fn (PaymentCandidate $c): ?string => $c->counterpartyName, $candidates);
        $this->assertSame($expected, $names);
    }

    /** What the bank wrote is never part of what a candidate carries. */
    public function testACandidateNeverCarriesTheBankLabel(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $this->movement('2027-03-14', 300.00, 'Sinistre 2027/118 secret', 'ETHIAS SA');

        $candidates = $this->api->findPaymentCandidates('rental', $id, 30000, 'ethias', $this->since, announcedCents: 100000);

        $this->assertCount(1, $candidates);
        $this->assertStringNotContainsString('secret', (string) json_encode($candidates));
        $this->assertSame(['transactionId', 'date', 'amountCents', 'counterpartyName'], array_keys(
            get_object_vars($candidates[0])
        ));
    }

    public function testAnAmountThatIsNotPositiveIsRefused(): void
    {
        $id = $this->receivable(62200, '0909337554');

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage('montant reçu');
        $this->api->findPaymentCandidates('rental', $id, 0, null, $this->since, announcedCents: 100000);
    }

    /**
     * A module reads the receivables it raised and nothing else: another
     * module's receivable has no candidates, and nothing is attached to or
     * detached from it.
     */
    public function testAnotherModulesReceivableIsAnsweredAsAbsent(): void
    {
        $campaign = $this->receivable(62200, '0909337554', 'finance');
        $credit = $this->movement('2027-03-14', 300.00, 'Sans communication', 'ETHIAS SA');

        $this->assertSame([], $this->api->findPaymentCandidates('rental', $campaign, 30000, null, $this->since, announcedCents: 100000));
        $this->assertSame([], $this->api->findPaymentCandidates('rental', 999, 30000, null, $this->since, announcedCents: 100000));
        foreach ([
            fn () => $this->api->reconcilePayment('rental', $campaign, $credit, 30000, $this->since, 7, announcedCents: 100000),
            fn () => $this->api->detachPayment('rental', $campaign, $credit),
        ] as $call) {
            try {
                $call();
                $this->fail('another module\'s receivable was touched');
            } catch (FinanceException $e) {
                $this->assertStringContainsString("n'existe pas", $e->getMessage());
            }
        }
        $this->assertSame(0, $this->allocationCount());
    }

    // ── attaching ───────────────────────────────────────────────────────

    /**
     * A credit a euro above what is expected is accepted, but only what is
     * expected is attached: the few cents stay on the movement and nothing
     * becomes a surplus (issue #1930).
     */
    public function testReconcilingWithinTheToleranceAttachesOnlyWhatIsExpected(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 622.50, 'Pour la location', 'J. LAMBERT');

        $this->api->reconcilePayment('rental', $id, $credit, 62250, $this->since, 7, announcedCents: 100000);

        $pair = $this->allocations->findPair($credit, $id);
        $this->assertSame(62200, $pair?->amountCents);
        $this->assertSame(ReceivableAllocation::SOURCE_MANUAL, $pair?->source);
        $this->assertSame(7, $pair?->createdBy);
        $standing = $this->api->getReceivableStanding('rental', $id);
        $this->assertSame(62200, $standing?->amountReceivedCents);
        $this->assertSame(0, $standing?->amountOverpaidCents);
        $this->assertSame(0, $standing?->amountRemainingCents);
        $this->assertSame('paid', $standing?->status);
        $this->assertSame($this->categoryId, $this->transactions->findById($credit)?->categoryId);
    }

    /**
     * Issue #1930: a transfer more than a euro above what the receivable
     * still expects is a treasurer's — refused by the search and, under the
     * lock, by the attachment, whatever the form says.
     */
    public function testATransferAboveWhatIsExpectedByMoreThanTheToleranceIsRefused(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 623.01, 'Pour la location', 'J. LAMBERT');

        foreach ([
            fn () => $this->api->findPaymentCandidates('rental', $id, 62301, null, $this->since, announcedCents: 100000),
            fn () => $this->api->reconcilePayment('rental', $id, $credit, 62301, $this->since, 7, announcedCents: 100000),
        ] as $call) {
            try {
                $call();
                $this->fail('a transfer beyond the tolerance was accepted');
            } catch (FinanceException $e) {
                $this->assertStringContainsString(
                    'dépasse ce que cette réservation attend encore (622,00 €)',
                    $e->getMessage()
                );
                $this->assertStringContainsString('trésorier', $e->getMessage());
            }
        }
        $this->assertNull($this->allocations->findPair($credit, $id));
        $this->assertSame(0, $this->allocationCount());
    }

    /**
     * Issue #1930: a receivable that expects nothing more — paid in full by
     * the matching — answers neither a search nor an attachment, so a
     * manager cannot read the account by trying amounts, nor take other
     * people's transfers for a paid booking.
     */
    public function testAReceivableThatExpectsNothingMoreRefusesTheSearchAndTheAttachment(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $this->movement('2027-03-08', 622.00, 'Virement ' . $this->comm('0909337554'), 'J. LAMBERT');
        $other = $this->movement('2027-03-14', 95.00, 'Cotisation', 'MARTIN PAUL');

        foreach ([
            fn () => $this->api->findPaymentCandidates('rental', $id, 9500, null, $this->since, announcedCents: 100000),
            fn () => $this->api->reconcilePayment('rental', $id, $other, 9500, $this->since, 7, announcedCents: 100000),
        ] as $call) {
            try {
                $call();
                $this->fail('a paid receivable was searched or attached to');
            } catch (FinanceException $e) {
                $this->assertStringContainsString("n'attend plus d'argent", $e->getMessage());
                $this->assertStringContainsString('trésorier', $e->getMessage());
            }
        }
        $this->assertNull($this->allocations->findPair($other, $id));
    }

    /**
     * A refund given, then the amount raised back: the money that went back
     * is expected again, so the search and the attachment of the replacement
     * payment are allowed — the guard reads the balance net of the refunds,
     * as the standing does.
     */
    public function testARefundedThenRaisedReceivableStillExpectsTheMoneyThatWentBack(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $this->movement('2027-03-08', 818.00, 'Virement ' . $this->comm('0909337554'), 'J. LAMBERT');
        $this->movement('2027-03-09', -196.00, 'Remboursement ' . $this->comm('0909337554'));
        $this->allocationService->reconcileAccount($this->accountId);
        $this->api->updateReceivableAmount($id, 81800);
        $this->assertSame(19600, $this->api->getReceivableStanding('rental', $id)?->amountRemainingCents);

        $replacement = $this->movement('2027-03-14', 196.00, 'Complément', 'J. LAMBERT');

        $found = $this->api->findPaymentCandidates('rental', $id, 19600, null, $this->since, announcedCents: 100000);
        $this->assertCount(1, $found);
        $this->assertSame($replacement, $found[0]->transactionId);
        $this->api->reconcilePayment('rental', $id, $replacement, 19600, $this->since, 7, announcedCents: 100000);
        $this->assertSame('paid', $this->api->getReceivableStanding('rental', $id)?->status);
    }

    /**
     * Issue #1930: what exceeds the amount due stays possible — the renter's
     * insurer paying a damage the settlement has not charged yet — behind an
     * explicit gesture of someone who reads the account in the Finances,
     * never of a mere member.
     */
    public function testAnAdministratorMayAttachBeyondWhatIsDueAndAMemberMayNot(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $this->movement('2027-03-08', 622.00, 'Virement ' . $this->comm('0909337554'), 'J. LAMBERT');
        $insurer = $this->movement('2027-03-14', 250.00, 'Sinistre 2027/118', 'ETHIAS SA');

        foreach ([null, Role::IDENTIFIED] as $role) {
            try {
                $this->api->findPaymentCandidates('rental', $id, 25000, null, $this->since, $role, announcedCents: 100000);
                $this->fail('a member searched a booking that expects nothing more');
            } catch (FinanceException $e) {
                $this->assertStringContainsString("n'attend plus d'argent", $e->getMessage());
            }
        }
        try {
            $this->api->reconcilePayment('rental', $id, $insurer, 25000, $this->since, 7, Role::IDENTIFIED, announcedCents: 100000);
            $this->fail('a member attached beyond what is due');
        } catch (FinanceException $e) {
            $this->assertStringContainsString("n'attend plus d'argent", $e->getMessage());
        }
        $this->assertNull($this->allocations->findPair($insurer, $id));

        $found = $this->api->findPaymentCandidates('rental', $id, 25000, 'ethias', $this->since, Role::ADMIN);
        $this->assertCount(1, $found);
        $this->assertSame('ETHIAS SA', $found[0]->counterpartyName);

        $this->api->reconcilePayment('rental', $id, $insurer, 25000, $this->since, 7, Role::ADMIN);
        $this->assertSame(25000, $this->allocations->findPair($insurer, $id)?->amountCents);
    }

    /** Attaching again once the cents are in finds nothing more to expect: the surplus cannot be grown. */
    public function testTheToleranceCannotBeUsedTwice(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $first = $this->movement('2027-03-14', 622.50, 'Pour la location', 'J. LAMBERT');
        $second = $this->movement('2027-03-15', 1.00, 'Un euro', 'UN AUTRE');
        $this->api->reconcilePayment('rental', $id, $first, 62250, $this->since, 7, announcedCents: 100000);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage("n'attend plus d'argent");
        $this->api->reconcilePayment('rental', $id, $second, 100, $this->since, 7, announcedCents: 100000);
    }

    /**
     * Issue #1930: attaching a transfer never creates a surplus, so it never
     * opens the account's debits to « refund » from.
     */
    public function testAttachingATransferOpensNoRefundCandidates(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 622.50, 'Pour la location', 'J. LAMBERT');
        $this->api->reconcilePayment('rental', $id, $credit, 62250, $this->since, 7, announcedCents: 100000);
        $debit = $this->movement('2027-03-15', -0.40, 'Colruyt', 'COLRUYT NAMUR');

        $this->assertSame(0, $this->api->getReceivableStanding('rental', $id)?->amountOverpaidCents);
        $this->assertSame([], $this->api->findRefundCandidates('rental', $id, $this->since, 'colruyt'));
        try {
            $this->api->reconcileRefund('rental', $id, $debit, $this->since, 7);
            $this->fail('a debit became the refund of what a person attached');
        } catch (FinanceException $e) {
            $this->assertStringContainsString('aucun trop-perçu', $e->getMessage());
        }
    }

    /**
     * Issue #2018: a deposit paid by a transfer a manager attached by hand
     * is given back by a treasurer — the manager cannot tell it apart from
     * an unrelated transfer they attached, so neither can the site.
     */
    public function testTheDepositOfAHandAttachedPaymentIsATreasurersToRefund(): void
    {
        $id = $this->receivable(50000, '0909337554');
        $credit = $this->movement('2027-03-14', 500.00, 'Pour la location', 'J. LAMBERT');
        $this->api->reconcilePayment('rental', $id, $credit, 50000, $this->since, 7, announcedCents: 100000);
        $this->api->updateReceivableAmount($id, 30000, true);
        $debit = $this->movement('2027-03-20', -200.00, 'Caution', 'J. LAMBERT');

        $this->assertSame(20000, $this->api->getReceivableStanding('rental', $id)?->amountOverpaidCents);
        $this->assertSame([], $this->api->findRefundCandidates('rental', $id, $this->since, 'lambert'));
        $found = $this->api->findRefundCandidates('rental', $id, $this->since, 'lambert', Role::ADMIN);
        $this->assertCount(1, $found);
        $this->assertSame($debit, $found[0]->transactionId);
    }

    /** On a receivable still waiting for its money, the credit simply pays it. */
    public function testReconcilingWithinWhatIsDueLeavesTheRestDue(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 300.00, 'Pour la location', 'J. LAMBERT');

        $this->api->reconcilePayment('rental', $id, $credit, 30000, $this->since, 7, announcedCents: 100000);

        $standing = $this->api->getReceivableStanding('rental', $id);
        $this->assertSame(32200, $standing?->amountRemainingCents);
        $this->assertSame(0, $standing?->amountOverpaidCents);
        $this->assertSame('partial', $standing?->status);
    }

    /** The movement says who attached it and when, and that it can be detached. */
    public function testTheAttachedCreditIsAMovementSayingWhoReconciledItAndThatItIsDetachable(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $auto = $this->movement('2027-03-08', 322.00, 'Virement ' . $this->comm('0909337554'), 'J. LAMBERT');
        $credit = $this->movement('2027-03-14', 300.00, 'Sinistre 2027/118', 'ETHIAS SA');
        $this->api->reconcilePayment('rental', $id, $credit, 30000, $this->since, 7, announcedCents: 100000);

        $movements = $this->api->getReceivableMovements('rental', $id);

        $this->assertSame(
            [[$auto, true, null, false], [$credit, false, 7, true]],
            array_map(
                static fn (ReceivableMovement $m): array
                    => [$m->transactionId, $m->automatic, $m->reconciledBy, $m->detachable],
                $movements
            )
        );
        $this->assertNull($movements[0]->reconciledAt);
        $this->assertSame($this->allocations->findPair($credit, $id)?->createdAt, $movements[1]->reconciledAt);
        $this->assertSame(30000, $movements[1]->amountCents);
    }

    /**
     * Rule 1 is kept around the exception: the automatic share of the same
     * receivable makes room for the person's row, and takes it back when
     * the amount due rises to take the excess in. The person's row came
     * first here — a booking that expects nothing more takes none (issue
     * #1930) — and the renter's own transfer arrived after.
     */
    public function testTheAutomaticShareMakesRoomAndTakesItBackWhenTheAmountRises(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 300.50, 'Sinistre 2027/118', 'ETHIAS SA');
        $this->api->reconcilePayment('rental', $id, $credit, 30050, $this->since, 7, announcedCents: 100000);
        $auto = $this->movement('2027-03-18', 622.00, 'Virement ' . $this->comm('0909337554'), 'J. LAMBERT');
        $this->api->getReceivableStanding('rental', $id);

        $this->assertSame(32150, $this->allocations->findPair($auto, $id)?->amountCents);

        $this->api->updateReceivableAmount($id, 92250);

        $this->assertSame(62200, $this->allocations->findPair($auto, $id)?->amountCents);
        $this->assertSame(30050, $this->allocations->findPair($credit, $id)?->amountCents);
        $standing = $this->api->getReceivableStanding('rental', $id);
        $this->assertSame(0, $standing?->amountOverpaidCents);
        $this->assertSame(0, $standing?->amountRemainingCents);
    }

    /** What a person attached is theirs: no pass, no change of amount, revises it. */
    public function testTheAutomaticPassNeverRevisesThePersonsRow(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 300.00, 'Sinistre', 'ETHIAS SA');
        $this->api->reconcilePayment('rental', $id, $credit, 30000, $this->since, 7, announcedCents: 100000);
        $this->movement('2027-03-18', 622.00, 'Virement ' . $this->comm('0909337554'));

        $this->allocationService->reconcileAccount($this->accountId);
        $this->api->updateReceivableAmount($id, 10000, true);
        $this->allocationService->reconcileAccount($this->accountId);
        $this->api->updateReceivableAmount($id, 150000);

        $pair = $this->allocations->findPair($credit, $id);
        $this->assertSame(30000, $pair?->amountCents);
        $this->assertSame(ReceivableAllocation::SOURCE_MANUAL, $pair?->source);
        $this->assertSame(7, $pair?->createdBy);
    }

    public function testTheSameCreditCannotBeReconciledTwice(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 300.00, 'Sinistre', 'ETHIAS SA');
        $this->api->reconcilePayment('rental', $id, $credit, 30000, $this->since, 7, announcedCents: 100000);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage('déjà rapproché');
        $this->api->reconcilePayment('rental', $id, $credit, 30000, $this->since, 7, announcedCents: 100000);
    }

    /** One credit never pays two receivables. */
    public function testACreditAlreadyAttachedToAnotherReceivableIsRefused(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $other = $this->receivable(62200, '1230000001');
        $credit = $this->movement('2027-03-14', 300.00, 'Sinistre', 'ETHIAS SA');
        $this->api->reconcilePayment('rental', $other, $credit, 30000, $this->since, 7, announcedCents: 100000);

        try {
            $this->api->reconcilePayment('rental', $id, $credit, 30000, $this->since, 7, announcedCents: 100000);
            $this->fail('one credit paid two receivables');
        } catch (FinanceException $e) {
            $this->assertStringContainsString('déjà rapproché', $e->getMessage());
        }
        $this->assertNull($this->allocations->findPair($credit, $id));
    }

    /**
     * Every filter of the candidate list is checked again: a list shown a
     * minute ago — or an id that was never on it — is not a promise.
     *
     * @return array<string, array{float, string, string, bool, int, string}>
     */
    public static function creditsThatAreNotCandidates(): array
    {
        return [
            'another amount' => [300.00, '2027-03-14', 'Sinistre', false, 29900, "n'est pas de 299,00 €"],
            'before the date' => [300.00, '2027-02-27', 'Sinistre', false, 30000, 'antérieur'],
            'a debit' => [-300.00, '2027-03-14', 'Sinistre', false, 30000, 'débit'],
            'on another account' => [300.00, '2027-03-14', 'Sinistre', true, 30000, 'pas un mouvement du compte'],
            'carrying a communication' => [300.00, '2027-03-14', 'Virement +++123/0000/00137+++', false, 30000,
                "porte la communication d'une créance"],
        ];
    }

    #[DataProvider('creditsThatAreNotCandidates')]
    public function testACreditThatIsNotACandidateIsRefused(
        float $amount,
        string $date,
        string $label,
        bool $otherAccount,
        int $searched,
        string $message
    ): void {
        $id = $this->receivable(62200, '0909337554');
        // A receivable of another account, raised by another module: its
        // communication still makes the credit somebody's payment.
        $this->receivable(5000, '1230000001', 'finance', $this->otherAccountId);
        $credit = $this->movement($date, $amount, $label, 'ETHIAS SA', $otherAccount ? $this->otherAccountId : null);

        try {
            $this->api->reconcilePayment('rental', $id, $credit, $searched, $this->since, 7, announcedCents: 100000);
            $this->fail('a credit that is not a candidate was attached');
        } catch (FinanceException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertNull($this->allocations->findPair($credit, $id));
    }

    public function testACreditATreasurerDeclaredNoPaymentIsRefused(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 300.00, 'Don', 'UN DONATEUR');
        $this->transactions->markNotAReceivable($credit, 7);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage('ne correspond à aucune créance');
        $this->api->reconcilePayment('rental', $id, $credit, 30000, $this->since, 7, announcedCents: 100000);
    }

    public function testAMovementThatDoesNotExistIsRefused(): void
    {
        $id = $this->receivable(62200, '0909337554');

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage('pas un mouvement du compte');
        $this->api->reconcilePayment('rental', $id, 999, 30000, $this->since, 7, announcedCents: 100000);
    }

    // ── detaching ───────────────────────────────────────────────────────

    /**
     * The undo: the row goes, the category it took goes with it, the
     * automatic share takes its room back, and the credit is a candidate
     * again — for this receivable or another.
     */
    public function testDetachingPutsEverythingBackAsItWas(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $other = $this->receivable(62200, '1230000001');
        $credit = $this->movement('2027-03-14', 300.00, 'Sinistre', 'ETHIAS SA');
        $this->api->reconcilePayment('rental', $id, $credit, 30000, $this->since, 7, announcedCents: 100000);
        $auto = $this->movement('2027-03-18', 622.00, 'Virement ' . $this->comm('0909337554'));
        $this->api->getReceivableStanding('rental', $id);
        $this->assertSame(32200, $this->allocations->findPair($auto, $id)?->amountCents);

        $this->api->detachPayment('rental', $id, $credit);

        $this->assertNull($this->allocations->findPair($credit, $id));
        $this->assertSame(62200, $this->allocations->findPair($auto, $id)?->amountCents);
        $this->assertNull($this->transactions->findById($credit)?->categoryId);
        $this->assertSame(0, $this->api->getReceivableStanding('rental', $id)?->amountOverpaidCents);
        $this->assertSame(
            [$credit],
            array_map(
                static fn (PaymentCandidate $c): int => $c->transactionId,
                $this->api->findPaymentCandidates('rental', $other, 30000, null, $this->since, announcedCents: 100000)
            )
        );
    }

    /**
     * Rental's « Rapprocher » and « Détacher » are hand-made allocation
     * changes: one `allocation_changed` line each, by the account that made
     * it, with the cents it moved (issue #1455) — and none for a refused
     * second try.
     */
    public function testDetachingIsJournaledByWhoeverDetachedIt(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 300.00, 'Sinistre', 'ETHIAS SA');
        $this->api->reconcilePayment('rental', $id, $credit, 30000, $this->since, 7, announcedCents: 100000);

        $this->api->detachPayment('rental', $id, $credit, 7);
        try {
            $this->api->detachPayment('rental', $id, $credit, 7);
        } catch (FinanceException) {
            // Refused: nothing left to detach.
        }

        $lines = $this->pdo->query(
            "SELECT level, user_account_id, description, context FROM event_log WHERE category = 'finance' "
            . "AND event_type = 'allocation_changed' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $lines);
        foreach (['allocate', 'detach'] as $i => $action) {
            $this->assertSame('info', $lines[$i]['level']);
            $this->assertSame(7, (int) $lines[$i]['user_account_id']);
            $this->assertSame(
                ['action' => $action, 'transaction_id' => $credit, 'receivable_id' => $id, 'amount_cents' => 30000],
                json_decode((string) $lines[$i]['context'], true)
            );
            $this->assertStringNotContainsString('ETHIAS', $lines[$i]['description'] . $lines[$i]['context']);
            $this->assertStringNotContainsString('0909337554', $lines[$i]['description'] . $lines[$i]['context']);
        }
    }

    /** The journal says what the ledger holds: the cents attached, not the amount the form carried. */
    public function testTheJournalRecordsTheCentsActuallyAttachedWithinTheTolerance(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 622.50, 'Pour la location', 'J. LAMBERT');

        $this->api->reconcilePayment('rental', $id, $credit, 62250, $this->since, 7, announcedCents: 100000);

        $context = $this->pdo->query(
            "SELECT context FROM event_log WHERE category = 'finance' AND event_type = 'allocation_changed'"
        )->fetchColumn();
        $this->assertSame(62200, json_decode((string) $context, true)['amount_cents']);
        $this->assertSame(62200, $this->allocations->findPair($credit, $id)?->amountCents);
    }

    public function testDetachingTwiceRemovesItOnce(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-14', 300.00, 'Sinistre', 'ETHIAS SA');
        $this->api->reconcilePayment('rental', $id, $credit, 30000, $this->since, 7, announcedCents: 100000);
        $this->api->detachPayment('rental', $id, $credit);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage("n'est pas rapproché à la main de cette créance");
        $this->api->detachPayment('rental', $id, $credit);
    }

    /** Only this pair's row: a credit attached to another receivable is not detached from this one. */
    public function testACreditAttachedToAnotherReceivableIsNotDetachedFromThisOne(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $other = $this->receivable(62200, '1230000001');
        $credit = $this->movement('2027-03-14', 300.00, 'Sinistre', 'ETHIAS SA');
        $this->api->reconcilePayment('rental', $other, $credit, 30000, $this->since, 7, announcedCents: 100000);

        try {
            $this->api->detachPayment('rental', $id, $credit);
            $this->fail('a credit was detached from a receivable it does not pay');
        } catch (FinanceException $e) {
            $this->assertStringContainsString("n'est pas rapproché à la main", $e->getMessage());
        }
        $this->assertSame(30000, $this->allocations->findPair($credit, $other)?->amountCents);
    }

    /**
     * Never what the site matched, nor a refund, nor a person's « pays
     * nothing here » — and the movement list says so before anybody asks.
     */
    public function testWhatIsNotAPersonsAttachmentOfACreditIsNotDetachable(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $auto = $this->movement('2027-03-08', 818.00, 'Virement ' . $this->comm('0909337554'));
        $refund = $this->movement('2027-03-20', -196.00, 'Remboursement', 'J. LAMBERT');
        $ruledOut = $this->movement('2027-03-21', 50.00, 'Autre chose', 'BRICO NAMUR');
        $this->api->reconcileRefund('rental', $id, $refund, $this->since, 7);
        $this->allocations->create($ruledOut, $id, 0, ReceivableAllocation::SOURCE_MANUAL, 7);

        foreach ([$auto, $refund, $ruledOut] as $transactionId) {
            try {
                $this->api->detachPayment('rental', $id, $transactionId);
                $this->fail("movement {$transactionId} was detached");
            } catch (FinanceException $e) {
                $this->assertStringContainsString("n'est pas rapproché à la main", $e->getMessage());
            }
        }
        $this->assertSame([false, false], array_map(
            static fn (ReceivableMovement $m): bool => $m->detachable,
            $this->api->getReceivableMovements('rental', $id)
        ));
    }

    /**
     * A treasurer's attachment of a credit carrying the communication is a
     * person's row too, but deleting it would only let the import put the
     * automatic one back: it is not detachable from here.
     */
    public function testAPersonsRowOnACreditCarryingTheCommunicationIsNotDetachable(): void
    {
        $id = $this->receivable(62200, '0909337554');
        $credit = $this->movement('2027-03-08', 622.00, 'Virement ' . $this->comm('0909337554'));
        $this->allocationService->allocate($credit, $id, 60000, Role::INTENDANT, 7);

        $this->assertFalse($this->api->getReceivableMovements('rental', $id)[0]->detachable);
        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage("porte la communication d'une créance");
        $this->api->detachPayment('rental', $id, $credit);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function receivable(
        int $amountCents,
        string $tenDigits,
        string $sourceModule = 'rental',
        ?int $accountId = null
    ): int {
        return $this->receivables->create(
            $sourceModule,
            1,
            $accountId ?? $this->accountId,
            $amountCents,
            $this->comm($tenDigits),
            null,
            null,
            $this->categoryId
        );
    }

    private function comm(string $tenDigits): string
    {
        return StructuredCommunicationService::format($tenDigits);
    }

    private function movement(
        string $date,
        float $amount,
        string $label,
        ?string $counterpartyName = null,
        ?int $accountId = null
    ): int {
        return $this->transactions->create(
            $accountId ?? $this->accountId,
            $this->fiscalYearId,
            null,
            $date,
            $label,
            $amount,
            null,
            null,
            'import',
            null,
            $counterpartyName
        );
    }

    private function allocationCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receivable_allocations')->fetchColumn();
    }

    /**
     * Issue #2037: the module that raised the receivable sets its amount, so
     * it is bounded by what the payer was told, less what came in.
     */
    public function testWhatThePayerWasToldBoundsTheSearchAndTheAttachment(): void
    {
        $id = $this->receivable(1000000, '0909337554');
        $credit = $this->movement('2027-03-14', 2500.00, 'Subside', 'COMMUNE DE NAMUR');
        $told = [[null, "Aucun contrat ni facture n'a encore été envoyé"], [62200, 'dernier document envoyé']];

        foreach ($told as [$announced, $expected]) {
            foreach ([
                fn () => $this->api->findPaymentCandidates(
                    'rental',
                    $id,
                    250000,
                    null,
                    $this->since,
                    announcedCents: $announced
                ),
                fn () => $this->api->reconcilePayment(
                    'rental',
                    $id,
                    $credit,
                    250000,
                    $this->since,
                    7,
                    Role::IDENTIFIED,
                    $announced
                ),
            ] as $call) {
                try {
                    $call();
                    $this->fail('more than what the payer was told was searched or attached');
                } catch (FinanceException $e) {
                    $this->assertStringContainsString($expected, $e->getMessage());
                    $this->assertStringContainsString('trésorier', $e->getMessage());
                }
            }
        }
        $this->assertSame(0, $this->allocationCount());

        // A treasurer is not bound by it.
        $this->api->reconcilePayment('rental', $id, $credit, 250000, $this->since, 7, Role::ADMIN);
        $this->assertSame(250000, $this->allocations->findPair($credit, $id)?->amountCents);
    }
}
