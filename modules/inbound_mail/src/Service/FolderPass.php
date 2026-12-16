<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Service;

use Modules\InboundMail\Api\MessageConsumerInterface;
use Modules\InboundMail\Api\MessageDirection;
use Modules\InboundMail\Client\IncomingMailboxClientInterface;
use Modules\InboundMail\Mailbox\Mailbox;

/**
 * What stays the same while `MailboxSyncService` reads one folder, message
 * by message (#1542): the box, its open connection, the folder, who may
 * look at what is read, and the pass's clock.
 *
 * @internal
 */
final class FolderPass
{
    /**
     * @param MessageConsumerInterface[] $consumers
     */
    public function __construct(
        public readonly Mailbox $mailbox,
        public readonly IncomingMailboxClientInterface $client,
        public readonly string $folder,
        public readonly array $consumers,
        public readonly MessageDirection $direction,
        public readonly \DateTimeImmutable $now
    ) {
    }
}
