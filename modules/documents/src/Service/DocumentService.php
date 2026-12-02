<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Documents\Service;

use Core\Config\AppClock;
use Core\Config\SettingService;
use Core\File\AttachedFileRemover;
use Core\File\FileRepository;
use Core\File\UploadException;
use Core\File\UploadHandler;
use Core\Journal\JournalService;
use Core\Page\TextPageService;
use Core\Pdf\PdfCompressor;
use Core\Scheduler\SchedulerService;
use Core\Security\Role;
use Core\Service\DateInput;
use Core\System\CronExecutionFacts;
use Modules\Documents\File\DocumentFileOwnershipChecker;
use Modules\Documents\Repository\Document;
use Modules\Documents\Repository\DocumentRepository;
use Modules\Documents\Repository\DocumentVersion;
use Modules\Documents\Repository\DocumentVersionRepository;

/**
 * The unit's shared documents: what a reader may see, and what the chef
 * d'unité may change.
 *
 * **The module never serves bytes.** A document is a title, a visibility
 * and a pointer to a `files` row; the file itself is downloaded through
 * /files/{id}, where FileAccessGuard enforces the role_min this class
 * keeps in step with the visibility (SECURITY.md §6). Every write that
 * changes the visibility or the file therefore re-derives that role_min
 * here — a document whose list entry and file disagreed would be exactly
 * the silent hole §6 exists to prevent.
 */
class DocumentService
{
    /**
     * Every document type the unit is likely to share: office files,
     * OpenDocument, plain text, and images. Checked on the REAL MIME type
     * by UploadHandler, never on the extension. No archives and no
     * executables: nothing a parent should be asked to open blind.
     */
    public const ALLOWED_MIMES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
        'text/plain',
        'text/csv',
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    public const MAX_BYTES = 25 * 1024 * 1024;

    public const TITLE_MAX_LENGTH = 200;
    public const DESCRIPTION_MAX_LENGTH = 1000;

    /** The background task that compresses a PDF in the cron's PHP (#804). */
    public const COMPRESS_TASK = 'compress_document';

    /** Where UploadHandler writes, under storage/. */
    private const STORAGE_SUBDIRECTORY = 'documents';

    /**
     * Bytes of randomness in an unlisted document's address: twelve hex
     * characters, 48 bits — enough that the address cannot be found by
     * trying, short enough to survive being read out over the phone.
     */
    private const UNLISTED_SLUG_RANDOM_BYTES = 6;

    /** `documents.slug` is VARCHAR(190); the suffixes need room under it. */
    private const SLUG_MAX_LENGTH = 150;

    /**
     * Past versions kept per document, the current one not counted
     * (roadmap D7): the sixth replacement deletes the first version.
     * A count rather than a duration — see the chantier journal for why
     * five versions do not mean the same thing for every document.
     */
    public const KEPT_VERSIONS = 5;

    /**
     * The role a past version's file is raised to, whatever the document's
     * visibility: a correction only corrects if the version it replaces
     * stops being downloadable from the links that already went out.
     */
    private const PAST_VERSION_ROLE = 'admin';

    public function __construct(
        private DocumentRepository $repository,
        private DocumentVersionRepository $versions,
        private UploadHandler $uploadHandler,
        private FileRepository $fileRepository,
        private AttachedFileRemover $fileRemover,
        private JournalService $journalService,
        private string $storagePath,
        private ?PdfCompressor $pdfCompressor = null,
        private ?SchedulerService $scheduler = null,
        private ?SettingService $settings = null
    ) {
    }

    /**
     * Every document, for the management screen.
     *
     * @return list<Document>
     */
    public function all(): array
    {
        return $this->repository->findAll();
    }

    public function findById(int $id): ?Document
    {
        return $this->repository->findById($id);
    }

    public function findBySlug(string $slug): ?Document
    {
        return $this->repository->findBySlug($slug);
    }

    /**
     * What the public page shows to a reader holding $role, and how many
     * listed documents it keeps from them.
     *
     * An unlisted document is neither shown nor counted: counting it
     * would tell every member that something unlisted exists.
     *
     * @return array{documents: list<Document>, hidden: int}
     */
    public function listFor(Role $role): array
    {
        $visible = [];
        $hidden = 0;
        foreach ($this->repository->findAll() as $document) {
            if (!$document->visibility->isListed()) {
                continue;
            }
            if ($document->visibility->isListedFor($role)) {
                $visible[] = $document;
            } else {
                $hidden++;
            }
        }

        return ['documents' => $visible, 'hidden' => $hidden];
    }

    /**
     * @param array<string, mixed> $uploadedFile a $_FILES entry
     * @throws DocumentException
     * @throws UploadException
     */
    public function create(
        string $title,
        ?string $description,
        mixed $visibilityInput,
        array $uploadedFile,
        ?int $actorId,
        ?string $expiresOnInput = null
    ): Document {
        $title = $this->cleanTitle($title);
        $description = $this->cleanDescription($description);
        $visibility = $this->cleanVisibility($visibilityInput);
        // Two years by default (#731); the form proposes that date.
        $expiresOn = $this->cleanExpiry($expiresOnInput) ?? Document::defaultExpiry($this->today());

        if (!$this->hasUpload($uploadedFile)) {
            throw new DocumentException('Choisissez le fichier à partager.');
        }

        // Stored closed (admin, no owner yet): until the document row exists
        // and owns the file, nothing — not even the ownership checker — can
        // stand between an unlisted document's file and a counted /files/{id}.
        // It opens to its real role only once owned, below.
        $fileId = $this->storeUpload($uploadedFile, DocumentVisibility::ADMIN, $actorId);

        try {
            $id = $this->repository->create(
                $this->uniqueSlug($title, $visibility),
                $title,
                $description,
                $visibility,
                $fileId,
                $actorId,
                $this->now(),
                $expiresOn
            );
        } catch (\Throwable $e) {
            // The file is stored and nothing points at it yet.
            $this->fileRemover->removeOrphan($fileId);
            throw $e;
        }
        // Only now does the document have the id its file is owned by;
        // owned first, opened second.
        $this->fileRepository->updateOwner($fileId, DocumentFileOwnershipChecker::OWNER_TYPE, $id);
        $this->fileRepository->updateRoleMin($fileId, $visibility->fileRoleMin());

        $this->journalService->log(
            'documents',
            'document_created',
            'info',
            'Document partagé ajouté',
            ['document_id' => $id, 'visibility' => $visibility->value],
            $actorId
        );

        $document = $this->repository->findById($id);
        \assert($document !== null);
        return $document;
    }

    /**
     * The one editing gesture: title, description, visibility, and — only
     * when one was chosen — a new file. The address never changes.
     *
     * @param array<string, mixed>|null $uploadedFile a $_FILES entry, or null
     * @throws DocumentException
     * @throws UploadException
     */
    public function update(
        int $id,
        string $title,
        ?string $description,
        mixed $visibilityInput,
        ?array $uploadedFile,
        ?int $actorId,
        ?string $expiresOnInput = null
    ): Document {
        $document = $this->requireDocument($id);
        $title = $this->cleanTitle($title);
        $description = $this->cleanDescription($description);
        $visibility = $this->cleanVisibility($visibilityInput);
        $now = $this->now();
        $replacing = $uploadedFile !== null && $this->hasUpload($uploadedFile);
        // The expiry moves only when somebody moves it (#731): a change of
        // title or visibility leaves it alone. A replaced file starts a new
        // period — unless the same save also set a date, which then wins.
        $expiresOn = $this->cleanExpiry($expiresOnInput) ?? $document->expiresOn;
        if ($replacing && $expiresOn === $document->expiresOn) {
            $expiresOn = Document::defaultExpiry($this->today());
        }

        // One rule for every file this edit touches: closed before the
        // document row changes, opened to its role only once the row says
        // what it is for. DocumentFileOwnershipChecker judges a document's
        // file by the row's CURRENT visibility on every request, so a file
        // whose role and row disagree even briefly is served by the wrong
        // rule — an unlisted file as a listed one, typically.
        $newFileId = null;
        if ($replacing) {
            $newFileId = $this->storeUpload($uploadedFile, DocumentVisibility::ADMIN, $actorId, $id);
        }

        // The outgoing or current file is closed whenever the visibility
        // changes, whether or not a new file comes with it.
        $visibilityChanges = $visibility !== $document->visibility;
        if ($visibilityChanges) {
            $this->fileRepository->updateRoleMin($document->fileId, DocumentVisibility::ADMIN->fileRoleMin());
        }

        try {
            // Visibility and file in one statement: never half-applied.
            $this->repository->applyEdit(
                $id,
                $title,
                $description,
                $visibility,
                $newFileId,
                $actorId,
                $now,
                $expiresOn
            );
        } catch (\Throwable $e) {
            // The new file is stored and the document does not point at it.
            if ($newFileId !== null) {
                $this->fileRemover->removeOrphan($newFileId);
            }
            // The document kept its old visibility and file: so does the file.
            if ($visibilityChanges) {
                $this->fileRepository->updateRoleMin($document->fileId, $document->visibility->fileRoleMin());
            }
            throw $e;
        }

        if ($newFileId !== null) {
            // The document now says what the file is for: open it.
            $this->fileRepository->updateRoleMin($newFileId, $visibility->fileRoleMin());
            $this->archiveOutgoingFile($document, $actorId, $now);
        } elseif ($visibilityChanges) {
            $this->fileRepository->updateRoleMin($document->fileId, $visibility->fileRoleMin());
        }

        $this->journalService->log(
            'documents',
            'document_updated',
            'info',
            'Document partagé modifié',
            ['document_id' => $id, 'visibility' => $visibility->value],
            $actorId
        );

        $updated = $this->repository->findById($id);
        \assert($updated !== null);
        return $updated;
    }

    /**
     * @throws DocumentException
     */
    public function delete(int $id, ?int $actorId): void
    {
        $document = $this->requireDocument($id);
        // The versions first: their rows point at the document, and their
        // files would otherwise outlive it on disk.
        foreach ($this->versions->findByDocument($id) as $version) {
            $this->removeVersion($version);
        }
        $this->fileRemover->remove($this->repository, $id, $document->fileId, true);

        $this->journalService->log(
            'documents',
            'document_deleted',
            'info',
            'Document partagé supprimé',
            ['document_id' => $id],
            $actorId
        );
    }

    /**
     * Every kept version, by document id, newest first.
     *
     * @return array<int, list<DocumentVersion>>
     */
    public function versionsByDocument(): array
    {
        return $this->versions->findAllByDocument();
    }

    /**
     * Once the new file is current (update()), the outgoing one becomes
     * the newest past version, readable by the Staff d'U only (D7); past
     * KEPT_VERSIONS, the oldest goes for good, row and file.
     */
    private function archiveOutgoingFile(Document $document, ?int $actorId, string $now): void
    {
        // Closed FIRST: whatever happens to the version row below, the
        // outgoing file is already out of reach of every old link.
        $this->fileRepository->updateRoleMin($document->fileId, self::PAST_VERSION_ROLE);

        $archived = $this->archiveOnce($document->id, $document->fileId, $now)
            ?? $this->archiveOnce($document->id, $document->fileId, $now);

        if ($archived === null) {
            // Twice refused — nothing left to race with, so something else
            // is wrong. The file stays closed and on disk: deleting bytes a
            // row might yet point at is worse than keeping bytes nobody
            // lists. The journal says so, for the Staff d'U to look at.
            $this->journalService->log(
                'documents',
                'document_version_lost',
                'warning',
                'Ancienne version d\'un document partagé non enregistrée',
                ['document_id' => $document->id, 'file_id' => $document->fileId],
                $actorId
            );
        } else {
            $this->journalService->log(
                'documents',
                'document_file_replaced',
                'info',
                'Nouvelle version d\'un document partagé',
                ['document_id' => $document->id, 'archived_version' => $archived],
                $actorId
            );
        }

        $kept = $this->versions->findByDocument($document->id);
        foreach (array_slice($kept, self::KEPT_VERSIONS) as $version) {
            $this->removeVersion($version);
            $this->journalService->log(
                'documents',
                'document_version_deleted',
                'info',
                'Ancienne version d\'un document partagé supprimée',
                ['document_id' => $document->id, 'version' => $version->versionNumber],
                $actorId
            );
        }
    }

    /**
     * One attempt at filing the outgoing file as a version: its number, or
     * null when a concurrent edit took that number first — the caller
     * tries once more, and the repository then computes the next one.
     */
    private function archiveOnce(int $documentId, int $fileId, string $now): ?int
    {
        try {
            return $this->versions->archive($documentId, $fileId, $now);
        } catch (\PDOException) {
            return $this->versions->versionNumberOf($fileId);
        }
    }

    private function removeVersion(DocumentVersion $version): void
    {
        $this->versions->delete($version->id);
        $this->fileRemover->removeOrphan($version->fileId);
    }

    /**
     * @param list<int> $ids
     */
    public function reorder(array $ids): void
    {
        $this->repository->reorder($ids);
    }

    /**
     * The frozen address for a new document.
     *
     * Derived from the title like a text page's (TextPageService::slugify,
     * the same accent folding on every host). An unlisted document gets a
     * random segment on top: /documents/pv-ag-2026 can be guessed,
     * /documents/pv-ag-2026-a7f3c90b41e2 cannot.
     */
    public function uniqueSlug(string $title, DocumentVisibility $visibility): string
    {
        $base = TextPageService::slugify($title);
        if (strlen($base) > self::SLUG_MAX_LENGTH) {
            $base = rtrim(substr($base, 0, self::SLUG_MAX_LENGTH), '-');
        }
        if ($base === '') {
            $base = 'document';
        }

        if ($visibility === DocumentVisibility::DIRECT_LINK) {
            do {
                $candidate = $base . '-' . bin2hex(random_bytes(self::UNLISTED_SLUG_RANDOM_BYTES));
            } while ($this->repository->slugExists($candidate));
            return $candidate;
        }

        if (!$this->repository->slugExists($base)) {
            return $base;
        }
        for ($suffix = 2; $suffix < 1000; $suffix++) {
            $candidate = $base . '-' . $suffix;
            if (!$this->repository->slugExists($candidate)) {
                return $candidate;
            }
        }

        throw new DocumentException('Trop de documents portent déjà ce titre.');
    }

    /**
     * @param array<string, mixed> $uploadedFile
     */
    private function hasUpload(array $uploadedFile): bool
    {
        $error = (int) ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE);
        return $error !== UPLOAD_ERR_NO_FILE;
    }

    /**
     * UploadHandler's refusals are UploadException, a user-facing class
     * whose messages are already written for the person who chose the
     * file: they go up as they are, never re-wrapped (AGENTS.md
     * § Exception messages that reach a visitor).
     *
     * @param array<string, mixed> $uploadedFile
     * @throws UploadException
     */
    private function storeUpload(
        array $uploadedFile,
        DocumentVisibility $visibility,
        ?int $actorId,
        ?int $documentId = null
    ): int {
        $fileId = $this->uploadHandler->handle(
            $uploadedFile,
            self::STORAGE_SUBDIRECTORY,
            self::ALLOWED_MIMES,
            self::MAX_BYTES,
            $visibility->fileRoleMin(),
            'documents',
            $actorId,
            $documentId === null ? null : DocumentFileOwnershipChecker::OWNER_TYPE,
            $documentId
        );

        $this->compressIfPdf($fileId);

        return $fileId;
    }

    /**
     * Shrinks a PDF when a compression tool is installed, and does nothing
     * otherwise — never a reason to refuse the upload.
     *
     * **Where it runs depends on who can compress (#804).** When the CRON's
     * PHP has been measured able to, recently (CronExecutionFacts::
     * pdfReadyAt()), the work is a task: the web PHP of a shared host may
     * launch no program at all, so deciding here would silently never
     * compress. The original is served until the task replaces it in place.
     * Otherwise — the cron has not measured yet, cannot compress, or has not
     * been heard from for a while — it is attempted here, as it always was,
     * and does nothing where nothing is available.
     */
    private function compressIfPdf(int $fileId): void
    {
        $file = $this->fileRepository->findById($fileId);
        if ($file === null || $file->mimeType !== 'application/pdf') {
            return;
        }
        if ($this->scheduleCompression($fileId)) {
            return;
        }
        if ($this->pdfCompressor === null || $this->storagePath === '') {
            return;
        }

        try {
            $backend = $this->pdfCompressor->detectBackend();
            if ($backend === PdfCompressor::BACKEND_NONE) {
                return;
            }
            $path = $this->storagePath . '/' . $file->relativePath;
            $content = @file_get_contents($path);
            if ($content === false) {
                return;
            }
            $compressed = $this->pdfCompressor->compress($content, $backend, PdfCompressor::QUALITY_BALANCED);
            if ($compressed === null || strlen($compressed) >= strlen($content)) {
                return;
            }
            if (!AtomicFileReplacer::replace($path, $compressed)) {
                return;
            }
            try {
                $this->fileRepository->updateSizeBytes($fileId, strlen($compressed));
            } catch (\Throwable $e) {
                $this->undoCompression($fileId, $path, $content, $e);
            }
        } catch (\Throwable) {
            // The uncompressed file is a perfectly good file.
        }
    }

    /**
     * The size could not be recorded, so the compressed copy on the disk and
     * `files.size_bytes` would disagree — and that size is part of the ETag
     * `FileController` serves, so a browser would keep revalidating against
     * a size that is not the file's (issue #1243). The original goes back
     * instead: it is a perfectly good file and what the row describes. The
     * journal says so, at `error` when even that failed and the disagreement
     * stays.
     */
    private function undoCompression(int $fileId, string $path, string $original, \Throwable $cause): void
    {
        // Atomically: a larger original that does not fit must not truncate
        // the valid compressed file it was meant to replace.
        $restored = AtomicFileReplacer::replace($path, $original);

        try {
            $this->journalService->log(
                'documents',
                'document_compression_undone',
                $restored ? 'warning' : 'error',
                $restored
                    ? 'Compression d\'un document annulée : sa taille n\'a pas pu être enregistrée.'
                    : 'Compression d\'un document : sa taille n\'a pas pu être enregistrée et le fichier d\'origine '
                        . 'n\'a pas pu être remis en place.',
                ['file_id' => $fileId, 'restored' => $restored, 'cause' => $cause::class]
            );
        } catch (\Throwable) {
            // The journal is not a reason to fail an upload.
        }
    }

    /** Queues the compression for the cron when it is known to compress; false when it is not. */
    private function scheduleCompression(int $fileId): bool
    {
        if ($this->scheduler === null || $this->settings === null) {
            return false;
        }
        if (CronExecutionFacts::read($this->settings)?->pdfReadyAt(AppClock::now()->getTimestamp()) !== true) {
            return false;
        }

        try {
            $this->scheduler->scheduleAfter('documents', self::COMPRESS_TASK, 0, ['file_id' => $fileId]);
        } catch (\Throwable) {
            // Not queued: fall back to compressing here rather than not at all.
            return false;
        }

        return true;
    }

    /**
     * @throws DocumentException
     */
    private function requireDocument(int $id): Document
    {
        $document = $this->repository->findById($id);
        if ($document === null) {
            throw new DocumentException('Ce document n\'existe plus.');
        }
        return $document;
    }

    /**
     * @throws DocumentException
     */
    private function cleanTitle(string $title): string
    {
        $title = trim($title);
        if ($title === '') {
            throw new DocumentException('Donnez un titre au document.');
        }
        if (mb_strlen($title) > self::TITLE_MAX_LENGTH) {
            throw new DocumentException('Le titre est trop long (' . self::TITLE_MAX_LENGTH . ' caractères au plus).');
        }
        return $title;
    }

    /**
     * @throws DocumentException
     */
    private function cleanDescription(?string $description): ?string
    {
        $description = trim((string) $description);
        if ($description === '') {
            return null;
        }
        if (mb_strlen($description) > self::DESCRIPTION_MAX_LENGTH) {
            throw new DocumentException(
                'La description est trop longue (' . self::DESCRIPTION_MAX_LENGTH . ' caractères au plus).'
            );
        }
        return $description;
    }

    /**
     * @throws DocumentException
     */
    private function cleanVisibility(mixed $input): DocumentVisibility
    {
        $visibility = DocumentVisibility::fromInput($input);
        if ($visibility === null) {
            throw new DocumentException('Choisissez à qui ce document est destiné.');
        }
        return $visibility;
    }

    private function now(): string
    {
        return AppClock::now()->format('Y-m-d H:i:s');
    }

    private function today(): string
    {
        return AppClock::now()->format('Y-m-d');
    }

    /**
     * How many documents are past their expiry date today (#731) — what
     * the attention point counts. A handful of rows, read whole: the
     * expiry of a row written before the column existed is computed, not
     * stored.
     */
    public function countExpired(): int
    {
        $today = $this->today();

        return count(array_filter(
            $this->repository->findAll(),
            static fn(Document $document): bool => $document->isExpired($today)
        ));
    }

    /**
     * The expiry date a form posted: `Y-m-d`, or null when none was
     * given.
     *
     * @throws DocumentException
     */
    private function cleanExpiry(?string $input): ?string
    {
        $input = trim((string) $input);
        if ($input === '') {
            return null;
        }
        if (DateInput::iso($input) === null) {
            throw new DocumentException('La date d\'expiration n\'est pas valide.');
        }

        return $input;
    }
}
