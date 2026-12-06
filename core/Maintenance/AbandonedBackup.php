<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

use Core\File\FileRepository;

/**
 * Closes a backup whose generation was cut short (issue #1487).
 *
 * A manual backup is built by a background task that marks the row
 * `in_progress` before it starts. When the process is killed on the way —
 * the host's time or memory limit — nothing ever moves the row on: the page
 * reads « en cours » for ever, the half-written archive stays in
 * `storage/maintenance/`, and the person who asked is told neither that it
 * is ready nor that it failed.
 *
 * **The signal is the scheduler's, not a clock of ours.** A task that dies
 * leaves its scheduled action in `processing` until
 * `SchedulerRepository::reclaimAbandoned()` hands it back, six hours later,
 * and the handler is then run again on a row that is no longer `pending`.
 * That replay is the only moment the site knows no live process is writing
 * to the row, so it is the moment to close it: a sweep by age could not
 * tell a slow archive from a dead one, and `UpdateHistoryRepository`'s
 * watchdog can only because its updates stamp a heartbeat.
 *
 * What this does not do is look for files it cannot name. Only a file whose
 * name carries the backup's id ({@see BackupService::stagedFilesOf()}) is
 * removed; one written before the id was in the name stays where it is.
 */
final class AbandonedBackup
{
    /**
     * Marks the backup failed and removes what it left in the staging
     * directory, with the `files` rows that may already point at it.
     *
     * @return int the number of files removed from the disk
     */
    public static function close(
        Backup $backup,
        BackupRepository $backups,
        FileRepository $files,
        string $storagePath
    ): int {
        $backups->markFailed(
            $backup->id,
            'La génération de cette sauvegarde a été interrompue avant la fin (processus arrêté, limite de temps '
            . 'ou de mémoire de l\'hébergeur). L\'archive incomplète a été supprimée : relancez la sauvegarde.'
        );

        $removed = 0;
        foreach (BackupService::stagedFilesOf($storagePath, $backup->id) as $path) {
            $relative = ltrim(substr($path, strlen($storagePath)), '/');
            foreach ($files->findIdsByRelativePath($relative) as $fileId) {
                $files->delete($fileId);
            }
            if (@unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }
}
