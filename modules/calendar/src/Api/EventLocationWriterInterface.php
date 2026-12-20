<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Api;

use Core\Geo\GeoPoint;

/**
 * Public WRITE contract for the carpool module (ARCHITECTURE.md §7.5,
 * #1894): give events the location a carpool organiser corrected — the
 * text and the point, and nothing else of the event.
 *
 * **Rights are the calendar's, never the carpool's.** Organising a carpool
 * grants nothing on its events: every method takes the account it acts for
 * and answers with THAT account's rights on the event's calendar as they
 * are now (the chief calendar page's: CalendarEventService::
 * getEditableCalendars()), checked again at the write itself.
 *
 * **The write is the calendar's own edit** (CalendarEventService::
 * relocateEvent()): its checks, the ICS SEQUENCE bumped, the « Activité
 * modifiée » notification when the text a family reads changed — none for a
 * point moved alone. It runs on the caller's connection and opens no
 * transaction of its own, so a caller that wraps its save in one gets the
 * event writes with it or not at all.
 */
interface EventLocationWriterInterface
{
    /**
     * The events among these that this account may edit now.
     *
     * @param list<int> $eventIds
     * @return list<int>
     */
    public function editableEventIds(int $userAccountId, array $eventIds): array;

    /**
     * Writes the event's location text and point. A null point removes the
     * event's point, a human's included, and leaves the text to the
     * calendar's geocoding task; a point is kept as a human's when
     * `$pointIsManual`, as found from the text otherwise.
     *
     * @throws \RuntimeException with a French sentence when the account may
     *         not edit the event, the event is gone, or the text is refused
     */
    public function relocate(
        int $userAccountId,
        int $eventId,
        string $location,
        ?GeoPoint $point,
        bool $pointIsManual
    ): void;
}
