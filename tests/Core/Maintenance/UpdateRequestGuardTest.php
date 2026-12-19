<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\LiveUpdateAttempt;
use Core\Maintenance\UpdateHistoryRepository;
use Core\Maintenance\UpdateRequestGuard;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * What counts as an attempt still alive at a target (issue #1869) — the
 * question every install entry point now asks before queuing one.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class UpdateRequestGuardTest extends TestCase
{
    private const URL = 'https://github.com/owner/repo/releases/download/v9.0.0/scoutmagic-9.0.0.zip';

    private \PDO $pdo;
    private UpdateHistoryRepository $history;
    private SchedulerRepository $scheduler;
    private UpdateRequestGuard $guard;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->history = new UpdateHistoryRepository($this->pdo);
        $this->scheduler = new SchedulerRepository($this->pdo);
        $this->guard = new UpdateRequestGuard($this->history, new SchedulerService($this->scheduler));
    }

    private function queued(string $versionTo, string $runAt = '2000-01-01 00:00:00', ?string $reference = null): int
    {
        $id = $this->history->create('8.0.0', $versionTo, false, null);
        $this->scheduler->create(
            'core',
            'install_update',
            $runAt,
            (string) json_encode(['history_id' => $id, 'download_url' => self::URL]),
            $reference
        );

        return $id;
    }

    private function setProgressAt(int $id, string $at): void
    {
        $this->pdo->prepare('UPDATE update_history SET progress_at = ? WHERE id = ?')->execute([$at, $id]);
    }

    public function testAQueuedInstallWithItsTaskIsAlive(): void
    {
        $id = $this->queued('9.0.0');

        $live = $this->guard->liveAttempt('9.0.0', self::URL);

        $this->assertNotNull($live);
        $this->assertSame($id, $live->history->id);
        $this->assertTrue($live->isQueued());
    }

    /**
     * Finished rows accumulate; they must not crowd a live one out of the
     * reading that decides whether it is alive (#1869 review).
     */
    public function testAQueuedInstallStaysAliveBehindManyFinishedTasks(): void
    {
        $id = $this->queued('9.0.0');
        for ($i = 0; $i < 150; $i++) {
            $done = $this->scheduler->create('core', 'install_update', '2001-01-01 00:00:00', '{}', null);
            $this->pdo->prepare("UPDATE scheduled_actions SET status = 'completed' WHERE id = ?")->execute([$done]);
        }

        $live = $this->guard->liveAttempt('9.0.0', self::URL);

        $this->assertNotNull($live);
        $this->assertSame($id, $live->history->id);
    }

    public function testAnotherVersionIsNotTheSameTarget(): void
    {
        $this->queued('9.0.0');

        $this->assertNull($this->guard->liveAttempt('9.0.1'));
        $this->assertNotNull($this->guard->liveAttempt(), 'any target: the page still reports it');
    }

    public function testTheSameVersionFromAnotherArchiveIsNotTheSameTarget(): void
    {
        $this->queued('9.0.0');

        $this->assertNull($this->guard->liveAttempt('9.0.0', 'https://github.com/other/repo/releases/download/x.zip'));
    }

    /**
     * The webhook spells the repository as GitHub does, the manual install
     * as the settings were typed: the same archive either way (#1869 review).
     */
    public function testTheSameArchiveSpelledInAnotherCaseIsTheSameTarget(): void
    {
        $this->queued('9.0.0');

        $this->assertNotNull($this->guard->liveAttempt('9.0.0', strtoupper(self::URL)));
    }

    /**
     * A pending row nothing will ever start — what AbandonedInstallSweeper
     * closes — must not stop a retry while it waits to be swept.
     */
    public function testAPendingRowWithNoTaskIsNotAlive(): void
    {
        $this->history->create('8.0.0', '9.0.0', false, null);

        $this->assertNull($this->guard->liveAttempt('9.0.0'));
    }

    public function testACancelledTaskLeavesItsRowNotAlive(): void
    {
        $this->queued('9.0.0');
        $this->pdo->exec("UPDATE scheduled_actions SET status = 'canceled'");

        $this->assertNull($this->guard->liveAttempt('9.0.0'));
    }

    public function testARunningInstallIsAliveWhateverItsTask(): void
    {
        $id = $this->history->create('8.0.0', '9.0.0', false, null);
        $this->history->setStatus($id, 'migrating');

        $live = $this->guard->liveAttempt('9.0.0', self::URL);

        $this->assertNotNull($live);
        $this->assertFalse($live->isQueued());
    }

    /**
     * Silent past the watchdog: findInProgress() would close it on its next
     * call. It is not alive, and asking must not close it either — the
     * guard only reads.
     */
    public function testAStalledRunningInstallIsNotAliveAndIsLeftAsItIs(): void
    {
        $id = $this->history->create('8.0.0', '9.0.0', false, null);
        $this->history->setStatus($id, 'installing');
        $this->setProgressAt($id, (new \DateTimeImmutable('-20 minutes'))->format('Y-m-d H:i:s'));

        $this->assertNull($this->guard->liveAttempt('9.0.0'));
        $this->assertSame('installing', $this->history->findById($id)?->status);
    }

    public function testFinishedAttemptsAreNeverAlive(): void
    {
        foreach (['completed', 'failed', 'rolled_back', 'skipped'] as $status) {
            $id = $this->queued('9.0.0');
            $this->pdo->prepare('UPDATE update_history SET status = ? WHERE id = ?')->execute([$status, $id]);
        }

        $this->assertNull($this->guard->liveAttempt('9.0.0'));
    }

    public function testAWeeklySlotIsScheduledAndAnImmediateInstallIsNot(): void
    {
        $this->queued('9.0.0', '2099-01-04 03:00:00', 'scheduled_install');
        $weekly = $this->guard->liveAttempt('9.0.0');
        $this->assertNotNull($weekly);
        $this->assertSame('2099-01-04 03:00:00', $weekly->scheduledFor()?->format('Y-m-d H:i:s'));
        $this->assertSame('scheduled_install', $weekly->taskReference());

        $this->queued('9.1.0', (new \DateTimeImmutable('+60 seconds'))->format('Y-m-d H:i:s'));
        $waiting = $this->guard->liveAttempt('9.1.0');
        $this->assertNotNull($waiting);
        $this->assertNull($waiting->scheduledFor(), 'a minute-by-minute artifact wait is not a planned date');
    }

    public function testLiveAttemptsListsEveryLiveOneNewestFirst(): void
    {
        $this->assertSame([], $this->guard->liveAttempts());

        $this->queued('9.0.0', '2099-01-04 03:00:00', 'scheduled_install');
        $this->queued('9.0.1');

        $versions = array_map(
            static fn (LiveUpdateAttempt $attempt): string => $attempt->history->versionTo,
            $this->guard->liveAttempts()
        );
        $this->assertEqualsCanonicalizing(['9.0.0', '9.0.1'], $versions);
        $this->assertSame(
            $this->guard->liveAttempts()[0]->history->id,
            $this->guard->liveAttempt()?->history->id,
            'liveAttempt() answers the first of them'
        );
        $this->assertSame([], $this->guard->liveAttempts('9.9.9'));
    }

    public function testSerializedRunsTheWorkAndAnswersItsResult(): void
    {
        $this->assertSame(42, $this->guard->serialized(static fn(): int => 42));
    }
}
