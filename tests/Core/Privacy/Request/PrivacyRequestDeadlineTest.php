<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Request;

use Core\Privacy\Request\PrivacyRequestDeadline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The deadline of a data-subject request (chantier RGPD, IT-10): one
 * calendar month after the reception, clamped to the month's last day, and
 * two more months chained from that first deadline once an extension was
 * announced; « approaching » from seven days before, the deadline day
 * included, « overdue » from the day after.
 */
final class PrivacyRequestDeadlineTest extends TestCase
{
    /** @return array<string, array{string, string}> received, first deadline */
    public static function initialDeadlines(): array
    {
        return [
            'an ordinary day' => ['2026-03-10', '2026-04-10'],
            'across the year' => ['2026-12-15', '2027-01-15'],
            'the 31st into a 30-day month' => ['2026-03-31', '2026-04-30'],
            'the 31st of January, ordinary year' => ['2027-01-31', '2027-02-28'],
            'the 31st of January, leap year' => ['2028-01-31', '2028-02-29'],
            'the 29th of January, ordinary year' => ['2027-01-29', '2027-02-28'],
            'the 30th into February' => ['2026-01-30', '2026-02-28'],
            'the last day of February stays on the 28th' => ['2027-02-28', '2027-03-28'],
            'the 31st of December' => ['2026-12-31', '2027-01-31'],
        ];
    }

    #[DataProvider('initialDeadlines')]
    public function testTheFirstDeadlineIsOneCalendarMonthClampedToTheMonthsEnd(string $received, string $expected): void
    {
        $this->assertSame($expected, PrivacyRequestDeadline::initial(self::date($received))->format('Y-m-d'));
        $this->assertSame($expected, PrivacyRequestDeadline::due(self::date($received), null)->format('Y-m-d'));
    }

    /** @return array<string, array{string, string}> received, extended deadline */
    public static function extendedDeadlines(): array
    {
        return [
            'an ordinary day' => ['2026-03-10', '2026-06-10'],
            // Chained from the first deadline (28 February), never from the
            // reception: the earlier of the two readings, never later than
            // the rule allows.
            'the 31st of January' => ['2027-01-31', '2027-04-28'],
            'across the year' => ['2026-11-30', '2027-02-28'],
            'the 31st of December' => ['2026-12-31', '2027-03-31'],
        ];
    }

    #[DataProvider('extendedDeadlines')]
    public function testAnExtensionAddsTwoMonthsToTheFirstDeadline(string $received, string $expected): void
    {
        $notified = self::date($received);

        $this->assertSame($expected, PrivacyRequestDeadline::due(self::date($received), $notified)->format('Y-m-d'));
    }

    public function testTheTimeOfDayOfTheReceptionDoesNotMoveTheDeadline(): void
    {
        $this->assertSame(
            '2026-04-10',
            PrivacyRequestDeadline::initial(new \DateTimeImmutable('2026-03-10 23:59:59'))->format('Y-m-d')
        );
    }

    public function testApproachingRunsFromSevenDaysBeforeToTheDeadlineDayIncluded(): void
    {
        $due = self::date('2026-04-10');

        $this->assertFalse(PrivacyRequestDeadline::isApproaching($due, self::date('2026-04-02')), 'Eight days before.');
        $this->assertTrue(PrivacyRequestDeadline::isApproaching($due, self::date('2026-04-03')), 'Seven days before.');
        $this->assertTrue(PrivacyRequestDeadline::isApproaching($due, new \DateTimeImmutable('2026-04-10 23:30')), 'The day itself.');
        $this->assertFalse(PrivacyRequestDeadline::isApproaching($due, self::date('2026-04-11')), 'The day after is late.');
        $this->assertSame(7, PrivacyRequestDeadline::APPROACHING_DAYS);
    }

    public function testOverdueStartsTheDayAfterTheDeadline(): void
    {
        $due = self::date('2026-04-10');

        $this->assertFalse(PrivacyRequestDeadline::isOverdue($due, new \DateTimeImmutable('2026-04-10 23:59:59')));
        $this->assertTrue(PrivacyRequestDeadline::isOverdue($due, new \DateTimeImmutable('2026-04-11 00:00:01')));
    }

    public function testAWeekendDoesNotMoveTheDeadline(): void
    {
        // 2026-04-11 is a Saturday: the deadline stays on it.
        $this->assertSame('2026-04-11', PrivacyRequestDeadline::initial(self::date('2026-03-11'))->format('Y-m-d'));
    }

    private static function date(string $iso): \DateTimeImmutable
    {
        return new \DateTimeImmutable($iso . ' 00:00:00');
    }
}
