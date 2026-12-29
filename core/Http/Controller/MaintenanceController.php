<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Database\AbandonedMigration;
use Core\Database\MigrationRunner;
use Core\Config\SettingService;
use Core\Exception\UserFacingMessage;
use Core\File\FileRepository;
use Core\Http\FlashMessage;
use Core\Database\SchemaFiles;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Maintenance\BackupRepository;
use Core\Maintenance\BackupService;
use Core\Maintenance\GitHubReleaseClient;
use Core\Maintenance\GitHubReleaseClientInterface;
use Core\Maintenance\Health\HostHealth;
use Core\Maintenance\Health\Security\HostSecurityScreen;
use Core\Maintenance\Health\Security\HostSecurityStore;
use Core\Maintenance\Health\Security\WebRuntimeFacts;
use Core\Maintenance\Task\CheckHostSecurityHandler;
use Core\Maintenance\Task\FullResetHandler;
use Core\System\CronExecutionFacts;
use Core\Maintenance\DevBranchObservation;
use Core\Maintenance\GitHubWebhookService;
use Core\Maintenance\LiveUpdateAttempt;
use Core\Maintenance\UpdateRequestGuard;
use Core\Maintenance\ReleaseInfo;
use Core\Maintenance\Remote\RemoteBackupDestination;
use Core\Maintenance\Remote\RemotePassphrase;
use Core\Maintenance\UpdateException;
use Core\Maintenance\UpdateHistory;
use Core\Maintenance\UpdateHistoryRepository;
use Core\Maintenance\Task\SendRemoteBackupHandler;
use Core\Storage\Location\StorageLocation;
use Core\Storage\Location\StorageLocationService;
use Core\Maintenance\UpdateTargetSelector;
use Core\Maintenance\VersionFile;
use Core\Scheduler\CronHealth;
use Core\Scheduler\SchedulerService;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\FirewallOverview;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\SecretManager;
use Core\Service\DateInput;
use Core\View\DateFilterExtension;
use Core\View\MarkdownRenderer;
use Twig\Environment;

/**
 * Configuration > Maintenance: "Mise à jour", "Mises à jour automatiques",
 * "Sauvegardes", "Réinitialisation" (in that page order) sections.
 */
class MaintenanceController extends AbstractController
{
    /**
     * The scopes the button offers — two since D10, not three.
     *
     * `full_with_gallery` is gone from the list because no archive
     * carries a declared storage location any more, so the scope could
     * not have kept its name's promise. It stays readable in
     * {@see Backup::TYPES} for rows written before that change.
     *
     * @var string[]
     */
    private const FULL_BACKUP_SCOPES = ['full_config', 'full_no_gallery', 'database'];

    /**
     * How many rows « Sauvegardes récentes » shows before « voir plus ».
     *
     * Five, as before, but the meaning changed: it used to be how many
     * backups EXISTED, and it is now only how many are on screen at once.
     * What exists is decided per family by
     * `Core\Maintenance\BackupRetention`.
     */
    private const BACKUPS_SHOWN_AT_ONCE = 5;

    /**
     * A belt on the list query. Retention keeps `backups` to a handful of
     * rows, so this is never reached in practice — it exists so that an
     * installation whose retention was somehow never enforced renders a
     * long page instead of trying to render an unbounded one.
     */
    private const BACKUPS_LISTED = 100;

    /** How many past installations Configuration > Maintenance lists. */
    private const UPDATE_HISTORY_SHOWN = 20;

    /**
     * How long the `dev` channel may go without installing anything before
     * the page says so. Long enough that an ordinary quiet stretch — a
     * week with no push to the tracked branch — stays silent; short enough
     * that a channel which has genuinely stopped is noticed in days rather
     * than in hundreds of commits. See autoUpdateHealth().
     */
    private const AUTO_UPDATE_SILENT_DAYS = 7;

    // Each "Réinitialisation" action requires the admin to type this exact
    // word server-side (module spec: "Ne pas permettre aucune action de
    // réinitialisation/restauration sans confirmation par mot-clé vérifiée
    // côté serveur (pas uniquement en JS)") — a JS check is a UX nicety
    // only, never the actual gate.
    private const KEYWORD_RESET_SETTINGS = 'REINITIALISER';
    private const KEYWORD_FULL_RESET = 'EFFACER';
    private const KEYWORD_RESTORE = 'RESTAURER';

    private const RESTORE_ALREADY_ACTIVE
        = 'Une restauration est déjà en attente ou en cours. Attendez sa fin avant d\'en lancer une autre.';

    private const RESTORE_UPLOAD_MAX_BYTES = 500 * 1024 * 1024;

    /** @var string[] */
    private const AUTO_BACKUP_FREQUENCIES = ['none', 'daily', 'weekly', 'biweekly', 'monthly'];

    // 'dev' folds what used to be a separate "Mode développement" danger
    // zone into this same radio group — one mutually-exclusive choice
    // instead of two independently-toggleable mechanisms (module spec:
    // the extra confirm-keyword friction that zone had wasn't adding real
    // protection, since configuring the GitHub webhook at all already
    // requires repo admin rights).
    /** @var string[] */
    private const AUTO_UPDATE_LEVELS = ['patch', 'minor', 'major', 'dev'];

    /** Built on first use from collaborators the constructor already holds — see requestGuard(). */
    private ?UpdateRequestGuard $updateRequestGuard = null;

    /** @var string[] */
    private const WEEK_DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public function __construct(
        protected Environment $twig,
        private BackupService $backupService,
        private BackupRepository $backupRepository,
        private FileRepository $fileRepository,
        private UpdateHistoryRepository $updateHistoryRepository,
        private SchedulerService $schedulerService,
        private EncryptionService $encryption,
        private JournalService $journalService,
        private SettingService $settingService,
        private string $storagePath,
        private SecretManager $secretManager,
        private ?GitHubReleaseClientInterface $releaseClient = null,
        // Optional, and trailing, so no existing construction site moves.
        // Null simply means updateStatus() polls without advancing the
        // migration — exactly what it did before.
        private ?MigrationRunner $migrationRunner = null,
        // Absolute path of the directory holding cron.php (public/index.php
        // passes its own __DIR__). Only ever used to spell the crontab line
        // the health block tells the operator to configure: `storage/` sits
        // beside the document root in one hosting layout and inside it in
        // the other, so the public directory is the one anchor that answers
        // in both (ARCHITECTURE.md §9). Empty renders a generic placeholder
        // path rather than a wrong one.
        private string $publicDir = '',
        /**
         * Where the off-site backup sends, and the locations it could be
         * pointed at (IT-05).
         *
         * **Last, and optional, so that adding them moved no existing
         * argument** — the same care the two above were added with. Null
         * means the « Sauvegarde hors site » block renders with no
         * destination and no list to choose from, which is exactly what a
         * site with no storage model would truthfully show, rather than a
         * page that cannot be opened.
         */
        private ?RemoteBackupDestination $remoteBackupDestination = null,
        private ?StorageLocationService $storageLocations = null,
        /**
         * Measures the host for Santé de l'hébergement (issue #619, IT-02).
         * Last and optional, like the two above. Null leaves that page
         * with the one line that needs nothing but the storage path — the
         * cron — rather than a list claiming everything else is fine.
         */
        private ?HostHealth $hostHealth = null,
        /**
         * Where the weekly host security check left its snapshot (#1358).
         * Last and optional like the others; null reads the same settings
         * through a store built here, since reading needs nothing else.
         */
        private ?HostSecurityStore $hostSecurity = null,
        /** The « Pare-feu » line of Santé de l'hébergement (#2108); null shows none. */
        private ?FirewallOverview $firewall = null
    ) {
    }

    /**
     * The declared locations the off-site backup may be pointed at —
     * {@see RemoteBackupDestination::canReceive()}, the same rule the action
     * that records the choice applies.
     *
     * **Filtered on the capability**, because « can this destination resume
     * an interrupted upload » is the question an archive of gibibytes
     * actually asks, and each backend declares its answer: a kind of
     * storage that gains the aptitude tomorrow appears here with nothing
     * changed. **The one type rule** is the site's own server, which is
     * never off-site whatever its path (#718 § C point 11).
     *
     * @return list<StorageLocation>
     */
    private function remoteBackupCandidates(): array
    {
        if ($this->storageLocations === null) {
            return [];
        }

        return array_values(array_filter(
            $this->storageLocations->all(),
            static fn (StorageLocation $l): bool => RemoteBackupDestination::canReceive($l)
        ));
    }

    /** The sub-pages this controller answers (issue #619): address => template. */
    public const PAGE_HEALTH = '/config/maintenance';
    public const PAGE_UPDATE = '/config/maintenance/mise-a-jour';
    public const PAGE_MANUAL_BACKUP = '/config/maintenance/sauvegarde-manuelle';
    public const PAGE_AUTOMATIC_BACKUP = '/config/maintenance/sauvegarde-automatique';
    public const PAGE_RECENT_BACKUPS = '/config/maintenance/sauvegardes-recentes';
    public const PAGE_RESET = '/config/maintenance/reinitialisation';

    /**
     * GET /config/maintenance — Santé de l'hébergement, the landing page of
     * them all (issue #619), as « Tableau de bord » is for /finance.
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        // Measured here and not in pageContext(): it spawns processes and
        // writes a test zip, which only this page has any use for.
        $checks = $this->hostHealth !== null
            ? HostHealth::checks($this->hostHealth->detect())
            : [HostHealth::cronCheck((new CronHealth($this->storagePath, $this->settingService))->status())];

        // The host security box (#1358) reads the snapshot the weekly task
        // wrote, and nothing else: no source is consulted and no chain is
        // armed by a page view. The same snapshot feeds the counter above
        // the boxes and the notifications, so the three cannot disagree.
        $security = ($this->hostSecurity ?? new HostSecurityStore($this->settingService))->latest();
        // What depends on NOW beside that frozen result (#1632): a newer
        // measurement, and when the check runs next — read, never armed.
        $securityScreen = $security !== null
            ? HostSecurityScreen::build(
                $security,
                WebRuntimeFacts::read($this->settingService),
                CronExecutionFacts::read($this->settingService),
                $this->schedulerService->findLive(
                    'core',
                    CheckHostSecurityHandler::TASK_KEY,
                    CheckHostSecurityHandler::REFERENCE
                ),
                time()
            )
            : null;

        return $this->render(
            'config/maintenance/sante.html.twig',
            [
                'host_checks' => $checks,
                'firewall' => $this->firewallLine(new \DateTimeImmutable()),
                'host_security' => $security,
                'host_security_screen' => $securityScreen,
                'host_security_points' => $security?->pointsToFix() ?? 0,
                'host_security_overall' => $security?->overallState(time()),
                'host_security_stale' => $security?->isStale(time()) ?? false,
            ] + $this->pageContext()
        );
    }

    /**
     * The « Pare-feu » line (#2108): information for the page, not one of
     * HostHealth's checks — the site depends on nothing here. Null, and no
     * line, when it cannot be read.
     *
     * @return array{mode: string, requests: int, held_back: int}|null
     */
    private function firewallLine(\DateTimeImmutable $now): ?array
    {
        if ($this->firewall === null) {
            return null;
        }
        try {
            $isOff = $this->firewall->mode() === FirewallMode::Off;

            return [
                'mode' => $this->firewall->mode()->value,
                'requests' => $isOff ? 0 : $this->firewall->requestsThisWeek($now),
                'held_back' => $isOff ? 0 : $this->firewall->countHeldBack($now),
            ];
        } catch (\Throwable $e) {
            // The page an abandoned migration sends a superadmin to: it opens
            // even when the firewall's tables are what is missing.
            error_log('Firewall line could not be read: ' . $e::class);

            return null;
        }
    }

    /**
     * GET /config/maintenance/mise-a-jour
     *
     * @param array<string, string> $params
     */
    public function updatePage(Request $request, array $params): Response
    {
        return $this->render('config/maintenance/mise_a_jour.html.twig', $this->pageContext());
    }

    /**
     * GET /config/maintenance/sauvegarde-manuelle
     *
     * @param array<string, string> $params
     */
    public function manualBackupPage(Request $request, array $params): Response
    {
        return $this->render('config/maintenance/sauvegarde_manuelle.html.twig', $this->pageContext());
    }

    /**
     * The destination's last recorded state, with its volume already
     * written the way the page shows it.
     *
     * @return array{count: int, size: string, oldest: ?string, observedAt: string}|null
     */
    private function remoteBackupState(\Core\Maintenance\Remote\RemoteRetention $retention): ?array
    {
        $state = $retention->lastKnownState();
        if ($state === null) {
            return null;
        }

        return [
            'count' => $state['count'],
            'size' => \Core\Storage\ByteFormatter::format($state['bytes']),
            'oldest' => $state['oldest'],
            'observedAt' => $state['observedAt'],
        ];
    }

    /**
     * GET /config/maintenance/sauvegarde-automatique — the scheduled
     * backups and the off-site ones, `#remote-backup` included.
     *
     * @param array<string, string> $params
     */
    public function automaticBackupPage(Request $request, array $params): Response
    {
        return $this->render('config/maintenance/sauvegarde_automatique.html.twig', $this->pageContext());
    }

    /**
     * GET /config/maintenance/sauvegardes-recentes
     *
     * @param array<string, string> $params
     */
    public function recentBackupsPage(Request $request, array $params): Response
    {
        return $this->render('config/maintenance/sauvegardes_recentes.html.twig', $this->pageContext());
    }

    /**
     * GET /config/maintenance/reinitialisation — the reset box. The
     * restore moved to Sauvegardes récentes in IT-06.
     *
     * @param array<string, string> $params
     */
    public function resetPage(Request $request, array $params): Response
    {
        return $this->render('config/maintenance/reinitialisation.html.twig', $this->pageContext());
    }

    /**
     * What the « Mise à jour » card can honestly say (issue #1869), in order:
     *
     *  - `live`: an attempt is queued or running — its state, never
     *    « à jour » while a backup or a migration is under way;
     *  - `available`: a newer release is known;
     *  - `up_to_date`: the channel was checked and nothing newer was found —
     *    on the release channel a recorded check, on the development channel
     *    the branch head last seen being the installed commit;
     *  - `behind`: development only, a newer commit was seen on the branch;
     *  - `unknown`: never checked on this channel — the page says so rather
     *    than claiming the site is current.
     *
     * Reads settings and the database only: displaying the page never asks
     * GitHub anything.
     *
     * @return array{
     *     state: string,
     *     checked_at: string,
     *     dev_latest: string,
     *     live: array{history_id: int, version_to: string, label: string, scheduled_for: ?string}|null
     * }
     */
    private function updateState(
        string $level,
        string $installedVersion,
        string $latestVersion,
        bool $updateAvailable
    ): array {
        $isDev = $level === 'dev';
        $devSeen = $isDev ? DevBranchObservation::read($this->settingService) : null;
        $checkedAt = $devSeen !== null
            ? $devSeen['checked_at']
            : (string) ($this->settingService->get('update_checked_at') ?: '');
        $devLatest = $devSeen['latest'] ?? '';

        $live = null;
        $attempt = $this->requestGuard()->liveAttempt();
        if ($attempt !== null) {
            $scheduledFor = $attempt->scheduledFor();
            $live = [
                'history_id' => $attempt->history->id,
                'version_to' => $attempt->history->versionTo,
                'label' => $attempt->history->statusLabel(),
                'scheduled_for' => $scheduledFor !== null ? DateFilterExtension::datetimeFr($scheduledFor) : null,
            ];
        }

        $state = match (true) {
            $live !== null => 'live',
            $updateAvailable && $latestVersion !== '' => 'available',
            $isDev && $devLatest !== '' && $devLatest !== $installedVersion => 'behind',
            $isDev && $devLatest !== '' => 'up_to_date',
            !$isDev && $checkedAt !== '' => 'up_to_date',
            default => 'unknown',
        };

        return [
            'state' => $state,
            'checked_at' => $checkedAt !== '' ? DateFilterExtension::datetimeFr($checkedAt) : '',
            'dev_latest' => $devLatest,
            'live' => $live,
        ];
    }

    /**
     * What the Maintenance page used to render in one screen, now shared by
     * its sub-pages. The blocks moved as they were (issue #619), so
     * each still finds every variable it read; all of it is local reads —
     * settings and a few short queries, no network — which is why one
     * context for all costs less than several that could drift apart.
     *
     * @return array<string, mixed>
     */
    private function pageContext(): array
    {
        $latestVersion = (string) ($this->settingService->get('update_latest_version') ?: '');
        $installedVersion = VersionFile::read(dirname($this->storagePath));
        $level = (string) ($this->settingService->get('auto_update_level') ?: 'minor');
        // Never a stable release on the development channel (#1869 review):
        // « Installer » there installs the branch head, whatever release the
        // stable cache holds — the card follows the branch observation.
        $updateAvailable = $level !== 'dev' && $latestVersion !== '' && VersionFile::isNewerThan(
            $latestVersion,
            $installedVersion,
            $level === 'dev'
        );

        $updateState = $this->updateState($level, $installedVersion, $latestVersion, $updateAvailable);

        $autoUpdateEnabled = (bool) ((int) ($this->settingService->get('auto_update_enabled') ?: '0'));
        $webhookConfigured = $this->webhookSecret() !== '';
        $autoUpdateHealth = $this->autoUpdateHealth($autoUpdateEnabled, $level);
        [$installedVersionDisplay, $installedVersionCommit] = self::splitInstalledVersion($installedVersion);
        $installedNotes = $this->installedVersionNotes($installedVersion, $installedVersionCommit);

        // A migration that gave up caches its hash anyway, so the site
        // keeps serving pages instead of sitting on the progress screen
        // forever. That is only an acceptable trade if somebody is told —
        // this is where they are told.
        $abandonedMigration = AbandonedMigration::fromJson(
            $this->settingService->get(MigrationRunner::ABANDONED_SETTING) !== null
                ? (string) $this->settingService->get(MigrationRunner::ABANDONED_SETTING)
                : null
        );

        // Read settings only. The phrase ITSELF is never put in the
        // template: revealing it is its own POST route, behind the CSRF
        // token and journaled (Core\Http\Controller\
        // RemoteBackupController::revealPassphrase()), so a page rendered
        // for any other reason — or cached anywhere — never carries it.
        $remotePassphrase = new RemotePassphrase($this->settingService, $this->secretManager);
        $remoteRetention = new \Core\Maintenance\Remote\RemoteRetention($this->settingService);
        $remoteDestination = $this->remoteBackupDestination;

        // The most recent ATTEMPT, not the most recent success: a channel
        // whose last three installs all rolled back still has a perfectly
        // good "dernière mise à jour réussie" date, and reading only that
        // one is how six consecutive rollbacks stayed invisible on this
        // very page.
        $updateHistory = $this->updateHistoryRepository->findRecent(self::UPDATE_HISTORY_SHOWN);
        // An install skipped before it started was never an attempt
        // (issue #622): the last one is the newest that actually ran or
        // is still to run — asked of the WHOLE table rather than of the
        // rows shown, which a burst of skipped pushes can fill entirely.
        // It is a second query for that reason, and not, as the comment
        // here used to claim, taken from the list above (issues #659,
        // #674).
        $lastAttempt = $this->updateHistoryRepository->findLatestAttempt();
        $lastAttemptFailed = $lastAttempt !== null
            && in_array($lastAttempt->status, ['failed', 'rolled_back'], true);

        // …and asking the whole table is exactly what made the two
        // disagree (issue #681). More than UPDATE_HISTORY_SHOWN skipped
        // installs after a failure, and the warning said « voir
        // l'historique » while the history it points at held nothing but
        // « Ignorée » rows. The row the warning is about is carried
        // separately so the page can show it whatever its age; null
        // whenever the table already contains it, which is the normal
        // case and renders nothing extra.
        $olderAttempt = null;
        if ($lastAttempt !== null) {
            $shownIds = array_map(static fn(UpdateHistory $entry): int => $entry->id, $updateHistory);
            if (!in_array($lastAttempt->id, $shownIds, true)) {
                $olderAttempt = $lastAttempt;
            }
        }

        // Probed once: the page reports it, and the backup list needs it
        // to tell an archive written in clear from one whose password was
        // never kept.
        $zipEncryptionSupported = $this->backupService->supportsZipEncryption();

        return [
            'abandoned_migration' => $abandonedMigration,
            // The line Santé de l'hébergement shows under a cron that is not
            // running; the cron's state itself is Core\Maintenance\Health\
            // HostHealth's.
            'cron_crontab_line' => CronHealth::crontabLine($this->publicDir),
            'update_last_attempt_status' => $lastAttempt?->status,
            'update_last_attempt_at' => $lastAttempt?->startedAt,
            'update_last_attempt_failed' => $lastAttemptFailed,
            'installed_version' => $installedVersionDisplay,
            'installed_version_commit' => $installedVersionCommit,
            'installed_version_notes' => $installedNotes['notes'],
            'installed_version_notes_url' => $installedNotes['url'],
            // The channel's own date (issue #1869): a dev site used to show
            // the release channel's, set by checks that never looked at its
            // branch.
            'update_checked_at' => $updateState['checked_at'],
            'update_state' => $updateState['state'],
            'update_live_attempt' => $updateState['live'],
            'update_dev_latest_version' => $updateState['dev_latest'],
            // An available update whose install is already queued or running
            // shows that attempt instead of a second « Installer » button.
            'update_available' => $updateAvailable
                && ($updateState['live'] === null || $updateState['live']['version_to'] !== $latestVersion),
            'update_latest_version' => $latestVersion,
            'update_release_notes' => (string) ($this->settingService->get('update_release_notes') ?: ''),
            'update_release_html_url' => (string) ($this->settingService->get('update_release_html_url') ?: ''),
            'update_dependencies_changed' =>
                (bool) ((int) ($this->settingService->get('update_dependencies_changed') ?: '0')),
            // Twenty, not five. Five showed roughly one evening of dev-mode
            // auto-updates: the six consecutive rollbacks that wedged
            // production did not fit on the page at once, so the pattern
            // — every attempt failing, always at the same point — was
            // invisible to the person looking at it. A run of failures is
            // the thing this table exists to make obvious.
            'update_history' => $updateHistory,
            // The last attempt when it falls outside the rows above, so
            // that a warning about it never points at a table that does
            // not contain it (issue #681). Rendered separately, with its
            // own date, rather than padded into the list: it is older than
            // everything else there, and pretending otherwise would put a
            // stale row at the top of a table that is read as « newest
            // first ».
            'update_history_older_attempt' => $olderAttempt,
            // ——— Bloc « Sauvegarde hors site » ———
            // ——— Where the archives go (IT-05) ———
            // **This page no longer knows what Google is.** The
            // connection, the credentials, the consent screen and the
            // connection test all
            // moved to the location's own card on Configuration >
            // Stockage; what is left here is the ASSIGNMENT, which is D4:
            // the choice belongs to the consumer that made it. Nothing
            // below asks any destination anything — reading a quota would
            // cost a network round trip on every view of this page, and
            // the answer an operator needs is « ça marche », which the
            // Tester button on the location gives them on demand.
            'remote_backup_location' => $remoteDestination?->location(),
            'remote_backup_locations' => $this->remoteBackupCandidates(),
            // ——— The recurring off-site send (IT-09) ———
            // All local reads: the date of the last send that arrived, the
            // two retention bounds, and which generation of the phrase is
            // in force. Nothing here asks Google anything, for the reason
            // just above.
            'remote_backup_last_success' =>
                (string) ($this->settingService->get(SendRemoteBackupHandler::LAST_SUCCESS_SETTING) ?: ''),
            'remote_backup_keep' => $remoteRetention->keep(),
            // What the last send found on the destination once its purge
            // was done (IT-05) — a recorded reading, not a request.
            'remote_backup_destination_state' => $this->remoteBackupState($remoteRetention),
            'remote_backup_max_bytes' => \Core\Storage\ByteFormatter::format($remoteRetention->maxBytes()),
            'remote_backup_interval_hours' => SendRemoteBackupHandler::INTERVAL_HOURS,
            'remote_backup_passphrase_generation' => $remotePassphrase->generation(),
            'remote_backup_passphrase_created_at' => $remotePassphrase->createdAt(),
            // Whether anybody has stated the phrase exists off this
            // server — the statement, not a measurement: nothing here can
            // see a password manager (#496).
            'remote_backup_passphrase_noted' => $remotePassphrase->isNoted(),
            'remote_backup_passphrase_noted_at' => $remotePassphrase->confirmedAt(),
            // The masked shape the screen shows before anything is
            // revealed — six groups of five, drawn from the phrase's own
            // constants so the placeholder cannot outlive a change to
            // them.
            'remote_backup_passphrase_mask' => implode(
                '-',
                array_fill(0, RemotePassphrase::GROUPS, str_repeat('•', RemotePassphrase::GROUP_LENGTH))
            ),
            // Every row, not the five the list shows at once: the cap is
            // retention's business now (per family, Core\Maintenance\
            // BackupRetention), and the screen's own « voir plus » needs
            // the rest to have something to reveal. BACKUPS_LISTED is a
            // safety belt on a table retention already keeps small.
            'backups' => $this->backupList($zipEncryptionSupported),
            'backups_shown_at_once' => self::BACKUPS_SHOWN_AT_ONCE,
            // One restore at a time (issue #753): while one is pending or
            // running the form offers none, and restoreBackup() refuses
            // whatever reaches it anyway.
            'restore_active' => $this->restoreIsLive(),
            'restore_completed' => $this->restoreCompletedNote(),
            'zip_encryption_supported' => $zipEncryptionSupported,
            // 'weekly' — the registered default since issue #286; a
            // fallback still spelling 'monthly' would put the select on a
            // value the installation does not hold.
            'backup_auto_frequency' => (string) ($this->settingService->get('backup_auto_frequency') ?: 'weekly'),
            'backup_keep_scheduled' => $this->retention()->quotaFor(\Core\Maintenance\BackupFamily::Scheduled),
            'backup_auto_last_run' => (string) ($this->settingService->get('backup_auto_last_run') ?: ''),
            'auto_update_enabled' => $autoUpdateEnabled,
            'auto_update_level' => $level,
            'auto_update_day' => (string) ($this->settingService->get('auto_update_day') ?: 'monday'),
            'auto_update_time' => (string) ($this->settingService->get('auto_update_time') ?: '03:00'),
            'webhook_configured' => $webhookConfigured,
            'webhook_warning' => $autoUpdateEnabled && $level === 'dev' && !$webhookConfigured,
            'auto_update_last_success' => $autoUpdateHealth['last_success'],
            'auto_update_last_success_version' => $autoUpdateHealth['last_version'],
            'auto_update_silent_days' => $autoUpdateHealth['silent_days'],
            'auto_update_silence_warning' => $autoUpdateHealth['warn'],
            'auto_update_last_push_at' => (string) ($this->settingService->get('auto_update_last_push_at') ?: ''),
            'auto_update_last_push_result' =>
                (string) ($this->settingService->get('auto_update_last_push_result') ?: ''),
            'webhook_url' => rtrim(
                (string) ($this->settingService->get('base_url') ?: ''),
                '/'
            ) . '/api/webhook/github',
            'dev_update_branch' => (string) ($this->settingService->get('dev_update_branch') ?: 'main'),
        ];
    }

    /**
     * POST /config/maintenance/update/install (AJAX, JSON) — schedules the
     * background installation (Task\InstallUpdateHandler) and returns
     * immediately; the page polls updateStatus() for progress. Re-validates
     * server-side that a newer version is actually available — never
     * trusts the client's own idea of the target version — from the cached
     * check result (stable channel) or a fresh GitHub lookup (development
     * channel, since there's no equivalent settings cache for a commit).
     *
     * @param array<string, string> $params
     */
    public function installUpdate(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $installedVersion = VersionFile::read(dirname($this->storagePath));
        $level = (string) ($this->settingService->get('auto_update_level') ?: 'minor');
        $userId = AuthSession::getUserAccountId();

        if ($level === 'dev') {
            return $this->installDevBranchUpdate($installedVersion, $userId);
        }

        $latestVersion = (string) ($this->settingService->get('update_latest_version') ?: '');
        $downloadUrl = (string) ($this->settingService->get('update_download_url') ?: '');

        if ($latestVersion === '' || $downloadUrl === '' || !VersionFile::isNewerThan(
            $latestVersion,
            $installedVersion
        )) {
            return $this->json(['success' => false, 'error' => 'Aucune mise à jour disponible.'], 400);
        }

        $dependenciesChanged = (bool) ((int) ($this->settingService->get('update_dependencies_changed') ?: '0'));

        return $this->queueInstall(
            $installedVersion,
            $latestVersion,
            $downloadUrl,
            $dependenciesChanged,
            [],
            'Installation de mise à jour demandée',
            $userId
        );
    }

    /**
     * Development-channel path for installUpdate() — re-fetches the
     * branch's current head rather than trusting anything cached client-
     * side, then schedules exactly the same immediate/no-slot install
     * GitHubWebhookService::handlePushEvent() would for the same commit:
     * the same CI-built artifact URL, the same source_type, the same
     * wait-for-artifact deadline.
     */
    private function installDevBranchUpdate(string $installedVersion, ?int $userId): Response
    {
        $branch = (string) ($this->settingService->get('dev_update_branch') ?: 'main');
        $owner = (string) ($this->settingService->get('update_github_owner') ?: '');
        $repo = (string) ($this->settingService->get('update_github_repo') ?: '');
        $source = DevBranchObservation::source($owner, $repo, $branch);

        try {
            $commit = $this->releaseClient()->getLatestCommit($branch);
        } catch (UpdateException $e) {
            // Still through UserFacingMessage::from() rather than
            // getMessage() directly: the class is marked now, so its own
            // French sentence survives, and the fallback is what a
            // \Throwable rethrown as one from somewhere else would get.
            return $this->json(['success' => false, 'error' => UserFacingMessage::from(
                $e,
                "La dernière version n'a pas pu être récupérée depuis GitHub — vérifiez la connexion du serveur et "
                    . "les paramètres du dépôt."
            )], 502);
        }

        if ($commit === null) {
            return $this->json(
                ['success' => false, 'error' => "Branche « {$branch} » introuvable sur le dépôt GitHub."],
                404
            );
        }

        $versionTo = $commit->shortVersion();
        $this->recordDevBranchSeen($versionTo, $source);
        if ($versionTo === $installedVersion) {
            return $this->json(['success' => false, 'error' => 'Aucune mise à jour disponible.'], 400);
        }

        // The same CI-built artifact the push webhook installs — never the
        // git zipball, which carries no vendor/ and ships tests/ and
        // bootstrap/ into the webroot. One shared helper builds the URL so
        // the two dev-channel entry points cannot drift apart.
        $downloadUrl = GitHubWebhookService::devArtifactUrl("{$owner}/{$repo}", $commit->sha);

        // Informational on the dev channel (the artifact carries vendor/
        // itself), so a failed GitHub compare degrades to false rather
        // than blocking or alarming — same choice as the webhook path.
        $dependenciesChanged = false;
        try {
            $base = VersionFile::isDevBuild($installedVersion)
                ? substr($installedVersion, strlen('dev-'))
                : 'v' . $installedVersion;
            $dependenciesChanged = $this->releaseClient()->composerLockChanged($base, $commit->sha);
        } catch (\Throwable) {
        }

        return $this->queueInstall(
            $installedVersion,
            $versionTo,
            $downloadUrl,
            $dependenciesChanged,
            [
                // Flat like a release artifact — see the webhook path.
                'source_type' => 'release',
                // A just-pushed commit may not have its artifact yet; the
                // handler waits and retries against this deadline instead
                // of failing on the first 404. No reference: a manual
                // install is deliberately allowed to force an attempt and
                // is not part of the webhook's supersede chain — but it is
                // no longer allowed to duplicate one still alive for the
                // same commit (queueInstall(), issue #1869).
                'wait_for_artifact_until' => time() + GitHubWebhookService::ARTIFACT_WAIT_SECONDS,
            ],
            'Installation de mise à jour demandée (mode développement)',
            $userId
        );
    }

    /**
     * Queue « Installer maintenant » — unless an attempt at the same target
     * is already alive, in which case that attempt is the answer (issue
     * #1869).
     *
     * Both channels end here. The check and the creation run under
     * {@see UpdateRequestGuard::serialized()}, so a second click, a second
     * tab, a second administrator or a webhook arriving at the same moment
     * finds the row the first one wrote instead of queuing a second install
     * of the same version — which would take a second safety backup and, on
     * the development channel, wait for the same artifact and then install
     * it again.
     *
     * A live attempt is reused, never cancelled, whatever step it is at:
     * the page follows its progress through the history id returned. One
     * waiting for its weekly slot is brought forward to now, which is what
     * « Installer maintenant » has always meant for that version. Anything
     * that is not alive — failed, rolled back, skipped, orphaned or stalled
     * past the watchdog — does not count, so a real retry stays possible.
     *
     * @param array<string, mixed> $payloadExtra
     */
    private function queueInstall(
        string $installedVersion,
        string $versionTo,
        string $downloadUrl,
        bool $dependenciesChanged,
        array $payloadExtra,
        string $journalMessage,
        ?int $userId
    ): Response {
        $guard = $this->requestGuard();
        $outcome = $guard->serialized(function () use (
            $guard,
            $installedVersion,
            $versionTo,
            $downloadUrl,
            $dependenciesChanged,
            $payloadExtra,
            $journalMessage,
            $userId
        ): array {
            $live = $guard->liveAttempt($versionTo, $downloadUrl);
            $reused = $live !== null ? $this->reuseLiveAttempt($live, $versionTo, $downloadUrl, $userId) : null;
            if ($reused !== null) {
                return $reused;
            }

            $historyId = $this->updateHistoryRepository->create(
                $installedVersion,
                $versionTo,
                $dependenciesChanged,
                $userId
            );

            $this->schedulerService->scheduleAfter(
                'core',
                'install_update',
                0,
                ['history_id' => $historyId, 'download_url' => $downloadUrl] + $payloadExtra,
                null,
                $userId
            );

            $this->journalService->log(
                'core',
                'update_requested',
                'info',
                $journalMessage,
                ['history_id' => $historyId, 'version_from' => $installedVersion, 'version_to' => $versionTo],
                $userId
            );

            return ['success' => true, 'history_id' => $historyId];
        });

        if ($outcome === null) {
            return $this->json([
                'success' => false,
                'error' => "Une autre demande d'installation est en cours de traitement — patientez quelques "
                    . 'secondes, puis rechargez la page pour voir son état.',
            ], 409);
        }

        return $this->json($outcome);
    }

    /**
     * The answer to a request for a version an attempt is already alive for —
     * or null when that attempt turned out not to be alive after all, and a
     * new one must be queued.
     *
     * A weekly slot's row is TAKEN OVER, not merely moved (#1869 review): one
     * conditional write makes it due now and drops its weekly reference, so
     * it becomes the manual task a click used to create — a preferences save
     * reconciling the weekly slot can no longer move or cancel it. The write
     * only touches a row still `pending`; when it touches nothing, the row
     * was claimed (running: followed) or cancelled in between (then nothing
     * is alive, and the caller queues a fresh install rather than announcing
     * one that will not run).
     *
     * @return array{success: true, history_id: int, already: true, message: string}|null
     */
    private function reuseLiveAttempt(
        LiveUpdateAttempt $live,
        string $versionTo,
        string $downloadUrl,
        ?int $userId
    ): ?array {
        $advanced = false;
        $taskId = (int) ($live->task['id'] ?? 0);
        // Whenever the row is still the weekly slot's — also when it is due
        // within minutes or overdue (#1869 review): scheduledFor() is a
        // display threshold, and a row left under the slot's reference stays
        // exposed to a preferences save moving or cancelling it.
        if ($taskId > 0 && $live->taskReference() === GitHubWebhookService::SCHEDULED_INSTALL_REFERENCE) {
            $advanced = $this->schedulerService->takeOverPending($taskId, 0, null);
            if (!$advanced && $this->requestGuard()->liveAttempt($versionTo, $downloadUrl) === null) {
                return null;
            }
        }

        $this->journalService->log(
            'core',
            'update_request_reused',
            'info',
            $advanced
                ? 'Installation programmée avancée à maintenant à la demande d\'un administrateur'
                : 'Demande d\'installation rattachée à la tentative déjà en cours pour la même version',
            ['history_id' => $live->history->id, 'version_to' => $live->history->versionTo,
                'status' => $live->history->status],
            $userId
        );

        return [
            'success' => true,
            'history_id' => $live->history->id,
            'already' => true,
            'message' => $advanced
                ? "La mise à jour vers {$live->history->versionTo} était programmée : elle démarre maintenant."
                : "La mise à jour vers {$live->history->versionTo} est déjà prévue ou en cours — son avancement "
                    . "s'affiche ici, aucune seconde installation n'est lancée.",
        ];
    }

    /**
     * Cancels the weekly slot's row read a moment ago, unless « Installer
     * maintenant » took it over in between (it clears the reference) or the
     * cron claimed it — the read and this write are not one step (#1869
     * review).
     */
    private function cancelWeeklySlot(int $taskId): bool
    {
        return $this->schedulerService->cancelPendingUnderReference(
            $taskId,
            GitHubWebhookService::SCHEDULED_INSTALL_REFERENCE
        );
    }

    private function requestGuard(): UpdateRequestGuard
    {
        return $this->updateRequestGuard ??= new UpdateRequestGuard(
            $this->updateHistoryRepository,
            $this->schedulerService
        );
    }

    /**
     * The development channel's « dernière vérification » (issue #1869): the
     * branch head GitHub just answered with, when, and from which repository
     * and branch — DevBranchObservation ignores it once either changes.
     * Written only after a successful read — a GitHub error leaves the
     * previous date standing rather than claiming a check that never
     * happened.
     *
     * @return string the date as the page shows it, for the AJAX check to
     *         refresh « Dernière vérification » without a reload
     */
    private function recordDevBranchSeen(string $version, string $source): string
    {
        return DateFilterExtension::datetimeFr(DevBranchObservation::record($this->settingService, $version, $source));
    }

    /**
     * POST /config/maintenance/update/check-now (AJAX, JSON) — on-demand
     * check for the "Vérifier maintenant" button, since detection is
     * otherwise purely webhook-driven with no polling in between. Checks
     * the stable channel (resolveStableTarget()) unless development mode
     * (auto_update_level === 'dev') is configured, in which case it checks
     * the latest commit on the configured branch instead — never both,
     * mirroring GitHubWebhookService's release/push mutual exclusivity.
     *
     * Development mode aside, the configured "Types de versions à
     * installer" level plays no part here: it gates GitHubWebhookService's
     * unattended installs, and an admin who clicks the button is asking
     * what they can install right now, not what the weekly slot would have
     * picked on its own.
     * Does not itself schedule an install — the client shows a confirm
     * dialog and, if accepted, calls installUpdate() (stable channel) or
     * relies on the result already caching update_download_url the same
     * way a webhook-triggered check would.
     *
     * @param array<string, string> $params
     */
    public function checkForUpdatesNow(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $installedVersion = VersionFile::read(dirname($this->storagePath));
        $level = (string) ($this->settingService->get('auto_update_level') ?: 'minor');
        $client = $this->releaseClient();

        try {
            if ($level === 'dev') {
                $branch = (string) ($this->settingService->get('dev_update_branch') ?: 'main');
                // Captured before the read: an admin may change the branch
                // or repository while it runs (#1869 review).
                $source = DevBranchObservation::currentSource($this->settingService);
                $commit = $client->getLatestCommit($branch);

                if ($commit === null) {
                    return $this->json(['success' => false, 'error' => "Branche « {$branch} » introuvable sur le "
                        . "dépôt GitHub."], 404);
                }

                $commitMessage = trim($commit->message);
                $checkedAt = $this->recordDevBranchSeen($commit->shortVersion(), $source);

                return $this->json([
                    'success' => true,
                    'channel' => 'dev',
                    'checked_at' => $checkedAt,
                    'update_available' => $installedVersion !== $commit->shortVersion(),
                    'version' => $commit->shortVersion(),
                    // Full message, not just the first line — this team's
                    // commits carry their real rationale in the body (see
                    // any recent `git log`), which is exactly what an admin
                    // deciding whether to install needs to read.
                    'notes' => $commitMessage,
                    'notes_html' => MarkdownRenderer::toHtml($commitMessage, MarkdownRenderer::RELEASE_NOTES_OPTIONS),
                    'url' => $commit->htmlUrl,
                ]);
            }

            [$release, $latestVersion] = $this->resolveStableTarget($client, $installedVersion);
            // A check that found nothing newer is still a check: « Dernière
            // vérification » used to stay on the previous date (issue #1869).
            $checkedAt = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            if ($release === null) {
                // Nothing to propose: a proposal cached earlier (a release
                // since withdrawn) must not stay offered beside this date.
                $this->settingService->setManyInternal([
                    'update_checked_at' => $checkedAt,
                    'update_latest_version' => '',
                    'update_release_notes' => '',
                    'update_release_html_url' => '',
                    'update_download_url' => '',
                ]);

                return $this->json([
                    'success' => true,
                    'channel' => 'release',
                    'update_available' => false,
                    'checked_at' => DateFilterExtension::datetimeFr($checkedAt),
                ]);
            }

            // Same settings cache the webhook path refreshes, so a manual
            // check's result is immediately consistent with the rest of
            // the page (and installUpdate() below can act on it).
            $this->settingService->setInternal('update_checked_at', $checkedAt);
            $this->settingService->setInternal('update_latest_version', $release->version());
            $this->settingService->setInternal('update_release_notes', $release->body);
            $this->settingService->setInternal('update_release_html_url', $release->htmlUrl);
            $this->settingService->setInternal('update_download_url', (string) $release->downloadUrl);

            return $this->json([
                'success' => true,
                'channel' => 'release',
                'update_available' => VersionFile::isNewerThan($release->version(), $installedVersion),
                'checked_at' => DateFilterExtension::datetimeFr($checkedAt),
                'version' => $release->version(),
                'notes' => $release->body,
                'notes_html' => MarkdownRenderer::toHtml($release->body, MarkdownRenderer::RELEASE_NOTES_OPTIONS),
                'url' => $release->htmlUrl,
                // Differs from 'version' only when the major-by-major
                // stepping held the proposal back; the page then tells the
                // admin this install is a step, not the last word.
                'latest_version' => $latestVersion,
            ]);
        } catch (UpdateException $e) {
            // Same reasoning as installDevBranchUpdate() above.
            return $this->json(['success' => false, 'error' => UserFacingMessage::from(
                $e,
                "La dernière version n'a pas pu être récupérée depuis GitHub — vérifiez la connexion du serveur et "
                    . "les paramètres du dépôt."
            )], 502);
        }
    }

    /**
     * The release "Vérifier maintenant" proposes on the stable channel:
     * the newest one available, except that a pending major bump stops at
     * the first major so multiple majors are installed (and their
     * migrations run) one at a time — see Maintenance\UpdateTargetSelector.
     *
     * Falls back to GET .../releases/latest when the listing comes back
     * empty, so a repository whose release list this client cannot
     * enumerate still behaves exactly as it did before the selector
     * existed.
     *
     * @return array{0: ?ReleaseInfo, 1: string} the release to propose, and
     *         the newest published version (empty when there is none) —
     *         the two differ exactly when the stepping held the proposal
     *         back.
     */
    private function resolveStableTarget(GitHubReleaseClientInterface $client, string $installedVersion): array
    {
        $releases = $client->listReleases();
        if ($releases === []) {
            $latest = $client->getLatestRelease();

            return [$latest, $latest?->version() ?? ''];
        }

        return [
            UpdateTargetSelector::selectTarget($installedVersion, $releases),
            UpdateTargetSelector::latestVersion($releases),
        ];
    }

    private function releaseClient(): GitHubReleaseClientInterface
    {
        if ($this->releaseClient !== null) {
            return $this->releaseClient;
        }

        $owner = (string) ($this->settingService->get('update_github_owner') ?: '');
        $repo = (string) ($this->settingService->get('update_github_repo') ?: '');

        return new GitHubReleaseClient($owner, $repo);
    }

    /**
     * GET /api/maintenance/update-status/{id} (AJAX, JSON) — polled by the
     * Maintenance page while an update installs.
     *
     * @param array<string, string> $params
     */
    public function updateStatus(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $history = $this->updateHistoryRepository->findById($id);
        if ($history === null) {
            return $this->json(['error' => 'Mise à jour introuvable.'], 404);
        }

        $progress = $this->advanceMigration($history->status);
        if ($progress !== null) {
            // A slice actually ran for this row, so the update is alive —
            // and the abandoned-update watchdog measures silence, not
            // duration (UpdateHistoryRepository::isStale()). Still nothing
            // that advances the update itself: only its heartbeat.
            $this->updateHistoryRepository->touch($id);
        }
        $history = $this->updateHistoryRepository->findById($id) ?? $history;

        return $this->json([
            'status' => $history->status,
            // The wording the history table uses, so a page following this
            // attempt can say which step it is at (issue #1869).
            'status_label' => $history->statusLabel(),
            'version_to' => $history->versionTo,
            'error_message' => $history->errorMessage,
            'migration_progress' => $progress,
        ]);
    }

    /**
     * One short migration slice, on the poll that is already happening.
     *
     * The administrator watching this page is refetching every three
     * seconds anyway; before this, each of those requests read a status
     * row and did nothing. Now they drive the work — the same thing
     * `POST /api/system/migration-step` does for the migration-in-progress
     * page, and for the same reason: a queue that only advances when the
     * scheduler happens to run is a queue somebody watches not advancing.
     *
     * Three deliberate limits.
     *
     * **Only during `migrating`.** Any other status means either nothing
     * to migrate or a step that is not this one's to touch, and running
     * DDL on a status poll for a failed update would be gratuitous.
     *
     * **A short budget**, because this runs inside a request a person is
     * waiting on. It is the same 5 s the migration-step endpoint uses, not
     * the 900 s `public/cron.php` can afford — the poll returns, the next
     * one three seconds later resumes from the checkpoint.
     *
     * **Never fatal.** This endpoint's job is to report a status; a
     * migration that throws must not turn that into a 500 and leave the
     * page with no idea what is happening. The scheduled resume task owns
     * the failure path, including the rollback, and it will see the same
     * error on its own pass.
     *
     * Nothing here advances `update_history`: finishing the update stays
     * `Task\InstallUpdateHandler`'s, whose resume path re-diffs and finds
     * the work already done.
     */
    private function advanceMigration(string $status): ?float
    {
        if ($status !== 'migrating' || $this->migrationRunner === null) {
            return null;
        }

        try {
            return $this->migrationRunner
                ->migrate(SchemaFiles::all(dirname($this->storagePath)))
                ->progressFraction;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * POST /config/maintenance/backup/full (AJAX, JSON) — schedules the
     * background generation (module spec: too slow for a synchronous
     * request, especially with the gallery included) and returns
     * immediately; the page polls backupStatus() for progress.
     *
     * **The database alone goes this way too since IT-04 of issue #619**:
     * it used to be a synchronous download, the one button on the screen
     * that answered with a file instead of a line in the list. One control
     * whose button sometimes downloads and sometimes notifies is exactly
     * what the issue held against the old screen.
     *
     * **On a host whose libzip cannot encrypt, these three scopes are
     * written in clear** — the fallback IT-04 decided, and the screen says
     * so before the button. No password is issued, and the task is told.
     * The portable archive has its own route and never falls back.
     *
     * @param array<string, string> $params
     */
    public function createFullBackup(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $scope = (string) ($data['scope'] ?? '');

        if (!in_array($scope, self::FULL_BACKUP_SCOPES, true)) {
            return $this->json(['success' => false, 'error' => 'Portée de sauvegarde invalide.'], 400);
        }
        $encrypted = $this->backupService->supportsZipEncryption();

        $userId = AuthSession::getUserAccountId();
        $backupId = $this->backupRepository->create($scope, $userId);
        if ($encrypted) {
            $refusal = $this->issuePassword($backupId);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        // No password in the payload: CreateBackupHandler reads the one
        // just kept in secrets.enc (issue #619, IT-03) — or writes the
        // archive in clear when told to.
        $this->schedulerService->scheduleAfter(
            'core',
            'create_backup',
            0,
            ['backup_id' => $backupId, 'scope' => $scope] + ($encrypted ? [] : ['unencrypted' => true]),
            null,
            $userId
        );

        $this->journalService->log(
            'core',
            'backup_requested',
            'info',
            $encrypted ? 'Sauvegarde demandée' : 'Sauvegarde demandée, non chiffrée (le serveur ne sait pas chiffrer)',
            ['backup_id' => $backupId, 'scope' => $scope, 'encrypted' => $encrypted],
            $userId
        );

        return $this->json(['success' => true, 'backup_id' => $backupId]);
    }

    /**
     * POST /config/maintenance/backup/portable (AJAX, JSON) — the archive
     * that carries the site's own keys (IT-06).
     *
     * **Its own endpoint rather than a fourth scope on `createFullBackup()`
     * above**, and the reason is what it emits. Everything that route
     * produces is restorable only onto this installation; this one packages
     * `master.key` and `secrets.enc` and is meant to be carried away. They
     * differ in what they check (a passphrase long enough to be the only
     * guard on that key, rather than a scope from a list), in what they
     * journal, and in what a reader has to know to review them safely. The
     * background path they share is single —
     * `Core\Maintenance\Task\CreateBackupHandler` dispatches on the type.
     *
     * @param array<string, string> $params
     */
    public function createPortableBackup(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        if (!$this->backupService->supportsZipEncryption()) {
            // 422 and a sentence, never a quietly unencrypted archive: this
            // is the one archive where the zip layer is not merely the
            // outer wrapper but the thing standing between a stranger with
            // the file and every member's address.
            return $this->json(['success' => false, 'error' => 'Le serveur ne supporte pas le chiffrement des '
                . 'archives — la sauvegarde portable est impossible. Contactez votre hébergeur.'], 422);
        }

        $userId = AuthSession::getUserAccountId();
        $backupId = $this->backupRepository->create(\Core\Maintenance\Backup::PORTABLE_TYPE, $userId);
        // Generated, like every archive's (IT-03): 30 characters, far above
        // PortablePassphrase::MIN_LENGTH, the floor a typed one had to meet.
        $refusal = $this->issuePassword($backupId);
        if ($refusal !== null) {
            return $refusal;
        }

        $this->schedulerService->scheduleAfter(
            'core',
            'create_backup',
            0,
            ['backup_id' => $backupId, 'scope' => \Core\Maintenance\Backup::PORTABLE_TYPE],
            null,
            $userId
        );

        // `security`, not `info`, and that is the difference from the
        // journal line its sibling writes: this is the moment an operator
        // asked the site to package its master key into a downloadable
        // file. The passphrase is not in the entry, and never anywhere but
        // secrets.enc.
        $this->journalService->log(
            'core',
            'portable_backup_requested',
            'security',
            'Sauvegarde portable demandée (contient les clés de chiffrement du site)',
            ['backup_id' => $backupId],
            $userId
        );

        return $this->json(['success' => true, 'backup_id' => $backupId]);
    }

    /**
     * POST /config/maintenance/backup/auto-frequency (AJAX, JSON) —
     * auto-saved on change (same pattern as the banner module's per-item
     * visibility select). Deliberately its own admin-level endpoint rather
     * than the generic superadmin-only POST /config/settings/update, since
     * the Maintenance page itself is role_min admin.
     *
     * @param array<string, string> $params
     */
    public function updateAutoBackupFrequency(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $frequency = (string) ($data['frequency'] ?? '');
        if (!in_array($frequency, self::AUTO_BACKUP_FREQUENCIES, true)) {
            return $this->json(['success' => false, 'error' => 'Fréquence invalide.'], 400);
        }

        $userId = AuthSession::getUserAccountId();
        $this->settingService->set('backup_auto_frequency', $frequency);

        $this->journalService->log(
            'core',
            'setting_changed',
            'info',
            'Fréquence de sauvegarde automatique modifiée',
            ['key' => 'backup_auto_frequency', 'new_value' => $frequency],
            $userId
        );

        return $this->json(['success' => true]);
    }

    /**
     * POST /config/maintenance/backup/{id}/delete — removes one backup.
     *
     * **The same code path as the automatic purge**, never a second one:
     * a `backups` row owns two files, and a delete routine that forgot the
     * database dump would leave an orphan nothing references and only FTP
     * can reach ({@see \Core\Maintenance\BackupRetention::forget()}).
     *
     * **Refused while an operation still needs it.** An `auto_update`
     * backup is the only thing an automatic rollback can start from, and
     * the person looking at a list of dates cannot know which one that is
     * — so the refusal is explicit, with the reason on screen, rather than
     * a greyed-out button that reads as a bug
     * ({@see \Core\Maintenance\BackupSafetyNet}).
     *
     * Journaled at `security` level: this destroys a means of recovery.
     * The confirmation is `data-confirm` on the form and names the backup
     * (design.md §7.5) — deliberately NOT the typed keyword the three
     * reset actions require (§8.18), because a keyword that appears
     * everywhere stops being read where it counts.
     *
     * @param array<string, string> $params
     */
    public function deleteBackup(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE_RECENT_BACKUPS)) !== null) {
            return $guard;
        }

        $backup = $this->backupRepository->findById((int) ($params['id'] ?? 0));
        if ($backup === null) {
            // Already gone — two clicks on the same button, or a purge in
            // between. Saying so beats a 404 on a page the admin is still
            // reading.
            FlashMessage::set('error', 'Cette sauvegarde n\'existe plus.');
            return $this->redirect(self::PAGE_RECENT_BACKUPS);
        }

        $reason = $this->safetyNet()->reasonToKeep($backup->id);
        if ($reason !== null) {
            FlashMessage::set('error', $reason);
            return $this->redirect(self::PAGE_RECENT_BACKUPS);
        }

        $this->retention()->forget($backup);

        $this->journalService->log(
            'core',
            'backup_deleted',
            'security',
            'Sauvegarde supprimée',
            ['backup_id' => $backup->id, 'type' => $backup->type, 'created_at' => $backup->createdAt],
            AuthSession::getUserAccountId()
        );
        FlashMessage::set(
            'success',
            'Sauvegarde supprimée : ' . \Core\Maintenance\Backup::typeLabel($backup->type)
                . ' du ' . $backup->createdAt . '.'
        );

        return $this->redirect(self::PAGE_RECENT_BACKUPS);
    }

    /**
     * POST /config/maintenance/backup/{id}/password (AJAX, JSON) — the
     * generated password of one archive, for the person about to download
     * it (issue #619, IT-03).
     *
     * POST behind the CSRF token, never GET, and journaled: the same
     * rules as RemoteBackupController::revealPassphrase(), for the same
     * reason — a page rendered for any other purpose, or cached anywhere,
     * never carries a password. The password itself is never in the
     * journal.
     *
     * @param array<string, string> $params
     */
    public function revealBackupPassword(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        $token = is_array($data) && is_string($data['_csrf_token'] ?? null) ? $data['_csrf_token'] : null;
        if (($guard = $this->guardCsrfJson($request, $token)) !== null) {
            return $guard;
        }

        $backup = $this->backupRepository->findById((int) ($params['id'] ?? 0));
        $password = $backup !== null ? $this->passwords()->passwordFor($backup->id) : null;
        if ($backup === null || $password === null) {
            return $this->json([
                'success' => false,
                'error' => 'Aucun mot de passe n\'est conservé pour cette sauvegarde.',
            ], 404);
        }

        $this->journalService->log(
            'core',
            'backup_password_revealed',
            'security',
            'Mot de passe d\'une sauvegarde affiché',
            ['backup_id' => $backup->id, 'type' => $backup->type],
            AuthSession::getUserAccountId()
        );

        // A credential in the body: no browser or proxy keeps a copy.
        return $this->json(['success' => true, 'password' => $password])
            ->setHeader('Cache-Control', 'no-store');
    }

    /**
     * GET /config/maintenance/backup/{id}/presence (AJAX, JSON) — whether
     * the backup's archive and dump are on the disk now (#847):
     * `{"archive": bool|null, "dump": bool|null}`, null for a component the
     * backup does not have. Asked before a download is followed; downloads
     * nothing, writes nothing.
     *
     * @param array<string, string> $params
     */
    public function backupPresenceStatus(Request $request, array $params): Response
    {
        $backup = $this->backupRepository->findById((int) ($params['id'] ?? 0));
        if ($backup === null) {
            return $this->json(['success' => false, 'error' => 'Sauvegarde introuvable.'], 404);
        }

        return $this->json($this->backupPresence()->of($backup))->setHeader('Cache-Control', 'no-store');
    }

    /**
     * POST /config/maintenance/reset/full/password (AJAX, JSON) — the
     * password the full reset will encrypt its safety copy with (IT-03b).
     *
     * Shown BEFORE the reset, because the reset deletes secrets.enc and
     * the password with it: afterwards, nobody could say it again. The
     * same one every time it is asked for, until the reset runs.
     *
     * @param array<string, string> $params
     */
    public function revealFullResetPassword(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        $token = is_array($data) && is_string($data['_csrf_token'] ?? null) ? $data['_csrf_token'] : null;
        if (($guard = $this->guardCsrfJson($request, $token)) !== null) {
            return $guard;
        }
        if (!$this->backupService->supportsZipEncryption()) {
            return $this->json([
                'success' => false,
                'error' => 'Ce serveur ne sait pas chiffrer les archives : aucune copie de sécurité ne sera prise.',
            ], 409);
        }

        try {
            $password = $this->passwords()->fullResetPassword();
        } catch (\Throwable $e) {
            error_log('Full reset password could not be kept: ' . $e::class);

            return $this->json([
                'success' => false,
                'error' => 'Le mot de passe de la copie de sécurité n\'a pas pu être conservé.',
            ], 500);
        }

        $this->journalService->log(
            'core',
            'full_reset_password_revealed',
            'security',
            'Mot de passe de la copie de sécurité de la réinitialisation complète affiché',
            [],
            AuthSession::getUserAccountId()
        );

        return $this->json(['success' => true, 'password' => $password])
            ->setHeader('Cache-Control', 'no-store');
    }

    /**
     * Generates and keeps the password of a backup row just created, or
     * fails that row: an archive must never be written with a password the
     * site did not manage to keep.
     */
    private function issuePassword(int $backupId): ?Response
    {
        try {
            $this->passwords()->issue($backupId);
        } catch (\Throwable $e) {
            $this->backupRepository->markFailed($backupId, 'Le mot de passe de l\'archive n\'a pas pu être conservé.');
            error_log('Backup password could not be stored: ' . $e::class);

            return $this->json([
                'success' => false,
                'error' => 'Le mot de passe de l\'archive n\'a pas pu être conservé : la sauvegarde n\'est pas créée.',
            ], 500);
        }

        return null;
    }

    private function passwords(): \Core\Maintenance\BackupPasswords
    {
        return \Core\Maintenance\BackupPasswords::forStorage($this->storagePath);
    }

    private function safetyNet(): \Core\Maintenance\BackupSafetyNet
    {
        return new \Core\Maintenance\BackupSafetyNet(
            $this->schedulerService,
            $this->updateHistoryRepository
        );
    }

    /**
     * The badge a row carries when a file it declares is gone (#847) — it
     * replaces the integrity badge « Fichier absent » on that row — with
     * the sentence that says what is lost and what is left.
     *
     * @return array{label: string, title: string}|null
     */
    private static function missingBadge(bool $archiveMissing, bool $dumpMissing): ?array
    {
        return match (true) {
            $archiveMissing && $dumpMissing => [
                'label' => 'Fichiers absents',
                'title' => 'Les fichiers de cette sauvegarde ne sont plus sur ce serveur. Son mot de passe reste '
                    . 'affiché, pour une copie déjà téléchargée.',
            ],
            $archiveMissing => [
                'label' => 'Archive absente',
                'title' => 'L\'archive de cette sauvegarde n\'est plus sur ce serveur. Elle ne peut plus être '
                    . 'téléchargée ni restaurée ; son mot de passe reste affiché, pour une copie déjà '
                    . 'téléchargée.',
            ],
            $dumpMissing => [
                'label' => 'Base de données absente',
                'title' => 'La base de données de cette sauvegarde n\'est plus sur ce serveur. L\'archive se '
                    . 'télécharge encore, mais la sauvegarde ne peut plus être restaurée ici.',
            ],
            default => null,
        };
    }

    private function backupPresence(): \Core\Maintenance\BackupPresence
    {
        return new \Core\Maintenance\BackupPresence($this->fileRepository, $this->storagePath);
    }

    /**
     * Whether a restore is queued or running — an off-site copy being
     * brought back for one included (#847, part 4): one at a time, either
     * way round.
     */
    private function restoreIsLive(): bool
    {
        return $this->schedulerService->hasLiveForTask('core', 'restore_backup')
            || $this->schedulerService->findLive(
                'core',
                \Core\Maintenance\Task\FetchRemoteBackupHandler::TASK_KEY,
                \Core\Maintenance\Task\FetchRemoteBackupHandler::REFERENCE
            ) !== null;
    }

    /**
     * « Restauration terminée. Le site est revenu à la sauvegarde du … »
     * (#847, part 3), for an hour after a restore finished: whoever ran it
     * signs in again (the sessions were invalidated) and lands here. Read
     * from the journal, which the restore keeps.
     */
    private function restoreCompletedNote(): ?string
    {
        $latest = $this->journalService->latest('core', 'backup_restored');
        if ($latest === null || strtotime((string) ($latest['logged_at'] ?? '')) < time() - 3600) {
            return null;
        }
        $context = json_decode((string) ($latest['context'] ?? ''), true);
        $from = is_array($context) && is_string($context['restored_from'] ?? null) ? $context['restored_from'] : null;
        // « Configuration seule » says what came back (issue #2139), from the
        // list or from an uploaded archive alike.
        if (is_array($context)
            && ($context['scope'] ?? null) === \Core\Maintenance\Task\RestoreBackupHandler::CONFIGURATION_SCOPE
        ) {
            return \Core\Maintenance\Task\RestoreBackupHandler::completedSentence($from, true);
        }

        return $from !== null
            ? 'Restauration terminée. Le site est revenu à la sauvegarde du ' . $from . '.'
            : 'Restauration terminée.';
    }

    /**
     * The rows « Sauvegardes récentes » renders, already spelled for the
     * screen.
     *
     * Type label, family label and size all come from PHP rather than from
     * the template, for the reason the disk block above already gives: a
     * choice made in a Twig file is a choice nobody can test — and the
     * deletion confirmation has to name the backup with exactly the same
     * words the row does, or it stops matching the line somebody clicked.
     *
     * @return array<int, array<string, mixed>>
     */
    private function backupList(bool $zipEncryptionSupported): array
    {
        // Read once for the whole list. A secrets file that cannot be read
        // costs the reveal buttons, never the page.
        try {
            $withPassword = $this->passwords()->keptIds();
        } catch (\Throwable) {
            $withPassword = [];
        }

        $presence = $this->backupPresence();
        $rows = [];
        $undoOffered = false;
        foreach ($this->backupRepository->findForList(self::BACKUPS_LISTED) as $backup) {
            $family = \Core\Maintenance\BackupFamily::tryFromType($backup->type);
            // What a row offers follows what is on the disk NOW (#847), not
            // the last integrity check, which can date from yesterday.
            $completed = $backup->status === 'completed';
            $components = $completed ? $presence->of($backup) : ['archive' => null, 'dump' => null];
            $archiveMissing = $components['archive'] === false;
            $dumpMissing = $components['dump'] === false;
            $isExport = $backup->type === \Core\Maintenance\Backup::EXPORT_TYPE;
            $isPortable = $backup->type === \Core\Maintenance\Backup::PORTABLE_TYPE;
            $canRestore = $completed && !$isExport && !$isPortable && !$archiveMissing && !$dumpMissing;
            // The newest copy taken before a restore is how that restore is
            // undone (#847, part 3) — offered under that name, once.
            $undoesRestore = !$undoOffered && $canRestore
                && $backup->type === \Core\Maintenance\Task\RestoreBackupHandler::SAFETY_TYPE;
            $undoOffered = $undoOffered || $undoesRestore;
            $rows[] = [
                'id' => $backup->id,
                'typeLabel' => \Core\Maintenance\Backup::typeLabel($backup->type),
                'familyLabel' => $family?->label(),
                'familyClass' => $family?->badgeClass() ?? 'text-bg-light',
                // A flag rather than the template comparing the French
                // label: the extra warning in the deletion confirmation
                // would vanish silently the day somebody rewords the
                // badge, and nothing would fail.
                'isOperational' => $family === \Core\Maintenance\BackupFamily::Operational,
                // The restore picker reads this: a portable archive is not
                // restorable onto THIS installation, and offering it would
                // start a destructive restore that cannot finish.
                'isPortable' => $isPortable,
                // « Base de données » is an export since #847: downloadable,
                // never restored onto this server — without the site's files
                // of the same date it would leave an inconsistent site.
                'isExport' => $isExport,
                'archivePresent' => $components['archive'],
                'dumpPresent' => $components['dump'],
                'missingBadge' => self::missingBadge($archiveMissing, $dumpMissing),
                'canDownload' => $completed && $components['archive'] === true,
                'canRestore' => $canRestore,
                'undoesRestore' => $undoesRestore,
                // What the copy is, said on its row (#847, part 3) — from
                // its type and date, no column.
                'safetyNote' => $backup->type === \Core\Maintenance\Task\RestoreBackupHandler::SAFETY_TYPE
                    ? 'Copie de sécurité prise avant la restauration du '
                        . \Core\View\DateFilterExtension::frenchDate($backup->createdAt) . ' à '
                        . str_replace(':', ' h ', \Core\View\DateFilterExtension::timeFr($backup->createdAt)) . '.'
                    : null,
                // What a « Configuration seule » restore brings back, said
                // under the picker when it is chosen (#847, part 2).
                'configNote' => match (true) {
                    $backup->type === 'full_config' => 'Seuls les réglages et l\'état des modules reviendront au '
                        . \Core\View\DateFilterExtension::frenchDate($backup->createdAt)
                        . '. Les membres, les finances, les actualités et tout le reste ne bougeront pas.',
                    $undoesRestore => 'Le site reviendra à son état d\'avant la dernière restauration. La liste '
                        . 'des sauvegardes et le journal restent ceux d\'aujourd\'hui.',
                    default => null,
                },
                // Only archives whose generated password the site kept
                // (IT-03): an older one was encrypted with a password its
                // operator typed, and nobody here can say it again.
                'hasPassword' => in_array($backup->id, $withPassword, true),
                // The one archive of this server a restore may still need
                // a typed password for (IT-06): a full backup from before
                // IT-03, encrypted with a password its operator chose and
                // the site never kept. The picker shows the field for it
                // alone; every other archive of this server needs none.
                //
                // Not on a host that cannot encrypt: there, a full backup
                // with no kept password is one IT-04 wrote in clear, and
                // asking for a password it never had would only mislead.
                // RestoreBackupHandler reads the archive itself either way.
                'needsTypedPassword' => $zipEncryptionSupported
                    && in_array($backup->type, ['full_config', 'full_no_gallery', 'full_with_gallery'], true)
                    && !in_array($backup->id, $withPassword, true),
                // What the last verification pass found (§8.101). Null
                // where there is nothing to say — a backup taken an hour
                // ago has not been re-read yet, and a badge saying so
                // would put a word on every row that carries no news.
                'integrityLabel' => $backup->integrityStatus->label(),
                'integrityClass' => $backup->integrityStatus->badgeClass(),
                'integrityExplanation' => $backup->integrityStatus->explanation(),
                'status' => $backup->status,
                'errorMessage' => $backup->errorMessage,
                'createdAt' => $backup->createdAt,
                'fileId' => $backup->fileId,
                'sizeLabel' => $backup->sizeBytes !== null && $backup->sizeBytes > 0
                    ? \Core\Storage\ByteFormatter::format($backup->sizeBytes)
                    : null,
            ];
        }

        return $rows;
    }

    /**
     * GET /api/maintenance/backup-status/{id} (AJAX, JSON) — polled by the
     * Maintenance page while a full backup is generating.
     *
     * @param array<string, string> $params
     */
    public function backupStatus(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $backup = $this->backupRepository->findById($id);
        if ($backup === null) {
            return $this->json(['error' => 'Sauvegarde introuvable.'], 404);
        }

        return $this->json([
            'status' => $backup->status,
            'error_message' => $backup->errorMessage,
            'download_url' => $backup->fileId !== null ? \Core\File\FilePublicIds::urlFor($backup->fileId) : null,
        ]);
    }

    /**
     * POST /config/maintenance/reset/settings (AJAX, JSON) — schedules
     * Task\ResetSettingsHandler. Requires typing KEYWORD_RESET_SETTINGS.
     *
     * @param array<string, string> $params
     */
    public function resetSettings(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }
        if ((string) ($data['confirm_keyword'] ?? '') !== self::KEYWORD_RESET_SETTINGS) {
            return $this->json(['success' => false, 'error' => 'Mot de confirmation incorrect.'], 400);
        }

        $userId = AuthSession::getUserAccountId();
        $actionId = $this->schedulerService->scheduleAfter('core', 'reset_settings', 0, [], null, $userId);

        $this->journalService->log(
            'core',
            'settings_reset_requested',
            'security',
            'Réinitialisation des paramètres par défaut demandée',
            [],
            $userId
        );

        return $this->json(['success' => true, 'action_id' => $actionId]);
    }

    /**
     * POST /config/maintenance/reset/full (AJAX, JSON) — schedules
     * Task\FullResetHandler. Requires typing KEYWORD_FULL_RESET AND
     * checking the explicit "I understand" checkbox — the most destructive
     * action on the site, per module spec double-confirmation requirement.
     * On a host that cannot encrypt an archive there is no safety copy
     * (issue #2138): a further box says so, and its answer travels in the
     * payload, where the handler asks for it again.
     *
     * @param array<string, string> $params
     */
    public function fullReset(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }
        if ((string) ($data['confirm_keyword'] ?? '') !== self::KEYWORD_FULL_RESET) {
            return $this->json(['success' => false, 'error' => 'Mot de confirmation incorrect.'], 400);
        }
        if (($data['confirm_checkbox'] ?? false) !== true) {
            return $this->json(['success' => false, 'error' => 'Vous devez cocher la case de confirmation.'], 400);
        }
        // The safety copy is a portable backup, and its password is erased
        // with secrets.enc (issue #619, IT-03b): it must have been shown,
        // and noted, before anything is erased. FullResetHandler refuses too.
        $payload = [];
        if ($this->backupService->supportsZipEncryption()) {
            // An unreadable secrets file counts as a password never shown:
            // refused in the JSON this endpoint always answers with.
            try {
                $revealed = $this->passwords()->revealedFullResetPassword();
            } catch (\Throwable) {
                $revealed = null;
            }
            if ($revealed === null) {
                return $this->json([
                    'success' => false,
                    'error' => 'Affichez d\'abord le mot de passe de la copie de sécurité, et notez-le.',
                ], 400);
            }
            if (($data['password_noted'] ?? false) !== true) {
                return $this->json([
                    'success' => false,
                    'error' => 'Confirmez avoir noté le mot de passe de la copie de sécurité.',
                ], 400);
            }
        } elseif (($data['no_copy_accepted'] ?? false) !== true) {
            return $this->json([
                'success' => false,
                'error' => 'Confirmez avoir compris qu\'aucune copie de sécurité ne sera prise.',
            ], 400);
        } else {
            $payload[FullResetHandler::WITHOUT_COPY_ACCEPTED] = true;
        }

        $userId = AuthSession::getUserAccountId();
        $actionId = $this->schedulerService->scheduleAfter('core', 'full_reset', 0, $payload, null, $userId);

        $this->journalService->log(
            'core',
            'full_reset_requested',
            'security',
            'Réinitialisation complète demandée',
            ['safety_copy' => $payload === []],
            $userId
        );

        return $this->json(['success' => true, 'action_id' => $actionId]);
    }

    /**
     * POST /config/maintenance/reset/restore — a multipart POST, since
     * source=upload needs a real file upload. Requires typing
     * KEYWORD_RESTORE.
     *
     * The page sends it from a script and asks for JSON (issue #753): a
     * refusal is then shown on the spot under the form, and a queued
     * restore answers with its id for the page to poll resetStatus(). A
     * plain navigation still gets the redirect back with ?restore_id={id},
     * or a flash message.
     *
     * **Nothing is queued for an archive that cannot be opened** (issue
     * #753). An uploaded archive, and an archive of this server whose
     * password the site never kept, are opened here with what was typed
     * (Core\Maintenance\RestoreArchiveCheck) — read-only, no safety copy —
     * and a wrong password is said at once, the upload deleted.
     * RestoreBackupHandler still checks everything itself.
     *
     * **One restore at a time.** While a restore is pending or running —
     * its migration resume passes included, which are rows of the same
     * task — a second is refused, atomically
     * (SchedulerService::scheduleAfterUnlessLive()), and the archive it
     * brought is deleted.
     *
     * The form lives on « Sauvegardes récentes » since issue #619 (IT-06):
     * restoring is what a backup is for, not a reset, and that is where
     * it is looked for. The route keeps its address so nothing that
     * already points at it breaks.
     *
     * @param array<string, string> $params
     */
    public function restoreBackup(Request $request, array $params): Response
    {
        $wantsJson = self::wantsJson($request);
        $guard = $wantsJson
            ? $this->guardCsrfJson($request)
            : $this->guardCsrf($request, self::PAGE_RECENT_BACKUPS);
        if ($guard !== null) {
            return $guard;
        }
        if ((string) $request->getBody('confirm_keyword', '') !== self::KEYWORD_RESTORE) {
            return $this->restoreRefused($wantsJson, 'Mot de confirmation incorrect.');
        }
        // Said before an archive is moved anywhere — the cheap answer for
        // the common case. The guarantee is the scheduling call below.
        if ($this->restoreIsLive()) {
            $this->discardRestoreUpload($request);

            return $this->restoreRefused($wantsJson, self::RESTORE_ALREADY_ACTIVE, 409);
        }

        $userId = AuthSession::getUserAccountId();
        $source = (string) $request->getBody('source', 'server');
        // An archive of this server restores with the password the site
        // kept for it (IT-03) and the page asks for none — except for a
        // full backup from before IT-03, whose password its operator chose
        // and the site never kept. The field is shown for that one alone,
        // and what is typed there is carried like an upload's; for every
        // other archive the kept password wins in RestoreBackupHandler.
        $password = (string) $request->getBody('password', '');
        $encryptedPassword = $password !== ''
            ? base64_encode($this->encryption->encrypt($password, 'backup_password'))
            : null;

        $payload = ['source' => $source, 'encrypted_password' => $encryptedPassword];
        $tempPath = null;

        if ($source === 'upload') {
            $uploadId = (string) $request->getBody('upload_id', '');
            if ($uploadId !== '') {
                // A large archive arrives ahead of this form POST as ~8 MB
                // chunks through restoreUploadChunk() (audit M2 — what lets
                // the document-root-wide post_max_size stay small); the form
                // then references the assembled upload by id. The store binds
                // the id to this session, so another session's id resolves to
                // nothing here.
                $assembled = $this->restoreChunkStore()->assembledPath($uploadId, session_id());
                if ($assembled === null) {
                    return $this->restoreRefused(
                        $wantsJson,
                        'Fichier téléversé introuvable — recommencez l\'envoi.'
                    );
                }
                if ((int) (filesize($assembled) ?: 0) > self::RESTORE_UPLOAD_MAX_BYTES) {
                    $this->restoreChunkStore()->discard($uploadId, session_id());
                    return $this->restoreRefused($wantsJson, 'Le fichier dépasse la taille maximale autorisée.');
                }

                $tempPath = $this->restoreTempPath();
                if (!rename($assembled, $tempPath)) {
                    $this->restoreChunkStore()->discard($uploadId, session_id());
                    return $this->restoreRefused($wantsJson, 'Le téléversement du fichier a échoué.');
                }
            } else {
                $file = $request->getFile('backup_file');
                if ($file === null || $file['error'] !== UPLOAD_ERR_OK) {
                    return $this->restoreRefused($wantsJson, 'Veuillez sélectionner un fichier de sauvegarde valide.');
                }
                $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
                if ($ext !== 'zip') {
                    return $this->restoreRefused($wantsJson, 'Le fichier doit être une archive ZIP.');
                }
                if ($file['size'] > self::RESTORE_UPLOAD_MAX_BYTES) {
                    return $this->restoreRefused($wantsJson, 'Le fichier dépasse la taille maximale autorisée.');
                }

                $tempPath = $this->restoreTempPath();
                if (!move_uploaded_file($file['tmp_name'], $tempPath)) {
                    return $this->restoreRefused($wantsJson, 'Le téléversement du fichier a échoué.');
                }
            }

            try {
                \Core\Maintenance\RestoreArchiveCheck::assertUploadOpens(
                    $tempPath,
                    $password !== '' ? $password : null
                );
            } catch (\Core\Maintenance\BackupException $e) {
                @unlink($tempPath);

                return $this->restoreRefused($wantsJson, $e->getMessage());
            }
            $payload['uploaded_temp_path'] = $tempPath;
        } else {
            $backupId = (int) $request->getBody('backup_id', '0');
            $backup = $this->backupRepository->findById($backupId);
            if ($backup === null || $backup->status !== 'completed') {
                return $this->restoreRefused($wantsJson, 'Sauvegarde introuvable ou incomplète.');
            }
            // A portable archive is refused HERE, before a single row is
            // written. It looks restorable — completed, with a database
            // dump — and the ordinary path would happily replace the live
            // database with it, then fail on `secrets/` while extracting
            // the files and roll back. That cycle is destructive, slow,
            // and entirely avoidable: this archive's restore is IT-07's,
            // and until then the answer is a sentence rather than a
            // recovery.
            if ($backup->type === \Core\Maintenance\Backup::PORTABLE_TYPE) {
                return $this->restoreRefused(
                    $wantsJson,
                    'Une sauvegarde portable ne se restaure pas depuis cette page : elle sert à repartir sur '
                    . 'une installation neuve, à qui vous la téléversez avec sa phrase de passe.'
                );
            }
            // An export holds no files, and a backup whose archive or dump
            // is gone cannot finish: refused here, before anything is
            // queued (#847). The task checks again — a file can disappear
            // between this request and its run.
            if ($backup->type === \Core\Maintenance\Backup::EXPORT_TYPE) {
                return $this->restoreRefused($wantsJson, \Core\Maintenance\BackupPresence::EXPORT_REFUSAL);
            }
            $missing = $this->backupPresence()->refusal($backup);
            if ($missing !== null) {
                return $this->restoreRefused($wantsJson, $missing);
            }
            // A full backup from before IT-03: its password was typed by
            // its operator and never kept, so what was typed now is checked
            // against the archive before anything is queued.
            if ($backup->fileId !== null && $this->passwords()->passwordFor($backup->id) === null) {
                $archive = $this->fileRepository->findById($backup->fileId);
                if ($archive !== null) {
                    try {
                        \Core\Maintenance\RestoreArchiveCheck::assertServerArchiveOpens(
                            $this->storagePath . '/' . $archive->relativePath,
                            $password !== '' ? $password : null
                        );
                    } catch (\Core\Maintenance\BackupException $e) {
                        return $this->restoreRefused($wantsJson, $e->getMessage());
                    }
                }
            }
            $payload['backup_id'] = $backupId;
        }

        $actionId = $this->schedulerService->scheduleAfterUnlessLive(
            'core',
            'restore_backup',
            0,
            $payload,
            null,
            $userId
        );
        if ($actionId === null) {
            // Another restore was queued between the check above and here:
            // this archive will never be read.
            if ($tempPath !== null) {
                @unlink($tempPath);
            }

            return $this->restoreRefused($wantsJson, self::RESTORE_ALREADY_ACTIVE, 409);
        }

        $this->journalService->log(
            'core',
            'backup_restore_requested',
            'security',
            'Restauration de sauvegarde demandée',
            ['source' => $source],
            $userId
        );

        if ($wantsJson) {
            return $this->json(['success' => true, 'action_id' => $actionId]);
        }

        return $this->redirect(self::PAGE_RECENT_BACKUPS . '?restore_id=' . $actionId);
    }

    /**
     * A restore refused: under the form for the page's script, as a flash
     * message after the redirect for a plain navigation.
     */
    private function restoreRefused(bool $wantsJson, string $message, int $status = 400): Response
    {
        if ($wantsJson) {
            return $this->json(['success' => false, 'error' => $message], $status);
        }
        FlashMessage::set('error', $message);

        return $this->redirect(self::PAGE_RECENT_BACKUPS);
    }

    /** The chunked upload a refused restore referenced, deleted: nothing will read it. */
    private function discardRestoreUpload(Request $request): void
    {
        $uploadId = (string) $request->getBody('upload_id', '');
        if ($uploadId === '') {
            return;
        }
        try {
            $this->restoreChunkStore()->discard($uploadId, session_id());
        } catch (\Core\File\UploadException) {
        }
    }

    /**
     * Whether the caller asked for JSON — the page's script does; a
     * navigation's Accept header names HTML.
     */
    private static function wantsJson(Request $request): bool
    {
        $accept = (string) $request->getServer('HTTP_ACCEPT', '');

        return str_contains($accept, 'application/json') && !str_contains($accept, 'text/html');
    }

    /**
     * POST /config/maintenance/restore-upload-chunk (AJAX, JSON) — one
     * ~8 MB chunk of a backup archive being uploaded for restoration
     * (audit M2: chunking keeps the document-root-wide post_max_size small
     * while a 500 MB archive can still be sent). The chunks arrive BEFORE
     * the restore form POST, which then references the assembled file by
     * upload_id; the store binds the id to this session. CSRF and the
     * route's superadmin gate are checked on every chunk.
     *
     * @param array<string, string> $params
     */
    public function restoreUploadChunk(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrfJson($request)) !== null) {
            return $guard;
        }

        $uploadId = (string) $request->getBody('upload_id', '');
        // An archive that could not be restored once it arrived (issue
        // #753): refused at the first fragment it sends, and what it had
        // already sent is deleted.
        if ($this->restoreIsLive()) {
            $this->discardRestoreUpload($request);

            return $this->json(['success' => false, 'error' => self::RESTORE_ALREADY_ACTIVE], 409);
        }
        $chunk = $request->getFile('file');
        if ($chunk === null || empty($chunk['tmp_name'])) {
            return $this->json(['success' => false, 'error' => 'Aucun fragment envoyé.'], 400);
        }

        $offset = (int) $request->getBody('chunk_offset', '0');
        $isLast = (string) $request->getBody('last', '0') === '1';

        $store = $this->restoreChunkStore();

        try {
            $store->appendChunk(
                $uploadId,
                session_id(),
                $offset,
                (string) $chunk['tmp_name'],
                $isLast,
                self::RESTORE_UPLOAD_MAX_BYTES
            );
        } catch (\Core\File\UploadException $e) {
            try {
                $received = $store->receivedBytes($uploadId, session_id());
            } catch (\Core\File\UploadException) {
                $received = 0;
            }
            // UploadException is marked UserFacingException — its sentence
            // survives; the gate covers the empty-message case.
            return $this->json([
                'success' => false,
                'error' => UserFacingMessage::from(
                    $e,
                    'Ce fragment de l\'archive n\'a pas pu être enregistré — relancez l\'envoi du fichier de '
                    . 'sauvegarde.'
                ),
                'received' => $received,
            ], 409);
        }

        return $this->json(['success' => true, 'received' => $store->receivedBytes($uploadId, session_id())]);
    }

    private function restoreChunkStore(): \Core\File\ChunkedUploadStore
    {
        return new \Core\File\ChunkedUploadStore($this->storagePath, $this->diskBudget());
    }

    /**
     * Built here rather than injected, following restoreChunkStore()
     * immediately above: this controller already carries both of the disk
     * budget's dependencies, and a sixteenth constructor argument would
     * move every construction site to say nothing new.
     */
    private function diskBudget(): \Core\Storage\DiskBudget
    {
        return new \Core\Storage\DiskBudget($this->storagePath, $this->settingService);
    }

    /**
     * A fresh unguessable path under storage/temp for the archive the
     * restore job will consume.
     */
    private function restoreTempPath(): string
    {
        $tempDir = $this->storagePath . '/temp';
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        return $tempDir . '/restore_upload_' . bin2hex(random_bytes(16)) . '.zip';
    }

    /**
     * GET /api/maintenance/reset-status/{id} (AJAX, JSON) — polled by the
     * Maintenance page while a "Réinitialisation" action runs. {id} is the
     * scheduled_actions row id (Core\Scheduler\SchedulerService::
     * scheduleAfter()'s return value) — reused directly rather than a
     * dedicated history table, since Core\Scheduler already tracks
     * pending/processing/done/failed/canceled.
     *
     * @param array<string, string> $params
     */
    public function resetStatus(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $action = $this->schedulerService->findById($id);
        if ($action === null) {
            return $this->json(['error' => 'Action introuvable.'], 404);
        }

        return $this->json([
            'status' => $action['status'],
            'error_message' => $action['last_error'],
        ]);
    }

    /**
     * POST /config/maintenance/auto-update/save (AJAX, JSON) — the "Mises
     * à jour automatiques" section's toggle/level/schedule, all saved
     * together on one "Enregistrer" click (module spec).
     *
     * @param array<string, string> $params
     */
    public function saveAutoUpdatePreferences(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $enabled = (bool) ($data['enabled'] ?? false);
        $level = (string) ($data['level'] ?? '');

        if (!in_array($level, self::AUTO_UPDATE_LEVELS, true)) {
            return $this->json(['success' => false, 'error' => 'Niveau de version invalide.'], 400);
        }

        $userId = AuthSession::getUserAccountId();

        // 'dev' tracks a branch installed immediately on every push, with
        // no weekly slot — mutually exclusive with the semver levels below
        // by construction of the radio group itself (module spec).
        if ($level === 'dev') {
            $branch = trim((string) ($data['branch'] ?? ''));
            if ($branch === '' || strlen($branch) > 100) {
                return $this->json(['success' => false, 'error' => 'Nom de branche invalide.'], 400);
            }

            $this->settingService->set('auto_update_enabled', $enabled ? '1' : '0');
            $this->settingService->set('auto_update_level', $level);
            $this->settingService->set('dev_update_branch', $branch);

            // Development mode takes over the install path entirely — a
            // release install still waiting for its weekly slot from before
            // the switch must not fire later (GitHubWebhookService never
            // schedules one while 'dev' is active, and a leftover one would
            // silently downgrade the branch build back to the release).
            $this->reconcilePendingScheduledInstall($enabled, $level, null, null, $userId);

            $this->journalService->log(
                'core',
                'auto_update_settings_changed',
                'security',
                'Préférences de mise à jour automatique modifiées (mode développement)',
                ['enabled' => $enabled, 'level' => $level, 'branch' => $branch],
                $userId
            );

            return $this->json(['success' => true]);
        }

        $day = (string) ($data['day'] ?? '');
        $time = (string) ($data['time'] ?? '');

        if (!in_array($day, self::WEEK_DAYS, true)) {
            return $this->json(['success' => false, 'error' => 'Jour invalide.'], 400);
        }
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            return $this->json(['success' => false, 'error' => 'Heure invalide (format HH:MM attendu).'], 400);
        }

        $this->settingService->set('auto_update_enabled', $enabled ? '1' : '0');
        $this->settingService->set('auto_update_level', $level);
        $this->settingService->set('auto_update_day', $day);
        $this->settingService->set('auto_update_time', $time);

        $this->reconcilePendingScheduledInstall($enabled, $level, $day, $time, $userId);

        $this->journalService->log(
            'core',
            'auto_update_settings_changed',
            'info',
            'Préférences de mise à jour automatique modifiées',
            ['enabled' => $enabled, 'level' => $level, 'day' => $day, 'time' => $time],
            $userId
        );

        return $this->json(['success' => true]);
    }

    /**
     * Keeps the release install still waiting for its weekly slot (if any
     * — GitHubWebhookService's SCHEDULED_INSTALL_REFERENCE) consistent
     * with the preferences that were just saved: canceled when auto-update
     * was turned off, the channel switched to 'dev', or the (possibly
     * narrowed) level no longer allows that release's bump type; moved to
     * the newly-saved day/time otherwise. Without this, "Enregistrer"
     * silently left the pending install exactly as the OLD preferences had
     * scheduled it — firing after the admin disabled auto-updates or
     * switched to development mode, or at the old day/time forever.
     */
    private function reconcilePendingScheduledInstall(
        bool $enabled,
        string $level,
        ?string $day,
        ?string $time,
        ?int $userId
    ): void
    {
        $pending = $this->schedulerService->find(
            'core',
            'install_update',
            GitHubWebhookService::SCHEDULED_INSTALL_REFERENCE
        );
        if ($pending === null) {
            return;
        }

        $payload = json_decode((string) ($pending['payload'] ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        $historyId = (int) ($payload['history_id'] ?? 0);
        $history = $historyId > 0 ? $this->updateHistoryRepository->findById($historyId) : null;

        $installedVersion = VersionFile::read(dirname($this->storagePath));
        $stillWanted = $enabled
            && $level !== 'dev'
            && $day !== null && $time !== null
            && $history !== null
            && $history->status === 'pending'
            && VersionFile::isNewerThan($history->versionTo, $installedVersion)
            && GitHubWebhookService::isBumpAllowed($installedVersion, $history->versionTo, $level);

        if ($stillWanted) {
            $newRunAt = GitHubWebhookService::nextOccurrence($day, $time, new \DateTimeImmutable());
            if ($newRunAt->format('Y-m-d H:i:s') === (string) $pending['run_at']) {
                return; // Same slot — nothing to move.
            }

            if (!$this->cancelWeeklySlot((int) $pending['id'])) {
                return; // Taken over by « Installer maintenant », or claimed.
            }
            $this->schedulerService->schedule(
                'core',
                'install_update',
                $newRunAt,
                $payload,
                GitHubWebhookService::SCHEDULED_INSTALL_REFERENCE
            );
            return;
        }

        if (!$this->cancelWeeklySlot((int) $pending['id'])) {
            return; // Taken over by « Installer maintenant », or claimed.
        }
        if ($history !== null && $history->status === 'pending') {
            // Terminal status so the "Historique des mises à jour" table
            // doesn't show this abandoned row as "En cours" forever —
            // skipped, not failed: it never started (issue #622).
            $this->updateHistoryRepository->markSkipped(
                $historyId,
                'Installation planifiée annulée suite au changement des préférences de mise à jour automatique.'
            );
        }

        $this->journalService->log(
            'core',
            'auto_update_canceled',
            'info',
            'Installation automatique planifiée annulée suite au changement des préférences',
            ['history_id' => $historyId],
            $userId
        );
    }

    /**
     * POST /api/maintenance/webhook-secret (AJAX, JSON) — generates (or
     * regenerates, replacing any existing one) the shared secret GitHub
     * signs webhook requests with. Returned in cleartext exactly once, in
     * this response — never persisted anywhere it could be read back
     * (secrets.enc only, never Core\Config\SettingService — see module
     * spec's "Ne pas stocker le secret webhook dans settings ou en code").
     *
     * @param array<string, string> $params
     */
    public function generateWebhookSecret(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $wasConfigured = $this->webhookSecret() !== '';
        $newSecret = bin2hex(random_bytes(32));

        $this->secretManager->updateSecrets(static function (array $secrets) use ($newSecret): array {
            $secrets['github_webhook_secret'] = $newSecret;

            return $secrets;
        });

        $userId = AuthSession::getUserAccountId();
        $this->journalService->log(
            'core',
            $wasConfigured ? 'webhook_secret_regenerated' : 'webhook_secret_generated',
            'security',
            $wasConfigured
                ? 'Secret du webhook GitHub régénéré (l\'ancien webhook cessera de fonctionner)'
                : 'Secret du webhook GitHub généré',
            [],
            $userId
        );

        return $this->json(['success' => true, 'secret' => $newSecret]);
    }

    /**
     * Release notes (stable channel) or commit message (dev channel) for
     * the currently INSTALLED version — so an admin looking at the
     * Maintenance page can see what they're actually running, not just its
     * number/sha. Cached in settings, keyed by the exact installed-version
     * string ($raw): a page view after an update naturally lands on a
     * cache miss (the key no longer matches) and refetches once; every
     * view in between reuses the cache instead of hitting the GitHub API
     * on every single page load. Best-effort — a network hiccup here must
     * never break the page, it just leaves the notes blank for this view
     * and retries on the next one (nothing is cached on failure).
     *
     * @return array{notes: string, url: string}
     */
    private function installedVersionNotes(string $installedVersionRaw, ?string $installedVersionCommit): array
    {
        $cachedFor = (string) ($this->settingService->get('installed_version_notes_for') ?: '');
        if ($cachedFor === $installedVersionRaw) {
            return [
                'notes' => (string) ($this->settingService->get('installed_version_notes') ?: ''),
                'url' => (string) ($this->settingService->get('installed_version_notes_url') ?: ''),
            ];
        }

        try {
            $client = $this->releaseClient();
            if ($installedVersionCommit !== null) {
                $commit = $client->getCommit($installedVersionCommit);
                $notes = $commit !== null ? trim($commit->message) : '';
                $url = $commit !== null ? $commit->htmlUrl : '';
            } else {
                $release = $client->getReleaseByTag($installedVersionRaw);
                $notes = $release !== null ? $release->body : '';
                $url = $release !== null ? $release->htmlUrl : '';
            }
        } catch (UpdateException) {
            return ['notes' => '', 'url' => ''];
        }

        $this->settingService->setInternal('installed_version_notes', $notes);
        $this->settingService->setInternal('installed_version_notes_url', $url);
        $this->settingService->setInternal('installed_version_notes_for', $installedVersionRaw);

        return ['notes' => $notes, 'url' => $url];
    }

    /**
     * A dev/branch install's VersionFile content is literally
     * "dev-{7-char-sha}" (Task\InstallUpdateHandler writes
     * update_history.version_to as-is — see GitHubWebhookService::
     * handlePushEvent()/installDevBranchUpdate()'s shared "dev-{sha}"
     * convention) — the commit is already tracked, just not split out for
     * display. Splits it into a clean "dev" label plus the commit shown
     * separately, rather than the raw concatenated string.
     *
     * @return array{0: string, 1: ?string} [display, commit]
     */
    private static function splitInstalledVersion(string $raw): array
    {
        if (preg_match('/^dev-([0-9a-f]{7,40})$/', $raw, $matches)) {
            return ['dev', $matches[1]];
        }

        return [$raw, null];
    }

    /**
     * The automatic-update channel's health: when it last actually
     * installed something, and whether its silence has gone on long enough
     * to be worth an administrator's attention.
     *
     * This exists because every other sign of that channel is green even
     * when it has stopped working. A push webhook answers HTTP 200 whether
     * it installed the push or ignored it (Core\Http\Controller\
     * WebhookController returns GitHubWebhookService's result as-is, and
     * "ignored" is a perfectly ordinary result — a push to another branch
     * is one), so GitHub's delivery log shows success either way. Nothing
     * else on this page changes. A site can therefore sit frozen for
     * hundreds of commits and look healthy from every angle, which is
     * exactly what happened before this was added.
     *
     * Only the `dev` channel is warned about. It installs every push to
     * the tracked branch, so silence there means something stopped
     * working. A patch/minor/major channel is legitimately silent for as
     * long as nobody publishes a release, and crying wolf about that is
     * how an administrator learns to ignore the badge.
     *
     * @return array{last_success: ?string, last_version: ?string, silent_days: ?int, warn: bool}
     */
    private function autoUpdateHealth(bool $enabled, string $level): array
    {
        $last = $this->updateHistoryRepository->findLastCompleted();
        $lastAt = ($last !== null && $last->completedAt !== null && $last->completedAt !== '')
            ? $last->completedAt
            : null;

        // An unparseable stored timestamp is a reason to say "unknown",
        // never a reason to fail rendering the page the administrator came
        // here to read — which is exactly what fromStorage() answers.
        $since = DateInput::fromStorage($lastAt);
        $silentDays = null;
        if ($since !== null) {
            $elapsed = (new \DateTimeImmutable())->getTimestamp() - $since->getTimestamp();
            $silentDays = (int) floor($elapsed / 86400);
        }

        // No completed update at all warns too: on the dev channel that is
        // not "new site, nothing to do yet" but "this has never once
        // worked", which is the same thing an administrator needs to check.
        $warn = $enabled
            && $level === 'dev'
            && ($silentDays === null || $silentDays >= self::AUTO_UPDATE_SILENT_DAYS);

        return [
            'last_success' => $lastAt,
            'last_version' => $last?->versionTo,
            'silent_days' => $silentDays,
            'warn' => $warn,
        ];
    }

    private function webhookSecret(): string
    {
        try {
            $secrets = $this->secretManager->readSecrets();
        } catch (\Throwable) {
            return '';
        }

        return (string) ($secrets['github_webhook_secret'] ?? '');
    }

    /**
     * The one retention/deletion path, shared with every background task
     * that creates a backup — never a second copy of "unlink the files,
     * delete the row", which is how a `backups` row's SECOND file ends up
     * orphaned on disk.
     */
    private function retention(): \Core\Maintenance\BackupRetention
    {
        return new \Core\Maintenance\BackupRetention(
            $this->backupRepository,
            $this->fileRepository,
            $this->storagePath,
            $this->settingService,
            $this->safetyNet()
        );
    }
}
