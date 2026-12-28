<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Database\Connection;
use Core\Database\IncompleteMigrationException;
use Core\Database\InstallationDatabase;
use Core\Database\MigrationResult;
use Core\Database\MigrationRunner;
use Core\Database\SchemaFiles;
use Core\Database\SchemaComparator;
use Core\Database\SchemaIntrospector;
use Core\Database\SqlParser;
use Core\Config\FirstStepsService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Exception\UserFacingException;
use Core\Exception\UserFacingMessage;
use Core\File\ChunkedUploadStore;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\RequestScheme;
use Core\Http\Response;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\DkimManager;
use Core\Mail\DnsCheckMemory;
use Core\Mail\DnsVerifier;
use Core\Mail\MailServiceFactory;
use Core\Maintenance\BackupException;
use Core\Maintenance\BackupService;
use Core\Maintenance\Portable\DepositedArchive;
use Core\Maintenance\Portable\PortableArchive;
use Core\Maintenance\Portable\PortableRestore;
use Core\Maintenance\VersionFile;
use Core\Photo\UnitLogoService;
use Core\Scheduler\CronHealth;
use Core\Security\AuthSession;
use Core\Security\BootstrapHandoff;
use Core\Security\SetupTokenAttempts;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\MasterKeyException;
use Core\Security\PasswordPolicy;
use Core\Security\SecretManager;
use Core\Security\SessionStore;
use Core\Security\StoredCredentialDestination;
use Core\Statistics\InstallationDateService;
use Core\Statistics\InstallationIdentityService;
use Core\Storage\Location\DeclaredStorageDirectories;
use Twig\Environment;

class SetupController extends AbstractController
{
    private ?SettingService $settingService = null;
    private ?JournalService $journalService = null;
    // Nullable/setter-injected like the two above: the first-run
    // instantiation of this controller (public/index.php, before
    // secrets.enc exists) happens before there's any database to build a
    // real UnitLogoService against — see index()'s own is_initialized
    // gating of the logo block, which never renders while this stays null.
    private ?UnitLogoService $unitLogoService = null;

    /**
     * The assembled portable archive's ceiling.
     *
     * A unit's site without its gallery: the database, the documents, the
     * member photos. Two gigabytes is well past what that has ever been
     * and still small enough to be a refusal rather than a disk filling up
     * silently on a shared host.
     */
    private const PORTABLE_UPLOAD_MAX_BYTES = 2 * 1024 * 1024 * 1024;

    /**
     * How long the wizard waits for the schema to be whole (#909): thirty
     * of MigrationRunner's twenty-second slices, and still an answer
     * rather than a page that never loads.
     */
    private const MIGRATION_WAIT_SECONDS = 600;

    /** One slice: MigrationRunner's own default, the budget #909 was found on. */
    private const MIGRATION_SLICE_SECONDS = 20;

    /**
     * Slices in a row that change nothing before the wait is given up: a
     * concurrent migration holding the lock answers that way at once, and
     * so does one stuck on the same failing statements until the runner
     * abandons it. Ten seconds of it, at the pause below.
     */
    private const STALLED_SLICES_ALLOWED = 50;

    private const STALLED_SLICE_PAUSE_MICROSECONDS = 200_000;

    /** The restore mode's answer when the archive it was showing is gone (#719). */
    private const NO_DEPOSITED_ARCHIVE = 'Aucune sauvegarde déposée sur le serveur — envoyez-la à nouveau.';

    public function __construct(
        protected Environment $twig,
        private SecretManager $secretManager,
        private DkimManager $dkimManager,
        private string $schemaPath,
        private string $publicDir = '',
        /**
         * Builds the runner migrateToCompletion() drives. Null is the real
         * one; a test passes a runner whose slices run out of time, to prove
         * the wizard still waits for the whole schema (issue #909).
         *
         * @var (\Closure(Connection): MigrationRunner)|null
         */
        private ?\Closure $migrationRunnerFactory = null
    ) {
    }

    public function setSettingService(SettingService $settingService): void
    {
        $this->settingService = $settingService;
    }

    public function setJournalService(JournalService $journalService): void
    {
        $this->journalService = $journalService;
    }

    public function setUnitLogoService(UnitLogoService $unitLogoService): void
    {
        $this->unitLogoService = $unitLogoService;
    }

    /**
     * GET /setup — render the setup form.
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $isInitialized = $this->secretManager->isInitialized();

        if (!$isInitialized) {
            $gate = $this->checkTokenGate();
            if ($gate !== null) {
                return $gate;
            }
        }

        $currentValues = [];

        if ($isInitialized) {
            $secrets = $this->secretManager->readSecrets();

            // Non-secret settings may have been migrated to the settings table
            $setting = fn(string $key): string =>
                $this->settingService !== null
                    ? ($this->settingService->get($key) ?? ($secrets[$key] ?? ''))
                    : ($secrets[$key] ?? '');

            $currentValues = [
                'db_host' => $secrets['db_host'] ?? 'localhost',
                'db_port' => $secrets['db_port'] ?? 3306,
                'db_name' => $secrets['db_name'] ?? '',
                'db_user' => $secrets['db_user'] ?? '',
                'db_password' => '',
                'site_name' => $setting('site_name'),
                'short_name' => $setting('short_name'),
                'base_url' => $setting('base_url'),
                'mail_mode' => $secrets['mail_mode'] ?? 'smtp',
                'smtp_host' => $secrets['smtp_host'] ?? '',
                'smtp_port' => $secrets['smtp_port'] ?? 587,
                'smtp_user' => $secrets['smtp_user'] ?? '',
                'smtp_password' => '',
                'mail_from_address' => $setting('mail_from_address'),
                'mail_from_name' => $setting('mail_from_name'),
                'dkim_selector' => $setting('dkim_selector'),
                'dmarc_report_email' => $setting('dmarc_report_email'),
                'admin_email' => $secrets['admin_email'] ?? '',
                'admin_password' => '',
                'admin_password_confirm' => '',
            ];
        } else {
            $currentValues = ['base_url' => $this->resolveDefaultBaseUrl($request)];
        }

        // The restore mode (#719): an archive is waiting on the server —
        // deposited by the bootstrap, uploaded here earlier, or copied by
        // FTP. Abandoned ones are purged first, so a week-old copy of a
        // unit's data never resurfaces as « the archive to restore ».
        $deposited = null;
        if (!$isInitialized) {
            $deposit = new DepositedArchive($this->installRoot());
            $deposit->purgeAbandoned(time());
            if ($deposit->exists()) {
                $hints = $deposit->hints();
                $deposited = [
                    'size_bytes' => $deposit->sizeBytes(),
                    'deposited_at' => $deposit->depositedAt(),
                    'version' => $hints?->version,
                    'site_url' => $hints?->siteUrl,
                    // Written in UTC, shown in the site's own zone, read
                    // like any stored datetime (|datetime_fr).
                    'created_at' => $hints?->createdAt
                        ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                        ->format('Y-m-d H:i:s'),
                    'kind_label' => $hints?->kindLabel(),
                    'installed_version' => VersionFile::read($this->installRoot()),
                ];
            }
        }

        $csrfToken = CsrfGuard::generateToken();

        return $this->render('setup/index.html.twig', [
            'is_initialized' => $isInitialized,
            'values' => $currentValues,
            'errors' => [],
            'csrf_token' => $csrfToken,
            'has_dkim_key' => $this->dkimManager->hasKey(),
            'dkim_public_key' => $this->dkimManager->hasKey() ? $this->dkimManager->getPublicKey() : null,
            'cron_script_path' => $this->publicDir !== '' ? rtrim($this->publicDir, '/') . '/cron.php' : null,
            // Built in ONE place (Core\Scheduler\CronHealth), shared with
            // the maintenance page's health block — the exact line an
            // operator copies must never exist in two spellings.
            'cron_crontab_line' => CronHealth::crontabLine($this->publicDir),
            'cron_state' => $this->cronHealth()->status()->state,
            // Only meaningful once initialized (see the template's own
            // is_initialized gate on the whole logo block) — false rather
            // than null when the service isn't wired yet, so the template
            // never has to special-case an undefined/null value.
            'unit_logo_is_custom' => $this->unitLogoService?->hasCustomLogo() ?? false,
            'deposited_archive' => $deposited,
        ]);
    }

    /**
     * POST /setup/test-db — AJAX: test database connection.
     *
     * @param array<string, string> $params
     */
    public function testDatabase(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified();
        if ($gate !== null) {
            return $gate;
        }

        // setup.js reads `message`, not `error` — keep the key, unify the sentence.
        if (!CsrfGuard::validateRequest()) {
            return $this->json(['success' => false, 'message' => self::SESSION_EXPIRED_MESSAGE], 403);
        }

        $host = (string) $request->getBody('db_host', 'localhost');
        $port = (int) $request->getBody('db_port', 3306);
        $dbName = (string) $request->getBody('db_name', '');
        $user = (string) $request->getBody('db_user', '');
        $password = (string) $request->getBody('db_password', '');

        // The page says an empty field keeps the password on file, and the
        // save does: the test, which unlocks « Enregistrer », must agree.
        if ($password === '' && $this->secretManager->isInitialized()) {
            try {
                $stored = $this->secretManager->readSecrets();
            } catch (\Throwable $e) {
                error_log('ScoutMagic setup could not read the stored credentials: ' . $e::class);
                $stored = [];
            }
            if (!self::sameDatabaseServer($stored, ['db_host' => $host, 'db_port' => $port, 'db_user' => $user])) {
                return $this->json([
                    'success' => false,
                    'message' => StoredCredentialDestination::PASSWORD_REQUIRED,
                ]);
            }
            $password = (string) ($stored['db_password'] ?? '');
        }

        $connection = new Connection($host, $port, $dbName, $user, $password);
        $result = $connection->testConnection();

        if ($result !== true) {
            return $this->json(['success' => false, 'message' => $result]);
        }

        // A leftover database from a prior install (files replaced, DB
        // untouched) generates a brand-new encryption key against old
        // encrypted rows — a guaranteed DecryptionException down the line.
        // Only relevant for a genuinely first-time setup; an already-
        // initialized site's own database is never empty. This site's own
        // schema with nobody in it holds no such row (issue #2138).
        $hasExistingTables = false;
        $tableCount = 0;
        if (!$this->secretManager->isInitialized()) {
            $database = new InstallationDatabase($connection->getPdo());
            $tableCount = count($database->tables());
            $hasExistingTables = $tableCount > 0 && !$database->isOwnSchemaWithNobodyInIt($this->schemaFileSet());
        }

        return $this->json([
            'success' => true,
            'message' => 'Connexion réussie',
            'has_existing_tables' => $hasExistingTables,
            'table_count' => $tableCount,
        ]);
    }

    /**
     * POST /setup/install-database — AJAX: test the connection, refuse (same
     * warning as testDatabase()) if the database already has tables that
     * are not this application's own schema with nobody in it, and
     * otherwise run the actual schema migration right here — separating
     * the potentially slow first schema creation (35+ CREATE TABLE
     * statements from scratch) from the much lighter final "Installer"
     * form submission, which used to bundle it together with secret
     * generation and admin-account creation in one opaque request. First-
     * time setup only; the already-initialized "update settings" flow
     * keeps using the lightweight testDatabase() above, which never
     * migrates just because a DB password was re-verified.
     *
     * @param array<string, string> $params
     */
    public function installDatabase(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified();
        if ($gate !== null) {
            return $gate;
        }

        if ($this->secretManager->isInitialized()) {
            return $this->json(
                ['success' => false, 'message' => 'Action indisponible : le site est déjà configuré.'],
                403
            );
        }
        // setup.js reads `message`, not `error` — keep the key, unify the sentence.
        if (!CsrfGuard::validateRequest()) {
            return $this->json(['success' => false, 'message' => self::SESSION_EXPIRED_MESSAGE], 403);
        }

        $host = (string) $request->getBody('db_host', 'localhost');
        $port = (int) $request->getBody('db_port', 3306);
        $dbName = (string) $request->getBody('db_name', '');
        $user = (string) $request->getBody('db_user', '');
        $password = (string) $request->getBody('db_password', '');

        $connection = new Connection($host, $port, $dbName, $user, $password);
        $result = $connection->testConnection();
        if ($result !== true) {
            return $this->json(['success' => false, 'message' => $result]);
        }

        // The schema this very step created before the page was reloaded, or
        // what a full reset emptied, is taken over (issue #2138): the
        // migration below finds it whole, or finishes it.
        $database = new InstallationDatabase($connection->getPdo());
        $tableCount = count($database->tables());
        if ($tableCount > 0 && !$database->isOwnSchemaWithNobodyInIt($this->schemaFileSet())) {
            return $this->json([
                'success' => true,
                'has_existing_tables' => true,
                'table_count' => $tableCount,
            ]);
        }

        try {
            $migrationResult = $this->migrateToCompletion($connection);
        } catch (IncompleteMigrationException $e) {
            return $this->json(['success' => false, 'message' => $e->getMessage()]);
        }

        $this->journalService?->log(
            'core',
            'setup_database_installed',
            'security',
            'Base de données installée depuis l\'assistant de configuration',
            [
                'statements_executed' => $migrationResult->executedCount(),
                'warnings' => $migrationResult->warningTotal()
            ]
        );

        return $this->json([
            'success' => true,
            'has_existing_tables' => false,
            'migrated' => true,
            'table_count' => count((new SchemaIntrospector($connection->getPdo()))->getTables()),
            'statements_executed' => $migrationResult->executedCount(),
            'warnings' => $migrationResult->warnings,
        ]);
    }

    /**
     * POST /setup/restore-portable-chunk — one chunk of a portable archive
     * on its way in, before the restore below consumes it.
     *
     * The same mechanism the Maintenance page uses, for the same reason: a
     * unit's archive is routinely larger than the `post_max_size` a shared
     * host allows, and this is the one page where "upload it from the
     * Maintenance screen instead" is not an answer — there is no site yet.
     *
     * The chunk store takes no disk budget here, and that is correct
     * rather than a shortcut: the budget reads a quota out of `settings`,
     * and at this point in the wizard there is no database to read it
     * from. The store still enforces its own ceiling.
     *
     * @param array<string, string> $params
     */
    public function restorePortableChunk(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified();
        if ($gate !== null) {
            return $gate;
        }
        if ($this->secretManager->isInitialized()) {
            return $this->json(
                ['success' => false, 'message' => 'Action indisponible : le site est déjà configuré.'],
                403
            );
        }
        if (!CsrfGuard::validateRequest()) {
            return $this->json(['success' => false, 'message' => self::SESSION_EXPIRED_MESSAGE], 403);
        }

        // Field names and response shape are the shared uploader's, not
        // this endpoint's invention: public/assets/js/chunked-upload.js
        // sends `file`/`chunk_offset`/`last` and resumes from `received`
        // on a 409. One contract, two servers.
        $uploadId = (string) $request->getBody('upload_id', '');
        $chunk = $request->getFile('file');
        if ($chunk === null || empty($chunk['tmp_name'])) {
            return $this->json(['success' => false, 'error' => 'Aucun fragment envoyé.'], 400);
        }

        $store = new ChunkedUploadStore($this->storageRoot());

        try {
            $store->appendChunk(
                $uploadId,
                session_id(),
                (int) $request->getBody('chunk_offset', '0'),
                (string) $chunk['tmp_name'],
                (string) $request->getBody('last', '0') === '1',
                self::PORTABLE_UPLOAD_MAX_BYTES
            );
        } catch (\Core\File\UploadException $e) {
            try {
                $received = $store->receivedBytes($uploadId, session_id());
            } catch (\Core\File\UploadException) {
                $received = 0;
            }

            return $this->json([
                'success' => false,
                'error' => UserFacingMessage::from(
                    $e,
                    'Ce fragment de l\'archive n\'a pas pu être enregistré — relancez l\'envoi.'
                ),
                'received' => $received,
            ], 409);
        }

        return $this->json(['success' => true, 'received' => $store->receivedBytes($uploadId, session_id())]);
    }

    /**
     * POST /setup/restore-portable — the other way to finish this wizard.
     *
     * **Why this exists here at all**, rather than only on the Maintenance
     * page: the day a portable backup is needed is the day there is no
     * site. No database, no Maintenance page, no login. Offering the
     * restore only from inside a working installation would mean
     * completing the whole wizard first — inventing a unit name, an
     * administrator, an email configuration — and then overwriting every
     * bit of it seconds later.
     *
     * It sits immediately after the database step because that is
     * everything it needs: an empty database to fill, and the credentials
     * reaching it, which are the one thing the archive must NOT bring
     * (D5).
     *
     * Unlike the scheduled restore, this one migrates in the same request.
     * It can, because a portable restore never replaces the code it is
     * running under — see `PortableArchive::RESTORED_TREE`. There is no
     * safety backup either, and nothing to roll back to: the database this
     * writes into was empty a moment ago, which is checked rather than
     * assumed.
     *
     * @param array<string, string> $params
     */
    public function restorePortable(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified();
        if ($gate !== null) {
            return $gate;
        }
        if ($this->secretManager->isInitialized()) {
            return $this->json(
                ['success' => false, 'message' => 'Action indisponible : le site est déjà configuré.'],
                403
            );
        }
        if (!CsrfGuard::validateRequest()) {
            return $this->json(['success' => false, 'message' => self::SESSION_EXPIRED_MESSAGE], 403);
        }

        $credentials = [
            'db_host' => (string) $request->getBody('db_host', 'localhost'),
            'db_port' => (int) $request->getBody('db_port', 3306),
            'db_name' => (string) $request->getBody('db_name', ''),
            'db_user' => (string) $request->getBody('db_user', ''),
            'db_password' => (string) $request->getBody('db_password', ''),
        ];

        $connection = new Connection(
            $credentials['db_host'],
            $credentials['db_port'],
            $credentials['db_name'],
            $credentials['db_user'],
            $credentials['db_password']
        );
        $connectionResult = $connection->testConnection();
        if ($connectionResult !== true) {
            return $this->json(['success' => false, 'message' => $connectionResult]);
        }

        // Deposited (by the bootstrap, by FTP, or by an earlier upload
        // here) or uploaded now — and an upload becomes a deposit at once,
        // so a wrong passphrase costs a retype rather than the upload
        // (#719).
        $deposit = new DepositedArchive($this->installRoot());
        if ((string) $request->getBody('source', '') === 'deposited') {
            if (!$deposit->exists()) {
                return $this->json(['success' => false, 'message' => self::NO_DEPOSITED_ARCHIVE], 400);
            }
            $archivePath = $deposit->path();
        } else {
            $uploaded = $this->assembledPortableUpload($request);
            if ($uploaded === null) {
                return $this->json(
                    ['success' => false, 'message' => 'Archive introuvable — recommencez l\'envoi.'],
                    400
                );
            }
            try {
                $archivePath = $deposit->adopt($uploaded);
            } catch (BackupException $e) {
                @unlink($uploaded);

                return $this->json(['success' => false, 'message' => $e->getMessage()]);
            }
        }

        $passphrase = (string) $request->getBody('passphrase', '');
        $baseUrl = $this->resolveDefaultBaseUrl($request);

        try {
            $result = $this->applyPortableArchive($connection, $archivePath, $passphrase, $credentials, $baseUrl);
        } catch (\Throwable $e) {
            // Nothing partial is left behind on the refusal path, because
            // everything that can refuse does so before the first write —
            // see PortableArchive. A failure after that point is a genuine
            // half-restore, and saying so plainly beats a reassurance the
            // code cannot back up.
            // The class, not the message, unless the message was written
            // for a human. A PDOException carries the failing statement,
            // and a restore's statements are the site's own data — the
            // journal is read on screen and travels in a support archive.
            $this->journalService?->log(
                'core',
                'setup_portable_restore_failed',
                'security',
                'Restauration portable depuis l\'assistant : échec',
                ['error' => $e instanceof UserFacingException ? $e->getMessage() : $e::class]
            );

            return $this->json([
                'success' => false,
                'message' => UserFacingMessage::from(
                    $e,
                    'La restauration a échoué. Consultez le journal du serveur pour le détail.'
                ),
                // Still on the server: the page offers it again with
                // just the passphrase to retype.
                'kept' => $deposit->exists(),
            ]);
        }

        // Restored: the copy of the unit's data has nothing left to do here.
        $deposit->discard();
        // A restore finishes the wizard exactly as « Installer » does — the
        // site is now initialized — so the token goes the same way (#1582).
        // Left behind, it would be a live credential again the day a full
        // reset removes secrets.enc and the gate reopens. A failure is
        // journalled by the helper and shown on Santé de l'hébergement.
        $result['token_deleted'] = $this->deleteTokenFileWithWarning();

        return $this->json($result);
    }

    /**
     * POST /setup/restore-deposited/check — the passphrase first, checked
     * at once (#719, C): the archive is opened and its encrypted manifest
     * read, its version compared with the one installed, and what it
     * really is — not what its clear comment claims — sent back for the
     * operator to confirm. Nothing is written; the passphrase is not kept.
     *
     * @param array<string, string> $params
     */
    public function checkDepositedArchive(Request $request, array $params): Response
    {
        $refusal = $this->refuseDepositedArchiveAction();
        if ($refusal !== null) {
            return $refusal;
        }

        $deposit = new DepositedArchive($this->installRoot());
        if (!$deposit->exists()) {
            return $this->json(['success' => false, 'message' => self::NO_DEPOSITED_ARCHIVE], 400);
        }

        try {
            $archive = PortableArchive::open($deposit->path(), (string) $request->getBody('passphrase', ''));
        } catch (BackupException $e) {
            return $this->json(['success' => false, 'message' => $e->getMessage()]);
        }

        try {
            $installed = VersionFile::read($this->installRoot());
            $archive->assertRestorableOnto($installed);
            $hints = $archive->hints();

            return $this->json([
                'success' => true,
                'version' => $archive->version(),
                'installed_version' => $installed,
                'site_url' => $hints->siteUrl,
                'kind' => $hints->kindLabel(),
            ]);
        } catch (BackupException $e) {
            return $this->json(['success' => false, 'message' => $e->getMessage()]);
        } finally {
            $archive->close();
        }
    }

    /**
     * POST /setup/restore-deposited/discard — « Abandonner cette
     * sauvegarde »: the deposited archive goes, and the page becomes the
     * ordinary wizard again.
     *
     * @param array<string, string> $params
     */
    public function discardDepositedArchive(Request $request, array $params): Response
    {
        $refusal = $this->refuseDepositedArchiveAction();
        if ($refusal !== null) {
            return $refusal;
        }

        (new DepositedArchive($this->installRoot()))->discard();
        $this->journalService?->log(
            'core',
            'setup_deposited_archive_discarded',
            'security',
            'Sauvegarde portable déposée abandonnée dans l\'assistant d\'installation',
            []
        );

        return $this->json(['success' => true]);
    }

    /**
     * The three gates every deposited-archive action shares with the
     * restore itself: the token, a site not yet configured, CSRF.
     */
    private function refuseDepositedArchiveAction(): ?Response
    {
        $gate = $this->denyUnlessTokenVerified();
        if ($gate !== null) {
            return $gate;
        }
        if ($this->secretManager->isInitialized()) {
            return $this->json(
                ['success' => false, 'message' => 'Action indisponible : le site est déjà configuré.'],
                403
            );
        }
        if (!CsrfGuard::validateRequest()) {
            return $this->json(['success' => false, 'message' => self::SESSION_EXPIRED_MESSAGE], 403);
        }

        return null;
    }

    /**
     * The restore itself, once the archive is on disk and the database
     * answers.
     *
     * @param array<string, mixed> $credentials
     * @return array<string, mixed>
     * @throws \Throwable
     */
    private function applyPortableArchive(
        Connection $connection,
        string $archivePath,
        string $passphrase,
        array $credentials,
        string $baseUrl
    ): array {
        $installRoot = $this->installRoot();
        $storageRoot = $this->storageRoot();

        $archive = PortableArchive::open($archivePath, $passphrase);
        $restore = new PortableRestore($installRoot, $storageRoot);
        // Empty on a fresh installation, which is the point: restoring the
        // snapshot on failure DELETES the archive's secrets rather than
        // leaving the site looking configured — see below.
        $secretsBefore = $restore->secretsSnapshot();

        try {
            $archive->assertRestorableOnto(VersionFile::read($installRoot));
            $archive->verifyDeclaredMembers();

            // **Empty of DATA, not of tables**, and the difference is the
            // whole guard. By the time the operator can reach this button
            // the wizard has just run `installDatabase()`, which migrates
            // the schema — so roughly forty tables exist, and refusing on
            // their presence would refuse every honest restore while
            // looking like caution. `installDatabase()` is also what
            // already refuses a database that had tables of its own before
            // the wizard touched it, so that half is covered.
            //
            // What is left to refuse is a database that belongs to a
            // working site. This endpoint takes its credentials from the
            // request, so nothing guarantees they are the ones the wizard
            // just tested; a dump laid over a live site's data is a merge
            // nobody asked for. One account is enough to say a site lives
            // here — a freshly migrated schema has none.
            if ($this->holdsExistingSiteData($connection->getPdo())) {
                throw new BackupException(
                    'Cette base de données contient déjà les données d\'un site. Choisissez une base vide, '
                    . 'puis recommencez la restauration.'
                );
            }

            // `base_url` travels with the credentials: at this point in the
            // wizard the operator has not been asked for one, so the address
            // they reached this page at is the honest answer — and certainly
            // better than the previous host's, which is what the archive
            // carries.
            $restore->apply(
                $archive,
                // No budget and no locations: the site is still being
                // installed, so there is no declared quota to read and
                // `storage_locations` holds no row yet.
                new BackupService(
                    $connection,
                    $storageRoot,
                    $installRoot,
                    null,
                    DeclaredStorageDirectories::none()
                ),
                $credentials + ['base_url' => $baseUrl],
                $connection->getPdo()
            );

            // The dump is the ORIGIN's, so its schema may be older than this
            // code. Same job as after an update, same runner.
            $migration = $this->migrateToCompletion($connection);

            // Declared before it is written: an origin on an older
            // ScoutMagic has no such row, and the identifier of the site
            // being left behind would go nowhere.
            $settings = new SettingService(new SettingRepository($connection->getPdo()));
            InstallationIdentityService::register($settings);

            $restore->adoptNewIdentity($connection->getPdo(), $archive->originInstallationId(), $baseUrl);
            (new \Core\Security\SessionGeneration($settings))->rotate();
            $this->clearPreviousAuthentication();

            $this->journalService?->log(
                'core',
                'setup_portable_restored',
                'security',
                'Site restauré depuis une sauvegarde portable par l\'assistant d\'installation',
                ['restored_from' => $archive->originInstallationId(), 'version' => $archive->version()]
            );

            return [
                'success' => true,
                'migrated' => $migration->complete,
                'restored_from_version' => $archive->version(),
            ];
        } catch (\Throwable $failure) {
            // There is no safety backup here — the database was empty a
            // moment ago, so there is nothing to roll it back to. What
            // there IS to undo is the secrets: left behind, they make
            // SecretManager::isInitialized() answer true, and the next
            // attempt is refused as "already configured" on a site with no
            // database, no account and no way forward.
            $restore->restoreSecretsSnapshot($secretsBefore);

            throw $failure;
        } finally {
            $archive->close();
        }
    }

    /**
     * Whether this database already holds a working site's data.
     *
     * Read as "is somebody living here", never as "is this schema
     * complete": a `user_accounts` table that does not exist yet, or is
     * empty, both mean the same thing — nobody is. The query is guarded
     * because the table's absence is an ordinary state at this point in
     * the wizard, not an error.
     */
    private function holdsExistingSiteData(\PDO $pdo): bool
    {
        if (!in_array('user_accounts', (new SchemaIntrospector($pdo))->getTables(), true)) {
            return false;
        }

        $statement = $pdo->query('SELECT COUNT(*) FROM user_accounts');
        if ($statement === false) {
            return false;
        }

        $count = $statement->fetchColumn();

        return is_numeric($count) && (int) $count > 0;
    }

    /**
     * The uploaded archive, however it arrived.
     *
     * Chunked when the operator's browser could do it, a plain multipart
     * upload otherwise — a small archive on a permissive host has no need
     * of the ceremony, and refusing it would be refusing the easy case to
     * protect the hard one.
     */
    private function assembledPortableUpload(Request $request): ?string
    {
        $uploadId = (string) $request->getBody('upload_id', '');
        if ($uploadId !== '') {
            try {
                return (new ChunkedUploadStore($this->storageRoot()))->assembledPath($uploadId, session_id());
            } catch (\Core\File\UploadException) {
                // An identifier this store will not accept names no upload,
                // which is the same fact as an upload that is not there —
                // and the caller's answer to that is already the right one.
                // Letting it out would leave this endpoint, alone among
                // its siblings, answering an HTML error page to a request
                // whose caller can only read JSON.
                return null;
            }
        }

        $file = $request->getFile('portable_file');
        if ($file === null || $file['error'] !== UPLOAD_ERR_OK) {
            return null;
        }
        // The same ceiling the chunked path enforces. A host whose
        // post_max_size exceeds it would otherwise let this branch through
        // with an archive the constant exists to refuse.
        if ((int) $file['size'] > self::PORTABLE_UPLOAD_MAX_BYTES) {
            return null;
        }

        $destination = $this->storageRoot() . '/temp/setup_portable_' . bin2hex(random_bytes(8)) . '.zip';
        if (!is_dir(dirname($destination))) {
            @mkdir(dirname($destination), 0755, true);
        }

        return move_uploaded_file((string) $file['tmp_name'], $destination) ? $destination : null;
    }

    /**
     * The installation root — the directory `public/` sits in.
     *
     * The fallback matches `schemaFileSet()`'s own reading: `$schemaPath`
     * is `<root>/schema/core.sql`, so the root is two levels up, not one.
     * Both production call sites pass a `publicDir`, so the fallback is
     * reached only by a caller that constructs this controller without
     * one — where being one directory short would anchor `storage/` inside
     * `schema/`.
     */
    private function installRoot(): string
    {
        return $this->publicDir !== '' ? dirname($this->publicDir) : dirname(dirname($this->schemaPath));
    }

    /** Where this installation keeps its data, derived from the install root. */
    private function storageRoot(): string
    {
        return $this->installRoot() . '/storage';
    }

    /**
     * POST /setup/backup-and-empty-db — AJAX: dump the existing database
     * to a downloadable file, then drop every table so migration starts
     * from a genuinely clean state. First-time setup only — never reachable
     * once the site is initialized, so this can never touch a live
     * install's data.
     *
     * @param array<string, string> $params
     */
    public function backupAndEmptyDatabase(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified();
        if ($gate !== null) {
            return $gate;
        }

        if ($this->secretManager->isInitialized()) {
            return $this->json(
                ['success' => false, 'message' => 'Action indisponible : le site est déjà configuré.'],
                403
            );
        }
        // setup.js reads `message`, not `error` — keep the key, unify the sentence.
        if (!CsrfGuard::validateRequest()) {
            return $this->json(['success' => false, 'message' => self::SESSION_EXPIRED_MESSAGE], 403);
        }

        $host = (string) $request->getBody('db_host', 'localhost');
        $port = (int) $request->getBody('db_port', 3306);
        $dbName = (string) $request->getBody('db_name', '');
        $user = (string) $request->getBody('db_user', '');
        $password = (string) $request->getBody('db_password', '');
        $forceWithoutBackup = (string) $request->getBody('force_without_backup', '') === '1';

        $connection = new Connection($host, $port, $dbName, $user, $password);
        if ($connection->testConnection() !== true) {
            return $this->json(['success' => false, 'message' => 'La connexion à la base de données a échoué.']);
        }

        $basePath = rtrim(dirname(rtrim($this->publicDir, '/')), '/');
        $storagePath = $basePath . '/storage';

        $dumpPath = null;
        $backupError = null;
        try {
            $backupService = new \Core\Maintenance\BackupService($connection, $storagePath, $basePath);
            $dumpPath = $backupService->createDatabaseDump();

            // Personal-data columns in the dump are still encrypted at
            // rest (BackupService's own doc comment) — without the key
            // that encrypted them, they're permanently unreadable the
            // moment this reinstall's setup generates a fresh one.
            // Bundle the two files needed to decrypt them later
            // alongside the dump itself, so the backup is actually
            // restorable rather than just a pile of ciphertext.
            $masterKeyPath = $storagePath . '/keys/master.key';
            $secretsPath = $storagePath . '/config/secrets.enc';
            if (is_file($masterKeyPath) && is_file($secretsPath)) {
                $dumpPath = $this->bundleBackupWithEncryptionKey($dumpPath, $masterKeyPath, $secretsPath);
            }
        } catch (\Core\Maintenance\BackupException $e) {
            // BackupException is marked UserFacingException, so its own
            // sentence survives; the helper is still what stands here so an
            // empty message can never render as "Échec de la sauvegarde : ".
            $backupError = UserFacingMessage::from(
                $e,
                'la sauvegarde préalable n\'a pas pu être générée — vérifiez l\'espace disque et les droits '
                . 'd\'écriture sur storage/.'
            );
        }

        // The backup step failing must never leave the operator stuck with
        // no way to proceed — but emptying without a safety net is a
        // distinct, more dangerous action, so it's only ever taken when
        // explicitly confirmed, never silently.
        if ($backupError !== null && !$forceWithoutBackup) {
            return $this->json([
                'success' => false,
                'backup_failed' => true,
                'message' => 'Échec de la sauvegarde : ' . $backupError,
            ]);
        }

        $pdo = $connection->getPdo();
        $tables = (new SchemaIntrospector($pdo))->getTables();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        if ($dumpPath !== null) {
            SessionStore::set('setup_backup_download', basename($dumpPath));
        }

        $this->journalService?->log(
            'core',
            'setup_db_emptied',
            'security',
            $dumpPath !== null
                ? 'Base de données sauvegardée puis vidée avant réinstallation'
                : 'Base de données vidée avant réinstallation SANS sauvegarde (échec : ' . $backupError . ')',
            ['table_count' => count($tables)]
        );

        return $this->json([
            'success' => true,
            'table_count' => count($tables),
            'download_url' => $dumpPath !== null ? '/setup/download-backup' : null,
            'backup_skipped' => $dumpPath === null,
        ]);
    }

    /**
     * Wraps the plain .sql dump, master.key, and secrets.enc into a single
     * zip — the SQL alone is not restorable, since every personal-data
     * column in it is still an encrypted BLOB and the key that produced it
     * is about to be replaced by a fresh one generated later in this same
     * setup flow. Falls back to the plain .sql path if zipping fails for
     * any reason (e.g. no ZipArchive support) rather than losing the dump
     * that did succeed.
     */
    /**
     * The whole declared schema — core plus every module's — which is what
     * a fresh install must create. Anything left out here would instead be
     * created on the first page load after setup, by the migration-in-
     * progress page: correct, but a wizard that ends by handing the first
     * visitor a progress bar has not really finished installing.
     *
     * $schemaPath is still the constructor parameter: it names core.sql,
     * whose directory's parent is the installation root.
     *
     * @return array<string>
     */
    private function schemaFileSet(): array
    {
        return SchemaFiles::all(dirname(dirname($this->schemaPath)));
    }

    /**
     * The whole declared schema, slice after slice, until it is done.
     *
     * MigrationRunner stops after its time budget and leaves the rest for
     * the next call — right for a running site, whose boot sequence makes
     * that next call, and wrong here: nothing resumes a wizard, and the
     * step after it writes to the tables. Answering after the first slice
     * is what let a slow host create the administrator account on a
     * half-built schema (issue #909).
     *
     * Each slice resumes from the runner's own checkpoint, so the loop
     * repeats no work. It ends early on a migration that makes no progress
     * at all — another process holding the migration lock — and gives the
     * request a fresh time limit before each slice, which is what keeps a
     * host's max_execution_time from cutting the wait short.
     *
     * @throws IncompleteMigrationException when the schema is still not
     *   whole after MIGRATION_WAIT_SECONDS, or after STALLED_SLICES_ALLOWED
     *   slices in a row that changed nothing, or when the runner abandoned
     *   statements that failed on every pass
     */
    private function migrateToCompletion(Connection $connection): MigrationResult
    {
        $runner = $this->migrationRunnerFactory !== null
            ? ($this->migrationRunnerFactory)($connection)
            : new MigrationRunner(
                $connection,
                new SchemaIntrospector($connection->getPdo()),
                new SchemaComparator(),
                new SqlParser(),
                self::MIGRATION_SLICE_SECONDS
            );
        $schemaFiles = $this->schemaFileSet();
        // Zero is "no limit" (the CLI, the test suite): left alone. Anything
        // else is put back afterwards, so the rest of the request keeps the
        // limit the host chose rather than the last slice's.
        $previousLimit = (int) ini_get('max_execution_time');
        // set_time_limit() sets the time left rather than adding to it, so a
        // host more generous than one slice keeps its own figure: a single
        // long ALTER TABLE is only ever stopped by this limit, never by the
        // runner's budget, which is read between statements.
        $sliceTimeLimit = $previousLimit === 0 ? 0 : max($previousLimit, self::MIGRATION_SLICE_SECONDS + 60);

        try {
            return $this->runSlicesUntilComplete($runner, $schemaFiles, $sliceTimeLimit);
        } finally {
            if ($previousLimit !== 0) {
                @set_time_limit($previousLimit);
            }
        }
    }

    /**
     * @param array<string> $schemaFiles
     * @param int $sliceTimeLimit seconds granted afresh before each slice;
     *   0 leaves the process's limit untouched
     *
     * @throws IncompleteMigrationException
     */
    private function runSlicesUntilComplete(
        MigrationRunner $runner,
        array $schemaFiles,
        int $sliceTimeLimit
    ): MigrationResult {
        $deadline = microtime(true) + self::MIGRATION_WAIT_SECONDS;
        $stalledSlices = 0;
        $previousProgress = null;

        while (true) {
            if ($sliceTimeLimit !== 0) {
                @set_time_limit($sliceTimeLimit);
            }
            $result = $runner->migrate($schemaFiles);
            if ($result->complete) {
                // Complete but not converged is the runner giving up: done
                // asking, and still not the schema the files declare.
                if (!$result->converged) {
                    throw IncompleteMigrationException::abandoned();
                }

                return $result;
            }

            // Progress, not the statements: those are one slice's own, and a
            // slice that only diffed the schema executed none.
            $advanced = $result->progressFraction !== $previousProgress;
            $stalledSlices = $advanced ? 0 : $stalledSlices + 1;
            $previousProgress = $result->progressFraction;

            if ($stalledSlices >= self::STALLED_SLICES_ALLOWED || microtime(true) >= $deadline) {
                throw IncompleteMigrationException::timedOut();
            }
            if (!$advanced) {
                usleep(self::STALLED_SLICE_PAUSE_MICROSECONDS);
            }
        }
    }

    private function bundleBackupWithEncryptionKey(string $dumpPath, string $masterKeyPath, string $secretsPath): string
    {
        $zipPath = dirname($dumpPath) . '/' . pathinfo($dumpPath, PATHINFO_FILENAME) . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return $dumpPath;
        }

        $zip->addFile($dumpPath, 'database.sql');
        $zip->addFile($masterKeyPath, 'master.key');
        $zip->addFile($secretsPath, 'secrets.enc');
        $zip->close();
        @unlink($dumpPath);

        return $zipPath;
    }

    /**
     * GET /setup/download-backup — one-time download of the dump created
     * by backupAndEmptyDatabase(), then deleted. Gated on a session-stored
     * filename set only by that action, not on user-supplied input — safe
     * against path traversal / downloading an arbitrary file.
     *
     * @param array<string, string> $params
     */
    public function downloadBackup(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified(false);
        if ($gate !== null) {
            return $gate;
        }

        $filename = SessionStore::get('setup_backup_download');
        if (!is_string($filename) || $filename === '') {
            return new Response('Not Found', 404);
        }

        $basePath = rtrim(dirname(rtrim($this->publicDir, '/')), '/');
        $path = $basePath . '/storage/maintenance/' . $filename;

        if (!is_file($path)) {
            SessionStore::remove('setup_backup_download');
            return new Response('Not Found', 404);
        }

        $content = (string) file_get_contents($path);
        @unlink($path);
        SessionStore::remove('setup_backup_download');

        // .zip when bundleBackupWithEncryptionKey() ran (dump + master.key
        // + secrets.enc together), plain .sql otherwise.
        $contentType = str_ends_with($filename, '.zip') ? 'application/zip' : 'application/sql';

        return (new Response($content))
            ->setHeader('Content-Type', $contentType)
            ->setHeader('Content-Disposition', 'attachment; filename="' . addslashes($filename) . '"')
            ->setHeader('Content-Length', (string) strlen($content));
    }

    /**
     * `Core\Scheduler\CronHealth` for this installation.
     *
     * `storage/` sits beside the document root in one hosting layout and
     * inside it in the other; `$this->publicDir` is the anchor that
     * resolves to the same project root in both (ARCHITECTURE.md §9), and
     * it is the same computation backupAndEmptyDatabase() already makes.
     * The setting service is null on a first run — there is no database
     * yet, which is exactly why the heartbeat file exists.
     */
    private function cronHealth(): CronHealth
    {
        $storagePath = $this->publicDir !== ''
            ? rtrim(dirname(rtrim($this->publicDir, '/')), '/') . '/storage'
            : '';

        return new CronHealth($storagePath, $this->settingService);
    }

    /**
     * GET /setup/cron-status — AJAX: does a real crontab actually run?
     *
     * Polled by the page every few seconds while the operator configures
     * the cron entry with their host, so that "je l'ai mise, est-ce que ça
     * marche ?" is answered on screen in under a minute instead of being
     * discovered weeks later through a background task that never ran.
     *
     * @param array<string, string> $params
     */
    public function cronStatus(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified();
        if ($gate !== null) {
            return $gate;
        }

        $status = $this->cronHealth()->status();

        return $this->json([
            'state' => $status->state,
            'seconds_since_heartbeat' => $status->secondsSinceLastSeen(),
        ]);
    }

    /**
     * Re-render the wizard with what the operator actually typed.
     *
     * Both refusal paths in save() come back here rather than redirecting:
     * this form is long, and throwing a database password, an SMTP
     * password and an admin password away because one prerequisite is not
     * met yet is its own kind of failure.
     *
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function renderFormWith(array $values, array $errors, bool $isFirstRun): Response
    {
        return $this->render('setup/index.html.twig', [
            'is_initialized' => !$isFirstRun,
            'values' => $values,
            'errors' => $errors,
            'csrf_token' => CsrfGuard::generateToken(),
            'has_dkim_key' => $this->dkimManager->hasKey(),
            'dkim_public_key' => $this->dkimManager->hasKey() ? $this->dkimManager->getPublicKey() : null,
            'cron_script_path' => $this->publicDir !== '' ? rtrim($this->publicDir, '/') . '/cron.php' : null,
            'cron_crontab_line' => CronHealth::crontabLine($this->publicDir),
            'cron_state' => $this->cronHealth()->status()->state,
            'unit_logo_is_custom' => $this->unitLogoService?->hasCustomLogo() ?? false,
        ]);
    }

    /**
     * POST /setup/save — process the form.
     *
     * @param array<string, string> $params
     */
    public function save(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified(false);
        if ($gate !== null) {
            return $gate;
        }

        if (($guard = $this->guardCsrf($request, '/setup')) !== null) {
            return $guard;
        }

        $isFirstRun = !$this->secretManager->isInitialized();

        // Collect and validate form data
        $data = $this->collectFormData($request);
        $errors = $this->validateFormData($data, $isFirstRun);

        if (!empty($errors)) {
            return $this->renderFormWith($data, $errors, $isFirstRun);
        }

        // The cron gate, and the asymmetry it deliberately carries.
        //
        // On a FIRST RUN a real crontab is a hard requirement, not advice:
        // the queue is the engine behind backups, updates, reminders and
        // every notification, and an install finished without one silently
        // does none of them. Verifying it here, once, while the operator is
        // still sitting in their host's control panel, is the only moment
        // it costs nothing — the reference installation ran for days on a
        // crontab entry that executed nothing at all (a bare script path
        // where the panel needed `php /htdocs/public/cron.php`), and no
        // page anywhere said so.
        //
        // On an ALREADY-CONFIGURED site this same page is « Installation &
        // serveur », the superadmin configuration page, and the check is a
        // WARNING only — see the health block it renders. Refusing to save
        // a database password or an SMTP host because the crontab happened
        // to miss three minutes (a host hiccup, a load spike, a pass that
        // overran) would break a live site's configuration page over a
        // transient, and would be a worse problem than the one being
        // prevented.
        if ($isFirstRun && !$this->cronHealth()->status()->isActive()) {
            FlashMessage::set(
                'error',
                'Aucune tâche cron n\'a encore été détectée. Configurez la ligne indiquée dans la section '
                . '« Tâche cron » chez votre hébergeur, attendez que l\'état passe au vert, puis relancez '
                . 'l\'installation.'
            );

            return $this->renderFormWith($data, [], $isFirstRun);
        }

        if ($isFirstRun) {
            return $this->handleFirstTimeSetup($data);
        }

        return $this->handleConfigUpdate($data, $request);
    }

    /**
     * GET /setup/dns — AJAX: check DNS records.
     *
     * @param array<string, string> $params
     */
    public function checkDns(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified();
        if ($gate !== null) {
            return $gate;
        }

        $domain = (string) $request->getQuery('domain', '');
        $selector = (string) $request->getQuery('selector', '');
        $mode = (string) $request->getQuery('mode', 'smtp');
        $smtpHost = (string) $request->getQuery('smtp_host', '');

        if ($domain === '' || $selector === '') {
            return $this->json(['error' => 'Le domaine et le sélecteur sont obligatoires.'], 400);
        }

        $hasDkimKey = $this->dkimManager->hasKey();

        $verifier = new DnsVerifier();
        $results = [
            'spf' => $verifier->checkSpf($domain, $mode, $smtpHost !== '' ? $smtpHost : null),
            // The DKIM DNS value can't be computed before a key pair
            // exists — there's nothing to publish yet, not even a
            // placeholder. key_missing lets the client show "generate the
            // key first" instead of a broken partial record.
            'dkim' => $hasDkimKey
                ? $verifier->checkDkim($domain, $selector, $this->dkimManager->getPublicKey())
                : ['exists' => false, 'expected' => null, 'actual' => null, 'key_missing' => true],
            'dmarc' => $verifier->checkDmarc($domain, (string) $request->getQuery('dmarc_email', '')),
        ];

        return $this->json($results);
    }

    /**
     * POST /setup/generate-dkim-key — AJAX: generate the DKIM key pair on
     * demand, ahead of finishing the rest of setup. DNS propagation can
     * take time, so operators need the public key value early to start
     * configuring it — the wizard used to only generate it as the very
     * last step of handleFirstTimeSetup(), which was too late to be useful
     * for the DNS check on this same page. Idempotent: never regenerates
     * an existing key (that would invalidate whatever DNS record was
     * already published), just returns its public value.
     *
     * @param array<string, string> $params
     */
    public function generateDkimKey(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified();
        if ($gate !== null) {
            return $gate;
        }

        // setup.js reads `message`, not `error` — keep the key, unify the sentence.
        if (!CsrfGuard::validateRequest()) {
            return $this->json(['success' => false, 'message' => self::SESSION_EXPIRED_MESSAGE], 403);
        }

        try {
            // `generateKey()` and not `replaceKey()`, deliberately. This is
            // first install: the guard means there is no key to lose, so the
            // door that REFUSES an existing key is the right one here —
            // `replaceKey()` behind this guard would be dead code today and
            // a silent rotation the day the guard moved. Issue #547 changed
            // the rotation in OutboundMailController, not this.
            if (!$this->dkimManager->hasKey()) {
                $this->dkimManager->generateKey();
                $this->forgetDnsReading();
            }

            return $this->json(['success' => true, 'public_key' => $this->dkimManager->getPublicKey()]);
        } catch (\Throwable $e) {
            // Whatever OpenSSL says here is English and technical.
            $this->journalService?->log(
                'core',
                'setup_dkim_generation_failed',
                'error',
                'Échec de la génération de la clé DKIM',
                ['error' => $e->getMessage()]
            );

            return $this->json(['success' => false, 'message' => UserFacingMessage::from(
                $e,
                'La clé DKIM n\'a pas pu être générée — vérifiez que l\'extension OpenSSL est active sur le '
                . 'serveur et que le dossier storage/ est accessible en écriture.'
            )], 500);
        }
    }

    /**
     * POST /setup/verify-token — checks a submitted token against token.php
     * (created via FTP by the bootstrap installer, or manually by the
     * operator). There is no database to back Core\Security\LoginThrottler's
     * pattern yet at this point (that's the whole reason this gate exists),
     * and a count kept in the session starts over with a new cookie, so the
     * failures are counted in the file the bootstrap installer counts its own
     * in, beside token.php, with the same tiered escalation (issue #1270 —
     * {@see SetupTokenAttempts}): global, recorded before the comparison, and
     * an attempt that cannot be recorded is not compared.
     *
     * @param array<string, string> $params
     */
    public function verifyToken(Request $request, array $params): Response
    {
        if ($this->secretManager->isInitialized()) {
            return $this->redirect('/setup');
        }
        if (($guard = $this->guardCsrf($request, '/setup')) !== null) {
            return $guard;
        }

        $tokenPath = $this->findTokenFile();
        $expected = $tokenPath !== null ? SetupTokenAttempts::tokenFrom((string) @file_get_contents($tokenPath)) : '';
        if ($tokenPath === null || $expected === '') {
            // No usable token.php: nothing to guess, and the gate says so.
            return $this->redirect('/setup');
        }

        $result = (new SetupTokenAttempts(dirname($tokenPath)))
            ->verify((string) $request->getBody('token', ''), $expected, time());

        if ($result['ok']) {
            SessionStore::remove('setup_token_error');
            SessionStore::set('setup_token_verified', true);
            $this->journalService?->log(
                'core',
                'setup_token_verified',
                'security',
                'Jeton d\'installation vérifié avec succès',
                // The address is already in event_log.ip_address (JournalService::log());
                // a second copy in the JSON stores the same personal datum twice.
                []
            );
            return $this->redirect('/setup');
        }

        SessionStore::set('setup_token_error', (string) ($result['error'] ?? 'Jeton invalide.'));

        // A locked gate read nothing: it is not a new wrong guess.
        if (isset($result['attempts'])) {
            $this->journalService?->log(
                'core',
                'setup_token_failed',
                'security',
                'Tentative de jeton d\'installation invalide',
                // Only what event_log.ip_address does not already hold.
                ['attempts' => $result['attempts']]
            );
        }

        return $this->redirect('/setup');
    }

    /**
     * POST /setup/test-email — AJAX: send a test email.
     *
     * @param array<string, string> $params
     */
    public function testEmail(Request $request, array $params): Response
    {
        $gate = $this->denyUnlessTokenVerified();
        if ($gate !== null) {
            return $gate;
        }

        // setup.js reads `message`, not `error` — keep the key, unify the sentence.
        if (!CsrfGuard::validateRequest()) {
            return $this->json(['success' => false, 'message' => self::SESSION_EXPIRED_MESSAGE], 403);
        }

        $recipient = trim((string) $request->getBody('recipient', ''));

        if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['success' => false, 'message' => 'Adresse email invalide.']);
        }

        $secrets = $this->mailSecretsUnderTest($request);
        if ($secrets === null) {
            return $this->json(['success' => false, 'message' => StoredCredentialDestination::PASSWORD_REQUIRED]);
        }

        try {
            // **Le seul envoi du site qui doit partir pour de vrai, même
            // bac à sable armé** (ARCHITECTURE.md §8.63). Ce bouton
            // répond à « ma configuration SMTP fonctionne-t-elle ? » :
            // capturer sa réponse répondrait à une autre question, et y
            // répondrait faux — l'opérateur lirait « envoyé avec succès »
            // sans que rien n'ait été prouvé. D'où le transport `null`,
            // qui est ici une décision et non un oubli ; tout autre point
            // d'entrée passe par CaptureTransportFactory, et un test
            // épingle les deux moitiés de cette règle.
            $mailService = MailServiceFactory::create($secrets, $this->dkimManager, null, $this->journalService);
            $mailService->send(
                to: $recipient,
                subject: 'Email de test',
                bodyHtml: '<p>Ceci est un email de test envoyé depuis la page de configuration.</p><p>Si vous lisez '
                    . 'ceci, votre configuration SMTP fonctionne correctement.</p>',
                bodyText: "Ceci est un email de test envoyé depuis la page de configuration.\n\nSi vous lisez ceci, "
                    . "votre configuration SMTP fonctionne correctement."
            );

            return $this->json(['success' => true, 'message' => 'Email envoyé avec succès.']);
        } catch (\Throwable $e) {
            // The journal entry is MailService's own `mail_send_failed`,
            // written at the point of failure for every send on the site
            // — this one used to write a second entry of its own, with
            // PHPMailer's message unredacted, and an SMTP transcript can
            // echo back the credentials that were tried.
            //
            // What stays here is the answer on screen: MailException and
            // PHPMailer both speak English, and the setup page is read by
            // somebody who has not got the site working yet.
            return $this->json(['success' => false, 'message' => UserFacingMessage::from(
                $e,
                'L\'email de test n\'a pas pu être envoyé — vérifiez le serveur SMTP, le port, et les '
                . 'identifiants saisis ci-dessus.'
            )]);
        }
    }

    /**
     * The mail settings a test send should actually use: **what is in the
     * form**, falling back to what is stored for anything the form did
     * not send.
     *
     * The button underneath says « Teste les paramètres SMTP actuellement
     * saisis ci-dessus (pas encore besoin d'enregistrer) », and on an
     * already-initialised installation that was simply untrue: the whole
     * branch read `secrets.enc` and ignored the form, so changing an SMTP
     * user or password and pressing Test re-tested the OLD credentials —
     * with a green « Email envoyé avec succès » when the old ones still
     * worked, which is the worst possible answer. Testing before saving
     * is the entire point of the button; saving in order to test is how
     * a wrong password gets written down.
     *
     * Every field is pre-filled with the value in force, so an empty one
     * is a deliberate clear and travels as such. The password is the one
     * exception, and only because it is the one field that is NOT
     * pre-filled: empty means « keep the current one », exactly as the
     * label under it says and exactly as saving already behaves.
     *
     * The fallbacks are per key, not all-or-nothing: `short_name`,
     * `mail_from_address`, `mail_from_name` and `dkim_selector` live in
     * the settings table (migrated out of `secrets.enc`), and reading
     * them from the secrets alone is what once made `mail_from_address`
     * come out permanently empty — PHPMailer then refuses the send
     * outright with « Invalid address: (From): ».
     *
     * @return array<string, string>|null Null when the form names another
     *         relay than the stored one and leaves the password blank.
     */
    private function mailSecretsUnderTest(Request $request): ?array
    {
        $stored = $this->secretManager->isInitialized() ? $this->secretManager->readSecrets() : [];

        $storedValue = function (string $key) use ($stored): string {
            if (in_array($key, ['short_name', 'mail_from_address', 'mail_from_name', 'dkim_selector'], true)) {
                $fromSettings = (string) ($this->settingService?->get($key) ?? '');
                if ($fromSettings !== '') {
                    return $fromSettings;
                }
            }

            return (string) ($stored[$key] ?? '');
        };

        $secrets = [];
        foreach ([
            'mail_mode',
            'smtp_host',
            'smtp_port',
            'smtp_user',
            'mail_from_address',
            'mail_from_name',
            'short_name',
            'dkim_selector',
        ] as $key) {
            $posted = $request->getBody($key);
            $secrets[$key] = $posted === null ? $storedValue($key) : (string) $posted;
        }

        $password = (string) $request->getBody('smtp_password', '');
        if ($password !== '') {
            $secrets['smtp_password'] = $password;

            return $secrets;
        }

        // The stored password only goes to the relay it was typed for
        // (#1542). A test aimed at another host, port or account with the
        // field left blank would otherwise hand it to whichever server the
        // form named — the one thing this button must never do.
        $storedPassword = $storedValue('smtp_password');
        if (
            $storedPassword !== ''
            && (
                !StoredCredentialDestination::sameHost($storedValue('smtp_host'), $secrets['smtp_host'])
                || (int) $storedValue('smtp_port') !== (int) $secrets['smtp_port']
                || trim($storedValue('smtp_user')) !== trim($secrets['smtp_user'])
            )
        ) {
            return null;
        }
        $secrets['smtp_password'] = $storedPassword;

        return $secrets;
    }

    /**
     * @param array<string, string> $data
     */
    private function handleFirstTimeSetup(array $data): Response
    {
        // Tracks whether THIS run created the master key. A valid key already
        // there is reused — a full reset used to leave one behind, and
        // refusing it made every later installation fail (issue #2138) — and
        // this then stays false: cleanupFailedSetup() must NOT delete a key
        // it did not create (audit M11).
        $masterKeyCreatedThisRun = false;
        try {
            $masterKeyCreatedThisRun = $this->secretManager->ensureMasterKey();

            // Generate encryption keys
            $encryptionKey = random_bytes(32);
            $blindIndexKey = random_bytes(32);

            // Generate VAPID keys (Web Push, Core\Notification) — same
            // "generated once at setup, lives in secrets.enc" treatment as
            // the encryption keys above. Validated (with retry) rather
            // than a bare createVapidKeys() call — see VapidKeyPairFactory.
            $vapidKeys = \Core\Notification\VapidKeyPairFactory::createValid();

            // Build secrets array
            $secrets = [
                'db_host' => $data['db_host'],
                'db_port' => (int) $data['db_port'],
                'db_name' => $data['db_name'],
                'db_user' => $data['db_user'],
                'db_password' => $data['db_password'],
                'mail_mode' => $data['mail_mode'],
                'smtp_host' => $data['smtp_host'],
                'smtp_port' => (int) $data['smtp_port'],
                'smtp_user' => $data['smtp_user'],
                'smtp_password' => $data['smtp_password'],
                'encryption_key' => base64_encode($encryptionKey),
                'blind_index_key' => base64_encode($blindIndexKey),
                'vapid_public_key' => $vapidKeys['publicKey'],
                'vapid_private_key' => $vapidKeys['privateKey'],
                // Non-secret settings stored temporarily; migrated to settings table on first boot
                'site_name' => $data['site_name'],
                'short_name' => $data['short_name'],
                'base_url' => $data['base_url'],
                'mail_from_address' => $data['mail_from_address'],
                'mail_from_name' => $data['mail_from_name'],
                'dkim_selector' => $data['dkim_selector'],
                'dmarc_report_email' => $data['dmarc_report_email'],
            ];

            try {
                $this->secretManager->writeSecrets($secrets);
            } catch (\Throwable $e) {
                // Nothing here has reached the database yet: not its fault.
                throw new MasterKeyException(
                    'les clés du site n\'ont pas pu être enregistrées. Vérifiez l\'espace disque et les droits '
                    . 'd\'écriture sur le dossier « config » du stockage, puis réessayez.',
                    0,
                    $e
                );
            }

            // Test DB connection with actual secrets
            $connection = new Connection(
                $secrets['db_host'],
                $secrets['db_port'],
                $secrets['db_name'],
                $secrets['db_user'],
                $secrets['db_password']
            );

            $testResult = $connection->testConnection();
            if ($testResult !== true) {
                $this->cleanupFailedSetup($masterKeyCreatedThisRun);
                // testConnection() now returns a complete French sentence of
                // its own (it used to return the raw PDO message, which this
                // line prefixed and displayed) — no prefix to add.
                FlashMessage::set('error', $testResult);
                return $this->redirect('/setup');
            }

            // Generate DKIM key — unless one was already generated ahead
            // of time via the "Générer maintenant" button (generateKey()
            // throws if a key already exists, since regenerating would
            // silently invalidate whatever DNS record the operator may
            // already have started configuring from that earlier key).
            if (!$this->dkimManager->hasKey()) {
                $this->dkimManager->generateKey();
                $this->forgetDnsReading();
            }

            // The administrator account is created on this schema a few
            // lines down, so it must be whole, not one slice of it (#909).
            $this->migrateToCompletion($connection);

            // Store admin email in secrets for auto-repair
            $adminEmail = strtolower(trim($data['admin_email']));
            $secrets['admin_email'] = $adminEmail;
            $this->secretManager->updateSecrets(static function (array $current) use ($adminEmail): array {
                $current['admin_email'] = $adminEmail;

                return $current;
            });

            // Create initial admin account (base64 keys decoded to match the boot sequence)
            $this->createAdminAccount(
                $connection,
                $secrets['encryption_key'],
                $secrets['blind_index_key'],
                $data['admin_email'],
                $data['admin_password']
            );

            // Record the installation date now, while "now" is genuinely the
            // moment this site came into existence (Core\Statistics\
            // InstallationDateService). Waiting for the boot backfill would
            // work too, but only because the journal is still empty at this
            // point — recording it here keeps the date correct even if a
            // first request writes a journal entry before the backfill runs.
            $setupSettingService = new SettingService(new SettingRepository($connection->getPdo()));
            (new \Core\Security\SessionGeneration($setupSettingService))->rotate();
            InstallationDateService::register($setupSettingService);
            (new InstallationDateService($setupSettingService, $connection->getPdo()))->ensureRecorded();

            // Honour the operator's usage-statistics choice straight away.
            // Registered here rather than waiting for the composition root's
            // own register() call, which would otherwise create the row with
            // its default (on) and silently ignore an operator who unchecked
            // the box.
            $setupSettingService->register(
                'statistics_enabled',
                '1',
                'boolean',
                'Envoi automatique des statistiques '
                . 'd\'utilisation',
                'Autorise l\'envoi quotidien d\'un rapport d\'utilisation agrégé vers ScoutMagic. Le rapport contient '
                    . 'l\'adresse de ce site, jamais de donnée de membre. Géré depuis la page Diagnostic.',
                null,
                null,
                null,
                true,
                280
            );
            $setupSettingService->setInternal('statistics_enabled', $data['statistics_enabled']);

            // The three pages to visit next (issue #718 § A): shown to the
            // first superadmin who signs in, since this request ends logged
            // out — see Core\Config\FirstStepsService.
            FirstStepsService::register($setupSettingService);
            (new FirstStepsService($setupSettingService))->markPending();

            $tokenDeleted = $this->deleteTokenFileWithWarning();
            // A site configured from scratch abandoned any archive waiting
            // to be restored (#719): it must not linger on the host.
            (new DepositedArchive($this->installRoot()))->discard();

            FlashMessage::set(
                $tokenDeleted ? 'success' : 'warning',
                $tokenDeleted
                    ? 'Installation terminée avec succès. Bienvenue !'
                    : 'Installation terminée avec succès, mais token.php n\'a pas pu être supprimé automatiquement — '
                        . 'retirez-le manuellement via FTP pour des raisons de sécurité.'
            );
            $this->clearPreviousAuthentication();
            return $this->redirect('/');
        } catch (\Throwable $e) {
            $this->cleanupFailedSetup($masterKeyCreatedThisRun);
            // error_log() rather than the journal: what is being handled here
            // is most often the database itself refusing, and a journal write
            // would throw a second exception inside this catch block and turn
            // a flash message into a fatal.
            error_log('ScoutMagic setup failed: ' . $e->getMessage());
            FlashMessage::set(
                'error',
                'Erreur lors de l\'installation : ' . UserFacingMessage::from(
                    $e,
                    'l\'installation n\'a pas pu être terminée. Vérifiez les paramètres de la base de données et '
                    . 'les droits d\'écriture sur storage/, puis réessayez.'
                )
            );
            return $this->redirect('/setup');
        }
    }

    /**
     * @param array<string, string> $data
     */
    private function handleConfigUpdate(array $data, Request $request): Response
    {
        try {
            // Nothing is written until every check has passed (issue #2138):
            // validated by save(), then the connection, then the database
            // itself. Credentials that do not answer, once in secrets.enc,
            // left every page answering 500 — this one included, so that
            // nobody could put the right ones back from a browser.
            $stored = $this->secretManager->readSecrets();
            $credentials = [
                'db_host' => $data['db_host'],
                'db_port' => (int) $data['db_port'],
                'db_name' => $data['db_name'],
                'db_user' => $data['db_user'],
                'db_password' => $data['db_password'] !== ''
                    ? $data['db_password']
                    : (string) ($stored['db_password'] ?? ''),
            ];
            if ($data['db_password'] === '' && !self::sameDatabaseServer($stored, $credentials)) {
                return $this->refuseConfigUpdate(
                    $data,
                    'password_required',
                    StoredCredentialDestination::PASSWORD_REQUIRED
                );
            }

            $connection = new Connection(
                $credentials['db_host'],
                $credentials['db_port'],
                $credentials['db_name'],
                $credentials['db_user'],
                $credentials['db_password']
            );
            $testResult = $connection->testConnection();
            if ($testResult !== true) {
                return $this->refuseConfigUpdate($data, 'unreachable', (string) $testResult);
            }
            if (!$this->isThisSitesDatabase($connection, $stored)) {
                return $this->refuseConfigUpdate(
                    $data,
                    'not_this_site',
                    'Cette base de données est vide, ou n\'est pas celle de ce site : aucun compte ne s\'y ouvre '
                    . 'avec ses clés. Copiez d\'abord la base actuelle dans la nouvelle chez votre hébergeur, '
                    . 'puis réessayez.'
                );
            }

            $databaseChanged = !self::sameDatabaseServer($stored, $credentials, false)
                || (string) ($stored['db_name'] ?? '') !== $credentials['db_name'];
            // The services this controller was given speak to the database
            // the site is leaving.
            $journal = $databaseChanged && $this->journalService !== null
                ? new JournalService(new JournalRepository($connection->getPdo()))
                : $this->journalService;
            $settings = $databaseChanged && $this->settingService !== null
                ? new SettingService(new SettingRepository($connection->getPdo()))
                : $this->settingService;

            // This path only ever runs on an installed site: its journal
            // exists, and a guarded drop it meets first must be recorded
            // like anywhere else (#1862). One slice is enough on a site
            // already running: a remainder is picked up by the boot
            // sequence's migration-in-progress page (public/index.php).
            // Before the writes, so that a schema that refuses costs nothing.
            $runner = new MigrationRunner(
                $connection,
                new SchemaIntrospector($connection->getPdo()),
                new SchemaComparator(),
                new SqlParser(),
                journal: $journal
            );
            $migration = $runner->migrate($this->schemaFileSet());
            // A slice out of time resumes by itself; a refused statement —
            // an account without the right to ALTER — is not a database to
            // move to. Where the site already runs, it changes nothing.
            if ($databaseChanged && !$migration->converged) {
                $runner->forgetOutcome($this->schemaFileSet());

                return $this->refuseConfigUpdate(
                    $data,
                    'schema_refused',
                    'La nouvelle base de données refuse la mise à jour de sa structure. Vérifiez que '
                    . 'l\'utilisateur a tous les droits sur elle, puis réessayez.'
                );
            }

            // Write non-secret settings to settings table — before the
            // secrets, which are one atomic replacement: whatever fails up
            // to it leaves the site on the credentials it runs with.
            $previousValues = [];
            if ($settings !== null) {
                // The mail identity is deliberately absent: this path
                // only ever runs on an installed site, where those four
                // keys belong to « Courrier sortant › Authentification »
                // (roadmap IT-03). The form no longer offers them, and
                // refusing them HERE rather than trusting that is what
                // makes a crafted POST unable to edit them behind the
                // configuration page's back.
                //
                // A refused write is NOT swallowed: it reaches the catch
                // below and its error message. The three keys are
                // registered at every boot (public/index.php) and the form
                // was validated against the same rules, so what refuses
                // here is the settings table itself — and a swallowed
                // refusal ended on « Configuration enregistrée avec
                // succès » for a name that was never saved.
                //
                // One batch: setMany() checks all three before writing any,
                // in one transaction, so a refused short_name does not
                // leave a new site_name behind.
                $nonSecretKeys = ['site_name', 'short_name', 'base_url'];
                $nonSecretValues = [];
                foreach ($nonSecretKeys as $nsKey) {
                    if (isset($data[$nsKey])) {
                        $nonSecretValues[$nsKey] = $data[$nsKey];
                        $previousValues[$nsKey] = (string) ($settings->get($nsKey) ?? '');
                    }
                }
                $settings->setMany($nonSecretValues);
            }

            // **The relay is deliberately absent** (issue #336). This path
            // only ever runs on an installed site, where the send mode and
            // the SMTP credentials belong to « Courrier sortant ›
            // Fournisseurs » — which holds the whole provider chain, of
            // which these four keys are the FIRST ENTRY rather than a copy
            // (`Core\Mail\Transport\TransportSeeder`: « the same storage,
            // not a copy of it »).
            //
            // Writing them from here did real damage rather than merely
            // duplicating a field: with the fields gone from the form,
            // `$data['smtp_host']` is '' and `mail_mode` falls back to
            // 'smtp', so every save of this page ERASED the relay. Refusing
            // them here rather than trusting the form is also what stops a
            // crafted POST doing it on purpose.
            //
            // Under the lock every change to secrets.enc takes, over the
            // secrets as they are now: only these five keys move.
            try {
                $this->secretManager->updateSecrets(
                    static function (array $current) use ($data, $credentials): array {
                        if ($data['db_password'] === '') {
                            // Kept means kept as it is NOW: another save may
                            // have changed it since the checks above.
                            if (!self::sameDatabaseServer($current, $credentials)) {
                                throw new \RuntimeException('The stored credentials changed during the save.');
                            }
                            $credentials['db_password'] = (string) ($current['db_password'] ?? '');
                        }

                        return array_merge($current, $credentials);
                    }
                );
            } catch (\Throwable $e) {
                $this->putSettingsBack($settings, $previousValues);
                throw $e;
            }

            // Regenerating the DKIM key moved to « Courrier sortant ›
            // Authentification », which already shows the key and checks
            // the DNS record it depends on (issue #336). Not read here at
            // all any more: two screens for one action is how an operator
            // ends up regenerating a key from the page that does not tell
            // them the DNS record has to follow.

            // No account is created or changed from here (issue #336).
            // « Comptes superadmin » (/config/superadmins) is where they
            // live, and this path deliberately loses something along the
            // way: a superadmin could set the password of ANY address from
            // this form and make it a superadmin in one move. That is a
            // powerful thing to leave on a page whose subject is the
            // server, and it is not read here any more even when posted by
            // hand.

            $journal?->log(
                'core',
                'setup_completed',
                'security',
                'Configuration du site enregistrée',
                // Already event_log.ip_address — see above.
                ['database_changed' => $databaseChanged],
                // An older copy of the database may not know this account.
                $databaseChanged ? null : AuthSession::getUserAccountId()
            );

            FlashMessage::set('success', 'Configuration enregistrée avec succès.');
            return $this->redirect('/setup');
        } catch (\Throwable $e) {
            // Same reasoning as handleFirstTimeSetup(): the failure being
            // reported is frequently the database, so the detail goes to the
            // PHP error log rather than through a journal INSERT.
            error_log('ScoutMagic setup configuration save failed: ' . $e->getMessage());
            FlashMessage::set(
                'error',
                'Erreur lors de la sauvegarde : ' . UserFacingMessage::from(
                    $e,
                    'la configuration n\'a pas pu être enregistrée. Vérifiez les paramètres de la base de données '
                    . 'et les droits d\'écriture sur storage/, puis réessayez.'
                )
            );
            return $this->redirect('/setup');
        }
    }

    /**
     * A save the checks refused: nothing was written, the form comes back
     * with what was typed (never a password) and the reason, and the site
     * goes on with the credentials it had.
     *
     * @param array<string, string> $data
     */
    private function refuseConfigUpdate(array $data, string $reason, string $message): Response
    {
        $this->journalService?->log(
            'core',
            'setup_database_refused',
            'warning',
            'Accès à la base de données refusés : la configuration n\'est pas modifiée',
            ['reason' => $reason],
            AuthSession::getUserAccountId()
        );
        FlashMessage::set('error', rtrim($message) . ' Rien n\'a été modifié.');

        return $this->renderFormWith($data, [], false);
    }

    /**
     * Whether the form still names the server, and by default the account,
     * the stored password was typed for (StoredCredentialDestination).
     *
     * @param array<string, mixed> $stored
     * @param array{db_host: string, db_port: int, db_user: string, ...} $submitted
     */
    private static function sameDatabaseServer(array $stored, array $submitted, bool $sameAccount = true): bool
    {
        return StoredCredentialDestination::sameHost((string) ($stored['db_host'] ?? ''), $submitted['db_host'])
            && (int) ($stored['db_port'] ?? 0) === $submitted['db_port']
            && (!$sameAccount || (string) ($stored['db_user'] ?? '') === $submitted['db_user']);
    }

    /**
     * @param array<string, mixed> $secrets
     */
    private function isThisSitesDatabase(Connection $connection, array $secrets): bool
    {
        return (new InstallationDatabase($connection->getPdo()))->belongsTo(EncryptionService::fromEncodedKeys(
            (string) ($secrets['encryption_key'] ?? ''),
            (string) ($secrets['blind_index_key'] ?? '')
        ));
    }

    /**
     * The names as they were, when the secrets could not be written after
     * them. Best effort: the failure being reported is the other one.
     *
     * @param array<string, string> $previousValues
     */
    private function putSettingsBack(?SettingService $settings, array $previousValues): void
    {
        try {
            $settings?->setMany($previousValues);
        } catch (\Throwable $e) {
            error_log('ScoutMagic setup could not put the site names back: ' . $e::class);
        }
    }

    /**
     * @return array<string, string>
     */
    private function collectFormData(Request $request): array
    {
        return [
            'db_host' => trim((string) $request->getBody('db_host', 'localhost')),
            'db_port' => trim((string) $request->getBody('db_port', '3306')),
            'db_name' => trim((string) $request->getBody('db_name', '')),
            'db_user' => trim((string) $request->getBody('db_user', '')),
            'db_password' => (string) $request->getBody('db_password', ''),
            'site_name' => trim((string) $request->getBody('site_name', '')),
            'short_name' => trim((string) $request->getBody('short_name', '')),
            'base_url' => trim((string) $request->getBody('base_url', '')),
            'mail_mode' => (string) $request->getBody('mail_mode', 'smtp'),
            'smtp_host' => trim((string) $request->getBody('smtp_host', '')),
            'smtp_port' => trim((string) $request->getBody('smtp_port', '587')),
            'smtp_user' => trim((string) $request->getBody('smtp_user', '')),
            'smtp_password' => (string) $request->getBody('smtp_password', ''),
            'mail_from_address' => trim((string) $request->getBody('mail_from_address', '')),
            'mail_from_name' => trim((string) $request->getBody('mail_from_name', '')),
            'dkim_selector' => trim((string) $request->getBody('dkim_selector', '')),
            'dmarc_report_email' => trim((string) $request->getBody('dmarc_report_email', '')),
            'admin_email' => trim((string) $request->getBody('admin_email', '')),
            'admin_password' => (string) $request->getBody('admin_password', ''),
            'admin_password_confirm' => (string) $request->getBody('admin_password_confirm', ''),
            // Usage statistics switch, first install only (Core\Statistics,
            // ARCHITECTURE.md §8.47). An unchecked checkbox sends nothing at
            // all, so "absent" has to mean "off" — the default-on state lives
            // in the rendered form, not here.
            'statistics_enabled' => (string) $request->getBody('statistics_enabled', '') === '1' ? '1' : '0',
        ];
    }

    /**
     * @param array<string, string> $data
     * @return array<string, string>
     */
    private function validateFormData(array $data, bool $isFirstTime): array
    {
        $errors = [];

        // Database fields
        if ($data['db_host'] === '') {
            $errors['db_host'] = 'L\'hôte de la base de données est requis.';
        }
        if ($data['db_port'] === '' || (int) $data['db_port'] < 1 || (int) $data['db_port'] > 65535) {
            $errors['db_port'] = 'Le port doit être compris entre 1 et 65535.';
        }
        if ($data['db_name'] === '') {
            $errors['db_name'] = 'Le nom de la base de données est requis.';
        }
        if ($data['db_user'] === '') {
            $errors['db_user'] = 'L\'utilisateur de la base de données est requis.';
        }
        if ($isFirstTime && $data['db_password'] === '') {
            $errors['db_password'] = 'Le mot de passe de la base de données est requis.';
        }

        // General settings
        if ($data['site_name'] === '') {
            $errors['site_name'] = 'Le nom de l\'unité est requis.';
        }
        if ($data['short_name'] === '') {
            $errors['short_name'] = 'Le nom court est requis.';
        } elseif (!preg_match('/^[A-Za-z0-9]{1,5}$/', $data['short_name'])) {
            $errors['short_name'] = 'Le nom court doit contenir 1 à 5 caractères alphanumériques.';
        }
        if ($data['base_url'] === '') {
            $errors['base_url'] = 'L\'URL de base est requise.';
        } elseif (!filter_var($data['base_url'], FILTER_VALIDATE_URL)) {
            $errors['base_url'] = 'L\'URL de base n\'est pas valide.';
        } elseif (RequestScheme::httpsRequired() && !str_starts_with(strtolower($data['base_url']), 'https://')) {
            // HTTPS is a precondition of a production install (#751): a
            // public http:// address would publish links that send every
            // member's session in cleartext.
            $errors['base_url'] = 'L\'URL de base doit commencer par https:// : '
                . 'ScoutMagic exige une connexion sécurisée.';
        }

        // Email settings — ASKED ONCE, on the first run, for the same
        // reason as the mail identity below: a site has to be able to send
        // before anybody can open a configuration page. Afterwards the
        // relay belongs to « Courrier sortant › Fournisseurs », which
        // holds a whole chain rather than one host (issue #336).
        //
        // **Gating the validation is not a nicety, it is what makes the
        // page savable at all.** With the fields gone from the form,
        // `mail_mode` falls back to 'smtp' and `smtp_host` to '', so this
        // block refused EVERY save of an installed site's configuration
        // page — on a relay the operator had not touched and could not see.
        if ($isFirstTime) {
            if (!in_array($data['mail_mode'], ['smtp', 'local'], true)) {
                $errors['mail_mode'] = 'Le mode d\'envoi doit être SMTP ou Local.';
            }
            if ($data['mail_mode'] === 'smtp') {
                if ($data['smtp_host'] === '') {
                    $errors['smtp_host'] = 'L\'hôte SMTP est requis en mode SMTP.';
                }
                if ($data['smtp_port'] === '' || (int) $data['smtp_port'] < 1 || (int) $data['smtp_port'] > 65535) {
                    $errors['smtp_port'] = 'Le port SMTP doit être compris entre 1 et 65535.';
                }
                if ($data['smtp_user'] === '') {
                    $errors['smtp_user'] = 'L\'utilisateur SMTP est requis en mode SMTP.';
                }
                if ($data['smtp_password'] === '') {
                    $errors['smtp_password'] = 'Le mot de passe SMTP est requis en mode SMTP.';
                }
            }
        }
        // The mail identity — expédition, nom, sélecteur DKIM, rapports
        // DMARC — is asked here ONCE, on the first run, because a site has
        // to be able to send before anybody can open a configuration page.
        // Afterwards it belongs to « Courrier sortant › Authentification »
        // and to nothing else (roadmap IT-03): a field editable in two
        // places is a field whose two values will disagree, and the one
        // that loses is whichever page the operator did not open.
        if ($isFirstTime) {
            if ($data['mail_from_address'] === '') {
                $errors['mail_from_address'] = 'L\'adresse d\'expédition est requise.';
            } elseif (!filter_var($data['mail_from_address'], FILTER_VALIDATE_EMAIL)) {
                $errors['mail_from_address'] = 'L\'adresse d\'expédition n\'est pas valide.';
            }
            if ($data['mail_from_name'] === '') {
                $errors['mail_from_name'] = 'Le nom d\'expédition est requis.';
            }
            if ($data['dkim_selector'] === '') {
                $errors['dkim_selector'] = 'Le sélecteur DKIM est requis.';
            } elseif (!preg_match('/^[a-z0-9]+$/', $data['dkim_selector'])) {
                $errors['dkim_selector'] = 'Le sélecteur DKIM ne doit contenir que des lettres minuscules et des '
                    . 'chiffres.';
            }
            // Optional: left empty, the DNS guidance falls back to
            // mail_from_address — no need to force a choice this early,
            // and it stays editable on the Authentification sub-page.
            if ($data['dmarc_report_email'] !== '' && !filter_var($data['dmarc_report_email'], FILTER_VALIDATE_EMAIL)) {
                $errors['dmarc_report_email'] = 'L\'email pour les rapports DMARC n\'est pas valide.';
            }
        }

        // Admin email and password
        if ($isFirstTime) {
            // Required on first-time setup
            if ($data['admin_email'] === '') {
                $errors['admin_email'] = 'L\'email administrateur est requis.';
            } elseif (!filter_var($data['admin_email'], FILTER_VALIDATE_EMAIL)) {
                $errors['admin_email'] = 'L\'email administrateur n\'est pas valide.';
            }
            if ($data['admin_password'] === '') {
                $errors['admin_password'] = 'Le mot de passe administrateur est requis.';
            } else {
                $violation = self::passwordPolicyError(
                    $data['admin_password'],
                    (string) ($data['admin_password_confirm'] ?? '')
                );
                if ($violation !== null) {
                    $errors['admin_password'] = $violation;
                }
            }
        } else {
            // Optional on config update — validate only if provided
            if ($data['admin_email'] !== '' && !filter_var($data['admin_email'], FILTER_VALIDATE_EMAIL)) {
                $errors['admin_email'] = 'L\'email administrateur n\'est pas valide.';
            }
            // Password is only required when changing admin email to a new address without existing account
            if ($data['admin_password'] !== '') {
                $violation = self::passwordPolicyError(
                    $data['admin_password'],
                    (string) ($data['admin_password_confirm'] ?? '')
                );
                if ($violation !== null) {
                    $errors['admin_password'] = $violation;
                }
            }
            if ($data['admin_password'] !== '' && $data['admin_email'] === '') {
                $errors['admin_email'] = 'L\'email administrateur est requis.';
            }
        }

        return $errors;
    }

    /**
     * The site's own password rules, applied to the super-admin's.
     *
     * This form used to accept eight characters of anything, on the one
     * screen that creates the account with the most authority on the whole
     * install — while the account page and the password-reset page both
     * enforced Core\Security\PasswordPolicy. Asking the policy rather than
     * re-stating it is what keeps the three from drifting again.
     *
     * @return string|null A French message, or null when the password is fine.
     */
    private static function passwordPolicyError(string $password, string $confirmation): ?string
    {
        $violations = PasswordPolicy::violations($password);
        if ($violations !== []) {
            $labels = array_map(
                static fn(string $rule) => mb_strtolower(PasswordPolicy::RULES[$rule] ?? $rule),
                $violations
            );

            return 'Le mot de passe ne respecte pas les règles : ' . implode(', ', $labels) . '.';
        }

        // Checked here as well as in the browser: a confirmation field only
        // the page enforces is a typo waiting to lock somebody out of their
        // own fresh install.
        if ($confirmation !== '' && $confirmation !== $password) {
            return 'Les deux mots de passe ne correspondent pas.';
        }

        return null;
    }

    private function createAdminAccount(
        Connection $connection,
        string $encryptionKey,
        string $blindIndexKey,
        string $email,
        string $password
    ): void
    {
        // $encryptionKey/$blindIndexKey are the base64-encoded values stored in
        // secrets.enc — decode to raw bytes exactly as the boot sequence does
        // (audit M1), so the admin row is encrypted with the same real key.
        $encryptionService = EncryptionService::fromEncodedKeys($encryptionKey, $blindIndexKey);
        $normalizedEmail = strtolower(trim($email));

        $emailEncrypted = $encryptionService->encrypt($normalizedEmail, 'user_accounts.email');
        $emailBlindIndex = $encryptionService->blindIndex($normalizedEmail, 'email');
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        $pdo = $connection->getPdo();
        $stmt = $pdo->prepare(
            'INSERT INTO user_accounts (email_encrypted, email_blind_index, password_hash, is_super_admin) VALUES (?, '
                . '?, ?, TRUE)'
        );
        $stmt->execute([$emailEncrypted, $emailBlindIndex, $passwordHash]);
    }

    private function cleanupFailedSetup(bool $masterKeyCreatedThisRun): void
    {
        // Remove generated files on failure
        $masterKeyPath = (new \ReflectionClass($this->secretManager))->getProperty('masterKeyPath');
        $secretsPath = (new \ReflectionClass($this->secretManager))->getProperty('secretsPath');

        $masterKey = $masterKeyPath->getValue($this->secretManager);
        $secrets = $secretsPath->getValue($this->secretManager);

        // Only delete the master key if THIS run created it. A key that
        // pre-existed (e.g. preserved across a full reset) is the sole means
        // of decrypting older backups — never destroy it just because setup
        // failed after finding it already there (audit M11).
        if ($masterKeyCreatedThisRun && file_exists($masterKey)) {
            @unlink($masterKey);
        }
        if (file_exists($secrets)) {
            @unlink($secrets);
        }
        $this->dkimManager->deleteKey();
        $this->forgetDnsReading();
    }

    /**
     * Drop the remembered DNS reading — what every change of DKIM key
     * leaves behind.
     *
     * `DnsCheckMemory::describes()` catches a domain, a selector or a
     * DMARC target that moved, because a reading carries all three. It
     * cannot catch a key that moved: the reading holds the key it was
     * taken against and nothing in it can name the key in use now. So
     * this is the one invalidation that has to be called rather than
     * derived — and `Tests\Architecture\DkimKeyChangeForgetsDnsTest` is
     * what keeps « called » from decaying into « meant to be called ».
     *
     * A `forget()` and not a staleness flag, because after a key change
     * the published record is not merely unverified, it is **wrong**:
     * every signature made with the new key fails against the old `p=`.
     * There is no old value worth keeping for an operator to copy — the
     * value to copy is the new one, which needs a fresh lookup anyway.
     *
     * Guarded, because two of the paths that change a key run while the
     * installation is being built or torn down and there may be no
     * settings table to write to. A reading that could not be dropped
     * there is a reading about an installation that no longer exists.
     */
    private function forgetDnsReading(): void
    {
        try {
            DnsCheckMemory::forget($this->settingService);
        } catch (\Throwable) {
            // See above: no settings table yet, or no longer.
        }
    }

    /**
     * The same pre-init barrier as checkTokenGate(), for every OTHER setup
     * endpoint — the ones that actually read credentials, touch the
     * database or write secrets.enc.
     *
     * checkTokenGate() only ever guarded the GET /setup wizard page, which
     * left the write endpoints behind nothing but a CSRF token — and a CSRF
     * token is not an authentication barrier here: the gate screen itself
     * hands a valid one to any anonymous visitor (it has to, so the token
     * form can post). A stranger could therefore GET /setup, take the token
     * from the gate page, POST straight to /setup/save with their own admin
     * email and database, and own a freshly-deployed site outright, without
     * ever knowing what is in token.php.
     *
     * Returns null when the request may proceed, otherwise the refusal to
     * send back — as JSON for the AJAX endpoints, as a plain 403 body for
     * the form/file ones (matching each caller's own CSRF rejection).
     */
    private function denyUnlessTokenVerified(bool $asJson = true): ?Response
    {
        // Once initialized, /setup is an ordinary superadmin-only
        // configuration page (see the routes in public/index.php) — the
        // token file is long gone by then and RBAC is the real boundary.
        if ($this->secretManager->isInitialized()) {
            return null;
        }

        if (SessionStore::get('setup_token_verified', false) === true || $this->acceptBootstrapProof()) {
            $this->clearPreviousAuthentication();
            return null;
        }

        $this->journalService?->log(
            'core',
            'setup_token_gate_blocked',
            'security',
            'Accès à un point d\'entrée d\'installation sans jeton vérifié',
            // The address is already in event_log.ip_address (JournalService::log());
            // a second copy in the JSON stores the same personal datum twice.
            []
        );

        if ($asJson) {
            return $this->json(
                ['success' => false, 'message' => 'Jeton d\'installation requis.'],
                403
            );
        }

        // A bare body on purpose, and the one place in this codebase
        // where that is right: this gate runs before the site is
        // initialized, so errors/403.html.twig — which extends
        // base.html.twig and reads globals a configured instance
        // supplies — is not renderable yet. The sentence is French
        // all the same, since whoever reads it is installing the site.
        return (new Response('', 403))->setBody('Jeton d\'installation requis.');
    }

    private function clearPreviousAuthentication(): void
    {
        if ($this->journalService !== null) {
            (new \Core\Member\TemporaryMemberExitJournal($this->journalService))->record(
                \Core\Member\TemporaryMemberExitJournal::CAUSE_SETUP,
                AuthSession::getUserAccountId()
            );
        }
        if (AuthSession::isAuthenticated()) {
            AuthSession::logout();
        }
        \Core\Security\PendingMagicLink::forget();
        \Core\Security\LoginReturn::forget();
        \Core\ScoutYear\ScoutYearSession::clear();
        \Core\Member\TemporaryMemberSession::clear();
        \Core\Help\Assistant\AssistantSession::clear();
    }

    /**
     * Gates GET /setup while the site isn't initialized: no token.php,
     * no wizard — ever. Returns null when access is already granted this
     * session, otherwise a Response for whichever gate screen applies.
     */
    private function checkTokenGate(): ?Response
    {
        if (SessionStore::get('setup_token_verified', false) === true || $this->acceptBootstrapProof()) {
            $this->clearPreviousAuthentication();
            return null;
        }

        $tokenPath = $this->findTokenFile();
        $expected = $tokenPath !== null ? SetupTokenAttempts::tokenFrom((string) @file_get_contents($tokenPath)) : '';

        if ($tokenPath === null || $expected === '') {
            $example = bin2hex(random_bytes(32));
            return $this->render('setup/token_gate.html.twig', [
                'state' => 'missing',
                // token.php is there but holds no token of exactly 64 hexadecimal
                // characters (#1270): the bootstrap would not take it, nor does this.
                'unusable' => $tokenPath !== null,
                'example_content' => "<?php /* TOKEN: {$example} */\n",
            ]);
        }

        $now = time();
        $lockedUntil = (new SetupTokenAttempts(dirname($tokenPath)))->lockedUntil($now);
        if ($lockedUntil > 0) {
            return $this->render('setup/token_gate.html.twig', [
                'state' => 'locked',
                'retry_after' => $lockedUntil - $now,
            ]);
        }

        $error = SessionStore::get('setup_token_error');
        SessionStore::remove('setup_token_error');

        return $this->render('setup/token_gate.html.twig', [
            'state' => 'form',
            'csrf_token' => CsrfGuard::generateToken(),
            'error' => $error,
        ]);
    }

    /**
     * The bootstrap's proof that the operator typed the token (#719, B):
     * {@see BootstrapHandoff::PROOF_COOKIE}, recomputed here from the
     * `token.php` on disk — the two share no session. Accepted once, then
     * this session counts as verified like a typed token would.
     */
    private function acceptBootstrapProof(): bool
    {
        $cookie = $_COOKIE[BootstrapHandoff::PROOF_COOKIE] ?? null;
        $tokenPath = $this->findTokenFile();
        if (!is_string($cookie) || $tokenPath === null) {
            return false;
        }

        $token = SetupTokenAttempts::tokenFrom((string) @file_get_contents($tokenPath));
        if (!BootstrapHandoff::proofIsValid($cookie, $token, time())) {
            return false;
        }

        SessionStore::set('setup_token_verified', true);
        $this->journalService?->log(
            'core',
            'setup_token_verified',
            'security',
            'Jeton d\'installation prouvé par l\'installeur',
            []
        );

        return true;
    }

    /**
     * token.php always lives in the HTTP document root, which sits at a
     * different relative position from this controller depending on which
     * layout bootstrap.php chose (Layout A: same directory as index.php;
     * Layout B: one level above public/) — see bootstrap/bootstrap.php's
     * own layout-selection comments. Checking both fixed candidates is a
     * narrow exception scoped to this one gate file, not a general
     * path-resolution abstraction (ARCHITECTURE.md §9's governing
     * constraint is about not teaching the rest of the codebase about
     * hosting layouts, which this doesn't).
     *
     * @return string[]
     */
    private function candidateTokenPaths(): array
    {
        $candidates = [];
        if ($this->publicDir !== '') {
            $candidates[] = rtrim($this->publicDir, '/') . '/token.php';
            $candidates[] = dirname(rtrim($this->publicDir, '/')) . '/token.php';
        }

        return array_values(array_unique($candidates));
    }

    private function findTokenFile(): ?string
    {
        foreach ($this->candidateTokenPaths() as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Deletes token.php once first-time setup genuinely completes — not at
     * token verification (which only unlocks the form), matching
     * bootstrap.php's own framing of token.php as gating the whole wizard,
     * not just its first screen.
     *
     * Every path that finishes the wizard calls it: handleFirstTimeSetup()
     * and restorePortable() (#1582 — a restore used to leave the token
     * behind, to become valid again once a full reset de-initialized the
     * site).
     */
    private function deleteTokenFileWithWarning(): bool
    {
        $tokenPath = $this->findTokenFile();
        if ($tokenPath === null) {
            return true;
        }

        if (@unlink($tokenPath)) {
            // The count of wrong guesses has nothing left to guard.
            (new SetupTokenAttempts(dirname($tokenPath)))->clear();
            return true;
        }

        $this->journalService?->log(
            'core',
            'setup_token_delete_failed',
            'security',
            'Impossible de supprimer token.php après l\'installation — à retirer manuellement via FTP.',
            []
        );

        return false;
    }

    /**
     * First-time setup only: the site is almost always already reachable
     * at the URL the operator is filling in this form from (the whole
     * point of an FTP-uploaded installer is that DNS/hosting are already
     * pointed here) — the scheme comes from Core\Http\RequestScheme's
     * policy, so a site that requires HTTPS is pre-filled with
     * `https://` even when PHP sits behind a TLS terminator. Still an
     * ordinary editable field, just pre-filled instead of blank.
     */
    private function resolveDefaultBaseUrl(Request $request): string
    {
        $host = (string) $request->getServer('HTTP_HOST', '');
        if ($host === '') {
            return '';
        }

        return ($request->enforcesHttps() ? 'https://' : 'http://') . $host;
    }
}
