<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Modules\Calendar\Api\EventAudienceLookupInterface;
use Modules\Calendar\Repository\Calendar;
use Modules\Calendar\Repository\CalendarEventRepository;

/**
 * Api\EventAudienceLookupInterface, computed from what already decides
 * « Mes évènements » (issue #1893).
 *
 * **A façade, it computes nothing of its own** (ARCHITECTURE.md §7.5):
 * the personal scope is PersonalFeedService's, the calendars are
 * CalendarService's. Two reads of the events whatever the number of ids,
 * one resolution of the scope per call.
 */
class EventAudienceLookup implements EventAudienceLookupInterface
{
    private const LEVELS = [
        Calendar::VISIBILITY_PUBLIC => self::LEVEL_PUBLIC,
        Calendar::VISIBILITY_CHIEF => self::LEVEL_CHIEF,
        Calendar::VISIBILITY_ADMIN => self::LEVEL_ADMIN,
    ];

    public function __construct(
        private CalendarService $calendars,
        private CalendarEventRepository $events,
        private PersonalFeedService $personalScope
    ) {
    }

    public function visibilityLevels(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }

        $calendarsById = [];
        // A section hidden or deactivated is in nobody's personal scope:
        // its calendar is left out, so its events read as unknown — the
        // carpool is UNRESOLVED and its organisers are told — instead of a
        // clean level that no family would ever be concerned by.
        $scopable = array_flip($this->personalScope->scopableSectionIds());
        foreach ($this->calendars->getSectionCalendars() as $calendar) {
            if ($calendar->sectionId !== null && isset($scopable[$calendar->sectionId])) {
                $calendarsById[$calendar->id] = $calendar;
            }
        }
        foreach ($this->calendars->getSupplementaryCalendars() as $calendar) {
            $calendarsById[$calendar->id] = $calendar;
        }

        $levels = [];
        foreach ($this->events->findByIds($eventIds) as $event) {
            $calendar = $calendarsById[$event->calendarId] ?? null;
            // An event whose calendar is gone is as unknown as a missing
            // event: no level is better than a guessed one.
            if ($calendar === null) {
                continue;
            }
            // An unknown visibility value is read as the strictest level,
            // never as public.
            $levels[$event->id] = self::LEVELS[$calendar->visibility] ?? self::LEVEL_ADMIN;
        }

        return $levels;
    }

    public function eventsConcerning(array $eventIds, string $email, int $scoutYearId): array
    {
        if ($eventIds === [] || $email === '') {
            return [];
        }

        $scope = array_flip($this->personalScope->resolveCalendarIdsForEmail($email, $scoutYearId));
        $concerning = [];
        foreach ($this->events->findByIds($eventIds) as $event) {
            if (isset($scope[$event->calendarId])) {
                $concerning[] = $event->id;
            }
        }

        return $concerning;
    }
}
