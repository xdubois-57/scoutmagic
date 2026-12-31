<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthenticatorAppRepository;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Core\Security\StrongAuthPolicy;
use Core\Security\StrongAuthRepository;
use Core\Security\StrongAuthRequirementService;
use Core\Security\Totp;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The unit staff's requirement by role (issue #2261, decisions D7 and D9,
 * § 5 « Rôles »): the counter is right, the roles saved are the ones ticked,
 * and unticking a role gives the link back to those it was required of — and
 * only to them: those who chose it themselves keep it. Superadmins count like
 * any other role. Synthetic accounts only.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class StrongAuthRequirementServiceTest extends TestCase
{
    private \PDO $pdo;
    private UserAccountRepository $accounts;
    private AuthenticatorAppRepository $apps;
    private StrongAuthRepository $repository;
    private string $stored = '';

    /** @var array<int, Role> */
    private array $roles = [];

    /** @var list<array{string, string, array<string, mixed>, ?int}> */
    private array $scheduled = [];

    private bool $failScheduling = false;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $this->accounts = new UserAccountRepository($this->pdo, $encryption);
        $this->apps = new AuthenticatorAppRepository($this->pdo, $encryption);
        $this->repository = new StrongAuthRepository($this->pdo);
        // Where the stubbed SettingService writes too, on the same connection,
        // so a rolled-back save can be seen.
        $this->pdo->exec('CREATE TABLE test_strong_auth_setting (value TEXT NOT NULL)');
    }

    public function testNothingIsRequiredByDefaultAndTheCounterIsRoleByRole(): void
    {
        $this->account('chef1@example.org', Role::CHIEF, password: true, app: true);
        $this->account('chef2@example.org', Role::CHIEF, password: true);
        $this->account('chef3@example.org', Role::CHIEF, chosen: true);
        $this->account('parent@example.org', Role::IDENTIFIED);
        $this->account('visiteur@example.org', Role::PUBLIC);

        $service = $this->service();
        $tally = $service->tally();

        $this->assertSame([], $service->requiredRoleValues());
        $this->assertSame(['accounts' => 3, 'enforced' => 1, 'without_password' => 1, 'lifted' => 2], $tally['chief']);
        $this->assertSame(['accounts' => 1, 'enforced' => 0, 'without_password' => 1, 'lifted' => 1], $tally['identified']);
        $this->assertSame(0, $tally['admin']['accounts']);
        $this->assertSame(
            ['identified', 'intendant', 'chief', 'admin', 'superadmin'],
            array_keys($tally),
            'every requirable role has a row, in the screen\'s order; « public » never'
        );
    }

    public function testADeactivatedAccountIsNotCounted(): void
    {
        $id = $this->account('ancien@example.org', Role::CHIEF);
        $this->pdo->prepare('UPDATE user_accounts SET is_active = 0 WHERE id = ?')->execute([$id]);

        $this->assertSame(0, $this->service()->tally()['chief']['accounts']);
    }

    public function testSuperadminsAreCountedAndRequiredLikeAnyRole(): void
    {
        $this->account('super@example.org', Role::SUPERADMIN, password: true);

        $service = $this->service();
        $this->assertSame(1, $service->tally()['superadmin']['accounts']);
        $this->assertSame(0, $service->save(['superadmin'], 1));
        $this->assertSame(['superadmin'], $service->requiredRoleValues());
    }

    public function testSavingKeepsOnlyKnownRolesInTheScreensOrderAndJournalsAtSecurity(): void
    {
        $actor = $this->account('staff@example.org', Role::ADMIN);

        $lifted = $this->service()->save(['admin', 'public', 'chief', 'bogus'], $actor);

        $this->assertSame(0, $lifted);
        $this->assertSame('chief,admin', $this->stored);
        $line = $this->journalLine();
        $this->assertSame('security', $line['level']);
        $this->assertSame($actor, (int) $line['user_account_id']);
        $this->assertSame(
            ['roles' => ['chief', 'admin'], 'added' => ['chief', 'admin'], 'removed' => [], 'accounts_given_link_back' => 0],
            json_decode((string) $line['context'], true)
        );
        $this->assertSame([], $this->scheduled, 'ticking a role tells nobody: they are guided at their next sign-in');
    }

    public function testSavingTheSameRolesChangesNothing(): void
    {
        $this->stored = 'chief';

        $this->assertNull($this->service()->save(['chief'], 1));
        $this->assertFalse($this->journalLine());
    }

    /** D9: the link comes back to those the role alone required it of; a choice stays. */
    public function testUntickingGivesTheLinkBackOnlyToThoseWhoDidNotChooseIt(): void
    {
        $this->stored = 'chief,admin';
        $required = $this->account('chef@example.org', Role::CHIEF, password: true, app: true);
        $chose = $this->account('cheffe@example.org', Role::CHIEF, password: true, app: true, chosen: true);
        $other = $this->account('staff@example.org', Role::ADMIN, password: true, app: true);
        $actor = $this->account('akela@example.org', Role::ADMIN);

        $service = $this->service();
        $policy = $this->policy();
        $lifted = $service->save(['admin'], $actor);

        $this->assertSame(1, $lifted);
        $this->assertSame('admin', $this->stored);
        $this->assertFalse($policy->statusOf($required, Role::CHIEF)->isOn(), 'the link is back');
        $this->assertTrue($policy->statusOf($chose, Role::CHIEF)->isEnforced(), 'their own choice stays');
        $this->assertTrue($policy->statusOf($other, Role::ADMIN)->isEnforced(), 'a role still ticked is untouched');
        $this->assertTrue($this->apps->exists($required), 'D4: the app stays');
        $this->assertSame(
            [[
                'core',
                StrongAuthRequirementService::TASK_NOTIFY_LIFTED,
                ['accounts' => [['id' => $required, 'role' => 'chief']]],
                $actor,
            ]],
            $this->scheduled,
            'the e-mails go out from a task, with account ids and roles only'
        );
        $this->assertSame(['chief'], json_decode((string) $this->journalLine()['context'], true)['removed']);
    }

    /** A task that cannot be queued leaves the setting as it was: saving again retries both. */
    public function testASaveWhoseNoticesCannotBeQueuedChangesNothing(): void
    {
        $this->stored = 'chief';
        $this->pdo->exec("INSERT INTO test_strong_auth_setting (value) VALUES ('chief')");
        $required = $this->account('chef@example.org', Role::CHIEF);
        $this->failScheduling = true;

        try {
            $this->service()->save([], $this->account('akela@example.org', Role::ADMIN));
            $this->fail('the failure should have reached the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('queue unavailable', $e->getMessage());
        }

        $this->assertSame('chief', $this->storedInDatabase(), 'rolled back with the task');
        $this->assertFalse($this->journalHas('strong_auth_requirement_changed'));
        $this->assertGreaterThan(0, $required);
    }

    private function service(): StrongAuthRequirementService
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('setInternal')->willReturnCallback(function (string $key, string $value): void {
            $this->assertSame(StrongAuthPolicy::SETTING_REQUIRED_ROLES, $key);
            $this->stored = $value;
            $this->pdo->exec('DELETE FROM test_strong_auth_setting');
            $this->pdo->prepare('INSERT INTO test_strong_auth_setting (value) VALUES (?)')->execute([$value]);
        });
        $scheduler = $this->createStub(SchedulerService::class);
        $scheduler->method('schedule')->willReturnCallback(
            function (string $module, string $key, \DateTimeInterface $at, array $payload, ?string $ref, ?int $by): int {
                if ($this->failScheduling) {
                    throw new \RuntimeException('queue unavailable');
                }
                $this->scheduled[] = [$module, $key, $payload, $by];

                return 1;
            }
        );

        return new StrongAuthRequirementService(
            $this->repository,
            $this->policy(),
            $settings,
            fn(int $id): Role => $this->roles[$id] ?? Role::PUBLIC,
            new JournalService(new JournalRepository($this->pdo)),
            $scheduler,
            $this->pdo
        );
    }

    private function storedInDatabase(): ?string
    {
        $value = $this->pdo->query('SELECT value FROM test_strong_auth_setting')->fetchColumn();

        return is_string($value) ? $value : null;
    }

    private function journalHas(string $event): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $stmt->execute([$event]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private function policy(): StrongAuthPolicy
    {
        return new StrongAuthPolicy($this->repository, fn(): string => $this->stored);
    }

    private function account(
        string $email,
        Role $role,
        bool $password = false,
        bool $app = false,
        bool $chosen = false
    ): int {
        $id = $this->accounts->create($email, $role === Role::SUPERADMIN)->id;
        $this->roles[$id] = $role;
        if ($password) {
            $this->pdo->prepare('UPDATE user_accounts SET password_hash = ? WHERE id = ?')
                ->execute([password_hash('Synthetique-2026!', PASSWORD_DEFAULT), $id]);
        }
        if ($app) {
            $this->apps->save($id, random_bytes(Totp::SECRET_BYTES), Totp::periodAt(time()));
        }
        if ($chosen) {
            $this->repository->choose($id, new \DateTimeImmutable());
        }

        return $id;
    }

    /** @return array<string, mixed>|false */
    private function journalLine(): array|false
    {
        return $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'strong_auth_requirement_changed'")
            ->fetch(\PDO::FETCH_ASSOC);
    }
}
