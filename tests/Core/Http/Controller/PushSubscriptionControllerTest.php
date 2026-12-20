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

    /** A browser's `auth` secret: 16 octets, unpadded base64url. */
    private static function authKey(): string
    {
        return \Base64Url\Base64Url::encode(str_repeat("\x01", 16));
    }

    /** A browser's `p256dh` key: an uncompressed point, 65 octets from `0x04`. */
    private static function p256dhKey(): string
    {
        return \Base64Url\Base64Url::encode("\x04" . str_repeat("\x02", 64));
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

    /**
     * Keys the library cannot decode would not fail this device alone — it
     * prepares a whole batch before sending any request of it, so they fail
     * every notification sent alongside (issue #1313). They are refused when
     * the device subscribes, each key on its own, and nothing is stored.
     *
     * @return array<string, array{string, string}>
     */
    public static function unusableKeys(): array
    {
        $auth = \Base64Url\Base64Url::encode(str_repeat("\x01", 16));
        $point = \Base64Url\Base64Url::encode("\x04" . str_repeat("\x02", 64));

        return [
            'auth is not base64url' => ['not base64 !!', $point],
            'p256dh is not base64url' => [$auth, 'not base64 !!'],
            'auth is too short' => [\Base64Url\Base64Url::encode(str_repeat("\x01", 15)), $point],
            'auth is too long' => [\Base64Url\Base64Url::encode(str_repeat("\x01", 17)), $point],
            'p256dh is too short' => [$auth, \Base64Url\Base64Url::encode("\x04" . str_repeat("\x02", 63))],
            'p256dh is too long' => [$auth, \Base64Url\Base64Url::encode("\x04" . str_repeat("\x02", 65))],
            'p256dh is not an uncompressed point' => [
                $auth,
                \Base64Url\Base64Url::encode("\x03" . str_repeat("\x02", 64)),
            ],
            'the keys are the old placeholders' => ['auth', 'p256dh'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableKeys')]
    public function testSubscribeRefusesKeysTheLibraryCouldNotDecode(string $auth, string $p256dh): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->subscribe($this->jsonRequest('POST', [
            'endpoint' => 'https://93.184.216.34/device',
            'auth_key' => $auth,
            'p256dh_key' => $p256dh,
            '_csrf_token' => $token,
        ]), []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertFalse($decoded['success']);
        $this->assertSame('Clés de notification invalides.', $decoded['error']);
        $this->assertSame([], $this->subscriptionRepository->findByUserAccountId($this->userId), 'nothing is stored');
        $this->assertStringNotContainsString($auth, $response->getBody(), 'a key is never echoed');
    }

    public function testSubscribeSucceeds(): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->subscribe($this->jsonRequest('POST', [
            'endpoint' => 'https://93.184.216.34/device',
            'auth_key' => self::authKey(),
            'p256dh_key' => self::p256dhKey(),
            '_csrf_token' => $token,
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
            'endpoint' => $endpoint,
            'auth_key' => self::authKey(),
            'p256dh_key' => self::p256dhKey(),
            '_csrf_token' => $this->csrfToken(),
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
            // Issue #1900: spellings cURL would decode into another name.
            'percent-escaped host' => ['https://%61.push-evil.example/device'],
            'circled letter host' => ['https://ⓐ.push-evil.example/device'],
            'ideographic full stop host' => ['https://a。push-evil.example/device'],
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
            'auth_key' => self::authKey(),
            'p256dh_key' => self::p256dhKey(),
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

    // ── Issue #1531: a new device is announced, a renewal is frictionless ──

    /** @var list<string> */
    private array $alertedAddresses = [];

    /**
     * A controller over a real account (the fixture's row has no readable
     * address) whose alerts are recorded.
     *
     * @return array{PushSubscriptionController, int}
     */
    private function controllerWithAlerts(?JournalService $journal = null, ?\Closure $send = null): array
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $users = new UserAccountRepository($this->pdo, $encryption);
        $holder = $users->create('titulaire@example.com');
        AuthSession::login($holder->id, $holder->email, 'identified');

        $this->alertedAddresses = [];
        $mailService = $this->createStub(\Core\Mail\MailService::class);
        $mailService->method('send')->willReturnCallback($send ?? function (string $to): void {
            $this->alertedAddresses[] = $to;
        });
        $journal ??= new JournalService(new JournalRepository($this->pdo));
        $notifications = \Tests\Core\Notification\NotificationServiceFactory::overTestDatabase($this->pdo, $encryption);
        $alerts = new \Core\Security\AccountSecurityAlertService(
            $users,
            $mailService,
            \Tests\Core\Mail\Template\EmailTemplateRendererFactory::overTestDatabase($this->pdo, $this->twig),
            'Unité Test',
            'https://unite.example',
            $journal
        );
        // The production budget: atomic slots (issue #1531).
        $alerts->setPushDeviceAlertSlots(new \Core\Security\SecurityAlertSlotRepository($this->pdo));
        $controller = new PushSubscriptionController(
            $this->twig,
            $notifications,
            $journal,
            new PushSubscriptionThrottle(new PushSubscriptionRequestLogRepository($this->pdo)),
            new \Core\Notification\PushDeviceRegistration($notifications, $journal, $this->pdo, $alerts)
        );

        return [$controller, $holder->id];
    }

    /**
     * @return array<string, mixed>
     */
    private function subscription(string $endpoint): array
    {
        return [
            'endpoint' => $endpoint,
            'auth_key' => self::authKey(),
            'p256dh_key' => self::p256dhKey(),
            '_csrf_token' => $this->csrfToken(),
        ];
    }

    /** @return list<array{level: string, context: string}> */
    private function subscriptionJournal(): array
    {
        return $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'push_subscription_created' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function testANewNotificationDeviceIsAnnouncedToItsHolder(): void
    {
        [$controller] = $this->controllerWithAlerts();

        $response = $controller->subscribe(
            $this->jsonRequest('POST', $this->subscription('https://93.184.216.34/a')),
            []
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['titulaire@example.com'], $this->alertedAddresses);
        $journal = $this->subscriptionJournal();
        $this->assertSame('security', $journal[0]['level']);
        $this->assertSame(['new_device' => true], json_decode($journal[0]['context'], true));
    }

    /**
     * The same browser registering its endpoint again — the switch turned
     * back on, a page re-sending what it holds — is not a new device: it
     * says nothing and keeps receiving.
     */
    public function testTheSameBrowserRegisteringAgainIsNotAnnounced(): void
    {
        [$controller, $holderId] = $this->controllerWithAlerts();
        $controller->subscribe($this->jsonRequest('POST', $this->subscription('https://93.184.216.34/a')), []);

        $controller->subscribe($this->jsonRequest('POST', $this->subscription('https://93.184.216.34/a')), []);

        $this->assertSame(['titulaire@example.com'], $this->alertedAddresses, 'announced once, not twice');
        $this->assertSame('info', $this->subscriptionJournal()[1]['level']);
        $this->assertCount(1, $this->subscriptionRepository->findByUserAccountId($holderId));
    }

    /**
     * No recent login is asked (issue #1531, left to the maintainer): a
     * browser whose push service handed it a new endpoint registers it
     * from a session signed in weeks ago, without anyone being asked to
     * sign in again — and keeps receiving notifications.
     */
    public function testARenewalFromAnOldSessionIsAcceptedWithoutAskingToSignInAgain(): void
    {
        [$controller, $holderId] = $this->controllerWithAlerts();
        $controller->subscribe($this->jsonRequest('POST', $this->subscription('https://93.184.216.34/old')), []);
        $_SESSION['_auth']['authenticated_at'] = time() - 30 * 86400;

        $response = $controller->subscribe(
            $this->jsonRequest('POST', $this->subscription('https://93.184.216.34/new')),
            []
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(json_decode($response->getBody(), true)['success']);
        $endpoints = array_map(
            static fn($subscription): string => $subscription->endpoint,
            $this->subscriptionRepository->findByUserAccountId($holderId)
        );
        $this->assertContains('https://93.184.216.34/new', $endpoints);
    }

    /**
     * Any public HTTPS address passes as an endpoint, so a stolen session
     * could register hundreds and bury the real alert: the holder is told
     * about the first PUSH_DEVICE_ALERTS_PER_WINDOW, the rest are still
     * registered and journaled, and each withheld alert is journaled.
     */
    public function testNewDeviceAlertsAreBoundedPerAccountAndTheRestJournaled(): void
    {
        [$controller, $holderId] = $this->controllerWithAlerts();
        $limit = \Core\Security\AccountSecurityAlertService::PUSH_DEVICE_ALERTS_PER_WINDOW;

        for ($i = 0; $i <= $limit + 1; $i++) {
            $response = $controller->subscribe(
                $this->jsonRequest('POST', $this->subscription('https://93.184.216.34/flood-' . $i)),
                []
            );
            $this->assertSame(200, $response->getStatusCode());
        }

        $this->assertCount($limit, $this->alertedAddresses, 'told, but not flooded');
        $this->assertCount($limit + 2, $this->subscriptionRepository->findByUserAccountId($holderId));
        $this->assertCount($limit + 2, array_filter(
            $this->subscriptionJournal(),
            static fn(array $row): bool => $row['level'] === 'security'
        ));
        $suppressed = $this->pdo->query(
            "SELECT level, context, user_account_id FROM event_log WHERE event_type = 'push_device_alert_suppressed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $suppressed);
        $this->assertSame('warning', $suppressed[0]['level']);
        $this->assertSame($holderId, (int) $suppressed[0]['user_account_id']);
        $this->assertSame(
            ['alerts_sent' => $limit, 'limit' => $limit, 'window_hours' => 24],
            json_decode((string) $suppressed[0]['context'], true)
        );
        $this->assertStringNotContainsString('93.184', (string) $suppressed[0]['context']);
    }

    public function testNewDeviceAlertsResumeOnceTheWindowHasPassed(): void
    {
        [$controller] = $this->controllerWithAlerts();
        $limit = \Core\Security\AccountSecurityAlertService::PUSH_DEVICE_ALERTS_PER_WINDOW;
        for ($i = 0; $i <= $limit; $i++) {
            $controller->subscribe(
                $this->jsonRequest('POST', $this->subscription('https://93.184.216.34/d-' . $i)),
                []
            );
        }
        $this->assertCount($limit, $this->alertedAddresses);

        $old = (new \DateTimeImmutable('-25 hours'))->format('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE event_log SET logged_at = ?')->execute([$old]);
        $this->pdo->prepare('UPDATE security_alert_slots SET claimed_at = ?')->execute([$old]);
        $controller->subscribe($this->jsonRequest('POST', $this->subscription('https://93.184.216.34/later')), []);

        $this->assertCount($limit + 1, $this->alertedAddresses);
    }

    /**
     * Another account's flood spends nothing of this one's budget, and a
     * re-registration of a known endpoint spends nothing either.
     */
    public function testTheBudgetIsPerAccountAndReRegistrationsDoNotSpendIt(): void
    {
        [$controller] = $this->controllerWithAlerts();
        $limit = \Core\Security\AccountSecurityAlertService::PUSH_DEVICE_ALERTS_PER_WINDOW;
        $journal = new JournalService(new JournalRepository($this->pdo));
        for ($i = 0; $i < 10; $i++) {
            $journal->log('core', 'push_subscription_created', 'security', 'x', [], $this->userId);
        }
        $controller->subscribe($this->jsonRequest('POST', $this->subscription('https://93.184.216.34/same')), []);
        for ($i = 0; $i < 5; $i++) {
            $controller->subscribe($this->jsonRequest('POST', $this->subscription('https://93.184.216.34/same')), []);
        }
        for ($i = 1; $i < $limit; $i++) {
            $controller->subscribe(
                $this->jsonRequest('POST', $this->subscription('https://93.184.216.34/n-' . $i)),
                []
            );
        }

        $this->assertCount($limit, $this->alertedAddresses);
    }

    /**
     * The budget counts alerts that reached the holder: a send that failed
     * spends nothing, and the next new device is announced again.
     */
    public function testAFailedAlertDoesNotSpendTheBudget(): void
    {
        $failing = true;
        [$controller] = $this->controllerWithAlerts(null, function (string $to) use (&$failing): void {
            if ($failing) {
                throw new \Core\Mail\MailException('relay down');
            }
            $this->alertedAddresses[] = $to;
        });
        $limit = \Core\Security\AccountSecurityAlertService::PUSH_DEVICE_ALERTS_PER_WINDOW;
        for ($i = 0; $i < $limit + 2; $i++) {
            $controller->subscribe(
                $this->jsonRequest('POST', $this->subscription('https://93.184.216.34/down-' . $i)),
                []
            );
        }
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'push_device_alert_sent'")
                ->fetchColumn()
        );

        $failing = false;
        $controller->subscribe($this->jsonRequest('POST', $this->subscription('https://93.184.216.34/up')), []);

        $this->assertSame(['titulaire@example.com'], $this->alertedAddresses);
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'push_device_alert_suppressed'")
                ->fetchColumn()
        );
    }

    /**
     * A journal that refuses the registration's own line must not cost the
     * holder their alert: the device is registered by then, and its next
     * registration would no longer be « new ».
     */
    public function testAJournalThatRefusesTheRegistrationLineStillLetsTheAlertLeave(): void
    {
        $repository = new class ($this->pdo) extends JournalRepository {
            public function insert(
                string $category,
                string $type,
                string $level,
                string $description,
                ?string $contextJson,
                ?int $userId,
                ?string $ipAddress = null
            ): void {
                if ($type === 'push_subscription_created') {
                    throw new \PDOException('journal down');
                }
                parent::insert($category, $type, $level, $description, $contextJson, $userId, $ipAddress);
            }
        };
        [$controller, $holderId] = $this->controllerWithAlerts(new JournalService($repository));

        $response = $controller->subscribe(
            $this->jsonRequest('POST', $this->subscription('https://93.184.216.34/a')),
            []
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['titulaire@example.com'], $this->alertedAddresses);
        $this->assertCount(1, $this->subscriptionRepository->findByUserAccountId($holderId));
    }

    /**
     * A slot store that fails fails OPEN, deliberately: the holder's alert
     * still leaves, unbudgeted — and the failure is journaled, so the
     * missing cap is seen rather than silent.
     */
    public function testABrokenSlotStoreStillAlertsAndSaysSo(): void
    {
        [$controller, $holderId] = $this->controllerWithAlerts();
        $this->pdo->exec('DROP TABLE security_alert_slots');

        $controller->subscribe($this->jsonRequest('POST', $this->subscription('https://93.184.216.34/a')), []);

        $this->assertSame(['titulaire@example.com'], $this->alertedAddresses);
        $row = $this->pdo->query(
            "SELECT level, context, user_account_id FROM event_log WHERE event_type = 'security_alert_slot_failed'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('warning', $row['level']);
        $this->assertSame($holderId, (int) $row['user_account_id']);
        $context = json_decode((string) $row['context'], true);
        $this->assertSame('push_device_added', $context['kind']);
        $this->assertSame($holderId, $context['user_account_id']);
        $this->assertSame(\PDOException::class, $context['error_class']);
    }

    /**
     * A device another account held on the same browser — a shared phone —
     * is new for the account that registers it now.
     */
    public function testAnEndpointAnotherAccountHeldIsNewForThisOne(): void
    {
        $this->subscriptionRepository->create($this->userId, 'https://93.184.216.34/shared', 'a', 'p', null);
        [$controller] = $this->controllerWithAlerts();

        $controller->subscribe($this->jsonRequest('POST', $this->subscription('https://93.184.216.34/shared')), []);

        $this->assertSame(['titulaire@example.com'], $this->alertedAddresses);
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
            'endpoint' => 'https://93.184.216.34/device',
            'auth_key' => self::authKey(),
            'p256dh_key' => self::p256dhKey(),
            '_csrf_token' => $token,
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }
}
