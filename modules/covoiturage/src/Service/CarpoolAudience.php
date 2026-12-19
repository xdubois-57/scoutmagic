<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Service;

use Modules\Calendar\Api\EventAudienceLookupInterface;
use Modules\Covoiturage\Repository\Carpool;

/**
 * Who a carpool is FOR — the audience its events give it (issue #1893).
 *
 * **A carpool linked to events is seen by the accounts those events
 * concern, and by nobody else on that ground.** « Concerns » is the
 * calendar's « Mes évènements » (Calendar\Api\EventAudienceLookupInterface),
 * never a reading of the calendar's visibility alone: a public Louveteaux
 * calendar is open to every visitor of the calendar page, its carpool only
 * to the Louveteaux families and to the cadres the calendar would show it
 * to. Several events make a union. Nothing is copied into the carpool: the
 * answer is recomputed at every request, so a moved event, a changed role
 * or a new child changes it at once.
 *
 * **A trip without an event keeps the old rule**: every identified member.
 *
 * **What the calendar cannot answer closes the carpool, never opens it.**
 * An event that is gone, a calendar module switched off, or events spread
 * over calendars of different levels (public, animateurs, Staff d'U) — the
 * last would let a public event reveal an animateurs' one — leave the
 * carpool to those who manage it or take part in it
 * (CarpoolViewer::mayConsult()). Organisers are told on their page and the
 * Staff d'U on « Points d'attention » (CarpoolAttentionProvider).
 *
 * This class only says what the events give. Whether a reader may open the
 * carpool also depends on managing it or taking part in it, which
 * CarpoolViewer::mayConsult() adds.
 */
class CarpoolAudience
{
    /** No event: every identified member, as before #1893. */
    public const FREE = 'free';

    /** The reader is concerned by at least one of the events. */
    public const CONCERNED = 'concerned';

    /** The events are all found, of one level, and concern someone else. */
    public const OUTSIDE = 'outside';

    /** The events' calendars are not all of the same level. */
    public const MIXED = 'mixed';

    /** At least one event the calendar no longer knows, or no calendar. */
    public const UNRESOLVED = 'unresolved';

    public function __construct(private ?EventAudienceLookupInterface $calendar = null)
    {
    }

    /**
     * The state of each carpool for one reader — two calls to the calendar
     * whatever the number of carpools, three when an event concerns the
     * reader (recheckConcerned()).
     *
     * @param list<Carpool> $carpools
     * @return array<int, string> keyed by carpool id
     */
    public function statesFor(array $carpools, CarpoolViewer $viewer): array
    {
        $levels = $this->levels($carpools);
        $concerning = [];
        if ($this->calendar !== null) {
            $ids = $this->eventIds($carpools);
            if ($ids !== []) {
                $concerning = array_flip(
                    $this->calendar->eventsConcerning($ids, $viewer->email, $viewer->scoutYearId)
                );
            }
        }

        $states = [];
        foreach ($carpools as $carpool) {
            $state = $this->integrity($carpool, $levels);
            if ($state === null) {
                $state = self::OUTSIDE;
                foreach ($carpool->events as $event) {
                    if (isset($concerning[$event->eventId])) {
                        $state = self::CONCERNED;
                        break;
                    }
                }
            }
            $states[$carpool->id] = $state;
        }

        return $this->recheckConcerned($carpools, $states, $levels);
    }

    /**
     * The levels read again for the carpools a reader is let into because
     * an event concerns them — the one outcome that opens a door. The
     * calendar answers the levels and the concern in two calls; a
     * visibility changed between them could admit a reader that neither
     * the old nor the new calendar admits (a chiefs' event beside one just
     * made public). If a level moved, the carpool is UNRESOLVED for this
     * request: refused, as it is whenever the calendar cannot say.
     *
     * @param list<Carpool> $carpools
     * @param array<int, string> $states
     * @param array<int, string> $levels
     * @return array<int, string>
     */
    private function recheckConcerned(array $carpools, array $states, array $levels): array
    {
        $concerned = array_values(array_filter(
            $carpools,
            static fn(Carpool $carpool): bool => $states[$carpool->id] === self::CONCERNED
        ));
        if ($concerned === []) {
            return $states;
        }
        $now = $this->levels($concerned);
        foreach ($concerned as $carpool) {
            foreach ($carpool->events as $event) {
                if (($now[$event->eventId] ?? null) !== ($levels[$event->eventId] ?? null)) {
                    $states[$carpool->id] = self::UNRESOLVED;
                    break;
                }
            }
        }

        return $states;
    }

    /**
     * What is wrong with each carpool's audience, whoever reads it: MIXED or
     * UNRESOLVED, and absent when nothing is — what the organisers and the
     * Staff d'U are warned about.
     *
     * @param list<Carpool> $carpools
     * @return array<int, string> keyed by carpool id
     */
    public function problemsOf(array $carpools): array
    {
        $levels = $this->levels($carpools);
        $problems = [];
        foreach ($carpools as $carpool) {
            $state = $this->integrity($carpool, $levels);
            if ($state === self::MIXED || $state === self::UNRESOLVED) {
                $problems[$carpool->id] = $state;
            }
        }

        return $problems;
    }

    /**
     * Whether events with these ids may share one carpool: every one of
     * them found, all on calendars of the same level. Checked when a carpool
     * is saved, so a selection that would mix levels is refused before it
     * exists rather than hidden after.
     *
     * @param list<int> $eventIds
     */
    public function isHomogeneous(array $eventIds): bool
    {
        return $this->selectionProblem($eventIds) === null;
    }

    /**
     * Why events with these ids may not share one carpool, told apart the
     * way integrity() tells them apart: UNRESOLVED when the calendar cannot
     * give one of them a level (gone, its section hidden or deactivated, no
     * calendar module), MIXED when their levels differ, null when they may.
     *
     * @param list<int> $eventIds
     */
    public function selectionProblem(array $eventIds): ?string
    {
        if ($eventIds === []) {
            return null;
        }
        if ($this->calendar === null) {
            return self::UNRESOLVED;
        }
        $levels = $this->calendar->visibilityLevels($eventIds);
        foreach ($eventIds as $id) {
            if (!isset($levels[$id])) {
                return self::UNRESOLVED;
            }
        }

        return count(array_unique($levels)) === 1 ? null : self::MIXED;
    }

    /**
     * FREE, MIXED, UNRESOLVED — or null when the events are sound and the
     * answer depends on the reader.
     *
     * @param array<int, string> $levels
     */
    private function integrity(Carpool $carpool, array $levels): ?string
    {
        if ($carpool->events === []) {
            return self::FREE;
        }
        if ($this->calendar === null) {
            return self::UNRESOLVED;
        }

        $seen = [];
        foreach ($carpool->events as $event) {
            $level = $levels[$event->eventId] ?? null;
            if ($level === null) {
                return self::UNRESOLVED;
            }
            $seen[$level] = true;
        }

        return count($seen) > 1 ? self::MIXED : null;
    }

    /**
     * @param list<Carpool> $carpools
     * @return array<int, string>
     */
    private function levels(array $carpools): array
    {
        if ($this->calendar === null) {
            return [];
        }
        $ids = $this->eventIds($carpools);

        return $ids === [] ? [] : $this->calendar->visibilityLevels($ids);
    }

    /**
     * @param list<Carpool> $carpools
     * @return list<int>
     */
    private function eventIds(array $carpools): array
    {
        $ids = [];
        foreach ($carpools as $carpool) {
            foreach ($carpool->events as $event) {
                $ids[$event->eventId] = $event->eventId;
            }
        }

        return array_values($ids);
    }
}
