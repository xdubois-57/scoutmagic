<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Modules\Calendar\Api\CalendarEmptyingGuardInterface;
use Modules\Calendar\Api\EmptiedCalendarCleanupInterface;

/**
 * The modules concerned by the emptying of a calendar (issue #2112): those
 * that may refuse it, and those that must forget the events with it. Built
 * empty in the calendar's wiring block and filled from each module's own,
 * the shape of EventDescriptionEnricherRegistry.
 */
class CalendarEmptyingRegistry
{
    /** @var list<CalendarEmptyingGuardInterface> */
    private array $guards = [];

    /** @var list<EmptiedCalendarCleanupInterface> */
    private array $cleanups = [];

    public function registerGuard(CalendarEmptyingGuardInterface $guard): void
    {
        $this->guards[] = $guard;
    }

    public function registerCleanup(EmptiedCalendarCleanupInterface $cleanup): void
    {
        $this->cleanups[] = $cleanup;
    }

    /**
     * The first refusal, or null when nobody objects.
     *
     * @param list<int> $eventIds
     */
    public function refusalFor(array $eventIds): ?string
    {
        foreach ($this->guards as $guard) {
            $refusal = $guard->refusalFor($eventIds);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /** @param list<int> $eventIds */
    public function forget(array $eventIds): void
    {
        foreach ($this->cleanups as $cleanup) {
            $cleanup->forgetEmptiedEvents($eventIds);
        }
    }
}
