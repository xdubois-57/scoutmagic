<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File;

class UploadHandler
{
    /** `files.original_name` is a VARCHAR(255): characters, under utf8mb4. */
    public const MAX_ORIGINAL_NAME = 255;

    /**
     * @param \Core\Storage\DiskBudget|null $diskBudget checked before the
     *        upload is written, so a file that would not fit is refused
     *        rather than truncated.
     *
     *        Nullable and trailing so a test can build this handler with
     *        no settings to read a quota from — and that convenience is
     *        exactly what makes a forgotten argument silent: it does not
     *        fail to compile, fail a test, or log anything, it just writes
     *        past a full quota. Two production sites were already wrong
     *        when this was first written, one of them a whole composition
     *        root (`public/scheduler-bootstrap.php`) that nobody had
     *        looked at. `Tests\Core\Storage\DiskBudgetWiringTest` now
     *        asserts over the source that no production construction of
     *        this class — or of `ChunkedUploadStore` or `BackupService` —
     *        omits it, with one named exception carrying its reason.
     */
    public function __construct(
        private FileRepository $fileRepository,
        private string $storagePath,
        private ?\Core\Storage\DiskBudget $diskBudget = null,
        /**
         * Where an upload asked to be encrypted at rest goes (issue
         * #1733): the service that stores finance receipts and member
         * documents. Nullable for the callers that never ask; one that
         * asks without it gets a LogicException, never a file in clear.
         */
        private ?EncryptedFileStorageService $encryptedStorage = null
    ) {
    }

    /**
     * Whether a stored file is still on this server's disk — the gallery
     * offers « Réessayer » on a failed media only while its original is
     * there to be processed again (#2148).
     */
    public function storedFileExists(int $fileId): bool
    {
        $file = $this->fileRepository->findById($fileId);

        return $file !== null && is_file($this->storagePath . '/' . $file->relativePath);
    }

    /**
     * Handle a file upload.
     *
     * @param array<string, mixed> $uploadedFile $_FILES entry
     * @param string $subDirectory Destination within storage/
     * @param array<string> $allowedMimes Allowed MIME types
     * @param int $maxSizeBytes Maximum file size
     * @param string $roleMin Access role for the file
     * @param string|null $moduleId Owning module
     * @param int|null $createdBy User account ID
     * @param string|null $ownerType Generic ownership-registry scoping
     *        (Core\File\FileOwnershipCheckerInterface, ARCHITECTURE.md
     *        §8.3) — narrows role_min further, never widens it. Both this
     *        and $ownerId are trailing/optional so every existing caller
     *        keeps behaving exactly as before.
     * @param int|null $ownerId
     * @param bool $reencodeImages False only for fresh pixels already
     *        validated and encoded by PhotoNormalizer. MIME, size and
     *        ownership checks still apply; the prepared bytes are kept.
     * @param bool $encryptAtRest True for a document that may carry
     *        personal data (issue #1733): a camp's documents, a booking's,
     *        a mailing's attachments, a received mail's. The checks are the
     *        same; the bytes are then stored by EncryptedFileStorageService
     *        (`files.encrypted = 1`) and never land in clear under their
     *        own directory. Photos stay in clear, by the maintainer's
     *        decision (SECURITY.md).
     * @return int File ID in the files table
     * @throws UploadException On validation failure
     * @throws \LogicException When encryption is asked of a handler built without its service
     */
    public function handle(
        array $uploadedFile,
        string $subDirectory,
        array $allowedMimes,
        int $maxSizeBytes,
        string $roleMin,
        ?string $moduleId = null,
        ?int $createdBy = null,
        ?string $ownerType = null,
        ?int $ownerId = null,
        bool $reencodeImages = true,
        bool $encryptAtRest = false
    ): int {
        if ($encryptAtRest && $this->encryptedStorage === null) {
            // A wiring mistake, and one that must not degrade into storing
            // the document in clear: refused before anything is read.
            throw new \LogicException('UploadHandler asked to encrypt without an EncryptedFileStorageService.');
        }

        // Validate file exists and no upload error
        if (empty($uploadedFile['tmp_name']) || !is_string($uploadedFile['tmp_name'])) {
            throw new UploadException('Aucun fichier n\'a été envoyé.');
        }

        $tmpName = $uploadedFile['tmp_name'];
        $error = (int) ($uploadedFile['error'] ?? UPLOAD_ERR_OK);

        if ($error !== UPLOAD_ERR_OK) {
            throw new UploadException('Erreur lors de l\'envoi du fichier (code ' . $error . ').');
        }

        // Check file size
        $size = (int) ($uploadedFile['size'] ?? 0);
        if ($size > $maxSizeBytes) {
            $maxMb = round($maxSizeBytes / 1024 / 1024, 1);
            throw new UploadException("Le fichier dépasse la taille maximale autorisée ({$maxMb} Mo).");
        }

        // Room for the supplied bytes before a byte is written. A caller
        // keeping an already processed image supplies its final size.
        //
        // Re-stated as an UploadException rather than let through:
        // eighteen call sites across core and six modules catch
        // UploadException and nothing else, so a different type here would
        // turn a full disk into a 500 on every upload surface in the site
        // at once. The sentence is written HERE and the cause travels as
        // $previous with the exact shortfall in it (AGENTS.md § Exception
        // messages that reach a visitor) — never $e->getMessage() folded
        // into a new message.
        try {
            $this->diskBudget?->ensureRoom($size);
        } catch (\Core\Storage\InsufficientDiskSpaceException $e) {
            throw new UploadException(
                'L\'espace disque disponible ne suffit pas pour enregistrer ce fichier. Supprimez des photos '
                . 'ou des sauvegardes, puis réessayez.',
                0,
                $e
            );
        }

        // Check true MIME type
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tmpName);

        if ($mimeType === false || !in_array($mimeType, $allowedMimes, true)) {
            throw new UploadException('Type de fichier non autorisé (' . ($mimeType ?: 'inconnu') . ').');
        }

        // Generate random filename. An upload to be encrypted is processed
        // in `storage/temp/` instead, and only its ciphertext reaches the
        // module's directory.
        $extension = $this->extensionFromMime($mimeType);
        $randomName = bin2hex(random_bytes(16)) . '.' . $extension;
        $relativePath = $subDirectory . '/' . $randomName;
        if ($encryptAtRest) {
            try {
                $targetPath = TemporaryFile::createIn(
                    $this->storagePath . '/temp',
                    PlainFileCopies::UPLOAD_PREFIX
                );
            } catch (\RuntimeException $e) {
                throw new UploadException('Impossible de déplacer le fichier.', 0, $e);
            }
        } else {
            $targetDir = $this->storagePath . '/' . $subDirectory;
            $targetPath = $targetDir . '/' . $randomName;

            // Create directory if needed
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0755, true);
            }
        }

        try {
            // Strip EXIF from images by re-encoding
            if ($reencodeImages && in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                $this->stripExifAndSave($tmpName, $targetPath, $mimeType);
            } else {
                // Move file
                if (!$this->moveFile($tmpName, $targetPath)) {
                    // A copy cut short leaves part of the file behind.
                    @unlink($targetPath);
                    throw new UploadException('Impossible de déplacer le fichier.');
                }
            }
        } catch (\Throwable $e) {
            if ($encryptAtRest) {
                @unlink($targetPath);
            }
            throw $e;
        }

        if ($encryptAtRest) {
            return $this->storeEncrypted(
                $targetPath,
                (string) ($uploadedFile['name'] ?? 'file'),
                $mimeType,
                $subDirectory,
                $roleMin,
                $moduleId,
                $createdBy,
                $ownerType,
                $ownerId
            );
        }

        $originalName = self::boundedOriginalName((string) ($uploadedFile['name'] ?? 'file'));
        $finalSize = (int) filesize($targetPath);

        // The bytes are in storage/ already, and a row the database refuses
        // would leave them there with nothing pointing at them (issue
        // #1466): removed before the failure goes on, whatever it is.
        try {
            return $this->fileRepository->create(
                $relativePath,
                $originalName,
                $mimeType,
                $finalSize,
                $roleMin,
                $moduleId,
                $createdBy,
                false,
                null,
                $ownerType,
                $ownerId
            );
        } catch (\Throwable $e) {
            @unlink($targetPath);
            throw $e;
        }
    }

    /**
     * The processed upload, encrypted into the module's directory by
     * EncryptedFileStorageService; the plaintext in `storage/temp/` goes
     * whatever happens.
     */
    private function storeEncrypted(
        string $plainPath,
        string $originalName,
        string $mimeType,
        string $subDirectory,
        string $roleMin,
        ?string $moduleId,
        ?int $createdBy,
        ?string $ownerType,
        ?int $ownerId
    ): int {
        try {
            $content = @file_get_contents($plainPath);
            if ($content === false || $this->encryptedStorage === null) {
                throw new UploadException('Impossible de déplacer le fichier.');
            }

            try {
                return $this->encryptedStorage->store(
                    $content,
                    $mimeType,
                    self::boundedOriginalName($originalName),
                    $subDirectory,
                    $roleMin,
                    $moduleId,
                    $createdBy,
                    null,
                    $ownerType,
                    $ownerId
                );
            } catch (\PDOException $e) {
                // The database's own failure stays what it is: callers
                // retry on a lost connection (MailboxSyncService).
                throw $e;
            } catch (\RuntimeException $e) {
                // A storage directory the disk refuses: the same refusal as
                // an unencrypted upload that could not be moved, which every
                // upload screen already answers.
                throw new UploadException('Impossible d\'enregistrer le fichier sur le serveur.', 0, $e);
            }
        } finally {
            @unlink($plainPath);
        }
    }

    /**
     * The name a `files` row keeps (issue #1466): valid UTF-8, a base name
     * without control characters, at most `MAX_ORIGINAL_NAME` characters —
     * `files.original_name` is a `VARCHAR(255)`, and a sender, a browser or
     * a ZIP can supply any name at all. A name cut short keeps its
     * extension, which is what a person downloading it needs to open it.
     *
     * Invisible format characters go — the direction controls first, which
     * make a name read as something it is not — except the two joiners
     * U+200C and U+200D: Persian and several Indic scripts spell with them,
     * and emoji sequences hold together by them (issue #1993).
     */
    public static function boundedOriginalName(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}]/u', '', $name));
        $name = self::cutToTheColumn($name);

        // Joiners alone would be a name nobody can see, whether it was sent
        // that way or the cut left only them.
        return preg_replace('/[\x{200C}\x{200D}\s]/u', '', $name) === '' ? 'file' : $name;
    }

    /** At most `MAX_ORIGINAL_NAME` characters, the extension kept. */
    private static function cutToTheColumn(string $name): string
    {
        if (mb_strlen($name, 'UTF-8') <= self::MAX_ORIGINAL_NAME) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension !== '' && mb_strlen($extension, 'UTF-8') <= 10 ? '.' . $extension : '';
        $stem = $suffix !== '' ? mb_substr($name, 0, -mb_strlen($suffix, 'UTF-8'), 'UTF-8') : $name;

        return mb_substr($stem, 0, self::MAX_ORIGINAL_NAME - mb_strlen($suffix, 'UTF-8'), 'UTF-8') . $suffix;
    }

    /**
     * Strip EXIF metadata by re-encoding the image via GD.
     */
    private function stripExifAndSave(string $source, string $target, string $mimeType): void
    {
        // Reject a decompression bomb before GD allocates width×height×4 bytes
        // for it (audit M7). Surfaced as an UploadException so /upload reports
        // it like any other rejected file rather than 500-ing.
        try {
            \Core\Image\ImageDimensionGuard::assertWithinCeilingFromPath($source);
        } catch (\Core\Image\ImageDimensionException $e) {
            throw new UploadException($e->getMessage(), 0, $e);
        }

        $image = match ($mimeType) {
            'image/jpeg' => @imagecreatefromjpeg($source),
            'image/png' => @imagecreatefrompng($source),
            'image/webp' => @imagecreatefromwebp($source),
            'image/gif' => @imagecreatefromgif($source),
            default => false,
        };

        if ($image === false) {
            // Fallback: just move the file as-is
            if (!$this->moveFile($source, $target)) {
                throw new UploadException('Impossible de traiter l\'image.');
            }
            return;
        }

        // Bake the EXIF orientation (phone cameras store portrait shots as
        // landscape pixels + an Orientation tag) into the pixels themselves
        // before EXIF gets stripped below — otherwise the tag that would
        // have told a browser to auto-rotate the photo is gone and the
        // image is stuck sideways. Same pattern as the dedicated processors
        // (Core\Photo\SectionPhotoProcessor and friends), needed here too
        // since member_photo/age_branch_logo uploads come straight through
        // this generic path with no processor of their own.
        $image = $this->correctOrientation($image, $source, $mimeType);

        // No default arm: an $image exists only for the four types the
        // match above decodes, so any other one already left by the fallback.
        $result = match ($mimeType) {
            'image/jpeg' => imagejpeg($image, $target, 90),
            'image/png' => imagepng($image, $target),
            'image/webp' => imagewebp($image, $target, 90),
            'image/gif' => imagegif($image, $target),
        };

        imagedestroy($image);

        if (!$result) {
            throw new UploadException('Impossible de sauvegarder l\'image.');
        }
    }

    /**
     * @return \GdImage
     */
    private function correctOrientation(\GdImage $image, string $source, string $mimeType)
    {
        if ($mimeType !== 'image/jpeg' || !function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($source);
        $orientation = $exif['Orientation'] ?? 1;

        return match ($orientation) {
            3 => imagerotate($image, 180, 0) ?: $image,
            6 => imagerotate($image, -90, 0) ?: $image,
            8 => imagerotate($image, 90, 0) ?: $image,
            default => $image,
        };
    }

    /**
     * Move an uploaded file (or copy in tests).
     */
    protected function moveFile(string $from, string $to): bool
    {
        if (is_uploaded_file($from)) {
            return move_uploaded_file($from, $to);
        }
        // For tests: just copy the file
        return copy($from, $to);
    }

    private function extensionFromMime(string $mimeType): string
    {
        return match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            default => 'bin',
        };
    }
}
