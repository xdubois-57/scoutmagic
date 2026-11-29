<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\AppConfig;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Controller\NotificationPreferenceController;
use Core\Http\FrontController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Http\Router;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;
use Twig\Environment;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class NotificationPreferenceControllerTest extends TestCase
{
    private \PDO $pdo;
    private NotificationPreferenceController $controller;
    private NotificationService $notificationService;
    private NotificationPreferenceRepository $preferenceRepository;
    private UserAccountRepository $userAccountRepository;
    private Environment $twig;
    private int $userId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->preferenceRepository = new NotificationPreferenceRepository($this->pdo);
        $this->userAccountRepository = new UserAccountRepository($this->pdo, $encryption);
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $journalService = new JournalService(new JournalRepository($this->pdo));

        $this->notificationService = new NotificationService(
            new NotificationRepository($this->pdo, $encryption),
            new PushSubscriptionRepository($this->pdo, $encryption),
            $this->preferenceRepository,
            $this->createStub(WebPush::class),
            $settingService,
            $journalService,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->userAccountRepository
        );
        $this->notificationService->registerModuleTypes('test_module', [
            [
                'id' => 'test_module.for_everyone',
                'label' => 'Pour tous', 'description' => 'd', 'group' => 'Test', 'role_min' => 'identified',
                'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
            ],
            [
                'id' => 'test_module.chief_only',
                'label' => 'Chefs uniquement', 'description' => 'd', 'group' => 'Test', 'role_min' => 'chief',
                'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
            ],
        ]);

        $this->twig = TestTwig::create();
        $this->twig->addGlobal('site_name', 'Test');
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('csp_nonce', 'n');
        $this->twig->addGlobal('vapid_public_key', 'test-key');

        $roleResolver = new RoleResolver(new MemberYearRepository($this->pdo), $encryption, $this->pdo);

        $this->controller = new NotificationPreferenceController(
            $this->twig,
            $this->notificationService,
            $this->preferenceRepository,
            $this->userAccountRepository,
            $roleResolver,
            new \Core\ScoutYear\AuthorizationYearService(
                new ScoutYearService($this->pdo),
                new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo))
            )
        );

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([$encryption->encrypt('member@test.example', 'user_accounts.email'), $encryption->blindIndex('member@test.example', 'email')]);
        $this->userId = (int) $this->pdo->lastInsertId();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login($this->userId, 'member@test.example', 'identified');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    private function issueCsrfToken(): string
    {
        $token = CsrfGuard::generateToken();
        $_SESSION['_csrf_token'] = $token;

        return $token;
    }

    public function testIndexShowsTypesTheViewerCanSeeAndHidesHigherRoleTypes(): void
    {
        $response = $this->controller->index(new Request('GET', '/notifications/preferences', [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Pour tous', $response->getBody());
        $this->assertStringNotContainsString('Chefs uniquement', $response->getBody());
    }

    /**
     * The class attribute of the warning row drawn for $typeId, or null
     * when the page draws none for it.
     */
    private static function warningClass(string $html, string $typeId): ?string
    {
        $pattern = '/<tr class="([^"]*)" data-unreachable-warning="' . preg_quote($typeId, '/') . '">/';

        return preg_match($pattern, $html, $m) === 1 ? $m[1] : null;
    }

    private function becomeSuperAdmin(): void
    {
        $this->pdo->prepare('UPDATE user_accounts SET is_super_admin = 1 WHERE id = ?')->execute([$this->userId]);
    }

    /**
     * Issue #1579: a superadmin who turns off every channel of an
     * operational alert is told, on the page, that it will reach them by
     * no channel at all.
     */
    public function testTurningOffEveryChannelOfAnOperationalAlertShowsTheWarning(): void
    {
        $this->becomeSuperAdmin();
        foreach (['in_app', 'push', 'email'] as $channel) {
            $this->preferenceRepository->setChannel($this->userId, 'core.operational_alert', $channel, false);
        }

        $html = $this->controller->index(new Request('GET', '/notifications/preferences', [], [], [], []), [])->getBody();

        $shown = self::warningClass($html, 'core.operational_alert');
        $this->assertNotNull($shown, 'No warning row is drawn for the operational alert.');
        $this->assertStringNotContainsString('d-none', $shown);
        $this->assertStringContainsString('Tous les canaux de cette alerte sont coupés', $html);
        // Its sibling still has its default channels on: drawn, hidden.
        $this->assertStringContainsString('d-none', (string) self::warningClass($html, 'core.operational_alert_mail'));
    }

    /** One channel left on — here only the e-mail — and the warning stays hidden. */
    public function testOneChannelLeftOnKeepsTheWarningHidden(): void
    {
        $this->becomeSuperAdmin();
        $this->preferenceRepository->setChannel($this->userId, 'core.operational_alert', 'in_app', false);
        $this->preferenceRepository->setChannel($this->userId, 'core.operational_alert', 'push', false);

        $html = $this->controller->index(new Request('GET', '/notifications/preferences', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('d-none', (string) self::warningClass($html, 'core.operational_alert'));
    }

    private static function noDeviceWarningClass(string $html, string $typeId): ?string
    {
        $pattern = '/<tr class="([^"]*)" data-no-device-warning="' . preg_quote($typeId, '/') . '">/';

        return preg_match($pattern, $html, $m) === 1 ? $m[1] : null;
    }

    /**
     * Push is the only channel left on, and no device of this account is
     * subscribed: the page says the alert would arrive nowhere.
     */
    public function testPushAloneWithoutADeviceShowsTheNoDeviceWarning(): void
    {
        $this->becomeSuperAdmin();
        $this->preferenceRepository->setChannel($this->userId, 'core.operational_alert', 'in_app', false);
        $this->preferenceRepository->setChannel($this->userId, 'core.operational_alert', 'email', false);

        $html = $this->controller->index(new Request('GET', '/notifications/preferences', [], [], [], []), [])->getBody();

        $class = self::noDeviceWarningClass($html, 'core.operational_alert');
        $this->assertNotNull($class);
        $this->assertStringNotContainsString('d-none', $class);
        $this->assertStringContainsString('aucun de tes appareils', $html);
        $this->assertStringContainsString('data-has-push-device="0"', $html);
    }

    public function testPushAloneWithADeviceKeepsTheNoDeviceWarningHidden(): void
    {
        $this->becomeSuperAdmin();
        $this->preferenceRepository->setChannel($this->userId, 'core.operational_alert', 'in_app', false);
        $this->preferenceRepository->setChannel($this->userId, 'core.operational_alert', 'email', false);
        (new PushSubscriptionRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->create(
            $this->userId,
            'https://93.184.216.34/send/' . uniqid(),
            'auth-key',
            'p256dh-key',
            'Téléphone'
        );

        $html = $this->controller->index(new Request('GET', '/notifications/preferences', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('d-none', (string) self::noDeviceWarningClass($html, 'core.operational_alert'));
        $this->assertStringContainsString('data-has-push-device="1"', $html);
    }

    /** An ordinary type with every channel off draws no such warning at all. */
    public function testAnOrdinaryTypeNeverCarriesTheWarning(): void
    {
        foreach (['in_app', 'push', 'email'] as $channel) {
            $this->preferenceRepository->setChannel($this->userId, 'test_module.for_everyone', $channel, false);
        }

        $html = $this->controller->index(new Request('GET', '/notifications/preferences', [], [], [], []), [])->getBody();

        $this->assertNull(self::warningClass($html, 'test_module.for_everyone'));
        $this->assertStringNotContainsString('Tous les canaux de cette alerte sont coupés', $html);
    }

    public function testUpdateChannelSavesAnOverride(): void
    {
        $token = $this->issueCsrfToken();
        $body = json_encode(['type_id' => 'test_module.for_everyone', 'channel' => 'push', 'value' => 'off', '_csrf_token' => $token]);
        $request = new RequestWithInput('POST', '/notifications/preferences', [], [], [], [], $body);

        $response = $this->controller->updateChannel($request, []);

        $data = json_decode($response->getBody(), true);
        $this->assertTrue($data['success']);
        $pref = $this->preferenceRepository->find($this->userId, 'test_module.for_everyone');
        $this->assertFalse($pref->push);
    }

    public function testUpdateChannelRejectsALockedChannel(): void
    {
        $this->notificationService->registerModuleTypes('test_module', [[
            'id' => 'test_module.locked', 'label' => 'L', 'description' => 'd', 'group' => 'Test', 'role_min' => 'identified',
            'channels' => ['in_app' => 'on', 'push' => 'off', 'email' => 'off'],
        ]]);
        $token = $this->issueCsrfToken();
        $body = json_encode(['type_id' => 'test_module.locked', 'channel' => 'push', 'value' => 'on', '_csrf_token' => $token]);
        $request = new RequestWithInput('POST', '/notifications/preferences', [], [], [], [], $body);

        $response = $this->controller->updateChannel($request, []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull($this->preferenceRepository->find($this->userId, 'test_module.locked'));
    }

    public function testUpdateAccountSettingsSavesQuietHoursAndDiscretion(): void
    {
        $token = $this->issueCsrfToken();
        $body = json_encode(['quiet_hours_start' => '23:00', 'quiet_hours_end' => '06:00', 'discretion' => true, '_csrf_token' => $token]);
        $request = new RequestWithInput('POST', '/notifications/quiet-hours', [], [], [], [], $body);

        $response = $this->controller->updateAccountSettings($request, []);

        $data = json_decode($response->getBody(), true);
        $this->assertTrue($data['success']);
        $account = $this->userAccountRepository->findById($this->userId);
        $this->assertSame('23:00', $account->quietHoursStart);
        $this->assertTrue($account->notificationDiscretion);
    }

    public function testUpdateAccountSettingsRejectsOneHourWithoutTheOther(): void
    {
        $token = $this->issueCsrfToken();
        $body = json_encode(['quiet_hours_start' => '23:00', 'quiet_hours_end' => '', 'discretion' => false, '_csrf_token' => $token]);
        $request = new RequestWithInput('POST', '/notifications/quiet-hours', [], [], [], [], $body);

        $response = $this->controller->updateAccountSettings($request, []);

        $this->assertSame(400, $response->getStatusCode());
    }

    // --- RBAC ---

    private function buildFrontController(): FrontController
    {
        $router = new Router();
        $router->addRoute('GET', '/notifications/preferences', NotificationPreferenceController::class, 'index', 'identified');

        $configFile = sys_get_temp_dir() . '/test_notifpref_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $config = new AppConfig($configFile);

        $fc = new FrontController($router, $this->twig, $config);
        $fc->registerController(NotificationPreferenceController::class, $this->controller);

        return $fc;
    }

    public function testPublicVisitorIsRedirectedToLogin(): void
    {
        AuthSession::logout();

        $response = $this->buildFrontController()->handle(new Request('GET', '/notifications/preferences', [], [], [], []));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location']);
    }

    public function testIdentifiedUserIsAllowedThrough(): void
    {
        $response = $this->buildFrontController()->handle(new Request('GET', '/notifications/preferences', [], [], [], []));

        $this->assertSame(200, $response->getStatusCode());
    }
}
