<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Retention;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\ExpectedReceivableService;
use Modules\Finance\Service\StructuredCommunicationService;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Payment\DepositMode;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Document\DocumentType;
use Modules\Rental\Repository\RentalAggregateRepository;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalDocumentRepository;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Repository\RentalPaymentRepository;
use Modules\Rental\Repository\RentalReminderRepository;
use Modules\Rental\Service\RentalPaymentService;
use Modules\Rental\Service\RentalRetentionService;
use Modules\Rental\Service\RentalStatisticsService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * Deleting a booking once its retention has run out (§6.35), and keeping
 * the year's figures honest afterwards (§6.34).
 *
 * The two halves are tested together on purpose: they only make sense
 * together. A purge that deleted everything would be correct and would
 * silently zero a unit's yearly revenue; an aggregate that kept anything
 * identifying would keep the statistics and defeat the deletion.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RentalRetentionServiceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalBookingRepository $bookingRepository;
    private RentalDocumentRepository $documentRepository;
    private RentalAggregateRepository $aggregateRepository;
    private RentalRetentionService $service;
    private FileRepository $fileRepository;
    private RentalPaymentService $payments;
    private int $assetId;
    private int $accountId;
    private int $categoryId;
    private string $storagePath;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        FinanceTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->bookingRepository = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->documentRepository = new RentalDocumentRepository($this->pdo);
        $this->aggregateRepository = new RentalAggregateRepository($this->pdo);
        $this->fileRepository = new FileRepository($this->pdo);

        $settingService = new SettingService(new SettingRepository($this->pdo));
        $stmt = $this->pdo->prepare(
            'INSERT INTO settings (module_id, setting_key, setting_value, setting_type, label, description)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            'rental',
            RentalRetentionService::SETTING_RETENTION_YEARS,
            '7',
            'number',
            'Rétention',
            'Années.',
        ]);

        $this->storagePath = sys_get_temp_dir() . '/rental-retention-' . bin2hex(random_bytes(6));
        mkdir($this->storagePath . '/rental/documents', 0777, true);

        // The real Finance services, not a mock of them: what matters is
        // that the receivables actually disappear from Finance's own
        // tables, which a mock could never show.
        $receivableRepository = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $this->payments = new RentalPaymentService(
            new RentalPaymentRepository($this->pdo, $this->encryption),
            RentalTestHelper::bookingAudit($this->pdo, $this->encryption),
            new JournalService(new JournalRepository($this->pdo)),
            FinanceTestHelper::receivableService($this->pdo, $this->encryption, $receivableRepository),
            new StructuredCommunicationService($receivableRepository)
        );

        $this->service = new RentalRetentionService(
            $this->bookingRepository,
            $this->documentRepository,
            $this->aggregateRepository,
            new RentalReminderRepository($this->pdo),
            $settingService,
            new JournalService(new JournalRepository($this->pdo)),
            $this->pdo,
            $this->fileRepository,
            null,
            $this->storagePath,
            $this->payments,
            RentalTestHelper::bookingAudit($this->pdo, $this->encryption),
            // As the scheduled task wires it: the stay's photos (#989).
            new \Modules\Rental\Repository\RentalStayRepository($this->pdo, $this->encryption)
        );

        $this->assetId = (new RentalAssetRepository($this->pdo, $this->encryption))
            ->create('Local', 'Local Saint-Georges', 'local-saint-georges', 60, 1, '18:00', '11:00', null, true);

        $this->accountId = (new AccountRepository($this->pdo, $this->encryption))->create(
            'Compte unité',
            'bank',
            null,
            'BE68539007547034',
            'Unité Saint-Georges',
            'intendant'
        );
        $this->pdo->exec("UPDATE finance_accounts SET status = 'active'");
        $this->categoryId = FinanceTestHelper::createCategory($this->pdo, 'Locations');

        // Accounting years, so the cutoff has something to resolve against.
        foreach ([['2017-2018', '2017-09-01', '2018-08-31'], ['2018-2019', '2018-09-01', '2019-08-31']] as $year) {
            $stmt = $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)');
            $stmt->execute($year);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/rental/documents/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storagePath . '/rental/documents');
        @rmdir($this->storagePath . '/rental');
        @rmdir($this->storagePath);
    }

    private function createBooking(
        string $reference,
        string $arrival,
        string $departure,
        BookingStatus $status = BookingStatus::CLOSED,
        ?int $agreedCents = 45000
    ): RentalBooking {
        $created = $this->bookingRepository->create(
            $this->assetId,
            $reference,
            $arrival,
            $departure,
            1,
            20,
            null,
            [
                'name' => 'Jeanne Martin',
                'email' => 'jeanne@example.be',
                'phone' => '+32 495 11 22 33',
                'organisation' => 'Les Scouts de Nulle Part',
                'purpose' => null,
                'comment' => null,
            ],
            null,
            null,
            null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            new \DateTimeImmutable($arrival . ' 10:00:00')
        );

        $this->bookingRepository->setStatus($created['id'], $status, new \DateTimeImmutable($arrival . ' 10:00:00'));

        if ($agreedCents !== null) {
            $this->bookingRepository->setAgreedPrice($created['id'], new \Modules\Rental\Pricing\PriceQuote(
                lines: [],
                totalCents: $agreedCents,
                nights: 3,
                persons: 20,
                quantity: 1,
                billingUnit: \Modules\Rental\Pricing\BillingUnit::FLAT_STAY
            ));
        }

        $booking = $this->bookingRepository->findById($created['id']);
        $this->assertNotNull($booking);

        return $booking;
    }

    private function attachDocument(RentalBooking $booking): int
    {
        $relative = 'rental/documents/' . bin2hex(random_bytes(8)) . '.pdf';
        file_put_contents($this->storagePath . '/' . $relative, '%PDF-1.4');

        $fileId = $this->fileRepository->create(
            $relative,
            'contrat.pdf',
            'application/pdf',
            8,
            'identified',
            'rental',
            null
        );

        $this->documentRepository->create($booking->id, $fileId, DocumentType::CONTRACT, 1, false, null, null);

        return $fileId;
    }

    private function countBookings(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM rental_bookings')->fetchColumn();
    }

    // ── The cutoff (§6.35) ──────────────────────────────────────────────

    public function testTheCutoffIsAnAccountingYearsCloseNotADateMinusSevenYears(): void
    {
        // Every letting of one financial year purges together — which is
        // what makes the rule explicable to a unit and auditable later.
        $this->assertSame('2018-08-31', $this->service->cutoffDate(new \DateTimeImmutable('2026-01-01')));
    }

    public function testNothingIsPurgedBeforeAnyYearHasClosedLongEnoughAgo(): void
    {
        $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');

        $this->assertSame(0, $this->service->purge(new \DateTimeImmutable('2020-01-01')));
        $this->assertSame(1, $this->countBookings());
    }

    public function testARetentionOfZeroFallsBackToTheDefault(): void
    {
        // Nobody means "delete everything on the next tick" by typing 0.
        (new SettingService(new SettingRepository($this->pdo)))
            ->set(RentalRetentionService::SETTING_RETENTION_YEARS, '0', 'rental');

        $this->assertSame(RentalRetentionService::DEFAULT_RETENTION_YEARS, $this->service->retentionYears());
    }

    // ── Deletion is total ───────────────────────────────────────────────

    public function testAnOutOfRetentionBookingIsDeletedEntirely(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->attachDocument($booking);

        $this->assertSame(1, $this->service->purge(new \DateTimeImmutable('2026-01-01')));

        $this->assertSame(0, $this->countBookings());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM rental_documents')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
    }

    public function testTheFileOnDiskGoesToo(): void
    {
        // A row deleted while the bytes stay on disk is not a deletion.
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $fileId = $this->attachDocument($booking);
        $record = $this->fileRepository->findById($fileId);
        $this->assertNotNull($record);
        $path = $this->storagePath . '/' . $record->relativePath;
        $this->assertFileExists($path);

        $this->service->purge(new \DateTimeImmutable('2026-01-01'));

        $this->assertFileDoesNotExist($path);
    }

    /**
     * A signed copy's review copy (#1532) is a file of the booking no
     * document row names as its own: the purge finds it through its copy.
     */
    public function testASignedCopysReviewCopyGoesWithTheBooking(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $copyFile = $this->attachDocument($booking);
        $relative = 'rental/documents/' . bin2hex(random_bytes(8)) . '.pdf';
        file_put_contents($this->storagePath . '/' . $relative, '%PDF-1.4');
        $review = $this->fileRepository->create($relative, 'r.pdf', 'application/pdf', 8, 'identified', 'rental', null);
        $copy = $this->documentRepository->findForBooking($booking->id)[0];
        $this->assertSame($copyFile, $copy->fileId);
        $this->documentRepository->setReview($copy->id, $review, true);

        $this->service->purge(new \DateTimeImmutable('2026-01-01'));

        $this->assertFileDoesNotExist($this->storagePath . '/' . $relative);
        $this->assertNull($this->fileRepository->findById($review));
    }

    /**
     * The photos of the incidents and of the meter readings are files with
     * no document row: the purge finds them all the same, thumbnails
     * included (#989) — the RGPD page says « fichiers compris ».
     */
    public function testTheStaysPhotosGoWithTheBooking(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $recent = $this->createBooking('LOC-3B4C5D', '2025-07-01', '2025-07-04');
        $stay = new \Modules\Rental\Repository\RentalStayRepository($this->pdo, $this->encryption);
        $meterId = $stay->createMeter($this->assetId, 'Électricité', \Modules\Rental\Stay\MeterKind::ELECTRICITY, 'kWh', null);

        $incidentPhotos = [$this->storePhoto(), $this->storePhoto()];
        $stay->createIncident($booking->id, 'Vitre cassée', null, $incidentPhotos, null);
        $readingPhoto = $this->storePhoto();
        $stay->saveReading(
            $booking->id, $meterId, \Modules\Rental\Stay\ReadingPhase::ARRIVAL, 1000, new \DateTimeImmutable('2018-07-01 18:00:00'),
            $readingPhoto, null, null
        );
        $kept = $this->storePhoto();
        $stay->createIncident($recent->id, 'Rayure', null, [$kept], null);

        $this->service->purge(new \DateTimeImmutable('2026-01-01'));

        foreach ([...$incidentPhotos, $readingPhoto] as $fileId) {
            $this->assertNull($this->fileRepository->findById($fileId));
        }
        $this->assertSame([$kept], array_map('intval', $this->pdo->query('SELECT id FROM files')->fetchAll(\PDO::FETCH_COLUMN)));
        $left = glob($this->storagePath . '/rental/documents/*') ?: [];
        $this->assertCount(2, $left, 'the recent booking\'s photo and its thumbnail, nothing else');
    }

    /**
     * #1538: a copy a renter sent at the same instant as the one kept was
     * stored and then refused, and nothing lists it — no document row, no
     * photo. The purge still finds it by its owner, and leaves another
     * booking's alone.
     */
    public function testAFileFiledUnderTheBookingButListedNowhereGoesWithIt(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $recent = $this->createBooking('LOC-3B4C5D', '2025-07-01', '2025-07-04');
        $orphan = $this->storeOwnedFile($booking->id);
        $kept = $this->storeOwnedFile($recent->id);
        $record = $this->fileRepository->findById($orphan);
        $this->assertNotNull($record);

        $this->service->purge(new \DateTimeImmutable('2026-01-01'));

        $this->assertNull($this->fileRepository->findById($orphan));
        $this->assertFileDoesNotExist($this->storagePath . '/' . $record->relativePath);
        $this->assertNotNull($this->fileRepository->findById($kept));
    }

    private function storeOwnedFile(int $bookingId): int
    {
        $relative = 'rental/documents/' . bin2hex(random_bytes(8)) . '.jpg';
        file_put_contents($this->storagePath . '/' . $relative, 'jpeg');

        return $this->fileRepository->create(
            $relative,
            'contrat-signe.jpg',
            'image/jpeg',
            4,
            'identified',
            'rental',
            null,
            false,
            null,
            \Modules\Rental\Service\RentalDocumentService::OWNER_TYPE,
            $bookingId
        );
    }

    /** A photo, as the controller stores one: a JPEG and its thumbnail beside it. */
    private function storePhoto(): int
    {
        $name = bin2hex(random_bytes(8));
        file_put_contents($this->storagePath . '/rental/documents/' . $name . '.jpg', 'jpeg');
        file_put_contents($this->storagePath . '/rental/documents/' . $name . '.thumb.webp', 'thumb');

        return $this->fileRepository->create(
            'rental/documents/' . $name . '.jpg', 'photo.jpg', 'image/jpeg', 4, 'identified', 'rental', null
        );
    }

    public function testARecentBookingIsUntouched(): void
    {
        $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->createBooking('LOC-3B4C5D', '2025-07-01', '2025-07-04');

        $this->service->purge(new \DateTimeImmutable('2026-01-01'));

        $remaining = $this->bookingRepository->findAllForAssets([$this->assetId]);
        $this->assertCount(1, $remaining);
        $this->assertSame('LOC-3B4C5D', $remaining[0]->reference);
    }

    public function testARefusedRequestIsPurgedOnTheSameTerms(): void
    {
        // It holds the same enquirer's name and address as a completed
        // stay, and there is no reason to keep one longer than the other.
        $this->createBooking('LOC-2018-0002', '2018-07-01', '2018-07-04', BookingStatus::REFUSED, null);

        $this->assertSame(1, $this->service->purge(new \DateTimeImmutable('2026-01-01')));
        $this->assertSame(0, $this->countBookings());
    }

    // ── Finance goes with it (§6.35) ────────────────────────────────────

    private function paymentSettings(): PaymentSettings
    {
        return new PaymentSettings(
            enabled: true,
            financeAccountId: $this->accountId,
            financeCategoryId: $this->categoryId,
            depositMode: DepositMode::NONE,
            depositAmountCents: null,
            depositPercentage: null,
            depositDueDays: 14,
            balanceDueDays: 30,
            securityDepositEnabled: true,
            securityDepositAmountCents: 25000
        );
    }

    private function countReceivables(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM finance_expected_receivables')->fetchColumn();
    }

    public function testPurgingABookingDropsTheReceivablesItRaised(): void
    {
        // Finance's tables are outside every cascade this module declares,
        // so without an explicit call the unit keeps being owed money for a
        // stay whose every other trace has just been erased — under a label
        // that carries the renter's name.
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->payments->ensureReceivable($booking, $this->paymentSettings());
        $this->assertSame(1, $this->countReceivables());

        $this->assertSame(1, $this->service->purge(new \DateTimeImmutable('2026-01-01')));

        $this->assertSame(0, $this->countReceivables());
    }

    public function testAnotherBookingsReceivablesAreUntouched(): void
    {
        $old = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $recent = $this->createBooking('LOC-3B4C5D', '2025-07-01', '2025-07-04');
        $settings = $this->paymentSettings();
        $this->payments->ensureReceivable($old, $settings);
        $this->payments->ensureReceivable($recent, $settings);
        $this->assertSame(2, $this->countReceivables());

        $this->service->purge(new \DateTimeImmutable('2026-01-01'));

        $rows = $this->pdo->query(
            "SELECT source_reference_id FROM finance_expected_receivables WHERE source_module = 'rental'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([$recent->id], array_map('intval', $rows));
    }

    public function testThePurgeStillRunsWithFinanceDisabled(): void
    {
        // A unit that settles its rentals by hand is a normal unit.
        $service = new RentalRetentionService(
            $this->bookingRepository,
            $this->documentRepository,
            $this->aggregateRepository,
            new RentalReminderRepository($this->pdo),
            new SettingService(new SettingRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            $this->pdo,
            $this->fileRepository,
            null,
            $this->storagePath
        );
        $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');

        $this->assertSame(1, $service->purge(new \DateTimeImmutable('2026-01-01')));
        $this->assertSame(0, $this->countBookings());
    }

    // ── What survives (§6.35) ───────────────────────────────────────────

    public function testOneAnonymousAggregateRowSurvives(): void
    {
        $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');

        $this->service->purge(new \DateTimeImmutable('2026-01-01'));

        $rows = $this->pdo->query('SELECT * FROM rental_booking_aggregates')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('2018-07', $rows[0]['stay_month']);
        $this->assertSame(3, (int) $rows[0]['occupied_days']);
        $this->assertSame(45000, (int) $rows[0]['amount_cents']);
    }

    public function testTheAggregateCarriesNothingThatCouldIdentifyAnybody(): void
    {
        // The whole point: no booking id, no reference, no token, no name,
        // no file. If any of those were here, the "deletion" would not be
        // one.
        $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->service->purge(new \DateTimeImmutable('2026-01-01'));

        $row = $this->pdo->query('SELECT * FROM rental_booking_aggregates LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        $serialised = json_encode($row, JSON_UNESCAPED_UNICODE);
        $this->assertIsString($serialised);
        $this->assertStringNotContainsString('Jeanne', $serialised);
        $this->assertStringNotContainsString('jeanne@example.be', $serialised);
        $this->assertStringNotContainsString('LOC-2A3B4C', $serialised);
        $this->assertStringNotContainsString('Scouts de Nulle Part', $serialised);

        $this->assertSame(
            ['id', 'asset_id', 'stay_month', 'occupied_days', 'amount_cents', 'scout_year_id', 'created_at'],
            array_keys($row)
        );
    }

    public function testTheJournalEntryNamesTheReferencesAndNothingAboutThePerson(): void
    {
        // The references, so a booking that should not have gone can be
        // named afterwards (#1533) — and nothing a renter typed.
        $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->service->purge(new \DateTimeImmutable('2026-01-01'));

        $rows = $this->pdo->query("SELECT description, context FROM event_log WHERE event_type = 'rental_bookings_purged'")
            ->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(1, $rows);
        $this->assertSame(
            ['count' => 1, 'cutoff' => '2018-08-31', 'references' => ['LOC-2A3B4C']],
            json_decode((string) $rows[0]['context'], true)
        );
        $text = (string) $rows[0]['description'] . (string) $rows[0]['context'];
        foreach (['Jeanne', 'Martin', 'jeanne@example.be', '495', 'Nulle Part'] as $personal) {
            $this->assertStringNotContainsString($personal, $text);
        }
    }

    // ── The last fact, not the departure (#1533) ────────────────────────

    public function testABookingReceivedRecentlyAndMovedTo2010Survives(): void
    {
        // Received within the retention, its stay then moved far back.
        $booking = $this->createBooking('LOC-4C5D6E', '2025-07-01', '2025-07-04', BookingStatus::CONFIRMED);
        $this->bookingRepository->setStay($booking->id, '2010-01-01', '2010-01-02', 1, 20);

        $this->assertSame(0, $this->service->purge(new \DateTimeImmutable('2026-01-01')));
        $this->assertSame(1, $this->countBookings());
    }

    public function testAnOldBookingWithARecentHistoryEntrySurvives(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->historyEntryAt($booking->id, '2024-03-01 09:00:00');

        $this->assertSame(0, $this->service->purge(new \DateTimeImmutable('2026-01-01')));
        $this->assertSame(1, $this->countBookings());
    }

    public function testAHistoryEntryOnTheCutoffDayItselfIsOutOfRetention(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->historyEntryAt($booking->id, '2018-08-31 23:59:59');

        $this->assertSame(1, $this->service->purge(new \DateTimeImmutable('2026-01-01')));
    }

    public function testAnOldBookingWithARecentFinalStateSurvives(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04', BookingStatus::CONFIRMED);
        $this->bookingRepository->setStatus(
            $booking->id,
            BookingStatus::CLOSED,
            new \DateTimeImmutable('2023-05-02 08:00')
        );

        $this->assertSame(0, $this->service->purge(new \DateTimeImmutable('2026-01-01')));
    }

    public function testAnOldBookingWithNoActivityDuringTheRetentionIsStillPurged(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->historyEntryAt($booking->id, '2018-07-05 10:00:00');

        $this->assertSame(1, $this->service->purge(new \DateTimeImmutable('2026-01-01')));
        $this->assertSame(0, $this->countBookings());
    }

    public function testAnOldBookingWithAPaymentWithinTheRetentionSurvives(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->payments->ensureReceivable($booking, $this->paymentSettings());
        $this->imputePayment($booking, '2022-10-03');

        $this->assertSame(0, $this->service->purge(new \DateTimeImmutable('2026-01-01')));
        $this->assertSame(1, $this->countReceivables());
    }

    public function testAnOldBookingWhosePaymentIsOutOfRetentionTooIsPurged(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->payments->ensureReceivable($booking, $this->paymentSettings());
        $this->imputePayment($booking, '2018-07-10');

        $this->assertSame(1, $this->service->purge(new \DateTimeImmutable('2026-01-01')));
        $this->assertSame(0, $this->countReceivables());
    }

    /**
     * What Finance's own purge leaves behind: the movement is gone, the
     * receivable keeps only the amount it had allocated (#1828).
     */
    private function financePurgesThePayments(): void
    {
        $this->pdo->exec('DELETE FROM finance_receivable_allocations');
        $this->pdo->exec('DELETE FROM finance_transactions');
        $this->pdo->exec('UPDATE finance_expected_receivables SET purged_allocated_cents = 45000');
    }

    private function lastPaymentOn(RentalBooking $booking): ?string
    {
        $value = $this->pdo->query('SELECT last_payment_on FROM rental_bookings WHERE id = ' . $booking->id)
            ->fetchColumn();

        return $value === false || $value === null ? null : substr((string) $value, 0, 10);
    }

    public function testAPaymentFinanceHasPurgedStillKeepsTheBookingForItsOwnRetention(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->payments->ensureReceivable($booking, $this->paymentSettings());
        $this->imputePayment($booking, '2022-10-03');

        // The night the payment is still in Finance: nothing goes, and the
        // date is kept on the booking.
        $this->assertSame(0, $this->service->purge(new \DateTimeImmutable('2026-01-01')));
        $this->assertSame('2022-10-03', $this->lastPaymentOn($booking));

        // Finance then lets the movement go, on its shorter retention.
        $this->financePurgesThePayments();

        $this->assertSame(0, $this->service->purge(new \DateTimeImmutable('2026-01-02')));
        $this->assertSame(1, $this->countBookings());
        $this->assertSame('2022-10-03', $this->lastPaymentOn($booking), 'a purged entry must not erase the date');
    }

    public function testTheBookingGoesOnceTheKeptPaymentIsOutOfRetentionToo(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->payments->ensureReceivable($booking, $this->paymentSettings());
        $this->imputePayment($booking, '2018-07-10');
        $this->service->recordPaymentFacts();
        $this->financePurgesThePayments();

        $this->assertSame(1, $this->service->purge(new \DateTimeImmutable('2026-01-01')));
        $this->assertSame(0, $this->countBookings());
    }

    public function testTheRecordedPaymentDateOnlyMovesForward(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->payments->ensureReceivable($booking, $this->paymentSettings());
        $this->imputePayment($booking, '2022-10-03');
        $this->service->recordPaymentFacts();

        $this->bookingRepository->recordLastPayment($booking->id, '2020-01-01');
        $this->assertSame('2022-10-03', $this->lastPaymentOn($booking));

        $this->bookingRepository->recordLastPayment($booking->id, '2023-02-02');
        $this->assertSame('2023-02-02', $this->lastPaymentOn($booking));
    }

    public function testABookingWithNoPaymentRecordsNoDate(): void
    {
        $booking = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');
        $this->payments->ensureReceivable($booking, $this->paymentSettings());

        $this->service->recordPaymentFacts();

        $this->assertNull($this->lastPaymentOn($booking));
    }

    /** A payment matched to the booking's receivable by its communication, booked on $date. */
    private function imputePayment(RentalBooking $booking, string $date): void
    {
        $yearId = (int) $this->pdo->query("SELECT id FROM scout_years WHERE label = '2018-2019'")->fetchColumn();
        $transactionId = (new TransactionRepository($this->pdo, $this->encryption))->create(
            $this->accountId,
            $yearId,
            null,
            $date,
            'Location',
            450.00,
            null,
            null,
            'import',
            null,
            'Jeanne Martin'
        );
        $receivableId = (int) $this->pdo->query(
            "SELECT id FROM finance_expected_receivables WHERE source_module = 'rental' AND source_reference_id = "
            . $booking->id . ' ORDER BY id LIMIT 1'
        )->fetchColumn();
        $stmt = $this->pdo->prepare(
            'INSERT INTO finance_receivable_allocations'
            . " (transaction_id, receivable_id, amount_cents, source, created_at) VALUES (?, ?, 45000, 'auto', ?)"
        );
        $stmt->execute([$transactionId, $receivableId, $date . ' 06:00:00']);
    }

    private function historyEntryAt(int $bookingId, string $at): void
    {
        RentalTestHelper::bookingAudit($this->pdo, $this->encryption)->record(
            $bookingId,
            BookingAudit::STATUS_CHANGED,
            'Demande reçue',
            'Confirmé',
            null,
            7
        );
        $stmt = $this->pdo->prepare('UPDATE entity_changes SET created_at = ? WHERE entity_id = ? AND entity_type = ?');
        $stmt->execute([$at, $bookingId, BookingAudit::ENTITY_TYPE]);
    }

    // ── The statistics keep working afterwards (§6.34) ──────────────────

    private function statistics(): RentalStatisticsService
    {
        return new RentalStatisticsService($this->bookingRepository, $this->aggregateRepository);
    }

    public function testTheYearsFiguresCountLiveBookings(): void
    {
        $this->createBooking('LOC-3B4C5D', '2025-07-01', '2025-07-04');

        $stats = $this->statistics()->forAsset($this->assetId, new \DateTimeImmutable('2025-12-01'));

        $this->assertSame(3, $stats['occupied_days']);
        $this->assertSame(45000, $stats['revenue_cents']);
    }

    public function testTheYearsRevenueDoesNotDropToZeroOnTheMorningOfThePurge(): void
    {
        // The failure this whole design exists to prevent.
        $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04');

        $before = $this->statistics()->forAsset($this->assetId, new \DateTimeImmutable('2018-12-01'));
        $this->service->purge(new \DateTimeImmutable('2026-01-01'));
        $after = $this->statistics()->forAsset($this->assetId, new \DateTimeImmutable('2018-12-01'));

        $this->assertSame($before['revenue_cents'], $after['revenue_cents']);
        $this->assertSame($before['occupied_days'], $after['occupied_days']);
    }

    public function testNothingIsCountedTwiceWhileTheBookingIsStillAlive(): void
    {
        // The aggregate is written AS the booking is deleted, so a live
        // booking never has one.
        $this->createBooking('LOC-3B4C5D', '2025-07-01', '2025-07-04');

        $stats = $this->statistics()->forAsset($this->assetId, new \DateTimeImmutable('2025-12-01'));

        $this->assertSame(45000, $stats['revenue_cents']);
        $this->assertSame(0, $this->aggregateRepository->countForAsset($this->assetId));
    }

    public function testARefusedRequestIsCountedAsPendingNeverAsRevenue(): void
    {
        $this->createBooking('LOC-3B4C5E', '2025-08-01', '2025-08-04', BookingStatus::REFUSED, 45000);

        $stats = $this->statistics()->forAsset($this->assetId, new \DateTimeImmutable('2025-12-01'));

        $this->assertSame(0, $stats['revenue_cents']);
        $this->assertSame(0, $stats['occupied_days']);
    }

    public function testARequestAwaitingAnAnswerIsCountedAsPending(): void
    {
        $this->createBooking('LOC-2025-0003', '2025-08-01', '2025-08-04', BookingStatus::RECEIVED, null);

        $stats = $this->statistics()->forAsset($this->assetId, new \DateTimeImmutable('2025-12-01'));

        $this->assertSame(1, $stats['pending']);
    }

    public function testAStayInAnotherYearIsNotCountedInThisOne(): void
    {
        $this->createBooking('LOC-2024-0001', '2024-07-01', '2024-07-04');

        $stats = $this->statistics()->forAsset($this->assetId, new \DateTimeImmutable('2025-12-01'));

        $this->assertSame(0, $stats['revenue_cents']);
    }

    /**
     * `entity_changes` carries no foreign key on purpose (§8.66), so
     * nothing about a booking's history cascades when the booking goes.
     * A purge that forgot it would leave a timeline of a stay that no
     * longer exists, under an id the next booking will be handed.
     */
    public function testThePurgeTakesTheBookingsChangeHistoryWithIt(): void
    {
        $bookingId = $this->createBooking('LOC-2A3B4C', '2018-07-01', '2018-07-04')->id;
        // Written while the stay was still within the retention: a recent
        // entry would keep the booking (#1533).
        $this->historyEntryAt($bookingId, '2018-07-05 10:00:00');
        $this->assertCount(
            1,
            RentalTestHelper::bookingHistory($this->pdo, $this->encryption, $bookingId)
        );

        $this->service->purge(new \DateTimeImmutable('2026-01-01'));

        $this->assertSame(
            [],
            RentalTestHelper::bookingHistory($this->pdo, $this->encryption, $bookingId)
        );
    }
}
