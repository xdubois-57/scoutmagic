<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Service;

use Modules\InboundMail\Repository\InboundMessageRepository;

/**
 * The last question asked before a purge removes a message (issue #1912).
 *
 * An association made on its own, on a message whose sender nobody vouched
 * for, no longer protects it — and such a message may already have had an
 * attachment filed on a stay or a booking, by the same file id. So a module
 * that uses one of its files keeps the message, and so does an association
 * of a module that cannot be asked (disabled since): what cannot be checked
 * is not destroyed.
 */
class PurgeGuard
{
    public function __construct(
        private InboundMessageRepository $messages,
        private MessageConsumerRegistry $consumers
    ) {
    }

    /**
     * @param int[] $fileIds the message's files
     */
    public function mayPurge(int $messageId, array $fileIds): bool
    {
        try {
            foreach ($this->messages->findLinkConsumerIds($messageId) as $consumerId) {
                if ($this->consumers->find($consumerId) === null) {
                    return false;
                }
            }

            return $fileIds === [] || $this->consumers->heldFileIds($fileIds) === [];
        } catch (\Throwable) {
            // An unanswered question keeps the message: the next purge asks
            // again.
            return false;
        }
    }
}
