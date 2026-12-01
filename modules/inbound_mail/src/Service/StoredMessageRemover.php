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
 * holds — the quota's emergency purge and a chef d'unité's « Supprimer ce
 * message » (issue #1534) go through this one place.
 *
 * **The storage service removes the files, not the repository.** The file
 * repository's delete() removes the `files` row and nothing else, so a
 * purge wired with it freed no space at all — every blob it was called to
 * reclaim stayed on the disk it was called to relieve. Null storage means
 * the rows go and the bytes stay: recoverable and invisible, which is the
 * safe direction.
 */
final class StoredMessageRemover
{
    public function __construct(
        private InboundMessageRepository $messages,
        private ?EncryptedFileStorageService $fileStorage = null
    ) {
    }

    /** Whether the message existed and is now gone. */
    public function remove(int $messageId): bool
    {
        // Read BEFORE the delete: the attachment rows are what names the
        // files, and they go with the message.
        $fileIds = $this->messages->findFileIdsForMessage($messageId);
        if (!$this->messages->deleteMessage($messageId)) {
            return false;
        }

        foreach (array_unique($fileIds) as $fileId) {
            // Another message may have deduplicated onto the same bytes;
            // the count is live, so it is asked after the rows are gone.
            if ($this->messages->countAttachmentsForFile($fileId) === 0) {
                $this->fileStorage?->delete($fileId);
            }
        }

        return true;
    }
}
