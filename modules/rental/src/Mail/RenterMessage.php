<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

/**
 * A message a renter wrote from their tracking page (#1966, D4): plain
 * text, decrypted. Who wrote it is the booking's renter — the tracking
 * token is the only way in — so it carries no author and no address.
 */
final class RenterMessage
{
    public function __construct(
        public readonly int $id,
        public readonly int $bookingId,
        public readonly string $body,
        public readonly \DateTimeImmutable $createdAt
    ) {
    }
}
