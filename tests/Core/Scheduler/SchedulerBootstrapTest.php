<?php

declare(strict_types=1);

namespace Tests\Core\Scheduler;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Cookie\CookieConsentService;
use Core\Database\Connection;
use Core\Database\MigrationRunner;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Module\ModuleManager;
use Core\Module\ModuleRegistryRepository;
use Core\Scheduler\CoreTaskHandlers;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerRunner;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Core\Security\UserAccountRepository;
use Core\View\MenuBuilder;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The shared scheduler bootstrap (public/scheduler-bootstrap.php), pinned
 * two ways.
 *
 * PARITY, at the source level: both entry points delegate the scheduler's
 * whole wiring to the one shared function and register nothing of their
 * own — the guarantee that ended the entry-point drift family (§8.17:
 * create_backup missing under cron, rental reminders without Finance
 * under cron, an empty consumer registry under cron).
 *
 * BEHAVIOUR, by actually calling the function: the capabilities resolve
 * against real module enablement, every core handler is registered, and
 * the sync factory builds a handler whose registry holds the consumers in
 * the order the mailbox rules require.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SchedulerBootstrapTest extends TestCase
{
    private static function publicSource(string $file): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/public/' . $file);
        self::assertNotFalse($contents);

        return $contents;
    }

    // ── Parity, at the source level ─────────────────────────────────────

    /**
     * @return array<string, array{string}>
     */
    public static function entryPoints(): array
    {
        return ['web' => ['index.php'], 'cron' => ['cron.php']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('entryPoints')]
    public function testBothEntryPointsDelegateToTheSharedBootstrap(string $file): void
    {
        $source = self::publicSource($file);

        $this->assertStringContainsString("require_once __DIR__ . '/scheduler-bootstrap.php';", $source);
        $this->assertStringContainsString('scoutmagicBootstrapScheduler(', $source);
        $this->assertStringContainsString("define('SCOUTMAGIC_ENTRYPOINT', true);", $source);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('entryPoints')]
    public function testNoEntryPointWiresTheSchedulerItselfAnyMore(string $file): void
    {
        // Any of these re-grown in an entry point is the drift coming
        // back: a handler, a context or a core registration that exists on
        // one trigger and not the other.
        $source = self::publicSource($file);

        // `->` included so a docblock MENTIONING a method ("no manual
        // registerHandler() call needed") never trips this.
        $this->assertStringNotContainsString('->registerHandler(', $source, $file);
        $this->assertStringNotContainsString('->registerHandlerFactory(', $source, $file);
        $this->assertStringNotContainsString('->setTaskContext(', $source, $file);
        $this->assertStringNotContainsString('->setModuleManager(', $source, $file);
        $this->assertStringNotContainsString('CoreTaskHandlers::registerAll(', $source, $file);

        // #232. A recurring task is SEEDED by a static
        // `Handler::bootstrap($schedulerService)`, which is none of the
        // arrow-calls above and so slipped past this test entirely:
        // `expire_rental_holds` sat in index.php's own body, and a site
        // reached only by its crontab never queued it once. Every seed
        // belongs to the shared root, where both entry points reach it.
        $this->assertDoesNotMatchRegularExpression(
            '/::bootstrap\(\s*\$schedulerService/',
            $source,
            $file . ' seeds a recurring task itself; that belongs in scheduler-bootstrap.php.'
        );
    }

    public function testTheBootstrapFileRefusesADirectWebHit(): void
    {
        // The guard must be the first executable statement, before the
        // function definition — and the .htaccess belt-and-braces block
        // must name the file, like cron.php's.
        $bootstrap = self::publicSource('scheduler-bootstrap.php');
        $guard = strpos($bootstrap, "if (!defined('SCOUTMAGIC_ENTRYPOINT'))");
        $function = strpos($bootstrap, 'function scoutmagicBootstrapScheduler(');

        $this->assertIsInt($guard);
        $this->assertIsInt($function);
        $this->assertLessThan($function, $guard);

        $this->assertStringContainsString(
            '<Files "scheduler-bootstrap.php">',
            self::publicSource('.htaccess')
        );
    }

    // ── Behaviour, by calling the function ──────────────────────────────

    /**
     * @param string[] $enabledModuleIds
     * @return array{runner: SchedulerRunner, context: TaskContext}
     */
    private function bootstrap(array $enabledModuleIds, ?\PDO $existing = null): array
    {
        if (!defined('SCOUTMAGIC_ENTRYPOINT')) {
            define('SCOUTMAGIC_ENTRYPOINT', true);
        }
        require_once dirname(__DIR__, 3) . '/public/scheduler-bootstrap.php';

        // A second pass over the same database is what every request after
        // the first one is: $existing keeps the registry it already has.
        $pdo = $existing ?? DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $settingService = new SettingService(new SettingRepository($pdo));
        $journalService = new JournalService(new JournalRepository($pdo));
        $registryRepo = new ModuleRegistryRepository($pdo);

        // loadEnabledModules() auto-activates enabled_by_default modules
        // that have no registry row yet, and activation runs their schema
        // migration — answered here by a mock reporting "complete, nothing
        // done", since this SQLite database has no module tables to write.
        $migrationRunner = $this->createStub(MigrationRunner::class);
        $migrationRunner->method('migrate')->willReturn(new \Core\Database\MigrationResult([], []));

        $moduleManager = new ModuleManager(
            dirname(__DIR__, 3) . '/modules',
            $settingService,
            new CookieConsentService(),
            new MenuBuilder(Role::SUPERADMIN),
            $registryRepo,
            $journalService,
            new Router()
        );
        foreach ($existing === null ? $enabledModuleIds : [] as $moduleId) {
            // installed_version far ahead, so loadEnabledModules() never
            // tries to migrate a module schema into this SQLite database.
            $pdo->exec("INSERT INTO module_registry (module_id, enabled, installed_version) VALUES ('{$moduleId}', 1, '999.0.0')");
        }
        $moduleManager->loadEnabledModules();

        $schedulerRepo = new SchedulerRepository($pdo);
        $runner = new SchedulerRunner($schedulerRepo, $journalService);

        $context = scoutmagicBootstrapScheduler(
            $runner,
            new SchedulerService($schedulerRepo),
            $moduleManager,
            Connection::withPdo($pdo),
            $encryption,
            $this->createStub(MailService::class),
            $journalService,
            $settingService,
            new UserAccountRepository($pdo, $encryption),
            sys_get_temp_dir(),
            null
        );

        return ['runner' => $runner, 'context' => $context];
    }

    public function testEveryCoreHandlerIsRegistered(): void
    {
        ['runner' => $runner] = $this->bootstrap([]);

        $property = new \ReflectionProperty(SchedulerRunner::class, 'handlers');
        $registered = array_keys($property->getValue($runner));

        foreach (array_keys(CoreTaskHandlers::all()) as $taskKey) {
            $this->assertContains('core::' . $taskKey, $registered);
        }
    }

    public function testTheLlmCapabilityResolvesExactlyWhenTheModuleIsEnabled(): void
    {
        ['context' => $with] = $this->bootstrap(['llm_connector']);
        ['context' => $without] = $this->bootstrap([]);

        $this->assertInstanceOf(
            \Modules\LlmConnector\Api\LlmConnectorInterface::class,
            $with->getOptional(\Modules\LlmConnector\Api\LlmConnectorInterface::class)
        );
        $this->assertNull($without->getOptional(\Modules\LlmConnector\Api\LlmConnectorInterface::class));
    }

    public function testCapabilitiesBootstrapSeedsLlmBeforeAnyConfigurationPageIsOpened(): void
    {
        ['context' => $context] = $this->bootstrap(['llm_connector']);
        $task = SchedulerService::forPdo($context->connection->getPdo())
            ->find('llm_connector', 'refresh_models', 'weekly');

        self::assertNotNull($task);
        self::assertLessThanOrEqual(time(), strtotime($task['run_at']));
    }

    public function testCapabilitiesBootstrapDoesNotSeedADisabledLlmModule(): void
    {
        ['context' => $context] = $this->bootstrap([]);

        self::assertNull(SchedulerService::forPdo($context->connection->getPdo())
            ->find('llm_connector', 'refresh_models', 'weekly'));
    }

    public function testTheFinanceAndInboundMailCapabilitiesResolveWhenEnabled(): void
    {
        ['context' => $context] = $this->bootstrap(['finance', 'inbound_mail']);

        $this->assertInstanceOf(
            \Modules\Finance\Api\ExpectedReceivableInterface::class,
            $context->getOptional(\Modules\Finance\Api\ExpectedReceivableInterface::class)
        );
        $this->assertInstanceOf(
            \Modules\Finance\Api\SepaQrCodeInterface::class,
            $context->getOptional(\Modules\Finance\Api\SepaQrCodeInterface::class)
        );
        $this->assertInstanceOf(
            \Modules\InboundMail\Api\InboundMailInterface::class,
            $context->getOptional(\Modules\InboundMail\Api\InboundMailInterface::class)
        );
    }

    /**
     * Issue #1448: the Staff d'U responsable the SOS page resolves the
     * default number to is on the scheduled path too, built by the
     * trombinoscope as the page's is. (The module is enabled by default, so
     * there is no « without » here: TaskCapabilitiesTest holds the live
     * enablement guard for every capability alike.)
     */
    public function testTheSectionResponsableHookIsOnTheScheduledPath(): void
    {
        ['context' => $context] = $this->bootstrap(['trombinoscope']);

        $this->assertInstanceOf(
            \Modules\Trombinoscope\Service\TrombinoscopeService::class,
            $context->getOptional(\Core\Module\SectionResponsableProvider::class)
        );
    }

    /**
     * Issue #1476: the ICS builder SendPendingTicketsHandler asks for was
     * registered by nobody on the scheduled path. (The calendar is enabled
     * by default, so there is no « without » here: TaskCapabilitiesTest
     * holds the live enablement guard for every capability alike.)
     */
    public function testTheIcsFeedBuilderIsOnTheScheduledPath(): void
    {
        ['context' => $context] = $this->bootstrap(['calendar']);

        $this->assertInstanceOf(
            \Modules\Calendar\Service\IcsBuilder::class,
            $context->getOptional(\Modules\Calendar\Api\IcsFeedBuilderInterface::class)
        );
    }

    public function testTheRetroBoardCreationCapabilityResolvesExactlyWhenTheModuleIsEnabled(): void
    {
        ['context' => $with] = $this->bootstrap(['retro']);
        ['context' => $without] = $this->bootstrap([]);

        $this->assertInstanceOf(
            \Modules\Retro\Api\RetroBoardCreationInterface::class,
            $with->getOptional(\Modules\Retro\Api\RetroBoardCreationInterface::class)
        );
        $this->assertNull($without->getOptional(\Modules\Retro\Api\RetroBoardCreationInterface::class));
    }

    public function testIsModuleEnabledAnswersFromTheLiveRegistry(): void
    {
        ['context' => $context] = $this->bootstrap(['retro']);

        $this->assertTrue($context->isModuleEnabled('retro'));
        $this->assertFalse($context->isModuleEnabled('finance'));
    }

    public function testTheSyncFactoryBuildsTheRegistryWithRentalFirstAndCampsLast(): void
    {
        ['runner' => $runner, 'context' => $context] = $this->bootstrap(['inbound_mail', 'rental', 'camps', 'llm_connector']);

        $factories = (new \ReflectionProperty(SchedulerRunner::class, 'handlerFactories'))->getValue($runner);
        $key = 'inbound_mail::' . \Modules\InboundMail\Task\SyncMailboxesHandler::TASK_KEY;
        $this->assertArrayHasKey($key, $factories);

        $handler = ($factories[$key])($context);
        $this->assertInstanceOf(\Modules\InboundMail\Task\SyncMailboxesHandler::class, $handler);

        $registry = (new \ReflectionProperty(\Modules\InboundMail\Task\SyncMailboxesHandler::class, 'consumerRegistry'))
            ->getValue($handler);
        $this->assertNotNull($registry);
        $consumers = (new \ReflectionProperty(\Modules\InboundMail\Service\MessageConsumerRegistry::class, 'consumers'))
            ->getValue($registry);

        $this->assertCount(6, $consumers);
        // The core's own round trip is registered unconditionally — it
        // belongs to the core, not to a module, so there is no module id
        // to test for (roadmap IT-03). It claims nothing, so its position
        // is immaterial.
        $this->assertInstanceOf(\Core\Mail\Feedback\ReturnPathConsumer::class, $consumers[0]);
        // The bounces (roadmap IT-05), unconditional and position-
        // immaterial for the same two reasons: core rather than module,
        // and `nothing()` rather than a claim. **This registry is the
        // one that matters** — the web one in public/index.php only
        // tells the mailbox screen which scopes exist, so a consumer
        // present there and absent here is offered, ticked, and never
        // asked anything.
        $this->assertInstanceOf(\Core\Mail\Feedback\Bounce\BounceConsumer::class, $consumers[1]);
        // The DMARC reports (roadmap IT-06), on the same terms as the two
        // above — and the only consumer of the lot that reads an
        // attachment's bytes, through `Api\PayloadConsumerInterface`.
        // Being counted HERE is what this assertion is for: registered on
        // the web registry alone, the sub-page would offer a scope that
        // nothing ever asks anything of.
        $this->assertInstanceOf(\Core\Mail\Feedback\Dmarc\DmarcConsumer::class, $consumers[2]);
        // The seed copies (roadmap IT-07), and this assertion carries more
        // than the others: it is the ONLY consumer that can have a message
        // deleted from somebody's mailbox, and this registry is the only
        // one on which that can happen. Registered on the web one alone,
        // the scope would be offered, boxes granted, copies sent — and
        // nothing would ever measure or empty them.
        $this->assertInstanceOf(\Core\Mail\Feedback\Seed\SeedConsumer::class, $consumers[3]);
        $this->assertInstanceOf(\Modules\Rental\Mail\RentalMessageConsumer::class, $consumers[4]);
        // Last, and load-bearing: first-claim-wins, and a dedicated camps
        // mailbox claims everything it is offered.
        $this->assertInstanceOf(\Modules\Camps\Mail\CampsMessageConsumer::class, $consumers[5]);
    }

    /**
     * The receipt the relève files is queued for its AI reading (#1342 §A).
     *
     * `ReceiptService::store()` queues the reading only when it was given a
     * `ReceiptExtractionService`, and the scheduler built its own without
     * one: every receipt arriving by e-mail landed with no amount, date or
     * merchant, while the same file uploaded by hand was read. The web
     * root and every test that injects the service by hand passed all the
     * same, so this walks the graph THIS bootstrap builds.
     */
    public function testTheReceiptTheMailboxSyncFilesIsQueuedForItsReading(): void
    {
        ['runner' => $runner, 'context' => $context] = $this->bootstrap(['inbound_mail', 'finance', 'llm_connector']);

        $factories = (new \ReflectionProperty(SchedulerRunner::class, 'handlerFactories'))->getValue($runner);
        $handler = ($factories['inbound_mail::' . \Modules\InboundMail\Task\SyncMailboxesHandler::TASK_KEY])($context);
        $registry = (new \ReflectionProperty(\Modules\InboundMail\Task\SyncMailboxesHandler::class, 'consumerRegistry'))
            ->getValue($handler);
        $consumers = (new \ReflectionProperty(\Modules\InboundMail\Service\MessageConsumerRegistry::class, 'consumers'))
            ->getValue($registry);
        $finance = array_values(array_filter(
            $consumers,
            static fn(object $consumer): bool => $consumer instanceof \Modules\Finance\Mail\FinanceMessageConsumer
        ));
        $this->assertCount(1, $finance, 'the relève registers the Finance consumer');

        $receipts = (new \ReflectionProperty(\Modules\Finance\Mail\FinanceMessageConsumer::class, 'receipts'))
            ->getValue($finance[0]);
        $this->assertInstanceOf(\Modules\Finance\Service\ExpenseReceiptService::class, $receipts);
        $receiptService = (new \ReflectionProperty(\Modules\Finance\Service\ExpenseReceiptService::class, 'receiptService'))
            ->getValue($receipts);
        $extraction = (new \ReflectionProperty(\Modules\Finance\Service\ReceiptService::class, 'extractionService'))
            ->getValue($receiptService);

        $this->assertInstanceOf(
            \Modules\Finance\Service\ReceiptExtractionService::class,
            $extraction,
            'a receipt filed by the relève would never be read'
        );
        // And with the connector the context resolves, not a null one that
        // would make the reading a silent no-op.
        $connector = (new \ReflectionProperty(\Modules\Finance\Service\ReceiptExtractionService::class, 'llmConnector'))
            ->getValue($extraction);
        $this->assertSame(
            $context->getOptional(\Modules\LlmConnector\Api\LlmConnectorInterface::class),
            $connector
        );
    }

    /**
     * The deferred pass reads a general-address message's documents to
     * find its receipts (#1342, lot 4) — on the consumer THIS bootstrap
     * builds, with a reader, the connector the context resolves for its
     * one transcription, and the box-purpose question it must not answer
     * for itself.
     */
    public function testTheStoredPassReadsAttachmentsForFinance(): void
    {
        ['runner' => $runner, 'context' => $context] = $this->bootstrap(['inbound_mail', 'finance', 'llm_connector']);

        $factories = (new \ReflectionProperty(SchedulerRunner::class, 'handlerFactories'))->getValue($runner);
        $handler = ($factories['inbound_mail::' . \Modules\InboundMail\Task\AnalyzeStoredMessagesHandler::TASK_KEY])($context);
        $registry = (new \ReflectionProperty(\Modules\InboundMail\Task\AnalyzeStoredMessagesHandler::class, 'consumerRegistry'))
            ->getValue($handler);
        $consumers = (new \ReflectionProperty(\Modules\InboundMail\Service\MessageConsumerRegistry::class, 'consumers'))
            ->getValue($registry);
        $finance = array_values(array_filter(
            $consumers,
            static fn(object $consumer): bool => $consumer instanceof \Modules\Finance\Mail\FinanceMessageConsumer
        ));
        $this->assertCount(1, $finance);

        $reader = (new \ReflectionProperty(\Modules\Finance\Mail\FinanceMessageConsumer::class, 'attachmentText'))
            ->getValue($finance[0]);
        $this->assertInstanceOf(\Core\Mail\AttachmentTextReader::class, $reader, 'the deferred pass would read no document');
        $this->assertSame(
            $context->getOptional(\Modules\LlmConnector\Api\LlmConnectorInterface::class),
            (new \ReflectionProperty(\Core\Mail\AttachmentTextReader::class, 'llm'))->getValue($reader)
        );
        $this->assertInstanceOf(
            \Modules\InboundMail\Api\InboundMailInterface::class,
            (new \ReflectionProperty(\Modules\Finance\Mail\FinanceMessageConsumer::class, 'inboundMail'))->getValue($finance[0]),
            'every box would read as the general address'
        );
    }

    /**
     * The two catch-ups of #1342's decision 9 — the receipts that never got
     * their AI reading, the mail whose receipt was never filed — are chains
     * the crontab must start too: seeded by THIS bootstrap when finance is
     * on, and not otherwise.
     */
    public function testTheReceiptReadingCatchUpIsSeededWithFinance(): void
    {
        ['context' => $with] = $this->bootstrap(['finance']);
        ['context' => $without] = $this->bootstrap([]);

        $this->assertSame(1, self::pendingOf($with, \Modules\Finance\Task\BackfillReceiptReadingsHandler::TASK_KEY));
        $this->assertSame(0, self::pendingOf($without, \Modules\Finance\Task\BackfillReceiptReadingsHandler::TASK_KEY));
        // And the walk over the mail already associated, until it is done.
        $this->assertSame(1, self::pendingOf($with, \Modules\Finance\Task\CatchUpMailReceiptsHandler::TASK_KEY));
        $this->assertSame(0, self::pendingOf($without, \Modules\Finance\Task\CatchUpMailReceiptsHandler::TASK_KEY));
        // And the one-off removal of issue #2073, until it is done.
        $removal = \Modules\Finance\Task\RemoveFallbackKeyMovementsHandler::TASK_KEY;
        $this->assertSame(1, self::pendingOf($with, $removal));
        $this->assertSame(0, self::pendingOf($without, $removal));
    }

    /**
     * The purge of stale session files (issue #1537) is armed by the shared
     * root, so a site reached only by its crontab runs it too — once.
     */
    public function testTheSessionFilePurgeIsSeededByTheSharedRoot(): void
    {
        ['context' => $context] = $this->bootstrap([]);
        $this->bootstrap([], $context->connection->getPdo());

        $this->assertSame(
            1,
            self::pendingOf($context, \Core\Security\Task\PurgeSessionFilesHandler::TASK_KEY, 'core'),
            'armed once, and only once'
        );
    }

    /** Issue #2043: the credentials of an address no member carries, on every site — once. */
    public function testTheDetachedCredentialsTaskIsSeededByTheSharedRoot(): void
    {
        ['context' => $context] = $this->bootstrap([]);
        $this->bootstrap([], $context->connection->getPdo());

        $this->assertSame(
            1,
            self::pendingOf($context, \Core\Security\Task\RetireDetachedCredentialsHandler::TASK_KEY, 'core')
        );
    }

    /**
     * The RGPD retention purge (chantier #1672, IT-04) is armed by the
     * shared root on every site, whatever modules are on — once.
     */
    public function testTheRetentionPurgeIsSeededByTheSharedRoot(): void
    {
        ['context' => $context] = $this->bootstrap([]);
        $this->bootstrap([], $context->connection->getPdo());

        $this->assertSame(
            1,
            self::pendingOf($context, \Core\Privacy\Task\PurgeFormerMembersHandler::TASK_KEY, 'core'),
            'armed once, and only once'
        );
    }

    /**
     * The purge of the privacy policy's acknowledgements and uncited
     * versions (chantier #1672, IT-06) is armed by the shared root on every
     * site, whatever modules are on — once.
     */
    public function testThePolicyAcknowledgementPurgeIsSeededByTheSharedRoot(): void
    {
        ['context' => $context] = $this->bootstrap([]);
        $this->bootstrap([], $context->connection->getPdo());

        $this->assertSame(
            1,
            self::pendingOf($context, \Core\Privacy\Task\PurgePolicyAcknowledgementsHandler::TASK_KEY, 'core'),
            'armed once, and only once'
        );
    }

    /**
     * The discussion groups' rate-limit purge re-arms itself and nothing ever
     * armed its first run (issue #1595): the table only grew. One seeding
     * pass arms it once, a second arms nothing more, and a site without the
     * module gets none.
     */
    public function testTheGroupsRateLimitPurgeIsSeededWithTheModule(): void
    {
        $key = \Modules\Groups\Task\PurgeRateLimitHandler::TASK_KEY;

        // « groups » requires « gallery »: without it the manager leaves the module off.
        ['context' => $with] = $this->bootstrap(['gallery', 'groups']);
        $this->bootstrap(['gallery', 'groups'], $with->connection->getPdo());
        ['context' => $without] = $this->bootstrap([]);

        $this->assertSame(1, self::pendingOf($with, $key, 'groups'), 'armed once, and only once');
        $this->assertSame(0, self::pendingOf($without, $key, 'groups'), 'not armed without the module');

        $run = $with->connection->getPdo()->query(
            "SELECT reference, run_at FROM scheduled_actions WHERE module_id = 'groups' AND task_key = '{$key}'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('daily', $run['reference']);
        $this->assertGreaterThan(time(), strtotime((string) $run['run_at']), 'the first run is still to come');
        $this->assertLessThanOrEqual(time() + 3600 + 60, strtotime((string) $run['run_at']), 'within the hour');
    }

    /**
     * The four lifecycle chains of the discussion groups re-arm themselves
     * and nothing ever armed their first run (issue #1649): inactive groups
     * never closed and nothing was purged at the end of its retention. One
     * seeding pass arms each of them once, a second arms nothing more, and a
     * site without the module gets none. The two passes that delete for good
     * wait a week; the two that only create or archive, an hour.
     */
    public function testTheGroupsLifecycleChainsAreSeededOnceWithTheModule(): void
    {
        $delays = [
            \Modules\Groups\Task\EnsureSectionGroupsHandler::TASK_KEY => 3600,
            \Modules\Groups\Task\CloseInactiveGroupsHandler::TASK_KEY => 3600,
            \Modules\Groups\Task\PurgePostsHandler::TASK_KEY => 7 * 86400,
            \Modules\Groups\Task\PurgeClosedGroupsHandler::TASK_KEY => 7 * 86400,
        ];

        ['context' => $with] = $this->bootstrap(['gallery', 'groups']);
        $this->bootstrap(['gallery', 'groups'], $with->connection->getPdo());
        ['context' => $without] = $this->bootstrap([]);

        foreach ($delays as $key => $delay) {
            $this->assertSame(1, self::pendingOf($with, $key, 'groups'), $key . ': armed once, and only once');
            $this->assertSame(0, self::pendingOf($without, $key, 'groups'), $key . ': not armed without the module');

            $run = $with->connection->getPdo()->query(
                "SELECT reference, run_at FROM scheduled_actions WHERE module_id = 'groups' AND task_key = '{$key}'"
            )->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('daily', $run['reference'], $key . ': the reference its handler re-arms under');
            $runAt = strtotime((string) $run['run_at']);
            $this->assertGreaterThan(time() + $delay - 120, $runAt, $key . ': not before its first-run delay');
            $this->assertLessThanOrEqual(time() + $delay + 120, $runAt, $key . ': not long after it');
        }
    }

    /**
     * Finance's three recurring chains used to be armed by « Configuration >
     * Finances » alone, a superadmin page a unit may never open (issue
     * #1445). On an installation where nobody ever opened it, one seeding
     * pass arms each of them once; a second pass arms nothing more; and a
     * site without the module gets none.
     */
    public function testFinanceRecurringChainsAreSeededWithoutTheConfigurationPage(): void
    {
        $keys = [
            \Modules\Finance\Task\ReconcileReceivablesHandler::TASK_KEY,
            'purge_old_movements',
            \Modules\Finance\Task\PurgeCampaignFilesHandler::TASK_KEY,
        ];

        ['context' => $with] = $this->bootstrap(['finance']);
        $this->bootstrap(['finance'], $with->connection->getPdo());
        ['context' => $without] = $this->bootstrap([]);

        foreach ($keys as $key) {
            $this->assertSame(1, self::pendingOf($with, $key), $key . ' is armed once, and only once');
            $this->assertSame(0, self::pendingOf($without, $key), $key . ' is not armed without the module');
        }

        $references = $with->connection->getPdo()->query(
            "SELECT task_key, reference FROM scheduled_actions WHERE module_id = 'finance' "
            . "AND task_key IN ('reconcile_receivables', 'purge_old_movements', 'purge_campaign_files')"
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame(
            ['purge_campaign_files' => 'daily', 'purge_old_movements' => 'monthly', 'reconcile_receivables' => 'nightly'],
            (static function (array $rows): array {
                ksort($rows);

                return $rows;
            })($references),
            'each chain under the reference its handler re-arms, or the two would never meet'
        );
    }

    /**
     * The news module's daily response digest was armed by the chiefs'
     * management page alone (issue #1594), so a unit where nobody ever
     * opened it never sent one. One seeding pass arms it once, under the
     * reference its handler re-arms; a second pass arms nothing more; a
     * site without the module gets none.
     */
    public function testTheNewsResponseDigestIsSeededWithoutTheManagementPage(): void
    {
        ['context' => $with] = $this->bootstrap(['news']);
        $this->bootstrap(['news'], $with->connection->getPdo());

        // News is enabled by default, so « without the module » has to be
        // said in the registry: a row that switches it off.
        $disabled = DatabaseTestHelper::createTestDatabase();
        $disabled->exec(
            "INSERT INTO module_registry (module_id, enabled, installed_version) VALUES ('news', 0, '999.0.0')"
        );
        ['context' => $without] = $this->bootstrap([], $disabled);

        $this->assertSame(1, self::pendingOf($with, 'send_response_digest', 'news'), 'armed once, and only once');
        $this->assertSame(0, self::pendingOf($without, 'send_response_digest', 'news'), 'not armed without the module');

        $reference = $with->connection->getPdo()->query(
            "SELECT reference FROM scheduled_actions WHERE module_id = 'news' AND task_key = 'send_response_digest'"
        )->fetchColumn();
        $this->assertSame(
            \Modules\News\Task\SendResponseDigestHandler::REFERENCE,
            $reference,
            'the reference the handler re-arms under, or the two would never meet'
        );
    }

    private static function pendingOf(
        \Core\Scheduler\TaskContext $context,
        string $taskKey,
        string $moduleId = 'finance'
    ): int
    {
        $stmt = $context->connection->getPdo()->prepare(
            'SELECT COUNT(*) FROM scheduled_actions WHERE module_id = ? AND task_key = ? AND status = \'pending\''
        );
        $stmt->execute([$moduleId, $taskKey]);

        return (int) $stmt->fetchColumn();
    }

    public function testTheSyncFactoryIsNotRegisteredWhenInboundMailIsDisabled(): void
    {
        ['runner' => $runner] = $this->bootstrap(['rental', 'camps']);

        $factories = (new \ReflectionProperty(SchedulerRunner::class, 'handlerFactories'))->getValue($runner);

        // The RGPD generator is core's, and core is always here: it is a
        // factory for the same reason inbound mail's sync is (an
        // expensive graph no web request should pay for), not because it
        // depends on a module.
        $this->assertSame(
            ['core::' . \Core\View\Task\GenerateRgpdContentHandler::TASK_KEY],
            array_keys($factories)
        );
    }

    /**
     * The RGPD document is generated by a scheduled task, so it must be
     * runnable from BOTH triggers — the §8.17 failure this whole file
     * exists to prevent was a core handler registered on one and not the
     * other.
     */
    public function testTheRgpdGeneratorIsRegisteredWhateverModulesAreEnabled(): void
    {
        foreach ([[], ['llm_connector'], ['llm_connector', 'gallery']] as $enabled) {
            ['runner' => $runner] = $this->bootstrap($enabled);

            $factories = (new \ReflectionProperty(SchedulerRunner::class, 'handlerFactories'))->getValue($runner);

            $this->assertArrayHasKey(
                'core::' . \Core\View\Task\GenerateRgpdContentHandler::TASK_KEY,
                $factories,
                'modules actifs : ' . (implode(', ', $enabled) ?: 'aucun')
            );
        }
    }
}
