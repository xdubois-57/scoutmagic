<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File;

use Core\Photo\ImageVariantService;
use Core\Security\EncryptionService;

/**
 * Encrypts at rest, in place, one file `UploadHandler` wrote in clear
 * (issue #1733) — the migration of the documents that are now stored the
 * way `EncryptedFileStorageService` stores them.
 *
 * **In place: same file id, same `relative_path`.** Nothing else holds a
 * file's path (the rows that use it hold its id), so the only thing that
 * changes is what the bytes are and what `files.encrypted` says they are.
 * The old name keeps its extension (`….pdf`), which nothing reads: the
 * MIME type is in the row, and a file written encrypted from the start
 * ends in `.enc` only for whoever lists the directory.
 *
 * **Resumable at every step, never a window that loses a file.** The
 * ciphertext is written beside the file and renamed over it — a rename
 * within one directory is atomic, so the path holds either the plaintext
 * or the whole ciphertext, never half of one — and only then does the row
 * say `encrypted = 1`. A process killed between the two leaves ciphertext
 * under a row still marked plain; the next pass finds bytes that decrypt
 * and only sets the flag. During that instant a download would get the
 * ciphertext; the reverse order would have made it a 404 instead, for as
 * long. Either is a retry away, and neither loses anything.
 *
 * **What a plaintext file left behind goes too**: the image derivatives
 * (`ImageVariantService`) and the PDF's cached first page
 * (`PdfThumbnailCache`) are the document's content in clear, and once the
 * document is encrypted nothing may serve them — `FileController` already
 * never caches a thumbnail for an encrypted file.
 */
final class FileEncryptionMigrator
{
    public const ENCRYPTED = 'encrypted';
    public const ALREADY = 'already';
    public const MISSING = 'missing';
    public const TOO_LARGE = 'too_large';
    public const FAILED = 'failed';

    /**
     * Above this, the file stays as it is: `FileController` could not
     * serve it encrypted (an AES-GCM blob is decrypted whole in memory).
     */
    public const MAX_BYTES = EncryptedFileStorageService::MAX_SERVABLE_BYTES;

    public function __construct(
        private FileRepository $fileRepository,
        private EncryptionService $encryption,
        private string $storagePath
    ) {
    }

    /**
     * One of the class constants: what happened to the file. Never throws
     * for one file — a pass over hundreds must not stop on the first one
     * the disk refuses — except when the database itself refuses, which
     * stops the pass like any other task.
     */
    public function encrypt(int $fileId): string
    {
        $file = $this->fileRepository->findById($fileId);
        if ($file === null) {
            return self::MISSING;
        }
        if ($file->encrypted) {
            return self::ALREADY;
        }

        $path = $this->storagePath . '/' . $file->relativePath;
        $size = is_file($path) ? @filesize($path) : false;
        if ($size === false) {
            return self::MISSING;
        }
        // The cap is on the ciphertext, which carries the IV and the tag
        // besides the plaintext: a kilobyte of room is plenty.
        if ($size > self::MAX_BYTES - 1024) {
            return self::TOO_LARGE;
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            return self::FAILED;
        }

        try {
            // Already ciphertext: a pass killed after its rename and
            // before the row was updated.
            $plaintextSize = strlen($this->encryption->decrypt($bytes, 'file_storage'));
        } catch (\Throwable) {
            $plaintextSize = null;
        }

        if ($plaintextSize === null) {
            // The clear derivatives go BEFORE the rename, while the file is
            // still the document: a deletion the disk refuses leaves the
            // file and its row as they were, served correctly, and the
            // next pass tries again. After the rename the flag must follow
            // at once — a row marked plain over ciphertext would be served
            // as the document's bytes.
            if (!$this->forgetPlaintextDerivatives($file)) {
                return self::FAILED;
            }
            if (!$this->replaceWithCiphertext($path, $bytes)) {
                return self::FAILED;
            }
            $plaintextSize = strlen($bytes);
        }

        // The size the row keeps is the plaintext's, as
        // EncryptedFileStorageService::store() records it.
        if (!$this->fileRepository->markEncrypted($fileId, $plaintextSize)) {
            // Deleted while this pass held its bytes: the rename recreated
            // a path its owner had just removed, which nothing would find
            // again.
            @unlink($path);

            return self::MISSING;
        }
        // Once more after the flag, best effort: a thumbnail rendered from
        // the clear bytes just before may have been written since
        // (FileController reads the flag again before caching one, which
        // narrows that to the instant between its check and its write), and
        // a pass killed after its rename comes back here having deleted
        // nothing. The flag is never held back for it: ciphertext under a
        // row marked plain is the worse harm.
        $this->forgetPlaintextDerivatives($file);

        return self::ENCRYPTED;
    }

    private function replaceWithCiphertext(string $path, string $bytes): bool
    {
        try {
            $temporary = TemporaryFile::createIn(dirname($path), '.encrypting_');
        } catch (\RuntimeException) {
            return false;
        }

        $cipher = $this->encryption->encrypt($bytes, 'file_storage');
        // A short write (a full disk) returns a count, not false: only the whole
        // ciphertext may replace the plaintext.
        if (file_put_contents($temporary, $cipher) !== strlen($cipher)) {
            @unlink($temporary);

            return false;
        }
        // The same rights as the file it replaces: written by the cron's
        // user, read by the web server's.
        $permissions = @fileperms($path);
        if ($permissions !== false) {
            @chmod($temporary, $permissions & 0777);
        }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    /** True once none is left on disk. */
    private function forgetPlaintextDerivatives(FileRecord $file): bool
    {
        $paths = array_map(
            fn(string $derivative): string => $this->storagePath . '/' . $derivative,
            ImageVariantService::derivativeRelativePaths($file->relativePath)
        );
        $paths[] = PdfThumbnailCache::pathFor($this->storagePath, $file->id);

        $allGone = true;
        foreach ($paths as $path) {
            if (is_file($path) && !@unlink($path)) {
                $allGone = false;
            }
        }

        return $allGone;
    }
}
