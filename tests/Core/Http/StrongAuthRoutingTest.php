<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Config\AppConfig;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
use Core\Security\AuthSession;
use Core\Security\ProfileCompletionGate;
use Core\Security\Role;
use Core\Security\StrongAuthGate;
use Core\Security\StrongAuthReturn;
use Core\Security\StrongAuthStatus;
use PHPUnit\Framework\TestCase;
use Twig\Environment;

/**
 * The limited session of the connexion renforcée, through the real
 * FrontController (issue #2261, decision D14): every non-public route of
 * an account the unit requires it of, while a piece is missing, leads to
 * « Protégez votre compte » — the page asked for kept for afterwards.
 */
final class StrongAuthRoutingTest extends TestCase
{
    private Environment $twig;
    private AppConfig $config;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $_SESSION = [];
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturn('<html></html>');
        $this->twig = $twig;
        $configFile = sys_get_temp_dir() . '/test_app_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $this->config = new AppConfig($configFile);
        unlink($configFile);
        AuthSession::login(4, 'eden@example.org', 'chief');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $query
     */
    private function handle(
        StrongAuthStatus $status,
        string $path,
        string $roleMin = 'chief',
        array $server = [],
        array $query = [],
        bool $profileIncomplete = false,
        string $method = 'GET'
    ): \Core\Http\Response {
        $router = new Router();
        $router->addRoute($method, $path, StrongAuthStubController::class, 'index', $roleMin);
        $frontController = new FrontController(
            $router,
            $this->twig,
            $this->config,
            null,
            null,
            null,
            null,
            new ProfileCompletionGate($profileIncomplete),
            null,
            StrongAuthGate::forStatus($status)
        );
        $frontController->registerController(
            StrongAuthStubController::class,
            new StrongAuthStubController($this->twig)
        );

        return $frontController->handle(new Request($method, $path, $query, [], [], $server));
    }

    public function testAnIncompleteAccountIsSentToTheAssistantAndThePageIsKept(): void
    {
        $response = $this->handle(new StrongAuthStatus(false, Role::CHIEF, true, false), '/members');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(StrongAuthGate::PATH, $response->getHeaders()['Location']);
        $this->assertSame('/members', StrongAuthReturn::consume());
    }

    /** A fetch() of the page or of the service worker never replaces the page the reader asked for. */
    public function testOnlyANavigationIsKeptForAfterwards(): void
    {
        $status = new StrongAuthStatus(false, Role::CHIEF, true, false);
        $this->handle($status, '/members');
        $this->handle($status, '/calendar', 'identified', ['HTTP_SEC_FETCH_DEST' => 'empty']);
        $this->handle($status, '/api/notifications', 'identified');

        $this->assertSame('/members', StrongAuthReturn::consume());
    }

    public function testACompleteAccountGoesThrough(): void
    {
        $response = $this->handle(new StrongAuthStatus(false, Role::CHIEF, true, true), '/members');

        $this->assertSame('stub-ok', $response->getBody());
    }

    public function testTheQueryOfThePageAskedIsKeptToo(): void
    {
        $status = new StrongAuthStatus(false, Role::CHIEF, true, false);
        $this->handle($status, '/admin/members', 'chief', [], ['q' => 'Martin', 'annees' => '1']);

        $this->assertSame('/admin/members?q=Martin&annees=1', StrongAuthReturn::consume());
    }

    /** A public route may answer with what the session's role may see: `/files/{file}` does. */
    public function testAPublicRouteThatMayReadTheSessionIsRefusedToALimitedSession(): void
    {
        $response = $this->handle(new StrongAuthStatus(false, Role::CHIEF, false, false), '/files/12', 'public');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(StrongAuthGate::PATH, $response->getHeaders()['Location']);
    }

    public function testTheSignInPageIsServedToALimitedSession(): void
    {
        $response = $this->handle(new StrongAuthStatus(false, Role::CHIEF, false, false), '/login', 'public');

        $this->assertSame('stub-ok', $response->getBody());
    }

    /** Both gates at once: the name first, its GET and its POST, then the assistant — never one to the other. */
    public function testAnIncompleteProfileIsCompletedBeforeTheAssistant(): void
    {
        $status = new StrongAuthStatus(false, Role::CHIEF, false, false);
        $path = ProfileCompletionGate::PATH;

        $this->assertSame('stub-ok', $this->handle($status, $path, 'identified', [], [], true)->getBody());
        $this->assertSame('stub-ok', $this->handle($status, $path, 'identified', [], [], true, 'POST')->getBody());
        $toProfile = $this->handle($status, StrongAuthGate::PATH, 'identified', [], [], true);
        $this->assertSame($path, $toProfile->getHeaders()['Location']);
        $this->assertSame('stub-ok', $this->handle($status, StrongAuthGate::PATH, 'identified')->getBody());
    }

    public function testTheAssistantItselfIsServedToALimitedSession(): void
    {
        $status = new StrongAuthStatus(false, Role::CHIEF, false, false);
        $response = $this->handle($status, StrongAuthGate::PATH, 'identified');

        $this->assertSame('stub-ok', $response->getBody());
    }
}

class StrongAuthStubController extends \Core\Http\Controller\AbstractController
{
    /** @param array<string, string> $params */
    public function index(Request $request, array $params): \Core\Http\Response
    {
        return new \Core\Http\Response('stub-ok', 200);
    }
}
