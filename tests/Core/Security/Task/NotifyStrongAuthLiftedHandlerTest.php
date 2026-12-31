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
use Core\Security\StrongAuthPolicy;
use Core\Security\StrongAuthRepository;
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
        [$a, $b] = [$this->account('a@example.org'), $this->account('b@example.org')];

        $this->handler(static fn(): bool => true)->handle(['accounts' => [
            ['id' => $a, 'role' => 'chief'],
            ['id' => $b, 'role' => 'chief'],
            ['id' => $a, 'role' => 'chief'],
        ]], $this->context);

        $this->assertSame(
            [[$a, AccountSecurityChange::StrongAuthNoLongerRequired], [$b, AccountSecurityChange::StrongAuthNoLongerRequired]],
            $this->reported
        );
        $this->assertSame(0, $this->pendingTasks());
    }

    public function testWhatTheBudgetLeavesIsRescheduled(): void
    {
        $ids = [$this->account('a@example.org'), $this->account('b@example.org'), $this->account('c@example.org')];
        $runs = 0;
        $this->handler(static function () use (&$runs): bool {
            return ++$runs <= 1;
        })->handle(['accounts' => array_map(static fn(int $id): array => ['id' => $id, 'role' => 'chief'], $ids)], $this->context);

        $this->assertSame([[$ids[0], AccountSecurityChange::StrongAuthNoLongerRequired]], $this->reported);
        $row = $this->pdo->query("SELECT task_key, payload FROM scheduled_actions WHERE status = 'pending'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame(StrongAuthRequirementService::TASK_NOTIFY_LIFTED, $row['task_key']);
        $this->assertSame(
            ['accounts' => [['id' => $ids[1], 'role' => 'chief'], ['id' => $ids[2], 'role' => 'chief']]],
            json_decode((string) $row['payload'], true)
        );
    }

    /** Checked again at sending: chosen since, or the role ticked again, and nobody is told it was lifted. */
    public function testNobodyIsToldOfARequirementThatHoldsAgain(): void
    {
        $chosenSince = $this->account('choisi@example.org');
        (new StrongAuthRepository($this->pdo))->choose($chosenSince, new \DateTimeImmutable());
        $retickedRole = $this->account('reticked@example.org');
        $stillLifted = $this->account('lifted@example.org');
        $this->requireRoles('chief');

        $this->handler(static fn(): bool => true)->handle(['accounts' => [
            ['id' => $chosenSince, 'role' => 'identified'],
            ['id' => $retickedRole, 'role' => 'chief'],
            ['id' => $stillLifted, 'role' => 'identified'],
            ['id' => 99999, 'role' => 'identified'],
        ]], $this->context);

        $this->assertSame([[$stillLifted, AccountSecurityChange::StrongAuthNoLongerRequired]], $this->reported);
    }

    public function testAnEmptyOrMalformedPayloadDoesNothing(): void
    {
        $this->handler(static fn(): bool => true)->handle([], $this->context);
        $this->handler(static fn(): bool => true)->handle(['accounts' => ['x', ['id' => '3'], ['role' => 'chief']]], $this->context);

        $this->assertSame([], $this->reported);
    }

    /** Built without the seam, the real alert service comes from what the context holds. */
    public function testTheRealAlertServiceIsBuiltFromTheContext(): void
    {
        $account = $this->account('reel@example.org');

        (new NotifyStrongAuthLiftedHandler())->handle(['accounts' => [['id' => $account, 'role' => 'chief']]], $this->context);

        $this->assertSame(0, $this->pendingTasks(), 'told once, never retried');
    }

    private function account(string $email): int
    {
        return $this->context->userAccounts->create($email)->id;
    }

    private function requireRoles(string $roles): void
    {
        $this->pdo->prepare(
            'INSERT INTO settings (module_id, setting_key, core_setting_key, setting_value, label, description, editable)
             VALUES (NULL, ?, ?, ?, ?, ?, 0)'
        )->execute([
            StrongAuthPolicy::SETTING_REQUIRED_ROLES,
            StrongAuthPolicy::SETTING_REQUIRED_ROLES,
            $roles,
            'Connexion renforcée exigée',
            'Rôles',
        ]);
        $this->context->settings->clearCache();
        $this->assertSame($roles, $this->context->settings->get(StrongAuthPolicy::SETTING_REQUIRED_ROLES));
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
