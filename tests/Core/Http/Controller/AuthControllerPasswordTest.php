<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Database\Connection;
use Core\Http\Controller\AuthController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Security\AuthService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\LoginThrottler;
use Core\Security\PasswordAuthMethod;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Twig\Environment;

#[\PHPUnit\Framework\Attributes\Group('database')]
class AuthControllerPasswordTest extends TestCase
{
    private AuthController $controller;
    private UserAccountRepository $userRepo;
    private \PDO $pdo;
    private EncryptionService $encryption;
    private string $csrfToken;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $_SESSION = [];

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(random_bytes(32), random_bytes(32));

        $this->userRepo = new UserAccountRepository($this->pdo, $this->encryption);

        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);

        $throttler = new LoginThrottler($connection);
        $passwordAuth = new PasswordAuthMethod($this->userRepo, $this->encryption, $throttler);

        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturn('<html></html>');

        $authService = $this->createStub(AuthService::class);

        $this->controller = new AuthController($twig, $authService, \Tests\SessionGenerationFixture::forPdo($this->pdo));
        $this->controller->setPasswordAuth($passwordAuth);

        $this->csrfToken = CsrfGuard::generateToken();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testLoginWithValidCredentialsReturnsSuccess(): void
    {
        $account = $this->userRepo->create('valid@example.com');
        $hash = password_hash('CorrectPassword', PASSWORD_DEFAULT);
        $this->userRepo->updatePasswordHash($account->id, $hash);

        $request = $this->createJsonRequest('/login/password', [
            'email' => 'valid@example.com',
            'password' => 'CorrectPassword',
            '_csrf_token' => $this->csrfToken,
            'policy_acknowledged' => true,
        ]);

        $response = $this->controller->loginWithPassword($request, []);
        $data = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($data['success']);
        $this->assertSame(\Tests\SessionGenerationFixture::forPdo($this->pdo)->current(), AuthSession::getGeneration());
        $this->assertTrue(AuthSession::isAuthenticated());
        $this->assertSame('/', $data['redirect']);
    }

    public function testASuccessfulLoginGoesBackToThePageThatAskedForIt(): void
    {
        $account = $this->userRepo->create('return@example.com');
        $this->userRepo->updatePasswordHash($account->id, password_hash('CorrectPassword', PASSWORD_DEFAULT));
        \Core\Security\LoginReturn::remember('/r/abc123');

        $request = $this->createJsonRequest('/login/password', [
            'email' => 'return@example.com',
            'password' => 'CorrectPassword',
            '_csrf_token' => $this->csrfToken,
            'policy_acknowledged' => true,
        ]);

        $data = json_decode($this->controller->loginWithPassword($request, [])->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertSame(\Tests\SessionGenerationFixture::forPdo($this->pdo)->current(), AuthSession::getGeneration());
        $this->assertSame('/r/abc123', $data['redirect']);
    }

    /**
     * Issue #1115: « confirmez votre identité » — a signed-in session whose
     * last login is old signs in again with its password and is recent.
     */
    public function testAPasswordLoginCountsAsAFreshAuthentication(): void
    {
        $account = $this->userRepo->create('fresh@example.com');
        $this->userRepo->updatePasswordHash($account->id, password_hash('CorrectPassword', PASSWORD_DEFAULT));
        AuthSession::login($account->id, 'fresh@example.com', 'identified');
        $_SESSION['_auth']['authenticated_at'] = time() - 3600;
        $this->assertFalse(\Core\Security\RecentAuthentication::isRecent());

        $data = json_decode($this->controller->loginWithPassword($this->createJsonRequest('/login/password', [
            'email' => 'fresh@example.com',
            'password' => 'CorrectPassword',
            '_csrf_token' => $this->csrfToken,
            'policy_acknowledged' => true,
        ]), [])->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertTrue(\Core\Security\RecentAuthentication::isRecent());
    }

    public function testLoginWithoutRgpdConsentReturnsFailure(): void
    {
        $account = $this->userRepo->create('valid2@example.com');
        $hash = password_hash('CorrectPassword', PASSWORD_DEFAULT);
        $this->userRepo->updatePasswordHash($account->id, $hash);

        $request = $this->createJsonRequest('/login/password', [
            'email' => 'valid2@example.com',
            'password' => 'CorrectPassword',
            '_csrf_token' => $this->csrfToken,
        ]);

        $response = $this->controller->loginWithPassword($request, []);
        $data = json_decode($response->getBody(), true);

        $this->assertFalse($data['success']);
        $this->assertStringContainsString('protection des données', $data['error']);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    public function testLoginWithWrongPasswordReturnsFailure(): void
    {
        $account = $this->userRepo->create('wrong@example.com');
        $hash = password_hash('CorrectPassword', PASSWORD_DEFAULT);
        $this->userRepo->updatePasswordHash($account->id, $hash);

        $request = $this->createJsonRequest('/login/password', [
            'email' => 'wrong@example.com',
            'password' => 'WrongPassword',
            '_csrf_token' => $this->csrfToken,
            'policy_acknowledged' => true,
        ]);

        $response = $this->controller->loginWithPassword($request, []);
        $data = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($data['success']);
        $this->assertSame('Identifiants invalides.', $data['error']);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    public function testLoginWithUnknownEmailReturnsSameErrorMessage(): void
    {
        $request = $this->createJsonRequest('/login/password', [
            'email' => 'unknown@example.com',
            'password' => 'SomePassword',
            '_csrf_token' => $this->csrfToken,
            'policy_acknowledged' => true,
        ]);

        $response = $this->controller->loginWithPassword($request, []);
        $data = json_decode($response->getBody(), true);

        $this->assertFalse($data['success']);
        $this->assertSame('Identifiants invalides.', $data['error']);
    }

    public function testLockoutResponseWhenRateLimited(): void
    {
        $account = $this->userRepo->create('locked@example.com');
        $hash = password_hash('Password', PASSWORD_DEFAULT);
        $this->userRepo->updatePasswordHash($account->id, $hash);

        // Insert 5 failures to trigger lockout
        $blindIndex = $this->encryption->blindIndex('locked@example.com', 'email');
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        for ($i = 0; $i < 5; $i++) {
            $stmt = $this->pdo->prepare('INSERT INTO login_attempts (email_blind_index, attempted_at) VALUES (?, ?)');
            $stmt->execute([$blindIndex, $now]);
        }

        $request = $this->createJsonRequest('/login/password', [
            'email' => 'locked@example.com',
            'password' => 'Password',
            '_csrf_token' => $this->csrfToken,
            'policy_acknowledged' => true,
        ]);

        $response = $this->controller->loginWithPassword($request, []);
        $data = json_decode($response->getBody(), true);

        $this->assertFalse($data['success']);
        $this->assertArrayHasKey('locked_seconds', $data);
        $this->assertGreaterThan(0, $data['locked_seconds']);
    }

    public function testInvalidCsrfReturns403(): void
    {
        $request = $this->createJsonRequest('/login/password', [
            'email' => 'test@example.com',
            'password' => 'test',
            '_csrf_token' => 'invalid_csrf',
        ]);

        $response = $this->controller->loginWithPassword($request, []);

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * Create a mock Request with JSON body content.
     *
     * @param array<string, mixed> $data
     */
    private function createJsonRequest(string $path, array $data): Request
    {
        // We can't easily mock getRawBody, so create a real request and override
        $request = new RequestWithInput('POST', $path, [], [], [], [], json_encode($data));

        return $request;
    }

    /**
     * Issue #2099: a reset that commits while the old password is being
     * checked must end the session that check opens, however long it took.
     */
    public function testAResetCommittedDuringThePasswordCheckEndsTheSessionItOpens(): void
    {
        $racing = new class ($this->pdo, $this->encryption) extends UserAccountRepository {
            public int $readSecond = 0;

            public function findByEmail(string $email): ?\Core\Security\UserAccount
            {
                $account = parent::findByEmail($email);
                if ($account !== null) {
                    $this->readSecond = time();
                    $this->updatePasswordHash($account->id, password_hash('Reset-meanwhile-1', PASSWORD_DEFAULT));
                    sleep(1);
                }

                return $account;
            }
        };
        $account = $this->userRepo->create('raced@example.com');
        $this->userRepo->updatePasswordHash($account->id, password_hash('CorrectPassword', PASSWORD_DEFAULT));
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $this->controller->setPasswordAuth(
            new PasswordAuthMethod($racing, $this->encryption, new LoginThrottler($connection))
        );

        $data = json_decode($this->controller->loginWithPassword($this->createJsonRequest('/login/password', [
            'email' => 'raced@example.com',
            'password' => 'CorrectPassword',
            '_csrf_token' => $this->csrfToken,
            'policy_acknowledged' => true,
        ]), [])->getBody(), true);

        $this->assertTrue($data['success']);
        // Dated from the read, not from the end of the check a second later:
        // comparing with the reset's stamp alone would pass either way, the
        // stamp being two seconds ahead.
        $this->assertLessThanOrEqual($racing->readSecond, AuthSession::getIssuedAt());
        $stamp = $this->userRepo->findById($account->id)?->sessionsValidFrom?->getTimestamp();
        $this->assertLessThan($stamp, AuthSession::getIssuedAt(), 'SessionRevalidator must read it as revoked');
    }
}
