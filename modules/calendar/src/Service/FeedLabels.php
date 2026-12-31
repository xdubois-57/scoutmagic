<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

/**
 * The names a feed writes in front of its events' titles (#2264), and what
 * tells a subscribed agenda that one of them changed. Built once per feed by
 * CalendarFeedLabelService, read by IcsBuilder.
 *
 * `$revision` is added to every event's SEQUENCE and `$changedAt` raises
 * every LAST-MODIFIED: renaming a section touches no event row, and an
 * agenda that caches by revision would otherwise keep the old SUMMARY. One
 * revision for all the calendars rather than one each, so that SEQUENCE
 * never goes down when an event moves from a calendar to another.
 */
final class FeedLabels
{
    /**
     * @param array<int, string> $byCalendarId
     */
    public function __construct(
        private array $byCalendarId,
        public readonly int $revision,
        public readonly \DateTimeImmutable $changedAt
    ) {
    }

    /** « [Dauphins] Réunion » — the title alone for a calendar unknown here. */
    public function summary(int $calendarId, string $title): string
    {
        $label = $this->byCalendarId[$calendarId] ?? '';
        if ($label === '') {
            return $title;
        }

        // A title that already carries exactly this prefix is not given a
        // second one: somebody may well have typed it.
        $prefix = '[' . $label . ']';

        return str_starts_with($title, $prefix) ? $title : $prefix . ' ' . $title;
    }

    public function sequence(int $eventSequence): int
    {
        return $eventSequence + $this->revision;
    }

    public function lastModified(\DateTimeImmutable $eventChangedAt): \DateTimeImmutable
    {
        return max($eventChangedAt, $this->changedAt);
    }
}
