<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\AppConfig;
use Core\Http\Controller\AbstractController;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\Security\AuthSession;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;
use Twig\Environment;

// The file is a CLI entry point as well as a library of inventory
// helpers; the constant is what stops its command dispatcher from running
// under PHPUnit, exactly as Tests\Core\Http\RemoteBackupRbacTest does.
if (!defined('AUTHZ_SUPPORT_TEST')) {
    define('AUTHZ_SUPPORT_TEST', true);
}
require_once dirname(__DIR__, 4) . '/scripts/authz-support.php';

/**
 * The two routes of the « Bien démarrer dans votre unité » card (#1812)
 * sit at the identified floor in public/index.php itself, and the front
 * controller turns a public visitor away before any controller code runs.
 */
final class GettingStartedRbacTest extends TestCase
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

    /** @return array<string, array{string, string, string}> path declared, path requested, action */
    public static function routes(): array
    {
        return [
            'hide' => ['/getting-started/hide', '/getting-started/hide', 'hide'],
            'settle' => ['/getting-started/steps/{step}', '/getting-started/steps/calendar', 'settle'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testTheRouteIsDeclaredAtTheIdentifiedFloorInTheApplicationItself(
        string $declaredPath,
        string $path,
        string $action
    ): void {
        $declared = [];
        foreach (\authzCoreRoutes() as $route) {
            $declared[$route['method'] . ' ' . $route['path']] = $route['role_min'];
        }

        $key = 'POST ' . $declaredPath;
        $this->assertArrayHasKey($key, $declared, "{$key} is not registered in public/index.php at all");
        $this->assertSame('identified', $declared[$key], "{$key} is not behind the identified floor");
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testAnIdentifiedAccountIsAllowed(string $declaredPath, string $path, string $action): void
    {
        $this->startTestSession();
        AuthSession::login(1, 'parent@test.be', 'identified');

        $this->assertSame(200, $this->handle($declaredPath, $path, $action)->getStatusCode());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testAPublicVisitorIsRefused(string $declaredPath, string $path, string $action): void
    {
        $this->startTestSession();

        $response = $this->handle($declaredPath, $path, $action);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        $this->assertStringNotContainsString('reached', $response->getBody());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testASessionWhoseRoleIsPublicIsRefusedToo(string $declaredPath, string $path, string $action): void
    {
        $this->startTestSession();
        AuthSession::login(1, 'visiteur@test.be', 'identified');
        AuthSession::setRole('public');

        $response = $this->handle($declaredPath, $path, $action);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringNotContainsString('reached', $response->getBody());
    }

    private function handle(string $declaredPath, string $path, string $action): Response
    {
        $router = new Router();
        $router->addRoute('POST', $declaredPath, GettingStartedStubController::class, $action, 'identified');

        $frontController = new FrontController($router, $this->twig, $this->config);
        $frontController->registerController(
            GettingStartedStubController::class,
            new GettingStartedStubController($this->twig)
        );

        return $frontController->handle(new Request('POST', $path, [], [], [], []));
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

class GettingStartedStubController extends AbstractController
{
    /** @param array<string, string> $params */
    public function hide(Request $request, array $params): Response
    {
        return new Response('reached', 200);
    }

    /** @param array<string, string> $params */
    public function settle(Request $request, array $params): Response
    {
        return new Response('reached', 200);
    }
}
