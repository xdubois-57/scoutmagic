<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

use Modules\InboundMail\Api\InboundMailInterface;

/**
 * How a renter answers the unit (#1966, D5) — the one sentence the e-mails
 * of the module end with, and the tracking page's help.
 *
 * **It depends on whether a reply by e-mail reaches the thread.** Without
 * inbound mail collecting for the rentals, a renter's « Répondre » lands in
 * a mailbox nobody reads from the booking: saying « répondez à cet e-mail »
 * would send their answer where the managers never see it. So the page is
 * the only way named then, and the e-mail is named beside it otherwise.
 */
final class ReplyCall
{
    public const PAGE_ONLY = 'Répondez depuis votre page de suivi.';

    public const EMAIL_OR_PAGE = 'Répondez à cet e-mail ou depuis votre page de suivi.';

    public static function sentence(bool $repliesReachTheThread): string
    {
        return $repliesReachTheThread ? self::EMAIL_OR_PAGE : self::PAGE_ONLY;
    }

    /**
     * Whether a mailbox gathers renters' replies for the rentals: an
     * enabled box whose scope lets this module analyse it. Dedicated or
     * shared does not matter; without `inbound_mail`, none does.
     */
    public static function repliesReachTheThread(?InboundMailInterface $inboundMail): bool
    {
        foreach ($inboundMail?->listMailboxSummariesFor(RentalMessageConsumer::CONSUMER_ID) ?? [] as $summary) {
            if ($summary['is_enabled']) {
                return true;
            }
        }

        return false;
    }
}
