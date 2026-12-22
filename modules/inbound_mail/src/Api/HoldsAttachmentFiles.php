<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Api;

/**
 * A consumer whose own records point at an inbound message's attachment
 * **by the very same file id**, without copying the bytes — a stay's
 * document, a booking's document.
 *
 * The purge asks before it removes a message (issue #1912): deleting it
 * would delete the file, and the record would be left pointing at nothing.
 * A consumer that copies what it keeps (Finance's receipts) has nothing to
 * say here.
 */
interface HoldsAttachmentFiles
{
    /**
     * Which of these files the consumer's records still use.
     *
     * @param int[] $fileIds
     * @return int[]
     */
    public function heldFileIds(array $fileIds): array;
}
