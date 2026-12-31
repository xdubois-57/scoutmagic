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
use Modules\Rental\Availability\AvailabilityCalculator;
use Modules\Rental\Booking\ModificationTerms;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Payment\DepositMode;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Pricing\PriceLine;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Document\DocumentType;
use Modules\Rental\Document\RentalDocument;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalConstraintsRepository;
use Modules\Rental\Repository\RentalDocumentRepository;
use Modules\Rental\Repository\RentalModificationRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Repository\RentalPaymentRepository;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalDocumentService;
use Modules\Rental\Service\RentalModificationService;
use Modules\Rental\Service\RentalOccupancyGuard;
use Modules\Rental\Service\RentalPaymentService;
use Modules\Rental\Service\RentalPricingService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * A replacement contract that raises the deposit beyond what came in sets
 * its deadline again (issue #2216, part C) — the acceptance table's rows:
 * a deposit of 30 % (200,40 € on 668 €) paid, the price taken to 900 €
 * (270 €), the contract sent on 20 January with a 15-day delay.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RentalReplacementDepositDeadlineTest extends TestCase
{
    private \PDO $pdo;
    private RentalBookingRepository $bookingRepository;
    private TransactionRepository $transactionRepository;
    private RentalPaymentService $payments;
    private EncryptionService $encryption;
    private JournalService $journal;
    private \Modules\Rental\Audit\BookingAudit $bookingAudit;
    private int $assetId;
    private int $accountId;
    private int $fiscalYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        FinanceTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->encryption = $encryption;
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->journal = $journal;
        $this->bookingRepository = new RentalBookingRepository($this->pdo, $encryption);
        $bookingAudit = RentalTestHelper::bookingAudit($this->pdo, $encryption);
        $this->bookingAudit = $bookingAudit;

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
            depositMode: DepositMode::PERCENTAGE,
            depositPercentage: 30,
            depositDueDays: 15,
            balanceDueDays: 14,
            securityDepositEnabled: false,
            financeCategoryId: $categoryId
        ));
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    /**
     * 668 € booked, the first contract sent on 15 January (deposit of
     * 200,40 € due on 30 January), $paid euros received.
     *
     * @return array{RentalBooking, string}
     */
    private function contractedBooking(float $paid = 200.40): array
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
            self::quote(66800),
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
        if ($paid > 0) {
            $this->pay($communication, $paid);
        }

        return [$this->reload($booking->id), $communication];
    }

    private static function quote(int $cents): PriceQuote
    {
        return new PriceQuote(
            lines: [new PriceLine('Séjour', 1, null, $cents, PriceLine::RULE_BASE)],
            totalCents: $cents,
            nights: 3,
            persons: 32,
            quantity: 1,
            billingUnit: BillingUnit::FLAT_STAY
        );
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
            '2027-01-18',
            'Virement ' . $communication,
            $amount,
            null,
            null,
            'import',
            null
        );
    }

    /** The asset's delays changed: $balanceDays before the arrival, $depositDays after a send. */
    private function delays(?int $depositDays, int $balanceDays): void
    {
        $settings = $this->settings();
        $this->payments->saveSettings($this->assetId, new PaymentSettings(
            enabled: true,
            financeAccountId: $settings->financeAccountId,
            depositMode: DepositMode::PERCENTAGE,
            depositPercentage: 30,
            depositDueDays: $depositDays,
            balanceDueDays: $balanceDays,
            securityDepositEnabled: false,
            financeCategoryId: $settings->financeCategoryId
        ));
    }

    private function newDeadline(RentalBooking $booking, int $newCents, string $sentAt = '2027-01-20 10:00'): ?string
    {
        return $this->payments->replacementDepositDueDate(
            $booking,
            $this->settings(),
            $booking->withTerms($booking->arrivalDate, $booking->departureDate, 1, 32, self::quote($newCents)),
            new \DateTimeImmutable($sentAt)
        );
    }

    private function modificationService(?RentalDocumentService $documents = null): RentalModificationService
    {
        $pricing = new RentalPricingService(new RentalPricingRepository($this->pdo), new RentalPricingEngine(), $this->journal);
        $availability = new RentalAvailabilityService(new AvailabilityCalculator(), new RentalConstraintsRepository($this->pdo));

        return new RentalModificationService(
            $this->bookingRepository,
            new RentalModificationRepository($this->pdo),
            new RentalDocumentRepository($this->pdo),
            new RentalOccupancyGuard($this->bookingRepository, $availability, $pricing),
            $availability,
            $pricing,
            $this->bookingAudit,
            $this->journal,
            $documents,
            $this->payments
        );
    }

    /** A project taking the price to $cents, still in preparation. */
    private function project(RentalBooking $booking, int $cents): int
    {
        return (new RentalModificationRepository($this->pdo))->createDraft(
            $booking,
            new ModificationTerms($booking->arrivalDate, $booking->departureDate, 1, 32, self::quote($cents)),
            null,
            new \DateTimeImmutable('2027-01-19 10:00')
        );
    }

    // ── The acceptance table (part C) ──────────────────────────────────

    public function testADepositRaisedBeyondWhatCameInFallsDueFromTheNewSend(): void
    {
        [$booking] = $this->contractedBooking();

        $this->assertSame('2027-01-30', $this->payments->statusFor($booking, $this->settings())['deposit_due_date']);
        $this->assertSame('2027-02-04', $this->newDeadline($booking, 90000));
    }

    public function testTheNewDeadlineNeverPassesTheBalanceDate(): void
    {
        [$booking] = $this->contractedBooking();
        // 41 days before 12 March: the balance falls due on 30 January.
        $this->delays(15, 41);

        $this->assertSame('2027-01-30', $this->newDeadline($booking, 90000));
    }

    public function testABalanceDateAlreadyPassedKeepsTheDelayUpToTheArrival(): void
    {
        [$booking] = $this->contractedBooking();

        // Sent on 1 March, the balance was due on 26 February: 16 March is
        // after the arrival, which is where it stops.
        $this->assertSame('2027-03-12', $this->newDeadline($booking, 90000, '2027-03-01 10:00'));
    }

    public function testADepositAlreadyCoveredMovesNothing(): void
    {
        [$booking] = $this->contractedBooking(270.00);

        $this->assertNull($this->newDeadline($booking, 90000));
    }

    public function testADepositThatDoesNotRiseMovesNothing(): void
    {
        [$booking] = $this->contractedBooking();

        $this->assertNull($this->newDeadline($booking, 60000));
        $this->assertNull($this->newDeadline($booking, 66800));
    }

    public function testWithoutFinancesAnUnchangedDepositKeepsItsFirstDeadline(): void
    {
        [$booking] = $this->contractedBooking();
        // Sent while payments were off: no receivable, no deposit recorded.
        $this->pdo->prepare(
            'UPDATE rental_bookings SET rental_receivable_id = NULL, deposit_amount_cents = NULL WHERE id = ?'
        )->execute([$booking->id]);
        $booking = $this->bookingRepository->findById($booking->id);
        $this->assertNotNull($booking);

        $this->assertNull($this->newDeadline($booking, 66800));
        $this->assertSame('2027-02-04', $this->newDeadline($booking, 90000));
    }

    public function testAnAssetWithoutADepositDelayStillHasNoDeadline(): void
    {
        [$booking] = $this->contractedBooking();
        $this->delays(null, 14);

        $this->assertNull($this->newDeadline($booking, 90000));
    }

    // ── Stated with the contract, applied at the countersignature ──────

    public function testTheContractStatesTheNewDeadlineAndTheSendKeepsIt(): void
    {
        [$booking] = $this->contractedBooking();
        $projectId = $this->project($booking, 90000);

        $documents = $this->createMock(RentalDocumentService::class);
        $documents->expects($this->once())->method('generate')
            ->with(
                $this->anything(),
                $this->anything(),
                DocumentType::CONTRACT,
                $this->anything(),
                $this->anything(),
                $this->anything(),
                null,
                '2027-02-04'
            )
            ->willReturnCallback(fn(RentalBooking $terms): RentalDocument => new RentalDocument(
                (int) (new RentalDocumentRepository($this->pdo))->create(
                    $terms->id,
                    1,
                    DocumentType::CONTRACT,
                    2,
                    true,
                    'contrat.pdf',
                    null
                ),
                $terms->id,
                1,
                DocumentType::CONTRACT,
                2,
                true,
                'contrat.pdf',
                null,
                null,
                null,
                new \DateTimeImmutable()
            ));
        $asset = (new RentalAssetRepository($this->pdo, $this->encryption))->findById($this->assetId);
        $this->assertNotNull($asset);

        $this->modificationService($documents)->sendReplacementContract(
            $booking,
            $asset,
            $projectId,
            null,
            new \DateTimeImmutable('2027-01-20 10:00')
        );

        $sent = (new RentalModificationRepository($this->pdo))->findById($projectId);
        $this->assertSame('2027-02-04', $sent?->depositDueDate);
        // Nothing moves before the countersignature.
        $this->assertSame('2027-01-30', $this->payments->statusFor($this->reload($booking->id), $this->settings())['deposit_due_date']);
    }

    public function testTheCountersignatureAppliesTheDeadlineWithTheNewAmount(): void
    {
        [$booking] = $this->contractedBooking();
        $modifications = new RentalModificationRepository($this->pdo);
        $projectId = $this->project($booking, 90000);
        $documentId = (new RentalDocumentRepository($this->pdo))->create($booking->id, 1, DocumentType::CONTRACT, 2, true, null, null);
        $this->assertTrue($modifications->markSent($projectId, $documentId, null, new \DateTimeImmutable('2027-01-20 10:00'), '2027-02-04'));
        $modification = $modifications->findById($projectId);
        $this->assertNotNull($modification);
        $asset = (new RentalAssetRepository($this->pdo, $this->encryption))->findById($this->assetId);
        $this->assertNotNull($asset);

        $this->modificationService()->applyOnCountersignature($modification, $booking, $asset, null, new \DateTimeImmutable('2027-01-25'));

        $instructions = $this->payments->paymentInstructions($this->reload($booking->id), $this->settings());
        $this->assertNotNull($instructions);
        $this->assertSame('deposit', $instructions['stage']);
        $this->assertSame(6960, $instructions['amount_cents']);
        $this->assertSame('2027-02-04', $instructions['due_date']);
    }

    public function testAModificationWithoutANewDeadlineLeavesTheFirstOne(): void
    {
        [$booking] = $this->contractedBooking(270.00);
        $modifications = new RentalModificationRepository($this->pdo);
        $projectId = $this->project($booking, 90000);
        $documentId = (new RentalDocumentRepository($this->pdo))->create($booking->id, 1, DocumentType::CONTRACT, 2, true, null, null);
        $modifications->markSent($projectId, $documentId, null, new \DateTimeImmutable('2027-01-20 10:00'));
        $modification = $modifications->findById($projectId);
        $this->assertNotNull($modification);
        $this->assertNull($modification->depositDueDate);
        $asset = (new RentalAssetRepository($this->pdo, $this->encryption))->findById($this->assetId);
        $this->assertNotNull($asset);

        $this->modificationService()->applyOnCountersignature($modification, $booking, $asset, null, new \DateTimeImmutable('2027-01-25'));

        $this->assertSame('2027-01-30', $this->payments->statusFor($this->reload($booking->id), $this->settings())['deposit_due_date']);
    }
}
