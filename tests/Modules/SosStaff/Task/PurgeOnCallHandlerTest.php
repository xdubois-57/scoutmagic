<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Module\ModuleManager;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerRunner;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskCapabilities;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\SosStaff\Task\ApplyRedirectHandler;
use Modules\SosStaff\Task\PurgeOnCallHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\SosStaff\SosStaffTestHelper;

/**
 * Issue #1681: the duty planning is purged by the scheduler, not only when
 * an administrator happens to save a month.
 *
 * The real handler through the real runner and the real service graph
 * SosTaskServices builds; nothing is replaced.
 */
#[Group('database')]
final class PurgeOnCallHandlerTest extends TestCase
{
    private \PDO $pdo;
    private SchedulerRepository $tasks;
    private SchedulerService $scheduler;
    private SchedulerRunner $runner;
    private int $memberId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        SosStaffTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->tasks = new SchedulerRepository($this->pdo);
        $this->scheduler = new SchedulerService($this->tasks);

        $modules = $this->createStub(ModuleManager::class);
        $modules->method('getEnabledModuleIds')->willReturn(['sos_staff']);

        $this->runner = new SchedulerRunner($this->tasks, $journal);
        $this->runner->setTaskContext(new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            $journal,
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption),
            sys_get_temp_dir(),
            null,
            new TaskCapabilities($modules)
        ));
        $this->runner->registerHandler('sos_staff', 'purge_oncall', new PurgeOnCallHandler());

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('duty')");
        $this->memberId = (int) $this->pdo->lastInsertId();
    }

    /** No month was saved: the task alone removes what is older than a year. */
    public function testTheTaskRemovesDutiesOlderThanAYearWithoutAnySave(): void
    {
        $this->assign('-400 days');
        $this->assign('-370 days');
        $this->assign('-300 days');
        $this->assign('-10 days');
        $this->assign('+20 days');
        $this->queueNow();

        $this->runner->processOverdue();

        self::assertSame(
            [
                (new \DateTimeImmutable('-300 days'))->format('Y-m-d'),
                (new \DateTimeImmutable('-10 days'))->format('Y-m-d'),
                (new \DateTimeImmutable('+20 days'))->format('Y-m-d'),
            ],
            $this->dates()
        );
    }

    /** The purge says how many it removed — a count, never who or when. */
    public function testThePurgeJournalsHowManyItRemovedAndNothingElse(): void
    {
        $this->assign('-400 days');
        $this->assign('-500 days');
        $this->assign('-5 days');
        $this->queueNow();

        $this->runner->processOverdue();

        $rows = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE category = 'sos_staff' AND event_type = 'oncall_purged'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(1, $rows);
        self::assertSame(['deleted' => 2], json_decode((string) $rows[0]['context'], true));
        self::assertStringContainsString('2 garde(s)', (string) $rows[0]['description']);
    }

    /**
     * A journal that cannot be written must not turn a purge that worked into
     * a failed task: the rows are gone, the chain is armed, and the line goes
     * to the PHP error log.
     */
    public function testAJournalThatCannotBeWrittenDoesNotFailAWorkingPurge(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'purge-oncall-log');
        self::assertNotFalse($log);
        $previous = ini_set('error_log', $log);
        try {
            $this->assign('-400 days');
            $this->pdo->exec('DROP TABLE event_log');
            $this->queueNow();

            $this->runner->processOverdue();

            self::assertSame([], $this->dates());
            self::assertCount(1, $this->pending());
            self::assertStringContainsString(
                'could not journal the on-call purge of 1 row(s)',
                (string) file_get_contents($log)
            );
            $done = array_filter(
                $this->scheduler->findAllForTask('sos_staff', 'purge_oncall', 100),
                static fn(array $row): bool => $row['status'] === 'done'
            );
            self::assertCount(1, $done);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($log);
        }
    }

    /** Nothing was due: no line, so a quiet unit's journal does not grow a line a day. */
    public function testNothingDueWritesNoLine(): void
    {
        $this->assign('-5 days');
        $this->queueNow();

        $this->runner->processOverdue();

        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'oncall_purged'")->fetchColumn()
        );
    }

    /** A duty from last month is not touched, nor is one from yesterday. */
    public function testADutyOfLessThanAYearIsKept(): void
    {
        $this->assign('-30 days');
        $this->assign('-1 day');
        $this->queueNow();

        $this->runner->processOverdue();

        self::assertCount(2, $this->dates());
    }

    /** The scheduled transitions of those old duties go with them. */
    public function testTheOldScheduledTransitionsAreRemovedToo(): void
    {
        $old = (new \DateTimeImmutable('-400 days'))->format('Y-m-d H:i:s');
        $next = (new \DateTimeImmutable('+2 days'))->format('Y-m-d H:i:s');
        $this->tasks->create('sos_staff', 'apply_redirect', $old, null, 'old');
        $this->tasks->create('sos_staff', 'apply_redirect', $next, null, 'next');
        $this->queueNow();

        $this->runner->processOverdue();

        $left = array_column($this->scheduler->findAllForTask('sos_staff', 'apply_redirect', 100), 'reference');
        self::assertSame(['next'], $left);
    }

    /**
     * The scheduled transitions go first, the assignments last: when the
     * first deletion fails, the old assignments are still there to be
     * counted — and journaled — by the next run, instead of having been
     * removed without a trace.
     */
    public function testAFailedTransitionDeletionKeepsTheDutiesAndTheNextRunCountsThem(): void
    {
        $this->assign('-400 days');
        $this->assign('-500 days');
        $this->tasks->create(
            'sos_staff',
            'apply_redirect',
            (new \DateTimeImmutable('-400 days'))->format('Y-m-d H:i:s'),
            null,
            'old'
        );
        $this->pdo->exec(
            "CREATE TRIGGER no_transition_purge BEFORE DELETE ON scheduled_actions
             WHEN OLD.task_key = 'apply_redirect'
             BEGIN SELECT RAISE(ABORT, 'disque plein'); END"
        );
        $this->queueNow();

        $this->runner->processOverdue();

        // Nothing was deleted, nothing was journaled, the chain is armed.
        self::assertCount(2, $this->dates());
        self::assertSame(0, $this->purgeLines());
        self::assertCount(1, $this->pending());

        // The disk is back: the next run removes both and says so.
        $this->pdo->exec('DROP TRIGGER no_transition_purge');
        $this->queueNow();

        $this->runner->processOverdue();

        self::assertSame([], $this->dates());
        $rows = $this->pdo->query(
            "SELECT context FROM event_log WHERE category = 'sos_staff' AND event_type = 'oncall_purged'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(1, $rows);
        self::assertSame(['deleted' => 2], json_decode((string) $rows[0], true));
    }

    /** The chain carries on: one run, and the next is a day away. */
    public function testTheTaskRearmsItselfADayLater(): void
    {
        $this->queueNow();

        $this->runner->processOverdue();

        $pending = $this->pending();
        self::assertCount(1, $pending);
        // Elapsed seconds, not wall-clock hours: across a DST change
        // '+23 hours' is not 23 elapsed hours.
        $runAt = (new \DateTimeImmutable($pending[0]['run_at']))->getTimestamp();
        self::assertGreaterThan(time() + 23 * 3600, $runAt);
        self::assertLessThan(time() + 25 * 3600, $runAt);
    }

    /** A purge that fails is tried again tomorrow, not never. */
    public function testAFailedPurgeStillRearmsTheChain(): void
    {
        $this->pdo->exec('DROP TABLE sos_oncall_assignments');
        $this->queueNow();

        $this->runner->processOverdue();

        self::assertCount(1, $this->pending());
    }

    /**
     * A purge that fails AND whose re-arm fails too: the scheduler must
     * record the purge's own error, not the re-arm's (a throw from a
     * `finally` would replace it — the trap of Finance's RecurringRun,
     * issue #1445).
     */
    public function testAFailedRearmDoesNotHideWhyThePurgeFailed(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'purge-oncall-log');
        self::assertNotFalse($log);
        $previous = ini_set('error_log', $log);
        try {
            $this->pdo->exec('DROP TABLE sos_oncall_assignments');
            $this->queueNow();
            $this->pdo->exec(
                "CREATE TRIGGER no_rearm BEFORE INSERT ON scheduled_actions
                 WHEN NEW.task_key = 'purge_oncall'
                 BEGIN SELECT RAISE(ABORT, 'rearm refused'); END"
            );

            $this->runner->processOverdue();

            $failed = array_values(array_filter(
                $this->scheduler->findAllForTask('sos_staff', 'purge_oncall', 100),
                static fn(array $row): bool => $row['status'] === 'failed'
            ));
            self::assertCount(1, $failed);
            // The cause is in the journal line the runner writes for the
            // failure: the purge's own PDOException, not the re-arm's.
            $context = $this->pdo->query(
                "SELECT context FROM event_log WHERE event_type = 'scheduler_task_failed'"
            )->fetchColumn();
            self::assertIsString($context);
            $context = json_decode($context, true);
            self::assertSame(\PDOException::class, $context['error_class']);
            self::assertStringContainsString('sos_oncall_assignments', (string) json_encode($context));
            self::assertStringNotContainsString('rearm refused', (string) json_encode($context));
            self::assertStringContainsString(
                'could not re-arm the on-call purge after its failure',
                (string) file_get_contents($log)
            );
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($log);
        }
    }

    /** Seeded on every request, but only once: a pending task is not doubled. */
    public function testBootstrapSeedsTheChainOnceOnly(): void
    {
        PurgeOnCallHandler::bootstrap($this->scheduler);
        PurgeOnCallHandler::bootstrap($this->scheduler);

        self::assertCount(1, $this->pending());
    }

    public function testTheTaskIsDeclaredByTheManifest(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/modules/sos_staff/module.json'), true);
        $tasks = array_column($manifest['scheduled_tasks'], 'handler', 'key');

        self::assertSame(PurgeOnCallHandler::class, $tasks['purge_oncall'] ?? null);
        self::assertSame(ApplyRedirectHandler::class, $tasks['apply_redirect'] ?? null);
    }

    private function assign(string $when): void
    {
        $this->pdo->prepare(
            "INSERT INTO sos_oncall_assignments (member_id, assignment_date, state) VALUES (?, ?, 'oncall')"
        )->execute([$this->memberId, (new \DateTimeImmutable($when))->format('Y-m-d')]);
    }

    private function purgeLines(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE category = 'sos_staff' AND event_type = 'oncall_purged'"
        )->fetchColumn();
    }

    /** @return list<string> */
    private function dates(): array
    {
        return array_map(
            'strval',
            $this->pdo->query('SELECT assignment_date FROM sos_oncall_assignments ORDER BY assignment_date')
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    private function queueNow(): void
    {
        $this->tasks->create(
            'sos_staff',
            'purge_oncall',
            (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
            null,
            PurgeOnCallHandler::REFERENCE
        );
    }

    /** @return list<array<string, mixed>> */
    private function pending(): array
    {
        return array_values(array_filter(
            $this->scheduler->findAllForTask('sos_staff', 'purge_oncall', 100),
            static fn(array $row): bool => $row['status'] === 'pending'
        ));
    }
}
