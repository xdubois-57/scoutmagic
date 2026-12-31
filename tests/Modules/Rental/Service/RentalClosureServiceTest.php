<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Modules\Rental\Stay\ReadingPhase;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\FinanceAccountService;
use Modules\Finance\Service\SepaQrCodeService;
use Modules\Finance\Service\StructuredCommunicationService;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Availability\AvailabilityCalculator;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Payment\DepositMode;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Payment\SecurityDepositStatus;
use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Pricing\PriceLine;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingCommentRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalConstraintsRepository;
use Modules\Rental\Repository\RentalModificationRepository;
use Modules\Rental\Repository\RentalPaymentRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Repository\RentalStayRepository;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalClosureService;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalOperationsService;
use Modules\Rental\Service\RentalPaymentService;
use Modules\Rental\Service\RentalPricingService;
use Modules\Rental\Service\RentalStayService;
use Modules\Rental\Stay\IncidentDecision;
use Modules\Rental\Stay\SettlementCalculator;
use Modules\Rental\Stay\SettlementLine;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * The guarded closure and « Clôturer avec un solde non recouvré » (#980,
 * CHANTIER-locations-incidents.md §2.9), against the real Finance services on SQLite — the
 * receivable that is brought down, and the payment that arrives after, are
 * Finance's own figures, not a double's.
 *
 * The running example: 668 € of rental and a 150 € deposit, 818 € paid,
 * 800 € of damage charged — the receivable is at 1 468 € and 650 € are
 * still due.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class RentalClosureServiceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalBookingRepository $bookingRepository;
    private TransactionRepository $transactionRepository;
    private RentalPaymentService $payments;
    private RentalStayService $stay;
    private RentalClosureService $closure;
    private RentalOperationsService $operations;
    private BookingAudit $bookingAudit;
    private JournalService $journal;
    private RentalPricingService $pricingService;
    private int $assetId;
    private int $accountId;
    private int $fiscalYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        FinanceTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->journal = new JournalService(new JournalRepository($this->pdo));
        $this->bookingRepository = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->bookingAudit = RentalTestHelper::bookingAudit($this->pdo, $this->encryption);

        $accountRepository = new AccountRepository($this->pdo, $this->encryption);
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
        $receivableRepository = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $this->transactionRepository = new TransactionRepository($this->pdo, $this->encryption);

        $this->pricingService = new RentalPricingService(
            new RentalPricingRepository($this->pdo),
            new RentalPricingEngine(),
            $this->journal
        );
        $this->wire(new RentalPaymentService(
            new RentalPaymentRepository($this->pdo, $this->encryption),
            $this->bookingAudit,
            $this->journal,
            FinanceTestHelper::receivableService($this->pdo, $this->encryption, $receivableRepository),
            new StructuredCommunicationService($receivableRepository),
            new SepaQrCodeService(),
            new FinanceAccountService($accountRepository)
        ));

        $this->assetId = (new RentalAssetRepository($this->pdo, $this->encryption))->create(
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

    /** The services around $payments, wired as public/index.php does. */
    private function wire(RentalPaymentService $payments): void
    {
        $this->payments = $payments;
        $stayRepository = new RentalStayRepository($this->pdo, $this->encryption);
        $this->stay = new RentalStayService(
            $stayRepository,
            $this->bookingAudit,
            $this->pricingService,
            new SettlementCalculator(),
            $this->journal,
            $payments
        );
        $this->closure = new RentalClosureService(
            $this->bookingRepository,
            $stayRepository,
            $this->stay,
            new RentalModificationRepository($this->pdo),
            $this->bookingAudit,
            $this->journal,
            $payments
        );
        $this->operations = new RentalOperationsService(
            $this->bookingRepository,
            $this->bookingAudit,
            new RentalBookingCommentRepository($this->pdo, $this->encryption),
            new RentalModificationRepository($this->pdo),
            new RentalAvailabilityService(new AvailabilityCalculator(), new RentalConstraintsRepository($this->pdo)),
            $this->pricingService,
            $this->journal,
            $payments,
            $this->stay,
            $this->closure
        );
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    /** A confirmed booking of 668 € with its receivable raised (818 € with the deposit). */
    private function confirmedBooking(): RentalBooking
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
        $this->bookingRepository->setStatus($created['id'], BookingStatus::CONFIRMED, new \DateTimeImmutable());
        $booking = $this->reload($created['id']);
        $this->payments->communicationForContract($booking, $this->settings());

        return $this->reload($booking->id);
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

    /** A transfer carrying the booking's communication, as an import records it. */
    private function pay(RentalBooking $booking, float $amount, string $date = '2027-03-05'): void
    {
        $this->transactionRepository->create(
            $this->accountId,
            $this->fiscalYearId,
            null,
            $date,
            'Virement ' . (string) $this->moneyOf($booking)['communication'],
            $amount,
            null,
            null,
            'import',
            null
        );
    }

    /** @return array<string, mixed> */
    private function moneyOf(RentalBooking $booking): array
    {
        return $this->payments->statusFor($this->reload($booking->id), $this->settings());
    }

    /** $chargedCents of damage decided, a settlement recorded — and validated unless told otherwise. */
    private function settleWithDamage(RentalBooking $booking, int $chargedCents, bool $validate = true): void
    {
        $incident = $this->stay->reportIncident($this->reload($booking->id), 'Châssis brisé', $chargedCents, [], 1);
        $this->stay->decideIncident($this->reload($booking->id), $incident, IncidentDecision::CHARGE, null, 1);
        $settlement = $this->stay->recordSettlement($this->reload($booking->id), $this->assetId, null, [], 1);
        if ($validate) {
            $this->stay->validateSettlement($this->reload($booking->id), $settlement->id, 1);
        }
    }

    /** The running example: 818 € in, 800 € of damage, 650 € still due. */
    private function bookingWithABalanceDue(): RentalBooking
    {
        $booking = $this->confirmedBooking();
        $this->pay($booking, 818.00);
        $this->settleWithDamage($booking, 80000);
        $this->assertSame(65000, $this->moneyOf($booking)['remaining_cents']);

        return $this->reload($booking->id);
    }

    private function close(RentalBooking $booking): void
    {
        $this->operations->changeStatus(
            $this->reload($booking->id),
            BookingStatus::CLOSED,
            1,
            new \DateTimeImmutable()
        );
    }

    private function assertClosingIsRefused(RentalBooking $booking, string $expected): void
    {
        try {
            $this->close($booking);
            $this->fail('the booking was closed');
        } catch (RentalException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
        }
        $this->assertSame(BookingStatus::CONFIRMED, $this->reload($booking->id)->status);
    }

    // ── The ordinary closure, guarded ───────────────────────────────────

    public function testADamageStillAssessedRefusesTheClosure(): void
    {
        $booking = $this->confirmedBooking();
        $this->pay($booking, 818.00);
        $this->stay->reportIncident($this->reload($booking->id), 'Vitre fêlée', 12000, [], 1);

        $this->assertClosingIsRefused($booking, "tranchez l'incident sur la page État des lieux");
        $this->assertFalse($this->closure->check($this->reload($booking->id))->offersUnrecovered());
    }

    public function testADepositStillHeldBeforeTheSettlementRefusesTheClosure(): void
    {
        // Everything paid and nothing settled: the deposit is in hand, and
        // what goes back is decided by the settlement.
        $booking = $this->confirmedBooking();
        $this->pay($booking, 818.00);

        $this->assertClosingIsRefused($booking, 'validez le décompte final sur la page Facture');
    }

    public function testADepositStillToGiveBackRefusesTheClosure(): void
    {
        // Settled without damage: the 150 € are owed back.
        $booking = $this->confirmedBooking();
        $this->pay($booking, 818.00);
        $settlement = $this->stay->recordSettlement($this->reload($booking->id), $this->assetId, null, [], 1);
        $this->stay->validateSettlement($this->reload($booking->id), $settlement->id, 1);

        $this->assertClosingIsRefused($booking, 'La caution reste à rendre');
    }

    public function testMoneyOwedBackWithoutADepositHeldRefusesTheClosure(): void
    {
        // No deposit on this hall, and 50 € paid twice: nothing is held,
        // and the renter is still owed 50 € once the stay is settled.
        $settings = $this->payments->settingsFor($this->assetId);
        $this->payments->saveSettings($this->assetId, new PaymentSettings(
            enabled: true,
            financeAccountId: $this->accountId,
            depositMode: DepositMode::FIXED,
            depositAmountCents: 25000,
            depositDueDays: 15,
            balanceDueDays: 14,
            securityDepositEnabled: false,
            securityDepositAmountCents: null,
            financeCategoryId: $settings->financeCategoryId
        ));
        $booking = $this->confirmedBooking();
        $this->pay($booking, 718.00);
        $settlement = $this->stay->recordSettlement($this->reload($booking->id), $this->assetId, null, [], 1);
        $this->stay->validateSettlement($this->reload($booking->id), $settlement->id, 1);
        $this->assertSame(SecurityDepositStatus::NONE, $this->moneyOf($booking)['security_deposit']['status']);
        $this->assertSame(5000, $this->moneyOf($booking)['overpaid_cents']);

        $this->assertClosingIsRefused($booking, '50,00 € sont à rembourser au locataire');
        $this->assertFalse($this->closure->check($this->reload($booking->id))->offersUnrecovered());
    }

    /**
     * Issue #2063: the refusal asks for a transfer of the part nobody has to
     * check only — the rest rests on a transfer attached by hand.
     *
     * @return iterable<string, array{int, string, ?string}>
     */
    public static function handAttachedSurpluses(): iterable
    {
        yield 'a part to check' => [
            46800,
            '100,00 € sont à rembourser au locataire : faites le virement avec la communication',
            'Par ailleurs, 100,00 € de trop-perçu reposent sur un virement rattaché à la main',
        ];
        yield 'all of it to check' => [
            61800,
            '50,00 € de trop-perçu reposent sur un virement rattaché à la main : un trésorier',
            null,
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('handAttachedSurpluses')]
    public function testASurplusRestingOnAHandAttachmentIsNotAllAskedForAsATransfer(
        int $keptCents,
        string $expected,
        ?string $alsoExpected
    ): void {
        $this->payments->saveSettings($this->assetId, new PaymentSettings(
            enabled: true,
            financeAccountId: $this->accountId,
            depositMode: DepositMode::FIXED,
            depositAmountCents: 25000,
            depositDueDays: 15,
            balanceDueDays: 14,
            securityDepositEnabled: false,
            securityDepositAmountCents: null,
            financeCategoryId: $this->settings()->financeCategoryId
        ));
        $booking = $this->confirmedBooking();
        RentalTestHelper::sendToTheRenter($this->pdo, $booking->id, 66800, 25000);
        $this->pay($booking, 568.00);
        $credit = $this->transactionRepository->create(
            $this->accountId,
            $this->fiscalYearId,
            null,
            '2027-03-06',
            'Camp',
            100.00,
            null,
            null,
            'import',
            null
        );
        $this->payments->reconcilePayment(
            $this->reload($booking->id),
            $credit,
            10000,
            new \DateTimeImmutable('2027-01-01'),
            1
        );
        $this->payments->settleAmount($this->reload($booking->id), $keptCents);

        $refusal = (string) $this->closure->check($this->reload($booking->id))->refusal;

        $this->assertStringContainsString($expected, $refusal);
        if ($alsoExpected === null) {
            $this->assertStringNotContainsString('faites le virement', $refusal);
        } else {
            $this->assertStringContainsString($alsoExpected, $refusal);
        }
        $this->assertClosingIsRefused($booking, $expected);
    }

    /**
     * The figure written off is the validated settlement's, the sentence
     * the receivable's: when the receivable was moved since, they part,
     * and nothing is offered — on the page or under the lock.
     */
    public function testAReceivableThatNoLongerMatchesTheSettlementIsNotWrittenOff(): void
    {
        $booking = $this->bookingWithABalanceDue();
        $this->payments->settleAmount($this->reload($booking->id), 140000);
        $this->assertSame(58200, $this->moneyOf($booking)['remaining_cents']);

        $check = $this->closure->check($this->reload($booking->id));
        $this->assertFalse($check->offersUnrecovered());
        $this->assertStringContainsString('582,00 € restent dus', (string) $check->refusal);
        $this->assertStringContainsString(RentalClosureService::REFUSED_RECEIVABLE_DIFFERS, (string) $check->refusal);

        $this->expectException(RentalException::class);
        $this->expectExceptionMessage(RentalClosureService::REFUSED_RECEIVABLE_DIFFERS);
        $this->closure->closeUnrecovered($this->reload($booking->id), 65000, 'Locataire injoignable', 1, new \DateTimeImmutable());
    }

    /**
     * A receivable raised above what the validated settlement kept — by a
     * modification countersigned after it — leaves money due, but nothing
     * the settlement could write off: the page says so, instead of asking
     * for a settlement that is already validated, and the action refuses
     * rather than claiming nothing is due.
     */
    public function testAReceivableRaisedAboveTheSettlementSaysSo(): void
    {
        $booking = $this->confirmedBooking();
        $this->pay($booking, 818.00);
        $this->settleWithDamage($booking, 15000);
        $this->payments->settleAmount($this->reload($booking->id), 90000);
        $this->assertSame(8200, $this->moneyOf($booking)['remaining_cents']);

        $check = $this->closure->check($this->reload($booking->id));
        $this->assertFalse($check->offersUnrecovered());
        $this->assertStringContainsString('82,00 € restent dus', (string) $check->refusal);
        $this->assertStringContainsString(RentalClosureService::REFUSED_RECEIVABLE_DIFFERS, (string) $check->refusal);
        $this->assertStringNotContainsString('validez d\'abord', (string) $check->refusal);

        $this->expectException(RentalException::class);
        $this->expectExceptionMessage(RentalClosureService::REFUSED_RECEIVABLE_DIFFERS);
        $this->closure->closeUnrecovered($this->reload($booking->id), 8200, 'Locataire injoignable', 1, new \DateTimeImmutable());
    }

    public function testAnAmountStillDuePointsToTheUnrecoveredClosure(): void
    {
        $booking = $this->bookingWithABalanceDue();

        $this->assertClosingIsRefused($booking, '650,00 € restent dus');
        $check = $this->closure->check($this->reload($booking->id));
        $this->assertStringContainsString('« Clôturer avec un solde non recouvré »', (string) $check->refusal);
        $this->assertTrue($check->offersUnrecovered());
        $this->assertSame(65000, $check->unrecoveredCents);
    }

    public function testBeforeAValidatedSettlementTheUnrecoveredClosureIsNotOffered(): void
    {
        // Nothing paid at all: 818 € due, and no settlement to write off from.
        $booking = $this->confirmedBooking();

        $check = $this->closure->check($booking);
        $this->assertFalse($check->offersUnrecovered());
        $this->assertStringContainsString('validez d\'abord le décompte final', (string) $check->refusal);

        $this->expectException(RentalException::class);
        $this->expectExceptionMessage('Validez d\'abord le décompte final');
        $this->closure->closeUnrecovered($booking, 81800, 'Locataire injoignable', 1, new \DateTimeImmutable());
    }

    public function testASettledBookingCloses(): void
    {
        // 150 € of damage on a 150 € deposit: nothing due, nothing owed back.
        $booking = $this->confirmedBooking();
        $this->pay($booking, 818.00);
        $this->settleWithDamage($booking, 15000);

        $this->assertTrue($this->closure->check($this->reload($booking->id))->isClosable());
        $this->close($booking);

        $this->assertSame(BookingStatus::CLOSED, $this->reload($booking->id)->status);
    }

    // ── Without Finances (Q19) ──────────────────────────────────────────

    public function testWithoutFinancesOnlyTheDamageAndTheDepositRecordedByHandCount(): void
    {
        $this->wire(new RentalPaymentService(
            new RentalPaymentRepository($this->pdo, $this->encryption),
            $this->bookingAudit,
            $this->journal
        ));
        $booking = $this->confirmedBooking();

        // Nothing paid that the site can see, which is not a refusal; the
        // deposit's return not recorded is.
        $this->assertClosingIsRefused($booking, "La restitution de la caution n'est pas enregistrée");

        $incident = $this->stay->reportIncident($this->reload($booking->id), 'Vitre fêlée', 12000, [], 1);
        $this->payments->recordSecurityDepositReturn(
            $this->reload($booking->id),
            15000,
            null,
            new \DateTimeImmutable('2027-03-20'),
            1,
            $this->settings()
        );
        $this->assertClosingIsRefused($booking, "Un dégât est en cours d'évaluation");

        $this->stay->decideIncident($this->reload($booking->id), $incident, IncidentDecision::WAIVE, null, 1);
        $this->assertFalse($this->closure->check($this->reload($booking->id))->offersUnrecovered());
        $this->close($booking);

        $this->assertSame(BookingStatus::CLOSED, $this->reload($booking->id)->status);
    }

    // ── « Clôturer avec un solde non recouvré » ─────────────────────────

    public function testTheReasonIsRequired(): void
    {
        $booking = $this->bookingWithABalanceDue();

        foreach (['', '   ', null] as $reason) {
            try {
                $this->closure->closeUnrecovered($booking, 65000, $reason, 1, new \DateTimeImmutable());
                $this->fail('closed without a reason');
            } catch (RentalException $e) {
                $this->assertStringContainsString('Indiquez pourquoi', $e->getMessage());
            }
        }

        $this->assertSame(BookingStatus::CONFIRMED, $this->reload($booking->id)->status);
        $this->assertCount(1, $this->stay->settlementsFor($booking->id));
        $this->assertSame(65000, $this->moneyOf($booking)['remaining_cents']);
    }

    public function testAReasonTooLongIsRefused(): void
    {
        $booking = $this->bookingWithABalanceDue();

        $this->expectException(RentalException::class);
        $this->expectExceptionMessage('500 caractères');
        $this->closure->closeUnrecovered(
            $booking,
            65000,
            str_repeat('x', RentalClosureService::REASON_MAX + 1),
            1,
            new \DateTimeImmutable()
        );
    }

    public function testTheUnrecoveredClosureWritesTheBalanceOffAndCloses(): void
    {
        $booking = $this->bookingWithABalanceDue();
        $before = $this->stay->latestSettlement($booking->id);
        $this->assertNotNull($before);

        $settlement = $this->closure->closeUnrecovered(
            $booking,
            65000,
            'Assurance refusée',
            1,
            new \DateTimeImmutable('2027-05-02 10:00')
        );

        // The receivable is brought down to what came in: nothing due,
        // nothing owed back, the deposit kept.
        $status = $this->moneyOf($booking);
        $this->assertSame(81800, $status['total_cents']);
        $this->assertSame(0, $status['remaining_cents']);
        $this->assertSame(0, $status['overpaid_cents']);
        $this->assertSame(SecurityDepositStatus::FULLY_WITHHELD, $status['security_deposit']['status']);

        // A new validated version: the last validated one's lines, plus the
        // line written off, with its date and its reason.
        $this->assertSame($before->version + 1, $settlement->version);
        $this->assertTrue($settlement->isValidated);
        $this->assertSame(
            array_map(static fn(SettlementLine $l): string => $l->label, $before->lines),
            array_map(static fn(SettlementLine $l): string => $l->label, array_slice($settlement->lines, 0, -1))
        );
        $line = $settlement->linesOfOrigin(SettlementLine::ORIGIN_UNRECOVERED)[0] ?? null;
        $this->assertNotNull($line);
        $this->assertSame('Montant non recouvré', $line->label);
        $this->assertSame(-65000, $line->amountCents);
        $this->assertSame('Le 02/05/2027', $line->detail);
        $this->assertSame($before->totalCents - 65000, $settlement->totalCents);
        $this->assertSame(81800, $settlement->keptCents());
        $this->assertSame(0, $settlement->balanceCents);
        $this->assertSame(65000, $settlement->unrecoveredCents);
        $this->assertSame('Assurance refusée', $settlement->unrecoveredReason);
        $this->assertSame('2027-05-02', $settlement->unrecoveredAt?->format('Y-m-d'));
        $this->assertSame(15000, $settlement->securityDepositWithheldCents);
        $this->assertSame(0, $settlement->securityDepositReturnCents);
        $this->assertFalse($settlement->isOutdatedFor($this->stay->incidentBasisHash($booking->id)));

        // Closed, with the history saying who, when and why.
        $this->assertSame(BookingStatus::CLOSED, $this->reload($booking->id)->status);
        $summaries = array_column($this->historyOf($booking), 'summary');
        $this->assertContains('Clôturée avec un solde non recouvré de 650,00 € : Assurance refusée', $summaries);
    }

    public function testTheReasonIsEncryptedAndNeverJournaled(): void
    {
        $booking = $this->bookingWithABalanceDue();
        $this->closure->closeUnrecovered($booking, 65000, 'Locataire injoignable', 1, new \DateTimeImmutable());

        $raw = (string) $this->pdo->query(
            'SELECT unrecovered_reason_encrypted FROM rental_settlements WHERE unrecovered_cents IS NOT NULL'
        )->fetchColumn();
        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString('injoignable', $raw);

        $journal = (string) json_encode($this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC));
        $this->assertStringContainsString('rental_booking_closed_unrecovered', $journal);
        $this->assertStringNotContainsString('injoignable', $journal);
        $this->assertStringNotContainsString('Jeanne', $journal);
    }

    // ── A debt written off, then paid (issue #2216, part B) ─────────────

    /** The running example closed on its 650 € written off. */
    private function closedOnAnAbandonedDebt(): RentalBooking
    {
        $booking = $this->bookingWithABalanceDue();
        $this->closure->closeUnrecovered($booking, 65000, 'Locataire injoignable', 1, new \DateTimeImmutable());

        return $this->reload($booking->id);
    }

    /** @return array{due: int, overpaid: int} what Finance itself reads */
    private function financeStanding(RentalBooking $booking): array
    {
        $stmt = $this->pdo->prepare('SELECT rental_receivable_id FROM rental_bookings WHERE id = ?');
        $stmt->execute([$booking->id]);
        $receivableId = (int) $stmt->fetchColumn();
        $standing = FinanceTestHelper::receivableService(
            $this->pdo,
            $this->encryption,
            new ExpectedReceivableRepository($this->pdo, $this->encryption)
        )->getReceivableStanding(RentalPaymentService::SOURCE_MODULE, $receivableId);
        $this->assertNotNull($standing);

        return ['due' => $standing->amountDueCents, 'overpaid' => $standing->amountOverpaidCents];
    }

    public function testAPaymentWithinTheAbandonedDebtPaysItAndIsNeverOwedBack(): void
    {
        $booking = $this->closedOnAnAbandonedDebt();
        $this->pay($booking, 100.00, '2027-06-01');

        // The renter's page is right at once, before the daily pass.
        $status = $this->moneyOf($booking);
        $this->assertSame(0, $status['overpaid_cents']);
        $this->assertSame(0, $status['remaining_cents']);
        $this->assertSame(65000, $status['abandoned_debt_cents']);
        $this->assertSame(10000, $status['abandoned_debt_paid_cents']);
        $instructions = $this->payments->paymentInstructions($this->reload($booking->id), $this->settings());
        $this->assertNotNull($instructions);
        $this->assertSame(0, $instructions['amount_cents']);
        $this->assertSame(0, $instructions['announced_overpaid_cents']);
        $this->assertSame(SecurityDepositStatus::FULLY_WITHHELD, $status['security_deposit']['status']);

        // The daily pass raises the same receivable: Finance stops offering
        // the 100 € to the treasurer.
        $this->assertSame(10000, $this->financeStanding($booking)['overpaid']);
        $this->assertSame(1, $this->payments->collectAbandonedDebtsPaidLate());
        $this->assertSame(['due' => 91800, 'overpaid' => 0], $this->financeStanding($booking));
        $this->assertSame(0, $this->moneyOf($booking)['overpaid_cents']);
        $this->assertSame(10000, $this->moneyOf($booking)['abandoned_debt_paid_cents']);

        // Idempotent; the booking stays closed, its closing settlement as it was.
        $this->assertSame(0, $this->payments->collectAbandonedDebtsPaidLate());
        $this->assertSame(BookingStatus::CLOSED, $this->reload($booking->id)->status);
        $closing = $this->stay->latestSettlement($booking->id);
        $this->assertNotNull($closing);
        $this->assertSame(65000, $closing->unrecoveredCents);
        $this->assertSame('Locataire injoignable', $closing->unrecoveredReason);
        $this->assertContains(
            'Dette abandonnée payée après la clôture : 100,00 €',
            array_column($this->historyOf($booking), 'summary')
        );
    }

    public function testOnlyWhatGoesBeyondTheAbandonedDebtIsOwedBack(): void
    {
        $booking = $this->closedOnAnAbandonedDebt();
        $this->pay($booking, 700.00, '2027-06-01');

        $status = $this->moneyOf($booking);
        $this->assertSame(5000, $status['overpaid_cents']);
        $this->assertSame(65000, $status['abandoned_debt_paid_cents']);
        $instructions = $this->payments->paymentInstructions($this->reload($booking->id), $this->settings());
        $this->assertNotNull($instructions);
        $this->assertSame(5000, $instructions['announced_overpaid_cents']);

        $this->payments->collectAbandonedDebtsPaidLate();
        $this->assertSame(['due' => 146800, 'overpaid' => 5000], $this->financeStanding($booking));
        $this->assertSame(5000, $this->moneyOf($booking)['overpaid_cents']);

        // A second payment after the pass: the debt is paid, all of it goes back.
        $this->pay($booking, 20.00, '2027-06-10');
        $this->assertSame(7000, $this->moneyOf($booking)['overpaid_cents']);
        $this->assertSame(0, $this->payments->collectAbandonedDebtsPaidLate());
    }

    public function testADebtPaidInTwoGoesRaisesTheReceivableTwice(): void
    {
        $booking = $this->closedOnAnAbandonedDebt();
        $this->pay($booking, 100.00, '2027-06-01');
        $this->payments->collectAbandonedDebtsPaidLate();
        $this->pay($booking, 200.00, '2027-06-08');

        $this->assertSame(0, $this->moneyOf($booking)['overpaid_cents']);
        $this->assertSame(30000, $this->moneyOf($booking)['abandoned_debt_paid_cents']);
        $this->assertSame(1, $this->payments->collectAbandonedDebtsPaidLate());
        $this->assertSame(['due' => 111800, 'overpaid' => 0], $this->financeStanding($booking));
    }

    public function testAPaymentTakenAwayBringsTheReceivableBackDown(): void
    {
        $booking = $this->closedOnAnAbandonedDebt();
        $this->pay($booking, 100.00, '2027-06-01');
        $this->payments->collectAbandonedDebtsPaidLate();
        $this->assertSame(91800, $this->financeStanding($booking)['due']);

        // The transfer leaves the account (a statement re-imported without
        // it): the next pass takes the receivable back to what was kept.
        $late = (int) $this->pdo->query('SELECT MAX(id) FROM finance_transactions')->fetchColumn();
        $this->pdo->prepare('DELETE FROM finance_receivable_allocations WHERE transaction_id = ?')->execute([$late]);
        $this->pdo->prepare('DELETE FROM finance_transactions WHERE id = ?')->execute([$late]);
        $this->assertSame(1, $this->payments->collectAbandonedDebtsPaidLate());
        $this->assertSame(['due' => 81800, 'overpaid' => 0], $this->financeStanding($booking));
        $this->assertSame(0, $this->moneyOf($booking)['remaining_cents']);
        $this->assertContains(
            'Versement retiré : dette abandonnée payée après la clôture ramenée à 0,00 €',
            array_column($this->historyOf($booking), 'summary')
        );
        $this->assertSame(0, $this->payments->collectAbandonedDebtsPaidLate());
    }

    public function testARefundIsOfferedOnlyOnTheSurplusTheDebtLeaves(): void
    {
        $booking = $this->closedOnAnAbandonedDebt();
        $this->pay($booking, 100.00, '2027-06-01');
        $this->assertSame(10000, $this->financeStanding($booking)['overpaid']);

        // Before the daily pass: looking for a refund collects the debt first.
        $this->assertSame(
            [],
            $this->payments->refundCandidates($this->reload($booking->id), new \DateTimeImmutable('2027-06-01'))
        );
        $this->assertSame(['due' => 91800, 'overpaid' => 0], $this->financeStanding($booking));
    }

    public function testABookingThatCannotBeReadNeverStopsThePassForTheOthers(): void
    {
        $first = $this->closedOnAnAbandonedDebt();
        $this->pay($first, 100.00, '2027-06-01');
        $this->pdo->prepare(
            "UPDATE finance_expected_receivables SET label_encrypted = 'illisible'
             WHERE id = (SELECT rental_receivable_id FROM rental_bookings WHERE id = ?)"
        )->execute([$first->id]);

        $this->assertSame(0, $this->payments->collectAbandonedDebtsPaidLate());
        $journal = (string) json_encode($this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC));
        $this->assertStringContainsString('rental_abandoned_debt_not_collected', $journal);
    }

    public function testASecurityDepositNeverPaidIsNotReceivedByAPaymentOfTheDebt(): void
    {
        // 250 € in, then 1 000 € of damage: 1 718 € kept, 1 468 € written off.
        $booking = $this->confirmedBooking();
        $this->pay($booking, 250.00);
        $this->settleWithDamage($booking, 100000);
        $due = $this->moneyOf($booking)['remaining_cents'];
        $this->closure->closeUnrecovered($this->reload($booking->id), $due, 'Assurance refusée', 1, new \DateTimeImmutable());
        $before = $this->moneyOf($booking)['security_deposit']['status'];

        $this->pay($booking, 900.00, '2027-06-01');

        $status = $this->moneyOf($booking);
        $this->assertSame(0, $status['overpaid_cents']);
        $this->assertSame($before, $status['security_deposit']['status']);
        $this->assertNotSame(SecurityDepositStatus::RECEIVED, $status['security_deposit']['status']);
    }

    public function testAnOrdinaryOverpaymentWithoutAnAbandonedDebtIsStillOwedBack(): void
    {
        $booking = $this->confirmedBooking();
        $this->pay($booking, 850.00);

        $status = $this->moneyOf($booking);
        $this->assertSame(3200, $status['overpaid_cents']);
        $this->assertSame(0, $status['abandoned_debt_cents']);
        $this->assertSame(0, $this->payments->collectAbandonedDebtsPaidLate());
    }

    public function testAnAmountThatMovedSinceTheDialogIsRefused(): void
    {
        // 50 € arrived while the dialog was open: 600 € are due, not 650 €.
        $booking = $this->bookingWithABalanceDue();
        $this->pay($booking, 50.00, '2027-05-01');

        try {
            $this->closure->closeUnrecovered($booking, 65000, 'Assurance refusée', 1, new \DateTimeImmutable());
            $this->fail('closed on a figure that moved');
        } catch (RentalException $e) {
            $this->assertStringContainsString('600,00 €, et non de 650,00 €', $e->getMessage());
        }

        $this->assertSame(BookingStatus::CONFIRMED, $this->reload($booking->id)->status);
        $this->assertCount(1, $this->stay->settlementsFor($booking->id));
        $this->assertSame(146800, $this->moneyOf($booking)['total_cents']);
    }

    public function testASecondSubmitIsRefused(): void
    {
        $booking = $this->bookingWithABalanceDue();
        $this->closure->closeUnrecovered($booking, 65000, 'Assurance refusée', 1, new \DateTimeImmutable());

        try {
            $this->closure->closeUnrecovered($booking, 65000, 'Assurance refusée', 1, new \DateTimeImmutable());
            $this->fail('closed twice');
        } catch (RentalException $e) {
            $this->assertStringContainsString('déjà « Clôturée »', $e->getMessage());
        }

        $this->assertCount(2, $this->stay->settlementsFor($booking->id));
    }

    public function testADamageAssessedRefusesTheUnrecoveredClosureToo(): void
    {
        $booking = $this->bookingWithABalanceDue();
        $this->stay->reportIncident($this->reload($booking->id), 'Volet arraché', 5000, [], 1);

        $this->assertFalse($this->closure->check($this->reload($booking->id))->offersUnrecovered());
        $this->expectException(RentalException::class);
        $this->expectExceptionMessage("Un dégât est en cours d'évaluation");
        $this->closure->closeUnrecovered($booking, 65000, 'Assurance refusée', 1, new \DateTimeImmutable());
    }

    public function testASettlementOutdatedByADecisionIsNotWrittenOff(): void
    {
        // A damage decided after the validation: the validated version does
        // not carry it, and writing off from it would forget it.
        $booking = $this->bookingWithABalanceDue();
        $incident = $this->stay->reportIncident($this->reload($booking->id), 'Volet arraché', 5000, [], 1);
        $this->stay->decideIncident($this->reload($booking->id), $incident, IncidentDecision::CHARGE, null, 1);

        $check = $this->closure->check($this->reload($booking->id));
        $this->assertFalse($check->offersUnrecovered());
        // A version is validated: the page says it is outdated, never to
        // validate one first.
        $this->assertStringContainsString(RentalClosureService::REFUSED_SETTLEMENT_OUTDATED, (string) $check->refusal);
        $this->assertStringNotContainsString('validez d\'abord', (string) $check->refusal);
        $this->expectException(RentalException::class);
        $this->expectExceptionMessage(RentalClosureService::REFUSED_SETTLEMENT_OUTDATED);
        $this->closure->closeUnrecovered($booking, 65000, 'Assurance refusée', 1, new \DateTimeImmutable());
    }

    public function testNothingDueIsNotWrittenOff(): void
    {
        $booking = $this->confirmedBooking();
        $this->pay($booking, 818.00);
        $this->settleWithDamage($booking, 15000);

        $this->assertNull($this->closure->check($this->reload($booking->id))->unrecoveredCents);
        $this->expectException(RentalException::class);
        $this->expectExceptionMessage('Rien ne reste dû');
        $this->closure->closeUnrecovered($booking, 0, 'Assurance refusée', 1, new \DateTimeImmutable());
    }

    /** @return list<array<string, mixed>> */
    private function historyOf(RentalBooking $booking): array
    {
        $audit = new \Core\Audit\AuditService(new \Core\Audit\AuditRepository($this->pdo, $this->encryption));

        return array_map(
            static fn($entry): array => ['summary' => $entry->summary, 'to' => $entry->toValue],
            $audit->page(BookingAudit::ENTITY_TYPE, $booking->id, 1, 50)->entries
        );
    }

    // ── No cancellation once the stay is under way (issue #2140) ────────

    private function cancel(RentalBooking $booking, string $when): void
    {
        $this->operations->changeStatus(
            $this->reload($booking->id),
            BookingStatus::CANCELLED,
            1,
            new \DateTimeImmutable($when, new \DateTimeZone('Europe/Brussels'))
        );
    }

    private function assertCancellingIsRefused(RentalBooking $booking, string $when, string $expected): void
    {
        try {
            $this->cancel($booking, $when);
            $this->fail('the booking was cancelled');
        } catch (RentalException $e) {
            $this->assertSame($expected, $e->getMessage());
        }
        $this->assertSame(BookingStatus::CONFIRMED, $this->reload($booking->id)->status);
    }

    public function testTheDepartureDayStillAllowsTheCancellation(): void
    {
        $booking = $this->confirmedBooking();

        $this->cancel($booking, '2027-03-15 23:30:00');

        $this->assertSame(BookingStatus::CANCELLED, $this->reload($booking->id)->status);
    }

    public function testTheDayAfterTheDepartureRefusesTheCancellationInBelgianTime(): void
    {
        $booking = $this->confirmedBooking();

        // 23:30 UTC on the departure day is already the next day in Belgium.
        try {
            $this->operations->changeStatus(
                $booking,
                BookingStatus::CANCELLED,
                1,
                new \DateTimeImmutable('2027-03-15 23:30:00', new \DateTimeZone('UTC'))
            );
            $this->fail('the booking was cancelled');
        } catch (RentalException $e) {
            $this->assertSame(RentalClosureService::REFUSED_CANCEL_STAY_OVER, $e->getMessage());
        }
        $this->assertSame(BookingStatus::CONFIRMED, $this->reload($booking->id)->status);
    }

    public function testASignedArrivalInventoryRefusesTheCancellation(): void
    {
        $booking = $this->confirmedBooking();
        (new RentalStayRepository($this->pdo, $this->encryption))->recordInventoryValidation(
            $booking->id,
            ReadingPhase::ARRIVAL,
            new \DateTimeImmutable('2027-03-12 10:00:00'),
            1
        );

        $this->assertCancellingIsRefused(
            $booking,
            '2027-03-12 12:00:00',
            RentalClosureService::REFUSED_CANCEL_ARRIVAL_SIGNED
        );
    }

    public function testAValidatedSettlementRefusesTheCancellationAndTheDebtStays(): void
    {
        $booking = $this->bookingWithABalanceDue();

        $this->assertCancellingIsRefused(
            $booking,
            '2027-03-10 10:00:00',
            RentalClosureService::REFUSED_CANCEL_SETTLED
        );
        $this->assertSame(65000, $this->moneyOf($booking)['remaining_cents']);
    }

    public function testASettlementCannotBeValidatedOnceTheBookingWasCancelled(): void
    {
        $confirmed = $this->confirmedBooking();
        $settlement = $this->stay->recordSettlement($this->reload($confirmed->id), $this->assetId, null, [], 1);
        // The page the manager validates from still shows it confirmed.
        $this->cancel($confirmed, '2027-03-10 10:00:00');

        try {
            $this->stay->validateSettlement($confirmed, $settlement->id, 1);
            $this->fail('the settlement was validated');
        } catch (RentalException $e) {
            $this->assertStringContainsString('a changé entre-temps', $e->getMessage());
        }
        $this->assertNull($this->stay->latestValidatedSettlement($confirmed->id));
    }

    public function testAnOtherStateIsNotJudged(): void
    {
        $booking = $this->confirmedBooking();
        $this->bookingRepository->setStatus($booking->id, BookingStatus::RECEIVED, new \DateTimeImmutable());

        $this->assertNull($this->closure->whyNotCancellable(
            $this->reload($booking->id),
            new \DateTimeImmutable('2028-01-01')
        ));
    }
}
