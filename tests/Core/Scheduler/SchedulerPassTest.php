<?php

declare(strict_types=1);

namespace Tests\Core\Scheduler;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\AbandonAwareTaskHandler;
use Core\Scheduler\PassEnd;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerRunner;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * What ONE scheduler pass does, and — above all — what it deliberately
 * does not do.
 *
 * These cases used to live in `SchedulerContinuationTest`, alongside the
 * self-continuation chain that has since been removed: with a real
 * crontab now required and verified at installation, `public/cron.php`
 * is the one engine and nothing hops. The chain's own assertions went
 * with it; these did not, because what they pin is `SchedulerRunner`'s
 * own behaviour and it is still load-bearing:
 *
 * - the optional deadline stops a pass from TAKING ON new work rather
 *   than interrupting work in flight, and hands untouched rows back to
 *   `pending` instead of stranding them at `processing`;
 * - a task created WHILE a pass is running is never run by that pass,
 *   which is the guarantee `Task\InstallUpdateHandler` relies on when it
 *   schedules the schema migration instead of running it in the process
 *   that has just replaced every file on disk
 *   (`Tests\Architecture\SelfUpdateMigrationBoundaryTest`);
 * - a pass that DIED in the middle of its list (issue #1439) costs the
 *   next pass nothing for the tasks it never reached, and the task it was
 *   running is retried a bounded number of times, not for ever.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SchedulerPassTest extends TestCase
{
    private \PDO $pdo;
    private SchedulerRepository $repo;
    private SchedulerRunner $runner;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->repo = new SchedulerRepository($this->pdo);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->runner = new SchedulerRunner($this->repo, $journal);

        $this->runner->setTaskContext(new TaskContext(
            $this->createStub(Connection::class),
            $this->createStub(EncryptionService::class),
            $this->createStub(MailService::class),
            $journal,
            new SettingService(new SettingRepository($this->pdo)),
            $this->createStub(UserAccountRepository::class),
            sys_get_temp_dir()
        ));
    }

    private function countingHandler(): TaskHandlerInterface
    {
        return new class implements TaskHandlerInterface {
            public int $calls = 0;

            public function handle(array $payload, TaskContext $context): void
            {
                $this->calls++;
            }
        };
    }

    /** A handler that says it was told, or throws when told (#2148). */
    private function abandonAwareHandler(bool $throws = false): AbandonAwareTaskHandler
    {
        return new class ($throws) implements AbandonAwareTaskHandler {
            /** @var array<int, array<string, mixed>> */
            public array $told = [];

            public function __construct(private bool $throws)
            {
            }

            public function handle(array $payload, TaskContext $context): void
            {
            }

            public function onAbandoned(array $payload, TaskContext $context): void
            {
                $this->told[] = $payload;
                if ($this->throws) {
                    throw new \RuntimeException('hook broke');
                }
            }
        };
    }

    /** Takes a task to the abandon ceiling, then runs the pass that gives up on it. */
    private function abandonForGood(int $id): void
    {
        for ($cycle = 1; $cycle <= SchedulerRepository::ABANDON_AFTER_ATTEMPTS; $cycle++) {
            $this->abandonWhileRunning($id);
            $this->runner->processOverdue();
        }
    }

    private function queue(int $count): void
    {
        $past = (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
        for ($i = 0; $i < $count; $i++) {
            $this->repo->create('core', 'test_task', $past, null, 'ref-' . $i);
        }
    }

    /** @return array<string, int> status => count */
    private function statusCounts(): array
    {
        $rows = $this->pdo->query('SELECT status, COUNT(*) AS n FROM scheduled_actions GROUP BY status')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    public function testAPassRunsEveryDueTaskWhenNoDeadlineBoundsIt(): void
    {
        $handler = $this->countingHandler();
        $this->runner->registerHandler('core', 'test_task', $handler);
        $this->queue(3);

        $processed = $this->runner->processOverdue();

        $this->assertSame(3, $processed);
        $this->assertSame(3, $handler->calls);
        $this->assertSame(0, $this->repo->countOverdue());
    }

    /**
     * The trap this could easily have fallen into: claimOverdue() flips
     * EVERY due row to 'processing' up front, and nothing ever re-claims a
     * 'processing' row. Stopping at the deadline without handing the
     * untouched rows back would strand them forever — a queue that
     * silently loses tasks is far worse than a queue that drains slowly.
     */
    public function testTasksNotStartedWithinTheBudgetGoBackToPendingNotProcessing(): void
    {
        $handler = $this->countingHandler();
        $this->runner->registerHandler('core', 'test_task', $handler);
        $this->queue(3);

        // A deadline already in the past: the first task still runs (a pass
        // must always achieve something), the other two are released.
        $processed = $this->runner->processOverdue(microtime(true) - 1);

        $this->assertSame(1, $processed);
        $this->assertSame(1, $handler->calls);
        $this->assertSame(['done' => 1, 'pending' => 2], $this->statusCounts());
        $this->assertSame(2, $this->repo->countOverdue());
    }

    public function testTheReleasedTasksAreRunByTheNextPass(): void
    {
        $handler = $this->countingHandler();
        $this->runner->registerHandler('core', 'test_task', $handler);
        $this->queue(3);

        $this->runner->processOverdue(microtime(true) - 1);
        $this->runner->processOverdue(microtime(true) - 1);
        $this->runner->processOverdue(microtime(true) - 1);

        $this->assertSame(3, $handler->calls);
        $this->assertSame(['done' => 3], $this->statusCounts());
        $this->assertSame(0, $this->repo->countOverdue());
    }

    /**
     * A release is not a failure: nothing was attempted, so `attempts`
     * must not move and `last_error` must stay empty. Otherwise a busy
     * queue would slowly mark every task as having failed repeatedly.
     */
    public function testAReleasedTaskIsNotRecordedAsHavingFailed(): void
    {
        $this->runner->registerHandler('core', 'test_task', $this->countingHandler());
        $this->queue(2);

        $this->runner->processOverdue(microtime(true) - 1);

        $row = $this->pdo->query("SELECT attempts, last_error FROM scheduled_actions WHERE status = 'pending'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(0, (int) $row['attempts']);
        $this->assertNull($row['last_error']);
    }

    /**
     * The separation `Task\InstallUpdateHandler` depends on, asserted
     * rather than assumed: a task created WHILE a pass is running is never
     * run by that pass.
     *
     * That handler replaces every file on disk and then schedules the
     * schema migration instead of running it, precisely so that a
     * different process — one where every class is loaded from the new
     * files — does the migrating. If a pass could pick up a task its own
     * handler had just created, that separation would be an illusion and
     * the mixed-code bug class would be back.
     *
     * processOverdue() claims its task list once, up front
     * (SchedulerRepository::claimOverdue()), and iterates that snapshot.
     */
    public function testATaskScheduledByARunningTaskIsNotRunByTheSamePass(): void
    {
        $ranInThisPass = [];
        $scheduler = new \Core\Scheduler\SchedulerService($this->repo);

        $spawner = new class ($scheduler, $ranInThisPass) implements TaskHandlerInterface {
            /** @param array<string> $log */
            public function __construct(
                private \Core\Scheduler\SchedulerService $scheduler,
                private array &$log
            ) {
            }

            public function handle(array $payload, TaskContext $context): void
            {
                $this->log[] = 'spawner';
                // Due immediately — the strongest form of the question.
                $this->scheduler->scheduleAfter('core', 'spawned_task', 0, []);
            }
        };

        $spawned = new class ($ranInThisPass) implements TaskHandlerInterface {
            /** @param array<string> $log */
            public function __construct(private array &$log)
            {
            }

            public function handle(array $payload, TaskContext $context): void
            {
                $this->log[] = 'spawned';
            }
        };

        $this->runner->registerHandler('core', 'test_task', $spawner);
        $this->runner->registerHandler('core', 'spawned_task', $spawned);
        $this->queue(1);

        $this->runner->processOverdue();

        $this->assertSame(['spawner'], $ranInThisPass, 'the spawned task must wait for a later pass');
        $this->assertSame(1, $this->repo->countOverdue(), 'and it must still be queued, not lost');

        // A later pass — a different process, in production — runs it.
        $this->runner->processOverdue();
        $this->assertSame(['spawner', 'spawned'], $ranInThisPass);
    }

    /**
     * Backdate a row to « claimed and started seven hours ago, by a pass
     * that is gone » — the state a killed process leaves, which no test
     * can produce by actually killing one.
     */
    private function abandonWhileRunning(int $id): void
    {
        $longAgo = (new \DateTimeImmutable('-7 hours'))->format('Y-m-d H:i:s');
        $this->pdo->prepare(
            "UPDATE scheduled_actions SET status = 'processing', claimed_at = ?, started_at = ? WHERE id = ?"
        )->execute([$longAgo, $longAgo, $id]);
    }

    /**
     * Issue #1439, the scenario: a pass claims its list, the first task
     * takes the process down, and the others were never reached. They go
     * back to the queue at the NEXT pass and run there — not six hours
     * later — while the task that was running keeps the reclaim delay of
     * decision #446, since nothing here can prove it is not still running.
     */
    public function testAPassKilledMidListLeavesNothingButTheRunningTaskBehind(): void
    {
        $handler = $this->countingHandler();
        $this->runner->registerHandler('core', 'test_task', $handler);
        $this->queue(4);

        // The dead pass: everything claimed, the first one started, and
        // then the process is gone.
        $claimed = $this->repo->claimOverdue();
        $this->assertCount(4, $claimed);
        $running = (int) $claimed[0]['id'];
        $this->assertTrue($this->repo->markStarted($running));

        $processed = $this->runner->processOverdue();

        $this->assertSame(3, $processed, 'the three never-started tasks run in the very next pass');
        $this->assertSame(3, $handler->calls);
        $this->assertSame('processing', $this->repo->findById($running)['status'], 'the running one keeps its delay');
        $this->assertSame(['done' => 3, 'processing' => 1], $this->statusCounts());

        $lines = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'scheduler_tasks_released'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $lines, 'one line per pass, not one per task');
        $this->assertSame('warning', $lines[0]['level']);
        $context = json_decode((string) $lines[0]['context'], true);
        $this->assertSame(3, $context['count']);
        $released = array_map('intval', array_column(array_slice($claimed, 1), 'id'));
        sort($released);
        $this->assertSame($released, $context['task_ids']);

        // A release is not an attempt: nothing ran.
        foreach ($released as $id) {
            $this->assertSame(0, (int) $this->repo->findById($id)['attempts']);
        }
    }

    /** And a pass with nothing to hand back says nothing. */
    public function testANormalPassWritesNoReleaseLine(): void
    {
        $this->runner->registerHandler('core', 'test_task', $this->countingHandler());
        $this->queue(2);

        $this->runner->processOverdue();

        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'scheduler_tasks_released'"
            )->fetchColumn()
        );
    }

    /**
     * The task that killed its pass is reclaimed after the delay, and each
     * reclaim counts. Without the count it killed the next pass, and the
     * one after, for ever; at the ceiling it ends 'failed', visibly.
     *
     * The row is due in the future after each reclaim so that this test's
     * passes do not run it — each cycle stands for « ran, and took the
     * pass down with it again ».
     */
    public function testATaskThatKeepsKillingItsPassEndsFailedWithItsJournalLine(): void
    {
        $handler = $this->countingHandler();
        $this->runner->registerHandler('core', 'test_task', $handler);
        $id = $this->repo->create('core', 'killer_task', '2099-01-01 00:00:00', null, null);

        for ($cycle = 1; $cycle < SchedulerRepository::ABANDON_AFTER_ATTEMPTS; $cycle++) {
            $this->abandonWhileRunning($id);
            $this->runner->processOverdue();

            $row = $this->repo->findById($id);
            $this->assertSame('pending', $row['status'], "reclaim #{$cycle} hands it back");
            $this->assertSame($cycle, (int) $row['attempts']);
            $this->assertNull($row['started_at']);
        }

        $this->abandonWhileRunning($id);
        $this->runner->processOverdue();

        $row = $this->repo->findById($id);
        $this->assertSame('failed', $row['status']);
        $this->assertSame(SchedulerRepository::ABANDON_AFTER_ATTEMPTS, (int) $row['attempts']);
        $this->assertStringContainsString('killer_task', (string) $row['last_error']);
        $this->assertStringContainsString('abandonnée', (string) $row['last_error']);

        $lines = $this->pdo->query(
            "SELECT category, level, description, context FROM event_log WHERE event_type = 'scheduler_task_abandoned'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $lines);
        $this->assertSame('core', $lines[0]['category']);
        $this->assertSame('error', $lines[0]['level']);
        $this->assertStringContainsString('killer_task', (string) $lines[0]['description']);
        $this->assertSame(
            ['task_id' => $id, 'module_id' => 'core', 'attempts' => SchedulerRepository::ABANDON_AFTER_ATTEMPTS],
            json_decode((string) $lines[0]['context'], true)
        );
        $this->assertSame(
            SchedulerRepository::ABANDON_AFTER_ATTEMPTS - 1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'scheduler_task_reclaimed'"
            )->fetchColumn(),
            'the reclaims before the ceiling are warnings, as before'
        );
        $this->assertSame(0, $handler->calls);
    }

    // ── a task that ends its pass (issue #1440) ──────────────────────────

    /**
     * A handler that asks for the end of its pass, and may then throw — as
     * a task replacing files or a database does when it fails half-way.
     */
    private function passEndingHandler(PassEnd $end, bool $throws = false): TaskHandlerInterface
    {
        return new class ($end, $throws) implements TaskHandlerInterface {
            public int $calls = 0;

            public function __construct(private PassEnd $end, private bool $throws)
            {
            }

            public function handle(array $payload, TaskContext $context): void
            {
                $this->calls++;
                $context->endPass($this->end);
                if ($this->throws) {
                    throw new \RuntimeException('remplacement interrompu');
                }
            }
        };
    }

    /** Queue the ending task first, then $after ordinary ones, all due. */
    private function queueEndingThenOrdinary(int $after): int
    {
        $past = (new \DateTimeImmutable('-2 minutes'))->format('Y-m-d H:i:s');
        $ending = $this->repo->create('core', 'ending_task', $past, null, null);
        $this->queue($after);

        return $ending;
    }

    /** @return array<string, mixed> */
    private function passStoppedLine(): array
    {
        $lines = $this->pdo->query(
            "SELECT category, level, context FROM event_log WHERE event_type = 'scheduler_pass_stopped'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $lines, 'one line for the stopped pass');
        $context = json_decode((string) $lines[0]['context'], true);
        $this->assertIsArray($context);

        return ['category' => $lines[0]['category'], 'level' => $lines[0]['level'], 'context' => $context];
    }

    public function testATaskThatEndsThePassRunsNoTaskAfterItAndHandsTheirRowsBack(): void
    {
        $ordinary = $this->countingHandler();
        $ending = $this->passEndingHandler(PassEnd::ReleaseRemaining);
        $this->runner->registerHandler('core', 'ending_task', $ending);
        $this->runner->registerHandler('core', 'test_task', $ordinary);
        $endingId = $this->queueEndingThenOrdinary(3);

        $processed = $this->runner->processOverdue();

        $this->assertSame(1, $processed);
        $this->assertSame(1, $ending->calls);
        $this->assertSame(0, $ordinary->calls, 'no task of the pass runs after the one that ended it');
        $this->assertTrue($this->runner->passStopped());
        $this->assertSame('done', $this->repo->findById($endingId)['status']);
        $this->assertSame(['done' => 1, 'pending' => 3], $this->statusCounts());
        foreach ($this->pdo->query("SELECT * FROM scheduled_actions WHERE status = 'pending'") as $row) {
            $this->assertSame(0, (int) $row['attempts'], 'handed back, not failed');
            $this->assertNull($row['claimed_at']);
            $this->assertNull($row['started_at']);
        }

        $line = $this->passStoppedLine();
        $this->assertSame('core', $line['category']);
        $this->assertSame('info', $line['level']);
        ksort($line['context']);
        $this->assertSame(
            ['abandoned' => 0, 'released' => 3, 'task_id' => $endingId, 'task_key' => 'ending_task'],
            $line['context']
        );

        // The next pass — a new process on the new ground — runs them.
        $this->runner->processOverdue();
        $this->assertSame(3, $ordinary->calls);
        $this->assertFalse($this->runner->passStopped());
    }

    /**
     * After a restore or a reset, the ids the pass holds name rows of a
     * database that is gone: nothing is written for them. Here the database
     * is the same one, so what is left shows exactly that nothing touched
     * them — still reserved, never started, which the next pass's
     * releaseNeverStarted() would hand back if they were still there.
     */
    public function testAnEndAfterADatabaseReplacementLeavesTheRemainingRowsUntouched(): void
    {
        $ordinary = $this->countingHandler();
        $this->runner->registerHandler('core', 'ending_task', $this->passEndingHandler(PassEnd::AbandonRemaining));
        $this->runner->registerHandler('core', 'test_task', $ordinary);
        $endingId = $this->queueEndingThenOrdinary(2);

        $this->runner->processOverdue();

        $this->assertSame(0, $ordinary->calls);
        $this->assertTrue($this->runner->passStopped());
        $this->assertSame(['done' => 1, 'processing' => 2], $this->statusCounts());
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM scheduled_actions WHERE status = 'processing' AND started_at IS NOT NULL"
            )->fetchColumn(),
            'none of them was started'
        );
        $context = $this->passStoppedLine()['context'];
        $this->assertSame(0, $context['released']);
        $this->assertSame(2, $context['abandoned']);
        $this->assertSame($endingId, $context['task_id']);
    }

    /** A replacement that fails half-way leaves no sounder ground. */
    public function testATaskThatAsksForTheEndAndThenFailsStillEndsThePass(): void
    {
        $ordinary = $this->countingHandler();
        $this->runner->registerHandler(
            'core',
            'ending_task',
            $this->passEndingHandler(PassEnd::ReleaseRemaining, throws: true)
        );
        $this->runner->registerHandler('core', 'test_task', $ordinary);
        $endingId = $this->queueEndingThenOrdinary(2);

        $processed = $this->runner->processOverdue();

        $this->assertSame(0, $processed);
        $this->assertSame(0, $ordinary->calls);
        $this->assertTrue($this->runner->passStopped());
        $this->assertSame('failed', $this->repo->findById($endingId)['status']);
        $this->assertSame(['failed' => 1, 'pending' => 2], $this->statusCounts());
    }

    /**
     * A database the task left half-written can refuse the hand-back. The
     * pass still ends instead of crashing, the row is counted abandoned,
     * and it is still reserved and never started — which the next pass's
     * releaseNeverStarted() hands back.
     */
    public function testARowThatCannotBeHandedBackDoesNotTurnTheEndIntoACrash(): void
    {
        $refusing = new class ($this->pdo) extends SchedulerRepository {
            public function release(int $id): void
            {
                throw new \PDOException('table en cours de remplacement');
            }
        };
        $runner = new SchedulerRunner($refusing, new JournalService(new JournalRepository($this->pdo)));
        $runner->setTaskContext(new TaskContext(
            $this->createStub(Connection::class),
            $this->createStub(EncryptionService::class),
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            $this->createStub(UserAccountRepository::class),
            sys_get_temp_dir()
        ));
        $ordinary = $this->countingHandler();
        $runner->registerHandler('core', 'ending_task', $this->passEndingHandler(PassEnd::ReleaseRemaining));
        $runner->registerHandler('core', 'test_task', $ordinary);
        $this->queueEndingThenOrdinary(1);

        $runner->processOverdue();

        $this->assertTrue($runner->passStopped());
        $this->assertSame(0, $ordinary->calls);
        $context = $this->passStoppedLine()['context'];
        $this->assertSame(0, $context['released']);
        $this->assertSame(1, $context['abandoned']);

        $this->runner->registerHandler('core', 'test_task', $ordinary);
        $this->runner->processOverdue();
        $this->assertSame(1, $ordinary->calls, 'the next pass hands it back and runs it');
    }

    /** The last task of a list ends nothing that was not ending anyway. */
    public function testAnEndAskedByTheLastTaskStillStopsTheEndOfPass(): void
    {
        $this->runner->registerHandler('core', 'ending_task', $this->passEndingHandler(PassEnd::ReleaseRemaining));
        $this->queueEndingThenOrdinary(0);

        $this->runner->processOverdue();

        $this->assertTrue($this->runner->passStopped(), 'cron.php must still skip its end of pass');
        $this->assertSame(0, $this->passStoppedLine()['context']['released']);
    }

    /**
     * A request left on the shared context by a call outside a pass must
     * not end the next pass, and two requests keep the stronger one.
     */
    public function testARequestNeverOutlivesTheTaskThatMadeIt(): void
    {
        $context = new TaskContext(
            $this->createStub(Connection::class),
            $this->createStub(EncryptionService::class),
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            $this->createStub(UserAccountRepository::class),
            sys_get_temp_dir()
        );
        $context->endPass(PassEnd::AbandonRemaining);
        $context->endPass(PassEnd::ReleaseRemaining);
        $this->assertSame(PassEnd::AbandonRemaining, $context->takePassEnd(), 'the stronger request wins');
        $this->assertNull($context->takePassEnd(), 'read once');

        $context->endPass(PassEnd::ReleaseRemaining);
        $this->runner->setTaskContext($context);
        $ordinary = $this->countingHandler();
        $this->runner->registerHandler('core', 'test_task', $ordinary);
        $this->queue(2);

        $this->runner->processOverdue();

        $this->assertSame(2, $ordinary->calls);
        $this->assertFalse($this->runner->passStopped());
    }

    /** Due order, then creation order — never the engine's whim. */
    public function testAPassTakesItsRowsInTheOrderTheyFellDue(): void
    {
        $at = static fn (string $ago): string => (new \DateTimeImmutable($ago))->format('Y-m-d H:i:s');
        $later = $this->repo->create('core', 'test_task', $at('-1 minute'), null, null);
        $earlier = $this->repo->create('core', 'test_task', $at('-5 minutes'), null, null);
        $sameTime = $this->repo->create('core', 'test_task', $at('-1 minute'), null, null);

        $claimed = array_map('intval', array_column($this->repo->claimOverdue(), 'id'));

        $this->assertSame([$earlier, $later, $sameTime], $claimed);
    }
    /**
     * #2148: the handler of a task given up on is told, once, with its
     * payload — so what it was processing is failed rather than left
     * « en cours » for good. Never at a reclaim before the ceiling.
     */
    public function testTheHandlerOfAnAbandonedTaskIsToldOnceWithItsPayload(): void
    {
        $handler = $this->abandonAwareHandler();
        $this->runner->registerHandler('core', 'aware_task', $handler);
        $id = $this->repo->create('core', 'aware_task', '2099-01-01 00:00:00', '{"media_id":42}', null);

        for ($cycle = 1; $cycle < SchedulerRepository::ABANDON_AFTER_ATTEMPTS; $cycle++) {
            $this->abandonWhileRunning($id);
            $this->runner->processOverdue();
        }
        $this->assertSame([], $handler->told, 'a reclaim before the ceiling tells nothing');

        $this->abandonWhileRunning($id);
        $this->runner->processOverdue();
        $this->runner->processOverdue();

        $this->assertSame([['media_id' => 42]], $handler->told);
        $this->assertSame('failed', $this->repo->findById($id)['status']);
    }

    /** A hook that throws is journaled; the pass goes on and the other tasks run. */
    public function testAHookThatThrowsIsJournaledAndThePassGoesOn(): void
    {
        $this->runner->registerHandler('core', 'aware_task', $this->abandonAwareHandler(true));
        $ordinary = $this->countingHandler();
        $this->runner->registerHandler('core', 'test_task', $ordinary);
        $id = $this->repo->create('core', 'aware_task', '2099-01-01 00:00:00', '{"media_id":7}', null);
        for ($cycle = 1; $cycle < SchedulerRepository::ABANDON_AFTER_ATTEMPTS; $cycle++) {
            $this->abandonWhileRunning($id);
            $this->runner->processOverdue();
        }
        $this->queue(1);

        $this->abandonWhileRunning($id);
        $this->runner->processOverdue();

        $this->assertSame(1, $ordinary->calls, 'the pass ran the other task');
        $line = $this->pdo->query(
            "SELECT level, description FROM event_log WHERE event_type = 'scheduler_task_abandon_hook_failed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $line);
        $this->assertSame('error', $line[0]['level']);
        $this->assertStringContainsString('aware_task', (string) $line[0]['description']);
    }

    /** An ordinary handler is not asked anything: the abandon stays as it was. */
    public function testAnOrdinaryHandlerIsNotAskedAnything(): void
    {
        $this->runner->registerHandler('core', 'test_task', $this->countingHandler());
        $id = $this->repo->create('core', 'test_task', '2099-01-01 00:00:00', null, null);

        $this->abandonForGood($id);

        $this->assertSame('failed', $this->repo->findById($id)['status']);
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'scheduler_task_abandon_hook_failed'"
            )->fetchColumn()
        );
    }
}
