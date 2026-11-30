<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Health\Security;

use Core\Config\AppClock;
use Core\Maintenance\Health\Security\ComponentAssessment;
use Core\Maintenance\Health\Security\HostInventory;
use Core\Maintenance\Health\Security\HostSecurityEvaluator;
use Core\Maintenance\Health\Security\HostSecurityScreen;
use Core\Maintenance\Health\Security\HostSecuritySnapshot;
use Core\Maintenance\Health\Security\RuntimeVersions;
use Core\Maintenance\Health\Security\WebRuntimeFacts;
use Core\System\CronExecutionFacts;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1632, decision 4: what the box says beside the frozen snapshot —
 * the next check's date, a measurement newer than the check, and
 * « Rien à demander pour l'instant » only when a check is due within the hour.
 */
final class HostSecurityScreenTest extends TestCase
{
    private const CHECKED_AT = 1_800_000_000;
    private const NOW = self::CHECKED_AT + 3 * 86400;

    /** The snapshot the last helper built, which line() reads by default. */
    private ?HostSecuritySnapshot $current = null;

    /** The support archive of the issue: checked before any measurement, measured three days later. */
    public function testAMeasurementNewerThanTheCheckIsShownWithItsDateAndTheNextCheck(): void
    {
        $nextWeek = self::CHECKED_AT + 7 * 86400;
        $screen = $this->screen($this->unmeasuredSnapshot(), $this->web('8.5.13', self::NOW - 600), $nextWeek);

        $this->assertSame('le ' . $this->moment($nextWeek), $screen->nextCheckLabel());
        $this->assertSame(
            'Mesure disponible depuis le ' . $this->moment(self::NOW - 600)
                . ' (PHP 8.5.13) : prise en compte au prochain contrôle, le ' . $this->moment($nextWeek) . '.',
            $screen->pendingMeasurement($this->line('php_web'))
        );
        $this->assertNull($screen->pendingMeasurement($this->line('php_cron')), 'the cron has still not measured');
        $this->assertFalse($screen->recheckSoon());
        $this->assertStringNotContainsString('Rien à demander', $screen->action($this->line('php_web')));
        $this->assertStringNotContainsString('Rien à demander', $screen->action($this->line('php_cron')));
        $this->assertStringNotContainsString('la prochaine mesure complétera', $screen->action($this->line('php_cron')));
    }

    /** With a check due within the hour, and only then, there is nothing to ask. */
    public function testNothingToAskOnlyWhenACheckIsDueWithinTheHour(): void
    {
        $soon = self::NOW + 1200;
        $screen = $this->screen($this->unmeasuredSnapshot(), null, $soon);

        $this->assertTrue($screen->recheckSoon());
        $this->assertSame(
            'Rien à demander pour l\'instant : un nouveau contrôle est prévu le ' . $this->moment($soon) . '.',
            $screen->action($this->line('php_cron'))
        );

        $later = $this->screen($this->unmeasuredSnapshot(), null, self::NOW + HostSecuritySnapshot::EARLY_RECHECK_SECONDS + 60);
        $this->assertFalse($later->recheckSoon());
        $this->assertStringStartsWith('Cette ligne sera reprise au prochain contrôle, le ', $later->action($this->line('php_cron')));
    }

    public function testARunningCheckIsSaidToBeRunning(): void
    {
        $screen = HostSecurityScreen::build(
            $this->unmeasuredSnapshot(),
            $this->web('8.5.13', self::NOW - 60),
            null,
            ['status' => 'processing', 'run_at' => '2027-01-01 00:00:00'],
            self::NOW
        );

        $this->assertSame('en cours', $screen->nextCheckLabel());
        $this->assertStringEndsWith('prise en compte par le contrôle en cours.', (string) $screen->pendingMeasurement($this->line('php_web')));
        $this->assertSame('Rien à demander pour l\'instant.', $screen->action($this->line('php_web')));
    }

    /** Past the 48 hours, the line keeps what the check wrote: why, and what to check. */
    public function testAnOverdueLineKeepsTheReasonTheCheckGave(): void
    {
        $snapshot = $this->unmeasuredSnapshot(['cron' => self::CHECKED_AT - HostSecuritySnapshot::MEASUREMENT_RETRY_SECONDS], ['cron']);
        $screen = $this->screen($snapshot, null, self::NOW + 600);

        $this->assertSame(HostInventory::OVERDUE_ACTIONS['cron'], $screen->action($this->line('php_cron', $snapshot)));
    }

    /** The same version measured again is no news; a line evaluated keeps its own action. */
    public function testTheSameVersionMeasuredAgainChangesNothing(): void
    {
        $snapshot = new HostSecuritySnapshot(self::CHECKED_AT, (new HostSecurityEvaluator())->evaluate(
            HostInventory::collect($this->web('8.5.12', self::CHECKED_AT - 60), null, null, null, self::CHECKED_AT),
            [],
            []
        ), true);
        $screen = $this->screen($snapshot, $this->web('8.5.12', self::NOW - 60), self::CHECKED_AT + 7 * 86400);

        $this->assertNull($screen->pendingMeasurement($this->line('php_web', $snapshot)));
        $this->assertSame($this->line('php_web', $snapshot)->action, $screen->action($this->line('php_web', $snapshot)));
    }

    /**
     * A queued check long past its time means the cron is not running:
     * nothing is imminent, and the screen says what to check instead of
     * « Rien à demander » under a date already gone.
     */
    public function testACheckLongPastItsTimeSaysTheCronIsNotRunning(): void
    {
        $missed = self::NOW - 2 * 86400;
        $screen = $this->screen($this->unmeasuredSnapshot(), $this->web('8.5.13', self::NOW - 600), $missed);

        $this->assertTrue($screen->checkOverdue());
        $this->assertFalse($screen->recheckSoon());
        $this->assertSame(
            'prévu le ' . $this->moment($missed) . ', il n\'a pas tourné : vérifiez que la tâche planifiée (cron) fonctionne',
            $screen->nextCheckLabel()
        );
        $expected = 'Le contrôle prévu le ' . $this->moment($missed) . ' n\'a pas tourné : vérifiez que la tâche planifiée (cron) fonctionne.';
        $this->assertSame($expected, $screen->action($this->line('php_cron')));
        $this->assertSame($expected, $screen->action($this->line('php_web')));
        $this->assertStringNotContainsString('Rien à demander', $expected);
    }

    /** A check a few minutes late is only waiting for the cron's next pass. */
    public function testACheckAFewMinutesLateIsStillDue(): void
    {
        $screen = $this->screen($this->unmeasuredSnapshot(), null, self::NOW - 300);

        $this->assertFalse($screen->checkOverdue());
        $this->assertTrue($screen->recheckSoon());
    }

    /** Nothing queued: the header says what will happen rather than a date nobody set. */
    public function testWithoutAQueuedCheckTheHeaderSaysWhenItWillRun(): void
    {
        $screen = HostSecurityScreen::build($this->unmeasuredSnapshot(), null, null, null, self::NOW);

        $this->assertSame('au prochain passage de la tâche planifiée', $screen->nextCheckLabel());
    }

    /**
     * @param array<string, int> $gaps
     * @param list<string> $overdue
     */
    private function unmeasuredSnapshot(array $gaps = [], array $overdue = []): HostSecuritySnapshot
    {
        return $this->current = new HostSecuritySnapshot(self::CHECKED_AT, (new HostSecurityEvaluator())->evaluate(
            HostInventory::collect(null, null, 'mysql', '10.11.6-MariaDB', self::CHECKED_AT, $overdue),
            [],
            []
        ), true, $gaps);
    }

    private function screen(HostSecuritySnapshot $snapshot, ?WebRuntimeFacts $web, int $nextAt, ?CronExecutionFacts $cron = null): HostSecurityScreen
    {
        $this->current = $snapshot;

        return HostSecurityScreen::build(
            $snapshot,
            $web,
            $cron,
            ['status' => 'pending', 'run_at' => date('Y-m-d H:i:s', $nextAt)],
            self::NOW
        );
    }

    private function line(string $subject, ?HostSecuritySnapshot $snapshot = null): ComponentAssessment
    {
        $line = ($snapshot ?? $this->current)?->find($subject);
        $this->assertNotNull($line, $subject);

        return $line;
    }

    private function web(string $php, int $at): WebRuntimeFacts
    {
        return new WebRuntimeFacts($at, 'fpm-fcgi', new RuntimeVersions($php, null, null, null));
    }

    private function moment(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(AppClock::zone())->format('d/m/Y à H:i');
    }
}
