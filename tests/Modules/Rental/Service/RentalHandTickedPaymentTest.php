<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\FinanceAccountService;
use Modules\Finance\Service\SepaQrCodeService;
use Modules\Finance\Service\StructuredCommunicationService;
use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Payment\DepositMode;
use Modules\Rental\Payment\HandTickedPayments;
use Modules\Rental\Payment\InvoiceBalance;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Pricing\PriceLine;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalMilestoneMarkRepository;
use Modules\Rental\Repository\RentalPaymentRepository;
use Modules\Rental\Service\RentalJourneyService;
use Modules\Rental\Service\RentalMilestoneMarkService;
use Modules\Rental\Service\RentalPaymentService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * A payment step ticked by hand is deducted from what the renter is asked
 * (issue #2216, part A) — the acceptance table's rows, against the real
 * Finance services: 668 € of rental, 150 € of security deposit, 250 € of
 * deposit, so 818 € in all.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RentalHandTickedPaymentTest extends TestCase
{
    private \PDO $pdo;
    private RentalBookingRepository $bookingRepository;
    private TransactionRepository $transactionRepository;
    private RentalPaymentService $payments;
    private RentalMilestoneMarkService $marks;
    private int $assetId;
    private int $accountId;
    private int $fiscalYearId;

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

        $this->payments = new RentalPaymentService(
            new RentalPaymentRepository($this->pdo, $encryption),
            $bookingAudit,
            $journal,
            FinanceTestHelper::receivableService($this->pdo, $encryption, $receivableRepository),
            new StructuredCommunicationService($receivableRepository),
            new SepaQrCodeService(),
            new FinanceAccountService($accountRepository)
        );
        $this->marks = new RentalMilestoneMarkService(new RentalMilestoneMarkRepository($this->pdo), $bookingAudit);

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

    /**
     * A booking whose first contract went out on 15 January: one receivable
     * of 818 €, the deposit due on 30 January, the balance on 26 February.
     *
     * @return array{RentalBooking, string} the booking and its communication
     */
    private function contractedBooking(): array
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
                'phone' => '+32 495 11 22 33',
                'organisation' => 'Patro Sainte-Anne',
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
        $this->payments->contractSent($this->reload($booking->id), $this->settings(), new \DateTimeImmutable('2027-01-15'));

        return [$this->reload($booking->id), $communication];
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

    private function pay(string $communication, float $amount): void
    {
        $this->transactionRepository->create(
            $this->accountId,
            $this->fiscalYearId,
            null,
            '2027-02-05',
            'Virement ' . $communication,
            $amount,
            null,
            null,
            'import',
            null
        );
    }

    /** Ticks a step as the booking page does: with what it still lacked. */
    private function tick(RentalBooking $booking, string $key): void
    {
        $status = $this->payments->statusFor($this->reload($booking->id), $this->settings());
        $this->marks->set(
            $booking,
            $key,
            $key,
            true,
            null,
            new \DateTimeImmutable('2027-01-20 09:00:00'),
            HandTickedPayments::amountWhenTicked($key, $status)
        );
    }

    /** @return array<string, mixed> */
    private function instructions(RentalBooking $booking): array
    {
        $instructions = $this->payments->paymentInstructions($this->reload($booking->id), $this->settings());
        $this->assertNotNull($instructions);

        return $instructions;
    }

    private function invoice(RentalBooking $booking): InvoiceBalance
    {
        $status = $this->payments->statusFor($this->reload($booking->id), $this->settings());

        return InvoiceBalance::of($status, null, $this->instructions($booking));
    }

    // ── The acceptance table (part A) ──────────────────────────────────

    public function testADepositTickedByHandAsksForTheRestByTheBalanceDate(): void
    {
        [$booking] = $this->contractedBooking();
        $this->tick($booking, BookingMilestones::DEPOSIT_RECEIVED);

        $instructions = $this->instructions($booking);
        $this->assertSame(56800, $instructions['amount_cents']);
        $this->assertSame('balance', $instructions['stage']);
        $this->assertSame('2027-02-26', $instructions['due_date']);
        $this->assertStringStartsWith('data:image/png;base64,', (string) $instructions['qr_data_uri']);

        // Finance's own figures do not move: a tick creates no operation.
        $status = $this->payments->statusFor($this->reload($booking->id), $this->settings());
        $this->assertSame(0, $status['received_cents']);
        $this->assertSame(81800, $status['remaining_cents']);

        $invoice = $this->invoice($booking);
        $this->assertSame(56800, $invoice->dueCents);
        $this->assertSame(25000, $invoice->handCents);
    }

    public function testTheRestPaidByTransferLeavesNothingToPay(): void
    {
        [$booking, $communication] = $this->contractedBooking();
        $this->tick($booking, BookingMilestones::DEPOSIT_RECEIVED);
        $this->pay($communication, 568.00);

        $instructions = $this->instructions($booking);
        $this->assertSame(0, $instructions['amount_cents']);
        $this->assertNull($instructions['qr_data_uri']);
        $this->assertSame(0, $instructions['overpaid_cents']);
        $this->assertTrue($this->invoice($booking)->hasNothingToPay());
    }

    public function testATransferOfExactlyTheDepositIsTheSameMoneyAsTheTick(): void
    {
        [$booking, $communication] = $this->contractedBooking();
        $this->tick($booking, BookingMilestones::DEPOSIT_RECEIVED);
        $this->pay($communication, 250.00);

        $instructions = $this->instructions($booking);
        $this->assertSame(56800, $instructions['amount_cents']);
        $this->assertSame('balance', $instructions['stage']);
        $this->assertSame(0, $this->invoice($booking)->handCents);
    }

    public function testTheDepositAndTheBalanceTickedLeaveTheSecurityDepositAlone(): void
    {
        [$booking] = $this->contractedBooking();
        $this->tick($booking, BookingMilestones::DEPOSIT_RECEIVED);
        $this->tick($booking, BookingMilestones::BALANCE_RECEIVED);

        $instructions = $this->instructions($booking);
        $this->assertSame(15000, $instructions['amount_cents']);
        $this->assertSame('security_deposit', $instructions['stage']);
        $this->assertSame('2027-02-26', $instructions['due_date']);
        $this->assertSame(15000, $this->invoice($booking)->dueCents);
    }

    public function testEverythingTickedAsksForNothing(): void
    {
        [$booking] = $this->contractedBooking();
        $this->tick($booking, BookingMilestones::DEPOSIT_RECEIVED);
        $this->tick($booking, BookingMilestones::BALANCE_RECEIVED);
        $this->tick($booking, BookingMilestones::SECURITY_DEPOSIT_RECEIVED);

        $instructions = $this->instructions($booking);
        $this->assertSame(0, $instructions['amount_cents']);
        $this->assertNull($instructions['stage']);
        $this->assertNull($instructions['qr_data_uri']);

        $invoice = $this->invoice($booking);
        $this->assertTrue($invoice->hasNothingToPay());
        $this->assertSame(81800, $invoice->handCents);
        $this->assertSame(0, $invoice->announcedCents);
    }

    // ── What a tick stores, and what unticking takes away ──────────────

    public function testATickStoresWhatTheStepStillLacked(): void
    {
        [$booking, $communication] = $this->contractedBooking();
        $this->pay($communication, 100.00);
        $this->tick($booking, BookingMilestones::DEPOSIT_RECEIVED);

        $this->assertSame(15000, $this->storedAmount($booking, BookingMilestones::DEPOSIT_RECEIVED));
        $this->assertSame(56800, $this->instructions($booking)['amount_cents']);
    }

    public function testUntickingTakesItsMoneyAway(): void
    {
        [$booking] = $this->contractedBooking();
        $this->tick($booking, BookingMilestones::DEPOSIT_RECEIVED);
        $this->marks->set(
            $booking,
            BookingMilestones::DEPOSIT_RECEIVED,
            'Acompte reçu',
            false,
            null,
            new \DateTimeImmutable('2027-01-21 09:00:00')
        );

        $instructions = $this->instructions($booking);
        $this->assertSame(25000, $instructions['amount_cents']);
        $this->assertSame('deposit', $instructions['stage']);
    }

    public function testATickFromBeforeTheAmountCountsTheStepAsItReadsToday(): void
    {
        [$booking] = $this->contractedBooking();
        // As the migration leaves it: the new column NULL on an older tick.
        (new RentalMilestoneMarkRepository($this->pdo))->mark(
            $booking->id,
            BookingMilestones::DEPOSIT_RECEIVED,
            null,
            new \DateTimeImmutable('2026-12-01 09:00:00')
        );
        $this->assertNull($this->storedAmount($booking, BookingMilestones::DEPOSIT_RECEIVED));

        $this->assertSame(56800, $this->instructions($booking)['amount_cents']);
    }

    // ── The sentence and the amount name the same step ─────────────────

    public function testTheNextStepAndTheTransferDetailsNameTheSameStepAfterATick(): void
    {
        [$booking] = $this->contractedBooking();
        $this->bookingRepository->setStatus($booking->id, BookingStatus::CONFIRMED, new \DateTimeImmutable('2027-01-16'));
        $booking = $this->reload($booking->id);
        // The contract's steps ticked too: what is left is the money.
        foreach ([
            BookingMilestones::CONTRACT_GENERATED,
            BookingMilestones::CONTRACT_SENT,
            BookingMilestones::SIGNED_COPY_RECEIVED,
            BookingMilestones::CONTRACT_COUNTERSIGNED,
        ] as $key) {
            $this->tick($booking, $key);
        }
        $asset = (new RentalAssetRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
            ->findById($this->assetId);
        $this->assertNotNull($asset);
        $journey = new RentalJourneyService($this->bookingRepository, marks: $this->marks, payments: $this->payments);
        $now = new \DateTimeImmutable('2027-01-20 10:00:00');

        $before = $journey->renterNextStep($booking, $asset, $now);
        $this->assertStringContainsString("versez l'acompte", $before->sentence);
        $this->assertStringContainsString('Montant : 250,00 €', $journey->paymentDetails($booking, $asset));

        $this->tick($booking, BookingMilestones::DEPOSIT_RECEIVED);
        $after = $journey->renterNextStep($booking, $asset, $now);
        $this->assertStringContainsString('versez le solde', $after->sentence);
        $this->assertStringContainsString('avant le 26/02/2027', $after->sentence);
        $this->assertStringContainsString('Montant : 568,00 €', $journey->paymentDetails($booking, $asset));

        $this->tick($booking, BookingMilestones::BALANCE_RECEIVED);
        $security = $journey->renterNextStep($booking, $asset, $now);
        $this->assertStringContainsString('versez la caution', $security->sentence);
        $this->assertStringContainsString('Montant : 150,00 €', $journey->paymentDetails($booking, $asset));

        $this->tick($booking, BookingMilestones::SECURITY_DEPOSIT_RECEIVED);
        $this->assertFalse($journey->renterNextStep($booking, $asset, $now)->isPayment);
        $this->assertSame('', $journey->paymentDetails($booking, $asset));
    }

    // ── An ordinary overpayment is still announced ─────────────────────

    public function testAnOrdinaryOverpaymentIsStillAnnounced(): void
    {
        [$booking, $communication] = $this->contractedBooking();
        $this->pay($communication, 850.00);

        $instructions = $this->instructions($booking);
        $this->assertSame(0, $instructions['amount_cents']);
        $this->assertSame(3200, $instructions['overpaid_cents']);
        $this->assertSame(3200, $instructions['announced_overpaid_cents']);
    }

    /**
     * Cash ticked by hand never banked: a booking abandoned after it owes
     * back what came in by transfer, never the tick (#2216, review).
     */
    public function testAnAbandonedBookingNeverOwesBackMoneyTickedByHand(): void
    {
        [$booking, $communication] = $this->contractedBooking();
        $this->tick($booking, BookingMilestones::DEPOSIT_RECEIVED);
        $this->bookingRepository->setStatus($booking->id, BookingStatus::CANCELLED, new \DateTimeImmutable());

        $instructions = $this->instructions($booking);
        $this->assertSame(0, $instructions['amount_cents']);
        $this->assertSame(0, $instructions['overpaid_cents']);
        $this->assertSame(0, $instructions['announced_overpaid_cents']);

        $this->pay($communication, 100.00);
        $instructions = $this->instructions($booking);
        $this->assertSame(10000, $instructions['overpaid_cents'], 'what came in by transfer is owed back');
    }

    private function storedAmount(RentalBooking $booking, string $key): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT amount_cents FROM rental_booking_milestone_marks WHERE booking_id = ? AND milestone_key = ?'
        );
        $stmt->execute([$booking->id, $key]);
        $amount = $stmt->fetchColumn();
        $this->assertNotFalse($amount);

        return $amount !== null ? (int) $amount : null;
    }
}
