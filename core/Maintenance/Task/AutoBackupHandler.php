<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Task;

use Core\File\FileRepository;
use Core\Maintenance\BackupPasswords;
use Core\Maintenance\BackupRepository;
use Core\Maintenance\BackupService;
use Core\Maintenance\BackupServiceInterface;
use Core\Maintenance\UnreferencedDump;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Storage\DiskBudget;
use Core\Storage\Location\DeclaredStorageDirectories;

/**
 * Recurring automatic full-site backup (database + files, gallery always
 * excluded — module spec: "complete website - without photo gallery"),
 * frequency configurable from Configuration > Maintenance
 * (Core\Config\SettingService key backup_auto_frequency: none/daily/
 * weekly/biweekly/monthly, default weekly). Self-reschedules at the end
 * of every run (same pattern as Modules\LlmConnector\Task\
 * RefreshModelsHandler's weekly refresh — Core\Scheduler has no
 * first-class recurring-task concept), re-reading the setting each time so
 * a frequency change takes effect on the next run without needing to touch
 * the currently-pending scheduled action.
 *
 * Unencrypted (same as Task\ResetSettingsHandler/Task\InstallUpdateHandler's
 * own safety backups) — there is no admin present to supply a password on
 * a fully automatic run. No requester, so no push notification (mirrors
 * Core\Maintenance\GitHubWebhookService's own "no human requester"
 * reasoning for a webhook-triggered install).
 */
class AutoBackupHandler implements TaskHandlerInterface
{
    private const REFERENCE = 'auto';

    /** @var array<string, string> */
    private const INTERVALS = [
        'daily' => '+1 day',
        'weekly' => '+1 week',
        'biweekly' => '+2 weeks',
        'monthly' => '+1 month',
    ];

    public function __construct(private ?BackupServiceInterface $backupService = null)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        // 'weekly', the same literal `public/index.php` registers and
        // `MaintenanceController::pageContext()` falls back to. The three used
        // to be two: this one still said 'monthly', the value issue #286
        // moved away from because it authorises four times the data loss
        // docs/exigences-non-fonctionnelles.md §3 accepts. The row exists
        // on every installation, so the divergence was never reached —
        // but a fallback that is reached only when something has already
        // gone wrong is the worst place to disagree with the screen,
        // which would go on displaying « Hebdomadaire » while the site
        // backed up monthly.
        $frequency = (string) ($context->settings->get('backup_auto_frequency') ?: 'weekly');

        // A failed backup is a failed task (issue #1450): the exception
        // leaves handle(), so SchedulerRunner marks the row failed and
        // writes `scheduler_task_failed` instead of « terminée ». The next
        // run is queued first all the same — a recurring chain that a
        // full disk could break would stop backing up for good, with
        // nothing on the screen to say so.
        $failure = null;
        if (isset(self::INTERVALS[$frequency])) {
            try {
                $this->performBackup($context);
            } catch (\Throwable $e) {
                $failure = $e;
            }
        }

        $this->scheduleNext($context, $frequency);

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function performBackup(TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        $basePath = dirname($context->storagePath);
        $backupService = $this->backupService ?? new BackupService(
            $context->connection,
            $context->storagePath,
            $basePath,
            new DiskBudget($context->storagePath, $context->settings),
            DeclaredStorageDirectories::fromDatabase($pdo, $context->encryption, $context->storagePath)
        );
        $backupRepository = new BackupRepository($pdo);
        $fileRepository = new FileRepository($pdo);

        // The export is written before the archive and referenced only once
        // both exist, so a failure in between leaves a whole copy of the
        // database that no row points at — and that the retention, which
        // works by rows, would never delete (issue #1504).
        $dbDumpPath = null;
        $dumpReferenced = false;

        try {
            // Both writes reserved at once, against the reading they are
            // both sized on — see the method's docblock. Checking them one
            // at a time would let the dump succeed and the archive run out
            // of room half-written.
            $backupService->ensureRoomForDumpAndArchive();

            // Encrypted at its creation like every archive (issue #619,
            // IT-03b), with a password kept under the row — or in clear on
            // a host whose libzip cannot encrypt.
            $password = BackupPasswords::forStorage($context->storagePath)->forSafetyCopy($backupService);
            $dbDumpPath = $backupService->createDatabaseDump();
            $filesZipPath = $backupService->createFileBackup($password);

            $backupId = $backupRepository->create('auto_backup', null);
            BackupPasswords::forStorage($context->storagePath)->keepFor($backupId, $password);
            $zipFileId = $fileRepository->create(
                $this->relativePath($context->storagePath, $filesZipPath),
                'sauvegarde.zip',
                'application/zip',
                (int) filesize($filesZipPath),
                \Core\Maintenance\Backup::FILE_ROLE,
                null,
                null
            );
            $dbDumpFileId = $fileRepository->create(
                $this->relativePath($context->storagePath, $dbDumpPath),
                'database.sql',
                'application/sql',
                (int) filesize($dbDumpPath),
                \Core\Maintenance\Backup::FILE_ROLE,
                null,
                null
            );
            $dumpReferenced = true;
            (new \Core\Maintenance\BackupIntegrity(
                $backupRepository,
                $fileRepository,
                $context->storagePath
            ))->complete($backupId, $zipFileId, $filesZipPath, $dbDumpFileId, $dbDumpPath);

            $context->settings->setInternal('backup_auto_last_run', (new \DateTimeImmutable())->format('Y-m-d H:i:s'));

            $context->journal->log(
                'core',
                'auto_backup_completed',
                'info',
                'Sauvegarde automatique effectuée',
                ['backup_id' => $backupId]
            );

            (new \Core\Maintenance\BackupRetention(
                $backupRepository,
                $fileRepository,
                $context->storagePath,
                $context->settings,
                \Core\Maintenance\BackupSafetyNet::forPdo($context->connection->getPdo())
            ))->purgeAfterCreating('auto_backup');
        } catch (\Throwable $e) {
            // Removed before anything else can throw again, and only while
            // no row references it: past that point the retention owns it.
            $dumpRemoved = $dumpReferenced ? false : UnreferencedDump::remove($dbDumpPath);

            // `error`: no backup exists for this period until somebody
            // frees the space or fixes the cause.
            $context->journal->log(
                'core',
                'auto_backup_failed',
                'error',
                'Échec de la sauvegarde automatique',
                ['error' => $e->getMessage(), 'dump_removed' => $dumpRemoved]
            );

            throw $e;
        }
    }

    private function scheduleNext(TaskContext $context, string $frequency): void
    {
        $schedulerRepository = new SchedulerRepository($context->connection->getPdo());
        $schedulerService = new SchedulerService($schedulerRepository);

        $existing = $schedulerService->find('core', 'auto_backup', self::REFERENCE);
        if ($existing !== null && $existing['status'] === 'pending' && strtotime($existing['run_at']) > time()) {
            return;
        }

        // 'none' (or an unrecognized value) still gets re-checked daily, so
        // switching the setting back to an active frequency later takes
        // effect within a day rather than needing a manual nudge.
        // A relative expression, and one of a fixed set: the lookup with a
        // literal fallback means $interval is always one of this class's
        // own constants, whatever $frequency holds. So this is deliberately
        // NOT DateInput::fromStorage(), which refuses relative expressions
        // on purpose (SECURITY.md § 35).
        $interval = self::INTERVALS[$frequency] ?? '+1 day';
        $schedulerService->rearm('core', 'auto_backup', self::REFERENCE, new \DateTimeImmutable($interval));
    }

    private function relativePath(string $storagePath, string $absolutePath): string
    {
        return ltrim(substr($absolutePath, strlen($storagePath)), '/');
    }
}
