<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Task;

use Core\Exception\UserFacingMessage;
use Core\Maintenance\BackupException;
use Core\Maintenance\BackupPasswords;
use Core\Maintenance\BackupService;
use Core\Maintenance\BackupServiceInterface;
use Core\Maintenance\Portable\PortableArchive;
use Core\Maintenance\Portable\PortableArchiveHints;
use Core\Maintenance\VersionFile;
use Core\Scheduler\PassEnd;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Security\SecretManager;
use Core\Statistics\InstallationIdentityService;
use Core\Storage\DiskBudget;
use Core\Storage\InsufficientDiskSpaceException;
use Core\Storage\Location\DeclaredStorageDirectories;

/**
 * Background "Réinitialisation complète" — scheduled by
 * Core\Http\Controller\MaintenanceController::fullReset() after its own
 * server-side double confirmation (keyword + checkbox). Wipes every table's
 * data, deletes secrets.enc and master.key, and empties storage/ — after
 * this runs, the next request hits the setup wizard (ARCHITECTURE.md §9)
 * exactly like a fresh install.
 *
 * **The safety copy is a portable backup** (issue #2138). The site's keys
 * go with everything else, and an ordinary archive does not carry them: the
 * copy taken here used to come back with every name, address and account
 * unreadable. The portable one is sealed with the password the reset page
 * reveals, and is restored like any portable backup. Where the host cannot
 * encrypt an archive there is no such backup: the reset then runs with no
 * copy at all, only once somebody confirmed knowing it, and leaves no
 * export in clear.
 *
 * **It never leaves its place** (issue #1464): it is written in
 * storage/maintenance/ and the wipe is told to keep it, so no move can fail
 * between the copy and the erasing. It is opened again and checked before
 * anything is erased; whatever fails until then stops the reset with
 * nothing touched.
 *
 * **Except the storage locations, which survive it.** Since D10 no archive
 * carries a declared location, so the safety copy this handler takes in
 * step 1 no longer holds one either — and wiping them here would have
 * turned "reset the site" into "destroy the photographs, irrecoverably",
 * as a side effect nobody asked for. A location has a lifecycle of its own;
 * a reset of the site is not an event in it.
 *
 * No rollback: unlike Task\RestoreBackupHandler, a mid-wipe failure here is
 * not recoverable by design — the module spec accepts that the site may be
 * left in a broken, setup-wizard-bound state either way, which is the
 * intended end state of a successful run too.
 *
 * No push notification (module spec §3.7): push_subscriptions is wiped by
 * this same operation, so there is nothing left to notify by the time it
 * would matter.
 */
class FullResetHandler implements TaskHandlerInterface
{
    /** Payload key: somebody confirmed a reset that leaves no copy behind. */
    public const WITHOUT_COPY_ACCEPTED = 'without_copy_accepted';

    /** How the copy is recognised once no row knows it any more. */
    private const COPY_PREFIX = 'full_reset_copy_';

    private const NOTHING_ERASED = ' Rien n\'a été effacé.';

    // What the reset was doing when it stopped, for the journal.
    private const STEP_CONFIRM = 'confirm';
    private const STEP_COPY = 'copy';
    private const STEP_CHECK = 'check';

    public function __construct(private ?BackupServiceInterface $backupService = null)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        $basePath = dirname($context->storagePath);

        // **Read BEFORE anything is destroyed, and that is the whole
        // subtlety.** Step 2 truncates every table, `storage_locations`
        // among them, so asking afterwards which directories were
        // declared would answer "none" — and step 3 would then delete
        // every one of them. Resolved once, here, and used twice: the
        // archive leaves them out (D10), and the wipe leaves them alone.
        $declaredLocations = DeclaredStorageDirectories::fromDatabase(
            $pdo,
            $context->encryption,
            $context->storagePath
        );

        $backupService = $this->backupService ?? new BackupService(
            $context->connection,
            $context->storagePath,
            $basePath,
            new DiskBudget($context->storagePath, $context->settings),
            $declaredLocations
        );

        // Step 1: the safety copy, or somebody's word that none can be
        // made. A failure here changed nothing and is thrown on, so the
        // scheduler records it as failed and the screen says so.
        $safetyCopy = $this->takeSafetyCopy($backupService, $payload, $context, $basePath);
        $safetyCopyBytes = $safetyCopy !== null ? (int) filesize($safetyCopy) : 0;

        // From here on something is destroyed: the tracking row goes with
        // the tables and there is nobody left to tell, so nothing is thrown.
        try {
            // Step 2: wipe every table's data. No task of this pass may
            // run after this one on an emptied database, and the rows it
            // claimed are about to be gone (issue #1440).
            $context->endPass(PassEnd::AbandonRemaining);
            $this->truncateAllTables($pdo);

            // Step 3: wipe storage/ — secrets.enc first, since its absence
            // is what sends the next request to the wizard — except the
            // safety copy and every directory declared as a storage
            // location.
            //
            // master.key goes too (issue #2138). It was kept so that
            // earlier backups stayed readable, which it never made
            // possible: the keys of the personal columns are in
            // secrets.enc, and the wizard refused to install over it.
            //
            // **The declared directories survive because nothing else
            // would bring them back.** Until D10 the safety copy taken in
            // step 1 contained them, so wiping them was reversible; it no
            // longer does — a location has its own lifecycle and no archive
            // carries it — and deleting them here would have made this
            // operation quietly more destructive than it was, without
            // anybody asking for that. Between the two irreversible
            // readings, this one is the recoverable one: files left on a
            // disk can still be deleted by hand, and a reset is described
            // to the operator as putting the SITE back to a fresh
            // install (`config/maintenance/reinitialisation.html.twig` says which folders stay).
            @unlink($context->storagePath . '/config/secrets.enc');
            $preserved = $declaredLocations->all();
            if ($safetyCopy !== null) {
                $preserved[] = $safetyCopy;
            }
            $this->removeTreeExcept($context->storagePath, $preserved);

            // Step 4: recreate the empty directory structure.
            foreach (['keys' => 0700, 'config' => 0700, 'temp' => 0755, 'maintenance' => 0755] as $dir => $mode) {
                if (!is_dir($context->storagePath . '/' . $dir)) {
                    mkdir($context->storagePath . '/' . $dir, $mode, true);
                }
            }

            // Step 5: the first journal entry of the "new" installation —
            // user_accounts was just wiped, so user_account_id must be null
            // regardless of who originally requested this (the fk_el_user
            // constraint would otherwise reject a now-nonexistent id).
            clearstatcache();
            $kept = $safetyCopy !== null && is_file($safetyCopy) && filesize($safetyCopy) === $safetyCopyBytes;
            $context->journal->log(
                'core',
                'full_reset_performed',
                'security',
                $this->resetSummary($declaredLocations) . $this->copySummary($safetyCopy, $kept),
                ['safety_copy_kept' => $kept]
            );
        } catch (\Throwable $e) {
            // Best-effort: the journal table itself may already be wiped,
            // or the DB connection broken, depending on which step failed.
            try {
                $context->journal->log(
                    'core',
                    'full_reset_failed',
                    'security',
                    'Échec de la réinitialisation complète',
                    ['error' => $e->getMessage()]
                );
            } catch (\Throwable) {
                // Nothing more can be done from here.
            }
        }
    }

    /**
     * When the oldest copy a reset left on this server was written, or null
     * when there is none. Read from the disk: the reset empties `backups`,
     * and restoring the copy replaces it, so no row names this file — while
     * it holds the site's keys like any portable backup, and nobody but
     * {@see \Core\Alert\Check\PortableBackupLingerCheck} would say so.
     */
    public static function oldestCopyWrittenAt(string $storagePath): ?int
    {
        $pattern = $storagePath . '/' . BackupService::STAGING_SUBDIR . '/' . self::COPY_PREFIX . '*.zip';
        $times = array_filter(array_map(
            static fn(string $path): int|false => @filemtime($path),
            glob($pattern) ?: []
        ), is_int(...));

        return $times === [] ? null : min($times);
    }

    /**
     * The portable copy, written and checked, or null when this host can
     * make none and the person asking for the reset accepted that.
     *
     * @param array<string, mixed> $payload
     * @return string|null the archive's absolute path, under storage/maintenance/
     * @throws \Throwable whatever stopped it, saying that nothing was erased
     */
    private function takeSafetyCopy(
        BackupServiceInterface $backupService,
        array $payload,
        TaskContext $context,
        string $basePath
    ): ?string {
        $step = self::STEP_CONFIRM;
        $archive = null;
        $dump = null;
        try {
            if (!$backupService->supportsZipEncryption()) {
                // Asked here too: the host may have changed between the
                // click and this pass, and nobody then agreed to it.
                if (($payload[self::WITHOUT_COPY_ACCEPTED] ?? false) !== true) {
                    throw new BackupException(
                        'Ce serveur ne sait pas chiffrer les archives : aucune copie de sécurité n\'est possible, '
                        . 'et personne n\'a confirmé l\'accepter.'
                    );
                }

                return null;
            }

            // The password the reset page revealed — and made the operator
            // confirm they noted. Checked before anything is written: no
            // password revealed means no reset at all, never a copy nobody
            // can open.
            $password = BackupPasswords::forStorage($context->storagePath)->revealedFullResetPassword();
            if ($password === null) {
                throw new BackupException('Le mot de passe de la copie de sécurité n\'a pas été affiché.');
            }

            $step = self::STEP_COPY;
            $this->ensureCopyHoldsASiteFile($context->storagePath);
            $origin = $context->settings->get(InstallationIdentityService::INSTALLATION_ID_SETTING);
            $result = $backupService->createPortableBackup(
                $password,
                PortableArchiveHints::now(
                    VersionFile::read($basePath),
                    (string) ($context->settings->get('base_url') ?? ''),
                    PortableArchiveHints::KIND_MANUAL,
                    null
                ),
                is_string($origin) && $origin !== '' ? $origin : null
            );
            $archive = $result['zipPath'];
            $dump = $result['dbDumpPath'];
            $named = dirname($archive) . '/' . self::COPY_PREFIX . basename($archive);
            if (!@rename($archive, $named)) {
                throw new BackupException('La copie de sécurité n\'a pas pu être enregistrée.');
            }
            $archive = $named;

            $step = self::STEP_CHECK;
            // The archive holds the database; its export in clear does not
            // stay behind.
            if (is_file($dump) && !@unlink($dump)) {
                throw new BackupException(
                    'L\'export de la base de données en clair n\'a pas pu être supprimé — vérifiez que '
                    . 'le site peut écrire dans son dossier de stockage.'
                );
            }
            $this->assertCopyCanBeRestored($archive, $password);

            return $archive;
        } catch (\Throwable $e) {
            if ($archive !== null) {
                @unlink($archive);
            }
            if ($dump !== null) {
                @unlink($dump);
            }
            $this->journalAborted($context, $payload, $step, $e);

            throw new BackupException(
                rtrim(UserFacingMessage::from($e, 'La copie de sécurité n\'a pas pu être créée.'))
                    . self::NOTHING_ERASED,
                0,
                $e
            );
        }
    }

    /**
     * A restore refuses an archive holding no file of storage/, and a site
     * without one document has none once a first reset removed the
     * placeholders its release came with. The one put back here is theirs.
     */
    private function ensureCopyHoldsASiteFile(string $storagePath): void
    {
        $placeholder = $storagePath . '/core/.gitkeep';
        if (!is_file($placeholder)) {
            @mkdir(dirname($placeholder), 0755, true);
            @touch($placeholder);
        }
    }

    /**
     * Opens the copy as a restore would: with the noted password, every
     * declared file compared with its digest, the keys unsealed, and within
     * the sizes a restore accepts. It is about to be all that is left.
     *
     * @throws BackupException
     */
    private function assertCopyCanBeRestored(string $path, string $password): void
    {
        clearstatcache();
        if (!is_file($path) || (int) filesize($path) === 0) {
            throw new BackupException('La copie de sécurité est absente du disque, ou vide.');
        }

        $archive = PortableArchive::open($path, $password);
        try {
            $archive->verifyDeclaredMembers();
            $archive->databaseDumpSize();
            if ($archive->restorableEntries() === [] && !$archive->hasStorageMembers()) {
                throw new BackupException('La copie de sécurité ne contient aucun fichier du site.');
            }
            // The two files are read one after the other: a pair caught in the
            // middle of a change opens nothing, and a restore refuses it.
            $keys = $archive->unsealSecrets();
            SecretManager::open(
                $keys['storage/keys/master.key'] ?? '',
                $keys['storage/config/secrets.enc'] ?? ''
            );
        } finally {
            $archive->close();
        }
    }

    /**
     * A journal that cannot be written costs the line, never the reason:
     * the caller throws the refusal itself.
     *
     * @param array<string, mixed> $payload
     */
    private function journalAborted(TaskContext $context, array $payload, string $step, \Throwable $e): void
    {
        $requestedBy = $payload['requested_by_user_account_id'] ?? null;
        try {
            $context->journal->log(
                'core',
                'full_reset_aborted',
                'error',
                'Réinitialisation complète abandonnée avant le premier effacement : rien n\'a été effacé',
                [
                    'step' => $step,
                    'reason' => match (true) {
                        $e instanceof InsufficientDiskSpaceException => 'disk_space',
                        $step === self::STEP_CONFIRM => 'not_confirmed',
                        $step === self::STEP_COPY => 'copy_not_created',
                        default => 'copy_not_usable',
                    },
                    'exception' => $e::class,
                ],
                is_int($requestedBy) ? $requestedBy : null
            );
        } catch (\Throwable) {
            // Nothing more can be done from here.
        }
    }

    /** What the journal says of the copy: where it is, or that there is none. */
    private function copySummary(?string $safetyCopy, bool $kept): string
    {
        if ($safetyCopy === null) {
            return ' Aucune copie de sécurité : ce serveur ne sait pas chiffrer les archives.';
        }
        $location = 'storage/' . BackupService::STAGING_SUBDIR . '/' . basename($safetyCopy);

        return $kept
            ? ' Copie de sécurité : ' . $location . '.'
            : ' La copie de sécurité attendue dans ' . $location . ' est absente ou incomplète.';
    }

    private function truncateAllTables(\PDO $pdo): void
    {
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")
                ->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                $pdo->exec('DELETE FROM "' . $table . '"');
            }
            return;
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $pdo->exec('TRUNCATE TABLE `' . $table . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * What the journal records, naming the folders that are still there.
     *
     * A reset whose entry said only « retour à l'état d'installation
     * neuve » would be read, by whoever comes to the journal after it, as
     * an empty disk — and the folders it left are exactly the ones with
     * something irreplaceable in them.
     */
    private function resetSummary(DeclaredStorageDirectories $declaredLocations): string
    {
        $kept = count($declaredLocations->all());
        if ($kept === 0) {
            return 'Réinitialisation complète effectuée — retour à l\'état d\'installation neuve.';
        }

        return sprintf(
            'Réinitialisation complète effectuée — retour à l\'état d\'installation neuve. %s %s '
                . 'conservé%s : son contenu n\'est repris dans aucune archive.',
            $kept,
            $kept === 1 ? 'emplacement de stockage' : 'emplacements de stockage',
            $kept === 1 ? '' : 's'
        );
    }

    /**
     * Compared by what the path really is: a link inside storage/ reaches
     * the copy, or a kept location, under another name.
     *
     * @param string[] $preserve
     */
    private static function isPreserved(string $path, array $preserve): bool
    {
        $real = realpath($path);
        foreach ($preserve as $kept) {
            $keptReal = realpath($kept);
            if ($path === $kept || ($real !== false && $keptReal !== false
                && ($real === $keptReal || str_starts_with($real, $keptReal . '/')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string[] $preserve absolute paths never deleted
     */
    private function removeTreeExcept(string $dir, array $preserve): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (self::isPreserved($path, $preserve)) {
                continue;
            }

            if (is_dir($path)) {
                $this->removeTreeExcept($path, $preserve);
                $remaining = array_diff(scandir($path) ?: [], ['.', '..']);
                if ($remaining === []) {
                    @rmdir($path);
                }
            } else {
                unlink($path);
            }
        }
    }
}
