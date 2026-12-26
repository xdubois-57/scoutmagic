<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Database\Connection;
use Core\Security\EncryptionService;
use Core\Security\LoginThrottler;
use Core\Security\PasswordAuthMethod;
use Core\Security\UserAccount;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

#[\PHPUnit\Framework\Attributes\Group('database')]
class PasswordAuthMethodTest extends TestCase
{
    private PasswordAuthMethod $authMethod;
    private UserAccountRepository $userRepo;
    private EncryptionService $encryption;
    private LoginThrottler $throttler;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();

        $this->encryption = new EncryptionService(random_bytes(32), random_bytes(32));

        $this->userRepo = new UserAccountRepository($this->pdo, $this->encryption);

        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);

        $this->throttler = new LoginThrottler($connection);
        $this->authMethod = new PasswordAuthMethod($this->userRepo, $this->encryption, $this->throttler);
    }

    public function testSuccessfulLoginWithCorrectEmailAndPassword(): void
    {
        $account = $this->userRepo->create('user@example.com');
        $hash = password_hash('SecurePass123', PASSWORD_DEFAULT);
        $this->userRepo->updatePasswordHash($account->id, $hash);

        $result = $this->authMethod->attempt([
            'email' => 'user@example.com',
            'password' => 'SecurePass123',
        ]);

        $this->assertNotNull($result['account']);
        $this->assertSame($account->id, $result['account']->id);
        $this->assertSame(0, $result['locked_seconds']);
    }

    public function testFailedLoginWithWrongPasswordReturnsNull(): void
    {
        $account = $this->userRepo->create('user2@example.com');
        $hash = password_hash('CorrectPassword', PASSWORD_DEFAULT);
        $this->userRepo->updatePasswordHash($account->id, $hash);

        $result = $this->authMethod->attempt([
            'email' => 'user2@example.com',
            'password' => 'WrongPassword',
        ]);

        $this->assertNull($result['account']);
        $this->assertSame(0, $result['locked_seconds']);
    }

    public function testFailedLoginWithUnknownEmailReturnsNull(): void
    {
        $result = $this->authMethod->attempt([
            'email' => 'nonexistent@example.com',
            'password' => 'SomePassword',
        ]);

        $this->assertNull($result['account']);
        $this->assertSame(0, $result['locked_seconds']);
    }

    public function testLoginFailsWhenAccountHasNoPasswordSet(): void
    {
        $this->userRepo->create('nopwd@example.com');

        $result = $this->authMethod->attempt([
            'email' => 'nopwd@example.com',
            'password' => 'AnyPassword',
        ]);

        $this->assertNull($result['account']);
        $this->assertSame(0, $result['locked_seconds']);
    }

    /**
     * A uniform error message alone doesn't buy no-enumeration if the
     * response time still separates "no such account" from "wrong
     * password": only the latter used to pay for a bcrypt verify, so the
     * two were trivially distinguishable from the outside. The absent-hash
     * paths now burn an equivalent verify against a dummy hash.
     *
     * Asserted structurally rather than by wall-clock, which would be
     * flaky under CI load: what matters is that the dummy really is a
     * bcrypt hash of the same cost the real ones are stored with, so
     * password_verify() does the same work on it.
     */
    public function testDummyHashMatchesTheCostOfARealStoredHash(): void
    {
        $method = new \ReflectionMethod(PasswordAuthMethod::class, 'dummyHash');
        $method->setAccessible(true);
        $dummy = $method->invoke(null);
        $this->assertIsString($dummy);

        $dummyInfo = password_get_info($dummy);
        $realInfo = password_get_info(password_hash('irrelevant', PASSWORD_DEFAULT));

        $this->assertSame(
            'bcrypt',
            $dummyInfo['algoName'],
            'dummyHash() must return a real hash — password_verify() returns instantly on a malformed one, which defeats the point.'
        );
        $this->assertSame(
            $realInfo['algoName'],
            $dummyInfo['algoName'],
            'dummyHash() has drifted from PASSWORD_DEFAULT.'
        );
        $this->assertSame(
            $realInfo['options']['cost'] ?? null,
            $dummyInfo['options']['cost'] ?? null,
            'dummyHash() cost no longer matches PASSWORD_DEFAULT, or the absent-account path is measurably cheaper/costlier than a real verify.'
        );

        // And it must not accidentally accept anything submitted against it.
        $this->assertFalse(password_verify('', $dummy));
        $this->assertFalse(password_verify('irrelevant', $dummy));

    }

    /**
     * Issue #2099: the dummy was computed with password_hash() and kept in a
     * property, which PHP forgets at the end of the request — so an address
     * with no password paid two bcrypts and one with a password paid one.
     * Building it must cost next to nothing: a hundred of them are still far
     * cheaper than a single hash.
     */
    public function testBuildingTheDummyHashComputesNoHash(): void
    {
        $method = new \ReflectionMethod(PasswordAuthMethod::class, 'dummyHash');

        $start = hrtime(true);
        password_hash('irrelevant', PASSWORD_DEFAULT);
        $oneHash = hrtime(true) - $start;

        $start = hrtime(true);
        for ($i = 0; $i < 100; $i++) {
            $method->invoke(null);
        }
        $aHundredDummies = hrtime(true) - $start;

        $this->assertLessThan($oneHash / 2, $aHundredDummies);
    }

    /**
     * The session a password login opens is dated from the moment the
     * password was read, not from the end of its check (issue #2099).
     */
    public function testASuccessfulAttemptSaysWhenItReadThePassword(): void
    {
        $slow = new class ($this->pdo, $this->encryption) extends UserAccountRepository {
            public function findByEmail(string $email): ?UserAccount
            {
                $account = parent::findByEmail($email);
                sleep(1);

                return $account;
            }
        };
        $account = $this->userRepo->create('slow@example.com');
        $this->userRepo->updatePasswordHash($account->id, password_hash('CorrectPassword', PASSWORD_DEFAULT));
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $method = new PasswordAuthMethod($slow, $this->encryption, new LoginThrottler($connection));

        $before = time();
        $result = $method->attempt(['email' => 'slow@example.com', 'password' => 'CorrectPassword']);

        $this->assertNotNull($result['account']);
        $readAt = $result['credentials_read_at'] ?? null;
        $this->assertGreaterThanOrEqual($before, $readAt);
        $this->assertLessThan(time(), $readAt);
    }

    /**
     * Both no-hash paths must stay indistinguishable from a wrong password
     * in what they return AND in the failure they record.
     */
    public function testUnknownEmailAndPasswordlessAccountBehaveLikeAWrongPassword(): void
    {
        $withPassword = $this->userRepo->create('has-password@example.com');
        $this->userRepo->updatePasswordHash($withPassword->id, password_hash('CorrectPassword', PASSWORD_DEFAULT));
        $this->userRepo->create('no-password@example.com');

        $wrongPassword = $this->authMethod->attempt(['email' => 'has-password@example.com', 'password' => 'nope']);
        $unknownEmail = $this->authMethod->attempt(['email' => 'nobody@example.com', 'password' => 'nope']);
        $noPassword = $this->authMethod->attempt(['email' => 'no-password@example.com', 'password' => 'nope']);

        foreach (['wrong password' => $wrongPassword, 'unknown email' => $unknownEmail, 'no password set' => $noPassword] as $label => $result) {
            $this->assertNull($result['account'], $label);
            $this->assertSame(0, $result['locked_seconds'], $label);
        }

        // Each of the three recorded exactly one throttled failure.
        $this->assertSame(
            3,
            (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn()
        );
    }

    public function testLockoutAfterMultipleFailures(): void
    {
        $account = $this->userRepo->create('locked@example.com');
        $hash = password_hash('RealPassword', PASSWORD_DEFAULT);
        $this->userRepo->updatePasswordHash($account->id, $hash);

        $blindIndex = $this->encryption->blindIndex('locked@example.com', 'email');

        // Insert 5 failures directly
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        for ($i = 0; $i < 5; $i++) {
            $stmt = $this->pdo->prepare('INSERT INTO login_attempts (email_blind_index, attempted_at) VALUES (?, ?)');
            $stmt->execute([$blindIndex, $now]);
        }

        $result = $this->authMethod->attempt([
            'email' => 'locked@example.com',
            'password' => 'RealPassword',
        ]);

        $this->assertNull($result['account']);
        $this->assertGreaterThan(0, $result['locked_seconds']);
    }

    public function testLockoutClearsAfterSuccessfulLogin(): void
    {
        $account = $this->userRepo->create('recover@example.com');
        $hash = password_hash('MyPassword', PASSWORD_DEFAULT);
        $this->userRepo->updatePasswordHash($account->id, $hash);

        $blindIndex = $this->encryption->blindIndex('recover@example.com', 'email');

        // Insert 3 failures (under threshold)
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        for ($i = 0; $i < 3; $i++) {
            $stmt = $this->pdo->prepare('INSERT INTO login_attempts (email_blind_index, attempted_at) VALUES (?, ?)');
            $stmt->execute([$blindIndex, $now]);
        }

        // Successful login should clear failures
        $result = $this->authMethod->attempt([
            'email' => 'recover@example.com',
            'password' => 'MyPassword',
        ]);

        $this->assertNotNull($result['account']);

        // Verify failures are cleared
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE email_blind_index = ?');
        $stmt->execute([$blindIndex]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    /**
     * The current password typed on « Mon compte » and the login form
     * count the same failures (#1536): a lockout from one refuses the
     * other, and a right answer on « Mon compte » clears the count.
     */
    public function testTheCurrentPasswordCheckSharesTheLoginsCounter(): void
    {
        $account = $this->accountWithPassword('holder@example.com', 'RightPassword1');

        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($this->authMethod->verifyCurrentPassword($account, 'wrong' . $i)['verified']);
        }
        $this->authMethod->attempt(['email' => 'holder@example.com', 'password' => 'wrong-on-login']);

        $check = $this->authMethod->verifyCurrentPassword($account, 'RightPassword1');
        $login = $this->authMethod->attempt(['email' => 'holder@example.com', 'password' => 'RightPassword1']);

        $this->assertGreaterThan(0, $check['locked_seconds']);
        $this->assertGreaterThan(0, $login['locked_seconds']);
    }

    public function testARightCurrentPasswordClearsTheCount(): void
    {
        $account = $this->accountWithPassword('holder2@example.com', 'RightPassword1');

        for ($i = 0; $i < 4; $i++) {
            $this->authMethod->verifyCurrentPassword($account, 'wrong' . $i);
        }
        $this->assertSame(
            ['verified' => true, 'locked_seconds' => 0],
            $this->authMethod->verifyCurrentPassword($account, 'RightPassword1')
        );

        $this->authMethod->verifyCurrentPassword($account, 'wrong-again');
        $this->assertSame(0, $this->authMethod->verifyCurrentPassword($account, 'RightPassword1')['locked_seconds']);
    }

    public function testAnAccountWithoutAPasswordIsNeverVerified(): void
    {
        $account = $this->userRepo->create('nopass@example.com');

        $this->assertFalse($this->authMethod->verifyCurrentPassword($account, '')['verified']);
    }

    private function accountWithPassword(string $email, string $password): UserAccount
    {
        $account = $this->userRepo->create($email);
        $this->userRepo->updatePasswordHash($account->id, password_hash($password, PASSWORD_DEFAULT));
        $found = $this->userRepo->findById($account->id);
        $this->assertNotNull($found);

        return $found;
    }

    /** Issue #2043: counted before the comparison, and taken back by a right password. */
    public function testARightPasswordLeavesNoAttemptCounted(): void
    {
        $account = $this->userRepo->create('juste@example.com');
        $this->userRepo->updatePasswordHash($account->id, password_hash('Correct1', PASSWORD_DEFAULT));

        $this->authMethod->attempt(['email' => 'juste@example.com', 'password' => 'faux']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());

        $this->authMethod->attempt(['email' => 'juste@example.com', 'password' => 'Correct1']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
    }
}
