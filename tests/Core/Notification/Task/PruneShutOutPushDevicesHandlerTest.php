<?php

declare(strict_types=1);

namespace Tests\Core\Notification\Task;

use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Notification\NotificationService;
use Core\Notification\Task\PruneShutOutPushDevicesHandler;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

#[\PHPUnit\Framework\Attributes\Group('database')]
final class PruneShutOutPushDevicesHandlerTest extends TestCase
{
    public function testItRunsTheSweepThenArmsTheNextDay(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($pdo);
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())->method('pruneDevicesOfShutOutAccounts')->willReturn(0);

        (new PruneShutOutPushDevicesHandler())->handle([], new TaskContext(
            $connection,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            $this->createStub(MailService::class),
            $this->createStub(JournalService::class),
            $this->createStub(SettingService::class),
            $this->createStub(UserAccountRepository::class),
            sys_get_temp_dir(),
            $notifications
        ));

        $next = (new SchedulerService(new SchedulerRepository($pdo)))->find(
            'core',
            PruneShutOutPushDevicesHandler::TASK_KEY,
            PruneShutOutPushDevicesHandler::REFERENCE
        );
        $this->assertNotNull($next);
        $this->assertSame('pending', $next['status']);
    }
}
