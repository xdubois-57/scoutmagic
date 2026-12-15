<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Module\ModuleManager;
use Core\Scheduler\TaskCapabilities;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Service\RentalRetentionService;
use Modules\Rental\Task\PurgeRentalBookingsHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * #1806: the retention purge takes a booking's Finance receivables with it,
 * whether or not `finance` is enabled when it runs.
 *
 * A disabled module keeps its data and its schema, so a receivable raised
 * while Finance was on is still there when the booking's retention expires.
 * The purge used to resolve Finance through `TaskContext::getOptional()`,
 * which answers null for a disabled module, and so skipped the deletion:
 * the receivable — its label names the renter — outlived the booking, with
 * a debt the unit was still told it was owed and no deadline left to erase
 * it.
 *
 * Real services all the way down: what matters is that the rows really
 * disappear, and that only this booking's do.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class PurgeRentalBookingsDisabledFinanceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private int $accountId;
    private int $categoryId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->pdo->prepare(
            'INSERT INTO settings (module_id, setting_key, setting_value, setting_type, label, description)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            'rental',
            RentalRetentionService::SETTING_RETENTION_YEARS,
            '7',
            'number',
            'Rétention',
            'Années.',
        ]);

        foreach ([['2017-2018', '2017-09-01', '2018-08-31'], ['2018-2019', '2018-09-01', '2019-08-31']] as $year) {
            $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)')
                ->execute($year);
        }
    }

    private function withFinanceTables(): void
    {
        FinanceTestHelper::createTables($this->pdo);
        $this->pdo->prepare("INSERT INTO finance_accounts (name, account_type) VALUES ('Compte', 'bank')")->execute();
        $this->accountId = (int) $this->pdo->lastInsertId();
        $this->categoryId = FinanceTestHelper::createCategory($this->pdo);
    }

    /**
     * @param string[] $enabledModuleIds
     * @param bool $financeInstalled whether Finance ever was: its tables exist
     */
    private function contextWith(array $enabledModuleIds, bool $financeInstalled): TaskContext
    {
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('getEnabledModuleIds')->willReturn($enabledModuleIds);
        $moduleManager->method('isInstalled')->willReturnCallback(
            static fn (string $moduleId): bool => $moduleId !== 'finance' || $financeInstalled
        );
        $capabilities = new TaskCapabilities($moduleManager);
        $capabilities->register(
            ExpectedReceivableInterface::class,
            'finance',
            fn (): object => FinanceTestHelper::receivableService($this->pdo, $this->encryption)
        );

        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir(),
            null,
            $capabilities
        );
    }

    /** A booking whose retention has long run out. Fictitious data. */
    private function expiredBooking(string $reference): int
    {
        $assetId = (new RentalAssetRepository($this->pdo, $this->encryption))
            ->create('Local', 'Local Saint-Georges', 'local-' . strtolower($reference), 60, 1, '18:00', '11:00', null, true);
        $bookings = new RentalBookingRepository($this->pdo, $this->encryption);
        $created = $bookings->create(
            $assetId,
            $reference,
            '2018-10-05',
            '2018-10-07',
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
            new \DateTimeImmutable('2018-10-05 10:00:00')
        );
        $bookings->setStatus($created['id'], BookingStatus::CLOSED, new \DateTimeImmutable('2018-10-05 10:00:00'));

        return $created['id'];
    }

    private function receivable(string $sourceModule, int $sourceId, string $communication): int
    {
        $repository = new \Modules\Finance\Repository\ExpectedReceivableRepository($this->pdo, $this->encryption);

        return $repository->create(
            $sourceModule,
            $sourceId,
            $this->accountId,
            15000,
            $communication,
            'Jeanne Martin — Local Saint-Georges',
            null,
            $this->categoryId
        );
    }

    /** @return list<array{source_module: string, source_reference_id: int}> */
    private function receivableSources(): array
    {
        /** @var list<array{source_module: string, source_reference_id: int}> $rows */
        $rows = $this->pdo->query(
            'SELECT source_module, source_reference_id FROM finance_expected_receivables ORDER BY id'
        )->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(
            static fn (array $row): array => [
                'source_module' => (string) $row['source_module'],
                'source_reference_id' => (int) $row['source_reference_id'],
            ],
            $rows
        );
    }

    private function bookings(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM rental_bookings')->fetchColumn();
    }

    public function testThePurgeTakesTheReceivablesWithItWhileFinanceIsDisabled(): void
    {
        $this->withFinanceTables();
        $bookingId = $this->expiredBooking('LOC-K7Q2M4');
        $this->receivable('rental', $bookingId, '+++100/0000/00034+++');
        $this->receivable('rental', $bookingId + 1000, '+++200/0000/00068+++');
        $this->receivable('news', $bookingId, '+++300/0000/00005+++');

        (new PurgeRentalBookingsHandler())->handle([], $this->contextWith(['rental'], true));

        $this->assertSame(0, $this->bookings(), 'the booking is purged');
        $this->assertSame(
            [
                ['source_module' => 'rental', 'source_reference_id' => $bookingId + 1000],
                ['source_module' => 'news', 'source_reference_id' => $bookingId],
            ],
            $this->receivableSources(),
            'only this booking\'s receivables go: another booking\'s and another module\'s with the same id stay'
        );
    }

    public function testThePurgeTakesTheReceivablesWithItWhileFinanceIsEnabled(): void
    {
        $this->withFinanceTables();
        $bookingId = $this->expiredBooking('LOC-K7Q2M4');
        $this->receivable('rental', $bookingId, '+++100/0000/00034+++');

        (new PurgeRentalBookingsHandler())->handle([], $this->contextWith(['rental', 'finance'], true));

        $this->assertSame(0, $this->bookings());
        $this->assertSame([], $this->receivableSources());
    }

    /**
     * A site that never had Finance has no `finance_expected_receivables`
     * table: reaching for it would fail the purge of every booking.
     */
    public function testThePurgeStillWorksOnASiteThatNeverInstalledFinance(): void
    {
        $this->expiredBooking('LOC-K7Q2M4');

        (new PurgeRentalBookingsHandler())->handle([], $this->contextWith(['rental'], false));

        $this->assertSame(0, $this->bookings(), 'the booking is purged without touching a table that does not exist');
    }
}
