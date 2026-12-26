<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Core\Database\TransactionScope;
use Modules\Calendar\Repository\CalendarEventRepository;

/**
 * « Supprimer tous les évènements » of one calendar (issue #2112): every
 * stored event goes, the calendar itself — its id, settings, colour and ICS
 * link — stays.
 *
 * Reached from the configuration page only, whose routes are superadmin.
 * There is deliberately no per-section check here: emptying a calendar is
 * configuring it, not animating a section, and the person who configures
 * the site usually staffs none.
 */
class CalendarEmptyingService
{
    public function __construct(
        private CalendarEventRepository $eventRepository,
        private CalendarService $calendarService,
        private CalendarEventService $eventService,
        private CalendarEmptyingRegistry $registry,
        private \PDO $pdo
    ) {
    }

    /**
     * What each calendar holds — one query whatever their number. A calendar
     * without an event is absent.
     *
     * @return array<int, CalendarContent> keyed by calendar id
     */
    public function contents(?\DateTimeImmutable $today = null): array
    {
        $day = ($today ?? new \DateTimeImmutable())->format('Y-m-d');
        $contents = [];
        foreach ($this->eventRepository->lastDaysByCalendar() as $calendarId => $lastDays) {
            $past = count(array_filter($lastDays, static fn(string $last): bool => $last < $day));
            $contents[$calendarId] = new CalendarContent(
                $past,
                count($lastDays) - $past,
                CalendarContent::fingerprintOf(array_keys($lastDays))
            );
        }

        return $contents;
    }

    /**
     * Deletes every event of the calendar, or none of them.
     *
     * The rows are locked first, so what is compared with the confirmation,
     * shown to the other modules and deleted is one and the same set: an
     * event somebody adds meanwhile waits, then stays.
     *
     * @param string $fingerprint what the person confirmed, CalendarContent::$fingerprint
     * @return int how many events were deleted
     * @throws CalendarException nothing was deleted
     */
    public function empty(int $calendarId, string $fingerprint): int
    {
        if ($this->calendarService->findById($calendarId) === null) {
            throw new CalendarException('Calendrier introuvable.');
        }

        return TransactionScope::run($this->pdo, function () use ($calendarId, $fingerprint): int {
            $eventIds = $this->eventRepository->lockIdsOfCalendar($calendarId);
            if ($eventIds === []) {
                throw new CalendarException('Ce calendrier ne contient déjà plus aucun évènement.');
            }
            if (!hash_equals(CalendarContent::fingerprintOf($eventIds), $fingerprint)) {
                throw new CalendarException(
                    'Des évènements ont été ajoutés ou supprimés dans ce calendrier depuis l\'affichage de la page. '
                    . 'Rien n\'a été supprimé : rechargez la page, puis recommencez.'
                );
            }
            $refusal = $this->registry->refusalFor($eventIds);
            if ($refusal !== null) {
                throw new CalendarException($refusal);
            }

            foreach ($eventIds as $eventId) {
                $this->eventService->eraseEvent($eventId);
            }
            $this->registry->forget($eventIds);

            return count($eventIds);
        });
    }
}
