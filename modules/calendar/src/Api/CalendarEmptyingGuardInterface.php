<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Api;

/**
 * A module that may refuse the emptying of a whole calendar (issue #2112),
 * because something of its own still depends on the events about to go
 * (ARCHITECTURE.md §7.6).
 *
 * Asked for « Supprimer tous les évènements » only. Deleting ONE event has
 * never asked anybody: the animateur who does it knows that event, while
 * emptying a calendar takes hundreds nobody looks at one by one.
 */
interface CalendarEmptyingGuardInterface
{
    /**
     * Why these events may not be deleted together, as a complete French
     * sentence that says what to do about it — or null when nothing here
     * depends on them. Called inside the transaction that would delete
     * them, before anything is written.
     *
     * @param list<int> $eventIds
     */
    public function refusalFor(array $eventIds): ?string;
}
