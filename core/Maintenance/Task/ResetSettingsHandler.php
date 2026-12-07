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
use Core\Maintenance\RequesterNotice;
use Core\Privacy\Policy\GenerationModeRetirement;
use Core\Privacy\Review\PrivacyReviewService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Storage\DiskBudget;
use Core\Storage\Location\DeclaredStorageDirectories;

/**
 * Background "Paramètres par défaut" reset — scheduled by
 * Core\Http\Controller\MaintenanceController::resetSettings() after its own
 * server-side keyword confirmation check. Resets every Core\Config\
 * SettingService-registered setting (core and every module) back to its
 * declared default (Core\Config\SettingRepository::resetAllToDefaults()),
 * but the records of KEPT_ON_RESET — never touches accounts, members,
 * editable content, uploaded files, or any module's own data tables.
 */
class ResetSettingsHandler implements TaskHandlerInterface
{
    /**
     * Core settings a reset leaves as they are, each named by its owner
     * with the reason: what its default would break. Everything else —
     * core or module, shown on Réglages or written by a page of its own
     * (`editable` false says where a setting is edited, not whether it is
     * configuration) — goes back to its default.
     *
     * - The annual review's records ({@see PrivacyReviewService::RECORD_SETTINGS}):
     *   their default would rewrite history (« no review was ever
     *   confirmed »), not restore a choice; the review's month stays an
     *   ordinary setting and is reset.
     * - {@see GenerationModeRetirement::DONE_SETTING}: back to « not done », the
     *   one-time move of IT-07 would run again and empty the unit's
     *   published privacy policy.
     *
     * Add a key only with what its reset would break, in the owner's own
     * words; in doubt, it is reset (Tests\Core\Config\SettingResetMysqlTest
     * pins this list).
     *
     * @var list<string>
     */
    public const KEPT_ON_RESET = [
        ...PrivacyReviewService::RECORD_SETTINGS,
        GenerationModeRetirement::DONE_SETTING,
    ];


    private const TYPE_COMPLETED = 'core.settings_reset_completed';
    private const TYPE_FAILED = 'core.settings_reset_failed';

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $requestedBy = isset($payload['requested_by_user_account_id'])
            ? (int) $payload['requested_by_user_account_id']
            : null;

        $pdo = $context->connection->getPdo();
        $basePath = dirname($context->storagePath);
        $backupService = new BackupService(
            $context->connection,
            $context->storagePath,
            $basePath,
            new DiskBudget($context->storagePath, $context->settings),
            DeclaredStorageDirectories::fromDatabase($pdo, $context->encryption, $context->storagePath)
        );
        $backupRepository = new BackupRepository($pdo);
        $fileRepository = new FileRepository($pdo);

        try {
            // Both writes reserved at once, against the reading they are
            // both sized on — see the method's docblock.
            $backupService->ensureRoomForDumpAndArchive();

            // Encrypted at its creation like every archive (issue #619,
            // IT-03b), with a password kept under the row — or in clear on
            // a host whose libzip cannot encrypt.
            $safetyPassword = BackupPasswords::forStorage($context->storagePath)->forSafetyCopy($backupService);
            $dbDumpPath = $backupService->createDatabaseDump();
            $filesZipPath = $backupService->createFileBackup($safetyPassword);

            $backupId = $backupRepository->create('auto_reset', $requestedBy);
            BackupPasswords::forStorage($context->storagePath)->keepFor($backupId, $safetyPassword);
            $zipFileId = $fileRepository->create(
                $this->relativePath($context->storagePath, $filesZipPath),
                'sauvegarde.zip',
                'application/zip',
                (int) filesize($filesZipPath),
                \Core\Maintenance\Backup::FILE_ROLE,
                null,
                $requestedBy
            );
            $dbDumpFileId = $fileRepository->create(
                $this->relativePath($context->storagePath, $dbDumpPath),
                'database.sql',
                'application/sql',
                (int) filesize($dbDumpPath),
                \Core\Maintenance\Backup::FILE_ROLE,
                null,
                $requestedBy
            );
            (new \Core\Maintenance\BackupIntegrity(
                $backupRepository,
                $fileRepository,
                $context->storagePath
            ))->complete($backupId, $zipFileId, $filesZipPath, $dbDumpFileId, $dbDumpPath);

            $context->settings->resetAllToDefaults(self::KEPT_ON_RESET);

            $context->journal->log(
                'core',
                'settings_reset',
                'info',
                'Paramètres réinitialisés aux valeurs par défaut',
                ['backup_id' => $backupId],
                $requestedBy
            );

            (new \Core\Maintenance\BackupRetention(
                $backupRepository,
                $fileRepository,
                $context->storagePath,
                $context->settings,
                \Core\Maintenance\BackupSafetyNet::forPdo($context->connection->getPdo())
            ))->purgeAfterCreating('auto_reset');

            RequesterNotice::send(
                $context,
                $requestedBy,
                self::TYPE_COMPLETED,
                'Réinitialisation terminée',
                'La réinitialisation des paramètres par défaut est terminée.'
            );
        } catch (\Throwable $e) {
            $context->journal->log(
                'core',
                'settings_reset_failed',
                'error',
                'Échec de la réinitialisation des paramètres',
                ['error' => $e->getMessage()],
                $requestedBy
            );

            RequesterNotice::send(
                $context,
                $requestedBy,
                self::TYPE_FAILED,
                'Échec de la réinitialisation',
                'La réinitialisation des paramètres par défaut a échoué.'
            );
        }
    }

    private function relativePath(string $storagePath, string $absolutePath): string
    {
        return ltrim(substr($absolutePath, strlen($storagePath)), '/');
    }
}
