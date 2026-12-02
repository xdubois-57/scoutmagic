<?php

declare(strict_types=1);

namespace Tests\Modules\Groups\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Groups\Task\GroupsTaskFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * How the four daily lifecycle chains of the module are started and kept
 * single (issue #1649): the first run is seeded, and the successor each run
 * queues is guarded, so a chain is never doubled by the one meeting the other.
 *
 * @group database
 */
#[Group('database')]
class GroupsTaskFactoryTest extends TestCase
{
    private const KEY = 'purge_posts';

    private \PDO $pdo;
    private SchedulerService $scheduler;
    private TaskContext $context;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->scheduler = new SchedulerService(new SchedulerRepository($this->pdo));
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->context = new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption),
            sys_get_temp_dir()
        );
    }

    private function rowsWithStatus(string $status): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM scheduled_actions WHERE module_id = ? AND task_key = ? AND status = ?'
        );
        $stmt->execute(['groups', self::KEY, $status]);

        return (int) $stmt->fetchColumn();
    }

    public function testARunQueuesItsSuccessorADayAheadUnderTheDailyReference(): void
    {
        GroupsTaskFactory::rescheduleDaily($this->context, self::KEY);

        $row = $this->pdo->query(
            "SELECT reference, run_at FROM scheduled_actions WHERE module_id = 'groups' AND task_key = '"
            . self::KEY . "'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('daily', $row['reference']);
        $this->assertEqualsWithDelta(time() + 86400, strtotime((string) $row['run_at']), 120);
    }

    public function testASuccessorAlreadyQueuedIsTheChainAndNoSecondOneIsAdded(): void
    {
        GroupsTaskFactory::seedDaily($this->scheduler, self::KEY, 3600);

        // A run that finishes while the seeded first occurrence is still queued
        // (started by hand, or by an earlier version of the chain).
        GroupsTaskFactory::rescheduleDaily($this->context, self::KEY);
        GroupsTaskFactory::rescheduleDaily($this->context, self::KEY);

        $this->assertSame(1, $this->rowsWithStatus('pending'), 'one queued row is the chain');
    }

    public function testSeedingWhileTheChainIsRunningQueuesNothingAndTheRunStillQueuesItsSuccessor(): void
    {
        GroupsTaskFactory::seedDaily($this->scheduler, self::KEY, 3600);
        $this->pdo->exec(
            "UPDATE scheduled_actions SET status = 'processing' WHERE module_id = 'groups' AND task_key = '"
            . self::KEY . "'"
        );

        // Every request seeds, and the claimed row is the only one the chain has.
        GroupsTaskFactory::seedDaily($this->scheduler, self::KEY, 3600);
        $this->assertSame(0, $this->rowsWithStatus('pending'), 'a running chain is alive: no copy is queued');

        // The run's own re-arm does not see its claimed row, and queues the successor.
        GroupsTaskFactory::rescheduleDaily($this->context, self::KEY);
        $this->assertSame(1, $this->rowsWithStatus('pending'));
    }
}
