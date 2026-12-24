<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\StatementImportRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\FinanceAccountService;
use Modules\Finance\Service\SepaQrCodeService;
use Modules\Finance\Service\StatementImportStatusService;
use Modules\Finance\Service\StructuredCommunicationService;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Booking\MilestoneEvidence;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Payment\DepositMode;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Pricing\PriceLine;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalPaymentRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Repository\RentalStayRepository;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalPaymentService;
use Modules\Rental\Service\RentalPricingService;
use Modules\Rental\Service\RentalStayService;
use Modules\Rental\Stay\IncidentDecision;
use Modules\Rental\Stay\SettlementCalculator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * « Rapprocher un virement » end to end on the rental side (#980,
 * chantier §2.6), against the **real** Finance services on SQLite, wired
 * as public/index.php wires them: a transfer that came in without the
 * booking's communication — the renter's insurer — is found among the
 * account's unreconciled credits of that exact amount, attached whole
 * (Q1), and the remaining balance, the overpayment and the booking's
 * steps follow; « Détacher » undoes it, until a settlement validated
 * since has counted it (Q11).
 */
#[Group('database')]
final class RentalTransferReconcileTest extends TestCase
{
    private \PDO $pdo;
    private RentalBookingRepository $bookingRepository;
    private TransactionRepository $transactionRepository;
    private StatementImportRepository $imports;
    private RentalPaymentService $payments;
    private RentalStayService $stay;
    private int $assetId;
    private int $accountId;
    private int $fiscalYearId;
    private \DateTimeImmutable $since;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        FinanceTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->bookingRepository = new RentalBookingRepository($this->pdo, $encryption);
        $bookingAudit = RentalTestHelper::bookingAudit($this->pdo, $encryption);

        $accountRepository = new AccountRepository($this->pdo, $encryption);
        $this->accountId = $accountRepository->create(
            'Compte unité',
            'bank',
            null,
            'BE68539007547034',
            'Unité Saint-Georges',
            'intendant'
        );
        $this->pdo->exec("UPDATE finance_accounts SET status = 'active'");
        $categoryId = FinanceTestHelper::createCategory($this->pdo, 'Locations');
        $this->fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $receivableRepository = new ExpectedReceivableRepository($this->pdo, $encryption);
        $this->transactionRepository = new TransactionRepository($this->pdo, $encryption);
        $this->imports = new StatementImportRepository($this->pdo);

        $this->payments = new RentalPaymentService(
            new RentalPaymentRepository($this->pdo, $encryption),
            $bookingAudit,
            $journal,
            FinanceTestHelper::receivableService($this->pdo, $encryption, $receivableRepository),
            new StructuredCommunicationService($receivableRepository),
            new SepaQrCodeService(),
            new FinanceAccountService($accountRepository),
            new StatementImportStatusService($this->imports)
        );
        $this->stay = new RentalStayService(
            new RentalStayRepository($this->pdo, $encryption),
            $bookingAudit,
            new RentalPricingService(new RentalPricingRepository($this->pdo), new RentalPricingEngine(), $journal),
            new SettlementCalculator(),
            $journal,
            $this->payments
        );

        $this->assetId = (new RentalAssetRepository($this->pdo, $encryption))->create(
            'Local',
            'Local Saint-Georges',
            'local-saint-georges',
            60,
            1,
            null,
            null,
            null,
            true
        );
        $this->payments->saveSettings($this->assetId, new PaymentSettings(
            enabled: true,
            financeAccountId: $this->accountId,
            depositMode: DepositMode::FIXED,
            depositAmountCents: 25000,
            depositDueDays: 15,
            balanceDueDays: 14,
            securityDepositEnabled: true,
            securityDepositAmountCents: 15000,
            financeCategoryId: $categoryId
        ));
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    /** 668 € of rental and a 150 € deposit on one receivable, its communication returned. */
    private function bookingWithReceivable(bool $contractSent = true): array
    {
        $created = $this->bookingRepository->create(
            $this->assetId,
            'LOC-A2B3C4',
            '2027-03-12',
            '2027-03-15',
            1,
            32,
            null,
            [
                'name' => 'Jeanne Martin',
                'email' => 'jeanne@example.be',
                'phone' => null,
                'organisation' => null,
                'purpose' => null,
                'comment' => null,
            ],
            new PriceQuote(
                lines: [new PriceLine('Séjour', 1, null, 66800, PriceLine::RULE_BASE)],
                totalCents: 66800,
                nights: 3,
                persons: 32,
                quantity: 1,
                billingUnit: BillingUnit::FLAT_STAY
            ),
            null,
            null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-10 10:00:00')
        );
        $booking = $this->reload($created['id']);
        $communication = $this->payments->communicationForContract($booking, $this->settings());
        $this->assertNotNull($communication);
        if ($contractSent) {
            RentalTestHelper::sendToTheRenter($this->pdo, $booking->id, 66800, 15000);
        }
        $this->since = $this->payments->transferSince($booking);

        return [$booking, $communication];
    }

    private function reload(int $bookingId): RentalBooking
    {
        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);

        return $booking;
    }

    private function settings(): PaymentSettings
    {
        return $this->payments->settingsFor($this->assetId);
    }

    private function credit(string $date, float $amount, string $label, ?string $counterparty): int
    {
        return $this->transactionRepository->create(
            $this->accountId,
            $this->fiscalYearId,
            null,
            $date,
            $label,
            $amount,
            null,
            null,
            'import',
            null,
            $counterparty
        );
    }

    /** @return list<\Modules\Finance\Api\PaymentCandidate> */
    private function candidatesOf(RentalBooking $booking): array
    {
        return $this->payments->paymentCandidates($this->reload($booking->id), 56800, null, $this->since, 7);
    }

    /** @return array<string, mixed> */
    private function moneyOf(RentalBooking $booking): array
    {
        return $this->payments->statusFor($this->reload($booking->id), $this->settings());
    }

    private function balanceReceived(RentalBooking $booking): bool
    {
        $evidence = MilestoneEvidence::collect($this->reload($booking->id), null, $this->moneyOf($booking), null, null);

        return $evidence->done[BookingMilestones::BALANCE_RECEIVED] ?? false;
    }

    // ── Reconcile, then detach ──────────────────────────────────────────

    public function testTheInsurersTransferPaysTheBalanceAndDetachingPutsItBack(): void
    {
        [$booking, $communication] = $this->bookingWithReceivable();
        $this->credit('2027-02-01', 250.00, 'Acompte ' . $communication, 'Jeanne Martin');
        $insurer = $this->credit('2027-03-14', 568.00, 'Sinistre 2027/118', 'ÉTHIAS SA');
        // Not candidates: another amount, and the same amount from somebody else.
        $this->credit('2027-03-14', 568.01, 'Presque', 'ETHIAS SA');
        $other = $this->credit('2027-03-15', 568.00, 'Cotisation', 'J. LAMBERT');

        $this->assertSame(56800, $this->moneyOf($booking)['remaining_cents']);
        $this->assertFalse($this->balanceReceived($booking));

        // The name typed does not narrow the list (issue #1930): both
        // credits of that amount are offered, and the name of one only when
        // it concords with what was typed. The bank's text is never carried.
        $candidates = $this->payments->paymentCandidates(
            $this->reload($booking->id),
            56800,
            'ethias',
            $this->since,
            7
        );
        $this->assertSame(
            [[$insurer, 'ÉTHIAS SA'], [$other, null]],
            array_map(static fn($c) => [$c->transactionId, $c->counterpartyName], $candidates)
        );
        $this->assertCount(2, $this->candidatesOf($booking));

        $this->payments->reconcilePayment($this->reload($booking->id), $insurer, 56800, $this->since, 7, 1);

        $status = $this->moneyOf($booking);
        $this->assertSame(0, $status['remaining_cents']);
        $this->assertTrue($status['fully_paid']);
        $this->assertTrue($this->balanceReceived($booking));
        $movements = $this->payments->movementsFor($this->reload($booking->id));
        $this->assertCount(2, $movements);
        $manual = $movements[1];
        $this->assertSame($insurer, $manual->transactionId);
        $this->assertFalse($manual->automatic);
        $this->assertSame(7, $manual->reconciledBy);
        $this->assertNotNull($manual->reconciledAt);
        $this->assertTrue(RentalPaymentService::canDetach($manual, null));
        $this->assertFalse(RentalPaymentService::canDetach($movements[0], null));
        // The booking is paid in full: the account can no longer be searched
        // from it (issue #1930), whatever the amount.
        try {
            $this->candidatesOf($booking);
            $this->fail('a booking that expects nothing more was searched');
        } catch (RentalException $e) {
            $this->assertStringContainsString("n'attend plus d'argent", $e->getMessage());
        }

        $this->payments->detachPayment($this->reload($booking->id), $insurer, null, 1);

        $this->assertSame(56800, $this->moneyOf($booking)['remaining_cents']);
        $this->assertFalse($this->balanceReceived($booking));
        $this->assertCount(1, $this->payments->movementsFor($this->reload($booking->id)));
        $this->assertCount(2, $this->candidatesOf($booking));
        // Twice is refused, and changes nothing.
        try {
            $this->payments->detachPayment($this->reload($booking->id), $insurer, null, 1);
            $this->fail('A transfer is detached once.');
        } catch (RentalException) {
        }
        $this->assertSame(56800, $this->moneyOf($booking)['remaining_cents']);
        $this->assertSame(2, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM entity_changes WHERE field_key = '" . BookingAudit::PAYMENT_RECORDED . "'"
        )->fetchColumn());
    }

    public function testACreditBeforeTheSearchStartsIsNoCandidate(): void
    {
        [$booking] = $this->bookingWithReceivable();
        $early = $this->credit('2027-01-05', 568.00, 'Avant la demande', 'ETHIAS SA');

        $this->assertSame([], $this->candidatesOf($booking));

        $this->expectException(RentalException::class);
        $this->payments->reconcilePayment($this->reload($booking->id), $early, 56800, $this->since, 7);
    }

    /**
     * A search Finance cannot answer — its movements unreadable — says to
     * try again, in French and without Finance's internals, and journals
     * no search that did not happen.
     */
    public function testASearchFinanceCannotAnswerSaysToTryAgainAndJournalsNothing(): void
    {
        [$booking] = $this->bookingWithReceivable();
        $this->pdo->exec('DROP TABLE finance_transactions');

        try {
            $this->candidatesOf($booking);
            $this->fail('a search that could not run returned candidates');
        } catch (RentalException $e) {
            $this->assertSame("La recherche n'a pas abouti — rechargez la page et réessayez.", $e->getMessage());
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }

        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'rental_transfer_searched'"
        )->fetchColumn());
    }

    /**
     * A detach Finance cannot write — the allocation's delete refused —
     * says to reload and try again, without Finance's internals, and the
     * money, the movements and the booking's history stay as they were.
     */
    public function testADetachFinanceCannotWriteSaysToTryAgainAndMovesNothing(): void
    {
        [$booking, $communication] = $this->bookingWithReceivable();
        $this->credit('2027-02-01', 250.00, 'Acompte ' . $communication, 'Jeanne Martin');
        $insurer = $this->credit('2027-03-14', 568.00, 'Sinistre 2027/118', 'ETHIAS SA');
        $this->payments->reconcilePayment($this->reload($booking->id), $insurer, 56800, $this->since, 7, 1);
        $history = (int) $this->pdo->query('SELECT COUNT(*) FROM entity_changes')->fetchColumn();
        $this->pdo->exec(
            "CREATE TRIGGER refuse_detach BEFORE DELETE ON finance_receivable_allocations
             BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );

        try {
            $this->payments->detachPayment($this->reload($booking->id), $insurer, null, 1);
            $this->fail('a detach Finance refused was reported as done');
        } catch (RentalException $e) {
            $this->assertSame(
                "Ce virement n'a pas pu être détaché — rechargez la page et réessayez.",
                $e->getMessage()
            );
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }

        $this->assertSame(0, $this->moneyOf($booking)['remaining_cents']);
        $this->assertCount(2, $this->payments->movementsFor($this->reload($booking->id)));
        $this->assertSame($history, (int) $this->pdo->query('SELECT COUNT(*) FROM entity_changes')->fetchColumn());
    }

    // ── Beyond what is due (issue #1930), then a settlement (Q11) ───────

    /**
     * Issue #1930: a booking paid in full answers neither the search nor the
     * attachment, so another family's 1 000 € cannot be taken for it —
     * and a transfer of more than a euro above what is still expected is a
     * treasurer's too.
     */
    public function testATransferBeyondWhatIsExpectedIsRefusedWhateverTheFormSays(): void
    {
        [$booking, $communication] = $this->bookingWithReceivable();
        $this->credit('2027-02-01', 250.00, 'Acompte ' . $communication, 'Jeanne Martin');
        $tooMuch = $this->credit('2027-03-20', 569.01, 'Sinistre 2027/118', 'ETHIAS SA');

        try {
            $this->payments->reconcilePayment($this->reload($booking->id), $tooMuch, 56901, $this->since, 7);
            $this->fail('a transfer beyond the tolerance was attached');
        } catch (RentalException $e) {
            $this->assertStringContainsString(
                'dépasse ce que cette réservation attend encore (568,00 €)',
                $e->getMessage()
            );
        }
        $this->assertSame(56800, $this->moneyOf($booking)['remaining_cents']);

        $this->credit('2027-02-02', 568.00, 'Solde ' . $communication, 'Jeanne Martin');
        $other = $this->credit('2027-03-21', 1000.00, 'Cotisation', 'MARTIN PAUL');
        foreach ([
            fn () => $this->payments->paymentCandidates($this->reload($booking->id), 100000, null, $this->since, 7),
            fn () => $this->payments->reconcilePayment($this->reload($booking->id), $other, 100000, $this->since, 7),
        ] as $call) {
            try {
                $call();
                $this->fail('a booking paid in full was searched or attached to');
            } catch (RentalException $e) {
                $this->assertStringContainsString("n'attend plus d'argent", $e->getMessage());
            }
        }
        $this->assertSame(0, $this->moneyOf($booking)['overpaid_cents']);
    }

    public function testATransferAttachedWithinWhatIsExpectedIsKeptByAValidatedSettlement(): void
    {
        [$booking, $communication] = $this->bookingWithReceivable();
        $this->credit('2027-02-01', 250.00, 'Acompte ' . $communication, 'Jeanne Martin');
        $insurer = $this->credit('2027-03-20', 568.00, 'Sinistre 2027/118', 'ETHIAS SA');

        $this->payments->reconcilePayment($this->reload($booking->id), $insurer, 56800, $this->since, 7);

        $status = $this->moneyOf($booking);
        $this->assertSame(81800, $status['received_cents']);
        $this->assertSame(0, $status['overpaid_cents']);

        // The damage it paid, charged and settled.
        $incident = $this->stay->reportIncident($this->reload($booking->id), 'Châssis brisé', 100000, [], 1);
        $this->stay->decideIncident($this->reload($booking->id), $incident, IncidentDecision::CHARGE, 100000, 1);
        $settlement = $this->stay->recordSettlement($this->reload($booking->id), $this->assetId, null, [], 1);
        // The reconciliation is dated before the validation, as in life.
        $this->pdo->exec("UPDATE finance_receivable_allocations SET created_at = '2026-01-05 09:00:00'
            WHERE transaction_id = {$insurer}");
        $this->stay->validateSettlement($this->reload($booking->id), $settlement->id, 1);

        $validated = $this->stay->latestSettlement($booking->id);
        $this->assertNotNull($validated?->validatedAt);
        $manual = $this->payments->movementsFor($this->reload($booking->id))[1];
        $this->assertFalse(RentalPaymentService::canDetach($manual, $validated->validatedAt));

        try {
            $this->payments->detachPayment($this->reload($booking->id), $insurer, $validated->validatedAt, 1);
            $this->fail('A transfer a validated settlement counted stays attached.');
        } catch (RentalException $e) {
            $this->assertStringContainsString('tient compte de ce virement', $e->getMessage());
        }
        $this->assertSame(81800, $this->moneyOf($booking)['received_cents']);
    }

    // ── How far the account is known ────────────────────────────────────

    public function testTheLastImportOfTheAssetsAccountIsRead(): void
    {
        $this->assertNull($this->payments->lastStatementImportedAt($this->settings()));

        $this->imports->create($this->accountId, 'belfius', 'extrait.csv', 3, 3, 0, null, '2027-03-21 18:30:00');

        $this->assertSame(
            '2027-03-21 18:30:00',
            $this->payments->lastStatementImportedAt($this->settings())?->format('Y-m-d H:i:s')
        );
    }

    // ── What the renter was told (issue #2037) ──────────────────────────

    /** @return list<string> why the search, then the attachment, of $amount were refused */
    private function refusals(RentalBooking $booking, int $credit, int $amountCents): array
    {
        $said = [];
        foreach ([
            fn () => $this->payments->paymentCandidates($this->reload($booking->id), $amountCents, null, $this->since, 7),
            fn () => $this->payments->reconcilePayment($this->reload($booking->id), $credit, $amountCents, $this->since, 7),
        ] as $call) {
            try {
                $call();
                $this->fail('a transfer the renter was never told about was searched or attached');
            } catch (RentalException $e) {
                $said[] = $e->getMessage();
            }
        }

        return $said;
    }

    public function testBeforeAnyDocumentIsSentOnlyATreasurerSearchesOrAttaches(): void
    {
        [$booking] = $this->bookingWithReceivable(false);
        $credit = $this->credit('2027-02-01', 250.00, 'Camp', 'Jeanne Martin');
        // Generated, never sent: the renter was told nothing.
        $this->pdo->prepare(
            "INSERT INTO rental_documents (booking_id, file_id, document_type, generated_snapshot)
             VALUES (?, 1, 'contract', ?)"
        )->execute([$booking->id, '{"prix_total":"668,00 €"}']);

        foreach ($this->refusals($booking, $credit, 25000) as $message) {
            $this->assertStringContainsString("Aucun contrat ni facture n'a encore été envoyé", $message);
            $this->assertStringContainsString('trésorier', $message);
        }

        $this->assertCount(1, $this->payments->paymentCandidates(
            $this->reload($booking->id),
            25000,
            null,
            $this->since,
            7,
            \Core\Security\Role::ADMIN
        ));
        $this->payments->reconcilePayment(
            $this->reload($booking->id),
            $credit,
            25000,
            $this->since,
            7,
            null,
            \Core\Security\Role::ADMIN
        );
        $this->assertSame(25000, $this->moneyOf($booking)['received_cents']);
    }

    /** The audit's own replay: raising the price opened the account's large transfers. */
    public function testRaisingThePriceWithoutSendingADocumentOpensNothing(): void
    {
        [$booking] = $this->bookingWithReceivable();
        $subsidy = $this->credit('2027-02-03', 2500.00, 'Subside', 'COMMUNE DE NAMUR');
        $this->assertStringContainsString('dépasse', $this->refusals($booking, $subsidy, 250000)[0]);

        $this->payments->updateRentalAmount($this->reload($booking->id), $this->settings(), 1000000);
        $this->assertSame(1015000, $this->moneyOf($booking)['remaining_cents']);

        foreach ($this->refusals($booking, $subsidy, 250000) as $message) {
            $this->assertStringContainsString('selon le dernier document envoyé au locataire (818,00 €)', $message);
        }

        // Sent, the new price counts.
        RentalTestHelper::sendToTheRenter($this->pdo, $booking->id, 1000000, 15000, '2027-01-12 09:00:00');
        $this->assertCount(1, $this->payments->paymentCandidates(
            $this->reload($booking->id),
            250000,
            null,
            $this->since,
            7
        ));
    }

    public function testWhatWasReceivedIsTakenOffWhatTheRenterWasTold(): void
    {
        [$booking, $communication] = $this->bookingWithReceivable();
        $this->payments->updateRentalAmount($this->reload($booking->id), $this->settings(), 1000000);
        $this->credit('2027-02-01', 250.00, 'Acompte ' . $communication, 'Jeanne Martin');
        $more = $this->credit('2027-02-02', 600.00, 'Autre', 'MARTIN PAUL');
        $this->assertStringContainsString('(568,00 €)', $this->refusals($booking, $more, 60000)[0]);

        // Within a euro of what is left: only what is left is attached.
        $rest = $this->credit('2027-02-04', 568.50, 'Solde', 'Jeanne Martin');
        $this->payments->reconcilePayment($this->reload($booking->id), $rest, 56850, $this->since, 7);
        $this->assertSame(81800, $this->moneyOf($booking)['received_cents']);

        $this->assertStringContainsString('est déjà reçu', $this->refusals($booking, $more, 60000)[1]);
    }

    /** The damage a settlement charges counts once the renter was billed it. */
    public function testAnIncidentCountsOnceItWasBilledToTheRenter(): void
    {
        [$booking, $communication] = $this->bookingWithReceivable();
        $this->credit('2027-02-01', 818.00, 'Tout ' . $communication, 'Jeanne Martin');
        $this->assertSame(0, $this->moneyOf($booking)['remaining_cents']);
        $this->payments->settleAmount($this->reload($booking->id), 166800);
        $insurer = $this->credit('2027-03-20', 850.00, 'Sinistre', 'ETHIAS SA');
        $this->assertStringContainsString('est déjà reçu', $this->refusals($booking, $insurer, 85000)[0]);

        $this->pdo->prepare(
            "INSERT INTO rental_documents
                (booking_id, file_id, document_type, generated_snapshot, sent_at, settlement_id, billed_kept_cents)
             VALUES (?, 1, 'supplementary_invoice', '{\"prix_total\":\"668,00 €\"}', '2027-03-19 10:00:00', 1, 166800)"
        )->execute([$booking->id]);

        $this->assertSame(166800, $this->payments->announcedCents($this->reload($booking->id)));
        $this->payments->reconcilePayment($this->reload($booking->id), $insurer, 85000, $this->since, 7);
        $this->assertSame(0, $this->moneyOf($booking)['remaining_cents']);
    }

    /** A replacement contract says what the booking costs once it is applied, not before nor once cancelled. */
    public function testAReplacementContractCountsOnceItsModificationIsApplied(): void
    {
        [$booking] = $this->bookingWithReceivable();
        $contract = RentalTestHelper::sendToTheRenter($this->pdo, $booking->id, 1000000, 15000);
        $this->pdo->prepare('UPDATE rental_documents SET modification_id = 77 WHERE id = ?')->execute([$contract]);
        $announced = fn (): ?int => $this->payments->announcedCents($this->reload($booking->id));
        $this->pdo->prepare(
            "INSERT INTO rental_booking_modifications
                (id, booking_id, status, arrival_date, departure_date, previous_arrival_date, previous_departure_date)
             VALUES (77, ?, 'sent', '2027-03-12', '2027-03-15', '2027-03-12', '2027-03-15')"
        )->execute([$booking->id]);

        $this->assertSame(81800, $announced());
        $this->pdo->exec("UPDATE rental_booking_modifications SET status = 'cancelled'");
        $this->assertSame(81800, $announced());
        $this->pdo->exec("UPDATE rental_booking_modifications SET status = 'applied'");
        $this->assertSame(1015000, $announced());
    }

    public function testADocumentWhosePriceCannotBeReadAnnouncesNothing(): void
    {
        [$booking] = $this->bookingWithReceivable(false);
        $this->pdo->prepare(
            "INSERT INTO rental_documents (booking_id, file_id, document_type, generated_snapshot, sent_at)
             VALUES (?, 1, 'contract', '{\"prix_total\":\"à convenir\"}', '2027-01-10 12:00:00')"
        )->execute([$booking->id]);

        $this->assertNull($this->payments->announcedCents($this->reload($booking->id)));
    }

    /** The last SENT, not the last generated: a document sent later says what the renter owes now. */
    public function testTheLastDocumentSentCountsWhateverTheOrderTheyWereGeneratedIn(): void
    {
        [$booking] = $this->bookingWithReceivable(false);
        RentalTestHelper::sendToTheRenter($this->pdo, $booking->id, 10000, null, '2027-01-12 09:00:00', 'invoice');
        RentalTestHelper::sendToTheRenter($this->pdo, $booking->id, 1000000, null, '2027-01-11 09:00:00');

        $this->assertSame(10000, $this->payments->announcedCents($this->reload($booking->id)));
    }
}
