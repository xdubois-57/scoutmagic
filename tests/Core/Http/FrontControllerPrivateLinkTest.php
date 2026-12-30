<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Config\AppConfig;
use Core\Http\Controller\AbstractController;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;
use Twig\Environment;

/**
 * A private link is never indexed (#2191, D9): Core\Http\FrontController
 * adds the header to whatever the action returns, and the base layout's
 * `<meta name="robots">` — without changing who may open the page.
 */
final class FrontControllerPrivateLinkTest extends TestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->twig = TestTwig::create();
    }

    private function handle(string $routePath, string $requestPath, string $action = 'plain'): Response
    {
        $router = new Router();
        $router->addRoute('GET', $routePath, PrivateLinkStubController::class, $action, 'public');
        $configFile = sys_get_temp_dir() . '/test_app_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $front = new FrontController($router, $this->twig, new AppConfig($configFile));
        $front->registerController(PrivateLinkStubController::class, new PrivateLinkStubController($this->twig));
        $response = $front->handle(new Request('GET', $requestPath, [], [], [], []));
        unlink($configFile);

        return $response;
    }

    public function testAPrivateLinkIsAnsweredWithNoindexWhateverItsFormat(): void
    {
        $response = $this->handle('/calendar/feed/{token}.ics', '/calendar/feed/abc123.ics');

        $this->assertSame(200, $response->getStatusCode(), 'access is unchanged');
        $this->assertSame('noindex', $response->getHeaders()['X-Robots-Tag'] ?? null);
        $this->assertTrue($this->twig->getGlobals()['robots_noindex']);
    }

    public function testALinkWhoseSecretIsInTheQueryIsOneToo(): void
    {
        $response = $this->handle('/mass-mail/unsubscribe/{id}', '/mass-mail/unsubscribe/12');

        $this->assertSame('noindex', $response->getHeaders()['X-Robots-Tag'] ?? null);
    }

    public function testAPublicPageIsLeftAlone(): void
    {
        $response = $this->handle('/locations/{slug}', '/locations/chalet-des-bois');

        $this->assertArrayNotHasKey('X-Robots-Tag', $response->getHeaders());
        $this->assertFalse($this->twig->getGlobals()['robots_noindex']);
    }

    public function testTheControllersOwnDirectiveIsKept(): void
    {
        $response = $this->handle('/finance/qr/{id}/{token}', '/finance/qr/3/abc', 'strict');

        $this->assertSame('noindex, nofollow', $response->getHeaders()['X-Robots-Tag']);
    }

    public function testAnotherDirectiveOfTheControllerGetsNoindexAdded(): void
    {
        $response = $this->handle('/finance/qr/{id}/{token}', '/finance/qr/3/abc', 'unrelated');

        $this->assertSame('noindex, max-image-preview:large', $response->getHeaders()['X-Robots-Tag']);
    }

    public function testTheLayoutCarriesTheMetaTag(): void
    {
        $this->twig->addGlobal('robots_noindex', true);
        $html = $this->twig->createTemplate('{% extends "base.html.twig" %}')->render([]);

        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
    }
}

final class PrivateLinkStubController extends AbstractController
{
    /** @param array<string, string> $params */
    public function plain(Request $request, array $params): Response
    {
        return new Response('ok', 200);
    }

    /** @param array<string, string> $params */
    public function strict(Request $request, array $params): Response
    {
        return (new Response('ok', 200))->setHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @param array<string, string> $params */
    public function unrelated(Request $request, array $params): Response
    {
        return (new Response('ok', 200))->setHeader('X-Robots-Tag', 'max-image-preview:large');
    }
}
