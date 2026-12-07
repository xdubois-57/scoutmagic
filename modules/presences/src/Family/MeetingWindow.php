<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

use Core\Config\AppClock;
use Core\Service\DateInput;
use Modules\Calendar\Api\SectionEvent;

/**
 * When a meeting starts and ends, on the application clock (#1713, D6).
 *
 * - Start: the start date at its start time, or at 00:00 without one.
 * - End: the end date at its end time, or at 23:59:59 without one — an
 *   all-day Saturday is not over until Saturday is.
 *
 * An end that would fall before the start (a time typed the wrong way
 * round) is read as the start: a meeting never ends before it begins.
 * A start or end date that cannot be read places the whole meeting in
 * 1970: over, so read-only.
 */
final class MeetingWindow
{
    private function __construct(
        public readonly \DateTimeImmutable $start,
        public readonly \DateTimeImmutable $end
    ) {
    }

    public static function of(SectionEvent $event): self
    {
        $zone = AppClock::zone();
        if (DateInput::iso($event->startDate) === null || DateInput::iso($event->endDate) === null) {
            $past = (new \DateTimeImmutable('@0'))->setTimezone($zone);

            return new self($past, $past);
        }
        $start = self::at($event->startDate, $event->startTime, '00:00:00', $zone);
        $end = self::at($event->endDate, $event->endTime, '23:59:59', $zone);

        return new self($start, $end < $start ? $start : $end);
    }

    public function hasStarted(\DateTimeImmutable $now): bool
    {
        return $now >= $this->start;
    }

    public function isOver(\DateTimeImmutable $now): bool
    {
        return $now > $this->end;
    }

    private static function at(
        string $date,
        ?string $time,
        string $fallback,
        \DateTimeZone $zone
    ): \DateTimeImmutable {
        $clock = $time !== null && preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $time) === 1
            ? (strlen($time) <= 5 ? $time . ':00' : $time)
            : $fallback;
        // The date was checked by of(); an unreadable time falls back to
        // the date alone, which is what the calendar shows.
        return DateInput::fromStorage($date . ' ' . $clock, $zone)
            ?? DateInput::fromStorage($date . ' ' . $fallback, $zone)
            ?? (new \DateTimeImmutable('@0'))->setTimezone($zone);
    }
}
