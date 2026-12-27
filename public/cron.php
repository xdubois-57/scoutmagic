<?php

/**
 * Cron entry point for scheduled tasks.
 * Usage: php public/cron.php
 * Cron: * * * * * /usr/bin/php /path/to/public/cron.php
 *
 * Silent on stdout in normal operation, from the first line to the last
 * (#1508): most hosts mail whatever a cron job prints to the account
 * holder, and the documented crontab line redirects nothing, so one line
 * here is one email per pass — hundreds a day, until the operator learns
 * to ignore that mailbox or switches the cron off. What a pass did is
 * already where people look for it: the journal, Santé du cron (the
 * heartbeat and 'cron_last_run' stamps) and the Actions planifiées screen.
 * A real error still reaches stderr, which PHP itself writes to.
 * Tests\Architecture\CronEntryPointIsSilentTest keeps it that way.
 */

declare(strict_types=1);

// No stack trace of this process carries call arguments, whatever the host's
// php.ini says (issue #2020). Before anything that can throw.
ini_set('zend.exception_ignore_args', '1');

// CLI only. This file lives inside the document root (public/) so the same
// PHP-FPM/CGI runtime that serves the site can run it from crontab, but a
// web request must never reach it: public/.htaccess only rewrites paths
// that do NOT exist on disk, so GET /cron.php would otherwise execute the
// full scheduler pass — backups, updates, resets, journal purge — for any
// anonymous visitor, at whatever rate they cared to ask for it. There is
// nothing to serve to a browser here, so a non-CLI entry is a flat 404.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Heartbeat, written before ANYTHING else — before the autoloader, before
// SecretManager, before the database exists.
//
// The DB stamp further down ('cron_last_run') is written only once
// autoload + secrets + a live connection + the single-flight lock have all
// succeeded, so it answers "a pass started its work", never merely "the
// crontab fired". Those are different facts, and the difference is exactly
// what went undiagnosed in production: a crontab entry configured on the hosting panel with a bare
// script path (no `php` prefix) executed nothing at all for days, and
// `cron_last_run: 0` looked identical to a site whose operator had simply
// never configured one. The setup page's cron gate needs the same
// distinction even earlier — it runs while the site is NOT yet
// initialized, where the database, and therefore 'cron_last_run', do not
// exist at all.
//
// Best effort by construction, and never a reason for a cron pass not to
// happen: a missing or unwritable storage/temp is silently skipped. It
// must never fatal and must never print — anything on stdout here becomes
// an email from the host's cron daemon on every single minute.
if (@is_dir(__DIR__ . '/../storage/temp')) {
    @file_put_contents(__DIR__ . '/../storage/temp/cron-heartbeat', (string) time());
}

// Marks this process as a real entry point, so the shared composition
// files it requires (public/scheduler-bootstrap.php) refuse to run when
// hit directly over HTTP.
define('SCOUTMAGIC_ENTRYPOINT', true);

$composerAutoloader = require_once __DIR__ . '/../vendor/autoload.php';

// Same wall clock as public/index.php — a scheduled action written by a web
// request and claimed by this pass has to be read on the clock it was
// written on. See Core\Config\AppClock.
\Core\Config\AppClock::apply();

// Same safety net as public/index.php — see Core\System\ComposerAutoloadSync's
// own docblock. Needed here too: a scheduled task from a module whose PSR-4
// entry predates the last time vendor/ was regenerated would otherwise fail
// with "Class not found" the moment cron runs it, even though every web
// request already works fine.
\Core\Http\ErrorHandler::register(false);
// PHP's own error log is never left under the document root (issue #2104).
\Core\Http\ErrorHandler::confineErrorLog(dirname(__DIR__), __DIR__);
\Core\System\ComposerAutoloadSync::apply($composerAutoloader, __DIR__ . '/../composer.json');

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Cookie\CookieConsentService;
use Core\Database\Connection;
use Core\Database\DeploymentMigration;
use Core\Maintenance\AbandonedInstallSweeper;
use Core\Maintenance\UpdateHistoryRepository;
use Core\Http\Router;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\DkimManager;
use Core\Mail\MailServiceFactory;
use Core\Module\ModuleManager;
use Core\Module\ModuleRegistryRepository;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Notification\VapidKeyPairFactory;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerRunner;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Member\MemberEmailRepository;
use Core\Security\Role;
use Core\Security\RoleResolver;
use Core\Security\SecretManager;
use Core\Security\UserAccountRepository;
use Core\View\MenuBuilder;
use Core\Notification\WebPushFactory;

// Check initialization
$secretManager = new SecretManager(
    __DIR__ . '/../storage/keys/master.key',
    __DIR__ . '/../storage/config/secrets.enc'
);

if (!$secretManager->isInitialized()) {
    // Normal before « Installer »: the installation guide has the crontab
    // configured first, so this runs every minute until then. Silent — the
    // setup page's cron gate reads the heartbeat written above instead.
    exit(1);
}

// A portable restore killed while it wrote the site's keys leaves a pair
// that does not open (issue #2139): put back the pair it held aside before
// anything reads them. Files only — the rest of the recovery is below.
\Core\Maintenance\Task\RestoreBackupHandler::recoverHeldSecrets(dirname(__DIR__) . '/storage');

$secrets = $secretManager->readSecrets();

$connection = new Connection(
    $secrets['db_host'] ?? 'localhost',
    (int) ($secrets['db_port'] ?? 3306),
    $secrets['db_name'] ?? '',
    $secrets['db_user'] ?? '',
    $secrets['db_password'] ?? ''
);

$pdo = $connection->getPdo();

// ONE pass at a time (Core\Scheduler\CronPassLock).
//
// The crontab starts a pass every minute; a pass is not bounded by a
// minute. It migrates the whole declared schema with a 900 s budget, then
// runs every overdue task, and a single handler — a full backup, an
// update install, one LLM call per uncategorised movement — can outlast
// several ticks on its own. Nothing used to stop those passes overlapping
// because, until the crontab became a requirement, there was rarely a
// crontab to overlap with.
//
// Taken here, before anything is stamped or done: a pass that stands down
// never started its work, so it must not write `cron_last_run` (which
// means "a pass took the lock and started") nor a `CronRunHistory` entry.
//
// **And it exits SILENTLY**, which is the deliberate part. Anything this
// script prints becomes an email from the host's cron daemon, so a backup
// running for ten minutes would send ten "skipped" emails — the operator
// would either learn to ignore the mailbox or turn the crontab off, and
// both are worse than the overlap. Skipping is normal operation, not an
// incident: `Core\Scheduler\CronHealth` still reads the site as active
// throughout, because the heartbeat at the top of this file is written
// before the lock is ever asked for.
if (!\Core\Scheduler\CronPassLock::acquire($pdo)) {
    exit(0);
}

$encryptionService = EncryptionService::fromEncodedKeys(
    (string) ($secrets['encryption_key'] ?? ''),
    (string) ($secrets['blind_index_key'] ?? '')
);

// A restore whose process died after its first write (issue #2139) — its
// record under storage/temp, its lock free — is rolled back to the safety
// copy it took, here: before anything below reads a database that may be
// half one date, half the other, or lack `settings` or `scheduled_actions`
// altogether. Hence a context built from the connection alone, which sends
// nothing: the pass after tells the requester. A restore still running
// holds the lock and is left alone. The rollback replaced the database:
// this pass ends there, as after any task that did.
if ((new \Core\Maintenance\Task\RestoreBackupHandler())->recoverInterrupted(new \Core\Scheduler\TaskContext(
    $connection,
    $encryptionService,
    new \Core\Mail\MailService('local', '', '', '', new DkimManager(dirname(__DIR__) . '/storage'), ''),
    new JournalService(new JournalRepository($pdo)),
    new SettingService(new SettingRepository($pdo)),
    new UserAccountRepository($pdo, $encryptionService),
    dirname(__DIR__) . '/storage'
))) {
    exit(0);
}

// Create services
$settingService = new SettingService(new SettingRepository($pdo));

// What is written, and when — four traces, three of them at the START:
//
// - the heartbeat file, at the very top of this file (launched at all);
// - `cron_last_run`, HERE: this pass holds the lock and is about to do its
//   work — before the modules load, before the migration, before a single
//   task runs. It says nothing about whether the pass gets to the end;
// - one `CronRunHistory` entry, a few lines down, at the same moment;
// - `CronPassEnd`, at the very END of this file, after every task and
//   every purge: the one trace that says a pass went all the way through.
//
// A pass that dies in between (memory exhausted, killed by the host, a
// fatal error in a handler) leaves the first three and not the last, and
// Core\Scheduler\CronHealth reads that difference (issue #1439). All four
// are written here and nowhere else, which is what makes them evidence: a
// web request cannot produce them. Core\Http\Controller\
// NotificationConfigController warns on /config/notifications when
// `cron_last_run` is missing or stale.
$settingService->register(
    'cron_last_run',
    '0',
    'number',
    'Dernier passage du cron réel démarré',
    'Horodatage (timestamp Unix) du début du dernier passage de public/cron.php, écrit avant les tâches : il '
    . 'ne dit pas si ce passage est allé jusqu\'au bout (voir « Dernier passage du cron réel terminé »). '
    . 'Écrit par lui seul. Lecture seule.',
    null,
    null,
    null,
    false,
    999
);
$cronSettingRepository = new SettingRepository($pdo);
$cronSettingRepository->updateValue(null, 'cron_last_run', (string) time());

// The identity rows, because a portable restore finishes HERE.
// Task\RestoreBackupHandler's resume pass calls
// PortableRestore::adoptNewIdentity(), which UPDATEs these rather than
// creating them — deliberately, since a `settings` row's label and type
// belong to whoever declares it. Immediately after a restore the database
// is the ORIGIN's, and an origin running an older ScoutMagic never had the
// "restored from" row at all: without this call the update matches nothing
// and the identifier of the site being left behind is lost without a
// sound. The web entry point already registers them; this one is where the
// restore actually completes.
\Core\Statistics\InstallationIdentityService::register($settingService);

// ...and the ring buffer beside it. One stamp answers "did a real cron
// ever run"; it cannot answer "how often", and a crontab configured hourly
// on a host that silently drops it looks identical through one stamp to a
// crontab firing every minute. Only the intervals tell them apart, and an
// interval needs two timestamps (Core\Scheduler\CronRunHistory).
\Core\Scheduler\CronRunHistory::register($settingService);
\Core\Scheduler\CronRunHistory::record($cronSettingRepository, time());
// Registered here with its siblings, written only at the very end of the
// file: record() updates the row, it does not create one.
\Core\Scheduler\CronPassEnd::register($settingService);

// What THIS PHP can execute (#700) is measured after the scheduled work
// below: see CronExecutionFacts::recordIfDue() further down.
\Core\System\CronExecutionFacts::register($settingService);
// The install that can refuse an archive runs here, so the row it writes
// for the dashboard is declared here too (issue #2044).
\Core\Maintenance\Task\InstallUpdateHandler::registerIntegrityRefusalSetting($settingService);
$journalRepo = new JournalRepository($pdo);
$journalService = new JournalService($journalRepo);
$settingService->setJournalService($journalService);

// An uncaught throwable in a scheduled task is exactly the kind of error
// nobody is watching a terminal for — journal it too, now that there is a
// database to journal it to (Core\Http\ErrorHandler class docblock).
\Core\Http\ErrorHandler::setJournalService($journalService);
$schedulerRepo = new SchedulerRepository($pdo);
$runner = new SchedulerRunner($schedulerRepo, $journalService);
$userAccountRepo = new UserAccountRepository($pdo, $encryptionService);
// Role resolution, wired exactly as public/index.php wires it — see the
// NotificationService construction below for why this entry point can no
// longer do without it.
$scoutYearService = new ScoutYearService($pdo);
$authorizationYearService = new \Core\ScoutYear\AuthorizationYearService($scoutYearService, $settingService);
$roleResolver = new RoleResolver(
    new MemberYearRepository($pdo),
    $encryptionService,
    $pdo,
    new MemberEmailRepository($pdo, $encryptionService)
);
$dkimManager = new DkimManager(__DIR__ . '/../storage/keys');
// short_name, mail_from_address, mail_from_name, dkim_selector and
// mail_reply_address all live in the settings table (migrated out of
// secrets.enc by public/index.php's one-time migration) — merge them back
// in, same fix as public/index.php's own MailService construction (see its
// comment for why an empty mail_from_address is worse than the missing
// "[XX]" subject prefix: it makes PHPMailer reject every send outright
// with "Invalid address: (From): ").
$mailSettingKeys = ['short_name', 'mail_from_address', 'mail_from_name', 'dkim_selector', 'mail_reply_address'];
foreach ($mailSettingKeys as $mailSecretKey) {
    $secrets[$mailSecretKey] = (string) ($settingService->get($mailSecretKey) ?: ($secrets[$mailSecretKey] ?? ''));
}
// **Le bac à sable e-mail vaut ici AUSSI** (ARCHITECTURE.md §8.63).
//
// Ce fichier passait `null` : la capture n'existait que sur le chemin web,
// et tout ce qu'envoie une tâche planifiée partait pour de bon — la
// clôture automatique d'une rétrospective, les rappels de location, les
// factures, les résumés de notifications. Autrement dit : la moitié du
// courrier du site, et précisément la moitié que personne ne déclenche à
// la main, donc celle qu'on ne pense pas à vérifier. Signalé par un
// e-mail de clôture reçu alors que la capture était armée.
//
// La MÊME décision à trois conditions que public/index.php, prise par la
// même fabrique — et le profil d'installation est résolu une fois ici
// puis réutilisé plus bas par ModuleManager, au lieu d'être résolu deux
// fois dans le même fichier.
$appConfigPath = dirname(__DIR__) . '/config/app.php';
$declaredProfiles = is_file($appConfigPath)
    ? (new \Core\Config\AppConfig($appConfigPath))->get('installation_profile', [])
    : [];
$installationProfile = \Core\Module\InstallationProfile::resolve(
    (string) ($settingService->get('base_url') ?? ''),
    (string) ($settingService->get('statistics_destination') ?? ''),
    $declaredProfiles
);

// A sandbox armed but no longer acting blocks here exactly as on the web
// (Core\Security\SandboxLossState, issue #1469): recorded with the same
// rule, so whichever entry point sees the loss first journals it — once —
// and a scheduled task never sends for real what a page would have
// refused to.
\Core\Security\SandboxLossState::register($settingService);
$sandboxLossState = new \Core\Security\SandboxLossState($settingService);
$sandboxRegistryRepo = new ModuleRegistryRepository($pdo);
$sandboxLossState->record(
    \Core\Security\SandboxLossState::CHANNEL_MAIL,
    \Modules\TestTools\Sandbox\SandboxLoss::mailLossReason(
        $installationProfile,
        $declaredProfiles,
        $sandboxRegistryRepo,
        $settingService,
        __DIR__ . '/../modules'
    ),
    $journalService
);
$sandboxLossState->record(
    \Core\Security\SandboxLossState::CHANNEL_TELEPHONY,
    \Modules\TestTools\Sandbox\SandboxLoss::telephonyLossReason(
        $installationProfile,
        $declaredProfiles,
        $sandboxRegistryRepo,
        $settingService,
        __DIR__ . '/../modules'
    ),
    $journalService
);

// **The provider chain holds here too** (Core\Mail\Transport,
// ARCHITECTURE.md §8.106), and for the same reason as the sandbox above:
// half of this site's mail leaves from a scheduled task, the publipostage
// included — which is precisely the lane this whole mechanism exists to
// pace and to fall back. A `MailService` built here without a chain would
// send everything through the historic relay, ignoring both the quotas
// and the fallbacks.
//
// The seeding is deliberately NOT repeated here: `public/index.php` lays
// the chains down, and a cron pass that laid them on an installation
// nobody has opened a page on yet would be writing a configuration nobody
// chose. A chain that cannot be read hands the message back to the
// transport, which is exactly the degradation intended.
$mailTransport = \Core\Mail\Transport\MailTransportFactory::build(
    $pdo,
    $secrets,
    $settingService,
    $encryptionService,
    \Modules\TestTools\Mail\CaptureTransportFactory::transportFor(
        $settingService,
        $sandboxLossState,
        $pdo,
        $encryptionService,
        dirname(__DIR__) . '/storage'
    ),
    $journalService
);
$mailProviderDirectory = $mailTransport['directory'];

// Same construction as public/index.php: a message deferred on one entry
// point and not on the other would mean a mailing that queues from a
// browser and fails from cron.
$mailService = MailServiceFactory::create(
    $secrets,
    $dkimManager,
    $mailTransport['chain'],
    $journalService,
    new \Core\Mail\Transport\DeferredMailQueue(
        new \Core\Mail\Transport\DeferredMailRepository($pdo, $encryptionService),
        $settingService,
        $journalService
    ),
    // The send receipts (roadmap IT-05). Passed here because THIS is
    // where the one MailService every page uses is built: a bounce is
    // only credited to an address the site can show it wrote to, so an
    // unwired factory would make the whole of IT-05 record nothing —
    // silently, the way a missing optional dependency always does.
    new \Core\Mail\Feedback\Bounce\BounceStateRepository($pdo, $encryptionService)
,
    // The seed mailboxes (roadmap IT-07). Built here and kept in a
    // variable because the module it needs does not exist yet: this is
    // handed `inbound_mail` further down, the mutable-registry shape §7.6
    // describes and that the mail-template registry below already uses.
    $seedMailboxes = new \Core\Mail\Feedback\Seed\SeedMailboxes(
        new \Core\Mail\Feedback\Seed\SeedCopyRepository($pdo, $encryptionService),
        $settingService
    )
);

// Web Push (Core\Notification) — same construction as public/index.php.
//
// **$webPush is what VAPID decides, and nothing else.** It is null when
// the keys aren't provisioned yet (e.g. this script running before the
// site has ever been reached over HTTP, where the keys are self-healed) or
// aren't actually valid (VAPID::createVapidKeys() has been observed to
// intermittently produce a key WebPush's own constructor rejects — see
// VapidKeyPairFactory). `NotificationService` takes `?WebPush` precisely
// so that degrades to "no push, everything else still runs":
// pushToAccount() returns early on null.
//
// **The SERVICE is built either way, and that distinction is issue #318.**
// This block used to construct it INSIDE the VAPID guard, so an
// installation whose keys were missing or invalid handed `null` to the
// TaskContext — and `notify()` returns on its first line when its
// NotificationService is null. Every notification raised by a scheduled
// task was then lost in silence: not just the push, but the e-mail and
// the `notifications` row too. The four operational alerts of
// Task\RunOperationalChecksHandler (disk, backup age, mail delivery,
// development mode) wrote their state and told nobody, on precisely the
// installation least able to notice — a fresh one, or one whose key
// generation had just failed.
//
// Built BEFORE ModuleManager on purpose: loadEnabledModules() below is
// what registers each module's notification TYPES into this service, and
// it can only do that for a service that already exists. When this block
// lived after it, ModuleManager got null, no module type was ever
// registered under a real crontab, and the first handler to dispatch one
// (mass_mail's send_batch, for a recipient holding a login account) died
// mid-batch on "Undeclared notification type" — stranding every recipient
// after that one as 'pending' forever (caught by
// tests/e2e/specs/mass-mail-merge.spec.js).
$webPush = null;
$webPushFailure = null;
if (VapidKeyPairFactory::isValid(
    (string) ($secrets['vapid_public_key'] ?? ''),
    (string) ($secrets['vapid_private_key'] ?? '')
)) {
    $vapidSubjectEmail = (string) (
        $settingService->get('contact_email') ?: $settingService->get('mail_from_address') ?: ''
    );
    $vapidSubject = $vapidSubjectEmail !== ''
        ? 'mailto:' . $vapidSubjectEmail
        : (string) ($settingService->get('base_url') ?: 'https://localhost');
    // The same try/catch as public/index.php, and for the same reason:
    // `isValid()` answers what it can check, WebPush's constructor
    // validates again and throws on anything else. A pass that cannot
    // push must still run every task it was started for.
    try {
        // Through the factory, so the outbound push request is bounded as
        // the web entry point's is (#1490): the CLI has no maximum execution
        // time, and a push service that accepted the connection and went
        // silent would hold this pass, its lock and every task it claimed.
        $webPush = WebPushFactory::fromSecrets($vapidSubject, $secrets);
    } catch (\Throwable $e) {
        $webPush = null;
        $webPushFailure = $e;
        $journalService->log(
            'core',
            'vapid_construction_failed',
            'info',
            'Configuration VAPID invalide : notifications push désactivées pour cette passe',
            ['message' => $e->getMessage()]
        );
    }
}
$notificationService = new NotificationService(
    new NotificationRepository($pdo, $encryptionService),
    new PushSubscriptionRepository($pdo, $encryptionService),
    new NotificationPreferenceRepository($pdo),
    $webPush,
    $settingService,
    $journalService,
    new SchedulerService($schedulerRepo),
    $userAccountRepo,
    // RoleResolver/ScoutYearService, same as public/index.php (§8.17:
    // the two entry points must not drift). This used to be left out
    // deliberately, on the reading that a cron-triggered dispatch()
    // never had a real recipient list — which stopped being true the
    // moment a background task started ANNOUNCING something to an
    // audience defined by role rather than answering the person who
    // asked for it. Without these, dispatch() skips the role_min
    // re-check entirely: an automatic update installed by the real
    // crontab would notify every account on the site, member and
    // parent included, instead of the superadmins the type is
    // declared for.
    $roleResolver,
    $scoutYearService,
    // Same set the web path judges on: a dispatch from the real
    // crontab must not filter out an animateur the site itself lets
    // in (ARCHITECTURE.md §4 « Scout year »).
    $authorizationYearService,
    // Same reasoning one collaborator later: an immediate delivery
    // wired into one entry point and not the other would send the
    // alerts raised on a page view and queue the ones raised by this
    // pass. Costs nothing here — the factory builds Twig only when a
    // message is actually rendered.
    new \Core\Notification\NotificationMailerFactory($mailService, $pdo, $settingService, $journalService)
);
// Why there is no push client, when there is none — named in the journal by
// the pass that finds it missing (issue #1496).
if ($webPushFailure !== null) {
    $notificationService->setPushClientFailure($webPushFailure);
}

// Load enabled modules so their scheduled task handlers (module.json
// "scheduled_tasks") are resolvable — without this, every module-registered
// task fails unconditionally with "No handler registered", since
// SchedulerRunner only knows about handlers a ModuleManager has loaded.
// Router/MenuBuilder are only needed here to satisfy ModuleManager's
// constructor; their route/menu output is never used in a CLI context.
$moduleManager = new ModuleManager(
    __DIR__ . '/../modules',
    $settingService,
    new CookieConsentService(),
    new MenuBuilder(Role::SUPERADMIN),
    new ModuleRegistryRepository($pdo),
    $journalService,
    new Router(),
    $notificationService,
    new \Core\Offline\OfflineWhitelist(),
    // Same profile resolution as public/index.php, through the same
    // resolver — a module gated by visible_when must have its scheduled
    // tasks resolvable under a real crontab too. Résolu plus haut, où le
    // bac à sable e-mail en a besoin lui aussi.
    $installationProfile,
    null,
    // Same manifest cache as public/index.php (mtime-keyed).
    dirname(__DIR__) . '/storage/temp'
);
$moduleManager->loadEnabledModules();

// The scheduler's whole wiring — ModuleManager, TaskContext (with the
// optional cross-module capabilities handlers reach through
// getOptional()), every core handler, the hand-registered module handler
// and the recurring-task seeds — lives in ONE shared file called
// identically here and in public/index.php. This file used to carry its
// own hand-maintained copy of that wiring, and every drift between the
// two copies became a production bug: create_backup absent (§8.17), a
// NotificationService without role resolution (§8.17 again), rental's
// reminder pass assembled WITHOUT Finance here while the web path
// assembled it WITH — the same task, two behaviours, decided by which
// trigger fired it.
require_once __DIR__ . '/scheduler-bootstrap.php';
$taskContext = scoutmagicBootstrapScheduler(
    $runner,
    new SchedulerService($schedulerRepo),
    $moduleManager,
    $connection,
    $encryptionService,
    $mailService,
    $journalService,
    $settingService,
    $userAccountRepo,
    dirname(__DIR__) . '/storage',
    $notificationService,
    $mailProviderDirectory,
    // **The line whose absence made the whole of IT-07 inert here.** This
    // is the entry point that runs mailings, so this is the object graph
    // that emits the copies; without the module behind it,
    // `addresses()` answers « none » and nothing is ever measured.
    $seedMailboxes,
    installationProfile: $installationProfile,
    sandboxLossState: $sandboxLossState
);

// The pass after such a rollback (above), on the whole database it put
// back: the requester is told the restore was interrupted and cancelled.
(new \Core\Maintenance\Task\RestoreBackupHandler())->announceRecovery($taskContext);

// Migrate the whole declared schema, before anything else runs.
//
// This entry point is the best place in the application to do it, and it
// used to be the only one that built a MigrationRunner and never called
// it. The reasoning about the budget, and the pass itself, live in
// Database\DeploymentMigration — a seam a test can reach, which an inline
// block in a cron script is not.
DeploymentMigration::run($connection, dirname(__DIR__), journal: $journalService);

// Housekeeping: close update_history rows left at 'pending' that no
// scheduled action is ever going to start. 'pending' is the one
// non-terminal status with no net of its own — see the class.
AbandonedInstallSweeper::sweep(
    new UpdateHistoryRepository($pdo),
    new SchedulerRepository($pdo)
);

// Its result goes unsaid on purpose (#1508): an incomplete migration is
// not an error, the next pass resumes from the checkpoint and the schema
// hash stays unsaved until it finishes. See the header of this file.

// Process overdue tasks
$runner->processOverdue();

// A task replaced the code or the database this process stands on — an
// update installed or rolled back, a backup restored, a full reset — and
// ended the pass there (issue #1440). Everything below would run on that
// ground: the probes and the purges with half the classes from the old
// version, against a database that was restored or emptied. The next pass
// starts on the new one. No end stamp either: this pass did not do its
// work, the next one will. The lock goes with the connection, as it does
// for any pass that ends (see the release at the bottom of this file).
if ($runner->passStopped()) {
    exit(0);
}

// What THIS PHP can execute (#700): the web PHP of a shared host is often
// sandboxed without a shell while the CLI running this crontab is not, and
// video transcoding runs here. Measured here, read by the web — the
// gallery's video switch and Santé de l'hébergement. AFTER the scheduled
// work, deliberately: the probe spawns processes, and a diagnostic that
// stalls must never be what keeps a pass from doing its job.
$cronFactsRecorded = \Core\System\CronExecutionFacts::recordIfDue($cronSettingRepository, time());

// Right after a fresh measurement (at most every ten minutes): a version
// the weekly host security check compared and that changed since — the
// host updated PHP, a first measurement after a deployment — brings that
// check forward to within the hour (issue #1632). Here rather than in a
// visit, so it costs no visitor anything; best effort, like the probe.
if ($cronFactsRecorded) {
    \Core\Maintenance\Task\HostSecurityVersionWatch::afterCronProbe($pdo, $journalService, time());
}

// Cleanup old journal entries
$retentionDays = (int) ($settingService->get('journal_retention_days') ?: '730');
$journalService->cleanup($retentionDays);

// Same rhythm, same reason: bots probing /login and PDF previews both
// leave artifacts nothing else ever deletes (see
// LoginThrottler::purgeStale() / PdfThumbnailCache::purgeStale()).
(new \Core\Security\LoginThrottler($connection))->purgeStale();
\Core\File\PdfThumbnailCache::purgeStale(dirname(__DIR__) . '/storage');
// A portable archive deposited for a restore that never happened (#719):
// a full copy of a unit's data, gone after a week untouched.
(new \Core\Maintenance\Portable\DepositedArchive(dirname(__DIR__)))->purgeAbandoned(time());

// The pass got to the end: the one stamp written AFTER the work. Last on
// purpose — everything above, the tasks, the probes and the purges, is
// what a pass that dies never reaches, and CronHealth reports a cron whose
// passes start without arriving here (issue #1439).
\Core\Scheduler\CronPassEnd::record($cronSettingRepository, time());

// Belt and braces: a MySQL/MariaDB advisory lock belongs to a CONNECTION
// and the server drops it the instant that connection closes — which is
// what happens when this process ends, however it ends, so a pass killed
// mid-flight can never wedge the next one. Releasing here just means a
// pass that finished normally lets go at a point this file chose.
\Core\Scheduler\CronPassLock::release($pdo);
