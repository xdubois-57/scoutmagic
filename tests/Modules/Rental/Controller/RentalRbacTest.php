<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Controller;

use Core\Config\AppConfig;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\View\TwigFactory;
use Modules\Rental\Controller\RentalConfigController;
use Modules\Rental\Controller\RentalManagementController;
use Modules\Rental\Controller\RentalPublicController;
use Modules\Rental\Repository\RentalAssetManagerRepository;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Service\RentalAssetService;
use Modules\Rental\Service\RentalAuthorizationService;
use Core\View\MonthGrid\DayStateGridBuilder;
use Modules\Rental\Availability\AvailabilityCalculator;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalConstraintsRepository;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Service\RentalManagerService;
use Modules\Rental\Service\RentalPricingService;
use Modules\Rental\Service\RentalSlugGenerator;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;
use Twig\Environment;
use Core\Member\Repository\MemberProfileRepository;

/**
 * The route-level RBAC boundary, dispatched through the real Router and
 * FrontController so the guard under test is the one production uses.
 *
 * Two distinct boundaries live here, and they fail in opposite directions:
 *
 * - `/admin/locations*` is `admin`. One level below (`chief`) must be
 *   refused, or asset configuration leaks to every chief.
 * - `/mes-locations` is `identified` — deliberately as low as a logged-in
 *   visitor gets, because a manager need not be a chief. The route guard
 *   therefore grants nearly everything, and
 *   Service\RentalAuthorizationService is the real protection: an
 *   identified visitor who manages nothing must still be refused.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RentalRbacTest extends TestCase
{
    private \PDO $pdo;
    private Environment $twig;
    private RentalConfigController $configController;
    private RentalManagementController $managementController;
    private RentalPublicController $publicController;
    private RentalAssetRepository $assetRepository;
    private RentalAssetManagerRepository $managerRepository;
    private EncryptionService $encryption;
    private RentalAuthorizationService $authorizationService;
    private \Core\ScoutYear\ScoutYearResolver $scoutYearResolver;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->encryption = $encryption;

        $settingService = new SettingService(new SettingRepository($this->pdo));
        $settingService->register(
            'asset_type_suggestions',
            'Local, Terrain',
            'text',
            'Types',
            'Types proposés.',
            'rental'
        );

        $scoutYearService = new ScoutYearService($this->pdo);
        // The controllers resolve the year through getCurrentYear(), which
        // derives its label from today's date — hardcoding a label here
        // would put the test's member_years rows in a DIFFERENT year from
        // the one the code under test looks in, and every manager would
        // silently resolve to nobody.
        $this->scoutYearId = $scoutYearService->getCurrentYear()['id'];
        // Authorization questions go through ScoutYearResolver — the year
        // the CALLER is served, preview excluded. With no public year
        // configured it falls back to the date-computed year above.
        $scoutYearResolver = new \Core\ScoutYear\ScoutYearResolver(
            $scoutYearService,
            $settingService,
            new MemberYearRepository($this->pdo)
        );

        $this->assetRepository = new RentalAssetRepository($this->pdo, $encryption);
        $this->managerRepository = new RentalAssetManagerRepository($this->pdo);

        $memberService = new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository(Connection::withPdo($this->pdo), $encryption)
);
        $journalService = new JournalService(new JournalRepository($this->pdo));

        $authorizationService = new RentalAuthorizationService(
            $memberService,
            $this->assetRepository,
            $this->managerRepository
        );
        $this->authorizationService = $authorizationService;
        $this->scoutYearResolver = $scoutYearResolver;
        $assetService = new RentalAssetService(
            $this->assetRepository,
            new RentalSlugGenerator($this->assetRepository),
            $journalService
        );
        $managerService = new RentalManagerService(
            $this->managerRepository,
            $memberService,
            $journalService,
            $settingService
        );
        $availabilityService = $this->availabilityServiceFor();
        $pricingService = new RentalPricingService(
            new RentalPricingRepository($this->pdo),
            new RentalPricingEngine(),
            $journalService
        );

        $this->twig = TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['rental' => dirname(__DIR__, 4) . '/modules/rental/views', 'inbound_mail' => dirname(__DIR__, 4) . '/modules/inbound_mail/views']
        );
        $this->twig->addGlobal('site_name', 'Unité Test');
        $this->twig->addGlobal('is_authenticated', true);
        $this->twig->addGlobal('current_user_role', 'admin');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('cookie_consent_given', true);
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('current_path', '/admin/locations');
        $this->twig->addGlobal('csp_nonce', 'test-nonce');
        // What production hands editable(): without it the public page
        // prints every block's default, whatever was written (issue #1891).
        $this->twig->addGlobal(
            '_editable_content_service',
            new \Core\View\EditableContentService(new \Core\View\EditableContentRepository($this->pdo))
        );

        $this->configController = new RentalConfigController(
            $this->twig,
            $this->assetRepository,
            $assetService,
            $managerService,
            $scoutYearService,
            $settingService
        );
        $bookingRepository = new \Modules\Rental\Repository\RentalBookingRepository($this->pdo, $encryption);
        $bookingAudit = RentalTestHelper::bookingAudit($this->pdo, $this->encryption);
        $commentRepository = new \Modules\Rental\Repository\RentalBookingCommentRepository($this->pdo, $encryption);
        $modificationRepository = new \Modules\Rental\Repository\RentalModificationRepository($this->pdo);
        $blockRepository = new \Modules\Rental\Repository\RentalBlockRepository($this->pdo);

        $this->managementController = new RentalManagementController(
            $this->twig,
            $authorizationService,
            $scoutYearResolver,
            $this->assetRepository,
            $bookingRepository,
            new \Core\Audit\AuditService(new \Core\Audit\AuditRepository($this->pdo, $encryption)),
            $commentRepository,
            // The modifications (#927): their pages and actions are behind
            // the same authorisation as every other one of the file.
            new \Modules\Rental\Service\RentalModificationService(
                $bookingRepository,
                $modificationRepository,
                new \Modules\Rental\Repository\RentalDocumentRepository($this->pdo),
                new \Modules\Rental\Service\RentalOccupancyGuard(
                    $bookingRepository,
                    $availabilityService,
                    $pricingService
                ),
                $availabilityService,
                $pricingService,
                $bookingAudit,
                $journalService
            ),
            new \Modules\Rental\Service\RentalOperationsService(
                $bookingRepository,
                $bookingAudit,
                $commentRepository,
                $modificationRepository,
                $availabilityService,
                $pricingService,
                $journalService
            ),
            new \Modules\Rental\Service\RentalBlockService($blockRepository, $journalService),
            $availabilityService,
            $pricingService,
            $memberService,
            new DayStateGridBuilder(),
            new \Core\View\EditableContentService(new \Core\View\EditableContentRepository($this->pdo))
        );
        $this->publicController = new RentalPublicController(
            $this->twig,
            $this->assetRepository,
            $authorizationService,
            $scoutYearResolver,
            $availabilityService,
            $pricingService,
            new DayStateGridBuilder(),
            new \Modules\Rental\Service\RentalConditionsService(
                new \Modules\Rental\Repository\RentalConditionsVersionRepository($this->pdo),
                new \Core\View\EditableContentService(new \Core\View\EditableContentRepository($this->pdo))
            )
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    private function createAsset(string $name, string $slug, bool $isPublic = true): int
    {
        return $this->assetRepository->create('Local', $name, $slug, null, 1, null, null, null, $isPublic);
    }

    private function pricingServiceFor(): RentalPricingService
    {
        return new RentalPricingService(
            new RentalPricingRepository($this->pdo),
            new RentalPricingEngine(),
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function availabilityServiceFor(): RentalAvailabilityService
    {
        return new RentalAvailabilityService(
            new AvailabilityCalculator(),
            new RentalConstraintsRepository($this->pdo),
            // No occupancy providers: bookings and manual blocks arrive in
            // later iterations, so every asset reads as entirely free here.
            []
        );
    }

    /**
     * @param array<string, string> $params
     */
    /**
     * @param array<string, string> $query
     */
    private function dispatch(
        string $routePath,
        string $requestPath,
        string $controllerClass,
        string $action,
        string $roleMin,
        array $query = []
    ): Response {
        $router = new Router();
        $router->addRoute('GET', $routePath, $controllerClass, $action, $roleMin);

        $configFile = sys_get_temp_dir() . '/test_rental_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $frontController = new FrontController($router, $this->twig, new AppConfig($configFile));
        $frontController->registerController($controllerClass, $this->controllerFor($controllerClass));

        $response = $frontController->handle(new Request('GET', $requestPath, $query, [], [], []));
        @unlink($configFile);

        return $response;
    }

    /**
     * A POST through the real Router and FrontController, with a valid CSRF
     * token in the body — the transport these endpoints actually require
     * (`validateRequest()` reads $_POST first).
     *
     * @param array<string, string> $body
     */
    private function dispatchPost(
        string $routePath,
        string $requestPath,
        string $controllerClass,
        string $action,
        string $roleMin,
        array $body = []
    ): Response {
        $router = new Router();
        $router->addRoute('POST', $routePath, $controllerClass, $action, $roleMin);

        $configFile = sys_get_temp_dir() . '/test_rental_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $frontController = new FrontController($router, $this->twig, new AppConfig($configFile));
        $frontController->registerController($controllerClass, $this->controllerFor($controllerClass));

        $body['_csrf_token'] = \Core\Security\CsrfGuard::generateToken();
        $_POST = $body;

        $response = $frontController->handle(new Request('POST', $requestPath, [], $body, [], []));

        $_POST = [];
        @unlink($configFile);

        return $response;
    }

    /**
     * GET the asset's own settings page.
     *
     * @param array<string, string> $query
     */
    private function dispatchSettings(string $slug, array $query = []): Response
    {
        return $this->dispatch(
            '/mes-locations/{slug}/reglages',
            '/mes-locations/' . $slug . '/reglages',
            RentalManagementController::class,
            'settings',
            'identified',
            $query
        );
    }

    private function dispatchConditionsPage(string $slug): Response
    {
        return $this->dispatch(
            '/mes-locations/{slug}/gabarits/{document}',
            '/mes-locations/' . $slug . '/gabarits/conditions',
            RentalManagementController::class,
            'templateDocument',
            'identified'
        );
    }

    /** @param array<string, mixed> $body */
    private function dispatchConditionsWrite(string $slug, array $body): Response
    {
        return $this->dispatchPost(
            '/mes-locations/{slug}/gabarits/conditions',
            '/mes-locations/' . $slug . '/gabarits/conditions',
            \Modules\Rental\Controller\RentalPricingController::class,
            'saveConditions',
            'identified',
            $body
        );
    }

    /** POST one of the settings page's write actions. */
    /** @param array<string, mixed> $body */
    private function dispatchSettingsWrite(string $slug, string $suffix, string $action, array $body = []): Response
    {
        return $this->dispatchPost(
            '/mes-locations/{slug}/reglages/' . $suffix,
            '/mes-locations/' . $slug . '/reglages/' . $suffix,
            \Modules\Rental\Controller\RentalPricingController::class,
            $action,
            'identified',
            $body
        );
    }

    /**
     * Log in as a member who manages $slug and nothing else — the ordinary
     * case this whole module exists for: somebody who is not a chief.
     */
    private function loginAsManagerOf(string $slug): void
    {
        $asset = $this->assetRepository->findBySlug($slug);
        self::assertNotNull($asset, 'No asset with slug ' . $slug);

        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-MGR-' . $asset->id);
        RentalTestHelper::insertMemberYear(
            $this->pdo,
            $this->encryption,
            $memberId,
            $this->scoutYearId,
            'manager-' . $slug . '@test.be'
        );
        $this->managerRepository->grant($asset->id, $memberId, false);

        AuthSession::login(1, 'manager-' . $slug . '@test.be', 'identified');
    }

    private function controllerFor(string $controllerClass): object
    {
        return match ($controllerClass) {
            RentalConfigController::class => $this->configController,
            RentalManagementController::class => $this->managementController,
            \Modules\Rental\Controller\RentalPricingController::class =>
                new \Modules\Rental\Controller\RentalPricingController(
                    $this->twig,
                    $this->pricingServiceFor(),
                    $this->availabilityServiceFor(),
                    $this->authorizationService,
                    $this->assetRepository,
                    $this->scoutYearResolver,
                    new \Modules\Rental\Service\RentalConditionsService(
                        new \Modules\Rental\Repository\RentalConditionsVersionRepository($this->pdo),
                        new \Core\View\EditableContentService(new \Core\View\EditableContentRepository($this->pdo))
                    ),
                    null,
                    new \Modules\Rental\Repository\RentalAssetReminderRepository($this->pdo)
                ),
            default => $this->publicController,
        };
    }

    private function dispatchConfig(): Response
    {
        return $this->dispatch('/admin/locations', '/admin/locations', RentalConfigController::class, 'index', 'admin');
    }

    private function dispatchMyRentals(): Response
    {
        return $this->dispatch('/mes-locations', '/mes-locations', RentalManagementController::class, 'myRentals', 'identified');
    }

    private function dispatchPublicAsset(string $slug): Response
    {
        return $this->dispatch('/locations/{slug}', '/locations/' . $slug, RentalPublicController::class, 'show', 'public');
    }

    private function dispatchConditions(string $slug, ?string $version = null): Response
    {
        return $version === null
            ? $this->dispatch(
                '/locations/{slug}/conditions',
                '/locations/' . $slug . '/conditions',
                RentalPublicController::class,
                'conditions',
                'public'
            )
            : $this->dispatch(
                '/locations/{slug}/conditions/{version}',
                '/locations/' . $slug . '/conditions/' . $version,
                RentalPublicController::class,
                'conditionsVersion',
                'public'
            );
    }

    private function conditionsService(): \Modules\Rental\Service\RentalConditionsService
    {
        return new \Modules\Rental\Service\RentalConditionsService(
            new \Modules\Rental\Repository\RentalConditionsVersionRepository($this->pdo),
            new \Core\View\EditableContentService(new \Core\View\EditableContentRepository($this->pdo))
        );
    }

    private function dispatchAssetFragment(string $slug): Response
    {
        return $this->dispatch(
            '/locations/{slug}/apercu',
            '/locations/' . $slug . '/apercu',
            RentalPublicController::class,
            'fragment',
            'public'
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function trackingPages(): array
    {
        return [
            'tableau de bord' => ['', 'tracking'],
            'messages' => ['/messages', 'trackingMessages'],
            'informations' => ['/informations', 'trackingInformation'],
            'coordonnées' => ['/coordonnees', 'trackingCoordinates'],
        ];
    }

    /**
     * The renter has no account: every page of their space is `public` in
     * the manifest, reaches its own action, and hands it the token — which
     * is the authorisation, checked by the controller (#2003).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('trackingPages')]
    public function testEveryTrackingPageIsReachedWithoutAnAccountAndHandsItsTokenOver(
        string $suffix,
        string $action
    ): void {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/rental/module.json'),
            true
        );
        $router = new Router();
        foreach ($manifest['routes'] as $route) {
            $router->addRoute(
                $route['method'],
                $route['path'],
                $route['controller'],
                $route['action'],
                $route['role_min']
            );
        }
        $this->assertSame('public', $this->manifestRoute('GET', '/locations/suivi/{id}/{token}' . $suffix)['role_min']);

        $given = null;
        $controller = $this->createStub(\Modules\Rental\Controller\RentalRequestController::class);
        $controller->method($action)->willReturnCallback(
            function (Request $request, array $params) use (&$given): Response {
                $given = $params;

                return new Response('page', 200);
            }
        );
        $configFile = sys_get_temp_dir() . '/test_rental_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $frontController = new FrontController($router, $this->twig, new AppConfig($configFile));
        $frontController->registerController(\Modules\Rental\Controller\RentalRequestController::class, $controller);
        $token = str_repeat('a', 64);
        $response = $frontController->handle(
            new Request('GET', '/locations/suivi/12/' . $token . $suffix, [], [], [], [])
        );
        @unlink($configFile);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('12', $given['id'] ?? null);
        $this->assertSame($token, $given['token'] ?? null);
    }

    /** #2024: the confirmation is public, like the form it follows, and holds nothing on its own. */
    public function testTheRequestConfirmationIsPublic(): void
    {
        $path = '/locations/{slug}/demande/envoyee';
        $route = $this->manifestRoute('GET', $path);

        $this->assertSame('public', $route['role_min']);
        $this->assertSame('submitted', $route['action']);
        $this->assertSame($this->manifestRoute('POST', '/locations/{slug}/demande')['role_min'], $route['role_min']);
    }

    // ── Configuration space: admin ──────────────────────────────────────

    public function testAdminReachesTheConfigurationPage(): void
    {
        AuthSession::login(1, 'admin@test.be', 'admin');

        $response = $this->dispatchConfig();

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testChiefIsRefusedTheConfigurationPage(): void
    {
        // One level below admin — the boundary that matters.
        AuthSession::login(1, 'chief@test.be', 'chief');

        $this->assertSame(403, $this->dispatchConfig()->getStatusCode());
    }

    public function testAnIdentifiedVisitorIsRefusedTheConfigurationPage(): void
    {
        AuthSession::login(1, 'member@test.be', 'identified');

        $this->assertSame(403, $this->dispatchConfig()->getStatusCode());
    }

    public function testAnAnonymousVisitorIsRefusedTheConfigurationPage(): void
    {
        $this->assertContains($this->dispatchConfig()->getStatusCode(), [302, 401, 403]);
    }

    /**
     * The park's own pages (issue #748): creating an asset and one asset's
     * page sit at the same `admin` floor as the list, and the level just
     * below is refused both.
     */
    public function testTheCreationAndAssetPagesAreAdminOnly(): void
    {
        $assetId = $this->assetRepository->create('Local', 'Local', 'local-rbac', null, 1, null, null, null, true);
        $pages = [
            ['/admin/locations/nouveau', '/admin/locations/nouveau', 'newAsset'],
            ['/admin/locations/{id}', '/admin/locations/' . $assetId, 'show'],
        ];

        foreach ($pages as [$route, $path, $action]) {
            AuthSession::login(1, 'admin@test.be', 'admin');
            $allowed = $this->dispatch($route, $path, RentalConfigController::class, $action, 'admin');
            $this->assertSame(200, $allowed->getStatusCode(), $path . ' ' . (string) $allowed->getBody());

            AuthSession::login(1, 'chief@test.be', 'chief');
            $this->assertSame(
                403,
                $this->dispatch($route, $path, RentalConfigController::class, $action, 'admin')->getStatusCode(),
                $path
            );
        }
    }

    /**
     * The route table itself declares the new pages at `admin` — what the
     * dispatch above takes as given.
     */
    public function testTheManifestDeclaresEveryParkRouteAtAdmin(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/rental/module.json'),
            true
        );
        $park = array_filter(
            $manifest['routes'],
            static fn(array $route) => str_starts_with($route['path'], '/admin/locations')
        );

        $paths = array_column($park, 'path');
        $this->assertContains('/admin/locations/nouveau', $paths);
        $this->assertContains('/admin/locations/{id}', $paths);
        foreach ($park as $route) {
            $this->assertSame('admin', $route['role_min'], $route['path']);
        }
    }

    // ── Managed space: identified + per-asset authorization ─────────────

    public function testAnIdentifiedVisitorWhoManagesNothingIsRefusedMyRentals(): void
    {
        // The route guard lets them through — `identified` is the floor —
        // so this 403 comes from RentalAuthorizationService alone. If this
        // test ever goes green for the wrong reason, the managed space has
        // no protection left at all.
        $this->createAsset('Local', 'local');
        AuthSession::login(1, 'nobody@test.be', 'identified');

        $response = $this->dispatchMyRentals();

        $this->assertSame(403, $response->getStatusCode());
        // Refused, but told what this space is and how one becomes able to
        // open it — a bare "Forbidden" explained nothing. The page names no
        // asset: it is reached precisely by people the module must tell
        // nothing to.
        $body = (string) $response->getBody();
        $this->assertStringContainsString('gestionnaire', $body);
        $this->assertStringNotContainsString('Local', $body);
    }

    public function testAnAnonymousVisitorIsRefusedMyRentals(): void
    {
        $this->createAsset('Local', 'local');

        $this->assertContains($this->dispatchMyRentals()->getStatusCode(), [302, 401, 403]);
    }

    public function testAManagerReachesMyRentalsAndSeesOnlyTheirOwnAssets(): void
    {
        $mine = $this->createAsset('Mon local', 'mon-local');
        $this->createAsset('Local des autres', 'local-des-autres');

        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-MANAGER');
        RentalTestHelper::insertMemberYear($this->pdo, $this->encryption, $memberId, $this->scoutYearId, 'manager@test.be');
        $this->managerRepository->grant($mine, $memberId, false);

        AuthSession::login(1, 'manager@test.be', 'identified');
        $response = $this->dispatchMyRentals();

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('Mon local', $body);
        $this->assertStringNotContainsString('Local des autres', $body);
    }

    // ── Public space ────────────────────────────────────────────────────

    public function testAnAnonymousVisitorReachesAPublicAssetPage(): void
    {
        $this->createAsset('Local Saint-Georges', 'local-saint-georges', isPublic: true);

        $response = $this->dispatchPublicAsset('local-saint-georges');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Local Saint-Georges', (string) $response->getBody());
    }

    /**
     * The asset's page no longer carries the full conditions: the request
     * form shows them, with a link, where the renter accepts them; their
     * permanent page stays (#708, IT-02).
     */
    public function testTheAssetPageNoLongerCarriesTheConditionsCard(): void
    {
        $this->createAsset('Local Saint-Georges', 'local-saint-georges', isPublic: true);

        $body = (string) $this->dispatchPublicAsset('local-saint-georges')->getBody();

        $this->assertStringNotContainsString('>Conditions de location</h2>', $body);
        $this->assertStringNotContainsString('Adresse permanente de cette version', $body);
        $this->assertSame(200, $this->dispatchConditions('local-saint-georges')->getStatusCode());
    }

    public function testTheFragmentEndpointAnswersWithBothBlocks(): void
    {
        // What a calendar tap and « Estimer » fetch instead of reloading the
        // whole page: the same two Twig partials the page itself renders.
        $this->createAsset('Local Saint-Georges', 'local-saint-georges', isPublic: true);

        $response = $this->dispatchAssetFragment('local-saint-georges');

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('calendar', $payload);
        $this->assertArrayHasKey('estimate', $payload);
        $this->assertStringContainsString('rental-calendar', (string) $payload['calendar']);
        $this->assertStringContainsString('Votre séjour', (string) $payload['estimate']);
    }

    public function testTheFragmentEndpointRefusesANonPublicAssetTheSameWayThePageDoes(): void
    {
        // A fragment endpoint that trusted its caller would be a way around
        // the page's own rules — the exact shape of bug an "internal" AJAX
        // route invites.
        $this->createAsset('Local privé', 'local-prive', isPublic: false);

        $this->assertSame(404, $this->dispatchAssetFragment('local-prive')->getStatusCode());
    }

    public function testANonPublicAssetIsA404ForAnAnonymousVisitor(): void
    {
        // A 404, never a 403: telling an anonymous visitor "this exists but
        // you may not see it" is itself a disclosure.
        $this->createAsset('Local privé', 'local-prive', isPublic: false);

        $response = $this->dispatchPublicAsset('local-prive');

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testANonPublicAssetStaysReachableByItsOwnManager(): void
    {
        $asset = $this->createAsset('Local privé', 'local-prive', isPublic: false);
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-MANAGER');
        RentalTestHelper::insertMemberYear($this->pdo, $this->encryption, $memberId, $this->scoutYearId, 'manager@test.be');
        $this->managerRepository->grant($asset, $memberId, false);

        AuthSession::login(1, 'manager@test.be', 'identified');
        $response = $this->dispatchPublicAsset('local-prive');

        $this->assertSame(200, $response->getStatusCode());
    }

    // ── The conditions pages (issue #494) ──────────────────────────────

    /** Never empty: an asset nobody wrote conditions for serves the shipped standard, dated. */
    public function testTheConditionsInForceHaveTheirOwnPage(): void
    {
        $this->createAsset('Local Saint-Georges', 'local-saint-georges');

        $response = $this->dispatchConditions('local-saint-georges');
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);
        $this->assertStringContainsString('Conditions en vigueur depuis le', $body);
        $this->assertStringContainsString('Ces conditions s\'appliquent à toute demande', $body);
        $this->assertStringNotContainsString('ne sont plus celles en vigueur', $body);
    }

    /**
     * The point of the archive: a manager rewrites the conditions, and the
     * wording a renter accepted before is still at its address — marked as
     * no longer in force, with the way to the current one.
     */
    public function testAnEarlierVersionStaysReadableAndSaysItIsNoLongerInForce(): void
    {
        $assetId = $this->createAsset('Local Saint-Georges', 'local-saint-georges');
        $conditions = $this->conditionsService();
        $first = $conditions->recordSave($assetId, '<p>Le local est rendu balayé.</p>', 1);
        $conditions->recordSave($assetId, '<p>Le local est rendu lavé.</p>', 1);

        $body = (string) $this->dispatchConditions('local-saint-georges', $first->version)->getBody();

        $this->assertStringContainsString('Le local est rendu balayé.', $body);
        $this->assertStringNotContainsString('rendu lavé', $body);
        $this->assertStringContainsString('ne sont plus celles en vigueur', $body);
        $this->assertStringContainsString('href="/locations/local-saint-georges/conditions"', $body);

        $current = (string) $this->dispatchConditions('local-saint-georges')->getBody();
        $this->assertStringContainsString('Le local est rendu lavé.', $current);
    }

    /**
     * What the document reader shows in the installed application (issue
     * #1431): the marked block of the version the form linked to, even once
     * a newer wording exists — and none of the page around it.
     */
    public function testTheReaderContentOfAVersionIsThatVersionAlone(): void
    {
        $assetId = $this->createAsset('Local Saint-Georges', 'local-saint-georges');
        $conditions = $this->conditionsService();
        $first = $conditions->recordSave($assetId, '<p>Le local est rendu balayé.</p>', 1);
        $conditions->recordSave($assetId, '<p>Le local est rendu lavé.</p>', 1);

        $page = new \DOMDocument();
        @$page->loadHTML((string) $this->dispatchConditions('local-saint-georges', $first->version)->getBody());
        $marked = (new \DOMXPath($page))->query('//*[@data-document-reader-content]');

        $this->assertSame(1, $marked->length);
        $block = $marked->item(0);
        $this->assertInstanceOf(\DOMElement::class, $block);
        $this->assertSame('Conditions de location — Local Saint-Georges', $block->getAttribute('data-document-reader-title'));
        $text = $block->textContent;
        $this->assertStringContainsString('Le local est rendu balayé.', $text);
        $this->assertStringNotContainsString('rendu lavé', $text);
        $this->assertStringContainsString('ne sont plus celles en vigueur', $text);
        $this->assertSame(0, (new \DOMXPath($page))->query('.//form|.//script|.//nav', $block)->length);
    }

    public function testAnUnknownOrMalformedConditionsVersionIs404(): void
    {
        $this->createAsset('Local Saint-Georges', 'local-saint-georges');

        $this->assertSame(404, $this->dispatchConditions('local-saint-georges', 'abcdef012345')->getStatusCode());
        $this->assertSame(404, $this->dispatchConditions('local-saint-georges', 'pas-une-version')->getStatusCode());
        $this->assertSame(404, $this->dispatchConditions('inconnu')->getStatusCode());
    }

    /**
     * Both pages follow the asset's own visibility. An archived version is
     * no exception: the shipped standard text hashes to the same version on
     * every installation, so serving it for a hidden asset would tell
     * anybody with a slug that the asset exists — the disclosure `show()`
     * answers with a plain 404. The standard text is the case that matters,
     * so it is the one this seeds.
     */
    public function testAHiddenAssetHidesEveryVersionOfItsConditions(): void
    {
        $assetId = $this->createAsset('Local privé', 'local-prive', isPublic: false);
        $standard = $this->conditionsService()->current($assetId);
        $custom = $this->conditionsService()->recordSave($assetId, '<p>Texte accepté.</p>', 1);

        $this->assertSame(404, $this->dispatchConditions('local-prive')->getStatusCode());
        $this->assertSame(404, $this->dispatchConditions('local-prive', $standard->version)->getStatusCode());
        $this->assertSame(404, $this->dispatchConditions('local-prive', $custom->version)->getStatusCode());
    }

    public function testAManagerStillReadsTheVersionsOfTheirHiddenAsset(): void
    {
        $assetId = $this->createAsset('Local privé', 'local-prive', isPublic: false);
        $version = $this->conditionsService()->recordSave($assetId, '<p>Texte accepté.</p>', 1);
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-MANAGER');
        RentalTestHelper::insertMemberYear($this->pdo, $this->encryption, $memberId, $this->scoutYearId, 'manager@test.be');
        $this->managerRepository->grant($assetId, $memberId, false);
        AuthSession::login(1, 'manager@test.be', 'identified');

        $response = $this->dispatchConditions('local-prive', $version->version);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Texte accepté.', (string) $response->getBody());
    }

    // ── The public calendar (specifications.md §22.2) ──────────────────────────────────────

    public function testThePublicPageRendersAnAvailabilityCalendar(): void
    {
        $this->createAsset('Local Saint-Georges', 'local-saint-georges');

        $body = (string) $this->dispatchPublicAsset('local-saint-georges')->getBody();

        $this->assertStringContainsString('daygrid', $body);
        $this->assertStringContainsString('data-date=', $body);
        $this->assertStringContainsString('Lun', $body, 'The grid is Monday-first.');
        $this->assertStringContainsString('id="rental-calendar"', $body);
    }

    public function testTheCalendarCannotBePagedIntoThePastEvenViaTheQueryString(): void
    {
        // specifications.md §22.2: a visitor can never go into the past. Clamping in the
        // controller — not just hiding the arrow — is what makes that true,
        // since the month is a query parameter.
        $this->createAsset('Local', 'local');
        $currentMonth = (new \DateTimeImmutable('today'))->format('Y-m');

        $response = $this->dispatch(
            '/locations/{slug}',
            '/locations/local',
            RentalPublicController::class,
            'show',
            'public',
            ['month' => '2020-01']
        );
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('data-month="' . $currentMonth . '"', $body);
        $this->assertStringNotContainsString('data-month="2020-01"', $body);
    }

    public function testThePreviousMonthArrowIsDisabledAtTheCurrentMonth(): void
    {
        $this->createAsset('Local', 'local');

        $body = (string) $this->dispatchPublicAsset('local')->getBody();

        // Disabled rather than absent: the greyed arrow says "you cannot go
        // back" instead of leaving the visitor hunting for a missing control.
        $this->assertStringContainsString('Mois précédent (indisponible)', $body);
    }

    public function testAFutureMonthCanBeReachedAndOffersAWayBack(): void
    {
        $this->createAsset('Local', 'local');
        $nextMonth = (new \DateTimeImmutable('first day of next month'))->format('Y-m');

        $body = (string) $this->dispatch(
            '/locations/{slug}',
            '/locations/local',
            RentalPublicController::class,
            'show',
            'public',
            ['month' => $nextMonth]
        )->getBody();

        $this->assertStringContainsString('data-month="' . $nextMonth . '"', $body);
        $this->assertStringContainsString('aria-label="Mois précédent"', $body);
    }

    public function testTheCalendarExplainsTheNightsOrDaysConsequence(): void
    {
        // §6.8's explanatory text, on the public page too — a visitor needs
        // to know whether the departure day is theirs.
        $assetId = $this->createAsset('Local', 'local');
        $this->pricingServiceFor()->saveAssetPricing($assetId, 'per_night', 8000, null, null);

        $body = (string) $this->dispatchPublicAsset('local')->getBody();

        $this->assertStringContainsString('jour de départ reste disponible', $body);
    }

    public function testSelectingARangeProducesAPriceEstimateFromTheSameEngine(): void
    {
        // The iteration's acceptance criterion: a visitor picks a valid range
        // and gets a correct estimate, without sending a request yet.
        $assetId = $this->createAsset('Local', 'local');
        $this->pricingServiceFor()->saveAssetPricing($assetId, 'per_person_night', 250, null, null);

        $arrival = (new \DateTimeImmutable('today'))->modify('+30 days');
        $departure = $arrival->modify('+3 days');

        $body = (string) $this->dispatch(
            '/locations/{slug}',
            '/locations/local',
            RentalPublicController::class,
            'show',
            'public',
            [
                'arrival' => $arrival->format('Y-m-d'),
                'departure' => $departure->format('Y-m-d'),
                'persons' => '20',
                'month' => $arrival->format('Y-m'),
            ]
        )->getBody();

        // 20 people × 3 nights × 2,50 € = 150,00 €.
        $this->assertStringContainsString('20 pers. × 3 nuits', $body);
        $this->assertStringContainsString('150,00', $body);
        $this->assertStringContainsString('Total estimé', $body);
    }

    public function testAnIncompleteEstimateIsPresentedAsAStartingPriceNotAFirmOne(): void
    {
        // specifications.md §22.4's "dès X €": with no category chosen the quote is incomplete,
        // and the page must not show a number it would have to walk back.
        $assetId = $this->createAsset('Local', 'local');
        $pricingService = $this->pricingServiceFor();
        $pricingService->saveAssetPricing($assetId, 'per_night', 8000, null, null);
        $pricingService->addCategory($assetId, 'Mouvement de jeunesse', true);

        $arrival = (new \DateTimeImmutable('today'))->modify('+30 days');

        $body = (string) $this->dispatch(
            '/locations/{slug}',
            '/locations/local',
            RentalPublicController::class,
            'show',
            'public',
            [
                'arrival' => $arrival->format('Y-m-d'),
                'departure' => $arrival->modify('+2 days')->format('Y-m-d'),
                'month' => $arrival->format('Y-m'),
            ]
        )->getBody();

        $this->assertStringContainsString('Dès', $body);
        $this->assertStringNotContainsString('Total estimé', $body);
    }

    public function testAnUnpricedAssetSaysTarifSurDemandeInsteadOfZero(): void
    {
        // A public asset nobody priced used to answer an empty table adding
        // up to « Dès 0,00 € » — a zero shown as if it were a price. It now
        // says what is true and keeps the request form reachable.
        $this->createAsset('Local', 'local');

        $arrival = (new \DateTimeImmutable('today'))->modify('+30 days');

        $body = (string) $this->dispatch(
            '/locations/{slug}',
            '/locations/local',
            RentalPublicController::class,
            'show',
            'public',
            [
                'arrival' => $arrival->format('Y-m-d'),
                'departure' => $arrival->modify('+3 days')->format('Y-m-d'),
                'persons' => '20',
                'month' => $arrival->format('Y-m'),
            ]
        )->getBody();

        $this->assertStringContainsString('Tarif sur demande', $body);
        $this->assertStringNotContainsString('0,00', $body);
        $this->assertStringContainsString('Introduire une demande', $body);
    }

    public function testPressingEstimateWithNoDatesExplainsWhatIsMissing(): void
    {
        // The form carries a hidden `estimate` marker; without it, pressing
        // the button with empty dates re-rendered an identical page — for
        // the visitor, a button that does nothing.
        $assetId = $this->createAsset('Local', 'local');
        $this->pricingServiceFor()->saveAssetPricing($assetId, 'per_night', 8000, null, null);

        $body = (string) $this->dispatch(
            '/locations/{slug}',
            '/locations/local',
            RentalPublicController::class,
            'show',
            'public',
            ['estimate' => '1']
        )->getBody();

        // The warning's own wording — distinct from the standing invitation
        // ("Touchez votre jour d'arrivée…"), which would make this test pass
        // on the page as it was.
        $this->assertStringContainsString('Indiquez une date', $body);
    }

    public function testAPartialSelectionCoachesTheSecondTap(): void
    {
        // Arrival chosen, no departure yet: the page teaches the second tap
        // instead of repeating the generic invitation.
        $assetId = $this->createAsset('Local', 'local');
        $this->pricingServiceFor()->saveAssetPricing($assetId, 'per_night', 8000, null, null);

        $arrival = (new \DateTimeImmutable('today'))->modify('+30 days');

        $body = (string) $this->dispatch(
            '/locations/{slug}',
            '/locations/local',
            RentalPublicController::class,
            'show',
            'public',
            ['arrival' => $arrival->format('Y-m-d'), 'month' => $arrival->format('Y-m')]
        )->getBody();

        $this->assertStringContainsString('jour de départ', $body);
        $this->assertStringContainsString($arrival->format('d/m/Y'), $body);
    }

    public function testTheEstimateExplainsTheUnitPriceInWords(): void
    {
        // "5,50 € par personne et par nuit", never the engine's bare
        // quantity ("75") — the arithmetic must be readable by the person
        // paying it.
        $assetId = $this->createAsset('Local', 'local');
        $this->pricingServiceFor()->saveAssetPricing($assetId, 'per_person_night', 550, null, null);

        $arrival = (new \DateTimeImmutable('today'))->modify('+30 days');

        $body = (string) $this->dispatch(
            '/locations/{slug}',
            '/locations/local',
            RentalPublicController::class,
            'show',
            'public',
            [
                'arrival' => $arrival->format('Y-m-d'),
                'departure' => $arrival->modify('+3 days')->format('Y-m-d'),
                'persons' => '20',
                'month' => $arrival->format('Y-m'),
            ]
        )->getBody();

        $this->assertStringContainsString('5,50', $body);
        $this->assertStringContainsString('par personne et par nuit', $body);
    }

    public function testARangeViolatingAConstraintIsReportedWithoutClaimingUnavailability(): void
    {
        // A notice-period refusal must never read as "occupé" (specifications.md §22.2).
        $assetId = $this->createAsset('Local', 'local');
        $this->pricingServiceFor()->saveAssetPricing($assetId, 'per_night', 8000, null, null);
        $this->availabilityServiceFor()->saveConstraints($assetId, 0, 0, 60, 0, [], null, 0);

        $arrival = (new \DateTimeImmutable('today'))->modify('+5 days');

        $body = (string) $this->dispatch(
            '/locations/{slug}',
            '/locations/local',
            RentalPublicController::class,
            'show',
            'public',
            [
                'arrival' => $arrival->format('Y-m-d'),
                'departure' => $arrival->modify('+2 days')->format('Y-m-d'),
                'month' => $arrival->format('Y-m'),
            ]
        )->getBody();

        // Twig escapes the apostrophe, so the rendered text is
        // "60 jours à l&#039;avance" — assert on the parts either side of it
        // rather than on a literal that only matches before escaping.
        $this->assertStringContainsString('60 jours à l', $body);
        $this->assertStringContainsString('avance', $body);
        $this->assertStringNotContainsString("n'est pas disponible", $body);
        $this->assertStringNotContainsString('est pas disponible', $body);
    }

    public function testTheNoticeWindowIsGreyedOutRatherThanShownAsOccupied(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        $this->availabilityServiceFor()->saveConstraints($assetId, 0, 0, 60, 0, [], null, 0);

        $body = (string) $this->dispatchPublicAsset('local')->getBody();

        $this->assertStringContainsString('Trop tôt pour réserver', $body);
        $this->assertStringNotContainsString('Occupé', $body, 'A free day must never be labelled taken.');
    }

    public function testAnUnknownSlugIs404(): void
    {
        $this->assertSame(404, $this->dispatchPublicAsset('nope')->getStatusCode());
    }

    public function testThePublicAssetPageNeverRendersTheEmergencyPhone(): void
    {
        // §6.6: the emergency number is for the renter's own tracking page
        // only. A public page that leaked it would be a real disclosure.
        $this->assetRepository->create(
            'Local',
            'Local Saint-Georges',
            'local-saint-georges',
            null,
            1,
            null,
            null,
            '+32 470 12 34 56',
            true
        );

        $body = (string) $this->dispatchPublicAsset('local-saint-georges')->getBody();

        // Distinctive fragments of the number, never the bare '470' or
        // '+32' this used to look for: the page carries a CSP nonce and a
        // CSRF token, both random base64, and a run whose token happened to
        // contain "470" failed a test about an emergency phone. A flake in a
        // disclosure test is worse than useless — it teaches everybody to
        // re-run it.
        $this->assertStringNotContainsString('+32 470 12 34 56', $body);
        $this->assertStringNotContainsString('470 12 34', $body);
        $this->assertStringNotContainsString('12 34 56', $body);
    }

    public function testTheManageButtonIsHiddenFromAVisitorWhoCannotManage(): void
    {
        // Presentation only — the managed space re-checks server-side — but
        // showing it to everyone would be a confusing dead end.
        $this->createAsset('Local', 'local');

        $body = (string) $this->dispatchPublicAsset('local')->getBody();

        $this->assertStringNotContainsString('Gérer ce bien', $body);
    }

    // ── The pricing section renders, and the simulator is the real engine ──

    public function testTheSettingsPageRendersTheBillingUnitSelectorAndItsExplanation(): void
    {
        // §6.8 requires the explanatory text under the selector; it is
        // rendered server-side from BillingUnit so the page is already
        // correct before any JavaScript runs. It now lives on the asset's
        // own Réglages page rather than on the admin configuration screen.
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $body = (string) $this->dispatchSettings('local')->getBody();

        $this->assertStringContainsString('Unité de facturation', $body);
        $this->assertStringContainsString('Par personne et par nuit', $body);
        $this->assertStringContainsString('jour de départ reste disponible', $body);
        $this->assertStringContainsString('data-explanation', $body);
        $this->assertStringContainsString('Minimum facturable', $body);
        $this->assertStringContainsString('Simulateur', $body);
    }

    public function testTheSimulatorRendersARealBreakdownFromTheStoredTariff(): void
    {
        // End to end: a tariff saved through the service, priced by the same
        // engine the public page uses, rendered on the settings screen.
        $assetId = $this->createAsset('Local', 'local');
        $pricingService = $this->pricingServiceFor();
        $pricingService->saveAssetPricing($assetId, 'per_person_night', 250, null, 25);
        $pricingService->addFee($assetId, 'Nettoyage', \Modules\Rental\Pricing\RentalFee::NATURE_FIXED, 5000, null);

        $this->loginAsManagerOf('local');
        $response = $this->dispatchSettings('local', [
            'sim_arrival' => '2027-07-16',
            'sim_departure' => '2027-07-19',
            'sim_persons' => '18',
        ]);
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        // 25 × 3 × 2,50 € = 187,50 €, plus 50,00 € cleaning = 237,50 €.
        $this->assertStringContainsString('25 pers. (minimum) × 3 nuits', $body);
        $this->assertStringContainsString('237,50', $body);
        $this->assertStringContainsString('minimum appliqué', $body);
    }

    public function testTheSimulatorShowsNothingUntilDatesAreGiven(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $body = (string) $this->dispatchSettings('local')->getBody();

        $this->assertStringContainsString('Simulateur', $body);
        $this->assertStringNotContainsString('Détail du prix simulé', $body);
    }

    // ── Read cards, editing dialogs ─────────────────────────────────────

    /**
     * The settings screen shows what the tariff IS, and offers to change
     * it (design.md §1.9).
     *
     * It used to be five forms standing open — five `btn-primary` on one
     * page, five ways of saying « the main action is here », and a
     * manager scrolling past six input grids to read one figure. Every
     * block is a read card now; the forms are unchanged and live in
     * dialogs, each holding the one primary on screen while it is open.
     */
    public function testTheSettingsPageReadsAsValuesAndOffersToChangeThem(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        $this->pricingServiceFor()->saveAssetPricing($assetId, 'per_night', 12550, null, null);
        $this->loginAsManagerOf('local');

        $body = (string) preg_replace('/\s+/', ' ', $this->dispatchSettings('local')->getBody());

        // The current tariff, as text, in French money.
        $this->assertStringContainsString('125,50 €', $body);

        foreach ([
            '#tarification-edit',
            '#regles-edit',
            '#grille-edit',
            '#periode-add',
            '#categorie-add',
            '#frais-add',
            // Who the contract names as landlord (issue #497).
            '#bailleur-edit',
            // What the contract says of the asset itself (issue #977).
            '#contrat-edit',
            // The reminders' fields, behind their summary (issue #1355, D15).
            '#rappels-edit',
            // Deposit and security deposit, each its own dialog, Finance or
            // not (issue #1355, D11-D12).
            '#acompte-edit',
            '#caution-edit',
        ] as $target) {
            $this->assertStringContainsString('data-bs-target="' . $target . '"', $body, $target);
        }

        // The forms themselves are untouched: same action, same method,
        // reachable from their dialog's footer.
        foreach ([
            'reglages/tarif' => 'pricing-form',
            'reglages/regles' => 'constraints-form',
            'reglages/grille' => 'grid-form',
            'reglages/periode' => 'period-form',
            'reglages/categorie' => 'category-form',
            'reglages/frais' => 'fee-form',
            'reglages/bailleur' => 'landlord-form',
            'reglages/contrat' => 'contract-details-form',
            'reglages/rappels' => 'reminders-form',
            'reglages/acompte' => 'deposit-form',
            'reglages/caution' => 'security-deposit-form',
        ] as $action => $formId) {
            $this->assertStringContainsString('action="/mes-locations/local/' . $action . '" id="' . $formId . '"', $body, $action);
            $this->assertStringContainsString('form="' . $formId . '"', $body, $formId);
        }

        // And every dialog is one section-editor.js knows about.
        $this->assertSame(11, substr_count($body, 'data-section-editor'), $body);
    }

    public function testTheSettingsPageShowsNoPrimaryOfItsOwn(): void
    {
        // Every primary on this screen belongs to a dialog. Only the
        // simulator's « Calculer » sits in the page body, and it asks a
        // question rather than saving a setting.
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $body = (string) preg_replace('/\\s+/', ' ', $this->dispatchSettings('local')->getBody());
        $pageBody = substr($body, 0, strpos($body, '<div class="modal fade"') ?: strlen($body));

        // The nav's selected chip legitimately wears `btn-primary` — it is
        // a state, not an action. What must not be there is a submit.
        $this->assertDoesNotMatchRegularExpression(
            '/<button[^>]*type="submit"[^>]*btn-primary/',
            $pageBody
        );
        $this->assertMatchesRegularExpression(
            '/<button[^>]*type="submit"[^>]*btn-primary/',
            substr($body, strlen($pageBody))
        );
    }

    // ── The settings page and its write actions: per-asset, never a role ──

    public function testAManagerReachesTheSettingsPageOfTheirOwnAsset(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $response = $this->dispatchSettings('local');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringContainsString('Règles de réservation', (string) $response->getBody());
    }

    public function testAnIdentifiedVisitorWhoManagesNothingGetsA404OnTheSettingsPage(): void
    {
        // 404, never 403: "this exists but is not yours" is itself a
        // disclosure about the unit's assets (§6.6). The route guard let
        // them through — `identified` is the floor — so this answer comes
        // from RentalAuthorizationService alone.
        $this->createAsset('Local', 'local');
        AuthSession::login(1, 'nobody@test.be', 'identified');

        $this->assertSame(404, $this->dispatchSettings('local')->getStatusCode());
    }

    public function testAManagerOfOneAssetGetsA404OnAnothersSettingsPage(): void
    {
        $this->createAsset('Mon local', 'mon-local');
        $this->createAsset('Local des autres', 'local-des-autres');
        $this->loginAsManagerOf('mon-local');

        $this->assertSame(200, $this->dispatchSettings('mon-local')->getStatusCode());
        $this->assertSame(404, $this->dispatchSettings('local-des-autres')->getStatusCode());
    }

    public function testAnAnonymousVisitorIsRefusedTheSettingsPage(): void
    {
        $this->createAsset('Local', 'local');

        $this->assertContains($this->dispatchSettings('local')->getStatusCode(), [302, 401, 403]);
    }

    /**
     * The « Contrat » section's write (issue #977), dispatched at the
     * role_min the manifest really declares, with no session at all: the
     * router turns the visitor away before the controller runs, and the
     * asset's address stays unwritten.
     */
    public function testAnAnonymousVisitorIsRefusedTheContractDetailsWrite(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        AuthSession::logout();

        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/rental/module.json'),
            true
        );
        $routes = array_values(array_filter(
            $manifest['routes'],
            static fn(array $route) => $route['path'] === '/mes-locations/{slug}/reglages/contrat'
                && $route['method'] === 'POST'
        ));
        $this->assertCount(1, $routes);
        $this->assertSame('saveContractDetails', $routes[0]['action']);

        $response = $this->dispatchPost(
            $routes[0]['path'],
            '/mes-locations/local/reglages/contrat',
            \Modules\Rental\Controller\RentalPricingController::class,
            $routes[0]['action'],
            $routes[0]['role_min'],
            ['asset_address' => 'Chemin du Camp 4', 'free_withdrawal_days' => '30']
        );

        $this->assertContains($response->getStatusCode(), [302, 401, 403]);
        $this->assertNull($this->assetRepository->findById($assetId)?->address);
    }

    /**
     * The three payment writes of lot D (#1355, D11), each dispatched at the
     * role_min its manifest entry really declares, with no session at all:
     * the router turns the visitor away before any controller runs
     * (#1429 review). `suivi-paiements` is JSON, the two others are forms;
     * the router decides before either body is read.
     *
     * @return array<string, array{string, string}>
     */
    public static function paymentWriteRoutes(): array
    {
        return [
            'acompte' => ['acompte', 'saveDeposit'],
            'caution' => ['caution', 'saveSecurityDeposit'],
            'suivi des paiements' => ['suivi-paiements', 'saveTracking'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('paymentWriteRoutes')]
    public function testAnAnonymousVisitorIsRefusedEveryPaymentWrite(string $suffix, string $action): void
    {
        $this->createAsset('Local', 'local');
        AuthSession::logout();

        $route = $this->manifestRoute('POST', '/mes-locations/{slug}/reglages/' . $suffix);
        $this->assertSame($action, $route['action']);

        $response = $this->dispatchPost(
            $route['path'],
            '/mes-locations/local/reglages/' . $suffix,
            \Modules\Rental\Controller\RentalPricingController::class,
            $route['action'],
            $route['role_min']
        );

        $this->assertContains($response->getStatusCode(), [302, 401, 403]);
    }

    /**
     * The message writes (#1966, D3 and D7; #1998), dispatched at the
     * role_min their manifest entries declare, with no session at all: the
     * router turns the visitor away before the controller reads the booking.
     *
     * @return array<string, array{string, string}>
     */
    public static function messageWriteRoutes(): array
    {
        return [
            'écrire au locataire' => ['ecrire', 'writeToRenter'],
            'marquer comme lu' => ['marquer-lu', 'markMessageRead'],
            'marquer comme non lu' => ['marquer-non-lu', 'markMessageUnread'],
            'afficher ou masquer' => ['visibilite', 'decideMessageVisibility'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('messageWriteRoutes')]
    public function testAnAnonymousVisitorIsRefusedEveryMessageWrite(string $suffix, string $action): void
    {
        $assetId = $this->createAsset('Local', 'local');
        AuthSession::logout();

        $route = $this->manifestRoute('POST', '/mes-locations/messages/' . $suffix);
        $this->assertSame($action, $route['action']);
        $this->assertSame('identified', $route['role_min']);

        $response = $this->dispatchPost(
            $route['path'],
            $route['path'],
            RentalManagementController::class,
            $route['action'],
            $route['role_min'],
            [
                'asset_id' => (string) $assetId,
                'booking_id' => '1',
                'booking_page' => 'messages',
                'body' => 'Bonjour',
                'source' => 'page',
                'message_id' => '1',
            ]
        );

        $this->assertContains($response->getStatusCode(), [302, 401, 403]);
    }

    /**
     * And the JSON switch opens for the asset's own manager, with the body it
     * really reads — not the form body the other writes take — and stays shut
     * for anybody else. This installation has no payment service wired, so
     * what the manager gets is the controller's own « not available here »
     * answer: the router let them through, which is the point.
     */
    public function testThePaymentTrackingSwitchOpensForItsManagerAndNobodyElse(): void
    {
        $this->createAsset('Local', 'local');
        $route = $this->manifestRoute('POST', '/mes-locations/{slug}/reglages/suivi-paiements');

        AuthSession::login(1, 'nobody@test.be', 'identified');
        $refused = $this->dispatchJson($route, '/mes-locations/local/reglages/suivi-paiements', ['enabled' => true]);
        $this->assertSame(404, $refused->getStatusCode());

        $this->loginAsManagerOf('local');
        $response = $this->dispatchJson($route, '/mes-locations/local/reglages/suivi-paiements', ['enabled' => true]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('pas disponible', (string) $response->getBody());
    }

    /**
     * The manifest entry for one route, so a test dispatches at the
     * role_min actually declared rather than one it assumes.
     *
     * @return array{path: string, method: string, action: string, role_min: string}
     */
    private function manifestRoute(string $method, string $path): array
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/rental/module.json'),
            true
        );
        $routes = array_values(array_filter(
            $manifest['routes'],
            static fn(array $route) => $route['path'] === $path && $route['method'] === $method
        ));
        $this->assertCount(1, $routes, $method . ' ' . $path);

        return $routes[0];
    }

    /**
     * A JSON POST through the real Router and FrontController, with the
     * CSRF token inside the JSON body — how ScoutMagicApi.postJson() sends
     * it.
     *
     * @param array{path: string, action: string, role_min: string} $route
     * @param array<string, mixed> $body
     */
    private function dispatchJson(array $route, string $requestPath, array $body): Response
    {
        $router = new Router();
        $controllerClass = \Modules\Rental\Controller\RentalPricingController::class;
        $router->addRoute('POST', $route['path'], $controllerClass, $route['action'], $route['role_min']);

        $configFile = sys_get_temp_dir() . '/test_rental_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $frontController = new FrontController($router, $this->twig, new AppConfig($configFile));
        $frontController->registerController($controllerClass, $this->controllerFor($controllerClass));

        $body['_csrf_token'] = \Core\Security\CsrfGuard::generateToken();
        $response = $frontController->handle(
            new \Tests\RequestWithInput('POST', $requestPath, [], [], [], [], json_encode($body))
        );
        @unlink($configFile);

        return $response;
    }

    /**
     * Every write action of the settings page, one per case: an identified
     * visitor who does not manage the asset must get 404 from each of them.
     * A single one of these left unchecked is a tariff anybody logged in can
     * rewrite.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('settingsWriteActions')]
    public function testEverySettingsWriteActionRefusesANonManager(string $suffix, string $action): void
    {
        $this->createAsset('Local', 'local');
        AuthSession::login(1, 'nobody@test.be', 'identified');

        $response = $this->dispatchSettingsWrite('local', $suffix, $action);

        $this->assertSame(404, $response->getStatusCode(), $action . ' must refuse a non-manager.');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('settingsWriteActions')]
    public function testEverySettingsWriteActionAcceptsTheAssetsOwnManager(string $suffix, string $action): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $response = $this->dispatchSettingsWrite('local', $suffix, $action);

        // A redirect back to the settings page: the write was authorized and
        // ran. What it wrote is each service's own test — what matters here
        // is that the door opened for the right person.
        $this->assertSame(302, $response->getStatusCode(), $action . ' must accept its own manager.');
        $this->assertStringContainsString(
            '/mes-locations/local/reglages',
            (string) $response->getHeaders()['Location']
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function settingsWriteActions(): array
    {
        return [
            'règles' => ['regles', 'saveConstraints'],
            'tarif' => ['tarif', 'savePricing'],
            'période' => ['periode', 'addPeriod'],
            'période supprimée' => ['periode-supprimer', 'deletePeriod'],
            'catégorie' => ['categorie', 'addCategory'],
            'catégorie supprimée' => ['categorie-supprimer', 'deleteCategory'],
            'grille' => ['grille', 'saveGrid'],
            'frais' => ['frais', 'addFee'],
            'frais supprimé' => ['frais-supprimer', 'deleteFee'],
            'acompte' => ['acompte', 'saveDeposit'],
            'caution' => ['caution', 'saveSecurityDeposit'],
            'rappels' => ['rappels', 'saveReminders'],
            'contrat' => ['contrat', 'saveContractDetails'],
        ];
    }

    // ── The conditions a renter ticks (§22.5) ───────────────────────────

    /**
     * The conditions page under Gabarits (#708, IT-10) shows the text that
     * is actually in force, which is the shipped standard while nobody has
     * written any — and says so.
     * Before §22.5 the conditions were generic editable content written in
     * the CONFIGURATION mode on the asset's public page, which needs a
     * superadmin: the one person able to write them was not the one letting
     * the hall, and the request form made a visitor tick « J'accepte les
     * conditions de location » over an empty block.
     */
    public function testTheConditionsPageShowsTheStandardConditionsWhileNobodyWroteAny(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $body = (string) $this->dispatchConditionsPage('local')->getBody();

        $this->assertStringContainsString('Conditions de location', $body);
        $this->assertStringContainsString('conditions standard', $body);
        $this->assertStringContainsString('Ces conditions s\'appliquent à toute demande', $body);
    }

    public function testAManagerWritesTheConditionsFromTheirOwnPage(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $this->dispatchConditionsWrite('local', [
            'conditions' => '<p>Le local est rendu balayé.</p>',
        ]);

        $this->assertStringContainsString(
            'Le local est rendu balayé.',
            (string) $this->dispatchConditionsPage('local')->getBody()
        );
    }

    /**
     * Emptying the editor would put the tick-box back over nothing, which
     * is the exact defect §22.5 exists to close. Refused, and the previous
     * text stays.
     */
    public function testTheConditionsCannotBeEmptied(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $this->dispatchConditionsWrite('local', [
            'conditions' => '<p>Le local est rendu balayé.</p>',
        ]);
        $this->dispatchConditionsWrite('local', ['conditions' => '<p>  </p>']);

        $this->assertStringContainsString(
            'Le local est rendu balayé.',
            (string) $this->dispatchConditionsPage('local')->getBody()
        );
    }

    /**
     * And `<p>&nbsp;</p>` is the shape that matters: a non-empty string,
     * carrying a tag, that renders as an empty box — exactly what a
     * `contenteditable` hands back for a paragraph somebody blanked, and
     * exactly what a bare `trim()` would have let through.
     */
    public function testTheConditionsCannotBeEmptiedWithANonBreakingSpace(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $this->dispatchConditionsWrite('local', [
            'conditions' => '<p>Le local est rendu balayé.</p>',
        ]);
        $this->dispatchConditionsWrite('local', [
            'conditions' => '<p>&nbsp;</p>',
        ]);

        $this->assertStringContainsString(
            'Le local est rendu balayé.',
            (string) $this->dispatchConditionsPage('local')->getBody()
        );
    }

    /**
     * The two shapes the guard used to let through, because it judged the
     * raw POST body instead of what the sanitiser would keep of it.
     *
     * A pasted screenshot is an `<img src="data:…">`, and `HtmlSanitizer`
     * allows only http/https/mailto/tel, so it strips the `src` and then
     * drops the element as broken. `<script>` and its friends go tag AND
     * contents, where the `strip_tags()` inside `isBlank()` keeps the inner
     * text. Both therefore read as content before sanitisation and as
     * nothing after it — the page said « enregistrées », the row held
     * `<p></p>`, and the shipped standard text quietly took over.
     *
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('bodiesTheSanitiserEmpties')]
    public function testTheConditionsCannotBeEmptiedThroughTheSanitiser(string $conditions): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $this->dispatchConditionsWrite('local', [
            'conditions' => '<p>Le local est rendu balayé.</p>',
        ]);
        $this->dispatchConditionsWrite('local', [
            'conditions' => $conditions,
        ]);

        $this->assertStringContainsString(
            'Le local est rendu balayé.',
            (string) $this->dispatchConditionsPage('local')->getBody()
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bodiesTheSanitiserEmpties(): array
    {
        return [
            'a pasted screenshot' => ['<p><img src="data:image/png;base64,iVBORw0KGgo="></p>'],
            'a script and nothing else' => ['<script>Conditions de location</script>'],
            'a style block' => ['<style>p { content: "Conditions"; }</style>'],
        ];
    }

    /**
     * An image the sanitiser KEEPS is still content, and must not be read
     * as nothing: conditions made of one scanned page are a real shape, and
     * erasing them for the shipped standard would be the same silence the
     * other way round.
     */
    public function testAConditionsBlockMadeOfOneScannedPageIsKept(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $this->dispatchConditionsWrite('local', [
            'conditions' => '<p><img src="/files/12" alt="Conditions scannées"></p>',
        ]);

        $body = (string) $this->dispatchConditionsPage('local')->getBody();

        $this->assertStringContainsString('/files/12', $body);
        // Not "the standard text is absent": the page carries it either
        // way, inside « Voir les conditions standard avant de
        // réinitialiser ». That disclosure is itself the tell — it only
        // renders when the asset's own text is in force.
        $this->assertStringContainsString('Voir les conditions standard avant de réinitialiser', $body);
    }

    /** Saving goes back to the Gabarits list, a refusal back to the page. */
    public function testSavingTheConditionsGoesBackToTheTemplateList(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $saved = $this->dispatchConditionsWrite('local', ['conditions' => '<p>Le local est rendu balayé.</p>']);
        $refused = $this->dispatchConditionsWrite('local', ['conditions' => '<p>  </p>']);

        $this->assertSame('/mes-locations/local/gabarits', $saved->getHeaders()['Location'] ?? null);
        $this->assertSame('/mes-locations/local/gabarits/conditions', $refused->getHeaders()['Location'] ?? null);
    }

    /**
     * The conditions take no keyword — they are the exact text a renter
     * accepts — and the « sa propre copie » banner of the templates would
     * lie about them: they are published and versioned, not copied.
     */
    public function testTheConditionsPageHasNoKeywordsAndNoCopyBanner(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $body = (string) $this->dispatchConditionsPage('local')->getBody();

        $this->assertStringNotContainsString('Mots-clés disponibles', $body);
        $this->assertStringNotContainsString('sa propre copie', $body);
        $this->assertStringContainsString('Pas de mots-clés ici', $body);
    }

    public function testTheConditionsPageIsOnlyForTheAssetsManagers(): void
    {
        $this->createAsset('Mon local', 'mon-local');
        $this->createAsset('Local des autres', 'local-des-autres');
        $this->loginAsManagerOf('mon-local');

        $this->assertSame(200, $this->dispatchConditionsPage('mon-local')->getStatusCode());
        $this->assertSame(404, $this->dispatchConditionsPage('local-des-autres')->getStatusCode());
    }

    /** Réglages no longer carries them, nor a link to where they were. */
    public function testTheSettingsPageNoLongerCarriesTheConditions(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $body = (string) $this->dispatchSettings('local')->getBody();

        $this->assertStringNotContainsString('href="#conditions"', $body);
        $this->assertStringNotContainsString('conditions-form', $body);
    }

    public function testTheManageButtonIsShownToAManager(): void
    {
        $asset = $this->createAsset('Local', 'local');
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-MANAGER');
        RentalTestHelper::insertMemberYear($this->pdo, $this->encryption, $memberId, $this->scoutYearId, 'manager@test.be');
        $this->managerRepository->grant($asset, $memberId, false);

        AuthSession::login(1, 'manager@test.be', 'identified');
        $body = (string) $this->dispatchPublicAsset('local')->getBody();

        $this->assertStringContainsString('Gérer ce bien', $body);
        // Straight to THIS asset's managed space, not to the list — landing
        // on /mes-locations and hunting for the asset again was a detour the
        // button's own label promised not to take.
        $this->assertStringContainsString('href="/mes-locations/local"', $body);
    }

    // ── The Informations page (issue #1891) ────────────────────────────

    private function dispatchInformationPage(string $slug): Response
    {
        return $this->dispatch(
            '/mes-locations/{slug}/informations',
            '/mes-locations/' . $slug . '/informations',
            RentalManagementController::class,
            'information',
            'identified'
        );
    }

    /** @param array<string, mixed> $body */
    private function dispatchInformationWrite(string $slug, array $body): Response
    {
        return $this->dispatchPost(
            '/mes-locations/{slug}/informations',
            '/mes-locations/' . $slug . '/informations',
            RentalManagementController::class,
            'saveInformation',
            'identified',
            $body
        );
    }

    private function storedText(string $key): ?string
    {
        return (new \Core\View\EditableContentService(new \Core\View\EditableContentRepository($this->pdo)))
            ->get($key);
    }

    /**
     * The form opens on what a visitor sees today: while nobody wrote
     * anything, the very defaults the public page prints.
     */
    public function testTheInformationPageOpensOnTheTextsThePublicPageShows(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $response = $this->dispatchInformationPage('local');
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        foreach (\Modules\Rental\Document\AssetPresentation::FIELDS as $definition) {
            $this->assertStringContainsString($definition['label'], $body);
            $this->assertStringContainsString(
                htmlspecialchars($definition['default'], ENT_QUOTES),
                $body,
                'The form must open on the default the public page shows.'
            );
        }
        $this->assertStringContainsString('action="/mes-locations/local/informations"', $body);
    }

    /**
     * The point of the page: a manager who is not unit staff, and has no
     * configuration mode, writes the three texts, and the public page —
     * which reads the same entries — shows them.
     */
    public function testAManagerWhoIsNotStaffWritesThePublicTexts(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $response = $this->dispatchInformationWrite('local', [
            'intro' => '<p>Un grand local lumineux.</p>',
            'practical' => '<p>Parking pour dix voitures.</p>',
            'included' => '<p>Vaisselle comprise.</p>',
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('<p>Un grand local lumineux.</p>', $this->storedText('rental_asset_' . $assetId . '_intro'));
        $this->assertSame('<p>Parking pour dix voitures.</p>', $this->storedText('rental_asset_' . $assetId . '_practical'));
        $this->assertSame('<p>Vaisselle comprise.</p>', $this->storedText('rental_asset_' . $assetId . '_included'));

        AuthSession::logout();
        $public = (string) $this->dispatchPublicAsset('local')->getBody();
        $this->assertStringContainsString('Un grand local lumineux.', $public);
        $this->assertStringContainsString('Parking pour dix voitures.', $public);
        $this->assertStringContainsString('Vaisselle comprise.', $public);
        $this->assertStringNotContainsString('Présentez ce bien en quelques lignes.', $public);
    }

    /**
     * One source of truth: a text written earlier through the configuration
     * mode — the same entry — is what the form shows, and a field the body
     * leaves out is left exactly as it was.
     */
    public function testAnExistingTextIsShownAndAFieldLeftOutIsKept(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        $store = new \Core\View\EditableContentService(new \Core\View\EditableContentRepository($this->pdo));
        $store->set('rental_asset_' . $assetId . '_intro', '<p>Écrit en mode édition.</p>', 'rich_text', 1);
        $store->set('rental_asset_' . $assetId . '_included', '<p>Draps fournis.</p>', 'rich_text', 1);
        $this->loginAsManagerOf('local');

        $this->assertStringContainsString(
            htmlspecialchars('<p>Écrit en mode édition.</p>', ENT_QUOTES),
            (string) $this->dispatchInformationPage('local')->getBody()
        );

        $this->dispatchInformationWrite('local', ['intro' => '<p>Réécrit par le gestionnaire.</p>']);

        $this->assertSame('<p>Réécrit par le gestionnaire.</p>', $this->storedText('rental_asset_' . $assetId . '_intro'));
        $this->assertSame('<p>Draps fournis.</p>', $this->storedText('rental_asset_' . $assetId . '_included'));
        $this->assertNull($this->storedText('rental_asset_' . $assetId . '_practical'));
    }

    /** An emptied text is stored empty, and the public page then shows none. */
    public function testAnEmptiedTextDisappearsFromThePublicPage(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $this->dispatchInformationWrite('local', ['included' => '']);

        $this->assertSame('', $this->storedText('rental_asset_' . $assetId . '_included'));
        AuthSession::logout();
        $this->assertStringNotContainsString(
            'Précisez ce qui est inclus',
            (string) $this->dispatchPublicAsset('local')->getBody()
        );
    }

    /** The rich text goes through the site's sanitiser, like every other. */
    public function testTheTextsAreSanitised(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $this->dispatchInformationWrite('local', [
            'intro' => '<p onclick="alert(1)">Bienvenue</p><script>alert(2)</script>',
        ]);

        $stored = (string) $this->storedText('rental_asset_' . $assetId . '_intro');
        $this->assertStringContainsString('Bienvenue', $stored);
        $this->assertStringNotContainsString('<script', $stored);
        $this->assertStringNotContainsString('onclick', $stored);
    }

    /**
     * The server builds the keys from the asset it resolved: a body naming
     * another asset's key, another asset's id or a field outside the three
     * writes nothing anywhere else.
     */
    public function testTheBodyCannotNameAKeyAnAssetOrAnotherField(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        $otherId = $this->createAsset('Autre', 'autre');
        $this->loginAsManagerOf('local');

        $this->dispatchInformationWrite('local', [
            'key' => 'rental_asset_' . $otherId . '_intro',
            'asset_id' => (string) $otherId,
            'rental_asset_' . $otherId . '_intro' => '<p>Détourné</p>',
            'conditions' => '<p>Détourné</p>',
            'intro' => '<p>Le mien.</p>',
        ]);

        $this->assertSame('<p>Le mien.</p>', $this->storedText('rental_asset_' . $assetId . '_intro'));
        $this->assertNull($this->storedText('rental_asset_' . $otherId . '_intro'));
        $this->assertNull($this->storedText('rental_asset_' . $assetId . '_conditions'));
        $this->assertNull($this->storedText('rental_asset_' . $otherId . '_conditions'));
    }

    /**
     * The manager of ANOTHER asset, an ordinary member, and a chief who
     * manages nothing all meet a 404 on both the page and the write, and
     * nothing is written.
     */
    public function testOnlyTheAssetsManagersReachTheInformationPage(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        $this->createAsset('Autre', 'autre');

        $this->loginAsManagerOf('autre');
        $this->assertSame(404, $this->dispatchInformationPage('local')->getStatusCode());
        $this->assertSame(404, $this->dispatchInformationWrite('local', ['intro' => '<p>X</p>'])->getStatusCode());

        AuthSession::login(1, 'member@test.be', 'identified');
        $this->assertSame(404, $this->dispatchInformationPage('local')->getStatusCode());
        $this->assertSame(404, $this->dispatchInformationWrite('local', ['intro' => '<p>X</p>'])->getStatusCode());

        AuthSession::login(1, 'chief@test.be', 'chief');
        $this->assertSame(404, $this->dispatchInformationWrite('local', ['intro' => '<p>X</p>'])->getStatusCode());

        $this->assertNull($this->storedText('rental_asset_' . $assetId . '_intro'));
    }

    /** Anonymous: the route's floor sends the visitor away before the controller runs. */
    public function testAnAnonymousVisitorCannotWriteTheTexts(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        AuthSession::logout();

        $this->assertNotSame(200, $this->dispatchInformationPage('local')->getStatusCode());
        $this->dispatchInformationWrite('local', ['intro' => '<p>X</p>']);
        $this->assertNull($this->storedText('rental_asset_' . $assetId . '_intro'));
    }

    /** A write without the CSRF token changes nothing. */
    public function testAWriteWithoutTheCsrfTokenChangesNothing(): void
    {
        $assetId = $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $router = new Router();
        $router->addRoute(
            'POST',
            '/mes-locations/{slug}/informations',
            RentalManagementController::class,
            'saveInformation',
            'identified'
        );
        $configFile = sys_get_temp_dir() . '/test_rental_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $frontController = new FrontController($router, $this->twig, new AppConfig($configFile));
        $frontController->registerController(RentalManagementController::class, $this->managementController);
        $_POST = ['intro' => '<p>Forgé</p>'];
        $frontController->handle(
            new Request('POST', '/mes-locations/local/informations', [], $_POST, [], [])
        );
        $_POST = [];
        @unlink($configFile);

        $this->assertNull($this->storedText('rental_asset_' . $assetId . '_intro'));
    }

    /** The sub-page sits between Réservations and Gabarits in the asset's navigation. */
    public function testInformationsSitsBetweenBookingsAndTemplates(): void
    {
        $this->createAsset('Local', 'local');
        $this->loginAsManagerOf('local');

        $body = (string) $this->dispatchInformationPage('local')->getBody();

        $bookings = strpos($body, '/mes-locations/local/reservations');
        $information = strpos($body, '/mes-locations/local/informations"');
        $templates = strpos($body, '/mes-locations/local/gabarits');
        $this->assertNotFalse($bookings);
        $this->assertNotFalse($information);
        $this->assertNotFalse($templates);
        $this->assertLessThan($information, $bookings);
        $this->assertLessThan($templates, $information);
    }
}
