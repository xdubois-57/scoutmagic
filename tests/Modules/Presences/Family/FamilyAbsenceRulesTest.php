<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Family;

use Core\Config\AppClock;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Modules\Calendar\Api\SectionEvent;
use Modules\Presences\Family\FamilyAbsenceRules;
use Modules\Presences\Family\MeetingWindow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Issue #1713, D5–D7: when a meeting starts and ends, and what a family
 * may still do about it at the four moments of the mockup — well before,
 * past the deadline, during, after.
 */
#[Group('database')]
final class FamilyAbsenceRulesTest extends TestCase
{
    private function window(string $date, ?string $start, ?string $endDate = null, ?string $end = null): MeetingWindow
    {
        return MeetingWindow::of(new SectionEvent(1, 1, 'Réunion', $date, $endDate ?? $date, $start, $end));
    }

    private function at(string $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable($moment, AppClock::zone());
    }

    public function testAWindowRunsFromItsStartTimeToItsEndTime(): void
    {
        $window = $this->window('2026-03-14', '14:00', null, '17:30');

        self::assertSame('2026-03-14 14:00:00', $window->start->format('Y-m-d H:i:s'));
        self::assertSame('2026-03-14 17:30:00', $window->end->format('Y-m-d H:i:s'));
        self::assertSame('Europe/Brussels', $window->start->getTimezone()->getName());
    }

    public function testAMeetingWithoutTimesLastsTheWholeDay(): void
    {
        $window = $this->window('2026-03-14', null);

        self::assertSame('2026-03-14 00:00:00', $window->start->format('Y-m-d H:i:s'));
        self::assertSame('2026-03-14 23:59:59', $window->end->format('Y-m-d H:i:s'));
        self::assertFalse($window->isOver($this->at('2026-03-14 23:00')));
    }

    public function testAMeetingWithAStartButNoEndTimeEndsAtTheEndOfItsLastDay(): void
    {
        $window = $this->window('2026-03-14', '14:00', '2026-03-15');

        self::assertSame('2026-03-15 23:59:59', $window->end->format('Y-m-d H:i:s'));
    }

    public function testAnEndBeforeTheStartIsReadAsTheStart(): void
    {
        $window = $this->window('2026-03-14', '14:00', null, '09:00');

        self::assertEquals($window->start, $window->end);
    }

    public function testAMalformedTimeFallsBackToTheDate(): void
    {
        $window = $this->window('2026-03-14', 'midi');

        self::assertSame('2026-03-14 00:00:00', $window->start->format('Y-m-d H:i:s'));
    }

    public function testAnUnreadableEndDateMakesTheWholeMeetingReadOnly(): void
    {
        $window = $this->window('2026-03-14', '14:00', 'jamais');

        self::assertTrue($window->isOver($this->at('2026-03-10 10:00')));
        self::assertFalse((new FamilyAbsenceRules())->mayExcuse($window, $this->at('2026-03-10 10:00')));
    }

    public function testAnUnreadableDateMakesTheMeetingReadOnly(): void
    {
        $window = $this->window('pas une date', '14:00');

        self::assertTrue($window->isOver($this->at('2026-03-14 10:00')));
        self::assertFalse((new FamilyAbsenceRules())->mayWriteComment($window, $this->at('2026-03-14 10:00')));
    }

    /**
     * @return iterable<string, array{string, bool, bool, bool, bool}>
     *         moment => excuse, withdraw, word, over
     */
    public static function moments(): iterable
    {
        yield 'well before' => ['2026-03-10 12:00', true, true, true, false];
        yield 'one second before the deadline' => ['2026-03-13 13:59:59', true, true, true, false];
        yield 'at the deadline' => ['2026-03-13 14:00', false, true, true, false];
        yield 'past the deadline' => ['2026-03-14 10:00', false, true, true, false];
        yield 'at the start' => ['2026-03-14 14:00', false, false, true, false];
        yield 'during' => ['2026-03-14 15:00', false, false, true, false];
        yield 'at the end' => ['2026-03-14 17:00', false, false, true, false];
        yield 'after' => ['2026-03-14 17:00:01', false, false, false, true];
    }

    #[DataProvider('moments')]
    public function testWhatAFamilyMayDoAtEachMoment(
        string $moment,
        bool $excuse,
        bool $withdraw,
        bool $word,
        bool $over
    ): void {
        $rules = new FamilyAbsenceRules(true, 24, 24);
        $window = $this->window('2026-03-14', '14:00', null, '17:00');
        $now = $this->at($moment);

        self::assertSame($excuse, $rules->mayExcuse($window, $now), 'excuse');
        self::assertSame($withdraw, $rules->mayWithdrawExcuse($window, $now), 'withdraw');
        self::assertSame($word, $rules->mayWriteComment($window, $now), 'word');
        self::assertSame($over, $window->isOver($now), 'over');
    }

    public function testWithoutTheLimitAnExcuseIsPossibleUntilTheStart(): void
    {
        $rules = new FamilyAbsenceRules(false, 24, 24);
        $window = $this->window('2026-03-14', '14:00');

        self::assertEquals($window->start, $rules->excuseDeadline($window));
        self::assertTrue($rules->mayExcuse($window, $this->at('2026-03-14 13:59')));
        self::assertFalse($rules->mayExcuse($window, $this->at('2026-03-14 14:00')));
    }

    public function testALateChangeIsOneWithinTheNotificationDelay(): void
    {
        $window = $this->window('2026-03-14', '14:00');
        $rules = new FamilyAbsenceRules(true, 24, 6);

        self::assertFalse($rules->isLateChange($window, $this->at('2026-03-14 07:59')));
        self::assertTrue($rules->isLateChange($window, $this->at('2026-03-14 08:00')));
        self::assertTrue($rules->isLateChange($window, $this->at('2026-03-14 15:00')));
        self::assertFalse((new FamilyAbsenceRules(true, 24, 0))->isLateChange($window, $this->at('2026-03-14 15:00')));
    }

    public function testRulesAreReadFromTheModuleSettings(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $this->seed($pdo, ['family_excuse_limit_enabled' => '0', 'family_excuse_deadline_hours' => '48',
            'family_late_change_notify_hours' => '0']);

        $rules = FamilyAbsenceRules::fromSettings(new SettingService(new SettingRepository($pdo)));

        self::assertFalse($rules->limitEnabled);
        self::assertSame(48, $rules->deadlineHours);
        self::assertSame(0, $rules->notifyHours);
    }

    public function testAnOutOfRangeSettingFallsBackToTheDefault(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $this->seed($pdo, ['family_excuse_deadline_hours' => '0', 'family_late_change_notify_hours' => '999']);

        $rules = FamilyAbsenceRules::fromSettings(new SettingService(new SettingRepository($pdo)));

        self::assertTrue($rules->limitEnabled);
        self::assertSame(24, $rules->deadlineHours);
        self::assertSame(24, $rules->notifyHours);
    }

    public function testMissingSettingsGiveTheDefaults(): void
    {
        $rules = FamilyAbsenceRules::fromSettings(
            new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()))
        );

        self::assertTrue($rules->limitEnabled);
        self::assertSame(24, $rules->deadlineHours);
        self::assertSame(24, $rules->notifyHours);
    }

    /**
     * @param array<string, string> $values
     */
    private function seed(\PDO $pdo, array $values): void
    {
        foreach ($values as $key => $value) {
            $pdo->prepare(
                "INSERT INTO settings (module_id, setting_key, setting_value, label, description)
                 VALUES ('presences', ?, ?, ?, '')"
            )->execute([$key, $value, $key]);
        }
    }
}
