<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Cookie\CookieHelper;
use Core\Http\Controller\PasskeyOfferController;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\LoginReturn;
use Core\Security\PasskeyOffer;
use PHPUnit\Framework\TestCase;
use Tests\RequestWithInput;
use Tests\TestTwig;

/**
 * The page « Connectez-vous d'un geste » (issue #2261, D15): shown once,
 * then on to where the sign-in was going, whatever the answer.
 */
final class PasskeyOfferControllerTest extends TestCase
{
    private PasskeyOfferController $controller;

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $_SESSION = [];
        AuthSession::login(7, 'camille@example.com', 'identified');
        $this->controller = new PasskeyOfferController(TestTwig::create());
        $this->written = [];
        CookieHelper::recordWith(function (string $name, string $value): void {
            $this->written[] = $name . '=' . $value;
        });
    }

    protected function tearDown(): void
    {
        CookieHelper::recordWith(null);
        $_SESSION = [];
    }

    public function testShownOnceWhenTheSignInArmedIt(): void
    {
        LoginReturn::remember('/r/abc123');
        PasskeyOffer::arm();

        $response = $this->controller->show(self::get(), []);
        $html = $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
        $this->assertStringContainsString("Connectez-vous d'un geste", $html);
        $this->assertStringContainsString('Créer une clé sur cet appareil', $html);
        $this->assertStringContainsString('value="later"', $html);
        $this->assertStringContainsString('Ne plus me demander sur cet appareil', $html);
        $this->assertStringContainsString('data-continue-to="/r/abc123"', $html);
        $this->assertStringContainsString('/assets/js/passkey-offer.js', $html);

        $again = $this->controller->show(self::get(), []);
        $this->assertSame(302, $again->getStatusCode(), 'Spent: a reload, or the second tab, goes on.');
        $this->assertSame('/r/abc123', $again->getHeaders()['Location']);
    }

    public function testNotArmedGoesStraightToThePageAsked(): void
    {
        LoginReturn::remember('/r/abc123');

        $response = $this->controller->show(self::get(), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/r/abc123', $response->getHeaders()['Location']);
    }

    public function testLaterIsRememberedAndGoesOn(): void
    {
        $this->spendOffer('/r/abc123');

        $response = $this->controller->answer($this->answer('later'), []);

        $this->assertSame('/r/abc123', $response->getHeaders()['Location']);
        $this->assertCount(1, $this->written);
        $this->assertMatchesRegularExpression('/^sm_passkey_offer=later:\d+$/', $this->written[0]);
    }

    public function testNeverIsRememberedAndGoesOn(): void
    {
        $this->spendOffer('/r/abc123');

        $response = $this->controller->answer($this->answer('never'), []);

        $this->assertSame('/r/abc123', $response->getHeaders()['Location']);
        $this->assertSame(['sm_passkey_offer=never'], $this->written);
    }

    public function testAnUnknownAnswerWritesNothing(): void
    {
        $this->spendOffer('/');

        $response = $this->controller->answer($this->answer('always'), []);

        $this->assertSame('/', $response->getHeaders()['Location']);
        $this->assertSame([], $this->written);
    }

    public function testAForgedAnswerIsRefused(): void
    {
        $this->spendOffer('/r/abc123');

        $request = new RequestWithInput('POST', PasskeyOffer::PATH, [], [
            'choice' => 'never',
            '_csrf_token' => 'forged',
        ], [], []);
        $response = $this->controller->answer($request, []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->written);
    }

    /** Where it goes on is the session's, never the request's. */
    public function testTheDestinationIsNeverTakenFromTheRequest(): void
    {
        $this->spendOffer('/r/abc123');

        $request = new RequestWithInput('POST', PasskeyOffer::PATH, ['return' => 'https://evil.example'], [
            'choice' => 'later',
            'continue_to' => 'https://evil.example',
            '_csrf_token' => CsrfGuard::generateToken(),
        ], [], []);
        $response = $this->controller->answer($request, []);

        $this->assertSame('/r/abc123', $response->getHeaders()['Location']);
    }

    /** A sign-in started at `/login?return=/connexion/cle-numerique` never goes on to the offer itself. */
    public function testTheOfferIsNeverItsOwnDestination(): void
    {
        LoginReturn::remember(PasskeyOffer::PATH . '?x=1');
        PasskeyOffer::arm();

        $html = $this->controller->show(self::get(), [])->getBody();
        $again = $this->controller->show(self::get(), []);

        $this->assertStringContainsString('data-continue-to="/"', $html);
        $this->assertSame('/', $again->getHeaders()['Location']);

        $_SESSION = [];
        AuthSession::login(7, 'camille@example.com', 'identified');
        LoginReturn::remember(PasskeyOffer::PATH);
        $this->assertSame('/', $this->controller->show(self::get(), [])->getHeaders()['Location'], 'not armed either');
    }

    /** Answered in one tab, the offer still sends another tab of the same sign-in on. */
    public function testAnAnsweredOfferStillSendsAnotherTabOn(): void
    {
        $this->spendOffer('/r/abc123');
        $this->controller->answer($this->answer('later'), []);

        $other = $this->controller->show(self::get(), []);

        $this->assertSame('/r/abc123', $other->getHeaders()['Location']);
    }

    private function spendOffer(string $target): void
    {
        LoginReturn::remember($target);
        PasskeyOffer::arm();
        $this->controller->show(self::get(), []);
    }

    private function answer(string $choice): RequestWithInput
    {
        return new RequestWithInput('POST', PasskeyOffer::PATH, [], [
            'choice' => $choice,
            '_csrf_token' => CsrfGuard::generateToken(),
        ], [], []);
    }

    private static function get(): RequestWithInput
    {
        return new RequestWithInput('GET', PasskeyOffer::PATH, [], [], [], []);
    }
}
