<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File;

/**
 * A readable plaintext path for a stored file, whichever way it is stored
 * (issue #1733).
 *
 * Most readers want the bytes, and Core\File\StoredFileReader::read()
 * gives them. Some need a PATH: a mail attachment
 * (`Core\Mail\MailService` takes `['path' => …]`), a `hash_file()`, a PDF
 * importer that opens a file by name. For a file written by
 * `UploadHandler` without encryption the path is the file itself; for an
 * encrypted one it is a decrypted copy under `storage/temp/`, made on
 * first request, kept for as long as this object lives, and removed by
 * release() — or by the destructor, for a caller that forgot.
 *
 * **A copy is plaintext personal data on disk, so it is short-lived by
 * construction.** One instance belongs to one unit of work (a request, a
 * mailing batch, a cron task), never to a long-lived service registry;
 * a copy a killed process could not remove is swept by the next instance
 * that makes one (older than STALE_AFTER_SECONDS, matched by its own
 * prefix and nothing else in `storage/temp/`).
 *
 * Never a path into the storage directory for an encrypted file, and
 * never a guess: the `files.encrypted` column decides, as everywhere.
 */
final class PlainFileCopies
{
    public const PREFIX = 'plain_copy_';
    public const STALE_AFTER_SECONDS = 3600;

    /** @var array<int, string> file id => decrypted copy */
    private array $copies = [];

    private bool $swept = false;

    public function __construct(
        private FileRepository $fileRepository,
        private EncryptedFileStorageService $encryptedStorage,
        private string $storagePath
    ) {
    }

    public function __destruct()
    {
        $this->release();
    }

    /**
     * The absolute path of a readable plaintext copy of the file, or null
     * when it is unknown, missing from disk or cannot be decrypted.
     */
    public function pathOf(int $fileId): ?string
    {
        if (isset($this->copies[$fileId])) {
            return $this->copies[$fileId];
        }

        $file = $this->fileRepository->findById($fileId);
        if ($file === null) {
            return null;
        }

        if (!$file->encrypted) {
            $path = $this->storagePath . '/' . $file->relativePath;

            return is_file($path) ? $path : null;
        }

        try {
            $content = $this->encryptedStorage->retrieve($fileId);
        } catch (\Throwable) {
            return null;
        }

        $directory = $this->storagePath . '/temp';
        $this->sweepStale($directory);
        $path = TemporaryFile::createIn($directory, self::PREFIX);
        if (file_put_contents($path, $content) === false) {
            @unlink($path);

            return null;
        }
        $this->copies[$fileId] = $path;

        return $path;
    }

    /** Whether the file's bytes are on disk — without decrypting anything. */
    public function exists(int $fileId): bool
    {
        $file = $this->fileRepository->findById($fileId);

        return $file !== null && is_file($this->storagePath . '/' . $file->relativePath);
    }

    /** Removes every decrypted copy this instance made. Safe to call twice. */
    public function release(): void
    {
        foreach ($this->copies as $path) {
            @unlink($path);
        }
        $this->copies = [];
    }

    /**
     * Copies left behind by a process that died before its release():
     * once per instance, only this class's own prefix, only past the hour
     * no unit of work comes near.
     */
    private function sweepStale(string $directory): void
    {
        if ($this->swept) {
            return;
        }
        $this->swept = true;

        $cutoff = time() - self::STALE_AFTER_SECONDS;
        foreach (glob($directory . '/' . self::PREFIX . '*') ?: [] as $stale) {
            $modified = @filemtime($stale);
            if ($modified !== false && $modified < $cutoff) {
                @unlink($stale);
            }
        }
    }
}
