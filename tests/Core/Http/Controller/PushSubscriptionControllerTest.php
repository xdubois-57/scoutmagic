<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\AppConfig;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Controller\PushSubscriptionController;
use Core\Http\FrontController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Notification\PushSubscriptionRequestLogRepository;
use Core\Notification\PushSubscriptionThrottle;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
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
class PushSubscriptionControllerTest extends TestCase
{
    private \PDO $pdo;
    private PushSubscriptionController $controller;
    private PushSubscriptionRepository $subscriptionRepository;
    private Environment $twig;
    private int $userId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->subscriptionRepository = new PushSubscriptionRepository($this->pdo, $encryption);
        $notificationRepository = new NotificationRepository($this->pdo, $encryption);
        $webPush = $this->createStub(WebPush::class);
        $journalService = new JournalService(new JournalRepository($this->pdo));
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $notificationService = new NotificationService(
            $notificationRepository,
            $this->subscriptionRepository,
            new NotificationPreferenceRepository($this->pdo),
            $webPush,
            $settingService,
            $journalService,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption)
        );

        $this->twig = TestTwig::create();

        $this->controller = new PushSubscriptionController(
            $this->twig,
            $notificationService,
            $journalService,
            new PushSubscriptionThrottle(new PushSubscriptionRequestLogRepository($this->pdo))
        );

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->userId = (int) $this->pdo->lastInsertId();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login($this->userId, 'member@test.be', 'identified');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    private function csrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        return $token;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonRequest(string $method, array $data): Request
    {
        $request = new RequestWithInput($method, '/api/push-subscription', [], [], [], [], json_encode($data));
        return $request;
    }

    public function testSubscribeValidatesCsrf(): void
    {
        $response = $this->controller->subscribe($this->jsonRequest('POST', [
            'endpoint' => 'https://93.184.216.34/device', 'auth_key' => 'a', 'p256dh_key' => 'p', '_csrf_token' => 'bad',
        ]), []);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testSubscribeRejectsIncompleteData(): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->subscribe($this->jsonRequest('POST', [
            'endpoint' => '', 'auth_key' => 'a', 'p256dh_key' => 'p', '_csrf_token' => $token,
        ]), []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testSubscribeSucceeds(): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->subscribe($this->jsonRequest('POST', [
            'endpoint' => 'https://93.184.216.34/device', 'auth_key' => 'auth', 'p256dh_key' => 'p256dh', '_csrf_token' => $token,
        ]), []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertCount(1, $this->subscriptionRepository->findByUserAccountId($this->userId));
    }

    /**
     * @dataProvider internalEndpoints
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('internalEndpoints')]
    public function testSubscribeRefusesAnInternalOrNonHttpsEndpoint(string $endpoint): void
    {
        // The endpoint is POSTed to server-side, so an internal/non-https one
        // must never be stored — otherwise the delete-on-404/410 behaviour
        // becomes a port/path oracle (audit M4).
        $response = $this->controller->subscribe($this->jsonRequest('POST', [
            'endpoint' => $endpoint, 'auth_key' => 'auth', 'p256dh_key' => 'p256dh', '_csrf_token' => $this->csrfToken(),
        ]), []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertFalse(json_decode($response->getBody(), true)['success']);
        $this->assertCount(0, $this->subscriptionRepository->findByUserAccountId($this->userId));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function internalEndpoints(): array
    {
        return [
            'loopback' => ['https://127.0.0.1/device'],
            'metadata' => ['https://169.254.169.254/latest'],
            'private' => ['https://10.0.0.1/device'],
            'http not https' => ['http://93.184.216.34/device'],
        ];
    }

    /**
     * Repeated registrations are limited per account (issue #1529): past
     * PushSubscriptionThrottle::LIMIT in the window the route answers 429,
     * and nothing is resolved, stored or replaced.
     */
    public function testRepeatedRegistrationsAreLimitedPerAccount(): void
    {
        for ($i = 0; $i < PushSubscriptionThrottle::LIMIT; $i++) {
            $response = $this->subscribeDevice('https://93.184.216.34/device-' . $i);
            $this->assertSame(200, $response->getStatusCode(), 'Registration ' . ($i + 1) . ' is within the budget.');
        }

        $refused = $this->subscribeDevice('https://93.184.216.34/one-too-many');

        $this->assertSame(429, $refused->getStatusCode());
        $decoded = json_decode($refused->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertStringContainsString('Réessayez dans quelques minutes', $decoded['error']);
        $endpoints = array_map(
            static fn ($subscription): string => $subscription->endpoint,
            $this->subscriptionRepository->findByUserAccountId($this->userId)
        );
        $this->assertNotContains('https://93.184.216.34/one-too-many', $endpoints);
    }

    /**
     * The budget is the account's own: another member is not refused
     * because the first one leaned on the route.
     */
    public function testTheLimitOfOneAccountDoesNotRefuseAnother(): void
    {
        for ($i = 0; $i <= PushSubscriptionThrottle::LIMIT; $i++) {
            $this->subscribeDevice('https://93.184.216.34/device-' . $i);
        }

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc2', 'idx2']);
        $other = (int) $this->pdo->lastInsertId();
        AuthSession::login($other, 'other@test.be', 'identified');

        $this->assertSame(200, $this->subscribeDevice('https://93.184.216.34/other-device')->getStatusCode());
    }

    /**
     * A window that has passed counts for nothing.
     */
    public function testRegistrationsOutsideTheWindowNoLongerCount(): void
    {
        for ($i = 0; $i < PushSubscriptionThrottle::LIMIT; $i++) {
            $this->subscribeDevice('https://93.184.216.34/device-' . $i);
        }
        $this->pdo->exec("UPDATE push_subscription_request_log SET created_at = '"
            . (new \DateTimeImmutable('-' . (PushSubscriptionThrottle::WINDOW_MINUTES + 1) . ' minutes'))
                ->format('Y-m-d H:i:s') . "'");

        $this->assertSame(200, $this->subscribeDevice('https://93.184.216.34/later')->getStatusCode());
    }

    private function subscribeDevice(string $endpoint): \Core\Http\Response
    {
        return $this->controller->subscribe($this->jsonRequest('POST', [
            'endpoint' => $endpoint,
            'auth_key' => 'auth',
            'p256dh_key' => 'p256dh',
            '_csrf_token' => $this->csrfToken(),
        ]), []);
    }

    public function testUnsubscribeValidatesCsrf(): void
    {
        $response = $this->controller->unsubscribe($this->jsonRequest('DELETE', [
            'endpoint' => 'https://93.184.216.34/device', '_csrf_token' => 'bad',
        ]), []);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testUnsubscribeRemovesTheDevice(): void
    {
        $this->subscriptionRepository->create($this->userId, 'https://93.184.216.34/device', 'auth', 'p256dh');
        $token = $this->csrfToken();

        $response = $this->controller->unsubscribe($this->jsonRequest('DELETE', [
            'endpoint' => 'https://93.184.216.34/device', '_csrf_token' => $token,
        ]), []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame([], $this->subscriptionRepository->findByUserAccountId($this->userId));
    }

    /**
     * RBAC boundary: role_min identified — public visitor denied, identified allowed.
     */
    private function buildFrontController(): FrontController
    {
        $router = new Router();
        $router->addRoute('POST', '/api/push-subscription', PushSubscriptionController::class, 'subscribe', 'identified');

        $configFile = sys_get_temp_dir() . '/test_push_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $config = new AppConfig($configFile);

        $fc = new FrontController($router, $this->twig, $config);
        $fc->registerController(PushSubscriptionController::class, $this->controller);

        return $fc;
    }

    public function testPublicVisitorIsRedirectedToLogin(): void
    {
        AuthSession::logout();

        $response = $this->buildFrontController()->handle($this->jsonRequest('POST', ['_csrf_token' => 'x']));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location']);
    }

    public function testIdentifiedUserIsAllowedThrough(): void
    {
        $token = $this->csrfToken();

        $response = $this->buildFrontController()->handle($this->jsonRequest('POST', [
            'endpoint' => 'https://93.184.216.34/device', 'auth_key' => 'auth', 'p256dh_key' => 'p256dh', '_csrf_token' => $token,
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }
}
