<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Task;

use Core\Database\MigrationRunner;
use Core\Database\SchemaFiles;
use Core\Database\SchemaComparator;
use Core\Database\SchemaIntrospector;
use Core\Database\SqlParser;
use Core\Exception\UserFacingMessage;
use Core\Journal\JournalTextRedaction;
use Core\File\FileRepository;
use Core\Http\BoundedHttpClient;
use Core\Maintenance\BackupPasswords;
use Core\Maintenance\BackupRepository;
use Core\Maintenance\BackupService;
use Core\Maintenance\BackupServiceInterface;
use Core\Maintenance\FileManifest;
use Core\Maintenance\GitHubWebhookService;
use Core\Maintenance\InstallLock;
use Core\Maintenance\OpcodeCache;
use Core\Maintenance\UnreferencedDump;
use Core\Maintenance\UpdateException;
use Core\Maintenance\UpdateHistory;
use Core\Maintenance\UpdateHistoryRepository;
use Core\Maintenance\VersionFile;
use Core\Scheduler\PassEnd;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Storage\DiskBudget;
use Core\Storage\Location\DeclaredStorageDirectories;

/**
 * Background installation of either a GitHub release or (development mode)
 * a branch archive — scheduled by Core\Http\Controller\
 * MaintenanceController::installUpdate() (manual) or
 * Core\Maintenance\GitHubWebhookService (automatic, via the GitHub
 * webhook). Never re-queries GitHub: $payload['download_url'] is the
 * artifact URL already resolved by the caller, and $payload['version_to']
 * (via the UpdateHistory row) already carries either the release tag or a
 * "dev-{short sha}" string.
 *
 * One thing happens before any of the steps below, while update_history
 * is still 'pending': if the payload carries `wait_for_artifact_until`
 * (the development channel — its install is scheduled the instant the
 * push webhook arrives, minutes before CI has finished publishing the
 * artifact), the download URL is probed and the whole task reschedules
 * itself until the artifact appears or that deadline passes. See
 * waitForArtifact().
 *
 * The archive is downloaded first, while the row is still « pending » and
 * before any backup or lock-protected work: a missing archive costs a
 * rescheduled task, never a rollback (fetchArtifactBeforeTheBackup(), issue
 * #1884).
 *
 * Steps, each recorded in update_history.status: backing_up (a real,
 * restorable Core\Maintenance\BackupService backup — not shortcut, since
 * it's the only thing rollback can restore from) → downloading (the unpacking
 * of the archive already fetched) → installing
 * (copy over the live install, excluding storage/ and VERSION, then clear
 * storage/temp/twig_cache so no pre-update compiled template lingers,
 * see clearCompiledTemplateCache()) → migrating
 * (reuses Core\Database\MigrationRunner, same chunked/resumable DDL-diff
 * engine as every normal request) → VERSION file written → completed.
 * migrating can span more than one invocation of this handler:
 * MigrationRunner::migrate() returns early (MigrationResult::$complete
 * false) once it hits its own internal time budget, in which case this
 * handler reschedules itself (scheduleMigrationResume()) rather than
 * treating the update as finished — update_history.status stays
 * 'migrating', and the next invocation re-enters via the status==='migrating'
 * branch below, which retries ONLY the migration step (backing_up/
 * downloading/installing already happened and must never be repeated).
 * Any throwable from downloading through a completed migration triggers an
 * automatic rollback via the same backup just taken (see
 * rollbackToSafetyBackup(), reused by both the initial attempt — which
 * still holds the backup's file paths locally — and a resumed attempt,
 * which reconstructs them from update_history.backup_id); a throwable from
 * the backup step itself cannot be rolled back (nothing was changed yet)
 * and is just recorded as failed.
 */
class InstallUpdateHandler implements TaskHandlerInterface
{
    /** The stored fact of an archive refused for its integrity (issue #2044). */
    public const INTEGRITY_REFUSAL_SETTING = 'update_integrity_refusal';

    /**
     * Declared by both entry points: the web one, for the dashboard that
     * reads it, and public/cron.php, where the install that writes it
     * runs. A refusal on a site whose cron ran before any web request
     * would otherwise find no row to write, and leave no attention point.
     */
    public static function registerIntegrityRefusalSetting(\Core\Config\SettingService $settings): void
    {
        $settings->register(
            self::INTEGRITY_REFUSAL_SETTING,
            '',
            'text',
            'Mise à jour refusée pour son intégrité',
            'Version et date de la dernière archive de mise à jour refusée parce qu\'elle n\'était pas celle que '
            . 'GitHub publie (empreinte, version ou liste des fichiers). Géré automatiquement.',
            null,
            null,
            null,
            false,
            116
        );
    }

    /** Seconds a HEAD probe of a release artifact may take, whole. */
    public const HEAD_TIMEOUT_SECONDS = 30;

    /** Seconds the download of a release artifact may take, whole. */
    public const DOWNLOAD_TIMEOUT_SECONDS = 300;

    /**
     * Room insisted on for the update's own workspace — the downloaded
     * artifact plus the tree it extracts to, both living under
     * `storage/temp/` at the same time.
     *
     * A fixed figure rather than a measured one, because there is nothing
     * to measure yet: the artifact's size is only known once it has been
     * downloaded, which is the write this refuses in advance.
     *
     * The figure is anchored to a real artifact rather than guessed.
     * Release v1.0.41's `release-v1.0.41.zip` is **19.8 MiB compressed and
     * 56.6 MiB extracted** across 9 527 entries, so a download and its
     * extraction need about 77 MiB together. 256 MiB is a little over
     * three times that: enough headroom for a build that grows or a
     * dependency tree that doubles, without refusing an update that a
     * tight quota could really have taken. Both failure directions cost
     * something — too generous refuses an update that would have fit, too
     * tight leaves a half-copied install over a running site — and that
     * is why this is a measurement with a stated margin rather than a
     * round number.
     */
    private const UPDATE_WORKSPACE_ESTIMATE_BYTES = 256 * 1024 * 1024;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $historyId = (int) ($payload['history_id'] ?? 0);
        $downloadUrl = (string) ($payload['download_url'] ?? '');
        // Defaults to 'release' (not 'branch') so an already-queued task
        // scheduled before this field existed still installs correctly.
        $sourceType = (string) ($payload['source_type'] ?? 'release');
        if ($historyId <= 0 || $downloadUrl === '') {
            return;
        }

        $pdo = $context->connection->getPdo();
        $updateHistoryRepository = new UpdateHistoryRepository($pdo);
        $backupRepository = new BackupRepository($pdo);
        $fileRepository = new FileRepository($pdo);

        $history = $updateHistoryRepository->findById($historyId);
        if ($history === null) {
            return;
        }

        // A migration left incomplete by a previous attempt's time budget
        // (MigrationResult::$complete false) — resume ONLY the migration
        // step. backing_up/downloading/installing already happened and
        // must never be repeated: installFiles() is not safe to re-run
        // over files that may already reflect the new version.
        if ($history->status === 'migrating') {
            $this->resumeMigration(
                $historyId,
                $history,
                $downloadUrl,
                $sourceType,
                $context,
                $updateHistoryRepository,
                $backupRepository,
                $fileRepository,
                (int) ($payload['scheduled_action_id'] ?? 0)
            );
            return;
        }

        if ($history->status !== 'pending') {
            return;
        }

        // Whose archive is this? Settled before anything else is done for
        // it — the artifact probe below is itself a request to this URL, and
        // the lock, the closing of other rows and the safety backup are
        // work that a refusal must not cost. An address cached before the
        // repository binding existed is exactly the case this stops.
        if (!$this->downloadUrlBelongsToConfiguredRepository($downloadUrl, $context, $history->versionTo)) {
            $this->refuseForeignDownloadUrl($historyId, $history, $downloadUrl, $context, $updateHistoryRepository);
            return;
        }

        // The artifact may not exist yet — see waitForArtifact()'s docblock.
        // Deliberately the FIRST thing after the status guard: it runs
        // while the row is still 'pending', before the install lock is
        // taken, before markOtherInProgressAsFailed() closes anybody
        // else's row, and before the safety backup. A build that has not
        // finished uploading must cost nothing but a rescheduled task.
        if (!$this->waitForArtifact($payload, $historyId, $history, $downloadUrl, $context, $updateHistoryRepository)) {
            return;
        }

        // Nothing below this point may run twice at once: it overwrites the
        // live install directory. The guards upstream cannot prevent that on
        // their own — findInProgress() cannot see a queued install and
        // cancelPending() dedupes only within one reference — so two rows
        // with different references can both be due. See InstallLock.
        if (!InstallLock::acquire($pdo)) {
            // Terminal, not silent and not left 'pending': the install that
            // holds the lock is about to call markOtherInProgressAsFailed()
            // on every non-terminal row anyway, and a row abandoned in
            // 'pending' shows as "En cours" in the update history forever.
            $updateHistoryRepository->markFailed(
                $historyId,
                'Installation abandonnée : une autre installation était déjà en cours au même moment.'
            );
            $context->journal->log(
                'core',
                'update_skipped',
                'info',
                'Installation ignorée : une autre installation détenait déjà le verrou',
                ['history_id' => $historyId, 'version_to' => $history->versionTo],
                $history->requestedBy
            );
            return;
        }

        // This update is genuinely about to start — the clearest possible
        // signal that any OTHER still-non-terminal row is abandoned, not
        // actually running (see UpdateHistoryRepository::
        // markOtherInProgressAsFailed()'s own docblock for why). Without
        // this, a row a crashed/superseded attempt left stuck in
        // 'downloading' etc. would keep matching findInProgress() and
        // block every visitor behind Core\Maintenance\MaintenanceGate
        // until its own 15-minute staleness fallback finally caught it.
        $updateHistoryRepository->markOtherInProgressAsFailed($historyId);

        $basePath = dirname($context->storagePath);
        $backupService = $this->newBackupService($context);
        $tempDir = $context->storagePath . '/temp/update_' . $historyId;

        $dbDumpPath = null;
        $filesZipPath = null;
        // True once a `files` row points at the export: before that nothing
        // references it, the retention cannot see it and a failure would
        // leave a whole copy of the database behind (issue #1504).
        $dumpReferenced = false;

        try {
            // Step 0: room for the whole operation AT ONCE — the safety
            // backup's dump, its file archive, and the workspace the
            // downloaded artifact and its extracted copy will need.
            //
            // Summed, not checked one at a time, and that is the whole
            // point of doing it here. Each of those three writes is also
            // checked by whatever performs it, but all three would be
            // measured against the same pre-backup reading (DiskBudget
            // caches its walk), so all three can pass individually while
            // their total does not fit. `createFullBackup()` documents
            // exactly this trap for its own two halves — « checking them
            // one at a time would let the dump succeed and the archive run
            // out of room half-written » — and an update has three.
            //
            // This class already documents having met « Disk quota
            // exceeded » in production. Running out here does not fail
            // cleanly: it leaves a half-copied install over a running
            // site, which is the failure a rollback is least able to
            // recover from.
            $backupService->ensureRoomForDumpAndArchive(self::UPDATE_WORKSPACE_ESTIMATE_BYTES);

            // Step 0b: the archive itself, BEFORE the safety backup (issue
            // #1884). Until now the download came after the backup, so an
            // archive GitHub answered 404 for — which it does for a while
            // after publishing, and not always to the existence probe and
            // the download alike — rolled the whole site back from a copy
            // for an install that had not touched a file, and told two
            // accounts the update had failed. Fetched here, a missing
            // archive costs what waitForArtifact() already charges for one:
            // a rescheduled task. The row is still « pending », which is
            // what makes that safe.
            $artifactPath = $tempDir . '/artifact.zip';
            if (!$this->fetchArtifactBeforeTheBackup(
                $payload,
                $historyId,
                $history,
                $downloadUrl,
                $artifactPath,
                $context,
                $updateHistoryRepository
            )) {
                return;
            }

            // Step 1: mandatory safety backup — the only thing an automatic
            // rollback can restore from, so it must be a genuine, restorable
            // backup (DB dump + full file tree).
            //
            // WITHOUT ANY DECLARED STORAGE LOCATION, which since D10 is
            // true of every archive rather than of this one alone — and
            // this handler is where the reasoning was first written down,
            // so it is worth saying what survived it. The question used to
            // be per caller: a reset or a restore can wipe
            // `storage/gallery/`, so their safety copy had to hold it,
            // while an update replaces code and nothing in its path writes
            // a photo. What settled it was never what the operation does
            // but what the ROLLBACK undoes: {@see
            // BackupService::restoreFiles()} extracts over the live tree
            // and deletes nothing absent from the archive, so a gallery
            // left out is a gallery left exactly as it stands on disk
            // (issue #298). That argument now covers every safety copy
            // here, and `Task\FullResetHandler` — the one operation that
            // really did delete those folders — stopped doing so for the
            // same reason.
            //
            // **The claim is a guarded write, and it is the last word on
            // whether this install proceeds** (raised in review of #689).
            // Everything above — the lock, markOtherInProgressAsFailed(), the
            // disk walk — takes long enough for a newer push to land and mark
            // this row « Ignorée », and an unguarded setStatus() would
            // overwrite that silently, installing the older commit after the
            // newer. Re-reading here instead would only shorten the window;
            // letting the database arbitrate closes it.
            if (!$this->claimForBackup($updateHistoryRepository, $historyId)) {
                $context->journal->log(
                    'core',
                    'update_superseded_while_waiting',
                    'info',
                    'Installation remplacée pendant la préparation de la sauvegarde — abandonnée',
                    ['history_id' => $historyId, 'version_to' => $history->versionTo],
                    $history->requestedBy
                );

                return;
            }

            // Encrypted at its creation like every archive (issue #619,
            // IT-03b), with a password kept under the row — or in clear on
            // a host whose libzip cannot encrypt.
            $safetyPassword = BackupPasswords::forStorage($context->storagePath)->forSafetyCopy($backupService);
            $dbDumpPath = $backupService->createDatabaseDump();
            $filesZipPath = $backupService->createFileBackup($safetyPassword);

            $backupId = $backupRepository->create('auto_update', $history->requestedBy);
            BackupPasswords::forStorage($context->storagePath)->keepFor($backupId, $safetyPassword);
            $zipFileId = $fileRepository->create(
                $this->relativePath($context->storagePath, $filesZipPath),
                'sauvegarde.zip',
                'application/zip',
                (int) filesize($filesZipPath),
                \Core\Maintenance\Backup::FILE_ROLE,
                null,
                $history->requestedBy
            );
            $dbDumpFileId = $fileRepository->create(
                $this->relativePath($context->storagePath, $dbDumpPath),
                'database.sql',
                'application/sql',
                (int) filesize($dbDumpPath),
                \Core\Maintenance\Backup::FILE_ROLE,
                null,
                $history->requestedBy
            );
            $dumpReferenced = true;
            (new \Core\Maintenance\BackupIntegrity(
                $backupRepository,
                $fileRepository,
                $context->storagePath
            ))->complete($backupId, $zipFileId, $filesZipPath, $dbDumpFileId, $dbDumpPath);
            $updateHistoryRepository->setBackupId($historyId, $backupId);

            try {
                // Steps 2-5: unpack, install, migrate, write VERSION.
                // The archive was fetched before the backup (step 0b), so this
                // status now covers the unpacking of what is already on disk.
                $updateHistoryRepository->setStatus($historyId, 'downloading');

                $extractedDir = $tempDir . '/extracted';
                mkdir($extractedDir, 0755, true);
                $this->extract($artifactPath, $extractedDir);

                $updateHistoryRepository->setStatus($historyId, 'installing');
                $sourceRoot = $sourceType === 'branch'
                    ? $this->resolveBranchArchiveRoot($extractedDir)
                    : $extractedDir;
                $this->assertArchiveIsTheAnnouncedRelease($sourceRoot, $sourceType, $history, $context);
                // From here the files on disk are no longer the ones this
                // process loaded, whether the copy succeeds or not: no
                // other task of this pass may run on that mixture (issue
                // #1440). The database is still the one the pass claimed
                // its rows from, so they go back to the queue.
                $context->endPass(PassEnd::ReleaseRemaining);
                $obsoleteFiles = $this->prepareFileManifest($sourceRoot, $basePath, $sourceType, $history, $context);
                $this->installFiles($sourceRoot, $basePath);
                FileManifest::prune($basePath, $obsoleteFiles);
                $this->clearCompiledTemplateCache($context->storagePath);
                $this->dropStaleCompiledCode();

                // The migration does NOT run here, and that is the whole
                // point of this line.
                //
                // installFiles() has just replaced every file on disk
                // while this process keeps running. Its own classes are
                // the OLD ones, already loaded; anything it has not
                // loaded yet is autoloaded from the NEW files. Migrating
                // from here therefore means running the previous
                // version's MigrationRunner against the next version's
                // MigrationResult and MigrationProgress — and removing so
                // much as a constructor parameter from either of those is
                // then enough to make the update throw, roll back, and
                // roll back identically on every retry, because the retry
                // runs the same old code. That is not hypothetical: it is
                // six consecutive rollbacks on scoutmagic.be over
                // `Unknown named parameter $backupCreated`, and it would
                // have been six more over `array_push(): Argument #1 must
                // be of type array, null given` if the queue fields had
                // simply been dropped.
                //
                // So the migration is handed to a different process. The
                // resume task below re-enters this handler on a later
                // scheduler pass, where every class is loaded from the
                // new files and no mixture is possible.
                // SchedulerRunner::processOverdue() claims its task list
                // once, at the start of a pass, so a task created during
                // a pass is never run by that same pass — the different
                // process is guaranteed, not hoped for.
                $updateHistoryRepository->setStatus($historyId, 'migrating');
                $this->scheduleMigrationResume($context, $historyId, $downloadUrl, $sourceType);

                // ...and picked up by the next cron pass, which a real
                // crontab makes at most a minute away. This used to fire a
                // self-directed HTTP hop (Scheduler\SchedulerKick) so the
                // migration would not wait for a visitor, because an
                // installation without a crontab had no other engine.
                // A crontab is now a requirement, verified before a first
                // install can even complete (Scheduler\CronHealth,
                // Http\Controller\SetupController::save()), so the wait is
                // bounded by the cron period instead of by traffic and the
                // hop is one moving part fewer on the path that has broken
                // production most often.
                return;
            } catch (\Core\Maintenance\UpdateRefusedException $refused) {
                // Refused before anything was replaced: no rollback, which
                // would restore the database to before the security line
                // was journaled and erase it (issue #1261). The workspace
                // and the lock are released by the finally below.
                //
                // The sentence is the one the refusal was written with, kept
                // through the same two gates as every other failure of this
                // handler (issue #1752): only a sentence of ours survives,
                // and an address or a token that one ever quoted is taken
                // out before the row and the notification keep it.
                $refusal = JournalTextRedaction::redact(
                    UserFacingMessage::from(
                        $refused,
                        'La mise à jour a été refusée avant que le moindre fichier ne soit remplacé.'
                    ),
                    UpdateHistoryRepository::ERROR_MESSAGE_MAX
                );
                $updateHistoryRepository->markFailed($historyId, $refusal);
                self::recordIntegrityRefusal($history, $context);
                $this->announce(
                    $context,
                    $history,
                    'core.update_failed',
                    'Échec de la mise à jour',
                    $refusal
                );
            } catch (\Throwable $installError) {
                $this->rollbackToSafetyBackup(
                    $historyId,
                    $history,
                    $context,
                    $updateHistoryRepository,
                    $backupService,
                    (string) $dbDumpPath,
                    (string) $filesZipPath,
                    $safetyPassword,
                    $installError,
                    // The copy was taken by this very pass, and nothing has
                    // run since: the queue it brings back is today's. See
                    // rollbackToSafetyBackup().
                    null
                );
            }
        } catch (\Throwable $e) {
            // The safety backup itself failed — nothing was changed yet, so
            // there is nothing to roll back. The export it wrote is deleted
            // while no row references it (issue #1504); once one does, a
            // rollback may still need it and the retention owns it.
            if (!$dumpReferenced) {
                UnreferencedDump::remove($dbDumpPath);
            }
            //
            // update_history.error_message is written here and rendered much
            // later as a title="" tooltip on Configuration > Maintenance, so
            // it goes through the gate: \Throwable is caught, and a
            // ZipArchive/PDO/filesystem message must not reach that page.
            // The journal entry immediately below keeps the real text.
            $updateHistoryRepository->markFailed(
                $historyId,
                UserFacingMessage::from(
                    $e,
                    'La sauvegarde de sécurité préalable a échoué — aucune modification n\'a été effectuée. '
                    . 'Vérifiez l\'espace disque et les droits d\'écriture sur storage/, puis relancez la mise à jour.'
                )
            );
            $context->journal->log(
                'core',
                'update_failed',
                'error',
                'Échec de la sauvegarde de sécurité préalable à la mise à jour',
                ['error' => $e->getMessage()],
                $history->requestedBy
            );

            $this->announce(
                $context,
                $history,
                'core.update_failed',
                'Échec de la mise à jour',
                'La sauvegarde de sécurité préalable a échoué — aucune modification n\'a été effectuée.'
            );
        } finally {
            $this->removeDirectory($tempDir);
            // Released here and not at the end of the whole update: an
            // out-of-budget migration returns from handle() with the status
            // still 'migrating' and resumes in a LATER invocation, which
            // re-enters through resumeMigration() and replaces no files at
            // all. Holding the lock across that gap would mean holding it
            // across a connection that has already gone away.
            InstallLock::release($pdo);
        }
    }

    /**
     * Re-entry point for an update whose migration step didn't finish
     * within MigrationRunner's time budget on a previous attempt.
     * backing_up/downloading/installing are NOT repeated — only the
     * migration itself is retried, which resumes automatically from
     * exactly where it left off (MigrationRunner persists its own
     * progress, keyed by the schema files, independent of this handler).
     */
    private function resumeMigration(
        int $historyId,
        UpdateHistory $history,
        string $downloadUrl,
        string $sourceType,
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository,
        BackupRepository $backupRepository,
        FileRepository $fileRepository,
        int $runningTaskId
    ): void {
        $basePath = dirname($context->storagePath);
        $pdo = $context->connection->getPdo();
        $backupService = new BackupService(
            $context->connection,
            $context->storagePath,
            $basePath,
            new DiskBudget($context->storagePath, $context->settings),
            DeclaredStorageDirectories::fromDatabase(
                $context->connection->getPdo(),
                $context->encryption,
                $context->storagePath
            )
        );

        // This invocation changes no status — a resumed migration re-enters
        // and leaves on 'migrating' — so without this the whole migration,
        // however many slices it takes, would read as silence to the
        // abandoned-update watchdog. See UpdateHistoryRepository::isStale().
        $updateHistoryRepository->touch($historyId);

        try {
            $migrationRunner = new MigrationRunner(
                $context->connection,
                new SchemaIntrospector($pdo),
                new SchemaComparator(),
                new SqlParser(),
                // The journal this task already writes to: a guarded drop
                // that waits (`schema_drop_deferred`) or that runs
                // (`schema_drop_executed`) is recorded whichever pass meets
                // it first. The schema hash is cached once the migration
                // converges, so no later pass could write the line (#1862).
                journal: $context->journal
            );
            $migrationResult = $migrationRunner->migrate(SchemaFiles::all($basePath));

            if (!$migrationResult->complete) {
                $updateHistoryRepository->touch($historyId);
                $this->scheduleMigrationResume($context, $historyId, $downloadUrl, $sourceType);
                return;
            }

            $this->refuseUnconvergedMigration($migrationResult);

            $this->finishInstall(
                $historyId,
                $history,
                $context,
                $updateHistoryRepository,
                $backupRepository,
                $fileRepository
            );
        } catch (\Throwable $migrationError) {
            // Unlike the initial attempt, this invocation never created its
            // own backup — reconstruct the safety backup's file paths from
            // update_history.backup_id (set on the original attempt) so the
            // same rollback path applies here too.
            $backup = $history->backupId !== null ? $backupRepository->findById($history->backupId) : null;
            $dbDumpFile = $backup !== null && $backup->dbDumpFileId !== null
                ? $fileRepository->findById($backup->dbDumpFileId)
                : null;
            $filesZipFile = $backup !== null && $backup->fileId !== null
                ? $fileRepository->findById($backup->fileId)
                : null;

            if ($dbDumpFile === null || $filesZipFile === null) {
                $updateHistoryRepository->markFailed(
                    $historyId,
                    'Échec de la migration, et la sauvegarde de sécurité est introuvable pour une restauration '
                    . 'automatique. ' . UserFacingMessage::from(
                        $migrationError,
                        'Consultez le journal des événements pour le détail — une intervention manuelle est nécessaire.'
                    )
                );
                $context->journal->log(
                    'core',
                    'update_failed',
                    'error',
                    'Échec de la migration lors de la reprise d\'une mise à jour, sans sauvegarde disponible pour '
                        . 'restauration',
                    [
                        'version_from' => $history->versionFrom,
                        'version_to' => $history->versionTo,
                        'error' => $migrationError->getMessage()
                    ],
                    $history->requestedBy
                );
                $this->announce(
                    $context,
                    $history,
                    'core.update_failed',
                    'Échec critique de la mise à jour',
                    'La migration a échoué et aucune sauvegarde de sécurité n\'a pu être restaurée automatiquement. '
                        . 'Une intervention manuelle est nécessaire.'
                );
                return;
            }

            $this->rollbackToSafetyBackup(
                $historyId,
                $history,
                $context,
                $updateHistoryRepository,
                $backupService,
                $context->storagePath . '/' . $dbDumpFile->relativePath,
                $context->storagePath . '/' . $filesZipFile->relativePath,
                // Kept under the safety copy's row since IT-03b; null for a
                // copy taken before, which was written in clear.
                BackupPasswords::forStorage($context->storagePath)->passwordFor($backup->id),
                $migrationError,
                $runningTaskId
            );
        }
    }

    /**
     * Reschedules this same task so a migration left incomplete by the time
     * budget gets another turn shortly — update_history.status is left at
     * 'migrating' (already set by the caller), which is exactly the state
     * the top-level guard in handle() checks to route back into
     * resumeMigration() next time.
     */
    /**
     * An abandoned migration is a failed update, not a degraded one.
     *
     * MigrationRunner gives up after several identically failing passes
     * and caches the schema hash anyway, because a site held on the
     * progress page forever is worse than a schema missing a column. That
     * trade-off is right for a visitor arriving on a site nobody is
     * updating; it is wrong here, where a safety backup exists and
     * rolling back to it is both possible and correct. `complete` alone
     * cannot tell the two apart, which is why MigrationResult carries
     * `converged` — throwing here hands the case to the caller's existing
     * rollback path (status `rolled_back`, not `failed`).
     */
    private function refuseUnconvergedMigration(\Core\Database\MigrationResult $result): void
    {
        if ($result->converged) {
            return;
        }

        throw new \RuntimeException(
            'Schema migration was abandoned without converging: '
            . 'the same statements failed on every attempt.'
        );
    }

    /**
     * How long to wait between two probes of an artifact CI has not
     * finished publishing. Long enough that a three-minute build costs two
     * or three cheap HEAD requests rather than a busy loop, short enough
     * that a development install still lands within a minute or two of the
     * build finishing.
     */
    private const ARTIFACT_RETRY_DELAY_SECONDS = 90;

    /**
     * Whether the install may proceed, given that its artifact might not
     * exist yet.
     *
     * The development channel schedules its install from the push webhook,
     * which fires the instant the commit lands — while
     * .github/workflows/dev-build.yml still has one to three minutes of
     * dependency resolution, zipping and uploading ahead of it. So the
     * download URL Core\Maintenance\GitHubWebhookService computed is a
     * promise about the near future, and `wait_for_artifact_until` (a unix
     * timestamp in the payload) is how long that promise is good for.
     *
     * - Artifact there → true, install normally.
     * - Not there, deadline not reached → reschedule THIS task, unchanged
     *   (same payload, same reference), for a minute and a half later and
     *   return false. update_history stays 'pending', which is safe:
     *   Maintenance\AbandonedInstallSweeper closes a pending row only when
     *   NO queued scheduled action points at it, and the one just created
     *   does. 'pending' also keeps Maintenance\MaintenanceGate from
     *   holding visitors behind an install that has not touched a file.
     * - Not there, deadline passed → markFailed. Never a fallback to
     *   GitHub's zipball of the commit: that archive has no vendor/, and
     *   installing it is precisely the silent dependency drift this
     *   channel was rebuilt to remove. An artifact that never appeared is
     *   a broken build, and a broken build must be visible.
     *
     * A probe that fails for any other reason — rate limit, TLS hiccup,
     * refused connection, 5xx — counts as "not there yet", not as fatal:
     * the deadline is the only thing that ends the wait.
     *
     * @param array<string, mixed> $payload
     */
    private function waitForArtifact(
        array $payload,
        int $historyId,
        UpdateHistory $history,
        string $downloadUrl,
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository
    ): bool {
        $deadline = (int) ($payload['wait_for_artifact_until'] ?? 0);
        if ($deadline <= 0) {
            // No deadline in the payload: a stable release install, or a
            // task queued before this field existed. Its artifact was
            // published before the install was ever scheduled.
            return true;
        }

        $status = $this->probeArtifactStatus($downloadUrl);

        // **Re-read before acting, not before probing** (issue #689). A push
        // that lands while the HEAD above is in flight marks this history row
        // « Ignorée » without being able to cancel this already-claimed
        // scheduled row — so this row is the only place the news arrives, and
        // it has to be read as late as possible. Read before the probe, the
        // blind window would be the probe itself, which is exactly the window
        // that let an older commit install after a newer one.
        //
        // It does NOT close the window on its own, and the comment here used
        // to say it did (raised in review): between this read and the first
        // history write come the install lock,
        // markOtherInProgressAsFailed() and an uncached disk-usage walk. The
        // guarded claim at that write is what closes it; this read is what
        // stops a retry being queued, which the claim never sees.
        //
        // Only « skipped » stands us down, and only that: it is the marker a
        // newer push writes (issue #622), and reacting to any other status
        // would silence flows nobody asked about.
        if ($this->standsDownBecauseSuperseded($historyId, $history, $status, $context, $updateHistoryRepository)) {
            return false;
        }

        if ($status !== null && $status >= 200 && $status < 300) {
            return true;
        }

        if (time() < $deadline) {
            $this->rescheduleWhileTheArtifactIsMissing($payload, $historyId, $history, $status, $context);

            return false;
        }

        $this->failBecauseTheArtifactIsNotReady(
            $historyId,
            $history,
            $downloadUrl,
            $status,
            $context,
            $updateHistoryRepository
        );

        return false;
    }

    /**
     * Whether a newer push has marked this install « Ignorée » while it was
     * waiting or downloading, in which case it stands down: no retry, no
     * failure written over the marker, nobody told. The read is made as late
     * as the caller can make it (see waitForArtifact()); the guarded claim
     * for the backup is what closes the remaining window.
     */
    private function standsDownBecauseSuperseded(
        int $historyId,
        UpdateHistory $history,
        ?int $status,
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository
    ): bool {
        $current = $updateHistoryRepository->findById($historyId);
        if ($current !== null && $current->status === 'skipped') {
            $context->journal->log(
                'core',
                'update_superseded_while_waiting',
                'info',
                'Installation remplacée par un push plus récent pendant l\'attente de l\'archive — abandonnée',
                [
                    'history_id' => $historyId,
                    'version_to' => $history->versionTo,
                    'http_status' => $status,
                ],
                $history->requestedBy
            );

            return true;
        }

        return false;
    }

    /**
     * Puts this install back in the queue for a minute and a half later,
     * unchanged (same payload, same reference), because its archive is not
     * downloadable yet. Shared by the existence probe and by the download
     * itself (issue #1884): both can meet the 404 of an archive that is on
     * its way.
     *
     * @param array<string, mixed> $payload
     */
    private function rescheduleWhileTheArtifactIsMissing(
        array $payload,
        int $historyId,
        UpdateHistory $history,
        ?int $status,
        TaskContext $context
    ): void {
        $schedulerService = new SchedulerService(new SchedulerRepository($context->connection->getPdo()));
        $schedulerService->scheduleAfter(
            'core',
            'install_update',
            self::ARTIFACT_RETRY_DELAY_SECONDS,
            $payload,
            isset($payload['reference']) ? (string) $payload['reference'] : null
        );
        $context->journal->log(
            'core',
            'update_artifact_pending',
            'info',
            'Artefact de mise à jour pas encore publié — nouvelle tentative planifiée',
            [
                'history_id' => $historyId,
                'version_to' => $history->versionTo,
                'http_status' => $status,
                'retry_in_seconds' => self::ARTIFACT_RETRY_DELAY_SECONDS,
            ],
            $history->requestedBy
        );
    }

    /**
     * Ends an install whose archive was still missing when the wait ran out:
     * the row failed, the journal and the accounts told, nothing modified.
     */
    private function failBecauseTheArtifactIsNotReady(
        int $historyId,
        UpdateHistory $history,
        string $downloadUrl,
        ?int $status,
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository
    ): void {
        // Says what was observed and NOTHING about why (issue #683). The
        // previous wording accused the build — « relancez la construction,
        // puis réessayez » — on the strength of a missing file alone. In the
        // two cases that were measured the build had succeeded and the
        // archive arrived minutes later: the site had stopped waiting first,
        // because GitHub's runner queue was full. Advice that is wrong in
        // the common case is worse than no advice, so the sentence now names
        // the likely cause, states that nothing was touched, and says what
        // happens next without asking for anything. The archive and
        // prerelease names stay: they are what somebody checks by hand.
        $updateHistoryRepository->markFailed(
            $historyId,
            'L\'archive de cette mise à jour n\'était pas prête à temps : l\'intégration continue devait déposer '
            . '« '
            . basename($downloadUrl)
            . ' » sur la préversion « '
            . \Core\Maintenance\GitHubWebhookService::DEV_BUILD_TAG
            . ' » du dépôt, et elle était toujours absente à la fin du délai d\'attente. Le plus souvent, la file '
            . 'd\'attente de GitHub Actions était pleine et la construction a abouti un peu plus tard. Rien n\'a '
            . 'été modifié, et le prochain envoi de code installera la version la plus récente.'
        );
        // `error`, not `warning` (#1450 review): nothing was touched, but
        // nothing retries either — no task is queued past the deadline, and
        // this version is installed only if somebody pushes again. A build
        // whose archive never appeared must be found by a filter on
        // « Erreur ».
        $context->journal->log(
            'core',
            'update_failed',
            'error',
            'Artefact de mise à jour pas publié avant la fin du délai — installation abandonnée',
            [
                'history_id' => $historyId,
                'version_to' => $history->versionTo,
                'download_url' => $downloadUrl,
                'http_status' => $status,
            ],
            $history->requestedBy
        );
        $this->announce(
            $context,
            $history,
            'core.update_failed',
            'Échec de la mise à jour',
            'L\'archive de la mise à jour n\'était pas prête à temps, le plus souvent parce que la file d\'attente '
            . 'de GitHub Actions était pleine. Rien n\'a été modifié, et le prochain envoi de code installera la '
            . 'version la plus récente.'
        );
    }

    /**
     * Downloads the archive to $artifactPath before the lock-protected part
     * of the install goes on to the safety backup (issue #1884).
     *
     * @param array<string, mixed> $payload
     * @return bool whether the install may go on to the backup
     */
    private function fetchArtifactBeforeTheBackup(
        array $payload,
        int $historyId,
        UpdateHistory $history,
        string $downloadUrl,
        string $artifactPath,
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository
    ): bool {
        try {
            $directory = dirname($artifactPath);
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new UpdateException('Impossible de créer le dossier temporaire de mise à jour.');
            }
            $this->download($downloadUrl, $artifactPath, $context, $history->versionTo);
            $this->assertMatchesItsPublishedDigest($downloadUrl, $artifactPath, $history, $context);

            return true;
        } catch (\Core\Maintenance\UpdateRefusedException $refused) {
            // A newer push can have superseded this install while it was
            // downloading: its « Ignorée » stays, and nobody is told.
            if ($this->standsDownBecauseSuperseded($historyId, $history, null, $context, $updateHistoryRepository)) {
                return false;
            }
            $this->refuseBeforeTheBackup($refused, $historyId, $history, $context, $updateHistoryRepository);

            return false;
        } catch (\Core\Maintenance\ArtifactNotAvailableException $notThere) {
            // The row stays « pending » while the archive is fetched, so a
            // newer push can have superseded this install in the meantime.
            if ($this->standsDownBecauseSuperseded($historyId, $history, 404, $context, $updateHistoryRepository)) {
                return false;
            }

            // Only a development install carries a deadline: its archive is
            // promised for later. A release asset was published before the
            // install was ever scheduled, so for it a 404 is the answer.
            $deadline = (int) ($payload['wait_for_artifact_until'] ?? 0);
            if ($deadline > 0) {
                if (time() < $deadline) {
                    $this->rescheduleWhileTheArtifactIsMissing($payload, $historyId, $history, 404, $context);
                } else {
                    $this->failBecauseTheArtifactIsNotReady(
                        $historyId,
                        $history,
                        $downloadUrl,
                        404,
                        $context,
                        $updateHistoryRepository
                    );
                }

                return false;
            }

            $this->failBeforeTheBackup($notThere, $historyId, $history, $context, $updateHistoryRepository);

            return false;
        } catch (\Throwable $error) {
            if ($this->standsDownBecauseSuperseded($historyId, $history, null, $context, $updateHistoryRepository)) {
                return false;
            }

            $this->failBeforeTheBackup($error, $historyId, $history, $context, $updateHistoryRepository);

            return false;
        }
    }

    /**
     * The downloaded archive against the SHA-256 GitHub publishes for it
     * (issue #2044). The manifest travels in the archive it describes, so
     * whoever replaces the archive replaces the manifest: this digest is
     * read from the API instead, for the release and asset the address
     * names — an address already bound to the configured repository. An
     * archive with no published digest (GitHub's zipball, an asset GitHub
     * never hashed) is not installed either, but fails as an ordinary
     * error: having nothing to compare with says nothing of a substitution.
     *
     * A release or asset GitHub no longer lists is not a refusal: it is
     * the 404 the download itself can meet, and goes the same way (a
     * development install waits for its archive, then gives up).
     *
     * @throws \Core\Maintenance\UpdateRefusedException on a different digest
     * @throws UpdateException when no digest is published, or the API cannot be read
     * @throws \Core\Maintenance\ArtifactNotAvailableException when the release or asset is no longer listed
     */
    private function assertMatchesItsPublishedDigest(
        string $downloadUrl,
        string $artifactPath,
        UpdateHistory $history,
        TaskContext $context
    ): void {
        $expected = $this->publishedDigest($downloadUrl, $artifactPath, $context);
        if ($expected === null) {
            // Nothing to compare with is not evidence of a substitution: a
            // release whose asset upload failed falls back to the zipball,
            // which GitHub never hashes. Still not installed, but an
            // ordinary failure, with no security line and no attention
            // point telling the operator the archive was replaced.
            throw new UpdateException(
                'GitHub ne publie aucune empreinte pour l\'archive de cette version, qui ne peut donc pas être '
                . 'vérifiée : aucune mise à jour n\'a été installée.'
            );
        }
        $actual = @hash_file('sha256', $artifactPath);
        if ($actual !== false && hash_equals($expected, $actual)) {
            return;
        }

        $context->journal->log(
            'core',
            'update_failed',
            'security',
            'Installation de mise à jour refusée : l\'archive ne correspond pas à l\'empreinte publiée par GitHub',
            [
                'history_id' => $history->id,
                'version_to' => $history->versionTo,
                'expected' => $expected,
                'actual' => $actual === false ? null : $actual,
            ],
            $history->requestedBy
        );

        throw new \Core\Maintenance\UpdateRefusedException(
            'L\'archive téléchargée ne correspond pas à l\'empreinte que GitHub publie pour cette version : '
            . 'aucune mise à jour n\'a été installée.'
        );
    }

    /**
     * The digest GitHub publishes for the asset a download address names,
     * `https://github.com/{owner}/{repo}/releases/download/{tag}/{asset}`;
     * null for any other address. A seam for the tests, which is why it is
     * told where the archive was written: a test stands in for GitHub by
     * publishing that file's digest, or another one.
     *
     * @throws UpdateException when the API cannot be read
     */
    protected function publishedDigest(string $downloadUrl, string $artifactPath, TaskContext $context): ?string
    {
        // Trimmed as every other reader of these two settings trims them
        // (GitHubUrlValidator, GitHubWebhookService): a pasted trailing
        // space must not turn every install into a refused one.
        $owner = trim((string) ($context->settings->get('update_github_owner') ?: ''));
        $repo = trim((string) ($context->settings->get('update_github_repo') ?: ''));
        $pattern = '#^https://github\.com/' . preg_quote($owner, '#') . '/' . preg_quote($repo, '#')
            . '/releases/download/([^/?\#]+)/([^/?\#]+)$#i';
        if ($owner === '' || $repo === '' || preg_match($pattern, $downloadUrl, $m) !== 1) {
            return null;
        }

        $client = new \Core\Maintenance\GitHubReleaseClient($owner, $repo, $this->httpClient());

        return $client->publishedAssetDigest(rawurldecode($m[1]), rawurldecode($m[2]));
    }

    /**
     * A refusal of the archive before the backup: nothing was replaced, no
     * backup exists. The security line is already journaled; the row
     * fails, the accounts are told, and the maintenance page keeps an
     * attention point until an install succeeds.
     */
    private function refuseBeforeTheBackup(
        \Core\Maintenance\UpdateRefusedException $refused,
        int $historyId,
        UpdateHistory $history,
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository
    ): void {
        $refusal = JournalTextRedaction::redact(
            UserFacingMessage::from($refused, 'La mise à jour a été refusée avant toute modification.'),
            UpdateHistoryRepository::ERROR_MESSAGE_MAX
        );
        $updateHistoryRepository->markFailed($historyId, $refusal);
        self::recordIntegrityRefusal($history, $context);
        $this->announce($context, $history, 'core.update_failed', 'Échec de la mise à jour', $refusal);
    }

    /**
     * The stored fact Core\Maintenance\MaintenanceAttentionProvider turns
     * into an attention point: the version refused, and when. Cleared by
     * the next install that succeeds.
     */
    private static function recordIntegrityRefusal(UpdateHistory $history, TaskContext $context): void
    {
        $fact = (string) json_encode([
            'version' => $history->versionTo,
            'at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        self::writeIntegrityFact($context, $fact);
    }

    /**
     * Bookkeeping, never a reason for an install or a refusal to end any
     * other way: a database without the setting declared (an older one,
     * a test's) leaves the attention point unshown, and the journal line
     * the refusal already wrote stays the record.
     */
    private static function writeIntegrityFact(TaskContext $context, string $value): void
    {
        try {
            $context->settings->setInternal(self::INTEGRITY_REFUSAL_SETTING, $value);
        } catch (\Core\Config\SettingException) {
            // See above.
        }
    }

    /**
     * The archive could not be fetched for a reason that waiting does not
     * cure. Nothing was replaced and no backup exists, so — unlike a failure
     * after the backup — there is nothing to roll back: the row fails and the
     * accounts are told, and that is all.
     */
    private function failBeforeTheBackup(
        \Throwable $error,
        int $historyId,
        UpdateHistory $history,
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository
    ): void {
        $message = JournalTextRedaction::redact(
            UserFacingMessage::from(
                $error,
                'Le téléchargement de la mise à jour a échoué — aucune modification n\'a été effectuée.'
            ),
            UpdateHistoryRepository::ERROR_MESSAGE_MAX
        );
        $updateHistoryRepository->markFailed($historyId, $message);
        $context->journal->log(
            'core',
            'update_failed',
            'error',
            'Échec du téléchargement de la mise à jour, avant toute sauvegarde ou modification',
            [
                'history_id' => $historyId,
                'version_to' => $history->versionTo,
                'error' => $message,
            ],
            $history->requestedBy
        );
        $this->announce(
            $context,
            $history,
            'core.update_failed',
            'Échec de la mise à jour',
            $message
        );
    }

    /**
     * The HTTP status the artifact URL answers, or null when no response
     * could be obtained at all (refused connection, a redirect off the
     * GitHub allowlist, too many hops).
     *
     * A HEAD through the same allowlisted redirect walk the real download
     * uses — deliberately the SAME code (fetchFollowingAllowlistedRedirects()),
     * not a second copy: the per-hop host check is the security-sensitive
     * part of this class, and a probe with its own slightly different
     * version of it is how that kind of check comes apart.
     *
     * `protected` rather than `private` purely so a test can substitute an
     * answer for it; nothing else overrides it.
     */
    protected function probeArtifactStatus(string $url): ?int
    {
        [$status] = $this->fetchFollowingAllowlistedRedirects($url, 'HEAD');

        return $status;
    }

    /**
     * The guarded « pending → backing_up » claim, as one overridable call.
     *
     * `protected` for the same reason {@see probeArtifactStatus()} is, and it
     * buys the same thing: the branch this guards only runs when a newer push
     * lands in the seconds between the artifact wait and this write — the lock,
     * markOtherInProgressAsFailed() and a disk walk — and no test can place a
     * push there from outside. A test overrides this to supply the timing, and
     * still lets the real SQL decide, so what it proves is the production
     * guard rather than a stub of it.
     */
    protected function claimForBackup(UpdateHistoryRepository $updateHistory, int $historyId): bool
    {
        return $updateHistory->claimPendingForBackup($historyId);
    }

    private function scheduleMigrationResume(
        TaskContext $context,
        int $historyId,
        string $downloadUrl,
        string $sourceType
    ): void
    {
        $schedulerService = new SchedulerService(new SchedulerRepository($context->connection->getPdo()));
        $schedulerService->scheduleAfter('core', 'install_update', 0, [
            'history_id' => $historyId,
            'download_url' => $downloadUrl,
            'source_type' => $sourceType,
        ]);
    }

    /**
     * The tail shared by a fully-completed initial attempt and a
     * fully-completed resumed attempt: VERSION write, completion bookkeeping,
     * backup purge, notification.
     */
    private function finishInstall(
        int $historyId,
        UpdateHistory $history,
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository,
        BackupRepository $backupRepository,
        FileRepository $fileRepository
    ): void {
        $basePath = dirname($context->storagePath);
        VersionFile::write($basePath, $history->versionTo);
        $context->settings->setInternal('site_version', $history->versionTo);
        self::writeIntegrityFact($context, '');
        $this->refreshRootHtaccess($basePath, $context, $history);
        $this->removeLeftoverDatabaseDump($basePath, $context);

        $updateHistoryRepository->markCompleted($historyId);
        $context->journal->log(
            'core',
            'update_installed',
            'info',
            'Mise à jour installée',
            ['version_from' => $history->versionFrom, 'version_to' => $history->versionTo],
            $history->requestedBy
        );

        (new \Core\Maintenance\BackupRetention(
            $backupRepository,
            $fileRepository,
            $context->storagePath,
            $context->settings,
            \Core\Maintenance\BackupSafetyNet::forPdo($context->connection->getPdo())
        ))->purgeAfterCreating('auto_update');

        $this->announce(
            $context,
            $history,
            'core.update_installed',
            'Mise à jour terminée',
            "La mise à jour vers la version {$history->versionTo} est terminée."
        );

        $this->catchUpDevBranch($context, $history, $updateHistoryRepository);
    }

    /**
     * After a development build, installs whatever the branch gained while
     * this install ran (issue #1873). A push arriving during an install is
     * ignored (`update_in_progress`) and nothing else came back for it: the
     * branch's last push of the day used to stay uninstalled until the next
     * one. One read of the head, once, here — the install it may queue is an
     * ordinary push install, so it supersedes and dedupes like one.
     *
     * Only on success (a failed install catching up would retry itself in a
     * loop) and never able to fail the install it follows: the files are in
     * place and the row is completed by the time this runs.
     */
    private function catchUpDevBranch(
        TaskContext $context,
        UpdateHistory $history,
        UpdateHistoryRepository $updateHistoryRepository
    ): void {
        if (!VersionFile::isDevBuild($history->versionTo)) {
            return;
        }

        // The service journals what it decided; nothing to add here.
        try {
            $this->newWebhookService($context, $updateHistoryRepository)->catchUpDevBranch();
        } catch (\Throwable $e) {
            // Reporting the failure must not fail the install either: a
            // journal that cannot be written would otherwise carry this out
            // of finishInstall() and into the rollback path (#1877 review).
            try {
                $context->journal->log(
                    'core',
                    'auto_update_skipped',
                    'warning',
                    'Rattrapage de la branche de développement impossible après la mise à jour',
                    ['version_to' => $history->versionTo, 'error' => $e::class]
                );
            } catch (\Throwable) {
            }
        }
    }

    /**
     * The webhook service the catch-up asks — a seam so tests can hand it a
     * fake GitHub client.
     */
    protected function newWebhookService(
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository
    ): GitHubWebhookService {
        return new GitHubWebhookService(
            $context->settings,
            new SchedulerService(new SchedulerRepository($context->connection->getPdo())),
            $updateHistoryRepository,
            $context->journal,
            dirname($context->storagePath)
        );
    }

    /**
     * The database export an earlier restore extracted at the root of the
     * site (issue #2139), removed once — here, where the new code runs — and
     * journalled when there was one.
     */
    private function removeLeftoverDatabaseDump(string $basePath, TaskContext $context): void
    {
        if (\Core\Maintenance\LeftoverDatabaseDump::remove($basePath)) {
            $context->journal->log(
                'core',
                'leftover_database_dump_removed',
                'security',
                'La copie de la base de données laissée à la racine du site par une restauration a été supprimée',
                [],
                null
            );
        }
    }

    /**
     * Gives a layout-B site's root `.htaccess` the rules the new release
     * needs (issue #1271). Runs here, in the resumed pass, because that is
     * where the NEW code is loaded: the pass that replaced the files still
     * runs the previous release's classes, which do not know the rules.
     *
     * Never fails an update that is otherwise done: the files are installed
     * and the schema migrated, and a site that cannot have its `.htaccess`
     * edited is told so in the journal instead, with what to do.
     */
    private function refreshRootHtaccess(string $basePath, TaskContext $context, UpdateHistory $history): void
    {
        try {
            $outcome = \Core\Maintenance\RootHtaccessUpgrader::upgrade($basePath);
        } catch (\Throwable $e) {
            $outcome = \Core\Maintenance\RootHtaccessUpgrader::UNWRITABLE;
        }

        $level = 'warning';
        $message = match ($outcome) {
            \Core\Maintenance\RootHtaccessUpgrader::UPGRADED
                => 'Le fichier .htaccess de la racine du site a été mis à jour : les fichiers du projet '
                    . '(VERSION, composer.lock, documentation…), le journal d\'erreurs PHP et les fichiers '
                    . 'sensibles (journaux, clés, sauvegardes) y sont désormais refusés, pour autant que '
                    . 'le serveur web applique ce fichier — le contrôle quotidien '
                    . '« Règles du serveur web » le vérifie',
            \Core\Maintenance\RootHtaccessUpgrader::UNRECOGNISED
                => 'Le fichier .htaccess de la racine du site n\'a pas la forme attendue : il n\'a pas été modifié. '
                    . 'VERSION, composer.lock, la documentation et le journal d\'erreurs PHP peuvent y rester '
                    . 'téléchargeables par le serveur web ; '
                    . 'reportez-vous au guide d\'installation (type « arborescence unique »)',
            \Core\Maintenance\RootHtaccessUpgrader::UNWRITABLE
                => 'Le fichier .htaccess de la racine du site n\'a pas pu être mis à jour (droits d\'écriture) : '
                    . 'VERSION, composer.lock, la documentation et le journal d\'erreurs PHP peuvent y rester '
                    . 'téléchargeables par le serveur web ; '
                    . 'reportez-vous au guide d\'installation (type « arborescence unique »)',
            default => null,
        };
        if ($message === null) {
            return;
        }
        if ($outcome === \Core\Maintenance\RootHtaccessUpgrader::UPGRADED) {
            $level = 'info';
        }

        $context->journal->log(
            'core',
            'update_htaccess_' . $outcome,
            $level,
            $message,
            ['version_to' => $history->versionTo],
            $history->requestedBy
        );
    }

    /**
     * Tells somebody the update is over, one way or the other.
     *
     * Two audiences, never both at once — an install has exactly one
     * origin, and telling the same superadmin twice about one install is
     * worse than telling them once:
     *
     * - A **requested** install (manual "Installer maintenant",
     *   update_history.requested_by set) notifies its requester and only
     *   them, unchanged: they are watching /config/maintenance/mise-a-jour poll and
     *   this is the answer to a question they just asked, so it goes out
     *   through notify() — immediate, no preference to consult, no way to
     *   miss it.
     * - An **automatic** install (webhook release, dev-branch push, or the
     *   daily stable check — Core\Maintenance\GitHubWebhookService,
     *   requested_by null) has no requester to answer, which is exactly
     *   why it used to notify nobody at all: several dev builds could
     *   install overnight and leave nothing behind but journal entries.
     *   It now announces itself as a declared type to everyone who wants
     *   it (NotificationService::recipientsForType()) — on by default for
     *   superadmins, available and off by default for admins, per the
     *   type's `default_on_role_min` (Core\Notification\
     *   NotificationRegistry).
     *
     * Both notification paths are best-effort by construction
     * ($context->notifications is null when VAPID keys aren't provisioned)
     * and neither may take an install down after the fact: the update is
     * already installed and its outcome already journaled by the time this
     * runs, so a notification failure is caught and dropped rather than
     * left to surface as a failed scheduled task.
     */
    private function announce(
        TaskContext $context,
        UpdateHistory $history,
        string $typeId,
        string $title,
        string $body
    ): void {
        try {
            if ($history->requestedBy !== null) {
                $context->notifications?->notify(
                    $history->requestedBy,
                    $title,
                    $body,
                    '/config/maintenance/mise-a-jour'
                );
                return;
            }

            $notifications = $context->notifications;
            if ($notifications === null) {
                return;
            }

            $recipients = $notifications->recipientsForType($typeId);
            if ($recipients === []) {
                return;
            }

            $notifications->dispatch($typeId, $recipients, [
                'title' => $title,
                'body' => $body,
                'url' => '/config/maintenance/mise-a-jour',
            ]);
        } catch (\Throwable $e) {
            $context->journal->log(
                'core',
                'update_notification_failed',
                'error',
                'La notification de fin de mise à jour n\'a pas pu être envoyée',
                ['type_id' => $typeId, 'error' => $e->getMessage()],
                $history->requestedBy
            );
        }
    }

    /**
     * The service that writes this update's safety backup.
     *
     * A seam, and only so a test can hand the handler a service that writes
     * real files into a temporary directory and fails on demand (issue
     * #1504): the real one needs mysqldump and a server, and the rule it
     * has to prove — the export is deleted when the archive fails — is
     * about what the handler does with the files, not about how they are
     * produced.
     */
    protected function newBackupService(TaskContext $context): BackupServiceInterface
    {
        return new BackupService(
            $context->connection,
            $context->storagePath,
            dirname($context->storagePath),
            new DiskBudget($context->storagePath, $context->settings),
            DeclaredStorageDirectories::fromDatabase(
                $context->connection->getPdo(),
                $context->encryption,
                $context->storagePath
            )
        );
    }

    /**
     * Restores the safety backup taken before this update attempt and
     * records the outcome — shared by the initial attempt's catch block
     * (which already holds $dbDumpPath/$filesZipPath locally) and
     * resumeMigration()'s catch block (which reconstructs them from
     * update_history.backup_id first).
     *
     * **The queue is reset only when rolling back a resumed migration**
     * ($resumedTaskId set: this task's own scheduled_actions row, or 0 when
     * unknown), see resetTasksAfterRollback(). There, the copy was taken by
     * an earlier pass whose other tasks have run since. On the initial
     * attempt it was taken by this very pass, minutes ago, and no task has
     * run in between — the scheduler runs one task at a time, under one
     * pass at a time — so the queue it brings back is the queue as it
     * stands: the rows this pass claimed after this one and has not
     * started yet are still to run. Not by this pass, which ends here
     * (issue #1440), but by the next one, to which they are handed back
     * (PassEnd::ReleaseRemaining). A reset there would cancel them, and
     * lose a one-shot task that never ran.
     */
    private function rollbackToSafetyBackup(
        int $historyId,
        UpdateHistory $history,
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository,
        BackupServiceInterface $backupService,
        string $dbDumpPath,
        string $filesZipPath,
        ?string $filesZipPassword,
        \Throwable $error,
        ?int $resumedTaskId
    ): void {
        $context->journal->log(
            'core',
            'update_failed',
            'error',
            'Échec de l\'installation de la mise à jour',
            [
                'version_from' => $history->versionFrom,
                'version_to' => $history->versionTo,
                'error' => $error->getMessage()
            ],
            $history->requestedBy
        );

        // The database and the files are both replaced from here (issue
        // #1440). A copy taken by this very pass still holds this pass's
        // claimed rows as it left them, so they can be handed back; one
        // taken by an earlier pass is another database, whose queue
        // resetTasksAfterRollback() starts clean.
        $context->endPass($resumedTaskId === null ? PassEnd::ReleaseRemaining : PassEnd::AbandonRemaining);
        try {
            $backupService->restoreDatabase($dbDumpPath);
            if ($resumedTaskId !== null) {
                $this->resetTasksAfterRollback($historyId, $history, $context, $resumedTaskId);
            }
            $backupService->restoreFiles($filesZipPath, $filesZipPassword);
            // Same write-site rule as markFailed() above: this string is
            // rendered as a title="" tooltip on the maintenance page.
            $updateHistoryRepository->markRolledBack(
                $historyId,
                UserFacingMessage::from(
                    $error,
                    'L\'installation de la mise à jour a échoué — la version précédente a été restaurée '
                    . 'automatiquement. Le détail est dans le journal des événements.'
                )
            );
            // The technical detail goes HERE and nowhere else. The
            // user-facing message above deliberately says only "the detail
            // is in the event journal" (UserFacingMessage's rule: no class
            // name, no file path, no library text on a page) — which was a
            // promise this entry did not keep. Six production rollbacks
            // were diagnosable only by reasoning about the diff, because
            // the exception message existed nowhere: not in the journal,
            // not in update_history, and not in the server log either,
            // since the handler catches it.
            $context->journal->log(
                'core',
                'update_rolled_back',
                'info',
                'Restauration automatique effectuée après échec de mise à jour',
                [
                    'version_from' => $history->versionFrom,
                    'version_to' => $history->versionTo,
                    'error' => $error->getMessage(),
                    'error_class' => $error::class,
                    'error_at' => basename($error->getFile()) . ':' . $error->getLine(),
                ],
                $history->requestedBy
            );
            $notifyTitle = 'Échec de la mise à jour';
            $notifyBody = "La mise à jour vers la version {$history->versionTo} a échoué — une restauration "
                . "automatique a été effectuée.";
        } catch (\Throwable $rollbackError) {
            $updateHistoryRepository->markFailed(
                $historyId,
                'Échec de la mise à jour et de la restauration automatique. ' . UserFacingMessage::from(
                    $rollbackError,
                    'Consultez le journal des événements pour le détail — une intervention manuelle est nécessaire.'
                )
            );
            $context->journal->log(
                'core',
                'update_rollback_failed',
                'error',
                'La restauration automatique après échec de mise à jour a elle-même échoué',
                [
                    'version_from' => $history->versionFrom,
                    'version_to' => $history->versionTo,
                    'error' => $rollbackError->getMessage()
                ],
                $history->requestedBy
            );
            $notifyTitle = 'Échec critique de la mise à jour';
            $notifyBody = 'La mise à jour a échoué et la restauration automatique a également échoué. Une intervention '
                . 'manuelle est nécessaire.';
        }

        $this->announce($context, $history, 'core.update_failed', $notifyTitle, $notifyBody);
    }

    /**
     * The queue the safety copy brought back starts clean (#1463), exactly
     * as after a restore: {@see SchedulerRepository::startCleanAfterDatabaseReplaced()}.
     *
     * The copy was taken in the middle of the pass that started the
     * update, with the rows that pass claimed `processing`, and is
     * restored on a later pass. Left as they came back, those rows would
     * run again — the ones never started at once, handed back by
     * SchedulerRepository::releaseNeverStarted(), the others after six
     * hours — and the successors their chains re-armed since are gone: a
     * one-shot task that has run since, a mailing batch or a notification,
     * would run a second time, with no trace of the first since the
     * journal was restored too.
     *
     * Right after the database, before the files: restoreFiles() puts the
     * previous version's code back on disk under this running process, and
     * nothing loaded from there may be needed afterwards.
     *
     * The update's own task is not re-armed: a row of it with an empty
     * payload has nothing to install. Another install queued in the copy
     * is canceled with the rest, and its update_history row, left with no
     * task to start it, is closed by AbandonedInstallSweeper. The running
     * row keeps its id: it was created after the copy, so it is
     * re-inserted under that id for the scheduler to mark done.
     */
    private function resetTasksAfterRollback(
        int $historyId,
        UpdateHistory $history,
        TaskContext $context,
        int $runningTaskId
    ): void {
        $reset = (new SchedulerRepository($context->connection->getPdo()))
            ->startCleanAfterDatabaseReplaced($runningTaskId, 'core', 'install_update');

        $context->journal->log(
            'core',
            'update_rollback_tasks_reset',
            'warning',
            'Tâches planifiées remises à zéro par la restauration automatique après échec de mise à jour',
            [
                'cancelled' => $reset['cancelled'],
                'rearmed' => $reset['rearmed'],
                'update_history_id' => $historyId,
            ],
            $history->requestedBy
        );
    }

    /**
     * The zipball URL (release asset or branch archive, both served from
     * api.github.com) is fetched unauthenticated, so it's subject to
     * GitHub's 60-requests/hour-per-IP anonymous rate limit — a burst of
     * webhook-triggered installs (several pushes close together) can hit
     * this. A 403/5xx response still "succeeds" as far as the transfer is
     * concerned, just with a JSON error body instead of zip bytes — extract() would otherwise report that as a generic
     * "archive invalide" with no indication it was really a rate limit or
     * a transient GitHub outage. The HTTP status is checked explicitly so
     * only genuinely transient statuses (429/403/5xx, or no response at
     * all) are retried, for up to DOWNLOAD_RETRY_WINDOW_SECONDS total
     * before giving up.
     */
    private const DOWNLOAD_RETRY_WINDOW_SECONDS = 60;

    /** GitHub download URLs redirect across a couple of its own hosts; a
     * legitimate chain is short, so cap it low and re-validate each hop. */
    private const MAX_DOWNLOAD_REDIRECTS = 5;

    /**
     * Whether $url belongs to a release of the repository the settings name
     * (update_github_owner / update_github_repo), read now: the address
     * travelled through a cache and a task payload since it was first
     * checked, and one cached by an earlier version of this code was never
     * bound to a repository at all.
     */
    private function downloadUrlBelongsToConfiguredRepository(
        string $url,
        TaskContext $context,
        string $versionTo
    ): bool {
        $owner = (string) ($context->settings->get('update_github_owner') ?: '');
        $repo = (string) ($context->settings->get('update_github_repo') ?: '');

        // A development build comes from the rolling `dev-latest` release,
        // whose tag says nothing about the commit: only the repository is
        // checked there. A numbered release must come from ITS OWN tag
        // (issue #1261) — the version the history row announces, with or
        // without the `v` the tag carries.
        if (\Core\Maintenance\VersionFile::isDevBuild($versionTo) || trim($versionTo) === '') {
            return \Core\Maintenance\GitHubUrlValidator::isAllowedForRepository($url, $owner, $repo);
        }

        $bare = ltrim($versionTo, 'vV');
        foreach (['v' . $bare, 'V' . $bare, $bare] as $tag) {
            if (\Core\Maintenance\GitHubUrlValidator::isAllowedForRepository($url, $owner, $repo, $tag)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ends an install whose address is not the configured repository's:
     * terminal (never left 'pending', which would read « En cours » forever),
     * journaled at `security` level, announced like any failed update, and
     * nothing was touched.
     */
    private function refuseForeignDownloadUrl(
        int $historyId,
        UpdateHistory $history,
        string $downloadUrl,
        TaskContext $context,
        UpdateHistoryRepository $updateHistoryRepository
    ): void {
        $updateHistoryRepository->markFailed(
            $historyId,
            'Installation refusée : l\'adresse de la mise à jour ne pointe pas vers une version du dépôt '
            . 'configuré. Rien n\'a été modifié. Relancez la vérification des mises à jour depuis Configuration '
            . '> Maintenance.'
        );
        $context->journal->log(
            'core',
            'update_failed',
            'security',
            'Installation de mise à jour refusée : l\'adresse de téléchargement n\'appartient pas '
            . 'au dépôt configuré',
            [
                'history_id' => $historyId,
                'version_to' => $history->versionTo,
                'download_url' => $downloadUrl,
            ],
            $history->requestedBy
        );
        $this->announce(
            $context,
            $history,
            'core.update_failed',
            'Échec de la mise à jour',
            'L\'adresse de la mise à jour ne pointe pas vers le dépôt configuré : rien n\'a été installé '
            . 'ni modifié.'
        );
    }

    /**
     * Refuses, before a single file is replaced, an archive that is not the
     * release the history row announces (issue #1261).
     *
     * The URL check binds the address to the tag, but the address is only a
     * name: what the archive contains is what gets unpacked over the live
     * tree, and VERSION is written from the announced number afterwards. An
     * older release's archive, installed under a newer number, would be
     * recorded as up to date while running code with known flaws. Every
     * release is built from a commit whose VERSION reads its own number
     * (scripts/release.sh), so the one in the archive must equal it.
     *
     * Not applied to a development build (its VERSION is the branch's, the
     * history row says `dev-{sha}`) nor to a source zipball of a branch.
     */
    private function assertArchiveIsTheAnnouncedRelease(
        string $sourceRoot,
        string $sourceType,
        UpdateHistory $history,
        TaskContext $context
    ): void {
        if ($sourceType === 'branch' || \Core\Maintenance\VersionFile::isDevBuild($history->versionTo)) {
            return;
        }

        $announced = ltrim($history->versionTo, 'vV');
        $contained = \Core\Maintenance\VersionFile::read($sourceRoot);
        if ($contained === $announced) {
            return;
        }

        $context->journal->log(
            'core',
            'update_failed',
            'security',
            'Installation de mise à jour refusée : l\'archive ne contient pas la version annoncée',
            [
                'history_id' => $history->id,
                'version_to' => $history->versionTo,
                'archive_version' => $contained,
            ],
            $history->requestedBy
        );

        throw new \Core\Maintenance\UpdateRefusedException(
            'L\'archive téléchargée ne correspond pas à la version annoncée : aucune mise à jour n\'a été installée.'
        );
    }

    private function download(string $url, string $destPath, TaskContext $context, string $versionTo): void
    {
        // The artifact is unpacked over the live PHP tree, so it must come
        // from GitHub over https and nowhere else — refuse before the first
        // byte is fetched (see Core\Maintenance\GitHubUrlValidator).
        if (!\Core\Maintenance\GitHubUrlValidator::isAllowed($url)) {
            throw new UpdateException('URL de mise à jour refusée : la source doit être GitHub (https).');
        }
        // …and from the repository this site is configured to update from.
        // handle() has already refused a foreign address before doing any
        // work; this is the same question asked again at the one place that
        // fetches, so no path that reaches download() can skip it.
        if (!$this->downloadUrlBelongsToConfiguredRepository($url, $context, $versionTo)) {
            throw new UpdateException('URL de mise à jour refusée : elle ne pointe pas vers le dépôt configuré.');
        }

        $deadline = microtime(true) + self::DOWNLOAD_RETRY_WINDOW_SECONDS;
        $lastError = 'raison inconnue';

        while (true) {
            [$ok, $statusCode, $lastError] = $this->attemptDownload($url, $destPath);
            if ($ok) {
                return;
            }

            $remaining = $deadline - microtime(true);
            if (!$this->isTransientDownloadFailure($statusCode) || $remaining <= 0) {
                break;
            }

            usleep((int) (min(5.0, max(1.0, $remaining)) * 1_000_000));
        }

        $message = "Le téléchargement de la mise à jour a échoué ({$lastError}).";
        if ($statusCode === 404) {
            throw new \Core\Maintenance\ArtifactNotAvailableException($message);
        }

        throw new UpdateException($message);
    }

    /**
     * @return array{0: bool, 1: int|null, 2: string} success, HTTP status
     *         (null if the connection itself never got a response), and a
     *         short human-readable reason for a failed attempt
     * `protected` rather than `private` for the same reason as
     * probeArtifactStatus(): a test seam, nothing else overrides it.
     */
    protected function attemptDownload(string $url, string $destPath): array
    {
        [$statusCode, $body, $reason] = $this->fetchFollowingAllowlistedRedirects($url, 'GET');

        if ($body === null) {
            return [false, $statusCode, $reason];
        }

        if ($statusCode !== null && $statusCode >= 400) {
            return [false, $statusCode, "HTTP {$statusCode}"];
        }

        if (@file_put_contents($destPath, $body) === false || !is_file($destPath) || filesize($destPath) === 0) {
            @unlink($destPath);
            return [false, $statusCode, 'écriture du fichier temporaire impossible'];
        }

        return [true, $statusCode, ''];
    }

    /**
     * One HTTP request, following GitHub's own redirects by hand.
     *
     * Redirects are followed manually (maxRedirects 0) so every hop
     * is re-checked against the GitHub allowlist. A GitHub download
     * legitimately redirects (api.github.com → codeload, github.com →
     * objects.githubusercontent.com), but a redirect to any other host
     * must abort rather than be followed blindly.
     *
     * Shared by the real download ($method 'GET') and the cheap
     * "has CI published the artifact yet?" probe ($method 'HEAD', see
     * probeArtifactStatus()) — deliberately one implementation, since the
     * per-hop host check is the security-sensitive part and a second copy
     * of it is how such a check drifts out of agreement with itself.
     *
     * @return array{0: int|null, 1: string|null, 2: string} the final HTTP
     *         status (null when no response was obtained at all), the
     *         response body (null when the request never completed — a
     *         refused hop, a dead connection, too many redirects), and a
     *         short human-readable reason in that case.
     */
    private function fetchFollowingAllowlistedRedirects(string $url, string $method): array
    {
        $currentUrl = $url;

        for ($hop = 0; $hop <= self::MAX_DOWNLOAD_REDIRECTS; $hop++) {
            if (!\Core\Maintenance\GitHubUrlValidator::isAllowed($currentUrl)) {
                return [null, null, 'redirection hors GitHub refusée'];
            }

            [$body, $responseHeaders] = $this->performHttpRequest($currentUrl, $method);
            if ($body === false) {
                return [null, null, 'connexion impossible'];
            }

            $statusCode = $this->parseHttpStatus($responseHeaders);

            if ($statusCode !== null && $statusCode >= 300 && $statusCode < 400) {
                $location = $this->parseLocationHeader($responseHeaders);
                if ($location === null) {
                    return [$statusCode, null, "redirection {$statusCode} sans destination"];
                }
                $currentUrl = $location;
                continue;
            }

            return [$statusCode, $body, ''];
        }

        return [null, null, 'trop de redirections'];
    }

    /**
     * One raw HTTP exchange — the only line of the redirect walk that
     * actually touches the network, isolated so the walk itself (the
     * per-hop allowlist check, the redirect parsing, the hop ceiling —
     * the security-sensitive part) is testable without one. `protected`
     * as a test seam, same convention as probeArtifactStatus(); nothing
     * else overrides it.
     *
     * @return array{0: string|false, 1: array<int, string>} the response
     *         body (false when no response was obtained at all) and the
     *         raw response headers of this hop
     */
    protected function performHttpRequest(string $url, string $method): array
    {
        // The budget bounds the whole exchange, body included, not each
        // read (#1576). A HEAD transfers no body, so it has no business
        // holding a scheduler pass for the five minutes a real artifact
        // download is allowed. No redirect is followed here: the walk
        // above follows each one itself, re-checking its host.
        $response = $this->httpClient()->request(
            $method,
            $url,
            ['User-Agent: ScoutMagic-Updater'],
            timeoutSeconds: $method === 'HEAD' ? self::HEAD_TIMEOUT_SECONDS : self::DOWNLOAD_TIMEOUT_SECONDS
        );

        return [$response->body ?? false, $response->headers];
    }

    /**
     * The client of {@see performHttpRequest()}. A seam for the tests, which
     * send the real request to a local slow server.
     */
    protected function httpClient(): BoundedHttpClient
    {
        return new BoundedHttpClient();
    }

    /**
     * The Location header of the last response, or null. Case-insensitive,
     * last-wins (a later header of the same name supersedes an earlier one).
     *
     * @param string[]|null $headers
     */
    private function parseLocationHeader(?array $headers): ?string
    {
        if ($headers === null) {
            return null;
        }

        $location = null;
        foreach ($headers as $header) {
            if (preg_match('/^location:\s*(.+)$/i', trim($header), $m) === 1) {
                $location = trim($m[1]);
            }
        }

        return $location;
    }

    private function isTransientDownloadFailure(?int $statusCode): bool
    {
        return $statusCode === null || $statusCode === 403 || $statusCode === 429 || $statusCode >= 500;
    }

    /**
     * @param array<int, string> $headers
     */
    private function parseHttpStatus(array $headers): ?int
    {
        $status = null;
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m)) {
                // The last status line wins (a followed redirect would leave
                // several in the raw header list after a redirect).
                $status = (int) $m[1];
            }
        }
        return $status;
    }

    private function extract(string $zipPath, string $destDir): void
    {
        $zip = new \ZipArchive();
        $openResult = $zip->open($zipPath);
        if ($openResult !== true) {
            throw new UpdateException("L'archive de mise à jour est invalide (code {$openResult}).");
        }
        $extracted = $zip->extractTo($destDir);
        $zip->close();

        if (!$extracted) {
            throw new UpdateException('L\'extraction de l\'archive de mise à jour a échoué.');
        }
    }

    /**
     * Copies every top-level entry of the extracted artifact over the live
     * install, except storage/ (all live uploads/keys/config/temp — never
     * touched by an update) and VERSION (written separately once the rest
     * has succeeded). Anything unit-specific that isn't part of the source
     * tree (config/app.php, .env) was already excluded from the artifact
     * itself by scripts/release.sh, so there's nothing else to special-case
     * here.
     */
    private function installFiles(string $sourceDir, string $destDir): void
    {
        $excludedTopLevel = ['storage', 'VERSION'];

        $this->replacedPhpFiles = [];

        foreach (scandir($sourceDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $excludedTopLevel, true)) {
                continue;
            }
            $this->copyRecursive($sourceDir . '/' . $entry, $destDir . '/' . $entry, $destDir);
        }
    }

    /**
     * Issue #1938 — which files of the version being left the new one no
     * longer ships, verified against the archive first.
     *
     * A release archive carries its own manifest (core/files.manifest): every
     * file is checked against it BEFORE anything is copied, and an archive
     * that does not match is refused. A branch zipball has none, so one is
     * generated from it (nothing to verify). Without a manifest on either
     * side — the first update to a version that has one — nothing is
     * deleted. An archive without a readable one, once the installed
     * version has one, is refused (issue #2044).
     *
     * @return list<string>
     */
    private function prepareFileManifest(
        string $sourceRoot,
        string $basePath,
        string $sourceType,
        UpdateHistory $history,
        TaskContext $context
    ): array {
        if ($sourceType === 'branch') {
            FileManifest::write($sourceRoot, FileManifest::serialize(FileManifest::build($sourceRoot)));
        }

        $new = FileManifest::read($sourceRoot);
        $old = FileManifest::read($basePath);
        if ($new === null && $old !== null) {
            // Issue #2044: the installed version has a manifest, so every
            // version after it does. An archive without one, or with one
            // that does not parse, is not a release of ours.
            $context->journal->log(
                'core',
                'update_failed',
                'security',
                'Installation de mise à jour refusée : l\'archive n\'a pas de liste de fichiers lisible',
                ['history_id' => $history->id, 'version_to' => $history->versionTo],
                $history->requestedBy
            );

            throw new \Core\Maintenance\UpdateRefusedException(
                'L\'archive téléchargée n\'a pas de liste de fichiers lisible : '
                . 'aucune mise à jour n\'a été installée.'
            );
        }
        if ($new === null) {
            return [];
        }

        $problems = FileManifest::problems($sourceRoot, $new);
        if ($problems !== []) {
            $context->journal->log(
                'core',
                'update_failed',
                'security',
                'Installation de mise à jour refusée : l\'archive ne correspond pas à sa liste de fichiers',
                [
                    'history_id' => $history->id,
                    'version_to' => $history->versionTo,
                    'mismatches' => count($problems),
                    'first' => array_slice($problems, 0, 5),
                ],
                $history->requestedBy
            );

            throw new \Core\Maintenance\UpdateRefusedException(
                'L\'archive téléchargée est incomplète ou altérée : aucune mise à jour n\'a été installée.'
            );
        }

        return $old === null ? [] : FileManifest::removedFiles($old, $new);
    }

    /**
     * Every `.php` path installFiles() has just overwritten, so the OPcache
     * sweep below can name them instead of evicting the whole shared cache.
     * Reset at the start of each installFiles() run rather than accumulated
     * across the two entry points, since a resumed migration never re-runs
     * the copy and must not re-invalidate a list from a previous attempt.
     *
     * @var string[]
     */
    private array $replacedPhpFiles = [];

    /**
     * The compiled-code half of clearCompiledTemplateCache(), and the
     * reason it is not enough on its own.
     *
     * The copy above has replaced the source of every changed class, but
     * OPcache re-reads a file's mtime at most once per
     * `opcache.revalidate_freq` seconds — 60 on a stock installation. Left
     * alone, the next minute of requests executes the PREVIOUS version of
     * the application against the templates, help topics, manifests and
     * schema that were just replaced on disk, which is precisely the mixed
     * state that returned 500 on every route after a real update (see
     * Core\Maintenance\OpcodeCache). Invalidating here closes that window
     * to nothing.
     *
     * `clearstatcache()` goes with it: `realpath_cache_ttl` is 120 seconds
     * by default, and the same request that copied the tree is about to
     * run migrations and write VERSION through paths it stat'ed before the
     * copy.
     */
    private function dropStaleCompiledCode(): void
    {
        clearstatcache(true);
        OpcodeCache::invalidateFiles($this->replacedPhpFiles);
        $this->replacedPhpFiles = [];
    }

    /**
     * Unconditional, version-agnostic: wipes the entire storage/temp/
     * twig_cache tree (every Core\View\TwigFactory version subdirectory,
     * not just the one matching $history->versionTo) on every single
     * install this handler completes — a stable release exactly like a
     * development-mode branch/commit install, never gated on whether the
     * version string actually changed. TwigFactory's per-version cache
     * directory (storage/temp/twig_cache/{version}) already makes a
     * genuinely new VERSION self-healing on its own, but this explicit
     * sweep is the belt to that belt-and-suspenders: it doesn't depend on
     * VERSION having changed at all, so it also covers re-installing the
     * exact same version/commit (nothing left over from a half-applied
     * previous attempt) and any future deploy path that might not bump
     * VERSION for some reason. Runs right after installFiles() (which
     * deliberately never touches storage/) and before VersionFile::write(),
     * so it always targets whatever was compiled under the *previous*
     * version — never the one about to be written. TwigFactory recreates
     * whichever subdirectory a request actually needs, lazily, on demand.
     */
    private function clearCompiledTemplateCache(string $storagePath): void
    {
        $this->removeDirectory($storagePath . '/temp/twig_cache');
    }

    /**
     * GitHub's branch/commit zipball always wraps its contents in a single
     * top-level "{owner}-{repo}-{sha}/" directory — unlike scripts/
     * release.sh's artifact, which zips the repo contents directly at the
     * top level (`zip -r artifact.zip .`). Only ever called for
     * source_type "branch" (never for a release artifact, which must
     * never have this stripping applied even if it coincidentally had a
     * single top-level entry).
     */
    private function resolveBranchArchiveRoot(string $extractedDir): string
    {
        $entries = array_values(array_diff(scandir($extractedDir) ?: [], ['.', '..']));
        if (count($entries) === 1 && is_dir($extractedDir . '/' . $entries[0])) {
            return $extractedDir . '/' . $entries[0];
        }

        return $extractedDir;
    }

    /**
     * Every copy() and mkdir() here is checked, and a failure aborts the
     * whole install by throwing — which is what hands control to
     * rollbackToSafetyBackup() and leaves the site on a consistent tree.
     *
     * These return values used to be discarded. A single file that could
     * not be written (a permission or ownership quirk, an open_basedir
     * restriction, a quota, a locked file — the kind of "hosting gap"
     * shared hosting produces routinely) was therefore skipped silently:
     * the install ran to completion, no rollback was triggered, and
     * VERSION was written for the new version over a tree that was only
     * partly updated. That is not a theoretical failure — it took the
     * Maintenance page down with "Unknown 'markdown' filter in
     * config/maintenance.html.twig" after an update landed the new
     * template but left the previous Core\View\TwigFactory (which
     * registers that filter) in place. A half-applied update must fail
     * loudly and roll back, never report success.
     *
     * @throws UpdateException on the first file or directory that cannot be written
     */
    private function copyRecursive(string $source, string $dest, string $root): void
    {
        if (is_dir($source)) {
            // The is_dir() re-check covers the harmless race where a
            // concurrent mkdir() of the same path won.
            if (!is_dir($dest) && !@mkdir($dest, 0755, true) && !is_dir($dest)) {
                throw new UpdateException(self::writeFailureMessage('créer le répertoire', $dest, $root));
            }
            foreach (scandir($source) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->copyRecursive($source . '/' . $entry, $dest . '/' . $entry, $root);
            }
        } elseif (!@copy($source, $dest)) {
            throw new UpdateException(self::writeFailureMessage('remplacer le fichier', $dest, $root));
        } elseif (str_ends_with($dest, '.php')) {
            // Noted, not acted on: dropStaleCompiledCode() invalidates the
            // whole list once the copy has succeeded end to end, so a file
            // replaced just before an aborted install is never invalidated
            // out from under the rollback that is about to restore it.
            $this->replacedPhpFiles[] = $dest;
        }
    }

    /**
     * Which file the update stopped on, said to the admin who has to go
     * and fix it.
     *
     * The path is what makes this actionable — an interrupted update with
     * no name in it leaves an admin with a broken site and nowhere to
     * start. It is given RELATIVE to the install root
     * (`core/View/TwigFactory.php`, not
     * `/var/www/vhosts/unite.be/httpdocs/core/View/TwigFactory.php`)
     * because the absolute prefix is the part that is both useless to
     * them — they know where their own site lives — and the part worth
     * not printing onto a page: it names the hosting account and often
     * the customer id above it.
     *
     * `error_get_last()` used to be folded in for the reason
     * ("Permission denied", "Disk quota exceeded"). It is gone: the last
     * PHP warning at this point is not reliably the one from the
     * suppressed call just above — anything in between with its own
     * suppressed warning wins — so it was as likely to name an unrelated
     * failure as the real one, and it is raw English either way. What is
     * certain is which file, and that is what this now says.
     */
    private static function writeFailureMessage(string $action, string $path, string $root): string
    {
        $relative = str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : basename($path);

        return "La mise à jour n'a pas pu {$action} « {$relative} » — vérifiez les droits d'écriture "
            . 'et l\'espace disque sur le serveur. L\'installation a été interrompue pour ne pas laisser '
            . 'le site avec une mise à jour partiellement appliquée.';
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($dir);
    }

    private function relativePath(string $storagePath, string $absolutePath): string
    {
        return ltrim(substr($absolutePath, strlen($storagePath)), '/');
    }
}
