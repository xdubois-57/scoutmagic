<?php

declare(strict_types=1);

namespace Tests\Core\Creation;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Creation\CreationClaimRepository;
use Core\Creation\Task\PurgeCreationClaimsHandler;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

#[Group('database')]
final class PurgeCreationClaimsHandlerTest extends TestCase
{
    public function testATokenIsDroppedAfterADayAndTheTaskComesBackWithinTheHour(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $claims = new CreationClaimRepository($pdo);
        $claims->insert('account:1', 'test.thing', 'old');
        $claims->insert('account:1', 'test.thing', 'recent');
        $age = $pdo->prepare('UPDATE creation_claims SET claimed_at = ? WHERE token = ?');
        $age->execute([(new \DateTimeImmutable('-25 hours'))->format('Y-m-d H:i:s'), 'old']);
        $age->execute([(new \DateTimeImmutable('-23 hours'))->format('Y-m-d H:i:s'), 'recent']);

        (new PurgeCreationClaimsHandler())->handle([], new TaskContext(
            Connection::withPdo($pdo),
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($pdo)),
            new SettingService(new SettingRepository($pdo)),
            new UserAccountRepository($pdo, $encryption),
            sys_get_temp_dir()
        ));

        $this->assertSame(
            ['recent'],
            $pdo->query('SELECT token FROM creation_claims')->fetchAll(\PDO::FETCH_COLUMN)
        );
        $next = (new SchedulerService(new SchedulerRepository($pdo)))
            ->find('core', PurgeCreationClaimsHandler::TASK_KEY, PurgeCreationClaimsHandler::REFERENCE);
        $this->assertNotNull($next);
        $this->assertSame('pending', $next['status']);
        $this->assertLessThanOrEqual(3700, strtotime((string) $next['run_at']) - time());
    }
}
