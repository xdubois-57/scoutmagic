<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Database\Connection;
use Core\Http\Controller\StrongAuthController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Security\AccountSecurityAlertService;
use Core\Security\AccountSecurityChange;
use Core\Security\AuthenticatorAppRepository;
use Core\Security\AuthenticatorAppService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\LoginReturn;
use Core\Security\LoginThrottler;
use Core\Security\PendingAuthenticatorEnrolment;
use Core\Security\StrongAuthGate;
use Core\Security\StrongAuthPolicy;
use Core\Security\StrongAuthRepository;
use Core\Security\StrongAuthReturn;
use Core\Security\Totp;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\RequestWithInput;
use Tests\TestTwig;

if (!defined('AUTHZ_SUPPORT_TEST')) {
    define('AUTHZ_SUPPORT_TEST', true);
}
require_once dirname(__DIR__, 4) . '/scripts/authz-support.php';

/**
 * « Protégez votre compte » and the « Connexion renforcée » switch (issue
 * #2261, decisions D6, D8, D13, D14): nothing written before a right code,
 * the password and the app written together, the switch on and off, its
 * refusal while the role requires it, and the e-mails that say so.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class StrongAuthControllerTest extends TestCase
{
    private const PASSWORD = 'Synthetique-2026!';

    private \PDO $pdo;
    private AuthenticatorAppRepository $apps;
    private AuthenticatorAppService $service;
    private StrongAuthRepository $choices;
    private string $requiredRoles = '';
    /** @var list<AccountSecurityChange> */
    private array $alerted = [];
    private StrongAuthController $controller;
    private int $userId;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.31';

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $accounts = new UserAccountRepository($this->pdo, $encryption);
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $this->apps = new AuthenticatorAppRepository($this->pdo, $encryption);
        $this->service = new AuthenticatorAppService(
            $this->apps,
            new LoginThrottler($connection, $encryption),
            $encryption,
            '25 SV'
        );
        $this->choices = new StrongAuthRepository($this->pdo);
        $policy = new StrongAuthPolicy($this->choices, fn(): string => $this->requiredRoles);
        $alerts = $this->createStub(AccountSecurityAlertService::class);
        $alerts->method('report')->willReturnCallback(function (int $id, AccountSecurityChange $change): bool {
            $this->alerted[] = $change;
            return true;
        });
        $this->controller = new StrongAuthController(
            TestTwig::create(),
            $policy,
            $this->choices,
            $this->service,
            $accounts,
            $alerts
        );

        $this->userId = $accounts->create('noa@example.org')->id;
        AuthSession::login($this->userId, 'noa@example.org', 'chief');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_SERVER['REMOTE_ADDR']);
    }

    /** D13: where a key was already created from this browser, no step proposes another. */
    public function testTheKeyStepIsLeftOutWhereAKeyWasCreatedFromThisBrowser(): void
    {
        $_COOKIE[\Core\Security\PasskeyOfferCookie::NAME] = 'created';
        try {
            $html = $this->controller->wizard(self::get(), [])->getBody();
        } finally {
            unset($_COOKIE[\Core\Security\PasskeyOfferCookie::NAME]);
        }

        $this->assertStringNotContainsString('data-key-step', $html);
        $this->assertStringContainsString('data-setup-step="code"', $html);
    }

    public function testTheAssistantNeedsARecentSignIn(): void
    {
        $_SESSION['_auth']['authenticated_at'] = time() - 3600;

        $response = $this->controller->wizard(self::get(), []);

        $this->assertStringContainsString('reauth=1', (string) ($response->getHeaders()['Location'] ?? ''));
    }

    public function testTheAssistantShowsOnlyTheMissingPiecesAndIsNeverCached(): void
    {
        $response = $this->controller->wizard(self::get(), []);
        $html = $response->getBody();

        $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
        $this->assertStringContainsString('Protégez votre compte', $html);
        $this->assertStringContainsString('data-setup-step="password"', $html);
        $this->assertStringContainsString('data-setup-step="code"', $html);
        $this->assertStringContainsString('Créer une clé sur cet appareil', $html);
        $this->assertStringContainsString('Annuler', $html, 'Chosen from « Mon compte »: a way back there.');

        $this->givePassword();
        $html = $this->controller->wizard(self::get(), [])->getBody();
        $this->assertStringNotContainsString('data-setup-step="password"', $html, 'A password exists: no step for it.');
    }

    public function testNothingMissingLeadsBackToTheSwitch(): void
    {
        $this->givePassword();
        $this->giveApp();

        $response = $this->controller->wizard(self::get(), []);

        $this->assertSame('/account/security#account-strong-auth', $response->getHeaders()['Location']);
    }

    /** Imposed at sign-in: the role is named, and the way out is « Se déconnecter ». */
    public function testImposedTheAssistantSaysWhyAndOffersToSignOut(): void
    {
        $this->requiredRoles = 'chief';

        $html = $this->controller->wizard(self::get(), [])->getBody();

        $this->assertStringContainsString("L'unité demande une connexion renforcée aux animateurs", $html);
        $this->assertStringContainsString('Se déconnecter', $html);
        $this->assertStringNotContainsString('>Annuler<', $html);
    }

    /** A wrong code: neither the password nor the app is written. */
    public function testAWrongCodeWritesNothing(): void
    {
        $secret = $this->openAssistant();

        $response = $this->controller->complete($this->post(self::wrongCode($secret)), []);

        $this->assertSame(200, $response->getStatusCode());
        // Reopened on the password, typed again, not on a code step whose
        // form its empty, hidden fields would silently block.
        $this->assertStringContainsString('data-start-step="password"', $response->getBody());
        $this->assertStringContainsString('Saisissez de nouveau votre mot de passe', $response->getBody());
        $this->assertFalse($this->hasPassword());
        $this->assertFalse($this->service->isConfigured($this->userId));
        $this->assertFalse($this->isChosen());
        $this->assertSame([], $this->alerted);
    }

    /** With a password already there, a wrong code reopens on the code itself. */
    public function testAWrongCodeWithAPasswordAlreadyThereReopensOnTheCode(): void
    {
        $this->givePassword();
        $secret = $this->openAssistant();

        $response = $this->controller->complete($this->post(self::wrongCode($secret)), []);

        $this->assertStringContainsString('data-start-step="code"', $response->getBody());
        $this->assertFalse($this->service->isConfigured($this->userId));
    }

    /** A session closed during the POST undoes the app with the password: both, or neither. */
    public function testASessionClosedMeanwhileWritesNeitherTheAppNorThePassword(): void
    {
        $secret = $this->openAssistant();
        $this->pdo->prepare('UPDATE user_accounts SET sessions_valid_from = ? WHERE id = ?')
            ->execute([(new \DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s'), $this->userId]);

        $response = $this->controller->complete($this->post(Totp::codeAt($secret, Totp::periodAt(time()))), []);

        $this->assertSame('/login', $response->getHeaders()['Location']);
        $this->assertFalse($this->hasPassword());
        $this->assertFalse($this->service->isConfigured($this->userId));
        $this->assertSame([], $this->alerted);
    }

    /** A password the policy refuses stops before the code is even checked. */
    public function testAWeakPasswordWritesNothing(): void
    {
        $secret = $this->openAssistant();

        $response = $this->controller->complete($this->post(Totp::codeAt($secret, Totp::periodAt(time())), 'court'), []);

        $this->assertStringContainsString('data-start-step="password"', $response->getBody());
        $this->assertFalse($this->service->isConfigured($this->userId));
        $this->assertFalse($this->hasPassword());
    }

    public function testTwoDifferentPasswordsWriteNothing(): void
    {
        $secret = $this->openAssistant();

        $response = $this->controller->complete(
            $this->post(Totp::codeAt($secret, Totp::periodAt(time())), self::PASSWORD, 'Autre-Synthetique-1!'),
            []
        );

        $this->assertStringContainsString('Les deux mots de passe diffèrent.', $response->getBody());
        $this->assertFalse($this->service->isConfigured($this->userId));
    }

    /** A right code: the password and the app together, then « C'est fait ». */
    public function testARightCodeWritesThePasswordAndTheAppTogether(): void
    {
        $secret = $this->openAssistant();

        $response = $this->controller->complete($this->post(Totp::codeAt($secret, Totp::periodAt(time()))), []);

        $this->assertSame(StrongAuthGate::PATH . '?fait=self', $response->getHeaders()['Location']);
        $this->assertTrue($this->hasPassword());
        $this->assertTrue($this->service->isConfigured($this->userId));
        $this->assertTrue($this->isChosen());
        $this->assertNull(PendingAuthenticatorEnrolment::pendingFor($this->userId));
        $this->assertContains(AccountSecurityChange::PasswordSet, $this->alerted);
        $this->assertContains(AccountSecurityChange::StrongAuthEnabled, $this->alerted);

        $done = $this->controller->wizard(self::get('?fait=self', ['fait' => 'self']), [])->getBody();
        $this->assertStringContainsString("C'est fait !", $done);
        $this->assertStringContainsString('href="/account/security#account-strong-auth"', $done);
    }

    /**
     * Imposed: nothing is recorded as chosen — the role is the reason — and
     * « Continuer » goes where they were going, query included, even though
     * the assistant's recent sign-in remembered and spent its own return.
     */
    public function testImposedCompletingRecordsNoChoiceAndContinuesToThePageAsked(): void
    {
        $this->requiredRoles = 'chief';
        StrongAuthReturn::remember(new Request('GET', '/members', ['q' => 'Martin'], [], [], []));
        LoginReturn::remember(StrongAuthGate::PATH);
        LoginReturn::consume();
        $secret = $this->openAssistant();

        $response = $this->controller->complete($this->post(Totp::codeAt($secret, Totp::periodAt(time()))), []);

        $this->assertSame(StrongAuthGate::PATH . '?fait=required', $response->getHeaders()['Location']);
        $this->assertFalse($this->isChosen());
        $done = $this->controller->wizard(self::get('?fait=required', ['fait' => 'required']), [])->getBody();
        $this->assertStringContainsString('href="/members?q=Martin"', $done);
    }

    public function testTheSwitchTurnsItOnWhenNothingIsMissing(): void
    {
        $this->givePassword();
        $this->giveApp();

        $response = $this->controller->enable($this->post(null), []);

        $this->assertSame('/account/security#account-strong-auth', $response->getHeaders()['Location']);
        $this->assertTrue($this->isChosen());
        $this->assertSame([AccountSecurityChange::StrongAuthEnabled], $this->alerted);
        $this->assertStringContainsString('activée', (string) (FlashMessage::get()['message'] ?? ''));
    }

    public function testTheSwitchOpensTheAssistantWhenAPieceIsMissing(): void
    {
        $this->givePassword();

        $response = $this->controller->enable($this->post(null), []);

        $this->assertSame(StrongAuthGate::PATH, $response->getHeaders()['Location']);
        $this->assertFalse($this->isChosen());
    }

    public function testTheSwitchTurnsItOffAndKeepsEveryPiece(): void
    {
        $this->givePassword();
        $this->giveApp();
        $this->choices->choose($this->userId, new \DateTimeImmutable());

        $this->controller->disable($this->post(null), []);

        $this->assertFalse($this->isChosen());
        $this->assertTrue($this->hasPassword());
        $this->assertTrue($this->service->isConfigured($this->userId), 'D4: the app stays, its code still asked.');
        $this->assertSame([AccountSecurityChange::StrongAuthDisabled], $this->alerted);
    }

    /** D8: required by the role, it cannot be turned off — even by a hand-made POST. */
    public function testRequiredItCannotBeTurnedOff(): void
    {
        $this->requiredRoles = 'chief';
        $this->givePassword();
        $this->giveApp();

        $this->controller->disable($this->post(null), []);

        $this->assertSame([], $this->alerted);
        $this->assertStringContainsString(
            "Exigée par l'unité pour les animateurs.",
            (string) (FlashMessage::get()['message'] ?? '')
        );
    }

    /** D9: required by the role, a hand-made POST writes no choice that would outlive the role. */
    public function testRequiredTheSwitchRecordsNoChoice(): void
    {
        $this->requiredRoles = 'chief';
        $this->givePassword();
        $this->giveApp();

        $response = $this->controller->enable($this->post(null), []);

        $this->assertSame('/account/security#account-strong-auth', $response->getHeaders()['Location']);
        $this->assertFalse($this->isChosen());
        $this->assertSame([], $this->alerted);
    }

    /** AGENTS.md § Tests: every route is for a signed-in account, and a signed-out request goes to /login. */
    public function testEveryRouteIsForASignedInAccountOnly(): void
    {
        $routes = [
            'GET /account/strong-auth' => 'wizard',
            'POST /account/strong-auth' => 'complete',
            'POST /account/strong-auth/enable' => 'enable',
            'POST /account/strong-auth/disable' => 'disable',
        ];
        $floors = [];
        foreach (\authzCoreRoutes() as $route) {
            $floors[$route['method'] . ' ' . $route['path']] = $route['role_min'];
        }
        AuthSession::logout();
        $_SESSION = [];
        foreach ($routes as $route => $action) {
            $this->assertSame('identified', $floors[$route] ?? null, $route);
            [$method, $path] = explode(' ', $route);
            $response = $this->controller->$action(new RequestWithInput($method, $path, [], [], [], []), []);
            $this->assertSame(302, $response->getStatusCode(), $route);
            $this->assertSame('/login', $response->getHeaders()['Location'] ?? null, $route);
        }
        $this->assertFalse($this->isChosen());
    }

    public function testTheSwitchNeedsTheFormsToken(): void
    {
        $this->givePassword();
        $this->giveApp();

        $this->controller->enable(new RequestWithInput('POST', '/account/strong-auth/enable', [], [], [], []), []);

        $this->assertFalse($this->isChosen());
    }

    public function testTheSwitchNeedsARecentSignIn(): void
    {
        $this->givePassword();
        $this->giveApp();
        $this->choices->choose($this->userId, new \DateTimeImmutable());
        $_SESSION['_auth']['authenticated_at'] = time() - 3600;

        $response = $this->controller->disable($this->post(null), []);

        $this->assertStringContainsString('reauth=1', (string) ($response->getHeaders()['Location'] ?? ''));
        $this->assertTrue($this->isChosen());
    }

    /** @param array<string, string> $query */
    private static function get(string $suffix = '', array $query = []): Request
    {
        return new Request('GET', StrongAuthGate::PATH . $suffix, $query, [], [], []);
    }

    private function openAssistant(): string
    {
        $this->controller->wizard(self::get(), []);

        return (string) PendingAuthenticatorEnrolment::pendingFor($this->userId);
    }

    private function post(?string $code, string $password = self::PASSWORD, ?string $confirm = null): RequestWithInput
    {
        $body = [
            '_csrf_token' => CsrfGuard::generateToken(),
            'new_password' => $password,
            'confirm_password' => $confirm ?? $password,
        ];
        if ($code !== null) {
            $body['code'] = $code;
        }

        return new RequestWithInput('POST', StrongAuthGate::PATH, [], $body, [], []);
    }

    private function givePassword(): void
    {
        $this->pdo->prepare('UPDATE user_accounts SET password_hash = ? WHERE id = ?')
            ->execute([password_hash(self::PASSWORD, PASSWORD_DEFAULT), $this->userId]);
    }

    private function giveApp(): void
    {
        $this->apps->save($this->userId, random_bytes(Totp::SECRET_BYTES), Totp::periodAt(time()) - 10);
    }

    private function hasPassword(): bool
    {
        $stmt = $this->pdo->prepare('SELECT password_hash FROM user_accounts WHERE id = ?');
        $stmt->execute([$this->userId]);

        return is_string($stmt->fetchColumn());
    }

    private function isChosen(): bool
    {
        $stmt = $this->pdo->prepare('SELECT strong_auth_chosen_at FROM user_accounts WHERE id = ?');
        $stmt->execute([$this->userId]);

        return is_string($stmt->fetchColumn());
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
