<?php

declare(strict_types=1);

namespace Core\Maintenance;

/**
 * Removes a database export that nothing references (issue #1504).
 *
 * The automatic backup and the safety copy taken before an update both write
 * the database export first and the file archive second, and only then
 * create the `backups` / `files` rows that make the export visible to
 * {@see BackupRetention}, which works by rows. When the second step fails the
 * export stays in `storage/maintenance/` with no row to ever purge it, and
 * every failed run adds another whole copy of the database until the disk
 * refuses the next backup for that very reason.
 * {@see BackupService::createFullBackup()} already unlinks its export in the
 * same situation; this is the same cleanup for the two handlers that
 * assemble their backup by hand.
 *
 * There is no catch-up for exports orphaned before this existed: that is the
 * maintainer's decision on the issue, not an oversight.
 */
final class UnreferencedDump
{
    /**
     * Deletes the export at `$path` and reports whether it is gone.
     *
     * Call it only while no `files` row points at the export: once one does,
     * the retention owns it and a rollback may still need it. A null path
     * (the export was never written) and a path that is already absent both
     * answer false — nothing was removed by this call.
     */
    public static function remove(?string $path): bool
    {
        if ($path === null || $path === '' || !is_file($path)) {
            return false;
        }

        return @unlink($path);
    }
}
