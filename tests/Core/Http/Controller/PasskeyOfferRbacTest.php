<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\AppConfig;
use Core\Http\Controller\PasskeyOfferController;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\Security\AuthSession;
use Core\Security\PasskeyOffer;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;
use Twig\Environment;

if (!defined('AUTHZ_SUPPORT_TEST')) {
    define('AUTHZ_SUPPORT_TEST', true);
}
require_once dirname(__DIR__, 4) . '/scripts/authz-support.php';

/**
 * The role boundary of « Connectez-vous d'un geste » (issue #2261, D15):
 * `GET|POST /connexion/cle-numerique` are `identified`, allowed at that
 * floor and refused one level below. The offer is for the account the
 * session just signed in, so a visitor with none has nothing to be offered.
 * The guard is the Router's: the real controller behind a real Router.
 */
final class PasskeyOfferRbacTest extends TestCase
{
    private Environment $twig;
    private AppConfig $config;

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];

        $this->twig = TestTwig::create();
        $this->twig->addGlobal('site_name', 'Test');
        $this->twig->addGlobal('is_authenticated', false);
        $this->twig->addGlobal('current_user_email', null);
        $this->twig->addGlobal('current_user_role', 'public');
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('cookie_consent_given', true);

        $configFile = sys_get_temp_dir() . '/test_app_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $this->config = new AppConfig($configFile);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /** What public/index.php declares, read from the file rather than restated. */
    public function testBothRoutesAreDeclaredAtTheIdentifiedFloorInTheApplicationItself(): void
    {
        $declared = [];
        foreach (\authzCoreRoutes() as $route) {
            $declared[$route['method'] . ' ' . $route['path']] = $route['role_min'];
        }

        foreach (['GET', 'POST'] as $method) {
            $key = $method . ' ' . PasskeyOffer::PATH;
            $this->assertArrayHasKey($key, $declared, "{$key} is not registered in public/index.php at all");
            $this->assertSame('identified', $declared[$key], "{$key} is not behind the identified floor");
        }
    }

    public function testAnIdentifiedAccountIsShownTheOffer(): void
    {
        $this->startTestSession();
        AuthSession::login(1, 'parent@example.com', 'identified');
        PasskeyOffer::arm();

        $response = $this->handle('GET');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString("Connectez-vous d'un geste", $response->getBody());
    }

    public function testAPublicVisitorIsSentToTheLoginForm(): void
    {
        $this->startTestSession();
        PasskeyOffer::arm();

        foreach (['GET', 'POST'] as $method) {
            $response = $this->handle($method);
            $this->assertSame(302, $response->getStatusCode(), $method);
            $this->assertStringStartsWith('/login', $response->getHeaders()['Location'] ?? '', $method);
            $this->assertStringNotContainsString("Connectez-vous d'un geste", $response->getBody());
        }
    }

    public function testASessionWhoseRoleIsPublicIsRefused(): void
    {
        $this->startTestSession();
        AuthSession::login(1, 'visiteur@example.com', 'identified');
        AuthSession::setRole('public');
        PasskeyOffer::arm();

        foreach (['GET', 'POST'] as $method) {
            $response = $this->handle($method);
            $this->assertSame(403, $response->getStatusCode(), $method);
            $this->assertStringNotContainsString("Connectez-vous d'un geste", $response->getBody());
        }
    }

    private function handle(string $method): Response
    {
        $router = new Router();
        $router->addRoute('GET', '/connexion/cle-numerique', PasskeyOfferController::class, 'show', 'identified');
        $router->addRoute('POST', '/connexion/cle-numerique', PasskeyOfferController::class, 'answer', 'identified');

        $frontController = new FrontController($router, $this->twig, $this->config);
        $frontController->registerController(PasskeyOfferController::class, new PasskeyOfferController($this->twig));

        return $frontController->handle(new Request($method, PasskeyOffer::PATH, [], [], [], []));
    }

    private function startTestSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
    }
}
