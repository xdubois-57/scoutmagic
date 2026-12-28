<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Storage\Location;

use Core\Storage\Location\Backend\RangeReadableBackend;
use Core\Storage\Location\Backend\ResumableUploadBackend;
use Core\Storage\Location\Backend\StorageBackendInterface;
use Core\Storage\Location\Backend\StreamWritableBackend;

/**
 * Moving a file between this server's disk and a storage location without
 * ever holding it in memory (#2148).
 *
 * `put()` and `get()` take and return the whole object as a string. A
 * 155 MB rendition through them was « Allowed memory size exhausted » on
 * the 128 MB `memory_limit` shared hosting still ships, and the fatal took
 * the scheduler pass down with it. Everything that moves a video goes
 * through here instead:
 *
 * - **writing** ({@see upload()}): in slices appended at the destination
 *   when the storage can be appended to ({@see ResumableUploadBackend}:
 *   the local disk, Drive), otherwise as a stream handed to the client
 *   ({@see StreamWritableBackend}: S3, WebDAV). On the local disk the file
 *   is assembled beside its name and renamed into place, so an interrupted
 *   write never leaves a truncated file under the real name;
 * - **reading** ({@see download()}, {@see md5()}): in slices
 *   ({@see RangeReadableBackend}), which every storage type offers.
 *
 * At most {@see CHUNK_BYTES} of a file is in memory at a time. A storage
 * offering none of these ways only takes files up to
 * {@see IN_MEMORY_LIMIT_BYTES}, the one size it is safe to hold whole.
 */
final class FileTransfer
{
    /** How much is read or appended at a time: 8 MiB. */
    public const CHUNK_BYTES = 8 * 1024 * 1024;

    /** The largest file ever held whole, for a storage with no other way: 16 MiB. */
    public const IN_MEMORY_LIMIT_BYTES = 16 * 1024 * 1024;

    /**
     * Stores the local file at $localPath under $key.
     *
     * @throws \RuntimeException when the file cannot be read or stored
     */
    public static function upload(
        StorageBackendInterface $backend,
        string $key,
        string $localPath,
        string $mimeType
    ): void {
        $size = is_file($localPath) ? filesize($localPath) : false;
        if ($size === false) {
            throw new \RuntimeException("Local file could not be read for: {$key}");
        }

        if ($backend instanceof ResumableUploadBackend) {
            self::uploadInSlices($backend, $key, $localPath, $size, $mimeType);

            return;
        }

        if ($backend instanceof StreamWritableBackend) {
            $stream = self::open($localPath, $key);
            try {
                $backend->putStream($key, $stream, $size, $mimeType);
            } finally {
                fclose($stream);
            }

            return;
        }

        if ($size > self::IN_MEMORY_LIMIT_BYTES) {
            throw new \RuntimeException("Storage cannot receive a file this large without memory: {$key}");
        }
        $contents = file_get_contents($localPath);
        if ($contents === false) {
            throw new \RuntimeException("Local file could not be read for: {$key}");
        }
        $backend->put($key, $contents, $mimeType);
    }

    /**
     * Writes the object $key to the local file $localPath, replaced whole:
     * the bytes go to a file beside it, renamed into place once complete.
     *
     * @return int the number of bytes written
     * @throws \RuntimeException when the object cannot be read or the file written
     */
    public static function download(StorageBackendInterface $backend, string $key, string $localPath): int
    {
        $partial = $localPath . '.partial-' . bin2hex(random_bytes(4));
        $out = @fopen($partial, 'wb');
        if ($out === false) {
            throw new \RuntimeException("Local file could not be created for: {$key}");
        }

        try {
            $written = 0;
            self::readInSlices($backend, $key, function (string $slice) use ($out, $key, &$written): void {
                if (fwrite($out, $slice) !== strlen($slice)) {
                    throw new \RuntimeException("Local file could not be written for: {$key}");
                }
                $written += strlen($slice);
            });
            if (!fclose($out)) {
                throw new \RuntimeException("Local file could not be written for: {$key}");
            }
            $out = null;
            if (!@rename($partial, $localPath)) {
                throw new \RuntimeException("Local file could not be put in place for: {$key}");
            }

            return $written;
        } finally {
            if ($out !== null) {
                fclose($out);
            }
            if (is_file($partial)) {
                @unlink($partial);
            }
        }
    }

    /**
     * The MD5 of the object $key, computed as it is read in slices.
     *
     * @throws \RuntimeException when the object cannot be read
     */
    public static function md5(StorageBackendInterface $backend, string $key): string
    {
        $local = $backend->localPath($key);
        if ($local !== null) {
            $digest = md5_file($local);
            if ($digest === false) {
                throw new \RuntimeException("Stored file could not be read: {$key}");
            }

            return $digest;
        }

        $context = hash_init('md5');
        self::readInSlices($backend, $key, static function (string $slice) use ($context): void {
            hash_update($context, $slice);
        });

        return hash_final($context);
    }

    /**
     * @param ResumableUploadBackend&StorageBackendInterface $backend
     */
    private static function uploadInSlices(
        ResumableUploadBackend $backend,
        string $key,
        string $localPath,
        int $size,
        string $mimeType
    ): void {
        $in = self::open($localPath, $key);
        try {
            // A fresh write, never a resumed one: beginPartial() drops what
            // an interrupted earlier write left.
            $backend->beginPartial($key, $size);
            if ($size === 0) {
                $backend->appendToPartial($key, '');
            }
            $sent = 0;
            while ($sent < $size) {
                $slice = fread($in, self::CHUNK_BYTES);
                if ($slice === false || $slice === '') {
                    throw new \RuntimeException("Local file ended early for: {$key}");
                }
                $backend->appendToPartial($key, $slice);
                $sent += strlen($slice);
            }
            $backend->promotePartial($key, $mimeType);
        } catch (\Throwable $e) {
            try {
                $backend->discardPartial($key);
            } catch (\Throwable) {
                // The write already failed; that is what is reported.
            }

            throw $e;
        } finally {
            fclose($in);
        }
    }

    /**
     * Hands $key to $consume slice by slice.
     *
     * @param callable(string): void $consume
     */
    private static function readInSlices(StorageBackendInterface $backend, string $key, callable $consume): void
    {
        $local = $backend->localPath($key);
        if ($local !== null) {
            $in = self::open($local, $key);
            try {
                while (!feof($in)) {
                    $slice = fread($in, self::CHUNK_BYTES);
                    if ($slice === false) {
                        throw new \RuntimeException("Stored file could not be read: {$key}");
                    }
                    if ($slice !== '') {
                        $consume($slice);
                    }
                }
            } finally {
                fclose($in);
            }

            return;
        }

        $size = $backend->size($key);
        if ($size === null) {
            throw new \RuntimeException("Stored file size could not be read: {$key}");
        }

        if ($backend instanceof RangeReadableBackend) {
            $offset = 0;
            while ($offset < $size) {
                $slice = $backend->getRange($key, $offset, min(self::CHUNK_BYTES, $size - $offset));
                if ($slice === '') {
                    throw new \RuntimeException("Stored file ended early: {$key}");
                }
                $consume($slice);
                $offset += strlen($slice);
            }

            return;
        }

        if ($size > self::IN_MEMORY_LIMIT_BYTES) {
            throw new \RuntimeException("Storage cannot be read in slices: {$key}");
        }
        $consume($backend->get($key));
    }

    /** @return resource */
    private static function open(string $path, string $key)
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException("Local file could not be read for: {$key}");
        }

        return $handle;
    }
}
