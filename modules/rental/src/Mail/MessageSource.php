<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

/**
 * Where a message of the thread lives (#1966, D7): the half of the key of
 * its « lu » state (`rental_booking_unread_messages`) and of what a manager
 * decided about its visibility (`rental_booking_message_visibility`, #1998),
 * beside its id there.
 *
 * Three places, never merged into one table: a message written on the
 * tracking page and an e-mail the site sent are the rentals' own, a message
 * read in a mailbox is `inbound_mail`'s, and that module's storage is
 * reached only through its `Api\` contract — which knows nothing of who
 * read what.
 */
enum MessageSource: string
{
    /** `rental_booking_renter_messages`: written on the tracking page. */
    case PAGE = 'page';

    /** A message `inbound_mail` filed under the booking. */
    case INBOUND = 'inbound';

    /** `rental_booking_sent_emails`: what the site sent. Never unread. */
    case SENT = 'sent';

    /** `page:12`, `inbound:7` — the key of a message in the thread. */
    public function key(int $messageId): string
    {
        return $this->value . ':' . $messageId;
    }
}
