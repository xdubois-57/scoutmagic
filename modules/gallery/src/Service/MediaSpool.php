<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Service;

use Core\File\TemporaryDirectory;
use Core\File\TemporaryFile;
use Core\Storage\Location\Backend\StorageBackendInterface;
use Core\Storage\Location\FileTransfer;

/**
 * A stored media brought to a working file, read in slices, rather than
 * into a PHP string (#2148): a 900 MB film from an object storage was the
 * whole film in memory, past any `memory_limit` of a shared host.
 *
 * The file goes in `storage/temp`; whoever takes it deletes it — a
 * Response through `setBodyFile($path, true)`, a task in its `finally`.
 * What an interrupted request left there is swept after six hours, on the
 * next call.
 */
final class MediaSpool
{
    public const PREFIX = 'gallery_media_';

    private const LEFTOVER_MAX_AGE_SECONDS = 6 * 3600;

    /**
     * @return string|null the working file, or null when the object cannot
     *                     be read or the file written — nothing is left behind
     */
    public static function toTemporaryFile(StorageBackendInterface $backend, string $key, string $directory): ?string
    {
        TemporaryDirectory::sweepOlderThan($directory, self::PREFIX, self::LEFTOVER_MAX_AGE_SECONDS);
        try {
            $path = TemporaryFile::createIn($directory, self::PREFIX);
        } catch (\RuntimeException) {
            return null;
        }

        try {
            FileTransfer::download($backend, $key, $path);
            @chmod($path, 0600);

            return $path;
        } catch (\RuntimeException) {
            @unlink($path);

            return null;
        }
    }
}
