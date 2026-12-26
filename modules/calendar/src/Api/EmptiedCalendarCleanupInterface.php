<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Api;

/**
 * A module that must forget events when a whole calendar is emptied (issue
 * #2112), and only then (ARCHITECTURE.md §7.6).
 *
 * What has to go with ANY deleted event does not belong here: see
 * CalendarEventService::eraseEvent(), which a single deletion and an
 * emptying share. This contract is for what a single deletion keeps on
 * purpose — the data migration module's memory that an event was already
 * imported, which stops one deleted event from coming back and would stop
 * an emptied calendar from being filled again.
 */
interface EmptiedCalendarCleanupInterface
{
    /**
     * Called inside the transaction that deletes the events: a failure here
     * must be thrown, and undoes the whole emptying.
     *
     * @param list<int> $eventIds
     */
    public function forgetEmptiedEvents(array $eventIds): void;
}
