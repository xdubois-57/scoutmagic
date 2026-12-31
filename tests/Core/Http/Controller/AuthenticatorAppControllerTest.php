<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Database\Connection;
use Core\Http\Controller\AccountController;
use Core\Http\Controller\AuthController;
use Core\Http\Controller\AuthenticatorAppController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Security\AuthenticatorAppRemovalGuard;
use Core\Security\AuthenticatorAppRepository;
use Core\Security\AuthenticatorAppService;
use Core\Security\AuthSession;
use Core\Security\Base32;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\LoginThrottler;
use Core\Security\PendingAuthenticatorEnrolment;
use Core\Security\Totp;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnCredentialRepository;
use Core\Security\WebAuthnService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\RequestWithInput;
use Tests\TestTwig;

/**
 * « Application d'authentification » on « Mon compte » (issue #2261, § 5
 * « TOTP » of the chantier): the page that adds an app, behind a recent
 * sign-in; nothing saved before a right code; « Changer de téléphone »
 * keeping the old app meanwhile; the removal and its hook for part C; and
 * the secret shown while it is added and never again once saved.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class AuthenticatorAppControllerTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private UserAccountRepository $accounts;
    private AuthenticatorAppRepository $apps;
    private AuthenticatorAppService $service;
    private AuthenticatorAppController $controller;
    private int $userId;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.30';

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $this->accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $this->apps = new AuthenticatorAppRepository($this->pdo, $this->encryption);
        $this->service = new AuthenticatorAppService(
            $this->apps,
            new LoginThrottler($connection, $this->encryption),
            $this->encryption,
            '25 SV'
        );
        $this->controller = new AuthenticatorAppController(TestTwig::create(), $this->service);

        $this->userId = $this->accounts->create('lea@example.org')->id;
        AuthSession::login($this->userId, 'lea@example.org', 'identified');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function testThePageNeedsARecentSignIn(): void
    {
        $_SESSION['_auth']['authenticated_at'] = time() - 3600;

        $response = $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('reauth=1', (string) ($response->getHeaders()['Location'] ?? ''));
        $this->assertNull(PendingAuthenticatorEnrolment::pendingFor($this->userId), 'No secret drawn for an old session.');
    }

    public function testThePageShowsTheSecretBeingAddedAndIsNeverCached(): void
    {
        $response = $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);
        $secret = PendingAuthenticatorEnrolment::pendingFor($this->userId);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
        $this->assertNotNull($secret);
        $html = $response->getBody();
        $this->assertStringContainsString(Base32::grouped(Base32::encode($secret)), $html);
        $this->assertStringContainsString('otpauth://totp/25%20SV:lea%40example.org?secret=', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('autocomplete="one-time-code"', $html);
        $this->assertStringContainsString('Copier', $html);
        $this->assertFalse($this->service->isConfigured($this->userId), 'Nothing is written by showing the page.');
    }

    /** A reload shows the same secret: an app that already scanned it still matches. */
    public function testAReloadKeepsTheSameSecret(): void
    {
        $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);
        $first = PendingAuthenticatorEnrolment::pendingFor($this->userId);
        $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);

        $this->assertSame($first, PendingAuthenticatorEnrolment::pendingFor($this->userId));
    }

    public function testAWrongCodeSavesNothingAndShowsTheCodeStepAgain(): void
    {
        $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);
        $secret = (string) PendingAuthenticatorEnrolment::pendingFor($this->userId);

        $response = $this->controller->confirm($this->post(self::wrongCode($secret)), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('data-start-step="code"', $response->getBody());
        $this->assertStringContainsString('Ce code ne correspond pas.', $response->getBody());
        $this->assertFalse($this->service->isConfigured($this->userId));
        $this->assertSame($secret, PendingAuthenticatorEnrolment::pendingFor($this->userId));
    }

    public function testARightCodeSavesTheAppAndForgetsTheSecret(): void
    {
        $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);
        $secret = (string) PendingAuthenticatorEnrolment::pendingFor($this->userId);

        $response = $this->controller->confirm($this->post(Totp::codeAt($secret, Totp::periodAt(time()))), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/account/security#account-authenticator-app', $response->getHeaders()['Location']);
        $this->assertTrue($this->service->isConfigured($this->userId));
        $this->assertNull(PendingAuthenticatorEnrolment::pendingFor($this->userId));
        $this->assertStringContainsString('configurée', (string) (FlashMessage::get()['message'] ?? ''));
    }

    /** The code is checked against a recent sign-in again: the page may have stayed open. */
    public function testTheCodeNeedsARecentSignInToo(): void
    {
        $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);
        $secret = (string) PendingAuthenticatorEnrolment::pendingFor($this->userId);
        $_SESSION['_auth']['authenticated_at'] = time() - 3600;

        $response = $this->controller->confirm($this->post(Totp::codeAt($secret, Totp::periodAt(time()))), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('reauth=1', (string) ($response->getHeaders()['Location'] ?? ''));
        $this->assertFalse($this->service->isConfigured($this->userId));
    }

    /** « L'enrôlement interrompu » past its half hour: a new secret, nothing saved. */
    public function testAnExpiredEnrolmentSavesNothing(): void
    {
        $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);
        $secret = (string) PendingAuthenticatorEnrolment::pendingFor($this->userId);
        $_SESSION['_pending_authenticator_enrolment']['started_at'] = time() - PendingAuthenticatorEnrolment::TTL_SECONDS - 1;

        $response = $this->controller->confirm($this->post(Totp::codeAt($secret, Totp::periodAt(time()))), []);

        $this->assertSame(AuthenticatorAppController::PAGE, $response->getHeaders()['Location']);
        $this->assertFalse($this->service->isConfigured($this->userId));
    }

    public function testChangingPhoneKeepsTheOldAppUntilTheNewCodeIsRight(): void
    {
        $old = random_bytes(Totp::SECRET_BYTES);
        $this->apps->save($this->userId, $old, Totp::periodAt(time()) - 100);
        $page = $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);
        $this->assertStringContainsString('continue de fonctionner', $page->getBody());
        $new = (string) PendingAuthenticatorEnrolment::pendingFor($this->userId);

        $this->controller->confirm($this->post(self::wrongCode($new)), []);
        $this->assertSame($old, $this->apps->secretOf($this->userId)['secret'] ?? null);

        $this->controller->confirm($this->post(Totp::codeAt($new, Totp::periodAt(time()))), []);
        $this->assertSame($new, $this->apps->secretOf($this->userId)['secret'] ?? null);
        $this->assertStringContainsString('Nouveau téléphone', (string) (FlashMessage::get()['message'] ?? ''));
    }

    public function testTheHolderRemovesTheApp(): void
    {
        $this->apps->save($this->userId, random_bytes(Totp::SECRET_BYTES), 1);

        $response = $this->controller->remove($this->post(null), []);

        $this->assertSame('/account/security#account-authenticator-app', $response->getHeaders()['Location']);
        $this->assertFalse($this->service->isConfigured($this->userId));
    }

    public function testRemovingNeedsARecentSignIn(): void
    {
        $this->apps->save($this->userId, random_bytes(Totp::SECRET_BYTES), 1);
        $_SESSION['_auth']['authenticated_at'] = time() - 3600;

        $response = $this->controller->remove($this->post(null), []);

        $this->assertStringContainsString('reauth=1', (string) ($response->getHeaders()['Location'] ?? ''));
        $this->assertTrue($this->service->isConfigured($this->userId));
    }

    /** The hook part C fills (decision D8): a refusal keeps the app and says why. */
    public function testTheRemovalGuardCanRefuse(): void
    {
        $this->apps->save($this->userId, random_bytes(Totp::SECRET_BYTES), 1);
        $this->controller->setRemovalGuard(new class implements AuthenticatorAppRemovalGuard {
            public function refusal(int $userAccountId): ?string
            {
                return 'Nécessaire à la connexion renforcée.';
            }
        });

        $this->controller->remove($this->post(null), []);

        $this->assertTrue($this->service->isConfigured($this->userId));
        $this->assertSame('Nécessaire à la connexion renforcée.', FlashMessage::get()['message'] ?? null);
    }

    public function testAForgedFormIsRefused(): void
    {
        $this->apps->save($this->userId, random_bytes(Totp::SECRET_BYTES), 1);

        $this->controller->remove(new RequestWithInput('POST', '/account/authenticator-app/delete', [], [
            '_csrf_token' => 'forged',
        ], [], []), []);

        $this->assertTrue($this->service->isConfigured($this->userId));
    }

    public function testAnAnonymousVisitorIsSentToTheLoginPage(): void
    {
        AuthSession::logout();

        $response = $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);

        $this->assertSame('/login', $response->getHeaders()['Location']);
    }

    /**
     * Once saved, the secret is shown nowhere: not on « Mon compte », which
     * lists the app by its dates, nor in the redirect that saved it.
     */
    public function testTheSecretIsNeverShownAgainOnceSaved(): void
    {
        $this->controller->setup(new Request('GET', AuthenticatorAppController::PAGE, [], [], [], []), []);
        $secret = (string) PendingAuthenticatorEnrolment::pendingFor($this->userId);
        $saved = $this->controller->confirm($this->post(Totp::codeAt($secret, Totp::periodAt(time()))), []);

        $account = new AccountController(
            TestTwig::create(),
            $this->accounts,
            new WebAuthnCredentialRepository($this->pdo),
            $this->createStub(WebAuthnService::class)
        );
        $account->setAuthenticatorApps($this->service);
        $html = $account->security(new Request('GET', '/account/security', [], [], [], []), [])->getBody();

        $key = Base32::encode($secret);
        $this->assertStringContainsString('Application configurée', $html);
        $this->assertStringContainsString('Changer de téléphone', $html);
        $this->assertStringNotContainsString($key, str_replace(' ', '', $html));
        $this->assertStringNotContainsString('otpauth://', $html);
        $this->assertStringNotContainsString($key, $saved->getBody() . json_encode($_SESSION));
    }

    public function testWithoutAnAppTheCardOffersToConfigureOne(): void
    {
        $account = new AccountController(
            TestTwig::create(),
            $this->accounts,
            new WebAuthnCredentialRepository($this->pdo),
            $this->createStub(WebAuthnService::class)
        );
        $account->setAuthenticatorApps($this->service);
        $html = $account->security(new Request('GET', '/account/security', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('id="account-authenticator-app"', $html);
        $this->assertStringContainsString('Configurer', $html);
        $this->assertStringNotContainsString('Changer de téléphone', $html);
    }

    private function post(?string $code): RequestWithInput
    {
        $body = ['_csrf_token' => CsrfGuard::generateToken()];
        if ($code !== null) {
            $body['code'] = $code;
        }

        return new RequestWithInput('POST', AuthenticatorAppController::PAGE, [], $body, [], []);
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
