<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Issue #1440: when a task ends its pass — an update installed or rolled
 * back, a backup restored, a full reset — `public/cron.php` exits right
 * after `processOverdue()`, before its end of pass. Everything after that
 * call runs on the code and the database the task just replaced: the
 * execution probe, the host security watch, the journal and login purges,
 * the end stamp.
 *
 * A source check, like {@see CronPassSingleFlightTest}: the entry point
 * cannot be run by a test without a crontab's environment, and what has to
 * hold is the order of a few statements in it.
 */
class CronPassEndsWithTheTaskThatReplacedItsGroundTest extends TestCase
{
    private string $source;

    protected function setUp(): void
    {
        $source = @file_get_contents(dirname(__DIR__, 2) . '/public/cron.php');
        $this->assertNotFalse($source, 'public/cron.php must be readable');
        $this->source = $source;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function endOfPass(): array
    {
        return [
            'the execution probe' => ['$cronFactsRecorded = \\Core\\System\\CronExecutionFacts::recordIfDue('],
            'the host security watch' => ['HostSecurityVersionWatch::afterCronProbe('],
            'the journal purge' => ['$journalService->cleanup('],
            'the login throttle purge' => ['LoginThrottler($connection))->purgeStale('],
            'the end-of-pass stamp' => ['CronPassEnd::record('],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('endOfPass')]
    public function testAStoppedPassExitsBeforeItsEndOfPass(string $call): void
    {
        $pass = strpos($this->source, '$runner->processOverdue(');
        $stopped = strpos($this->source, 'if ($runner->passStopped()) {');
        $work = strpos($this->source, $call);

        $this->assertIsInt($pass);
        $this->assertIsInt($stopped, 'public/cron.php must ask the runner whether a task ended the pass');
        $this->assertIsInt($work, "public/cron.php no longer contains {$call} — check this test still guards what it claims");
        $this->assertLessThan($stopped, $pass);
        $this->assertLessThan($work, $stopped, "{$call} must not run once a task has ended the pass");
    }

    public function testTheStoppedBranchExitsAndDoesNothingElseOfTheEndOfPass(): void
    {
        $start = strpos($this->source, 'if ($runner->passStopped()) {');
        $this->assertIsInt($start);
        $end = strpos($this->source, "\n}", $start);
        $this->assertIsInt($end);
        $branch = substr($this->source, $start, $end - $start);

        $statements = preg_replace('/\s+/', ' ', trim(substr($branch, strlen('if ($runner->passStopped()) {'))));

        $this->assertSame(
            'exit(0);',
            $statements,
            'the branch exits and does nothing else: the ground it stands on was replaced'
        );
    }
}
