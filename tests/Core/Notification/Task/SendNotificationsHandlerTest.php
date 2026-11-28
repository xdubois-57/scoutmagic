<?php

declare(strict_types=1);

namespace Tests\Core\Notification\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Notification\Task\SendNotificationsHandler;
use Core\Notification\VapidKeyPairFactory;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\DatabaseTestHelper;

/**
 * The push handler's time budget holds while one account's devices are
 * being sent to (issue #1529).
 *
 * The real WebPush sends here — encryption, VAPID, one request per device —
 * through a PSR-18 client that answers every request « 201 Created » after
 * ten simulated seconds: what a push service at the end of a slow route
 * costs, without the suite waiting for it. The handler reads the same
 * simulated clock. Budget 20 s, ten seconds per device: a run sends two
 * devices and stops, whatever the number of devices.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SendNotificationsHandlerTest extends TestCase
{
    private const SECONDS_PER_DEVICE = 10.0;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private NotificationRepository $notifications;
    private PushSubscriptionRepository $subscriptions;
    private float $now = 1_000_000.0;
    /** @var list<string> */
    private array $sentTo = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->notifications = new NotificationRepository($this->pdo, $this->encryption);
        $this->subscriptions = new PushSubscriptionRepository($this->pdo, $this->encryption);
    }

    public function testAnAccountWhoseDevicesAreAllSlowIsSentWithinTheBudget(): void
    {
        [$notificationId] = $this->accountWithSlowDevices(5);
        $started = $this->now;

        $this->handler()->handle(['notification_ids' => [$notificationId]], $this->context());

        $this->assertCount(2, $this->sentTo, 'Two devices fit in 20 s at 10 s each; the third waits.');
        $this->assertLessThanOrEqual(
            20.0 + self::SECONDS_PER_DEVICE,
            $this->now - $started,
            'A run overshoots its budget by one device at most.'
        );
    }

    /**
     * The devices the budget did not reach are rescheduled — named, so the
     * follow-up sends to them and to them only — and three runs reach all
     * five devices exactly once.
     */
    public function testTheDevicesNotReachedAreSentByTheFollowUpsAndNoDeviceTwice(): void
    {
        [$notificationId, $deviceIds] = $this->accountWithSlowDevices(5);

        $this->handler()->handle(['notification_ids' => [$notificationId]], $this->context());
        $followUp = $this->takeFollowUp();
        $this->assertSame([$notificationId], $followUp['notification_ids']);
        $this->assertSame(
            [['notification_id' => $notificationId, 'subscription_ids' => array_slice($deviceIds, 2)]],
            $followUp['devices']
        );

        $this->handler()->handle($followUp, $this->context());
        $followUp = $this->takeFollowUp();
        $this->assertSame(
            [['notification_id' => $notificationId, 'subscription_ids' => array_slice($deviceIds, 4)]],
            $followUp['devices']
        );

        $this->handler()->handle($followUp, $this->context());
        $this->assertNull($this->takeFollowUp(), 'Every device reached: nothing left to reschedule.');

        $sent = $this->sentTo;
        sort($sent);
        $expected = array_map(static fn (int $i): string => 'https://93.184.216.34/device-' . $i, range(0, 4));
        $this->assertSame($expected, $sent);
    }

    /**
     * The notifications after the one cut off midway are rescheduled
     * whole, and carry no device list of their own.
     */
    public function testTheNotificationsNotStartedAreRescheduledWhole(): void
    {
        [$first] = $this->accountWithSlowDevices(3);
        $userId = (int) $this->pdo->query('SELECT user_account_id FROM push_subscriptions LIMIT 1')->fetchColumn();
        $second = $this->notifications->create($userId, null, 'core.system', 'Deux', 'Corps', null);

        $this->handler()->handle(['notification_ids' => [$first, $second]], $this->context());

        $followUp = $this->takeFollowUp();
        $this->assertSame([$first, $second], $followUp['notification_ids']);
        $this->assertCount(1, $followUp['devices']);
        $this->assertSame($first, $followUp['devices'][0]['notification_id']);
    }

    /**
     * @return array{0: int, 1: list<int>} the notification id, and the
     *         device ids in the order they were registered
     */
    private function accountWithSlowDevices(int $count): array
    {
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $userId = (int) $this->pdo->lastInsertId();

        // A real P-256 public key is what the encryption needs as p256dh;
        // a VAPID public key is one.
        $deviceKey = VapidKeyPairFactory::createValid()['publicKey'];
        $deviceIds = [];
        for ($i = 0; $i < $count; $i++) {
            $deviceIds[] = $this->subscriptions->create(
                $userId,
                'https://93.184.216.34/device-' . $i,
                rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
                $deviceKey
            );
        }

        return [$this->notifications->create($userId, null, 'core.system', 'Titre', 'Corps', null), $deviceIds];
    }

    private function handler(): SendNotificationsHandler
    {
        return new SendNotificationsHandler(fn (): float => $this->now);
    }

    private function context(): TaskContext
    {
        $vapid = VapidKeyPairFactory::createValid();
        $client = new class ($this) implements ClientInterface {
            public function __construct(private SendNotificationsHandlerTest $test)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->test->deviceAnswered((string) $request->getUri());

                return new Response(201);
            }
        };
        $webPush = new WebPush(
            ['VAPID' => [
                'subject' => 'mailto:unite@example.org',
                'publicKey' => $vapid['publicKey'],
                'privateKey' => $vapid['privateKey'],
            ]],
            [],
            $client
        );
        $settings = new SettingService(new SettingRepository($this->pdo));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $service = new NotificationService(
            $this->notifications,
            $this->subscriptions,
            new NotificationPreferenceRepository($this->pdo),
            $webPush,
            $settings,
            $journal,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $accounts
        );

        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            $journal,
            $settings,
            $accounts,
            sys_get_temp_dir(),
            $service
        );
    }

    /**
     * The simulated push service: one device answered, ten seconds later.
     */
    public function deviceAnswered(string $endpoint): void
    {
        $this->now += self::SECONDS_PER_DEVICE;
        $this->sentTo[] = $endpoint;
    }

    /**
     * The follow-up the run scheduled, removed as the scheduler would once
     * it picks it up — or null when there is none.
     *
     * @return array<string, mixed>|null
     */
    private function takeFollowUp(): ?array
    {
        $row = $this->pdo
            ->query("SELECT id, payload FROM scheduled_actions WHERE task_key = 'send_notifications' ORDER BY id")
            ->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $this->pdo->prepare('DELETE FROM scheduled_actions WHERE id = ?')->execute([$row['id']]);
        $payload = json_decode((string) $row['payload'], true);
        $this->assertIsArray($payload);

        return $payload;
    }
}
