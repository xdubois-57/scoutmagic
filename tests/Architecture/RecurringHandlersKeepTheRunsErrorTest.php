<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Every recurring chain moved onto Core\Scheduler\RecurringRun (issue
 * #1601) keeps the run's own error when the run AND its re-arm fail.
 *
 * Each handler runs against a database that has no table at all: the
 * run fails on its first query (or on the settings, which refuse every
 * read, or on the journal, which refuses every ordinary line), and the
 * re-arm fails on `scheduled_actions`. What must come out
 * is the run's error — never one naming `scheduled_actions` — and the lost
 * re-arm must be journaled on its own line, under the handler's category
 * and task key.
 *
 * The companion RearmOutsideBareFinallyTest keeps the shape from coming
 * back in a handler this list does not name.
 */
#[Group('database')]
final class RecurringHandlersKeepTheRunsErrorTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<TaskHandlerInterface>, string, string, array<string, mixed>}>
     */
    public static function handlers(): iterable
    {
        $core = [
            \Core\File\Task\PurgeDataMigrationDepositsHandler::class,
            \Core\Import\Task\PurgeImportsHandler::class,
            \Core\Maintenance\Task\CheckHostSecurityHandler::class,
            \Core\Notification\Task\PruneShutOutPushDevicesHandler::class,
            \Core\Privacy\Request\Copy\Task\PurgePrivacyExportsHandler::class,
            \Core\Privacy\Task\PurgeFormerMembersHandler::class,
            \Core\Privacy\Task\PurgePolicyAcknowledgementsHandler::class,
            \Core\Security\Task\PurgeExpiredPasswordResetTokensHandler::class,
            \Core\Security\Task\PurgeSessionFilesHandler::class,
            \Core\Security\Task\RetireDetachedCredentialsHandler::class,
            \Core\Security\Firewall\Task\PurgeFirewallHandler::class,
            \Core\Security\Firewall\Task\DownloadBlocklistHandler::class,
            \Core\Statistics\Task\SendStatisticsHandler::class,
            \Core\Support\Task\PurgeSupportPackagesHandler::class,
        ];
        foreach ($core as $class) {
            yield $class => [$class, 'core', $class::TASK_KEY, []];
        }

        $modules = [
            \Modules\DataMigration\Task\PurgeUploadsHandler::class => 'data_migration',
            \Modules\News\Task\SendResponseDigestHandler::class => 'news',
            \Modules\OfficialDocuments\Task\PurgeHealthSheetsHandler::class => 'official_documents',
            \Modules\Registration\Task\AutoAcceptRequestsHandler::class => 'registration',
            \Modules\Registration\Task\SendDecisionEmailsHandler::class => 'registration',
            \Modules\SosStaff\Task\ReconcileRedirectHandler::class => 'sos_staff',
            \Modules\SosStaff\Task\PurgeOnCallHandler::class => 'sos_staff',
            \Modules\SupportDashboard\Task\FinalizeMonthlyAggregateHandler::class => 'support_dashboard',
            \Modules\SupportDashboard\Task\PurgeInstallationsHandler::class => 'support_dashboard',
            \Modules\SupportDashboard\Task\PurgeRateLimitsHandler::class => 'support_dashboard',
            \Modules\SupportDashboard\Task\PurgeTicketsHandler::class => 'support_dashboard',
            \Modules\TestTools\Task\PurgeCapturedEmailsHandler::class => 'test_tools',
            \Modules\UsageStats\Task\PurgePageViewsHandler::class => 'usage_stats',
            \Modules\Finance\Task\ReconcileReceivablesHandler::class => 'finance',
            \Modules\Finance\Task\PurgeCampaignFilesHandler::class => 'finance',
            \Modules\Finance\Task\RemoveFallbackKeyMovementsHandler::class => 'finance',
            \Modules\Finance\Task\IndexCommunicationsHandler::class => 'finance',
            // Each module's migration of issue #1733 shares the run of
            // Core\File\Task\EncryptStoredDocumentsHandler; all four go.
            \Modules\Camps\Task\EncryptDocumentsHandler::class => 'camps',
            \Modules\Rental\Task\EncryptDocumentsHandler::class => 'rental',
            \Modules\MassMail\Task\EncryptAttachmentsHandler::class => 'mass_mail',
            \Modules\InboundMail\Task\EncryptAttachmentsHandler::class => 'inbound_mail',
        ];
        foreach ($modules as $class => $category) {
            yield $class => [$class, $category, $class::TASK_KEY, []];
        }

        // Their task key is a literal of the handler, not a constant.
        yield \Modules\Registration\Task\ReenrollmentCampaignHandler::class => [
            \Modules\Registration\Task\ReenrollmentCampaignHandler::class,
            'registration',
            'reenrollment_campaign',
            [],
        ];
        yield \Modules\Finance\Task\PurgeOldMovementsHandler::class => [
            \Modules\Finance\Task\PurgeOldMovementsHandler::class,
            'finance',
            'purge_old_movements',
            [],
        ];
    }

    /**
     * @param class-string<TaskHandlerInterface> $class
     * @param array<string, mixed> $payload
     */
    #[DataProvider('handlers')]
    public function testARunAndARearmThatBothFailLeaveTheRunsError(
        string $class,
        string $category,
        string $taskKey,
        array $payload
    ): void {
        $journaled = [];
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willReturnCallback(
            static function (string $logged, string $type, string $level, string $description, array $context = [])
                use (&$journaled): void {
                $journaled[] = ['category' => $logged, 'type' => $type, 'context' => $context];
                // The journal shares the database that went away: any
                // ordinary line a run writes fails like its queries do.
                if ($type !== 'task_rearm_failed') {
                    throw new \RuntimeException('journal unavailable');
                }
            }
        );

        $thrown = null;
        try {
            $this->handler($class)->handle($payload, $this->failingContext($journal, $class));
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'the run\'s failure propagates');
        $this->assertStringNotContainsString(
            'scheduled_actions',
            $thrown->getMessage(),
            'the error that propagates is the run\'s, not the re-arm\'s'
        );

        $rearm = array_values(array_filter(
            $journaled,
            static fn(array $line): bool => $line['type'] === 'task_rearm_failed'
        ));
        $this->assertCount(1, $rearm, 'the lost re-arm is journaled on its own line');
        $this->assertSame($category, $rearm[0]['category']);
        $this->assertSame($taskKey, $rearm[0]['context']['task_key'] ?? null);
        $this->assertSame(\PDOException::class, $rearm[0]['context']['error_class'] ?? null);
    }

    /**
     * A handler moved onto RecurringRun later is a handler this test must
     * also run: the list above may not silently fall behind.
     */
    public function testEveryHandlerGoingThroughRecurringRunIsListed(): void
    {
        $root = dirname(__DIR__, 2);
        $listed = array_map(
            // Where handle() is written: an inherited run is the parent's.
            static fn(array $case): string => (string) (new \ReflectionMethod($case[0], 'handle'))->getFileName(),
            iterator_to_array(self::handlers())
        );
        $listed = array_values(array_unique($listed));
        $found = [];
        foreach (['core', 'modules'] as $directory) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if (
                    $file instanceof \SplFileInfo
                    && $file->getExtension() === 'php'
                    && str_contains((string) file_get_contents($file->getPathname()), 'RecurringRun::run(')
                ) {
                    $found[] = $file->getPathname();
                }
            }
        }
        sort($listed);
        sort($found);

        $this->assertSame($found, $listed);
    }

    private string $storage = '';
    private string|false $errorLog = false;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/scoutmagic-rearm-' . bin2hex(random_bytes(4));
        // What a handler could not even journal goes to the PHP error log.
        $this->errorLog = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog === false ? '' : $this->errorLog);
        if (is_dir($this->storage)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storage, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file instanceof \SplFileInfo && $file->isDir() ? rmdir($file->getPathname()) : unlink((string) $file);
            }
            rmdir($this->storage);
        }
    }

    /**
     * The two purges that touch no table fail where they write their
     * journal line — so each is given something expired to remove first.
     *
     * @param class-string<TaskHandlerInterface> $class
     */
    private function handler(string $class): TaskHandlerInterface
    {
        $expired = time() - 400 * 86400;
        if ($class === \Core\File\Task\PurgeDataMigrationDepositsHandler::class) {
            $directory = (new \Core\File\DataMigrationDeposits($this->storage))->directory();
            mkdir($directory, 0700, true);
            touch($directory . '/deposit.json', $expired);
        }
        if ($class === \Core\Security\Task\PurgeSessionFilesHandler::class) {
            mkdir($this->storage . '/sessions', 0700, true);
            touch($this->storage . '/sessions/sess_expired', $expired);

            return new \Core\Security\Task\PurgeSessionFilesHandler($this->storage . '/sessions');
        }

        return new $class();
    }

    /**
     * A database with no table, settings that refuse every read, a
     * storage directory holding only what handler() put there.
     */
    private function failingContext(JournalService $journal, string $class): TaskContext
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($pdo);

        $settings = $this->createStub(SettingService::class);
        foreach (['get', 'getInt', 'getBool', 'all', 'has', 'set'] as $method) {
            if (method_exists(SettingService::class, $method)) {
                $settings->method($method)->willThrowException(new \RuntimeException('settings unavailable'));
            }
        }

        // This sweep's only work is the notification service's: without a
        // failing one its run would have nothing to fail on.
        $notifications = null;
        if ($class === \Core\Notification\Task\PruneShutOutPushDevicesHandler::class) {
            $notifications = $this->createStub(\Core\Notification\NotificationService::class);
            $notifications->method('pruneDevicesOfShutOutAccounts')
                ->willThrowException(new \RuntimeException('database unavailable'));
        }

        return new TaskContext(
            $connection,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            $this->createStub(MailService::class),
            $journal,
            $settings,
            $this->createStub(UserAccountRepository::class),
            $this->storage,
            $notifications
        );
    }
}
