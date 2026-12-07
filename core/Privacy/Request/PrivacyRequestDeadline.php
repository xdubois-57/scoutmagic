<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

use Core\Service\DateInput;

/**
 * The deadline of a data-subject request (GDPR article 12.3, chantier
 * RGPD IT-10): one month from its reception, extended by two more months
 * when the person was told so within the first one. Pure: dates in,
 * dates out, no clock of its own.
 *
 * **A month is a calendar month, and ends on the same day of the month**
 * (Regulation 1182/71, article 3.2.c): received on 15 January, due on
 * 15 February. **A day the month does not have is its last day**: received
 * on 31 January, due on 28 February (29 in a leap year); on 31 March, due on
 * 30 April.
 *
 * **The extension adds two months to the first deadline, not three to the
 * reception**: received on 31 January, first due on 28 February, then on
 * 28 April — not 30 April. Of the two readings of « prolongée de deux
 * mois », it is the one that is never later, so a unit following the date
 * the site shows cannot be late by the other.
 *
 * Neither a week-end nor a public holiday moves a deadline: the date shown
 * is never later than the one the rule gives.
 */
final class PrivacyRequestDeadline
{
    /** The first deadline, in months from the reception. */
    public const MONTHS = 1;

    /** What the extension adds to the first deadline, in months. */
    public const EXTENSION_MONTHS = 2;

    /**
     * How many days before its deadline a request counts as approaching —
     * a week, enough to finish an answer under way without crying wolf for
     * a whole month.
     */
    public const APPROACHING_DAYS = 7;

    /** The first deadline: one calendar month after the reception. */
    public static function initial(\DateTimeImmutable $receivedOn): \DateTimeImmutable
    {
        return self::addMonths(self::day($receivedOn), self::MONTHS);
    }

    /**
     * The deadline in force: the first one, or two months after it once
     * the person was told of the extension.
     */
    public static function due(
        \DateTimeImmutable $receivedOn,
        ?\DateTimeImmutable $extensionNotifiedOn
    ): \DateTimeImmutable {
        $initial = self::initial($receivedOn);

        return $extensionNotifiedOn === null ? $initial : self::addMonths($initial, self::EXTENSION_MONTHS);
    }

    /** Whether $due is behind $today: the request is late. */
    public static function isOverdue(\DateTimeImmutable $due, \DateTimeImmutable $today): bool
    {
        return $due->format('Y-m-d') < $today->format('Y-m-d');
    }

    /**
     * Whether $due falls today or within {@see APPROACHING_DAYS} days.
     * Compared as calendar days written out, so that the clocks the two
     * dates were read on cannot move one across midnight.
     */
    public static function isApproaching(\DateTimeImmutable $due, \DateTimeImmutable $today): bool
    {
        $day = $due->format('Y-m-d');

        return $day >= $today->format('Y-m-d')
            && $day <= self::day($today)->modify('+' . self::APPROACHING_DAYS . ' days')->format('Y-m-d');
    }

    /**
     * $day plus $months calendar months, on the same day of the month, or
     * on the target month's last day when it has no such day.
     */
    private static function addMonths(\DateTimeImmutable $day, int $months): \DateTimeImmutable
    {
        $index = (int) $day->format('Y') * 12 + (int) $day->format('n') - 1 + $months;
        $first = DateInput::firstOfMonth(intdiv($index, 12), $index % 12 + 1);
        $last = (int) $first->format('t');

        return $first->setDate(
            (int) $first->format('Y'),
            (int) $first->format('n'),
            min((int) $day->format('j'), $last)
        );
    }

    /** Midnight of the same calendar day, on the same clock. */
    private static function day(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTime(0, 0);
    }
}
