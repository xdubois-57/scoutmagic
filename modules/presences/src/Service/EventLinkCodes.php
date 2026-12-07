<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Service;

use Core\Url\ShortUrlService;
use Modules\Presences\Repository\PresenceEventLinkRepository;

/**
 * The short code of an evening, of one kind, minted the first time it is
 * asked for and reused for ever after — the one place both agenda links
 * (the staff's sheet and the families' page) get theirs.
 *
 * `ShortUrlService` returns the CODE, not the URL: composing the address
 * from the site's `base_url` stays the caller's job.
 */
final class EventLinkCodes
{
    public function __construct(
        private PresenceEventLinkRepository $links,
        private ShortUrlService $shortUrls
    ) {
    }

    /**
     * The code of each event for $kind, keyed by event id: read in one
     * query, and minted only for the events that have none yet.
     *
     * @param array<int, string> $targets internal path each event's code leads to, keyed by event id
     * @return array<int, string>
     */
    public function codesFor(array $targets, string $kind): array
    {
        $codes = $this->links->findCodes(array_keys($targets), $kind);
        foreach ($targets as $eventId => $target) {
            if (isset($codes[$eventId])) {
                continue;
            }
            // createShortUrl() writes the short_urls row; rememberCode() is
            // what ties it to this event, and settles the race when two
            // agendas refresh at the same second.
            $codes[$eventId] = $this->links->rememberCode(
                $eventId,
                $this->shortUrls->createShortUrl($target, null),
                $kind
            );
        }

        return $codes;
    }
}
