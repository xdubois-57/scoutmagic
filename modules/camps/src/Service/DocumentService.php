<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Camps\Service;

use Core\Audit\AuditService;
use Core\Audit\AuditSource;
use Core\File\AttachedFileRemover;
use Core\File\UploadException;
use Core\File\UploadHandler;
use Modules\Camps\Repository\Document;
use Modules\Camps\Repository\DocumentRepository;

/**
 * The files attached to a stay: a contract, a quote, a map of the field.
 *
 * Everything goes through Core\File\UploadHandler and is served by
 * /files/{id} behind Core\File\FileAccessGuard — nothing this module
 * stores ever lands under public/.
 */
class DocumentService
{
    public const ALLOWED_MIMES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/heic',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    public const MAX_BYTES = 25 * 1024 * 1024;

    public function __construct(
        private DocumentRepository $documents,
        private AttachedFileRemover $fileRemover,
        private UploadHandler $uploadHandler,
        private AuditService $audit
    ) {
    }

    /**
     * @param array<string, mixed> $uploadedFile a $_FILES entry
     */
    public function upload(int $campId, array $uploadedFile, ?string $title, ?int $actorUserAccountId): int
    {
        try {
            $fileId = $this->uploadHandler->handle(
                $uploadedFile,
                "camps/{$campId}/documents",
                self::ALLOWED_MIMES,
                self::MAX_BYTES,
                'chief',
                'camps',
                $actorUserAccountId,
                CampFileOwnershipChecker::OWNER_TYPE,
                $campId,
                encryptAtRest: true
            );
        } catch (UploadException $e) {
            // UploadException's messages are already written for the
            // person who chose the file ("Le fichier dépasse la taille
            // maximale autorisée (25 Mo).") — rewrapping them would only
            // make them vaguer.
            throw new CampsException($e->getMessage(), 0, $e);
        }

        $title = $this->cleanTitle($title, $uploadedFile);

        // The file is on disk and in `files` before the document row that
        // points at it exists. A failure here left both behind, owned by
        // nothing — and this class is already injected with the very
        // collaborator that removes such a file; it simply never used it
        // on this path.
        try {
            $id = $this->documents->create($campId, $title, $fileId);
        } catch (\Throwable $e) {
            $this->fileRemover->removeOrphan($fileId);

            throw $e;
        }

        $this->audit->record(
            CampService::ENTITY_TYPE,
            $campId,
            'document',
            null,
            $title,
            AuditSource::Human,
            'Document ajouté',
            null,
            $actorUserAccountId
        );

        return $id;
    }

    /**
     * Attaches a file that already exists — an inbound message's own
     * attachment. The bytes are NOT copied: the row points at the same
     * `files` id the message uses.
     */
    public function attachExistingFile(
        int $campId,
        int $fileId,
        string $title,
        string $sourceReference,
        ?int $actorUserAccountId
    ): int {
        $id = $this->documents->create($campId, $title, $fileId, Document::SOURCE_EMAIL, $sourceReference);

        $this->audit->record(
            CampService::ENTITY_TYPE,
            $campId,
            'document',
            null,
            $title,
            AuditSource::Email,
            'Pièce jointe rattachée depuis un message',
            $sourceReference,
            $actorUserAccountId
        );

        return $id;
    }

    /**
     * Undo what `attachExistingFile()` did for one source.
     *
     * Called when a message stops belonging to a stay. Without it the
     * documents it created hang off the old stay — invisible to whoever
     * manages the new one and unexplainable to whoever manages the old one.
     * The bytes are never touched: a document sourced from an email points
     * at the message's own file, and `delete()` already knows that.
     *
     * @return int the number of documents removed
     */
    public function detachSourced(int $campId, string $sourceReference, ?int $actorUserAccountId): int
    {
        $removed = 0;
        foreach ($this->documents->findByCampAndSourceReference($campId, $sourceReference) as $document) {
            $this->delete($document, $actorUserAccountId);
            $removed++;
        }

        return $removed;
    }

    /**
     * Removes a document, and its file ONLY when this module owns the
     * bytes — `Core\File\AttachedFileRemover` holds the invariant and its
     * reasons; a document whose source is 'email' points at an inbound
     * message's own attachment, so only the link between the stay and the
     * file goes.
     */
    public function delete(Document $document, ?int $actorUserAccountId): void
    {
        $this->fileRemover->remove(
            $this->documents,
            $document->id,
            $document->fileId,
            $document->ownsItsFile()
        );

        $this->audit->record(
            CampService::ENTITY_TYPE,
            $document->campId,
            'document',
            $document->title,
            null,
            AuditSource::Human,
            'Document supprimé',
            null,
            $actorUserAccountId
        );
    }

    /**
     * @param array<string, mixed> $uploadedFile
     */
    private function cleanTitle(?string $title, array $uploadedFile): string
    {
        $title = $title !== null ? trim($title) : '';
        if ($title !== '') {
            return mb_substr($title, 0, 255);
        }

        // Falling back to the original filename beats "Document 4": a
        // chief who uploaded "contrat-mozet-2028.pdf" already named it.
        $name = is_string($uploadedFile['name'] ?? null) ? trim($uploadedFile['name']) : '';

        return $name !== '' ? mb_substr($name, 0, 255) : 'Document';
    }
}
