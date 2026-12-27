<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

/**
 * The `database.sql` a restore used to leave at the root of the site
 * (issue #2139).
 *
 * `BackupService::restoreFiles()` extracted the whole archive over the
 * installation, its database export included: a complete copy of the
 * site's data sat at the root, refused by the shipped `.htaccess` under
 * Apache and by nothing elsewhere. The extraction no longer writes it; this
 * removes the one an earlier restore left, on the pass that finishes the
 * update bringing this fix, and after every restore since.
 *
 * **Only a file whose first line is the header the site's own dumps start
 * with** ({@see \Core\Database\DatabaseDumper}): a `database.sql` the
 * operator put there for a reason of their own is not this class's to
 * delete.
 */
final class LeftoverDatabaseDump
{
    public const NAME = 'database.sql';

    /** The first line of every dump `Core\Database\DatabaseDumper` writes. */
    public const HEADER = '-- mysqldump-php https://github.com/ifsnop/mysqldump-php';

    /** Deletes the leftover at the root of `$basePath`, and says whether there was one. */
    public static function remove(string $basePath): bool
    {
        $path = rtrim($basePath, '/') . '/' . self::NAME;
        if (!is_file($path) || is_link($path)) {
            return false;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $firstLine = fgets($handle, strlen(self::HEADER) + 2);
        fclose($handle);
        if ($firstLine === false || rtrim($firstLine, "\r\n") !== self::HEADER) {
            return false;
        }

        return @unlink($path);
    }
}
