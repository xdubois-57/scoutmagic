<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Database\Connection;
use Core\Http\Controller\AuthController;
use Core\Security\AuthenticatorAppRepository;
use Core\Security\AuthenticatorAppService;
use Core\Security\AuthService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\LoginThrottler;
use Core\Security\PasswordAuthMethod;
use Core\Security\PendingSecondFactor;
use Core\Security\Totp;
use Core\Security\UserAccount;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\RequestWithInput;
use Twig\Environment;

/**
 * The code of the authenticator app after a right password (issue #2261,
 * decision D10, § 5 « Connexion » of the chantier): a wrong password never
 * reveals the field, a right one opens no session until the code, the
 * pending state lives five minutes in this session and for this page, a
 * passkey still enters without a code, and nothing changes without an app.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class AuthControllerTotpTest extends TestCase
{
    private const PASSWORD = 'Correct-horse-battery-1';

    private AuthController $controller;
    private \PDO $pdo;
    private UserAccountRepository $accounts;
    private AuthenticatorAppRepository $apps;
    private AuthenticatorAppService $service;
    private string $csrf;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.20';

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $this->accounts = new UserAccountRepository($this->pdo, $encryption);
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $throttler = new LoginThrottler($connection, $encryption);
        $this->apps = new AuthenticatorAppRepository($this->pdo, $encryption);
        $this->service = new AuthenticatorAppService($this->apps, $throttler, $encryption, '25 SV');

        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturn('<html></html>');
        $this->controller = new AuthController(
            $twig,
            $this->createStub(AuthService::class),
            \Tests\SessionGenerationFixture::forPdo($this->pdo)
        );
        $this->controller->setPasswordAuth(new PasswordAuthMethod($this->accounts, $encryption, $throttler));
        $this->controller->setAuthenticatorApps($this->service);
        $this->csrf = CsrfGuard::generateToken();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function testWithoutAnAppARightPasswordSignsInAsBefore(): void
    {
        $this->account('plain@example.org');

        $data = $this->password('plain@example.org', self::PASSWORD);

        $this->assertTrue($data['success']);
        $this->assertArrayNotHasKey('code_required', $data);
        $this->assertTrue(AuthSession::isAuthenticated());
    }

    public function testAWrongPasswordNeverRevealsTheCodeField(): void
    {
        $this->withApp($this->account('lea@example.org'));

        $data = $this->password('lea@example.org', 'Wrong-password-123');

        $this->assertSame(['success' => false, 'error' => 'Identifiants invalides.'], $data);
        $this->assertNull($_SESSION['_pending_second_factor'] ?? null);
    }

    public function testARightPasswordAsksForTheCodeAndOpensNoSession(): void
    {
        $this->withApp($this->account('lea@example.org'));

        $data = $this->password('lea@example.org', self::PASSWORD);

        $this->assertFalse($data['success']);
        $this->assertTrue($data['code_required']);
        $this->assertIsString($data['code_token']);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    public function testARightPasswordAndAWrongCodeOpenNoSession(): void
    {
        $secret = $this->withApp($this->account('lea@example.org'));
        $token = $this->password('lea@example.org', self::PASSWORD)['code_token'];

        $data = $this->code($token, self::wrongCode($secret));

        $this->assertSame(['success' => false, 'error' => AuthController::WRONG_CODE], $data);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    public function testARightCodeOpensTheSession(): void
    {
        $id = $this->account('lea@example.org');
        $secret = $this->withApp($id);
        $token = $this->password('lea@example.org', self::PASSWORD)['code_token'];

        $data = $this->code($token, Totp::codeAt($secret, Totp::periodAt(time())));

        $this->assertTrue($data['success']);
        $this->assertSame('/', $data['redirect']);
        $this->assertTrue(AuthSession::isAuthenticated());
        $this->assertSame($id, AuthSession::getUserAccountId());
        $this->assertNull($_SESSION['_pending_second_factor'] ?? null, 'Spent with the session it opened.');
    }

    /** The session is dated from the password, not from the code typed later (issue #2099). */
    public function testTheSessionIsDatedFromThePassword(): void
    {
        $secret = $this->withApp($this->account('lea@example.org'));
        $token = $this->password('lea@example.org', self::PASSWORD)['code_token'];
        $readAt = $_SESSION['_pending_second_factor']['credentials_read_at'];
        $_SESSION['_pending_second_factor']['credentials_read_at'] = $readAt - 120;

        $this->code($token, Totp::codeAt($secret, Totp::periodAt(time())));

        $this->assertSame($readAt - 120, AuthSession::getIssuedAt());
    }

    public function testTheSameCodeCannotOpenASecondSession(): void
    {
        $secret = $this->withApp($this->account('lea@example.org'));
        $code = Totp::codeAt($secret, Totp::periodAt(time()));
        $this->assertTrue($this->code($this->password('lea@example.org', self::PASSWORD)['code_token'], $code)['success']);
        AuthSession::logout();

        $data = $this->code($this->password('lea@example.org', self::PASSWORD)['code_token'], $code);

        $this->assertFalse($data['success']);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    public function testThePendingStateExpiresAfterFiveMinutes(): void
    {
        $secret = $this->withApp($this->account('lea@example.org'));
        $token = $this->password('lea@example.org', self::PASSWORD)['code_token'];
        $_SESSION['_pending_second_factor']['started_at'] = time() - PendingSecondFactor::TTL_SECONDS - 1;

        $data = $this->code($token, Totp::codeAt($secret, Totp::periodAt(time())));

        $this->assertFalse($data['success']);
        $this->assertTrue($data['code_expired']);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /** Another session holds no pending state: the token alone opens nothing. */
    public function testThePendingStateIsNotUsableFromAnotherSession(): void
    {
        $secret = $this->withApp($this->account('lea@example.org'));
        $token = $this->password('lea@example.org', self::PASSWORD)['code_token'];
        $_SESSION = [];
        $this->csrf = CsrfGuard::generateToken();

        $data = $this->code($token, Totp::codeAt($secret, Totp::periodAt(time())));

        $this->assertTrue($data['code_expired']);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /** And this session, without the page's token — a copy of its cookie — opens nothing either. */
    public function testThePendingStateNeedsThePagesToken(): void
    {
        $secret = $this->withApp($this->account('lea@example.org'));
        $this->password('lea@example.org', self::PASSWORD);

        $data = $this->code(bin2hex(random_bytes(32)), Totp::codeAt($secret, Totp::periodAt(time())));

        $this->assertTrue($data['code_expired']);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    public function testWrongCodesAreThrottled(): void
    {
        $secret = $this->withApp($this->account('lea@example.org'));
        $token = $this->password('lea@example.org', self::PASSWORD)['code_token'];
        for ($i = 0; $i < 5; $i++) {
            $this->code($token, self::wrongCode($secret));
        }

        $data = $this->code($token, Totp::codeAt($secret, Totp::periodAt(time())));

        $this->assertFalse($data['success']);
        $this->assertGreaterThan(0, $data['locked_seconds']);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    public function testAnInvalidCsrfTokenIsRefused(): void
    {
        $response = $this->controller->loginWithCode($this->json('/login/password/code', [
            'code' => '123456',
            'code_token' => 'x',
            '_csrf_token' => 'forged',
        ]), []);

        $this->assertSame(403, $response->getStatusCode());
    }

    /** A passkey enters without a code, app or not (decision D5). */
    public function testAPasskeyEntersWithoutACode(): void
    {
        $id = $this->account('lea@example.org');
        $this->withApp($id);
        $webAuthn = $this->createStub(WebAuthnService::class);
        $webAuthn->method('verifyAuthentication')->willReturn(
            new UserAccount($id, 'lea@example.org', 'Léa', 'Dupont', null, false, null)
        );
        $this->controller->setWebAuthnService($webAuthn);

        $response = $this->controller->passkeyVerify($this->json('/login/passkey/verify', [
            'rawId' => 'x',
            'policy_acknowledged' => true,
        ]), []);
        $data = json_decode($response->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertSame($id, AuthSession::getUserAccountId());
    }

    private function account(string $email): int
    {
        $id = $this->accounts->create($email)->id;
        $this->accounts->updatePasswordHash($id, password_hash(self::PASSWORD, PASSWORD_DEFAULT));

        return $id;
    }

    private function withApp(int $id): string
    {
        $secret = random_bytes(Totp::SECRET_BYTES);
        // Accepted for a period well before now, as an enrolment a while ago.
        $this->apps->save($id, $secret, Totp::periodAt(time()) - 100);

        return $secret;
    }

    /** @return array<string, mixed> */
    private function password(string $email, string $password): array
    {
        $response = $this->controller->loginWithPassword($this->json('/login/password', [
            'email' => $email,
            'password' => $password,
            '_csrf_token' => $this->csrf,
            'policy_acknowledged' => true,
        ]), []);

        return (array) json_decode($response->getBody(), true);
    }

    /** @return array<string, mixed> */
    private function code(mixed $token, string $code): array
    {
        $response = $this->controller->loginWithCode($this->json('/login/password/code', [
            'code' => $code,
            'code_token' => $token,
            '_csrf_token' => $this->csrf,
        ]), []);

        return (array) json_decode($response->getBody(), true);
    }

    /** @param array<string, mixed> $data */
    private function json(string $path, array $data): RequestWithInput
    {
        return new RequestWithInput('POST', $path, [], [], [], [], (string) json_encode($data));
    }

    private static function wrongCode(string $secret): string
    {
        $accepted = array_map(
            static fn(int $d): string => Totp::codeAt($secret, Totp::periodAt(time()) + $d),
            [-1, 0, 1]
        );
        $code = '000000';
        while (in_array($code, $accepted, true)) {
            $code = str_pad((string) ((int) $code + 1), 6, '0', STR_PAD_LEFT);
        }

        return $code;
    }
}
