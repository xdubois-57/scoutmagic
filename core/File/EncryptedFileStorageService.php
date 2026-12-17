<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File;

use Core\Security\EncryptionService;
use Core\Security\Role;

/**
 * Generic encrypted-at-rest file storage, built on top of the same
 * files table and master key as everything else (Core\Security\
 * EncryptionService) — not specific to any module. A file stored here is
 * never written to disk in plaintext; FileController::serve() decrypts
 * on the way out for any FileRecord with encrypted = true.
 *
 * store() takes more than the bare (content, mimeType) a minimal
 * interface would suggest, because the files table's original_name and
 * role_min columns are NOT NULL — there is no way to create a valid
 * FileRecord without them.
 */
class EncryptedFileStorageService
{
    /**
     * The largest encrypted file this site will hand out: an AES-256-GCM
     * blob authenticates the whole file against a single tag, so it is
     * decrypted whole in memory to be served (audit M10). Read by
     * `FileController` before it decrypts, and by
     * `FileEncryptionMigrator`, which leaves a larger file as it is
     * rather than make it unservable.
     */
    public const MAX_SERVABLE_BYTES = 128 * 1024 * 1024;

    private const EXTENSION_BY_MIME = [
        'application/pdf' => 'pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/msword' => 'doc',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
        'application/vnd.oasis.opendocument.presentation' => 'odp',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function __construct(
        private FileRepository $fileRepository,
        private EncryptionService $encryption,
        private string $storagePath
    ) {
    }

    /**
     * Encrypts $content and writes it under $subDirectory (relative to
     * the storage root), then registers a FileRecord with
     * encrypted = true. Returns the new file_id.
     */
    public function store(
        string $content,
        string $mimeType,
        string $originalName,
        string $subDirectory,
        string $roleMin,
        ?string $moduleId = null,
        ?int $createdBy = null,
        ?int $ownerMemberId = null,
        ?string $ownerType = null,
        ?int $ownerId = null
    ): int {
        $extension = self::EXTENSION_BY_MIME[$mimeType] ?? 'bin';
        $randomName = bin2hex(random_bytes(16)) . '.' . $extension . '.enc';
        $relativePath = $subDirectory . '/' . $randomName;
        $targetDir = $this->storagePath . '/' . $subDirectory;

        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $encrypted = $this->encryption->encrypt($content, 'file_storage');
        if (file_put_contents($this->storagePath . '/' . $relativePath, $encrypted) === false) {
            throw new \RuntimeException('Impossible d\'écrire le fichier chiffré sur le disque.');
        }

        // A row the database refuses would leave the blob with nothing
        // pointing at it — the orphan UploadHandler stopped leaving in
        // issue #1466, and which every encrypted upload now goes through
        // here (issue #1733).
        try {
            return $this->fileRepository->create(
                $relativePath,
                $originalName,
                $mimeType,
                strlen($content),
                $roleMin,
                $moduleId,
                $createdBy,
                true,
                $ownerMemberId,
                $ownerType,
                $ownerId
            );
        } catch (\Throwable $e) {
            @unlink($this->storagePath . '/' . $relativePath);
            throw $e;
        }
    }

    /**
     * Decrypts and returns a stored file's content.
     *
     * @throws \RuntimeException if the file record or the file on disk is missing
     */
    public function retrieve(int $fileId): string
    {
        $file = $this->fileRepository->findById($fileId);
        if ($file === null) {
            throw new \RuntimeException("Fichier {$fileId} introuvable.");
        }

        $path = $this->storagePath . '/' . $file->relativePath;
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("Fichier {$fileId} illisible sur le disque.");
        }

        return $this->encryption->decrypt($raw, 'file_storage');
    }

    /**
     * The plaintext of bytes read from a file whose row still says « in
     * clear », when those bytes are in fact this service's ciphertext: the
     * migration renames its blob over the file before it sets the flag, and
     * a pass killed in between leaves it so until the next one (issue
     * #1733). Null for bytes that do not decrypt, which are the file itself:
     * AES-GCM authenticates, so plaintext is never mistaken for a blob.
     */
    public function plaintextIfBlob(string $bytes): ?string
    {
        try {
            return $this->encryption->decrypt($bytes, 'file_storage');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether the row says the file is encrypted NOW — for a reader that
     * loaded the record earlier and is about to derive something in clear
     * from it (FileController's thumbnail cache, issue #1733).
     */
    public function isStoredEncrypted(int $fileId): bool
    {
        return $this->fileRepository->findById($fileId)?->encrypted === true;
    }

    /**
     * Encrypts, where it lies, a file stored in clear — what the background
     * migration does, for a caller that cannot wait for it (a rental photo
     * reclassified as a document, issue #1733). One of the
     * FileEncryptionMigrator outcomes.
     */
    public function encryptInPlace(int $fileId): string
    {
        return (new FileEncryptionMigrator($this->fileRepository, $this->encryption, $this->storagePath))
            ->encrypt($fileId);
    }

    /**
     * Swaps a stored file's content in place — same file id and
     * relative_path, re-encrypted, size_bytes updated. Used by the PDF
     * compression background task (Core\Member\Task\
     * CompressSectionDocumentHandler): the document keeps pointing at the
     * same file_id throughout, so nothing referencing it needs to change.
     *
     * @throws \RuntimeException if the file record is missing or the disk write fails
     */
    public function replace(int $fileId, string $newContent): void
    {
        $file = $this->fileRepository->findById($fileId);
        if ($file === null) {
            throw new \RuntimeException("Fichier {$fileId} introuvable.");
        }

        $encrypted = $this->encryption->encrypt($newContent, 'file_storage');
        if (file_put_contents($this->storagePath . '/' . $file->relativePath, $encrypted) === false) {
            throw new \RuntimeException('Impossible d\'écrire le fichier chiffré sur le disque.');
        }

        $this->fileRepository->updateSizeBytes($fileId, strlen($newContent));
    }

    /**
     * Attaches the generic polymorphic ownership marker
     * (`files.owner_type` / `owner_id`) to an already-stored file.
     *
     * A separate step because the owner sometimes only exists once the
     * transaction that creates it has committed — the Desk import's kept
     * CSV is written before its `import_journal` row (a blob written
     * inside a transaction survives its rollback; a row does not), so the
     * id it belongs to is not known at `store()` time.
     */
    public function assignOwner(int $fileId, string $ownerType, int $ownerId): void
    {
        $this->fileRepository->updateOwner($fileId, $ownerType, $ownerId);
    }

    /**
     * Removes both the encrypted file on disk and its FileRecord. Unlike
     * finance_attachments (which are only ever archived), this is a real
     * deletion — callers that need "never truly delete" semantics
     * (Modules\Finance\Service\ReceiptService) simply never call this for
     * an active attachment.
     *
     * The blob goes first, so this is only for a file nothing else points
     * at: a row that refuses to go (a foreign key) leaves a record whose
     * bytes are already gone. A caller that must delete other rows first,
     * inside a transaction, takes the record, deletes the rows, and calls
     * deleteBlob() once they are committed.
     *
     * When the blob itself cannot be removed, the record is KEPT and
     * {@see StoredFileNotRemovedException} is thrown (issue #1705): a
     * record that went with a file that stayed would leave encrypted bytes
     * nothing references and nothing will ever delete — an erasure the
     * caller believes done. A caller that cleans up after another failure
     * and must not replace it uses {@see tryDelete()}; a purge that runs
     * again on its next pass lets the exception stop that file only.
     *
     * @throws StoredFileNotRemovedException the bytes are still on the disk
     */
    public function delete(int $fileId): void
    {
        $file = $this->fileRepository->findById($fileId);
        if ($file === null) {
            return;
        }

        $this->deleteBlob($file);
        $this->fileRepository->delete($fileId);
    }

    /**
     * {@see delete()} for the cleanup that follows another failure, which
     * must not replace it: returns false instead of throwing when the bytes
     * could not be removed, and the record is kept then too — so the file
     * stays findable, which a swallowed failure would not have left. A file
     * its caller no longer references is no longer for anyone to download:
     * the kept record's access floor is raised to the highest role.
     *
     * @return bool true when nothing of the file remains (or none was named)
     */
    public function tryDelete(int $fileId): bool
    {
        try {
            $this->delete($fileId);
        } catch (StoredFileNotRemovedException) {
            $this->withdraw($fileId);

            return false;
        }

        return true;
    }

    /**
     * Unlinks the encrypted file on disk and leaves its FileRecord alone.
     * Not an error when the blob is already gone.
     *
     * @throws StoredFileNotRemovedException the bytes are still there once
     *         the attempt is made (what the `unlink` answered is not
     *         trusted, only what is left on the disk), or the directory
     *         that holds them cannot be searched, so that their absence
     *         cannot be told from a refusal to look
     */
    public function deleteBlob(FileRecord $file): void
    {
        $path = $this->storagePath . '/' . $file->relativePath;
        if (!is_file($path)) {
            if (!$this->absenceIsConfirmed($path)) {
                throw new StoredFileNotRemovedException();
            }

            return;
        }

        @unlink($path);
        clearstatcache(true, $path);
        // « Gone » is believed only when the directory can still be searched:
        // a refusal followed by a directory that lost its search right
        // answers « no such file » for bytes that are still there.
        if (file_exists($path) || !$this->absenceIsConfirmed($path)) {
            throw new StoredFileNotRemovedException();
        }
    }

    /**
     * Whether « no such file » can be believed: PHP answers false to
     * `is_file()` both for a file that is not there and for one inside a
     * directory the process may not search. The nearest directory that does
     * exist must be searchable for the first answer to be the true one.
     */
    private function absenceIsConfirmed(string $path): bool
    {
        $directory = dirname($path);
        while (!is_dir($directory)) {
            $parent = dirname($directory);
            if ($parent === $directory) {
                return true;
            }
            $directory = $parent;
        }

        return is_executable($directory);
    }

    /**
     * What a record whose bytes could not be removed may still be used for:
     * nothing but a retry. Its reference is gone, so nobody has a reason to
     * download it — least of all the member it was scoped to — and the
     * floor is raised to the highest role, which every other check
     * (owner scoping, the registry) comes after (issue #1705).
     */
    private function withdraw(int $fileId): void
    {
        try {
            $this->fileRepository->updateRoleMin($fileId, Role::SUPERADMIN->value);
        } catch (\PDOException) {
            // The bytes and the record are kept either way; the caller has
            // been told, and there is nothing more to do from here.
        }
    }
}
