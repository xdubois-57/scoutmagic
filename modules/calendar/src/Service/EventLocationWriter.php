<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Core\Geo\GeoPoint;
use Modules\Calendar\Api\EventLocationWriterInterface;
use Modules\Calendar\Repository\Calendar;
use Modules\Calendar\Repository\CalendarEventRepository;

/**
 * Api\EventLocationWriterInterface — see its docblock (#1894). The rights
 * come from AccountCalendarRights, the import writer's: the account's role
 * and animated sections for the authorization year, read at each call.
 */
final class EventLocationWriter implements EventLocationWriterInterface
{
    public function __construct(
        private CalendarEventService $events,
        private CalendarEventRepository $eventRepository,
        private AccountCalendarRights $rights
    ) {
    }

    public function editableEventIds(int $userAccountId, array $eventIds): array
    {
        $rights = $this->rights->of($userAccountId);
        if ($rights === null || $eventIds === []) {
            return [];
        }
        $calendarIds = array_map(
            static fn(Calendar $calendar): int => $calendar->id,
            $this->events->getEditableCalendars($rights['role'], $rights['sections'])
        );
        $editable = [];
        foreach ($this->eventRepository->findByIds($eventIds) as $event) {
            if (in_array($event->calendarId, $calendarIds, true)) {
                $editable[] = $event->id;
            }
        }
        sort($editable);

        return $editable;
    }

    public function relocate(
        int $userAccountId,
        int $eventId,
        string $location,
        ?GeoPoint $point,
        bool $pointIsManual
    ): void {
        $rights = $this->rights->of($userAccountId);
        if ($rights === null) {
            throw new CalendarException('Évènement introuvable.');
        }
        $this->events->relocateEvent(
            $eventId,
            $location,
            $point,
            $pointIsManual,
            $userAccountId,
            $rights['role'],
            $rights['sections']
        );
    }
}
