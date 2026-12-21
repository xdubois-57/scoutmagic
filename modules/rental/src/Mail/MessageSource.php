<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

/**
 * Where a renter's message lives (#1966, D7): the half of the key of its
 * « lu » state, `rental_booking_unread_messages`, beside its id there.
 *
 * Two places, never merged into one table: a message written on the
 * tracking page is the rentals' own, a message received by e-mail is
 * `inbound_mail`'s, and that module's storage is reached only through its
 * `Api\` contract — which knows nothing of who read what.
 */
enum MessageSource: string
{
    /** `rental_booking_renter_messages`: written on the tracking page. */
    case PAGE = 'page';

    /** A message `inbound_mail` filed under the booking. */
    case INBOUND = 'inbound';

    /** `page:12`, `inbound:7` — the key of a message in the thread. */
    public function key(int $messageId): string
    {
        return $this->value . ':' . $messageId;
    }
}
