<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 *
 * The scheduler's SHARED composition root, required — and called
 * identically — by both entry points: public/cron.php, which is the only
 * thing that ever RUNS a pass, and public/index.php, which no longer runs
 * one at all but still needs the same wiring to arm the recurring tasks
 * and to schedule work a request creates. Everything the scheduler needs
 * beyond the base services is assembled here and nowhere else:
 *
 *   - the TaskContext handlers run with, including the optional
 *     cross-module CAPABILITIES (Core\Scheduler\TaskCapabilities) a
 *     handler reaches through TaskContext::getOptional() — the §7.5
 *     pattern applied to the scheduled path;
 *   - the registration of every core handler (CoreTaskHandlers);
 *   - the registration of the one module handler that cannot be
 *     auto-resolved from its manifest (inbound mail's sync needs the
 *     consumer registry, which spans three modules — registered as a LAZY
 *     factory so no web request pays for that graph);
 *   - the seeding of the recurring module tasks that used to be seeded on
 *     the web path only.
 *
 * WHY ONE FILE. The two entry points used to hand-maintain two copies of
 * this wiring, and the copies drifted — first create_backup missing from
 * cron.php (§8.17), then NotificationService built without role
 * resolution (§8.17 again), then rental's reminder handler built WITHOUT
 * Finance under a real crontab while the web path built it WITH: the same
 * task, two behaviours, decided by which trigger fired it. A single
 * shared function makes that whole class of drift impossible; a test
 * (Tests\Core\Scheduler\SchedulerBootstrapParityTest) pins that both
 * entry points delegate here and register nothing of their own.
 *
 * WHY IN public/. This file is a composition root, and composition roots
 * are the one place allowed to name modules' internal classes — core/
 * must never (ARCHITECTURE.md §7.5), which is exactly why this cannot be
 * a Core\Scheduler class. It sits beside the two entry points that share
 * it, inside phpstan's analysed paths like them.
 */

declare(strict_types=1);

// No stack trace of this process carries call arguments, whatever the host's
// php.ini says (issue #2020). Before anything that can throw.
ini_set('zend.exception_ignore_args', '1');

// Never reachable over HTTP on its own: public/.htaccess only rewrites
// paths that do NOT exist on disk, so GET /scheduler-bootstrap.php would
// otherwise execute this file directly. Both entry points define the
// constant before requiring it; nothing else does. Same in-code-guard
// authority as public/cron.php's PHP_SAPI check (.htaccess does not apply
// on nginx). Defining a function and running nothing, a direct hit would
// be harmless anyway — the guard makes that explicit rather than
// incidental.
if (!defined('SCOUTMAGIC_ENTRYPOINT')) {
    http_response_code(404);
    exit;
}

/**
 * Wire the scheduler: capabilities, context, core handlers, the one
 * hand-registered module handler, and the recurring-task seeds.
 *
 * Returns the TaskContext it built and set on the runner, so an entry
 * point that needs it for something else keeps a handle.
 */
function scoutmagicBootstrapScheduler(
    \Core\Scheduler\SchedulerRunner $runner,
    \Core\Scheduler\SchedulerService $schedulerService,
    \Core\Module\ModuleManager $moduleManager,
    \Core\Database\Connection $connection,
    \Core\Security\EncryptionService $encryptionService,
    \Core\Mail\MailService $mailService,
    \Core\Journal\JournalService $journalService,
    \Core\Config\SettingService $settingService,
    \Core\Security\UserAccountRepository $userAccountRepo,
    string $storagePath,
    ?\Core\Notification\NotificationService $notificationService,
    /**
     * The resolved outbound providers (Core\Mail\Transport). Both entry
     * points already build one for their own MailService; handing that
     * same object over is what lets a scheduled mailing pace itself on
     * the relay it is actually going through, rather than on a setting
     * that could not express a fallback (ARCHITECTURE.md §8.106).
     *
     * Nullable so a caller that predates this — a test harness — still
     * wires a context, in which case the mailing falls back to the local
     * send's prudent cadence.
     */
    ?\Core\Mail\Transport\MailProviderDirectory $mailProviderDirectory = null,
    /**
     * The seed mailboxes of the `MailService` this caller just built
     * (roadmap IT-07), so they learn where to ask.
     *
     * **Wired HERE rather than in each entry point, and that is the bug
     * this parameter closes.** `public/index.php` called
     * `useInboundMail()` itself; `public/cron.php` built the object with
     * a comment promising the same « further down » and never did it —
     * and `cron.php` is the only entry point that ever runs a mailing.
     * The feature was therefore wired, green, configurable, switched on
     * in the interface, and emitted not one copy on a real installation.
     * §8.17's lesson exactly: two composition roots wiring the same graph
     * is how one of them silently stops.
     */
    ?\Core\Mail\Feedback\Seed\SeedMailboxes $seedMailboxes = null,
    ?\Core\Module\InstallationProfile $installationProfile = null,
    /**
     * Whether a test sandbox armed but no longer acting holds real sending
     * shut — recorded by the entry point that built its MailService on
     * this very request (Core\Security\SandboxLossState, issue #1469).
     * Null for a caller that records nothing: a test harness.
     */
    ?\Core\Security\SandboxLossState $sandboxLossState = null
): \Core\Scheduler\TaskContext {
    $pdo = $connection->getPdo();

    // The quota guard, built once for every handler wired below — the
    // scheduler is a second composition root and a service constructed
    // without it writes past a full quota in silence (ARCHITECTURE.md
    // §8.98).
    $diskBudget = new \Core\Storage\DiskBudget($storagePath, $settingService);

    // ── Capabilities: what a handler may getOptional() ──────────────────
    //
    // One registration per published Api\ interface, each guarded by its
    // providing module's live enabled state (TaskCapabilities re-checks on
    // every resolve). Factories are hand-written constructions, exactly
    // like the composition roots' own wiring — deferred, never auto-wired.
    $capabilities = new \Core\Scheduler\TaskCapabilities($moduleManager);

    // A resolver rather than an instance: the capability below is built
    // lazily on purpose — constructing the inbound graph on every cron
    // pass that has no mail to read is what that laziness avoids — and
    // resolving it eagerly here to hand over an instance would undo it
    // for every installation, including the ones with the copies off.
    $seedMailboxes?->resolveInboundMailWith(
        static function () use ($capabilities): ?\Modules\InboundMail\Api\InboundMailInterface {
            $module = $capabilities->resolve(\Modules\InboundMail\Api\InboundMailInterface::class);

            return $module instanceof \Modules\InboundMail\Api\InboundMailInterface ? $module : null;
        }
    );

    $capabilities->register(
        \Modules\LlmConnector\Api\LlmConnectorInterface::class,
        'llm_connector',
        static fn (): object => new \Modules\LlmConnector\Service\LlmConnectorService(
            new \Modules\LlmConnector\Repository\ProviderRepository($pdo, $encryptionService),
            new \Modules\LlmConnector\Repository\ProviderModelRepository($pdo),
            $journalService,
            // Background calls (receipt reading, categorisation) are most of
            // them: their outcome must reach the attention page too.
            new \Modules\LlmConnector\Service\LastFailureStore($settingService),
            null,
            // The same daily call budget as the pages (#1835): background
            // calls spend it too, from the same table.
            new \Modules\LlmConnector\Service\DailyCallBudget(
                new \Modules\LlmConnector\Repository\CallBudgetRepository($pdo),
                $settingService,
                $journalService
            )
        )
    );

    $capabilities->register(
        \Modules\Calendar\Api\CalendarEventLookupInterface::class,
        'calendar',
        static fn (): object => new \Modules\Calendar\Service\CalendarService(
            new \Modules\Calendar\Repository\CalendarRepository($pdo, $encryptionService),
            new \Modules\Calendar\Repository\CalendarEventRepository($pdo),
            new \Core\Member\SectionService(
                new \Core\Member\Repository\SectionRepository(\Core\Database\Connection::withPdo($pdo)),
                new \Core\Member\Repository\MemberProfileRepository(
                    \Core\Database\Connection::withPdo($pdo),
                    $encryptionService,
                    new \Core\Badge\MemberBadgeRepository($pdo)
                )
            ),
            new \Modules\Calendar\Repository\CalendarUnitFeedTokenRepository($pdo, $encryptionService)
            // No retro link lookup on the scheduled path: nothing a task
            // reads through this lookup renders a retro link.
        )
    );

    // The ICS a catch-up ticket carries (SendPendingTicketsHandler, issue
    // #1476): left unregistered, getOptional() answered null without a word
    // and every ticket sent by the task went out without its calendar
    // attachment, where the one sent by the page had it. Pure text
    // generation, built exactly as public/index.php builds it.
    $capabilities->register(
        \Modules\Calendar\Api\IcsFeedBuilderInterface::class,
        'calendar',
        static fn (): object => new \Modules\Calendar\Service\IcsBuilder()
    );

    $capabilities->register(
        \Modules\Retro\Api\RetroBoardCreationInterface::class,
        'retro',
        static fn (): object => new \Modules\Retro\Service\AutoBoardCreationService(
            new \Modules\Retro\Repository\BoardRepository($pdo, $encryptionService),
            $settingService,
            $schedulerService,
            $journalService
        )
    );

    // The per-module usage aggregate the daily report carries
    // (ARCHITECTURE.md §8.93). Registered here for the same reason as
    // every other capability: Core\Statistics\StatisticsServiceFactory
    // rebuilds the payload builder from a TaskContext, and reaching into
    // the module's Service\ classes from core would bypass both the Api\
    // contract and the enablement check this registry re-reads on every
    // resolve.
    $capabilities->register(
        \Modules\UsageStats\Api\ModuleUsageInterface::class,
        'usage_stats',
        static fn (): object => new \Modules\UsageStats\Service\ModuleUsageService(
            new \Modules\UsageStats\Repository\PageViewRepository($pdo)
        )
    );

    // A CORE hook (§7.4) a scheduled task needs, under the same
    // live enablement guard as the Api\ capabilities: the Staff d'U
    // section's responsable, which the SOS page resolves the default
    // number to (issue #1448). Without it the hourly correction resolved
    // the same setting to somebody else, and moved the line away from the
    // person the page showed. Built exactly as public/index.php builds it.
    $capabilities->register(
        \Core\Module\SectionResponsableProvider::class,
        'trombinoscope',
        static fn (): object => new \Modules\Trombinoscope\Service\TrombinoscopeService(
            new \Modules\Trombinoscope\Repository\TrombinoscopeRepository($connection),
            new \Core\Member\SectionService(
                new \Core\Member\Repository\SectionRepository($connection),
                new \Core\Member\Repository\MemberProfileRepository(
                    $connection,
                    $encryptionService,
                    new \Core\Badge\MemberBadgeRepository($pdo)
                )
            )
        )
    );

    // The second core hook on this path (§7.4, issue #1454): what became of
    // a mailing's message the deferred queue kept — sent by the drain, or
    // abandoned — told back to the message's row. Built from the context
    // like a task handler, so the factory names nothing but the class.
    // Registered per module (issue #2188): the drain hands each message to
    // the module its origin names, and to no other.
    $capabilities->registerPerModule(
        \Core\Module\DeferredMailOutcomeListener::class,
        'mass_mail',
        static fn (): object => new \Modules\MassMail\Task\DeferredDeliveryListener()
    );
    // The renter's e-mails of a booking (issue #2188): each is sent under
    // its row of the booking's mail log, and hears here what the queue did
    // with it — sent, or abandoned and its managers told.
    $capabilities->registerPerModule(
        \Core\Module\DeferredMailOutcomeListener::class,
        'rental',
        static fn (): object => new \Modules\Rental\Mail\DeferredSentEmailListener()
    );

    // The inbound-mail capability (InboundMailInterface) is registered
    // further down, after its consumer graph: it carries that graph, and
    // the graph is built from it (issue #1475).

    // Finance's four published interfaces, as one shared construction —
    // the same graph public/cron.php used to assemble for the rental purge
    // alone, now available to any handler. AccountVisibility runs as the
    // system caller: nothing on a scheduled path has a session to narrow
    // the account partition against (same stance as the audit entries a
    // task writes: the application acting on its own).
    $financeReceivables = static function () use (
        $pdo,
        $encryptionService
    ): \Modules\Finance\Service\ExpectedReceivableService {
        $receivableRepository = new \Modules\Finance\Repository\ExpectedReceivableRepository($pdo, $encryptionService);

        return new \Modules\Finance\Service\ExpectedReceivableService(
            $receivableRepository,
            new \Modules\Finance\Service\ReceivableAllocationService(
                $receivableRepository,
                new \Modules\Finance\Repository\ReceivableAllocationRepository($pdo),
                new \Modules\Finance\Repository\TransactionRepository($pdo, $encryptionService),
                new \Modules\Finance\Repository\AccountRepository($pdo, $encryptionService),
                new \Modules\Finance\Service\AccountVisibility(
                    \Modules\Finance\Service\TreasurerScope::systemCaller()
                )
            ),
            new \Modules\Finance\Repository\CategoryRepository($pdo)
        );
    };
    $capabilities->register(\Modules\Finance\Api\ExpectedReceivableInterface::class, 'finance', $financeReceivables);
    $capabilities->register(
        \Modules\Finance\Api\StructuredCommunicationInterface::class,
        'finance',
        static fn (): object => new \Modules\Finance\Service\StructuredCommunicationService(
            new \Modules\Finance\Repository\ExpectedReceivableRepository($pdo, $encryptionService)
        )
    );
    $capabilities->register(
        \Modules\Finance\Api\SepaQrCodeInterface::class,
        'finance',
        static fn (): object => new \Modules\Finance\Service\SepaQrCodeService()
    );
    $capabilities->register(
        \Modules\Finance\Api\FinanceAccountInterface::class,
        'finance',
        static fn (): object => new \Modules\Finance\Service\FinanceAccountService(
            new \Modules\Finance\Repository\AccountRepository($pdo, $encryptionService),
            new \Modules\Finance\Repository\CategoryRepository($pdo),
            null,
            new \Modules\Finance\Service\AccountSectionNames(
                new \Core\Member\SectionService(
                    new \Core\Member\Repository\SectionRepository(\Core\Database\Connection::withPdo($pdo)),
                    new \Core\Member\Repository\MemberProfileRepository(
                        \Core\Database\Connection::withPdo($pdo),
                        $encryptionService,
                        new \Core\Badge\MemberBadgeRepository($pdo)
                    )
                )
            )
        )
    );

    // Simulated telephony (ARCHITECTURE.md §8.63): the scheduled redirect
    // must talk to the same line the page shows, or the two disagree. The
    // profile comes from the entry point's server configuration, and the
    // arm switch is checked here. Registration under test_tools leaves
    // enablement to TaskCapabilities' live check.
    // Exactly the server-declared profile used for module discovery. A
    // caller without a declaration receives no test capabilities.
    $installationProfile ??= new \Core\Module\InstallationProfile();
    if ($sandboxLossState?->isBlocked(\Core\Security\SandboxLossState::CHANNEL_TELEPHONY) === true) {
        // Armed but no longer acting (issue #1469): the scheduled redirect
        // must not drive the real line either. Registered under sos_staff,
        // the consumer itself, because test_tools is typically the module
        // that is no longer loaded — under it, TaskCapabilities would
        // answer null and the handler would fall back to the real operator.
        $capabilities->register(
            \Modules\SosStaff\Api\PhoneProviderInterface::class,
            'sos_staff',
            static fn (): object => new \Modules\TestTools\Telephony\SuspendedPhoneProvider()
        );
    } elseif (\Modules\TestTools\Telephony\SimulatedTelephony::isAllowed($installationProfile, $settingService)) {
        $capabilities->register(
            \Modules\SosStaff\Api\PhoneProviderInterface::class,
            'test_tools',
            static fn (): object => new \Modules\TestTools\Telephony\SimulatedPhoneProvider($settingService)
        );
    }

    // ── Context and core handlers ───────────────────────────────────────
    $context = new \Core\Scheduler\TaskContext(
        $connection,
        $encryptionService,
        $mailService,
        $journalService,
        $settingService,
        $userAccountRepo,
        $storagePath,
        $notificationService,
        $capabilities,
        $mailProviderDirectory === null ? null : new \Core\Mail\Transport\BulkCadence(
            $mailProviderDirectory,
            new \Core\Mail\Transport\LaneChainRepository($pdo),
            new \Core\Mail\Transport\SendCounterRepository($pdo),
            // The reserve the chain takes off the mailing lane's quota, so
            // « the lane has room » means what the chain will then do
            // (issue #1454): a mailing suspends where the chain would defer.
            new \Core\Mail\Transport\MailReserve(
                new \Core\Mail\Transport\SendCounterRepository($pdo),
                new \Core\Mail\Transport\LaneChainRepository($pdo)
            ),
            // The routing rules (issue #1831, D4): while one sends part of
            // a mailing through another relay, the pace suits both.
            new \Core\Mail\Transport\DomainPreferences(
                new \Core\Mail\Transport\MailRoutingRuleRepository($pdo, $encryptionService)
            )
        ),
        // Where the modules declare their RGPD providers (Core\Privacy,
        // chantier #1672 IT-02). Here and nowhere else, so a page and a
        // cron run see the same providers — a provider wired in one root
        // only is how the export of an access request silently stops
        // covering a module (§8.17). Pinned by
        // Tests\Core\Privacy\PrivacyCompositionParityTest.
        privacySource: $moduleManager
    );
    $runner->setModuleManager($moduleManager);
    $runner->setTaskContext($context);
    \Core\Scheduler\CoreTaskHandlers::registerAll($runner);

    $enabledModuleIds = $moduleManager->getEnabledModuleIds();

    // ── The RGPD document: the one CORE handler a bare `new` cannot make ─
    //
    // Every other core handler is instantiated by CoreTaskHandlers with no
    // arguments. This one needs a whole Core\View\RgpdContentService, and
    // that service is only truthful when the two SubProcessorProvider hooks
    // (§7.4) are attached to it: they are what let the generated document
    // state the AI provider and the gallery's S3 storage this installation
    // actually engages. A service built without them would produce a legal
    // document that under-declares its own sub-processors — silently, and
    // only on the trigger that generates it.
    //
    // A lazy factory, so no web request pays for the graph, and the two
    // hooks guarded by their modules' live state exactly as the
    // capabilities above are.
    $runner->registerHandlerFactory(
        'core',
        \Core\View\Task\GenerateRgpdContentHandler::TASK_KEY,
        static function (\Core\Scheduler\TaskContext $context) use (
            $pdo,
            $encryptionService,
            $settingService,
            $schedulerService,
            $journalService,
            $moduleManager,
            $enabledModuleIds,
            $mailProviderDirectory
        ): \Core\Scheduler\TaskHandlerInterface {
            return new \Core\View\Task\GenerateRgpdContentHandler(
                new \Core\View\RgpdGenerationRunner(
                    static function () use (
                        $context,
                        $pdo,
                        $encryptionService,
                        $settingService,
                        $journalService,
                        $moduleManager,
                        $enabledModuleIds,
                        $mailProviderDirectory
                    ): \Core\View\RgpdContentService {
                        $providerRepository = new \Modules\LlmConnector\Repository\ProviderRepository(
                            $pdo,
                            $encryptionService
                        );
                        $modelRepository = new \Modules\LlmConnector\Repository\ProviderModelRepository($pdo);
                        $hasLlm = in_array('llm_connector', $enabledModuleIds, true);

                        $service = new \Core\View\RgpdContentService(
                            $moduleManager,
                            $settingService,
                            $context->privacy(),
                            $hasLlm
                                ? new \Modules\LlmConnector\Service\LlmConnectorService(
                                    $providerRepository,
                                    $modelRepository,
                                    $journalService,
                                    // Minutes-long calls: their outcome
                                    // reaches the attention page too.
                                    new \Modules\LlmConnector\Service\LastFailureStore($settingService),
                                    null,
                                    // The daily call budget (#1835): a
                                    // minutes-long RGPD generation is a call
                                    // like any other.
                                    new \Modules\LlmConnector\Service\DailyCallBudget(
                                        new \Modules\LlmConnector\Repository\CallBudgetRepository($pdo),
                                        $settingService,
                                        $journalService
                                    )
                                )
                                : null,
                            \Core\Maintenance\VersionFile::read(dirname(__DIR__)),
                            true
                        );

                        // Core's own sub-processors, as on the page
                        // (public/index.php): the host, the relays — when
                        // this bootstrap was handed the directory — and
                        // the remote backup copy.
                        $storageLocations = new \Core\Storage\Location\StorageLocationRepository(
                            $pdo,
                            $encryptionService
                        );
                        $service->addSubProcessorProvider(\Core\Privacy\Notice\CoreSubProcessors::fromServices(
                            $mailProviderDirectory,
                            new \Core\Maintenance\Remote\RemoteBackupDestination(
                                $settingService,
                                $storageLocations,
                                new \Core\Storage\Location\Backend\StorageBackendFactory(
                                    $storageLocations,
                                    $context->storagePath
                                )
                            ),
                            new \Core\Security\Firewall\SecondOpinion\SecondOpinionFactory(
                                $pdo,
                                $settingService,
                                $journalService,
                                $encryptionService,
                                $context->storagePath
                            )
                        ));

                        if ($hasLlm) {
                            $service->addSubProcessorProvider(
                                new \Modules\LlmConnector\Service\LlmSubProcessorService(
                                    $providerRepository,
                                    $modelRepository
                                )
                            );
                        }

                        if (in_array('gallery', $enabledModuleIds, true)) {
                            $service->addSubProcessorProvider(
                                new \Modules\Gallery\Service\GalleryStorageSubProcessorService($storageLocations)
                            );
                        }

                        if (in_array('social', $enabledModuleIds, true)) {
                            $service->addSubProcessorProvider(
                                new \Modules\Social\Service\SocialSubProcessorService(
                                    new \Modules\Social\Repository\ConnectionRepository($pdo, $encryptionService)
                                )
                            );
                        }

                        return $service;
                    },
                    $settingService,
                    $schedulerService,
                    $journalService,
                    new \Core\Privacy\PrivacyPolicyDraftService($settingService)
                )
            );
        }
    );

    // ── Inbound mail's sync: the one handler a manifest cannot resolve ──
    //
    // It needs the message-consumer registry, which only a composition
    // root can build: the consumers belong to OTHER modules (rental,
    // camps), and inbound_mail deliberately knows nothing about any of
    // them (§8.58). Registered as a lazy factory so the three-module
    // dependency graph below is only ever assembled when a sync task is
    // actually due — never on an ordinary page view.
    // Null when `inbound_mail` is off: the capability registered after
    // this block then has no consumer to offer (issue #1475).
    $inboundConsumerRegistry = null;
    if (in_array('inbound_mail', $enabledModuleIds, true)) {
        // The consumer graph, built once per firing and shared by BOTH
        // inbound-mail tasks: the synchronisation's arrival pass and the
        // deferred content pass ask the same consumers, and two copies of
        // this wiring would be two places for it to drift.
        $inboundConsumerRegistry = static function (\Core\Scheduler\TaskContext $context) use (
            $pdo,
            $encryptionService,
            $settingService,
            $journalService,
            $mailService,
            $storagePath,
            $enabledModuleIds,
            $notificationService,
            $userAccountRepo,
            $diskBudget,
            $schedulerService
        ): \Modules\InboundMail\Service\MessageConsumerRegistry {
                $registry = new \Modules\InboundMail\Service\MessageConsumerRegistry();
                $inboundMail = $context->getOptional(\Modules\InboundMail\Api\InboundMailInterface::class);
                $auditService = new \Core\Audit\AuditService(new \Core\Audit\AuditRepository($pdo, $encryptionService));
                $fileRepository = new \Core\File\FileRepository($pdo);

                // The core's own: the round trip that says whether mail
                // addressed to this site's return addresses comes back
                // into a box somebody reads (roadmap IT-03). Registered
                // unconditionally — it belongs to the core, not to a
                // module, and there is no module id to test for. It
                // claims nothing: it writes down an arrival and answers
                // `nothing()`, so no triage list gains a row for a
                // message the site sent to itself.
                $registry->register(new \Core\Mail\Feedback\ReturnPathConsumer(
                    new \Core\Mail\Feedback\ReturnPathVerifier(
                        new \Core\Mail\Feedback\ReturnProbeRepository($pdo, $encryptionService),
                        $mailService,
                        $journalService,
                        $inboundMail
                    ),
                    $settingService
                ));

                // The bounce consumer (roadmap IT-05), and THIS is the
                // registration that makes it do anything: the one built
                // here is what `SyncMailboxesHandler` calls `analyze()`
                // against. Registered on the web registry alone, no bounce
                // would ever be recorded — the whole feature inert, with
                // nothing on screen saying so.
                //
                // Unconditional for the same reason as the consumer
                // above: it belongs to the core, and a bounce concerns
                // every message the site sends, not one module's.
                $registry->register(new \Core\Mail\Feedback\Bounce\BounceConsumer(
                    new \Core\Mail\Feedback\Bounce\BounceService(
                        new \Core\Mail\Feedback\Bounce\BounceStateRepository($pdo, $encryptionService),
                        $journalService,
                        // Same idiom as every other notifier in this
                        // file: notifications are optional here, and a
                        // run without them still RECORDS the bounce and
                        // still blocks — it simply tells nobody. The
                        // reverse (no record without a notifier) would
                        // make the protection depend on the telling.
                        $notificationService === null ? null : new \Core\Mail\Feedback\Bounce\MemberBounceNotifier(
                            $notificationService,
                            $userAccountRepo,
                            $encryptionService
                        )
                    ),
                    // Not optional, unlike the notifier above: a bounce that
                    // cannot be traced to its probe is a line the operator
                    // reads wrong, and a defaulted dependency would make THIS
                    // entry point the one where it silently never happens
                    // (issue #419).
                    new \Core\Mail\Probe\MailProbeRepository($pdo, $encryptionService)
                ));

                // The DMARC reports (roadmap IT-06), registered on BOTH
                // registries for exactly the reason spelled out above the
                // bounce consumer: this is the one `analyze()` — and the
                // payload pass — actually run against.
                //
                // It is also the only consumer that reads an attachment's
                // bytes, through `Api\PayloadConsumerInterface`. Nothing
                // is stored: the archive is opened under a ceiling, the
                // counters are written, and the message is forgotten on
                // the ordinary retention schedule.
                $registry->register(new \Core\Mail\Feedback\Dmarc\DmarcConsumer(
                    new \Core\Mail\Feedback\Dmarc\DmarcReportParser(),
                    new \Core\Mail\Feedback\Dmarc\DmarcReportRepository($pdo),
                    new \Core\Mail\Feedback\Dmarc\BoundedArchive(),
                    \Core\Mail\MailIdentity::fromSettings($settingService),
                    $journalService
                ));

                // The seed copies (roadmap IT-07), on BOTH registries for
                // the same reason as the two above — and here it matters
                // most of all, because this is the registry the sync runs
                // against and therefore the only one on which a copy is
                // ever measured or a seed box ever emptied.
                //
                // It is the one consumer that declares
                // `Api\PruningConsumerInterface`. Registered on the
                // configuration registry alone it would still appear in
                // the scope list, boxes could be granted to it, copies
                // would go out — and nothing would ever read or remove
                // them. Exactly the shape IT-05 met and the reason
                // `SchedulerBootstrapTest` counts what is on here.
                $registry->register(new \Core\Mail\Feedback\Seed\SeedConsumer(
                    new \Core\Mail\Feedback\Seed\SeedCopyRepository($pdo, $encryptionService),
                    $settingService
                ));

                // Claims only a message whose subject carries a key this
                // receiver itself issued — the narrowest claim of the lot
                // (roadmap IT-27). Order is immaterial: every consumer
                // the box is open to is asked, and every answer applied.
                if (in_array('support_dashboard', $enabledModuleIds, true)) {
                    $registry->register(new \Modules\SupportDashboard\Mail\SupportMessageConsumer(
                        new \Modules\SupportDashboard\Service\MailProbeService(
                            new \Modules\SupportDashboard\Repository\SupportMailProbeRepository(
                                $pdo,
                                $encryptionService
                            ),
                            new \Modules\SupportDashboard\Repository\SupportInstallationRepository($pdo),
                            $journalService,
                            $inboundMail
                        )
                    ));
                }

                if ($inboundMail !== null && in_array('rental', $enabledModuleIds, true)) {
                    $rentalBookingRepository = new \Modules\Rental\Repository\RentalBookingRepository(
                        $pdo,
                        $encryptionService
                    );
                    // No ActorAccountResolver on the scheduled path:
                    // every change is the application acting on its own,
                    // which Core\Audit renders as an automatic entry.
                    $rentalBookingAudit = new \Modules\Rental\Audit\BookingAudit($auditService);
                    $registry->register(new \Modules\Rental\Mail\RentalMessageConsumer(
                        $rentalBookingRepository,
                        $inboundMail,
                        new \Modules\Rental\Service\RentalDocumentService(
                            new \Modules\Rental\Repository\RentalDocumentRepository($pdo),
                            $rentalBookingRepository,
                            $rentalBookingAudit,
                            new \Core\View\EditableContentService(new \Core\View\EditableContentRepository($pdo)),
                            $fileRepository,
                            new \Core\File\EncryptedFileStorageService(
                                $fileRepository,
                                $encryptionService,
                                $storagePath
                            ),
                            new \Core\File\AttachedFileRemover($fileRepository, $storagePath),
                            new \Core\Pdf\DocumentPdfService(),
                            new \Core\Security\HtmlSanitizer(),
                            $settingService,
                            $journalService,
                            $storagePath
                        ),
                        // THIS is the path that tells the managers of a new
                        // message (#720): the relève runs from the
                        // scheduler. Null without a notification service.
                        newMessageNotifier: $notificationService === null
                            ? null
                            : new \Modules\Rental\Mail\NewMessageNotifier(
                                $notificationService,
                                new \Modules\Rental\Service\ManagerRecipientResolver(
                                    new \Modules\Rental\Repository\RentalAssetManagerRepository($pdo),
                                    new \Core\Member\MemberAccountResolver(
                                        new \Core\Import\MemberYearRepository($pdo),
                                        new \Core\Member\MemberEmailRepository($pdo, $encryptionService),
                                        $userAccountRepo
                                    ),
                                    $journalService,
                                    \Modules\Rental\Service\ManagerRecipientResolver::unitStaffOfTheCurrentYear(
                                        new \Core\Member\Repository\SectionRepository(
                                            \Core\Database\Connection::withPdo($pdo)
                                        ),
                                        new \Core\Import\MemberYearRepository($pdo),
                                        new \Core\Config\ScoutYearService($pdo)
                                    )
                                ),
                                new \Modules\Rental\Repository\RentalAssetRepository($pdo, $encryptionService),
                                $journalService
                            ),
                        // Names each booking by its asset when the model
                        // is asked to choose between them.
                        assetRepository: new \Modules\Rental\Repository\RentalAssetRepository($pdo, $encryptionService),
                        // The deferred pass asks the model what the rules
                        // could not settle (#720, step 6). Without the
                        // connector, or a cheap model, nothing is asked.
                        modelChoice: new \Modules\Rental\Mail\BookingChoiceByModel(
                            $context->getOptional(\Modules\LlmConnector\Api\LlmConnectorInterface::class)
                        ),
                        // `learnFrom()` runs on THIS path (a link made by the
                        // model, #720 step 6): a failed write is said in the
                        // journal here, not only in the server's log (#1221).
                        journalService: $journalService,
                        // Most mail is filed on THIS path: what it files
                        // under a booking counts as unread for the unit
                        // until somebody opens it (#1966, D7).
                        unreadMessages: new \Modules\Rental\Repository\RentalUnreadMessageRepository($pdo),
                        messageVisibility: new \Modules\Rental\Repository\RentalMessageVisibilityRepository($pdo)
                    ));
                }

                // Finance needs no place in any ordering: it proposes, or
                // it files a receipt of its own, and neither costs another
                // consumer anything.
                //
                // **It has no actor here, and it still files.** A
                // synchronisation has nobody making a request, so the
                // resolveActor closure stays null — inventing a session
                // would be this module granting itself an account. What
                // files instead is the unattended route
                // (Api\ExpenseReceiptInterface::storeUnattendedReceipt()),
                // whose authorization is the superadmin having opened this
                // mailbox to this module on the scope screen.
                //
                // This is THE path that matters: the mailbox sync runs from
                // the scheduler, so a consumer built here without a receipt
                // provider and a file reader would decide correctly and
                // file nothing at all.
                if ($inboundMail !== null && in_array('finance', $enabledModuleIds, true)) {
                    $financeScoutYearId = (new \Core\Config\ScoutYearService($pdo))->getCurrentYear()['id'];
                    $financeAccountRepository = new \Modules\Finance\Repository\AccountRepository(
                        $pdo,
                        $encryptionService
                    );
                    $financeTreasurerScope = new \Modules\Finance\Service\TreasurerScopeService(
                        \Core\Database\Connection::withPdo($pdo),
                        new \Core\Badge\BadgeRepository($pdo)
                    );
                    $financeFileStorage = new \Core\File\EncryptedFileStorageService(
                        $fileRepository,
                        $encryptionService,
                        $storagePath
                    );
                    $financeStoredFileReader = new \Core\File\StoredFileReader(
                        $fileRepository,
                        $financeFileStorage,
                        $storagePath
                    );
                    $financeReceipts = new \Modules\Finance\Service\ExpenseReceiptService(
                        $financeAccountRepository,
                        $financeTreasurerScope,
                        new \Modules\Finance\Service\ReceiptService(
                            new \Modules\Finance\Repository\AttachmentRepository($pdo, $encryptionService),
                            $financeAccountRepository,
                            new \Modules\Finance\Repository\TransactionAttachmentRepository($pdo),
                            $financeFileStorage,
                            new \Modules\Finance\Repository\TransactionRepository($pdo, $encryptionService),
                            $settingService,
                            // The AI reading (#1342 §A). A receipt filed by
                            // the relève is queued for it exactly as one
                            // uploaded by hand: ReceiptService::store()
                            // queues it, and only when it was given this.
                            // Left out, every receipt arriving by e-mail
                            // landed with no amount, date or merchant.
                            new \Modules\Finance\Service\ReceiptExtractionService(
                                $schedulerService,
                                $context->getOptional(\Modules\LlmConnector\Api\LlmConnectorInterface::class)
                            )
                        ),
                        $financeScoutYearId
                    );

                    $registry->register(new \Modules\Finance\Mail\FinanceMessageConsumer(
                        $financeAccountRepository,
                        $financeTreasurerScope,
                        $pdo,
                        $encryptionService,
                        // The current year, resolved here rather than
                        // carried on the context: the scheduled path has no
                        // session and no "effective" year, and the treasurer
                        // rule is about who holds the badge THIS year.
                        $financeScoutYearId,
                        $financeReceipts,
                        // No actor: see above.
                        null,
                        // Core\File\StoredFileReader, never the encrypted
                        // storage directly: the attachment this reads was
                        // written by UploadHandler and is NOT encrypted, so
                        // retrieve() handed plaintext to decrypt(), threw,
                        // and the consumer's catch turned that into « pas
                        // d'octets » — silently, on every message.
                        //
                        // And it says so when it still cannot read: an id
                        // and nothing else, a filename being personal data
                        // (§8.6). THIS is the path that matters — the
                        // relève runs from the scheduler.
                        static function (int $fileId) use ($financeStoredFileReader, $journalService): ?string {
                            $content = $financeStoredFileReader->read($fileId);
                            if ($content === null) {
                                $journalService->log(
                                    'finance',
                                    'inbound_receipt_unreadable',
                                    'warning',
                                    'Pièce jointe illisible : aucun reçu créé',
                                    ['file_id' => $fileId],
                                    null
                                );
                            }

                            return $content;
                        },
                        // « Cette adresse anime-t-elle un seul staff ? ».
                        // $memberEmailRepository is NOT optional here: built
                        // without it, an animateur writing from a confirmed
                        // secondary address staffs no section at all and
                        // their receipt lands in the sorting pile for
                        // nothing.
                        new \Modules\Finance\Mail\SenderStaffAccountResolver(
                            new \Core\Member\SectionStaffAuthorizationService(
                                new \Core\Member\Repository\StaffedSectionRepository(
                                    \Core\Database\Connection::withPdo($pdo),
                                    $encryptionService,
                                    new \Core\Member\MemberEmailRepository($pdo, $encryptionService)
                                ),
                                new \Core\Member\SectionService(
                                    new \Core\Member\Repository\SectionRepository(
                                        \Core\Database\Connection::withPdo($pdo)
                                    ),
                                    new \Core\Member\Repository\MemberProfileRepository(
                                        \Core\Database\Connection::withPdo($pdo),
                                        $encryptionService,
                                        new \Core\Badge\MemberBadgeRepository($pdo)
                                    )
                                )
),
                            $financeAccountRepository,
                            $financeScoutYearId,
                            // Turns the reception date into its year (#1342, #1526).
                            new \Core\Config\ScoutYearService($pdo)
                        ),
                        // The treasurers are told from here, where the
                        // relève actually runs.
                        $notificationService === null ? null : new \Modules\Finance\Mail\FinanceMailNotifier(
                            $notificationService,
                            $pdo,
                            new \Core\Badge\BadgeRepository($pdo),
                            new \Core\Badge\MemberBadgeRepository($pdo),
                            $userAccountRepo,
                            new \Core\Member\MemberAccountResolver(
                                new \Core\Import\MemberYearRepository($pdo),
                                new \Core\Member\MemberEmailRepository($pdo, $encryptionService),
                                $userAccountRepo
                            ),
                            new \Modules\Finance\Mail\MailPropositionVisibility(
                                $financeAccountRepository,
                                $financeTreasurerScope,
                                new \Core\Security\RoleResolver(
                                    new \Core\Import\MemberYearRepository($pdo),
                                    $encryptionService,
                                    $pdo,
                                    new \Core\Member\MemberEmailRepository($pdo, $encryptionService)
                                ),
                                $financeScoutYearId
                            ),
                            $financeScoutYearId
                        ),
                        // The other silence on this path: the bytes were
                        // read, finance refused to file them, and the
                        // consumer swallowed the throw to keep the
                        // association standing — message filed, receipts
                        // screen empty, nothing anywhere saying why
                        // (#175). And THIS is the path that matters: the
                        // relève runs from the scheduler, where no user is
                        // watching a request fail.
                        //
                        // The reason goes in the context, not the
                        // description: that column is a VARCHAR(500) and a
                        // throwable's message is not bounded. An id and a
                        // mime type, never the filename — personal data
                        // (§8.6).
                        static function (
                            \Throwable $e,
                            string $mimeType,
                            int $attachmentId
                        ) use ($journalService): void {
                            $journalService->log(
                                'finance',
                                'inbound_receipt_not_filed',
                                'warning',
                                "Reçu reçu par courriel non classé : le module finances l'a refusé",
                                [
                                    'attachment_id' => $attachmentId,
                                    'mime_type' => $mimeType,
                                    'exception' => $e::class,
                                    'reason' => $e->getMessage(),
                                ],
                                null
                            );
                        },
                        // What a stored attachment says (#1342): the deferred
                        // pass reads a general-address message's documents
                        // to tell a receipt from the rest. Its text on the
                        // site first; a photo or a scan is transcribed at the
                        // OCR tier, once per message at most. Without a
                        // connector, the text layer alone.
                        new \Core\Mail\AttachmentTextReader(
                            $financeStoredFileReader,
                            new \Core\File\PdfTextExtractor($journalService),
                            $context->getOptional(\Modules\LlmConnector\Api\LlmConnectorInterface::class),
                            // Drawn under a time limit (issue #1901).
                            new \Core\File\PdfRasterizer($journalService)
                        ),
                        // Whether the stored message's box is the treasury's
                        // own — the question the arrival pass is told.
                        $inboundMail,
                        // What became of each attachment, one journal line
                        // each: filed, already in finance, not a receipt
                        // (#1406). Before it, all of those left the same
                        // journal — nothing.
                        new \Modules\Finance\Mail\MailReceiptTrace($journalService),
                        // Whether a receipt filed here may later be matched
                        // to a movement without a treasurer (#1526): a
                        // verified From: of the reception year's staff.
                        // Absent, every match is only proposed.
                        new \Modules\Finance\Mail\SenderTrust(
                            new \Modules\Finance\Repository\SenderStaffRepository(
                                $pdo,
                                $encryptionService,
                                new \Core\Member\MemberEmailRepository($pdo, $encryptionService),
                                new \Core\Badge\BadgeRepository($pdo)
                            ),
                            new \Core\Config\ScoutYearService($pdo)
                        )
                    ));
                }

                // Order is immaterial here too (§8.58): a dedicated camps
                // box is open to camps alone by configuration, and on a
                // shared box every consumer the operator allowed is asked.
                if ($inboundMail !== null && in_array('camps', $enabledModuleIds, true)) {
                    $llm = $context->getOptional(\Modules\LlmConnector\Api\LlmConnectorInterface::class);
                    $campsPlaceRepo = new \Modules\Camps\Repository\PlaceRepository($pdo, $encryptionService);
                    $campsCampRepo = new \Modules\Camps\Repository\CampRepository($pdo, $encryptionService);
                    $campsMessageReader = new \Modules\Camps\Mail\MessageReader();

                    $registry->register(new \Modules\Camps\Mail\CampsMessageConsumer(
                        $campsCampRepo,
                        $pdo,
                        $encryptionService,
                        $inboundMail,
                        new \Modules\Camps\Service\DocumentService(
                            new \Modules\Camps\Repository\DocumentRepository($pdo),
                            new \Core\File\AttachedFileRemover($fileRepository, $storagePath),
                            new \Core\File\UploadHandler(
                                $fileRepository,
                                $storagePath,
                                $diskBudget,
                                // A camp's documents are stored encrypted (issue #1733).
                                new \Core\File\EncryptedFileStorageService(
                                    $fileRepository,
                                    $encryptionService,
                                    $storagePath
                                )
                            ),
                            $auditService
                        ),
                        new \Modules\Camps\Mail\MailFieldCompletionService(
                            $campsCampRepo,
                            new \Modules\Camps\Repository\FieldProposalRepository($pdo, $encryptionService),
                            $auditService,
                            $campsMessageReader
                        ),
                        new \Modules\Camps\Mail\StayFromMailService(
                            $campsCampRepo,
                            new \Modules\Camps\Service\CampService($campsCampRepo, $auditService, $campsPlaceRepo),
                            new \Modules\Camps\Service\PlaceService($campsPlaceRepo, $auditService),
                            new \Modules\Camps\Service\DuplicatePlaceDetector($campsPlaceRepo, $llm),
                            $campsMessageReader,
                            $settingService,
                            $llm,
                            // The deferred pass is exactly where an
                            // attachment's BYTES are allowed to be read
                            // (§8.58) — never inside the sync loop.
                            new \Core\Mail\AttachmentTextReader(
                                new \Core\File\StoredFileReader(
                                    $fileRepository,
                                    new \Core\File\EncryptedFileStorageService(
                                        $fileRepository,
                                        $encryptionService,
                                        $storagePath
                                    ),
                                    $storagePath
                                ),
                                // Read in a child process (issue #1528).
                                new \Core\File\PdfTextExtractor($journalService),
                                // The last resort: a scanned contract,
                                // transcribed at the OCR tier. A PDF that
                                // carries its own text never costs a call.
                                $llm,
                                // Drawn under a time limit (issue #1901).
                                new \Core\File\PdfRasterizer($journalService)
                            ),
                            // Every refusal of this path lands in the
                            // journal, named. It is the module's most
                            // asked-about behaviour and was its most silent.
                            $journalService
                        ),
                        // The stay a message names rather than the stay it
                        // would invent. Built beside the service above and
                        // deliberately NOT inside it: it obeys none of
                        // `camps_auto_create_from_mail`'s guards, because
                        // attaching a message to a booking the unit already
                        // made writes nothing new down.
                        new \Modules\Camps\Mail\ExistingStayMatcher(
                            $campsCampRepo,
                            $campsMessageReader,
                            $journalService
                        ),
                        // The model as a last resort between two stays:
                        // orders the propositions, never associates.
                        modelChoice: new \Modules\Camps\Mail\StayChoiceByModel($llm),
                        // The stay's chiefs are told of a proposition, or
                        // of a stay created from a message, from here —
                        // the deferred pass is the one that creates stays.
                        notifier: $notificationService === null ? null : new \Modules\Camps\Mail\CampsMailNotifier(
                            $notificationService,
                            new \Modules\Camps\Service\ReviewNotificationService(
                                $campsCampRepo,
                                new \Core\Member\SectionService(
                                    new \Core\Member\Repository\SectionRepository(
                                        \Core\Database\Connection::withPdo($pdo)
                                    ),
                                    new \Core\Member\Repository\MemberProfileRepository(
                                        \Core\Database\Connection::withPdo($pdo),
                                        $encryptionService,
                                        new \Core\Badge\MemberBadgeRepository($pdo)
                                    )
                                ),
                                $userAccountRepo,
                                $encryptionService,
                                $pdo,
                                $notificationService
                            )
                        ),
                        // Never one of the unit's own addresses taught to a
                        // stay as a contact (issue #1519).
                        unitAddresses: new \Core\Mail\UnitAddresses(
                            $settingService,
                            static fn(): array => $inboundMail->probeAddressesFor(
                                \Modules\Camps\Mail\CampsMessageConsumer::CONSUMER_ID
                            )
                        )
                    ));
                }

                // Both passes go through this registry, so both get the
                // same journal — including for the failures it swallows.
                $registry->setAnalysisJournal(
                    new \Modules\InboundMail\Service\AnalysisJournal($journalService)
                );

                return $registry;
        };

        $runner->registerHandlerFactory(
            'inbound_mail',
            \Modules\InboundMail\Task\SyncMailboxesHandler::TASK_KEY,
            static function (\Core\Scheduler\TaskContext $context) use (
                $inboundConsumerRegistry
            ): \Core\Scheduler\TaskHandlerInterface {
                // Who analyses each box follows from its purpose alone
                // (§8.58): the general box is offered to every consumer of
                // this registry, a reserved box to its module. The quota,
                // its alert and the journals are the sync factory's — the
                // same one « Relever le courrier maintenant » uses
                // (issue #1489).
                return new \Modules\InboundMail\Task\SyncMailboxesHandler(
                    $inboundConsumerRegistry($context)
                );
            }
        );
        // The interval is a setting (« Intervalle entre deux relèves »), so
        // bootstrap() is handed the settings rather than a constant: it is
        // also what pulls a run queued at an older, longer interval
        // forward, so a shortened delay applies on the next page view
        // instead of after the old one finally elapses.
        \Modules\InboundMail\Task\SyncMailboxesHandler::bootstrap($schedulerService, $settingService);

        // The deferred, content-level pass (§8.58): everything that needs
        // an attachment's BYTES rather than its metadata. Never inside the
        // synchronisation loop — a PDF extraction there would blow through
        // max_execution_time and leave the cursor unmoved, so the same
        // doomed run would repeat on every tick.
        $runner->registerHandlerFactory(
            'inbound_mail',
            \Modules\InboundMail\Task\AnalyzeStoredMessagesHandler::TASK_KEY,
            static fn(\Core\Scheduler\TaskContext $context): \Core\Scheduler\TaskHandlerInterface
                => new \Modules\InboundMail\Task\AnalyzeStoredMessagesHandler(
                    $inboundConsumerRegistry($context),
                    new \Modules\InboundMail\Service\AnalysisJournal($journalService)
                )
        );
        \Modules\InboundMail\Task\AnalyzeStoredMessagesHandler::bootstrap($schedulerService);

        // The retention that makes storing everything defensible (§8.58).
        // It asks the consumers which messages one of them still needs
        // before removing any (issue #1912, Service\PurgeGuard).
        $runner->registerHandlerFactory(
            'inbound_mail',
            \Modules\InboundMail\Task\PurgeUnlinkedMessagesHandler::TASK_KEY,
            static fn(\Core\Scheduler\TaskContext $context): \Core\Scheduler\TaskHandlerInterface
                => new \Modules\InboundMail\Task\PurgeUnlinkedMessagesHandler(
                    $inboundConsumerRegistry($context)
                )
        );
        \Modules\InboundMail\Task\PurgeUnlinkedMessagesHandler::bootstrap($schedulerService);
    }

    // ── The inbound-mail capability, with its consumers ─────────────────
    //
    // Registered here rather than with the other capabilities above,
    // because it needs the two things built since: the consumer graph and
    // the TaskContext. Resolution is lazy all the same — nothing above
    // asks for it while this function runs.
    $capabilities->register(
        \Modules\InboundMail\Api\InboundMailInterface::class,
        'inbound_mail',
        static function () use (
            $pdo,
            $encryptionService,
            $settingService,
            $journalService,
            $storagePath,
            $inboundConsumerRegistry,
            $context
        ): object {
            // **With the consumers, as public/index.php builds it** (issue
            // #1475). Without them `reanalyzeUnlinked()` found no consumer
            // and answered zero: a message the deferred pass filed on a
            // booking never brought the rest of its sender's mail along on
            // this path, and nothing said so. The registry fills itself on
            // first use, because the consumers are built FROM this very
            // capability — asking for them now would ask for it again
            // before it exists.
            $consumers = new \Modules\InboundMail\Service\MessageConsumerRegistry();
            $consumers->deferTo(
                // Nobody to ask when `inbound_mail` was off as this pass
                // started: no consumer graph was wired.
                static fn (): iterable => $inboundConsumerRegistry === null
                    ? []
                    : $inboundConsumerRegistry($context)->all()
            );

            return new \Modules\InboundMail\Service\InboundMailService(
                new \Modules\InboundMail\Repository\InboundMessageRepository($pdo, $encryptionService),
                new \Modules\InboundMail\Repository\InboundMailboxRepository($pdo, $encryptionService),
                new \Core\File\FileRepository($pdo),
                $consumers,
                // A consumer that throws during a re-run is journalled,
                // like everywhere else this path analyses mail.
                new \Modules\InboundMail\Service\AnalysisJournal($journalService),
                // Signed reply addresses (§8.58) for the mail a task sends —
                // the rental reminders, for one: the box reserved to the
                // consumer, else the first enabled general box whose account
                // is an address.
                new \Modules\InboundMail\Service\ReplyAddressService(
                    new \Modules\InboundMail\Repository\InboundMailboxRepository($pdo, $encryptionService),
                    $encryptionService,
                    $settingService
                ),
                // Row AND bytes when a retention window takes an attachment
                // away (#242).
                new \Core\File\EncryptedFileStorageService(
                    new \Core\File\FileRepository($pdo),
                    $encryptionService,
                    $storagePath
                ),
                // A person's associations are journalled on every path
                // (#1519); a task makes none, but builds the same service.
                $journalService
            );
        }
    );

    // ── Recurring-task seeds that used to live on the web path only ─────
    //
    // seed() is idempotent (one indexed lookup when the chain is already
    // live), so seeding from both entry points costs nothing and means a
    // site reached only by its crontab still runs them. The rental
    // handlers themselves are auto-resolved from the manifest: their
    // self-built services read the finance and inbound-mail capabilities
    // off the context, so the web path and the crontab now produce the
    // SAME reminders — including the money ones a real crontab used to
    // silently omit.
    // The purge of stale session files (Core\Security\Task\
    // PurgeSessionFilesHandler, issue #1537): PHP's own collector often never
    // runs, and every cookieless request leaves a file.
    $schedulerService->seed(
        'core',
        \Core\Security\Task\PurgeSessionFilesHandler::TASK_KEY,
        \Core\Security\Task\PurgeSessionFilesHandler::REFERENCE,
        new \DateTimeImmutable()
    );
    // The removal of the password, passkeys and device credentials of an
    // address no member has carried for weeks (issue #2043).
    $schedulerService->seed(
        'core',
        \Core\Security\Task\RetireDetachedCredentialsHandler::TASK_KEY,
        \Core\Security\Task\RetireDetachedCredentialsHandler::REFERENCE,
        new \DateTimeImmutable()
    );
    // The removal of the push devices of accounts that can no longer sign in
    // (issue #1915).
    $schedulerService->seed(
        'core',
        \Core\Notification\Task\PruneShutOutPushDevicesHandler::TASK_KEY,
        \Core\Notification\Task\PruneShutOutPushDevicesHandler::REFERENCE,
        new \DateTimeImmutable()
    );
    // The RGPD retention purge (Core\Privacy\Task\PurgeFormerMembersHandler,
    // chantier #1672 IT-04): former members and unused accounts past the
    // configured duration. Seeded on every site; it erases nobody by the
    // duration until a superadmin confirmed it on /config/rgpd/purge.
    $schedulerService->seed(
        'core',
        \Core\Privacy\Task\PurgeFormerMembersHandler::TASK_KEY,
        \Core\Privacy\Task\PurgeFormerMembersHandler::REFERENCE,
        new \DateTimeImmutable()
    );
    // The retention of the privacy policy's acknowledgements and of the
    // versions nothing cites any more (chantier #1672 IT-06).
    $schedulerService->seed(
        'core',
        \Core\Privacy\Task\PurgePolicyAcknowledgementsHandler::TASK_KEY,
        \Core\Privacy\Task\PurgePolicyAcknowledgementsHandler::REFERENCE,
        new \DateTimeImmutable()
    );
    // The purge of the copies of a person's data past their lifetime and
    // of any archive no copy names (chantier #1672 IT-11). Brought forward
    // to the first expiry by every copy prepared; daily otherwise.
    $schedulerService->seed(
        'core',
        \Core\Privacy\Request\Copy\Task\PurgePrivacyExportsHandler::TASK_KEY,
        \Core\Privacy\Request\Copy\PrivacyExportService::PURGE_REFERENCE,
        new \DateTimeImmutable()
    );

    if (in_array('rental', $enabledModuleIds, true)) {
        \Modules\Rental\Task\SendRentalRemindersHandler::bootstrap($schedulerService);
        \Modules\Rental\Task\PurgeRentalBookingsHandler::bootstrap($schedulerService);
        // The third sister, left behind in public/index.php's own body
        // until it was noticed: a site reached only by its crontab never
        // seeded the hourly hold-expiry poller at all. Availability was
        // never the point — a hold is lapsed the moment its deadline
        // passes, which the calculator reads directly — but
        // Service\RentalBookingService::expireLapsedHolds() also REFUSES
        // the pending change requests of an expired hold (without which
        // "the renter's tracking page kept offering « Accepter » on a
        // proposal for a booking that no longer existed"), journals and
        // audits the expiry. On a crontab-only site none of that happened.
        \Modules\Rental\Task\ExpireRentalHoldsHandler::bootstrap($schedulerService);
    }

    // The SOS line checked against the duty planning every hour (issue
    // #1102): a failed transition or a line moved at the operator is
    // corrected, and an outage that persists stays on the attention page.
    // Owed to whoever dials the emergency number, so a crontab-only site
    // runs it too. The handler is auto-resolved from the manifest.
    if (in_array('sos_staff', $enabledModuleIds, true)) {
        \Modules\SosStaff\Task\ReconcileRedirectHandler::bootstrap($schedulerService);
        // The retention of the duty planning (issue #1681): a year, whether
        // or not an administrator saves a month.
        \Modules\SosStaff\Task\PurgeOnCallHandler::bootstrap($schedulerService);
    }

    // The automatic sending of registration decision e-mails (issue #843,
    // IT-09). Seeded here rather than on the web path with the module's
    // other pollers, because what it does is owed to a family at a due
    // date: a site reached only by its crontab must send it too. The
    // handler is auto-resolved from the manifest.
    // The automatic acceptance of the « Oui » requests (IT-10) joins it
    // for the same reason: an accepted request is an e-mail planned for a
    // family, whether or not anybody visits the site.
    if (in_array('registration', $enabledModuleIds, true)) {
        \Modules\Registration\Task\SendDecisionEmailsHandler::bootstrap($schedulerService);
        \Modules\Registration\Task\AutoAcceptRequestsHandler::bootstrap($schedulerService);
    }

    // One pass over the videos converted before their metadata was removed
    // (issue #1937).
    if (in_array('gallery', $enabledModuleIds, true)) {
        \Modules\Gallery\Task\StripVideoMetadataHandler::bootstrap($schedulerService, $settingService);
    }

    // The receipts that never got their AI reading (#1342, decision 9),
    // given it a few an hour. Seeded here, with the other chains that must
    // run on a site reached only by its crontab.
    if (in_array('finance', $enabledModuleIds, true)) {
        \Modules\Finance\Task\BackfillReceiptReadingsHandler::bootstrap($schedulerService);
        // And the mail already associated whose receipt was never filed,
        // walked once, until a run finds nothing left.
        \Modules\Finance\Task\CatchUpMailReceiptsHandler::bootstrap($schedulerService, $settingService);
        // Once, then never again: the movements imported under a key no
        // import writes any more (issue #2073).
        \Modules\Finance\Task\RemoveFallbackKeyMovementsHandler::bootstrap($schedulerService, $settingService);
        // The structured communications already given and already seen at
        // the bank, caught up until a run finds nothing left (issue #2201).
        \Modules\Finance\Task\IndexCommunicationsHandler::bootstrap($schedulerService, $settingService);
        // The three chains that used to be armed by « Configuration >
        // Finances » alone (issue #1445), a superadmin page a unit may
        // never open: the nightly reconciliation FamilyPaymentService
        // relies on, the monthly movement retention, and the daily
        // campaign-file retention — an RGPD promise. Their first runs keep
        // the moments that page gave them.
        \Modules\Finance\Task\ReconcileReceivablesHandler::bootstrap($schedulerService);
        $schedulerService->seed('finance', 'purge_old_movements', 'monthly', '+1 month');
        \Modules\Finance\Task\PurgeCampaignFilesHandler::bootstrap($schedulerService);
    }

    // The daily digest of the responses to the news forms (issue #1594),
    // armed by the chiefs' management page alone until now: a unit where
    // nobody opened it never sent one. The handler is auto-resolved from
    // the manifest.
    if (in_array('news', $enabledModuleIds, true)) {
        \Modules\News\Task\SendResponseDigestHandler::bootstrap($schedulerService);
    }

    // The documents that may carry personal data, encrypted at rest in the
    // background (issue #1733): those stored in clear before, and those a
    // restored backup brings back in clear. One chain per module that owns
    // such documents, each seeded only while its module is enabled. The
    // handlers are auto-resolved from the manifests.
    if (in_array('camps', $enabledModuleIds, true)) {
        \Modules\Camps\Task\EncryptDocumentsHandler::bootstrap($schedulerService);
    }
    if (in_array('rental', $enabledModuleIds, true)) {
        \Modules\Rental\Task\EncryptDocumentsHandler::bootstrap($schedulerService);
    }
    if (in_array('mass_mail', $enabledModuleIds, true)) {
        \Modules\MassMail\Task\EncryptAttachmentsHandler::bootstrap($schedulerService);
    }
    if (in_array('inbound_mail', $enabledModuleIds, true)) {
        \Modules\InboundMail\Task\EncryptAttachmentsHandler::bootstrap($schedulerService);
    }

    // The purge of the discussion groups' rate-limit rows (issue #1595): the
    // handler re-arms its successor and nothing ever armed the first run, so
    // the table only grew. The handler is auto-resolved from the manifest.
    if (in_array('groups', $enabledModuleIds, true)) {
        \Modules\Groups\Task\PurgeRateLimitHandler::bootstrap($schedulerService);

        // The four lifecycle chains (issue #1649): the handlers re-arm their
        // successor through GroupsTaskFactory::rescheduleDaily() and nothing
        // ever armed the first run, so inactive groups never closed, nothing
        // was purged at the end of its retention, and the section groups
        // came only from the module's page. The two that delete for good
        // wait a week for their first pass (their handlers say why).
        \Modules\Groups\Task\EnsureSectionGroupsHandler::bootstrap($schedulerService);
        \Modules\Groups\Task\CloseInactiveGroupsHandler::bootstrap($schedulerService);
        \Modules\Groups\Task\PurgePostsHandler::bootstrap($schedulerService);
        \Modules\Groups\Task\PurgeClosedGroupsHandler::bootstrap($schedulerService);
    }

    // The mailing queue's chain, started again when messages wait and no
    // batch is queued or running (issue #1443): a batch whose re-arm failed
    // with it, a row cancelled by hand, a queue left by a version that did
    // not re-arm a failed batch. Not a recurring chain — it exists only
    // while something waits — so it is asked through the messages first,
    // one indexed lookup that answers « nothing » on nearly every request,
    // and queued through the task-wide guard that sees a running batch.
    if (in_array('mass_mail', $enabledModuleIds, true)) {
        \Modules\MassMail\Task\SendBatchHandler::bootstrap(
            $schedulerService,
            new \Modules\MassMail\Repository\DeliveryRepository($connection->getPdo(), $encryptionService),
            $journalService
        );
    }

    // Existing providers need capability evidence on the first cron pass after upgrading.
    if (in_array('llm_connector', $enabledModuleIds, true)) {
        \Modules\LlmConnector\Task\RefreshModelsHandler::bootstrap($schedulerService);
    }

    return $context;
}
