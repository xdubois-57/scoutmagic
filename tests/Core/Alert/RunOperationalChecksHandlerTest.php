<?php

declare(strict_types=1);

namespace Tests\Core\Alert;

use Core\Alert\AlertSurfaces;
use Core\Alert\Check\BackupAgeCheck;
use Core\Alert\Check\DiskUsageCheck;
use Core\Alert\Check\HttpsCheck;
use Core\Alert\Check\RemoteQuotaCheck;
use Core\Alert\OperationalAlert;
use Core\Alert\OperationalAlertRepository;
use Core\Alert\OperationalAttentionProvider;
use Core\Alert\Task\RunOperationalChecksHandler;
use Core\Attention\AttentionPoint;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Maintenance\Remote\RemoteBackupDestination;
use Core\Scheduler\CoreTaskHandlers;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Storage\Location\Config\GoogleDriveLocationConfig;
use Core\Storage\Location\StorageLocationRepository;
use Core\Storage\Location\StorageLocationType;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The daily pass, and the attention surface that reads what it wrote.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RunOperationalChecksHandlerTest extends TestCase
{
    private \PDO $pdo;
    private string $storagePath;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->storagePath = sys_get_temp_dir() . '/alert_task_test_' . uniqid();
        mkdir($this->storagePath . '/temp', 0755, true);
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->storagePath);
    }

    /**
     * A handler nothing registers is a handler the real cron cannot run —
     * `public/cron.php` fails with "No handler registered" and nothing
     * says so. `CoreTaskHandlers::all()` is what stops that being possible
     * to forget in one of the two entry points but not the other.
     */
    public function testTheHandlerIsRegisteredForBothEntryPoints(): void
    {
        $this->assertSame(
            RunOperationalChecksHandler::class,
            CoreTaskHandlers::all()['operational_checks'] ?? null
        );
    }

    public function testARunEvaluatesTheChecksAndRearmsItself(): void
    {
        $handler = new RunOperationalChecksHandler();
        $handler->handle([], $this->context());

        // Nothing is wrong with this fixture except that it has never
        // backed up, which is a genuine trigger.
        $repository = new OperationalAlertRepository($this->pdo);
        $this->assertSame(
            OperationalAlert::STATE_TRIGGERED,
            $repository->findOrArmed(\Core\Alert\Check\BackupAgeCheck::KEY)->state
        );

        $pending = (new SchedulerRepository($this->pdo))->findByModuleAndKey(
            'core',
            'operational_checks',
            RunOperationalChecksHandler::REFERENCE
        );
        $this->assertNotNull($pending, 'the chain must arm its own successor');
    }

    /**
     * The guard every self-rescheduling handler here carries: a run that
     * overlaps an already-pending occurrence must stand down rather than
     * queue a second chain. Two chains never die on their own — each copy
     * re-arms, so the count stays at N for ever.
     */
    public function testASecondRunDoesNotQueueASecondChain(): void
    {
        $handler = new RunOperationalChecksHandler();
        $handler->handle([], $this->context());
        $handler->handle([], $this->context());

        $count = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'operational_checks' AND status = 'pending'"
        )->fetchColumn();

        $this->assertSame(1, $count);
    }

    /**
     * A destination that is chosen and whose secret no longer decrypts —
     * the master key rotated, or a restore from another installation —
     * cannot be built. The free-space check must then call its reading
     * inconclusive: re-arming would drop a standing alert about an account
     * nobody measured.
     */
    public function testAChosenDestinationThatCannotBeBuiltKeepsTheQuotaAlertStanding(): void
    {
        $written = new EncryptionService(str_repeat('k', 32), str_repeat('b', 32));
        $id = (new StorageLocationRepository($this->pdo, $written))->create(
            StorageLocationType::GoogleDrive,
            'Google Drive',
            new GoogleDriveLocationConfig('client-1', 'dossier-1', '2026-09-01 12:00:00'),
            (string) json_encode(['client_secret' => 's', 'refresh_token' => 'jeton', 'account' => 'u@example.org'])
        );
        $context = $this->context(new EncryptionService(str_repeat('z', 32), str_repeat('y', 32)));
        RemoteBackupDestination::register($context->settings);
        $context->settings->setInternal(RemoteBackupDestination::LOCATION_SETTING, (string) $id);
        $alerts = new OperationalAlertRepository($this->pdo);
        $alerts->markTriggered(RemoteQuotaCheck::KEY, '98 %');

        (new RunOperationalChecksHandler())->handle([], $context);

        $alert = $alerts->findOrArmed(RemoteQuotaCheck::KEY);
        $this->assertSame(OperationalAlert::STATE_TRIGGERED, $alert->state);
        $this->assertSame('98 %', $alert->lastValue);
    }

    // ————— Le point d'attention —————

    public function testTriggeredAlertsBecomeAttentionPointsCarryingTheirReading(): void
    {
        (new OperationalAlertRepository($this->pdo))->markTriggered('disk_usage', '92 %');

        $points = (new OperationalAttentionProvider(
            new OperationalAlertRepository($this->pdo),
            ['disk_usage' => 'Espace disque']
        ))->collect(1);

        $this->assertCount(1, $points);
        $this->assertSame('Espace disque : 92 %', $points[0]->title);
        $this->assertSame(AttentionPoint::SEVERITY_URGENT, $points[0]->severity);
    }

    /**
     * Issue #2104 — the web server's rules reach the attention page for
     * superadmins only; the composition root passes the same keys.
     */
    public function testTheWebServerAlertsAreMarkedForSuperadmins(): void
    {
        $repository = new OperationalAlertRepository($this->pdo);
        $repository->markTriggered(\Core\Alert\Check\WebServerRulesCheck::KEY, 'servi : error_log');
        $repository->markTriggered('disk_usage', '92 %');

        $points = (new OperationalAttentionProvider(
            $repository,
            AlertSurfaces::labels(),
            AlertSurfaces::destinations(),
            AlertSurfaces::superadminOnlyKeys(),
            AlertSurfaces::superadminReadingKeys()
        ))->collect(1);

        $byTitle = [];
        foreach ($points as $point) {
            $byTitle[$point->title] = $point->roleMin;
        }
        ksort($byTitle);
        $this->assertSame(
            ['Espace disque : 92 %' => null, 'Règles du serveur web : servi : error_log' => 'superadmin'],
            $byTitle
        );
        $this->assertStringContainsString(
            'AlertSurfaces::superadminReadingKeys()',
            (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php')
        );
    }

    /**
     * Issue #1358 — « Points d'attention » is `role_min: admin`, and a host
     * security reading (the exact PHP version, its count of CVSS ≥ 7
     * advisories) is for superadmins alone, like every other surface of it.
     * The composition root passes the same keys, so a chef d'unité never
     * reads it here while the other alerts still show.
     */
    public function testTheAttentionPageNeverShowsAHostSecurityAlert(): void
    {
        $repository = new OperationalAlertRepository($this->pdo);
        $hostKey = array_key_first(\Core\Maintenance\Health\Security\HostSecurityAlertCheck::labels());
        $this->assertIsString($hostKey);
        $repository->markTriggered($hostKey, '8.4.1 — 3 avis de sécurité CVSS ≥ 7');
        $repository->markTriggered('disk_usage', '92 %');

        $points = (new OperationalAttentionProvider(
            $repository,
            AlertSurfaces::labels(),
            AlertSurfaces::destinations(),
            AlertSurfaces::superadminOnlyKeys()
        ))->collect(1);

        $this->assertCount(1, $points);
        $this->assertSame('Espace disque : 92 %', $points[0]->title);
        $this->assertSame(
            array_keys(\Core\Maintenance\Health\Security\HostSecurityAlertCheck::labels()),
            AlertSurfaces::superadminOnlyKeys()
        );
        $this->assertStringContainsString('AlertSurfaces::superadminOnlyKeys()', (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php'));
    }

    /**
     * The default destination, and the eleven checks it is right for.
     *
     * The backup age and the cron stamp live on the maintenance page, so a
     * reader who follows this link arrives at the thing the alert is about.
     * The disk figure used to be the example here; it left that page for
     * Configuration › Stockage, and has a destination of its own (#649).
     */
    public function testAnAlertWithNoDestinationOfItsOwnOpensTheMaintenancePage(): void
    {
        (new OperationalAlertRepository($this->pdo))->markTriggered(BackupAgeCheck::KEY, '9 jours');

        $points = (new OperationalAttentionProvider(
            new OperationalAlertRepository($this->pdo),
            [BackupAgeCheck::KEY => 'Sauvegarde'],
            AlertSurfaces::destinations()
        ))->collect(1);

        $this->assertSame('/config/maintenance', $points[0]->actionUrl);
        $this->assertSame('Ouvrir la maintenance', $points[0]->actionLabel);
    }

    /**
     * Issue #352 — the fix has to reach the people already living with
     * the alert, and this page is the only surface that can.
     *
     * `AlertReading::actionUrl` is read by
     * `OperationalAlertService::notify()` alone, which fires once on the
     * armed→triggered transition. An installation whose HTTPS is
     * terminated in front of it is *already* triggered and cannot re-arm
     * without first enabling the setting the help topic explains — so it
     * can never earn a fresh notification carrying the new link. What it
     * has is this page, which used to send every alert to
     * `/config/maintenance`: a page that restates the reading, when the
     * reading was never what was wrong.
     */
    public function testTheHttpsAlertSendsTheAttentionPageToItsHelpTopicToo(): void
    {
        (new OperationalAlertRepository($this->pdo))->markTriggered(
            HttpsCheck::KEY,
            'dernier accès non sécurisé il y a moins d\'une heure'
        );

        $points = (new OperationalAttentionProvider(
            new OperationalAlertRepository($this->pdo),
            AlertSurfaces::labels(),
            AlertSurfaces::destinations()
        ))->collect(1);

        $this->assertCount(1, $points);
        $this->assertSame(
            'Connexion sécurisée : dernier accès non sécurisé il y a moins d\'une heure',
            $points[0]->title
        );
        $this->assertSame(HttpsCheck::HELP_PATH, $points[0]->actionUrl);
        $this->assertSame(HttpsCheck::HELP_LABEL, $points[0]->actionLabel);

        // And it says what to check and how it clears (#751).
        $this->assertStringContainsString('24 heures', $points[0]->why);
        $this->assertStringNotContainsString('La page Maintenance', $points[0]->why);
    }

    /**
     * The two surfaces name the same destination, and cannot drift.
     *
     * They are built from opposite ends — the notification from the
     * check's own reading, this page from a map of stored rows — so
     * nothing but this holds them together. The constants make a silent
     * divergence impossible; this makes an intentional one visible.
     */
    public function testBothSurfacesSendTheHttpsAlertToTheSamePlace(): void
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        $reading = (new HttpsCheck(new \Core\Http\InsecureBrowserAccess($settings)))->read();

        $destination = AlertSurfaces::destinations()[HttpsCheck::KEY];

        $this->assertSame($reading->actionUrl, $destination['path']);
        $this->assertSame($reading->actionLabel, $destination['label']);
    }

    /**
     * The disk alert too, on both surfaces (issue #649): the notification's
     * button and the attention page's both lead to the storage dashboard,
     * which shows the disk — neither to the maintenance page, which no
     * longer does.
     */
    public function testBothSurfacesSendTheDiskAlertToTheStorageDashboard(): void
    {
        $repository = new OperationalAlertRepository($this->pdo);
        $repository->markTriggered(DiskUsageCheck::KEY, '92 %');

        $points = (new OperationalAttentionProvider(
            $repository,
            AlertSurfaces::labels(),
            AlertSurfaces::destinations()
        ))->collect(1);

        $this->assertCount(1, $points);
        $this->assertSame(DiskUsageCheck::STORAGE_PATH, $points[0]->actionUrl);
        $this->assertSame(DiskUsageCheck::ACTION_LABEL, $points[0]->actionLabel);
        $this->assertStringNotContainsString('Maintenance', $points[0]->why);
        $this->assertSame('/config/stockage', DiskUsageCheck::STORAGE_PATH);
        // And says whose page it is: a chef d.unité gets no button to it
        // (review of #672), so the sentence is what tells them.
        $this->assertStringContainsString('super-administrateur', $points[0]->why);
    }

    /** An armed alert is not a current problem and must not be listed. */
    public function testArmedAlertsProduceNoAttentionPoint(): void
    {
        $repository = new OperationalAlertRepository($this->pdo);
        $repository->markTriggered('disk_usage', '92 %');
        $repository->markArmed('disk_usage', '40 %');

        $this->assertSame([], (new OperationalAttentionProvider($repository))->collect(1));
    }

    /**
     * An operational alert is a fact about the installation, not about a
     * scout year — the disk does not empty itself in September.
     */
    public function testTheScoutYearMakesNoDifference(): void
    {
        (new OperationalAlertRepository($this->pdo))->markTriggered('cron_silent', '72 h');
        $provider = new OperationalAttentionProvider(new OperationalAlertRepository($this->pdo));

        $this->assertCount(1, $provider->collect(1));
        $this->assertCount(1, $provider->collect(9999));
    }

    private function context(?EncryptionService $encryption = null): TaskContext
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        foreach (['auto_update_enabled', 'auto_update_level', \Core\Storage\DiskBudget::QUOTA_SETTING] as $key) {
            $settings->register($key, '', 'text', $key, $key);
        }

        return new TaskContext(
            connection: $this->connection(),
            encryption: $encryption ?? $this->createStub(EncryptionService::class),
            mailService: $this->createStub(\Core\Mail\MailService::class),
            journal: new JournalService(new JournalRepository($this->pdo)),
            settings: $settings,
            userAccounts: $this->createStub(\Core\Security\UserAccountRepository::class),
            storagePath: $this->storagePath,
            notifications: null
        );
    }

    private function connection(): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);

        return $connection;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir((string) $item) : @unlink((string) $item);
        }
        @rmdir($dir);
    }
}
