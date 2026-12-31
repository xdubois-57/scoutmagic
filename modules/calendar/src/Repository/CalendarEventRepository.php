<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Repository;

use Core\Geo\GeoPoint;
use Core\Geo\GeoPointStore;

class CalendarEventRepository
{
    /** The geocoding queue (#1894). One placeholder: today's date. */
    private const PENDING_GEOCODING = "coordinates_are_manual = 0 AND geocoded_at IS NULL
        AND location IS NOT NULL AND location <> '' AND COALESCE(end_date, start_date) >= ?";

    public function __construct(private \PDO $pdo)
    {
    }

    public function findById(int $id): ?CalendarEvent
    {
        $stmt = $this->pdo->prepare('SELECT * FROM calendar_events WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * Events in any of the given calendars whose date range overlaps
     * [$fromDate, $toDate] (inclusive, "YYYY-MM-DD"). A multi-day event
     * overlaps if it starts on/before $toDate and ends on/after $fromDate.
     *
     * @param int[] $calendarIds
     * @return CalendarEvent[]
     */
    public function findByCalendarIdsInRange(array $calendarIds, string $fromDate, string $toDate): array
    {
        if (count($calendarIds) === 0) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($calendarIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM calendar_events
             WHERE calendar_id IN ({$placeholders})
               AND start_date <= ?
               AND COALESCE(end_date, start_date) >= ?
             ORDER BY start_date, start_time"
        );
        $stmt->execute([...$calendarIds, $toDate, $fromDate]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Events whose effective end date (end_date, falling back to
     * start_date) falls within [$fromDate, $toDate] — distinct from
     * findByCalendarIdsInRange()'s overlap semantics, which
     * Api\CalendarEventLookupInterface::findEventsInWindow() needs instead
     * (only events actually ending inside the retro module's -10/+15 day
     * picker window, not merely overlapping it).
     *
     * @param int[] $calendarIds
     * @return CalendarEvent[]
     */
    public function findByCalendarIdsWithEffectiveEndInRange(
        array $calendarIds,
        string $fromDate,
        string $toDate
    ): array
    {
        if (count($calendarIds) === 0) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($calendarIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM calendar_events
             WHERE calendar_id IN ({$placeholders})
               AND COALESCE(end_date, start_date) BETWEEN ? AND ?
             ORDER BY start_date, start_time"
        );
        $stmt->execute([...$calendarIds, $fromDate, $toDate]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Upcoming events (starting on/after $fromDate), soonest first.
     *
     * @param int[] $calendarIds
     * @return CalendarEvent[]
     */
    public function findUpcoming(array $calendarIds, string $fromDate, int $limit): array
    {
        if (count($calendarIds) === 0) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($calendarIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM calendar_events
             WHERE calendar_id IN ({$placeholders})
               AND COALESCE(end_date, start_date) >= ?
             ORDER BY start_date, start_time
             LIMIT " . max(0, $limit)
        );
        $stmt->execute([...$calendarIds, $fromDate]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * All events in a calendar, any date — used to build a full ICS feed.
     *
     * @return CalendarEvent[]
     */
    public function findByCalendarId(int $calendarId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM calendar_events WHERE calendar_id = ? ORDER BY start_date, '
            . 'start_time');
        $stmt->execute([$calendarId]);
        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Several events by id, in one statement, keyed by id. For a consumer
     * holding a set of stored event ids (an attendance history, an export)
     * which would otherwise call findById() in a loop.
     *
     * @param int[] $ids
     * @return array<int, CalendarEvent>
     */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) === 0) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM calendar_events WHERE id IN ({$placeholders}) ORDER BY start_date, start_time"
        );
        $stmt->execute($ids);

        $events = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $event = $this->hydrate($row);
            $events[$event->id] = $event;
        }

        return $events;
    }

    /**
     * @param int[] $calendarIds
     * @return CalendarEvent[]
     */
    public function findByCalendarIds(array $calendarIds): array
    {
        if (count($calendarIds) === 0) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($calendarIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM calendar_events WHERE calendar_id IN ({$placeholders}) ORDER BY start_date, start_time"
        );
        $stmt->execute($calendarIds);
        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * How many events start within [$fromDate, $toDate], both inclusive,
     * across every calendar of the unit. Backs Api\
     * ScoutYearEventCountProvider, whose only caller asks "has anything
     * been encoded for this scout year yet" — so visibility is
     * deliberately not filtered here (see the interface).
     *
     * Anchored on start_date alone, like findByCalendarIdsInRange() and
     * unlike findByCalendarIdsWithEffectiveEndInRange(): a camp that
     * starts in August and runs into the next scout year still belongs to
     * the year it starts in, which is the year whose éphémérides someone
     * was encoding when they created it.
     */
    public function countStartingBetween(string $fromDate, string $toDate): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM calendar_events WHERE start_date BETWEEN ? AND ?'
        );
        $stmt->execute([$fromDate, $toDate]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * countStartingBetween() split by the section whose calendar holds the
     * event, section calendars only. A section with no event in the range
     * is absent.
     *
     * @return array<int, int> section id => event count
     */
    public function countStartingBetweenBySection(string $fromDate, string $toDate): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.section_id, COUNT(*) AS event_count
             FROM calendar_events e
             JOIN calendar_calendars c ON c.id = e.calendar_id
             WHERE c.section_id IS NOT NULL AND e.start_date BETWEEN ? AND ?
             GROUP BY c.section_id'
        );
        $stmt->execute([$fromDate, $toDate]);

        $counts = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['section_id']] = (int) $row['event_count'];
        }

        return $counts;
    }

    public function calendarHasEvents(int $calendarId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM calendar_events WHERE calendar_id = ? LIMIT 1');
        $stmt->execute([$calendarId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return int the new event id
     */
    public function create(
        int $calendarId,
        string $title,
        string $startDate,
        ?string $endDate,
        ?string $startTime,
        ?string $endTime,
        ?string $location,
        ?string $description,
        ?int $createdBy,
        bool $autoCreateRetro = false
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO calendar_events
                (calendar_id, title, start_date, end_date, start_time, end_time, location, description, created_by, '
                . 'auto_create_retro)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$calendarId, $title, $startDate, $endDate, $startTime, $endTime, $location, $description,
            $createdBy, $autoCreateRetro ? 1 : 0]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Bumps sequence and updated_at — sequence feeds the ICS SEQUENCE
     * property so subscribed clients know a cached event was superseded;
     * updated_at is set explicitly here rather than via an SQL "ON UPDATE
     * CURRENT_TIMESTAMP" clause, which the project's migration system
     * doesn't model (see schema.sql).
     */
    public function update(
        int $id,
        int $calendarId,
        string $title,
        string $startDate,
        ?string $endDate,
        ?string $startTime,
        ?string $endTime,
        ?string $location,
        ?string $description,
        bool $autoCreateRetro = false
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE calendar_events
             SET calendar_id = ?, title = ?, start_date = ?, end_date = ?, start_time = ?, end_time = ?,
                 location = ?, description = ?, auto_create_retro = ?, sequence = sequence + 1, '
                . 'updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        $stmt->execute([$calendarId, $title, $startDate, $endDate, $startTime, $endTime, $location, $description,
            $autoCreateRetro ? 1 : 0, $id]);
    }

    /**
     * A new revision of the event for the feeds — SEQUENCE and LAST-MODIFIED
     * — when only its point changed behind the dialog's back (the background
     * lookup, #1894): an agenda that caches by revision takes the new GEO.
     */
    public function markRevised(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE calendar_events SET sequence = sequence + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        );
        $stmt->execute([$id]);
    }

    /**
     * Those of $ids whose title starts with a bracket (#2264).
     *
     * @param list<int> $ids
     * @return list<CalendarEvent>
     */
    public function findWithBracketedTitle(array $ids): array
    {
        $events = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->findByIds($chunk) as $event) {
                if (str_starts_with(ltrim($event->title), '[')) {
                    $events[] = $event;
                }
            }
        }

        return $events;
    }

    /**
     * Gives an event another title and nothing else, as a new revision for
     * the feeds. Only over the revision that was read: false when somebody
     * edited the event in between, and their title stays.
     */
    public function retitle(CalendarEvent $event, string $title): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE calendar_events SET title = ?, sequence = sequence + 1, updated_at = CURRENT_TIMESTAMP
              WHERE id = ? AND sequence = ?'
        );
        $stmt->execute([$title, $event->id, $event->sequence]);

        return $stmt->rowCount() === 1;
    }

    /**
     * The next event whose location still has to be looked up (#1894):
     * automatic, never tried, with a location, and not over yet — an
     * event already behind us is nobody's journey any more, and a site
     * with years of history would otherwise send them all to Nominatim.
     */
    public function findNextToGeocode(string $today): ?CalendarEvent
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM calendar_events WHERE ' . self::PENDING_GEOCODING
            . ' ORDER BY start_date ASC, id ASC LIMIT 1'
        );
        $stmt->execute([$today]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    public function countPendingGeocoding(string $today): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM calendar_events WHERE ' . self::PENDING_GEOCODING);
        $stmt->execute([$today]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * The four point columns of `calendar_events`, under the core's manual
     * lock (Core\Geo\GeoPointStore): a point a chief placed is never
     * overwritten by the geocoding task.
     */
    public function points(): GeoPointStore
    {
        return new GeoPointStore($this->pdo, 'calendar_events');
    }

    /**
     * The last day of every stored event, by calendar and event id: what the
     * configuration page counts and fingerprints (issue #2112).
     *
     * @return array<int, array<int, string>>
     */
    public function lastDaysByCalendar(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, calendar_id, COALESCE(end_date, start_date) AS last_day FROM calendar_events ORDER BY id'
        );
        $stmt->execute();
        $days = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $days[(int) $row['calendar_id']][(int) $row['id']] = (string) $row['last_day'];
        }

        return $days;
    }

    /**
     * The ids of a calendar's events, their rows — and the calendar's place
     * in the index, so no event can be added either — locked until the
     * caller's transaction ends. SQLite has no such clause and one writer.
     *
     * @return list<int>
     */
    public function lockIdsOfCalendar(int $calendarId): array
    {
        $lock = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $stmt = $this->pdo->prepare('SELECT id FROM calendar_events WHERE calendar_id = ? ORDER BY id' . $lock);
        $stmt->execute([$calendarId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM calendar_events WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): CalendarEvent
    {
        return new CalendarEvent(
            id: (int) $row['id'],
            calendarId: (int) $row['calendar_id'],
            title: (string) $row['title'],
            startDate: (string) $row['start_date'],
            endDate: $row['end_date'] !== null ? (string) $row['end_date'] : null,
            startTime: $row['start_time'] !== null ? (string) $row['start_time'] : null,
            endTime: $row['end_time'] !== null ? (string) $row['end_time'] : null,
            location: $row['location'] !== null ? (string) $row['location'] : null,
            description: $row['description'] !== null ? (string) $row['description'] : null,
            sequence: (int) $row['sequence'],
            autoCreateRetro: (bool) $row['auto_create_retro'],
            createdBy: $row['created_by'] !== null ? (int) $row['created_by'] : null,
            updatedAt: (string) $row['updated_at'],
            point: GeoPoint::fromColumns($row['latitude'] ?? null, $row['longitude'] ?? null),
            pointIsManual: (bool) ($row['coordinates_are_manual'] ?? false),
            geocodingRevision: (int) ($row['geocoding_revision'] ?? 0)
        );
    }
}
