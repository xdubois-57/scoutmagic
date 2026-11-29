<?php

declare(strict_types=1);

namespace Tests\Core\Member\Controller;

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

/**
 * RBAC boundary for /admin/members (Espace chefs d'U): requires `admin`
 * (Chef d'Unité). Allowed at admin, denied (403) one level below (chief),
 * redirect (302 /login) when unauthenticated.
 */
class MemberSearchRbacTest extends TestCase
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

    private function buildFrontController(): FrontController
    {
        $router = new Router();
        $router->addRoute('GET', '/admin/members', MembersStubController::class, 'index', 'admin');
        // Same floor as the page itself — public/index.php declares both
        // with role_min 'admin'.
        $router->addRoute('GET', '/admin/members/export', MembersStubController::class, 'index', 'admin');
        $router->addRoute('GET', '/admin/members/{id}', MembersStubController::class, 'index', 'admin');
        // Notes internes: the page's own floor. The consequence is
        // deliberate — only the Staff d'Unité and the superadmin reach
        // them, and a chef de section sees nothing.
        $router->addRoute('POST', '/admin/members/{id}/notes', MembersStubController::class, 'index', 'admin');
        $router->addRoute('POST', '/admin/members/{id}/notes/{note_id}', MembersStubController::class, 'index', 'admin');
        $router->addRoute('POST', '/admin/members/{id}/notes/{note_id}/delete', MembersStubController::class, 'index', 'admin');
        // The contact card of one member (Core\Contact): same floor as the
        // page that offers the button, because it is the same data.
        $router->addRoute('GET', '/admin/members/{id}/contact-vcard', MembersStubController::class, 'index', 'admin');
        $router->addRoute('GET', '/admin/members/{id}/contact-qr', MembersStubController::class, 'index', 'admin');
        $fc = new FrontController($router, $this->twig, $this->config);
        $fc->registerController(MembersStubController::class, new MembersStubController($this->twig));

        return $fc;
    }

    private function startTestSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
    }

    public function testAdminAllowed(): void
    {
        $this->startTestSession();
        AuthSession::login(1, 'a@test.com', 'admin');
        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/members', [], [], [], []));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSuperAdminAllowed(): void
    {
        $this->startTestSession();
        AuthSession::login(1, 'a@test.com', 'superadmin');
        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/members', [], [], [], []));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testChiefDenied(): void
    {
        $this->startTestSession();
        AuthSession::login(1, 'c@test.com', 'chief');
        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/members', [], [], [], []));
        $this->assertSame(403, $response->getStatusCode());
    }

    public function testExportAllowedForAdminAndDeniedOneLevelBelow(): void
    {
        $this->startTestSession();
        AuthSession::login(1, 'a@test.com', 'admin');
        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/members/export', [], [], [], []));
        $this->assertSame(200, $response->getStatusCode());

        AuthSession::login(1, 'c@test.com', 'chief');
        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/members/export', [], [], [], []));
        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * The member's own page carries every Desk field the detail card did,
     * so it takes the same floor as the search it came from — never a rung
     * below, and never widened by having become its own route.
     */
    public function testMemberPageAllowedForAdminAndDeniedOneLevelBelow(): void
    {
        $this->startTestSession();
        AuthSession::login(1, 'a@test.com', 'admin');
        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/members/42', [], [], [], []));
        $this->assertSame(200, $response->getStatusCode());

        AuthSession::login(1, 'c@test.com', 'chief');
        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/members/42', [], [], [], []));
        $this->assertSame(403, $response->getStatusCode());

        // The suspended-address mention (issue #1497) is part of this page
        // and of no other route, so this floor is the whole of its access
        // rule — a parent's account is refused like a chef de section's.
        // The real controller behind the real guard is pinned in
        // MemberSearchControllerTest::testTheMentionIsBehindExactlyThePagesOwnFloor().
        AuthSession::login(1, 'i@test.com', 'identified');
        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/members/42', [], [], [], []));
        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * @dataProvider noteRoutes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('noteRoutes')]
    public function testNoteRoutesAllowAdminAndRefuseOneLevelBelow(string $path): void
    {
        $this->startTestSession();

        AuthSession::login(1, 'a@test.com', 'admin');
        $this->assertSame(200, $this->buildFrontController()->handle(new Request('POST', $path, [], [], [], []))->getStatusCode());

        // A chef de section is exactly who these notes are kept from —
        // the RbacGuard is the whole guarantee, and it is enough because
        // there is no per-section compartmenting to apply here.
        AuthSession::login(1, 'c@test.com', 'chief');
        $this->assertSame(403, $this->buildFrontController()->handle(new Request('POST', $path, [], [], [], []))->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function noteRoutes(): array
    {
        return [
            'add' => ['/admin/members/42/notes'],
            'update' => ['/admin/members/42/notes/7'],
            'delete' => ['/admin/members/42/notes/7/delete'],
        ];
    }

    /**
     * « Ajouter à mes contacts » hands over a member's name, telephone
     * numbers, e-mail addresses and postal addresses in one file. Its two
     * routes therefore take the floor of the page that offers them and
     * never a rung below — the button exists on no other screen, and a
     * route a level lower would be the trombinoscope leak the chantier
     * explicitly refused, reached by URL instead of by button.
     *
     * @dataProvider contactCardRoutes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('contactCardRoutes')]
    public function testContactCardRoutesAllowAdminAndRefuseOneLevelBelow(string $path): void
    {
        $this->startTestSession();

        AuthSession::login(1, 'a@test.com', 'admin');
        $this->assertSame(200, $this->buildFrontController()->handle(new Request('GET', $path, [], [], [], []))->getStatusCode());

        AuthSession::login(1, 's@test.com', 'superadmin');
        $this->assertSame(200, $this->buildFrontController()->handle(new Request('GET', $path, [], [], [], []))->getStatusCode());

        AuthSession::login(1, 'c@test.com', 'chief');
        $this->assertSame(403, $this->buildFrontController()->handle(new Request('GET', $path, [], [], [], []))->getStatusCode());

        AuthSession::login(1, 'i@test.com', 'identified');
        $this->assertSame(403, $this->buildFrontController()->handle(new Request('GET', $path, [], [], [], []))->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function contactCardRoutes(): array
    {
        return [
            'vcard' => ['/admin/members/42/contact-vcard'],
            'qr' => ['/admin/members/42/contact-qr'],
        ];
    }

    public function testIdentifiedDenied(): void
    {
        $this->startTestSession();
        AuthSession::login(1, 'i@test.com', 'identified');
        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/members', [], [], [], []));
        $this->assertSame(403, $response->getStatusCode());
    }

    public function testUnauthenticatedRedirectsToLogin(): void
    {
        $this->startTestSession();
        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/members', [], [], [], []));
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location']);
    }
}

class MembersStubController extends AbstractController
{
    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        return new Response('ok', 200);
    }
}
