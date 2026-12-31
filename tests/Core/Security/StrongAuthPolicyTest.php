<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\AuthenticatorAppRepository;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Core\Security\StrongAuthPolicy;
use Core\Security\StrongAuthRepository;
use Core\Security\Totp;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Where an account stands with the connexion renforcée (issue #2261,
 * decisions D2, D6–D9): chosen by its holder, or required by the role it
 * holds now; refusing the magic link only once both pieces exist; the app
 * kept while it is on.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class StrongAuthPolicyTest extends TestCase
{
    private \PDO $pdo;
    private UserAccountRepository $accounts;
    private AuthenticatorAppRepository $apps;
    private StrongAuthRepository $choices;
    private string $requiredRoles = '';
    private int $userId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $this->accounts = new UserAccountRepository($this->pdo, $encryption);
        $this->apps = new AuthenticatorAppRepository($this->pdo, $encryption);
        $this->choices = new StrongAuthRepository($this->pdo);
        $this->userId = $this->accounts->create('camille@example.org')->id;
    }

    private function policy(string $roleNow = 'chief'): StrongAuthPolicy
    {
        return new StrongAuthPolicy(
            $this->choices,
            fn(): string => $this->requiredRoles,
            static fn(int $id): string => $roleNow
        );
    }

    private function givePassword(): void
    {
        $this->pdo->prepare('UPDATE user_accounts SET password_hash = ? WHERE id = ?')
            ->execute([password_hash('Synthetique-2026!', PASSWORD_DEFAULT), $this->userId]);
    }

    private function giveApp(): void
    {
        $this->apps->save($this->userId, random_bytes(Totp::SECRET_BYTES), Totp::periodAt(time()));
    }

    public function testOffByDefaultAndNothingIsRequiredByDefault(): void
    {
        $status = $this->policy()->statusOf($this->userId, Role::CHIEF);

        $this->assertFalse($status->isOn());
        $this->assertFalse($status->isEnforced());
        $this->assertFalse($status->isIncomplete());
        $this->assertSame([], $this->policy()->requiredRoles());
    }

    public function testAnUnknownAccountIsOff(): void
    {
        $this->assertFalse($this->policy()->statusOf(987654, Role::ADMIN)->isOn());
    }

    /** Chosen, with both pieces: the magic link is refused. */
    public function testChosenWithBothPiecesIsEnforced(): void
    {
        $this->givePassword();
        $this->giveApp();
        $this->assertTrue($this->choices->choose($this->userId, new \DateTimeImmutable()));

        $status = $this->policy()->statusOf($this->userId, Role::IDENTIFIED);

        $this->assertTrue($status->chosen);
        $this->assertNull($status->requiredBy);
        $this->assertTrue($status->isEnforced());
    }

    public function testChoosingTwiceRecordsOnceAndUnchoosingForgetsTheDate(): void
    {
        $this->assertTrue($this->choices->choose($this->userId, new \DateTimeImmutable()));
        $this->assertFalse($this->choices->choose($this->userId, new \DateTimeImmutable()));
        $this->assertTrue($this->choices->unchoose($this->userId));
        $this->assertFalse($this->choices->unchoose($this->userId));

        $stored = $this->pdo->query('SELECT strong_auth_chosen_at FROM user_accounts WHERE id = ' . $this->userId);
        $this->assertNull($stored !== false ? $stored->fetchColumn() : 'unread');
    }

    /** Required by the role, with a piece missing: on, incomplete, the link still opens a limited session. */
    public function testRequiredButIncompleteIsNotYetEnforced(): void
    {
        $this->requiredRoles = 'chief';
        $this->givePassword();

        $status = $this->policy()->statusOf($this->userId, Role::CHIEF);

        $this->assertSame(Role::CHIEF, $status->requiredBy);
        $this->assertTrue($status->isOn());
        $this->assertTrue($status->isIncomplete());
        $this->assertFalse($status->isEnforced());
    }

    /** D9: the role is unticked, the requirement ends with it — for whoever did not choose it. */
    public function testUntickingTheRoleEndsTheRequirement(): void
    {
        $this->givePassword();
        $this->giveApp();
        $this->requiredRoles = 'chief,admin';
        $this->assertTrue($this->policy()->statusOf($this->userId, Role::CHIEF)->isEnforced());

        $this->requiredRoles = 'admin';

        $this->assertFalse($this->policy()->statusOf($this->userId, Role::CHIEF)->isOn());
    }

    /** The requirement follows the role held now, never the one it was ticked for. */
    public function testOnlyTheRoleHeldNowCounts(): void
    {
        $this->requiredRoles = 'admin';

        $this->assertFalse($this->policy()->statusOf($this->userId, Role::CHIEF)->isOn());
        $this->assertTrue($this->policy()->statusOf($this->userId, Role::ADMIN)->isOn());
    }

    /** @return array<string, array{string, list<Role>}> */
    public static function storedValues(): array
    {
        return [
            'nothing' => ['', []],
            'two roles, spaced, repeated' => [' chief , admin,chief', [Role::CHIEF, Role::ADMIN]],
            'unknown values are ignored' => ['wizard,chief', [Role::CHIEF]],
            'public can never be required' => ['public', []],
        ];
    }

    /** @param list<Role> $expected */
    #[DataProvider('storedValues')]
    public function testTheStoredSettingIsReadStrictly(string $stored, array $expected): void
    {
        $this->requiredRoles = $stored;

        $this->assertSame($expected, $this->policy()->requiredRoles());
    }

    public function testTheReasonUnderTheGreyedSwitchNamesTheRole(): void
    {
        $this->assertSame('Exigée par l\'unité pour les animateurs.', StrongAuthPolicy::requirementReason(Role::CHIEF));
        $this->assertSame('Exigée par l\'unité pour les staff d\'unité.', StrongAuthPolicy::requirementReason(Role::ADMIN));
    }

    /** D8: while it is on, the app cannot be removed — only replaced. */
    public function testTheAppCannotBeRemovedWhileItIsOn(): void
    {
        $this->givePassword();
        $this->giveApp();
        $this->assertNull($this->policy()->refusal($this->userId), 'Off: the app may go.');

        $this->requiredRoles = 'chief';
        $this->assertStringContainsString('changer de téléphone', (string) $this->policy()->refusal($this->userId));

        $this->requiredRoles = '';
        $this->choices->choose($this->userId, new \DateTimeImmutable());
        $this->assertNotNull($this->policy()->refusal($this->userId));
    }
}
