<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Service;

use Core\File\EncryptedFileStorageService;
use Modules\InboundMail\Repository\InboundMessageRepository;

/**
 * Removes one stored message, and every file of it no other message still
 * holds — both purges and a chef d'unité's « Supprimer ce message » (issue
 * #1534) go through this one place.
 *
 * **The storage service removes the files, not the repository.** The file
 * repository's delete() removes the `files` row and nothing else, so a
 * purge wired with it freed no space at all — every blob it was called to
 * reclaim stayed on the disk it was called to relieve. Null storage means
 * the rows go and the bytes stay: recoverable and invisible, which is the
 * safe direction. Both composition roots pass one.
 */
final class StoredMessageRemover
{
    public function __construct(
        private InboundMessageRepository $messages,
        private ?EncryptedFileStorageService $fileStorage = null
    ) {
    }

    /**
     * What both purges remove a message with: only if nothing protects it
     * when the delete runs, whatever the list they are working through said
     * (`InboundMessageRepository::deleteMessageIfUnprotected()`).
     */
    public function removeUnprotected(int $messageId): bool
    {
        // Read BEFORE the delete: the attachment rows are what names the
        // files, and they go with the message.
        $fileIds = $this->messages->findFileIdsForMessage($messageId);
        if (!$this->messages->deleteMessageIfUnprotected($messageId)) {
            return false;
        }
        $this->releaseFiles($fileIds, $messageId);

        return true;
    }

    /**
     * « Supprimer ce message » (issue #1534): the same, only if nothing
     * points at the message when the delete runs — the check and the
     * delete share one transaction and a lock on the message
     * (`InboundMessageRepository::deleteMessageIfUnclaimed()`).
     */
    public function removeUnclaimed(int $messageId): bool
    {
        $fileIds = $this->messages->findFileIdsForMessage($messageId);
        if (!$this->messages->deleteMessageIfUnclaimed($messageId)) {
            return false;
        }
        $this->releaseFiles($fileIds, $messageId);

        return true;
    }

    /**
     * Each file of the removed message: deleted when no message holds it
     * any more, otherwise handed to a message that still does.
     *
     * The hand-over is what keeps a deduplicated file readable. Its owner
     * is the message that first wrote it, and `InboundMessageAccessRegistry`
     * asks THAT message's associations who may read it: left pointing at a
     * message that is gone, the file would be refused to every manager of
     * the other message that still carries it.
     *
     * @param int[] $fileIds
     */
    private function releaseFiles(array $fileIds, int $removedMessageId): void
    {
        foreach (array_unique($fileIds) as $fileId) {
            // Another message may have deduplicated onto the same bytes;
            // the count is live, so it is asked after the rows are gone.
            if ($this->messages->countAttachmentsForFile($fileId) === 0) {
                $this->fileStorage?->tryDelete($fileId);
                continue;
            }

            $holder = $this->messages->findMessageHoldingFile($fileId);
            if ($holder !== null && $holder !== $removedMessageId) {
                $this->fileStorage?->assignOwner($fileId, InboundMessageAccessRegistry::OWNER_TYPE, $holder);
            }
        }
    }
}
