<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Contact\Device\DeviceCredentialRepository;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberAccountResolver;
use Core\Security\AccountAccessRevoker;
use Core\Security\AccountSecurityAlertService;
use Core\Security\AccountSecurityChange;
use Core\Security\AuthenticatorAppRepository;
use Core\Security\AuthenticatorAppService;
use Core\Security\EncryptionService;
use Core\Security\LoginThrottler;
use Core\Security\MemberSignInRefusedException;
use Core\Security\MemberSignInService;
use Core\Security\MemberSignInOutcome;
use Core\Security\PasswordResetService;
use Core\Security\Role;
use Core\Security\StrongAuthPolicy;
use Core\Security\StrongAuthRepository;
use Core\Security\Totp;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnCredentialRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * A member page's « Connexion » card (issue #2261, decision D16, § 5 « Fiche
 * du membre »): a row per account the member's addresses open; removing the
 * app and resetting the password close the sessions, tell the holder who
 * acted and journal at `security`; never on one's own account, never on
 * another member's account, and a super-admin's only as D16 allows.
 * Synthetic accounts only.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class MemberSignInServiceTest extends TestCase
{
    private const MEMBER = 42;

    private \PDO $pdo;
    private UserAccountRepository $accounts;
    private AuthenticatorAppRepository $apps;
    private StrongAuthRepository $choices;
    private string $required = '';

    /** @var list<int> */
    private array $memberAccounts = [];

    /** @var array<int, Role> */
    private array $roles = [];

    /** @var list<array{int, AccountSecurityChange, ?string}> */
    private array $reported = [];

    /** @var list<array{string, ?int}> */
    private array $resetLinks = [];

    private int $actor;

    private EncryptionService $encryption;

    private bool $resetThrottled = false;

    private bool $resetAccepted = true;

    private bool $failSessionRevocation = false;

    protected function setUp(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $this->encryption = $encryption;
        $this->accounts = new UserAccountRepository($this->pdo, $encryption);
        $this->apps = new AuthenticatorAppRepository($this->pdo, $encryption);
        $this->choices = new StrongAuthRepository($this->pdo);
        $this->actor = $this->accounts->create('akela@example.org')->id;
        $this->accounts->updateProfile($this->actor, 'Akela', 'Synthétique');
        $this->roles[$this->actor] = Role::ADMIN;
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function testOneRowPerAccountTheMemberOpens(): void
    {
        $desk = $this->memberAccount('claire.lambert@example.org', Role::CHIEF, password: true, app: true);
        $secondary = $this->memberAccount('c.lambert@example.net', Role::CHIEF);
        $this->required = 'chief';

        $rows = $this->service()->accountsOf(self::MEMBER, $this->actor, false);

        $this->assertSame([$desk, $secondary], array_column($rows, 'account_id'));
        $this->assertSame('claire.lambert@example.org', $rows[0]['email']);
        $this->assertTrue($rows[0]['has_password']);
        $this->assertInstanceOf(\DateTimeImmutable::class, $rows[0]['app_added_at']);
        $this->assertSame(['on', 'role'], [$rows[0]['strong_auth'], $rows[0]['strong_auth_cause']]);
        $this->assertSame(['incomplete', 'role'], [$rows[1]['strong_auth'], $rows[1]['strong_auth_cause']]);
        $this->assertNull($rows[1]['app_added_at']);
        $this->assertSame(0, $rows[1]['passkeys']);
        $this->assertNull($rows[0]['refusal']);
    }

    public function testANormalAccountReadsAsNormal(): void
    {
        $this->memberAccount('parent@example.org', Role::IDENTIFIED);

        $row = $this->service()->accountsOf(self::MEMBER, $this->actor, false)[0];

        $this->assertSame('off', $row['strong_auth']);
        $this->assertNull($row['strong_auth_cause']);
    }

    /** D16, role required: the app goes, the sessions close, the holder is told who acted; the role still guides. */
    public function testRemovingTheAppClosesTheSessionsAndNamesTheActor(): void
    {
        $this->required = 'chief';
        $account = $this->memberAccount('claire.lambert@example.org', Role::CHIEF, password: true, app: true);
        $this->giveLastingAccesses($account);

        $outcome = $this->service()->removeApp(self::MEMBER, $account, $this->actor, false);

        $this->assertSame(MemberSignInOutcome::GuidedToTheApp, $outcome);
        $this->assertFalse($this->apps->exists($account));
        $this->assertNotNull($this->accounts->findById($account)?->sessionsValidFrom, 'every session is ended');
        $this->assertNoLastingAccessLeft($account);
        $this->assertSame(
            [[$account, AccountSecurityChange::AuthenticatorAppRemovedByStaff, 'Akela Synthétique']],
            $this->reported
        );
        $this->assertTrue($this->policy()->statusOf($account, Role::CHIEF)->isIncomplete(), 'guided at the next sign-in');
        $line = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'authenticator_app_removed_by_staff'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($line);
        $this->assertSame('security', $line['level']);
        $this->assertSame($this->actor, (int) $line['user_account_id']);
    }

    /** D16, chosen by the holder: removing the app turns the connexion renforcée off — the link comes back. */
    public function testRemovingTheAppForgetsTheHoldersOwnChoice(): void
    {
        $account = $this->memberAccount('cheffe@example.org', Role::CHIEF, password: true, app: true, chosen: true);

        $this->assertSame(
            MemberSignInOutcome::LinkBack,
            $this->service()->removeApp(self::MEMBER, $account, $this->actor, false)
        );
        $this->assertFalse($this->policy()->statusOf($account, Role::CHIEF)->isOn());
    }

    /** Chosen AND required (« both »): the choice goes, the role still guides — never « the link comes back ». */
    public function testRemovingTheAppOfAnAccountItsRoleStillRequiresSaysItWillBeGuided(): void
    {
        $this->required = 'chief';
        $account = $this->memberAccount('cheffe@example.org', Role::CHIEF, password: true, app: true, chosen: true);

        $this->assertSame(
            MemberSignInOutcome::GuidedToTheApp,
            $this->service()->removeApp(self::MEMBER, $account, $this->actor, false)
        );
    }

    /** Off already: nothing about the link changes. */
    public function testRemovingTheAppOfAnAccountWithoutTheConnexionRenforceeChangesNothingElse(): void
    {
        $account = $this->memberAccount('parent@example.org', Role::IDENTIFIED, password: true, app: true);

        $this->assertSame(
            MemberSignInOutcome::Unchanged,
            $this->service()->removeApp(self::MEMBER, $account, $this->actor, false)
        );
    }

    /** All or nothing: a failure after the deletion rolls it back, and a retry can finish. */
    public function testAFailedRemovalLeavesTheAppSoItCanBeRetried(): void
    {
        $account = $this->memberAccount('claire.lambert@example.org', Role::CHIEF, password: true, app: true);
        $this->giveLastingAccesses($account);
        $this->failSessionRevocation = true;

        try {
            $this->service()->removeApp(self::MEMBER, $account, $this->actor, false);
            $this->fail('the failure should have reached the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('revocation failed', $e->getMessage());
        }

        $this->assertTrue($this->apps->exists($account), 'rolled back');
        $this->assertCount(1, (new WebAuthnCredentialRepository($this->pdo))->findByUserAccountId($account));
        $this->assertSame([], $this->reported, 'nothing announced for a removal that did not happen');
    }

    public function testThereIsNoAppToRemove(): void
    {
        $account = $this->memberAccount('parent@example.org', Role::IDENTIFIED);

        $this->expectException(MemberSignInRefusedException::class);
        $this->service()->removeApp(self::MEMBER, $account, $this->actor, false);
    }

    public function testResettingTakesThePasswordAwayAndSendsTheLink(): void
    {
        $account = $this->memberAccount('claire.lambert@example.org', Role::CHIEF, password: true, app: true);
        $this->giveLastingAccesses($account);

        $this->assertTrue($this->service()->resetPassword(self::MEMBER, $account, $this->actor, false));

        $after = $this->accounts->findById($account);
        $this->assertNull($after?->passwordHash, 'the old password no longer opens the account');
        $this->assertNotNull($after?->sessionsValidFrom);
        $this->assertNoLastingAccessLeft($account);
        $this->assertTrue($this->apps->exists($account), 'the code is still asked after the new password');
        $this->assertSame([['claire.lambert@example.org', $this->actor]], $this->resetLinks);
        $this->assertSame([[$account, AccountSecurityChange::PasswordResetByStaff, 'Akela Synthétique']], $this->reported);
        $line = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'password_reset_by_staff'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($line);
        $this->assertSame('security', $line['level']);
        $this->assertSame(['user_account_id' => $account, 'actor_account_id' => $this->actor], json_decode((string) $line['context'], true));
    }

    public function testAnAccountWithoutPasswordGetsTheLinkToo(): void
    {
        $account = $this->memberAccount('parent@example.org', Role::IDENTIFIED);

        $this->service()->resetPassword(self::MEMBER, $account, $this->actor, false);

        $this->assertSame([['parent@example.org', $this->actor]], $this->resetLinks);
    }

    /** Past the reset link's hourly limit, nothing is taken away: there would be no link to choose another. */
    public function testAResetPastTheHourlyLimitIsRefusedBeforeAnythingChanges(): void
    {
        $account = $this->memberAccount('claire.lambert@example.org', Role::CHIEF, password: true);
        $this->resetThrottled = true;

        $this->assertRefused(fn() => $this->service()->resetPassword(self::MEMBER, $account, $this->actor, false));

        $this->assertNotNull($this->accounts->findById($account)?->passwordHash);
        $this->assertSame([], $this->resetLinks);
        $this->assertSame([], $this->reported);
    }

    /** The limit reached between the check and the request: the staff is told no link left. */
    public function testALinkThatCouldNotLeaveIsReported(): void
    {
        $account = $this->memberAccount('claire.lambert@example.org', Role::CHIEF, password: true);
        $this->resetAccepted = false;

        $this->assertFalse($this->service()->resetPassword(self::MEMBER, $account, $this->actor, false));
    }

    public function testNeverOnOnesOwnAccount(): void
    {
        $this->memberAccounts[] = $this->actor;
        $this->apps->save($this->actor, random_bytes(Totp::SECRET_BYTES), Totp::periodAt(time()));

        $row = $this->service()->accountsOf(self::MEMBER, $this->actor, false)[0];
        $this->assertNotNull($row['refusal']);

        $this->assertRefused(fn() => $this->service()->removeApp(self::MEMBER, $this->actor, $this->actor, false));
        $this->assertRefused(fn() => $this->service()->resetPassword(self::MEMBER, $this->actor, $this->actor, false));
        $this->assertTrue($this->apps->exists($this->actor));
    }

    public function testNeverOnAnAccountThisMemberDoesNotOpen(): void
    {
        $this->memberAccount('claire.lambert@example.org', Role::CHIEF);
        $stranger = $this->accounts->create('autre@example.org')->id;
        $this->apps->save($stranger, random_bytes(Totp::SECRET_BYTES), Totp::periodAt(time()));

        $this->assertRefused(fn() => $this->service()->removeApp(self::MEMBER, $stranger, $this->actor, false));
        $this->assertTrue($this->apps->exists($stranger));
        $this->assertSame([], $this->reported);
    }

    /** D16: a super-admin's account only by another super-admin… */
    public function testASuperadminIsUnlockedByAnotherSuperadminOnly(): void
    {
        $this->accounts->create('premier@example.org', true);
        $super = $this->memberAccount('super@example.org', Role::SUPERADMIN, app: true, superAdmin: true);

        $this->assertNotNull($this->service()->accountsOf(self::MEMBER, $this->actor, false)[0]['refusal']);
        $this->assertRefused(fn() => $this->service()->removeApp(self::MEMBER, $super, $this->actor, false));
        $this->assertTrue($this->apps->exists($super));

        $this->service()->removeApp(self::MEMBER, $super, $this->actor, true);
        $this->assertFalse($this->apps->exists($super));
    }

    /** …or by the unit staff when it is the only super-admin. */
    public function testTheOnlySuperadminIsUnlockedByTheUnitStaff(): void
    {
        $super = $this->memberAccount('super@example.org', Role::SUPERADMIN, app: true, superAdmin: true);

        $this->assertNull($this->service()->accountsOf(self::MEMBER, $this->actor, false)[0]['refusal']);
        $this->service()->removeApp(self::MEMBER, $super, $this->actor, false);
        $this->assertFalse($this->apps->exists($super));
    }

    /** A passkey and a device credential, as someone holding a stolen session could have added. */
    private function giveLastingAccesses(int $account): void
    {
        (new WebAuthnCredentialRepository($this->pdo))->create($account, 'synthetic-credential', 'synthetic-key', 'Clé ajoutée');
        (new DeviceCredentialRepository($this->pdo))->create($account, 'Téléphone synthétique', 'synthetic-secret');
    }

    private function assertNoLastingAccessLeft(int $account): void
    {
        $this->assertSame([], (new WebAuthnCredentialRepository($this->pdo))->findByUserAccountId($account), 'passkeys taken back');
        foreach ((new DeviceCredentialRepository($this->pdo))->findAllForAccount($account) as $device) {
            $this->assertTrue($device->isRevoked(), 'device credentials taken back');
        }
        $line = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'account_accesses_revoked'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($line);
        $this->assertSame('staff_recovery', json_decode((string) $line['context'], true)['reason']);
    }

    private function assertRefused(\Closure $action): void
    {
        try {
            $action();
            $this->fail('the action should have been refused');
        } catch (MemberSignInRefusedException $refused) {
            $this->assertNotSame('', $refused->getMessage());
        }
    }

    private function service(): MemberSignInService
    {
        $resolver = $this->createStub(MemberAccountResolver::class);
        $resolver->method('accountIdsForMember')->willReturnCallback(
            fn(int $memberId): array => $memberId === self::MEMBER ? $this->memberAccounts : []
        );
        $alerts = $this->createStub(AccountSecurityAlertService::class);
        $alerts->method('report')->willReturnCallback(
            function (int $account, AccountSecurityChange $change, ?int $id = null, ?string $label = null): bool {
                $this->reported[] = [$account, $change, $label];

                return true;
            }
        );
        $reset = $this->createStub(PasswordResetService::class);
        $reset->method('requestReset')->willReturnCallback(function (string $email, ?int $by = null): bool {
            $this->resetLinks[] = [$email, $by];

            return $this->resetAccepted;
        });
        $reset->method('isThrottled')->willReturnCallback(fn(): bool => $this->resetThrottled);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $appService = new AuthenticatorAppService(
            $this->apps,
            new LoginThrottler($connection, $encryption),
            $encryption,
            '25 SV',
            $alerts,
            $journal
        );

        $accounts = $this->failSessionRevocation
            ? new class ($this->pdo, $this->encryption) extends UserAccountRepository {
                public function revokeSessions(int $id): void
                {
                    throw new \RuntimeException('revocation failed');
                }
            }
            : $this->accounts;
        return new MemberSignInService(
            $resolver,
            $accounts,
            $this->policy(),
            $this->choices,
            $this->apps,
            $appService,
            new WebAuthnCredentialRepository($this->pdo),
            $reset,
            new AccountAccessRevoker(
                new WebAuthnCredentialRepository($this->pdo),
                new DeviceCredentialRepository($this->pdo),
                $journal
            ),
            $this->pdo,
            fn(int $id): Role => $this->roles[$id] ?? Role::PUBLIC,
            $alerts,
            $journal
        );
    }

    private function policy(): StrongAuthPolicy
    {
        return new StrongAuthPolicy($this->choices, fn(): string => $this->required);
    }

    private function memberAccount(
        string $email,
        Role $role,
        bool $password = false,
        bool $app = false,
        bool $chosen = false,
        bool $superAdmin = false
    ): int {
        $id = $this->accounts->create($email, $superAdmin)->id;
        $this->memberAccounts[] = $id;
        $this->roles[$id] = $role;
        if ($password) {
            $this->pdo->prepare('UPDATE user_accounts SET password_hash = ? WHERE id = ?')
                ->execute([password_hash('Synthetique-2026!', PASSWORD_DEFAULT), $id]);
        }
        if ($app) {
            $this->apps->save($id, random_bytes(Totp::SECRET_BYTES), Totp::periodAt(time()));
        }
        if ($chosen) {
            $this->choices->choose($id, new \DateTimeImmutable());
        }

        return $id;
    }
}
