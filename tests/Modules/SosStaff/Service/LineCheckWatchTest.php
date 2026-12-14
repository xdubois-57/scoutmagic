<?php

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Service;

use Core\Scheduler\SchedulerService;
use Modules\SosStaff\Service\LineCheckWatch;
use Modules\SosStaff\Service\SosSettingsService;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1520: the scheduler that checks the SOS line — and applies every
 * change of duty — has stopped. Judged from the last check it recorded, or,
 * before any was recorded, from the hourly run still waiting.
 */
class LineCheckWatchTest extends TestCase
{
    private const NOW = '2026-12-14 12:00:00';

    /**
     * @param list<array{status: string, reference: string, run_at: string}> $rows
     */
    private function watch(?string $lastCheck, array $rows = [], bool $withScheduler = true): LineCheckWatch
    {
        $settings = $this->createStub(SosSettingsService::class);
        $settings->method('lastLineCheckAt')->willReturn(
            $lastCheck !== null ? new \DateTimeImmutable($lastCheck) : null
        );
        $scheduler = null;
        if ($withScheduler) {
            $scheduler = $this->createStub(SchedulerService::class);
            $scheduler->method('findAllForTask')->willReturn($rows);
        }

        return new LineCheckWatch($settings, $scheduler, static fn() => new \DateTimeImmutable(self::NOW));
    }

    public function testARecentCheckIsNotStale(): void
    {
        $watch = $this->watch('2026-12-14 09:30:00');

        self::assertFalse($watch->isStale());
        self::assertSame('2026-12-14 09:30', $watch->lastCheckAt()?->format('Y-m-d H:i'));
    }

    public function testACheckOlderThanThreeHoursIsStale(): void
    {
        self::assertTrue($this->watch('2026-12-14 08:59:00')->isStale());
    }

    /** The recorded check decides; a pending row does not contradict it. */
    public function testARecentCheckIsNotOverruledByAnOldPendingRun(): void
    {
        $watch = $this->watch('2026-12-14 11:00:00', [
            ['status' => 'pending', 'reference' => 'hourly', 'run_at' => '2026-12-13 00:00:00'],
        ]);

        self::assertFalse($watch->isStale());
    }

    public function testWithNoCheckYetAnHourlyRunLongOverdueIsStale(): void
    {
        $watch = $this->watch(null, [
            ['status' => 'pending', 'reference' => 'hourly', 'run_at' => '2026-12-14 09:30:00'],
        ]);

        self::assertTrue($watch->isStale());
        self::assertNull($watch->lastCheckAt());
    }

    public function testWithNoCheckYetAnHourlyRunJustDueIsNotStale(): void
    {
        $watch = $this->watch(null, [
            ['status' => 'pending', 'reference' => 'hourly', 'run_at' => '2026-12-14 10:30:00'],
        ]);

        self::assertFalse($watch->isStale());
    }

    /** A run a killed pass left « processing » is still waiting, with the cron stopped. */
    public function testWithNoCheckYetAnHourlyRunLeftProcessingCounts(): void
    {
        $watch = $this->watch(null, [
            ['status' => 'processing', 'reference' => 'hourly', 'run_at' => '2026-12-14 09:30:00'],
        ]);

        self::assertTrue($watch->isStale());
    }

    /**
     * Elapsed time, not the wall clock: the night clocks go forward, 04:30
     * summer time is only 2h45 after 00:45 winter time — not stale yet.
     */
    public function testTheThresholdIsElapsedTimeAcrossAChangeOfTime(): void
    {
        $zone = new \DateTimeZone('Europe/Brussels');
        $settings = $this->createStub(SosSettingsService::class);
        $settings->method('lastLineCheckAt')->willReturn(new \DateTimeImmutable('2026-03-29 00:45:00', $zone));

        $at = static fn(string $time): \Closure => static fn() => new \DateTimeImmutable($time, $zone);
        self::assertFalse((new LineCheckWatch($settings, null, $at('2026-03-29 04:30:00')))->isStale());
        self::assertTrue((new LineCheckWatch($settings, null, $at('2026-03-29 04:50:00')))->isStale());
    }

    /** Only the hourly run that is still waiting counts — not a done one, not a transition. */
    public function testWithNoCheckYetOnlyAWaitingHourlyRunCounts(): void
    {
        $watch = $this->watch(null, [
            ['status' => 'done', 'reference' => 'hourly', 'run_at' => '2026-12-13 00:00:00'],
            ['status' => 'pending', 'reference' => 'transition-2026-12-13', 'run_at' => '2026-12-13 00:00:00'],
        ]);

        self::assertFalse($watch->isStale());
    }

    public function testWithNoCheckAndNoSchedulerNothingIsClaimed(): void
    {
        self::assertFalse($this->watch(null, withScheduler: false)->isStale());
    }
}
