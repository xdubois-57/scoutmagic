<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Database\Connection;
use Core\Http\Controller\AuthController;
use Core\Security\AuthService;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\LoginReturn;
use Core\Security\LoginThrottler;
use Core\Security\PasskeyOffer;
use Core\Security\PasskeyOfferCookie;
use Core\Security\PasswordAuthMethod;
use Core\Security\Role;
use Core\Security\StrongAuthPolicy;
use Core\Security\StrongAuthStatus;
use Core\Security\UserAccount;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\RequestWithInput;
use Tests\SessionGenerationFixture;
use Twig\Environment;

/**
 * « Connectez-vous d'un geste » (issue #2261, D15): which sign-ins lead
 * to the key's offer, and which go straight to the page asked for.
 */
#[Group('database')]
final class AuthControllerPasskeyOfferTest extends TestCase
{
    private const PASSWORD = 'CorrectPassword';

    private \PDO $pdo;
    private UserAccountRepository $accounts;
    private EncryptionService $encryption;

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
        $this->accounts = new UserAccountRepository($this->pdo, $this->encryption);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_COOKIE[PasskeyOfferCookie::NAME]);
    }

    public function testAPasswordSignInLeadsToTheOfferThenToThePageAsked(): void
    {
        LoginReturn::remember('/r/abc123');

        $data = $this->signInWithPassword($this->controller(), 'offer@example.com');

        $this->assertTrue($data['success']);
        $this->assertSame(PasskeyOffer::PATH, $data['redirect']);
        $this->assertTrue(PasskeyOffer::isArmed());
        $this->assertSame('/r/abc123', LoginReturn::target(), 'Kept for the offer page to go on to.');
    }

    public function testABrowserThatAnsweredIsNotAskedAgain(): void
    {
        $_COOKIE[PasskeyOfferCookie::NAME] = 'never';

        $data = $this->signInWithPassword($this->controller(), 'never@example.com');

        $this->assertSame('/', $data['redirect']);
        $this->assertFalse(PasskeyOffer::isArmed());
    }

    public function testLaterAsksAgainOnlyAfterThirtyDays(): void
    {
        $_COOKIE[PasskeyOfferCookie::NAME] = 'later:' . (time() - 29 * 86400);
        $this->assertSame('/', $this->signInWithPassword($this->controller(), 'later@example.com')['redirect']);

        $_SESSION = [];
        $_COOKIE[PasskeyOfferCookie::NAME] = 'later:' . (time() - 31 * 86400);
        $this->assertSame(
            PasskeyOffer::PATH,
            $this->signInWithPassword($this->controller(), 'later-again@example.com')['redirect']
        );
    }

    public function testWithoutPasskeysOnThisSiteThereIsNothingToOffer(): void
    {
        $data = $this->signInWithPassword($this->controller(withWebAuthn: false), 'nowebauthn@example.com');

        $this->assertSame('/', $data['redirect']);
    }

    /** D14: a session limited to « Protégez votre compte » gets the assistant, never this. */
    public function testALimitedSessionIsNeverOfferedAKey(): void
    {
        $controller = $this->controller(status: new StrongAuthStatus(false, Role::CHIEF, true, false));

        $data = $this->signInWithPassword($controller, 'limited@example.com');

        $this->assertTrue($data['success']);
        $this->assertNotSame(PasskeyOffer::PATH, $data['redirect']);
        $this->assertFalse(PasskeyOffer::isArmed());
    }

    /** D15: after the mandatory steps — an account without a name meets « Complétez votre profil » first. */
    public function testAnIncompleteProfileIsNotOfferedAKeyYet(): void
    {
        $data = $this->signInWithPassword($this->controller(profileOf: true), 'noname@example.com');

        $this->assertSame('/', $data['redirect']);
        $this->assertFalse(PasskeyOffer::isArmed());

        $_SESSION = [];
        $named = $this->accounts->create('named@example.com');
        $this->accounts->updateProfile($named->id, 'Camille', 'Renard');
        $this->accounts->updatePasswordHash($named->id, password_hash(self::PASSWORD, PASSWORD_DEFAULT));
        $this->assertSame(PasskeyOffer::PATH, $this->passwordRequest($this->controller(profileOf: true), 'named@example.com')['redirect']);
    }

    public function testASignInWithAKeyIsNeverOfferedAnother(): void
    {
        $account = $this->accounts->create('passkey@example.com');
        $controller = $this->controller(signsInByKey: $account);
        LoginReturn::remember('/r/abc123');

        $request = new RequestWithInput('POST', '/login/passkey/verify', [], [], [], [], (string) json_encode([
            'id' => 'x',
            'policy_acknowledged' => true,
        ]));
        $data = json_decode($controller->passkeyVerify($request, [])->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertSame('/r/abc123', $data['redirect']);
        $this->assertFalse(PasskeyOffer::isArmed());
    }

    /** A later sign-in in the same session never inherits an earlier one's offer. */
    public function testAnUnspentOfferIsForgottenByTheNextSignIn(): void
    {
        PasskeyOffer::arm();
        $account = $this->accounts->create('second@example.com');

        $request = new RequestWithInput('POST', '/login/passkey/verify', [], [], [], [], (string) json_encode([
            'id' => 'x',
            'policy_acknowledged' => true,
        ]));
        $this->controller(signsInByKey: $account)->passkeyVerify($request, []);

        $this->assertFalse(PasskeyOffer::isArmed());
    }

    /** The offer is optional: a lookup that fails leaves it out, never the sign-in already made. */
    public function testAFailedLookupLeavesTheOfferOutNotTheSignIn(): void
    {
        LoginReturn::remember('/r/abc123');

        $data = $this->signInWithPassword($this->controller(lookupFails: true), 'down@example.com');

        $this->assertTrue($data['success']);
        $this->assertSame('/r/abc123', $data['redirect']);
        $this->assertFalse(PasskeyOffer::isArmed());
    }

    /**
     * A magic link's polling window that answers after the link's own tab
     * has shown the offer goes on to the page the offer kept — unless a
     * newer page was asked since.
     */
    public function testALatePollGoesOnWhereTheOfferKept(): void
    {
        $afterSignIn = new \ReflectionMethod(AuthController::class, 'afterSignIn');
        $controller = $this->controller();
        PasskeyOffer::take('/r/abc123');

        $this->assertSame('/r/abc123', $afterSignIn->invoke($controller));

        LoginReturn::remember('/r/newer');
        $this->assertSame('/r/newer', $afterSignIn->invoke($controller));
    }

    private function controller(
        bool $withWebAuthn = true,
        ?StrongAuthStatus $status = null,
        ?UserAccount $signsInByKey = null,
        bool $profileOf = false,
        bool $lookupFails = false
    ): AuthController {
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturn('<html></html>');
        $authService = $this->createStub(AuthService::class);
        if ($profileOf) {
            // The real account, as created: no first name, no last name.
            $authService->method('getUserById')->willReturnCallback(fn(int $id): ?UserAccount => $this->accounts->findById($id));
        }
        $controller = new AuthController(
            $twig,
            $authService,
            SessionGenerationFixture::forPdo($this->pdo)
        );
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $controller->setPasswordAuth(
            new PasswordAuthMethod($this->accounts, $this->encryption, new LoginThrottler($connection))
        );
        if ($withWebAuthn) {
            $webAuthn = $this->createStub(WebAuthnService::class);
            if ($signsInByKey !== null) {
                $webAuthn->method('verifyAuthentication')->willReturn($signsInByKey);
            }
            $controller->setWebAuthnService($webAuthn);
        }
        if ($lookupFails) {
            $policy = $this->createStub(StrongAuthPolicy::class);
            $policy->method('statusOf')->willThrowException(new \RuntimeException('database down'));
            $controller->setStrongAuth($policy);
        }
        if ($status !== null) {
            $policy = $this->createStub(StrongAuthPolicy::class);
            $policy->method('statusOf')->willReturn($status);
            $controller->setStrongAuth($policy);
        }

        return $controller;
    }

    /** @return array<string, mixed> */
    private function signInWithPassword(AuthController $controller, string $email): array
    {
        $account = $this->accounts->create($email);
        $this->accounts->updatePasswordHash($account->id, password_hash(self::PASSWORD, PASSWORD_DEFAULT));

        return $this->passwordRequest($controller, $email);
    }

    /** @return array<string, mixed> */
    private function passwordRequest(AuthController $controller, string $email): array
    {
        $request = new RequestWithInput('POST', '/login/password', [], [], [], [], (string) json_encode([
            'email' => $email,
            'password' => self::PASSWORD,
            '_csrf_token' => CsrfGuard::generateToken(),
            'policy_acknowledged' => true,
        ]));
        $data = json_decode($controller->loginWithPassword($request, [])->getBody(), true);
        $this->assertIsArray($data);

        return $data;
    }
}
