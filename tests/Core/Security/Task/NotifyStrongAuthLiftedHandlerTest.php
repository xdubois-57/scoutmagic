<?php

declare(strict_types=1);

namespace Tests\Core\Security\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\CoreTaskHandlers;
use Core\Scheduler\TaskContext;
use Core\Security\AccountSecurityAlertService;
use Core\Security\AccountSecurityChange;
use Core\Security\EncryptionService;
use Core\Security\StrongAuthRequirementService;
use Core\Security\Task\NotifyStrongAuthLiftedHandler;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Decision D9 (issue #2261): each account a role unticked gave the sign-in
 * link back to is told — from a task, within a time budget, and what the
 * budget leaves is rescheduled, never dropped.
 */
#[Group('database')]
final class NotifyStrongAuthLiftedHandlerTest extends TestCase
{
    private \PDO $pdo;
    private TaskContext $context;

    /** @var list<array{int, AccountSecurityChange}> */
    private array $reported = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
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

    public function testItIsACoreTask(): void
    {
        $this->assertSame(
            NotifyStrongAuthLiftedHandler::class,
            CoreTaskHandlers::all()[StrongAuthRequirementService::TASK_NOTIFY_LIFTED] ?? null
        );
    }

    public function testEveryAccountIsToldOnce(): void
    {
        $this->handler(static fn(): bool => true)->handle(['user_account_ids' => [3, 5, 3]], $this->context);

        $this->assertSame(
            [[3, AccountSecurityChange::StrongAuthNoLongerRequired], [5, AccountSecurityChange::StrongAuthNoLongerRequired]],
            $this->reported
        );
        $this->assertSame(0, $this->pendingTasks());
    }

    public function testWhatTheBudgetLeavesIsRescheduled(): void
    {
        $runs = 0;
        $this->handler(static function () use (&$runs): bool {
            return ++$runs <= 1;
        })->handle(['user_account_ids' => [3, 5, 8]], $this->context);

        $this->assertSame([[3, AccountSecurityChange::StrongAuthNoLongerRequired]], $this->reported);
        $row = $this->pdo->query("SELECT task_key, payload FROM scheduled_actions WHERE status = 'pending'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame(StrongAuthRequirementService::TASK_NOTIFY_LIFTED, $row['task_key']);
        $this->assertSame(['user_account_ids' => [5, 8]], json_decode((string) $row['payload'], true));
    }

    public function testAnEmptyPayloadDoesNothing(): void
    {
        $this->handler(static fn(): bool => true)->handle([], $this->context);

        $this->assertSame([], $this->reported);
    }

    /** Built without the seam, the real alert service comes from what the context holds. */
    public function testTheRealAlertServiceIsBuiltFromTheContext(): void
    {
        (new NotifyStrongAuthLiftedHandler())->handle(['user_account_ids' => [999]], $this->context);

        $this->assertSame(0, $this->pendingTasks(), 'an unknown account is skipped by the alert service, never retried');
    }

    /** @param \Closure(): bool $timeLeft */
    private function handler(\Closure $timeLeft): NotifyStrongAuthLiftedHandler
    {
        $alerts = $this->createStub(AccountSecurityAlertService::class);
        $alerts->method('report')->willReturnCallback(function (int $id, AccountSecurityChange $change): bool {
            $this->reported[] = [$id, $change];

            return true;
        });

        return new NotifyStrongAuthLiftedHandler($timeLeft, static fn(TaskContext $context) => $alerts);
    }

    private function pendingTasks(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE status = 'pending'")->fetchColumn();
    }
}
