<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File;

/**
 * A temporary directory created in a directory the caller chose, readable
 * by the account running the site and nobody else (issue #1581).
 *
 * The sibling of `TemporaryFile`, for what is several files: a restore's
 * safety copy kept aside while the tables are emptied, a video being
 * transcoded. `mkdir($path, 0755)` in the system's temporary directory
 * gave other accounts of a shared host a directory they could list and
 * read; here the mode is 0700, and the directory is checked to be where it
 * was asked for.
 */
final class TemporaryDirectory
{
    /**
     * The absolute path of a new, empty directory (mode 0700) in
     * `$directory`, which is created (0700) when absent.
     *
     * @throws \RuntimeException when the directory cannot be created there
     */
    public static function createIn(string $directory, string $prefix): string
    {
        $directory = rtrim($directory, '/');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the directory for a temporary directory.');
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $path = $directory . '/' . $prefix . bin2hex(random_bytes(8));
            if (@mkdir($path, 0700)) {
                // The umask may have narrowed the mode; it can never have
                // widened it, but the mode is stated, not assumed.
                @chmod($path, 0700);

                return $path;
            }
        }

        throw new \RuntimeException('Cannot create a temporary directory.');
    }

    /**
     * Removes what an interrupted run left in `$directory`: every file or
     * directory whose name starts with `$prefix` and that was last modified
     * more than `$maxAgeSeconds` ago, with its content.
     *
     * Under the system's temporary directory the operating system reaped
     * such leftovers; `storage/temp` is the site's own, counted against its
     * disk budget, so whoever creates files there sweeps its own prefix
     * (a download aborted by the client never reaches the code that would
     * have deleted its archive). Best effort: never throws.
     */
    public static function sweepOlderThan(string $directory, string $prefix, int $maxAgeSeconds): void
    {
        $limit = time() - $maxAgeSeconds;
        foreach (glob(rtrim($directory, '/') . '/' . $prefix . '*') ?: [] as $leftover) {
            if (is_link($leftover) || (int) @filemtime($leftover) >= $limit) {
                continue;
            }
            self::remove($leftover);
        }
    }

    private static function remove(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        // Never throws, as sweepOlderThan() promises: opening a directory that
        // a concurrent sweep has just removed raises, and neither caller
        // (a download, a video worker) may fail over a leftover.
        try {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? @rmdir((string) $item) : @unlink((string) $item);
            }
        } catch (\Throwable) {
            // Gone or unreadable: the next sweep tries again.
        }
        @rmdir($path);
    }
}
