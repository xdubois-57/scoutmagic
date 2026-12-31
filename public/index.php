<?php

declare(strict_types=1);

// No stack trace of this process carries call arguments, whatever the host's
// php.ini says (issue #2020). Before anything that can throw.
ini_set('zend.exception_ignore_args', '1');

// Marks this process as a real entry point, so the shared composition
// files it requires (public/scheduler-bootstrap.php) refuse to run when
// hit directly over HTTP.
define('SCOUTMAGIC_ENTRYPOINT', true);

$composerAutoloader = require_once __DIR__ . '/../vendor/autoload.php';

// The application's wall clock is Belgian, because its users are — and the
// database agrees with it, connection by connection. Read Core\Config\
// AppClock's docblock before touching either half: setting a local default
// timezone without the session-timezone alignment silently disarms every
// rate limiter in the tree. First thing after the autoloader, so even the
// error handler's own timestamps are on it.
\Core\Config\AppClock::apply();

// Arm the last-resort error handler before anything else runs — including
// the config load and the database connect, both of which can throw and
// would otherwise print a stack trace (with the DB password in a PDO frame)
// on a host with display_errors on. Re-armed with the real debug flag once
// AppConfig is available (see below).
\Core\Http\ErrorHandler::register(false);
// PHP's own error log is never left under the document root (issue #2104).
\Core\Http\ErrorHandler::confineErrorLog(dirname(__DIR__), __DIR__);

// Self-healing safety net for the "Update from GitHub" auto-update path
// (Core\Maintenance\Task\InstallUpdateHandler), which copies tracked
// repository files over the live install but never runs `composer
// install`/`composer dump-autoload` — vendor/ is git-ignored, entirely
// outside its reach, and this app targets fully-managed hosting where a
// shell to run composer manually may not even exist. Without this, a new
// module's very first commit (which always adds a PSR-4 entry to
// composer.json) 500s with "Class not found" on every host whose vendor/
// predates that commit. See Core\System\ComposerAutoloadSync's own
// docblock for the full story.
\Core\System\ComposerAutoloadSync::apply($composerAutoloader, __DIR__ . '/../composer.json');

use Core\Badge\BadgeRepository;
use Core\Badge\BadgeService;
use Core\Badge\MemberBadgeRepository;
use Core\Config\AppConfig;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Cookie\CookieConsentService;
use Core\Database\Connection;
use Core\Database\MigrationRunner;
use Core\Database\SchemaComparator;
use Core\Database\SchemaIntrospector;
use Core\Database\SqlParser;
use Core\File\FileAccessGuard;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Photo\AccountPhotoRepository;
use Core\Photo\AccountPhotoService;
use Core\Photo\ImageVariantProcessor;
use Core\Photo\ImageVariantService;
use Core\Photo\LandscapeImageProcessor;
use Core\Photo\MemberPhotoRepository;
use Core\Photo\MemberPhotoService;
use Core\Photo\SectionPhotoProcessor;
use Core\Photo\SectionPhotoRepository;
use Core\Photo\SectionPhotoService;
use Core\Config\ScoutYearService;
use Core\Http\Controller\AccountController;
use Core\Http\Controller\AuthController;
use Core\Http\Controller\PasswordResetController;
use Core\Http\Controller\ConfigGeneralController;
use Core\Http\Controller\ConfigModulesController;
use Core\Http\Controller\BadgeConfigurationController;
use Core\Http\Controller\BadgeHoldersController;
use Core\Http\Controller\PrivacyRegisterController;
use Core\Http\Controller\PrivacyRequestController;
use Core\Http\Controller\PrivacyReviewController;
use Core\Http\Controller\RgpdConfigController;
use Core\Http\Controller\FunctionsController;
use Core\Http\Controller\CookieController;
use Core\Http\Controller\ConfigModeController;
use Core\Http\Controller\FirstStepsController;
use Core\Http\Controller\EditableContentController;
use Core\Http\Controller\FileController;
use Core\Http\Controller\ImportController;
use Core\Http\Controller\JournalController;
use Core\Http\Controller\MemberController;
use Core\Http\Controller\MaintenanceController;
use Core\Http\Controller\OfflineController;
use Core\Http\Controller\PageController;
use Core\Http\Controller\PlaceholderController;
use Core\Http\Controller\PushSubscriptionController;
use Core\Http\Controller\RemoteBackupController;
use Core\Http\Controller\ScheduledActionsController;
use Core\Http\Controller\ScoutYearController;
use Core\Http\Controller\SettingsController;
use Core\Http\Controller\SetupController;
use Core\Http\Controller\SuperAdminAccountsController;
use Core\Http\Controller\SupportController;
use Core\Http\Controller\ShortUrlController;
use Core\Http\Controller\StaffsController;
use Core\Http\Controller\UploadController;
use Core\Http\Controller\VersionController;
use Core\Pdf\PosterPdfService;
use Core\Url\ShortUrlRepository;
use Core\Url\ShortUrlService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Maintenance\BackupRepository;
use Core\Maintenance\BackupService;
use Core\Module\ModuleManager;
use Core\Module\ModuleRegistryRepository;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Offline\OfflineWhitelist;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerRunner;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Import\AgeBranchRepository;
use Core\Import\DeskCsvParser;
use Core\Import\DeskImportService;
use Core\Import\FeeCategoryRepository;
use Core\Import\FunctionRepository;
use Core\Import\ImportJournalRepository;
use Core\Import\ImportSectionRepository;
use Core\Import\MappingResolver;
use Core\Import\MemberRepository;
use Core\Import\MemberYearRepository;
use Core\Member\Controller\MemberSearchController;
use Core\Member\Controller\TemporaryMemberController;
use Core\Member\MemberService;
use Core\Member\MemberYearService;
use Core\Member\Repository\MemberSearchRepository;
use Core\Member\Service\MemberSearchService;
use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\ScoutYear\ScoutYearAdminService;
use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Security\RoleResolver;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\Mail\DkimManager;
use Core\Mail\MailServiceFactory;
use Core\Security\AuthService;
use Core\Security\PasswordResetService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\Security\LoginThrottler;
use Core\Security\PasswordAuthMethod;
use Core\Security\Role;
use Core\Security\SecretManager;
use Core\Security\SessionManager;
use Core\Security\SuperAdminMailer;
use Core\Security\SuperAdminService;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnCredentialRepository;
use Core\Security\WebAuthnService;
use Core\Notification\VapidKeyPairFactory;
use Twig\TwigFunction;
use Core\View\ConfigurationMode;
use Core\View\NavigationIdentity;
use Core\View\DynamicMenuRegistrar;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use Core\View\MenuBuilder;
use Core\View\SectionRepository;
use Core\View\TwigFactory;
use Core\Member\Repository\MemberProfileRepository;

// Load configuration
$config = new AppConfig(__DIR__ . '/../config/app.php');
\Core\Http\ErrorHandler::register($config->isDebug());

// Whether X-Forwarded-Proto may be believed. Configured here, once, before
// anything emits a cookie, a session or a security header — Core\Http\
// RequestScheme is the single source of truth every one of those consults.
\Core\Http\RequestScheme::setTrustForwardedProto((bool) $config->get('trust_forwarded_proto', false));
// HTTPS is required unless this deployment explicitly tolerates HTTP
// (#751). A config/app.php that predates the key gets the production
// policy, never the development exception.
\Core\Http\RequestScheme::setHttpsRequired($config->get('https_required', true) !== false);

// Generate per-request CSP nonce
$cspNonce = base64_encode(random_bytes(16));

// Create Twig environment
$twig = TwigFactory::create(
    __DIR__ . '/../core/View/templates',
    $config->isDebug()
);
$twig->addGlobal('csp_nonce', $cspNonce);
// Gates the secure-context beacon in base.html.twig (#751): an
// installation that tolerates HTTP has nothing to report.
$twig->addGlobal('https_required', \Core\Http\RequestScheme::httpsRequired());

// site_name will be set later from settings database

// Create SecretManager and check initialization
$secretManager = new SecretManager(
    __DIR__ . '/../storage/keys/master.key',
    __DIR__ . '/../storage/config/secrets.enc'
);

$dkimManager = new DkimManager(__DIR__ . '/../storage/keys');
$schemaPath = __DIR__ . '/../schema/core.sql';

// A measurement window opened from Configuration > Diagnostic records the
// timeline of every request while it lasts (Core\Debug\MeasurementWindow).
// One stat on an absent file when there is none — checked here, before
// the database and the settings exist, because the window is about the
// requests that are slow to get that far.
$measurementWindow = new \Core\Debug\MeasurementWindow(
    \Core\Debug\MeasurementWindow::flagPathIn(__DIR__ . '/../storage')
);
if ($measurementWindow->isOpen()) {
    \Core\Debug\RequestTimeline::activate();
}

// A navigation of the installed application may not be answered 304
// (issue #502). The file it would revalidate is in the browser's cache —
// fetched earlier by an <img>, or in a browser tab — and a 304 hands it to
// the window without Core\File\Held\InstalledAppFileInterceptor ever
// seeing a file, which is exactly the stranded window that class exists
// to prevent. Dropping the validators makes every such navigation a full
// answer the tail can inspect.
if (\Core\File\Held\InstalledAppFileInterceptor::isInstalledAppNavigation($_SERVER, $_COOKIE)) {
    unset($_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE']);
}

// Create the request early to check the path
$request = Request::fromGlobals();
// No path in the checkpoint: the timeline is journaled, and a concrete
// path can carry a capability token (Core\Debug\JournaledRequestPath).
\Core\Debug\RequestTimeline::mark('request_parsed');

// A POST whose body exceeded post_max_size arrives with $_POST/$_FILES
// both silently emptied by PHP — caught here, before the rest of the
// bootstrap (session/settings aren't loaded yet), with a plain-HTML
// response so it never falls through to a confusing "invalid CSRF
// token" error further down the request lifecycle.
if (Request::isPostTooLarge()) {
    http_response_code(413);
    // Emit the same security header set as every routed response — an error
    // page is not an excuse to drop CSP/X-Frame-Options/nosniff (audit
    // hardening). This page has no inline script; its inline style attribute
    // is covered by the CSP's style-src-attr 'unsafe-inline' (an
    // attribute, not a <style> element — the two are separate directives
    // now, see Core\Http\Response::buildStyleSrc()).
    foreach ((new \Core\Http\Response(''))->getSecurityHeaders() as $hName => $hValue) {
        header("{$hName}: {$hValue}");
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><title>Fichier trop volumineux</title></head>'
        . '<body style="font-family:sans-serif;max-width:640px;margin:4rem auto;padding:0 1rem;">'
        . '<h1>Fichier trop volumineux</h1>'
        . '<p>Le fichier envoyé dépasse la taille maximale autorisée par le serveur. '
        . 'Réessayez avec un fichier plus petit, puis revenez en arrière dans votre navigateur pour ne pas perdre '
        . 'votre saisie.</p>'
        . '</body></html>';
    exit;
}

$isInitialized = $secretManager->isInitialized();
$isSetupRoute = str_starts_with($request->getPath(), '/setup');

// Start session for setup routes or when initialized — except for a
// machine endpoint called without a session cookie (issue #1537), which
// would only leave one more empty file in storage/temp/sessions.
//
// A request whose cookie names no session has nothing to read back, so on an
// initialised site its session waits for the application firewall's verdict
// (#2108, below): a source held back gets neither a session nor a cookie.
$opensSession = ($isInitialized || $isSetupRoute)
    && !\Core\Security\SessionlessRequest::applies($request->getPath(), $_COOKIE);
$sessionAwaitsFirewall = $opensSession && $isInitialized
    && !SessionManager::mayHold((string) (is_string($_COOKIE[\Core\Security\SessionlessRequest::COOKIE_NAME] ?? null)
        ? $_COOKIE[\Core\Security\SessionlessRequest::COOKIE_NAME]
        : ''));
if ($opensSession && !$sessionAwaitsFirewall) {
    \Core\Debug\RequestTimeline::mark('session_start_begin');
    SessionManager::start();
    \Core\Debug\RequestTimeline::mark('session_start_done');
}

if (!$isInitialized) {
    // Site not initialized: only allow /setup routes
    if (!$isSetupRoute) {
        // Don't redirect asset requests — return 404 for files with extensions
        if (preg_match('/\.\w{2,4}$/', $request->getPath())) {
            (new Response('', 404))->send();
            exit;
        }
        (new Response('', 302))->setHeader('Location', '/setup')->send();
        exit;
    }

    // Handle setup routes
    $setupController = new SetupController($twig, $secretManager, $dkimManager, $schemaPath, __DIR__);

    if ($request->getMethod() === 'GET' && $request->getPath() === '/setup') {
        $response = $setupController->index($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/verify-token') {
        $response = $setupController->verifyToken($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/test-db') {
        $response = $setupController->testDatabase($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/install-database') {
        $response = $setupController->installDatabase($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/restore-portable-chunk') {
        $response = $setupController->restorePortableChunk($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/restore-portable') {
        // Only reachable while the site is NOT initialized — this whole
        // block is. Once it is, /setup is a superadmin page and a restore
        // belongs to Configuration > Maintenance.
        $response = $setupController->restorePortable($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/restore-deposited/check') {
        // The deposited archive's passphrase, checked before anything is
        // written (#719) — same gates as the restore itself.
        $response = $setupController->checkDepositedArchive($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/restore-deposited/discard') {
        $response = $setupController->discardDepositedArchive($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/backup-and-empty-db') {
        $response = $setupController->backupAndEmptyDatabase($request, []);
    } elseif ($request->getMethod() === 'GET' && $request->getPath() === '/setup/download-backup') {
        $response = $setupController->downloadBackup($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/save') {
        $response = $setupController->save($request, []);
    } elseif ($request->getMethod() === 'GET' && $request->getPath() === '/setup/dns') {
        $response = $setupController->checkDns($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/generate-dkim-key') {
        $response = $setupController->generateDkimKey($request, []);
    } elseif ($request->getMethod() === 'POST' && $request->getPath() === '/setup/test-email') {
        $response = $setupController->testEmail($request, []);
    } elseif ($request->getMethod() === 'GET' && $request->getPath() === '/setup/cron-status') {
        // Polled by the setup page while the operator configures the
        // crontab with their host. Reachable here, before the site is
        // initialized, because that is precisely when the answer matters:
        // Core\Scheduler\CronHealth reads the heartbeat file, which needs
        // no database.
        $response = $setupController->cronStatus($request, []);
    } else {
        (new Response('', 302))->setHeader('Location', '/setup')->send();
        exit;
    }

    $response->setCspNonce($cspNonce);
    $response->send();
    exit;
}

// Load secrets and create services
$secrets = $secretManager->readSecrets();

// Self-heal VAPID keys (Web Push, Core\Notification) for installs that
// completed setup before this feature existed — SetupController also
// generates these for brand-new installs, making this a no-op there.
// Also self-heals a key pair that was persisted but never actually valid
// (observed in the wild: VAPID::createVapidKeys() intermittently produced
// a key VAPID::validate() itself rejects, taking down every page load via
// WebPush's constructor) — every future request repairs it automatically
// once this check ships, no manual intervention needed on an already-
// broken install.
if (!VapidKeyPairFactory::isValid(
    (string) ($secrets['vapid_public_key'] ?? ''),
    (string) ($secrets['vapid_private_key'] ?? '')
)) {
    $vapidKeys = VapidKeyPairFactory::createValid();
    $secrets['vapid_public_key'] = $vapidKeys['publicKey'];
    $secrets['vapid_private_key'] = $vapidKeys['privateKey'];
    $secretManager->updateSecrets(static function (array $current) use ($vapidKeys): array {
        $current['vapid_public_key'] = $vapidKeys['publicKey'];
        $current['vapid_private_key'] = $vapidKeys['privateKey'];

        return $current;
    });
}

// site_name from secrets used as fallback during settings migration
$siteName = $secrets['site_name'] ?? 'Unité scoute';

$connection = new Connection(
    $secrets['db_host'] ?? 'localhost',
    (int) ($secrets['db_port'] ?? 3306),
    $secrets['db_name'] ?? '',
    $secrets['db_user'] ?? '',
    $secrets['db_password'] ?? ''
);

$encryptionService = EncryptionService::fromEncodedKeys(
    (string) ($secrets['encryption_key'] ?? ''),
    (string) ($secrets['blind_index_key'] ?? '')
);

// Release the session file lock before the heavy work (database
// connection, schema migration, service initialization). PHP's file-based
// sessions hold an exclusive lock for the entire script lifetime;
// migration alone can take 20+ seconds on a first run, and every other
// request from the same user (another tab, a background fetch, the next
// click) would block at session_start() for that entire duration.
// session_write_close() flushes $_SESSION to disk and releases the lock,
// but $_SESSION stays readable in memory — reads (AuthSession::getRole(),
// etc.) still work for the rest of this request. The handful of actions
// that WRITE to the session (login, logout, preview-year) call
// session_start() again inside their own controller before writing.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// One-time cleanup ahead of the notification-centre schema upgrade (Lot
// 2): notifications/push_subscriptions gain new NOT NULL columns
// (type_id, endpoint_blind_index) and their title/body/endpoint move from
// plaintext to encrypted BLOB. Pre-existing rows can't be retrofitted with
// a type_id, and re-reading their plaintext content through the new
// decrypt-on-read path would fail — but both tables are purely ephemeral
// operational state (a push subscription re-establishes itself on the
// device's next visit; a notification history entry has no legal-record
// value), so they're truncated once, before the schema change below is
// applied, rather than migrated in place. Raw PDO because this runs
// before SettingService exists yet.
\Core\Debug\RequestTimeline::mark('db_connect_begin');
$preMigrationPdo = $connection->getPdo();
\Core\Debug\RequestTimeline::mark('db_connect_done');
$notificationsV2Migrated = (bool) $preMigrationPdo->query(
    "SELECT 1 FROM settings WHERE module_id IS NULL AND setting_key = 'notifications_v2_migrated'"
)->fetchColumn();
if (!$notificationsV2Migrated) {
    $preMigrationPdo->exec('TRUNCATE TABLE notifications');
    $preMigrationPdo->exec('TRUNCATE TABLE push_subscriptions');
    $preMigrationPdo->prepare(
        'INSERT INTO settings (module_id, setting_key, setting_value, default_value, setting_type, label, '
            . 'description, editable, sort_order)
         VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        'notifications_v2_migrated', '1', '0', 'boolean',
        'Migration notifications v2 effectuée',
        'Indique si le nettoyage ponctuel des anciennes notifications/souscriptions push (passage au format chiffré) '
            . 'a été effectué.',
        0, 999,
    ]);
}

// Auto-migrate: apply any pending schema changes from core.sql — via short,
// foreground-driven sub-steps rather than inline on every page load. A
// schema change on a database with many tables can take well beyond a
// single request's max_execution_time to fully diff+apply; previously that
// meant every request silently retried the whole (uncompleted, uncached)
// migration from scratch, which is exactly what made the site fall over
// after the first iteration's schema change shipped. Now: cheaply check
// whether a migration is pending (one hash comparison, no real work) and,
// if so, either serve one short chunk of it (the migration-step endpoint
// below, polled by the page's own JS) or show the progress page instead of
// routing normally — never do migration work inline on a normal page load.
\Core\Debug\RequestTimeline::mark('migration_pending_check_begin');
// Its own JournalService rather than the one built further down: the
// migration has to run here, long before the application's services are
// wired up, and the only thing MigrationRunner journals is an explicit
// drop actually removing a column, a foreign key or a table — a
// `security` entry that must not be lost just because this happens early.
// Both instances wrap the same PDO, so this is a second handle on one
// table, not a second log.
$migrationJournal = new JournalService(new JournalRepository($connection->getPdo()));

// The earliest point at which an uncaught throwable can be written
// somewhere a chef d'unité can read: the database is open, and everything
// below — the rest of this composition root included — is now covered.
// Before this line, Core\Http\ErrorHandler has only error_log(), which is
// exactly the documented consequence (see its class docblock).
\Core\Http\ErrorHandler::setJournalService($migrationJournal);

$migrationRunner = new MigrationRunner(
    $connection,
    new SchemaIntrospector($connection->getPdo()),
    new SchemaComparator(),
    new SqlParser(),
    journal: $migrationJournal,
    hashCacheDirectory: dirname(__DIR__) . '/storage/temp'
);
// The WHOLE declared schema — core plus every module's — not just
// core.sql. Module schemas used to be migrated separately and lazily by
// Core\Module\ModuleManager, the first time a request noticed a module's
// manifest version was newer than the registry's; a schema change with no
// accompanying version bump therefore did nothing at all, silently, until
// a query failed against a column that was never added. See
// Core\Database\SchemaFiles.
$schemaFiles = \Core\Database\SchemaFiles::all(dirname(__DIR__));
$migrationIsPending = $migrationRunner->isPending($schemaFiles);
\Core\Debug\RequestTimeline::mark('migration_pending_check_done', ['pending' => $migrationIsPending]);

if ($migrationIsPending) {
    // Written out as a literal on purpose: this branch runs before the
    // application's own services exist, and the only other spelling of
    // this path is the fetch() in the progress page a few lines below,
    // in the same file and in plain sight.
    $migrationStepPath = '/api/system/migration-step';

    if ($request->getMethod() === 'POST' && $request->getPath() === $migrationStepPath) {
        // This endpoint runs live DDL and is reachable before any session,
        // CSRF token or routing exists (for the whole upgrade window), so it
        // has no session-bound CSRF token to check. Require instead a custom
        // request header that only the progress page's own fetch() below sets
        // (audit M12): a cross-site page cannot set a custom header on a
        // simple request without a CORS preflight this endpoint never grants,
        // so a forged cross-origin POST is refused here. Same technique as a
        // classic X-Requested-With guard; it stops the browser-driven CSRF
        // vector without needing any server-side state mid-migration.
        if ($request->getServer('HTTP_X_SCOUTMAGIC_MIGRATION', '') !== '1') {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'forbidden']);
            exit;
        }

        // Short, foreground-safe time budget: this endpoint is called
        // repeatedly in a fast loop by the progress page below, not once
        // per page load, so each call must return quickly rather than
        // spending a full background-task-sized turn.
        $stepRunner = new MigrationRunner(
            $connection,
            new SchemaIntrospector($connection->getPdo()),
            new SchemaComparator(),
            new SqlParser(),
            5,
            $migrationJournal
        );
        $stepResult = $stepRunner->migrate($schemaFiles);
        \Core\Debug\RequestTimeline::mark(
            'migration_step_done',
            [
                'complete' => $stepResult->complete,
                'progress' => $stepResult->progressFraction,
                'executed_statements' => $stepResult->executedCount(),
                'warnings' => $stepResult->warningTotal(),
            ]
        );

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'complete' => $stepResult->complete,
            'progress' => round($stepResult->progressFraction, 3),
        ]);

        // Everything from here on is after the response: none of it is the
        // poller's to wait for.
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }

        // A slice that ran is proof the update that queued this migration
        // is alive. The watchdog in Maintenance\UpdateHistoryRepository
        // measures liveness rather than total elapsed time precisely so a
        // schema change that legitimately takes a while is not declared
        // abandoned halfway through; this is what feeds it.
        try {
            (new \Core\Maintenance\UpdateHistoryRepository($connection->getPdo()))->touchInProgress();
        } catch (\Throwable) {
            // The heartbeat is never allowed to break a migration slice —
            // on a first install the table may not exist yet, and the
            // watchdog degrades to what it measured before.
        }

        // The migration is only half of what an update still has to do:
        // VERSION, update_history, the backup purge and the notification
        // all live in the queued `install_update` resume task. This
        // endpoint used to hand back to the scheduler over a self-directed
        // HTTP hop once `complete` flipped true, because an installation
        // with no crontab had no other way to run that task. The crontab
        // is now a requirement verified at installation, so the next pass
        // — at most a minute away — picks it up, and this endpoint's job
        // ends where the schema does.
        exit;
    }

    // Any other request while a migration is pending: a self-contained
    // page (no external CSS/JS/asset requests, so it never depends on the
    // rest of the app being routable) whose script drives the actual
    // migration work via short calls to the endpoint above, updating a
    // progress bar as it goes. Closing the tab is safe — MigrationRunner
    // persists progress after every unit of work, so the next visit (from
    // anyone) resumes exactly where this one left off instead of
    // restarting.
    // Emit the full security header set even for this pre-routing page (audit
    // hardening). It carries an inline <script> AND an inline <style>, so
    // build a nonce-based CSP and tag both with it — script-src has never
    // allowed 'unsafe-inline' here, and style-src-elem stopped allowing it
    // too (Core\Http\Response::buildStyleSrc()). This page may not load an
    // external stylesheet, by design: it renders while the file tree is
    // being replaced.
    $migrationNonce = base64_encode(random_bytes(16));
    foreach ((new \Core\Http\Response(''))->setCspNonce($migrationNonce)->getSecurityHeaders() as $hName => $hValue) {
        header("{$hName}: {$hValue}");
    }
    header('Content-Type: text/html; charset=utf-8');
    echo str_replace('__CSP_NONCE__', $migrationNonce, <<<'HTML'
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mise à jour en cours…</title>
<style nonce="__CSP_NONCE__">
  :root { color-scheme: light dark; }
  body {
    font-family: system-ui, -apple-system, sans-serif;
    max-width: 32rem; margin: 4rem auto; padding: 0 1.5rem; text-align: center;
  }
  h1 { font-size: 1.25rem; }
  .bar-track {
    background: rgba(127, 127, 127, 0.25); border-radius: 999px;
    height: 0.75rem; overflow: hidden; margin: 1.5rem 0;
  }
  .bar-fill { background: #2f6f4f; height: 100%; width: 0%; transition: width 0.4s ease; }
  p.hint { opacity: 0.7; font-size: 0.9rem; }
</style>
</head>
<body>
<h1>Mise à jour du site en cours…</h1>
<p>Merci de patienter, cette page se rechargera automatiquement une fois la
mise à jour terminée. Vous pouvez aussi fermer cet onglet : la mise à jour
reprendra à l'endroit où elle s'est arrêtée lors de votre prochaine
visite.</p>
<div class="bar-track"><div class="bar-fill" id="bar"></div></div>
<p class="hint" id="hint">Démarrage…</p>
<script nonce="__CSP_NONCE__">
(function () {
  var bar = document.getElementById('bar');
  var hint = document.getElementById('hint');

  function step() {
    fetch('/api/system/migration-step', { method: 'POST', headers: { 'X-ScoutMagic-Migration': '1' } })
      .then(function (response) { return response.json(); })
      .then(function (data) {
        var percent = Math.round((data.progress || 0) * 100);
        bar.style.width = percent + '%';
        hint.textContent = percent + ' %';
        if (data.complete) {
          window.location.reload();
        } else {
          setTimeout(step, 250);
        }
      })
      .catch(function () {
        setTimeout(step, 2000);
      });
  }

  step();
})();
</script>
</body>
</html>
HTML);

    exit;
}

$pdo = $connection->getPdo();

// One send, one object: the single-use token of the creation forms
// (Core\Creation\CreationGuard, issue #2144), shared by every module that
// creates something from a form.
$creationGuard = new \Core\Creation\CreationGuard(new \Core\Creation\CreationClaimRepository($pdo));

// Auto-repair admin account if broken (e.g. created with wrong key format)
if (!empty($secrets['admin_email'])) {
    $userAccountRepo = new UserAccountRepository($connection->getPdo(), $encryptionService);
    $adminUser = $userAccountRepo->findByEmail($secrets['admin_email']);
    if ($adminUser === null) {
        // Re-key that one account, or create it — never touching any other
        // super admin. See UserAccountRepository::repairSuperAdmin().
        $userAccountRepo->repairSuperAdmin($secrets['admin_email']);
    }
}

// Create Setting service and register core settings
$settingRepo = new SettingRepository($pdo);
$settingService = new SettingService($settingRepo);
// Where a declared rule that an existing row's value cannot satisfy is said once
// (SettingService::register(), issue #1593).
$settingService->setJournalService($migrationJournal);

$settingService->register(
    'site_name',
    $siteName,
    'text',
    'Nom de l\'unité',
    'Nom complet de l\'unité, affiché dans le header et le titre du site.'
);

// The application firewall (Core\Security\Firewall, #2108): as early as the
// database and the settings allow, and before the ~200 services below — a
// robot held back costs one read and a small page. Whether somebody is signed
// in is read from the session opened above; its revocation is checked much
// later, and a revoked session is worth one unexamined request.
\Core\Security\Firewall\FirewallSettings::declare($settingService);
\Core\Security\Firewall\FailureNotice::declare($settingService);
\Core\Security\Firewall\SecondOpinion\OpinionSettings::declare($settingService);
$firewallSecondOpinion = new \Core\Security\Firewall\SecondOpinion\SecondOpinionFactory(
    $pdo,
    $settingService,
    $migrationJournal,
    $encryptionService,
    dirname(__DIR__) . '/storage'
);
$firewall = \Core\Security\Firewall\FirewallFactory::create(
    $pdo,
    $settingService,
    $encryptionService,
    $migrationJournal,
    // Only when a page is shown, and never the environment above: rendering
    // freezes one, and should the page fail the request goes on and still
    // has functions to add to it.
    static function () use ($config, $settingService): \Twig\Environment {
        $twig = TwigFactory::create(__DIR__ . '/../core/View/templates', $config->isDebug());
        $twig->addGlobal('site_name', (string) ($settingService->get('site_name') ?: 'Unité scoute'));
        $twig->addGlobal('short_name', (string) $settingService->get('short_name', null, ''));
        $root = dirname(__DIR__);
        $version = \Core\Maintenance\VersionFile::read($root);
        $twig->addGlobal('asset_version', \Core\Maintenance\AssetVersion::forProject($root, $version));

        return $twig;
    },
    $firewallSecondOpinion->secondOpinion()
);
$firewallResponse = $firewall->intercept($request, \Core\Security\AuthSession::isAuthenticated());
if ($firewallResponse !== null) {
    // Whatever the session opened above had to send is not.
    header_remove('Set-Cookie');
    $firewallResponse->setCspNonce($cspNonce)->send();
    exit;
}
if ($sessionAwaitsFirewall) {
    \Core\Debug\RequestTimeline::mark('session_start_begin');
    SessionManager::start();
    session_write_close();
    \Core\Debug\RequestTimeline::mark('session_start_done');
}

// The unit's legal postal address and its premises (issue #497). Declared
// by the class that reads them, so a test registers the real thing.
\Core\Config\UnitAddresses::register($settingService);
// The home page's description for search engines (#2191, D4), declared by
// the class that reads it.
\Core\Seo\HomeDescription::register($settingService);
// The site-wide cut-out for contact synchronisation (Core\Contact\Device,
// ARCHITECTURE.md §8.117). Default '1': it is a cut-out, not an opt-in —
// nothing synchronises until an administrator has registered a device
// anyway. Not editable from the generic Paramètres page: a bare checkbox
// there would say nothing about what it stops, and
// Configuration > Synchronisation des contacts pairs it with the list of
// devices it would cut off.
$settingService->register(
    \Core\Contact\Device\DeviceCredentialService::SETTING_SYNC_ENABLED,
    '1',
    'boolean',
    'Synchronisation des contacts',
    'Autorise les appareils enregistrés à recopier le carnet d\'adresses du staff.',
    null,
    null,
    null,
    false
);
$settingService->register(
    'short_name',
    '',
    'text',
    'Nom court',
    'Identifiant court (5 caractères maximum), utilisé comme préfixe du sujet de tous les emails, par exemple [25SV].',
    null,
    '^[A-Za-z0-9]{0,5}$',
    null,
    true,
    20
);
$settingService->register(
    'base_url',
    '',
    'url',
    'URL de base',
    'Adresse complète du site (ex. https://www.unite-exemple.be). Utilisée pour générer les liens dans les emails.',
    null,
    null,
    null,
    true,
    30
);
$settingService->register(
    'mail_from_address',
    '',
    'email',
    'Email d\'expédition',
    'Adresse email affichée comme expéditeur pour tous les emails envoyés par le site.',
    null,
    null,
    null,
    true,
    40
);
$settingService->register(
    'mail_from_name',
    '',
    'text',
    'Nom d\'expédition',
    'Nom affiché comme expéditeur, en complément de l\'adresse email.',
    null,
    null,
    null,
    true,
    50
);
$settingService->register(
    'mail_reply_address',
    '',
    'email',
    'Adresse de réponse',
    'Adresse vers laquelle arrivent les réponses aux messages du site. Laissez vide pour que les réponses '
        . 'reviennent à l\'adresse d\'expédition.',
    null,
    null,
    null,
    true,
    55
);
// What the last live DNS lookup said, so the « Courrier sortant »
// dashboard can show a state with a date instead of either lying or
// querying a resolver on every page load. Written by the Authentification
// sub-page when somebody presses « Vérifier les enregistrements », never
// by hand — hence editable: false.
$settingService->register(
    \Core\Mail\DnsCheckMemory::SETTING_KEY,
    '',
    'text',
    'Dernière vérification DNS',
    'Résultat de la dernière vérification des enregistrements SPF, DKIM et DMARC, avec sa date.',
    null,
    null,
    null,
    false,
    56
);
// Which addresses the unit's own relays answered on, so the « Rapports
// DMARC » page can name a provider instead of printing an IP nobody can
// place — and can do it without blocking on a resolver, which is the one
// thing those screens must not do: they are opened when mail is already
// broken. Written by the same « Vérifier les enregistrements » action as
// the reading above, never by hand — hence editable: false.
$settingService->register(
    \Core\Mail\Feedback\Dmarc\KnownSenders::SETTING_KEY,
    '',
    'text',
    'Adresses des relais, dernière résolution',
    'Adresses IP auxquelles répondaient les relais d\'envoi lors de la dernière vérification DNS, avec sa date.',
    null,
    null,
    null,
    false,
    57
);
// Which address ranges the unit's OWN SPF record authorises, and behind
// which `include:` (issue #421). Not the same question as the reading
// above: that one places the relays the unit declared TO THIS SITE, this
// one places a service it uses and never declared — which is what the
// « Rapports DMARC » page cannot name today and is the one thing it has to
// say. Written by the same « Vérifier les enregistrements » action, never
// by hand — hence editable: false.
$settingService->register(
    \Core\Mail\Feedback\Dmarc\SpfCoverage::SETTING_KEY,
    '',
    'text',
    'Plages autorisées par votre SPF, dernière résolution',
    'Plages d\'adresses que la chaîne d\'include: de votre enregistrement SPF autorise, '
        . 'telles que la dernière vérification DNS les a lues, avec sa date.',
    null,
    null,
    null,
    false,
    58
);
// Which addresses the site's own messages were seen leaving from, read off
// the seed copies and return checks that came back (issue #2016): the only
// way to place the local PHP send, which has no host to resolve. Written by
// the consumers that recognise those messages, never by hand.
\Core\Mail\Feedback\Dmarc\ObservedSenders::declareSetting($settingService);
// The public DNS names of the servers the DMARC reports list (issue #2016),
// kept by a daily task alone, so no request ever resolves them.
\Core\Mail\Feedback\Dmarc\SourceNames::declareSetting($settingService);
// Whether the mailing lane also writes to the unit's seed mailboxes
// (roadmap IT-07). Off unless somebody turns it on: a copy of every
// mailing carries real members' data into however many boxes are
// declared, so that has to be a decision rather than a default. Written
// from the « Boîtes témoins » page, which journals the change at
// `security` — hence editable: false here.
$settingService->register(
    \Core\Mail\Feedback\Seed\SeedMailboxes::SETTING_ENABLED,
    '0',
    'boolean',
    'Copies vers les boîtes témoins',
    'Envoie une copie de chaque publipostage aux boîtes témoins déclarées, pour mesurer où il atterrit.',
    null,
    null,
    null,
    false,
    58
);
// Whether the site should act on what the seed boxes show, rather than
// merely showing it (D13, roadmap IT-07). Off, and it stays off unless
// somebody decides: with three to five boxes and a few mailings a year,
// routing on two observations is routing on noise, and splitting a
// sender's volume costs each relay the regular traffic its reputation
// rests on. `DomainRouting::MINIMUM_RUNS` is the second lock.
$settingService->register(
    \Core\Mail\Feedback\Seed\DomainRouting::SETTING_AUTOMATIC,
    '0',
    'boolean',
    'Routage automatique par fournisseur',
    'Applique de lui-même ce que les boîtes témoins recommandent, au lieu de seulement l\'afficher.',
    null,
    null,
    null,
    false,
    59
);
$settingService->register(
    'dkim_selector',
    's2026',
    'text',
    'Sélecteur DKIM',
    'Identifiant technique de la clé DKIM, présent dans l\'enregistrement DNS correspondant.',
    null,
    '^[a-z0-9]+$',
    null,
    true,
    60
);
$settingService->register(
    'dmarc_report_email',
    '',
    'email',
    'Email rapports DMARC',
    'Adresse à laquelle les fournisseurs de messagerie envoient un résumé périodique des emails reçus au nom du '
        . 'domaine.',
    null,
    null,
    null,
    true,
    70
);
$settingService->register(
    'contact_email',
    '',
    'email',
    'Email de contact',
    'Adresse email affichée sur la page Contact.',
    null,
    null,
    null,
    true,
    80
);
$settingService->register(
    'site_version',
    '0.0.0',
    'text',
    'Version du site',
    'Version actuelle du site. Mise à jour automatiquement lors des releases.',
    null,
    null,
    null,
    false,
    90
);
$settingService->register(
    'journal_retention_days',
    '730',
    'number',
    'Rétention du journal (jours)',
    'Durée de conservation des entrées du journal d\'événements. Les entrées plus anciennes sont automatiquement '
        . 'supprimées.',
    null,
    '^[1-9][0-9]*$',
    null,
    true,
    100
);
// The RGPD retention of former members and unused accounts (decisions D1,
// D2 of docs/privacy/inventory.md), applied by
// Core\Privacy\Task\PurgeFormerMembersHandler. Never zero: a value that is
// not a whole number of at least one year falls back to 5, journaled.
$settingService->register(
    \Core\Privacy\Retention\FormerMemberRetention::SETTING_KEY,
    (string) \Core\Privacy\Retention\FormerMemberRetention::DEFAULT_YEARS,
    'number',
    'Conservation des anciens membres (années)',
    'Nombre d\'années après la fin de sa dernière année scoute au bout duquel la fiche d\'un ancien membre est '
        . 'effacée, et après sa dernière connexion pour un compte qu\'aucune fiche ne porte plus. La première '
        . 'exécution attend votre confirmation dans Configuration > RGPD > Effacement des anciens membres.',
    null,
    '^[1-9][0-9]*$',
    null,
    true,
    101
);
// The duration a superadmin confirmed on /config/rgpd/purge: until it holds
// one, the purge erases nobody by the duration. Written by that page's
// confirmation, never by hand — hence editable: false.
$settingService->register(
    \Core\Privacy\Retention\FormerMemberRetention::CONFIRMED_SETTING_KEY,
    '',
    'text',
    'Effacement des anciens membres confirmé (années)',
    'Durée de conservation confirmée sur la page d\'aperçu de l\'effacement des anciens membres.',
    null,
    '^([1-9][0-9]*)?$',
    null,
    false,
    102
);
// Where the purge stopped last (member id:account id, then the same for the
// erasure list's replay): the next pass starts after it, so subjects refused
// on every pass do not keep the others waiting. Written by the purge only.
$settingService->register(
    \Core\Privacy\Retention\FormerMemberRetention::CURSOR_SETTING_KEY,
    '',
    'text',
    'Effacement des anciens membres : reprise',
    'Dernière fiche et dernier compte examinés par l\'effacement des anciens membres.',
    null,
    '^([0-9]+:[0-9]+(:[0-9]+:[0-9]+)?)?$',
    null,
    false,
    103
);
$settingService->register(
    'update_github_owner',
    'xdubois-57',
    'text',
    'Propriétaire du dépôt GitHub (mises à jour)',
    'Compte/organisation GitHub du dépôt publiant les releases de mise à jour. À modifier uniquement si l\'unité '
        . 'utilise son propre fork.',
    null,
    null,
    null,
    true,
    110
);
$settingService->register(
    'update_github_repo',
    'scoutmagic',
    'text',
    'Dépôt GitHub (mises à jour)',
    'Nom du dépôt GitHub publiant les releases de mise à jour.',
    null,
    null,
    null,
    true,
    111
);
$settingService->register(
    'update_latest_version',
    '',
    'text',
    'Dernière version connue',
    'Version publiée la plus récente trouvée lors de la dernière vérification. Géré automatiquement.',
    null,
    null,
    null,
    false,
    112
);
$settingService->register(
    'update_checked_at',
    '',
    'text',
    'Dernière vérification de mise à jour',
    'Horodatage de la dernière vérification de mise à jour effectuée. Géré automatiquement.',
    null,
    null,
    null,
    false,
    113
);
// The development channel's own « dernière vérification » (issue #1869):
// the branch head last seen, and when — never mixed with the release
// channel's pair above, which a dev site still keeps for its stable checks.
$settingService->register(
    'update_dev_checked_at',
    '',
    'text',
    'Dernière vérification (développement)',
    'Horodatage de la dernière lecture de la branche de développement. Géré automatiquement.',
    null,
    null,
    null,
    false,
    113
);
$settingService->register(
    'update_dev_checked_source',
    '',
    'text',
    'Source vérifiée (développement)',
    'Dépôt et branche lus lors de la dernière vérification de développement. Géré automatiquement.',
    null,
    null,
    null,
    false,
    113
);
$settingService->register(
    'update_dev_latest_version',
    '',
    'text',
    'Dernière version vue (développement)',
    'Dernier commit vu sur la branche de développement. Géré automatiquement.',
    null,
    null,
    null,
    false,
    113
);
$settingService->register(
    'update_release_notes',
    '',
    'textarea',
    'Notes de version (dernière release)',
    'Contenu des notes de version de la dernière release GitHub connue. Géré automatiquement.',
    null,
    null,
    null,
    false,
    114
);
$settingService->register(
    'update_release_html_url',
    '',
    'url',
    'URL des notes de version',
    'Lien vers la page GitHub de la dernière release connue. Géré automatiquement.',
    null,
    null,
    null,
    false,
    115
);
$settingService->register(
    'update_download_url',
    '',
    'url',
    'URL de téléchargement de la mise à jour',
    'Lien vers l\'archive de la dernière release connue. Géré automatiquement.',
    null,
    null,
    null,
    false,
    116
);
\Core\Maintenance\Task\InstallUpdateHandler::registerIntegrityRefusalSetting($settingService);
$settingService->register(
    'update_dependencies_changed',
    '0',
    'boolean',
    'Dépendances modifiées (dernière release)',
    'Indique si composer.lock a changé entre la version installée et la dernière release connue. Géré automatiquement.',
    null,
    null,
    null,
    false,
    117
);
$settingService->register(
    'installed_version_notes',
    '',
    'textarea',
    'Notes de version (version installée)',
    'Notes de version (ou message de commit en mode développement) de la version actuellement installée. Mis en '
        . 'cache et rafraîchi automatiquement lorsque la version installée change. Géré automatiquement.',
    null,
    null,
    null,
    false,
    999
);
$settingService->register(
    'installed_version_notes_url',
    '',
    'url',
    'URL des notes de version (version installée)',
    'Lien vers la page GitHub (release ou commit) correspondant à la version installée. Géré automatiquement.',
    null,
    null,
    null,
    false,
    999
);
$settingService->register(
    'installed_version_notes_for',
    '',
    'text',
    'Version des notes ci-dessus',
    'Version pour laquelle installed_version_notes a été mis en cache — sert uniquement à détecter qu\'un '
        . 'rafraîchissement est nécessaire après une mise à jour. Géré automatiquement.',
    null,
    null,
    null,
    false,
    999
);
// The declared hosting quota (Core\Storage\DiskBudget). Empty by default
// and deliberately so: nothing can guess it, and a wrong guess is worse
// than none. Without it the site can only measure the hosting VOLUME,
// which on shared hosting is shared with every other account and says far
// less than it looks like it says.
$settingService->register(
    'storage_quota_bytes',
    '',
    'text',
    'Quota disque déclaré',
    'Espace disque que votre hébergeur vous accorde, tel qu\'il figure sur votre contrat — par exemple '
        . '« 10 Go » ou « 500 Mo ». Laissez vide si vous ne le connaissez pas : le site mesurera alors le '
        . 'volume de l\'hébergeur, qui est partagé et bien plus grand que votre part. Sert à calculer '
        . 'l\'occupation affichée dans Configuration > Maintenance et à refuser proprement une écriture '
        . 'qui ne tiendrait pas.',
    null,
    '/^\s*$|^\s*[0-9]+([.,][0-9]+)?\s*(o|Ko|Mo|Go|To|Po)?\s*$/i',
    null,
    true,
    117
);
// 'weekly', not 'monthly'. The recovery objective
// (docs/exigences-non-fonctionnelles.md §3) accepts losing at most one
// week of the unit's work, and a monthly default authorises four times
// that. It also made the « âge de la dernière sauvegarde » alert below
// permanently triggered on a default installation — an alert that cries
// two-thirds of the time is switched off within days, which is the very
// extinction the armed/triggered design exists to prevent. Issue #286.
//
// SettingService::register() self-heals the default_value column of rows
// that already exist, so an installation that never chose a frequency
// picks this up; one that explicitly chose monthly keeps its choice.
$settingService->register(
    'backup_auto_frequency',
    'weekly',
    'select',
    'Fréquence des sauvegardes automatiques',
    'Fréquence à laquelle une sauvegarde complète du site (base de données et fichiers, sans la galerie photo) '
        . 'est générée automatiquement en arrière-plan. « Aucune » désactive la sauvegarde automatique.',
    null,
    null,
    ['none', 'daily', 'weekly', 'biweekly', 'monthly'],
    true,
    118
);
$settingService->register(
    'backup_auto_last_run',
    '',
    'text',
    'Dernière sauvegarde automatique',
    'Horodatage de la dernière sauvegarde automatique effectuée avec succès. Géré automatiquement.',
    null,
    null,
    null,
    false,
    119
);
// One quota per family rather than one for everything (D3 of the
// « Exigences opérationnelles » chantier, ARCHITECTURE.md §8.100). A single
// list of five, oldest evicted first, let three consecutive updates delete
// the full backup an administrator had taken five minutes earlier: the
// automatic ones outnumber the deliberate ones, so the ordered list always
// kept the noise. The family is deduced from the type
// (Core\Maintenance\BackupFamily) — never a column, which would be a
// second source of truth for something the type already decides.
//
// Unfolded one argument per line, unlike their neighbours: this is new
// code, and SonarCloud flags the folded form's alignment (php:S1808) on
// the lines this branch writes. The neighbours keep theirs — reformatting
// them would be noise in a change that does not otherwise touch them.
$settingService->register(
    'backup_keep_manual',
    '3',
    'number',
    'Sauvegardes manuelles conservées',
    'Nombre de sauvegardes créées à la main (base de données, sauvegarde complète) que le site garde sur le '
        . 'serveur. Au-delà, la plus ancienne est supprimée à la création de la suivante.',
    null,
    '^[1-9][0-9]*$',
    null,
    true,
    129
);
$settingService->register(
    'backup_keep_scheduled',
    '3',
    'number',
    'Sauvegardes planifiées conservées',
    'Nombre de sauvegardes automatiques planifiées que le site garde sur le serveur.',
    null,
    '^[1-9][0-9]*$',
    null,
    true,
    130
);
$settingService->register(
    'backup_keep_operational',
    '3',
    'number',
    'Sauvegardes avant opération conservées',
    'Nombre de sauvegardes de sécurité — celles prises juste avant une mise à jour ou une '
        . 'réinitialisation — que le site garde sur le serveur. Celles prises avant une réinitialisation '
        . 'contiennent la galerie photo, et le site n\'en garde qu\'une de ce genre, toutes sortes '
        . 'confondues.',
    null,
    '^[1-9][0-9]*$',
    null,
    true,
    131
);
// The following 5 settings are managed exclusively from the "Mises à jour
// automatiques" section of Configuration > Maintenance (Core\Http\
// Controller\MaintenanceController) — deliberately excluded from the
// generic Configuration > Réglages page's grouped rendering
// (Core\Http\Controller\SettingsController::EXCLUDED_FROM_GENERIC_PAGE),
// since that page's plain editable-row UI has no room for the semver
// explainer / webhook status block this feature needs. auto_update_level's
// 'dev' option folds what used to be a separate danger-zone "Mode
// développement" toggle into this same radio group.
$settingService->register(
    'auto_update_enabled',
    '1',
    'boolean',
    'Mises à jour automatiques activées',
    'Active l\'installation automatique des mises à jour selon les préférences ci-dessous.',
    null,
    null,
    null,
    true,
    120
);
$settingService->register(
    'auto_update_level',
    'minor',
    'select',
    'Niveau de version autorisé',
    'Types de versions installés automatiquement (patch, mineure, majeure, développement).',
    null,
    null,
    ['patch', 'minor', 'major', 'dev'],
    true,
    121
);
$settingService->register(
    'auto_update_day',
    'monday',
    'select',
    'Jour d\'installation automatique',
    'Jour de la semaine auquel une mise à jour disponible est installée automatiquement.',
    null,
    null,
    ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
    true,
    122
);
$settingService->register(
    'auto_update_time',
    '03:00',
    'text',
    'Heure d\'installation automatique',
    'Heure (HH:MM) à laquelle une mise à jour disponible est installée automatiquement.',
    null,
    '^([01]\d|2[0-3]):[0-5]\d$',
    null,
    true,
    123
);
$settingService->register(
    'dev_update_branch',
    'main',
    'text',
    'Branche de développement',
    'Branche GitHub surveillée pour l\'installation immédiate en mode développement.',
    null,
    null,
    null,
    true,
    125
);
$settingService->register(
    'auto_update_last_push_at',
    '',
    'text',
    'Dernière poussée GitHub traitée',
    'Horodatage de la dernière poussée GitHub reçue et effectivement examinée par le webhook. Géré automatiquement.',
    null,
    null,
    null,
    false,
    126
);
$settingService->register(
    'auto_update_last_push_result',
    '',
    'text',
    'Résultat de la dernière poussée',
    'Ce que le webhook a fait de cette poussée : « ok » si l\'installation a été programmée, sinon la raison du '
        . 'rejet. Géré automatiquement.',
    null,
    null,
    null,
    false,
    127
);
$settingService->register(
    'github_webhook_recent_deliveries',
    '',
    'text',
    'Livraisons GitHub déjà traitées',
    'Identifiants des dernières livraisons du webhook GitHub, pour refuser une livraison rejouée. Géré '
        . 'automatiquement.',
    null,
    null,
    null,
    false,
    128
);
$settingService->register(
    'current_scout_year_id',
    '0',
    'number',
    'Année scoute publique (ID)',
    'Identifiant de l\'année scoute vue par tout le monde. Gérée depuis la page « Année scoute ».',
    null,
    '^[0-9]+$',
    null,
    false,
    210
);
$settingService->register(
    'staff_scout_year_id',
    '0',
    'number',
    'Année scoute du staff (ID)',
    'Identifiant de l\'année scoute vue par les chefs et intendants. 0 si aucune. Gérée depuis la page « Année '
        . 'scoute ».',
    null,
    '^[0-9]+$',
    null,
    false,
    220
);
$settingService->register(
    'rgpd_custom_prompt',
    '',
    'textarea',
    'Prompt RGPD personnalisé',
    'Instructions pour la génération IA du contenu RGPD.',
    null,
    null,
    null,
    false,
    240
);
// The version of the privacy policy last found in force (chantier RGPD,
// IT-06): written by Core\Privacy\PrivacyPolicyService::current() when it
// changes, read by the daily purge, which must never delete it.
$settingService->register(
    \Core\Privacy\PrivacyPolicyService::IN_FORCE_SETTING,
    '',
    'text',
    'Version de la politique RGPD en vigueur',
    'Gérée par le site : la version que la page /rgpd affiche.',
    null,
    '^[0-9a-f]{12}$',
    null,
    false,
    246
);
// The facts the unit's own privacy policy was last saved or reviewed
// against (chantier RGPD, IT-07): written by
// Core\Privacy\PrivacyPolicyService with the text, compared by the
// attention point that asks for the text to be reread when they change.
$settingService->register(
    \Core\Privacy\PrivacyPolicyService::REVIEWED_FACTS_SETTING,
    '',
    'text',
    'Faits relus de la politique RGPD',
    'Géré par le site : l\'empreinte des faits déclarés lors du dernier enregistrement ou de la dernière relecture '
        . 'du texte de l\'unité.',
    null,
    '^([0-9a-f]{64})?$',
    null,
    false,
    247
);
// The annual review of the register and of the policy, and the register's
// changes the policy may have to follow (chantier RGPD, IT-09): the month
// is an ordinary setting of this page, the rest is kept by the site.
\Core\Privacy\Review\PrivacyReviewService::registerSettings($settingService);
// The data protection officer, if the unit designated one: shown by the
// privacy notice (Core\Privacy\Notice\PrivacyNotice), which says nothing
// about one while this is empty. Edited on the RGPD configuration page,
// next to the notice it changes, never on the generic settings page.
$settingService->register(
    \Core\View\RgpdContentService::DPO_SETTING,
    '',
    'textarea',
    'Délégué à la protection des données',
    'Nom et coordonnées du délégué à la protection des données de l\'unité, si elle en a désigné un. Vide, la '
        . 'notice n\'en parle pas.',
    null,
    null,
    null,
    false,
    245
);
// Section documents (Core\Member\SectionDocumentOwnershipChecker /
// SectionMembershipRepository::hasPeriodCovering()) — the calendar date
// within a scout year used to decide "who was active in which section
// that year" for document access, deliberately independent from
// Core\Member\MemberYearService::getEffectiveAge()'s own scout-year
// offset concept (module addendum: never touch that logic). Combined
// with a scout year's start calendar year, e.g. default '30-09' + 2025 =
// 2025-09-30.
$settingService->register(
    'section_document_reference_date',
    '30-09',
    'text',
    'Date de référence — documents de section',
    'Jour et mois (JJ-MM) utilisés pour déterminer qui était actif dans quelle section une année scoute donnée, '
        . 'pour l\'accès aux documents de section.',
    null,
    '^(0[1-9]|[12]\d|3[01])-(0[1-9]|1[0-2])$',
    null,
    true,
    250
);
// The two days of the summer that decide which scout years a Desk import
// may target (Core\Import\DeskImportYearPolicy, Core\Import\
// DeskImportYearDates): from the first, the next year may be imported and
// is the one proposed; from the second, only the next year may. The second
// also separates the phases of the "Année scoute" page
// (Core\ScoutYear\ScoutYearTransitionService). Neither switches the public
// year: specifications.md §16.4 keeps the transition manual (a computed
// date cannot be told "not yet" by the registration veto). The pair is
// checked together when either is saved (SettingsController), and a
// stored pair that does not hold together falls back to both defaults.
$settingService->register(
    \Core\Import\DeskImportYearDates::SETTING_ENCODING,
    \Core\Import\DeskImportYearDates::DEFAULT_ENCODING,
    'text',
    \Core\Import\DeskImportYearDates::LABEL_ENCODING,
    'Jour et mois (MM-JJ). Sépare les phases de la page « Année scoute » et, à partir de cette date, ferme '
        . 'l\'import dans l\'année publique : seule l\'année suivante reste importable, jusqu\'à la bascule. '
        . 'Doit tomber avant le 1er septembre et après l\'ouverture de l\'import pour l\'année suivante. Jamais '
        . 'd\'année à indiquer : la même configuration se répète d\'une année scoute à l\'autre.',
    null,
    '^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$',
    null,
    true,
    249
);
$settingService->register(
    \Core\Import\DeskImportYearDates::SETTING_NEXT_START,
    \Core\Import\DeskImportYearDates::DEFAULT_NEXT_START,
    'text',
    \Core\Import\DeskImportYearDates::LABEL_NEXT_START,
    'Jour et mois (MM-JJ). À partir de cette date, l\'année suivante peut être importée, et devient l\'année '
        . 'proposée ; l\'année publique reste importable, après confirmation, jusqu\'à la date d\'encodage Desk. '
        . 'Doit tomber avant le 1er septembre et avant la date d\'encodage Desk.',
    null,
    '^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$',
    null,
    true,
    248
);
$settingService->register(
    'section_document_compression_enabled',
    '1',
    'boolean',
    'Compression des documents PDF de section',
    'Compresse automatiquement les documents PDF de section en arrière-plan après leur ajout, si un outil de '
        . 'compression est disponible sur le serveur.',
    null,
    null,
    null,
    true,
    251
);
$settingService->register(
    'section_document_compression_quality',
    \Core\Pdf\PdfCompressor::QUALITY_BALANCED,
    'select',
    'Qualité de compression — documents de section',
    'Niveau de compression appliqué aux documents PDF de section.',
    null,
    null,
    [
        \Core\Pdf\PdfCompressor::QUALITY_MIN_SIZE, \Core\Pdf\PdfCompressor::QUALITY_BALANCED,
        \Core\Pdf\PdfCompressor::QUALITY_HIGH],
    true,
    252,
);
$settingService->register(
    'section_document_compression_backend',
    \Core\Pdf\PdfCompressor::BACKEND_NONE,
    'text',
    'Outil de compression PDF détecté',
    'Outil de compression PDF détecté automatiquement sur le serveur (ghostscript, qpdf, pdftocairo, ou none). '
        . 'Lecture seule — mis à jour automatiquement.',
    null,
    null,
    null,
    false,
    253
);
$settingService->register(
    'section_document_oversize_warning_mb',
    '5',
    'number',
    'Seuil d\'avertissement — gros document de section',
    'Taille (Mo) à partir de laquelle un avertissement s\'affiche avant l\'ajout d\'un document, uniquement '
        . 'lorsqu\'aucun outil de compression n\'est disponible sur le serveur.',
    null,
    '^[1-9][0-9]*$',
    null,
    true,
    254
);
// Installable PWA (Lot 1) — theme_color/background_color feed both the
// manifest and the maskable/icon-180 icons' own opaque backdrop
// (Core\Photo\UnitLogoProcessor::flattenOpaque()), so a re-uploaded logo
// always matches whatever the unit has configured, never a hardcoded
// color (ARCHITECTURE §1). background_color changes also trigger
// Core\Photo\UnitLogoService::rederiveFromSource() from SettingsController
// — those two icons are re-baked immediately, not just future uploads.
$settingService->register(
    'pwa_theme_color',
    '#0d6efd',
    'color',
    'Couleur du thème (PWA)',
    'Couleur de la barre d\'état/du thème lorsque le site est installé comme application.',
    null,
    null,
    null,
    true,
    255
);
$settingService->register(
    'pwa_background_color',
    '#ffffff',
    'color',
    'Couleur de fond (PWA)',
    'Couleur de fond affichée pendant le chargement de l\'application installée, et derrière l\'icône adaptative '
        . '(maskable).',
    null,
    null,
    null,
    true,
    256
);
$settingService->register(
    'pwa_icon_version',
    '1',
    'number',
    'Version de l\'icône PWA',
    'Incrémentée automatiquement à chaque nouvel envoi de logo — sert à invalider le cache navigateur/OS de '
        . 'l\'icône. Lecture seule.',
    null,
    null,
    null,
    false,
    257
);

// Notification centre (Lot 2) — global defaults, overridable per account
// for quiet hours (Core\Security\UserAccountRepository::
// updateNotificationSettings()) via "Mon compte".
$settingService->register(
    'notifications_quiet_hours_start',
    '22:00',
    'text',
    'Heures calmes — début',
    'Heure à partir de laquelle une notification push est retardée jusqu\'à la fin de la période calme (format '
        . 'HH:MM). Chaque membre peut définir ses propres heures dans "Mon compte".',
    null,
    '^([01]\d|2[0-3]):[0-5]\d$',
    null,
    true,
    258
);
$settingService->register(
    'notifications_quiet_hours_end',
    '07:00',
    'text',
    'Heures calmes — fin',
    'Heure à laquelle les notifications push retardées par la période calme sont envoyées (format HH:MM).',
    null,
    '^([01]\d|2[0-3]):[0-5]\d$',
    null,
    true,
    259
);
$settingService->register(
    'notifications_retention_days',
    '90',
    'number',
    'Conservation des notifications (jours)',
    'Une notification lue est supprimée automatiquement après ce délai. Une notification non lue n\'est jamais '
        . 'supprimée.',
    null,
    null,
    null,
    true,
    260
);

// Desk import retention, in scout years (Core\Import\ImportRetentionService,
// SECURITY.md §13). In seasons rather than in a number of imports on
// purpose: `fees` needs November's roster snapshot for the deposit invoice
// and February's for the settlement, and a count would quietly drop
// November after half a dozen ordinary re-imports.
$settingService->register(
    \Core\Import\ImportRetentionService::SETTING_KEY,
    (string) \Core\Import\ImportRetentionService::DEFAULT_YEARS,
    'number',
    'Conservation des imports Desk (années scoutes)',
    'Nombre d\'années scoutes pendant lesquelles un import Desk est conservé — sa ligne, son fichier CSV chiffré '
        . 'et l\'instantané du roster qu\'il a figé. La valeur 2 conserve l\'année en cours et la précédente. Au-delà, '
        . 'la saison entière est supprimée définitivement.',
    null,
    null,
    null,
    true,
    261
);

// After how long without a Desk import the attention-points page says so
// (Core\Attention\SiteAttentionProvider, issue #718 § C point 4).
\Core\Attention\SiteAttentionProvider::register($settingService);

// Whether a test sandbox armed but no longer acting holds real sending
// shut (Core\Security\SandboxLossState, ARCHITECTURE.md §8.63) — two
// internal rows, never listed on Configuration > Réglages.
\Core\Security\SandboxLossState::register($settingService);

// Offline content caching (Lot 3) — how old a cached copy of a
// whitelisted page (Core\Offline\OfflineWhitelist) may be before the
// service worker refuses to serve it and falls back to the offline page
// instead. Passed to public/sw.js via postMessage — never hardcoded
// there (see base.html.twig).
$settingService->register(
    'offline_cache_staleness_days',
    '30',
    'number',
    'Péremption du contenu hors ligne (jours)',
    'Au-delà de ce délai, une page mise en cache pour la consultation hors ligne n\'est plus affichée — la page '
        . 'hors ligne générique est montrée à la place plutôt qu\'un contenu obsolète.',
    null,
    null,
    null,
    true,
    261
);

// Core\Security\HumanCheck — generic anti-bot protection for public forms
// submitted by a non-identified session (ARCHITECTURE.md §8). Applies to
// every integration point (magic-link request, news module public form
// responses, and any future module reusing the component) at once.
$settingService->register(
    'human_check_min_delay_seconds',
    '3',
    'number',
    'Délai minimum avant soumission (secondes)',
    'Une soumission de formulaire public reçue moins de X secondes après son affichage est rejetée (probable '
        . 'robot). Une valeur trop élevée finit par rejeter de vrais visiteurs.',
    null,
    '^\d+$',
    null,
    true,
    270
);
$settingService->register(
    'human_check_form_validity_seconds',
    '14400',
    'number',
    'Durée de validité d\'un formulaire (secondes)',
    'Au-delà de ce délai après son affichage, un formulaire public est considéré expiré et sa soumission est '
        . 'rejetée — évite qu\'un onglet resté ouvert très longtemps soit rejoué indéfiniment.',
    null,
    '^\d+$',
    null,
    true,
    271
);
$settingService->register(
    'human_check_rate_limit_window_minutes',
    '10',
    'number',
    'Fenêtre de limitation par IP (minutes)',
    'Taille de la fenêtre glissante utilisée pour compter les soumissions de formulaires publics par adresse IP.',
    null,
    '^\d+$',
    null,
    true,
    272
);
$settingService->register(
    'human_check_rate_limit_max_attempts',
    '5',
    'number',
    'Soumissions maximum par IP',
    'Nombre maximum de soumissions de formulaires publics autorisées pour une même adresse IP dans la fenêtre de '
        . 'limitation, au-delà duquel les soumissions suivantes sont rejetées.',
    null,
    '^\d+$',
    null,
    true,
    273
);

// Usage statistics and support package (Core\Statistics, Core\Support —
// ARCHITECTURE.md §8.47/§8.48). All five are deliberately kept out of the
// generic Configuration > Réglages page (Core\Http\Controller\
// SettingsController::EXCLUDED_FROM_GENERIC_PAGE, same treatment as the
// auto-update settings) — they are managed from the dedicated Support
// page, which pairs the switch with the plain-language explanation of what
// leaves the site, something a plain editable row cannot carry.
$settingService->register(
    'statistics_enabled',
    '1',
    'boolean',
    'Envoi automatique des statistiques d\'utilisation',
    'Autorise l\'envoi quotidien d\'un rapport d\'utilisation agrégé vers ScoutMagic. Le rapport contient '
        . 'l\'adresse de ce site, jamais de donnée de membre. Géré depuis la page Diagnostic.',
    null,
    null,
    null,
    true,
    280
);
// Rendered by no page at all — not by the Support page (Core\Http\Controller\
// SupportController::index() says why) and not by the generic Réglages page
// (SettingsController::EXCLUDED_FROM_GENERIC_PAGE) — because where the reports
// go is a project-level fact, not a per-unit choice. Declared `editable =
// false` to say the same thing in the row itself; on an installation that
// already has the row, the exclusion list is what does the work, since
// SettingRepository::upsert() only ever refreshes `default_value`.
$settingService->register(
    'statistics_destination',
    'https://www.scoutmagic.be',
    'url',
    'Destination des statistiques',
    'Adresse du site qui reçoit les rapports d\'utilisation. Fait de niveau projet, modifiable uniquement lors du '
        . 'déploiement d\'une installation réceptrice.',
    null,
    null,
    null,
    false,
    281
);
// Both declared by the service that owns them: the setup wizard has to make
// the same declaration after a portable restore, and two copies of it would
// be two copies to keep right.
\Core\Statistics\InstallationIdentityService::register($settingService);
\Core\Maintenance\Remote\RemoteBackupDestination::register($settingService);
\Core\Maintenance\Remote\RemotePassphrase::register($settingService);
\Core\Maintenance\Remote\RemoteRetention::register($settingService);
\Core\Maintenance\Task\SendRemoteBackupHandler::register($settingService);
$settingService->register(
    'support_email',
    'support@scoutmagic.be',
    'email',
    'Adresse du support ScoutMagic',
    'Adresse à laquelle envoyer une archive de support. Affichée sur la page Diagnostic.',
    null,
    null,
    null,
    false,
    283
);
// Send-state bookkeeping, written by the daily task and shown read-only on
// the Support page. The failure reason is a short, redacted code — never a
// raw server response and never the authentication secret.
$settingService->register(
    'statistics_last_success_at',
    '',
    'text',
    'Dernier envoi de statistiques réussi',
    'Horodatage du dernier rapport d\'utilisation transmis avec succès. Renseigné automatiquement.',
    null,
    null,
    null,
    false,
    285
);
$settingService->register(
    'statistics_last_failure_at',
    '',
    'text',
    'Dernier échec d\'envoi de statistiques',
    'Horodatage de la dernière tentative d\'envoi ayant échoué ou ayant été sautée. Renseigné automatiquement.',
    null,
    null,
    null,
    false,
    286
);
$settingService->register(
    'statistics_last_failure_reason',
    '',
    'text',
    'Motif du dernier échec d\'envoi',
    'Motif court du dernier échec ou saut d\'envoi des statistiques. Renseigné automatiquement.',
    null,
    null,
    null,
    false,
    287
);
// Support package bookkeeping (Core\Support, ARCHITECTURE.md §8.48) — one
// package is ever kept, so three settings replace what would be a one-row
// table.
$settingService->register(
    'support_package_file_id',
    '',
    'text',
    'Paquet de support disponible',
    'Identifiant du fichier de l\'archive de support actuellement conservée. Renseigné automatiquement.',
    null,
    null,
    null,
    false,
    288
);
$settingService->register(
    'support_package_generated_at',
    '',
    'text',
    'Date de génération du paquet de support',
    'Horodatage de génération de l\'archive de support conservée, utilisé pour sa purge automatique. Renseigné '
        . 'automatiquement.',
    null,
    null,
    null,
    false,
    289
);
// Core\Support\SupportPackageState::LOG_REDACTION_VERSION: absent on a package
// built before its logs' tokens were masked, which is what keeps such a
// package from being transmitted (Core\Support\Ticket\SupportArchiveSender).
$settingService->register(
    'support_package_log_redaction_version',
    '',
    'text',
    'Version du masquage des journaux du paquet de support',
    'Version du masquage des jetons appliqué aux journaux de l\'archive de support conservée. Une archive sans '
        . 'cette valeur, ou avec une version plus ancienne, est régénérée avant d\'être transmise. Renseigné '
        . 'automatiquement.',
    null,
    null,
    null,
    false,
    289
);
// Support-ticket bookkeeping (roadmap IT-25). Three internal rows and no
// table: what is kept locally is the reference of the last ticket, when it
// left, and the category list the receiver last published — a ticket is
// one-way, so there is no state to reconcile and nothing to poll.
$settingService->register(
    'support_last_ticket_reference',
    '',
    'text',
    'Référence du dernier ticket de support',
    'Référence renvoyée par le serveur de support pour le dernier ticket envoyé. Renseignée automatiquement.',
    null,
    null,
    null,
    false,
    290
);
$settingService->register(
    'support_last_ticket_sent_at',
    '',
    'text',
    'Date du dernier ticket de support',
    'Horodatage du dernier ticket de support envoyé depuis cette installation. Renseigné automatiquement.',
    null,
    null,
    null,
    false,
    291
);
$settingService->register(
    'support_ticket_categories',
    '',
    'text',
    'Catégories de tickets de support',
    'Liste des catégories publiée par le serveur de support lors du dernier échange. Renseignée automatiquement.',
    null,
    null,
    null,
    false,
    292
);
// The last five references, newest first (JSON). A reference exists to be
// copied into a GitHub issue, and nobody reports within the minute: keeping
// only the latest made the reference of two days ago unrecoverable, which
// is exactly the one somebody comes back to the page for.
$settingService->register(
    'support_recent_tickets',
    '',
    'text',
    'Derniers envois au support',
    'Références et dates des cinq derniers envois d\'informations techniques au support, pour pouvoir les citer '
    . 'dans un signalement GitHub. Renseignées automatiquement.',
    null,
    null,
    null,
    false,
    297
);
// The archive's own bookkeeping (roadmap IT-26) and the mail probe's
// (IT-27). These four were WRITTEN from the first day and never
// registered, and `SettingService::setInternal()` throws on a key it does
// not know — a throw both senders deliberately swallow, so that
// bookkeeping can never turn a transmission that DID happen into a
// failure an administrator would repeat. The two rules together made a
// silent, permanent lie: the archive left, the confirmation said so, and
// the page went on showing « Archive non transmise » for ever because the
// reference it compares against was never written.
// Tests\Architecture\SupportSettingsAreRegisteredTest now fails if a
// sender gains a setting and this list does not.
$settingService->register(
    'support_last_ticket_archive_sent_at',
    '',
    'text',
    "Date de transmission de la dernière archive",
    "Horodatage de la dernière archive de diagnostic transmise au support. Renseigné automatiquement.",
    null,
    null,
    null,
    false,
    293
);
$settingService->register(
    'support_last_ticket_archive_reference',
    '',
    'text',
    "Ticket de la dernière archive transmise",
    "Référence du ticket auquel la dernière archive de diagnostic a été jointe. Renseignée automatiquement.",
    null,
    null,
    null,
    false,
    294
);
$settingService->register(
    'support_last_mail_probe_at',
    '',
    'text',
    "Date de la dernière sonde e-mail",
    "Horodatage de la dernière sonde de diagnostic envoyée, qui porte aussi la limite d'une sonde par heure. "
        . "Renseigné automatiquement.",
    null,
    null,
    null,
    false,
    295
);
$settingService->register(
    'support_last_mail_probe_key',
    '',
    'text',
    "Clé de la dernière sonde e-mail",
    "Clé de corrélation de la dernière sonde de diagnostic envoyée, pour la citer au support. Renseignée "
        . "automatiquement.",
    null,
    null,
    null,
    false,
    296
);
// Discovery tips — « Le saviez-vous ? » (ARCHITECTURE.md §8.95). Four
// knobs and no content: the corpus served is the contextual help's own
// (§8.64), so a unit that writes a help topic has written a tip.
$settingService->register(
    \Core\Help\Discovery\DiscoveryService::SETTING_ENABLED,
    '1',
    'boolean',
    'Astuces de découverte',
    'Propose de temps en temps, dans une petite fenêtre, un sujet d\'aide que la personne connectée n\'a jamais '
        . 'vu — pour faire découvrir ce que le site sait faire. Décochez pour ne jamais rien proposer.',
    null,
    null,
    null,
    true,
    297
);
$settingService->register(
    \Core\Help\Discovery\DiscoveryService::SETTING_INTERVAL_HOURS,
    (string) \Core\Help\Discovery\DiscoveryService::DEFAULT_INTERVAL_HOURS,
    'number',
    'Astuces — délai entre deux passages (heures)',
    'Nombre d\'heures pendant lesquelles plus aucune astuce n\'est proposée après la fermeture de la fenêtre.',
    null,
    null,
    null,
    true,
    298
);
$settingService->register(
    \Core\Help\Discovery\DiscoveryService::SETTING_SNOOZE_DAYS,
    (string) \Core\Help\Discovery\DiscoveryService::DEFAULT_SNOOZE_DAYS,
    'number',
    'Astuces — délai du report explicite (jours)',
    'Nombre de jours d\'attente lorsque la personne choisit « Pas avant une semaine ».',
    null,
    null,
    null,
    true,
    299
);
$settingService->register(
    \Core\Help\Discovery\DiscoveryService::SETTING_BATCH_SIZE,
    (string) \Core\Help\Discovery\DiscoveryService::DEFAULT_BATCH_SIZE,
    'number',
    'Astuces — nombre par passage',
    'Nombre d\'astuces enchaînées dans une même fenêtre avant qu\'elle ne se referme.',
    null,
    null,
    null,
    true,
    300
);

$settingService->register(
    \Core\Mail\Transport\MailProviderDirectory::SETTING_LOCAL_BATCH_SIZE,
    (string) \Core\Mail\Transport\MailProviderDirectory::DEFAULT_LOCAL_BATCH_SIZE,
    'number',
    'Envoi local — messages par lot',
    'Nombre de messages de publipostage que le serveur envoie lui-même à chaque passage, sans relais. '
        . 'Se règle depuis Configuration > Courrier sortant, sur la fiche « Envoi local ».',
    null,
    null,
    null,
    true,
    301
);
$settingService->register(
    \Core\Mail\Transport\MailProviderDirectory::SETTING_LOCAL_BATCH_INTERVAL,
    (string) \Core\Mail\Transport\MailProviderDirectory::DEFAULT_LOCAL_BATCH_INTERVAL,
    'number',
    'Envoi local — minutes entre deux lots',
    'Délai entre deux lots envoyés directement par le serveur. La valeur par défaut est volontairement '
        . 'prudente : sans relais pour absorber les à-coups, une file locale qui gonfle est ce qui fait '
        . 'suspendre un compte d\'hébergement.',
    null,
    null,
    null,
    true,
    302
);
// Bookkeeping, never a control: it says whether the first chains have
// been laid down. Registered non-editable so nothing invites somebody to
// hand-edit it, and excluded from Configuration > Réglages along with the
// two cadence rows above (Core\Http\Controller\SettingsController).
$settingService->register(
    \Core\Mail\Transport\TransportSeeder::SETTING_SEEDED,
    '0',
    'boolean',
    'Chaînes d\'envoi initialisées',
    'Indique si les trois voies d\'envoi ont reçu leur configuration de départ.',
    null,
    null,
    null,
    false,
    303
);
// The deferral queue's two numbers, and unlike the quota and the cadence
// these ARE ordinary settings: scalars that need no context to be read,
// so they belong on Configuration > Réglages with everything else and are
// deliberately NOT added to SettingsController's exclusion list. A quota
// means nothing without the fournisseur it belongs to; « combien de temps
// un message attend avant qu'on renonce » means exactly what it says.
$settingService->register(
    \Core\Mail\Transport\DeferredMailQueue::SETTING_LIFETIME_HOURS,
    (string) \Core\Mail\Transport\DeferredMailQueue::DEFAULT_LIFETIME_HOURS,
    // `number`, and a regex refusing anything but a positive integer.
    // `SettingService::validateValue()` has no `integer` case and lets an
    // unknown type through, so « abc » would be stored, cast to 0 and
    // clamped to 1 — a queue that gives up after an hour because
    // somebody mistyped a setting.
    'number',
    'Durée de vie d\'un message différé (heures)',
    'Au-delà, un message qui n\'a pas pu partir est abandonné plutôt qu\'envoyé : '
        . 'un rappel de réunion qui arrive trois jours plus tard fait plus de mal que de bien.',
    null,
    '^[1-9][0-9]*$',
    null,
    true,
    305
);
$settingService->register(
    \Core\Mail\Transport\DeferredMailQueue::SETTING_ABANDONED_RETENTION_DAYS,
    (string) \Core\Mail\Transport\DeferredMailQueue::DEFAULT_ABANDONED_RETENTION_DAYS,
    'number',
    'Conservation des messages abandonnés (jours)',
    'Combien de temps un message abandonné reste proposable à la relance, avant d\'être purgé avec son contenu.',
    null,
    '^[1-9][0-9]*$',
    null,
    true,
    306
);

// `installed_at` declares itself (Core\Statistics\InstallationDateService::
// register()) because SetupController writes it before this file has ever
// run — see that method's own comment. Backfilled here once for every
// installation that predates the setting; strictly idempotent, it only
// ever writes while the value is still empty.
\Core\Statistics\InstallationDateService::register($settingService);
(new \Core\Statistics\InstallationDateService($settingService, $pdo))->ensureRecorded();
// Same reason as `installed_at` just above: SetupController writes it.
\Core\Config\FirstStepsService::register($settingService);

// Migrate non-secret settings from secrets.enc to settings table (one-time)
if ($settingService->get('settings_migrated') !== '1') {
    $settingService->register(
        'settings_migrated',
        '0',
        'boolean',
        'Migration effectuée',
        'Indique si la migration des paramètres depuis secrets.enc a été effectuée.',
        null,
        null,
        null,
        false,
        999
    );

    $migrateKeys = ['site_name', 'short_name', 'base_url', 'mail_from_address', 'mail_from_name', 'dkim_selector',
        'dmarc_report_email'];
    foreach ($migrateKeys as $mKey) {
        if (!empty($secrets[$mKey]) && ($settingService->get($mKey) === '' || $settingService->get($mKey) === null)) {
            $settingRepo->updateValue(null, $mKey, $secrets[$mKey]);
        }
    }
    // Also migrate contact_email from mail_from_address if not set
    if (
        !empty($secrets['mail_from_address'])
        && ($settingService->get('contact_email') === '' || $settingService->get('contact_email') === null)
    ) {
        $settingRepo->updateValue(null, 'contact_email', $secrets['mail_from_address']);
    }

    // Mark migration done
    $settingRepo->updateValue(null, 'settings_migrated', '1');
    $settingService->clearCache();

    // Remove non-secret keys from secrets.enc
    $secretKeysToKeep = ['db_host', 'db_port', 'db_name', 'db_user', 'db_password', 'smtp_host', 'smtp_port',
        'smtp_user', 'smtp_password', 'mail_mode', 'encryption_key', 'blind_index_key', 'admin_email'];
    $cleanedSecrets = [];
    $secretManager->updateSecrets(static function (array $current) use ($secretKeysToKeep, &$cleanedSecrets): array {
        foreach ($secretKeysToKeep as $sk) {
            if (isset($current[$sk])) {
                $cleanedSecrets[$sk] = $current[$sk];
            }
        }

        return $cleanedSecrets;
    });
    $secrets = $cleanedSecrets;
}

// Create Journal service
$journalRepo = new JournalRepository($pdo);
$journalService = new JournalService($journalRepo);

// One-time removal of the concrete paths request timelines journaled
// before they were limited to the route pattern — a path can be a
// capability (Core\Debug\RequestTimelinePathScrub). One cached setting
// lookup on every request after the first.
(new \Core\Debug\RequestTimelinePathScrub($journalRepo, $settingService, $journalService))->ensure();

// The same, once, for the call arguments a failed RGPD generation wrote into
// the journal — the AI provider's key and the prompt (issue #2020).
(new \Core\Journal\RgpdFailureTraceScrub($journalRepo, $settingService, $journalService))->ensure();

// Per-entity change history (Core\Audit, ARCHITECTURE.md §8.66) — the
// timeline a module renders on an entity's own page, distinct from the
// journal above: that one is the installation's administrative log and
// forbids personal data, this one holds the values themselves and
// encrypts every one of them.
//
// The access resolver starts EMPTY and denies every entity type. Each
// module that records history registers its own checker further down,
// inside the block that already knows whether that module is enabled —
// core cannot answer "may this visitor read this camp" and must not
// guess.
$auditRepository = new \Core\Audit\AuditRepository($pdo, $encryptionService);
$auditService = new \Core\Audit\AuditService($auditRepository);
$auditAccessResolver = new \Core\Audit\AuditAccessResolver();

// Debug timeline (?debug=1): a first, immediately-visible entry as soon as
// journal logging becomes possible — this is the earliest point in the
// request DB/session/settings/journal all exist, so it's also the
// earliest point authorization (session-only, no DB needed) can gate a
// write, well before routing/controller dispatch. Written eagerly, not
// deferred to the end-of-request summary, specifically so a debug run
// against /admin/journal itself shows up on the very page load that
// triggered it, rather than only becoming visible on a second reload.
if (\Core\Debug\RequestTimeline::wasRequested() && \Core\Security\AuthSession::isAuthenticated()
    && in_array(\Core\Security\AuthSession::getRole(), ['admin', 'superadmin'], true)
) {
    \Core\Debug\RequestTimeline::mark('debug_active_confirmed');
    // Carries the timeline-so-far (through migration, the single most
    // expensive step) rather than just method/path — if the rest of the
    // request (controller dispatch, poor-man's-cron tail) never finishes
    // because PHP's execution-time limit kills the script first, this is
    // the only record of what happened. The end-of-request "Chronologie"
    // entry below still fires normally and carries the complete picture
    // when the request does finish.
    //
    // Routing has not run yet, so there is no route pattern to name: only
    // the path's first segment is written — never the rest, where a
    // capability token would sit (Core\Debug\JournaledRequestPath).
    $debugRequestRoute = \Core\Debug\JournaledRequestPath::prefixOf($request->getPath());
    $journalService->log(
        'core',
        'debug_request_hit',
        'info',
        'Requête en cours (?debug=1) : ' . $request->getMethod() . ' ' . $debugRequestRoute,
        [
            'method' => $request->getMethod(),
            'route' => $debugRequestRoute,
            'timeline_so_far' => \Core\Debug\RequestTimeline::getEntries(),
        ],
        \Core\Security\AuthSession::getUserAccountId()
    );
}

// Create Scheduler service
$schedulerRepo = new SchedulerRepository($pdo);
// cachePendingRearms: the composition root makes ~20 rearm() probes per
// request; the cache answers them from one query. Task handlers build
// their own fresh SchedulerService and must never receive this instance
// (see SchedulerService::__construct()).
$schedulerService = new SchedulerService($schedulerRepo, cachePendingRearms: true);
$schedulerRunner = new SchedulerRunner($schedulerRepo, $journalService);

// The self-continuation chain is gone, and so are the rows it steered on.
// A real crontab is now a requirement, verified before a first install can
// complete (Scheduler\CronHealth, Http\Controller\SetupController::save()),
// so public/cron.php is the one engine: nothing hops, nothing is throttled
// on a visit, and the queue's worst-case latency is the cron period rather
// than the interval between two visitors.
//
// Core settings are NEVER pruned. Module\ModuleManager::
// pruneUndeclaredSettings() only ever touches rows with a module_id;
// nothing at all removes a `module_id IS NULL` row that stopped being
// registered, so dropping the register() calls alone would leave seven
// orphan rows on every installed site — three of them visible on
// Configuration > Réglages, editable, and doing nothing. Hence this
// one-time cleanup, in the same shape as the notifications-v2 and
// settings_migrated blocks above: guarded by its own boolean so it costs
// one cheap read per request once it has run.
if ($settingService->get('scheduler_chain_settings_pruned') !== '1') {
    $settingService->register(
        'scheduler_chain_settings_pruned',
        '0',
        'boolean',
        'Nettoyage des réglages de chaînage effectué',
        'Indique si les réglages de l\'ancien enchaînement de tranches (ordonnanceur et migration) ont été supprimés.',
        null,
        null,
        null,
        false,
        999
    );
    $settingRepo->deleteCoreSettings([
        'scheduler_slice_seconds',
        'scheduler_max_hops',
        'scheduler_chain_hops',
        'migration_chain_max_hops',
        'migration_chain_hops',
        'migration_chain_last_hop_at',
        // Written by the poor man's cron and by nothing else. Its one
        // remaining reader was the support package's cron-cadence.txt,
        // which now reports the real crontab and nothing beside it.
        'scheduler_last_run',
    ]);
    $settingRepo->updateValue(null, 'scheduler_chain_settings_pruned', '1');
}

// The six `remote_backup_*` keys `Maintenance\Remote\RemoteBackupConnection`
// declared, gone with the class in IT-05. `RemoteBackupDestination` declares
// one key in their place, and nothing removes a `module_id IS NULL` row that
// stopped being registered — so without this every upgraded site keeps six
// dead rows that Configuration > Réglages lists and the settings export
// carries. Same shape and same reason as the scheduler-chain block above.
//
// **A cleanup and not a migration**, deliberately: D16 has the old
// configuration rebuilt rather than carried over, so nothing here reads a
// value before deleting it. None of the six held a secret — the client
// secret and the refresh token lived in `secrets.enc` and now live in the
// location's own encrypted column (D7) — so there is nothing to lose by
// dropping them outright.
// ————— The retired second seeding flag (issue #336) —————
//
// `mail_transport_relay_imported` recorded that « Installation & serveur »'s
// relay had become a provider row, so that a site seeded while local-only
// could pick up a relay configured THROUGH THAT PAGE later. The page no
// longer configures one after initialisation — Fournisseurs writes a
// provider row directly — so the flag has no path left to serve and
// `Core\Mail\Transport\TransportSeeder` stopped registering it.
//
// Pruned rather than left behind, for the reason the two blocks below give:
// a `module_id IS NULL` row outlives its `register()` call and would sit on
// Configuration > Réglages for ever. `Tests\Architecture\
// PrunedSettingsAreNoLongerDeclaredTest` holds the two halves together.
if ($settingService->get('mail_transport_relay_flag_pruned') !== '1') {
    $settingService->register(
        'mail_transport_relay_flag_pruned',
        '0',
        'boolean',
        'Nettoyage du second drapeau d\'amorçage effectué',
        'Indique si le réglage retiré « Relais d\'installation repris » a été supprimé.',
        null,
        null,
        null,
        false,
        999
    );
    $settingRepo->deleteCoreSettings(['mail_transport_relay_imported']);
    // Through the repository, like the eleven other boot markers in this
    // file, and NOT through `SettingService::set()`: that method asserts
    // the setting is `editable`, and every one of these flags is
    // registered with `false` precisely because nobody types into them.
    // Written the other way, this line threw `SettingException` on EVERY
    // request — a 500 on the whole site, invisible to 20 833 green tests
    // because none of them boots this file, and reported by the browser
    // jobs only (`Tests\Architecture\PrunedSettingsAreNoLongerDeclaredTest`
    // holds it now).
    $settingRepo->updateValue(null, 'mail_transport_relay_flag_pruned', '1');
}

// ————— The retired HTTPS stamp (#751) —————
//
// `insecure_request_last_seen` was the last request PHP itself saw in
// clear, which behind a TLS terminator is every request. The HTTPS alert
// now reads what the browser observed (`Core\Http\InsecureBrowserAccess`,
// `last_insecure_browser_access_at`), so the old stamp has no reader, and
// its value — a false alarm on exactly those hosts — must not be carried
// over. Same shape and same reason as the blocks around it.
// ————— The seed boxes' routing map, retired (issue #1831, decision D3) —————
//
// `mail_seed_routing_overrides` was a JSON map of recipient domain to relay
// id, written by the seed boxes and read by every mailing. The routing
// exceptions now live in `mail_routing_rules`, one row per target and per
// origin, with the domain encrypted. The old choices are NOT carried over:
// the map could not say whether a person or the automatism made each one,
// and the seed boxes propose again if their measurements still say so. The
// journal gets the number deleted, never a domain (SECURITY.md §11).
if ($settingService->get('mail_seed_routing_overrides_retired') !== '1') {
    $settingService->register(
        'mail_seed_routing_overrides_retired',
        '0',
        'boolean',
        'Suppression de l\'ancien routage par domaine effectuée',
        'Indique si l\'ancien réglage « Routage par domaine destinataire » a été supprimé.',
        null,
        null,
        null,
        false,
        999
    );
    $retiredSeedRouting = $settingRepo->findByModuleAndKey(null, 'mail_seed_routing_overrides');
    $settingRepo->deleteCoreSettings(['mail_seed_routing_overrides']);
    \Core\Mail\Transport\SeedRoutingOverridesRetirement::journal(
        $journalService,
        $retiredSeedRouting === null ? null : (string) ($retiredSeedRouting['setting_value'] ?? '')
    );
    $settingRepo->updateValue(null, 'mail_seed_routing_overrides_retired', '1');
}

if ($settingService->get('insecure_request_stamp_pruned') !== '1') {
    $settingService->register(
        'insecure_request_stamp_pruned',
        '0',
        'boolean',
        'Nettoyage de l\'ancien horodatage HTTP effectué',
        'Indique si le réglage retiré « Dernière requête servie sans chiffrement » a été supprimé.',
        null,
        null,
        null,
        false,
        999
    );
    $settingRepo->deleteCoreSettings(['insecure_request_last_seen']);
    $settingRepo->updateValue(null, 'insecure_request_stamp_pruned', '1');
}

if ($settingService->get('remote_backup_settings_pruned') !== '1') {
    $settingService->register(
        'remote_backup_settings_pruned',
        '0',
        'boolean',
        'Nettoyage des réglages de sauvegarde hors site effectué',
        'Indique si les anciens réglages du raccordement distant ont été supprimés.',
        null,
        null,
        null,
        false,
        999
    );
    $settingRepo->deleteCoreSettings([
        'remote_backup_provider',
        'remote_backup_client_id',
        'remote_backup_folder_id',
        'remote_backup_connected_at',
        'remote_backup_state',
        'remote_backup_last_error',
    ]);
    // **And the three secrets the same feature left in `secrets.enc`.**
    // They are not settings rows, so the prune above does not reach them —
    // and `Maintenance\Remote\RemoteBackupConnection`, the only class that
    // ever read or cleared them (its own `disconnect()` included), is gone
    // with this iteration. Without this, an upgraded site keeps a WORKING
    // Google OAuth refresh token and client secret in that blob for ever,
    // with no code path left able to remove them: the new
    // `GoogleDriveConnectionController::disconnect()` clears the storage
    // location's own encrypted column and nothing else. That is precisely
    // the blast radius D7 moved these values to reduce.
    //
    // Removed rather than blanked, because the feature that gave them a
    // meaning no longer exists — where the old `disconnect()` wrote empty
    // strings, it had rows to keep representable.
    //
    // `remote_backup_passphrase` is deliberately NOT in this list: it opens
    // the ARCHIVES, not the destination, and has to outlive every
    // destination an operator ever connects (SECURITY.md § Secrets).
    $retiredSecrets = ['remote_backup_client_secret', 'remote_backup_refresh_token', 'remote_backup_account'];
    $carriedOver = array_filter(
        $retiredSecrets,
        static fn (string $key): bool => array_key_exists($key, $secrets)
    );
    if ($carriedOver !== []) {
        foreach ($carriedOver as $retired) {
            unset($secrets[$retired]);
        }
        // Read-then-write over the whole blob under the secrets lock;
        // asked for only when there is something to remove, so a fresh
        // installation never rewrites it to no purpose.
        $secretManager->updateSecrets(static function (array $current) use ($retiredSecrets): array {
            foreach ($retiredSecrets as $retired) {
                unset($current[$retired]);
            }

            return $current;
        });
    }

    $settingRepo->updateValue(null, 'remote_backup_settings_pruned', '1');
}

// The pages offered to search engines (Core\Seo, #2191): the entries, the
// core's and those ModuleManager registers for each enabled module, and the
// providers they name by class — the same pair as Core\Offline's. The
// global `seo_meta` gives base.html.twig the canonical address and the
// description of the page being shown (lot C), asked lazily.
$seoRegistry = new \Core\Seo\SeoRegistry();
$seoPageProviders = new \Core\Seo\SeoPageProviders();
$seoMeta = new \Core\Seo\SeoMeta(
    new \Core\Seo\SeoPageLocator($seoRegistry, $seoPageProviders),
    $settingService,
    $request->getMethod(),
    $request->getPath()
);
$twig->addGlobal('seo_meta', $seoMeta);

// Register param() Twig function — reads from settings database
$twig->addFunction(new TwigFunction(
    'param',
    function (
        string $key,
        ?string $moduleId = null
    ) use ($settingService): string {
        return (string) ($settingService->get($key, $moduleId) ?? '');
    }
));

// Set site_name global from settings (used extensively in templates)
$twig->addGlobal('site_name', (string) ($settingService->get('site_name') ?: 'Unité scoute'));

// Installable PWA (Lot 1) — the service worker's cache name derives from
// this same value client-side (base.html.twig's registration script), so
// a VERSION bump after a GitHub release install (§8.17) is the entire
// update/cache-busting mechanism: a new query string on /sw.js makes the
// browser see a new worker, which purges every cache not matching it.
$appVersion = \Core\Maintenance\VersionFile::read(dirname(__DIR__));
$twig->addGlobal('app_version', $appVersion);
// The token that actually busts a cache. `app_version` above stays the
// human release number (the footer, the maintenance page, the offline
// CONTENT cache's own name); this one carries a fingerprint of the
// stylesheets and scripts on disk, so a deploy that does not cut a
// release still reaches the browser. See Core\Maintenance\AssetVersion
// for the two production defects that made it necessary.
$twig->addGlobal('asset_version', \Core\Maintenance\AssetVersion::forProject(dirname(__DIR__), $appVersion));
$twig->addGlobal('pwa_theme_color', (string) ($settingService->get('pwa_theme_color') ?: '#0d6efd'));

// Create MailService — short_name, mail_from_address, mail_from_name and
// dkim_selector all live in the settings table (migrated out of
// secrets.enc, see the one-time migration below), so each must be merged
// back in here: $secrets[...] is permanently empty/stale on any install
// that already ran that migration, which silently emptied the "[XX]"
// subject prefix (short_name) and, worse, the From address on every email
// (magic links, mass mail, test emails, confirmation links) — PHPMailer
// rejects an empty From outright ("Invalid address: (From): "), so this
// wasn't a "no SMTP configured" situation, it never even tried to connect.
$mailSettingKeys = ['short_name', 'mail_from_address', 'mail_from_name', 'dkim_selector', 'mail_reply_address'];
foreach ($mailSettingKeys as $mailSecretKey) {
    $secrets[$mailSecretKey] = (string) ($settingService->get($mailSecretKey) ?: ($secrets[$mailSecretKey] ?? ''));
}
// Which named flags hold for THIS installation (ARCHITECTURE.md §8.49)?
// Server-declared capabilities, constrained by base_url, never the Host header.
// Resolved here through the single resolver every entry point calls so ModuleManager
// receives an already-built profile rather than learning what a statistics
// destination or a reference host is.
$installationProfile = \Core\Module\InstallationProfile::resolve(
    (string) ($settingService->get('base_url') ?? ''),
    (string) ($settingService->get('statistics_destination') ?? ''),
    $config->get('installation_profile', [])
);

// The mail sandbox (ARCHITECTURE.md §8.63). Outgoing mail is captured
// instead of sent only when the installation profile carries
// reference_installation or local_installation, the test_tools module is
// enabled, AND its arm switch is on — the factory owns that decision, and
// returns null (keep sending) for every other installation. Resolved here
// because MailService is built long before modules load, which is also why
// a forged module_registry row alone can never capture anything.
//
// **A capture that stops acting never means « send for real ».** When the
// switch is still armed but the profile or the module no longer lets the
// capture run — an update that lost `installation_profile`, a base_url
// that no longer matches, the module switched off — the mail of a
// reference installation would otherwise go straight back to the real
// addresses of its members and parents (issue #1469). The loss is
// recorded here (journaled once per change, shown as an attention point),
// and until a superadmin decides on /config/capture-suspendue the factory
// hands over a transport that refuses to send. Same for the simulated
// telephony, used by the sos_staff block below and the scheduler.
$sandboxLossState = new \Core\Security\SandboxLossState($settingService);
$sandboxRegistryRepo = new ModuleRegistryRepository($pdo);
$sandboxLossState->record(
    \Core\Security\SandboxLossState::CHANNEL_MAIL,
    \Modules\TestTools\Sandbox\SandboxLoss::mailLossReason(
        $installationProfile,
        $config->get('installation_profile', []),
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
        $config->get('installation_profile', []),
        $sandboxRegistryRepo,
        $settingService,
        __DIR__ . '/../modules'
    ),
    $journalService
);
$mailCaptureTransport = \Modules\TestTools\Mail\CaptureTransportFactory::transportFor(
    $settingService,
    $sandboxLossState,
    $pdo,
    $encryptionService,
    dirname(__DIR__) . '/storage'
);

// The provider chain (Core\Mail\Transport, ARCHITECTURE.md §8.106).
//
// It sits IN FRONT of the delivery transport rather than instead of it,
// which is what lets the whole mechanism land without touching
// MailService::send() at all: MailService assembles the message and
// configures the relay it has always known about, the chain then points
// the instance at whichever provider the message's lane says, and hands
// it to the transport MailService would otherwise have used — the mail
// sandbox included, so a captured message is still routed and counted
// exactly as a real one.
$mailProviderRepository = new \Core\Mail\Transport\MailProviderRepository($pdo);
$laneChainRepository = new \Core\Mail\Transport\LaneChainRepository($pdo);
$sendCounterRepository = new \Core\Mail\Transport\SendCounterRepository($pdo);
// The chains an installation starts with: the relay the setup wizard
// already configured, plus the local send in all three lanes. Idempotent,
// and one settings read on every boot after the first. Run from HERE and
// not from cron.php: a cron pass laying chains down on an installation
// nobody has opened a page on yet would be writing a configuration nobody
// chose.
(new \Core\Mail\Transport\TransportSeeder($mailProviderRepository, $laneChainRepository, $settingService))
    ->seed($secrets);
// Built by the shared factory both entry points call, never by hand here:
// two composition roots wiring the same graph is what left `create_backup`
// registered on one side only (§8.17), and a chain built differently on
// the two paths would mean a mailing obeying quotas under one trigger and
// ignoring them under the other.
$mailTransport = \Core\Mail\Transport\MailTransportFactory::build(
    $pdo,
    $secrets,
    $settingService,
    $encryptionService,
    $mailCaptureTransport,
    $journalService,
    $secretManager
);
$mailTransportChain = $mailTransport['chain'];
$mailProviderDirectory = $mailTransport['directory'];
$providerConnections = $mailTransport['connections'];
// Which relay a recipient domain's mailings try first, on the bulk lane
// and nowhere else (roadmap IT-07, D13). Read by the chain on every
// message, written by the « Boîtes témoins » page and by the daily sweep.
$mailDomainPreferences = $mailTransport['preferences'];

// The queue a message falls into when its whole lane has run out (D9).
// Built here rather than inside MailServiceFactory because it needs the
// encryption service — the payload is a recipient and a body, so it is
// ciphertext at rest (D18) — and the factory is also what the setup
// wizard calls, on an installation that has neither keys nor a cron to
// drain anything.
$deferredMailRepository = new \Core\Mail\Transport\DeferredMailRepository($pdo, $encryptionService);
$deferredMailQueue = new \Core\Mail\Transport\DeferredMailQueue(
    $deferredMailRepository,
    $settingService,
    $journalService
);

$mailService = MailServiceFactory::create(
    $secrets,
    $dkimManager,
    $mailTransportChain,
    $journalService,
    $deferredMailQueue,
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

// Automatic e-mails (Core\Mail\Template, ARCHITECTURE.md §8.7bis).
//
// The registry is created HERE, well before the modules are loaded, and
// handed to ModuleManager further down — the mutable-registry shape §7.6
// describes: this straight-line script has to build the consumers before
// the contributors, so it passes the OBJECT and lets the later block fill
// it. A sender built now therefore sees a module's e-mails once that
// module has loaded, without anything being re-registered.
//
// The renderer answers for both paths: the Twig template shipped with the
// application when nothing is customised, and the stored subject and body
// when something is. It is the senders' dependency, never MailService's —
// MailService remains the one delivery point and knows nothing about
// templates.
$emailTemplateRegistry = new \Core\Mail\Template\EmailTemplateRegistry();
$emailTemplateOverrideRepository = new \Core\Mail\Template\EmailTemplateOverrideRepository($pdo);
$emailTemplateRenderer = new \Core\Mail\Template\EmailTemplateRenderer(
    $twig,
    $emailTemplateRegistry,
    $emailTemplateOverrideRepository,
    $journalService,
    frame: \Core\Mail\Template\EmailFrame::fromSettings($settingService)
);

// Create NotificationService (Web Push, Core\Notification) — VAPID subject
// must be a mailto: or an https URL, never empty, hence the fallback chain
// down to a hardcoded URL for a freshly-setup site with no contact email yet.
$vapidSubjectEmail = (string) (
    $settingService->get('contact_email') ?: $settingService->get('mail_from_address') ?: ''
);
$vapidSubject = $vapidSubjectEmail !== ''
    ? 'mailto:' . $vapidSubjectEmail
    : (string) ($settingService->get('base_url') ?: 'https://localhost');
// The self-heal above keeps this from ever failing in practice, but
// WebPush's constructor validates VAPID eagerly and throws on any
// invalid config — belt-and-braces so push notifications being broken
// can never take the entire site down again, whatever the cause.
$webPushFailure = null;
try {
    // Through the factory, which bounds the outbound push request (audit
    // M4): a slow or unreachable endpoint must not hold a request/worker
    // open indefinitely — and the cron builds it the same way (#1490).
    $webPush = \Core\Notification\WebPushFactory::fromSecrets($vapidSubject, $secrets);
} catch (\Throwable $e) {
    $webPush = null;
    $webPushFailure = $e;
    $journalService->log(
        'core',
        'vapid_construction_failed',
        'info',
        'Configuration VAPID invalide : notifications push désactivées pour cette requête',
        ['message' => $e->getMessage()]
    );
}
$pushSubscriptionRepo = new PushSubscriptionRepository($pdo, $encryptionService);
$notificationRepo = new NotificationRepository($pdo, $encryptionService);
$notificationPreferenceRepo = new NotificationPreferenceRepository($pdo);
// $notificationService itself is constructed further below, once
// $roleResolver/$scoutYearService exist (dispatch()'s role_min re-check
// needs both) — see that construction's own comment.

// What a request starts and the visitor does not wait for: the sign-in link
// and the « mot de passe oublié » link leave after the answer, so an address
// with an account does not answer later than one without (issue #1267). Run
// by flush() right after the response is sent, near the end of this file.
$afterResponse = new \Core\Http\AfterResponse();
// A safety net for the work it keeps: a client that drops the connection, a
// `exit`, a fatal error before the normal flush() below would otherwise lose a
// sign-in e-mail already promised — silently, nothing journaled. Shutdown
// functions still run in all three cases, and flush() runs the work only once.
register_shutdown_function(static function () use ($afterResponse): void {
    $afterResponse->flush();
});

// Create AuthService
$authService = new AuthService(
    $connection,
    $encryptionService,
    $mailService,
    $emailTemplateRenderer,
    (string) $settingService->get('base_url'),
    (string) $settingService->get('site_name')
);

// Create PasswordResetService ("Mot de passe oublié" flow)
$passwordResetService = new PasswordResetService(
    $connection,
    $encryptionService,
    $mailService,
    $emailTemplateRenderer,
    (string) $settingService->get('base_url'),
    (string) $settingService->get('site_name')
);

$authService->setAfterResponse($afterResponse);
$passwordResetService->setAfterResponse($afterResponse);

// Create generic short-URL service (Core\Url) and A4 poster PDF service
// (Core\Pdf) — not module-specific, see schema/core.sql's short_urls table
// doc comment.
$shortUrlRepository = new ShortUrlRepository($pdo, $encryptionService);
$shortUrlService = new ShortUrlService($shortUrlRepository);
$posterPdfService = new PosterPdfService();

// Create cookie consent service
$cookieConsentService = new CookieConsentService();

// Free-text pages a superadmin has added to a menu (issue #368,
// ARCHITECTURE.md §8.116). Its repository comes first because the
// editable-content service is handed an authorizer built on it: a page's
// body is written at the PAGE's role, not at the role of whichever
// endpoint carries the write (SECURITY.md §3).
$textPageRepository = new \Core\Page\TextPageRepository($pdo);

// Create editable content service
$editableContentRepo = new EditableContentRepository($pdo);
$editableContentService = new EditableContentService(
    $editableContentRepo,
    [new \Core\Page\TextPageContentAuthorizer($textPageRepository)]
);

// ————— The retired RGPD generation modes (chantier RGPD #1672, IT-07) —————
//
// « Par défaut », « Personnalisé » and « Généré par IA » became one
// document: the unit's text when it has one, the living notice otherwise.
// The text moves from `rgpd.text` to its new key — kept byte for byte and
// archived with its honest origin for `custom` and `ai`, emptied for
// `default`, whose old copy was never published — then the mode setting is
// pruned. Read here, once, and passed on: nothing else may name it
// (`Tests\Architecture\PrunedSettingsAreNoLongerDeclaredTest`), and the
// policy in force is decided by one read of one row
// (Core\Privacy\PrivacyPolicyService). Same shape as the blocks above;
// `Tests\Core\Privacy\Policy\GenerationModeRetirementOnMysqlTest` holds the
// move on the production engine.
if ($settingService->get('rgpd_generation_mode_retired') !== '1') {
    $settingService->register(
        'rgpd_generation_mode_retired',
        '0',
        'boolean',
        'Reprise des modes RGPD effectuée',
        'Indique si l\'ancien réglage « Mode de génération RGPD » a été repris dans le document unique.',
        null,
        null,
        null,
        false,
        999
    );
    $legacyRgpdMode = $settingRepo->findByModuleAndKey(null, 'rgpd_generation_mode')['setting_value'] ?? null;
    (new \Core\Privacy\Policy\GenerationModeRetirement(
        $editableContentRepo,
        new \Core\Privacy\Policy\PolicyArchive(
            new \Core\Privacy\Policy\PrivacyPolicyVersionRepository($pdo),
            $journalService
        ),
        $settingRepo
    ))->run(is_string($legacyRgpdMode) ? $legacyRgpdMode : null);
    $settingRepo->deleteCoreSettings(['rgpd_generation_mode']);
    $settingRepo->updateValue(null, 'rgpd_generation_mode_retired', '1');
}

$textPageService = new \Core\Page\TextPageService($textPageRepository, $editableContentRepo);
$sectionRepository = new SectionRepository($pdo);

// Create import-related services
$scoutYearService = new ScoutYearService($pdo);
// The years an ACCESS decision may be taken in — the public year, the
// date-computed year and the staff year, deduplicated and bounded to one
// year of slack. Distinct from $scoutYearResolver on purpose: that one
// answers "which year does this request DISPLAY", honours the session
// preview and may create a year row; this one answers "which years may a
// question about a person be asked in", never sees a preview and never
// writes (ARCHITECTURE.md §4 « Scout year »).
$authorizationYearService = new \Core\ScoutYear\AuthorizationYearService($scoutYearService, $settingService);
$functionRepo = new FunctionRepository($pdo);
$ageBranchRepo = new AgeBranchRepository($pdo);
$importSectionRepo = new ImportSectionRepository($pdo);
$feeCategoryRepo = new FeeCategoryRepository($pdo);
$memberRepo = new MemberRepository($pdo);
$memberYearRepo = new MemberYearRepository($pdo);
$importJournalRepo = new ImportJournalRepository($pdo);
$userAccountRepo = new UserAccountRepository($pdo, $encryptionService);

// The personal signature of an account (Core\Signature, issue #926,
// ARCHITECTURE.md §8.125): kept by its owner alone, erased when the account
// is deactivated — which is why it is built before the service below.
$personalSignatureService = new \Core\Signature\PersonalSignatureService(
    new \Core\Signature\PersonalSignatureRepository($pdo, $encryptionService),
    $journalService,
    $userAccountRepo
);

// Configuration > Comptes superadmin (Core\Security\SuperAdminService):
// granting/withdrawing the flag and deactivating/reactivating an account,
// with the journal entries and the server-side refusals those changes owe.
$superAdminService = new SuperAdminService(
    $userAccountRepo,
    $journalService,
    $personalSignatureService,
    new SuperAdminMailer(
        $mailService,
        $emailTemplateRenderer,
        (string) $settingService->get('site_name'),
        (string) $settingService->get('base_url')
    ),
    $pushSubscriptionRepo
);
// Single-implementation CORE hooks (§7.4) register here, before their
// consumers are constructed. Modules register their implementations far
// below; consumers resolve them at use time, so construction order does
// not decide whether an optional capability is available.
// Multi-contributor hooks keep their dedicated registries: menus,
// RGPD sub-processors and Desk-import listeners.
$moduleHooks = new \Core\Module\HookRegistry();

// Standard function roles and optional lead flags are initialized on first
// encounter. The journal records only mappings still requiring a decision.
$mappingResolver = new MappingResolver(
    $functionRepo,
    $ageBranchRepo,
    $importSectionRepo,
    $feeCategoryRepo,
    $journalService,
    $moduleHooks
);
$csvParser = new DeskCsvParser($journalService);

// What this installation currently fails to recognise in its Desk data —
// read by Correspondances Desk, by the support package, and by nothing
// that writes (issue #356).
$deskMappingGapService = new \Core\Import\DeskMappingGapService($pdo, $scoutYearService);
$unitStaffSectionService = new UnitStaffSectionService(new \Core\Member\Repository\UnitStaffSectionRepository($pdo));
$sectionMembershipRepository = new \Core\Member\SectionMembershipRepository($pdo);
$sectionMembershipService = new \Core\Member\SectionMembershipService($sectionMembershipRepository, $scoutYearService);

// One-time seed for installs where member_section_periods was added after
// member/function data already existed — see SectionMembershipService::
// backfillFromFunctions()'s own docblock. Without this, the member page's
// "Documents de section" box stays empty for every existing member until
// their section changes on a future Desk import.
if ($settingService->get('member_section_periods_backfilled') !== '1') {
    $settingService->register(
        'member_section_periods_backfilled',
        '0',
        'boolean',
        'Historique de sections reconstitué',
        'Indique si l\'historique d\'appartenance aux sections a été reconstitué depuis les fonctions existantes.',
        null,
        null,
        null,
        false,
        999
    );

    $sectionMembershipService->backfillFromFunctions();

    $settingRepo->updateValue(null, 'member_section_periods_backfilled', '1');
    $settingService->clearCache();
}

$sectionDocumentRepository = new \Core\Member\SectionDocumentRepository($pdo);
// Multi-email support per member (Core\Member\MemberEmailService) — built
// before $roleResolver so login-by-email resolution can also match a
// currently-valid secondary address (see RoleResolver's own docblock).
$memberEmailRepository = new \Core\Member\MemberEmailRepository($pdo, $encryptionService);
$staleDeskEmailCleanup = new \Core\Member\StaleDeskEmailCleanup($memberEmailRepository, $authorizationYearService);
// One-time cleanup (issue #1100): the status rows a mailing wrote for a
// member's Desk address used to survive a change of that address, and they
// made the former address a login of its own. No lookup reads them any
// more; this deletes the ones every installation already holds, which
// otherwise would wait for its next Desk import. Same shape as
// member_section_periods_backfilled.
if ($settingService->get('stale_desk_email_rows_deleted') !== '1') {
    $settingService->register(
        'stale_desk_email_rows_deleted',
        '0',
        'boolean',
        'Anciennes adresses Desk nettoyées',
        'Indique si les lignes d\'état laissées par d\'anciennes adresses Desk ont été supprimées.',
        null,
        null,
        null,
        false,
        999
    );

    $staleDeskEmailCleanup->run(new \DateTimeImmutable());

    $settingRepo->updateValue(null, 'stale_desk_email_rows_deleted', '1');
    $settingService->clearCache();
}

// "Which logins can read a notification addressed to this member?" — the
// Desk address plus every confirmed secondary one, resolved in one place
// so a module can never answer it differently (Core\Member\
// MemberAccountResolver).
$memberAccountResolver = new \Core\Member\MemberAccountResolver(
    $memberYearRepo,
    $memberEmailRepository,
    $userAccountRepo
);
$roleResolver = new RoleResolver($memberYearRepo, $encryptionService, $pdo, $memberEmailRepository);

// Notification centre (Lot 2) — built here, not alongside $webPush/
// $pushSubscriptionRepo above, because dispatch()'s role_min re-check
// needs $roleResolver and $scoutYearService, both only available from
// this point on.
$notificationService = new NotificationService(
    $notificationRepo,
    $pushSubscriptionRepo,
    $notificationPreferenceRepo,
    $webPush,
    $settingService,
    $journalService,
    $schedulerService,
    $userAccountRepo,
    $roleResolver,
    $scoutYearService,
    $authorizationYearService,
    // How an operational alert reaches an absent administrator while the
    // scheduler that would have sent its e-mail is the thing being
    // reported dead (issue #296). Builds nothing until a message is
    // actually rendered, so an ordinary request pays for one object.
    new \Core\Notification\NotificationMailerFactory($mailService, $pdo, $settingService, $journalService)
);
// Why there is no push client, when there is none — the cron pass that finds it
// missing names it in the journal (issue #1496); this entry point keeps the same
// answer so an immediate delivery raised on a page view says the same thing.
if ($webPushFailure !== null) {
    $notificationService->setPushClientFailure($webPushFailure);
}

// The one session-aware temporary-member resolver (ARCHITECTURE.md §8.42).
// Constructed here, in the composition root, because it is the only place
// with a session to read: MemberService itself never touches $_SESSION.
$temporaryMemberProvider = new \Core\Member\SessionTemporaryMemberProvider();
$memberService = new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $encryptionService),
    $temporaryMemberProvider,
    $memberEmailRepository
);
$memberYearService = new MemberYearService();
$memberSearchService = new MemberSearchService(
    new MemberSearchRepository($connection, $encryptionService),
    $scoutYearService
);
// "Won't be back next scout year" marking (ARCHITECTURE.md §8) — a plain
// fact about a member_year, not inscriptions-specific, so it lives here at
// core level even though the registration module's own "Départs" page
// (below, once that module's block is reached) was its first consumer;
// Core\Http\Controller\MemberController's "/members/{id}/departure" AJAX
// endpoint (admin member-search page) is the other, always-available one.
$departureService = new \Core\Member\DepartureService(
    new \Core\Member\DepartureRepository($pdo, $encryptionService),
    $journalService
);
// Badges — transversal roles assignable to chiefs (Core\Badge). Global
// concept configured once (Édition du site), assignment scoped per
// member_year (Staffs page), displayed on the trombinoscope.
$badgeRepository = new BadgeRepository($pdo);
$memberBadgeRepository = new MemberBadgeRepository($pdo);

$sectionService = new SectionService(
    new \Core\Member\Repository\SectionRepository($connection),
    new MemberProfileRepository($connection, $encryptionService, $memberBadgeRepository)
);
$badgeService = new BadgeService($badgeRepository, $memberBadgeRepository, $sectionService, $moduleHooks);

// "Which sections is this account an animateur of" (ARCHITECTURE.md
// §8.33) — a core service, built once here and shared by every consumer
// (the Staffs page and its documents, the registration module's Départs
// page). Never a second instance: each construction is another chance to
// pass a different set of dependencies (one built without
// $memberEmailRepository silently staffs fewer sections), and this
// question must have exactly one answer site-wide.
$sectionStaffAuthorizationService = new \Core\Member\SectionStaffAuthorizationService(
    new \Core\Member\Repository\StaffedSectionRepository($connection, $encryptionService, $memberEmailRepository),
    $sectionService
);

// Member page (Espace membres) "Documents privés" storage — see
// Core\Member\MemberDocumentService.
$memberDocumentRepository = new \Core\Member\MemberDocumentRepository($pdo);
$memberDocumentService = new \Core\Member\MemberDocumentService($memberDocumentRepository);

// Scout year resolution (public / staff / session-preview priority)
$scoutYearResolver = new ScoutYearResolver($scoutYearService, $settingService, $memberYearRepo);

// Member page "Adresses email" — multi-email support per member (Core\
// Member\MemberEmailService). $memberEmailRepository was already built
// above, before $roleResolver.
// The shared handle is filled by the optional mass_mail block below (§7.5/7.6).
$addressReactivationRegistry = new \Core\Member\AddressReactivationRegistry();
$emailAddressReactivation = new \Core\Member\EmailAddressReactivationService(
    $memberEmailRepository,
    $journalService,
    $addressReactivationRegistry
);
$memberEmailService = new \Core\Member\MemberEmailService(
    $memberEmailRepository,
    $mailService,
    $emailTemplateRenderer,
    $journalService,
    $sectionService,
    $memberService,
    $scoutYearService,
    (string) $settingService->get('base_url'),
    (string) ($settingService->get('site_name') ?: 'Unité scoute'),
    new \Core\Member\EmailDomainValidator(),
    // Bounce state (roadmap IT-05). Wired unconditionally, and NOT inside
    // the `inbound_mail` branch: the table is core, and what this reads it
    // for — « cette adresse est-elle suspendue » — must answer correctly
    // on every installation. What FILLS the table is the module's
    // consumer, so without the module nothing ever bounces and every
    // answer here is « non », which is true rather than degraded.
    new \Core\Mail\Feedback\Bounce\BounceService(
        new \Core\Mail\Feedback\Bounce\BounceStateRepository($pdo, $encryptionService),
        $journalService
    ),
    $emailAddressReactivation,
    $scoutYearResolver,
    new \Core\Security\AccountActionLog($pdo)
);

$scoutYearAdminService = new ScoutYearAdminService($settingService, $importJournalRepo);

// "Membres par section" (core, role_min intendant) — read-only roster of
// every section's animateurs/intendants/animés, with a generic
// year-over-year movement classification (Core\Member\Movement, reusable
// beyond this one page) and an exhaustive, role-gated Excel export
// (Core\Member\Export, also reusable beyond this one page).
$memberMovementRepository = new \Core\Member\Movement\MemberMovementRepository($pdo);
$memberMovementClassifier = new \Core\Member\Movement\MemberMovementClassifierService(
    $memberMovementRepository,
    $scoutYearService
);
$sectionRosterRepository = new \Core\Member\SectionRosterRepository($pdo, $encryptionService);
$sectionRosterService = new \Core\Member\SectionRosterService(
    $sectionRosterRepository,
    $memberEmailRepository,
    $memberMovementClassifier,
    new \Core\Member\Repository\MemberSectionTotemRepository($pdo, $encryptionService),
    // The responsable first in each section's animateurs (issue #1336),
    // from the trombinoscope module once it has registered its hook below.
    $moduleHooks
);
$memberExportRowBuilder = new \Core\Member\Export\MemberExportRowBuilder(
    $sectionRosterRepository,
    $sectionService,
    $scoutYearService,
    $memberEmailRepository,
    $memberMovementClassifier
);
$memberExportService = new \Core\Member\Export\MemberExportService();

// Create file services
$storagePath = dirname(__DIR__) . '/storage';
$fileRepository = new FileRepository($pdo);
// Every address /files/… is built from the file's opaque public id
// (Core\File\FilePublicIds, issue #1109); file_url() resolves it here.
\Core\File\FilePublicIds::useRepository($fileRepository);
// Files that predate the column get theirs from a task, a slice per cron
// pass (Core\File\Task\BackfillFilePublicIdsHandler) — never inline on a
// request. Seeded once here; the handler sets the flag when none is left,
// which keeps this to a settings-cache read on every later request.
if ($settingService->get(\Core\File\Task\BackfillFilePublicIdsHandler::DONE_FLAG) !== '1') {
    $settingService->register(
        \Core\File\Task\BackfillFilePublicIdsHandler::DONE_FLAG,
        '0',
        'boolean',
        'Identifiants opaques des fichiers attribués',
        'Indicateur interne : chaque fichier existant a reçu son identifiant opaque.',
        null,
        null,
        null,
        false,
        999
    );
    $schedulerService->seed(
        'core',
        \Core\File\Task\BackfillFilePublicIdsHandler::TASK_KEY,
        \Core\File\Task\BackfillFilePublicIdsHandler::REFERENCE,
        new DateTimeImmutable()
    );
}
// The shared "attached document" invariant (Core\File\AttachedFileRemover):
// row first, bytes second, bytes only when the module owns them and nobody
// else points at them. Camps and Locations both use this one instance.
$attachedFileRemover = new \Core\File\AttachedFileRemover($fileRepository, $storagePath);
$diskBudget = new \Core\Storage\DiskBudget($storagePath, $settingService);

// Declared destinations for bytes (Core\Storage\Location). In core and
// built here rather than inside the gallery's block, because the gallery
// is only the first consumer: the backups reach for these too, and core
// cannot depend on a module.
//
// The consumer registry is created empty and filled by each module's own
// block further down — the mutable-registry shape of ARCHITECTURE.md §7.6,
// for the same reason: this script is straight-line, and the service that
// asks « is anybody standing on this location? » is built before the
// modules that answer.
$storageLocationRepository = new \Core\Storage\Location\StorageLocationRepository($pdo, $encryptionService);
$storageLocationConsumers = new \Core\Storage\Location\StorageLocationConsumerRegistry();
$storageProtectionRepository = new \Core\Storage\Location\Protection\StorageProtectionRepository($pdo);
// **The one consumer that is not a module's**, so it is registered here
// and unconditionally rather than in a block further down: a safety copy
// is part of the storage subsystem itself and exists whatever is enabled.
// Without it, deleting a location somebody's copy is written to reaches
// the `RESTRICT` foreign key and surfaces a PDOException — a 500 in front
// of an administrator, which is the exact thing this registry exists to
// replace with a French refusal naming « Copies de secours ».
$storageLocationConsumers->register(
    new \Core\Storage\Location\Protection\StorageProtectionConsumer(
        $storageProtectionRepository,
        $storageLocationRepository
    )
);
$storageBackendFactory = new \Core\Storage\Location\Backend\StorageBackendFactory(
    $storageLocationRepository,
    $storagePath
);
$storageLocationService = new \Core\Storage\Location\StorageLocationService(
    $storageLocationRepository,
    $storageBackendFactory,
    $storageLocationConsumers
);
// Which filesystems this site really writes to, and which one carries
// which write. Groups the declared directories by their device: three
// directories on one disk are one volume, not three.
$volumeInventory = new \Core\Storage\Volume\VolumeInventory(
    $storagePath,
    $settingService,
    $storageLocationService,
    $storageBackendFactory
);
// **The second consumer that is not a module's** (IT-05). The off-site
// backup is core — D1 puts backups there and they cannot depend on a
// module — so it registers here and unconditionally, beside the safety
// copy and for the same reason: without it, an administrator tidying up
// the Stockage page would delete the destination their unit's only
// off-site archives go to, be told nothing, and find out on the night the
// server was gone.
$remoteBackupDestination = new \Core\Maintenance\Remote\RemoteBackupDestination(
    $settingService,
    $storageLocationRepository,
    $storageBackendFactory
);
$storageLocationConsumers->register(
    new \Core\Maintenance\Remote\RemoteBackupConsumer($remoteBackupDestination)
);
$operationalRequestChecks = new \Core\Alert\RequestBoundChecks($storagePath);
$encryptedFileStorageService = new \Core\File\EncryptedFileStorageService(
    $fileRepository,
    $encryptionService,
    $storagePath
);
// The documents that may carry personal data — a camp's, a booking's, a
// mailing's attachments, a received mail's — are stored encrypted at rest
// through it (issue #1733); a photo stays in clear.
$uploadHandler = new UploadHandler($fileRepository, $storagePath, $diskBudget, $encryptedFileStorageService);
// « Que contient ce fichier ? », posée une fois — the two writers store
// two shapes (UploadHandler plain, EncryptedFileStorageService a GCM
// blob) and a reader that picks one and assumes gets silence when it
// guesses wrong (Core\File\StoredFileReader).
$storedFileReader = new \Core\File\StoredFileReader($fileRepository, $encryptedFileStorageService, $storagePath);

// The documents the installed application puts aside (issue #502): its
// two routes serve them (HeldDocumentController, registered beside
// FileController), and the response tail is where a file answer becomes a
// viewer page.
$heldDocumentService = new \Core\File\Held\HeldDocumentService(
    new \Core\File\Held\HeldDocumentRepository($pdo),
    $encryptedFileStorageService,
    $fileRepository,
    $journalService
);

// The Desk import, its roster-replacement barrier and its retention.
// Built here rather than beside the other import repositories above
// because it needs two things that only exist from this point on:
// $scoutYearResolver, so the barrier knows which scout year the site
// actually resolves access against (an import into a year prepared in
// advance takes nobody's access away), and $encryptedFileStorageService,
// which is how the consumed CSV is kept.
$rosterSnapshotRepository = new \Core\Import\RosterSnapshotRepository($pdo);
$importDiffCalculator = new \Core\Import\ImportDiffCalculator($rosterSnapshotRepository);
$duplicateMemberRepository = new \Core\Member\Duplicate\DuplicateMemberRepository($pdo, $encryptionService);
$duplicateMemberDetector = new \Core\Member\Duplicate\DuplicateMemberDetector(
    $duplicateMemberRepository
);
// Member-merge listeners (Core\Member\Duplicate\MemberMergeListener,
// ARCHITECTURE.md §8.80, issue #1462) — a module bringing its own rows
// along when two identities are merged. Built empty here, filled by each
// module's enabled block below, read when a merge runs: the same shape as
// $deskImportListeners.
$memberMergeListeners = new \Core\Member\Duplicate\MemberMergeListenerRegistry();
$memberMergeRepository = new \Core\Member\Duplicate\MemberMergeRepository(
    $pdo,
    $duplicateMemberRepository,
    $memberMergeListeners
);
$memberMergeService = new \Core\Member\Duplicate\MemberMergeService(
    $memberMergeRepository,
    $duplicateMemberRepository,
    $journalService
);
// How a module block registers its listener: into the registry, and over
// every merge already done whenever there is one it has not seen
// (Core\Member\Duplicate\MemberMergeListenerRegistrar, issue #1462).
$registerMemberMergeListener = (new \Core\Member\Duplicate\MemberMergeListenerRegistrar(
    $memberMergeListeners,
    $memberMergeRepository,
    $settingService,
    $journalService
))->register(...);
// One-time repair (issue #1462): the chef d'unité's notes were not part
// of a merge until now, so a note written on an identity merged before
// stayed on it, read by nobody. Same shape as
// member_section_periods_backfilled.
if ($settingService->get('merged_member_notes_repointed') !== '1') {
    $settingService->register(
        'merged_member_notes_repointed',
        '0',
        'boolean',
        'Notes des fiches fusionnées rattachées',
        'Indique si les notes restées sur des fiches déjà fusionnées ont été rattachées à la fiche conservée.',
        null,
        null,
        null,
        false,
        999
    );

    $repointedNotes = $memberMergeRepository->repointNotesOfMergedMembers();
    if ($repointedNotes > 0) {
        $journalService->log(
            'core',
            'merged_member_notes_repointed',
            'info',
            'Notes de fiches déjà fusionnées rattachées à la fiche conservée : ' . $repointedNotes,
            ['count' => $repointedNotes]
        );
    }

    $settingRepo->updateValue(null, 'merged_member_notes_repointed', '1');
    $settingService->clearCache();
}
$rosterReplacementGuard = new \Core\Import\RosterReplacementGuard(
    new \Core\Import\RosterComparisonRepository($pdo),
    $scoutYearResolver
);
// Desk-import listeners (Core\Import\DeskImportListener, ARCHITECTURE.md
// §7.4) — a module reconciling its own references to members.id at the
// end of an import. A mutable registry (§7.6 shape) built empty here:
// each module block registers its listener from its own `$isEnabled(...)`
// block far below, and the service reads the registry at import time, so
// this single construction serves every ImportController registration in
// the file. (It used to be an array, which forced a second, early rental
// block before this line and a conditional rebuild of the service.)
$deskImportListeners = new \Core\Import\DeskImportListenerRegistry();
// Core's own listener, registered here rather than in a module block:
// a Trésorier badge whose holder stopped animating a section grants
// nothing from that import on, and nobody reports a permission that
// used to work (issue #222). It writes at most one journal line.
$deskImportListeners->register(
    new \Core\Badge\TreasurerBadgeDeskImportListener($badgeService, $journalService)
);
// Which scout years a Desk import may target today — one instance, handed
// to the service that enforces it and to the controller that renders it,
// so the page never offers a year the POST would refuse. The web path is
// always the site policy: DeskImportYearPolicy::unrestricted() belongs to
// the reference-dataset replay and the tests, and nothing here can ask
// for it.
$deskImportYearPolicy = \Core\Import\DeskImportYearPolicy::forSite(
    $scoutYearResolver,
    $scoutYearService,
    $settingService
);
$importService = new DeskImportService(
    $pdo,
    $encryptionService,
    $csvParser,
    $mappingResolver,
    $memberRepo,
    $memberYearRepo,
    $importJournalRepo,
    $userAccountRepo,
    $unitStaffSectionService,
    $sectionMembershipService,
    $rosterReplacementGuard,
    $journalService,
    $rosterSnapshotRepository,
    $encryptedFileStorageService,
    $importDiffCalculator,
    $scoutYearService,
    $deskImportYearPolicy,
    $duplicateMemberDetector,
    $deskImportListeners,
    $staleDeskEmailCleanup
);
$importReportPresenter = new \Core\Import\ImportReportPresenter(
    new \Core\Import\ImportReportRepository($pdo, $encryptionService)
);
$importRetentionService = new \Core\Import\ImportRetentionService(
    $pdo,
    $importJournalRepo,
    $rosterSnapshotRepository,
    $fileRepository,
    $scoutYearService,
    $settingService,
    $journalService,
    $storagePath
);

// Image variant pipeline (thumb/md derivatives of the core photo contexts
// — member_photo, section_photo, editable_image, age_branch_logo). Siblings
// of the stored original on disk, no `files` row of their own — see
// Core\Photo\ImageVariantService's own docblock.
$imageVariantService = new ImageVariantService($fileRepository, new ImageVariantProcessor(), $storagePath);
$sectionDocumentService = new \Core\Member\SectionDocumentService(
    $sectionDocumentRepository,
    $sectionMembershipRepository,
    $encryptedFileStorageService,
    $fileRepository,
    $sectionService,
    $scoutYearService,
    $journalService,
    $schedulerService,
    $settingService
);

// Unit logo (favicon, PWA icons, footer logo — originally Lot 1's PWA-only
// icon set, widened later) — override storage lives under
// storage/core/logo/, deliberately outside the files table (see
// Core\Photo\UnitLogoService's own docblock); the shipped defaults ship
// under public/assets/img/pwa/ (kept at its original path — still exactly
// what it says, the defaults used before/absent any upload).
$unitLogoService = new \Core\Photo\UnitLogoService(
    new \Core\Photo\UnitLogoProcessor(),
    $settingService,
    $storagePath . '/core/logo',
    dirname(__DIR__) . '/public/assets/img/pwa'
);
$twig->addGlobal('pwa_icon_version', $unitLogoService->currentVersion());
$twig->addGlobal('unit_logo_available', $unitLogoService->resolveIconContent('64') !== null);

// Create backup service (Configuration > Maintenance)
$backupRepository = new BackupRepository($pdo);
// One-time reprise: every file a backup owns was registered at `admin`
// before issue #619 moved maintenance to `superadmin`, and /files/{id}
// checks the file's own floor — so an archive taken earlier would stay
// downloadable by a chef d'unité whom every maintenance page now turns
// away. Same shape as member_section_periods_backfilled.
if ($settingService->get('backup_files_superadmin') !== '1') {
    $settingService->register(
        'backup_files_superadmin',
        '0',
        'boolean',
        'Sauvegardes réservées aux superadministrateurs',
        'Indique si les fichiers des sauvegardes existantes ont été réservés aux superadministrateurs.',
        null,
        null,
        null,
        false,
        999
    );

    $backupRepository->raiseFileFloor();

    $settingRepo->updateValue(null, 'backup_files_superadmin', '1');
    $settingService->clearCache();
}
// One service for the whole request, because two of them would be two
// answers to « what is worth warning about this relation » — and since
// IT-05 one of those answers depends on where the off-site backup writes.
$storageProtectionService = new \Core\Storage\Location\Protection\StorageProtectionService(
    $storageProtectionRepository,
    $storageLocationRepository,
    $backupRepository,
    $remoteBackupDestination
);
$backupService = new BackupService(
    $connection,
    $storagePath,
    dirname($storagePath),
    $diskBudget,
    \Core\Storage\Location\DeclaredStorageDirectories::fromDatabase($pdo, $encryptionService, $storagePath)
);
$updateHistoryRepository = new \Core\Maintenance\UpdateHistoryRepository($pdo);

// Core "photo per person per year" component (ARCHITECTURE.md §8) — see
// Core\Photo\MemberPhotoService.
$memberPhotoService = new MemberPhotoService(new MemberPhotoRepository($pdo));

// The other half of the same idea, for the other half of this codebase's
// identity model: the photo of an identified LOGIN, set from "Mon
// compte". Not scout-year-scoped — a login is a person, not a membership
// (Core\Photo\AccountPhotoService). Given the file repository and the
// storage path so replacing a photo deletes the one it replaces.
$accountPhotoService = new AccountPhotoService(
    new AccountPhotoRepository($pdo),
    $fileRepository,
    $storagePath
);

// One-time stamp (issue #1108): every person photo linked before its file
// carried an owner. Until this runs, those originals stay readable at their
// role_min alone, exactly as before — the checker only judges files that
// carry its owner type. Same shape as member_section_periods_backfilled.
if ($settingService->get('person_photo_owners_backfilled') !== '1') {
    $settingService->register(
        'person_photo_owners_backfilled',
        '0',
        'boolean',
        'Propriétaires des photos de personnes renseignés',
        'Indique si les photos de membres et de comptes existantes ont reçu leur propriétaire.',
        null,
        null,
        null,
        false,
        999
    );

    (new MemberPhotoRepository($pdo))->backfillFileOwnership();
    (new AccountPhotoRepository($pdo))->backfillFileOwnership();

    $settingRepo->updateValue(null, 'person_photo_owners_backfilled', '1');
    $settingService->clearCache();
}

// Same "one per year, fall back to the most recent earlier one" component
// as above, keyed by section instead of member — the Staffs page's group
// photo of a section's chiefs. See Core\Photo\SectionPhotoService.
$sectionPhotoRepository = new SectionPhotoRepository($pdo);
$sectionPhotoService = new SectionPhotoService($sectionPhotoRepository);
$sectionPhotoProcessor = new SectionPhotoProcessor();

// Generic, reusable-anywhere "editable image" landscape crop (home page
// hero, and any future editable_image() use) — see Core\Photo\
// LandscapeImageProcessor for the ratio/width rationale.
$landscapeImageProcessor = new LandscapeImageProcessor();

// Role labels in French
$roleLabelMap = [
    'public' => 'Public',
    'identified' => 'Animé',
    'intendant' => 'Intendant',
    'chief' => 'Chef',
    'admin' => 'Chef d\'Unité',
    'superadmin' => 'Administrateur',
];

// Re-check an existing session against current data BEFORE anything reads
// the role from it (Core\Security\SessionRevalidator): a password change
// revokes sessions issued earlier, and the effective role is re-resolved so
// a demotion doesn't wait out the 30-day session cookie. Judged on the same
// year SET AuthController::resolveRole() granted the role on — the door and
// every later request must agree, or an animateur of the year being
// prepared is signed in and thrown out on their first click. Unlike
// $effectiveScoutYear below, the set does not depend on the role we are
// about to validate, and it never honours a preview.
$sessionGeneration = new \Core\Security\SessionGeneration($settingService);
$sessionRevalidator = new \Core\Security\SessionRevalidator($userAccountRepo, $roleResolver, $sessionGeneration);
$sessionRevalidator->setJournalService($journalService);
// In the installed application, a session that survives is lengthened to 90
// days after its last use (issue #2261, D17); the cookie saying so is the
// client's own, so it lengthens a session already held and opens none.
$sessionRevalidator->revalidate(
    static fn(): \Core\ScoutYear\AuthorizationYears => $authorizationYearService->resolve(),
    \Core\File\Held\InstalledAppFileInterceptor::isInstalledApp($_COOKIE)
);

// A temporary member lasts one hour (ARCHITECTURE.md §8.42, issue #2021):
// ended here, before anything reads the session's linked members.
if ((new \Core\Member\TemporaryMemberExitJournal($journalService))->endIfExpired(AuthSession::getUserAccountId())) {
    \Core\Http\FlashMessage::set(
        'warning',
        'Le mode « membre temporaire » a pris fin après une heure. Vous n\'agissez plus au nom de ce membre.'
    );
}

// Who may be SERVED the staff year: whoever reaches `intendant` resolved in
// that year itself, rather than by their role in general. Wired here because
// this is the only layer that knows which account is signed in —
// ScoutYearResolver never touches the session and holds no email.
//
// The two halves this fixes are one defect. An animateur who is a chief of
// the year that is ending used to be dragged into the year being prepared,
// where they have neither section nor animés; and the animateur recruited
// FOR the year being prepared could never be shown it, because seeing the
// staff year required already being staff, and one was only staff by the
// public year. Asking the question inside the target year gives each of
// them the one year where they really have a section, which is what lets
// every downstream check keep asking in a single year, unchanged.
//
// Deliberately NOT the authorization year set: that set answers "may this
// person come in, and as what", a question about a person. This one is
// about one specific year.
// The address is read on every call rather than captured once: a login
// request is anonymous when the front controller resolves the effective
// year and identified by the time its controller does, and
// Core\ScoutYear\StaffYearEligibility keys its cache on both halves for
// exactly that reason.
$staffYearEligibility = new \Core\ScoutYear\StaffYearEligibility($roleResolver);
$scoutYearResolver->setStaffYearEligibility(
    static fn(int $staffYearId): bool => $staffYearEligibility->isEligible(AuthSession::getEmail(), $staffYearId)
);

// Set Twig globals for auth state (after session is started)
$currentRole = AuthSession::getRole();
$twig->addGlobal('is_authenticated', AuthSession::isAuthenticated());
$twig->addGlobal('current_user_email', AuthSession::getEmail());
$twig->addGlobal('current_user_role', $currentRole);

// Resolve the scout year in effect for this request (may be a preview/staff override).
$effectiveScoutYear = $scoutYearResolver->getEffectiveYear(
    ScoutYearSession::getPreviewId(),
    Role::fromString($currentRole)
);

// The signed-in account, read once: its profile gives the name the navigation
// writes beside the photo, and its name gives the avatar's initials (issue
// #1360). Never the members linked to its e-mail address — those are other
// people, and the photo beside the name is the account's own.
$currentAccountForAvatar = AuthSession::isAuthenticated()
    ? $userAccountRepo->findById((int) AuthSession::getUserAccountId())
    : null;
$displayName = NavigationIdentity::displayName($currentAccountForAvatar, AuthSession::getEmail() ?? '');
$memberCount = 0;
$linkedMembers = [];
$temporaryMemberName = null;
$temporaryMemberUntil = null;
if (AuthSession::isAuthenticated()) {
    $linkedMembers = $memberService->getLinkedMembers(
        AuthSession::getEmail(),
        $effectiveScoutYear->id
    );
    $memberCount = count($linkedMembers);

    // A temporary member (ARCHITECTURE.md §8.42) is named in the banner right
    // below the nav, "Vous agissez au nom de …", and nowhere else: the
    // navigation says who is logged in, the banner says on whose behalf they
    // act, and neither replaces the other (issue #1360).
    $temporaryMemberYearId = $temporaryMemberProvider->resolveMemberYearId(AuthSession::getEmail() ?? '');
    foreach ($linkedMembers as $member) {
        if ($member->memberYearId === $temporaryMemberYearId) {
            $temporaryMemberName = $member->getDisplayName();
            $expiresAt = \Core\Member\TemporaryMemberSession::expiresAt();
            $temporaryMemberUntil = $expiresAt === null ? null : date('H:i', $expiresAt);
            break;
        }
    }
}

// The members this session is linked to FOR ACCESS DECISIONS (issue #1124):
// in the authorization year, never the previewed one. A preview is chosen
// by the very person it would authorise and accepts any year that ever
// existed — whoever was a child's Desk address in 2022-2023 would be its
// "parent" again, private documents included, by previewing that year.
// $linkedMembers above stays the displayed year's: the header name and the
// Espace membres menu follow what the page shows. Without a preview the two
// years are one and nothing is read twice.
$authorizationScoutYear = $scoutYearResolver->getAuthorizationYear();
$authorizationLinkedMembers = $authorizationScoutYear->id === $effectiveScoutYear->id
    ? $linkedMembers
    : (AuthSession::isAuthenticated()
        ? $memberService->getLinkedMembers(AuthSession::getEmail(), $authorizationScoutYear->id)
        : []);

// Built here (not earlier, alongside $fileRepository) because the
// owner-scoping check (Core\File\FileAccessGuard) needs $linkedMembers,
// which isn't resolved until this point — see the class docblock for why
// there's deliberately no chief/admin bypass on that check.
$sectionDocumentOwnershipChecker = new \Core\Member\SectionDocumentOwnershipChecker(
    $sectionDocumentRepository,
    $sectionMembershipRepository,
    $scoutYearService,
    $settingService
);

// The registry FileAccessGuard consults for a file carrying owner_type.
// Core's own checker is registered here, where its dependencies (and
// $linkedMembers) exist; a module contributes its own by appending to
// this array from inside its own getEnabledModuleIds() block further down
// (ARCHITECTURE.md §7.4). The guard itself is therefore NOT built here —
// it is immutable by design, so its registry has to be complete first,
// and module blocks only run after loadEnabledModules(). See where
// FileController is wired, at the end of this file.
// A person's photo (issue #1108): its reduced renditions at role_min, its
// original to the person, their linked parents (the account holder, for an
// account photo) and chief+. Core's own, so no module can leave it unwired.
$fileOwnershipCheckers = [
    $sectionDocumentOwnershipChecker,
    new \Core\Import\DeskImportFileOwnershipChecker(),
    \Core\Photo\PersonPhotoOwnershipChecker::forMemberPhotos(),
    \Core\Photo\PersonPhotoOwnershipChecker::forAccountPhotos(AuthSession::getUserAccountId()),
];

// The registry Core\Attention\AttentionService consults for the
// attention-points page — same shape and same reason as
// $fileOwnershipCheckers above: core seeds its own contributor here, a
// module appends its own from inside its getEnabledModuleIds() block
// further down (ARCHITECTURE.md §7.4), and the service itself is built
// only once every module block has run. Unlike the Desk-import listener,
// these run at DISPLAY time and their exceptions are caught: a module
// that is wrong about the unit must never break a page.
$attentionProviders = [
    new \Core\Attention\CoreAttentionProvider(new \Core\Attention\CoreAttentionRepository($pdo)),
    // What the site itself is missing — public year, Desk import, postal
    // address (issue #718 § C): no module needed for any of them.
    new \Core\Attention\SiteAttentionProvider($scoutYearResolver, $importJournalRepo, $settingService),
    // Backups and updates left switched off before anything has failed
    // (issue #718 § C points 11, 12 and 14).
    new \Core\Maintenance\MaintenanceAttentionProvider(
        $settingService,
        $remoteBackupDestination,
        dirname($storagePath)
    ),
    // Each storage location: last check failed, or a Google Drive grant
    // that ends or whose end nobody knows (issue #718 § C point 10) —
    // and a safety copy left on the site's own server (point 11), and a
    // local folder the web server serves directly (#1129).
    new \Core\Storage\Location\StorageAttentionProvider(
        $storageLocationRepository,
        null,
        $storageProtectionRepository,
        \Core\Storage\Location\WebServedArea::of(
            dirname(__DIR__),
            __DIR__,
            is_string($_SERVER['DOCUMENT_ROOT'] ?? null) ? $_SERVER['DOCUMENT_ROOT'] : null
        )
    ),
    // Every operational alert currently triggered (Core\Alert, §8.99).
    // Reads rows, computes nothing: the same check that notified wrote
    // them, and the state machine is the only place a threshold is ever
    // compared.
    new \Core\Alert\OperationalAttentionProvider(
        new \Core\Alert\OperationalAlertRepository($pdo),
        \Core\Alert\AlertSurfaces::labels(),
        \Core\Alert\AlertSurfaces::destinations(),
        // The page is role_min: admin; the host security readings are for
        // superadmins only (issue #1358).
        \Core\Alert\AlertSurfaces::superadminOnlyKeys(),
        // …and the web server's rules are shown to superadmins only (#2104).
        \Core\Alert\AlertSurfaces::superadminReadingKeys()
    ),
    // A type that must leave the site — the operational alerts — that no
    // active account receives by any channel any more (issue #1579): the
    // alert would trip and reach nobody, and nothing else would say so.
    new \Core\Notification\NotificationReachAttentionProvider($notificationService),
    new \Core\Member\Duplicate\DuplicateAttentionProvider(
        new \Core\Member\Duplicate\DuplicateMemberRepository($pdo, $encryptionService)
    ),
    // Members the site has stopped writing to after repeated bounces
    // (issue #1920): the member page says it too, once somebody opens it.
    new \Core\Mail\Feedback\Bounce\SuspendedAddressAttentionProvider(
        new \Core\Mail\Feedback\Bounce\BounceStateRepository($pdo, $encryptionService),
        $memberService
    ),
    // Sign-in and « mot de passe oublié » e-mails that failed to leave in the
    // last day (issue #1267): the visitor is told nothing, by design, so the
    // administrators have to be.
    new \Core\Security\LoginMailAttentionProvider(new \Core\Journal\JournalRepository($pdo)),
    // A test sandbox armed but no longer acting, which holds real sending
    // shut until a superadmin decides (issue #1469). Core's, because the
    // usual cause is the test_tools module not loading at all.
    new \Core\Security\SandboxLossAttentionProvider($sandboxLossState),
    // A restore interrupted half way whose rollback failed (issue #2139):
    // the one way back, the safety copy, is listed nowhere else.
    new \Core\Maintenance\Restore\InterruptedRestoreAttentionProvider(dirname(__DIR__) . '/storage'),
    // Former members past the retention duration while nobody confirmed
    // the purge's first pass (RGPD chantier, IT-04).
    new \Core\Privacy\Retention\RetentionAttentionProvider(
        new \Core\Privacy\Retention\FormerMemberRetention($pdo, $settingService)
    ),
];

// The registry Modules\Gallery\Service\DelegatedAlbumAccessRegistry
// consults for a delegated album — gallery's own equivalent of
// $fileOwnershipCheckers above, one level up. Gallery contributes no
// checker of its own (it only hosts delegated albums, never owns one), so
// this starts empty; a module that hosts one through
// Api\DelegatedAlbumManager appends its own checker from inside its own
// getEnabledModuleIds() block. Consumed only by
// Controller\GalleryController::serveMedia(), constructed at the end of
// this file for the exact same ordering reason as Core\File\FileAccessGuard
// above: every module block that might append to this array runs before
// that point.
$galleryDelegatedAlbumAccessCheckers = [];

// The read-only twin of the array above, consumed the same way and at the
// same point: it tells gallery's storage-administration page what to CALL a
// delegated album, so one can be listed and moved without gallery ever
// learning what a discussion group is (Api\DelegatedAlbumDescriber).
$galleryDelegatedAlbumDescribers = [];

// Snapshot taken here rather than at the guard's construction site:
// $linkedMembers is re-resolved further down for the Espace membres menu,
// and the guard's owner-scoping must not depend on which of the two
// resolutions happens to be the current one by the time it is built.
// Taken from the authorization year's members (issue #1124): every consumer
// of this list decides an access — FileAccessGuard, finance's treasurer
// scope, the social and fees screens.
$linkedMemberIds = array_map(fn($m) => $m->memberId, $authorizationLinkedMembers);

$twig->addGlobal('current_user_display_name', $displayName);
// Which account the nav's avatar stands for — the login's own photo is
// keyed on it (partials/account_avatar.html.twig, person_avatar()). 0 for
// a visitor who is not identified, which resolves to no photo and no
// initials circle is drawn for them anyway.
$twig->addGlobal('current_user_account_id', AuthSession::getUserAccountId() ?? 0);
// What the avatar's INITIALS come from: the account's own first and last
// name when it carries them, and the header's name otherwise (which is then
// the e-mail address), so this never falls back to two letters of an e-mail
// address unless there is genuinely nothing else.
$currentAccountName = $currentAccountForAvatar === null
    ? ''
    : trim(($currentAccountForAvatar->firstName ?? '') . ' ' . ($currentAccountForAvatar->lastName ?? ''));
$twig->addGlobal('current_user_avatar_name', $currentAccountName !== '' ? $currentAccountName : $displayName);
$twig->addGlobal('current_user_member_count', $memberCount);
// Server-rendered on page load — public/assets/js/notification-badge.js
// refreshes it live afterward (60s poll + immediate on an incoming push).
$unreadNotificationsCount = AuthSession::isAuthenticated()
    ? $notificationRepo->countUnread((int) AuthSession::getUserAccountId())
    : 0;
$twig->addGlobal('unread_notifications_count', $unreadNotificationsCount);
// Feeds partials/notification_dropdown.html.twig's preview — the five
// most recent unread, not one: the panel announces the count right above
// them, and a panel saying "3 notifications non lues" over a single row
// reads as two of them having gone missing. Only fetched when there's
// actually something pending, same "cheap enough, nothing to gain from
// unconditional" precedent as elsewhere in this bootstrap (see e.g.
// $linkedMembers above).
$twig->addGlobal(
    'latest_notifications',
    $unreadNotificationsCount > 0
        ? $notificationRepo->findRecentUnread((int) AuthSession::getUserAccountId(), 5)
        : []
);
$twig->addGlobal('current_user_role_label', $roleLabelMap[$currentRole] ?? 'Public');
$twig->addGlobal('current_path', $request->getPath());
$twig->addGlobal('config_mode', ConfigurationMode::isActive());
// The « Premiers pas » band of a new installation (issue #718 § A), for
// superadmins until one of them hides it — Core\Config\FirstStepsService.
$firstStepsService = new \Core\Config\FirstStepsService($settingService);
$twig->addGlobal('first_steps', $firstStepsService->shouldShowTo($currentRole));
// Drives the "vous agissez au nom de" banner in base.html.twig. Null
// whenever no temporary member is active, or when one is set but does not
// resolve against the year currently in effect (ARCHITECTURE.md §8.42).
$twig->addGlobal('temporary_member_name', $temporaryMemberName);
$twig->addGlobal('temporary_member_until', $temporaryMemberUntil);
$twig->addGlobal('effective_scout_year', $effectiveScoutYear->label);
$twig->addGlobal('effective_scout_year_id', $effectiveScoutYear->id);
$twig->addGlobal('is_year_overridden', $effectiveScoutYear->isOverridden());
$twig->addGlobal('year_override_type', $effectiveScoutYear->overrideType);
$twig->addGlobal('_editable_content_service', $editableContentService);
$twig->addGlobal('_member_photo_service', $memberPhotoService);
$twig->addGlobal('_account_photo_service', $accountPhotoService);
$twig->addGlobal('_section_photo_service', $sectionPhotoService);
$twig->addGlobal('cookie_consent_given', $cookieConsentService->hasConsented());
$twig->addGlobal('vapid_public_key', (string) ($secrets['vapid_public_key'] ?? ''));

// Offline content caching (Lot 3) — single server-side source of truth
// for public/sw.js and offline-nav.js, delivered to the page as JSON and
// handed to the service worker via postMessage (base.html.twig) — never
// hardcoded/duplicated client-side. accountScope is what the cache name
// is namespaced by, so a different member logging in on the same device
// never inherits the previous one's cache (offline-cache.js). WHICH pages
// are held is not in it: the service worker asks GET /api/offline/manifest
// for the exact list (#883).
$twig->addGlobal(
    'offline_cache_staleness_days',
    (int) $settingService->get('offline_cache_staleness_days', null, '30')
);
$twig->addGlobal('offline_functional_consent', $cookieConsentService->isAllowed('functional'));
$twig->addGlobal(
    'offline_account_scope',
    AuthSession::isAuthenticated() ? (string) AuthSession::getUserAccountId() : 'guest'
);
// Whom this device's push notifications may be shown for (issue #1123):
// the opaque tag every payload carries (NotificationService), handed to
// public/sw.js beside the offline configuration. '' for a visitor, so the
// first page after a logout tells the worker that nobody is signed in.
$pushRecipientAccountId = AuthSession::isAuthenticated() ? AuthSession::getUserAccountId() : null;
$twig->addGlobal(
    'push_recipient_tag',
    $pushRecipientAccountId !== null ? $pushSubscriptionRepo->recipientTag($pushRecipientAccountId) : ''
);
// Until when that tag may be believed, in milliseconds since the epoch: the
// session cookie's own end, and nothing tells the worker when it comes — no
// page, no logout. The cookie is sent with its 30-day lifetime only when the
// session id is (re)issued — at login — and PHP does not renew it on later
// visits, so its end is counted from when the cookie was last issued, not
// from this page; or, in the installed application, from its last extension
// (issue #2261). 0 for a visitor.
$twig->addGlobal(
    'push_recipient_expires_at',
    $pushRecipientAccountId !== null
        ? \Core\Security\SessionManager::cookieExpiresAt(
            AuthSession::cookieIssuedAt(),
            time(),
            AuthSession::cookieExtendedAt()
        ) * 1000
        : 0
);

// Build menu
$menuBuilder = new MenuBuilder(Role::fromString($currentRole));
// Applies every enabled module's Core\Module\MenuEntryProvider late in this
// file (once module services exist) and re-derives the active-page
// highlight for what they added — see the class docblock for why that
// re-derivation cannot happen in the first pass below.
$dynamicMenuRegistrar = new DynamicMenuRegistrar();

// Register core pages in menus
$menuBuilder->addPage(
    MenuBuilder::MENU_NOTRE_UNITE,
    'Accueil',
    '/',
    'public',
    10,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-house'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_NOTRE_UNITE,
    'Contact',
    '/contact',
    'public',
    70,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-envelope'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_NOTRE_UNITE,
    'Sections',
    '/sections',
    'public',
    20,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-diagram-3'
);
// « Protection des données » is deliberately NOT a menu entry.
//
// It is a legal page, and it was the last item of the public menu —
// standing between a parent and « Inscriptions », the one thing they came
// for. The page itself is untouched: its route is registered below, the
// footer links to it from every page of the site
// (templates/base.html.twig), and Core\Offline\OfflineWhitelist still
// caches it for offline reading. Only its place in a navigation menu
// nobody used to reach it is gone.
$menuBuilder->addPage(
    MenuBuilder::MENU_ESPACE_CHEFS,
    'Staffs et badges',
    '/chefs/staffs',
    'intendant',
    30,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-people-fill',
    null,
    'ma_section'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_ESPACE_CHEFS,
    'Animés de la section',
    '/chefs/membres',
    'intendant',
    20,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-list-ul',
    null,
    'ma_section'
);
// Édition du site — shrunk to just the configuration-mode toggle,
// moved here from the Configuration menu and widened from superadmin to
// admin (see /config-mode/activate|deactivate's own role_min and
// Core\View\ConfigurationMode, widened the same way) so every chief
// d'unité, not only a superadmin, can edit site content. First in this
// menu — the most-used entry for a chief d'unité.
$menuBuilder->addPage(
    MenuBuilder::MENU_ESPACE_ADMIN,
    'Édition du site',
    '/config/general',
    'admin',
    80,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-pencil-square',
    null,
    'communication'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_ESPACE_ADMIN,
    'Import Desk',
    '/admin/import',
    'admin',
    30,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-cloud-arrow-down',
    null,
    'membres_annee'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_ESPACE_ADMIN,
    "Points d'attention",
    '/admin/points-attention',
    'admin',
    10,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-exclamation-triangle',
    null,
    'suivi'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_ESPACE_ADMIN,
    'Membres',
    '/admin/members',
    'admin',
    40,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-person-lines-fill',
    null,
    'membres_annee'
);
// Badges — moved from the Configuration menu (superadmin) to here at
// admin: a chief d'unité manages the unit's badges (issue #621,
// ARCHITECTURE.md §8.11). Its pages share one rail,
// admin/badges/_nav.html.twig.
$menuBuilder->addPage(
    MenuBuilder::MENU_ESPACE_ADMIN,
    'Badges',
    '/admin/badges',
    'admin',
    45,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-award',
    null,
    'membres_annee'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_ESPACE_ADMIN,
    'Année scoute',
    '/admin/scout-year',
    'admin',
    50,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-calendar-range',
    null,
    'membres_annee'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_ESPACE_ADMIN,
    'Journal',
    '/admin/journal',
    'admin',
    20,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-journal-text',
    null,
    'suivi'
);
// Installation & serveur opens the « Site » column, ahead of Modules and
// Pages de texte — the most-used entry for a superadmin; the rest of this
// menu keeps its existing relative order.
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Installation & serveur',
    '/setup',
    'superadmin',
    50,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-sliders',
    null,
    'site'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Modules',
    '/config/modules',
    'superadmin',
    60,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-puzzle',
    null,
    'site'
);
// Configuration > Site > Pages de texte (ARCHITECTURE.md §8.116), right
// after Modules: both answer « what does this site have on it », where the
// entries below answer « what does this unit have in it ».
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Pages de texte',
    '/config/pages-de-texte',
    'superadmin',
    70,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-file-text',
    null,
    'site'
);
// Configuration > Site > Redirections d'URL: next to the pages it leads to.
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Redirections d\'URL',
    '/config/redirections',
    'superadmin',
    75,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-signpost-split',
    null,
    'site'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Correspondances Desk',
    '/config/functions',
    'superadmin',
    10,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-diagram-2',
    null,
    'unite_donnees'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Paramètres',
    '/config/settings',
    'superadmin',
    80,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-gear-wide-connected',
    null,
    'site'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'RGPD',
    '/config/rgpd',
    'superadmin',
    30,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-shield-lock',
    null,
    'unite_donnees'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Actions planifiées',
    '/config/scheduled',
    'superadmin',
    160,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-clock-history',
    null,
    'donnees_sauvegardes'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Comptes superadmin',
    '/config/superadmins',
    'superadmin',
    90,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-shield-lock',
    null,
    'site'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Maintenance',
    '/config/maintenance',
    'superadmin',
    150,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-tools',
    null,
    'donnees_sauvegardes'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Notifications',
    '/config/notifications',
    'superadmin',
    120,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-bell',
    null,
    'communication'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    "Modèles d'e-mails",
    '/config/emails',
    'superadmin',
    130,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-envelope',
    null,
    'communication'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Courrier sortant',
    '/config/courrier-sortant',
    'superadmin',
    110,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-send',
    null,
    'communication'
);
// « Stockage » — just before Support inside « Exploitation »: it is an
// operations page like the two mail ones, and the question it answers
// (« where do the unit's files go ») comes up at the same moment as
// theirs.
//
// **49, and Support moves to 50.** MenuBuilder::visibleEntries() sorts
// on that number and on nothing else; registration order only breaks
// ties. « Stockage » first carried 47 — « E-mails »'s number — and so
// rendered between « E-mails » and « Courrier sortant », which is
// exactly where the comment above says it is not. The structural test
// did not see it: it reads this file's registration order, not the
// rendered one. Hence a number of its own, and a block placed here so
// that reading this file says the same thing as the menu.
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Stockage',
    '/config/stockage',
    'superadmin',
    140,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-hdd-stack',
    null,
    'donnees_sauvegardes'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Diagnostic',
    '/config/support',
    'superadmin',
    180,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-life-preserver',
    null,
    'etat_du_site'
);
$menuBuilder->addPage(
    MenuBuilder::MENU_CONFIGURATION,
    'Synchronisation des contacts',
    '/config/synchronisation-contacts',
    'superadmin',
    40,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-phone',
    null,
    'unite_donnees'
);
// SORT_GROUP_CORE (addPage()'s default) already sorts this after the
// dynamic member entries and the empty-state placeholder above, whatever
// its number: only dynamic entries have a rank of their own. It is
// currently the only core static page in this menu.
$menuBuilder->addPage(
    MenuBuilder::MENU_ESPACE_ANIMES,
    'Notifications',
    '/notifications',
    'identified',
    10,
    false,
    null,
    MenuBuilder::SORT_GROUP_CORE,
    'bi-bell',
    null,
    'mes_membres'
);

// Create router early so ModuleManager can register routes
$router = new Router();

// Offline whitelist (Core\Offline\OfflineWhitelist) — single shared
// instance so module-declared pages (registered by ModuleManager below,
// as modules load) are visible both to the Twig global built later and to
// FrontController's ETag logic (§8.25).
$offlineWhitelist = new OfflineWhitelist();
// The providers its entries name by class (#883) — the core ones are
// registered with Core\Offline\OfflineManifestService below, a module's
// from its own block, as its hooks are.
$offlinePageProviders = new \Core\Offline\OfflinePageProviders();

// $seoRegistry and $seoPageProviders (Core\Seo, #2191) are built with
// seo_meta(), before the modules load.

// Contextual help (Core\Help, ARCHITECTURE.md §8.64) — same single-shared-
// instance reasoning as $offlineWhitelist just above: core topics live in
// docs/help/, module topics are registered by ModuleManager as each
// enabled module loads, and HelpService (built on top, below) is the one
// role-filtering consumer.
// With the serialized-index cache §8.64 planned for a 100+ topic corpus:
// keyed on installed version + active modules, disabled on 'dev' builds
// (see HelpRegistry's constructor). Saves ~100 file opens per GET.
$helpRegistry = new \Core\Help\HelpRegistry(
    dirname(__DIR__) . '/docs/help',
    new \Core\Help\HelpFrontMatterParser(),
    dirname(__DIR__) . '/storage/core/help',
    \Core\Maintenance\VersionFile::read(dirname(__DIR__))
);
$helpService = new \Core\Help\HelpService($helpRegistry);
// The discovery feature's only PDO layer (§8.95): what an account has
// already been shown, and until when nothing more may be offered to it.
// Built here so both the Twig global below and
// Core\Http\Controller\HelpDiscoveryController share one instance.
$seenHelpTopicRepository = new \Core\Help\Discovery\SeenTopicRepository($pdo);
// Who, within a role, a tip is for (§8.95, #1813): each module that
// declares `help.audiences` registers its HelpAudienceProvider here, in
// its own block below. Built before any of them, read only at dispatch.
$helpAudienceRegistry = new \Core\Help\Discovery\HelpAudienceRegistry();
// The stored state behind the welcome dialog's push proposal
// (§8.111): whether this account has already answered « Plus tard ».
// Built here for the same reason as the line above — the Twig global that
// decides whether the dialog ships and the controller that records the
// answer share one instance.
$pushInvitationRepository = new \Core\Notification\PushInvitationRepository($pdo);
// Its twin for the welcome dialog's other proposal, « Connexion
// simplifiée » (#1810): whether this account answered « Plus tard » to
// adding a digital key.
$passkeyInvitationRepository = new \Core\Security\PasskeyInvitationRepository($pdo);
// The « aller sur la page » link a topic carries (Core\Help\
// HelpPageLinkResolver): it reads the router's own table for the label
// and the role floor of the page a topic documents, so the link never
// points at a 403 and never has to be written by hand in a topic file.
$helpPageLinkResolver = new \Core\Help\HelpPageLinkResolver($router);

// Create ModuleManager (modules loaded after core routes are registered)
$modulesDir = __DIR__ . '/../modules';
$moduleRegistryRepo = new ModuleRegistryRepository($pdo);

$moduleManager = new ModuleManager(
    $modulesDir,
    $settingService,
    $cookieConsentService,
    $menuBuilder,
    $moduleRegistryRepo,
    $journalService,
    $router,
    $notificationService,
    $offlineWhitelist,
    $installationProfile,
    $helpRegistry,
    // Manifest cache (mtime-keyed): saves re-reading and re-validating
    // every module.json on every request.
    dirname(__DIR__) . '/storage/temp',
    $emailTemplateRegistry,
    $seoRegistry
);

// Usage statistics (Core\Statistics, ARCHITECTURE.md §8.47). Built here
// because the payload needs the ModuleManager above (module list and
// versions) and the MailService built earlier (transport mode, and whether
// mail is configured — never the credentials themselves).
$installationIdentityService = new \Core\Statistics\InstallationIdentityService(
    $settingService,
    $secretManager,
    $journalService
);
// The identity and destination a support ticket travels with (roadmap
// IT-24/IT-25). Built beside the statistics identity because it IS that
// identity: a unit that refused telemetry still gets one, provisioned on
// its first ticket, and `statistics_enabled` is never touched here.
$ticketIdentityService = new \Core\Support\Ticket\TicketIdentityService(
    $settingService,
    $installationIdentityService,
    $journalService
);

// The scheduler's whole wiring — ModuleManager, TaskContext (with the
// optional cross-module capabilities handlers reach through
// getOptional()), every core handler, the hand-registered module handler
// and the recurring-task seeds — lives in ONE shared file called
// identically here and in public/cron.php. Hand-maintaining two copies is
// exactly how create_backup once ended up missing from cron.php (§8.17)
// and how rental's reminders ran without Finance under a real crontab.
require_once __DIR__ . '/scheduler-bootstrap.php';
$schedulerTaskContext = scoutmagicBootstrapScheduler(
    $schedulerRunner,
    $schedulerService,
    $moduleManager,
    $connection,
    $encryptionService,
    $mailService,
    $journalService,
    $settingService,
    $userAccountRepo,
    $storagePath,
    $notificationService,
    $mailProviderDirectory,
    // Passed here as well as wired eagerly further down, so the two
    // composition roots are symmetric: an entry point that forgets the
    // eager call still gets a working feature, which is the shape
    // `cron.php` did not have.
    $seedMailboxes,
    installationProfile: $installationProfile,
    sandboxLossState: $sandboxLossState
);

// Bootstrap the recurring automatic backup — Task\AutoBackupHandler
// re-schedules itself at the end of every run (same pattern as
// Modules\LlmConnector\Task\RefreshModelsHandler's weekly refresh, since
// Core\Scheduler has no first-class recurring-task concept), but the very
// first occurrence needs an initial nudge.
$schedulerService->seed('core', 'auto_backup', 'auto', new DateTimeImmutable());

// Bootstrap the daily operational pass (Core\Alert\Task\
// RunOperationalChecksHandler). seed(), not rearm(): this line runs on
// every single web request, and rearm()'s guard only sees `pending` rows
// — during a scheduler pass the chain's own row is `processing`, so a
// re-armer would find nothing and queue a second chain (Core\Scheduler\
// SchedulerService::seed(), and Tests\Architecture\
// ChainSeedingInvariantTest for what that once cost).
$schedulerService->seed(
    'core',
    'operational_checks',
    \Core\Alert\Task\RunOperationalChecksHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the weekly host security check (Core\Maintenance\Task\
// CheckHostSecurityHandler, issue #1358): its first occurrence runs at the
// next scheduler pass after deployment, and until it has the box on Santé de
// l'hébergement says « pas encore vérifié ». seed(), for the reason above.
$schedulerService->seed(
    'core',
    \Core\Maintenance\Task\CheckHostSecurityHandler::TASK_KEY,
    \Core\Maintenance\Task\CheckHostSecurityHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the backup integrity pass (Core\Maintenance\Task\
// VerifyBackupIntegrityHandler, §8.101). seed() for the same reason as the
// line above: this runs on every request, and rearm()'s guard cannot see
// the chain's own row while it is `processing`.
$schedulerService->seed(
    'core',
    'backup_integrity',
    \Core\Maintenance\Task\VerifyBackupIntegrityHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the recurring off-site send (Core\Maintenance\Task\
// SendRemoteBackupHandler). Armed unconditionally, destination connected
// or not: the handler's first act is to ask, and a run that finds nothing
// connected simply re-arms. Arming it only when a destination exists
// would mean the chain never starts on the request that connects one — and
// nothing would ever start it afterwards.
$schedulerService->seed(
    'core',
    \Core\Maintenance\Task\SendRemoteBackupHandler::TASK_KEY,
    \Core\Maintenance\Task\SendRemoteBackupHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the nightly safety copies (Core\Storage\Location\
// Protection\Task\RunStorageProtectionsHandler). Armed unconditionally,
// protections declared or not: the handler's first act is to ask which are
// due, and a run that finds none simply re-arms. Arming it only when a
// protection exists would mean the chain never starts on the request that
// declares the first one — and nothing would ever start it afterwards.
$schedulerService->seed(
    'core',
    \Core\Storage\Location\Protection\Task\RunStorageProtectionsHandler::TASK_KEY,
    \Core\Storage\Location\Protection\Task\RunStorageProtectionsHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the notification retention purge (Core\Notification\
// Task\PurgeNotificationsHandler).
$schedulerService->seed(
    'core',
    'purge_notifications',
    \Core\Notification\Task\PurgeNotificationsHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the daily stable-channel update check
// (Core\Maintenance\Task\CheckStableUpdateHandler) — the very first
// occurrence runs immediately, then it self-reschedules for 01:00 +
// jitter every day after that.
$schedulerService->seed('core', 'check_stable_update', 'daily', new DateTimeImmutable());

// Same bootstrap for the human-check rate-limit purge (Core\Security\
// HumanCheck\Task\PurgeHumanCheckRateLimitsHandler).
$schedulerService->seed(
    'core',
    'purge_human_check_rate_limits',
    \Core\Security\HumanCheck\Task\PurgeHumanCheckRateLimitsHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the application firewall's hourly purge (Core\Security\
// Firewall\Task\PurgeFirewallHandler, #2108).
$schedulerService->seed(
    'core',
    \Core\Security\Firewall\Task\PurgeFirewallHandler::TASK_KEY,
    \Core\Security\Firewall\Task\PurgeFirewallHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the nightly download of the firewall's CrowdSec list
// (Core\Security\Firewall\Task\DownloadBlocklistHandler, #2108): it sends
// nothing until a superadmin has saved an access.
$schedulerService->seed(
    'core',
    \Core\Security\Firewall\Task\DownloadBlocklistHandler::TASK_KEY,
    \Core\Security\Firewall\Task\DownloadBlocklistHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the purge of expired magic links (Core\Security\
// Task\PurgeExpiredMagicLinksHandler, issue #1099).
$schedulerService->seed(
    'core',
    \Core\Security\Task\PurgeExpiredMagicLinksHandler::TASK_KEY,
    \Core\Security\Task\PurgeExpiredMagicLinksHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the purge of spent password-reset tokens (Core\Security\
// Task\PurgeExpiredPasswordResetTokensHandler, issue #1257).
$schedulerService->seed(
    'core',
    \Core\Security\Task\PurgeExpiredPasswordResetTokensHandler::TASK_KEY,
    \Core\Security\Task\PurgeExpiredPasswordResetTokensHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the purge of the documents the installed
// application put aside (Core\File\Held\Task\PurgeHeldDocumentsHandler):
// a member's own files, gone within the hour of their expiry.
$schedulerService->seed(
    'core',
    \Core\File\Held\Task\PurgeHeldDocumentsHandler::TASK_KEY,
    \Core\File\Held\Task\PurgeHeldDocumentsHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the sent-mail claim purge (Core\Mail\Task\
// PurgeSentEmailClaimsHandler): the replay guards of the background
// e-mail handlers, once their own occurrence is long past.
$schedulerService->seed(
    'core',
    \Core\Mail\Task\PurgeSentEmailClaimsHandler::TASK_KEY,
    \Core\Mail\Task\PurgeSentEmailClaimsHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the purge of the creation forms' single-use tokens
// (Core\Creation\Task\PurgeCreationClaimsHandler, issue #2144).
$schedulerService->seed(
    'core',
    \Core\Creation\Task\PurgeCreationClaimsHandler::TASK_KEY,
    \Core\Creation\Task\PurgeCreationClaimsHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the outbound send-counter purge (Core\Mail\Transport
// \Task\PurgeSendCountersHandler): the daily per-provider tallies, once
// past the window the quota and the reserve read. seed(), not rearm(),
// for the reason the operational pass above gives.
$schedulerService->seed(
    'core',
    \Core\Mail\Transport\Task\PurgeSendCountersHandler::TASK_KEY,
    \Core\Mail\Transport\Task\PurgeSendCountersHandler::REFERENCE,
    new DateTimeImmutable()
);

// The two mail-feedback retentions (issue #575). Declared in
// CoreTaskHandlers and re-arming themselves after every run since they were
// written — but nothing ever armed the first one, so neither ever ran: no
// seed copy turned into « jamais arrivé », the routing that reads those
// verdicts had nothing to read, and the ninety days the RGPD page promises
// for DMARC reports and seed results were never enforced. Seeded
// unconditionally, like the purges above: a retention hung off a feature
// being in use keeps its promise only while the feature is.
// Tests\Architecture\CoreRecurringTasksAreSeededTest refuses a third.
$schedulerService->seed(
    'core',
    \Core\Mail\Feedback\Seed\Task\PurgeSeedCopiesHandler::TASK_KEY,
    \Core\Mail\Feedback\Seed\Task\PurgeSeedCopiesHandler::REFERENCE,
    new DateTimeImmutable()
);
$schedulerService->seed(
    'core',
    \Core\Mail\Feedback\Dmarc\Task\PurgeDmarcReportsHandler::TASK_KEY,
    \Core\Mail\Feedback\Dmarc\Task\PurgeDmarcReportsHandler::REFERENCE,
    new DateTimeImmutable()
);

// The deferral queue's own pass (Core\Mail\Transport\Task\
// DrainDeferredMailHandler): the messages whose next attempt is due, and
// the purge of the ones nobody will send any more. Runs every five
// minutes rather than daily — the first retry is five minutes out, and a
// queue drained once a day would make that number a fiction.
$schedulerService->seed(
    'core',
    \Core\Mail\Transport\Task\DrainDeferredMailHandler::TASK_KEY,
    \Core\Mail\Transport\Task\DrainDeferredMailHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the help assistant's own purge (Core\Help\Assistant\
// Task\PurgeHelpAssistantHandler): rate-limit rows past the quota window
// and cached answers no running version can still reach.
$schedulerService->seed(
    'core',
    \Core\Help\Assistant\Task\PurgeHelpAssistantHandler::TASK_KEY,
    \Core\Help\Assistant\Task\PurgeHelpAssistantHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the address lookup's purge (Core\Geo\Task\
// PurgeGeocodingHandler, issue #642): quota rows past their window and
// cached answers too old to be served.
$schedulerService->seed(
    'core',
    \Core\Geo\Task\PurgeGeocodingHandler::TASK_KEY,
    \Core\Geo\Task\PurgeGeocodingHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the daily usage-statistics report (Core\Statistics\
// Task\SendStatisticsHandler). The very first occurrence runs immediately;
// every guard it can trip (reporting disabled, non-public host, this site
// IS the receiver) is checked inside the handler, so seeding it here costs
// nothing on an installation that will never actually report.
$schedulerService->seed(
    'core',
    \Core\Statistics\Task\SendStatisticsHandler::TASK_KEY,
    \Core\Statistics\Task\SendStatisticsHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the support-package retention purge (Core\Support\
// Task\PurgeSupportPackagesHandler) — the archive is the most sensitive
// artefact this codebase produces on demand, so the purge must be running
// from the first boot, not from the first generation.
$schedulerService->seed(
    'core',
    \Core\Support\Task\PurgeSupportPackagesHandler::TASK_KEY,
    \Core\Support\Task\PurgeSupportPackagesHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the MX reading of recipient domains (Core\Mail\
// Feedback\Seed\Task\ResolveMailboxProvidersHandler, issue #422): which
// provider really hosts « famille.be ». Seeded unconditionally, because
// its other half is a retention — a domain nobody writes to any more is
// forgotten by this task and by nothing else.
$schedulerService->seed(
    'core',
    \Core\Mail\Feedback\Seed\Task\ResolveMailboxProvidersHandler::TASK_KEY,
    \Core\Mail\Feedback\Seed\Task\ResolveMailboxProvidersHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the public names of the servers the DMARC reports list
// (Core\Mail\Feedback\Dmarc\Task\ResolveDmarcSourceNamesHandler, issue
// #2016): the page reads them and never resolves.
$schedulerService->seed(
    'core',
    \Core\Mail\Feedback\Dmarc\Task\ResolveDmarcSourceNamesHandler::TASK_KEY,
    \Core\Mail\Feedback\Dmarc\Task\ResolveDmarcSourceNamesHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the Desk-import retention purge (Core\Import\Task\
// PurgeImportsHandler). It must run even if nobody imports any more: a
// retention hung off the next import would keep its RGPD promise only
// while the unit keeps importing, and a unit that stops importing is
// exactly the one whose kept CSVs should stop being kept.
$schedulerService->seed(
    'core',
    \Core\Import\Task\PurgeImportsHandler::TASK_KEY,
    \Core\Import\Task\PurgeImportsHandler::REFERENCE,
    new DateTimeImmutable()
);

// Same bootstrap for the data migration deposits (Core\File\Task\
// PurgeDataMigrationDepositsHandler, issue #1259). Seeded here and not in
// the module's block: the module's own purge stops with the module, and a
// module disabled once the migration is over is exactly the one whose
// archives of the unit's history must still go.
$schedulerService->seed(
    'core',
    \Core\File\Task\PurgeDataMigrationDepositsHandler::TASK_KEY,
    \Core\File\Task\PurgeDataMigrationDepositsHandler::REFERENCE,
    new DateTimeImmutable()
);

// Add dynamic member entries to Espace membres — group: SORT_GROUP_DYNAMIC keeps
// these (and the empty-state placeholder below) sorted ahead of every core
// static page and every module page in this menu regardless of numeric
// `order` (Core\View\MenuBuilder::buildPages() sorts by group first). No
// separator/magic-number order needed anymore to keep them there.
if (AuthSession::isAuthenticated()) {
    $linkedMembers = $memberService->getLinkedMembers(
        AuthSession::getEmail(),
        $effectiveScoutYear->id
    );

    foreach ($linkedMembers as $index => $member) {
        $menuBuilder->addPage(
            MenuBuilder::MENU_ESPACE_ANIMES,
            $member->getDisplayName(),
            '/members/' . $member->memberYearId,
            'identified',
            // order: members first
            10 + $index,
            // isDynamic = true (renders with the avatar-circle styling)
            true,
            // subtitle
            $member->getMainSectionName(),
            MenuBuilder::SORT_GROUP_DYNAMIC,
            null,
            // The persistent member id, never member_years.id: the avatar
            // draws this member's photo for the year in effect, and
            // Core\Photo\MemberPhotoService is keyed on members.id.
            $member->memberId,
            'mes_membres'
        );
    }

    // Empty state message when no members are linked — conceptually the
    // same "dynamic member list" slot (hence SORT_GROUP_DYNAMIC), but isDynamic
    // stays false so it renders as a plain line, not a two-letter avatar
    // bubble carved out of this whole sentence.
    if (count($linkedMembers) === 0) {
        $menuBuilder->addPage(
            MenuBuilder::MENU_ESPACE_ANIMES,
            'Aucun membre associé à votre compte pour l\'année ' . $effectiveScoutYear->label,
            '#',
            'identified',
            10,
            false,
            null,
            MenuBuilder::SORT_GROUP_DYNAMIC,
            null,
            null,
            'mes_membres'
        );
    }
}

// Register core routes
// Public pages
$router->addRoute('GET', '/', PageController::class, 'home', 'public', ['label' => 'Accueil', 'parents' => []]);
$router->addRoute(
    'GET',
    '/contact',
    PageController::class,
    'contact',
    'public',
    ['label' => 'Contact', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_NOTRE_UNITE)]],
);
$router->addRoute(
    'GET',
    '/sections',
    PageController::class,
    'sections',
    'public',
    ['label' => 'Sections', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_NOTRE_UNITE)]],
);
$router->addRoute(
    'GET',
    '/rgpd',
    PageController::class,
    'rgpd',
    'public',
    ['label' => 'Protection des données', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_NOTRE_UNITE)]],
);
// One archived version of the privacy policy (chantier RGPD, IT-06): public,
// like the page itself — a version is the text every visitor was shown.
$router->addRoute('GET', '/rgpd/{version}', PageController::class, 'rgpdVersion', 'public');

// Auth routes
$router->addRoute('GET', '/login', AuthController::class, 'login', 'public', ['label' => 'Connexion', 'parents' => []]);
$router->addRoute('POST', '/login/magic-link', AuthController::class, 'requestMagicLink', 'public');
$router->addRoute('POST', '/login/password', AuthController::class, 'loginWithPassword', 'public');
// The authenticator app's code after a right password (issue #2261): public,
// since nobody is signed in yet — the pending state in the session and the
// page's token are what it checks (Core\Security\PendingSecondFactor).
$router->addRoute('POST', '/login/password/code', AuthController::class, 'loginWithCode', 'public');
$router->addRoute('GET', '/login/passkey/options', AuthController::class, 'passkeyOptions', 'public');
$router->addRoute('POST', '/login/passkey/verify', AuthController::class, 'passkeyVerify', 'public');
$router->addRoute(
    'GET',
    '/auth/verify',
    AuthController::class,
    'verifyMagicLink',
    'public',
    ['label' => 'Connexion', 'parents' => []],
);
// The link is confirmed by POST only (issue #1099, SECURITY.md §31): the
// GET above checks the token and shows the button, nothing more.
$router->addRoute('POST', '/auth/verify', AuthController::class, 'confirmLink', 'public');
$router->addRoute('GET', '/auth/poll/{id}', AuthController::class, 'pollMagicLink', 'public');
$router->addRoute('POST', '/logout', AuthController::class, 'logout', 'identified');

// Password reset ("Mot de passe oublié")
$router->addRoute('POST', '/password-reset/request', PasswordResetController::class, 'request', 'public');
$router->addRoute(
    'GET',
    '/password-reset/{id}',
    PasswordResetController::class,
    'show',
    'public',
    ['label' => 'Nouveau mot de passe', 'parents' => []],
);
$router->addRoute('POST', '/password-reset/{id}/check', PasswordResetController::class, 'check', 'public');
$router->addRoute('POST', '/password-reset/{id}', PasswordResetController::class, 'submit', 'public');

// Account routes
$router->addRoute(
    'GET',
    '/account',
    AccountController::class,
    'index',
    'identified',
    ['label' => 'Mon compte', 'parents' => []],
);
// The other « Mon compte » sub-pages (issue #2261, decision D18), on the
// rail of account/_header.html.twig with /account/signature and
// /account/devices below. Every one acts on the session's own account.
$router->addRoute(
    'GET',
    '/account/security',
    AccountController::class,
    'security',
    'identified',
    ['label' => 'Sécurité', 'parents' => [],
        'ancestors' => [['label' => 'Mon compte', 'path' => '/account']]]
);
$router->addRoute(
    'GET',
    '/account/notifications',
    AccountController::class,
    'notifications',
    'identified',
    ['label' => 'Notifications', 'parents' => [],
        'ancestors' => [['label' => 'Mon compte', 'path' => '/account']]]
);
$router->addRoute(
    'GET',
    '/account/preferences',
    AccountController::class,
    'preferences',
    'identified',
    ['label' => 'Préférences', 'parents' => [],
        'ancestors' => [['label' => 'Mon compte', 'path' => '/account']]]
);
$router->addRoute('POST', '/account/profile', AccountController::class, 'updateProfile', 'identified');
// The interstitial screen an identified account meets while its first or
// last name is missing (Core\Security\ProfileCompletionGate). Deliberately
// declares NO breadcrumb: it is an interruption rather than a page of the
// site, it draws no navigation, and every other route redirects to it — a
// trail would offer an ancestry it is precisely refusing to let anybody
// walk. It is also the reason `/logout` below must stay reachable.
$router->addRoute('GET', '/account/complete-profile', AccountController::class, 'completeProfile', 'identified');
$router->addRoute(
    'POST',
    '/account/complete-profile',
    AccountController::class,
    'saveCompleteProfile',
    'identified'
);
$router->addRoute('POST', '/account/password', AccountController::class, 'updatePassword', 'identified');
$router->addRoute(
    'GET',
    '/account/passkey/register-options',
    AccountController::class,
    'passkeyRegisterOptions',
    'identified',
);
$router->addRoute('POST', '/account/passkey/register', AccountController::class, 'passkeyRegister', 'identified');
$router->addRoute('POST', '/account/passkey/delete', AccountController::class, 'passkeyDelete', 'identified');
// « Application d'authentification » (issue #2261): configure it, change
// phone, remove it — the session's own account only, each behind a recent
// sign-in. The page carries the secret being added and is answered no-store.
$router->addRoute(
    'GET',
    '/account/authenticator-app',
    \Core\Http\Controller\AuthenticatorAppController::class,
    'setup',
    'identified',
    ['label' => 'Application d\'authentification', 'parents' => [],
        'ancestors' => [['label' => 'Mon compte', 'path' => '/account']]]
);
$router->addRoute(
    'POST',
    '/account/authenticator-app',
    \Core\Http\Controller\AuthenticatorAppController::class,
    'confirm',
    'identified'
);
$router->addRoute(
    'POST',
    '/account/authenticator-app/delete',
    \Core\Http\Controller\AuthenticatorAppController::class,
    'remove',
    'identified'
);
// « Protégez votre compte » (issue #2261, D13): the connexion renforcée's
// assistant, and the switch of « Mon compte › Sécurité ». The session's own
// account only; the assistant is answered no-store (it carries a secret).
$router->addRoute(
    'GET',
    '/account/strong-auth',
    \Core\Http\Controller\StrongAuthController::class,
    'wizard',
    'identified',
    ['label' => 'Protégez votre compte', 'parents' => [],
        'ancestors' => [['label' => 'Mon compte', 'path' => '/account']]]
);
$router->addRoute(
    'POST',
    '/account/strong-auth',
    \Core\Http\Controller\StrongAuthController::class,
    'complete',
    'identified'
);
$router->addRoute(
    'POST',
    '/account/strong-auth/enable',
    \Core\Http\Controller\StrongAuthController::class,
    'enable',
    'identified'
);
$router->addRoute(
    'POST',
    '/account/strong-auth/disable',
    \Core\Http\Controller\StrongAuthController::class,
    'disable',
    'identified'
);
// « Connectez-vous d'un geste » (issue #2261, D15): the page between a
// sign-in by link or password and the page asked for, proposing a digital
// key for this device. Shown once per sign-in that armed it
// (Core\Security\PasskeyOffer); its answer is a strictly necessary cookie.
$router->addRoute(
    'GET',
    '/connexion/cle-numerique',
    \Core\Http\Controller\PasskeyOfferController::class,
    'show',
    'identified',
    ['label' => 'Connectez-vous d\'un geste', 'parents' => []]
);
$router->addRoute(
    'POST',
    '/connexion/cle-numerique',
    \Core\Http\Controller\PasskeyOfferController::class,
    'answer',
    'identified'
);
// « Déconnecter partout » (issue #1115): sessions, passkeys and devices.
$router->addRoute(
    'POST',
    '/account/sign-out-everywhere',
    AccountController::class,
    'signOutEverywhere',
    'identified'
);
// The notification devices and the secondary addresses « Mon compte »
// lists beside « Déconnecter partout » (issue #1531), each removed on its own.
$router->addRoute('POST', '/account/push-devices/delete', AccountController::class, 'removePushDevice', 'identified');
$router->addRoute(
    'POST',
    '/account/secondary-emails/delete',
    AccountController::class,
    'removeSecondaryEmail',
    'identified'
);
$router->addRoute('POST', '/account/photo/delete', AccountController::class, 'deletePhoto', 'identified');
// « Synchroniser mes contacts » (Core\Contact\Device, ARCHITECTURE.md
// §8.117). `role_min: admin` and not `identified` like the rest of Mon
// compte: the address book these credentials open is the staff's, and
// DeviceAuthenticator refuses anything below that floor on every single
// request anyway — a page offering to register a device that would never
// be allowed to synchronise would just be a broken promise.
$router->addRoute(
    'GET',
    '/account/devices',
    \Core\Contact\Controller\DeviceCredentialController::class,
    'index',
    'admin',
    ['label' => 'Synchroniser mes contacts', 'parents' => [],
        'ancestors' => [['label' => 'Mon compte', 'path' => '/account']]]
);
// JSON, because the answer carries the one cleartext copy of the secret
// there will ever be and it must not be parked in a flash message on its
// way through a redirect — same reason
// MaintenanceController::generateWebhookSecret() is JSON.
$router->addRoute(
    'POST',
    '/api/account/devices',
    \Core\Contact\Controller\DeviceCredentialController::class,
    'create',
    'admin'
);
$router->addRoute(
    'POST',
    '/account/devices/{id}/revoke',
    \Core\Contact\Controller\DeviceCredentialController::class,
    'revoke',
    'admin'
);
// « Ma signature » (Core\Signature, issue #926, ARCHITECTURE.md §8.125):
// the personal signature an account keeps for signing documents. Every
// route `identified` — any account may keep one, whatever its role — and
// every one acts on the session's own account, never on an id from the
// request. A page of its own rather than a card of /account, which is
// cached for offline reading; the image has its own `no-store` route
// (SECURITY.md §6).
$router->addRoute(
    'GET',
    '/account/signature',
    \Core\Signature\Controller\AccountSignatureController::class,
    'index',
    'identified',
    ['label' => 'Ma signature', 'parents' => [],
        'ancestors' => [['label' => 'Mon compte', 'path' => '/account']]]
);
$router->addRoute(
    'POST',
    '/account/signature',
    \Core\Signature\Controller\AccountSignatureController::class,
    'save',
    'identified'
);
$router->addRoute(
    'POST',
    '/account/signature/delete',
    \Core\Signature\Controller\AccountSignatureController::class,
    'delete',
    'identified'
);
$router->addRoute(
    'GET',
    '/account/signature/image',
    \Core\Signature\Controller\AccountSignatureController::class,
    'image',
    'identified'
);
// « Revoir les astuces » — forgets every discovery tip this account was
// shown and releases any delay (§8.95). On HelpDiscoveryController rather
// than AccountController because it is the discovery feature's own state:
// the route lives under /account, the concern does not.
$router->addRoute(
    'POST',
    '/account/discovery/reset',
    \Core\Http\Controller\HelpDiscoveryController::class,
    'reset',
    'identified'
);
$router->addRoute('POST', '/api/push-subscription', PushSubscriptionController::class, 'subscribe', 'identified');
// The « baguette magique » of every rich-text editor's link dialog (#840):
// proposes a link's text from the page it points at. role_min identified —
// the editors live behind a sign-in, and the per-account budget that
// SECURITY.md §17 puts on every outbound fetch needs an account to count.
$router->addRoute(
    'POST',
    '/api/lien/libelle',
    \Core\Http\Controller\LinkLabelController::class,
    'suggest',
    'identified'
);
// The fallback of the browser's secure-context signal (#751): sent only by
// a page loaded outside a secure context that made no request of its own.
// Public and CSRF-free on purpose — such a page has no session (SECURITY.md
// § 4); the controller checks the beacon's Origin instead. Literal path
// (scripts/authz-support.php parses this file); the same value as
// Core\Http\InsecureBrowserAccess::BEACON_PATH, pinned by a test.
$router->addRoute(
    'POST',
    '/api/connexion-non-securisee',
    \Core\Http\Controller\SecureContextController::class,
    'report',
    'public'
);
$router->addRoute('DELETE', '/api/push-subscription', PushSubscriptionController::class, 'unsubscribe', 'identified');
// The answer to « Bienvenue dans votre application ! », the welcome
// dialog the installed application offers (ARCHITECTURE.md §8.111,
// #1810). The subscription itself still goes through the route just
// above, and a digital key through /account/passkey/register, whichever
// surface asked for it. role_min: identified — the account it records
// against is the session's, never a value in the payload — and a CSRF
// token is mandatory like on every other POST of this site (SECURITY.md
// §4; the GitHub webhook is the single exception).
$router->addRoute(
    'POST',
    '/api/welcome/answer',
    \Core\Http\Controller\WelcomeDialogController::class,
    'answer',
    'identified'
);
// The home page's « Bien démarrer dans votre unité » card (ARCHITECTURE.md
// §8.131, #1812): « Ne plus afficher », and « C'est fait » / « Pas utile »
// on the two steps the site cannot see the end of. Plain form POSTs that
// redirect to the home page. role_min: identified — the account is the
// session's, never a value in the form — and the CSRF token is mandatory
// (SECURITY.md §4). {step} is checked against the closed list
// (Core\GettingStarted\GettingStartedStep): anything else is a 404.
$router->addRoute(
    'POST',
    '/getting-started/hide',
    \Core\Http\Controller\GettingStartedController::class,
    'hide',
    'identified'
);
$router->addRoute(
    'POST',
    '/getting-started/steps/{step}',
    \Core\Http\Controller\GettingStartedController::class,
    'settle',
    'identified'
);

// Notification centre (Core\Notification, Lot 2)
$router->addRoute(
    'GET',
    '/notifications',
    \Core\Http\Controller\NotificationController::class,
    'index',
    'identified',
    ['label' => 'Notifications', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ANIMES)]],
);
$router->addRoute(
    'POST',
    '/notifications/{id}/read',
    \Core\Http\Controller\NotificationController::class,
    'markRead',
    'identified',
);
$router->addRoute(
    'POST',
    '/notifications/mark-all-read',
    \Core\Http\Controller\NotificationController::class,
    'markAllRead',
    'identified',
);
$router->addRoute(
    'GET',
    '/api/notifications/unread-count',
    \Core\Http\Controller\NotificationController::class,
    'unreadCount',
    'identified',
);
$router->addRoute(
    'GET',
    '/notifications/preferences',
    \Core\Http\Controller\NotificationPreferenceController::class,
    'index',
    'identified',
);
$router->addRoute(
    'POST',
    '/notifications/preferences',
    \Core\Http\Controller\NotificationPreferenceController::class,
    'updateChannel',
    'identified',
);
$router->addRoute(
    'POST',
    '/notifications/quiet-hours',
    \Core\Http\Controller\NotificationPreferenceController::class,
    'updateAccountSettings',
    'identified',
);
$router->addRoute(
    'GET',
    '/config/notifications',
    \Core\Http\Controller\NotificationConfigController::class,
    'index',
    'superadmin',
    ['label' => 'Notifications', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute(
    'POST',
    '/config/notifications/rotate-vapid',
    \Core\Http\Controller\NotificationConfigController::class,
    'rotateVapid',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/notifications/test',
    \Core\Http\Controller\NotificationConfigController::class,
    'sendTest',
    'superadmin',
);

// Configuration > E-mails (Core\Mail\Template, ARCHITECTURE.md §8.7bis)
// — the inventory of every automatic e-mail, and the editor for the ones
// that may be reworded. `{template}` is deliberately NOT named `{id}`:
// the router matches an id-named placeholder against digits only
// (SECURITY.md §35), and these ids are registry keys like
// `rental.acknowledgement`.
$router->addRoute(
    'GET',
    '/config/emails',
    \Core\Http\Controller\EmailTemplateController::class,
    'index',
    'superadmin',
    ['label' => "Modèles d'e-mails", 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute(
    'GET',
    '/config/emails/{template}',
    \Core\Http\Controller\EmailTemplateController::class,
    'edit',
    'superadmin',
    ['label' => 'Email', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => "Modèles d'e-mails", 'path' => '/config/emails']]]
);
$router->addRoute(
    'POST',
    '/config/emails/{template}/sujet',
    \Core\Http\Controller\EmailTemplateController::class,
    'saveSubject',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/emails/{template}/corps',
    \Core\Http\Controller\EmailTemplateController::class,
    'saveBody',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/emails/{template}/defaut',
    \Core\Http\Controller\EmailTemplateController::class,
    'reset',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/emails/{template}/test',
    \Core\Http\Controller\EmailTemplateController::class,
    'sendTest',
    'superadmin',
);

// Configuration > Courrier sortant (Core\Mail\Transport,
// ARCHITECTURE.md §8.106). Two sub-pages in this iteration — the
// providers and the three chains — because a chain nobody can configure
// is a chain nobody can test.
//
// `/fournisseurs/nouveau` is declared BEFORE `/fournisseurs/{id}` on
// purpose: the literal-before-wildcard order is the safe direction
// (§7.1), and an id-named placeholder matches digits only anyway
// (SECURITY.md §35).
$router->addRoute(
    'GET',
    '/config/courrier-sortant',
    \Core\Http\Controller\OutboundMailController::class,
    'dashboard',
    'superadmin',
    ['label' => 'Courrier sortant', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute(
    'GET',
    '/config/courrier-sortant/fournisseurs',
    \Core\Http\Controller\OutboundMailController::class,
    'providers',
    'superadmin',
    ['label' => 'Fournisseurs', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Courrier sortant', 'path' => '/config/courrier-sortant']]],
);
$router->addRoute(
    'GET',
    '/config/courrier-sortant/acheminement',
    \Core\Http\Controller\OutboundMailController::class,
    'routing',
    'superadmin',
    ['label' => 'Acheminement', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Courrier sortant', 'path' => '/config/courrier-sortant']]],
);
// The per-recipient exceptions (issue #1831): plain forms posted from the
// page's dialogs, each answering with a redirect and a flash.
$router->addRoute(
    'POST',
    '/config/courrier-sortant/acheminement/exceptions',
    \Core\Http\Controller\OutboundMailController::class,
    'createRoutingException',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/acheminement/exceptions/{id}',
    \Core\Http\Controller\OutboundMailController::class,
    'updateRoutingException',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/acheminement/exceptions/{id}/suppression',
    \Core\Http\Controller\OutboundMailController::class,
    'deleteRoutingException',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/acheminement/{lane}/ordre',
    \Core\Http\Controller\OutboundMailController::class,
    'reorder',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/acheminement/{lane}/activation',
    \Core\Http\Controller\OutboundMailController::class,
    'toggle',
    'superadmin',
);
// « Tester une adresse » (issue #1831): a diagnosis, nothing sent and
// nothing stored. POST with a JSON body so the address typed never sits in
// a URL, and therefore in no access log.
$router->addRoute(
    'POST',
    '/config/courrier-sortant/acheminement/tester',
    \Core\Http\Controller\OutboundMailRoutingTestController::class,
    'diagnose',
    'superadmin',
);
$router->addRoute(
    'GET',
    '/config/courrier-sortant/authentification',
    \Core\Http\Controller\OutboundMailController::class,
    'authentication',
    'superadmin',
    ['label' => 'Authentification', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Courrier sortant', 'path' => '/config/courrier-sortant']]],
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/authentification',
    \Core\Http\Controller\OutboundMailController::class,
    'saveAuthentication',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/authentification/dns',
    \Core\Http\Controller\OutboundMailController::class,
    'checkDns',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/authentification/cle-dkim',
    \Core\Http\Controller\OutboundMailController::class,
    'regenerateDkimKey',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/authentification/verification',
    \Core\Http\Controller\OutboundMailController::class,
    'verifyReturns',
    'superadmin',
);
$router->addRoute(
    'GET',
    '/config/courrier-sortant/sonde',
    \Core\Http\Controller\OutboundMailController::class,
    'probe',
    'superadmin',
    ['label' => 'Sonde', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Courrier sortant', 'path' => '/config/courrier-sortant']]],
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/sonde/envoi',
    \Core\Http\Controller\OutboundMailController::class,
    'sendProbe',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/sonde/verdict',
    \Core\Http\Controller\OutboundMailController::class,
    'recordProbeVerdict',
    'superadmin',
);
// Capture suspendue (issue #1469): a test sandbox still armed and no
// longer acting holds real sending shut, and this is where a superadmin
// decides. Reached from its attention point, never from a menu.
$router->addRoute(
    'GET',
    '/config/capture-suspendue',
    \Core\Http\Controller\SandboxLossController::class,
    'index',
    'superadmin',
    ['label' => 'Capture suspendue', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute(
    'POST',
    '/config/capture-suspendue/reouverture',
    \Core\Http\Controller\SandboxLossController::class,
    'release',
    'superadmin',
);
// Rebonds (roadmap IT-05).
$router->addRoute(
    'GET',
    '/config/courrier-sortant/rebonds',
    \Core\Http\Controller\OutboundMailController::class,
    'bounces',
    'superadmin',
    // Without a label the breadcrumb stops at the home icon and
    // `HelpPageLinkResolver` skips the route, so the help topic written
    // for this exact path gets no link from it.
    ['label' => 'Rebonds', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Courrier sortant', 'path' => '/config/courrier-sortant']]],
);
// Rapports DMARC (roadmap IT-06).
$router->addRoute(
    'GET',
    '/config/courrier-sortant/dmarc',
    \Core\Http\Controller\OutboundMailController::class,
    'dmarc',
    'superadmin',
    // Without a label the breadcrumb stops at the home icon and
    // `HelpPageLinkResolver` skips the route, so the help topic written
    // for this exact path gets no link from it.
    ['label' => 'Rapports DMARC', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Courrier sortant', 'path' => '/config/courrier-sortant']]],
);
// Boîtes témoins (roadmap IT-07).
$router->addRoute(
    'GET',
    '/config/courrier-sortant/temoins',
    \Core\Http\Controller\OutboundMailController::class,
    'seeds',
    'superadmin',
    ['label' => 'Boîtes témoins', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Courrier sortant', 'path' => '/config/courrier-sortant']]],
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/temoins/activation',
    \Core\Http\Controller\OutboundMailController::class,
    'toggleSeeds',
    'superadmin',
);
// D13's « appliquer » button, and the switch that does without it.
$router->addRoute(
    'POST',
    '/config/courrier-sortant/temoins/routage',
    \Core\Http\Controller\OutboundMailController::class,
    'routeSeeds',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/temoins/routage-automatique',
    \Core\Http\Controller\OutboundMailController::class,
    'toggleRouting',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/rebonds/{id}/reprise',
    \Core\Http\Controller\OutboundMailController::class,
    'unblockBounce',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/relance',
    \Core\Http\Controller\OutboundMailController::class,
    'relaunch',
    'superadmin',
);
$router->addRoute(
    'GET',
    '/config/courrier-sortant/fournisseurs/nouveau',
    \Core\Http\Controller\OutboundMailController::class,
    'createForm',
    'superadmin',
    ['label' => 'Nouveau fournisseur', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Courrier sortant', 'path' => '/config/courrier-sortant']]],
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/fournisseurs',
    \Core\Http\Controller\OutboundMailController::class,
    'create',
    'superadmin',
);
$router->addRoute(
    'GET',
    '/config/courrier-sortant/fournisseurs/{id}',
    \Core\Http\Controller\OutboundMailController::class,
    'editForm',
    'superadmin',
    ['label' => 'Fournisseur', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Courrier sortant', 'path' => '/config/courrier-sortant']]],
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/fournisseurs/{id}',
    \Core\Http\Controller\OutboundMailController::class,
    'update',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/courrier-sortant/fournisseurs/{id}/suppression',
    \Core\Http\Controller\OutboundMailController::class,
    'delete',
    'superadmin',
);

// « Stockage » — the locations this site writes its files to.
//
// In the core and superadmin for the reason that puts the model in the
// core (D1): backups are core and cannot depend on a module. These
// routes come from `/config/gallery/locations/*`; an installation
// without a gallery had until now no way to declare a destination at
// all.
//
// `/emplacements/nouveau` is declared BEFORE `/emplacements/{id}/…`:
// literal before wildcard is the safe order (§7.1), and an `{id}`
// captures nothing but digits anyway (SECURITY.md §35).
$router->addRoute(
    'GET',
    '/config/stockage',
    \Core\Http\Controller\StorageConfigController::class,
    'dashboard',
    'superadmin',
    ['label' => 'Stockage', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute(
    'GET',
    '/config/stockage/emplacements',
    \Core\Http\Controller\StorageConfigController::class,
    'locations',
    'superadmin',
    ['label' => 'Emplacements', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Stockage', 'path' => '/config/stockage']]],
);
$router->addRoute(
    'GET',
    '/config/stockage/emplacements/nouveau',
    \Core\Http\Controller\StorageConfigController::class,
    'create',
    'superadmin',
    ['label' => 'Nouvel emplacement', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Stockage', 'path' => '/config/stockage'],
            ['label' => 'Emplacements', 'path' => '/config/stockage/emplacements']]],
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements',
    \Core\Http\Controller\StorageConfigController::class,
    'store',
    'superadmin',
);
$router->addRoute(
    'GET',
    '/config/stockage/emplacements/{id}/modification',
    \Core\Http\Controller\StorageConfigController::class,
    'edit',
    'superadmin',
    ['label' => "Modifier l'emplacement", 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Stockage', 'path' => '/config/stockage'],
            ['label' => 'Emplacements', 'path' => '/config/stockage/emplacements']]],
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}',
    \Core\Http\Controller\StorageConfigController::class,
    'update',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}/suppression',
    \Core\Http\Controller\StorageConfigController::class,
    'delete',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}/defaut',
    \Core\Http\Controller\StorageConfigController::class,
    'setDefault',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}/test',
    \Core\Http\Controller\StorageConfigController::class,
    'test',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}/protection',
    \Core\Http\Controller\StorageConfigController::class,
    'saveProtection',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}/protection/suppression',
    \Core\Http\Controller\StorageConfigController::class,
    'deleteProtection',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}/protection/rapatriement',
    \Core\Http\Controller\StorageConfigController::class,
    'repatriate',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/test-connexion',
    \Core\Http\Controller\StorageConfigController::class,
    'testConnection',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/expliquer-erreur-s3',
    \Core\Http\Controller\StorageConfigController::class,
    'explainS3Error',
    'superadmin',
);

// Connecting a Google Drive account to a location (IT-05).
//
// **`superadmin`, like every other route on this page**, and the callback
// is not an exception to it: it arrives as a redirect from Google rather
// than from a form, which is exactly why it is worth saying — an
// unauthenticated callback that writes a refresh token is a route where
// anybody able to compose a URL decides which Google account this site
// writes to. The `state` checked against the session sits on top of that
// floor; it does not replace it.
//
// The return address carries no identifier, deliberately: it has to match
// the value registered in the operator's Google console character for
// character, and a path holding a location id would stop matching the day
// they declared a second destination (GoogleDriveConnectionController::
// REDIRECT_PATH). Which location the answer belongs to travels in the
// session beside the single-use state.
//
// That path is spelled out here rather than read from the constant,
// because the authorization matrix parses this file as TEXT — an
// expression where it expects a literal is a route it cannot see, and
// `scripts/authz-support.php` refuses to audit an incomplete list rather
// than audit it wrongly. The two spellings are held together by
// Tests\Security\RemoteBackupSecrecyTest instead.
$router->addRoute(
    'GET',
    '/config/stockage/google/retour',
    \Core\Http\Controller\GoogleDriveConnectionController::class,
    'callback',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}/google/identifiants',
    \Core\Http\Controller\GoogleDriveConnectionController::class,
    'saveCredentials',
    'superadmin',
);
$router->addRoute(
    'GET',
    '/config/stockage/emplacements/{id}/google/raccordement',
    \Core\Http\Controller\GoogleDriveConnectionController::class,
    'connect',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}/google/deraccordement',
    \Core\Http\Controller\GoogleDriveConnectionController::class,
    'disconnect',
    'superadmin',
);
// Repairing a location whose folder went missing (#832): attaching a
// folder that exists, or creating a new one — two explicit acts, neither
// of which a rename, a reconnection or a restore performs on its own.
$router->addRoute(
    'GET',
    '/config/stockage/emplacements/{id}/google/dossier-existant',
    \Core\Http\Controller\GoogleDriveConnectionController::class,
    'attachFolderForm',
    'superadmin',
    ['label' => 'Rattacher un dossier existant', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Stockage', 'path' => '/config/stockage'],
            ['label' => 'Emplacements', 'path' => '/config/stockage/emplacements']]],
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}/google/dossier-existant',
    \Core\Http\Controller\GoogleDriveConnectionController::class,
    'attachFolder',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/stockage/emplacements/{id}/google/nouveau-dossier',
    \Core\Http\Controller\GoogleDriveConnectionController::class,
    'createFolder',
    'superadmin',
);

// Member pages
$router->addRoute(
    'GET',
    '/members/{id}',
    MemberController::class,
    'show',
    'identified',
    ['label' => 'Membre', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ANIMES)]],
);
$router->addRoute('POST', '/members/{id}/scout-year-offset', MemberController::class, 'updateScoutYearOffset', 'chief');
$router->addRoute('POST', '/members/{id}/departure', MemberController::class, 'updateDeparture', 'admin');
// Member page "Adresses email" — self-service only, no chief/admin route
// exists for this (Core\Http\Controller\MemberEmailAddressController
// re-verifies self access on every action regardless of role_min).
$router->addRoute(
    'POST',
    '/members/{id}/emails',
    \Core\Http\Controller\MemberEmailAddressController::class,
    'add',
    'identified',
);
$router->addRoute(
    'POST',
    '/members/{id}/emails/{email_id}/resend',
    \Core\Http\Controller\MemberEmailAddressController::class,
    'resend',
    'identified',
);
$router->addRoute(
    'POST',
    '/members/{id}/emails/{email_id}/reactivate',
    \Core\Http\Controller\MemberEmailAddressController::class,
    'reactivate',
    'identified',
);
$router->addRoute(
    'POST',
    '/members/{id}/emails/{email_id}/restore-group-mail',
    \Core\Http\Controller\MemberEmailAddressController::class,
    'restoreGroupMail',
    'identified',
);
$router->addRoute(
    'POST',
    '/members/{id}/emails/{email_id}/delete',
    \Core\Http\Controller\MemberEmailAddressController::class,
    'delete',
    'identified',
);
// Lifting a block the SITE placed after bounces (roadmap IT-05, D19) —
// its own route rather than a flag on `reactivate`, because the two undo
// decisions taken by two different people.
$router->addRoute(
    'POST',
    '/members/{id}/emails/{email_id}/bounce-unblock',
    \Core\Http\Controller\MemberEmailAddressController::class,
    'unblockBounce',
    'identified',
);
// The confirmation link's target — public, unauthenticated, same reasoning
// as /auth/verify and /password-reset/{id}. The GET only renders a confirm
// page (prefetch-safe); the POST behind its button is what confirms.
$router->addRoute(
    'GET',
    '/members/emails/confirm/{id}',
    \Core\Http\Controller\MemberEmailAddressController::class,
    'confirm',
    'public',
);
$router->addRoute(
    'POST',
    '/members/emails/confirm/{id}',
    \Core\Http\Controller\MemberEmailAddressController::class,
    'confirmPost',
    'public',
);
// The email-detail route (/members/{id}/emails/{recipient_id}) is
// registered inside the mass_mail module block below (module-owned data,
// core only ever links to it) — it doesn't exist at all when mass_mail is
// disabled.

// Configuration mode — widened from superadmin to admin (chief d'unité)
// alongside the /config/general toggle page's own menu move; the real
// enforcement point is Core\View\ConfigurationMode::activate()/isActive(),
// widened the same way — this route_min only gets an admin session in the
// door before that.
$router->addRoute('POST', '/config-mode/activate', ConfigModeController::class, 'activate', 'admin');
$router->addRoute('POST', '/config-mode/deactivate', ConfigModeController::class, 'deactivate', 'admin');
$router->addRoute('POST', '/config/premiers-pas/masquer', FirstStepsController::class, 'dismiss', 'superadmin');

// Editable content API — both routes are role_min: admin, deliberately
// less strict than the Configuration menu. Neither is authorized by being
// in that menu: the authorization comes from the HOST page, and every host
// of either endpoint is already an admin page.
//   - /api/editable-content backs configuration mode's in-place editing,
//     whose real enforcement point is Core\View\ConfigurationMode::
//     isActive() — widened to admin when the toggle moved to "Espace chefs
//     d'U" (see /config-mode/activate above). Left at superadmin, this
//     route 403'd precisely the chief d'unité the toggle had just been
//     opened to, on save.
//   - /api/rich-text-content backs partials/rich_text_field.html.twig on
//     admin pages that manage their own rich-text items (banner config,
//     registration config, the leadership module's unit note) — all of
//     them role_min: admin pages of the Espace chefs d'U menu.
// A chief, one level below, is still refused by the RBAC guard on both.
$router->addRoute('POST', '/api/editable-content', EditableContentController::class, 'update', 'admin');
$router->addRoute('POST', '/api/rich-text-content', EditableContentController::class, 'updateField', 'admin');

// Contextual help (Core\Help, ARCHITECTURE.md §8.64). Both routes are
// role_min: public — HelpService's own role filter is the per-topic gate
// (a below-role topic 404s exactly like an unknown id). `parents` stays
// empty on purpose: the help belongs to no menu, and a `parents` entry
// that matches no MenuBuilder label renders as dead text (design.md §7.3).
$router->addRoute(
    'GET',
    '/aide',
    \Core\Http\Controller\HelpController::class,
    'index',
    'public',
    ['label' => 'Aide', 'parents' => []],
);
// BEFORE /aide/{topic}, and this order is the whole wiring: Router::
// resolve() keeps the FIRST route that matches, so the topic route
// registered after it would otherwise swallow /aide/assistant and answer
// 404 for a topic nobody wrote. Core\Help\HelpFrontMatterParser reserves
// the id 'assistant' from the other side, so a topic can never claim it.
$router->addRoute(
    'GET',
    '/aide/assistant',
    \Core\Http\Controller\HelpAssistantController::class,
    'page',
    'chief',
    ['label' => 'Assistant', 'parents' => [], 'ancestors' => [['label' => 'Aide', 'path' => '/aide']]],
);
$router->addRoute(
    'GET',
    '/aide/{topic}',
    \Core\Http\Controller\HelpController::class,
    'show',
    'public',
    ['label' => 'Aide', 'parents' => [], 'ancestors' => [['label' => 'Aide', 'path' => '/aide']]],
);
// The endpoint both surfaces post to. role_min: chief like the page —
// the local search stays public, the assistant does not (locked
// decision D4).
$router->addRoute('POST', '/api/aide/assistant', \Core\Http\Controller\HelpAssistantController::class, 'ask', 'chief');

// « Le saviez-vous ? » (ARCHITECTURE.md §8.95). role_min: identified —
// the dialog is only ever offered to somebody signed in, and the account
// it records against is the session's, never a value in the payload. A
// CSRF token is mandatory like on every other POST of this site
// (SECURITY.md §4; the GitHub webhook is the single exception).
$router->addRoute(
    'POST',
    '/api/aide/decouverte',
    \Core\Http\Controller\HelpDiscoveryController::class,
    'record',
    'identified'
);

// Cookie consent
$router->addRoute(
    'GET',
    '/cookies',
    CookieController::class,
    'preferences',
    'public',
    ['label' => 'Préférences cookies', 'parents' => []],
);
$router->addRoute('POST', '/cookies/save', CookieController::class, 'save', 'public');
$router->addRoute('POST', '/cookies/accept-all', CookieController::class, 'acceptAll', 'public');
$router->addRoute('POST', '/cookies/reject-all', CookieController::class, 'rejectAll', 'public');

// File serving
// {file}, not {id}: the segment is the file's opaque public id (issue
// #1109), and Router::placeholderPattern() holds an id-named placeholder
// to digits.
$router->addRoute('GET', '/files/{file}', FileController::class, 'serve', 'public');
$router->addRoute('GET', '/files/{file}/thumbnail', FileController::class, 'thumbnail', 'public');
// Registered after the literal /thumbnail route above so that path stays
// reachable — Router::resolve() matches in registration order and a
// {variant} wildcard would otherwise happily swallow it too. Serves a
// pre-generated derivative (Core\Photo\ImageVariantService) through the
// same FileAccessGuard/journal path as serve() — see
// Core\Http\Controller\FileController::variant()'s own docblock.
$router->addRoute('GET', '/files/{file}/{variant}', FileController::class, 'variant', 'public');
// Offline mode pre-download manifest — every page/image URL it lists is
// guarded exactly like any other request once actually fetched; this
// endpoint itself only lists candidates. role_min: public — see
// Core\Http\Controller\OfflineController::manifest()'s own docblock for
// why floating this above the content's own self-limiting role filter
// would add nothing.
$router->addRoute('GET', '/api/offline/manifest', OfflineController::class, 'manifest', 'public');

// Pages after the first of an entity's change history (Core\Audit). The
// 'chief' here is a floor, not the decision: Core\Audit\
// AuditAccessResolver asks the owning module whether this visitor may
// read THIS entity, and refuses any entity type nobody registered.
$router->addRoute(
    'GET',
    '/api/audit/{entity_type}/{entity_id}',
    \Core\Http\Controller\AuditController::class,
    'page',
    'chief',
);
// Deployment/version check — see Core\Http\Controller\VersionController's
// own docblock for why role_min is deliberately public here.
$router->addRoute('GET', '/api/version', VersionController::class, 'index', 'public');

// Generic short-URL redirector (Core\Url)
$router->addRoute('GET', '/s/{code}', ShortUrlController::class, 'resolve', 'public');

// A document the installed application put aside instead of letting the
// window land on it (Core\File\Held\HeldDocumentService, issue #502).
// Both public: the browser one because the phone's browser has none of
// the app's session and the key is the whole authorisation (one use,
// five minutes), the application one because it checks something
// narrower than a role — the very session that caused the hold. The
// literal /telecharger/ route first: a {token} matches one segment only,
// so the order is not load-bearing, but it reads as the rule it is.
$router->addRoute(
    'GET',
    '/document/telecharger/{token}',
    \Core\Http\Controller\HeldDocumentController::class,
    'download',
    'public'
);
$router->addRoute('GET', '/document/{token}', \Core\Http\Controller\HeldDocumentController::class, 'browser', 'public');

// File upload — role_min is deliberately loosened to `identified` so a
// member can upload their own photo from the member page outside
// configuration mode; UploadController::isUploadAuthorized() is the real
// authorization boundary per context (still effectively superadmin-only
// for every context except member_photo — see that method's docblock).
$router->addRoute(
    'GET',
    '/upload',
    UploadController::class,
    'index',
    'identified',
    ['label' => 'Envoyer un fichier', 'parents' => []],
);
$router->addRoute('POST', '/upload', UploadController::class, 'store', 'identified');

// Installable PWA (Lot 1) — all public: a manifest, its icons, and the
// offline fallback are all fetched with no session at all (an installed
// app's home-screen icon lookup, or a navigation with no network).
// /pwa/icon-{size}.png also now serves the unit-logo feature's favicon
// PNG sizes (16/32/48) and footer logo (64), not just the original four
// PWA sizes — same route, same "no session" reasoning, kept unrenamed
// since only base.html.twig/the manifest response ever reference it (see
// Core\Http\Controller\PwaController::icon()'s own docblock).
$router->addRoute('GET', '/manifest.webmanifest', \Core\Http\Controller\PwaController::class, 'manifest', 'public');
$router->addRoute('GET', '/pwa/icon-{size}.png', \Core\Http\Controller\PwaController::class, 'icon', 'public');
$router->addRoute('GET', '/favicon.ico', \Core\Http\Controller\PwaController::class, 'favicon', 'public');
$router->addRoute('GET', '/offline', \Core\Http\Controller\PwaController::class, 'offline', 'public');

// What search engines are asked to leave alone.
$router->addRoute('GET', '/robots.txt', \Core\Http\Controller\RobotsController::class, 'index', 'public');
// And what they are offered (#2191).
$router->addRoute('GET', '/sitemap.xml', \Core\Http\Controller\SitemapController::class, 'index', 'public');

// Setup routes (admin, but bypassed when not initialized)
$router->addRoute(
    'GET',
    '/setup',
    SetupController::class,
    'index',
    'superadmin',
    ['label' => 'Installation & serveur', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute('POST', '/setup/verify-token', SetupController::class, 'verifyToken', 'superadmin');
$router->addRoute('POST', '/setup/test-db', SetupController::class, 'testDatabase', 'superadmin');
$router->addRoute('POST', '/setup/install-database', SetupController::class, 'installDatabase', 'superadmin');
$router->addRoute('POST', '/setup/backup-and-empty-db', SetupController::class, 'backupAndEmptyDatabase', 'superadmin');
$router->addRoute('GET', '/setup/download-backup', SetupController::class, 'downloadBackup', 'superadmin');
$router->addRoute('POST', '/setup/save', SetupController::class, 'save', 'superadmin');
$router->addRoute('GET', '/setup/dns', SetupController::class, 'checkDns', 'superadmin');
$router->addRoute('POST', '/setup/test-email', SetupController::class, 'testEmail', 'superadmin');
$router->addRoute('POST', '/setup/generate-dkim-key', SetupController::class, 'generateDkimKey', 'superadmin');
$router->addRoute('GET', '/setup/cron-status', SetupController::class, 'cronStatus', 'superadmin');

// Import
$router->addRoute(
    'GET',
    '/admin/import',
    ImportController::class,
    'index',
    'admin',
    ['label' => 'Import Desk', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)]],
);
$router->addRoute('POST', '/admin/import', ImportController::class, 'import', 'admin');
$router->addRoute(
    'GET',
    '/admin/import/historique',
    ImportController::class,
    'history',
    'admin',
    ['label' => 'Historique des imports', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)],
        'ancestors' => [['label' => 'Import Desk', 'path' => '/admin/import']]]
);
$router->addRoute(
    'GET',
    '/admin/import/{id}/rapport',
    ImportController::class,
    'report',
    'admin',
    ['label' => "Rapport d'import", 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)],
        'ancestors' => [['label' => 'Import Desk', 'path' => '/admin/import'],
            ['label' => 'Historique des imports', 'path' => '/admin/import/historique']]]
);
$router->addRoute(
    'GET',
    '/admin/points-attention',
    \Core\Http\Controller\AttentionController::class,
    'index',
    'admin',
    ['label' => "Points d'attention", 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)]],
);
$router->addRoute(
    'GET',
    '/admin/doublons',
    \Core\Http\Controller\DuplicateMemberController::class,
    'index',
    'admin',
    ['label' => 'Fiches en double', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)],
        'ancestors' => [['label' => "Points d'attention", 'path' => '/admin/points-attention']]]
);
$router->addRoute(
    'POST',
    '/admin/doublons/rechercher',
    \Core\Http\Controller\DuplicateMemberController::class,
    'search',
    'admin',
);
$router->addRoute(
    'POST',
    '/admin/doublons/{id}/fusionner',
    \Core\Http\Controller\DuplicateMemberController::class,
    'merge',
    'admin',
);
$router->addRoute(
    'POST',
    '/admin/doublons/{id}/distinctes',
    \Core\Http\Controller\DuplicateMemberController::class,
    'markDistinct',
    'admin',
);

// Journal
$router->addRoute(
    'GET',
    '/admin/journal',
    JournalController::class,
    'index',
    'admin',
    ['label' => 'Journal', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)]],
);

// Scout year navigation and transition
$router->addRoute(
    'GET',
    '/admin/members',
    MemberSearchController::class,
    'index',
    'admin',
    ['label' => 'Membres', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)]],
);
$router->addRoute('GET', '/admin/members/export', MemberSearchController::class, 'export', 'admin');
// Membres › Sécurité de la connexion (issue #2261, decision D7): the roles the
// connexion renforcée is required of. A sub-page of Membres, no menu entry.
$router->addRoute(
    'GET',
    '/admin/members/securite',
    \Core\Member\Controller\MemberSignInController::class,
    'requirement',
    'admin',
    ['label' => 'Sécurité de la connexion', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)],
        'ancestors' => [['label' => 'Membres', 'path' => '/admin/members']]]
);
$router->addRoute(
    'POST',
    '/admin/members/securite',
    \Core\Member\Controller\MemberSignInController::class,
    'saveRequirement',
    'admin'
);
// The « Connexion » card of a member's page (D16): unlock a member who lost
// their phone or their password. Never on one's own account (the service).
$router->addRoute(
    'POST',
    '/admin/members/{id}/connexion/{account_id}/retirer-application',
    \Core\Member\Controller\MemberSignInController::class,
    'removeApp',
    'admin'
);
$router->addRoute(
    'POST',
    '/admin/members/{id}/connexion/{account_id}/reinitialiser-mot-de-passe',
    \Core\Member\Controller\MemberSignInController::class,
    'resetPassword',
    'admin'
);
// Declared after /export on purpose. {id} only ever matches digits
// (Router::placeholderPattern), so "export" could not be read as one —
// but registration order is what the reader checks first, and the
// neighbouring temporary-access routes below already depend on it.
$router->addRoute(
    'GET',
    '/admin/members/{id}',
    MemberSearchController::class,
    'show',
    'admin',
    ['label' => 'Membre', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)],
        'ancestors' => [['label' => 'Membres', 'path' => '/admin/members']]]
);
// Temporary member override (ARCHITECTURE.md §8.42). The static "remove"
// path is registered BEFORE the parameterised "add" one: Router::resolve()
// is first-match-wins and both patterns are four segments deep, so
// registration order is what keeps /admin/members/temporary-access/remove
// from being read as {id} = "temporary-access".
// Notes internes on a member's page (role_min: admin — the page's own
// floor; only the Staff d'Unité and the superadmin reach these). The
// fourth segment is the literal "notes", so none of these collides with
// the temporary-access routes below whatever the registration order.
$router->addRoute('POST', '/admin/members/{id}/notes', MemberSearchController::class, 'addNote', 'admin');
$router->addRoute('POST', '/admin/members/{id}/notes/{note_id}', MemberSearchController::class, 'updateNote', 'admin');
$router->addRoute(
    'POST',
    '/admin/members/{id}/notes/{note_id}/delete',
    MemberSearchController::class,
    'deleteNote',
    'admin',
);
// Private documents on a member's sheet (ARCHITECTURE.md §8.3's Staff
// d'Unité bypass). Same `admin` floor as the page and as the bypass
// itself — never `chief`.
$router->addRoute(
    'POST',
    '/admin/members/{id}/documents/{document_id}/renvoyer',
    MemberSearchController::class,
    'resendDocument',
    'admin',
);
$router->addRoute(
    'POST',
    '/admin/members/temporary-access/remove',
    TemporaryMemberController::class,
    'remove',
    'admin',
);
$router->addRoute('POST', '/admin/members/{id}/temporary-access', TemporaryMemberController::class, 'add', 'admin');
// « Ajouter à mes contacts » on a member's page: the vCard file and the QR
// code of the same card (Core\Contact, ARCHITECTURE.md §8.115). Same
// `admin` floor as the page that offers them — the button exists nowhere
// else, and neither does the data.
//
// No dot in either path on purpose: Router::matchPath() interpolates a
// route pattern straight into a regex without escaping it, so a literal
// `.` would match any character. The file's name is carried by
// Content-Disposition, which is what a browser reads anyway.
$router->addRoute(
    'GET',
    '/admin/members/{id}/contact-vcard',
    \Core\Contact\Controller\MemberContactController::class,
    'vcard',
    'admin',
);
$router->addRoute(
    'GET',
    '/admin/members/{id}/contact-qr',
    \Core\Contact\Controller\MemberContactController::class,
    'qrCode',
    'admin',
);
$router->addRoute(
    'GET',
    '/admin/scout-year',
    ScoutYearController::class,
    'index',
    'admin',
    ['label' => 'Année scoute', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)]],
);
$router->addRoute('POST', '/admin/scout-year/preview', ScoutYearController::class, 'preview', 'admin');
$router->addRoute('POST', '/admin/scout-year/clear-preview', ScoutYearController::class, 'clearPreview', 'admin');
$router->addRoute('POST', '/admin/scout-year/activate-staff', ScoutYearController::class, 'activateStaff', 'admin');
$router->addRoute('POST', '/admin/scout-year/deactivate-staff', ScoutYearController::class, 'deactivateStaff', 'admin');
$router->addRoute('POST', '/admin/scout-year/activate-public', ScoutYearController::class, 'activatePublic', 'admin');
$router->addRoute('POST', '/admin/scout-year/step', ScoutYearController::class, 'toggleStep', 'admin');

// Settings
$router->addRoute(
    'GET',
    '/config/settings',
    SettingsController::class,
    'index',
    'superadmin',
    ['label' => 'Paramètres', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute('POST', '/config/settings/update', SettingsController::class, 'update', 'superadmin');
$router->addRoute('POST', '/config/settings/logo-delete', SettingsController::class, 'deleteLogo', 'superadmin');
$router->addRoute(
    'POST',
    '/config/settings/logo-notify-ios',
    SettingsController::class,
    'notifyIosLogoUpdate',
    'superadmin',
);

// Support (Core\Statistics, Core\Support — ARCHITECTURE.md §8.47/§8.48)
$router->addRoute(
    'GET',
    '/config/support',
    SupportController::class,
    'index',
    'superadmin',
    ['label' => 'Diagnostic', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);

// Synchronisation des contacts (Core\Contact\Device, ARCHITECTURE.md
// §8.117) — the site-wide cut-out and every device of every account.
// `superadmin`, like every other page of the Configuration menu.
$router->addRoute(
    'GET',
    '/config/synchronisation-contacts',
    \Core\Contact\Controller\ContactSyncConfigController::class,
    'index',
    'superadmin',
    ['label' => 'Synchronisation des contacts',
        'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute(
    'POST',
    '/config/synchronisation-contacts/switch',
    \Core\Contact\Controller\ContactSyncConfigController::class,
    'toggle',
    'superadmin'
);
$router->addRoute(
    'POST',
    '/config/synchronisation-contacts/{id}/revoke',
    \Core\Contact\Controller\ContactSyncConfigController::class,
    'revoke',
    'superadmin'
);
$router->addRoute('POST', '/config/support/statistics', SupportController::class, 'saveStatistics', 'superadmin');
$router->addRoute('POST', '/config/support/measure', SupportController::class, 'startMeasurement', 'superadmin');
$router->addRoute('POST', '/config/support/measure/stop', SupportController::class, 'stopMeasurement', 'superadmin');
$router->addRoute(
    'POST',
    '/config/support/statistics/test',
    SupportController::class,
    'sendTestStatistics',
    'superadmin',
);
$router->addRoute('POST', '/config/support/package', SupportController::class, 'generatePackage', 'superadmin');
// One support ticket, sent now (roadmap IT-25). Same floor as the rest of
// the page: a ticket carries this installation's identity, and who may
// speak for the installation is a superadmin question.
$router->addRoute('POST', '/config/support/ticket', SupportController::class, 'sendTicket', 'superadmin');
// The archive, on its own call (roadmap IT-26): an upload that times out
// must never take the ticket with it.
$router->addRoute('POST', '/config/support/ticket/archive', SupportController::class, 'sendArchive', 'superadmin');
$router->addRoute('GET', '/api/support/package-status/{id}', SupportController::class, 'packageStatus', 'superadmin');

// Scheduled actions
$router->addRoute(
    'GET',
    '/config/scheduled',
    ScheduledActionsController::class,
    'index',
    'superadmin',
    ['label' => 'Actions planifiées', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
// Configuration > Maintenance — sub-pages sharing one rail (issue #619,
// docs/chantiers/CHANTIER-maintenance.md), Santé de l'hébergement being the
// landing one at /config/maintenance.
//
// **Every maintenance route is `superadmin`**, the POSTs and the /api/ ones
// as much as the pages — it is the verb that acts. The Configuration menu
// has that floor (MenuBuilder), but sixteen of these routes and the
// Maintenance entry itself said `admin`, so a chef d'unité who never saw
// the menu reached backups, restore's status and the off-site phrase by
// typing the address. Tests\Core\Http\MaintenanceRbacTest reads
// the floors from this file.
$router->addRoute(
    'GET',
    '/config/maintenance',
    MaintenanceController::class,
    'index',
    'superadmin',
    ['label' => 'Maintenance', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute(
    'GET',
    '/config/maintenance/pare-feu',
    \Core\Http\Controller\FirewallController::class,
    'index',
    'superadmin',
    [
        'label' => 'Pare-feu',
        'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Maintenance', 'path' => '/config/maintenance']],
    ],
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/mode',
    \Core\Http\Controller\FirewallController::class,
    'changeMode',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/lever',
    \Core\Http\Controller\FirewallController::class,
    'lift',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/adresses/ajouter',
    \Core\Http\Controller\FirewallController::class,
    'allow',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/adresses/retirer',
    \Core\Http\Controller\FirewallController::class,
    'disallow',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/second-avis/crowdsec',
    \Core\Http\Controller\FirewallSecondOpinionController::class,
    'saveCrowdSec',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/second-avis/crowdsec/tester',
    \Core\Http\Controller\FirewallSecondOpinionController::class,
    'testCrowdSec',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/second-avis/crowdsec/retirer',
    \Core\Http\Controller\FirewallSecondOpinionController::class,
    'removeCrowdSec',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/second-avis/service',
    \Core\Http\Controller\FirewallSecondOpinionController::class,
    'chooseService',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/second-avis/cle',
    \Core\Http\Controller\FirewallSecondOpinionController::class,
    'saveKey',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/second-avis/cle/tester',
    \Core\Http\Controller\FirewallSecondOpinionController::class,
    'testKey',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/second-avis/cle/retirer',
    \Core\Http\Controller\FirewallSecondOpinionController::class,
    'removeKey',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/pare-feu/second-avis/seuil',
    \Core\Http\Controller\FirewallSecondOpinionController::class,
    'changeThreshold',
    'superadmin',
);
$router->addRoute(
    'GET',
    '/config/maintenance/mise-a-jour',
    MaintenanceController::class,
    'updatePage',
    'superadmin',
    ['label' => 'Mise à jour', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Maintenance', 'path' => '/config/maintenance']]],
);
$router->addRoute(
    'GET',
    '/config/maintenance/sauvegarde-manuelle',
    MaintenanceController::class,
    'manualBackupPage',
    'superadmin',
    ['label' => 'Sauvegarde manuelle', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Maintenance', 'path' => '/config/maintenance']]],
);
$router->addRoute(
    'GET',
    '/config/maintenance/sauvegarde-automatique',
    MaintenanceController::class,
    'automaticBackupPage',
    'superadmin',
    ['label' => 'Sauvegarde automatique', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Maintenance', 'path' => '/config/maintenance']]],
);
$router->addRoute(
    'GET',
    '/config/maintenance/sauvegardes-recentes',
    MaintenanceController::class,
    'recentBackupsPage',
    'superadmin',
    ['label' => 'Sauvegardes récentes', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Maintenance', 'path' => '/config/maintenance']]],
);
$router->addRoute(
    'GET',
    '/config/maintenance/reinitialisation',
    MaintenanceController::class,
    'resetPage',
    'superadmin',
    ['label' => 'Réinitialisation', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Maintenance', 'path' => '/config/maintenance']]],
);
// « Ignorer » on the « Connexion sécurisée » line of Santé de
// l'hébergement (#751): clears the browser-observed insecure-access state,
// which cannot be proven and so must be dismissible.
$router->addRoute(
    'POST',
    '/config/maintenance/connexion-securisee/ignorer',
    \Core\Http\Controller\SecureContextController::class,
    'dismiss',
    'superadmin'
);
$router->addRoute(
    'POST',
    '/config/maintenance/backup/full',
    MaintenanceController::class,
    'createFullBackup',
    'superadmin'
);
// The one archive that packages the master key. Its floor is no higher
// than its neighbours' — every maintenance route is `superadmin`, and a
// stricter floor here alone would suggest the others are safe. What
// guards it beyond the role is what it produces: the passphrase length
// (Core\Maintenance\Portable\PortablePassphrase), the second envelope on
// the secrets, and a `security` journal entry naming what was asked for.
$router->addRoute(
    'POST',
    '/config/maintenance/backup/portable',
    MaintenanceController::class,
    'createPortableBackup',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/backup/auto-frequency',
    MaintenanceController::class,
    'updateAutoBackupFrequency',
    'superadmin',
);
// Same floor as every other write in the « Sauvegardes » section — the
// same person who can create a backup and download it can remove one. The
// dangerous case is not a role: it is deleting the safety net of an
// operation that is running right now, and that is refused outright by
// Core\Maintenance\BackupSafetyNet whatever the caller's role.
$router->addRoute(
    'POST',
    '/config/maintenance/backup/{id}/delete',
    MaintenanceController::class,
    'deleteBackup',
    'superadmin'
);
// The generated password of one archive (issue #619, IT-03): POST and
// journaled, like the off-site passphrase's reveal below.
$router->addRoute(
    'POST',
    '/config/maintenance/backup/{id}/password',
    MaintenanceController::class,
    'revealBackupPassword',
    'superadmin'
);
// Whether a backup's files are on the disk NOW (#847): asked by the page
// before a download link is followed, so an archive gone since the page
// loaded is said on its row rather than answered with a 404 — in a tab and
// in the installed app alike. Reads, never writes.
$router->addRoute(
    'GET',
    '/config/maintenance/backup/{id}/presence',
    MaintenanceController::class,
    'backupPresenceStatus',
    'superadmin'
);
$router->addRoute(
    'GET',
    '/api/maintenance/backup-status/{id}',
    MaintenanceController::class,
    'backupStatus',
    'superadmin'
);
$router->addRoute(
    'POST',
    '/config/maintenance/update/install',
    MaintenanceController::class,
    'installUpdate',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/update/check-now',
    MaintenanceController::class,
    'checkForUpdatesNow',
    'superadmin',
);
$router->addRoute(
    'GET',
    '/api/maintenance/update-status/{id}',
    MaintenanceController::class,
    'updateStatus',
    'superadmin'
);
$router->addRoute(
    'POST',
    '/config/maintenance/reset/settings',
    MaintenanceController::class,
    'resetSettings',
    'superadmin',
);
$router->addRoute('POST', '/config/maintenance/reset/full', MaintenanceController::class, 'fullReset', 'superadmin');
// The full reset's safety-copy password, shown before the reset erases it
// with secrets.enc (issue #619, IT-03b).
$router->addRoute(
    'POST',
    '/config/maintenance/reset/full/password',
    MaintenanceController::class,
    'revealFullResetPassword',
    'superadmin'
);
$router->addRoute(
    'POST',
    '/config/maintenance/reset/restore',
    MaintenanceController::class,
    'restoreBackup',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/restore-upload-chunk',
    MaintenanceController::class,
    'restoreUploadChunk',
    'superadmin',
);
$router->addRoute(
    'GET',
    '/api/maintenance/reset-status/{id}',
    MaintenanceController::class,
    'resetStatus',
    'superadmin'
);
$router->addRoute(
    'POST',
    '/config/maintenance/auto-update/save',
    MaintenanceController::class,
    'saveAutoUpdatePreferences',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/api/maintenance/webhook-secret',
    MaintenanceController::class,
    'generateWebhookSecret',
    'superadmin',
);

// **The off-site backup.** Which declared location the archives go to,
// and the routes that govern the phrase those archives are encrypted
// with, at the maintenance floor like the rest (issue #619). The phrase
// routes need it most of all — one shows the key to every archive this
// site has ever sent off-server, and another makes them all unreadable.
//
// The Google conversation used to sit here and moved to Configuration >
// Stockage in IT-05, because a Drive folder is a storage location now and
// its connection belongs on its own card. What is left is the
// ASSIGNMENT, which is D4: it belongs to the consumer that made it.
$router->addRoute(
    'POST',
    '/config/maintenance/remote/destination',
    RemoteBackupController::class,
    'chooseDestination',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/remote/passphrase/reveal',
    RemoteBackupController::class,
    'revealPassphrase',
    'superadmin',
);
// « Je l'ai recopiée hors du serveur » — a statement nothing can verify,
// and the only answer there is to the question the phrase raises
// (Core\Alert\Check\RemotePassphraseNotedCheck). Separate from the
// reveal route on purpose: opening the screen is not copying the phrase,
// and a reveal that cleared the warning would clear it for the reader who
// most needs it.
$router->addRoute(
    'POST',
    '/config/maintenance/remote/passphrase/confirm',
    RemoteBackupController::class,
    'confirmPassphraseNoted',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/remote/passphrase/regenerate',
    RemoteBackupController::class,
    'regeneratePassphrase',
    'superadmin',
);
// The off-site copies card (#847, part 4): the list read on the
// destination, as a fragment the page loads by itself, and restoring one
// of them — a name from that list only, never an arbitrary key.
$router->addRoute(
    'GET',
    '/config/maintenance/remote-backup/archives',
    RemoteBackupController::class,
    'archives',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/maintenance/remote-backup/restore',
    RemoteBackupController::class,
    'restoreCopy',
    'superadmin',
);
// The only public, CSRF-free route in the codebase — GitHub is a machine
// caller with no session; the HMAC-SHA256 signature (Core\Maintenance\
// GitHubWebhookService::verifySignature()) is what authenticates it
// instead. See Core\Http\Controller\WebhookController's own docblock.
$router->addRoute('POST', '/api/webhook/github', \Core\Http\Controller\WebhookController::class, 'github', 'public');

// ---------------------------------------------------------------------
// The read-only CardDAV server (Core\Contact\CardDav, ARCHITECTURE.md
// §8.118).
//
// **The second deliberate exception to SECURITY.md §4, after the webhook
// just above, and it is written down there with its scope.** Every route
// in this block is `role_min: public` and none of them verifies a CSRF
// token, for the same reason: the caller is a machine with no session to
// bind a token to. A CardDAV client speaks HTTP Basic and nothing else —
// none of this site's three human sign-in methods fits a program that
// synchronises in the background — so the credential is a device
// credential, checked by Core\Contact\Device\DeviceAuthenticator on
// EVERY request, together with the account's role, re-resolved every
// time.
//
// `public` here is the floor the guard applies, not the access the
// routes grant: the controller answers 401 to everything that does not
// carry a live credential belonging to a live admin.
//
// The router stores a method as a free string and compares it to
// REQUEST_METHOD, so PROPFIND and REPORT route like any other method
// with nothing to change in it.
$router->addRoute(
    'GET',
    '/.well-known/carddav',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'wellKnown',
    'public'
);
$router->addRoute(
    'PROPFIND',
    '/.well-known/carddav',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'wellKnown',
    'public'
);
$router->addRoute(
    'OPTIONS',
    '/carddav/',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'announce',
    'public'
);
$router->addRoute(
    'PROPFIND',
    '/carddav/',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'propfind',
    'public'
);
$router->addRoute(
    'OPTIONS',
    '/carddav/staff/',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'announce',
    'public'
);
$router->addRoute(
    'PROPFIND',
    '/carddav/staff/',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'propfind',
    'public'
);
$router->addRoute(
    'REPORT',
    '/carddav/staff/',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'report',
    'public'
);
$router->addRoute(
    'GET',
    '/carddav/staff/{member_id}.vcf',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'card',
    'public'
);
$router->addRoute(
    'PROPFIND',
    '/carddav/staff/{member_id}.vcf',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'propfind',
    'public'
);
// Desk is the source of truth and nothing travels back up. Declared
// rather than left to answer 404: a client told « no such route » keeps
// looking for somewhere to write, and one told 403 shows its user a
// read-only address book.
$router->addRoute(
    'PUT',
    '/carddav/staff/{member_id}.vcf',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'refuseWrite',
    'public'
);
$router->addRoute(
    'DELETE',
    '/carddav/staff/{member_id}.vcf',
    \Core\Contact\CardDav\Controller\CardDavController::class,
    'refuseWrite',
    'public'
);
// The hosting probe — NOT part of the exception above. `role_min: admin`,
// session-authenticated like the page that offers the button, carrying no
// device credential and reading nothing. It answers the one question a
// chef d'unité cannot otherwise answer: did this method reach PHP at all,
// or did the web server eat it first.
//
// Written out one method at a time rather than looped: the authorization
// matrix parses these calls out of this file textually
// (scripts/authz-support.php) and refuses to run when it finds fewer
// than the file contains, so a route built from a variable would be a
// route the matrix never replays.
$router->addRoute(
    'GET',
    '/api/carddav/probe',
    \Core\Contact\CardDav\Controller\CardDavProbeController::class,
    'probe',
    'admin'
);
$router->addRoute(
    'PROPFIND',
    '/api/carddav/probe',
    \Core\Contact\CardDav\Controller\CardDavProbeController::class,
    'probe',
    'admin'
);
$router->addRoute(
    'REPORT',
    '/api/carddav/probe',
    \Core\Contact\CardDav\Controller\CardDavProbeController::class,
    'probe',
    'admin'
);

// Édition du site — shrunk to just the configuration-mode toggle
// (module registry and badges split out below); moved to "Espace chefs d'U"
// in the menu (see addPage() above) and widened to admin, same as the
// /config-mode/* routes it links to — URL kept unchanged, nothing forces it
// to change.
$router->addRoute(
    'GET',
    '/config/general',
    ConfigGeneralController::class,
    'index',
    'admin',
    ['label' => 'Édition du site', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)]],
);

// Configuration > Modules — module registry (split out of Configuration
// générale, ARCHITECTURE §7.1). Stays superadmin, in the Configuration menu.
$router->addRoute(
    'GET',
    '/config/modules',
    ConfigModulesController::class,
    'index',
    'superadmin',
    ['label' => 'Modules', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute('POST', '/config/modules/toggle', ConfigModulesController::class, 'toggleModule', 'superadmin');

// Configuration > Pages de texte — the screen that creates the free-text
// pages of ARCHITECTURE.md §8.116. Every route is `superadmin`, and
// TextPageConfigController checks no role of its own: the guard here is
// the protection (SECURITY.md §3).
//
// The literal paths are declared BEFORE `/config/pages-de-texte/{id}`
// (§7.1, literal-before-wildcard). An id-named placeholder matches digits
// only (SECURITY.md §35), so `nouveau` could not have been taken for one
// anyway — the order is what keeps that true the day a placeholder's
// pattern widens.
$router->addRoute(
    'GET',
    '/config/pages-de-texte',
    \Core\Http\Controller\TextPageConfigController::class,
    'index',
    'superadmin',
    ['label' => 'Pages de texte', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute(
    'GET',
    '/config/pages-de-texte/nouveau',
    \Core\Http\Controller\TextPageConfigController::class,
    'createForm',
    'superadmin',
    ['label' => 'Nouvelle page de texte', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Pages de texte', 'path' => '/config/pages-de-texte']]],
);
$router->addRoute(
    'POST',
    '/config/pages-de-texte',
    \Core\Http\Controller\TextPageConfigController::class,
    'create',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/pages-de-texte/ordre',
    \Core\Http\Controller\TextPageConfigController::class,
    'reorder',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/pages-de-texte/activation',
    \Core\Http\Controller\TextPageConfigController::class,
    'toggleActive',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/pages-de-texte/suppression',
    \Core\Http\Controller\TextPageConfigController::class,
    'delete',
    'superadmin',
);
$router->addRoute(
    'GET',
    '/config/pages-de-texte/{id}',
    \Core\Http\Controller\TextPageConfigController::class,
    'editForm',
    'superadmin',
    ['label' => 'Modifier une page de texte', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'Pages de texte', 'path' => '/config/pages-de-texte']]],
);
$router->addRoute(
    'POST',
    '/config/pages-de-texte/{id}',
    \Core\Http\Controller\TextPageConfigController::class,
    'update',
    'superadmin',
);

// Configuration > Redirections d'URL — old links of this site
// (Core\Url\Redirect). The controller checks no role of its own: the guard
// here is the only one, on every route.
$router->addRoute(
    'GET',
    '/config/redirections',
    \Core\Http\Controller\UrlRedirectController::class,
    'index',
    'superadmin',
    ['label' => 'Redirections d\'URL', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute(
    'POST',
    '/config/redirections/lien',
    \Core\Http\Controller\UrlRedirectController::class,
    'readLink',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/redirections/verification',
    \Core\Http\Controller\UrlRedirectController::class,
    'check',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/redirections/enregistrement',
    \Core\Http\Controller\UrlRedirectController::class,
    'save',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/redirections/activation',
    \Core\Http\Controller\UrlRedirectController::class,
    'toggleActive',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/redirections/suppression',
    \Core\Http\Controller\UrlRedirectController::class,
    'delete',
    'superadmin',
);

// Espace chefs d'U > Badges — who wears which badge (issue #621). Read
// only: assigning stays on /chefs/staffs.
$router->addRoute(
    'GET',
    '/admin/badges',
    BadgeHoldersController::class,
    'current',
    'admin',
    ['label' => 'Badges', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)]],
);
$router->addRoute(
    'GET',
    '/admin/badges/annee-precedente',
    BadgeHoldersController::class,
    'previous',
    'admin',
    ['label' => 'Année précédente', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)],
        'ancestors' => [['label' => 'Badges', 'path' => '/admin/badges']]],
);
// Espace chefs d'U > Badges > Configuration — badge registry (split out of
// Configuration générale, ARCHITECTURE §8.11). It lived at /config/badges,
// superadmin, in the Configuration menu; it moved unchanged to admin
// (issue #621) — the four POSTs as much as the page.
$router->addRoute(
    'GET',
    '/admin/badges/configuration',
    BadgeConfigurationController::class,
    'index',
    'admin',
    ['label' => 'Configuration des badges', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_ADMIN)],
        'ancestors' => [['label' => 'Badges', 'path' => '/admin/badges']]],
);
$router->addRoute('POST', '/admin/badges/add', BadgeConfigurationController::class, 'addBadge', 'admin');
$router->addRoute('POST', '/admin/badges/update', BadgeConfigurationController::class, 'updateBadge', 'admin');
$router->addRoute(
    'POST',
    '/admin/badges/toggle-active',
    BadgeConfigurationController::class,
    'toggleBadgeActive',
    'admin',
);
$router->addRoute('POST', '/admin/badges/delete', BadgeConfigurationController::class, 'deleteBadge', 'admin');
// The address before the move: bookmarks and old help links land on the
// page at its new one. Same floor as its destination.
$router->addRoute('GET', '/config/badges', BadgeConfigurationController::class, 'legacyRedirect', 'admin');

// Configuration > Comptes superadmin — the accounts holding is_super_admin,
// the one administrative access that exists outside the Desk roster.
$router->addRoute(
    'GET',
    '/config/superadmins',
    SuperAdminAccountsController::class,
    'index',
    'superadmin',
    ['label' => 'Comptes superadmin', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute('POST', '/config/superadmins/add', SuperAdminAccountsController::class, 'add', 'superadmin');
$router->addRoute('POST', '/config/superadmins/revoke', SuperAdminAccountsController::class, 'revoke', 'superadmin');
$router->addRoute(
    'POST',
    '/config/superadmins/toggle-active',
    SuperAdminAccountsController::class,
    'toggleActive',
    'superadmin',
);

// RGPD configuration
$router->addRoute(
    'GET',
    '/config/rgpd',
    RgpdConfigController::class,
    'index',
    'superadmin',
    ['label' => 'RGPD', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute('POST', '/config/rgpd/save', RgpdConfigController::class, 'save', 'superadmin');
$router->addRoute('POST', '/config/rgpd/generate', RgpdConfigController::class, 'generate', 'superadmin');
$router->addRoute('GET', '/config/rgpd/generate/status', RgpdConfigController::class, 'generateStatus', 'superadmin');
$router->addRoute('POST', '/config/rgpd/reset', RgpdConfigController::class, 'reset', 'superadmin');
$router->addRoute('POST', '/config/rgpd/review', RgpdConfigController::class, 'review', 'superadmin');
$router->addRoute('POST', '/config/rgpd/draft/publish', RgpdConfigController::class, 'publishDraft', 'superadmin');
$router->addRoute('POST', '/config/rgpd/draft/discard', RgpdConfigController::class, 'discardDraft', 'superadmin');
$router->addRoute('POST', '/config/rgpd/dpo', RgpdConfigController::class, 'saveDpo', 'superadmin');
// The retention purge's preview and confirmation (RGPD chantier, IT-04).
$router->addRoute(
    'GET',
    '/config/rgpd/purge',
    \Core\Http\Controller\PrivacyRetentionController::class,
    'index',
    'superadmin',
    ['label' => 'Effacement des anciens membres', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'RGPD', 'path' => '/config/rgpd']]]
);
$router->addRoute(
    'POST',
    '/config/rgpd/purge/confirm',
    \Core\Http\Controller\PrivacyRetentionController::class,
    'confirm',
    'superadmin'
);
// The register of processing activities (RGPD chantier, IT-08): not public,
// a superadmin's like every page of Configuration > RGPD.
$router->addRoute(
    'GET',
    '/config/rgpd/registre',
    PrivacyRegisterController::class,
    'index',
    'superadmin',
    [
        'label' => 'Registre des activités de traitement',
        'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'RGPD', 'path' => '/config/rgpd']],
    ]
);
$router->addRoute(
    'POST',
    '/config/rgpd/registre/complement',
    PrivacyRegisterController::class,
    'saveComplement',
    'superadmin'
);
$router->addRoute(
    'POST',
    '/config/rgpd/registre/traitement',
    PrivacyRegisterController::class,
    'saveProcessing',
    'superadmin'
);
$router->addRoute(
    'POST',
    '/config/rgpd/registre/traitement/supprimer',
    PrivacyRegisterController::class,
    'deleteProcessing',
    'superadmin'
);
$router->addRoute('GET', '/config/rgpd/registre/excel', PrivacyRegisterController::class, 'exportExcel', 'superadmin');
$router->addRoute('GET', '/config/rgpd/registre/pdf', PrivacyRegisterController::class, 'exportPdf', 'superadmin');
// The annual review of the register and of the policy (RGPD chantier,
// IT-09): its date, the register's changes since, the confirmation.
$router->addRoute(
    'GET',
    '/config/rgpd/revue',
    PrivacyReviewController::class,
    'index',
    'superadmin',
    [
        'label' => 'Revue du registre et de la politique RGPD',
        'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'RGPD', 'path' => '/config/rgpd']],
    ]
);
$router->addRoute('POST', '/config/rgpd/revue/confirmer', PrivacyReviewController::class, 'confirm', 'superadmin');
// The data-subject requests received by another channel (RGPD chantier,
// IT-10): filed and followed, never executed here. The fixed paths are
// registered before /{id}, which only matches digits anyway.
$router->addRoute(
    'GET',
    '/config/rgpd/demandes',
    PrivacyRequestController::class,
    'index',
    'superadmin',
    ['label' => 'Demandes RGPD', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [['label' => 'RGPD', 'path' => '/config/rgpd']]]
);
$router->addRoute(
    'GET',
    '/config/rgpd/demandes/membres',
    PrivacyRequestController::class,
    'searchMembers',
    'superadmin'
);
$router->addRoute('POST', '/config/rgpd/demandes/nouvelle', PrivacyRequestController::class, 'create', 'superadmin');
$router->addRoute('POST', '/config/rgpd/demandes/suivi', PrivacyRequestController::class, 'update', 'superadmin');
$router->addRoute('POST', '/config/rgpd/demandes/note', PrivacyRequestController::class, 'addNote', 'superadmin');
// A request filed by mistake, while « Reçue » and without a note (IT-12).
$router->addRoute('POST', '/config/rgpd/demandes/supprimer', PrivacyRequestController::class, 'delete', 'superadmin');
$router->addRoute(
    'GET',
    '/config/rgpd/demandes/{id}',
    PrivacyRequestController::class,
    'show',
    'superadmin',
    [
        'label' => 'Demande RGPD',
        'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [
            ['label' => 'RGPD', 'path' => '/config/rgpd'],
            ['label' => 'Demandes', 'path' => '/config/rgpd/demandes'],
        ],
    ]
);
// The copy of the data and the erasure a request asks for (RGPD chantier,
// IT-11). Every route superadmin, the copy's status and its download too.
$router->addRoute(
    'GET',
    '/config/rgpd/demandes/{id}/copie',
    \Core\Http\Controller\PrivacyRequestCopyController::class,
    'show',
    'superadmin',
    ['label' => 'Copie des données', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [
            ['label' => 'RGPD', 'path' => '/config/rgpd'],
            ['label' => 'Demandes', 'path' => '/config/rgpd/demandes']
        ]]
);
$router->addRoute(
    'POST',
    '/config/rgpd/demandes/{id}/copie',
    \Core\Http\Controller\PrivacyRequestCopyController::class,
    'prepare',
    'superadmin'
);
$router->addRoute(
    'GET',
    '/config/rgpd/demandes/{id}/copie/etat',
    \Core\Http\Controller\PrivacyRequestCopyController::class,
    'status',
    'superadmin'
);
$router->addRoute(
    'POST',
    '/config/rgpd/demandes/{id}/copie/telecharger',
    \Core\Http\Controller\PrivacyRequestCopyController::class,
    'download',
    'superadmin'
);
$router->addRoute(
    'POST',
    '/config/rgpd/demandes/{id}/copie/supprimer',
    \Core\Http\Controller\PrivacyRequestCopyController::class,
    'discard',
    'superadmin'
);
$router->addRoute(
    'GET',
    '/config/rgpd/demandes/{id}/effacement',
    \Core\Http\Controller\PrivacyRequestErasureController::class,
    'show',
    'superadmin',
    ['label' => 'Effacement', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)],
        'ancestors' => [
            ['label' => 'RGPD', 'path' => '/config/rgpd'],
            ['label' => 'Demandes', 'path' => '/config/rgpd/demandes']
        ]]
);
$router->addRoute(
    'POST',
    '/config/rgpd/demandes/{id}/effacement',
    \Core\Http\Controller\PrivacyRequestErasureController::class,
    'execute',
    'superadmin'
);

// Staffs
$router->addRoute(
    'GET',
    '/chefs/staffs',
    StaffsController::class,
    'index',
    'intendant',
    ['label' => 'Staffs et badges', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_CHEFS)]],
);
$router->addRoute('POST', '/chefs/staffs/badge-toggle', StaffsController::class, 'toggleBadge', 'chief');
// A section's own text (#725): the controller narrows to the sections the
// account animates; chief is only the floor.
$router->addRoute('POST', '/chefs/staffs/text', StaffsController::class, 'saveSectionText', 'chief');
// The totem a staff member carries in one section this year (issue #722):
// the same people as the badges, so the same role.
$router->addRoute('POST', '/chefs/staffs/totem-de-section', StaffsController::class, 'saveSectionTotem', 'chief');
$router->addRoute(
    'GET',
    '/chefs/membres',
    \Core\Http\Controller\SectionRosterController::class,
    'index',
    'intendant',
    ['label' => 'Animés de la section', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_ESPACE_CHEFS)]],
);
$router->addRoute(
    'GET',
    '/chefs/membres/export',
    \Core\Http\Controller\SectionRosterController::class,
    'export',
    'intendant',
);
// The roll-call sheet. Same role as the page it prints — it carries less
// than the page does, not more: no contact of any kind reaches it.
$router->addRoute(
    'GET',
    '/chefs/membres/pdf',
    \Core\Http\Controller\SectionRosterController::class,
    'pdf',
    'intendant',
);
$router->addRoute(
    'POST',
    '/chefs/staffs/documents',
    \Core\Http\Controller\SectionDocumentController::class,
    'add',
    'chief',
);
$router->addRoute(
    'POST',
    '/chefs/staffs/documents/reorder',
    \Core\Http\Controller\SectionDocumentController::class,
    'reorder',
    'chief',
);
$router->addRoute(
    'POST',
    '/chefs/staffs/documents/delete',
    \Core\Http\Controller\SectionDocumentController::class,
    'delete',
    'chief',
);
$router->addRoute(
    'POST',
    '/chefs/staffs/documents/{id}',
    \Core\Http\Controller\SectionDocumentController::class,
    'update',
    'chief',
);

// Functions configuration
$router->addRoute(
    'GET',
    '/config/functions',
    FunctionsController::class,
    'index',
    'superadmin',
    ['label' => 'Correspondances Desk', 'parents' => [MenuBuilder::labelFor(MenuBuilder::MENU_CONFIGURATION)]],
);
$router->addRoute('POST', '/config/functions/update', FunctionsController::class, 'update', 'superadmin');
$router->addRoute('POST', '/config/functions/flags', FunctionsController::class, 'updateFlags', 'superadmin');
$router->addRoute(
    'POST',
    '/config/functions/section-name',
    FunctionsController::class,
    'updateSectionName',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/functions/section-email',
    FunctionsController::class,
    'updateSectionEmail',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/functions/section-visibility',
    FunctionsController::class,
    'updateSectionVisibility',
    'superadmin',
);
$router->addRoute(
    'POST',
    '/config/functions/section-color',
    FunctionsController::class,
    'updateSectionColor',
    'superadmin',
);
$router->addRoute('POST', '/config/functions/branch-url', FunctionsController::class, 'updateBranchUrl', 'superadmin');

// **The one place a route is born from a database row.** Each active
// free-text page registers its own concrete path carrying the role floor
// of the menu it was filed in, so the RBAC guard — which runs before any
// controller — is the primary protection, exactly as it is for every
// route declared above (SECURITY.md §3, ARCHITECTURE.md §2 and §8.116).
// A single `/pages/{slug}` at `role_min: public` with the check moved
// into the controller would have violated both.
//
// A page that is switched off registers nothing, which is what makes it
// answer 404 rather than 403: it does not exist, it is not forbidden.
//
// The returned list is reused twice below — for the menu entries and for
// the controller — so the whole feature costs ONE query per request, and
// a page can never be in a menu without a route behind it. Returns []
// when the database cannot be read, so an installation whose database is
// down still answers instead of failing in the front controller.
$activeTextPages = \Core\Page\TextPageRouteRegistrar::register($router, $textPageRepository);

// Load enabled modules (routes registered AFTER core routes so core takes priority)
$moduleManager->loadEnabledModules();

// One question, asked the same way at every module block below: is this
// module enabled? Deliberately a closure over ModuleManager and NOT a
// pre-computed array or set: every call reads getEnabledModuleIds() live,
// exactly as the 39 inline in_array() calls it replaces did, so nothing
// about when enablement is read changes. (Each call site was audited
// before this helper landed — composition runs once per request and none
// of them is hot, so there is nothing for a cache to win and one
// invariant fewer for it to break.)
$isEnabled = static fn (string $moduleId): bool => in_array($moduleId, $moduleManager->getEnabledModuleIds(), true);

// Handle naming, throughout the rest of this file: a module capability
// consumed by other blocks is `$<module><Capability>ForOthers` —
// null-seeded before the providing module's block, assigned inside it, so
// every consumer reads a variable that provably exists. A module's
// implementation of a CORE hook instead keeps the hook's own name
// (`$sectionResponsableProvider`, `$homePaymentDueProvider`, …). The name
// alone says which side of §7.4/§7.5 a handle lives on.


// Register module template namespaces in Twig
$twigLoader = $twig->getLoader();
if ($twigLoader instanceof \Twig\Loader\FilesystemLoader) {
    foreach ($moduleManager->getEnabledModuleIds() as $moduleId) {
        $viewsPath = $modulesDir . '/' . $moduleId . '/views';
        if (is_dir($viewsPath)) {
            $twigLoader->addPath($viewsPath, $moduleId);
        }
    }
}

// Build menus (after module pages are registered)
$menus = $menuBuilder->build();
$twig->addGlobal('menus', $menus);

// The help corpus the instant search ranks (Core\Help\HelpSearchIndex),
// serialized into every page by base.html.twig — same timing and the same
// reason the menus just above are built here: once every enabled
// module has registered its own topics, and filtered to the viewer's
// effective role, because a blob in the page source is readable whatever
// the script does with it. Front matter only, no bodies: ~15 KB, and the
// registry already holds it in memory.
$twig->addGlobal(
    'help_search_index',
    (new \Core\Help\HelpSearchIndex(
        $helpService,
        $helpPageLinkResolver,
        // Memoized per role under the same rule as HelpRegistry's own cache
        // (a numbered VERSION, never a checkout): the entries only change
        // with a release or with the set of enabled modules, and building
        // them cost ~3 ms on every page.
        $helpRegistry->cacheDirectory(),
        $appVersion . '|' . implode(',', $moduleManager->getEnabledModuleIds())
    ))->forRole(Role::fromString($currentRole))
);

// « Le saviez-vous ? » (Core\Help\Discovery, ARCHITECTURE.md §8.95) —
// built here, next to the search index above, and for the same reason:
// only now has every enabled module registered its own topics, so only
// now is "a subject this account has never been offered" a question with
// a complete answer.
//
// The service only: the decision itself is taken just before dispatch,
// below, once every module's block has registered its HelpAudienceProvider
// into $helpAudienceRegistry (#1813) — a topic narrowed to the managers of
// a rented asset asks the Locations block, which runs far below this line.
$helpDiscoveryService = new \Core\Help\Discovery\DiscoveryService(
    $helpService,
    $seenHelpTopicRepository,
    $settingService,
    $helpAudienceRegistry
);
// An account that has not given its name yet (ProfileCompletionGate) is
// sent to the completion form from every non-public page, and a dialog
// whose answer is a request to /api/... would get that form back instead
// of JSON — so neither optional dialog below is offered until it has
// (#1777). One verdict for both, from the account already loaded above.
$profileGate = \Core\Security\ProfileCompletionGate::forAccount($currentAccountForAvatar);
$profileComplete = !$profileGate->isProfileIncomplete();

// Connexion renforcée (issue #2261). The roles it is required of are kept
// in a setting that the generic Paramètres page does not show: they are
// ticked on Membres > Sécurité, which says what each one implies. The
// session's own status decides the gate: an account in it but missing a
// piece reaches « Protégez votre compte » and nothing else (D14).
$settingService->register(
    \Core\Security\StrongAuthPolicy::SETTING_REQUIRED_ROLES,
    '',
    'string',
    'Connexion renforcée exigée',
    'Les rôles pour lesquels l\'unité exige la connexion renforcée.',
    null,
    null,
    null,
    false
);
$strongAuthRepository = new \Core\Security\StrongAuthRepository($pdo);
$strongAuthPolicy = new \Core\Security\StrongAuthPolicy(
    $strongAuthRepository,
    static fn(): string => (string) $settingService->get(\Core\Security\StrongAuthPolicy::SETTING_REQUIRED_ROLES)
);
$strongAuthGate = \Core\Security\StrongAuthGate::forStatus(
    AuthSession::isAuthenticated() && AuthSession::getUserAccountId() !== null
        ? $strongAuthPolicy->statusOf(
            (int) AuthSession::getUserAccountId(),
            \Core\Security\Role::fromString(AuthSession::getRole())
        )
        : null
);

// « Bienvenue dans votre application ! » (Core\Notification,
// ARCHITECTURE.md §8.111, #1810) — the same server-side shape as the tips
// dialog (decided just before dispatch, below): the global is set only when this account may be
// offered at least one proposal, so base.html.twig includes the partial or
// does not, and the partial renders only the proposals listed.
//
// Unlike the tips, the server is only half the decision. Whether the page
// is being read INSIDE the installed application is a media query and a
// per-device fact, so public/assets/js/welcome-dialog.js is what opens
// the dialog — this only decides whether it is in the page to be opened.
// Timing does not matter here the way it does for the two globals above
// (nothing about it depends on the modules having registered anything),
// but it belongs next to them: the three are one decision from a
// reader's point of view — which single dialog, if any, this page carries.
$welcomeDialogService = new \Core\Notification\WelcomeDialogService(
    $pushInvitationRepository,
    $passkeyInvitationRepository,
    new \Core\Security\WebAuthnCredentialRepository($pdo),
    (string) ($secrets['vapid_public_key'] ?? '')
);
$welcomeOffers = $welcomeDialogService->offersForRequest(
    AuthSession::getUserAccountId(),
    $request->getMethod(),
    $request->getPath(),
    // Answered, either way — never accepted. Same reading and the same
    // reason as the tips dialog above: a modal backdrop over the consent
    // banner swallows the very decision the site is asking for.
    $cookieConsentService->hasConsented(),
    $profileComplete,
    // A key can only be added within ten minutes of a sign-in (#1115), so
    // the key proposal is only offered inside that window.
    \Core\Security\RecentAuthentication::isRecent()
);
if ($welcomeOffers->any()) {
    $twig->addGlobal('welcome_dialog', $welcomeOffers);
}

// Determine the active menu section AND which specific page button should
// be highlighted from the current path. A page's own sub-routes (e.g.
// finance's /finance/movements, /finance/receipts — registered with an
// empty label precisely so they don't get their own menu button, see
// ModuleManager's "if route label !== ''" gate) never appear in $menu
// as a page in their own right, so an exact-match-only comparison used to
// lose the highlight entirely once you drilled into one of them. Longest
// registered page.url that is either an exact match or a genuine path-
// segment prefix of the current path wins — this keeps a module's own
// top-level page (e.g. "Finances") highlighted while browsing any of its
// sub-pages, in every module, not just finance.
$currentPath = $request->getPath();
$activeMenuId = '';
$activePageUrl = '';
$bestMatchLength = -1;
foreach ($menus as $menu) {
    foreach ($menu['pages'] as $page) {
        $pageUrl = $page['url'];
        if ($pageUrl === '') {
            continue;
        }
        $isExact = $pageUrl === $currentPath;
        $isPrefix = !$page['isDynamic'] && $pageUrl !== '/' && str_starts_with($currentPath, $pageUrl . '/');
        if (($isExact || $isPrefix) && strlen($pageUrl) > $bestMatchLength) {
            $activeMenuId = $menu['id'];
            $activePageUrl = $pageUrl;
            $bestMatchLength = strlen($pageUrl);
        }
    }
}
$twig->addGlobal('active_menu_id', $activeMenuId);
$twig->addGlobal('active_page_url', $activePageUrl);

// Free-text pages in their menus (issue #368). Same shape as the module
// blocks further down — register, rebuild, re-derive the highlight — but
// here rather than there because these are core pages, and because the
// list they are built from is the one the routes were registered from a
// few hundred lines above rather than a second query.
//
// MenuEntryProvider rather than a plain addPage() loop: it is what
// already solves ordering against the core and module entries and
// refreshing which entry is highlighted once entries arrive after the
// first build (Core\View\DynamicMenuRegistrar).
if ($activeTextPages !== []) {
    $textPageMenuEntries = $dynamicMenuRegistrar->register(
        $menuBuilder,
        [new \Core\Page\TextPageMenuProvider($activeTextPages)],
        AuthSession::isAuthenticated() ? AuthSession::getEmail() : null
    );
    $menus = $menuBuilder->build();
    $twig->addGlobal('menus', $menus);

    $textPageMenuActive = $dynamicMenuRegistrar->resolveActive(
        $textPageMenuEntries,
        $currentPath,
        $activeMenuId,
        $activePageUrl,
        $bestMatchLength
    );
    $activeMenuId = $textPageMenuActive['menuId'];
    $activePageUrl = $textPageMenuActive['pageUrl'];
    $bestMatchLength = $textPageMenuActive['matchLength'];
    $twig->addGlobal('active_menu_id', $activeMenuId);
    $twig->addGlobal('active_page_url', $activePageUrl);
}

// The LLM connector other modules consume and its RGPD sub-processor
// declaration — assigned in the module's single block below, after
// $frontController exists (its config page registers there too).
$llmConnectorForOthers = null;
$llmSubProcessorProvider = null;

// How a Desk formation wording should be read for this unit
// (Modules\Leadership\Api\FormationLevelInterface, §7.5) — assigned in
// the leadership block below and consumed by `fees`, which falls back to
// its own reading when the module is off.
$leadershipFormationLevels = null;

// Household size and the fee category it implies (ARCHITECTURE.md §8.34).
// A core service, built once here rather than inside the registration
// module's own block: it was assembled in there because that module was
// its first caller, which made a CORE service disappear the moment an
// optional module was switched off. The module still contributes its
// accepted/encoded requests to the PROJECTED count, through the same
// nullable Api provider as before (ARCHITECTURE.md §7.5) — null when it is
// disabled, and the service degrades to counting members alone.
// The one place a household key is derived from an address (issue #630).
// The registration module is handed this repository rather than deriving
// the key itself: it stores the identity, never computes it.
$householdRepository = new \Core\Member\Household\HouseholdRepository($pdo, $encryptionService);
$householdRegistrationCountForOthers = null;
if ($isEnabled('registration')) {
    \Core\Debug\RequestTimeline::mark('module_registration');
    // A merge brings the reenrollment answers, passage notes and the
    // rest of the module's rows along (issue #1462).
    $registerMemberMergeListener(new \Modules\Registration\Service\RegistrationMergeListener(
        new \Core\Member\Duplicate\MergeRowRepository($pdo),
        $journalService,
        new \Modules\Registration\Repository\PassageNoteRepository($pdo, $encryptionService),
        new \Modules\Registration\Repository\ReenrollmentRepository($pdo, $encryptionService)
    ));
    $householdRegistrationCountForOthers = new \Modules\Registration\Service\HouseholdRegistrationCountService(
        new \Modules\Registration\Repository\RegistrationRequestRepository(
            $pdo,
            $encryptionService,
            $householdRepository
        )
    );
}
$feeEstimationService = new \Core\Member\FeeEstimationService(
    new \Core\Member\FeeEstimationRepository($pdo, $encryptionService),
    $householdRegistrationCountForOthers
);
// Its twin, and core for the same reason: the two counts a household has
// (what Desk holds, what it will hold) are not the fees module's notion,
// they are the roster's. Built here so a module can consume it without
// owning it.
$householdService = new \Core\Member\Household\HouseholdService(
    $householdRepository,
    $householdRegistrationCountForOthers
);

// Old links of this site (Configuration > Redirections d'URL). The screen
// that writes a rule and the last resort that follows one share the same
// answers: what is taken, what is a page, what this site's address is.
$urlRedirectRepository = new \Core\Url\Redirect\RedirectRuleRepository($pdo);
$occupiedPaths = new \Core\Url\Redirect\OccupiedPaths(
    $router,
    $moduleManager->declaredRoutes(...),
    $textPageRepository,
    // A single-tree installation serves files from the folder above too.
    array_values(array_unique([
        __DIR__,
        is_string($_SERVER['DOCUMENT_ROOT'] ?? null) ? $_SERVER['DOCUMENT_ROOT'] : '',
    ]))
);
$redirectDestinations = new \Core\Url\Redirect\RedirectDestinations($router);
$siteOrigin = new \Core\Url\Redirect\SiteOrigin((string) ($settingService->get('base_url') ?: ''));
$redirectResolver = new \Core\Url\Redirect\RedirectResolver(
    $urlRedirectRepository,
    $occupiedPaths,
    $redirectDestinations,
    $siteOrigin
);

// Handle the request
$maintenanceGate = new \Core\Maintenance\MaintenanceGate($updateHistoryRepository);
$frontController = new FrontController(
    $router,
    $twig,
    $config,
    $offlineWhitelist,
    $maintenanceGate,
    $helpService,
    $helpPageLinkResolver,
    // Built from the account this request is signed in as — the same row
    // the avatar's initials already read, so this costs no extra query.
    $profileGate,
    $redirectResolver,
    $strongAuthGate
);

// Entity change history pages (Core\Audit) — registered here rather than
// next to its route, because $frontController does not exist yet at the
// point the routes are declared.
$frontController->registerController(
    \Core\Http\Controller\AuditController::class,
    new \Core\Http\Controller\AuditController($twig, $auditService, $auditAccessResolver)
);

// One free-text page (issue #368). Registered here rather than next to
// its routes because those routes are built from database rows before
// $frontController exists, and because the controller needs the service
// — it resolves the slug the matched path carries. It checks no role:
// the route the guard already enforced carries this page's own floor.
$frontController->registerController(
    \Core\Http\Controller\TextPageController::class,
    new \Core\Http\Controller\TextPageController($twig, $textPageService)
);

// Configuration > Pages de texte — the screen that creates them
// (ARCHITECTURE.md §8.116). Registered next to the controller it manages
// rather than with the other config screens, because it takes the same
// TextPageService that one does.
$frontController->registerController(
    \Core\Http\Controller\TextPageConfigController::class,
    new \Core\Http\Controller\TextPageConfigController($twig, $textPageService, $journalService)
);

$frontController->registerController(
    \Core\Http\Controller\UrlRedirectController::class,
    new \Core\Http\Controller\UrlRedirectController(
        $twig,
        new \Core\Url\Redirect\RedirectRuleService(
            $urlRedirectRepository,
            $occupiedPaths,
            $redirectDestinations,
            $siteOrigin
        ),
        $journalService
    )
);

// Contextual help pages (Core\Http\Controller\HelpController) — needs the
// HelpService built next to the registry above, after every enabled
// module had its chance to register topics.
$frontController->registerController(
    \Core\Http\Controller\HelpController::class,
    new \Core\Http\Controller\HelpController($twig, $helpService, $helpPageLinkResolver)
);

// « Le saviez-vous ? » — what the dialog writes back, and « Revoir les
// astuces » on /account (§8.95). Same timing as the help pages above: the
// endpoint recomputes the account's eligible set to revalidate the ids a
// browser claims to have read, which needs every module's topics
// registered.
// « Bien démarrer dans votre unité » (§8.131): built here because
// « Revoir les astuces » gives its card back too (#1829); the home page's
// card and its controller below share this same repository.
$gettingStartedRepository = new \Core\GettingStarted\GettingStartedRepository($pdo);
$frontController->registerController(
    \Core\Http\Controller\HelpDiscoveryController::class,
    new \Core\Http\Controller\HelpDiscoveryController(
        $twig,
        $helpDiscoveryService,
        $seenHelpTopicRepository,
        new \Core\Help\Discovery\DiscoveryReset($pdo, $seenHelpTopicRepository, $gettingStartedRepository)
    )
);
// The welcome dialog (§8.111). Here rather than next to the other
// Core\Notification controllers because of the dependency, not the
// subject: answering that dialog holds the day's tips back, which needs
// the discovery service built just above.
$frontController->registerController(
    \Core\Http\Controller\WelcomeDialogController::class,
    new \Core\Http\Controller\WelcomeDialogController(
        $twig,
        $pushInvitationRepository,
        $passkeyInvitationRepository,
        $helpDiscoveryService
    )
);

$frontController->registerController(
    \Core\Http\Controller\PasskeyOfferController::class,
    new \Core\Http\Controller\PasskeyOfferController($twig)
);

// Fréquentation (ARCHITECTURE.md §8.93). This block sits here,
// among the trunk's own wiring rather than down with the other modules,
// for the same reason the LLM connector's does just below: a CORE
// consumer built a few lines further down — Core\Statistics\
// StatisticsPayloadBuilder — takes its published capability, and a
// module block that ran after it would arrive too late. `$isEnabled` and
// `$frontController` both exist by this point, which is what makes the
// position possible at all.
//
// `$usageStatsRecorder` is seeded null above the block so the tail of this
// file — which counts the page view once the response is gone — has a
// variable to test rather than a second enablement check at a point where
// every other per-module wiring is long done.
$usageStatsRecorder = null;
$usageStatsModuleUsageForOthers = null;
if ($isEnabled('usage_stats')) {
    \Core\Debug\RequestTimeline::mark('module_usage_stats');
    $usageStatsPageViews = new \Modules\UsageStats\Repository\PageViewRepository($pdo);
    $usageStatsRecorder = new \Modules\UsageStats\Service\PageViewRecorder($usageStatsPageViews);
    // The module's ONE published capability (Api\ModuleUsageInterface):
    // the per-module aggregate, never the detail per page.
    $usageStatsModuleUsageForOthers = new \Modules\UsageStats\Service\ModuleUsageService($usageStatsPageViews);

    $frontController->registerController(
        \Modules\UsageStats\Controller\UsageStatsController::class,
        new \Modules\UsageStats\Controller\UsageStatsController(
            $twig,
            new \Modules\UsageStats\Service\UsageStatsService(
                $usageStatsPageViews,
                new \Modules\UsageStats\Repository\AccountActivityRepository($pdo),
                // Read-only, both of them: the module manager answers
                // which modules exist and what they are called, the
                // router answers what a page is called. Neither is asked
                // to load, migrate or route anything here.
                $moduleManager,
                $router
            )
        )
    );

    // The retention task's FIRST occurrence has to be seeded here:
    // declaring a handler in module.json only teaches SchedulerRunner how
    // to run it, and a self-rescheduling task nobody ever queued
    // reschedules itself never (the mistake §8.49 records for
    // support_dashboard). Tests\Modules\UsageStats\ModuleSchedulingTest
    // fails if this list drifts from module.json's `scheduled_tasks`.
    foreach ([
        \Modules\UsageStats\Task\PurgePageViewsHandler::TASK_KEY =>
            \Modules\UsageStats\Task\PurgePageViewsHandler::REFERENCE,
    ] as $usageTaskKey => $usageTaskReference) {
        $schedulerService->seed('usage_stats', $usageTaskKey, $usageTaskReference, new DateTimeImmutable());
    }
}


// The usage report the installation sends to the project, and the same
// document a support package carries — ONE builder, so the two can never
// drift (Core\Support\Collector\StatisticsCollector's own invariant).
// Built after the usage_stats block above because it consumes that
// module's published aggregate; null there means the module is off, which
// the report states as a null field rather than as an empty list.
$statisticsPayloadBuilder = new \Core\Statistics\StatisticsPayloadBuilder(
    $settingService,
    $pdo,
    $installationIdentityService,
    dirname(__DIR__),
    $moduleManager,
    $mailService,
    $usageStatsModuleUsageForOthers,
    // What this installation does not recognise in its Desk data (#356).
    $deskMappingGapService
);

// The same sender the daily task builds from its TaskContext (Core\Statistics\
// StatisticsServiceFactory), built here for the one thing that cannot wait for
// a scheduler run: the "envoyer un rapport de test" button on Configuration >
// Diagnostic. Constructing it opens nothing — no secret is read and no socket is
// touched until sendTest() is actually called.
$statisticsSender = new \Core\Statistics\StatisticsSender(
    $settingService,
    $statisticsPayloadBuilder,
    $installationIdentityService,
    new \Core\Statistics\StreamStatisticsTransport(),
    $journalService,
    $pdo,
    \Core\Maintenance\VersionFile::read(dirname(__DIR__))
);

// LLM connector — the module's ONE block: its config page, the connector
// every consuming module reads ($llmConnectorForOthers — RGPD text,
// finance's receipt reading and AI categorization, news' SEO keywords,
// gallery's S3 error explainer), and its RGPD sub-processor declaration.
// It sits this early because RgpdContentService, built in the trunk just
// below, is the first consumer.
if ($isEnabled('llm_connector')) {
    \Core\Debug\RequestTimeline::mark('module_llm_connector');
    $llmProviderRepo = new \Modules\LlmConnector\Repository\ProviderRepository($pdo, $encryptionService);
    $llmModelRepo = new \Modules\LlmConnector\Repository\ProviderModelRepository($pdo);
    // The last call's outcome, kept for the attention page (#718 § C
    // point 9): written by the connector, cleared by a passing test.
    $llmLastFailure = new \Modules\LlmConnector\Service\LastFailureStore($settingService);
    // The installation's daily call budget (#1835): ONE instance, handed to
    // the connector every module calls, to the configuration page and to its
    // attention point — the scheduled refresh builds its own from its task
    // context, over the same table, so every process spends the same counter.
    $llmDailyBudget = new \Modules\LlmConnector\Service\DailyCallBudget(
        new \Modules\LlmConnector\Repository\CallBudgetRepository($pdo),
        $settingService,
        $journalService
    );
    $llmConnectorForOthers = new \Modules\LlmConnector\Service\LlmConnectorService(
        $llmProviderRepo,
        $llmModelRepo,
        $journalService,
        $llmLastFailure,
        null,
        $llmDailyBudget
    );
    $attentionProviders[] = new \Modules\LlmConnector\Service\LlmAttentionProvider(
        $llmConnectorForOthers,
        $llmLastFailure,
        $llmDailyBudget
    );
    $llmSubProcessorProvider = new \Modules\LlmConnector\Service\LlmSubProcessorService(
        $llmProviderRepo,
        $llmModelRepo
    );

    $frontController->registerController(
        \Modules\LlmConnector\Controller\ConfigController::class,
        new \Modules\LlmConnector\Controller\ConfigController(
            $twig,
            $llmProviderRepo,
            $llmModelRepo,
            new \Modules\LlmConnector\Service\OcrModelSelector(),
            $schedulerService,
            $journalService,
            $llmLastFailure,
            $llmDailyBudget
        )
    );
}

// The help assistant (Core\Help\Assistant, ARCHITECTURE.md §8.87) —
// built HERE and not next to $helpService above, because it is the one
// consumer of the LLM connector that lives in core, and
// $llmConnectorForOthers only exists once the module's block just above
// has run. Null there means the assistant answers "unavailable" and the
// local search carries on exactly as before (§7.5).
$helpAssistantService = new \Core\Help\Assistant\AssistantService(
    $helpService,
    new \Core\Help\Assistant\AssistantCatalog($helpService),
    new \Core\Help\Assistant\AssistantRateLimitRepository($pdo),
    new \Core\Help\Assistant\AssistantCacheRepository($pdo),
    $journalService,
    \Core\Maintenance\VersionFile::read(dirname(__DIR__)),
    $llmConnectorForOthers,
    $router
);

// The assistant's two surfaces (the panel's third state and
// /aide/assistant). Registered HERE, after the service exists: the
// llm_connector block just above is what decides whether the connector
// is a service or null, and a controller cannot be handed a dependency
// built three hundred lines later.
$frontController->registerController(
    \Core\Http\Controller\HelpAssistantController::class,
    // The page-link resolver too: the answer names a page, and the reader
    // was left to find it through the menus.
    new \Core\Http\Controller\HelpAssistantController($twig, $helpAssistantService, $helpService, $helpPageLinkResolver)
);

// Whether the « Demander à l'assistant » control is offered at all —
// read by the help panel, which base.html.twig ships on every page. Both
// halves are checked here and re-checked server-side on the endpoint:
// the role floor (locked decision D4 — the assistant is `chief`, the
// local search stays `public`), and the connector actually being
// operational (D7 — no activation setting, availability IS the switch).
// The role test comes first so that a visitor below the floor costs no
// query at all.
$twig->addGlobal(
    'help_assistant_available',
    Role::fromString($currentRole)->hasAccess(Role::CHIEF) && $helpAssistantService->isAvailable()
);

// RGPD content service (may use LLM if module is active). Each module's
// effective sub-processors reach it through the Core\Module\
// SubProcessorProvider hook (§7.4), registered from the module's own
// block — core never reads a module's tables for the RGPD page.
//
// The page's default content is the short privacy notice (chantier RGPD,
// IT-05): it reads the active modules and their durations through the
// context's privacy orchestrator, and names core's own sub-processors —
// the host, the mail relays, the remote backup copy — next to the
// modules'. Push notifications are always offered: the VAPID keys heal
// themselves at boot (see the top of this file).
$rgpdContentService = new RgpdContentService(
    $moduleManager,
    $settingService,
    $schedulerTaskContext->privacy(),
    $llmConnectorForOthers,
    \Core\Maintenance\VersionFile::read(dirname(__DIR__)),
    true
);
$rgpdContentService->addSubProcessorProvider(
    \Core\Privacy\Notice\CoreSubProcessors::fromServices(
        $mailProviderDirectory,
        $remoteBackupDestination,
        $firewallSecondOpinion
    )
);
if ($llmSubProcessorProvider !== null) {
    $rgpdContentService->addSubProcessorProvider($llmSubProcessorProvider);
}

// The privacy policy in force, its archived versions and who took note of
// which (chantier RGPD, IT-06): the one reading of the text /rgpd, the
// configuration page, the login form and the rental request share. The
// notice it reads is rendered at request time, after every module block
// above and below has added its sub-processors.
$policyAcknowledgementRepository = new \Core\Privacy\Policy\PolicyAcknowledgementRepository($pdo, $encryptionService);
$privacyPolicyService = new \Core\Privacy\PrivacyPolicyService(
    $settingService,
    $editableContentService,
    $rgpdContentService,
    new \Core\Privacy\Policy\PrivacyPolicyVersionRepository($pdo),
    $policyAcknowledgementRepository,
    $journalService
);
// The unit's own text no longer follows the facts once it exists (IT-07):
// when they change under it, the attention page asks for a rereading.
$attentionProviders[] = new \Core\Privacy\PolicyReviewAttentionProvider($privacyPolicyService);
// The annual review, and the register's changes the policy may have to
// follow (IT-09): told on the attention page, never applied.
$privacyReviewService = new \Core\Privacy\Review\PrivacyReviewService($settingService, $userAccountRepo);
$attentionProviders[] = new \Core\Privacy\Review\PrivacyReviewAttentionProvider(
    $privacyReviewService,
    $schedulerTaskContext->privacy()
);
// The data-subject requests whose deadline nears or has passed (IT-10):
// counts and dates only, since a chef d'unité sees the attention page.
$privacyRequestRepository = new \Core\Privacy\Request\PrivacyRequestRepository($pdo, $encryptionService);
$attentionProviders[] = new \Core\Privacy\Request\PrivacyRequestAttentionProvider($privacyRequestRepository);

// Core-hook implementations (the sections page's responsable, the home
// page's banner/news/activity/payment bands, the member pages' payment,
// origin and parcours blocks, the offline manifest's staff directory)
// no longer travel as per-hook variables: each providing module block
// registers into $moduleHooks and consumers resolve per request.
$newsArticleService = null;

// Optional dependency on the calendar module (ARCHITECTURE.md §7.5) for
// the member page's "next upcoming event" (§3) — set below only when
// 'calendar' is enabled, same pattern as $sectionResponsableProvider
// above.
$calendarEventLookupForOthers = null;

// The other calendar read contract (ARCHITECTURE.md §7.5): which events
// belong to a SECTION, which is what `presences` builds an attendance
// sheet on. Deliberately a second handle rather than a widening of the
// one above — the two answer different questions and have different
// consumers.
$calendarSectionEventLookupForOthers = null;

// Who a calendar event concerns — « Mes évènements », as the calendar
// decides it (ARCHITECTURE.md §7.5, issue #1893): what the carpool module
// shows a carpool to. Set in calendar's block; null with the module off.
$calendarEventAudienceForOthers = null;
$calendarEventLocationWriterForOthers = null;

// Optional dependency on the finance module (ARCHITECTURE.md §7.5) for
// keeping a document as a receipt on one of the unit's accounts — set in
// finance's own block below. The fees module's federation invoice is the
// first consumer: with finance disabled the checkbox is simply not
// offered, the PDF is not kept, and the verification works the same.
$expenseReceiptProvider = null;

// Baseline MemberPageService — its CORE hooks resolve through
// $moduleHooks per request, and only the three module-Api collaborators
// (mass_mail, gallery, calendar) still require the re-registration
// further down, once their blocks have run.
$memberPageService = new \Core\Member\MemberPageService(
    $sectionService,
    $memberService,
    $badgeRepository,
    $memberBadgeRepository,
    $ageBranchRepo,
    $memberDocumentService,
    $memberEmailService,
    $sectionDocumentService,
    new \Core\Member\PrivateDocumentYears($scoutYearResolver, $scoutYearService),
    $moduleHooks
);

// Register controllers with dependencies
// « Bien démarrer dans votre unité » (Core\GettingStarted, ARCHITECTURE.md
// §8.131, #1812): the home page's card, and the controller recording its
// answers, share one repository. The card reads the welcome dialog's two
// refusals (§8.111) — a « Plus tard » there settles the same step here —
// and asks the calendar module through $moduleHooks at request time, so it
// sees that hook whichever later block registers it. The repository is
// built with « Revoir les astuces » above, which resets it (#1829).
$frontController->registerController(
    PageController::class,
    new PageController(
        $twig,
        $sectionRepository,
        $privacyPolicyService,
        $sectionService,
        $unitStaffSectionService,
        $scoutYearService,
        $moduleHooks,
        new \Core\GettingStarted\GettingStartedService(
            $gettingStartedRepository,
            $pushInvitationRepository,
            $passkeyInvitationRepository,
            new \Core\Security\WebAuthnCredentialRepository($pdo),
            $memberService,
            (string) ($secrets['vapid_public_key'] ?? ''),
            $moduleHooks,
            $temporaryMemberProvider,
            $userAccountRepo,
            $scoutYearResolver,
            $cookieConsentService
        )
    )
);
$frontController->registerController(
    \Core\Http\Controller\GettingStartedController::class,
    new \Core\Http\Controller\GettingStartedController($twig, $gettingStartedRepository)
);
$frontController->registerController(CookieController::class, new CookieController($twig, $cookieConsentService));
$setupController = new SetupController($twig, $secretManager, $dkimManager, $schemaPath, __DIR__);
$setupController->setSettingService($settingService);
$setupController->setJournalService($journalService);
$setupController->setUnitLogoService($unitLogoService);
$frontController->registerController(SetupController::class, $setupController);
// Build auth dependencies
$authService->setJournalService($journalService);
$passwordResetService->setJournalService($journalService);
$loginThrottler = new LoginThrottler($connection, $encryptionService);
$passwordAuthMethod = new PasswordAuthMethod($userAccountRepo, $encryptionService, $loginThrottler);
$passwordAuthMethod->setJournalService($journalService);
$humanCheckService = new \Core\Security\HumanCheck\HumanCheckService(
    $encryptionService,
    new \Core\Security\HumanCheck\HumanCheckRateLimitRepository($pdo),
    $settingService,
    $journalService
);
$humanCheckService->onHoneypotFilled($firewall->noteFilledHoneypot(...));
$webAuthnCredentialRepo = new WebAuthnCredentialRepository($pdo);
$webAuthnBaseUrl = (string) ($settingService->get('base_url') ?: 'https://localhost');
$webAuthnService = new WebAuthnService(
    $webAuthnCredentialRepo,
    $userAccountRepo,
    parse_url($webAuthnBaseUrl, PHP_URL_HOST) ?: 'localhost',
    (string) ($settingService->get('site_name') ?: 'Unité scoute'),
    $webAuthnBaseUrl
);
$webAuthnService->setJournalService($journalService);

$authController = new AuthController(
    $twig,
    $authService,
    $sessionGeneration,
    $roleResolver,
    $scoutYearResolver,
    $cookieConsentService,
    $authorizationYearService
);
$authController->setPasswordAuth($passwordAuthMethod);
$authController->setTemporaryMemberExitJournal(new \Core\Member\TemporaryMemberExitJournal($journalService));
$authController->setWebAuthnService($webAuthnService);
$authController->setHumanCheck($humanCheckService);
// The hourly ceiling on the passkey verification route (issue #1610), kept
// in the human-check counters and reported once an hour per source.
$authController->setPasskeyThrottle(new \Core\Security\PasskeyVerifyThrottle(
    new \Core\Security\HumanCheck\HumanCheckRateLimitRepository($pdo),
    $encryptionService,
    new \Core\Security\LoginRequestThrottleJournal(new \Core\Security\LoginRequestThrottleRepository($pdo)),
    $journalService
));
$authController->setNotificationService($notificationService);
// The box « J'ai pris connaissance… » carries the version shown; the
// session records it when it opens (chantier RGPD, IT-06).
$authController->setPrivacyPolicy($privacyPolicyService);
$frontController->registerController(AuthController::class, $authController);
// Tells an account's holder, by e-mail and in-app, whenever a way into
// their account is added, changed or removed — a password, a passkey, a
// device credential (issue #1115, audit SEC-018) — and journals it.
$accountSecurityAlertService = new \Core\Security\AccountSecurityAlertService(
    $userAccountRepo,
    $mailService,
    $emailTemplateRenderer,
    (string) $settingService->get('site_name'),
    (string) $settingService->get('base_url'),
    $journalService,
    $notificationService
);
// Takes back an account's passkeys and device credentials (issue #1115):
// on a password reset, except those the holder chose to keep, and all of
// them on « Déconnecter partout ».
$accountAccessRevoker = new \Core\Security\AccountAccessRevoker(
    $webAuthnCredentialRepo,
    new \Core\Contact\Device\DeviceCredentialRepository($pdo),
    $journalService,
    // And every device registered for its push notifications (issue #1531).
    $notificationService
);
$passwordResetService->setAccessRevoker($accountAccessRevoker);
// The secondary addresses on the member records an account reaches, which
// « Déconnecter partout » and the reset page list without removing them
// (issue #1531); and who hears about one added or confirmed, and about the
// super-admin right granted or withdrawn.
$accountSecondaryEmailService = new \Core\Member\AccountSecondaryEmailService(
    $memberService,
    $memberEmailRepository,
    $memberEmailService
);
$passwordResetService->setSecondaryEmails($accountSecondaryEmailService);
// The new-device alert budget, claimed atomically per account (issue #1531).
$accountSecurityAlertService->setPushDeviceAlertSlots(new \Core\Security\SecurityAlertSlotRepository($pdo));
$memberEmailService->setSecurityAlerts(
    $accountSecurityAlertService,
    // At most a few alerts a day per member (issue #1531).
    new \Core\Member\MemberEmailAlertLogRepository($pdo)
);
$securityAlertSlots = new \Core\Security\SecurityAlertSlotRepository($pdo);
$superAdminService->setSecurityAlerts($accountSecurityAlertService, $securityAlertSlots);
$accountController = new AccountController(
    $twig,
    $userAccountRepo,
    $webAuthnCredentialRepo,
    $webAuthnService,
    $accountPhotoService,
    $seenHelpTopicRepository,
    $personalSignatureService,
    $accountSecurityAlertService,
    $accountAccessRevoker,
    $accountSecondaryEmailService,
    $notificationService,
    $gettingStartedRepository,
    $passwordAuthMethod,
    in_array('calendar', $moduleManager->getEnabledModuleIds(), true)
);
$accountController->setTemporaryMemberExitJournal(new \Core\Member\TemporaryMemberExitJournal($journalService));
// The authenticator app (issue #2261): its code after the password, the card
// and the page of « Mon compte ». Codes count in the login's own throttler.
$authenticatorAppRepository = new \Core\Security\AuthenticatorAppRepository($pdo, $encryptionService);
$authenticatorAppService = new \Core\Security\AuthenticatorAppService(
    $authenticatorAppRepository,
    $loginThrottler,
    $encryptionService,
    (string) $settingService->get('site_name'),
    $accountSecurityAlertService,
    $journalService
);
$authController->setAuthenticatorApps($authenticatorAppService);
$accountController->setAuthenticatorApps($authenticatorAppService);
// Connexion renforcée (issue #2261): no magic link for an account in it —
// an explanatory e-mail instead (D11), and a link reached anyway refused —,
// and its app cannot be removed while it is on (D8).
$authController->setStrongAuth($strongAuthPolicy);
$accountController->setStrongAuth($strongAuthPolicy);
$authService->setStrongAuthCheck(
    static fn(int $userAccountId, string $email): bool => $strongAuthPolicy->statusOf(
        $userAccountId,
        \Core\Security\Role::fromString(
            $roleResolver->resolveAcrossYears($email, $authorizationYearService->resolve())
        )
    )->isEnforced()
);
$frontController->registerController(AccountController::class, $accountController);
$authenticatorAppController = new \Core\Http\Controller\AuthenticatorAppController($twig, $authenticatorAppService);
$authenticatorAppController->setRemovalGuard($strongAuthPolicy);
$frontController->registerController(
    \Core\Http\Controller\AuthenticatorAppController::class,
    $authenticatorAppController
);
$frontController->registerController(
    \Core\Http\Controller\StrongAuthController::class,
    new \Core\Http\Controller\StrongAuthController(
        $twig,
        $strongAuthPolicy,
        $strongAuthRepository,
        $authenticatorAppService,
        $userAccountRepo,
        $accountSecurityAlertService
    )
);
// The unit staff's side of the connexion renforcée (issue #2261, part D):
// the roles it is required of (Membres › Sécurité de la connexion, D7, D9)
// and a member page's « Connexion » card (D16). Both ask the role an
// account holds now, for accounts other than the session's; the years are
// resolved once per request.
$authorizationYearsOnce = null;
$accountRoleOf = static function (int $userAccountId) use (
    $userAccountRepo,
    $roleResolver,
    $authorizationYearService,
    &$authorizationYearsOnce
): \Core\Security\Role {
    $account = $userAccountRepo->findById($userAccountId);
    if ($account === null) {
        return \Core\Security\Role::PUBLIC;
    }
    $authorizationYearsOnce ??= $authorizationYearService->resolve();

    return \Core\Security\Role::fromString($roleResolver->resolveAcrossYears($account->email, $authorizationYearsOnce));
};
$memberSignInService = new \Core\Security\MemberSignInService(
    $memberAccountResolver,
    $userAccountRepo,
    $strongAuthPolicy,
    $strongAuthRepository,
    $authenticatorAppRepository,
    $authenticatorAppService,
    $webAuthnCredentialRepo,
    $passwordResetService,
    $accountAccessRevoker,
    $connection->getPdo(),
    $accountRoleOf,
    $accountSecurityAlertService,
    $journalService
);
$frontController->registerController(
    \Core\Member\Controller\MemberSignInController::class,
    new \Core\Member\Controller\MemberSignInController(
        $twig,
        new \Core\Security\StrongAuthRequirementService(
            $strongAuthRepository,
            $strongAuthPolicy,
            $settingService,
            $accountRoleOf,
            $journalService,
            $schedulerService,
            $connection->getPdo()
        ),
        $memberSignInService,
        $memberYearRepo
    )
);
$frontController->registerController(
    \Core\Signature\Controller\AccountSignatureController::class,
    new \Core\Signature\Controller\AccountSignatureController($twig, $personalSignatureService)
);
// Contact synchronisation: the credentials an address-book client
// authenticates with (Core\Contact\Device, ARCHITECTURE.md §8.117). One
// service, three surfaces — the owner's page under Mon compte, the
// superadmin's cut-out under Configuration, and (from IT-03) the CardDAV
// routes' own authenticator.
$deviceCredentialService = new \Core\Contact\Device\DeviceCredentialService(
    new \Core\Contact\Device\DeviceCredentialRepository($pdo),
    $settingService,
    $journalService,
    // Only to name each device's owner on the superadmin's page.
    $userAccountRepo,
    // Tells the holder a credential was created for their account (#1115).
    $accountSecurityAlertService
);
$frontController->registerController(
    \Core\Contact\Controller\DeviceCredentialController::class,
    new \Core\Contact\Controller\DeviceCredentialController($twig, $deviceCredentialService, $personalSignatureService)
);
$frontController->registerController(
    \Core\Contact\Controller\ContactSyncConfigController::class,
    new \Core\Contact\Controller\ContactSyncConfigController(
        $twig,
        $deviceCredentialService
    )
);

// The read-only CardDAV server (Core\Contact\CardDav, ARCHITECTURE.md
// §8.118) — what an address-book client actually talks to, and the only
// consumer of the device credentials above besides the two screens that
// manage them.
//
// The authenticator is built here rather than beside the service because
// it needs the RBAC machinery: the role is re-resolved on every request
// through the same RoleResolver the login door uses, so a chef who left
// the staff stops synchronising at their next poll rather than at their
// next manual revocation.
$deviceAuthenticator = new \Core\Contact\Device\DeviceAuthenticator(
    new \Core\Contact\Device\DeviceCredentialRepository($pdo),
    $deviceCredentialService,
    $userAccountRepo,
    $roleResolver,
    $authorizationYearService,
    $encryptionService,
    $journalService,
    new \Core\Security\HumanCheck\HumanCheckRateLimitRepository($pdo)
);
$frontController->registerController(
    \Core\Contact\CardDav\Controller\CardDavController::class,
    new \Core\Contact\CardDav\Controller\CardDavController(
        $twig,
        $deviceAuthenticator,
        new \Core\Contact\CardDav\AddressBookService(
            new \Core\Contact\CardDav\AddressBookRepository($connection),
            new \Core\Contact\Repository\ContactCardRepository($connection),
            new \Core\Contact\ContactCardService(
                new \Core\Contact\Repository\ContactCardRepository($connection),
                $settingService,
                $memberEmailRepository,
                new \Core\Contact\ContactPhotoResolver(
                    $memberPhotoService,
                    $fileRepository,
                    $imageVariantService,
                    $storagePath
                )
            ),
            new \Core\Contact\VCardBuilder(),
            $memberService,
            $scoutYearService
        ),
        new \Core\Contact\CardDav\DavRequestParser()
    )
);
$frontController->registerController(
    \Core\Contact\CardDav\Controller\CardDavProbeController::class,
    new \Core\Contact\CardDav\Controller\CardDavProbeController($twig)
);
$frontController->registerController(
    PushSubscriptionController::class,
    // The throttle budgets registrations per account (issue #1529); the
    // alert service tells the holder about a new notification device
    // (issue #1531).
    new PushSubscriptionController(
        $twig,
        $notificationService,
        $journalService,
        new \Core\Notification\PushSubscriptionThrottle(
            new \Core\Notification\PushSubscriptionRequestLogRepository($pdo)
        ),
        new \Core\Notification\PushDeviceRegistration(
            $notificationService,
            $journalService,
            $pdo,
            $accountSecurityAlertService
        )
    )
);
$frontController->registerController(
    \Core\Http\Controller\SecureContextController::class,
    new \Core\Http\Controller\SecureContextController(
        $twig,
        new \Core\Http\InsecureBrowserAccess($settingService),
        $journalService
    )
);

// Reading a page a member linked to (SECURITY.md §17): the one scraper and
// its metadata cache, core's since issue #840 — the rich-text editors'
// « baguette magique » needs them whatever modules are enabled, and the
// gallery, groups and camps modules consume them below.
$urlMetadataFetcher = new \Core\Http\UrlMetadataFetcher();
$linkPreviewService = new \Core\Http\LinkPreviewService(
    $urlMetadataFetcher,
    new \Core\Http\LinkPreviewCacheRepository($pdo)
);
$frontController->registerController(
    \Core\Http\Controller\LinkLabelController::class,
    new \Core\Http\Controller\LinkLabelController(
        $twig,
        new \Core\Http\LinkLabelResolver($linkPreviewService, new \Core\Http\LinkLabelFetchLogRepository($pdo))
    )
);

$frontController->registerController(
    \Core\Http\Controller\NotificationController::class,
    new \Core\Http\Controller\NotificationController($twig, $notificationRepo, $settingService)
);
$frontController->registerController(
    \Core\Http\Controller\NotificationPreferenceController::class,
    new \Core\Http\Controller\NotificationPreferenceController(
        $twig,
        $notificationService,
        $notificationPreferenceRepo,
        $userAccountRepo,
        $roleResolver,
        $authorizationYearService
    )
);
$frontController->registerController(
    \Core\Http\Controller\NotificationConfigController::class,
    new \Core\Http\Controller\NotificationConfigController(
        $twig,
        $notificationService,
        $settingService,
        $journalService,
        $secretManager,
        $pdo
    )
);
$frontController->registerController(
    \Core\Http\Controller\EmailTemplateController::class,
    new \Core\Http\Controller\EmailTemplateController(
        $twig,
        $emailTemplateRegistry,
        $emailTemplateOverrideRepository,
        $emailTemplateRenderer,
        new \Core\Mail\Template\EmailTemplateCustomisationService(
            $emailTemplateRegistry,
            $emailTemplateOverrideRepository,
            new \Core\Security\HtmlSanitizer()
        ),
        $journalService,
        $mailService,
        new \Core\Mail\Template\EmailTestSendThrottler($pdo)
    )
);

// Configuration > Stockage — where this site writes its files.
//
// In the core for D1's reason, the same one as the outbound mail above:
// backups depend on it and cannot depend on a module. The consumer
// registry is passed as-is rather than read: it is still empty here and
// the modules fill it in further down (ARCHITECTURE.md §7.6), which is
// exactly the shape it has for that.
//
// `$publicPath` serves one single refusal, and it is worth it: a local
// location pointing inside the web root would make every photograph
// downloadable with no access control whatsoever.
$frontController->registerController(
    \Core\Http\Controller\StorageConfigController::class,
    new \Core\Http\Controller\StorageConfigController(
        $twig,
        $storageLocationRepository,
        $storageLocationService,
        $storageLocationConsumers,
        $volumeInventory,
        $journalService,
        new \Core\Storage\Location\Diagnostics\ObjectStorageErrorExplainer($llmConnectorForOthers),
        __DIR__,
        $storageProtectionService,
        $schedulerService,
        $settingService
    )
);
$frontController->registerController(
    \Core\Http\Controller\GoogleDriveConnectionController::class,
    new \Core\Http\Controller\GoogleDriveConnectionController(
        $twig,
        $storageLocationRepository,
        $storageLocationService,
        $settingService,
        $journalService
    )
);
$remotePassphrase = new \Core\Maintenance\Remote\RemotePassphrase($settingService, $secretManager);
$frontController->registerController(
    RemoteBackupController::class,
    new RemoteBackupController(
        $twig,
        $remoteBackupDestination,
        $storageLocationRepository,
        $journalService,
        $remotePassphrase,
        new \Core\Maintenance\Remote\RemoteCopies(
            $remoteBackupDestination,
            new \Core\Maintenance\Remote\RemoteRetention($settingService),
            $remotePassphrase
        ),
        $schedulerService,
        $encryptionService,
        new \Core\Storage\DiskBudget($storagePath, $settingService),
        $storagePath
    )
);
// The application firewall's screen, and its line in Santé de l'hébergement (#2108).
$firewallSettings = new \Core\Security\Firewall\FirewallSettings($settingService);
$firewallSources = new \Core\Security\Firewall\FirewallSourceRepository($pdo);
$firewallCounters = new \Core\Security\Firewall\FirewallCounterRepository($pdo);
$firewallLedger = new \Core\Security\Firewall\SourceLedger(
    $firewallSources,
    $firewallCounters,
    $journalService,
    $firewallSecondOpinion->secondOpinion()
);
$firewallOverview = new \Core\Security\Firewall\FirewallOverview(
    $firewallSettings,
    $firewallSources,
    $firewallCounters,
    $journalRepo,
    $encryptionService
);
$frontController->registerController(
    \Core\Http\Controller\FirewallController::class,
    new \Core\Http\Controller\FirewallController(
        $twig,
        $settingService,
        $firewallSettings,
        new \Core\Security\Firewall\FirewallModeSwitch($firewallSettings, $firewallSources),
        $firewallOverview,
        new \Core\Security\Firewall\FirewallAllowlist($firewallSettings, $firewallOverview, $firewallLedger),
        $firewallLedger,
        $journalService,
        $firewallSecondOpinion->panel()
    )
);
$frontController->registerController(
    \Core\Http\Controller\FirewallSecondOpinionController::class,
    new \Core\Http\Controller\FirewallSecondOpinionController(
        $twig,
        $firewallSecondOpinion->administration()
    )
);
$frontController->registerController(
    MaintenanceController::class,
    new MaintenanceController(
        $twig,
        $backupService,
        $backupRepository,
        $fileRepository,
        $updateHistoryRepository,
        $schedulerService,
        $encryptionService,
        $journalService,
        $settingService,
        $storagePath,
        $secretManager,
        null,
        // A runner of its own, with a SHORT budget: updateStatus() runs one
        // slice per poll while an update sits in `migrating`, inside a request
        // an administrator is waiting on. Not $migrationRunner from the
        // bootstrap above — that one carries the memoized introspection of a
        // pass that ran before the update replaced anything on disk.
        new MigrationRunner(
            $connection,
            new SchemaIntrospector($connection->getPdo()),
            new SchemaComparator(),
            new SqlParser(),
            5,
            $journalService
        ),
        // The directory holding cron.php, for the health block's crontab line.
        __DIR__,
        // Where the archives go, and what they could be pointed at
        // instead. The page shows the assignment and nothing about
        // Google: since IT-05 the connection lives on the location's
        // own card under Configuration > Stockage.
        $remoteBackupDestination,
        $storageLocationService,
        // What the site depends on at the host, for Santé de l'hébergement.
        // __DIR__ also says where the installer's leftovers would be (#1582).
        new \Core\Maintenance\Health\HostHealth(
            $storagePath,
            $settingService,
            $backupService,
            $connection->getPdo(),
            __DIR__
        ),
        firewall: $firewallOverview
    )
);
$frontController->registerController(VersionController::class, new VersionController(
    $twig,
    $storagePath,
    new \Core\Maintenance\VersionCommitThrottle(
        new \Core\Security\HumanCheck\HumanCheckRateLimitRepository($pdo),
        $encryptionService
    )
));
$githubWebhookService = new \Core\Maintenance\GitHubWebhookService(
    $settingService,
    $schedulerService,
    $updateHistoryRepository,
    $journalService,
    dirname($storagePath)
);
$frontController->registerController(
    \Core\Http\Controller\WebhookController::class,
    new \Core\Http\Controller\WebhookController(
        $twig,
        $githubWebhookService,
        $secretManager,
        $journalService
    )
);
$passwordResetController = new PasswordResetController($twig, $passwordResetService);
$passwordResetController->setHumanCheck($humanCheckService);
$passwordResetController->setTemporaryMemberExitJournal(new \Core\Member\TemporaryMemberExitJournal($journalService));
$frontController->registerController(PasswordResetController::class, $passwordResetController);
// Unknown codes are limited per source and the refusal journaled once an
// hour (issue #1586), in the counters the passkey ceiling already uses.
$shortUrlFailureThrottle = new \Core\Url\ShortUrlFailureThrottle(
    new \Core\Security\HumanCheck\HumanCheckRateLimitRepository($pdo),
    $encryptionService,
    new \Core\Security\LoginRequestThrottleJournal(new \Core\Security\LoginRequestThrottleRepository($pdo)),
    $journalService
);
$shortUrlController = new ShortUrlController($twig, $shortUrlService, $shortUrlFailureThrottle);
$frontController->registerController(ShortUrlController::class, $shortUrlController);
$frontController->registerController(
    ImportController::class,
    new ImportController(
        $twig,
        $importService,
        $deskImportYearPolicy,
        $scoutYearResolver,
        $importJournalRepo,
        $functionRepo,
        $importRetentionService,
        $rosterSnapshotRepository,
        $fileRepository,
        $userAccountRepo,
        $importReportPresenter,
        $storagePath,
        $registrationReconciliation ?? null,
        $diskBudget
    )
);
$frontController->registerController(
    MemberController::class,
    new MemberController(
        $twig,
        $memberService,
        $memberYearService,
        $journalService,
        $memberPageService,
        $departureService,
        $sectionStaffAuthorizationService,
        $scoutYearResolver
    )
);
$frontController->registerController(
    \Core\Http\Controller\MemberEmailAddressController::class,
    new \Core\Http\Controller\MemberEmailAddressController($twig, $memberEmailService, $memberService)
);
$frontController->registerController(
    StaffsController::class,
    new StaffsController(
        $twig,
        $sectionService,
        $memberService,
        $scoutYearResolver,
        $journalService,
        $badgeService,
        $unitStaffSectionService,
        $sectionDocumentService,
        $settingService,
        $sectionStaffAuthorizationService,
        $editableContentService,
        new \Core\Member\Repository\MemberSectionTotemRepository($pdo, $encryptionService),
        $moduleHooks
    )
);
$frontController->registerController(
    \Core\Http\Controller\SectionRosterController::class,
    new \Core\Http\Controller\SectionRosterController(
        $twig,
        $sectionService,
        $sectionRosterService,
        $memberExportRowBuilder,
        $memberExportService,
        $scoutYearResolver,
        $journalService,
        $memberService,
        new \Core\Member\SectionRosterPdfService(
            new \Core\Member\Pdf\SectionRosterHtmlBuilder(),
            // The rendered document is kept here until its inputs change —
            // the same disk cache, and the same atomic replacement, as the
            // printable trombinoscope's.
            $storagePath . '/temp'
        ),
        $settingService,
    )
);
$frontController->registerController(
    \Core\Http\Controller\SectionDocumentController::class,
    new \Core\Http\Controller\SectionDocumentController(
        $twig,
        $sectionDocumentService,
        $sectionStaffAuthorizationService,
        $scoutYearResolver,
        $journalService
    )
);
$temporaryMemberExitJournal = new \Core\Member\TemporaryMemberExitJournal($journalService);
$configModeController = new ConfigModeController($twig);
$configModeController->setTemporaryMemberExitJournal($temporaryMemberExitJournal);
$frontController->registerController(ConfigModeController::class, $configModeController);
$frontController->registerController(
    \Core\Http\Controller\SandboxLossController::class,
    new \Core\Http\Controller\SandboxLossController($twig, $sandboxLossState, $journalService)
);
$frontController->registerController(
    FirstStepsController::class,
    new FirstStepsController($twig, $firstStepsService)
);
$editableContentController = new EditableContentController($twig, $editableContentService);
$editableContentController->setJournalService($journalService);
$frontController->registerController(EditableContentController::class, $editableContentController);
// FileController (and the FileAccessGuard it consumes) is registered at
// the end of this file instead of here — see the comment there.
// The exact pages held offline (#883): the core's two providers here, a
// module's from its own block below — resolved per request, so a module
// block registering later is no problem.
$offlinePageProviders->register(new \Core\Offline\LinkedMemberPages(
    $memberService,
    $scoutYearResolver,
    $temporaryMemberProvider
));
$offlinePageProviders->register(new \Core\Offline\HelpPages($helpService));
$offlineManifestService = new \Core\Offline\OfflineManifestService($offlineWhitelist, $offlinePageProviders);
$offlineController = new OfflineController($twig, $offlineManifestService);
$frontController->registerController(OfflineController::class, $offlineController);
$photoIngestionService = new \Core\Photo\PhotoIngestionService(
    $uploadHandler,
    $editableContentService,
    $memberPhotoService,
    $sectionPhotoService,
    $sectionPhotoProcessor,
    $landscapeImageProcessor,
    $ageBranchRepo,
    $unitLogoService,
    $imageVariantService,
    $accountPhotoService
);
// The fourth argument is the same question the editable-content endpoint
// asks: `context=editable_image` writes `editable_contents` under a
// client-chosen key, so this is a second door onto the same table and it
// has to refuse what that one refuses (ARCHITECTURE.md §8.116). The
// service decides; this only lets the upload say no in its own shape.
$uploadController = new UploadController(
    $twig,
    $photoIngestionService,
    $memberService,
    $editableContentService
);
$uploadController->setJournalService($journalService);
$frontController->registerController(UploadController::class, $uploadController);
$frontController->registerController(
    \Core\Http\Controller\PwaController::class,
    new \Core\Http\Controller\PwaController($twig, $settingService, $unitLogoService)
);
$frontController->registerController(
    \Core\Http\Controller\RobotsController::class,
    new \Core\Http\Controller\RobotsController($twig, $settingService)
);
// The sitemap (#2191): the core's own pages are registered here, a
// module's from its own block below, as its offline pages are.
$seoPageProviders->register(new \Core\Seo\CoreSeoPages(
    $textPageRepository,
    $editableContentRepo,
    $settingService,
    $unitLogoService
));
$frontController->registerController(
    \Core\Http\Controller\SitemapController::class,
    new \Core\Http\Controller\SitemapController(
        $twig,
        $settingService,
        new \Core\Seo\SitemapService($seoRegistry, $seoPageProviders)
    )
);
$frontController->registerController(
    JournalController::class,
    new JournalController($twig, $journalRepo, $userAccountRepo)
);
$frontController->registerController(
    TemporaryMemberController::class,
    new TemporaryMemberController($twig, $memberSearchService, $scoutYearResolver, $journalService, $memberYearRepo)
);
$frontController->registerController(
    SettingsController::class,
    new SettingsController(
        $twig,
        $settingService,
        $journalService,
        $unitLogoService,
        $notificationService,
        $userAccountRepo,
        $moduleManager,
        [
            'inbound_mail::inbound_mail_max_message_mb' => static fn(string $value): ?string
                => \Modules\InboundMail\Client\MessageSizeAdvice::warningFor($value),
        ]
    )
);
$frontController->registerController(
    SupportController::class,
    new SupportController(
        $twig,
        $settingService,
        $journalService,
        $statisticsPayloadBuilder,
        $schedulerService,
        $statisticsSender,
        // The ticket half of the page (roadmap IT-25). Same transport as the
        // statistics sender above — the timeouts a page must not exceed live
        // in one place.
        new \Core\Support\Ticket\SupportTicketSender(
            $settingService,
            $ticketIdentityService,
            new \Core\Statistics\StreamStatisticsTransport(),
            $journalService,
            \Core\Maintenance\VersionFile::read(dirname(__DIR__)),
            // The usage report travels inside the ticket, so the receiver can
            // tie the two together — which a separately-sent report could not.
            $statisticsPayloadBuilder,
            // One category per enabled module, named the way its own menu
            // entry names it. Minted here and never received: which modules
            // are enabled is a fact about THIS installation, and the receiver
            // publishes one vocabulary for every unit at once.
            $moduleManager->getEnabledModuleNames()
        ),
        $ticketIdentityService,
        // The archive, on its own transport: megabytes uphill from a shared
        // host is not a 2 KB JSON body, and sharing the interface would mean
        // sharing the timeouts (roadmap IT-26).
        new \Core\Support\Ticket\SupportArchiveSender(
            $settingService,
            $ticketIdentityService,
            $encryptedFileStorageService,
            new \Core\Support\Ticket\StreamArchiveTransport(),
            $journalService,
            \Core\Maintenance\VersionFile::read(dirname(__DIR__))
        ),
        \Core\Support\SupportPackageFactory::collectorNames(),
        $fileRepository,
        // The mail probes (roadmap IT-27). Same identity, same guards and the
        // same transport as the ticket above; MailService is what actually
        // carries the probe, so the local mail configuration is exactly what
        // is being measured.
        new \Core\Support\Ticket\MailProbeSender(
            $settingService,
            $ticketIdentityService,
            new \Core\Statistics\StreamStatisticsTransport(),
            $mailService,
            $journalService,
            \Core\Maintenance\VersionFile::read(dirname(__DIR__))
        ),
        // The measurement window (docs/chantiers/CHANTIER-performance.md §6):
        // the same instance the top of this file asked whether to record.
        $measurementWindow
    )
);
$frontController->registerController(
    ScheduledActionsController::class,
    new ScheduledActionsController($twig, $schedulerRepo)
);
$frontController->registerController(ConfigGeneralController::class, new ConfigGeneralController($twig));
$frontController->registerController(
    ConfigModulesController::class,
    new ConfigModulesController($twig, $moduleManager, $journalService)
);
$frontController->registerController(
    BadgeConfigurationController::class,
    new BadgeConfigurationController($twig, $badgeService, $journalService, $scoutYearResolver)
);
$frontController->registerController(
    BadgeHoldersController::class,
    new BadgeHoldersController(
        $twig,
        new \Core\Badge\BadgeHolderService($badgeRepository, $memberBadgeRepository, $sectionService),
        $scoutYearResolver,
        $scoutYearService
    )
);
$frontController->registerController(
    SuperAdminAccountsController::class,
    new SuperAdminAccountsController($twig, $userAccountRepo, $superAdminService)
);
$frontController->registerController(
    FunctionsController::class,
    new FunctionsController(
        $twig,
        $functionRepo,
        $journalService,
        $sectionService,
        $unitStaffSectionService,
        $scoutYearResolver,
        $badgeService,
        $ageBranchRepo,
        new \Core\Mail\SectionSenderAlignment($settingService, $sectionService),
        $moduleHooks,
        $deskMappingGapService
    )
);
$frontController->registerController(PlaceholderController::class, new PlaceholderController($twig));

// Module controllers with dependencies (only wired when the module is enabled).
if ($isEnabled('member_stats')) {
    \Core\Debug\RequestTimeline::mark('module_member_stats');
    $memberStatsService = new \Modules\MemberStats\Service\MemberStatsService(
        new \Modules\MemberStats\Repository\MemberStatsRepository($connection, $encryptionService),
        $sectionService,
        $memberYearService,
        new \Core\Privacy\Statistics\ErasedMemberStatisticsRepository($pdo, $encryptionService)
    );
    $frontController->registerController(
        \Modules\MemberStats\Controller\MemberStatsController::class,
        new \Modules\MemberStats\Controller\MemberStatsController($twig, $memberStatsService, $scoutYearResolver)
    );
}

if ($isEnabled('trombinoscope')) {
    \Core\Debug\RequestTimeline::mark('module_trombinoscope');
    $trombinoscopeFunctionFlagsService = new \Modules\Trombinoscope\Service\FunctionFlagsService(
        new \Modules\Trombinoscope\Repository\FunctionFlagsRepository($pdo)
    );
    $trombinoscopeService = new \Modules\Trombinoscope\Service\TrombinoscopeService(
        new \Modules\Trombinoscope\Repository\TrombinoscopeRepository($connection),
        $sectionService
    );
    // The printable trombinoscope (GET /trombinoscope/pdf). The photo
    // embedder reads Core\Photo\ImageVariantService's square `thumb`
    // derivative and re-encodes it as JPEG — dompdf runs with
    // isRemoteEnabled = false and cannot decode WebP, so every portrait
    // travels inside the HTML, reduced.
    $trombinoscopePdfService = new \Modules\Trombinoscope\Service\TrombinoscopePdfService(
        $trombinoscopeService,
        $sectionService,
        new \Modules\Trombinoscope\Pdf\StaffPhotoEmbedder(
            $memberPhotoService,
            $fileRepository,
            $imageVariantService,
            $storagePath
        ),
        new \Modules\Trombinoscope\Pdf\TrombinoscopeHtmlBuilder(),
        // The rendered document is kept here until its inputs change.
        $storagePath . '/temp'
    );
    $frontController->registerController(
        \Modules\Trombinoscope\Controller\TrombinoscopeController::class,
        new \Modules\Trombinoscope\Controller\TrombinoscopeController(
            $twig,
            $sectionService,
            $trombinoscopeService,
            $scoutYearResolver,
            $settingService,
            $trombinoscopePdfService,
            $memberPhotoService,
            $journalService
        )
    );

    // The module's three core-hook implementations (§7.4), registered
    // once into $moduleHooks and resolved by their consumers per request:
    // the sections/member pages' "responsable" name, the offline
    // manifest's staff directory, and the Correspondances Desk page's
    // per-function "responsable" flag. The FunctionsController,
    // PageController and OfflineController re-registrations this block
    // used to carry are gone with the per-hook constructor arguments.
    $moduleHooks->register(\Core\Module\SectionResponsableProvider::class, $trombinoscopeService);
    $moduleHooks->register(\Core\Module\StaffDirectoryProvider::class, $trombinoscopeService);
    $moduleHooks->register(\Core\Module\FunctionFlagsProvider::class, $trombinoscopeFunctionFlagsService);
}

// Virtual-event providers (Modules\Calendar\Api\
// VirtualEventProviderInterface, ARCHITECTURE.md §7.6) — the "a module
// extended by another module" direction, which is neither §7.4 (core
// extended by a module) nor §7.5 (a module consuming another's read API).
//
// **This is where the rental ↔ calendar circularity is broken.** `rental`
// consumes `calendar` (it needs the list of calendars to publish onto) and
// `calendar` consumes `rental` (the provider), so neither can be built
// after the other. The registry is created EMPTY here, handed to the
// calendar's controllers below, and appended to from the rental block
// further down — the controllers hold the registry object rather than a
// snapshot of its contents, so a provider registered later still reaches
// them. Same shape as $fileOwnershipCheckers, one level up.
//
// Null when `calendar` is disabled: rental then has nothing to publish
// onto and never builds a provider, which is the clean degradation in that
// direction.
$calendarVirtualEventRegistry = null;

// The retro-link registry (§7.6, see its construction below) — null-seeded
// here so retro's own block can `provide()` into it when calendar is
// enabled, and provably skip when it is not.
$calendarRetroLinks = null;

// The same shape again, for the attendance-sheet link an animateur gets
// in their own agenda: `presences` reads `calendar` (which events belong
// to a section) and `calendar` reads `presences` (the link for this
// reader), so the cycle is broken by a registry the personal feed reads
// at call time. Null when calendar is disabled — presences then has
// nothing to publish onto and never builds a lookup.
$calendarPresenceSheetLinks = null;

// The description enrichers of real events (§7.6), for the personal feed —
// null when calendar is disabled, so an enriching module provably skips.
$calendarDescriptionEnrichers = null;

// And once more for the other direction of the same pair: deleting an
// evening must erase the sheet somebody took on it, which no foreign key
// can do across two modules' tables.
$calendarPresenceEventCleanup = null;

// Who has a say when a whole calendar is emptied (issue #2112): the modules
// that may refuse it, and those that must forget its events.
$calendarEmptyingRegistry = null;

// The one-off cleanup of the titles an ICS import stored with their
// section's name (#2264): run from the data migration module's own wiring,
// which alone knows which events were imported.
$calendarImportedTitleCleanup = null;

// The calendar collaborators other modules consume, seeded null and
// assigned inside the block below — same convention as
// $financeExpectedReceivableForOthers above. Declaring them here rather
// than reaching for $calendarService from inside another module's block is
// what keeps every consumer provably defined.
$calendarServiceForOthers = null;
$calendarIcsBuilderForOthers = null;

if ($isEnabled('calendar')) {
    \Core\Debug\RequestTimeline::mark('module_calendar');
    $calendarVirtualEventRegistry = new \Modules\Calendar\Service\VirtualEventRegistry();
    // The retro-link registry breaks the calendar↔retro cycle the same
    // way the virtual-event registry breaks calendar↔rental (§7.6):
    // built empty here, handed to every service that renders retro
    // links, and filled from retro's own block far below. Before it, the
    // whole calendar had to be built and registered a SECOND time after
    // retro — a duplicate block whose re-registration silently dropped
    // the virtual-event registry from the public controller.
    $calendarRetroLinks = new \Modules\Calendar\Service\RetroEventLinkRegistry();
    $calendarPresenceSheetLinks = new \Modules\Calendar\Service\PresenceSheetLinkRegistry();
    // The lines other modules add to a REAL event's description (§7.6,
    // Api\EventDescriptionEnricherInterface) — carpool is the first. Built
    // empty here, filled from each module's own block, read by the
    // personal feed only: the one feed with an identified reader.
    $calendarDescriptionEnrichers = new \Modules\Calendar\Service\EventDescriptionEnricherRegistry();
    $calendarPresenceEventCleanup = new \Modules\Calendar\Service\PresenceEventCleanupRegistry();
    $calendarEmptyingRegistry = new \Modules\Calendar\Service\CalendarEmptyingRegistry();
    $calendarRepo = new \Modules\Calendar\Repository\CalendarRepository($pdo, $encryptionService);
    $calendarEventRepo = new \Modules\Calendar\Repository\CalendarEventRepository($pdo);
    $calendarPersonalTokenRepo = new \Modules\Calendar\Repository\CalendarPersonalTokenRepository(
        $pdo,
        $encryptionService
    );
    $calendarUnitFeedTokenRepo = new \Modules\Calendar\Repository\CalendarUnitFeedTokenRepository(
        $pdo,
        $encryptionService
    );

    // Api\ScoutYearEventCountProvider (ARCHITECTURE.md §7.5) — read by the
    // "Année scoute" workflow to tell whether this year's éphémérides have
    // been encoded. Left null below when this module is off, which is what
    // makes that workflow drop its "encoder les éphémérides" step.
    $calendarScoutYearEventCount = new \Modules\Calendar\Service\ScoutYearEventCountService($calendarEventRepo);

    $calendarService = new \Modules\Calendar\Service\CalendarService(
        $calendarRepo,
        $calendarEventRepo,
        $sectionService,
        $calendarUnitFeedTokenRepo,
        $calendarRetroLinks
    );
    $calendarNotificationService = new \Modules\Calendar\Service\CalendarNotificationService(
        $schedulerService,
        $settingService,
        $calendarService,
        $calendarEventRepo,
        $notificationService,
        // Who an activity is announced to — personally linked accounts, the
        // same answer the evening-before reminder resolves (#1348).
        new \Modules\Calendar\Service\EventAudienceResolver(
            $userAccountRepo,
            new \Core\Member\SectionAccountRepository($pdo),
            $scoutYearService
        )
    );
    $calendarRetroAutoCreateService = new \Modules\Calendar\Service\CalendarRetroAutoCreateService(
        $schedulerService,
        $calendarRetroLinks
    );
    $calendarEventService = new \Modules\Calendar\Service\CalendarEventService(
        $calendarEventRepo,
        $calendarService,
        $calendarNotificationService,
        $calendarRetroAutoCreateService,
        $calendarPresenceEventCleanup,
        $pdo
    );
    $calendarPersonalFeedService = new \Modules\Calendar\Service\PersonalFeedService(
        $calendarPersonalTokenRepo,
        $calendarService,
        $calendarEventRepo,
        $roleResolver,
        $memberService,
        $userAccountRepo,
        $sectionService,
        $calendarRetroLinks,
        $calendarPresenceSheetLinks,
        // The personal ICS token is the one reader on this site with no
        // session — nothing has resolved a scout year for them, so an
        // access question about them is asked over the whole authorization
        // set rather than in a year picked for them.
        $authorizationYearService,
        $calendarDescriptionEnrichers
    );
    $calendarEventAudienceForOthers = new \Modules\Calendar\Service\EventAudienceLookup(
        $calendarService,
        $calendarEventRepo,
        $calendarPersonalFeedService
    );
    $calendarPickerService = new \Modules\Calendar\Service\CalendarPickerService(
        $calendarService,
        $calendarPersonalFeedService
    );
    $monthGridBuilder = new \Core\View\MonthGrid\MonthGridBuilder();
    $calendarIcsBuilder = new \Modules\Calendar\Service\IcsBuilder();

    $calendarServiceForOthers = $calendarService;
    $calendarIcsBuilderForOthers = $calendarIcsBuilder;
    // CalendarService implements Modules\Calendar\Api\CalendarEventLookupInterface
    // — reused as-is (member page §3's "next upcoming event", groups'
    // "this post is about that event" picker) rather than adding a second
    // lookup surface.
    $calendarEventLookupForOthers = $calendarService;
    // CalendarService also implements Api\SectionEventLookupInterface —
    // the same object, a different contract: « which events are this
    // section's », which is the whole of what an attendance sheet hangs
    // off.
    $calendarSectionEventLookupForOthers = $calendarService;
    // Api\CalendarImportWriterInterface — the data migration module's ICS
    // import writes through this, and through nothing else: an event
    // created without « Nouvelle activité » and with the importing
    // account's rights re-checked at every write.
    $calendarAccountRights = new \Modules\Calendar\Service\AccountCalendarRights(
        $userAccountRepo,
        $roleResolver,
        $authorizationYearService,
        $sectionStaffAuthorizationService,
        $scoutYearResolver,
        $staffYearEligibility
    );
    $calendarImportedTitleCleanup = new \Modules\Calendar\Service\ImportedTitleCleanup(
        $calendarEventRepo,
        $calendarService,
        $settingService,
        $journalService
    );
    $calendarImportWriterForOthers = new \Modules\Calendar\Service\CalendarImportWriter(
        $calendarEventService,
        $calendarService,
        $calendarAccountRights
    );
    // Api\EventLocationWriterInterface (#1894) — a carpool organiser's
    // corrected place, copied to the carpool's events only on request and
    // only where the organiser's OWN calendar rights allow it.
    $calendarEventLocationWriterForOthers = new \Modules\Calendar\Service\EventLocationWriter(
        $calendarEventService,
        $calendarEventRepo,
        $calendarAccountRights
    );

    $frontController->registerController(
        \Modules\Calendar\Controller\CalendarPublicController::class,
        new \Modules\Calendar\Controller\CalendarPublicController(
            $twig,
            $calendarService,
            $calendarPickerService,
            $monthGridBuilder,
            $calendarPersonalFeedService,
            $calendarIcsBuilder,
            new \Modules\Calendar\Service\CalendarFeedLabelService(
                $calendarService,
                new \Modules\Calendar\Repository\CalendarFeedLabelRepository($pdo)
            ),
            $scoutYearResolver,
            $journalService,
            $calendarVirtualEventRegistry,
            (string) ($settingService->get('site_name') ?: 'Unité scoute')
        )
    );
    $frontController->registerController(
        \Modules\Calendar\Controller\CalendarChiefController::class,
        new \Modules\Calendar\Controller\CalendarChiefController(
            $twig,
            $calendarService,
            $calendarPickerService,
            $monthGridBuilder,
            $calendarEventService,
            $sectionService,
            $memberService,
            $scoutYearResolver,
            $journalService,
            $settingService,
            $moduleManager,
            $sectionStaffAuthorizationService,
            // The event dialog's live lookup (#1894), under the same switch
            // as the background geocoding: off means neither ever asks.
            (string) $settingService->get('calendar_geocoding_enabled', 'calendar', '1') === '1'
                ? new \Core\Geo\AddressLocator(
                    $pdo,
                    new \Core\Geo\GeocodingService((string) ($settingService->get('base_url') ?? ''))
                )
                : null,
            creations: $creationGuard
        )
    );
    $frontController->registerController(
        \Modules\Calendar\Controller\CalendarConfigController::class,
        new \Modules\Calendar\Controller\CalendarConfigController(
            $twig,
            $calendarService,
            $sectionService,
            $settingService,
            $journalService,
            $calendarNotificationService,
            new \Modules\Calendar\Service\CalendarEmptyingService(
                $calendarEventRepo,
                $calendarService,
                $calendarEventService,
                $calendarEmptyingRegistry,
                $pdo
            )
        )
    );

    // « Abonner mon calendrier » on the home page's getting-started card
    // (§7.4 hook, §8.131, #1812) — resolved per request through
    // $moduleHooks, so with the module off the card has no calendar line.
    $moduleHooks->register(
        \Core\Module\GettingStartedCalendarProvider::class,
        new \Modules\Calendar\Service\GettingStartedCalendarStep($calendarPersonalTokenRepo)
    );

    // An event location's point (#1894) is looked up like a carpool's: NOT
    // periodic, seeded only while an event to come is waiting
    // (Tests\Modules\Camps\Task\GeocodeSeedWiringTest explains the spin
    // the unconditional version caused).
    // Switched off, the task would only wake to do nothing, again and again.
    if (
        (string) $settingService->get('calendar_geocoding_enabled', 'calendar', '1') === '1'
        && $calendarEventRepo->countPendingGeocoding((new DateTimeImmutable())->format('Y-m-d')) > 0
    ) {
        $schedulerService->seed(
            'calendar',
            \Modules\Calendar\Task\GeocodeEventsHandler::TASK_KEY,
            \Modules\Calendar\Task\GeocodeEventsHandler::REFERENCE,
            '+1 minute'
        );
    }

    // The event dialog draws a map (#1894): the CSP has to let the tiles
    // in, whether or not camps or covoiturage is enabled.
    $mapTileOrigin = \Core\Geo\MapTiles::ORIGIN;
}

// Documents officiels (specifications.md §44) — the federation's own forms,
// pre-filled. Placed after the calendar block because its event picker
// consumes $calendarEventLookupForOthers, which is null while that module
// is off: the picker then disappears and the two date fields stay.
//
// The block this module contributes to a member's own page is wired further
// down, where MemberPageService is rebuilt — the same place every other
// optional page block is.
$memberOfficialDocumentsProvider = null;
if ($isEnabled('official_documents')) {
    \Core\Debug\RequestTimeline::mark('module_official_documents');
    $parentalAuthorizationService = new \Modules\OfficialDocuments\Service\ParentalAuthorizationService(
        $memberService,
        $sectionService,
        $settingService,
        $moduleHooks
    );
    // The health sheet's one storage path. Encryption lives in the
    // Repository and nowhere else (specifications.md §44), so this is the
    // only place the encryption service reaches it.
    $healthSheetRepository = new \Modules\OfficialDocuments\Repository\HealthSheetRepository(
        $pdo,
        $encryptionService
    );
    $healthSheetService = new \Modules\OfficialDocuments\Service\HealthSheetService(
        $healthSheetRepository,
        $journalService,
        $settingService
    );
    // A merge brings the child's sheet along (issue #1462).
    $registerMemberMergeListener(new \Modules\OfficialDocuments\Service\HealthSheetMergeListener(
        $healthSheetRepository,
        $journalService
    ));
    $officialDocumentsAccess = new \Modules\OfficialDocuments\Security\OwnMemberOnly($memberService);

    $memberOfficialDocumentsProvider = new \Modules\OfficialDocuments\Service\MemberDocumentsSummaryService(
        $healthSheetService
    );

    $frontController->registerController(
        \Modules\OfficialDocuments\Controller\HealthSheetController::class,
        new \Modules\OfficialDocuments\Controller\HealthSheetController(
            $twig,
            $officialDocumentsAccess,
            $healthSheetService,
            new \Modules\OfficialDocuments\Service\HealthSheetPdfService(
                \Modules\OfficialDocuments\Pdf\TemplateLibrary::shipped()
            )
        )
    );

    // The retention purge's FIRST occurrence has to be seeded here:
    // declaring a handler in module.json only teaches SchedulerRunner which
    // class handles the key, and a self-rescheduling task nobody ever
    // queued reschedules itself never (ARCHITECTURE.md §8.49).
    // Tests\Modules\OfficialDocuments\ModuleSchedulingTest fails if this
    // drifts from module.json's `scheduled_tasks`.
    //
    // `seed()` and NOT `rearm()`, which is the question this call site asks
    // (ARCHITECTURE.md §8.5): « cette chaîne est-elle vivante » — `pending`
    // OR `processing`. `rearm()`'s guard sees `pending` only, so a request
    // landing while the daily pass is `processing` finds nothing and queues
    // a SECOND chain; this runs on every page load, so that window is hit
    // regularly. On a purge, a duplicate chain means duplicate delete
    // passes and duplicate journal entries about a family's health data.
    $schedulerService->seed(
        'official_documents',
        \Modules\OfficialDocuments\Task\PurgeHealthSheetsHandler::TASK_KEY,
        \Modules\OfficialDocuments\Task\PurgeHealthSheetsHandler::REFERENCE,
        new DateTimeImmutable()
    );

    $frontController->registerController(
        \Modules\OfficialDocuments\Controller\ParentalAuthorizationController::class,
        new \Modules\OfficialDocuments\Controller\ParentalAuthorizationController(
            $twig,
            $memberService,
            $userAccountRepo,
            $parentalAuthorizationService,
            new \Modules\OfficialDocuments\Service\ParentalAuthorizationPdfService(
                \Modules\OfficialDocuments\Pdf\TemplateLibrary::shipped()
            ),
            $calendarEventLookupForOthers
        )
    );
}

// Presences declares `"requires": ["calendar"]`, so ModuleManager never
// reports it enabled while the calendar is off — the null check below is
// belt and braces, and it is what makes the dependency provable at the
// one place that wires it rather than only in a manifest.
// Merges bring an animé's evenings along (issue #1462) — whether or not
// the calendar is there to show them: the rows exist either way.
if ($isEnabled('presences')) {
    $registerMemberMergeListener(new \Modules\Presences\Service\PresenceMergeListener(
        new \Modules\Presences\Repository\PresenceRepository($pdo, $encryptionService),
        $journalService,
        new \Modules\Presences\Repository\FamilyNoteRepository($pdo, $encryptionService)
    ));
}

// The same pair the other way round: the calendar tells this module that
// an evening is gone, so its states, its comments, what the families said
// and its short code go with it. Wired whether or not the module is
// enabled (issue #1731): a disabled module keeps its tables, and deleting
// the evening while it is off used to leave all of that behind, with no
// screen left to reach it. Only a site that never installed the module has
// nothing to forget — the registry row says so, asked when an evening is
// deleted rather than on every request.
if ($calendarPresenceEventCleanup !== null) {
    $calendarPresenceEventCleanup->provide(new \Modules\Presences\Service\InstalledPresenceEventCleanup(
        new \Modules\Presences\Service\PresenceEventCleanupService(
            new \Modules\Presences\Repository\PresenceRepository($pdo, $encryptionService),
            new \Modules\Presences\Repository\PresenceEventLinkRepository($pdo),
            new \Modules\Presences\Repository\FamilyNoteRepository($pdo, $encryptionService)
        ),
        static fn (): bool => $moduleRegistryRepo->findByModuleId('presences') !== null
    ));
}

if ($isEnabled('presences') && $calendarSectionEventLookupForOthers !== null) {
    \Core\Debug\RequestTimeline::mark('module_presences');
    $presenceRepository = new \Modules\Presences\Repository\PresenceRepository($pdo, $encryptionService);
    $presenceEventLinkRepository = new \Modules\Presences\Repository\PresenceEventLinkRepository($pdo);
    $presenceFamilyNoteRepository = new \Modules\Presences\Repository\FamilyNoteRepository($pdo, $encryptionService);
    // The section boundary is core's own service, injected rather than
    // re-derived: one rule, one implementation, for the documents page,
    // the calendar, Départs and now the sheets.
    $presenceAuthorization = new \Modules\Presences\Service\PresenceAuthorizationService(
        $sectionStaffAuthorizationService
    );
    // What the families said (#1713), as the staff's screens read it:
    // the note and the names of its authors.
    $presenceFamilySides = new \Modules\Presences\Service\FamilySideReader(
        $presenceFamilyNoteRepository,
        $userAccountRepo
    );
    // The family side (#1713). The notifier tells the section's staff of
    // a late change (D14); the service is the one every family-side
    // caller (page, endpoints) is handed, so it carries the notifier.
    $presenceFamilyChangeNotifier = new \Modules\Presences\Family\FamilyChangeNotifier(
        $notificationService,
        $sectionService,
        $sectionStaffAuthorizationService,
        $userAccountRepo,
        $encryptionService,
        $memberAccountResolver
    );
    $presenceFamilyAbsenceService = new \Modules\Presences\Family\FamilyAbsenceService(
        $memberService,
        $sectionService,
        $calendarSectionEventLookupForOthers,
        $calendarEventAudienceForOthers,
        $presenceFamilyNoteRepository,
        \Modules\Presences\Family\FamilyAbsenceRules::fromSettings($settingService),
        $journalService,
        $presenceFamilyChangeNotifier,
        new \Core\Security\AccountActionLog($pdo)
    );
    $presenceSheetService = new \Modules\Presences\Service\PresenceSheetService(
        $calendarSectionEventLookupForOthers,
        $presenceAuthorization,
        $sectionService,
        $presenceRepository,
        $presenceFamilySides
    );
    $presenceRegisterService = new \Modules\Presences\Service\PresenceRegisterService(
        $calendarSectionEventLookupForOthers,
        $scoutYearService,
        $sectionService,
        $presenceRepository,
        $presenceFamilyNoteRepository
    );

    $presenceAnimeService = new \Modules\Presences\Service\PresenceAnimeService(
        $presenceAuthorization,
        $presenceSheetService,
        $presenceRegisterService,
        $presenceRepository,
        $presenceFamilySides
    );
    // The other half of the calendar ↔ presences pair (§7.6): the personal
    // feed renders a link to the sheet through the registry it was built
    // with — provide this module's lookup into it. The registry exists
    // here by construction: this block only runs with the calendar's
    // section lookup in hand, which is set in the same block that builds
    // the registry.
    $calendarPresenceSheetLinks->provide(new \Modules\Presences\Service\PresenceSheetLinkService(
        $presenceSheetService,
        $presenceEventLinkRepository,
        $shortUrlService,
        (string) ($settingService->get('base_url') ?: '')
    ));
    // A parent's agenda gets « Prévenir d'une absence » under each meeting
    // of a child's section (#1713, D13) — personal feed only, like the
    // carpool line, through the same registry.
    $calendarDescriptionEnrichers->register(new \Modules\Presences\Family\FamilyAbsenceAgendaEnricher(
        $presenceFamilyAbsenceService,
        $calendarSectionEventLookupForOthers,
        new \Modules\Presences\Service\EventLinkCodes($presenceEventLinkRepository, $shortUrlService),
        (string) ($settingService->get('base_url') ?: '')
    ));
    $presenceExportService = new \Modules\Presences\Service\PresenceExportService(
        $presenceRegisterService,
        $sectionService,
        $presenceRepository,
        $presenceFamilyNoteRepository
    );

    $frontController->registerController(
        \Modules\Presences\Controller\PresencesController::class,
        new \Modules\Presences\Controller\PresencesController(
            $twig,
            $presenceAuthorization,
            $presenceSheetService,
            $presenceRegisterService,
            $presenceAnimeService,
            $presenceExportService,
            $memberService,
            $scoutYearResolver,
            $journalService
        )
    );

    // The families' side (#1713): « Absences », where a parent excuses a
    // child and leaves a word for the staff — through the one
    // $presenceFamilyAbsenceService built above, which carries the
    // late-change notifier.
    $frontController->registerController(
        \Modules\Presences\Controller\FamilyAbsencesController::class,
        new \Modules\Presences\Controller\FamilyAbsencesController(
            $twig,
            $presenceFamilyAbsenceService,
            new \Modules\Presences\Family\FamilyAbsencePageService(
                $presenceFamilyAbsenceService,
                $sectionService,
                $userAccountRepo
            ),
            $scoutYearResolver
        )
    );

    // Menu hook (Core\Module\MenuEntryProvider, §7.4): « Absences » in
    // Espace membres › Activités, only for an account linked to an animé
    // (D1). Same rebuild-and-re-derive dance as the banner block; see
    // Core\View\DynamicMenuRegistrar for why it cannot happen earlier.
    $presenceFamilyMenuEntries = $dynamicMenuRegistrar->register(
        $menuBuilder,
        [new \Modules\Presences\Menu\FamilyAbsenceMenuHookService(
            $presenceFamilyAbsenceService,
            // The year the page itself asks in: who is « a parent » is an
            // access question, never the previewed year's.
            $scoutYearResolver->getAuthorizationYear()->id
        )],
        AuthSession::isAuthenticated() ? AuthSession::getEmail() : null
    );
    if ($presenceFamilyMenuEntries !== []) {
        $menus = $menuBuilder->build();
        $twig->addGlobal('menus', $menus);

        $presenceFamilyMenuActive = $dynamicMenuRegistrar->resolveActive(
            $presenceFamilyMenuEntries,
            $currentPath,
            $activeMenuId,
            $activePageUrl,
            $bestMatchLength
        );
        $activeMenuId = $presenceFamilyMenuActive['menuId'];
        $activePageUrl = $presenceFamilyMenuActive['pageUrl'];
        $bestMatchLength = $presenceFamilyMenuActive['matchLength'];
        $twig->addGlobal('active_menu_id', $activeMenuId);
        $twig->addGlobal('active_page_url', $activePageUrl);
    }
}

if ($isEnabled('sos_staff')) {
    // A merge brings the on-call planning and the default number along (issue #1462).
    $registerMemberMergeListener(new \Modules\SosStaff\Service\SosMergeListener(
        new \Core\Member\Duplicate\MergeRowRepository($pdo),
        $journalService
    ));
    \Core\Debug\RequestTimeline::mark('module_sos_staff');
    $sosProviderCredentialRepo = new \Modules\SosStaff\Repository\ProviderCredentialRepository(
        $pdo,
        $encryptionService
    );
    $sosSettingsRepo = new \Modules\SosStaff\Repository\SosSettingsRepository($pdo);
    $sosExcludedSectionRepo = new \Modules\SosStaff\Repository\ExcludedSectionRepository($pdo);
    $sosOnCallRepo = new \Modules\SosStaff\Repository\OnCallRepository($pdo);

    // Simulated telephony (ARCHITECTURE.md §8.63): where test_tools is on,
    // the installation is a reference or local one, AND the switch is
    // armed, a simulated line stands in for the configured provider so an
    // end-to-end run can drive this module. Armed but no longer acting
    // (recorded on $sandboxLossState above), a line that refuses
    // everything stands in instead, so the real SOS line is not driven
    // again behind anybody's back (issue #1469). Null everywhere else.
    $sosSimulatedProvider = \Modules\TestTools\Telephony\SimulatedTelephony::providerFor(
        $isEnabled('test_tools'),
        $installationProfile,
        $settingService,
        $sandboxLossState
    );
    $sosProviderConfigService = new \Modules\SosStaff\Service\ProviderConfigService(
        $sosProviderCredentialRepo,
        null,
        $sosSimulatedProvider
    );
    // The responsable hook resolves at CONSTRUCTION here, which is
    // order-sensitive by design: trombinoscope's block (the registrant)
    // runs before this one, exactly as it had to when the hook travelled
    // as a variable (Core\Module\SectionResponsableProvider, §7.4). Null
    // without it — the default number's auto-resolution then falls back
    // to the first Staff d'U roster member.
    $sosSettingsService = new \Modules\SosStaff\Service\SosSettingsService(
        $sosExcludedSectionRepo,
        $sosSettingsRepo,
        $sectionService,
        $memberYearRepo,
        $unitStaffSectionService,
        $settingService,
        $moduleHooks->getOptional(\Core\Module\SectionResponsableProvider::class)
    );
    // No operator configured, or the last redirect change failed (#718 § C
    // point 9) — read from the stored outcome, never from the operator.
    $attentionProviders[] = new \Modules\SosStaff\Service\SosAttentionProvider(
        $sosProviderConfigService,
        $sosSettingsService,
        // The scheduled checks of the line have stopped (issue #1520).
        new \Modules\SosStaff\Service\LineCheckWatch($sosSettingsService, $schedulerService)
    );
    $sosOnCallService = new \Modules\SosStaff\Service\OnCallService(
        $sosOnCallRepo,
        $schedulerService,
        $sosSettingsService
    );
    // The handover pair is told through the notification centre (the
    // types module.json declares) rather than by a direct mail — hence the
    // NotificationService here. sendAdminAlert() mails every chef d'unité
    // directly and adds the `sos_staff.redirect_failed` notification.
    $sosRedirectService = new \Modules\SosStaff\Service\RedirectService(
        $sosProviderConfigService,
        $sosSettingsService,
        $memberService,
        $userAccountRepo,
        $mailService,
        $journalService,
        $emailTemplateRenderer,
        $notificationService,
        $memberAccountResolver,
        new \Core\Member\SectionAccountRepository($pdo)
    );

    $frontController->registerController(
        \Modules\SosStaff\Controller\SosConfigController::class,
        new \Modules\SosStaff\Controller\SosConfigController(
            $twig,
            $sosProviderConfigService,
            $sosSettingsService,
            $sectionService,
            $journalService,
            $settingService
        )
    );
    $frontController->registerController(
        \Modules\SosStaff\Controller\SosAdminController::class,
        new \Modules\SosStaff\Controller\SosAdminController(
            $twig,
            $sosProviderConfigService,
            $sosSettingsService,
            $sosOnCallService,
            $sosRedirectService,
            $sectionService,
            $schedulerService,
            $scoutYearResolver,
            $journalService,
            // The planning's section-activity columns consume the
            // calendar module's read Api (§7.5) and no-op when it's
            // disabled ($calendarServiceForOthers is then still null).
            $calendarServiceForOthers
        )
    );

    // Duty periods reach the calendar as virtual events (§7.6) computed
    // live from the on-call assignments — same append-after-construction
    // registry pattern as the rental module's occupancy provider. A
    // non-null registry implies the calendar block ran, which is also
    // where $calendarServiceForOthers was assigned.
    if ($calendarVirtualEventRegistry !== null) {
        $calendarVirtualEventRegistry->register(new \Modules\SosStaff\Calendar\SosVirtualEventProvider(
            $sosOnCallRepo,
            $memberService,
            $calendarServiceForOthers,
            // Issue #1520: a duty of somebody the line can no longer follow
            // is published as not covered.
            static fn(int $scoutYearId): array => array_column(
                $sosSettingsService->getStaffOptions($scoutYearId),
                'member_id'
            )
        ));
    }
}

if ($isEnabled('attestations')) {
    // A merge brings the lines of a batch being prepared along (issue #1462).
    $registerMemberMergeListener(new \Modules\Attestations\Service\AttestationMergeListener(
        new \Core\Member\Duplicate\MergeRowRepository($pdo),
        $journalService
    ));
    \Core\Debug\RequestTimeline::mark('module_attestations');
    $attestationBatchRepository = new \Modules\Attestations\Repository\BatchRepository($connection);
    $attestationLineRepository = new \Modules\Attestations\Repository\BatchLineRepository(
        $connection,
        $encryptionService
    );
    $attestationMemberRepository = new \Modules\Attestations\Repository\MemberNameRepository(
        $connection,
        $encryptionService
    );
    $attestationFunctionResolver = new \Modules\Attestations\Service\LineFunctionResolver(
        new \Modules\Attestations\Repository\MemberFunctionRepository($connection)
    );

    $frontController->registerController(
        \Modules\Attestations\Controller\AttestationsController::class,
        new \Modules\Attestations\Controller\AttestationsController(
            $twig,
            $attestationBatchRepository,
            $scoutYearService,
            $scoutYearResolver,
            new \Modules\Attestations\Service\BatchDepositService(
                $connection,
                $attestationBatchRepository,
                $attestationLineRepository,
                $attestationMemberRepository,
                new \Modules\Attestations\Service\AttestationPdfReader(),
                new \Modules\Attestations\Service\AttestationPdfSplitter(),
                $encryptedFileStorageService,
                $journalService,
                $attestationFunctionResolver
            ),
            $storagePath
        )
    );

    $attestationVerificationService = new \Modules\Attestations\Service\BatchVerificationService(
        $connection,
        $attestationBatchRepository,
        $attestationLineRepository,
        $fileRepository,
        $encryptedFileStorageService,
        $journalService,
        $attestationFunctionResolver
    );

    $frontController->registerController(
        \Modules\Attestations\Controller\BatchController::class,
        new \Modules\Attestations\Controller\BatchController(
            $twig,
            $attestationBatchRepository,
            $attestationLineRepository,
            $attestationMemberRepository,
            $attestationVerificationService,
            new \Modules\Attestations\Service\BatchPublicationService(
                $connection,
                $attestationBatchRepository,
                $attestationLineRepository,
                $attestationVerificationService,
                $memberDocumentRepository,
                $schedulerService,
                $journalService
            ),
            new \Modules\Attestations\Service\BatchResetService(
                $connection,
                $attestationBatchRepository,
                $attestationLineRepository,
                $memberDocumentRepository,
                $encryptedFileStorageService,
                $journalService
            ),
            new \Modules\Attestations\Service\DuplicateDetector($attestationLineRepository),
            $scoutYearService,
            $attestationFunctionResolver
        )
    );

    $frontController->registerController(
        \Modules\Attestations\Controller\CoverageController::class,
        new \Modules\Attestations\Controller\CoverageController(
            $twig,
            new \Modules\Attestations\Service\CoverageService(
                $attestationMemberRepository,
                $attestationLineRepository
            ),
            $scoutYearResolver,
            $scoutYearService
        )
    );
}

if ($isEnabled('banner')) {
    \Core\Debug\RequestTimeline::mark('module_banner');
    $bannerRepo = new \Modules\Banner\Repository\BannerRepository($pdo);
    $bannerService = new \Modules\Banner\Service\BannerService($bannerRepo, $editableContentService);

    $frontController->registerController(
        \Modules\Banner\Controller\BannerConfigController::class,
        new \Modules\Banner\Controller\BannerConfigController(
            $twig,
            $bannerService,
            $journalService,
            $memberService,
            $scoutYearResolver
        )
    );

    // The home page's banner hook (§7.4) — resolved per request through
    // $moduleHooks, no PageController re-registration.
    $moduleHooks->register(\Core\Module\HomeBannerProvider::class, $bannerService);

    // Menu hook (Core\Module\MenuEntryProvider, §7.4): the « Bannière »
    // entry of Espace chefs d'U, contributed only to somebody the page
    // will actually let in — the same narrowing, and the same reason, as
    // the retro block further down (issue #347).
    $bannerMenuEntries = $dynamicMenuRegistrar->register(
        $menuBuilder,
        [new \Modules\Banner\Menu\BannerMenuHookService(
            $memberService,
            $scoutYearResolver,
            \Core\Security\Role::fromString(AuthSession::getRole())
        )],
        AuthSession::isAuthenticated() ? AuthSession::getEmail() : null
    );
    if ($bannerMenuEntries !== []) {
        $menus = $menuBuilder->build();
        $twig->addGlobal('menus', $menus);

        $bannerMenuActive = $dynamicMenuRegistrar->resolveActive(
            $bannerMenuEntries,
            $currentPath,
            $activeMenuId,
            $activePageUrl,
            $bestMatchLength
        );
        $activeMenuId = $bannerMenuActive['menuId'];
        $activePageUrl = $bannerMenuActive['pageUrl'];
        $bestMatchLength = $bannerMenuActive['matchLength'];
        $twig->addGlobal('active_menu_id', $activeMenuId);
        $twig->addGlobal('active_page_url', $activePageUrl);
    }
}

// Shared documents (module « documents »): the unit's rules, charter,
// kit list… on a public page filtered by the reader, and a management
// screen for the chef d'unité. The module never serves bytes: every
// download goes through /files/{id} and FileAccessGuard (SECURITY.md §6).
if ($isEnabled('documents')) {
    \Core\Debug\RequestTimeline::mark('module_documents');
    $documentRepository = new \Modules\Documents\Repository\DocumentRepository($pdo);
    $documentDirectLinkGrants = new \Modules\Documents\File\DirectLinkGrants();
    // A document's file (owner_type 'document') is served past its
    // role_min only by this checker: an unlisted one only to a session
    // that came through its address. With the module off, no checker
    // answers and the guard refuses — fail-closed.
    $fileOwnershipCheckers[] = new \Modules\Documents\File\DocumentFileOwnershipChecker(
        $documentRepository,
        $documentDirectLinkGrants
    );
    $documentService = new \Modules\Documents\Service\DocumentService(
        $documentRepository,
        new \Modules\Documents\Repository\DocumentVersionRepository($pdo),
        $uploadHandler,
        $fileRepository,
        $attachedFileRemover,
        $journalService,
        $storagePath,
        new \Core\Pdf\PdfCompressor($storagePath . '/temp'),
        // The cron compresses when it can (#804); the upload only queues it.
        $schedulerService,
        $settingService
    );
    $frontController->registerController(
        \Modules\Documents\Controller\DocumentsPublicController::class,
        new \Modules\Documents\Controller\DocumentsPublicController($twig, $documentService, $documentDirectLinkGrants)
    );
    $frontController->registerController(
        \Modules\Documents\Controller\DocumentsAdminController::class,
        new \Modules\Documents\Controller\DocumentsAdminController(
            $twig,
            $documentService,
            (string) ($settingService->get('base_url') ?? '')
        )
    );

    // « 3 documents sont expirés » (#731): one aggregated point, leading to
    // the list where each expired document carries a red tag.
    $attentionProviders[] = new \Modules\Documents\Service\DocumentsAttentionProvider($documentService);
}

// Inbound mail (§7). The message-consumer registry — the ARCHITECTURE.md
// §7.6 pattern — now lives entirely on the scheduler path: it is built,
// with every enabled module's consumer, inside the sync handler's lazy
// factory in public/scheduler-bootstrap.php, since nothing on the web
// path ever reads it.
//
// Null when `inbound_mail` is disabled: a consumer module then shows no
// communications, which is the clean degradation in that direction.
$inboundMailForOthers = null;

if ($isEnabled('inbound_mail')) {
    \Core\Debug\RequestTimeline::mark('module_inbound_mail');
    $inboundMailboxRepository = new \Modules\InboundMail\Repository\InboundMailboxRepository($pdo, $encryptionService);
    $inboundMessageRepository = new \Modules\InboundMail\Repository\InboundMessageRepository($pdo, $encryptionService);

    // Built before the service: it is both the file-access checker's source
    // of consumers and the service's way of telling a consumer one of its
    // associations has gone (`onUnlinked()`). Empty here and filled by each
    // consumer module's block below with a FACTORY, so an ordinary page
    // view builds none of them — §7.6's mutable-registry pattern.
    $inboundReadConsumers = new \Modules\InboundMail\Service\MessageConsumerRegistry();

    // Signed reply addresses (§8.58): what a consumer puts in the
    // Reply-To of what it sends, and what the sync recognises coming
    // back. One instance for both directions, so the box it mints for is
    // the box it reads.
    $inboundReplyAddresses = new \Modules\InboundMail\Service\ReplyAddressService(
        $inboundMailboxRepository,
        $encryptionService,
        $settingService
    );

    $inboundMailForOthers = new \Modules\InboundMail\Service\InboundMailService(
        $inboundMessageRepository,
        $inboundMailboxRepository,
        new \Core\File\FileRepository($pdo),
        $inboundReadConsumers,
        null,
        $inboundReplyAddresses,
        // Row AND bytes when a message, a box or a retention window takes
        // an attachment away (#242).
        $encryptedFileStorageService,
        // Every association a person makes or removes, ids only (#1519).
        $journalService
    );

    // **And the seed mailboxes learn where to ask** (roadmap IT-07).
    //
    // Built four thousand lines above, with the one `MailService` every
    // page uses, and given the module only now: it answers « which boxes
    // are seed boxes » through `probeAddressesFor()`, which is the scope
    // mechanism that already answers « who reads what » (D10). Without
    // this line the feature is wired, green and inert — a shape this file
    // has met before and the reason the comment beside the send receipts
    // says what it says.
    $seedMailboxes->useInboundMail($inboundMailForOthers);

    // The core's own consumer (roadmap IT-03). It has to be on THIS
    // registry and not only on the scheduler's: `probeAddressesFor()` and
    // the gateway's other answers about who reads which box are given this
    // one, and a consumer absent from it would be told it reads no box at
    // all — silently, which is the worst shape that mistake can take.
    //
    // A factory like every other entry here: the verification's own
    // graph is built when somebody asks about it, never on a page view.
    $inboundReadConsumers->registerFactory(
        \Core\Mail\Feedback\ReturnPathVerifier::CONSUMER_ID,
        static fn(): \Modules\InboundMail\Api\MessageConsumerInterface =>
            new \Core\Mail\Feedback\ReturnPathConsumer(
                new \Core\Mail\Feedback\ReturnPathVerifier(
                    new \Core\Mail\Feedback\ReturnProbeRepository($pdo, $encryptionService),
                    $mailService,
                    $journalService,
                    $inboundMailForOthers
                ),
                $settingService
            )
    );

    // The bounce consumer (roadmap IT-05), registered on the same
    // registry and for the same reason: a consumer absent from it can
    // never be granted the scope it needs, silently.
    $inboundReadConsumers->registerFactory(
        \Core\Mail\Feedback\Bounce\BounceConsumer::CONSUMER_ID,
        static fn(): \Modules\InboundMail\Api\MessageConsumerInterface =>
            new \Core\Mail\Feedback\Bounce\BounceConsumer(
                new \Core\Mail\Feedback\Bounce\BounceService(
                    new \Core\Mail\Feedback\Bounce\BounceStateRepository($pdo, $encryptionService),
                    $journalService,
                    new \Core\Mail\Feedback\Bounce\MemberBounceNotifier(
                        $notificationService,
                        new \Core\Security\UserAccountRepository($pdo, $encryptionService),
                        $encryptionService
                    )
                ),
                // Built here rather than reusing $mailProbeRepository: this
                // factory is an arrow function, so it captures by value at
                // the line above — and that variable is assigned two
                // hundred lines further down (issue #419).
                new \Core\Mail\Probe\MailProbeRepository($pdo, $encryptionService)
            )
    );

    // The DMARC consumer (roadmap IT-06), on the same registry and for
    // the same reason. This one also reads an attachment's bytes through
    // `Api\PayloadConsumerInterface` — the narrow door a machine feed
    // needs, since `AttachmentPolicy` rightly refuses archives and
    // `CandidateAttachment` carries no bytes.
    $inboundReadConsumers->registerFactory(
        \Core\Mail\Feedback\Dmarc\DmarcConsumer::CONSUMER_ID,
        static fn(): \Modules\InboundMail\Api\MessageConsumerInterface =>
            new \Core\Mail\Feedback\Dmarc\DmarcConsumer(
                new \Core\Mail\Feedback\Dmarc\DmarcReportParser(),
                new \Core\Mail\Feedback\Dmarc\DmarcReportRepository($pdo),
                new \Core\Mail\Feedback\Dmarc\BoundedArchive(),
                \Core\Mail\MailIdentity::fromSettings($settingService),
                $journalService
            )
    );

    // The seed consumer (roadmap IT-07), on the same registry and for the
    // same reason again — it is what makes « boîtes témoins » appear among
    // the modules a box can be reserved to, and which boxes it reads
    // follows from their purpose like every other consumer's (§8.58).
    //
    // It is also the one consumer on this site that declares
    // `Api\PruningConsumerInterface`: a box receiving a copy of every
    // mailing has to empty itself, or it stops being a measuring
    // instrument. Its two locks are documented on that interface.
    $inboundReadConsumers->registerFactory(
        \Core\Mail\Feedback\Seed\SeedConsumer::CONSUMER_ID,
        static fn(): \Modules\InboundMail\Api\MessageConsumerInterface =>
            new \Core\Mail\Feedback\Seed\SeedConsumer(
                new \Core\Mail\Feedback\Seed\SeedCopyRepository($pdo, $encryptionService),
                $settingService
            )
    );

    // One-time reprise for installs that stored a message's consumer and
    // business reference in the message's own columns, before
    // inbound_message_links existed. Each of those triplets becomes an
    // association; the legacy columns stay until the release that drops
    // them (modules/inbound_mail/drops.sql says why), because this runs
    // long after MigrationRunner on the very request that would have
    // removed them. Same shape as member_section_periods_backfilled above.
    if ($settingService->get('inbound_mail_links_migrated') !== '1') {
        $settingService->register(
            'inbound_mail_links_migrated',
            '0',
            'boolean',
            'Associations de courrier reconstituées',
            'Indique si les messages entrants antérieurs ont été rattachés à leurs objets via la table '
                . 'd\'associations.',
            null,
            null,
            null,
            false,
            999
        );

        $inboundMessageRepository->backfillLinks();

        $settingRepo->updateValue(null, 'inbound_mail_links_migrated', '1');
        $settingService->clearCache();
    }

    // One-time reprise of the reception date (issue #1534). Retention, the
    // quota's emergency purge and the listing go by `received_at` since
    // then, and a message stored before the column existed has only the
    // moment it was stored to offer. The nightly purge runs the same
    // statement before it reads, so a purge reached before any page load
    // judges no row on a NULL either.
    if ($settingService->get('inbound_mail_received_at_backfilled') !== '1') {
        $settingService->register(
            'inbound_mail_received_at_backfilled',
            '0',
            'boolean',
            'Date de réception du courrier reconstituée',
            'Indique si les messages entrants antérieurs ont reçu leur date de réception (celle de leur '
                . 'enregistrement), sur laquelle se fondent la conservation et le tri.',
            null,
            null,
            null,
            false,
            999
        );

        $inboundMessageRepository->backfillReceivedAt();

        $settingRepo->updateValue(null, 'inbound_mail_received_at_backfilled', '1');
        $settingService->clearCache();
    }

    // One-time reprise of the attachments written before they had an
    // owner. Until it runs they are gated by their `role_min` floor alone,
    // which is to say readable by any intendant walking /files/{id}.
    if ($settingService->get('inbound_mail_attachment_owners_migrated') !== '1') {
        $settingService->register(
            'inbound_mail_attachment_owners_migrated',
            '0',
            'boolean',
            'Propriété des pièces jointes reconstituée',
            'Indique si les pièces jointes entrantes antérieures ont été rattachées à leur message pour le contrôle '
                . 'd\'accès.',
            null,
            null,
            null,
            false,
            999
        );

        $inboundMailForOthers->backfillAttachmentOwners();

        $settingRepo->updateValue(null, 'inbound_mail_attachment_owners_migrated', '1');
        $settingService->clearCache();
    }

    // One-time reprise of the HTML bodies stored while images were still
    // removed by a regular expression a nested tag could get past (issue
    // #1122). In steps, and resumed on the next request: the setting holds
    // the last message id cleaned, then « done ».
    $resanitizedThrough = $settingService->get('inbound_mail_html_bodies_resanitized');
    if ($resanitizedThrough !== 'done') {
        if ($resanitizedThrough === null) {
            $settingService->register(
                'inbound_mail_html_bodies_resanitized',
                '0',
                'text',
                'Corps HTML du courrier entrant nettoyés à nouveau',
                'Indique jusqu\'où les corps HTML des messages entrants déjà conservés ont été nettoyés '
                    . 'à nouveau (images distantes retirées), puis « done ».',
                null,
                null,
                null,
                false,
                999
            );
        }

        // A failure here must never cost the page: a row that fails is
        // skipped inside the step, and anything else (the batch's own read)
        // leaves the cursor where it was for the next request to retry,
        // while this one carries on.
        try {
            $step = $inboundMailForOthers->resanitizeStoredHtmlBodies(
                new \Modules\InboundMail\Service\MessageContentSanitizer(new \Core\Security\HtmlSanitizer()),
                (int) $resanitizedThrough,
                200
            );

            $settingRepo->updateValue(
                null,
                'inbound_mail_html_bodies_resanitized',
                $step['done'] ? 'done' : (string) $step['last_id']
            );
            $settingService->clearCache();
        } catch (\Throwable $resanitizeError) {
            error_log('Inbound mail HTML reprise deferred: ' . $resanitizeError->getMessage());
        }
    }

    // One-time reprise of the `unsorted` associations Camps used to make
    // (IT-07). The reference was a bucket masquerading as a stay — with
    // its own retention, its own screen and its own purge task, all
    // duplicating what this module now does once for everybody. Removing
    // the rows IS the migration: the messages stay, become "nothing points
    // at this", and fall under the retention they should always have been
    // under. Nothing is deleted here; the nightly purge decides that, on
    // the duration the unit chose.
    if ($settingService->get('inbound_mail_unsorted_dropped') !== '1') {
        $settingService->register(
            'inbound_mail_unsorted_dropped',
            '0',
            'boolean',
            'Références réservées du courrier retirées',
            'Indique si les rattachements au pseudo-dossier « non classé » des camps ont été retirés.',
            null,
            null,
            null,
            false,
            999
        );

        $inboundMessageRepository->dropReservedReference('camps', 'unsorted');

        // And the duration those messages were kept for. Camps stops
        // declaring `camps_unsorted_retention_months` in this release, so
        // the value has to move BEFORE a later camps version bump prunes
        // the row — the same expand-then-contract sequencing the link
        // columns needed. A unit that had chosen six months keeps six
        // months; one that had not gets the 90-day default.
        \Modules\InboundMail\Task\PurgeUnlinkedMessagesHandler::inheritCampsRetention(
            $settingService,
            $settingRepo
        );

        // And the scheduled task that used to empty that bucket. It no
        // longer exists as a class, so a pending occurrence would be
        // resolved to nothing on every tick, forever.
        (new \Core\Scheduler\SchedulerRepository($pdo))->deleteByTaskKey('camps', 'purge_unsorted_mail');

        $settingRepo->updateValue(null, 'inbound_mail_unsorted_dropped', '1');
        $settingService->clearCache();
    }

    // Who may download an inbound attachment (ARCHITECTURE.md §8.3's
    // owner_type registry). The consumers are registered as FACTORIES:
    // answering the question means building exactly one of them, and an
    // ordinary page view — which never asks — builds none. The eager graph
    // stays where it belongs, in the sync task's own lazy factory
    // (public/scheduler-bootstrap.php).
    $fileOwnershipCheckers[] = new \Modules\InboundMail\Service\InboundMessageAccessRegistry(
        $inboundMessageRepository,
        $inboundReadConsumers
    );

    // « Relever le courrier maintenant » assembles a synchronisation graph,
    // which is the one thing an ordinary page view must never do — so it
    // goes in as a CLOSURE, resolved only when that button is actually
    // pressed. Same reasoning as the sync task's own lazy factory in
    // scheduler-bootstrap.php. Only « Courrier reçu » offers it: the
    // configuration page's own button went with lot B of #1333.
    // The synchronisation service itself is the scheduled relève's own
    // factory (issue #1489): the quota, the intake budget, the superadmin's
    // alert and the journals are decided there, once, so this button cannot
    // be the door that stores what the scheduled pass refuses.
    $inboundManualRefresh = new \Modules\InboundMail\Service\ManualRefreshService(
        static fn(): \Modules\InboundMail\Service\MailboxSyncService
            => \Modules\InboundMail\Service\MailboxSyncServiceFactory::create(
                $pdo,
                $encryptionService,
                $storagePath,
                $settingService,
                $journalService,
                $inboundReadConsumers,
                $notificationService
            ),
        $settingService,
        $settingRepo
    );

    $frontController->registerController(
        \Modules\InboundMail\Controller\InboundMailConfigController::class,
        new \Modules\InboundMail\Controller\InboundMailConfigController(
            $twig,
            new \Modules\InboundMail\Service\MailboxAdminService(
                $inboundMailboxRepository,
                new \Modules\InboundMail\Service\MailboxClientFactory(),
                new \Modules\InboundMail\Service\MailboxErrorFormatter(),
                $inboundMessageRepository,
                $settingService
            ),
            $journalService,
            $inboundReadConsumers,
            $settingService
        )
    );

    // `/courrier` — the Chef d'Unité's view of everything the unit
    // received, and one of the three things that make storing every
    // message defensible (§8.58). The route's own role_min is what keeps
    // it to that one role; nothing here re-derives it.
    $frontController->registerController(
        \Modules\InboundMail\Controller\InboundMailboxController::class,
        new \Modules\InboundMail\Controller\InboundMailboxController(
            $twig,
            new \Modules\InboundMail\Service\GeneralMailboxService(
                $inboundMessageRepository,
                $inboundMailboxRepository,
                $inboundReadConsumers,
                // « Supprimer ce message » (issue #1534): the files go
                // with it, through the storage service.
                new \Modules\InboundMail\Service\StoredMessageRemover(
                    $inboundMessageRepository,
                    $encryptedFileStorageService
                )
            ),
            $inboundMailForOthers,
            $inboundReadConsumers,
            $journalService,
            $inboundManualRefresh
        )
    );

    // « Du courrier attend d'être orienté ». Without it the archive is
    // kept for ninety days and thrown away unread, which is the old bug
    // with a slower clock. Two aggregate counts, no decryption.
    $attentionProviders[] = new \Modules\InboundMail\Service\InboundMailAttentionProvider(
        $inboundMessageRepository,
        $settingService,
        $inboundMailboxRepository
    );

    // `/courrier` is deliberately NOT declared in the module's `offline`
    // section — there is none. A page that lists every message the unit
    // ever received has no business being cached on a phone that may be
    // lost, and « lisible hors ligne » is opt-in per module precisely so
    // that a page like this one is excluded by saying nothing.

    // The polling task and the consumer registry it needs are wired in
    // public/scheduler-bootstrap.php (shared by both entry points), as a
    // lazy factory — so the three-module consumer graph is only ever
    // assembled when a sync task is actually due, never on a page view.
}

// Does what the site sends to its own addresses actually come back to a
// box somebody reads (roadmap IT-03)? The gateway is nullable and stays
// null when `inbound_mail` is off — the verification then answers
// « impossible », which is a state and not an error (D2).
$returnPathVerifier = new \Core\Mail\Feedback\ReturnPathVerifier(
    new \Core\Mail\Feedback\ReturnProbeRepository($pdo, $encryptionService),
    $mailService,
    $journalService,
    $inboundMailForOthers
);

// Configuration > Courrier sortant (Core\Mail\Transport,
// ARCHITECTURE.md §8.106) — the pendant of /config/courrier-entrant,
// in the core rather than in a module because the chain that carries
// the sign-in links must not be something an administrator can disable
// (D1).
//
// Registered HERE, after the inbound-mail block, and not with the other
// core controllers further up: the return round trip (roadmap IT-03)
// takes `Modules\InboundMail\Api\InboundMailInterface` as a NULLABLE
// dependency (D2, §7.5), and that gateway does not exist until the block
// above has run. The alternative — building the controller early and
// handing it a closure — would hide a plain ordering fact behind
// indirection. With the module disabled the variable is null, the
// verification answers « impossible » and every other sub-page of the
// section works exactly as before.
// One repository, shared by the sender that writes rows and the page that
// reads them: two instances would be two encryption contexts to keep in
// step for no gain (roadmap IT-04).
$mailProbeRepository = new \Core\Mail\Probe\MailProbeRepository($pdo, $encryptionService);

$frontController->registerController(
    \Core\Http\Controller\OutboundMailController::class,
    new \Core\Http\Controller\OutboundMailController(
        $twig,
        $mailProviderDirectory,
        $laneChainRepository,
        $sendCounterRepository,
        new \Core\Mail\Transport\TransportService(
            $mailProviderRepository,
            $laneChainRepository,
            $sendCounterRepository,
            $providerConnections,
            $mailProviderDirectory,
            $journalService,
            new \Core\Mail\Transport\ProviderHealthRepository($pdo)
        ),
        $settingService,
        new \Core\Mail\Transport\MailReserve($sendCounterRepository, $laneChainRepository),
        new \Core\Mail\Transport\ProviderHealthRepository($pdo),
        $deferredMailRepository,
        $deferredMailQueue,
        $dkimManager,
        new \Core\Mail\DnsVerifier(),
        $returnPathVerifier,
        $journalService,
        new \Core\Mail\SectionSenderAlignment($settingService, $sectionService),
        new \Core\Mail\Probe\MailProbeSender(
            $mailService,
            $mailProviderDirectory,
            new \Core\Mail\Transport\TransportConfigurator($providerConnections),
            $mailTransport['delivery'],
            $mailProbeRepository,
            $twig,
            // The send receipts (roadmap IT-05). A probe stamps its own,
            // because its destination is never an address the site holds
            // on file and `recordSend()` would otherwise refuse — leaving
            // the probe's own bounce unbelieved and #419's tracing dead.
            new \Core\Mail\Feedback\Bounce\BounceStateRepository($pdo, $encryptionService),
            $journalService,
            $sendCounterRepository
        ),
        $mailProbeRepository,
        // Bounces (roadmap IT-05). Built only when `inbound_mail` is on:
        // the table is always readable, but a site that records no bounce
        // must not be offered a screen promising a feature that cannot
        // work — it says so instead (D2). That is the opposite choice
        // from MemberEmailService above, which asks « cette adresse
        // est-elle suspendue » and must answer everywhere.
        $inboundMailForOthers === null ? null : new \Core\Mail\Feedback\Bounce\BounceService(
            new \Core\Mail\Feedback\Bounce\BounceStateRepository($pdo, $encryptionService),
            $journalService
        ),
        $inboundMailForOthers === null
            ? null
            : new \Core\Mail\Feedback\Bounce\BounceStateRepository($pdo, $encryptionService),
        // DMARC reports (roadmap IT-06), on the same terms and for the
        // same reason: a site that receives no report must not be shown a
        // permanently empty page saying « personne n'envoie en votre nom »,
        // which would be the most reassuring lie this section could tell.
        $inboundMailForOthers === null ? null : new \Core\Mail\Feedback\Dmarc\DmarcReportRepository($pdo),
        // The relays this unit sends through, as the last DNS check
        // resolved them — READ, never resolved here. A lookup on this path
        // would block the page on a resolver, which is the one thing the
        // outbound-mail screens must not do (see the class, and
        // `Core\Mail\DnsCheckMemory` before it). Names only: a relay
        // hostname is infrastructure and stays off the screen
        // (SECURITY.md §11).
        $inboundMailForOthers === null
            ? null
            : \Core\Mail\Feedback\Dmarc\KnownSenders::remembered($settingService),
        // The seed mailboxes and their results (roadmap IT-07). The same
        // object the transport was handed above, so the page shows the
        // state the sending path actually reads — two instances would be
        // two answers to « are the copies on ».
        $inboundMailForOthers === null ? null : $seedMailboxes,
        $inboundMailForOthers === null
            ? null
            : new \Core\Mail\Feedback\Seed\SeedCopyRepository($pdo, $encryptionService),
        $inboundMailForOthers === null
            ? null
            : new \Core\Mail\Feedback\Seed\DomainRouting(
                new \Core\Mail\Feedback\Seed\SeedCopyRepository($pdo, $encryptionService),
                $settingService,
                $mailDomainPreferences,
                new \Core\Mail\Transport\LaneChainRepository($pdo),
                $mailProviderDirectory,
                new \Core\Mail\Transport\MailboxProviderRepository($pdo, $encryptionService)
            ),
        // What this unit's own SPF authorises, as the last DNS check read
        // it — READ, never resolved here, for `KnownSenders`' reason above
        // (issue #421). Last in the list because the constructor is
        // positional; see the parameter's own note.
        $inboundMailForOthers === null
            ? null
            : \Core\Mail\Feedback\Dmarc\SpfCoverage::remembered($settingService),
        // The per-recipient exceptions of « Acheminement » (issue #1831).
        new \Core\Mail\Transport\RoutingExceptions(
            new \Core\Mail\Transport\MailRoutingRuleRepository($pdo, $encryptionService),
            $laneChainRepository,
            $mailProviderDirectory,
            $journalService,
            $userAccountRepo
        ),
        // The reverse DNS check of « Vérifier les enregistrements » (#2164).
        new \Core\Net\BoundedReverseLookup()
    )
);

// « Tester une adresse » on Acheminement (issue #1831). The very preferences
// and chain the send path holds, so the diagnosis is the send path's own
// answer and not a second reading of it.
$frontController->registerController(
    \Core\Http\Controller\OutboundMailRoutingTestController::class,
    new \Core\Http\Controller\OutboundMailRoutingTestController(
        $twig,
        new \Core\Mail\Transport\RoutingDiagnostic(
            $mailDomainPreferences,
            $mailTransportChain,
            $mailProviderDirectory,
            $journalService
        )
    )
);

// Optional dependency on the finance module (ARCHITECTURE.md §7.5) — set
// below only when 'finance' is enabled; every consumer (e.g. the news
// module's payment feature) takes these as nullable constructor deps and
// degrades to "feature simply unavailable" when they stay null.
$financeStructuredCommunicationForOthers = null;
$financeExpectedReceivableForOthers = null;
$financeSepaQrCodeForOthers = null;
$financeImposedCommunicationForOthers = null;
$financeStatementStatusForOthers = null;
$financeAccountForOthers = null;
$financeMovementNoteImportForOthers = null;
$financeCampaignImportForOthers = null;

// One-time stamp of the campaign workbooks stored before they had an owner
// (issue #1111) — OUTSIDE the finance block on purpose: see
// Modules\Finance\Service\CampaignWorkbookOwnership for why a disabled
// module must not leave them unowned.
(new \Modules\Finance\Service\CampaignWorkbookOwnership(
    new \Modules\Finance\Repository\CampaignRepository($pdo),
    $settingService
))->ensure();

if ($isEnabled('finance')) {
    // A merge brings what a family owes along (issue #1462).
    $registerMemberMergeListener(new \Modules\Finance\Service\FinanceMergeListener(
        new \Core\Member\Duplicate\MergeRowRepository($pdo),
        $journalService
    ));
    \Core\Debug\RequestTimeline::mark('module_finance');
    $financeFiscalYearRepo = new \Modules\Finance\Repository\FiscalYearRepository($pdo, $scoutYearService);
    $financeAccountRepo = new \Modules\Finance\Repository\AccountRepository($pdo, $encryptionService);
    $financeCategoryRepo = new \Modules\Finance\Repository\CategoryRepository($pdo);
    $financeCategoryRuleRepo = new \Modules\Finance\Repository\CategoryRuleRepository($pdo);
    $financeTransactionRepo = new \Modules\Finance\Repository\TransactionRepository($pdo, $encryptionService);
    $financeCheckpointRepo = new \Modules\Finance\Repository\BalanceCheckpointRepository($pdo);
    $financeStatementImportRepo = new \Modules\Finance\Repository\StatementImportRepository($pdo);
    // How far an account's money is known (§7.5): the one date that stops
    // the news module's « entrés sans paiement » list turning into a
    // reminder sent to people who have already paid.
    $financeStatementStatusForOthers = new \Modules\Finance\Service\StatementImportStatusService(
        $financeStatementImportRepo
    );
    $financeAttachmentRepo = new \Modules\Finance\Repository\AttachmentRepository($pdo, $encryptionService);
    $financeTransactionAttachmentRepo = new \Modules\Finance\Repository\TransactionAttachmentRepository($pdo);

    $financeBalanceService = new \Modules\Finance\Service\BalanceService(
        $financeCheckpointRepo,
        $financeTransactionRepo
    );
    $financeAccountTransferCategoryService = new \Modules\Finance\Service\AccountTransferCategoryService(
        $financeCategoryRepo,
        $financeCategoryRuleRepo,
        $financeTransactionRepo
    );
    // "Which sections is this session the treasurer of" (ARCHITECTURE.md
    // §8.69). The rule is pure and takes members.id values so the receipts
    // file guard can reuse it; the per-request answer is wrapped once here
    // — $linkedMemberIds and the authorization scout year (never the
    // previewed one, issue #1124) are the composition root's to know, and
    // a Service must not go looking for them. Lazy, so
    // a page load that never touches finance pays nothing for it.
    $financeTreasurerScopeService = new \Modules\Finance\Service\TreasurerScopeService(
        $connection,
        $badgeRepository
    );
    $financeTreasurerScope = \Modules\Finance\Service\TreasurerScope::forSession(
        $financeTreasurerScopeService,
        $linkedMemberIds,
        $authorizationScoutYear->id
    );
    $financeAccountVisibility = new \Modules\Finance\Service\AccountVisibility($financeTreasurerScope);
    $financeService = new \Modules\Finance\Service\FinanceService(
        $financeAccountRepo,
        $financeCategoryRepo,
        $financeFiscalYearRepo,
        $sectionService,
        $financeTransactionRepo,
        $financeBalanceService,
        $settingService,
        $financeCategoryRuleRepo,
        $financeAccountTransferCategoryService,
        $financeAccountVisibility
    );
    $financeRuleEngine = new \Modules\Finance\Service\CategoryRuleEngine(
        $financeTransactionRepo,
        $financeCategoryRuleRepo
    );
    $financeParserFactory = new \Modules\Finance\Parser\BankStatementParserFactory();
    // Optional dependency on the llm_connector module (ARCHITECTURE.md
    // §7.5), same instance reused for RGPD content generation above —
    // the AI-assisted matching fallback degrades to rule-based-only
    // whenever it's null/unavailable.
    // A match for a receipt nobody vouched for is proposed there, never
    // applied (#1526); the receipts page answers it.
    $financeMatchProposalRepo = new \Modules\Finance\Repository\ReceiptMatchProposalRepository($pdo);
    $financeReceiptMatchingService = new \Modules\Finance\Service\ReceiptMatchingService(
        $financeAttachmentRepo,
        $financeTransactionRepo,
        $financeTransactionAttachmentRepo,
        $journalService,
        $llmConnectorForOthers,
        proposals: $financeMatchProposalRepo,
    );

    // Optional dependency on the llm_connector module (ARCHITECTURE.md
    // §7.5), same reused instance — the config page's AI categorization
    // rule is simply never shown/reachable whenever it's null. Also an
    // optional dependency on the calendar module (nullable, reuses the
    // instances built above) — the AI prompt simply omits the "nearby
    // section calendar events" section when calendar is disabled.
    $financeAiSuggestionRepo = new \Modules\Finance\Repository\AiCategorySuggestionRepository($pdo);
    $financeAiCategorizationService = new \Modules\Finance\Service\AiCategorizationService(
        $llmConnectorForOthers,
        $financeCategoryRepo,
        $financeAiSuggestionRepo,
        $journalService,
        $financeAccountRepo,
        $financeTransactionAttachmentRepo,
        $financeAttachmentRepo,
        // The calendar's PUBLISHED read Api (§7.5) — the null-seeded
        // handle from the calendar block above implements it; null with
        // calendar disabled, and the AI prompt simply omits the "nearby
        // section calendar events" hints.
        $calendarServiceForOthers
    );
    $financeBulkCategorizationService = new \Modules\Finance\Service\BulkCategorizationService(
        $financeTransactionRepo,
        $financeRuleEngine,
        $financeAiCategorizationService,
        $settingService,
        $schedulerService,
        $journalService
    );

    // Who paid what, written down (ARCHITECTURE.md §8.81). Declared here,
    // above the import service, because a bank import's whole point is to
    // let these rows be written in the same request; the public
    // cross-module API further down reads through the very same instance,
    // so no two parts of the application can disagree about a status.
    $financeExpectedReceivableRepo = new \Modules\Finance\Repository\ExpectedReceivableRepository(
        $pdo,
        $encryptionService
    );
    $financeAllocationRepo = new \Modules\Finance\Repository\ReceivableAllocationRepository($pdo);
    $financeAllocationService = new \Modules\Finance\Service\ReceivableAllocationService(
        $financeExpectedReceivableRepo,
        $financeAllocationRepo,
        $financeTransactionRepo,
        $financeAccountRepo,
        $financeAccountVisibility
    );

    // The journal lines of an import and of the hand-made allocation
    // changes (issue #1455), one instance for every finance class that
    // writes them.
    $financeJournal = new \Modules\Finance\Service\FinanceJournal($journalService);

    $financeImportService = new \Modules\Finance\Service\ImportService(
        $pdo,
        $encryptionService,
        $financeParserFactory,
        $financeAccountRepo,
        $financeTransactionRepo,
        $financeCheckpointRepo,
        $financeStatementImportRepo,
        $financeFiscalYearRepo,
        $financeRuleEngine,
        $financeBalanceService,
        $financeReceiptMatchingService,
        $financeBulkCategorizationService,
        $financeAllocationService,
        $settingService,
        $financeJournal
    );
    $financeEncryptedFileStorage = new \Core\File\EncryptedFileStorageService(
        $fileRepository,
        $encryptionService,
        $storagePath
    );
    // Optional dependency on the llm_connector module (ARCHITECTURE.md
    // §7.5) — reuses the same LlmConnectorInterface instance already
    // built for RGPD content generation above; extraction is skipped
    // gracefully whenever it's null/unavailable.
    //
    // Built HERE, above ReceiptService, because ReceiptService is what
    // queues the extraction now: every way a receipt enters the site goes
    // through its store(), the one arriving by e-mail included, and that
    // path has no controller to remember on its behalf.
    $financeReceiptExtractionService = new \Modules\Finance\Service\ReceiptExtractionService(
        $schedulerService,
        $llmConnectorForOthers
    );
    $financeReceiptService = new \Modules\Finance\Service\ReceiptService(
        $financeAttachmentRepo,
        $financeAccountRepo,
        $financeTransactionAttachmentRepo,
        $financeEncryptedFileStorage,
        $financeTransactionRepo,
        $settingService,
        $financeReceiptExtractionService
    );

    // The matching service can now file a sorting-pile receipt onto the
    // account of the movement it matched — which is what makes matching
    // across every account possible at all.
    $financeReceiptMatchingService->setReceiptService($financeReceiptService);

    // What another module reaches this one through (Api\ExpenseReceiptInterface,
    // ARCHITECTURE.md §7.5). It adds no storage path of its own — the
    // ReceiptService above does everything — and builds the authorization
    // itself from the actor its caller names, rather than accepting a
    // decision a consumer could have granted itself.
    $expenseReceiptProvider = new \Modules\Finance\Service\ExpenseReceiptService(
        $financeAccountRepo,
        $financeTreasurerScopeService,
        $financeReceiptService,
        $authorizationScoutYear->id
    );

    // An invoice arriving by email, offered as a receipt on the account it
    // names (§8.58). A FACTORY, like every other consumer here: the
    // question "who may open this attachment" builds exactly one consumer,
    // and an ordinary page view — which never asks — builds none.
    //
    // Unlike the scheduled path, this one supplies an actor and a file
    // reader, because here there IS somebody making the request: a
    // treasurer confirming a proposition. Finance's account check is built
    // from that actor, and the consumer refuses to invent one.
    if (isset($inboundReadConsumers)) {
        $inboundReadConsumers->registerFactory(
            \Modules\Finance\Mail\FinanceMessageConsumer::CONSUMER_ID,
            static fn(): \Modules\InboundMail\Api\MessageConsumerInterface =>
                new \Modules\Finance\Mail\FinanceMessageConsumer(
                    $financeAccountRepo,
                    $financeTreasurerScopeService,
                    $pdo,
                    $encryptionService,
                    $authorizationScoutYear->id,
                    $expenseReceiptProvider,
                    // The confirming user, resolved into the (role,
                    // members) pair finance's authorisation needs. Only
                    // ever the CURRENT session: a stored account id from
                    // some other request is not somebody making a request
                    // now, and finance must not be handed one.
                    static function (int $userAccountId) use ($linkedMemberIds): ?array {
                        if (!AuthSession::isAuthenticated()
                            || AuthSession::getUserAccountId() !== $userAccountId
                        ) {
                            return null;
                        }

                        return [
                            'role' => AuthSession::getRole(),
                            'member_ids' => $linkedMemberIds,
                        ];
                    },
                    // Core\File\StoredFileReader, never the encrypted
                    // storage directly: an inbound-mail attachment is
                    // written by UploadHandler and is NOT encrypted, so
                    // retrieve() handed its plaintext to decrypt(), threw,
                    // and the consumer's catch turned that into « pas
                    // d'octets » — silently, on every message. The reader
                    // asks files.encrypted first.
                    //
                    // And it says so when it still cannot read: the
                    // consumer files nothing on a null, which is exactly
                    // the silence that hid the bug for a day. An id and
                    // nothing else — a filename is personal data (§8.6).
                    static function (int $fileId) use ($storedFileReader, $journalService): ?string {
                        $content = $storedFileReader->read($fileId);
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
                    // « Cette adresse anime-t-elle un seul staff ? ». Built
                    // on the site's ONE SectionStaffAuthorizationService,
                    // never a second instance: one built without
                    // $memberEmailRepository silently staffs fewer sections,
                    // and an animateur writing from a confirmed secondary
                    // address would land in the sorting pile for no reason.
                    new \Modules\Finance\Mail\SenderStaffAccountResolver(
                        $sectionStaffAuthorizationService,
                        $financeAccountRepo,
                        $authorizationScoutYear->id,
                        // Turns the reception date into its year (#1342, #1526).
                        $scoutYearService
                    ),
                    // The treasurers learn of a receipt waiting for them
                    // from a notification, not from opening the page.
                    new \Modules\Finance\Mail\FinanceMailNotifier(
                        $notificationService,
                        $pdo,
                        $badgeRepository,
                        $memberBadgeRepository,
                        $userAccountRepo,
                        $memberAccountResolver,
                        new \Modules\Finance\Mail\MailPropositionVisibility(
                            $financeAccountRepo,
                            $financeTreasurerScopeService,
                            $roleResolver,
                            $authorizationScoutYear->id
                        ),
                        $authorizationScoutYear->id
                    ),
                    // The other silence on this path, and the one the
                    // reader above does not cover: the bytes WERE read,
                    // finance refused to file them, and the consumer
                    // swallowed the throw to keep the association
                    // standing. The courrier screen then shows the message
                    // as filed while the receipts screen is empty and
                    // nothing anywhere says why (#175).
                    //
                    // The REASON goes in the context rather than the
                    // description: event_log.description is a VARCHAR(500)
                    // and a throwable's message is not bounded by
                    // construction, so putting it there is the truncation
                    // trap Core\Http\ErrorHandler::describe() exists to
                    // avoid. The message itself is technical text this
                    // application wrote, which is why it may be journalled
                    // at all (SECURITY.md §11) — an id and a mime type,
                    // never the filename, which is personal data (§8.6).
                    static function (\Throwable $e, string $mimeType, int $attachmentId) use ($journalService): void {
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
                    // The web path never reads a document's text nor asks
                    // whether a box is the treasury's own: those belong to
                    // the deferred pass. It does file receipts, though — when
                    // a treasurer confirms a proposition — and says what
                    // became of each one, as the relève does (#1406).
                    trace: new \Modules\Finance\Mail\MailReceiptTrace($journalService),
                    // Whether a receipt filed from here may be matched to a
                    // movement without a treasurer (#1526). A treasurer's
                    // confirmation files as a person and needs none; an
                    // association nobody made on this path does.
                    senderTrust: new \Modules\Finance\Mail\SenderTrust(
                        new \Modules\Finance\Repository\SenderStaffRepository(
                            $pdo,
                            $encryptionService,
                            $memberEmailRepository,
                            $badgeRepository
                        ),
                        $scoutYearService
                    )
                )
        );

        // « Des reçus attendent un trésorier » on the attention page (§8.79).
        if ($inboundMailForOthers !== null) {
            $attentionProviders[] = new \Modules\Finance\Service\FinanceAttentionProvider($inboundMailForOthers);
        }
    }

    // « Des comptes de section n'ont pas de trésorier » (issue #1107):
    // without a treasurer, only the chefs d'unité reach them.
    // « Les coordonnées bancaires d'un compte ont changé » (issue #1544),
    // thirty days, read from the journal.
    $attentionProviders[] = new \Modules\Finance\Service\PaymentDetailsChangeAttentionProvider(
        new \Core\Journal\JournalRepository($pdo)
    );
    $attentionProviders[] = new \Modules\Finance\Service\TreasurerCoverageAttentionProvider(
        $financeAccountRepo,
        $financeTreasurerScopeService
    );

    // A receipt's FILE follows its account's rule too (ARCHITECTURE.md
    // §8.70): role_min alone is a hierarchical floor and cannot say "the
    // Louveteaux section", so without this the screen would be narrowed
    // and a direct /files/{id} would not be.
    $fileOwnershipCheckers[] = new \Modules\Finance\File\FinanceAccountOwnershipChecker(
        $financeAccountRepo,
        $financeTreasurerScopeService,
        $authorizationScoutYear->id
    );

    // Every receipt stored before that checker existed carries no owner
    // pair, and would stay reachable by its direct link — which is the
    // hole itself. Called here rather than from the finance configuration
    // page: a backfill that only runs for units whose superadmin happens
    // to open the right screen is not a backfill. Guarded by a settings
    // flag, and SettingService caches settings once per request, so every
    // run after the first costs one array lookup and no query.
    $financeReceiptService->ensureReceiptFileOwnership();
    $financeFirstReceiptResolver = new \Modules\Finance\Service\FirstReceiptResolver(
        $financeTransactionAttachmentRepo,
        $financeAttachmentRepo
    );

    // Built here rather than next to its own controller a few hundred
    // lines down: the dashboard's "À rapprocher" tile reads the same
    // counts, and a second way of counting them would be a second answer
    // waiting to disagree with the screen it links to.
    $financeReconciliationService = new \Modules\Finance\Service\ReconciliationService(
        $financeExpectedReceivableRepo,
        $financeAllocationRepo,
        $financeTransactionRepo,
        $financeAccountRepo,
        $financeAccountVisibility,
        $financeAllocationService,
        $memberService,
        $householdService
    );

    $frontController->registerController(
        \Modules\Finance\Controller\DashboardController::class,
        new \Modules\Finance\Controller\DashboardController(
            $twig,
            $financeService,
            $financeBalanceService,
            $financeTransactionRepo,
            $financeReceiptService,
            $financeStatementImportRepo,
            $financeReconciliationService,
            $financeAllocationService,
            new \Modules\Finance\Repository\CampaignRepository($pdo),
            $scoutYearResolver
        )
    );
    $frontController->registerController(
        \Modules\Finance\Controller\ImportController::class,
        new \Modules\Finance\Controller\ImportController(
            $twig,
            $financeService,
            $financeImportService,
            $financeParserFactory
        )
    );
    $frontController->registerController(
        \Modules\Finance\Controller\ConfigController::class,
        new \Modules\Finance\Controller\ConfigController($twig, $financeService)
    );
    $frontController->registerController(
        \Modules\Finance\Controller\ConfigAccountController::class,
        new \Modules\Finance\Controller\ConfigAccountController(
            $twig,
            $financeService,
            $sectionService,
            $financeAttachmentRepo,
            $fileRepository,
            $journalService,
            new \Modules\Finance\Repository\CampaignRepository($pdo),
            // What a change of IBAN would re-route (issue #1544).
            new \Modules\Finance\Service\OpenPaymentRequests(
                $financeExpectedReceivableRepo,
                $financeAllocationService,
                new \Modules\Finance\Service\ReceivableCampaigns(
                    new \Modules\Finance\Repository\CampaignRowRepository($pdo, $encryptionService),
                    new \Modules\Finance\Repository\CampaignRepository($pdo)
                )
            )
        )
    );
    $frontController->registerController(
        \Modules\Finance\Controller\ConfigCategoryController::class,
        new \Modules\Finance\Controller\ConfigCategoryController(
            $twig,
            $financeService,
            $financeCategoryRuleRepo,
            $journalService,
            $financeAiSuggestionRepo,
            $financeBulkCategorizationService,
            $financeTransactionRepo,
            $llmConnectorForOthers !== null
        )
    );
    $frontController->registerController(
        \Modules\Finance\Controller\ConfigRuleController::class,
        new \Modules\Finance\Controller\ConfigRuleController(
            $twig,
            $financeCategoryRuleRepo,
            $financeCategoryRepo,
            $financeRuleEngine,
            $journalService,
            $financeService,
            $financeBulkCategorizationService,
        )
    );
    $frontController->registerController(
        \Modules\Finance\Controller\ConfigDangerController::class,
        new \Modules\Finance\Controller\ConfigDangerController(
            $twig,
            $financeTransactionRepo,
            $financeCheckpointRepo,
            $financeAttachmentRepo,
            $journalService
        )
    );

    // Public API implementations (ARCHITECTURE.md §7.5) — instantiated
    // here so other modules (news) can consume them as nullable deps.
    $financeStructuredCommunicationForOthers = new \Modules\Finance\Service\StructuredCommunicationService(
        $financeExpectedReceivableRepo
    );
    $financeExpectedReceivableForOthers = new \Modules\Finance\Service\ExpectedReceivableService(
        $financeExpectedReceivableRepo,
        $financeAllocationService,
        $financeCategoryRepo,
        $financeJournal,
        // The payment QR address of a news reminder (issue #1630): the
        // same derived token as finance's own campaign reminders.
        new \Modules\Finance\Service\ReceivableQrTokenService($encryptionService)
    );
    $financeImposedCommunicationForOthers = new \Modules\Finance\Service\ImposedCommunicationService(
        $financeExpectedReceivableRepo,
        $financeTransactionRepo,
        $financeAccountRepo,
        $financeAllocationService,
        $financeExpectedReceivableForOthers,
        $financeJournal
    );
    $financeSepaQrCodeForOthers = new \Modules\Finance\Service\SepaQrCodeService();
    $financeMovementNoteImportForOthers = new \Modules\Finance\Service\MovementNoteImportService(
        $financeAccountRepo,
        $financeTransactionRepo,
        $financeCategoryRepo,
        $encryptionService,
        $journalService
    );
    $financeCampaignImportForOthers = new \Modules\Finance\Service\CampaignImportWriter(
        $pdo,
        new \Modules\Finance\Repository\CampaignRepository($pdo),
        new \Modules\Finance\Repository\CampaignRowRepository($pdo, $encryptionService),
        new \Modules\Finance\Repository\MemberLookupRepository($pdo),
        $financeExpectedReceivableRepo,
        $financeImposedCommunicationForOthers,
        $financeAllocationService,
        $financeJournal,
        $financeAccountRepo,
        $financeCategoryRepo,
        $encryptionService,
        $journalService
    );
    $financeAccountForOthers = new \Modules\Finance\Service\FinanceAccountService(
        $financeAccountRepo,
        $financeCategoryRepo,
        static fn() => $financeService->ensureDefaultCategories(),
        new \Modules\Finance\Service\AccountSectionNames($sectionService)
    );

    // Who names the groups on « Contrôle des créances »
    // (Api\ReceivableSourceDescriberInterface). Finance knows a source
    // instance only as a numeric id — that is what lets the page work for
    // any future module — so the module that created the expectation says
    // what it is called, and the page stops heading a group « Location #45 ».
    //
    // Their repositories are built here rather than reused from the news
    // and rental blocks below: those run later in this file, and a
    // describer needing one of them would tie the finance block's position
    // to theirs. A repository is a stateless reader; a second instance
    // costs an object.
    $financeSourceDescribers = [
        // Finance's own campaigns, through the same contract as everybody
        // else's — so the page has no special case for « Campagnes »
        // (issue #836).
        new \Modules\Finance\Service\CampaignReceivableDescriber(
            new \Modules\Finance\Repository\CampaignRowRepository($pdo, $encryptionService),
            new \Modules\Finance\Repository\CampaignRepository($pdo),
            $financeAccountRepo,
            $financeAccountVisibility
        ),
    ];
    if ($isEnabled('rental')) {
        $financeRentalAssetRepository = new \Modules\Rental\Repository\RentalAssetRepository($pdo, $encryptionService);
        $financeSourceDescribers[] = new \Modules\Rental\Finance\RentalReceivableDescriber(
            new \Modules\Rental\Repository\RentalBookingRepository($pdo, $encryptionService),
            $financeRentalAssetRepository,
            // The asset managers' own test, built here rather than borrowed
            // from the rental block further down, for the same reason as
            // the repositories above.
            new \Modules\Rental\Service\RentalAuthorizationService(
                $memberService,
                $financeRentalAssetRepository,
                new \Modules\Rental\Repository\RentalAssetManagerRepository($pdo),
                new \Modules\Rental\Service\SuperAdminRecognizer($userAccountRepo)
            ),
            $scoutYearResolver
        );
    }
    if ($isEnabled('news')) {
        $financeSourceDescribers[] = new \Modules\News\Finance\NewsReceivableDescriber(
            new \Modules\News\Repository\FormRepository($pdo),
            new \Modules\News\Repository\ArticleRepository($pdo)
        );
    }

    $financeReceivablesOverviewService = new \Modules\Finance\Service\ReceivablesOverviewService(
        $financeExpectedReceivableRepo,
        $financeExpectedReceivableForOthers,
        $financeAccountRepo,
        $financeAccountVisibility,
        $financeSourceDescribers,
        // « Comment s'appellent ces gens ? » as a question rather than as
        // Core\Member\MemberService's whole surface. `member_id` has always
        // said who owes a receivable; the column headed « Nom/Contact »
        // printed « — » for one that carried a debtor and no free text.
        static fn(array $memberIds): array => $memberService->findNamesForMembers($memberIds),
        $financeAllocationRepo
    );
    // The human description of a movement (issue #838) — one source of
    // truth for the movements list, its search and export, and a receipt's
    // « Mouvements liés »; it names receivables through the same describers
    // as « Contrôle des créances », hence its place after that service.
    $financeMovementDescriptions = new \Modules\Finance\Service\MovementDescriptionService(
        $financeFirstReceiptResolver,
        $financeCategoryRepo,
        $financeAllocationRepo,
        $financeExpectedReceivableRepo,
        $financeReceivablesOverviewService,
        $financeTransactionRepo
    );
    $frontController->registerController(
        \Modules\Finance\Controller\ReceiptController::class,
        new \Modules\Finance\Controller\ReceiptController(
            $twig,
            $financeAttachmentRepo,
            $financeTransactionAttachmentRepo,
            $financeTransactionRepo,
            $financeService,
            $financeReceiptService,
            $financeMovementDescriptions,
            $journalService,
            // The mail this module proposed on, for the treasury to answer
            // (§7.5): null without `inbound_mail`, and no block then.
            $inboundMailForOthers,
            // Where a receipt that arrived by e-mail came from (#1342).
            new \Modules\Finance\Repository\ReceiptMailSourceRepository($pdo),
            // The matches only proposed, answered in « Courrier à trier »
            // (#1526).
            new \Modules\Finance\Service\ReceiptMatchProposalService(
                $financeMatchProposalRepo,
                $financeAttachmentRepo,
                $financeTransactionRepo,
                $financeReceiptService,
                $journalService
            )
        )
    );
    $frontController->registerController(
        \Modules\Finance\Controller\MovementController::class,
        new \Modules\Finance\Controller\MovementController(
            $twig,
            $financeService,
            $financeTransactionRepo,
            $financeCategoryRepo,
            $financeFiscalYearRepo,
            $financeAttachmentRepo,
            $financeTransactionAttachmentRepo,
            $financeReceiptService,
            $financeMovementDescriptions,
            $journalService,
            // « Créances liées » in the details dialog (issue #838): named
            // by each source module's describer, as on « Contrôle des
            // créances », so it is registered once that service exists.
            $financeReceivablesOverviewService
        )
    );
    $frontController->registerController(
        \Modules\Finance\Controller\ReceivablesController::class,
        new \Modules\Finance\Controller\ReceivablesController(
            $twig,
            $financeReceivablesOverviewService,
            $financeService
        )
    );

    // The QR of one receivable, served to a mail client by an
    // unguessable derived token (ARCHITECTURE.md §8.84): an image in an
    // e-mail is fetched by a program that has no session and never will.
    $financeQrTokenService = new \Modules\Finance\Service\ReceivableQrTokenService($encryptionService);

    // Payment campaigns (ARCHITECTURE.md §8.82). The import resolves a
    // spreadsheet line to a person through the identifier the site's own
    // member export produces, and through nothing else — hence the plain
    // members lookup rather than any name-matching helper.
    $financeCampaignRepo = new \Modules\Finance\Repository\CampaignRepository($pdo);
    $financeCampaignRowRepo = new \Modules\Finance\Repository\CampaignRowRepository($pdo, $encryptionService);
    $financeCampaignService = new \Modules\Finance\Service\CampaignService(
        $pdo,
        $financeCampaignRepo,
        $financeCampaignRowRepo,
        new \Modules\Finance\Service\CampaignImportService(
            new \Modules\Finance\Repository\MemberLookupRepository($pdo)
        ),
        $financeExpectedReceivableForOthers,
        $financeStructuredCommunicationForOthers,
        $financeAccountRepo,
        $financeAccountVisibility,
        $financeEncryptedFileStorage,
        $journalService
    );
    $financeCampaignOverviewService = new \Modules\Finance\Service\CampaignOverviewService(
        $financeCampaignRepo,
        $financeCampaignRowRepo,
        $financeExpectedReceivableRepo,
        $financeAllocationService,
        $financeAccountRepo,
        $financeAccountVisibility,
        $memberService,
        $userAccountRepo
    );
    // Everything the campaign controller needs, closed over here where
    // the finance services live — but NOT registered here. Its reminder
    // draft is an optional dependency on mass_mail (ARCHITECTURE.md
    // §7.5), and in a straight-line script that provider does not exist
    // yet; the closure is called a few hundred lines down, once it does.
    $financeCampaignControllerFactory = static fn(?\Modules\MassMail\Api\MassMailDraftInterface $draft):
        \Modules\Finance\Controller\CampaignController => new \Modules\Finance\Controller\CampaignController(
            $twig,
            $financeCampaignService,
            $financeCampaignOverviewService,
            new \Modules\Finance\Service\CampaignExportService(),
            new \Modules\Finance\Service\CampaignReminderService(
                $financeCampaignRowRepo,
                $financeExpectedReceivableRepo,
                $financeAllocationService,
                $financeAccountRepo,
                $memberService,
                $financeQrTokenService,
                (string) $settingService->get('base_url'),
                $draft
            ),
            new \Modules\Finance\Service\CampaignNotificationService(
                $financeCampaignRowRepo,
                $financeExpectedReceivableRepo,
                $financeAllocationService,
                $memberAccountResolver,
                $memberService,
                $memberYearRepo,
                $notificationService,
                $financeJournal
            ),
            $financeService,
            $financeAllocationService,
            new \Modules\Finance\Service\PaymentLabelService(
                $financeCampaignRowRepo,
                $financeExpectedReceivableRepo,
                $financeAllocationService,
                $financeAccountRepo,
                $memberService,
                $financeSepaQrCodeForOthers,
                new \Core\Pdf\DocumentPdfService(),
                $twig
            ),
            $scoutYearService,
            $financeJournal,
            creations: $creationGuard
        );

    // The family side (ARCHITECTURE.md §8.85): the payment block on a
    // member's own page and the homepage band summarising a whole
    // family's open demands. One service for both, because they are one
    // question asked at two scales.
    // Which campaign a receivable belongs to, and whether that campaign
    // still asks (issue #1436) — one answer for the member page, the home
    // band and the public QR, so the three can never disagree.
    $financeReceivableCampaigns = new \Modules\Finance\Service\ReceivableCampaigns(
        $financeCampaignRowRepo,
        $financeCampaignRepo
    );
    $financeFamilyPaymentService = new \Modules\Finance\Service\FamilyPaymentService(
        $financeExpectedReceivableRepo,
        $financeAllocationService,
        $financeAccountRepo,
        $financeReceivableCampaigns,
        $financeStatementImportRepo,
        $financeQrTokenService,
        $memberService,
        $scoutYearResolver,
        (string) $settingService->get('base_url')
    );
    // One class answers both family-facing hooks (§8.85) — the home
    // page's payment band and the member pages' payment blocks resolve it
    // per request through $moduleHooks.
    $moduleHooks->register(\Core\Module\HomePaymentDueProvider::class, $financeFamilyPaymentService);
    $moduleHooks->register(\Core\Module\MemberPaymentProvider::class, $financeFamilyPaymentService);

    $frontController->registerController(
        \Modules\Finance\Controller\ReceivableQrController::class,
        new \Modules\Finance\Controller\ReceivableQrController(
            $twig,
            $financeExpectedReceivableRepo,
            $financeAccountRepo,
            $financeAllocationService,
            $financeQrTokenService,
            $financeReceivableCampaigns,
            $financeSepaQrCodeForOthers
        )
    );

    // « Paiements à traiter » (ARCHITECTURE.md §8.83) — the four situations the
    // automatic matching cannot settle on its own. The QR generator is
    // the module's own, and the page degrades to the payment details in
    // text rather than a fatal if it is ever absent.
    $frontController->registerController(
        \Modules\Finance\Controller\ReconciliationController::class,
        new \Modules\Finance\Controller\ReconciliationController(
            $twig,
            $financeReconciliationService,
            $financeAllocationService,
            $financeExpectedReceivableRepo,
            $financeService,
            $memberService,
            $scoutYearResolver,
            $financeSepaQrCodeForOthers,
            // « Quelle créance ? » answered by typing a name instead of
            // by looking an id up in a spreadsheet. Same member-name
            // question as the Contrôle des créances page above, asked the
            // same way.
            new \Modules\Finance\Service\ReceivableSearchService(
                $financeExpectedReceivableRepo,
                $financeAllocationRepo,
                $financeAccountRepo,
                $financeAccountVisibility,
                static fn(array $memberIds): array => $memberService->findNamesForMembers($memberIds)
            ),
            $financeJournal
        )
    );

    // "Outils" (ARCHITECTURE.md §8.73). The QR generator is handed the
    // module's own SepaQrCodeService — the same instance every other
    // consumer gets — and the page degrades to a message rather than a
    // fatal if it is ever absent.
    $frontController->registerController(
        \Modules\Finance\Controller\ToolsController::class,
        new \Modules\Finance\Controller\ToolsController(
            $twig,
            $financeService,
            $financeExpectedReceivableRepo,
            $journalService,
            $financeSepaQrCodeForOthers
        )
    );
}

// Optional dependency on the mass_mail module (ARCHITECTURE.md §7.5) —
// seeded null so a consumer guards on `!== null` rather than assuming it
// exists, and set below only when the module is enabled. Today's consumer
// is the news form's "Écrire aux répondants" button, which simply does not
// appear without it.
$massMailDraftForOthers = null;

if ($isEnabled('mass_mail')) {
    \Core\Debug\RequestTimeline::mark('module_mass_mail');
    $frontController->registerController(
        \Modules\MassMail\Controller\AddressReactivationController::class,
        new \Modules\MassMail\Controller\AddressReactivationController($twig, $emailAddressReactivation)
    );
    $massMailListRepo = new \Modules\MassMail\Repository\MailingListRepository($pdo);
    $massMailResolutionRepo = new \Modules\MassMail\Repository\MemberResolutionRepository($pdo, $encryptionService);
    $massMailEmailRepo = new \Modules\MassMail\Repository\EmailRepository($pdo);
    // A message per address, a target per member (issue #999).
    $massMailDeliveryRepo = new \Modules\MassMail\Repository\DeliveryRepository($pdo, $encryptionService);
    $massMailTargetRepo = new \Modules\MassMail\Repository\TargetRepository($pdo);
    $massMailAttachmentRepo = new \Modules\MassMail\Repository\EmailAttachmentRepository($pdo);
    $massMailImportedEmailRepo = new \Modules\MassMail\Repository\ImportedEmailRepository($pdo, $encryptionService);
    $massMailFunctionRepo = new \Core\Import\FunctionRepository($pdo);
    $massMailAudienceRepo = new \Modules\MassMail\Repository\AudienceRepository($pdo, $encryptionService);
    $massMailSuppressedRepo = new \Modules\MassMail\Repository\SuppressedAddressRepository($pdo);
    $massMailMergeRenderer = new \Modules\MassMail\Service\MergeRenderer();
    // The sections an animateur may target and see the mailings of are the
    // ones they STAFF — the core's role-filtered resolution, never « any
    // function » of a linked member (issue #1105) — in the authorization year.
    $massMailAccessService = new \Modules\MassMail\Service\MassMailAccessService(
        $sectionStaffAuthorizationService,
        $scoutYearResolver
    );
    $massMailAudienceImportService = new \Modules\MassMail\Service\AudienceImportService(
        $massMailAudienceRepo,
        $massMailResolutionRepo,
        $journalService,
        $massMailAccessService
    );

    // No registration module here (this block runs whether or not it is
    // enabled), so no projection: a future-year list falls back to Desk and
    // says so. The two year services are core's and are always available —
    // they are what decides whether a year is in the future at all, which
    // has to work with registration disabled too.
    $massMailBlockRepo = new \Modules\MassMail\Repository\ListBlockRepository($pdo);
    $massMailContactRepo = new \Modules\MassMail\Repository\ContactRepository($pdo, $encryptionService);
    $addressReactivationRegistry->provide(
        new \Modules\MassMail\Service\AddressReactivationService(
            $pdo,
            $massMailContactRepo,
            $massMailSuppressedRepo,
            $journalService
        )
    );
    $massMailListBlockService = new \Modules\MassMail\Service\ListBlockService(
        $massMailBlockRepo,
        $massMailContactRepo,
        $massMailListRepo,
        $journalService
    );
    $massMailListService = new \Modules\MassMail\Service\MailingListService(
        $massMailListRepo,
        $massMailResolutionRepo,
        $sectionService,
        $massMailFunctionRepo,
        $badgeService,
        $massMailBlockRepo,
        $massMailContactRepo,
        null,
        null,
        $scoutYearResolver,
        $scoutYearService,
        $settingService,
        $memberService,
        $memberEmailService,
        $massMailSuppressedRepo
    );
    // « This module points at badges by id, so do not let one be deleted
    //   from under a list » — Core\Module\BadgeUsageProvider. Registered
    //   here rather than checked in Core\Badge: the cascade lives in this
    //   module's schema, so the knowledge of it does too.
    $moduleHooks->register(
        \Core\Module\BadgeUsageProvider::class,
        new \Modules\MassMail\Service\MailingListBadgeUsageService($massMailBlockRepo)
    );

    $massMailService = new \Modules\MassMail\Service\MassMailService(
        $massMailEmailRepo,
        $massMailDeliveryRepo,
        $massMailTargetRepo,
        $massMailAttachmentRepo,
        $fileRepository,
        $massMailListService,
        $memberService,
        $memberEmailService,
        $sectionService,
        $mailService,
        $schedulerService,
        $journalService,
        new \Core\Security\HtmlSanitizer(),
        $scoutYearService,
        $importJournalRepo,
        $storagePath,
        $massMailAudienceRepo,
        $massMailResolutionRepo,
        $massMailSuppressedRepo,
        $massMailMergeRenderer,
        // Bounce state (roadmap IT-05): a blocked address must not be
        // written to through a custom list either.
        new \Core\Mail\Feedback\Bounce\BounceService(
            new \Core\Mail\Feedback\Bounce\BounceStateRepository($pdo, $encryptionService)
        ),
        // The original sender of an email imported from a former site,
        // shown as is (data_migration, D6). Display only: the read-only
        // lock is the email's own imported_at.
        $massMailImportedEmailRepo,
        // Whether a message still « en attente chez le fournisseur » is
        // really in the core's deferred queue (issue #1454).
        new \Core\Mail\Transport\DeferredMailRepository($pdo, $encryptionService),
        // The attachments are stored encrypted (issue #1733).
        $storedFileReader,
        new \Core\Security\AccountActionLog($pdo)
    );

    // « L'envoi … est à l'arrêt » (issue #1443): a mailing still shown
    // « Envoi en cours » while no send_batch is queued or running.
    $attentionProviders[] = new \Modules\MassMail\Service\MassMailAttentionProvider(
        $massMailEmailRepo,
        $schedulerService
    );

    // The import interface of the « Historique des courriels » migration
    // (data_migration, lot C): writes an email of a former site with no
    // send, no pending message, no notification. Consumed by the
    // data_migration block below, null when this module is disabled.
    $massMailHistoryImportForOthers = new \Modules\MassMail\Service\EmailHistoryImportService(
        $massMailImportedEmailRepo,
        $massMailDeliveryRepo,
        $massMailTargetRepo,
        $massMailAttachmentRepo,
        $massMailResolutionRepo,
        $uploadHandler,
        new \Core\Security\HtmlSanitizer(),
        $journalService
    );

    $massMailDraftForOthers = new \Modules\MassMail\Service\MergeDraftService(
        $massMailService,
        $massMailAudienceRepo,
        $massMailAccessService,
        $memberService,
        $sectionService,
    );

    $frontController->registerController(
        \Modules\MassMail\Controller\MassMailController::class,
        new \Modules\MassMail\Controller\MassMailController(
            $twig,
            $massMailService,
            $massMailListService,
            $massMailAccessService,
            $memberService,
            $sectionService,
            $scoutYearService,
            $importJournalRepo,
            $settingService,
            $uploadHandler,
            $fileRepository,
            $massMailAudienceImportService,
            $massMailListBlockService,
            creations: $creationGuard
        )
    );

    // Bootstrap the daily mail-merge audience retention purge (Task\
    // PurgeMergeAudiencesHandler self-reschedules afterwards — same
    // pattern as registration's purge_registration_requests below).
    $schedulerService->seed('mass_mail', 'purge_merge_audiences', 'daily', new DateTimeImmutable());
    $frontController->registerController(
        \Modules\MassMail\Controller\MailingListController::class,
        new \Modules\MassMail\Controller\MailingListController(
            $twig,
            $massMailListService,
            $scoutYearResolver,
            $massMailListBlockService,
            new \Modules\MassMail\Service\SendableScoutYears(
                $scoutYearService,
                $importJournalRepo,
                $massMailListService
            )
        )
    );
    // The contact group dialog's routes (ARCHITECTURE.md §8.71nonies). No
    // dependency on MailingListService, so — unlike the controller above —
    // nothing re-registers it once registration's provider exists.
    $frontController->registerController(
        \Modules\MassMail\Controller\ContactGroupController::class,
        new \Modules\MassMail\Controller\ContactGroupController(
            $twig,
            $massMailListBlockService,
            new \Modules\MassMail\Service\ContactGroupImportService(
                $massMailBlockRepo,
                $massMailContactRepo,
                $massMailListBlockService,
                $settingService,
                $journalService,
                $massMailSuppressedRepo
            )
        )
    );

    // The member page's "view as sent" email detail route
    // (/members/{id}/emails/{target_id}, module.json) — lives here, not
    // in Core\Http\Controller\MemberController, since the content is
    // entirely mass_mail's own data (ARCHITECTURE.md §8.22).
    $frontController->registerController(
        \Modules\MassMail\Controller\MemberEmailController::class,
        new \Modules\MassMail\Controller\MemberEmailController(
            $twig,
            $memberService,
            new \Modules\MassMail\Service\MassMailQueryService(
                $massMailTargetRepo,
                $massMailAudienceRepo,
                new \Modules\MassMail\Service\MergeRenderer()
            )
        )
    );

    // One-click unsubscribe (module addendum, RFC 8058) — public, no
    // session, token-authenticated (see the controller's own docblock).
    $frontController->registerController(
        \Modules\MassMail\Controller\UnsubscribeController::class,
        new \Modules\MassMail\Controller\UnsubscribeController(
            $twig,
            $massMailDeliveryRepo,
            $memberEmailService,
            $massMailSuppressedRepo,
            $massMailListBlockService
        )
    );

    // MemberController is re-registered once, with every optional
    // provider (mass_mail included), in the combined block further down
    // — see the comment there for why.
}

// Payment campaigns (ARCHITECTURE.md §8.82), registered here rather than
// in the finance block: the reminder draft is an optional dependency on
// mass_mail (§7.5) and $massMailDraftForOthers only exists once that
// block has run. It is null when mass_mail is disabled, which is exactly
// the graceful degradation the pattern asks for — the button disappears
// and the campaigns work unchanged.
if (isset($financeCampaignControllerFactory)) {
    $frontController->registerController(
        \Modules\Finance\Controller\CampaignController::class,
        $financeCampaignControllerFactory($massMailDraftForOthers)
    );
}

// The news module's share source and editor buttons (ARCHITECTURE.md
// §7.5/§7.6): null while the module is off; `social`'s block below reads
// the one and registers into the other.
$newsArticleActions = null;
$newsShareSourceForOthers = null;
// The write contract of the data migration's « Actualités et formulaires »
// import (chantier « Migration de données », lot D): null while news is off.
$newsImportWriterForOthers = null;
if ($isEnabled('news')) {
    \Core\Debug\RequestTimeline::mark('module_news');
    $newsArticleActions = new \Modules\News\Service\ArticleActionRegistry();
    $newsArticleRepo = new \Modules\News\Repository\ArticleRepository($pdo);
    $newsFormRepo = new \Modules\News\Repository\FormRepository($pdo);
    $newsFieldRepo = new \Modules\News\Repository\FormFieldRepository($pdo);
    $newsResponseRepo = new \Modules\News\Repository\FormResponseRepository($pdo, $encryptionService);

    $newsArticleService = new \Modules\News\Service\ArticleService(
        $newsArticleRepo,
        $newsFormRepo,
        $editableContentService,
        $shortUrlService,
        $fileRepository,
        $financeExpectedReceivableForOthers,
        $attachedFileRemover,
        \Modules\News\Service\BodyImageAccess::forPdo($pdo),
        $newsResponseRepo
    );
    // A cover belongs to its article, and is refused while the article is
    // not online except to whoever manages the news (issue #845) — decided
    // at each request for the image, so a scheduled article's cover opens
    // at the very minute the article does. Registered before the guard is
    // built, further down.
    $fileOwnershipCheckers[] = new \Modules\News\File\NewsCoverOwnershipChecker(
        $newsArticleRepo,
        $newsArticleService
    );
    // An image inserted in an article's text is served when an article
    // naming it is online and visible to the reader, or to whoever
    // manages the news — decided at each request (issue #1110).
    $fileOwnershipCheckers[] = new \Modules\News\File\NewsTextImageOwnershipChecker(
        new \Core\File\FileRepository($pdo),
        \Modules\News\Service\BodyImageAccess::forPdo($pdo),
        $newsArticleService
    );
    $newsFormService = new \Modules\News\Service\FormService(
        $newsFormRepo,
        $newsFieldRepo,
        $newsArticleService,
        $newsResponseRepo,
        // The images of an article's text follow the floor of that text,
        // at every save of it (issue #1110).
        \Modules\News\Service\BodyImageAccess::forPdo($pdo)
    );
    $newsTicketService = new \Modules\News\Service\TicketService($newsResponseRepo);
    // The reminder before the event carries the QR as an image URL: a
    // mail-merge body is sanitized on the way in, and that sanitizer
    // refuses `data:`. Same mechanism as finance's payment reminder
    // (§8.84), and the only public route this feature has.
    $newsTicketQrTokenService = new \Modules\News\Service\TicketQrTokenService($encryptionService);
    $frontController->registerController(
        \Modules\News\Controller\TicketQrController::class,
        new \Modules\News\Controller\TicketQrController($twig, $newsTicketService, $newsTicketQrTokenService)
    );
    // Optional dependency on the finance module (ARCHITECTURE.md §7.5) —
    // the whole payment feature (price fields, SEPA QR, receivables)
    // simply disappears when finance is disabled, since every one of
    // these four is null in that case.
    // The ticket's mail side, including the ICS the confirmation carries
    // when the event has a date — the calendar module is an optional
    // dependency, so with it off the message loses its attachment and
    // nothing else.
    $newsTicketMailService = new \Modules\News\Service\TicketMailService(
        $mailService,
        $emailTemplateRenderer,
        (string) ($settingService->get('site_name') ?: 'Unité scoute'),
        $calendarIcsBuilderForOthers,
        $newsTicketQrTokenService,
        (string) ($settingService->get('base_url') ?: '')
    );
    $newsResponseService = new \Modules\News\Service\ResponseService(
        $newsResponseRepo,
        $roleResolver,
        $sectionService,
        $mailService,
        $emailTemplateRenderer,
        $shortUrlService,
        (string) ($settingService->get('base_url') ?: ''),
        (string) ($settingService->get('site_name') ?: 'Unité scoute'),
        $financeStructuredCommunicationForOthers,
        $financeExpectedReceivableForOthers,
        $financeSepaQrCodeForOthers,
        $financeAccountForOthers,
        $journalService,
        $newsTicketService,
        $newsTicketMailService,
        // The running capacity total lives on the field (#241).
        $newsFieldRepo,
        // Who the Desk ids of a « Membres » answer designate now, aliases
        // of a merge included (#1381).
        new \Modules\News\Service\MemberAnswerResolver($memberRepo, $memberYearRepo, $sectionService),
        $financeImposedCommunicationForOthers
    );

    // One-shot reprise of `news_form_fields.capacity_used` for the
    // responses written before the column existed. Same shape, and same
    // reason, as the image-variant backfill below: a flag read from the
    // settings cache on every later request, and a recompute that is a
    // handful of rows on any real installation.
    if ($settingService->get('news_field_capacity_backfilled', 'news') !== '1') {
        $settingService->register(
            'news_field_capacity_backfilled',
            '0',
            'boolean',
            'Capacités des champs recalculées',
            'Indique si le total consommé de chaque champ à capacité a été reconstitué depuis les réponses.',
            'news',
            null,
            null,
            false,
            999
        );
        $newsFieldRepo->recomputeUsedCapacities($newsResponseRepo);
        $settingRepo->updateValue('news', 'news_field_capacity_backfilled', '1');
        $settingService->clearCache();
    }
    // A second one-shot pass (issue #1465): until the editor recomputed a
    // field's total each time its cap changed, a cap added after the first
    // answers counted from zero, and one removed then restored missed the
    // answers given in between. Recomputed once on every installation —
    // the editor keeps it right from now on.
    if ($settingService->get('news_field_capacity_recomputed_1465', 'news') !== '1') {
        $settingService->register(
            'news_field_capacity_recomputed_1465',
            '0',
            'boolean',
            'Capacités des champs recalculées (plafond ajouté après coup)',
            'Indique si le total consommé de chaque champ à capacité a été recalculé depuis les réponses, '
                . 'après la correction des plafonds ajoutés ou remis après les premières réponses.',
            'news',
            null,
            null,
            false,
            999
        );
        $newsFieldRepo->recomputeUsedCapacities($newsResponseRepo);
        $settingRepo->updateValue('news', 'news_field_capacity_recomputed_1465', '1');
        $settingService->clearCache();
    }

    // One-shot reprise of issue #1525, for the responses stored before the
    // server refused a negative or fractional quantity: the running
    // capacity totals are rebuilt — a negative answer gives no place back
    // any more (FormResponseRepository::sumFieldValues()) — and every such
    // response is marked for the Staff d'U, who sees it on the
    // attention-points page (NewsAttentionProvider below) and corrects it.
    // The answers themselves are left as they were: what the respondent
    // meant is for a person to decide. Same shape as the reprise above.
    if ($settingService->get('news_invalid_quantities_reviewed', 'news') !== '1') {
        $settingService->register(
            'news_invalid_quantities_reviewed',
            '0',
            'boolean',
            'Quantités invalides recherchées',
            'Indique si les réponses enregistrées avec une quantité négative ou non entière '
                . 'ont été recherchées et signalées, et les capacités recalculées.',
            'news',
            null,
            null,
            false,
            999
        );
        $newsFieldRepo->recomputeUsedCapacities($newsResponseRepo);
        $newsInvalidQuantities = $newsResponseService->flagResponsesWithInvalidQuantities();
        if ($newsInvalidQuantities > 0) {
            $journalService->log(
                'news',
                'invalid_quantities_flagged',
                'info',
                $newsInvalidQuantities . ' réponse(s) de formulaire contenant une quantité invalide signalée(s) '
                    . 'au Staff d\'Unité',
                ['responses' => $newsInvalidQuantities]
            );
        }
        $settingRepo->updateValue('news', 'news_invalid_quantities_reviewed', '1');
        $settingService->clearCache();
    }
    // Who is told about them, on every display of the attention-points
    // page: one aggregate query, nothing decrypted.
    $attentionProviders[] = new \Modules\News\Service\NewsAttentionProvider($newsResponseRepo);
    // Optional dependency on the llm_connector module (ARCHITECTURE.md
    // §7.5), same reused instance as RGPD content generation above — the
    // "Générer avec l'IA" button is simply hidden when it's unavailable.
    $newsSeoKeywordService = new \Modules\News\Service\SeoKeywordService($llmConnectorForOthers);

    $frontController->registerController(
        \Modules\News\Controller\NewsController::class,
        new \Modules\News\Controller\NewsController(
            $twig,
            $newsArticleService,
            $newsFormService,
            $newsResponseService,
            $newsSeoKeywordService,
            $posterPdfService,
            $scoutYearService,
            $settingService,
            $schedulerService,
            $userAccountRepo,
            $memberService,
            $sectionService,
            $uploadHandler,
            $fileRepository,
            $storagePath,
            $journalService,
            $newsTicketService,
            $financeAccountForOthers,
            $humanCheckService,
            $imageVariantService,
            $newsArticleActions,
            new \Modules\News\Service\ArticleDuplicator(
                $pdo,
                $newsArticleService,
                $newsFormService,
                $uploadHandler,
                $fileRepository,
                $storagePath,
                $attachedFileRemover,
                $imageVariantService,
                $financeAccountForOthers
            ),
            creations: $creationGuard
        )
    );
    $newsShareSourceForOthers = new \Modules\News\Service\ArticleShareSourceService(
        $newsArticleService,
        $settingService
    );
    // History from the unit's previous site, without a side effect: no
    // notice, no digest, no ticket (Api\NewsImportWriterInterface). The
    // shared upload handler, so the disk quota applies (DiskBudget).
    $newsImportWriterForOthers = new \Modules\News\Service\NewsImportWriter(
        $newsArticleRepo,
        $newsFormRepo,
        $newsFieldRepo,
        $shortUrlService,
        $fileRepository,
        $uploadHandler,
        $storagePath,
        $journalService,
        $imageVariantService
    );

    // One-shot backfill of thumb/md derivatives for article images uploaded
    // before the news module generated variants at upload — the templates
    // render /files/{id}/thumb|md and FileController::variant() never falls
    // back to the original, so pre-existing images would 404 without it.
    // The non-editable flag (finance's own `…_seeded` runtime-flag pattern)
    // keeps this to a settings-cache read on every later request; the
    // handler flips it once the pass has completed.
    if ($settingService->get(\Modules\News\Task\GenerateImageVariantsHandler::DONE_FLAG, 'news') !== '1') {
        $settingService->register(
            \Modules\News\Task\GenerateImageVariantsHandler::DONE_FLAG,
            '0',
            'boolean',
            'Variantes d\'images générées',
            'Indicateur interne : le rattrapage des miniatures d\'images des actualités a été effectué.',
            'news',
            null,
            null,
            false
        );
        $schedulerService->seed(
            'news',
            \Modules\News\Task\GenerateImageVariantsHandler::TASK_KEY,
            \Modules\News\Task\GenerateImageVariantsHandler::REFERENCE,
            new DateTimeImmutable()
        );
    }
    // One-shot realignment of every article cover's role_min onto the
    // article's visibility (issue #211). ArticleService applies it on
    // every save now, but nothing ever applied it to articles already
    // published: a « Membres connectés » cover uploaded before the
    // preview decision would 403 inside the og:image it is now offered
    // as, and an article whose visibility changed since kept the floor
    // of the old one — including the direction that leaves a staff
    // article's cover readable by anyone holding its URL.
    if ($settingService->get(\Modules\News\Task\RealignCoverImageAccessHandler::DONE_FLAG, 'news') !== '1') {
        $settingService->register(
            \Modules\News\Task\RealignCoverImageAccessHandler::DONE_FLAG,
            '0',
            'boolean',
            'Accès aux images d\'articles réalignés',
            'Indicateur interne : la reprise des accès aux images de couverture des actualités a été effectuée.',
            'news',
            null,
            null,
            false
        );
        $schedulerService->seed(
            'news',
            \Modules\News\Task\RealignCoverImageAccessHandler::TASK_KEY,
            \Modules\News\Task\RealignCoverImageAccessHandler::REFERENCE,
            new DateTimeImmutable()
        );
    }
    // One-shot realignment of the images inserted in articles' text
    // (issue #1110): every one was stored `public` before, whatever the
    // article's visibility. BodyImageAccess applies the floor at every
    // save now; this does it once for what was saved before.
    if ($settingService->get(\Modules\News\Task\RealignBodyImageAccessHandler::DONE_FLAG, 'news') !== '1') {
        $settingService->register(
            \Modules\News\Task\RealignBodyImageAccessHandler::DONE_FLAG,
            '0',
            'boolean',
            'Accès aux images insérées réalignés',
            'Indicateur interne : la reprise des accès aux images insérées dans les actualités a été effectuée.',
            'news',
            null,
            null,
            false
        );
        $schedulerService->seed(
            'news',
            \Modules\News\Task\RealignBodyImageAccessHandler::TASK_KEY,
            \Modules\News\Task\RealignBodyImageAccessHandler::REFERENCE,
            new DateTimeImmutable()
        );
    }
    $frontController->registerController(
        \Modules\News\Controller\FormController::class,
        new \Modules\News\Controller\FormController(
            $twig,
            $newsArticleService,
            $newsFormService,
            $newsResponseService,
            $scoutYearService,
            $journalService,
            $financeExpectedReceivableForOthers,
            $humanCheckService,
            $massMailDraftForOthers,
            (string) ($settingService->get('base_url') ?: ''),
            $financeStatementStatusForOthers,
            $newsTicketQrTokenService,
            $financeAccountForOthers
        )
    );
    $frontController->registerController(
        \Modules\News\Controller\ManualResponseController::class,
        new \Modules\News\Controller\ManualResponseController(
            $twig,
            $newsArticleService,
            $newsFormService,
            $newsResponseService,
            $scoutYearService,
            $userAccountRepo,
            $financeImposedCommunicationForOthers,
            $financeExpectedReceivableForOthers
        )
    );

    // « Scanner un billet » — the door (§8.89). role_min: intendant on
    // every route (issue #1621), because whoever holds the door scans, and
    // no public route anywhere: the ticket lives in the buyer's e-mail,
    // the control behind a session.
    $newsScanService = new \Modules\News\Service\ScanService(
        $newsFormRepo,
        $newsFieldRepo,
        $newsResponseRepo,
        $newsArticleRepo,
        $newsTicketService,
        $financeExpectedReceivableForOthers,
        // The same concrete SepaQrCodeService, consumed through its other
        // Api contract: it writes the transfer payload for the e-mail and
        // reads one back for the door (§8.90). One file decides which
        // remittance field a Belgian structured communication travels in.
        $financeSepaQrCodeForOthers,
        // The door's search finds a member chosen in a « Membres » field by
        // name, not by the Desk id stored (#1381).
        $newsResponseService
    );
    $frontController->registerController(
        \Modules\News\Controller\ScanController::class,
        new \Modules\News\Controller\ScanController(
            $twig,
            $newsArticleService,
            $newsFormService,
            $newsScanService,
            $newsTicketService,
            new \Core\Pdf\DocumentPdfService(),
            $journalService,
            (string) ($settingService->get('site_name') ?: ''),
            // « Faire payer maintenant » (issue #1621): what a booking
            // still owes, through Finance's Api\.
            $newsResponseService
        )
    );

    // The home page's news hook (§7.4) — resolved per request through
    // $moduleHooks, no PageController re-registration.
    $moduleHooks->register(\Core\Module\HomeNewsProvider::class, $newsArticleService);

    // The news held offline (#883), named by the module's `offline` entry.
    $offlinePageProviders->register(new \Modules\News\Offline\NewsOfflinePages($newsArticleService));

    // The news offered to search engines (#2191), named by the module's `seo` entry.
    $seoPageProviders->register(new \Modules\News\Seo\NewsSeoPages($newsArticleRepo));

    // Menu hook (Core\Module\MenuEntryProvider, §7.4): the « Scanner un
    // billet » shortcut, and only when this unit has ever run a ticketed
    // event. `visible_when` could not express that — it gates on the KIND
    // of installation, never on what is in the database. Same
    // rebuild-and-re-derive dance as the rental and registration blocks;
    // see Core\View\DynamicMenuRegistrar for why it cannot happen earlier.
    $newsMenuEntries = $dynamicMenuRegistrar->register(
        $menuBuilder,
        [new \Modules\News\Menu\NewsMenuHookService($newsFormRepo)],
        AuthSession::isAuthenticated() ? AuthSession::getEmail() : null
    );
    if ($newsMenuEntries !== []) {
        $menus = $menuBuilder->build();
        $twig->addGlobal('menus', $menus);

        $newsMenuActive = $dynamicMenuRegistrar->resolveActive(
            $newsMenuEntries,
            $currentPath,
            $activeMenuId,
            $activePageUrl,
            $bestMatchLength
        );
        $activeMenuId = $newsMenuActive['menuId'];
        $activePageUrl = $newsMenuActive['pageUrl'];
        $bestMatchLength = $newsMenuActive['matchLength'];
        $twig->addGlobal('active_menu_id', $activeMenuId);
        $twig->addGlobal('active_page_url', $activePageUrl);
    }
}

// The gallery's share source and album-page buttons (ARCHITECTURE.md
// §7.5/§7.6), read and registered into by `social`'s block below.
$galleryAlbumActions = null;
$galleryShareSourceForOthers = null;
$galleryPhotoPickerForOthers = null;
if ($isEnabled('gallery')) {
    \Core\Debug\RequestTimeline::mark('module_gallery');
    // The daily sweep of gallery_zip_downloads (Task\PurgeZipDownloadsHandler
    // re-arms itself after every run); only the first occurrence needs this
    // nudge, same as retro's and registration's purges below.
    $schedulerService->seed('gallery', 'purge_zip_downloads', 'daily', new DateTimeImmutable());
    $galleryAlbumActions = new \Modules\Gallery\Service\AlbumActionRegistry();
    $galleryAlbumRepo = new \Modules\Gallery\Repository\AlbumRepository($pdo, $encryptionService);
    $galleryMediaRepo = new \Modules\Gallery\Repository\MediaRepository($pdo);
    // What the scheduler left stuck before it learnt to say so (#2148):
    // repaired once, behind an internal settings flag — see
    // Service\StuckMediaRepair.
    // A failure here must not take down a page that has nothing to do with
    // the gallery: it goes to the PHP error log, and the next request tries
    // again — the flag is set only once the repair went through.
    try {
        (new \Modules\Gallery\Service\StuckMediaRepair(
            $pdo,
            $galleryMediaRepo,
            $galleryAlbumRepo,
            $uploadHandler,
            $schedulerService,
            $settingService,
            $journalService
        ))->runOnce();
    } catch (\Throwable $e) {
        error_log('ScoutMagic gallery: stuck media repair failed (' . $e::class . ': ' . $e->getMessage() . ')');
    }
    // The gallery standing on its locations: what makes a deletion refuse
    // with « Galeries photo » rather than a foreign-key error, and what
    // the storage screen reads to say who is served by what.
    $storageLocationConsumers->register(
        new \Modules\Gallery\Service\GalleryStorageConsumer(
            $galleryAlbumRepo,
            $storageLocationRepository,
            $settingService
        )
    );
    // The object storage the gallery writes to, as declared sub-processors
    // (§7.4) — read from the configured locations, so the RGPD prompt
    // states exactly what exists rather than a hardcoded provider list.
    $rgpdContentService->addSubProcessorProvider(
        new \Modules\Gallery\Service\GalleryStorageSubProcessorService($storageLocationRepository)
    );

    $galleryAccessService = new \Modules\Gallery\Service\GalleryAccessService(
        $memberService,
        $sectionService,
        $scoutYearService
    );
    // The cron's answer, never this request's (#700).
    $galleryFfmpegAvailability = new \Modules\Gallery\Service\FfmpegAvailability($settingService);
    // Reclaims the `files` row + bytes behind a media's staging original and
    // an external album's cached og:image once nothing references them.
    $galleryStoredFileCleaner = new \Modules\Gallery\Service\StoredFileCleaner($fileRepository, $storagePath);
    // The gallery's own half of the storage question — which location an
    // album's files are in — on top of the core service built above.
    $galleryLocationService = new \Modules\Gallery\Service\GalleryLocationService(
        $storageLocationService,
        $galleryAlbumRepo,
        $settingService
    );

    $galleryAlbumService = new \Modules\Gallery\Service\AlbumService(
        $galleryAlbumRepo,
        $galleryMediaRepo,
        $galleryAccessService,
        $urlMetadataFetcher,
        $storageBackendFactory,
        $storageLocationRepository,
        $storageLocationService,
        $galleryLocationService,
        $scoutYearService,
        $settingService,
        $schedulerService,
        $uploadHandler,
        $notificationService,
        $userAccountRepo,
        $galleryStoredFileCleaner,
        // The album folder's LISEZMOI.txt (#474), on every kind of storage.
        new \Modules\Gallery\Service\AlbumReadme($settingService, $journalService),
        // Who a section album is announced to: its personally linked accounts (#1348).
        new \Core\Member\SectionAccountRepository($pdo),
        // The years a role counts in today: who may still open an old album.
        $authorizationYearService
    );
    $galleryMediaService = new \Modules\Gallery\Service\MediaService(
        $galleryMediaRepo,
        $galleryAlbumRepo,
        $uploadHandler,
        $schedulerService,
        $settingService,
        $galleryAccessService,
        $storageBackendFactory,
        $galleryLocationService,
        $galleryFfmpegAvailability,
        $galleryStoredFileCleaner
    );

    // Controller\GalleryController is NOT registered here — see the end
    // of this file, where $galleryDelegatedAlbumAccessCheckers is
    // guaranteed complete. Api\DelegatedAlbumManager's concrete
    // implementation has no such ordering constraint (nothing it does
    // consults that registry), so it is built here like any other gallery
    // service, ready for a future module's block to consume — no consumer
    // exists yet.
    $galleryDelegatedAlbumManager = new \Modules\Gallery\Service\DelegatedAlbumService(
        $galleryAlbumRepo,
        $galleryMediaRepo,
        $galleryMediaService,
        $storageLocationRepository,
        $storageLocationService,
        $galleryLocationService,
        $storageBackendFactory,
        $scoutYearService
    );
    // One processed photo rendition of a delegated album, for an owning
    // module that serves its photos on a route of its own after its own
    // decision (Api\DelegatedRenditionServer — a rental asset's public
    // album, issue #1891). The same delivery as the gallery's own
    // delegated path.
    $galleryDelegatedRenditionServer = new \Modules\Gallery\Service\DelegatedRenditionService(
        $galleryAlbumRepo,
        $galleryMediaRepo,
        new \Modules\Gallery\Service\DelegatedMediaDelivery(
            $galleryLocationService,
            $storageBackendFactory,
            $storagePath . '/temp'
        )
    );

    $frontController->registerController(
        \Modules\Gallery\Controller\GalleryChiefController::class,
        new \Modules\Gallery\Controller\GalleryChiefController(
            $twig,
            $galleryAlbumService,
            $galleryMediaService,
            $galleryMediaRepo,
            $galleryAccessService,
            $sectionService,
            $settingService,
            $storageLocationRepository,
            $storageLocationService,
            $galleryLocationService,
            new \Core\File\ChunkedUploadStore($storagePath, $diskBudget),
            $scoutYearService,
            $scoutYearResolver,
            $galleryAlbumActions,
            $journalService,
            creations: $creationGuard
        )
    );
    // The data migration's « Galeries photo » import (Api\ExternalAlbumWriter):
    // external albums created without the « Nouvel album » notification.
    $galleryExternalAlbumWriterForOthers = new \Modules\Gallery\Service\ExternalAlbumImportService(
        $galleryAlbumRepo,
        new \Modules\Gallery\Service\OgImageStore($uploadHandler),
        $settingService
    );
    $galleryShareSourceForOthers = new \Modules\Gallery\Service\AlbumShareSourceService(
        $galleryAlbumService,
        $galleryMediaRepo,
        $galleryAccessService,
        $galleryLocationService,
        $storageBackendFactory,
        $storedFileReader
    );
    // The photo picker other modules offer (social's free communication).
    // Delegated albums are seen through the checkers the groups and camps
    // blocks append further down, so the registry is built on first use,
    // over the list by reference — never over the copy it holds now.
    $galleryPhotoPickerForOthers = new \Modules\Gallery\Service\PhotoPickerService(
        $galleryAlbumRepo,
        $galleryMediaRepo,
        $galleryMediaService,
        $galleryLocationService,
        $storageBackendFactory,
        static function () use (
            &$galleryDelegatedAlbumAccessCheckers
        ): \Modules\Gallery\Service\DelegatedAlbumAccessRegistry {
            return new \Modules\Gallery\Service\DelegatedAlbumAccessRegistry($galleryDelegatedAlbumAccessCheckers);
        }
    );
    // GalleryConfigController is NOT registered here — see the late block
    // at the end of this file. It needs the describer registry, and every
    // module that contributes to it runs below this point, exactly like
    // GalleryController and its access registry.
}

// The groups module's publisher for social's share (§7.5): null while the
// module is off, and the « Groupe de discussion » destination disappears.
$groupsPublisherForOthers = null;
if ($isEnabled('groups')) {
    // A merge brings explicit memberships, messages and reactions along
    // (issue #1462).
    $registerMemberMergeListener(new \Modules\Groups\Service\GroupMergeListener(
        new \Core\Member\Duplicate\MergeRowRepository($pdo),
        new \Modules\Groups\Repository\PollRepository($pdo),
        new \Modules\Groups\Repository\GroupMemberRepository($pdo),
        $journalService
    ));
    \Core\Debug\RequestTimeline::mark('module_groups');
    // Reported messages no moderator has answered, on the attention page
    // only while the module is on (#718 § C point 6).
    $attentionProviders[] = new \Modules\Groups\Service\GroupsAttentionProvider(
        new \Modules\Groups\Repository\UnsettledReportRepository($pdo)
    );
    $groupsGroupRepo = new \Modules\Groups\Repository\GroupRepository($pdo);
    $groupsSectionRepo = new \Modules\Groups\Repository\GroupSectionRepository($pdo);
    $groupsMemberRepo = new \Modules\Groups\Repository\GroupMemberRepository($pdo);
    // Whether a group is archived (issue #1350): one rule, measured
    // against the PUBLIC year and never a session's preview, asked by
    // every consumer below so there is no second notion of read-only.
    $groupsArchiveRule = new \Modules\Groups\Service\GroupArchiveRule($scoutYearResolver, $scoutYearService);
    $groupsAccessService = new \Modules\Groups\Service\GroupAccessService(
        $groupsMemberRepo,
        $groupsSectionRepo,
        $sectionMembershipRepository,
        $groupsArchiveRule
    );
    $groupsService = new \Modules\Groups\Service\GroupService(
        $groupsGroupRepo,
        $groupsSectionRepo,
        $groupsMemberRepo,
        $journalService
    );
    // Which groups a member belongs to, for the admin member page's
    // « parcours » (ARCHITECTURE.md §7.4). Explicit memberships only,
    // and membership only — never a post, never a count of them.
    $moduleHooks->register(
        \Core\Module\MemberDiscussionGroupProvider::class,
        new \Modules\Groups\Service\MemberDiscussionGroupService(
            $groupsMemberRepo,
            $groupsGroupRepo,
            $groupsArchiveRule
        )
    );
    // Per-member "last time I opened this group": drives the unread badge
    // on the group list, the home page's own activity card, and a post's
    // "vu par" list — all three read the same single mark, written once
    // per group page view by Service\GroupReadStateService.
    $groupsReadRepo = new \Modules\Groups\Repository\GroupReadRepository($pdo);
    // The list's « Nouveau » badge compares the newest post or reply with
    // that mark — content, never the activity clock a reaction moves
    // (issue #1349) — so both content repositories are built here.
    $groupsPostRepo = new \Modules\Groups\Repository\PostRepository($pdo);
    $groupsReplyRepo = new \Modules\Groups\Repository\ReplyRepository($pdo);
    $groupsListService = new \Modules\Groups\Service\GroupListService(
        $groupsGroupRepo,
        $groupsSectionRepo,
        $groupsMemberRepo,
        $sectionMembershipRepository,
        $groupsPostRepo,
        $groupsReplyRepo,
        $groupsArchiveRule,
        $groupsReadRepo
    );
    $groupsReadStateService = new \Modules\Groups\Service\GroupReadStateService(
        $groupsReadRepo,
        $groupsAccessService
    );
    $groupsContextFactory = new \Modules\Groups\Service\GroupSessionContextFactory(
        $memberService,
        $userAccountRepo,
        $scoutYearResolver
    );

    $groupsActivityService = new \Modules\Groups\Service\GroupActivityService($groupsGroupRepo, $groupsPostRepo);

    // Flood protection and the a-priori AI check (prompt 9). The
    // moderation service is an OPTIONAL llm_connector consumer
    // (ARCHITECTURE.md §7.5): $llmConnectorForOthers is already null when
    // that module is disabled, and Service\ModerationService degrades to
    // "unavailable", which means every post is published unmoderated
    // rather than refused. `groups` deliberately does NOT reuse retro's
    // own moderation service — see Service\ModerationService's docblock.
    $groupsRateLimitService = new \Modules\Groups\Service\RateLimitService(
        new \Modules\Groups\Repository\RateLimitRepository($pdo)
    );
    $groupsModerationService = new \Modules\Groups\Service\ModerationService($settingService, $llmConnectorForOthers);

    $groupsPostService = new \Modules\Groups\Service\PostService(
        $groupsPostRepo,
        $groupsActivityService,
        $groupsRateLimitService,
        $groupsModerationService
    );

    // gallery is a hard dependency (module.json's requires) — this block
    // only ever runs when it is enabled, so $galleryDelegatedAlbumManager
    // (built unconditionally inside gallery's own block above) is always
    // available here; no nullable optional-dependency handling. The
    // assert() below is a static-analysis narrowing hint only (PHPStan
    // cannot see across the two independent `if` blocks) — same
    // precedent as the \assert() calls already in DelegatedAlbumService
    // and GalleryController.
    \assert(isset($galleryDelegatedAlbumManager));
    $groupsPostMediaRepo = new \Modules\Groups\Repository\PostMediaRepository($pdo);
    // The reply repository is needed here, not only by the reply stack
    // below: the group gallery has to drop the media of hidden REPLIES as
    // well as of hidden posts, or the very photo that got something hidden
    // stays one click away on another page.
    $groupsPostMediaService = new \Modules\Groups\Service\PostMediaService(
        $galleryDelegatedAlbumManager,
        $groupsPostMediaRepo,
        $groupsGroupRepo,
        $groupsReplyRepo
    );

    $groupsPostLinkRepo = new \Modules\Groups\Repository\PostLinkRepository($pdo);
    $groupsLinkFetchLogRepo = new \Modules\Groups\Repository\LinkFetchLogRepository($pdo);
    $groupsLinkFetchThrottleService = new \Modules\Groups\Service\LinkFetchThrottleService($groupsLinkFetchLogRepo);
    $groupsPostLinkService = new \Modules\Groups\Service\PostLinkService(
        $linkPreviewService,
        $groupsLinkFetchThrottleService,
        $groupsPostLinkRepo,
        $uploadHandler,
        $fileRepository,
        $storagePath
    );

    // Replies and reactions (prompt 8). The two reaction repositories are
    // the same class over its two tables — see Repository\ReactionRepository
    // for why one class serves both, and modules/groups/schema.sql for why
    // there are two tables rather than one polymorphic one.
    $groupsReplyService = new \Modules\Groups\Service\ReplyService(
        $groupsReplyRepo,
        $groupsActivityService,
        $groupsPostMediaService,
        $groupsRateLimitService,
        $groupsModerationService
    );
    $groupsReactionService = new \Modules\Groups\Service\ReactionService(
        \Modules\Groups\Repository\ReactionRepository::forPosts($pdo),
        \Modules\Groups\Repository\ReactionRepository::forReplies($pdo),
        $groupsActivityService
    );
    // How this module names a person, on every one of its surfaces: the
    // account first, its memberships in parentheses. One instance, shared
    // by everything below that shows a name, because it memoises what it
    // resolves for the request (Service\MemberIdentityService).
    $groupsIdentityService = new \Modules\Groups\Service\MemberIdentityService(
        $userAccountRepo,
        $memberYearRepo,
        $memberService
    );
    // "Who reacted, and with what" — the dialog behind a reaction tally's
    // own click. A separate, read-only service from $groupsReactionService
    // above (Service\ReactorListService's own docblock explains why).
    $groupsReactorListService = new \Modules\Groups\Service\ReactorListService(
        \Modules\Groups\Repository\ReactionRepository::forPosts($pdo),
        \Modules\Groups\Repository\ReactionRepository::forReplies($pdo),
        $groupsIdentityService
    );
    $groupsAuthorResolver = new \Modules\Groups\Service\PostAuthorResolver($groupsIdentityService);
    // One group per visible, active section per scout year (prompt 11).
    // Injected into the list controller so the page itself heals a
    // missing group, exactly as Core\Badge\BadgeService's own sync does
    // — the nightly Task\EnsureSectionGroupsHandler runs the same
    // idempotent service, and there is deliberately no core hook into the
    // Desk import.
    $groupsSectionGroupSync = new \Modules\Groups\Service\SectionGroupSyncService(
        $sectionService,
        $groupsGroupRepo,
        $groupsSectionRepo
    );

    // Leaving, reopening and the creation quota (prompt 12).
    $groupsMembershipService = new \Modules\Groups\Service\GroupMembershipService(
        $groupsGroupRepo,
        $groupsMemberRepo,
        $settingService,
        $journalService,
        $groupsArchiveRule
    );

    // Notifications (prompt 10). The recipient resolver reads membership
    // group-first (the reverse of GroupAccessService's account-first
    // read) and resolves members to accounts through the same blind index
    // that backs login — no new lookup, no address decrypted on the way.
    // $roleResolver/$scoutYearService are what let it recognise a site
    // admin, which is a derived role and not a stored flag.
    $groupsRecipientResolver = new \Modules\Groups\Service\GroupRecipientResolver(
        $groupsMemberRepo,
        $groupsSectionRepo,
        $sectionMembershipRepository,
        $memberYearRepo,
        $memberEmailRepository,
        $userAccountRepo,
        $roleResolver,
        $scoutYearService,
        // Each reply participant is judged in their own authorization
        // year, which differs from the actor's during a transition.
        $scoutYearResolver
    );
    // A moderator row granted before the flag named a login binds itself
    // to the one account behind that member, when there is exactly one
    // (Service\ModeratorBindingService). Runs from the group list's own
    // page load and from the nightly ensure task — the same self-healing
    // spot as the section-group sync beside it.
    $groupsModeratorBinding = new \Modules\Groups\Service\ModeratorBindingService(
        $groupsMemberRepo,
        $groupsRecipientResolver,
        $journalService
    );
    $groupsNotificationService = new \Modules\Groups\Service\GroupNotificationService(
        $groupsRecipientResolver,
        new \Modules\Groups\Service\ReactionNoticeThrottle(
            \Modules\Groups\Repository\ReactionNoticeRepository::forPosts($pdo),
            \Modules\Groups\Repository\ReactionNoticeRepository::forReplies($pdo),
            $settingService
        ),
        $notificationService,
        // Every reply of a thread, so a new one reaches all who took part
        // in it and not only the post's author (issue #1349).
        $groupsReplyRepo
    );

    // Publishing in a group for another module (social's share, §8.122):
    // the composer's own steps — access, rate limit, moderation, media,
    // link, notification — behind groups' Api.
    $groupsPublisherForOthers = new \Modules\Groups\Service\GroupPublisherService(
        $groupsGroupRepo,
        $groupsPostRepo,
        $groupsAccessService,
        $groupsListService,
        $groupsPostService,
        $groupsPostMediaService,
        $groupsPostLinkService,
        $groupsContextFactory,
        $groupsNotificationService
    );

    // Reporting and auto-hiding (prompt 9): two report tables behind one
    // class, the same shape as the two reaction ones above.
    $groupsReportService = new \Modules\Groups\Service\ReportService(
        \Modules\Groups\Repository\ReportRepository::forPosts($pdo),
        \Modules\Groups\Repository\ReportRepository::forReplies($pdo),
        $groupsPostRepo,
        $groupsReplyRepo,
        $settingService,
        $journalService
    );
    $groupsReplyPresenter = new \Modules\Groups\Service\ReplyPresenter(
        $groupsAuthorResolver,
        $groupsReplyService,
        $groupsReactionService,
        $groupsReportService
    );

    $groupsPollService = new \Modules\Groups\Service\PollService(
        new \Modules\Groups\Repository\PollRepository($pdo)
    );
    $groupsSeenByService = new \Modules\Groups\Service\SeenByService($groupsReadStateService, $groupsIdentityService);
    $groupsMentionService = new \Modules\Groups\Service\MentionService(
        $groupsRecipientResolver,
        $memberService,
        $groupsIdentityService
    );

    // Group files are readable only by the group's own members —
    // ARCHITECTURE.md §8.3's owner_type registry, appended here so it
    // reaches FileAccessGuard, which is built after every module block.
    $groupsFileOwnershipChecker = new \Modules\Groups\File\GroupFileOwnershipChecker(
        $groupsGroupRepo,
        $groupsAccessService,
        $scoutYearResolver,
        new \Modules\Groups\File\HiddenGroupFiles(
            $groupsPostLinkRepo,
            $groupsPostMediaRepo,
            $galleryDelegatedAlbumManager
        )
    );
    $fileOwnershipCheckers[] = $groupsFileOwnershipChecker;

    // The gallery-side twin of the checker above, appended to gallery's
    // OWN registry (Service\DelegatedAlbumAccessRegistry — a SEPARATE
    // registry from Core\File\FileAccessGuard's, see gallery prompt 5) so
    // a group's delegated album is readable by exactly the same members.
    // $galleryDelegatedAlbumAccessCheckers is seeded near the top of this
    // file and only consumed at the very end, once every module block
    // that might append to it — this one included — has run.
    $galleryDelegatedAlbumAccessCheckers[] = new \Modules\Groups\Gallery\GroupDelegatedAlbumAccessChecker(
        $groupsFileOwnershipChecker,
        $groupsGroupRepo,
        $groupsAccessService,
        $groupsPostMediaRepo
    );

    // And the name gallery's storage-administration page shows for that
    // same album — "Groupe Chefs d'unité" rather than "discussion_group #7".
    // Read-only and separate on purpose: naming an album for an
    // administrator is not the same permission as opening it.
    $galleryDelegatedAlbumDescribers[] = new \Modules\Groups\Gallery\GroupDelegatedAlbumDescriber(
        $groupsFileOwnershipChecker,
        $groupsGroupRepo
    );

    // GroupController, PostController and ReportController share one
    // GroupFeedService: the reports page renders the same post cards as
    // the feed, so a second instance would be a second set of defaults to
    // keep in step. One construction site for the three of them, here,
    // after every collaborator they need exists.
    $groupsFeedService = new \Modules\Groups\Service\GroupFeedService(
        $groupsPostRepo,
        $groupsAuthorResolver,
        $groupsPostService,
        $groupsPostMediaService,
        $groupsPostLinkRepo,
        $groupsReplyRepo,
        $groupsReplyPresenter,
        $groupsReactionService,
        $groupsReportService,
        $groupsAccessService,
        $groupsReadStateService,
        $groupsPollService
    );
    $frontController->registerController(
        \Modules\Groups\Controller\GroupController::class,
        new \Modules\Groups\Controller\GroupController(
            $twig,
            $groupsGroupRepo,
            $groupsListService,
            $groupsAccessService,
            $groupsService,
            $groupsContextFactory,
            $sectionService,
            $groupsFeedService,
            $groupsPostMediaService,
            $groupsPostRepo,
            $groupsArchiveRule,
            $groupsSectionGroupSync,
            $groupsModeratorBinding,
            $groupsMembershipService,
            $settingService,
            $groupsReadStateService,
            $groupsIdentityService,
            $groupsReportService,
            $groupsPostService,
            $groupsRecipientResolver
        )
    );
    // Registered here rather than with the other two only because it is
    // the third consumer of the same feed service, not a different kind
    // of page: the reports screen is the feed, filtered to what a
    // moderator has to look at.
    $frontController->registerController(
        \Modules\Groups\Controller\ReportController::class,
        new \Modules\Groups\Controller\ReportController(
            $twig,
            $groupsGroupRepo,
            $groupsPostRepo,
            $groupsReplyRepo,
            $groupsAccessService,
            $groupsReportService,
            $groupsContextFactory,
            $groupsNotificationService,
            $groupsRecipientResolver,
            $groupsFeedService,
            $groupsPostService,
            $groupsArchiveRule
        )
    );
    $frontController->registerController(
        \Modules\Groups\Controller\PostController::class,
        new \Modules\Groups\Controller\PostController(
            $twig,
            $groupsGroupRepo,
            $groupsPostRepo,
            $groupsAccessService,
            $groupsFeedService,
            $groupsPostService,
            $groupsContextFactory,
            $groupsPostMediaService,
            $groupsPostLinkService,
            $groupsReplyService,
            $groupsReportService,
            $groupsNotificationService,
            $groupsSeenByService,
            $groupsMentionService,
            $groupsPollService,
            $groupsIdentityService
        )
    );

    // The home page's group-activity hook (§7.4) — resolved per request
    // through $moduleHooks, no PageController re-registration.
    $moduleHooks->register(
        \Core\Module\HomeGroupActivityProvider::class,
        new \Modules\Groups\Service\HomeActivityService(
            $groupsListService,
            $groupsContextFactory,
            $groupsReadRepo,
            $groupsPostRepo,
            $groupsReplyRepo,
            $notificationRepo
        )
    );
    $frontController->registerController(
        \Modules\Groups\Controller\ReplyController::class,
        new \Modules\Groups\Controller\ReplyController(
            $twig,
            $groupsGroupRepo,
            $groupsPostRepo,
            $groupsReplyRepo,
            $groupsAccessService,
            $groupsReplyService,
            $groupsReplyPresenter,
            $groupsPostMediaService,
            $groupsContextFactory,
            $groupsReportService,
            $groupsNotificationService,
            $groupsMentionService
        )
    );
    $frontController->registerController(
        \Modules\Groups\Controller\ReactionController::class,
        new \Modules\Groups\Controller\ReactionController(
            $twig,
            $groupsGroupRepo,
            $groupsPostRepo,
            $groupsReplyRepo,
            $groupsAccessService,
            $groupsReactionService,
            $groupsContextFactory,
            $groupsNotificationService,
            $groupsReactorListService
        )
    );
    $frontController->registerController(
        \Modules\Groups\Controller\GroupMemberController::class,
        new \Modules\Groups\Controller\GroupMemberController(
            $twig,
            $groupsGroupRepo,
            $groupsMemberRepo,
            $groupsSectionRepo,
            $groupsAccessService,
            $groupsService,
            $groupsContextFactory,
            $sectionService,
            $groupsMembershipService,
            $groupsIdentityService,
            $groupsRecipientResolver,
            $userAccountRepo,
            $groupsNotificationService,
            $groupsArchiveRule
        )
    );
}

// Modules\SupportDashboard — the statistics receiver (ARCHITECTURE.md
// §8.49). Only ever discovered on the receiving installation, so this block
// is dead code everywhere else by construction.
if ($isEnabled('support_dashboard')) {
    // Shared by the intake (which writes a first sighting) and the page
    // (which joins the stored facts onto a derived list) — issue #356.
    $supportDeskMappingGapRepo = new \Modules\SupportDashboard\Repository\DeskMappingGapRepository($pdo);
    \Core\Debug\RequestTimeline::mark('module_support_dashboard');
    // The key is for the WHOIS response alone: a registry's answer about a
    // unit's domain routinely names the volunteer who registered it, with
    // an address and a telephone number. Everything else on this row is
    // organisational and stays in clear so the dashboard can filter on it.
    $supportInstallationRepo = new \Modules\SupportDashboard\Repository\SupportInstallationRepository(
        $pdo,
        $encryptionService
    );
    $supportRateLimitRepo = new \Modules\SupportDashboard\Repository\SupportReportRateLimitRepository($pdo);
    $supportMonthlyAggregateRepo = new \Modules\SupportDashboard\Repository\SupportMonthlyAggregateRepository($pdo);

    // The ticket queue (roadmap IT-28). One repository instance for the
    // list, the detail and the analysis: they read the same table and a
    // second one would be a second place for the retention constants to
    // drift.
    $supportTicketRepo = new \Modules\SupportDashboard\Repository\SupportTicketRepository($pdo, $encryptionService);

    // The limits the three machine routes of the receiver share (issue
    // #1113): per source address before anything that costs, a cap on the
    // journal entries a refusal writes, a quota on new registrations and
    // one on the archives kept. The attention page says when a quota
    // refused something — in silence it would read like a quiet day.
    $supportIntakeGuard = new \Modules\SupportDashboard\Service\SupportIntakeGuard(
        $pdo,
        $supportRateLimitRepo,
        $supportInstallationRepo,
        $supportTicketRepo,
        $encryptionService
    );
    $attentionProviders[] = new \Modules\SupportDashboard\Service\SupportIntakeAttentionProvider($supportIntakeGuard);


    // The diagnostic mail probes (roadmap IT-27). Built once here: the
    // intake route issues keys with it and the inbound-mail consumer
    // claims arriving messages with the same instance.
    $supportMailProbeService = new \Modules\SupportDashboard\Service\MailProbeService(
        new \Modules\SupportDashboard\Repository\SupportMailProbeRepository($pdo, $encryptionService),
        $supportInstallationRepo,
        $journalService,
        $inboundMailForOthers,
        $supportIntakeGuard
    );

    $frontController->registerController(
        \Modules\SupportDashboard\Controller\SupportDashboardController::class,
        new \Modules\SupportDashboard\Controller\SupportDashboardController(
            $twig,
            new \Modules\SupportDashboard\Service\SupportDashboardService(
                $supportInstallationRepo,
                $settingService,
                $supportMonthlyAggregateRepo
            ),
            $journalService,
            // Deleting a record by hand takes its tickets' archives off the
            // disk first (#1467).
            new \Modules\SupportDashboard\Service\InstallationRemoval(
                $supportInstallationRepo,
                $supportTicketRepo,
                $encryptedFileStorageService
            ),
            // The detail dialog's probe section (roadmap IT-27). It is
            // already `role_min: superadmin`, which is the floor the
            // relay chain needs.
            $supportMailProbeService
        )
    );

    // One instance for the page that issues the token and the route that
    // checks it: both read the same setting, and there is one hash.
    $supportTriageTokenService = new \Modules\SupportDashboard\Service\TriageTokenService(
        $settingService,
        $journalService
    );

    // The processors the triage extract crosses — GitHub's runner and
    // the AI provider behind the triage — declared for this receiver's
    // RGPD page (§7.4) while, and only while, a triage token is issued.
    $rgpdContentService->addSubProcessorProvider(
        new \Modules\SupportDashboard\Service\TriageSubProcessorService($supportTriageTokenService)
    );

    $frontController->registerController(
        \Modules\SupportDashboard\Controller\SupportTicketController::class,
        new \Modules\SupportDashboard\Controller\SupportTicketController(
            $twig,
            new \Modules\SupportDashboard\Service\SupportTicketService(
                $supportTicketRepo,
                $journalService,
                // The probes of the installation that sent the ticket —
                // « mes e-mails ne partent pas » plus a probe run the same
                // afternoon is exactly what this page is for.
                $supportMailProbeService
            ),
            // Optional dependency on the llm_connector module
            // (ARCHITECTURE.md §7.5): null without it, and the analysis
            // block then does not render at all.
            new \Modules\SupportDashboard\Service\TicketAnalysisService(
                $supportTicketRepo,
                new \Modules\SupportDashboard\Repository\SupportTicketAnalysisRepository($pdo, $encryptionService),
                $journalService,
                $llmConnectorForOthers
            ),
            // Tout ce que ce receveur sait d'une installation, en un seul
            // zip : le ticket, les deux lectures des statistiques, les
            // sondes e-mail et l'archive transmise, placée entière et
            // jamais recomposée.
            new \Modules\SupportDashboard\Service\TicketDossierBuilder(
                $supportInstallationRepo,
                $storedFileReader
            ),
            // The credential the automated GitHub triage presents for an
            // anonymised extract (ARCHITECTURE.md §8.49sexies): issued
            // and revoked from the tickets page, stored as a hash.
            $supportTriageTokenService
        )
    );

    // The anonymised extract of a ticket's archive, for the automated
    // GitHub triage (ARCHITECTURE.md §8.49sexies). Its own controller and
    // its own credential: the caller is a GitHub Actions runner holding
    // this receiver's triage token, not an installation holding its
    // statistics identity — an installation's identity must never read
    // the extract of any ticket but its own, and this route reads by
    // reference.
    $frontController->registerController(
        \Modules\SupportDashboard\Controller\TriageExtractController::class,
        new \Modules\SupportDashboard\Controller\TriageExtractController(
            $twig,
            new \Modules\SupportDashboard\Service\TriageExtractService(
                $supportTriageTokenService,
                $supportTicketRepo,
                $storedFileReader,
                new \Modules\SupportDashboard\Service\TriageExtractBuilder(),
                $journalService,
                // The per-address limit on journaled unauthenticated
                // attempts shares the statistics intake's table.
                $supportRateLimitRepo,
                $encryptionService
            )
        )
    );

    $frontController->registerController(
        \Modules\SupportDashboard\Controller\StatisticsIntakeController::class,
        new \Modules\SupportDashboard\Controller\StatisticsIntakeController(
            $twig,
            new \Modules\SupportDashboard\Service\StatisticsIntakeService(
                $supportInstallationRepo,
                $supportRateLimitRepo,
                $encryptionService,
                $journalService,
                $supportMonthlyAggregateRepo,
                // Who holds each installation's domain, refreshed from the
                // daily report — an installation cannot report this about
                // itself, a site not knowing who registered its own name.
                // Once a month per installation, never once a day: the
                // registries rate-limit by source address, and being
                // refused is how a diagnostic stops working on exactly the
                // fleet big enough to need one.
                new \Modules\SupportDashboard\Service\DomainRegistrationRefresher(
                    $supportInstallationRepo,
                    new \Core\Net\WhoisClient(),
                    $journalService
                ),
                // Remembers a Desk value no version of this software
                // recognises, and announces a new one once (issue #356).
                // It runs on the ACCEPT path rather than when somebody
                // opens the page, because a page nobody opens announces
                // nothing — and « le mainteneur n'apprend un problème que
                // si quelqu'un le lui rapporte » is the whole problem.
                new \Modules\SupportDashboard\Service\DeskMappingGapRecorder(
                    $supportDeskMappingGapRepo,
                    $journalService,
                    $notificationService
                ),
                // The other door to a new installation row, so under the
                // same quota as a first ticket (issue #1113).
                $supportIntakeGuard
            )
        )
    );

    $frontController->registerController(
        \Modules\SupportDashboard\Controller\DeskMappingGapController::class,
        new \Modules\SupportDashboard\Controller\DeskMappingGapController(
            $twig,
            new \Modules\SupportDashboard\Service\DeskMappingGapReport(
                $supportInstallationRepo,
                $supportDeskMappingGapRepo
            ),
            $supportDeskMappingGapRepo,
            $journalService
        )
    );

    // Support tickets: the same identity as the statistics intake beside
    // it, on its own route (roadmap IT-23).
    $frontController->registerController(
        \Modules\SupportDashboard\Controller\TicketIntakeController::class,
        new \Modules\SupportDashboard\Controller\TicketIntakeController(
            $twig,
            new \Modules\SupportDashboard\Service\TicketIntakeService(
                $supportInstallationRepo,
                $supportTicketRepo,
                $journalService,
                $supportIntakeGuard,
                // Every superadmin of this receiver is told a ticket
                // landed — the queue is not a mailbox anybody watches.
                $notificationService,
                // The zone of the reporting installation, read on the next
                // scheduler pass rather than in this request (issue #198):
                // an unreachable authoritative server must not hold the
                // intake worker. A minute later is still « as the ticket
                // arrived » against the days a ticket waits to be read.
                $schedulerService
            ),
            // The archive arrives on its own route (roadmap IT-26) and is
            // stored exactly as it was on the installation that produced
            // it: encrypted at rest, `role_min: superadmin`, reachable
            // only through /files/{id}.
            new \Modules\SupportDashboard\Service\TicketArchiveIntakeService(
                $supportInstallationRepo,
                $supportTicketRepo,
                $encryptedFileStorageService,
                $journalService,
                $supportIntakeGuard
            ),
            // The mail probes (roadmap IT-27). `$inboundMailForOthers` is
            // null when `inbound_mail` is disabled, and the route then
            // answers « aucune boîte » — which is the truth, not an error.
            $supportMailProbeService
        )
    );

    // The probe consumer, on the read side: nothing but this module ever
    // reads a probe and it reads it from its own table, so the only
    // honest answer to « may this person open an attachment of one of
    // yours » is a refusal — but the registry has to be able to ASK.
    if (isset($inboundReadConsumers)) {
        $inboundReadConsumers->registerFactory(
            \Modules\SupportDashboard\Mail\SupportMessageConsumer::CONSUMER_ID,
            static fn(): \Modules\InboundMail\Api\MessageConsumerInterface =>
                new \Modules\SupportDashboard\Mail\SupportMessageConsumer($supportMailProbeService)
        );
    }

    // Every one of this module's self-rescheduling daily tasks needs its
    // FIRST occurrence seeded here: declaring a handler in module.json only
    // teaches SchedulerRunner how to run the task, it never queues one, and
    // a task that is never queued reschedules itself never. Two of the
    // three were missing, which silently disabled retention entirely and
    // left support_monthly_aggregates permanently empty — the whole of
    // ARCHITECTURE.md §8.51 — with nothing anywhere saying so.
    // Tests\Modules\SupportDashboard\ModuleSchedulingTest now fails if this
    // list ever drifts from module.json's `scheduled_tasks` again.
    foreach ([
        // Rate-limit rows are written on every accepted report and only ever
        // read for the last hour — without this the table grows forever.
        \Modules\SupportDashboard\Task\PurgeRateLimitsHandler::TASK_KEY =>
            \Modules\SupportDashboard\Task\PurgeRateLimitsHandler::REFERENCE,
        // Retention (§8.50): past support_retention_months with no report,
        // the whole record goes — id, URL, payload and credential hash.
        \Modules\SupportDashboard\Task\PurgeInstallationsHandler::TASK_KEY =>
            \Modules\SupportDashboard\Task\PurgeInstallationsHandler::REFERENCE,
        // Monthly history (§8.51): closes every calendar month that ended.
        \Modules\SupportDashboard\Task\FinalizeMonthlyAggregateHandler::TASK_KEY =>
            \Modules\SupportDashboard\Task\FinalizeMonthlyAggregateHandler::REFERENCE,
        // Ticket retention (roadmap IT-28): the diagnostic archives, then
        // the tickets themselves, then the analyses that summarise them.
        \Modules\SupportDashboard\Task\PurgeTicketsHandler::TASK_KEY =>
            \Modules\SupportDashboard\Task\PurgeTicketsHandler::REFERENCE,
    ] as $supportTaskKey => $supportTaskReference) {
        $schedulerService->seed('support_dashboard', $supportTaskKey, $supportTaskReference, new DateTimeImmutable());
    }
}

if ($isEnabled('test_tools')) {
    \Core\Debug\RequestTimeline::mark('module_test_tools');
    // The mail sandbox (ARCHITECTURE.md §8.63). Its transport was already
    // decided far above, next to MailService — this half only wires the
    // pages that show what was captured.
    $testToolsSandboxService = new \Modules\TestTools\Service\MailSandboxService(
        new \Modules\TestTools\Repository\CapturedEmailRepository($pdo, $encryptionService),
        $settingService,
        $encryptedFileStorageService,
        $journalService,
        // The allowed recipients (issue #1702): edited here, read by the
        // capture transport on every message it handles.
        new \Modules\TestTools\Repository\AllowedRecipientRepository($pdo, $encryptionService)
    );

    $frontController->registerController(
        \Modules\TestTools\Controller\TestToolsController::class,
        new \Modules\TestTools\Controller\TestToolsController(
            $twig,
            new \Modules\TestTools\Telephony\SimulatedTelephony($settingService, $journalService)
        )
    );

    $frontController->registerController(
        \Modules\TestTools\Controller\MailSandboxController::class,
        new \Modules\TestTools\Controller\MailSandboxController($twig, $testToolsSandboxService)
    );

    // The retention task's FIRST occurrence has to be seeded here.
    // Declaring a handler in module.json only teaches SchedulerRunner how
    // to run the task; it never queues one, and a self-rescheduling task
    // that is never queued reschedules itself never — exactly the mistake
    // ARCHITECTURE.md §8.49 records for support_dashboard, where two of
    // three tasks had consequently never run once on any receiver.
    // Tests\Modules\TestTools\ModuleSchedulingTest fails if this list
    // ever drifts from module.json's `scheduled_tasks`.
    foreach ([
        // Retention (§8.63): past mail_capture_retention messages, the
        // oldest go — rows and encrypted files together.
        \Modules\TestTools\Task\PurgeCapturedEmailsHandler::TASK_KEY =>
            \Modules\TestTools\Task\PurgeCapturedEmailsHandler::REFERENCE,
    ] as $testToolsTaskKey => $testToolsTaskReference) {
        $schedulerService->seed('test_tools', $testToolsTaskKey, $testToolsTaskReference, new DateTimeImmutable());
    }
}

// The data migration's « Endroits de camp » import writes through this
// (ARCHITECTURE.md §7.5); null while camps is off.
$campsPlaceImportWriterForOthers = null;
if ($isEnabled('camps')) {
    // A merge brings who booked and who reviewed a camp along (issue #1462).
    $registerMemberMergeListener(new \Modules\Camps\Service\CampMergeListener(
        new \Core\Member\Duplicate\MergeRowRepository($pdo),
        $journalService
    ));
    \Core\Debug\RequestTimeline::mark('module_camps');
    $campsPlaceRepo = new \Modules\Camps\Repository\PlaceRepository($pdo, $encryptionService);
    $campsCampRepo = new \Modules\Camps\Repository\CampRepository($pdo, $encryptionService);
    $campsContactRepo = new \Modules\Camps\Repository\ContactRepository($pdo, $encryptionService);
    $campsLinkRepo = new \Modules\Camps\Repository\LinkRepository($pdo);
    $campsDocumentRepo = new \Modules\Camps\Repository\DocumentRepository($pdo);
    $campsReviewRepo = new \Modules\Camps\Repository\ReviewRepository($pdo);
    $campsProposalRepo = new \Modules\Camps\Repository\FieldProposalRepository($pdo, $encryptionService);

    // Which stays a member's sections went on, for the admin member
    // page's « parcours » (ARCHITECTURE.md §7.4). Nothing records a
    // camp's participants one by one, so this crosses core's
    // member_section_periods with this module's camp_camp_sections —
    // see the service's own docblock for what that infers and what it
    // does not claim.
    $moduleHooks->register(
        \Core\Module\MemberCampStayProvider::class,
        new \Modules\Camps\Service\MemberCampStayService(
            $campsCampRepo,
            $campsPlaceRepo,
            $sectionMembershipRepository,
            $sectionService,
            $scoutYearService
        )
    );

    $campsSectionDescriber = new \Modules\Camps\Service\SectionDescriber($sectionService);
    $campsPlaceService = new \Modules\Camps\Service\PlaceService($campsPlaceRepo, $auditService);
    $campsCampService = new \Modules\Camps\Service\CampService($campsCampRepo, $auditService, $campsPlaceRepo);
    // No contact may carry one of the unit's own addresses (issue #1519):
    // the same rule, and the same class, as a renter's other addresses.
    $campsUnitAddresses = new \Core\Mail\UnitAddresses(
        $settingService,
        static fn(): array => $inboundMailForOthers?->probeAddressesFor(
            \Modules\Camps\Mail\CampsMessageConsumer::CONSUMER_ID
        ) ?? []
    );
    $campsContactService = new \Modules\Camps\Service\ContactService(
        $campsContactRepo,
        $auditService,
        $journalService,
        $campsUnitAddresses
    );
    $campsDocumentService = new \Modules\Camps\Service\DocumentService(
        $campsDocumentRepo,
        $attachedFileRemover,
        $uploadHandler,
        $auditService
    );

    // Link previews are core's (issue #840) and always there. Photos are
    // an OPTIONAL gallery capability, nullable and degrading silently
    // (ARCHITECTURE.md §7.4): a module whose subject is camp sites must
    // not become unusable because the gallery is switched off — without it
    // the photos section is absent, and nothing else changes.
    $campsLinkService = new \Modules\Camps\Service\LinkService(
        $campsLinkRepo,
        $auditService,
        $linkPreviewService,
        $uploadHandler
    );
    $campsAlbumService = new \Modules\Camps\Service\CampAlbumService(
        $auditService,
        $galleryDelegatedAlbumManager ?? null,
        $journalService
    );
    // And the name gallery's storage-administration page shows for that
    // same album — "Grand camp — Ferme de la Hulotte — 12–19 juillet 2028"
    // rather than "camp_camp #10" (issue #749). Read-only and separate on
    // purpose, exactly like the groups describer further down: naming an
    // album for an administrator is not the same permission as opening it.
    $galleryDelegatedAlbumDescribers[] = new \Modules\Camps\Service\CampDelegatedAlbumDescriber(
        $campsCampRepo,
        $campsPlaceRepo
    );
    $campsReviewService = new \Modules\Camps\Service\ReviewService($campsReviewRepo, $auditService, $campsPlaceRepo);
    $campsSummaryService = new \Modules\Camps\Service\PlaceSummaryService(
        $campsPlaceRepo,
        $campsCampRepo,
        $campsReviewRepo,
        $editableContentService,
        $campsSectionDescriber,
        $llmConnectorForOthers ?? null
    );
    $campsArchiveService = new \Modules\Camps\Service\PlaceArchiveService(
        $campsPlaceRepo,
        $campsCampRepo,
        $auditService
    );
    $campsMergeService = new \Modules\Camps\Service\MergeService(
        $campsPlaceRepo,
        $campsCampRepo,
        $campsContactRepo,
        $campsLinkRepo,
        $campsDocumentRepo,
        $campsReviewRepo,
        $editableContentService,
        $auditService,
        $campsAlbumService,
        // The PDO a merge's transaction runs on, and the mail that has to
        // follow a merged stay to its new reference.
        $pdo,
        $inboundMailForOthers
    );

    // Duplicate detection: the AI half is an optional dependency on
    // llm_connector and degrades to the textual comparison alone
    // (ARCHITECTURE.md §7.4). The model only ever SUGGESTS — a human
    // accepts or refuses, and nothing here can merge on its own.
    $campsDuplicateDetector = new \Modules\Camps\Service\DuplicatePlaceDetector(
        $campsPlaceRepo,
        $llmConnectorForOthers ?? null
    );

    // Places taken over from another site by the data migration module:
    // created with no side effect, archived places compared too, and the
    // model never asked (askAi: false inside, whatever this detector holds).
    $campsPlaceImportWriterForOthers = new \Modules\Camps\Service\PlaceImportWriter(
        $campsPlaceRepo,
        $campsPlaceService,
        $campsDuplicateDetector,
        $auditService
    );

    // The DAILY tasks re-arm themselves to a fixed hour, so each
    // needs seeding exactly once — on the first page load after the module
    // is enabled. seed() rather than scheduled blindly, or every request
    // would queue another copy; and seed() rather than rearm(), whose
    // guard sees `pending` only and therefore finds nothing while the
    // chain's own row is `processing` (ARCHITECTURE.md §8.5).
    foreach ([
        [\Modules\Camps\Task\ReviewReminderHandler::TASK_KEY, \Modules\Camps\Task\ReviewReminderHandler::REFERENCE,
            'tomorrow 06:00'],
        [\Modules\Camps\Task\RefreshPlaceSummariesHandler::TASK_KEY,
            \Modules\Camps\Task\RefreshPlaceSummariesHandler::REFERENCE, 'tomorrow 05:00'],
    ] as [$campsTaskKey, $campsTaskReference, $campsTaskWhen]) {
        $schedulerService->seed('camps', $campsTaskKey, $campsTaskReference, $campsTaskWhen);
    }

    // Geocoding is the one that is NOT periodic, and seeding it like the
    // three above is what made it spin: GeocodePlacesHandler geocodes one
    // place and re-arms itself only while more are pending, so as soon as
    // the queue empties there is no pending occurrence left — and an
    // unconditional rearm() here queued another one, a minute later, for
    // ever. On the real site that was 277 runs in ten hours, each finding
    // nothing to do in two milliseconds, and a third of the event journal.
    //
    // So the condition is the work itself. countPendingGeocoding() replaces
    // the find() the guard would have done anyway, and on the ordinary
    // page load — nothing to geocode — this is where the chain stops
    // instead of restarting. The arming below is seed() and not rearm()
    // for the reason §8.5 gives: one place left to geocode and a pass
    // already `processing` it is a live chain, not an absent one.
    //
    // One-time reprise (issue #1491), BEFORE that guard so the requeued
    // places are seeded on the same page load: until then a geocoding
    // service that did not answer was stamped exactly like an address it
    // does not know, so a place marked during an outage was never tried
    // again. The two cannot be told apart afterwards, so every automatic
    // place without a point is requeued once — an unknown address costs
    // one more request at the task's pace. Same shape as
    // member_section_periods_backfilled.
    if ($settingService->get('camps_unplaced_places_requeued') !== '1') {
        $settingService->register(
            'camps_unplaced_places_requeued',
            '0',
            'boolean',
            'Lieux de camp sans coordonnées remis en file',
            'Indique si les lieux de camp marqués « adresse non reconnue » avant la distinction entre adresse '
                . 'inconnue et service indisponible ont été remis une fois dans la file de géocodage.',
            null,
            null,
            null,
            false,
            999
        );

        $campsPlaceRepo->requeuePlacesWithoutPoint();

        $settingRepo->updateValue(null, 'camps_unplaced_places_requeued', '1');
        $settingService->clearCache();
    }
    if ($campsPlaceRepo->countPendingGeocoding() > 0) {
        $schedulerService->seed(
            'camps',
            \Modules\Camps\Task\GeocodePlacesHandler::TASK_KEY,
            \Modules\Camps\Task\GeocodePlacesHandler::REFERENCE,
            '+1 minute'
        );
    }

    // The summary refresher is auto-resolved from the manifest like any
    // other task; it reaches llm_connector through
    // TaskContext::getOptional() at run time (the capability is
    // registered in public/scheduler-bootstrap.php, identically for both
    // entry points).

    // BOTH file gates, because they guard different routes and a module
    // registering only one leaves its files reachable through the other:
    // FileOwnershipChecker gates /files/{id} (documents, link preview
    // images), DelegatedAlbumAccessChecker gates /gallery/media/{id}
    // (the photos). They must agree, and here they do — every chief of
    // the unit sees every stay.
    $fileOwnershipCheckers[] = new \Modules\Camps\Service\CampFileOwnershipChecker();

    // Read back at the very end of this file, when the response exists.
    // The provider is the core's (Core\Geo\MapTiles); what this module
    // decides is only that its pages draw a map.
    $mapTileOrigin = \Core\Geo\MapTiles::ORIGIN;

    // Inbound mail. The mail-reading services below serve the WEB
    // controllers (« Créer un camp depuis ce message », field
    // completion); the module's MessageConsumer itself is built inside
    // the sync handler's lazy factory in public/scheduler-bootstrap.php,
    // where its last-in-registration-order rule is enforced once.
    $campsMessageReader = new \Modules\Camps\Mail\MessageReader();
    $campsFieldCompletion = new \Modules\Camps\Mail\MailFieldCompletionService(
        $campsCampRepo,
        $campsProposalRepo,
        $auditService,
        $campsMessageReader
    );
    // `camps_auto_create_from_mail`: the SAME reading behind the automatic
    // stay and behind « Créer un camp depuis ce message », so the two can
    // never disagree about what a message says. The connector is optional
    // (ARCHITECTURE.md §7.5) and decides one thing only: with it, a NEW
    // place may be named from the message body; without it, a message can
    // still join a place already known, and nothing else is ever created.
    $campsStayFromMail = new \Modules\Camps\Mail\StayFromMailService(
        $campsCampRepo,
        $campsCampService,
        $campsPlaceService,
        $campsDuplicateDetector,
        $campsMessageReader,
        $settingService,
        $llmConnectorForOthers ?? null,
        // A booking arrives as a PDF contract with a one-word covering
        // note: everything worth reading is in the attachment, which is
        // the one place this module did not look. The connector is the
        // last resort only — a scanned contract, transcribed at the OCR
        // tier — and a text layer never costs a call.
        new \Core\Mail\AttachmentTextReader(
            $storedFileReader,
            new \Core\File\PdfTextExtractor($journalService),
            $llmConnectorForOthers ?? null,
            // Drawn under a time limit (issue #1901).
            new \Core\File\PdfRasterizer($journalService)
        ),
        // Why no stay came out of a message. On the web path it only ever
        // fires through « Créer un camp depuis ce message », which is a
        // person asking — and a person asking deserves the same answer in
        // the journal as the hourly task.
        $journalService
    );
    // Who may open an attachment of a message attached to a stay (§8.58),
    // and what happens when a chief files one under a stay by hand. A
    // factory, like rental's: nothing is built unless somebody asks.
    //
    // **It is built with the document service and the field completion,
    // and that is the whole point.** It used to be built with neither —
    // read-only, on the reasoning that this registry only ever answers
    // « may this person download that file ». But `attach()` calls
    // `onLinked()` through this same registry, and `onLinked()` is where
    // Camps turns a message's attachments into a stay's documents. A
    // consumer without a document service answered that callback by doing
    // nothing, silently: « Créer un camp depuis ce message » made the stay
    // and left the contract behind in the mailbox.
    //
    // Registered here rather than beside the other file checkers above
    // because the closure captures by value: the field completion service
    // does not exist yet up there.
    //
    // **And it is built with the gateway and the reading services too.**
    // It used to receive `null` for both, on the reasoning that the web
    // never analyses anything — but « Relancer l'analyse » on
    // /chefs/camps/courrier runs this very consumer
    // (`InboundMailService::reanalyzeUnlinked()`), and a consumer without
    // the gateway cannot look a thread up while one without
    // `StayFromMailService` reads no attachment. The button was therefore
    // strictly weaker than the hourly task and said so nowhere: it could
    // only ever re-check the sender's address, which is the one signal
    // that had already failed on arrival. Same failure shape as the
    // document service above, one screen further along.
    if (isset($inboundReadConsumers)) {
        $inboundReadConsumers->registerFactory(
            \Modules\Camps\Mail\CampsMessageConsumer::CONSUMER_ID,
            static fn(): \Modules\InboundMail\Api\MessageConsumerInterface =>
                new \Modules\Camps\Mail\CampsMessageConsumer(
                    $campsCampRepo,
                    $pdo,
                    $encryptionService,
                    $inboundMailForOthers,
                    $campsDocumentService,
                    $campsFieldCompletion,
                    $campsStayFromMail,
                    // Recognising a stay the unit already booked: no
                    // setting, no model, no writes — see
                    // Modules\Camps\Mail\ExistingStayMatcher.
                    new \Modules\Camps\Mail\ExistingStayMatcher(
                        $campsCampRepo,
                        $campsMessageReader,
                        $journalService
                    ),
                    // « Rattacher à… » on the chief's screen: the same
                    // search the camps mail screen's picker uses
                    // (Api\ReferenceDirectory).
                    new \Modules\Camps\Service\StaySearchService($campsCampRepo),
                    // The model as a last resort between two stays — it
                    // orders the propositions and never associates.
                    new \Modules\Camps\Mail\StayChoiceByModel($llmConnectorForOthers ?? null),
                    // The stay's chiefs learn of a proposition, or of a
                    // stay created from a message, from a notification.
                    new \Modules\Camps\Mail\CampsMailNotifier(
                        $notificationService,
                        new \Modules\Camps\Service\ReviewNotificationService(
                            $campsCampRepo,
                            $sectionService,
                            $userAccountRepo,
                            $encryptionService,
                            $pdo,
                            $notificationService
                        )
                    ),
                    $campsUnitAddresses
                )
        );
    }

    // Propositions waiting and stays « à confirmer », on the attention
    // page (§8.79). Without inbound_mail only the second point exists.
    $attentionProviders[] = new \Modules\Camps\Service\CampsAttentionProvider(
        $campsCampRepo,
        $inboundMailForOthers ?? null
    );

    $frontController->registerController(
        \Modules\Camps\Controller\CampsMailController::class,
        new \Modules\Camps\Controller\CampsMailController(
            $twig,
            $campsCampRepo,
            $inboundMailForOthers ?? null,
            $campsProposalRepo,
            $campsFieldCompletion,
            // « Rattacher à »: a search rather than a list of the unit's
            // whole history.
            new \Modules\Camps\Service\StaySearchService($campsCampRepo),
            // And the first suggestion, before anything is typed: the stay
            // whose dates the message itself announces.
            new \Modules\Camps\Mail\ExistingStayMatcher($campsCampRepo, $campsMessageReader)
        )
    );
    $galleryDelegatedAlbumAccessCheckers[] = new \Modules\Camps\Service\CampAlbumAccessChecker();

    // Who may read a camp's or a place's change history (Core\Audit,
    // ARCHITECTURE.md §8.66). Both routes carrying the timeline are
    // role_min chief and every chief sees every camp of their own unit —
    // there is no per-place visibility in this module — so the checker
    // adds the one thing the role cannot answer: whether the entity
    // exists at all. Without these two lines the timeline would simply
    // not load, which is the intended direction of that failure.
    $auditAccessResolver->register(
        \Modules\Camps\Service\PlaceService::ENTITY_TYPE,
        static fn(int $id): bool => $campsPlaceRepo->findById($id) !== null
    );
    $auditAccessResolver->register(
        \Modules\Camps\Service\CampService::ENTITY_TYPE,
        static fn(int $id): bool => $campsCampRepo->findById($id) !== null
    );

    $frontController->registerController(
        \Modules\Camps\Controller\CampsChiefController::class,
        new \Modules\Camps\Controller\CampsChiefController(
            $twig,
            $campsPlaceRepo,
            $campsCampRepo,
            $campsPlaceService,
            $campsCampService,
            $campsSectionDescriber,
            $sectionService,
            $editableContentService,
            $auditService,
            $settingService,
            $campsContactRepo,
            $campsLinkRepo,
            $campsDocumentRepo,
            $campsAlbumService,
            $campsReviewRepo,
            $campsReviewService,
            $campsDuplicateDetector,
            $campsArchiveService,
            $inboundMailForOthers ?? null,
            $campsProposalRepo,
            $campsSummaryService,
            // Only to suggest this year's staff in « Réservation faite par »
            // — the field stays free text when the resolver is absent.
            $scoutYearResolver,
            // And to pre-fill the form from an unsorted message.
            $campsStayFromMail
        )
    );
    $frontController->registerController(
        \Modules\Camps\Controller\CampsAttachmentController::class,
        new \Modules\Camps\Controller\CampsAttachmentController(
            $twig,
            $campsCampRepo,
            $campsPlaceRepo,
            $campsContactRepo,
            $campsLinkRepo,
            $campsDocumentRepo,
            $campsContactService,
            $campsLinkService,
            $campsDocumentService,
            $campsAlbumService,
            $campsReviewService,
            $campsReviewRepo
        )
    );
    $frontController->registerController(
        \Modules\Camps\Controller\CampsMergeController::class,
        new \Modules\Camps\Controller\CampsMergeController(
            $twig,
            $campsPlaceRepo,
            $campsCampRepo,
            $campsMergeService,
            $campsArchiveService
        )
    );
    $frontController->registerController(
        \Modules\Camps\Controller\CampsConfigController::class,
        new \Modules\Camps\Controller\CampsConfigController($twig, $settingService)
    );
    // The place forms' address lookup for the core's point picker (#1353),
    // under the module's own geocoding switch: off means the form never
    // asks, exactly as the background task never does.
    $frontController->registerController(
        \Modules\Camps\Controller\CampsAddressController::class,
        new \Modules\Camps\Controller\CampsAddressController(
            $twig,
            (string) $settingService->get('camps_geocoding_enabled', 'camps', '1') === '1'
                ? new \Core\Geo\AddressLocator(
                    $pdo,
                    new \Core\Geo\GeocodingService((string) ($settingService->get('base_url') ?? ''))
                )
                : null
        )
    );
}

// Covoiturage (docs/chantiers/covoiturage.md, ARCHITECTURE.md §8.120): the
// carpools, the offers of seats and the requests on them. The calendar is
// an optional capability (§7.5) — without it a carpool links no event and
// carries a section instead, exactly the case D3 describes.
if ($isEnabled('covoiturage')) {
    \Core\Debug\RequestTimeline::mark('module_covoiturage');
    $covoiturageCarpoolRepo = new \Modules\Covoiturage\Repository\CarpoolRepository($pdo);
    // A calendar is not emptied while one of its events has a carpool still
    // to come (issue #2112).
    $calendarEmptyingRegistry?->registerGuard(
        new \Modules\Covoiturage\Service\CarpoolCalendarEmptyingGuard($covoiturageCarpoolRepo)
    );
    $covoiturageOfferRepo = new \Modules\Covoiturage\Repository\OfferRepository($pdo, $encryptionService);
    $covoiturageRequestRepo = new \Modules\Covoiturage\Repository\SeatRequestRepository($pdo, $encryptionService);
    // Who each carpool is for (#1893): the events' « Mes évènements »,
    // through the calendar's contract — null with calendar off, which
    // closes every carpool linked to an event to all but its managers and
    // participants rather than opening it.
    $covoiturageAudience = new \Modules\Covoiturage\Service\CarpoolAudience($calendarEventAudienceForOthers ?? null);
    $covoiturageBoard = new \Modules\Covoiturage\Service\CarpoolBoard(
        $covoiturageCarpoolRepo,
        $covoiturageOfferRepo,
        $covoiturageRequestRepo,
        $settingService,
        $sectionService,
        $memberService,
        $userAccountRepo,
        $covoiturageAudience
    );
    $covoiturageViewers = new \Modules\Covoiturage\Service\CarpoolViewerResolver(
        $scoutYearResolver,
        $sectionStaffAuthorizationService
    );

    $frontController->registerController(
        \Modules\Covoiturage\Controller\CarpoolController::class,
        new \Modules\Covoiturage\Controller\CarpoolController(
            $twig,
            $covoiturageCarpoolRepo,
            $covoiturageOfferRepo,
            $covoiturageRequestRepo,
            $covoiturageBoard,
            new \Modules\Covoiturage\Service\OfferService(
                $covoiturageOfferRepo,
                $covoiturageRequestRepo,
                $pdo,
                // The eight notifications, each to its one party; the
                // staff gets none on account of its role (D11).
                new \Modules\Covoiturage\Service\CarpoolNotifier($notificationService),
                new \Core\Security\AccountActionLog($pdo),
                $journalService
            ),
            $covoiturageViewers,
            // The suggested departure (#703): the events' hours through the
            // calendar's contract, and the route from the meeting point —
            // under the same switch as the geocoding, since it starts with
            // a lookup. Off, the 30-minute rule applies.
            (string) $settingService->get('covoiturage_geocoding_enabled', 'covoiturage', '1') === '1'
                ? new \Modules\Covoiturage\Service\DeparturePlanner(
                    $calendarServiceForOthers,
                    new \Core\Geo\AddressLocator(
                        $pdo,
                        new \Core\Geo\GeocodingService((string) ($settingService->get('base_url') ?? ''))
                    ),
                    new \Core\Geo\RoutingService((string) ($settingService->get('base_url') ?? '')),
                    new \Core\Geo\GeocodingThrottle($pdo, null, null, \Core\Geo\GeocodingThrottle::ROUTING_LOCK_NAME),
                    new \Modules\Covoiturage\Service\TravelLookupBudget(
                        $pdo,
                        new \Core\Security\HumanCheck\HumanCheckRateLimitRepository($pdo),
                        $encryptionService
                    )
                )
                : new \Modules\Covoiturage\Service\DeparturePlanner($calendarServiceForOthers),
            (string) ($settingService->get(\Core\Config\UnitAddresses::PREMISES_ADDRESS) ?? '')
        )
    );
    $frontController->registerController(
        \Modules\Covoiturage\Controller\CarpoolOrganizerController::class,
        new \Modules\Covoiturage\Controller\CarpoolOrganizerController(
            $twig,
            $covoiturageCarpoolRepo,
            new \Modules\Covoiturage\Service\CarpoolService(
                $covoiturageCarpoolRepo,
                $covoiturageOfferRepo,
                $sectionService,
                $memberService,
                $calendarServiceForOthers,
                $covoiturageAudience,
                // « Mettre à jour la localisation des évènements » (#1894):
                // through the calendar's own edit, with the organiser's own
                // calendar rights. Null with calendar off.
                $calendarEventLocationWriterForOthers ?? null
            ),
            $covoiturageBoard,
            $sectionService,
            $covoiturageViewers,
            // The map's live address lookup (#642), under the same switch
            // as the background geocoding: off means neither ever asks.
            (string) $settingService->get('covoiturage_geocoding_enabled', 'covoiturage', '1') === '1'
                ? new \Core\Geo\AddressLocator(
                    $pdo,
                    new \Core\Geo\GeocodingService((string) ($settingService->get('base_url') ?? ''))
                )
                : null
        )
    );

    // The retention purge (D9): daily, re-armed by the handler itself;
    // seed() rather than rearm() for the reason §8.5 gives.
    $schedulerService->seed(
        'covoiturage',
        \Modules\Covoiturage\Task\PurgeCarpoolsHandler::TASK_KEY,
        \Modules\Covoiturage\Task\PurgeCarpoolsHandler::REFERENCE,
        'tomorrow 03:40'
    );
    // Geocoding is NOT periodic: seeded only while a carpool is waiting,
    // exactly like camps' (GeocodeSeedWiringTest explains the spin the
    // unconditional version caused).
    if ($covoiturageCarpoolRepo->countPendingGeocoding() > 0) {
        $schedulerService->seed(
            'covoiturage',
            \Modules\Covoiturage\Task\GeocodeCarpoolsHandler::TASK_KEY,
            \Modules\Covoiturage\Task\GeocodeCarpoolsHandler::REFERENCE,
            '+1 minute'
        );
    }

    // The reminder to a driver whose request is waiting — daily, re-armed
    // by the handler.
    $schedulerService->seed(
        'covoiturage',
        \Modules\Covoiturage\Task\RemindPendingRequestsHandler::TASK_KEY,
        \Modules\Covoiturage\Task\RemindPendingRequestsHandler::REFERENCE,
        'today 18:00'
    );

    // The agenda line under every linked event (IT-05), in the personal
    // feed only — the registry is read by nothing else (§7.6). Null when
    // calendar is off: then there is no agenda to write in.
    $calendarDescriptionEnrichers?->register(new \Modules\Covoiturage\Service\CarpoolAgendaEnricher(
        $covoiturageCarpoolRepo,
        $covoiturageOfferRepo,
        $covoiturageRequestRepo,
        $userAccountRepo,
        (string) ($settingService->get('base_url') ?? '')
    ));

    // A carpool to come that its families no longer see — events of mixed
    // levels or lost (#1893): the Staff d'U is told here, its organisers on
    // their own page.
    $attentionProviders[] = new \Modules\Covoiturage\Service\CarpoolAttentionProvider(
        $covoiturageCarpoolRepo,
        $covoiturageAudience
    );

    // The organiser's form draws a map: the CSP has to let the tiles in.
    $mapTileOrigin = \Core\Geo\MapTiles::ORIGIN;
}

// Social networks (ARCHITECTURE.md §8.122): the unit's own Facebook Page
// and Instagram account, its discussion groups, and the one composer they
// are all published from. The Api is consumed by the gallery's album form
// and the news editor, which ask it whether to offer « Partager » — null
// when the module is disabled, per §7.5.
$socialSharingForOthers = null;
if ($isEnabled('social')) {
    \Core\Debug\RequestTimeline::mark('module_social');
    $socialConnectionRepo = new \Modules\Social\Repository\ConnectionRepository($pdo, $encryptionService);

    // A Facebook or Instagram connection that expired or was refused, on
    // the attention page only while the module is on (#718 § C point 3).
    $attentionProviders[] = new \Modules\Social\Service\SocialAttentionProvider($socialConnectionRepo);

    // The card the browser posts at « Publier » is kept as a plain
    // `files` row (issue #706, IT-02), and this is what keeps it out of
    // `/files/{id}`: it refuses every reader, because the only reader is
    // ShareSourceResolver::frozenCard(), which reads the bytes directly.
    // Registered here, in $fileOwnershipCheckers above, before the guard
    // is built — and registered in the same change that first stores
    // such a row, so a card can never exist ahead of the rule that
    // guards it.
    $fileOwnershipCheckers[] = new \Modules\Social\File\PostedCardOwnershipChecker();

    $frontController->registerController(
        \Modules\Social\Controller\ConfigController::class,
        new \Modules\Social\Controller\ConfigController(
            $twig,
            $socialConnectionRepo,
            new \Modules\Social\Service\ConnectionService($socialConnectionRepo, $journalService),
            $settingService
        )
    );

    // The composed images Meta fetches (§8.122): the ephemeral public
    // route — an hour, no cache, for Instagram — and the daily purge of
    // the expired ones. The durable one is the public page below.
    $socialCardService = new \Modules\Social\Card\CardService(
        new \Modules\Social\Repository\CardRepository($pdo),
        new \Modules\Social\Card\CardRenderer(),
        $settingService,
        $journalService,
        $storagePath . '/' . \Modules\Social\Card\CardService::DIRECTORY
    );
    $frontController->registerController(
        \Modules\Social\Controller\CardController::class,
        new \Modules\Social\Controller\CardController($twig, $socialCardService)
    );

    // Sharing an album or an article (§8.122): through the gallery's and
    // the news module's Api, both optional — null when either is off.
    $socialPublicationRepo = new \Modules\Social\Repository\PublicationRepository($pdo);
    $socialCommunicationRepo = new \Modules\Social\Repository\CommunicationRepository($pdo);
    // The public page of a communication (issue #706, IT-04): where an
    // album's Facebook post points, since the album itself stays
    // « Membres connectés » and a crawler signs in nowhere. Built before
    // the publishing service because that is what asks for a page — and
    // asking is what creates one.
    $socialPublicPages = new \Modules\Social\Service\PublicPageService(
        $socialCommunicationRepo,
        $settingService,
        $journalService
    );
    $socialPublishing = new \Modules\Social\Service\PublishingService(
        $socialConnectionRepo,
        $socialPublicationRepo,
        $socialCardService,
        $settingService,
        $journalService,
        $socialPublicPages
    );
    $frontController->registerController(
        \Modules\Social\Controller\PublicPageController::class,
        new \Modules\Social\Controller\PublicPageController(
            $twig,
            $socialPublicPages,
            $socialPublicationRepo,
            $storedFileReader,
            // One content-free question each — « is the source still
            // there, and where is its page » — to decide the « Voir sur
            // le site » button. Null with either module off (§7.5), and
            // then there is no button.
            $galleryShareSourceForOthers,
            $newsShareSourceForOthers
        )
    );
    // The discussion groups as a destination, or null with the groups
    // module off: one instance, shared by what offers the destinations and
    // by the Api that answers « is there anywhere to publish ».
    $socialGroupPublishing = $groupsPublisherForOthers === null
        ? null
        : new \Modules\Social\Service\GroupPublishingService(
            $groupsPublisherForOthers,
            $socialPublicationRepo,
            $journalService,
            // The card a group receives, from issue #706, IT-02: the same
            // composition every other destination gets, at the strength
            // the chief chose. Before it, a group got the photo raw.
            $socialCardService
        );
    $socialDestinationStates = new \Modules\Social\Service\DestinationStates(
        $socialPublishing,
        $socialPublicationRepo,
        $socialConnectionRepo,
        $settingService,
        $socialGroupPublishing
    );
    // The Api the gallery and the news module ask « is there anywhere to
    // publish »: the unit's Meta accounts, AND this person's discussion
    // groups, so a unit with no Meta account still gets a « Partager »
    // button (IT-01). Built here rather than above because the groups
    // destination is what it needs.
    $socialSharingForOthers = new \Modules\Social\Service\SocialSharingService(
        $socialConnectionRepo,
        $socialGroupPublishing
    );
    $socialShareSources = new \Modules\Social\Service\ShareSourceResolver(
        $settingService,
        $storedFileReader,
        $galleryShareSourceForOthers,
        $newsShareSourceForOthers,
        $socialCommunicationRepo,
        $galleryPhotoPickerForOthers,
        $linkedMemberIds
    );
    // « Médias sociaux »: the one composer everything is published
    // through, and the history of everything that left (§8.122). The two
    // dedicated share pages it replaces are gone
    // (docs/chantiers/CHANTIER-medias-sociaux.md, IT-01).
    $frontController->registerController(
        \Modules\Social\Controller\CommunicationController::class,
        new \Modules\Social\Controller\CommunicationController(
            $twig,
            $socialCommunicationRepo,
            $socialShareSources,
            $socialDestinationStates,
            $socialPublicationRepo,
            $socialConnectionRepo,
            $socialCardService,
            $uploadHandler,
            // Where the card the browser posts at « Publier » is kept,
            // byte for byte (issue #706, IT-02) — not through
            // $uploadHandler, which would re-encode it.
            $encryptedFileStorageService,
            $userAccountRepo,
            // Where « Partager » and « Copier le lien » on the history
            // get their address (issue #706, IT-05) — the same instance
            // the publishing service asks, so one page per
            // communication whichever path creates it.
            $socialPublicPages,
            // What a SOURCE has already been through (issue #706, IT-05)
            // — read across every communication sharing it, since the
            // same album with a different message is a new one.
            new \Modules\Social\Service\ShareHistory(
                $socialCommunicationRepo,
                $socialPublicationRepo,
                $userAccountRepo
            ),
            // A share made by hand is journalled like every other
            // publication of this module (issue #706, IT-05): it freezes
            // the communication for good and hands its public page over,
            // and `SECURITY.md` § 6 carves nothing out for it.
            $journalService,
            $galleryPhotoPickerForOthers,
            $linkedMemberIds
        )
    );
    // « Partager » on an album and in an article's editor (§7.6). The
    // viewer travels with the provider: actionsFor() is handed an id and
    // nothing else, by design, and whether there is anywhere to publish
    // depends on the person.
    $socialShareViewer = new \Modules\Social\Service\ShareViewer(
        \Core\Security\AuthSession::getEmail(),
        \Core\Security\AuthSession::getRole(),
        \Core\Security\AuthSession::getUserAccountId()
    );
    $galleryAlbumActions?->register(
        new \Modules\Social\Service\AlbumShareAction($socialSharingForOthers, $socialShareViewer)
    );
    $newsArticleActions?->register(
        new \Modules\Social\Service\ArticleShareAction($socialSharingForOthers, $socialShareViewer)
    );
    $schedulerService->seed(
        'social',
        \Modules\Social\Task\PurgeCardsHandler::TASK_KEY,
        \Modules\Social\Task\PurgeCardsHandler::REFERENCE,
        'tomorrow 04:35'
    );

    // Meta is declared on the RGPD page while an account is connected,
    // and only then (§7.4).
    $rgpdContentService->addSubProcessorProvider(
        new \Modules\Social\Service\SocialSubProcessorService($socialConnectionRepo)
    );

    // Daily: renew the Instagram token, check both connections; re-armed
    // by the handler, seeded here for the reason §8.5 gives.
    $schedulerService->seed(
        'social',
        \Modules\Social\Task\CheckConnectionsHandler::TASK_KEY,
        \Modules\Social\Task\CheckConnectionsHandler::REFERENCE,
        'tomorrow 04:20'
    );
}

if ($isEnabled('retro')) {
    \Core\Debug\RequestTimeline::mark('module_retro');
    $retroBoardRepo = new \Modules\Retro\Repository\BoardRepository($pdo, $encryptionService);
    $retroCommentRepo = new \Modules\Retro\Repository\CommentRepository($pdo, $encryptionService);
    $retroVoteRepo = new \Modules\Retro\Repository\VoteRepository($pdo);
    $retroRateLimitRepo = new \Modules\Retro\Repository\RateLimitRepository($pdo);

    $retroRateLimitService = new \Modules\Retro\Service\RateLimitService($retroRateLimitRepo, $encryptionService);
    $retroVoteService = new \Modules\Retro\Service\VoteService($retroVoteRepo, $retroCommentRepo, $encryptionService);
    // Optional dependency on the llm_connector module (ARCHITECTURE.md
    // §7.5), same reused instance as RGPD content generation above — the
    // moderation check and AI-shorten button simply degrade to unavailable.
    $retroModerationService = new \Modules\Retro\Service\ModerationService($llmConnectorForOthers);
    $retroSummaryService = new \Modules\Retro\Service\SummaryService($llmConnectorForOthers);
    $retroCommentService = new \Modules\Retro\Service\CommentService(
        $retroCommentRepo,
        $retroModerationService,
        $retroRateLimitService
    );
    $retroBoardService = new \Modules\Retro\Service\BoardService(
        $retroBoardRepo,
        $retroCommentRepo,
        $memberService,
        $sectionService,
        $schedulerService,
        $journalService,
        $mailService,
        $emailTemplateRenderer,
        (string) ($settingService->get('site_name') ?: 'Unité scoute'),
        (string) ($settingService->get('base_url') ?: ''),
        $shortUrlService,
        $calendarServiceForOthers,
        $retroSummaryService,
        new \Modules\Retro\Service\BoardAccess(),
        new \Modules\Retro\Service\NotifyAddressPolicy($roleResolver, $authorizationYearService)
    );

    // The other half of the calendar↔retro pair (§7.6): the calendar's
    // services render links to linked boards through the retro-link
    // registry they were built with — provide this module's lookup into
    // it. With calendar disabled the registry was never built and there
    // is nothing to render a link on.
    $calendarRetroLinks?->provide($retroBoardService);

    $frontController->registerController(
        \Modules\Retro\Controller\RetroChiefController::class,
        new \Modules\Retro\Controller\RetroChiefController(
            $twig,
            $retroBoardRepo,
            $retroBoardService,
            $settingService,
            $scoutYearResolver,
            $moduleManager,
            creations: $creationGuard
        )
    );
    $frontController->registerController(
        \Modules\Retro\Controller\RetroBoardController::class,
        new \Modules\Retro\Controller\RetroBoardController(
            $twig,
            $retroBoardRepo,
            $retroCommentRepo,
            $retroCommentService,
            $retroVoteService,
            $retroBoardService,
            $retroRateLimitService,
            $retroModerationService,
            $cookieConsentService,
            $settingService,
            $scoutYearResolver
        )
    );
    $frontController->registerController(
        \Modules\Retro\Controller\RetroConfigController::class,
        new \Modules\Retro\Controller\RetroConfigController(
            $twig,
            $settingService,
            $journalService,
            $memberService,
            $scoutYearResolver,
            $retroModerationService
        )
    );

    // Menu hook (Core\Module\MenuEntryProvider, §7.4): the « Rétrospective »
    // entry of Espace chefs d'U, contributed only to somebody the page
    // will actually let in. Its `label` used to be declared in
    // module.json, which draws the entry from `role_min` alone — so an
    // « Administrateur du site » who is not himself in the Staff d'U was
    // offered a link that answered a refusal (issue #347). Same
    // rebuild-and-re-derive dance as the news and rental blocks; see
    // Core\View\DynamicMenuRegistrar for why it cannot happen earlier.
    $retroMenuEntries = $dynamicMenuRegistrar->register(
        $menuBuilder,
        [new \Modules\Retro\Menu\RetroMenuHookService(
            $memberService,
            $scoutYearResolver,
            \Core\Security\Role::fromString(AuthSession::getRole())
        )],
        AuthSession::isAuthenticated() ? AuthSession::getEmail() : null
    );
    if ($retroMenuEntries !== []) {
        $menus = $menuBuilder->build();
        $twig->addGlobal('menus', $menus);

        $retroMenuActive = $dynamicMenuRegistrar->resolveActive(
            $retroMenuEntries,
            $currentPath,
            $activeMenuId,
            $activePageUrl,
            $bestMatchLength
        );
        $activeMenuId = $retroMenuActive['menuId'];
        $activePageUrl = $retroMenuActive['pageUrl'];
        $bestMatchLength = $retroMenuActive['matchLength'];
        $twig->addGlobal('active_menu_id', $activeMenuId);
        $twig->addGlobal('active_page_url', $activePageUrl);
    }

    // Bootstrap the recurring rate-limit purge — Task\PurgeRateLimitHandler
    // re-schedules itself daily at the end of every run (same pattern as
    // Core\Maintenance\Task\AutoBackupHandler), but the very first
    // occurrence needs an initial nudge. auto_close_board needs no such
    // bootstrap — it's scheduled per-board by Service\BoardService::
    // create()/update().
    $schedulerService->seed('retro', 'purge_rate_limits', 'daily', new DateTimeImmutable());
}

// The registration module's import write contract (Api\RequestImportWriter,
// chantier #1142 lot H), for data_migration's block further down; null
// while the module is off.
$registrationRequestImportForOthers = null;

// Re-registers calendar's event-facing services/controllers with the
// optional retro event-link lookup, now that $retroBoardService exists
// (retro's own block above needs $calendarService already built, so it
// necessarily runs after calendar's block in file order — this is the
// only way for the dependency to also flow in the opposite direction).
// Same "placed after both blocks so their repositories are in scope"
// precedent as MemberController's re-registration below. $calendarService/
// $calendarEventRepo/etc. are still in scope here — PHP has no block
// scoping, only function scoping, so calendar's own top-level `if` body
// variables remain readable for the rest of this script.
if ($isEnabled('registration')) {
    \Core\Debug\RequestTimeline::mark('module_registration');
    $registrationBaseUrl = (string) ($settingService->get('base_url') ?: '');
    $registrationSiteName = (string) ($settingService->get('site_name') ?: 'Unité scoute');

    // One decision-email repository for the request repository (which
    // supersedes those e-mails on a status change) and the service that
    // sends them (issue #843, IT-05).
    $registrationDecisionEmailRepo = new \Modules\Registration\Repository\DecisionEmailRepository($pdo);
    $registrationRequestRepo = new \Modules\Registration\Repository\RegistrationRequestRepository(
        $pdo,
        $encryptionService,
        $householdRepository,
        $registrationDecisionEmailRepo
    );
    // Requests left pending too long, on the attention page only while the
    // module is on (#718 § C point 5).
    $attentionProviders[] = new \Modules\Registration\Service\RegistrationAttentionProvider(
        $registrationRequestRepo,
        $settingService
    );
    $registrationYearCodeRepo = new \Modules\Registration\Repository\RegistrationYearCodeRepository($pdo);
    $registrationAgeBracketRepo = new \Modules\Registration\Repository\AgeBracketRepository($pdo);
    $registrationSlotCapacityRepo = new \Modules\Registration\Repository\SlotCapacityRepository($pdo);
    $registrationSecondaryEmailRepo = new \Modules\Registration\Repository\RegistrationSecondaryEmailRepository(
        $pdo,
        $encryptionService
    );
    // One roster repository for every service of this module reading the
    // animés of a year (Passage, Prévisions, slot capacities).
    $registrationPassageRosterRepo = new \Modules\Registration\Repository\PassageRosterRepository(
        $pdo,
        $encryptionService
    );
    $registrationImportedMemberRepo = new \Modules\Registration\Repository\ImportedMemberRepository(
        $pdo,
        $encryptionService
    );

    // Iteration 6 — Passage (own PassageService + SectionTransferRepository
    // storage), and iteration 7 — "Prévisions" (own ForecastService,
    // reusing PassageService::getAnimeMemberYears()/getBranchChanges()/
    // getNewRegistrations() rather than recomputing any of them). Built
    // before the SlotService because the slot capacities read the SAME
    // projection (chantier #843, IT-02): one projection for the whole
    // module, never a second one that could disagree with the Prévisions
    // page. « Départs » and the Passage controller are registered further
    // down; DepartureService is core and constructed once, up top, since
    // Core\Http\Controller\MemberController's own departure endpoint needs
    // it whether or not this module is even enabled.
    $registrationSectionTransferRepo = new \Modules\Registration\Repository\SectionTransferRepository($pdo);
    $registrationPassageService = new \Modules\Registration\Service\PassageService(
        $registrationPassageRosterRepo,
        $encryptionService,
        $sectionService,
        $registrationSectionTransferRepo,
        $registrationRequestRepo,
        $registrationAgeBracketRepo,
    );
    $registrationForecastService = new \Modules\Registration\Service\ForecastService(
        $registrationPassageRosterRepo,
        $encryptionService,
        $sectionService,
        $registrationPassageService
    );
    // The families' reenrollment answers — read by the slot capacities
    // (« dont N sans réponse ») as well as by the IT-14 services below.
    $registrationReenrollmentRepository = new \Modules\Registration\Repository\ReenrollmentRepository(
        $pdo,
        $encryptionService
    );

    $registrationSlotService = new \Modules\Registration\Service\SlotService(
        $registrationPassageRosterRepo,
        $scoutYearService,
        $settingService,
        $registrationAgeBracketRepo,
        $registrationSlotCapacityRepo,
        $registrationRequestRepo,
        $registrationForecastService,
        $registrationReenrollmentRepository,
    );
    // « Copie des e-mails d'inscription » (chantier #843, IT-06): the unit
    // in copy of the receipt, the acceptance and the refusal — shared by
    // the two services that send them and the controller that saves the
    // box (the page rendering the box reads it through its own instance,
    // see RegistrationConfigController::buildSettingsContext()).
    $registrationFamilyEmailCopy = new \Modules\Registration\Service\FamilyEmailCopyService(
        $settingService,
        $journalService
    );
    // Issue #1518: a child who is already a member re-enrols, and is never
    // filed as a new request — on the public form and on the import of an
    // old site's requests alike.
    $registrationExistingMemberGuard = new \Modules\Registration\Service\ExistingMemberGuard(
        $registrationImportedMemberRepo,
        $scoutYearResolver
    );
    $registrationService = new \Modules\Registration\Service\RegistrationService(
        $registrationRequestRepo,
        $registrationExistingMemberGuard,
        $registrationYearCodeRepo,
        $scoutYearResolver,
        $scoutYearService,
        $settingService,
        $mailService,
        $emailTemplateRenderer,
        $journalService,
        $registrationBaseUrl,
        $registrationSiteName,
        $registrationFamilyEmailCopy
    );
    $registrationSecondaryEmailService = new \Modules\Registration\Service\SecondaryEmailService(
        $registrationSecondaryEmailRepo,
        $mailService,
        $emailTemplateRenderer,
        $journalService,
        $registrationBaseUrl,
        $registrationSiteName,
        new \Modules\Registration\Service\ConfirmationSendLimiter(
            new \Modules\Registration\Repository\ConfirmationSendRepository($pdo)
        ),
        $accountSecurityAlertService,
        $registrationRequestRepo,
        new \Modules\Registration\Repository\ConfirmationSendRepository($pdo)
    );
    $registrationTrackingService = new \Modules\Registration\Service\TrackingService(
        $registrationRequestRepo,
        $registrationSecondaryEmailRepo,
        $encryptionService
    );
    $registrationMenuHookService = new \Modules\Registration\Service\RegistrationMenuHookService(
        $registrationTrackingService,
        $settingService
    );

    // Which registration request a member came from, for the admin member
    // page's origin line (ARCHITECTURE.md §7.4). A pointer only — the
    // request keeps its own page, and nothing of its content is copied.
    $moduleHooks->register(
        \Core\Module\MemberRegistrationOriginProvider::class,
        new \Modules\Registration\Service\MemberRegistrationOriginService($registrationRequestRepo)
    );

    // Iteration 5's staff-side services — status transitions, acceptance/
    // refusal emails, and the one migration path shared by automatic
    // reconciliation and manual linking. The Api\
    // HouseholdRegistrationCountProvider implementation is NOT built here:
    // Core\Member\FeeEstimationService is core and is assembled in the
    // common trunk above, whatever this module's state.
    $registrationStatusService = new \Modules\Registration\Service\RequestStatusService(
        $registrationRequestRepo,
        $journalService
    );
    // Files an old site's requests with no side effect (chantier #1142,
    // lot H): the same repositories as the public form, none of its e-mails.
    $registrationRequestImportForOthers = new \Modules\Registration\Service\RequestImportService(
        $registrationRequestRepo,
        $registrationDecisionEmailRepo,
        $registrationSecondaryEmailRepo,
        $settingService,
        $journalService,
        $registrationExistingMemberGuard
    );
    $registrationDecisionEmailService = new \Modules\Registration\Service\DecisionEmailService(
        $registrationDecisionEmailRepo,
        $journalService
    );
    $registrationEmailService = new \Modules\Registration\Service\RequestEmailService(
        $registrationRequestRepo,
        $mailService,
        $emailTemplateRenderer,
        $journalService,
        $registrationBaseUrl,
        $registrationSiteName,
        $registrationDecisionEmailService,
        $registrationFamilyEmailCopy,
    );
    // Issue #843 (IT-09): the automatic sending of the decision e-mails —
    // planned by every decision (RequestDecisionService::apply()), set in
    // the « Décisions automatiques » sub-box, sent by Task\
    // SendDecisionEmailsHandler (seeded in public/scheduler-bootstrap.php).
    $registrationAutomaticEmails = new \Modules\Registration\Service\AutomaticDecisionEmailService(
        $settingService,
        $registrationDecisionEmailService
    );
    // Issue #843 (IT-10): the automatic acceptance of the « Oui » requests —
    // its switch and date, set in the same sub-box, and the rules the
    // decision dialog announces; the pass itself is Task\
    // AutoAcceptRequestsHandler (seeded in public/scheduler-bootstrap.php).
    $registrationAutomaticAcceptance = new \Modules\Registration\Service\AutomaticAcceptancePolicy(
        $settingService,
        $registrationSlotService,
        $registrationAutomaticEmails
    );
    // Issue #843 (IT-04): the « Action rapide » column of « Demandes » and
    // its decision dialog — the recommendation's first reader.
    $registrationDecisionService = new \Modules\Registration\Service\RequestDecisionService(
        $registrationRequestRepo,
        $registrationStatusService,
        new \Modules\Registration\Service\RecommendationService(
            $registrationRequestRepo,
            $registrationSlotService,
            $registrationAgeBracketRepo,
            $scoutYearService,
            $scoutYearResolver,
            new \Modules\Registration\Service\PriorityOrderService($settingService)
        ),
        $scoutYearService,
        $scoutYearResolver,
        $journalService,
        $registrationAutomaticEmails,
        $registrationAutomaticAcceptance
    );
    $registrationMigrationService = new \Modules\Registration\Service\MigrationService(
        $pdo,
        $registrationRequestRepo,
        $registrationSecondaryEmailRepo,
        $memberEmailRepository,
        $journalService,
        $memberEmailService
    );
    $registrationReconciliation = new \Modules\Registration\Service\ReconciliationService(
        $registrationImportedMemberRepo,
        $registrationRequestRepo,
        $registrationMigrationService,
        $journalService,
        static fn(int $scoutYearId): bool => $registrationDecisionService->isDecidableYear($scoutYearId)
    );
    $frontController->registerController(
        \Modules\Registration\Controller\TrackingController::class,
        new \Modules\Registration\Controller\TrackingController(
            $twig,
            $registrationTrackingService,
            $registrationSecondaryEmailService,
            $registrationRequestRepo,
            $registrationStatusService
        )
    );
    $frontController->registerController(
        \Modules\Registration\Controller\RegistrationConfigController::class,
        new \Modules\Registration\Controller\RegistrationConfigController(
            $twig,
            $registrationAgeBracketRepo,
            $registrationSlotCapacityRepo,
            $registrationYearCodeRepo,
            $scoutYearResolver,
            $scoutYearService,
            $registrationRequestRepo,
            $registrationSlotService,
            $sectionService,
            $editableContentService,
            $registrationStatusService,
            $registrationDecisionService,
            $journalService,
            $settingService,
            new \Modules\Registration\Service\RequestExportService(),
            new \Modules\Registration\Service\PriorityOrderService($settingService),
            // The list marks the requests that resemble a member (#2076).
            new \Modules\Registration\Service\ResemblingMemberFinder(
                $registrationImportedMemberRepo,
                $scoutYearResolver
            )
        )
    );
    // « Gabarits » (issue #905): Configuration > E-mails narrowed to the four
    // request e-mails this module declares, at this page's own role.
    $frontController->registerController(
        \Modules\Registration\Controller\RegistrationTemplateController::class,
        new \Modules\Registration\Controller\RegistrationTemplateController(
            $twig,
            $emailTemplateRegistry,
            $emailTemplateOverrideRepository,
            $emailTemplateRenderer,
            new \Core\Mail\Template\EmailTemplateCustomisationService(
                $emailTemplateRegistry,
                $emailTemplateOverrideRepository,
                new \Core\Security\HtmlSanitizer()
            ),
            $journalService,
            $mailService,
            new \Core\Mail\Template\EmailTestSendThrottler($pdo)
        )
    );
    $frontController->registerController(
        \Modules\Registration\Controller\RequestDecisionController::class,
        new \Modules\Registration\Controller\RequestDecisionController(
            $twig,
            $registrationRequestRepo,
            $registrationDecisionService
        )
    );
    $frontController->registerController(
        \Modules\Registration\Controller\RegistrationCopySettingsController::class,
        new \Modules\Registration\Controller\RegistrationCopySettingsController(
            $twig,
            $registrationFamilyEmailCopy,
            $journalService
        )
    );
    $frontController->registerController(
        \Modules\Registration\Controller\RegistrationAutomationSettingsController::class,
        new \Modules\Registration\Controller\RegistrationAutomationSettingsController(
            $twig,
            $registrationAutomaticEmails,
            $journalService,
            $registrationAutomaticAcceptance
        )
    );
    $frontController->registerController(
        \Modules\Registration\Controller\RegistrationRequestController::class,
        new \Modules\Registration\Controller\RegistrationRequestController(
            $twig,
            $registrationRequestRepo,
            $registrationAgeBracketRepo,
            $sectionService,
            $feeCategoryRepo,
            $feeEstimationService,
            $registrationStatusService,
            $registrationEmailService,
            $registrationMigrationService,
            new \Modules\Registration\Service\ManualLinkPreviewService(
                $memberRepo,
                $registrationRequestRepo,
                $registrationImportedMemberRepo,
                $registrationSecondaryEmailRepo,
                $memberEmailRepository
            ),
            $memberYearRepo,
            $scoutYearResolver,
            $scoutYearService,
            $memberService,
            $registrationDecisionService,
            $userAccountRepo,
            new \Modules\Registration\Service\ResemblingMemberFinder(
                $registrationImportedMemberRepo,
                $scoutYearResolver
            )
        )
    );
    // The fiche's « E-mail de décision » buttons (issue #843, IT-08):
    // « Envoyer maintenant », « Réessayer », « Renvoyer l'e-mail », all
    // through the one sender above, copy to the unit included.
    $frontController->registerController(
        \Modules\Registration\Controller\RequestDecisionEmailController::class,
        new \Modules\Registration\Controller\RequestDecisionEmailController(
            $twig,
            $registrationRequestRepo,
            $registrationEmailService,
            $scoutYearService,
            $registrationDecisionService
        )
    );

    // Passage: PassageService was built above with the projection.
    // « Départs » is registered further down, once the reenrollment link it
    // now renders exists; it reuses the one core section-staff
    // authorization service built up top, never a second instance.
    // PassageController is registered further down too, once the projection
    // façade exists: IT-12's statistics box reads
    // Api\ProjectedPopulationProvider, a façade over the ForecastService
    // built above.

    // Iteration 7 — the year-transition veto (Api\
    // ScoutYearTransitionVetoProvider, ARCHITECTURE.md §7.5/§8.38): Core\
    // ScoutYear\ScoutYearAdminService was built earlier with a null veto,
    // before this module's services existed — rebuilt here with the real
    // one. ScoutYearController is no longer re-registered here: two
    // different modules now feed that page (this one and calendar), so it
    // is registered once, after every module block, with whichever
    // providers exist by then.
    $registrationScoutYearVeto = new \Modules\Registration\Service\ScoutYearTransitionVetoService(
        $registrationRequestRepo
    );
    $scoutYearAdminService = new ScoutYearAdminService(
        $settingService,
        $importJournalRepo,
        $registrationScoutYearVeto
    );

    // Api\ScoutYearPreparationProvider (ARCHITECTURE.md §7.5) — the second
    // half of what the "Année scoute" workflow asks this module: how much
    // of the Passage page is still undecided. Its absence is also what
    // makes that workflow drop its three preparation steps, which are this
    // module's own pages.
    $registrationScoutYearPreparation = new \Modules\Registration\Service\ScoutYearPreparationService(
        $registrationPassageService,
        $scoutYearResolver,
        $scoutYearService
    );

    // Iteration 7 — "Prévisions", on the ForecastService built above.
    $frontController->registerController(
        \Modules\Registration\Controller\ForecastController::class,
        new \Modules\Registration\Controller\ForecastController(
            $twig,
            $registrationForecastService,
            $scoutYearResolver,
            $scoutYearService,
            $registrationSlotService
        )
    );

    // IT-10 — Api\ProjectedPopulationProvider (ARCHITECTURE.md §7.5): the
    // projection as a public contract, so the Passage statistics box and
    // mass_mail's future-year audiences can read it without either of them
    // importing anything else from this module. A façade over the
    // ForecastService built above — deliberately the SAME instance, so
    // there is one projection and not two that could disagree.
    //
    // Nothing consumes it yet, and that is the point of the iteration: the
    // contract lands first, its consumers follow. It is built here rather
    // than lazily because this whole block only runs when `registration` is
    // enabled, which IS the nullable-dependency rule — a consumer built
    // outside it receives null and must go on working.
    $registrationProjectedPopulation = new \Modules\Registration\Service\ProjectedPopulationService(
        $registrationForecastService,
        $scoutYearService,
        $sectionService,
        $registrationRequestRepo,
        new \Modules\Registration\Repository\ProjectedMemberEmailRepository($pdo, $encryptionService)
    );

    // IT-14 — « Réinscription » in the Espace des animés: what a family
    // answers about next year, and the same « avec qui » question the
    // PUBLIC form asks of a child who is not a member yet.
    //
    // Built HERE rather than above with the rest of the module's early
    // services because IT-17 resolves a typed name against the PROJECTED
    // population of the arrival branch, which is what
    // ProjectedPopulationService answers — and there is one projection for
    // the whole module, never a second one that could disagree with the
    // Passage statistics box reading the same numbers. The two controllers
    // that need these services are registered immediately below, so the
    // move costs nothing but this comment. (The answers' repository itself,
    // $registrationReenrollmentRepository, is built above with the
    // projection: the slot capacities read it too.)
    //
    // IT-17 — the staff's own entry on the Passage page, kept apart from
    // the family's answer so a chief typing a note never fabricates one.
    $registrationPassageNoteRepository = new \Modules\Registration\Repository\PassageNoteRepository(
        $pdo,
        $encryptionService
    );
    // IT-16 — the link between an answer and the « Départs » box. Built
    // BEFORE the service that records answers, because recording one and
    // moving the box is a single gesture: nothing may hold a
    // ReenrollmentService that cannot move the box.
    $registrationReenrollmentDeparture = new \Modules\Registration\Service\ReenrollmentDepartureService(
        $registrationReenrollmentRepository,
        $memberYearRepo,
        $departureService,
        $scoutYearService,
        $settingService
    );
    $registrationReenrollmentService = new \Modules\Registration\Service\ReenrollmentService(
        $registrationReenrollmentRepository,
        $settingService,
        $memberService,
        $registrationReenrollmentDeparture,
        $registrationProjectedPopulation,
        $sectionService
    );
    $frontController->registerController(
        \Modules\Registration\Controller\PublicRegistrationController::class,
        new \Modules\Registration\Controller\PublicRegistrationController(
            $twig,
            $registrationService,
            $registrationSlotService,
            $sectionService,
            $registrationAgeBracketRepo,
            $scoutYearResolver,
            $memberService,
            $settingService,
            $humanCheckService,
            // IT-14 — the « avec qui » names a family may type on the
            // public form, resolved and stored the same way the
            // reenrollment form's are.
            $registrationReenrollmentService,
            $registrationReenrollmentRepository,
            $journalService,
            // #1575 review: the « enfant déjà membre » refusal tells whether
            // a child is a member, so it is capped per account and per
            // address — at the cap, every submission is refused alike.
            new \Modules\Registration\Service\ExistingMemberProbeLimiter(
                $pdo,
                $registrationExistingMemberGuard,
                new \Modules\Registration\Repository\ExistingMemberRefusalRepository($pdo),
                $encryptionService,
                $journalService
            ),
            creations: $creationGuard
        )
    );

    // Iteration 6 — Départs (reusing the one core section-staff
    // authorization service built up top, never a second instance;
    // DepartureService is also core but constructed once, up top, since
    // Core\Http\Controller\MemberController's own departure endpoint needs
    // it whether or not this module is even enabled) and Passage (own
    // PassageService + SectionTransferRepository storage).
    $frontController->registerController(
        \Modules\Registration\Controller\DeparturesController::class,
        new \Modules\Registration\Controller\DeparturesController(
            $twig,
            $sectionStaffAuthorizationService,
            $sectionService,
            $departureService,
            $scoutYearResolver,
            $registrationReenrollmentDeparture
        )
    );


    // The form's view model needs PassageService, which only exists this
    // far down — so it is built here, while the repository and the service
    // above it are built early enough for the PUBLIC form, which asks the
    // same « avec qui » question of a child who is not a member yet.
    $registrationReenrollmentForm = new \Modules\Registration\Service\ReenrollmentFormService(
        $memberService,
        $registrationPassageService,
        $registrationReenrollmentService
    );
    // IT-15 — the campaign's window and its tracking. Shares the module's
    // one PassageService and one ReenrollmentRepository, so the page, the
    // menu, the config screen and the scheduled task all read the same
    // « who is an animé » and the same « who has answered ».
    $registrationReenrollmentCampaign = new \Modules\Registration\Service\ReenrollmentCampaignService(
        $settingService,
        $scoutYearResolver,
        $scoutYearService,
        $registrationReenrollmentRepository,
        $registrationPassageService
    );

    // Api\ScoutYearRegistrationReviewProvider (ARCHITECTURE.md §7.5) — what
    // the "Année scoute" workflow's checks read about this module for an
    // explicit target year: the campaign's state, the requests still
    // waiting, the announced departures, the passages without a
    // destination and the gaps against the target year's import. Built on
    // the module's one campaign, one PassageService and the reconciliation's
    // own repositories, never on second copies. Null outside this block.
    $registrationScoutYearReview = new \Modules\Registration\Service\ScoutYearRegistrationReviewService(
        $registrationReenrollmentCampaign,
        $registrationPassageService,
        $registrationPassageRosterRepo,
        $registrationSectionTransferRepo,
        $registrationRequestRepo,
        $registrationImportedMemberRepo,
        $scoutYearService
    );
    $registrationReenrollmentMenuHook = new \Modules\Registration\Service\ReenrollmentMenuHookService(
        $registrationReenrollmentForm,
        $scoutYearResolver,
        $scoutYearService,
        $registrationReenrollmentCampaign
    );
    $frontController->registerController(
        \Modules\Registration\Controller\ReenrollmentConfigController::class,
        new \Modules\Registration\Controller\ReenrollmentConfigController(
            $twig,
            $registrationReenrollmentCampaign,
            $settingService,
            $schedulerService,
            $journalService,
            // Issue #796: the one plan of what a save writes to families,
            // counted over the same recipients the sender writes to.
            \Modules\Registration\Service\ReenrollmentSavePlanner::countingWith(
                $registrationReenrollmentCampaign,
                $settingService,
                new \Modules\Registration\Service\ReenrollmentRecipientService(
                    $registrationPassageRosterRepo,
                    $registrationReenrollmentRepository,
                    $registrationPassageService
                ),
                $schedulerService
            )
        )
    );
    \Modules\Registration\Task\ReenrollmentCampaignHandler::ensureScheduled($schedulerService);
    $frontController->registerController(
        \Modules\Registration\Controller\ReenrollmentController::class,
        new \Modules\Registration\Controller\ReenrollmentController(
            $twig,
            $registrationReenrollmentForm,
            new \Modules\Registration\Service\ReenrollmentSubmissionService(
                $registrationReenrollmentForm,
                $registrationReenrollmentService
            ),
            $scoutYearResolver,
            $scoutYearService,
            $registrationReenrollmentCampaign
        )
    );

    // IT-12 — the Passage page's statistics box. Reads the projection
    // through its own module's public contract like any other consumer
    // would, rather than reaching into ForecastService: one projection,
    // and the box can never disagree with the Prévisions page about next
    // year's Louveteaux.
    $frontController->registerController(
        \Modules\Registration\Controller\PassageController::class,
        new \Modules\Registration\Controller\PassageController(
            $twig,
            $registrationPassageService,
            $registrationRequestRepo,
            $registrationSectionTransferRepo,
            $sectionService,
            $registrationAgeBracketRepo,
            $scoutYearResolver,
            $scoutYearService,
            new \Modules\Registration\Service\PassageStatisticsService(
                $sectionService,
                $registrationProjectedPopulation
            ),
            // IT-17 — what the families answered, beside the decision each
            // line is about.
            new \Modules\Registration\Service\PassagePlanningService(
                $registrationReenrollmentRepository,
                $registrationPassageNoteRepository,
                $sectionService,
                $registrationReenrollmentService
            ),
            $registrationPassageNoteRepository,
            $registrationReenrollmentRepository,
            // IT-17 — the optional AI re-reading of family comments, run by
            // « Répartir » before it distributes (issue #733). The one
            // connector every consuming module reads, nullable: with
            // llm_connector disabled this is null and the optimisation runs
            // on what is already known (ARCHITECTURE.md §7.5).
            new \Modules\Registration\Service\PassageCommentReviewService(
                $registrationReenrollmentRepository,
                $registrationPassageNoteRepository,
                $registrationReenrollmentService,
                $llmConnectorForOthers
            ),
            // IT-18 — « Optimiser la répartition ». Synchronous, in the
            // answer to the request: no scheduled task to wire, and
            // nothing here that a page load waits on.
            new \Modules\Registration\Service\PassageOptimizationService(
                $registrationPassageService,
                $registrationProjectedPopulation,
                $registrationRequestRepo,
                $registrationReenrollmentRepository,
                $registrationPassageNoteRepository,
                $registrationSectionTransferRepo,
                $memberYearRepo,
                $settingService,
                $pdo,
                // The two mass gestures say what they did (issue #1499).
                $journalService
            )
        )
    );

    // Re-registers ImportController with the real reconciliation trigger —
    // the earlier registration (before this module's services existed)
    // used a forward-reference `?? null` since $registrationReconciliation
    // is only actually built here (same "re-register with the real
    // provider" pattern as MemberController's own re-registration below).
    $frontController->registerController(
        ImportController::class,
        new ImportController(
            $twig,
            $importService,
            $deskImportYearPolicy,
            $scoutYearResolver,
            $importJournalRepo,
            $functionRepo,
            $importRetentionService,
            $rosterSnapshotRepository,
            $fileRepository,
            $userAccountRepo,
            $importReportPresenter,
            $storagePath,
            $registrationReconciliation,
            $diskBudget
        )
    );

    // Iteration 6's mailing list — Api\ExternalMailingListProvider,
    // consumed optionally by mass_mail (ARCHITECTURE.md §7.5). mass_mail's
    // own MailingListService/MassMailController/MailingListController were
    // already registered earlier (before this module's services existed,
    // same ordering constraint as ImportController above) — re-registered
    // here with the real provider only when mass_mail is also enabled.
    $registrationExternalMailingListService = new \Modules\Registration\Service\ExternalMailingListService(
        $registrationImportedMemberRepo,
        $scoutYearResolver,
        $scoutYearService,
        $registrationRequestRepo
    );
    if ($isEnabled('mass_mail')) {
        // $massMailService itself holds its own internal reference to the
        // OLD $massMailListService built above (before this provider
        // existed) — rebuilding just the list service wouldn't be enough,
        // since PHP doesn't retroactively update an already-injected
        // dependency. Both are rebuilt together here.
        $massMailListService = new \Modules\MassMail\Service\MailingListService(
            $massMailListRepo,
            $massMailResolutionRepo,
            $sectionService,
            $massMailFunctionRepo,
            $badgeService,
            $massMailBlockRepo,
            $massMailContactRepo,
            $registrationExternalMailingListService,
            // IT-11 — with registration enabled, a list aimed at a year the
            // unit has not reached yet resolves through the projection
            // instead of an empty Desk year (ARCHITECTURE.md §7.5).
            $registrationProjectedPopulation,
            $scoutYearResolver,
            $scoutYearService,
            $settingService,
            $memberService,
            $memberEmailService,
            $massMailSuppressedRepo
        );
        // Fresh instances rather than reusing the $massMailAudienceRepo/…
        // variables from the mass_mail block above — they're identical
        // stateless constructions, and reusing them here would only widen
        // the "might not be defined" pattern this cross-module
        // re-registration already carries (phpstan-baseline.neon).
        $massMailService = new \Modules\MassMail\Service\MassMailService(
            $massMailEmailRepo,
            $massMailDeliveryRepo,
            $massMailTargetRepo,
            $massMailAttachmentRepo,
            $fileRepository,
            $massMailListService,
            $memberService,
            $memberEmailService,
            $sectionService,
            $mailService,
            $schedulerService,
            $journalService,
            new \Core\Security\HtmlSanitizer(),
            $scoutYearService,
            $importJournalRepo,
            $storagePath,
            new \Modules\MassMail\Repository\AudienceRepository($pdo, $encryptionService),
            new \Modules\MassMail\Repository\MemberResolutionRepository($pdo, $encryptionService),
            new \Modules\MassMail\Repository\SuppressedAddressRepository($pdo),
            new \Modules\MassMail\Service\MergeRenderer(),
            // Bounce state (roadmap IT-05): a blocked address must not be
            // written to through a custom list either.
            new \Core\Mail\Feedback\Bounce\BounceService(
                new \Core\Mail\Feedback\Bounce\BounceStateRepository($pdo, $encryptionService)
            ),
            new \Modules\MassMail\Repository\ImportedEmailRepository($pdo, $encryptionService),
            new \Core\Mail\Transport\DeferredMailRepository($pdo, $encryptionService),
            // The attachments are stored encrypted (issue #1733).
            $storedFileReader,
            new \Core\Security\AccountActionLog($pdo)
        );
        $frontController->registerController(
            \Modules\MassMail\Controller\MassMailController::class,
            new \Modules\MassMail\Controller\MassMailController(
                $twig,
                $massMailService,
                $massMailListService,
                $massMailAccessService,
                $memberService,
                $sectionService,
                $scoutYearService,
                $importJournalRepo,
                $settingService,
                $uploadHandler,
                $fileRepository,
                new \Modules\MassMail\Service\AudienceImportService(
                    new \Modules\MassMail\Repository\AudienceRepository($pdo, $encryptionService),
                    new \Modules\MassMail\Repository\MemberResolutionRepository($pdo, $encryptionService),
                    $journalService,
                    $massMailAccessService
                ),
                $massMailListBlockService,
                creations: $creationGuard
            )
        );
        $frontController->registerController(
            \Modules\MassMail\Controller\MailingListController::class,
            new \Modules\MassMail\Controller\MailingListController(
                $twig,
                $massMailListService,
                $scoutYearResolver,
                $massMailListBlockService,
                new \Modules\MassMail\Service\SendableScoutYears(
                    $scoutYearService,
                    $importJournalRepo,
                    $massMailListService
                )
            )
        );
    }

    // Bootstrap the recurring open/close pollers — Task\
    // OpenRegistrationHandler/CloseRegistrationHandler re-schedule
    // themselves hourly at the end of every run (same pattern as
    // Modules\Retro\Task\PurgeRateLimitHandler), but the very first
    // occurrence needs an initial nudge.
    $schedulerService->seed('registration', 'open_registration', 'poll', new DateTimeImmutable());
    $schedulerService->seed('registration', 'close_registration', 'poll', new DateTimeImmutable());
    // Same bootstrap for the daily retention purge (Task\
    // PurgeRegistrationRequestsHandler) — module-scoped handlers need no
    // manual registerHandler() call in either entry point (auto-resolved
    // via ModuleManager::getTaskHandler()), only this one-time nudge.
    $schedulerService->seed('registration', 'purge_registration_requests', 'daily', new DateTimeImmutable());
    // And for the daily sweep of registration_confirmation_sends (Task\
    // PurgeConfirmationSendsHandler, issue #1126) — which also sweeps
    // registration_existing_member_refusals (#1575 review).
    $schedulerService->seed('registration', 'purge_confirmation_sends', 'daily', new DateTimeImmutable());
    // Same again for the Passage auto-assignment (Task\
    // AutoAssignPassageHandler) — it used to run inside PassageController::
    // index(), i.e. a write on every GET of the page.
    $schedulerService->seed('registration', 'auto_assign_passage', 'hourly', new DateTimeImmutable());

    // Menu hook (Core\Module\MenuEntryProvider, ARCHITECTURE.md §7.4) — one
    // entry per pending registration request linked to the visitor's email.
    // $menuBuilder->build() was already called above (before this module's
    // services existed); addPage() only mutates MenuBuilder's own internal
    // list, so calling build() again here safely picks up these entries too,
    // and the Twig global is re-set to the refreshed array. The
    // highlight/active-page scan above ran before these URLs existed, so
    // DynamicMenuRegistrar::resolveActive() re-applies it over just the new
    // entries, carrying the earlier scan's best match forward.
    $registrationMenuEntries = $dynamicMenuRegistrar->register(
        $menuBuilder,
        [$registrationMenuHookService, $registrationReenrollmentMenuHook],
        AuthSession::isAuthenticated() ? AuthSession::getEmail() : null
    );
    if ($registrationMenuEntries !== []) {
        $menus = $menuBuilder->build();
        $twig->addGlobal('menus', $menus);

        $registrationMenuActive = $dynamicMenuRegistrar->resolveActive(
            $registrationMenuEntries,
            $currentPath,
            $activeMenuId,
            $activePageUrl,
            $bestMatchLength
        );
        $activeMenuId = $registrationMenuActive['menuId'];
        $activePageUrl = $registrationMenuActive['pageUrl'];
        $bestMatchLength = $registrationMenuActive['matchLength'];
        $twig->addGlobal('active_menu_id', $activeMenuId);
        $twig->addGlobal('active_page_url', $activePageUrl);
    }
}

// ── Locations (modules/rental) ─────────────────────────────────────────
// The repositories are built here rather than shared with the Desk-import
// listener block far above: that block runs before $moduleManager's own
// module list is settled into anything a static analyser can follow, so
// reusing its locals would only mean a forward reference nothing can prove
// is defined. Both are stateless wrappers around the same PDO handle.
if ($isEnabled('rental')) {
    // A merge brings the assets managed and every « by » column along (issue #1462).
    $registerMemberMergeListener(new \Modules\Rental\Service\RentalMergeListener(
        new \Core\Member\Duplicate\MergeRowRepository($pdo),
        $journalService
    ));
    \Core\Debug\RequestTimeline::mark('module_rental');
    // The year an authorization question about the CALLER is asked in on
    // this module's screens: the year they are served, preview excluded
    // (ScoutYearResolver::getAuthorizationYear()). The date-computed year
    // used to stand here, and it is nobody's year between 1 September and
    // the day a unit runs its transition.
    $rentalCurrentYearId = $scoutYearResolver->getAuthorizationYear()->id;

    $rentalAssetRepository = new \Modules\Rental\Repository\RentalAssetRepository($pdo, $encryptionService);
    // The rentals offered to search engines (#2191), named by the module's `seo` entry.
    $seoPageProviders->register(new \Modules\Rental\Seo\RentalSeoPages(
        $rentalAssetRepository,
        $editableContentService
    ));
    $rentalManagerRepository = new \Modules\Rental\Repository\RentalAssetManagerRepository($pdo);

    // Reconcile this module's manager references after a Desk import
    // (Core\Import\DeskImportListener, §7.4) — registered here, in the
    // module's own block, into the mutable registry DeskImportService
    // reads at import time.
    $deskImportListeners->register(new \Modules\Rental\Service\RentalDeskImportListener(
        $rentalManagerRepository,
        $journalService
    ));

    $rentalAuthorizationService = new \Modules\Rental\Service\RentalAuthorizationService(
        $memberService,
        $rentalAssetRepository,
        $rentalManagerRepository,
        // A superadmin has the Staff d'U's capacities on every asset,
        // recognised by their account's flag (issue #1355, D1-D2).
        new \Modules\Rental\Service\SuperAdminRecognizer($userAccountRepo)
    );
    $rentalSlugGenerator = new \Modules\Rental\Service\RentalSlugGenerator($rentalAssetRepository);
    // The closed list of asset types comes from configuration, so a unit
    // that lets out something nobody anticipated adds it once rather than
    // retyping it per asset. The service, not the form, is what enforces it.
    // An asset's photo album (issue #1891): a delegated gallery album,
    // reached only through the gallery's Api\ — both null while the gallery
    // module is off, and the asset's pages then show no gallery at all. The
    // album outlives a disabled module and is found again when it returns.
    $rentalAssetAlbum = new \Modules\Rental\Gallery\RentalAssetAlbum(
        $galleryDelegatedAlbumManager ?? null,
        $galleryDelegatedRenditionServer ?? null,
        $rentalAssetRepository
    );
    // Whether the asset's management rail offers « Galerie photo ».
    $twig->addGlobal('rental_gallery_available', $rentalAssetAlbum->isAvailable());
    // How the gallery's storage administration names this album. No access
    // checker beside it on purpose: the gallery's own routes and its photo
    // picker refuse an owner type nobody vouches for, and this album's
    // photos are served by the rental module's routes alone.
    $galleryDelegatedAlbumDescribers[] = new \Modules\Rental\Gallery\RentalAssetAlbumDescriber(
        $rentalAssetRepository
    );
    $rentalAssetService = new \Modules\Rental\Service\RentalAssetService(
        $rentalAssetRepository,
        $rentalSlugGenerator,
        $journalService,
        \Modules\Rental\Service\RentalAssetService::parseTypeList(
            (string) ($settingService->get('asset_type_suggestions', 'rental') ?: '')
        ),
        // Deleting an asset for good deletes its photos with it.
        $rentalAssetAlbum
    );
    // Who hears about an asset — new requests and reminders alike (#708,
    // IT-05): its managers with an account, the Staff d'U when none.
    $rentalManagerRecipients = new \Modules\Rental\Service\ManagerRecipientResolver(
        $rentalManagerRepository,
        $memberAccountResolver,
        $journalService,
        \Modules\Rental\Service\ManagerRecipientResolver::unitStaffOfTheCurrentYear(
            new \Core\Member\Repository\SectionRepository($connection),
            $memberYearRepo,
            $scoutYearService
        )
    );
    $rentalManagerService = new \Modules\Rental\Service\RentalManagerService(
        $rentalManagerRepository,
        $memberService,
        $journalService,
        // Reads `rental_manager_minimum_age`: who may be designated a
        // manager at all. A grant carries the renters' identities, the
        // money and the contracts, so the picker does not offer children.
        $settingService
    );
    // The pricing engine is pure and stateless, so one instance serves every
    // caller — the configuration simulator, the public page and the contract
    // are then provably the same code path, which is the only thing that
    // makes the simulator a real guard-rail against a wrong tariff.
    $rentalPricingService = new \Modules\Rental\Service\RentalPricingService(
        new \Modules\Rental\Repository\RentalPricingRepository($pdo),
        new \Modules\Rental\Pricing\RentalPricingEngine(),
        $journalService
    );

    // Occupancy sources (Modules\Rental\Availability\OccupancyProvider).
    // Bookings and manual blocks, merged by RentalAvailabilityService: every
    // calendar, estimate and range validation accounts for both without a
    // line of AvailabilityCalculator changing. To the public they are
    // indistinguishable, because an Occupancy carries nothing to tell them
    // apart by.
    $rentalBookingRepository = new \Modules\Rental\Repository\RentalBookingRepository($pdo, $encryptionService);
    $rentalAssetReminderRepository = new \Modules\Rental\Repository\RentalAssetReminderRepository($pdo);
    // A booking's modifications (#927, chantier §2.3) — and, while one is
    // in progress, the third source of occupancies: its new dates.
    // The account behind this request's actions that name no member — a
    // superadmin's (issue #1418): set once by the managed space, read by
    // the history and by every repository that records an author.
    $rentalActingAccount = new \Modules\Rental\Audit\ActingAccount();
    $rentalModificationRepository = new \Modules\Rental\Repository\RentalModificationRepository(
        $pdo,
        $rentalActingAccount
    );
    // The booking's own change history (§6.15) now goes through Core\Audit
    // (§8.66), like Camps' and every other per-entity timeline: one storage
    // rule (every value encrypted), one partial, one JSON pagination route.
    // Modules\Rental\Audit\BookingAudit keeps this module's vocabulary —
    // its field keys, their French labels, and the member-to-account
    // mapping Core\Audit cannot make on its own.
    $rentalBookingAudit = new \Modules\Rental\Audit\BookingAudit(
        $auditService,
        new \Modules\Rental\Audit\ActorAccountResolver(
            $memberService,
            $userAccountRepo,
            $scoutYearService
        ),
        $rentalActingAccount
    );
    $rentalBookingService = new \Modules\Rental\Service\RentalBookingService(
        $rentalBookingRepository,
        $journalService,
        // The expiry sweep cancels a booking's modification in progress
        // along with it, exactly as a manager ending it does.
        $rentalModificationRepository,
        $rentalBookingAudit,
        null,
        null,
        // Which address a manager may add to « Autres adresses du
        // locataire » (issue #1106): the unit's own never, and for a
        // manager outside Staff d'U only one already on the booking's mail.
        new \Modules\Rental\Mail\OtherRenterEmailRule(
            $rentalBookingRepository,
            $inboundMailForOthers,
            $settingService
        )
    );
    $rentalBlockRepository = new \Modules\Rental\Repository\RentalBlockRepository($pdo, $rentalActingAccount);
    $rentalOccupancyProviders = [$rentalBookingService, $rentalBlockRepository, $rentalModificationRepository];
    $rentalAvailabilityService = new \Modules\Rental\Service\RentalAvailabilityService(
        new \Modules\Rental\Availability\AvailabilityCalculator(),
        new \Modules\Rental\Repository\RentalConstraintsRepository($pdo),
        $rentalOccupancyProviders,
        // Booking rules are now written from the asset's own managed space
        // rather than from an admin-only page, so who changed them is worth
        // recording.
        $journalService
    );

    // Without this the timeline's later pages simply do not load — an
    // unregistered entity type is denied, which is the intended direction
    // of that failure (§8.66). Reading a booking's history needs the same
    // right as reading the booking, so the checker delegates to it.
    $auditAccessResolver->register(
        \Modules\Rental\Audit\BookingAudit::ENTITY_TYPE,
        static function (int $id) use (
            $rentalBookingRepository,
            $rentalAuthorizationService,
            $rentalCurrentYearId
        ): bool {
            $booking = $rentalBookingRepository->findById($id);

            return $booking !== null && $rentalAuthorizationService->canManageAssetId(
                \Core\Security\AuthSession::getEmail(),
                $rentalCurrentYearId,
                $booking->assetId
            );
        }
    );
    $rentalCommentRepository = new \Modules\Rental\Repository\RentalBookingCommentRepository(
        $pdo,
        $encryptionService,
        $rentalActingAccount
    );
    // Payments (§6.19, §6.20). Every Finance dependency is nullable and
    // stays null when the module is disabled — the service then degrades to
    // "no receivable, no QR, nothing raised" and the rest of `rental` is
    // unaffected. A unit that settles its rentals by hand is a perfectly
    // normal unit (ARCHITECTURE.md §7.5).
    $rentalPaymentRepository = new \Modules\Rental\Repository\RentalPaymentRepository($pdo, $encryptionService);
    $rentalPaymentService = new \Modules\Rental\Service\RentalPaymentService(
        $rentalPaymentRepository,
        $rentalBookingAudit,
        $journalService,
        $financeExpectedReceivableForOthers,
        $financeStructuredCommunicationForOthers,
        $financeSepaQrCodeForOthers,
        $financeAccountForOthers,
        // How far the account is known: « Rapprocher un virement » says
        // when no statement was imported since its search starts (#980).
        $financeStatementStatusForOthers
    );

    $frontController->registerController(
        \Modules\Rental\Controller\RentalConfigController::class,
        new \Modules\Rental\Controller\RentalConfigController(
            $twig,
            $rentalAssetRepository,
            $rentalAssetService,
            $rentalManagerService,
            $scoutYearService,
            $settingService,
            $rentalPaymentService,
            // The null-seeded API handle (§7.5): the page names the unit's
            // boxes and their state, never a host, an account or a
            // password. Which of them this module reads is the mailbox
            // configuration's answer, not a rental setting.
            $inboundMailForOthers,
            // Read-only here: flags the public assets nobody has priced yet,
            // so a chief learns it from this page rather than from a visitor.
            $rentalPricingService,
            // Flags each manager who cannot be told about a request (#708, IT-05).
            $rentalManagerRecipients
        )
    );
    // Every wording of an asset's conditions, archived (issue #494): the
    // settings save, the public conditions pages and the request form all
    // read the version in force through it.
    $rentalConditionsService = new \Modules\Rental\Service\RentalConditionsService(
        new \Modules\Rental\Repository\RentalConditionsVersionRepository($pdo),
        $editableContentService
    );
    $frontController->registerController(
        \Modules\Rental\Controller\RentalPricingController::class,
        new \Modules\Rental\Controller\RentalPricingController(
            $twig,
            $rentalPricingService,
            $rentalAvailabilityService,
            // `role_min: identified` on every one of this controller's
            // routes: the authorization service, not the route guard, is
            // what keeps one asset's tariff out of another manager's reach.
            $rentalAuthorizationService,
            $rentalAssetRepository,
            $scoutYearResolver,
            // The conditions a renter ticks: still stored in the generic
            // editable-content store, which sanitizes them on the way in
            // (Modules\Rental\Document\AssetConditions, §22.5), and now
            // archived on every save (issue #494).
            $rentalConditionsService,
            $rentalPaymentService,
            // The « Rappels » section of the asset's settings (§6.29).
            $rentalAssetReminderRepository
        )
    );
    $frontController->registerController(
        \Modules\Rental\Controller\RentalPublicController::class,
        new \Modules\Rental\Controller\RentalPublicController(
            $twig,
            $rentalAssetRepository,
            $rentalAuthorizationService,
            $scoutYearResolver,
            $rentalAvailabilityService,
            $rentalPricingService,
            new \Core\View\MonthGrid\DayStateGridBuilder(),
            // Read-only: the public asset page RENDERS the conditions, and
            // no longer offers to edit them in place (§22.5); the two
            // conditions pages serve them by version (issue #494).
            $rentalConditionsService,
            // The « Galerie photo » box and the covers of /locations.
            $rentalAssetAlbum
        )
    );
    // The worker that flattens a signed PDF in the manager's browser
    // (#1947), served with its own Content-Security-Policy (#1955).
    $frontController->registerController(
        \Modules\Rental\Controller\RentalFlattenWorkerController::class,
        new \Modules\Rental\Controller\RentalFlattenWorkerController(
            $twig,
            (string) ($settingService->get('base_url') ?? '')
        )
    );
    // The asset's photo album: its management page, its public page, and
    // the one route its photos are served on (issue #1891).
    $frontController->registerController(
        \Modules\Rental\Controller\RentalGalleryController::class,
        new \Modules\Rental\Controller\RentalGalleryController(
            $twig,
            $rentalAssetRepository,
            $rentalAuthorizationService,
            $scoutYearResolver,
            $rentalAssetAlbum
        )
    );
    // Documents: contracts, invoices and whatever a manager attaches
    // (§6.24, §6.25, §6.27). The PDF path reuses dompdf through
    // Core\Pdf\DocumentPdfService — no new PDF dependency — and every file
    // lands under storage/ and is served only through FileAccessGuard.
    $rentalDocumentRepository = new \Modules\Rental\Repository\RentalDocumentRepository($pdo, $rentalActingAccount);
    $rentalDocumentService = new \Modules\Rental\Service\RentalDocumentService(
        $rentalDocumentRepository,
        $rentalBookingRepository,
        $rentalBookingAudit,
        $editableContentService,
        $fileRepository,
        $encryptedFileStorageService,
        $attachedFileRemover,
        new \Core\Pdf\DocumentPdfService(),
        new \Core\Security\HtmlSanitizer(),
        $settingService,
        $journalService,
        $storagePath,
        // A contract names the version of the conditions its renter
        // accepted with the request (#708, IT-16).
        $rentalConditionsService,
        // ...and the account the renter pays on (issue #977).
        $rentalPaymentService,
        // ...and the previous wording of a template (issue #1921).
        new \Modules\Rental\Repository\RentalTemplateVersionRepository($pdo)
    );
    $rentalStayRepository = new \Modules\Rental\Repository\RentalStayRepository(
        $pdo,
        $encryptionService,
        $rentalActingAccount
    );
    // « À retenir sur la caution » kept the same money as « Facturer »,
    // capped at the deposit (#980). MigrationRunner is DDL-only, so the
    // conversion of the incidents already decided that way runs here, once,
    // behind an internal settings flag — see Service\IncidentDecisionMigration.
    (new \Modules\Rental\Service\IncidentDecisionMigration(
        $rentalStayRepository,
        $settingService,
        $journalService
    ))->runOnce();
    // « Demander une précision » is gone (#1966, D2): the bookings still
    // « Informations demandées » go back to « Demande reçue », once,
    // behind an internal settings flag — see Service\InfoRequestedMigration.
    (new \Modules\Rental\Service\InfoRequestedMigration(
        $rentalBookingRepository,
        $rentalBookingAudit,
        $settingService,
        $journalService
    ))->runOnce();
    $rentalStayService = new \Modules\Rental\Service\RentalStayService(
        $rentalStayRepository,
        $rentalBookingAudit,
        $rentalPricingService,
        new \Modules\Rental\Stay\SettlementCalculator(),
        $journalService,
        $rentalPaymentService,
        // A photo taken off a reading or an incident leaves no file behind,
        // nor its thumbnail (#989).
        $attachedFileRemover
    );

    // « Marquer comme fait » on the steps the site cannot derive — the
    // walk-throughs of an asset with no inventory (issue #462).
    $rentalMilestoneMarkService = new \Modules\Rental\Service\RentalMilestoneMarkService(
        new \Modules\Rental\Repository\RentalMilestoneMarkRepository($pdo, $rentalActingAccount),
        $rentalBookingAudit
    );
    // A booking's checklist, for the dashboard and for the renter's
    // « Et maintenant ? » alike (#708, IT-15).
    $rentalJourneyService = new \Modules\Rental\Service\RentalJourneyService(
        $rentalBookingRepository,
        $rentalStayService,
        $rentalMilestoneMarkService,
        $rentalDocumentService,
        $rentalPaymentService,
        // A replacement contract out for signature comes first in the
        // renter's « Et maintenant ? » (#927, chantier §2.4).
        $rentalModificationRepository
    );
    $rentalBookingMailService = new \Modules\Rental\Service\RentalBookingMailService(
        $mailService,
        $emailTemplateRenderer,
        $settingService,
        $journalService,
        // So the Message-IDs it mints are remembered and a renter's reply
        // threads onto the booking (§7.6). Null without `inbound_mail`.
        $inboundMailForOthers,
        // Each email to the renter ends with the link to the version of
        // the conditions they accepted (issue #494).
        $rentalConditionsService,
        // … and with what they have to do next (#708, IT-15).
        $rentalJourneyService,
        // Every e-mail to the renter is recorded on the booking's
        // « Courrier » page, sent or failed (#720, step 2).
        new \Modules\Rental\Repository\RentalSentEmailRepository($pdo, $encryptionService)
    );

    // The lock and the check every writer of an occupation shares (#927,
    // chantier §2.1).
    $rentalOccupancyGuard = new \Modules\Rental\Service\RentalOccupancyGuard(
        $rentalBookingRepository,
        $rentalAvailabilityService,
        $rentalPricingService
    );
    // Changing a booking (#927, chantier §2.3): directly before the first
    // contract is sent, through a modification and its replacement
    // contract after — countersigned through the service below.
    $rentalModificationService = new \Modules\Rental\Service\RentalModificationService(
        $rentalBookingRepository,
        $rentalModificationRepository,
        $rentalDocumentRepository,
        $rentalOccupancyGuard,
        $rentalAvailabilityService,
        $rentalPricingService,
        $rentalBookingAudit,
        $journalService,
        $rentalDocumentService,
        $rentalPaymentService,
        $rentalBookingMailService,
        static fn(int $bookingId): ?string => $rentalBookingService->trackingTokenFor($bookingId)
    );
    $rentalSignedContractService = new \Modules\Rental\Service\RentalSignedContractService(
        $rentalDocumentService,
        $rentalDocumentRepository,
        // The contract's two signatures (#708, IT-16): the manager signs with
        // the core's personal signature (issue #926) — the one their account
        // keeps, or one given for this contract, remembered on the same PDO
        // and in the same transaction as the signed contract.
        $personalSignatureService,
        $rentalBookingAudit,
        $rentalBookingMailService,
        new \Core\Pdf\PdfCompressor($storagePath . '/temp'),
        $journalService,
        $notificationService,
        $rentalManagerRecipients,
        static fn(int $bookingId): ?string => $rentalBookingService->trackingTokenFor($bookingId),
        // A copy received holds the dates firmly, a copy refused holds them
        // a few days more: both under the asset's lock (#927, chantier §2.1).
        $rentalOccupancyGuard,
        // A replacement contract's copy, and its countersignature that
        // applies the modification (#927, chantier §2.3).
        $rentalModificationService
    );
    // A contract is void the moment its booking changes (#708, IT-20).
    $rentalContractValidity = new \Modules\Rental\Service\RentalContractValidityService(
        $rentalDocumentService,
        $rentalDocumentRepository,
        $rentalBookingRepository,
        $rentalBookingAudit,
        $rentalPaymentService,
        new \Modules\Rental\Repository\RentalMilestoneMarkRepository($pdo, $rentalActingAccount),
        new \Modules\Rental\Repository\RentalReminderRepository($pdo)
    );

    // The asset paperwork register (§6.33). A reminder list, never a
    // compliance check: nothing here knows a regulation.
    $rentalComplianceService = new \Modules\Rental\Service\RentalComplianceService(
        new \Modules\Rental\Repository\RentalComplianceRepository($pdo),
        $settingService,
        $journalService,
        $encryptedFileStorageService
    );

    // An asset whose landlord address is empty, an expired compliance
    // entry: on the attention page, only while the module is on (#718 § C)...
    $attentionProviders[] = new \Modules\Rental\Service\RentalAttentionProvider(
        $rentalAssetRepository,
        new \Modules\Rental\Repository\RentalComplianceRepository($pdo),
        $settingService,
        // ...and a damage still assessed a month after the departure (#980).
        $rentalStayRepository,
        // ...and an automatic hold over a long stay nobody answered (#1114).
        $rentalBookingRepository,
        // ...and a template stating another IBAN than the account (#1921).
        $editableContentService,
        $rentalPaymentService
    );

    // Its documents follow the same rule as a booking's: readable only by
    // somebody who may manage the asset (ARCHITECTURE.md §8.3).
    $fileOwnershipCheckers[] = new \Modules\Rental\File\RentalComplianceOwnershipChecker(
        $rentalAuthorizationService,
        // Same year as every other authorization question on this module's
        // screens: the one the CALLER is served. This checker runs inside a
        // request on /files/{id}, with a session — it is not a background
        // caller, whatever its name suggests.
        $rentalCurrentYearId,
        \Core\Security\AuthSession::getEmail()
    );

    // A rental document is readable only by somebody who may manage the
    // asset its booking belongs to — ARCHITECTURE.md §8.3's owner_type
    // registry, appended here so it reaches FileAccessGuard, which is built
    // after every module block. A renter is never allowed: their contract
    // reaches them by email and only by email (§6.24, §6.26).
    $fileOwnershipCheckers[] = new \Modules\Rental\File\RentalDocumentOwnershipChecker(
        $rentalBookingRepository,
        $rentalAuthorizationService,
        $rentalCurrentYearId,
        AuthSession::isAuthenticated() ? AuthSession::getEmail() : null
    );

    // The same answer, for the attachments of a message attached to a
    // booking (§8.58): an emailed contract and the same file reclassified
    // into a document must not have two different access rules. Registered
    // as a factory — nothing here is built unless somebody actually asks
    // to download one.
    if (isset($inboundReadConsumers) && $inboundMailForOthers !== null) {
        $inboundReadConsumers->registerFactory(
            \Modules\Rental\Mail\RentalMessageConsumer::CONSUMER_ID,
            static fn(): \Modules\InboundMail\Api\MessageConsumerInterface =>
                new \Modules\Rental\Mail\RentalMessageConsumer(
                    $rentalBookingRepository,
                    $inboundMailForOthers,
                    $rentalDocumentService,
                    \Modules\Rental\Mail\RentalMessageConsumer::DEFAULT_WINDOW_DAYS_AFTER,
                    new \Modules\Rental\Mail\BookingReferenceMatcher(),
                    $rentalAuthorizationService,
                    $rentalCurrentYearId,
                    AuthSession::isAuthenticated() ? AuthSession::getEmail() : null,
                    // « Rattacher à… » on the chief's screen names a
                    // booking by its asset (Api\ReferenceDirectory).
                    $rentalAssetRepository,
                    // A message filed by hand from the unit's general mail
                    // is announced like one the rules filed (#720).
                    new \Modules\Rental\Mail\NewMessageNotifier(
                        $notificationService,
                        $rentalManagerRecipients,
                        $rentalAssetRepository,
                        $journalService
                    ),
                    journalService: $journalService,
                    // The unit-wide « lu » state (#1966, D7), on this path
                    // as on the scheduled one.
                    unreadMessages: new \Modules\Rental\Repository\RentalUnreadMessageRepository($pdo),
                    messageVisibility: new \Modules\Rental\Repository\RentalMessageVisibilityRepository($pdo)
                )
        );
    }

    // The stay itself (§6.21–§6.23): meters, inventory, incidents and the
    // versioned final settlement. Note what is NOT here: the module
    // declares no `offline` section, so none of these pages is ever
    // whitelisted for offline caching — they are write pages, and the
    // offline layer caches reads (§6.23).
    // Calendar publication (§6.30, §6.31). The other half of the circular
    // dependency: the registry was created empty in the calendar block
    // above, and the provider is appended to it here. Both directions
    // degrade on their own — with `calendar` off the registry is null and
    // no provider is built; with `rental` off the registry simply has one
    // fewer entry.
    // Inbound mail (§7.6). This module's MessageConsumer is built inside
    // the sync handler's lazy factory in public/scheduler-bootstrap.php —
    // nothing on the web path reads the consumer registry. With
    // `inbound_mail` disabled the API handle is null and the
    // Communications tab is simply not offered.
    $rentalCommunicationService = null;

    if ($inboundMailForOthers !== null) {
        $rentalCommunicationService = new \Modules\Rental\Service\RentalCommunicationService(
            $rentalBookingRepository,
            $rentalDocumentRepository,
            $rentalAuthorizationService,
            $journalService,
            $inboundMailForOthers,
            $fileRepository
        );
    }

    if ($calendarVirtualEventRegistry !== null) {
        $calendarVirtualEventRegistry->register(new \Modules\Rental\Calendar\RentalVirtualEventProvider(
            $rentalAssetRepository,
            $rentalBookingRepository,
            $rentalBlockRepository,
            $rentalAuthorizationService,
            (string) ($settingService->get('base_url') ?: '')
        ));
    }

    // The booking's message thread (#1966, lot C): what the renter writes
    // on their tracking page, « Écrire au locataire », and the unit-wide
    // « lu » state of what came from the renter.
    $rentalThreadService = new \Modules\Rental\Service\RentalThreadService(
        new \Modules\Rental\Repository\RentalRenterMessageRepository($pdo, $encryptionService),
        new \Modules\Rental\Repository\RentalUnreadMessageRepository($pdo),
        new \Modules\Rental\Repository\RentalMessageVisibilityRepository($pdo),
        new \Modules\Rental\Repository\RentalSentEmailRepository($pdo, $encryptionService),
        $rentalBookingRepository,
        $rentalBookingMailService,
        $journalService,
        $rentalCommunicationService,
        new \Modules\Rental\Mail\NewMessageNotifier(
            $notificationService,
            $rentalManagerRecipients,
            $rentalAssetRepository,
            $journalService
        )
    );

    // « Clôturer la location » is refused while anything is outstanding,
    // and « Clôturer avec un solde non recouvré » writes a balance off
    // (#980).
    $rentalClosureService = new \Modules\Rental\Service\RentalClosureService(
        $rentalBookingRepository,
        $rentalStayRepository,
        $rentalStayService,
        $rentalModificationRepository,
        $rentalBookingAudit,
        $journalService,
        $rentalPaymentService
    );
    $rentalOperationsService = new \Modules\Rental\Service\RentalOperationsService(
        $rentalBookingRepository,
        $rentalBookingAudit,
        $rentalCommentRepository,
        $rentalModificationRepository,
        $rentalAvailabilityService,
        $rentalPricingService,
        $journalService,
        $rentalPaymentService,
        $rentalStayService,
        $rentalClosureService
    );
    $rentalBlockService = new \Modules\Rental\Service\RentalBlockService(
        $rentalBlockRepository,
        $journalService
    );

    // Null without the LLM connector module: `isAvailable()` is then false and
    // none of the helpers is offered (ARCHITECTURE.md §7.5).
    $rentalAiAssistant = new \Modules\Rental\Ai\RentalAiAssistant($llmConnectorForOthers ?? null);
    $frontController->registerController(
        \Modules\Rental\Controller\RentalManagementController::class,
        new \Modules\Rental\Controller\RentalManagementController(
            $twig,
            $rentalAuthorizationService,
            $scoutYearResolver,
            $rentalAssetRepository,
            $rentalBookingRepository,
            $auditService,
            $rentalCommentRepository,
            // « Modifications », its page per modification, and the
            // replacement contract beside the contract in force (#927).
            $rentalModificationService,
            $rentalOperationsService,
            $rentalBlockService,
            $rentalAvailabilityService,
            $rentalPricingService,
            $memberService,
            new \Core\View\MonthGrid\DayStateGridBuilder(),
            // The asset's rental conditions, shown on its settings page.
            $editableContentService,
            $rentalPaymentService,
            $rentalDocumentService,
            $rentalBookingMailService,
            $uploadHandler,
            $rentalStayService,
            // `rental` consuming `calendar` — the other direction of the
            // same circularity, and a nullable dependency like every other
            // cross-module one.
            $calendarServiceForOthers,
            // And `rental` consuming `inbound_mail` (§7.7): null without
            // that module, in which case the booking page loses a tab and
            // nothing else.
            $rentalCommunicationService,
            $rentalComplianceService,
            // The three overview figures (§6.34), read from the live
            // bookings AND the aggregates a purge left behind.
            new \Modules\Rental\Service\RentalStatisticsService(
                $rentalBookingRepository,
                new \Modules\Rental\Repository\RentalAggregateRepository($pdo)
            ),
            // Only « Régénérer le lien de suivi » reaches it.
            $rentalBookingService,
            // The « Rappels » section reads both: the asset's own overrides
            // and the unit's defaults it falls back to (§6.29).
            $rentalAssetReminderRepository,
            $settingService,
            // « Marquer comme fait » on the steps the site cannot derive —
            // the walk-throughs of an asset with no inventory (issue #462).
            $rentalMilestoneMarkService,
            // The overview warns when nobody on the asset can be told about
            // a request (#708, IT-05).
            $rentalManagerRecipients,
            // Dates the version of the conditions in force on the Gabarits
            // list, and links to it from their page (#708, IT-10).
            $rentalConditionsService,
            // The countersignature (#708, IT-16), with the signature of the
            // manager's own account (Core\Signature, issue #926).
            $rentalSignedContractService,
            $personalSignatureService,
            // A contract the booking has outgrown is marked void (#708, IT-20).
            $rentalContractValidity,
            // « Valider l'état des lieux », its PDF and its e-mail (#708,
            // IT-17).
            new \Modules\Rental\Service\RentalInventoryValidationService(
                $rentalStayService,
                $rentalDocumentService,
                // Signed under the booking's lock, in one transaction (#989).
                $rentalDocumentRepository,
                $rentalBookingMailService,
                new \Core\Pdf\DocumentPdfService(),
                $settingService,
                $rentalBookingAudit,
                // The photos' 1 600 px copies its PDF embeds, never stored (#989).
                new \Modules\Rental\Service\InventoryPhotoRenderer($fileRepository, $storagePath),
                // Signed by the manager's own account, « Mémoriser » in the
                // same transaction, the act in the journal (#989, lot E)...
                $personalSignatureService,
                $journalService,
                // ...and the signing account told (decision Q1).
                $notificationService
            ),
            // What the site sent the renter, on « Courrier » (#720, step 2).
            new \Modules\Rental\Repository\RentalSentEmailRepository($pdo, $encryptionService),
            // A signer is named by their account, not by a totem (#825).
            new \Modules\Rental\Document\SignerName($userAccountRepo),
            // The guarded closure and the unrecovered one (#980).
            $rentalClosureService,
            // Every reading and incident photo is re-encoded before it is
            // stored — no EXIF, no GPS, HEIC read only where Imagick can —
            // and gets its thumbnail (#989).
            \Core\Image\PhotoNormalizer::forThisServer(),
            $imageVariantService,
            // A superadmin's actions are named by their account (#1355, D3).
            $rentalBookingAudit,
            $userAccountRepo,
            // Whether the AI helpers are offered at all (#1836).
            $rentalAiAssistant,
            // « Écrire au locataire », « Marquer comme lu / non lu » and the
            // unread counts, unit-wide (#1966, lot C).
            $rentalThreadService
        )
    );
    // The three AI helpers of the booking's managers (#1836): proposals
    // only, nothing stored (§6.36).
    $frontController->registerController(
        \Modules\Rental\Controller\RentalAiController::class,
        new \Modules\Rental\Controller\RentalAiController(
            $twig,
            $rentalAuthorizationService,
            $scoutYearResolver,
            $rentalAssetRepository,
            $rentalBookingRepository,
            $rentalAiAssistant,
            new \Modules\Rental\Service\RentalAiAdvisor(
                $rentalAiAssistant,
                new \Modules\Rental\Repository\RentalPricingRepository($pdo),
                $rentalCommunicationService,
                new \Modules\Rental\Repository\RentalSentEmailRepository($pdo, $encryptionService),
                $rentalThreadService,
                $rentalJourneyService,
                $rentalBookingRepository
            )
        )
    );
    $frontController->registerController(
        \Modules\Rental\Controller\RentalRequestController::class,
        new \Modules\Rental\Controller\RentalRequestController(
            $twig,
            $rentalAssetRepository,
            $rentalBookingService,
            $rentalAvailabilityService,
            $rentalPricingService,
            $rentalBookingMailService,
            $rentalManagerService,
            $scoutYearService,
            $humanCheckService,
            $settingService,
            $rentalOperationsService,
            // The form carries the version of the conditions it shows, and a
            // submission is accepted against that version only (issue #494).
            $rentalConditionsService,
            // The renter's own ICS feed (§6.32): only the generator is
            // borrowed from `calendar`, never a calendar row. Without the
            // module the link simply is not offered.
            $calendarIcsBuilderForOthers,
            $calendarIcsBuilderForOthers !== null
                ? new \Modules\Rental\Calendar\RenterFeedBuilder(
                    (string) ($settingService->get('base_url') ?: ''),
                    (string) ($settingService->get('short_name') ?: '')
                )
                : null,
            // « Nouvelle demande de location » (#708, IT-05): a notification
            // to the asset's reachable managers, the Staff d'U when none.
            $notificationService,
            $rentalManagerRecipients,
            // The renter sends their signed copy and downloads the contract
            // signed by both parties (#708, IT-16).
            $rentalSignedContractService,
            $rentalDocumentService,
            $uploadHandler,
            $rentalContractValidity,
            // How to pay, with the SEPA QR, on the renter's page (#927).
            paymentService: $rentalPaymentService,
            // The decided incidents, and that one is being assessed (#980).
            stayService: $rentalStayService,
            // Managers who could not be told of a request are said (#1221).
            journalService: $journalService,
            // A double tap on the request form is one request (#2217).
            creations: $creationGuard,
            sentEmails: new \Modules\Rental\Repository\RentalSentEmailRepository($pdo, $encryptionService),
            // The privacy policy the renter takes note of, and its archived
            // version the booking cites (chantier RGPD, IT-06).
            privacyPolicy: $privacyPolicyService,
            // « Envoyer un message » from the tracking page (#1966, lot C).
            threadService: $rentalThreadService
        )
    );

    // The hourly hold-expiry poller is seeded by the SHARED composition
    // root (public/scheduler-bootstrap.php), with its two sisters — it
    // used to be seeded here, in this file's own body, which the crontab
    // entry point never reaches.

    // The daily reminder pass (§6.29) and the retention purge (§6.35) are
    // auto-resolved from the manifest like any other task: each builds its
    // full service itself from the TaskContext, reaching Finance and
    // inbound_mail through TaskContext::getOptional() — one construction,
    // identical under the poor man's cron and a real crontab (the drift
    // where a crontab-run reminder pass said nothing about money is gone).
    // Their first occurrences are seeded by the shared scheduler bootstrap.

    // Menu hook (Core\Module\MenuEntryProvider) — the "Locations" index and
    // one entry per pinned public asset in "Notre unité", plus "Mes
    // locations" in "Espace membres" for an actual manager. Public entries,
    // so the hook runs for an anonymous visitor too and the email is passed
    // as null rather than the block being skipped. Same rebuild-and-
    // re-derive dance as the registration block above; see
    // Core\View\DynamicMenuRegistrar for why it cannot happen earlier.
    // The « gestionnaires d'un bien » tip audience (§8.95, #1813) — the
    // same question as the menu entry below, for the management topics
    // whose `audience: rental.asset_manager` keeps them from every other
    // identified account.
    $rentalHelpAudienceProvider = new \Modules\Rental\Service\RentalHelpAudienceProvider(
        $rentalAuthorizationService,
        $userAccountRepo,
        $rentalCurrentYearId
    );
    $helpAudienceRegistry->register('rental', $rentalHelpAudienceProvider);
    $rentalMenuHookService = new \Modules\Rental\Service\RentalMenuHookService(
        $rentalAssetRepository,
        $rentalAuthorizationService,
        $rentalCurrentYearId
    );
    $rentalMenuEntries = $dynamicMenuRegistrar->register(
        $menuBuilder,
        [$rentalMenuHookService],
        AuthSession::isAuthenticated() ? AuthSession::getEmail() : null
    );
    if ($rentalMenuEntries !== []) {
        $menus = $menuBuilder->build();
        $twig->addGlobal('menus', $menus);

        $rentalMenuActive = $dynamicMenuRegistrar->resolveActive(
            $rentalMenuEntries,
            $currentPath,
            $activeMenuId,
            $activePageUrl,
            $bestMatchLength
        );
        $activeMenuId = $rentalMenuActive['menuId'];
        $activePageUrl = $rentalMenuActive['pageUrl'];
        $bestMatchLength = $rentalMenuActive['matchLength'];
        $twig->addGlobal('active_menu_id', $activeMenuId);
        $twig->addGlobal('active_page_url', $activePageUrl);
    }
}

// Leadership ("Encadrement") — four read-only admin pages built entirely
// from core tables, plus the member page's own training-path card through
// Core\Module\FormationPathProvider (ARCHITECTURE.md §7.4/§8.65). The
// module stores nothing but its formation-level vocabulary mapping, so
// there is no cache to warm here and nothing to invalidate after an
// import.
if ($isEnabled('leadership')) {
    \Core\Debug\RequestTimeline::mark('module_leadership');
    $leadershipRepository = new \Modules\Leadership\Repository\LeadershipRepository($connection, $encryptionService);
    $leadershipMappingRepository = new \Modules\Leadership\Repository\FormationLevelMappingRepository($connection);
    $leadershipResolver = new \Modules\Leadership\Service\FormationLevelResolver();
    $leadershipObligationsService = new \Modules\Leadership\Service\ObligationsService(
        new \Modules\Leadership\Service\CandidateDetector()
    );

    // The vocabulary mapping predates the BACV and Woodbadge boxes, so
    // every decision a unit had already recorded says « brevet » and
    // nothing says which one (roadmap IT-19). MigrationRunner is DDL-only,
    // so this reclassification runs here, once, behind an internal
    // settings flag — see Service\FormationStepMigration for why the call
    // site is a page load rather than a configuration screen.
    (new \Modules\Leadership\Service\FormationStepMigration(
        $leadershipMappingRepository,
        $settingService,
        $journalService
    ))->runOnce();

    // One journal entry per import listing the formation wordings the site
    // did not understand (Core\Import\DeskImportListener, §7.4) — counts
    // only, never a member.
    $deskImportListeners->register(new \Modules\Leadership\Service\LeadershipDeskImportListener(
        $leadershipRepository,
        $leadershipMappingRepository,
        $leadershipResolver,
        $journalService
    ));

    $frontController->registerController(
        \Modules\Leadership\Controller\LeadershipController::class,
        new \Modules\Leadership\Controller\LeadershipController(
            $twig,
            $leadershipRepository,
            $leadershipMappingRepository,
            $leadershipResolver,
            new \Modules\Leadership\Service\TrainingService(
                $leadershipRepository,
                $sectionService,
                $memberYearService,
                new \Modules\Leadership\Service\SupervisionCalculator()
            ),
            $leadershipObligationsService,
            new \Modules\Leadership\Service\StewardService($leadershipRepository, $leadershipObligationsService),
            $scoutYearResolver,
            $editableContentService,
            $journalService,
            // Null when mass_mail is off: the lists then offer no draft.
            $massMailDraftForOthers
        )
    );

    $attentionProviders[] = new \Modules\Leadership\Service\LeadershipAttentionProvider(
        $leadershipRepository,
        new \Modules\Leadership\Service\StewardService($leadershipRepository, $leadershipObligationsService),
        $leadershipMappingRepository,
        $leadershipResolver
    );

    $frontController->registerController(
        \Modules\Leadership\Controller\FormationMappingController::class,
        new \Modules\Leadership\Controller\FormationMappingController(
            $twig,
            $leadershipMappingRepository,
            $journalService
        )
    );

    // The public reading of a Desk formation wording, for whoever else
    // needs one (§7.5). `fees` is the one consumer today: its federation
    // invoice check used to answer the same question with a heuristic of
    // its own that did not know about the BACV.
    $leadershipFormationLevels = new \Modules\Leadership\Service\FormationLevelApi(
        $leadershipMappingRepository,
        $leadershipResolver
    );

    $moduleHooks->register(
        \Core\Module\FormationPathProvider::class,
        new \Modules\Leadership\Service\MemberFormationPathService(
            $leadershipRepository,
            $leadershipMappingRepository,
            $leadershipResolver
        )
    );
}

if ($isEnabled('fees')) {
    // A merge brings the people matched on a federation invoice along (issue #1462).
    $registerMemberMergeListener(new \Modules\Fees\Service\FeesMergeListener(
        new \Core\Member\Duplicate\MergeRowRepository($pdo),
        $journalService
    ));
    \Core\Debug\RequestTimeline::mark('module_fees');
    $feesImportRepo = new \Modules\Fees\Repository\FeesImportRepository($pdo);
    $feesIgnoredHouseholdRepo = new \Modules\Fees\Repository\IgnoredHouseholdRepository($pdo, $encryptionService);
    $feesTariffService = new \Modules\Fees\Service\HouseholdTariffService(
        new \Modules\Fees\Repository\HouseholdTariffRepository($pdo),
        $feeCategoryRepo
    );

    $feesTariffConfiguration = new \Modules\Fees\Service\TariffConfigurationService(
        $feesTariffService,
        $feeCategoryRepo,
        $settingService
    );
    $feesAccuracyService = new \Modules\Fees\Service\FeeAccuracyService(
        $householdService,
        new \Modules\Fees\Repository\HouseholdDetailRepository($pdo, $encryptionService),
        $feesTariffService,
        $feesIgnoredHouseholdRepo,
        $feeCategoryRepo,
        $rosterSnapshotRepository,
        $feesTariffConfiguration,
        $scoutYearService
    );

    $frontController->registerController(
        \Modules\Fees\Controller\FeesController::class,
        new \Modules\Fees\Controller\FeesController(
            $twig,
            $rosterSnapshotRepository,
            $feesImportRepo,
            $scoutYearResolver
        )
    );
    $frontController->registerController(
        \Modules\Fees\Controller\FeeAccuracyController::class,
        new \Modules\Fees\Controller\FeeAccuracyController(
            $twig,
            $feesAccuracyService,
            $feesTariffService,
            $feesIgnoredHouseholdRepo,
            $householdService,
            $feesImportRepo,
            $feeCategoryRepo,
            $scoutYearResolver,
            $journalService,
            // Optional dependency on llm_connector (ARCHITECTURE.md §7.5):
            // $llmConnectorForOthers is already null when that module is
            // disabled, and the service then answers isAvailable() false —
            // « Chercher les montants » is simply not rendered on the
            // barème and its route refuses.
            new \Modules\Fees\Service\FederalScaleLookupService(
                $llmConnectorForOthers,
                $settingService,
                $journalService
            ),
            // The federal scale shipped in modules/fees/data (issue #355),
            // proposed only for unsaved rows and its own season.
            new \Modules\Fees\Service\ShippedScaleService($feesTariffService),
            $feesTariffConfiguration
        )
    );

    $attentionProviders[] = new \Modules\Fees\Service\FeesAttentionProvider($feesAccuracyService);

    // Api\FeeAccuracySummaryProvider (ARCHITECTURE.md §7.5), the module's
    // first public contract: « Justesse des tarifs » as counts for an
    // explicit scout year, for the "Année scoute" workflow's fees step. The
    // same report as the attention point above, never a second reading.
    // Null outside this block, which is what drops that step.
    $feesAccuracySummary = new \Modules\Fees\Service\FeeAccuracySummaryService($feesAccuracyService);

    $feesInvoiceRepo = new \Modules\Fees\Repository\InvoiceRepository($pdo);
    $feesSnapshotRepo = $rosterSnapshotRepository;
    $feesVerification = new \Modules\Fees\Service\InvoiceVerificationService(
        $feesInvoiceRepo,
        $feesSnapshotRepo,
        $feesTariffService,
        $sectionService,
        new \Modules\Fees\Repository\HouseholdDetailRepository($pdo, $encryptionService),
        $feesTariffConfiguration,
        $scoutYearService,
        // With leadership enabled, a brevet is what that unit decided one
        // is; without it, the detector's own fallback reading (§7.5).
        new \Modules\Fees\Service\BrevetDetector($leadershipFormationLevels)
    );
    $frontController->registerController(
        \Modules\Fees\Controller\InvoiceController::class,
        new \Modules\Fees\Controller\InvoiceController(
            $twig,
            new \Modules\Fees\Service\InvoiceImportService(
                new \Modules\Fees\Invoice\InvoiceReader(
                    new \Core\File\PdfTextExtractor(),
                    new \Modules\Fees\Invoice\InvoiceParser()
                ),
                $feesInvoiceRepo,
                new \Modules\Fees\Repository\InvoiceMemberMatchRepository($pdo, $encryptionService),
                $feesSnapshotRepo,
                $sectionService,
                $journalService,
                // The season an issue date falls in (issue #1468).
                $scoutYearService
            ),
            new \Modules\Fees\Service\InvoiceSeasonService($feesInvoiceRepo),
            $feesVerification,
            $feesInvoiceRepo,
            $feesSnapshotRepo,
            $feesImportRepo,
            $scoutYearResolver,
            $linkedMemberIds,
            $journalService,
            // Optional (ARCHITECTURE.md §7.5): null whenever finance is off,
            // and the "conserver le PDF" control simply is not rendered.
            $expenseReceiptProvider
        )
    );
    $frontController->registerController(
        \Modules\Fees\Controller\InvoiceReportController::class,
        new \Modules\Fees\Controller\InvoiceReportController(
            $twig,
            $feesInvoiceRepo,
            $feesVerification,
            $scoutYearResolver,
            $journalService
        )
    );
}

// An emptied calendar can be imported again (issue #2112). Wired whether or
// not the module is enabled, for the reason given at the presences' event
// cleanup above: a disabled module keeps its tables.
$calendarEmptyingRegistry?->registerCleanup(new \Modules\DataMigration\Service\ImportedEventForgetter(
    new \Modules\DataMigration\Repository\ItemMappingRepository($pdo),
    static fn (): bool => $moduleRegistryRepo->findByModuleId('data_migration') !== null
));
// The titles imported before the feeds wrote the calendar's name themselves
// (#2264), cleaned once behind an internal settings flag — for a disabled
// module too, for the same reason.
$calendarImportedTitleCleanup?->runOnce(new \Modules\DataMigration\Service\ImportedEventSource(
    new \Modules\DataMigration\Repository\ItemMappingRepository($pdo),
    static fn (): bool => $moduleRegistryRepo->findByModuleId('data_migration') !== null
));

// Data migration (chantier « Migration de données »). Placed after every
// module whose data an import writes, so their Api\ write contracts are in
// scope: each import is registered by ONE line below, built with
// `$its…ForOthers ?? null`, and the registry offers it only while its
// target module is enabled (Importer::requiredModule()).
if ($isEnabled('data_migration')) {
    \Core\Debug\RequestTimeline::mark('module_data_migration');
    $dataMigrationImporters = new \Modules\DataMigration\Importer\ImporterRegistry(
        static fn (string $moduleId): bool => $isEnabled($moduleId)
    );
    // One line per import (vague 2 of the chantier), kept alphabetical by key:
    // $dataMigrationImporters->add(new \Modules\DataMigration\Importer\…Importer(…));
    $dataMigrationSections = new \Modules\DataMigration\Service\SectionByDeskCode($sectionService);
    $dataMigrationImporters->add(new \Modules\DataMigration\Importer\NewsHistoryImporter(
        $newsImportWriterForOthers ?? null,
        new \Modules\DataMigration\Repository\ItemMappingRepository($pdo)
    ));
    $dataMigrationImporters->add(new \Modules\DataMigration\Importer\IcsCalendarImporter(
        $calendarImportWriterForOthers ?? null,
        $urlMetadataFetcher
    ));
    $dataMigrationImporters->add(new \Modules\DataMigration\Importer\CampPlacesImporter(
        $campsPlaceImportWriterForOthers ?? null
    ));
    $dataMigrationImporters->add(new \Modules\DataMigration\Importer\EmailHistoryImporter(
        $massMailHistoryImportForOthers ?? null,
        $memberRepo,
        new \Core\Security\HtmlSanitizer()
    ));
    $dataMigrationImporters->add(new \Modules\DataMigration\Importer\FinanceMovementNotesImporter(
        $financeMovementNoteImportForOthers ?? null
    ));
    $dataMigrationImporters->add(new \Modules\DataMigration\Importer\PaymentCampaignsImporter(
        $financeCampaignImportForOthers ?? null,
        $memberRepo,
        new \Modules\DataMigration\Repository\ItemMappingRepository($pdo)
    ));
    $dataMigrationImporters->add(new \Modules\DataMigration\Importer\MemberPhotosImporter(
        $memberRepo,
        new \Core\Photo\ImportedMemberPhotoWriter(
            $photoIngestionService,
            new MemberPhotoRepository($pdo),
            $attachedFileRemover
        )
    ));
    $dataMigrationImporters->add(new \Modules\DataMigration\Importer\MemberEmailsImporter(
        $memberRepo,
        new \Core\Member\ImportedMemberEmailWriter($memberEmailRepository, $journalService),
        new \Modules\DataMigration\Repository\ItemMappingRepository($pdo)
    ));
    $dataMigrationImporters->add(new \Modules\DataMigration\Importer\GalleryLinksImporter(
        $galleryExternalAlbumWriterForOthers ?? null,
        $dataMigrationSections,
        $linkPreviewService
    ));
    $dataMigrationImporters->add(new \Modules\DataMigration\Importer\RegistrationRequestsImporter(
        $registrationRequestImportForOthers ?? null,
        $scoutYearService,
        new \Modules\DataMigration\Service\SectionByDeskCode($sectionService),
        new \Core\Import\MemberRepository($pdo),
        new \Core\Import\FeeCategoryRepository($pdo)
    ));

    $dataMigrationRuns = new \Modules\DataMigration\Repository\RunRepository($pdo, $encryptionService);
    $dataMigrationStorage = new \Modules\DataMigration\Service\UploadStorage($storagePath);
    $dataMigrationYears = new \Modules\DataMigration\Service\MissingScoutYears($scoutYearService);
    $frontController->registerController(
        \Modules\DataMigration\Controller\DataMigrationController::class,
        new \Modules\DataMigration\Controller\DataMigrationController(
            $twig,
            $dataMigrationImporters,
            new \Modules\DataMigration\Service\RunService(
                $dataMigrationRuns,
                new \Modules\DataMigration\Service\ImportEngine(
                    $pdo,
                    $dataMigrationRuns,
                    new \Modules\DataMigration\Repository\ItemMappingRepository($pdo),
                    $dataMigrationYears,
                    $dataMigrationStorage,
                    new \Modules\DataMigration\Manifest\ManifestReader(),
                    $journalService
                ),
                $dataMigrationYears,
                $dataMigrationStorage,
                new \Core\File\ChunkedUploadStore($storagePath, $diskBudget),
                $journalService
            ),
            $moduleManager->getEnabledModuleNames()
        )
    );

    // seed() and not rearm(): this runs on every request (§8.5).
    $schedulerService->seed(
        \Modules\DataMigration\Task\PurgeUploadsHandler::MODULE_ID,
        \Modules\DataMigration\Task\PurgeUploadsHandler::TASK_KEY,
        \Modules\DataMigration\Task\PurgeUploadsHandler::REFERENCE,
        new DateTimeImmutable()
    );
}

// Re-registers MemberController (and its MemberPageService) with
// whichever optional providers are available — mass_mail's "Communications
// récentes", gallery's "Galeries photos", trombinoscope's section-
// responsable lookup (via $sectionResponsableProvider, ARCHITECTURE.md
// §7.4), calendar's next-upcoming-event lookup (via $calendarEventLookupForOthers),
// leadership's own training path (via $formationPathProvider), and
// finance's "ce qu'il reste à payer" block (via $memberPaymentProvider);
// each
// stays null when its module is disabled and the corresponding page block
// just doesn't render. Placed after every one of those modules' blocks
// above so their repositories/services are in scope.
if (
    $isEnabled('mass_mail')
    || $isEnabled('gallery')
    || $isEnabled('calendar')
    || $isEnabled('trombinoscope')
    || $isEnabled('leadership')
    || $isEnabled('finance')
    || $isEnabled('official_documents')
) {
    $massMailQueryForMember = $isEnabled('mass_mail')
        ? new \Modules\MassMail\Service\MassMailQueryService(
            $massMailTargetRepo,
            $massMailAudienceRepo,
            new \Modules\MassMail\Service\MergeRenderer()
        )
        : null;
    $galleryAlbumProviderForMember = $isEnabled('gallery')
        ? new \Modules\Gallery\Service\GalleryMemberQueryService(
            $galleryAlbumRepo,
            $galleryMediaRepo,
            $galleryMediaService,
            $sectionService,
            $scoutYearService
        )
        : null;

    $memberPageService = new \Core\Member\MemberPageService(
        $sectionService,
        $memberService,
        $badgeRepository,
        $memberBadgeRepository,
        $ageBranchRepo,
        $memberDocumentService,
        $memberEmailService,
        $sectionDocumentService,
        new \Core\Member\PrivateDocumentYears($scoutYearResolver, $scoutYearService),
        $moduleHooks,
        $massMailQueryForMember,
        $galleryAlbumProviderForMember,
        $calendarEventLookupForOthers,
        $memberOfficialDocumentsProvider,
    );

    $frontController->registerController(
        MemberController::class,
        new MemberController(
            $twig,
            $memberService,
            $memberYearService,
            $journalService,
            $memberPageService,
            $departureService,
            $sectionStaffAuthorizationService,
            $scoutYearResolver
        )
    );
}

// The admin member page, registered here rather than with the other core
// controllers above for the same reason MemberController is: two of its
// blocks come from optional modules — finance's open and closed payments,
// registration's origin link, and the three « parcours » hooks
// (leadership's training path, camps' stays, groups' memberships) — and
// none of them is in scope until those modules' blocks have run. Each
// stays null when its module is disabled, and the corresponding block is
// then not built at all.
$frontController->registerController(
    MemberSearchController::class,
    new MemberSearchController(
        $twig,
        $memberSearchService,
        $memberService,
        $scoutYearResolver,
        $memberYearService,
        $departureService,
        $memberExportRowBuilder,
        $memberExportService,
        $journalService,
        new \Core\Member\AdminMemberPageService(
            $memberBadgeRepository,
            $memberPhotoService,
            $sectionMembershipRepository,
            $sectionService,
            $scoutYearService,
            $memberEmailRepository,
            $memberDocumentService,
            $moduleHooks,
            // Which shown address the site has suspended after repeated
            // bounces (issue #1497) — the same service, and so the same
            // proof-of-control rule, as the member's own page.
            $memberEmailService,
            // The « Protection des données » card (chantier RGPD, IT-06).
            $policyAcknowledgementRepository
        ),
        $memberYearRepo,
        new \Core\Member\MemberNoteService(
            new \Core\Member\MemberNoteRepository($pdo, $encryptionService, $userAccountRepo),
            $journalService
        ),
        $memberDocumentService,
        new \Core\Member\MemberDocumentMailer($mailService, $encryptedFileStorageService, $storagePath),
        $settingService,
        // The one predicate the « Année dans la branche » card and the write
        // behind it both ask, so the buttons are never offered where saving
        // would answer 403.
        $sectionStaffAuthorizationService,
        // The « Connexion » card (issue #2261, decision D16).
        $memberSignInService
    )
);

// The contact card of one member (ARCHITECTURE.md §8.115) — the « Ajouter
// à mes contacts » button of the page registered just above, and nothing
// else on the site: same `admin` floor, same page, same two routes.
$frontController->registerController(
    \Core\Contact\Controller\MemberContactController::class,
    new \Core\Contact\Controller\MemberContactController(
        $twig,
        $memberService,
        new \Core\Contact\ContactCardService(
            new \Core\Contact\Repository\ContactCardRepository($connection),
            $settingService,
            $memberEmailRepository,
            new \Core\Contact\ContactPhotoResolver(
                $memberPhotoService,
                $fileRepository,
                $imageVariantService,
                $storagePath
            )
        ),
        new \Core\Contact\VCardBuilder(),
        new \Core\Contact\ContactQrCodeBuilder(),
        $journalService
    )
);

// File access (/files/{id}) — built here, deliberately last, because
// FileAccessGuard's ownership-checker registry must be complete before it
// is constructed: it is immutable (no setter, no addOwnershipChecker())
// and a module contributes its own checker by appending to
// $fileOwnershipCheckers from inside its own getEnabledModuleIds() block,
// every one of which runs above this point. FileController is the only
// consumer of the guard, so nothing earlier needs it. $linkedMemberIds was
// snapshotted where $linkedMembers is first resolved, well before the menu
// re-resolves it.
// Built here, after every module block, for the same reason the file
// access guard below is: the registry has to be complete first.
$frontController->registerController(
    \Core\Http\Controller\AttentionController::class,
    new \Core\Http\Controller\AttentionController(
        $twig,
        new \Core\Attention\AttentionService($attentionProviders),
        $scoutYearResolver,
        $router
    )
);

$frontController->registerController(
    \Core\Http\Controller\DuplicateMemberController::class,
    new \Core\Http\Controller\DuplicateMemberController(
        $twig,
        $duplicateMemberRepository,
        $memberMergeService,
        new \Core\Import\ImportReportRepository($pdo, $encryptionService),
        $scoutYearResolver,
        $duplicateMemberDetector,
        $journalService,
        $moduleManager->getEnabledMemberMergeStays()
    )
);

$fileAccessGuard = new FileAccessGuard(
    $fileRepository,
    Role::fromString($currentRole),
    $linkedMemberIds,
    $fileOwnershipCheckers,
    AuthSession::getUserAccountId()
);
$fileController = new FileController(
    $twig,
    $fileAccessGuard,
    $storagePath,
    $encryptedFileStorageService,
    $imageVariantService
);
$fileController->setJournalService($journalService);
$frontController->registerController(FileController::class, $fileController);
$frontController->registerController(
    \Core\Http\Controller\HeldDocumentController::class,
    new \Core\Http\Controller\HeldDocumentController($twig, $heldDocumentService)
);

// Gallery media serving (/gallery/media/{id}/{size}) — GalleryController
// built here, deliberately last, for the same reason as FileController
// just above: Service\DelegatedAlbumAccessRegistry must be complete
// before serveMedia() can safely consult it, and every module block that
// might append to $galleryDelegatedAlbumAccessCheckers runs above this
// point. Guarded by isset(): gallery might be disabled, in which case none
// of its variables exist and there is nothing to register.
if (isset(
    $galleryAlbumService,
    $galleryMediaService,
    $galleryMediaRepo,
    $galleryLocationService,
    $galleryFfmpegAvailability
)) {
    $galleryDelegatedAlbumAccessRegistry = new \Modules\Gallery\Service\DelegatedAlbumAccessRegistry(
        $galleryDelegatedAlbumAccessCheckers
    );
    $galleryDelegatedAlbumDescriberRegistry = new \Modules\Gallery\Service\DelegatedAlbumDescriberRegistry(
        $galleryDelegatedAlbumDescribers
    );
    // Registered here rather than with gallery's other controllers, for the
    // same reason: its storage page lists delegated albums, and the
    // describers that name them are contributed by module blocks above.
    $frontController->registerController(
        \Modules\Gallery\Controller\GalleryConfigController::class,
        new \Modules\Gallery\Controller\GalleryConfigController(
            $twig,
            $settingService,
            $galleryFfmpegAvailability,
            $journalService,
            $storageLocationService,
            $galleryLocationService,
            $storageLocationRepository,
            $galleryAlbumService,
            $galleryDelegatedAlbumDescriberRegistry
        )
    );
    $frontController->registerController(
        \Modules\Gallery\Controller\GalleryController::class,
        new \Modules\Gallery\Controller\GalleryController(
            $twig,
            $galleryAlbumService,
            $galleryMediaService,
            $galleryMediaRepo,
            $memberService,
            $sectionService,
            $scoutYearService,
            $storageBackendFactory,
            $storageLocationService,
            $galleryLocationService,
            new \Modules\Gallery\Service\ZipDownloadLimiter(
                new \Modules\Gallery\Repository\ZipDownloadRepository($pdo)
            ),
            $journalService,
            $galleryDelegatedAlbumAccessRegistry,
            $linkedMemberIds,
            $storagePath . '/temp'
        )
    );
}

// Scout year transition workflow — registered here, after every module
// block, rather than next to the other core controllers: the "Année
// scoute" page is fed by two optional modules at once (registration, for
// the veto and the Passage/Départs steps, and calendar, for the
// éphémérides step), and both are wired above. Registering it earlier and
// re-registering it inside each module block would have made the page's
// contents depend on which module happened to be enabled last.
//
// Every module provider below is null when its module is off
// (ARCHITECTURE.md §7.5); Core\ScoutYear\ScoutYearTransitionService then
// drops the steps that module owns and never asks their check. One check
// per step key (Core\ScoutYear\Step\Check) — the engine refuses to render
// a step whose check is not wired here.
$scoutYearTransitionStepRepository = new \Core\ScoutYear\ScoutYearTransitionStepRepository($pdo);
$scoutYearTransitionService = new \Core\ScoutYear\ScoutYearTransitionService(
    $scoutYearTransitionStepRepository,
    $importJournalRepo,
    $journalRepo,
    $scoutYearService,
    $userAccountRepo,
    $settingService,
    [
        new \Core\ScoutYear\Step\Check\DeparturesStepCheck(
            $registrationScoutYearReview ?? null,
            $scoutYearTransitionStepRepository,
            $sectionService
        ),
        new \Core\ScoutYear\Step\Check\PassageStepCheck(
            $registrationScoutYearPreparation ?? null,
            $registrationScoutYearReview ?? null,
            $sectionService
        ),
        new \Core\ScoutYear\Step\Check\ConfirmRegistrationsStepCheck(
            $scoutYearAdminService,
            $registrationScoutYearReview ?? null
        ),
        // The responsable hook is the trombinoscope module's (§7.4),
        // registered in its block above; null without it, and the step
        // then says the responsable cannot be verified.
        new \Core\ScoutYear\Step\Check\DeskStaffStepCheck(
            $sectionService,
            $moduleHooks->getOptional(\Core\Module\SectionResponsableProvider::class)
        ),
        new \Core\ScoutYear\Step\Check\DeskMembersStepCheck($registrationScoutYearReview ?? null, $sectionService),
        new \Core\ScoutYear\Step\Check\ImportStepCheck($userAccountRepo),
        new \Core\ScoutYear\Step\Check\FeesStepCheck($feesAccuracySummary ?? null),
        new \Core\ScoutYear\Step\Check\PreviewStepCheck(),
        new \Core\ScoutYear\Step\Check\ActivateStaffStepCheck($scoutYearAdminService),
        new \Core\ScoutYear\Step\Check\EphemeridesStepCheck($calendarScoutYearEventCount ?? null, $sectionService),
        new \Core\ScoutYear\Step\Check\BadgesStepCheck(
            $sectionService,
            new \Core\Badge\BadgeHolderService($badgeRepository, $memberBadgeRepository, $sectionService),
            $badgeRepository
        ),
        new \Core\ScoutYear\Step\Check\TrombinoscopeStepCheck(
            $sectionService,
            new MemberPhotoRepository($pdo),
            $scoutYearService
        ),
        new \Core\ScoutYear\Step\Check\StaffPhotosStepCheck($sectionService, $sectionPhotoRepository),
        new \Core\ScoutYear\Step\Check\ActivatePublicStepCheck($scoutYearAdminService),
    ],
    $moduleManager->getEnabledModuleIds()
);
$frontController->registerController(
    ScoutYearController::class,
    new ScoutYearController(
        $twig,
        $scoutYearResolver,
        $scoutYearAdminService,
        $scoutYearService,
        $scoutYearTransitionService,
        $journalService
    )
);

// RGPD configuration controller
// The RGPD document is generated in the background — the job is minutes
// long, and the provider timeout is what an administrator used to see
// (Core\View\RgpdGenerationRunner). This runner is the PAGE's half: it
// queues a run and reports on it, and never generates anything itself.
// The one draft of the policy (issue #1756): the editor and the AI both
// write it, and only « Publier » makes it public.
$privacyPolicyDraftService = new \Core\Privacy\PrivacyPolicyDraftService($settingService);
$rgpdGenerationRunner = new \Core\View\RgpdGenerationRunner(
    // Already built, hooks attached — the page's own. The handler that
    // does the work builds its own equivalent in
    // public/scheduler-bootstrap.php, which is where every scheduler
    // registration lives (§8.17: two entry points, one wiring).
    static fn (): \Core\View\RgpdContentService => $rgpdContentService,
    $settingService,
    $schedulerService,
    $journalService,
    $privacyPolicyDraftService
);
$frontController->registerController(
    \Core\Http\Controller\PrivacyRetentionController::class,
    new \Core\Http\Controller\PrivacyRetentionController($twig, $schedulerTaskContext, $settingService)
);
// The register of processing activities (RGPD chantier, IT-08): the
// declarations through the context's privacy orchestrator — the notice's
// own selection, core and enabled modules —, the controller and the
// sub-processors through the notice's service, and the unit's own entries,
// encrypted, in two core tables.
$privacyRegisterService = new \Core\Privacy\Register\PrivacyRegisterService(
    $schedulerTaskContext->privacy(),
    $rgpdContentService,
    new \Core\Privacy\Register\RegisterComplementRepository($pdo, $encryptionService),
    new \Core\Privacy\Register\UnitProcessingRepository($pdo, $encryptionService),
    // A change the policy may have to follow is noted for the review in
    // the register's own transaction (IT-09).
    $privacyReviewService
);
$frontController->registerController(
    PrivacyRegisterController::class,
    new PrivacyRegisterController(
        $twig,
        $privacyRegisterService,
        $journalService,
        new \Core\Pdf\DocumentPdfService()
    )
);
// The annual review of the register and of the policy (RGPD chantier, IT-09).
$frontController->registerController(
    PrivacyReviewController::class,
    new PrivacyReviewController(
        $twig,
        $privacyReviewService,
        $privacyRegisterService,
        $privacyPolicyService,
        $journalService
    )
);
// The data-subject requests (RGPD chantier, IT-10), their copy of the data
// and their erasure (IT-11). Closing a request deletes its copy.
$privacyRequestService = new \Core\Privacy\Request\PrivacyRequestService(
    $privacyRequestRepository,
    new \Core\Privacy\PrivacySubjectRepository($pdo, $encryptionService),
    $userAccountRepo,
    $memberSearchService,
    new \Core\Privacy\Request\Copy\PrivacyExportRepository($pdo, $encryptionService),
    new \Core\Privacy\Request\Copy\PrivacyExportArchive($schedulerTaskContext->storagePath, $encryptionService)
);
$frontController->registerController(
    PrivacyRequestController::class,
    new PrivacyRequestController($twig, $privacyRequestService, $journalService)
);
$frontController->registerController(
    \Core\Http\Controller\PrivacyRequestCopyController::class,
    new \Core\Http\Controller\PrivacyRequestCopyController(
        $twig,
        $privacyRequestService,
        \Core\Privacy\Request\Copy\PrivacyExportService::fromContext($schedulerTaskContext),
        $journalService
    )
);
$frontController->registerController(
    \Core\Http\Controller\PrivacyRequestErasureController::class,
    new \Core\Http\Controller\PrivacyRequestErasureController(
        $twig,
        $privacyRequestService,
        \Core\Privacy\Request\PrivacyRequestErasureService::fromContext($schedulerTaskContext),
        $journalService
    )
);
$frontController->registerController(
    RgpdConfigController::class,
    new RgpdConfigController(
        $twig,
        $rgpdContentService,
        $settingService,
        $moduleManager,
        $journalService,
        $privacyPolicyService,
        $privacyPolicyDraftService,
        $rgpdGenerationRunner
    )
);

// Bypass RBAC for /setup routes ONLY while the site has no secrets yet —
// i.e. the first-run installer, where there is no database, no account and
// therefore nobody who could hold a role. Once initialized, every /setup
// route is reachable by its own role_min (superadmin) like any other, so a
// bypass here would not enable anything legitimate: it would only strip
// authentication off the installer, whose GET leaks db/smtp/admin settings
// and whose POST /setup/save rewrites database credentials and the admin
// email. The previous `allow_setup` config escape hatch did exactly that on
// a live site — an anonymous visitor could read /setup for a CSRF token and
// then re-point the install at their own database — so it is deliberately
// gone rather than merely defaulted to false.
if (!$secretManager->isInitialized()) {
    $frontController->setRbacBypassPrefix('/setup');
}

// « Le saviez-vous ? » (Core\Help\Discovery, ARCHITECTURE.md §8.95) —
// decided here, the last thing before dispatch, because only now has every
// enabled module both registered its topics and, in its own block above,
// its HelpAudienceProvider (#1813): before that, a topic kept to some
// accounts of a role would be offered to none of them.
//
// The whole decision is dialogForRequest()'s, not this file's: the
// account, the request method, the page, the unit's switch, the account's
// own delay, what it has already seen and, for a topic that names one,
// its audience. It answers null far more often than not, and the global is
// then never set at all — base.html.twig includes the partial only when it
// is there, the same server-side decision as the cookie banner rather than
// a class on markup that shipped anyway.
$helpDiscovery = $helpDiscoveryService->dialogForRequest(
    Role::fromString($currentRole),
    AuthSession::getUserAccountId(),
    $request->getMethod(),
    $request->getPath(),
    // Whether the cookie banner has been ANSWERED, either way — not
    // whether it was accepted. A tip must never stack on top of a
    // decision the site is asking for: see dialogForRequest().
    $cookieConsentService->hasConsented(),
    $profileComplete
);
if ($helpDiscovery !== null) {
    $twig->addGlobal('help_discovery', $helpDiscovery);
}

\Core\Debug\RequestTimeline::mark('services_ready');
/** @var \Core\Http\Response $response */
$response = \Core\Http\ErrorHandler::guard(static fn() => $frontController->handle($request));
\Core\Debug\RequestTimeline::mark('controller_dispatch_done');

// In the installed application a navigation never ends on a file: the
// file is put aside and the window gets a viewer page instead (issue
// #502, Core\File\Held\InstalledAppFileInterceptor — the conditions are
// in its docblock). Here, on the finished response, because this is the
// one place every answer passes whatever produced it: a link, a form, an
// address built in JavaScript, a route added next year.
//
// Wrapped, like everything in this tail (Tests\Architecture\
// ResponseTailCannotThrowTest): storing the file writes to the disk and
// the database. A failure costs the viewer, and the file is sent as it
// would have been before this existed — never the site.
try {
    $response = (new \Core\File\Held\InstalledAppFileInterceptor($heldDocumentService, $twig))->intercept(
        $request,
        $response,
        (string) session_id(),
        AuthSession::getUserAccountId(),
        new DateTimeImmutable()
    );
} catch (\Throwable $heldDocumentError) {
    error_log('Installed-app file interception failed: ' . $heldDocumentError->getMessage());
}

// A single-use answer (the copy of a privacy request) spends what it
// spends only here, once it is certain to leave: the interception above
// settles it when it accepts the file, and a refusal leaves it intact
// (issue #1748). Anything not settled yet is settled now. A hook that
// fails must never fall back to sending the file it was to guard: that
// would hand out a download that was never claimed.
try {
    $response = $response->settle();
} catch (\Throwable $settleError) {
    \Core\Http\ErrorHandler::handleThrowable($settleError);
    exit;
}

$response->setCspNonce($cspNonce);

// Photos served straight from an S3-compatible bucket need their origin
// explicitly allowed in img-src — computed for every configured location
// of that kind (there can be several at once), never hardcoded to one
// provider's hostname.
//
// Wrapped, and that is not defensive habit: this runs AFTER
// ErrorHandler::guard(), which only wraps the controller, and the
// response is already built. Reading these rows can throw — a row whose
// `type` this version does not know is refused rather than misread
// (StorageLocationRepository::hydrate()) — and unguarded, one such row
// would discard a finished response on EVERY route of the site,
// including the configuration page somebody would need to go and fix it.
//
// What a failure costs instead: an origin missing from img-src, so
// images served straight from a bucket are blocked by the browser and
// visibly do not load, while the site itself keeps working. The
// administrator meets the real error on the storage page, where it is
// raised inside the route boundary and says what is wrong.
// Nothing consumes a storage location on this installation — no gallery,
// nothing that renders an image from one — so there is no origin to
// allow and no reason to read the table. Asked of the registry, which
// answers from memory: `all()` would ASK each consumer, and each of those
// reads the database to reply, which is the cost being avoided.
try {
    if ($storageLocationConsumers->isEmpty()) {
        $storageLocationsForCsp = [];
    } else {
        $storageLocationsForCsp = $storageLocationRepository->findAll();
    }

    foreach ($storageLocationsForCsp as $locationForCsp) {
        $configForCsp = $locationForCsp->config;
        if (!$configForCsp instanceof \Core\Storage\Location\Config\ObjectStorageLocationConfig) {
            continue;
        }
        $originForCsp = \Core\Storage\Location\Backend\ObjectStorageBackend::servingOrigin(
            $configForCsp->endpoint,
            $configForCsp->bucket,
            $configForCsp->publicUrl
        );
        if ($originForCsp !== null) {
            $response->addImgSrcOrigin($originForCsp);
        }
    }
} catch (\Throwable) {
    // Deliberately silent, and deliberately not journalled: this is the
    // response-building tail, reached by every request, so a broken row
    // would write a journal line per page view.
}

// A map draws OpenStreetMap tiles, which are <img> from another origin —
// the CSP's img-src has to name it or every tile is blocked and the map is
// a grey box. Read from a variable set by the wiring block of whichever
// module draws a map (camps today), exactly like the gallery's S3 origin
// just above, rather than re-testing getEnabledModuleIds() here: this is
// the response-building tail, and a module-enabled test at this point
// reads as a per-module wiring block that arrives long after
// FileAccessGuard was built
// (Tests\Core\File\FileOwnershipCheckerWiringTest).
if (isset($mapTileOrigin)) {
    $response->addImgSrcOrigin($mapTileOrigin);
}

// The account scope the SESSION SERVING THIS RESPONSE is in — the same
// value the offline config carries, on the response itself.
//
// The service worker answers a navigation from its PERSISTED config,
// written by the postMessage of the PREVIOUS page: the first navigation
// after a scope change therefore reads and writes the previous account's
// content cache (issue #252). A session that expires in silence never
// goes through the logout form either, so nothing purged the old scope.
// This header is what lets the worker revalidate — it compares it with
// the scope it holds and, when they differ, refuses to write and drops
// the caches of the scope that is no longer the one being served.
//
// It names an opaque scope, never an identity: an account id the browser
// already has (it IS the session) or the literal 'guest'.
$response->setHeader(
    'X-Offline-Scope',
    AuthSession::isAuthenticated() ? (string) AuthSession::getUserAccountId() : 'guest'
);

\Core\Debug\RequestTimeline::mark('response_send_begin');
$response->send();
\Core\Debug\RequestTimeline::mark('response_send_done');

// session_start() holds an exclusive lock on the session file for the
// whole script lifetime unless released early — without this, any other
// request carrying the same session cookie (another tab, a background
// fetch, the next click) would queue up and block for as long as anything
// still running after the response takes, making one slow request look
// like every page load is stuck.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
\Core\Debug\RequestTimeline::mark('session_write_close_done');

// What the request handed over to run after its answer — the sign-in and
// « mot de passe oublié » e-mails (issue #1267). The session lock is already
// released above, so a slow SMTP connection holds nobody up, and the answer
// is closed first where the host can (fastcgi_finish_request); where it cannot,
// nothing was kept and this does nothing. It never throws.
$afterResponse->flush();

// How often an old link is still followed. Never throws; where the answer
// could not be finished first, it costs one UPDATE by primary key.
$redirectResolver->recordUse(new DateTimeImmutable());

// The application firewall counts what this answer says about its source
// (#2108): an address the site does not have, or a refused form. Nothing for
// an ordinary answer, and never for a signed-in person. No route is declared
// for HEAD: what a link checker or a monitor asks for that way answers 404
// although the page exists, and says nothing about who asks.
$firewall->recordOutcome(
    $response->getStatusCode() === 404
        && $request->getMethod() !== 'HEAD'
        && $frontController->getLastResolvedRoute() === null,
    \Core\Security\CsrfGuard::refusedThisRequest()
);

// The poor man's cron used to run here: a once-a-minute, visit-triggered
// scheduler slice followed by the journal cleanup and the two stale-artifact
// purges. It is gone. A real crontab is a requirement now — verified live on
// the setup page, and refused outright on a first install while it is not
// active (Scheduler\CronHealth, Http\Controller\SetupController::save()) —
// so public/cron.php is the ONE engine, and every one of those four jobs is
// something it already does on every pass (the scheduler pass, the journal
// cleanup, LoginThrottler::purgeStale(), PdfThumbnailCache::purgeStale()).
// Nothing was lost, and a visitor no longer pays for background work that a
// per-minute crontab does on time. See ARCHITECTURE.md § 8.5.

// The browser's own statement of how it loaded the page (#751). api.js
// adds Core\Http\InsecureBrowserAccess::HEADER to every same-origin
// request; a « not secure » is kept while HTTPS is required, at most once
// a quarter of an hour, from any visitor — a page in clear has no session
// to require (the class docblock says why that is safe enough). Past
// send() and session_write_close(), like everything below: the visitor
// whose request carries it never waits for the write.
if (\Core\Http\InsecureBrowserAccess::reportsInsecure($_SERVER)) {
    (new \Core\Http\InsecureBrowserAccess($settingService))->observe($_SERVER, time());
}

// The two operational checks that CANNOT live in the daily task
// (Core\Alert, §8.99). CronSilenceCheck cannot, because a cron that has
// stopped never runs the task that would notice it — an alert about the
// engine cannot live inside the engine. HttpsCheck should not, because
// its reading changes state at a precise hour (24 h after the last
// insecure browser access) and the daily task would notice a day late.
//
// Placed HERE, past send() and session_write_close(), for the same reason
// the poor man's cron was removed from this spot and Fréquentation sits
// below: a visitor must not pay for background work. Core\Alert\
// RequestBoundChecks throttles it to one evaluation per quarter of an
// hour, so the ordinary request cost is a single stat().
if ($operationalRequestChecks->due()) {
    // Claimed before the run, not after — see markRun()'s docblock.
    $operationalRequestChecks->markRun();

    (new \Core\Alert\OperationalAlertService(
        new \Core\Alert\OperationalAlertRepository($pdo),
        $notificationService,
        $journalService
    ))->run([
        new \Core\Alert\Check\CronSilenceCheck(new \Core\Scheduler\CronHealth($storagePath, $settingService)),
        new \Core\Alert\Check\HttpsCheck(new \Core\Http\InsecureBrowserAccess($settingService)),
    ]);

    // The web PHP's exact versions (issue #1358), for the weekly host
    // security check, which runs in the cron and must never take the
    // cron's PHP_VERSION for the site's. Constants and one in-memory call;
    // the cost is this quarter-hourly settings write. Best effort, its
    // registration included: record() declares the setting itself, inside
    // the same catch, so nothing here can fail the response tail.
    \Core\Maintenance\Health\Security\WebRuntimeFacts::record($settingService, time());
}

// Fréquentation (§8.93): one counter incremented for one page view, and
// only for a page view — Modules\UsageStats\Service\PageViewPolicy drops
// everything else before a connection is even used. Placed HERE, past
// send() and session_write_close(), for the exact reason the poor man's
// cron was removed from this spot: a visitor must not pay for it. The
// route PATTERN is what is counted (`/members/{id}`, never `/members/42`),
// which is why it comes from the resolved route rather than from the URL.
//
// `User-Agent` is READ to drop crawlers and never stored anywhere, and no
// account id, member id, session or address reaches this call at all —
// only a role, flattened to one of three audiences.
if ($usageStatsRecorder !== null) {
    $usageStatsRoute = $frontController->getLastResolvedRoute();
    $usageStatsHeaders = array_change_key_case($response->getHeaders(), CASE_LOWER);

    $usageStatsRecorder->record(
        $request->getMethod(),
        $usageStatsRoute?->path,
        $usageStatsRoute === null ? null : $router->getModuleForPath($usageStatsRoute->path),
        $response->getStatusCode(),
        isset($usageStatsHeaders['content-type']) ? (string) $usageStatsHeaders['content-type'] : null,
        $response->getBodyFilePath() !== null,
        (string) $request->getServer('HTTP_USER_AGENT', ''),
        \Core\Security\Role::fromString(\Core\Security\AuthSession::getRole()),
        offlinePrecache: $request->getServer('HTTP_X_OFFLINE_PRECACHE') !== null
    );
}

// Debug timeline flush (?debug=1) — gated on an already-authenticated
// admin session rather than a shared secret: the operator triggering this
// is browsing the live site as themselves, and the alternative (a secret
// URL param anyone could replay) would make this a standing, unauthenticated
// way to force extra journal writes on every request. Written last, so a
// slow request shows up in the same timeline in full.
// Inside a measurement window every request is recorded, whoever sent it
// and up to the window's cap; outside one, only an admin's explicit
// ?debug=1. The window is re-checked here rather than remembered from
// the top of the file: a request that started inside it and ends after
// its close is still one of its requests, and the cap is what stops it.
if (\Core\Debug\RequestTimeline::isActive() && (
    (\Core\Debug\RequestTimeline::wasRequested() && \Core\Security\AuthSession::isAuthenticated()
        && in_array(\Core\Security\AuthSession::getRole(), ['admin', 'superadmin'], true))
    || (!\Core\Debug\RequestTimeline::wasRequested() && $measurementWindow->recordRequest())
)) {
    // The ROUTE PATTERN, never the URL: a path such as a personal
    // calendar feed's or a shared document's is the capability itself,
    // and this line is read by every admin and shipped in the support
    // package (Core\Debug\JournaledRequestPath).
    $timelineRoute = \Core\Debug\JournaledRequestPath::ofRoute(
        $frontController->getLastResolvedRoute(),
        $request->getPath()
    );
    \Core\Debug\RequestTimelineJournal::write(
        $journalService,
        \Core\Debug\RequestTimeline::wasRequested(),
        $request->getMethod(),
        $timelineRoute,
        \Core\Security\AuthSession::getRole(),
        \Core\Debug\RequestTimeline::getEntries(),
        \Core\Security\AuthSession::getUserAccountId()
    );
}
