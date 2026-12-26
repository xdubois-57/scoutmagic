<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

/**
 * What one calendar holds, as its configuration row announces it before
 * « Supprimer tous les évènements » (issue #2112): how many events are over,
 * how many are not, and a fingerprint of exactly which ones.
 *
 * Virtual events (rentals, duty periods) are never counted: they are not
 * stored in the calendar, so nothing here can delete them.
 */
final class CalendarContent
{
    /**
     * @param string $fingerprint of the set of event ids: sent back with the
     *        confirmation, so an event added or removed in between is noticed
     */
    public function __construct(
        public readonly int $past,
        public readonly int $upcoming,
        public readonly string $fingerprint
    ) {
    }

    public function total(): int
    {
        return $this->past + $this->upcoming;
    }

    /** @param list<int> $eventIds */
    public static function fingerprintOf(array $eventIds): string
    {
        sort($eventIds);

        return hash('sha256', implode(',', $eventIds));
    }
}
