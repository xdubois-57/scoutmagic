<?php

declare(strict_types=1);

namespace Tests\Core\Notification;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Issue #1496: « pourquoi je n'ai pas reçu la notification ? » — a push
 * pass says what it did in one line, says so louder when the push service
 * turns everything away, and says once that it has no client to send with.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class PushPassJournalTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private NotificationRepository $notifications;
    private PushSubscriptionRepository $subscriptions;
    private WebPush $webPush;
    private NotificationService $service;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->notifications = new NotificationRepository($this->pdo, $this->encryption);
        $this->subscriptions = new PushSubscriptionRepository($this->pdo, $this->encryption);
        $this->webPush = $this->createMock(WebPush::class);
        $this->service = $this->serviceWith($this->webPush);
    }

    private function serviceWith(?WebPush $webPush, ?JournalService $journal = null): NotificationService
    {
        return new NotificationService(
            $this->notifications,
            $this->subscriptions,
            new NotificationPreferenceRepository($this->pdo),
            $webPush,
            new SettingService(new SettingRepository($this->pdo)),
            $journal ?? new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption)
        );
    }

    public function testAPassWithOneDeliveryOneRefusalAndOneGoneSubscriptionSaysAllThree(): void
    {
        $userId = $this->createUserAccount();
        $good = $this->device($userId, 'good');
        $refused = $this->device($userId, 'refused');
        $gone = $this->device($userId, 'gone');
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);
        $this->libraryAnswers([
            'good' => [true, false, 201],
            'refused' => [false, false, 503],
            'gone' => [false, true, 410],
        ]);

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame(
            [['delivered' => 1, 'refused' => 1, 'subscriptions_removed' => 1]],
            $this->journalContexts('push_pass_summary')
        );
        $this->assertNull($this->subscriptions->findById($gone));
        $this->assertNotNull($this->subscriptions->findById($good));
        $this->assertNotNull($this->subscriptions->findById($refused));
        $this->assertSame([], $this->journalContexts('push_refused_widely'), 'one refusal is a device, not the site');
    }

    /**
     * Outside a pass — notify() — there is no tally, and an expired
     * subscription must still be removed (review of #1729: the deletion once
     * sat inside a null-safe call and never ran there).
     */
    public function testAnExpiredSubscriptionIsRemovedEvenOutsideAPass(): void
    {
        $userId = $this->createUserAccount();
        $gone = $this->device($userId, 'gone');
        $this->libraryAnswers(['gone' => [false, true, 410]]);

        $this->service->notify($userId, 'Titre', 'Corps');

        $this->assertNull($this->subscriptions->findById($gone));
        $this->assertSame([], $this->journalContexts('push_pass_summary'), 'notify() is not a pass');
    }

    public function testAPassOfSeveralNotificationsWritesOneLine(): void
    {
        $userId = $this->createUserAccount();
        $this->device($userId, 'good');
        $first = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);
        $second = $this->notifications->create($userId, null, 'core.system', 'C', 'D', null);
        $this->libraryAnswers(['good' => [true, false, 201]]);

        $this->service->sendPushForNotifications([$first, $second], fn() => true);

        $this->assertCount(1, $this->journalContexts('push_pass_summary'));
    }

    public function testAPassWithNothingToSendSaysNothing(): void
    {
        $userId = $this->createUserAccount();
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame([], $this->journalContexts('push_pass_summary'));
    }

    public function testAPassWhereEveryDeviceIsRefusedRaisesTheWarning(): void
    {
        $userId = $this->createUserAccount();
        foreach (['a', 'b', 'c'] as $name) {
            $this->device($userId, $name);
        }
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);
        $this->libraryAnswers(['a' => [false, false, 403], 'b' => [false, false, 403], 'c' => [false, false, 401]]);

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame(
            [['refused' => 3, 'attempted' => 3, 'status' => 403]],
            $this->journalContexts('push_refused_widely')
        );
        $this->assertSame('warning', $this->journalLevel('push_refused_widely'));
        $this->assertSame([['delivered' => 0, 'refused' => 3, 'subscriptions_removed' => 0]], $this->journalContexts('push_pass_summary'));
    }

    /** One phone that refuses three notifications of a pass is one device, not the site (review of #1729). */
    public function testOneDeviceRefusingSeveralNotificationsIsNotAWideRefusal(): void
    {
        $userId = $this->createUserAccount();
        $this->device($userId, 'only');
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = $this->notifications->create($userId, null, 'core.system', 'A' . $i, 'B', null);
        }
        $this->webPush->method('flush')->willReturnCallback(function (): \Generator {
            $report = $this->createStub(MessageSentReport::class);
            $report->method('getEndpoint')->willReturn('https://93.184.216.34/only');
            $report->method('isSuccess')->willReturn(false);
            $report->method('isSubscriptionExpired')->willReturn(false);
            $report->method('getResponse')->willReturn(new Response(503));
            yield $report;
        });

        $this->service->sendPushForNotifications($ids, fn() => true);

        $this->assertSame([], $this->journalContexts('push_refused_widely'));
        $this->assertSame(
            [['delivered' => 0, 'refused' => 1, 'subscriptions_removed' => 0]],
            $this->journalContexts('push_pass_summary')
        );
    }

    /** A database failing under recordSuccess() must not take the delivery out of the summary (review of #1729). */
    public function testADeliveryIsCountedEvenWhenTheBookkeepingAfterItFails(): void
    {
        $userId = $this->createUserAccount();
        $this->device($userId, 'good');
        foreach (['a', 'b', 'c'] as $name) {
            $this->device($userId, $name);
        }
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);
        $this->libraryAnswers([
            'a' => [false, false, 503],
            'b' => [false, false, 503],
            'c' => [false, false, 503],
            'good' => [true, false, 201],
        ]);
        // recordSuccess() throws for the device that was reached.
        $subscriptions = $this->createMock(PushSubscriptionRepository::class);
        $subscriptions->method('findByUserAccountId')
            ->willReturn($this->subscriptions->findByUserAccountId($userId));
        $subscriptions->method('recordSuccess')->willThrowException(new \RuntimeException('database gone'));
        $service = new NotificationService(
            $this->notifications,
            $subscriptions,
            new NotificationPreferenceRepository($this->pdo),
            $this->webPush,
            new SettingService(new SettingRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption)
        );

        try {
            $service->sendPushForNotifications([$notificationId], fn() => true);
            $this->fail('The bookkeeping failure must reach the caller.');
        } catch (\RuntimeException) {
            // expected: deliverNow() reschedules
        }

        $this->assertSame([], $this->journalContexts('push_refused_widely'), 'a device was reached');
        $this->assertSame(
            [['delivered' => 1, 'refused' => 3, 'subscriptions_removed' => 0]],
            $this->journalContexts('push_pass_summary')
        );
    }

    /** The « already said » marker is kept only when the line was stored (review of #1729). */
    public function testTheClientMarkerIsRestoredWhenItsJournalLineCannotBeWritten(): void
    {
        $userId = $this->createUserAccount();
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);
        // A journal that refuses this one line, on whatever engine the suite runs on.
        $failing = new class (new JournalRepository($this->pdo)) extends JournalService {
            public bool $down = true;

            public function log(
                string $category,
                string $type,
                string $level,
                string $description,
                array $context = [],
                ?int $userId = null
            ): void {
                if ($this->down && $type === 'push_client_unavailable') {
                    throw new \RuntimeException('journal down');
                }
                parent::log($category, $type, $level, $description, $context, $userId);
            }
        };

        $this->serviceWith(null, $failing)->sendPushForNotifications([$notificationId], fn() => true);
        $this->assertSame([], $this->journalContexts('push_client_unavailable'));

        $failing->down = false;
        $this->serviceWith(null, $failing)->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame(
            [['error_class' => 'not_configured']],
            $this->journalContexts('push_client_unavailable'),
            'the next pass says it, because the first one did not'
        );
    }

    public function testNoWarningWhenAtLeastOneDeviceWasReached(): void
    {
        $userId = $this->createUserAccount();
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->device($userId, $name);
        }
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);
        $this->libraryAnswers([
            'a' => [true, false, 201],
            'b' => [false, false, 403],
            'c' => [false, false, 403],
            'd' => [false, false, 403],
        ]);

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame([], $this->journalContexts('push_refused_widely'));
    }

    /** The refusal that completes the removal rule: the line counts the refusal and the removal. */
    public function testARefusalThatCrossesTheFailureThresholdCountsTheRemoval(): void
    {
        $userId = $this->createUserAccount();
        $deviceId = $this->device($userId, 'tired');
        $this->pdo->prepare('UPDATE push_subscriptions SET failure_count = ?, first_failure_at = ? WHERE id = ?')
            ->execute([PushSubscriptionRepository::FAILURE_THRESHOLD - 1, '2020-01-01 00:00:00', $deviceId]);
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);
        $this->libraryAnswers(['tired' => [false, false, 500]]);

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertNull($this->subscriptions->findById($deviceId));
        $this->assertSame(
            [['delivered' => 0, 'refused' => 1, 'subscriptions_removed' => 1]],
            $this->journalContexts('push_pass_summary')
        );
    }

    /**
     * Devices whose stored keys cannot be decoded never reach the push
     * service: they have their own line, and must not pass for the site
     * being refused (review of #1729).
     */
    public function testDevicesWithUndecodableKeysAreNotTakenForAWideRefusal(): void
    {
        $userId = $this->createUserAccount();
        foreach (['a', 'b', 'c'] as $name) {
            $this->subscriptions->create($userId, 'https://93.184.216.34/' . $name, 'bad-auth', 'bad-p256dh');
        }
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);
        $this->webPush->method('flush')->willReturnCallback(function (): \Generator {
            throw new \RuntimeException('library refused');
            yield; // @phpstan-ignore deadCode.unreachable
        });

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertCount(3, $this->journalContexts('push_subscription_unusable'));
        $this->assertSame([], $this->journalContexts('push_refused_widely'));
        $this->assertSame([], $this->journalContexts('push_pass_summary'), 'nothing was sent, nothing was refused');
    }

    public function testNothingThePassSaysNamesAnEndpointOrADevice(): void
    {
        $userId = $this->createUserAccount();
        $this->device($userId, 'secret-device');
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);
        $this->libraryAnswers(['secret-device' => [false, false, 500]]);

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $lines = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE event_type LIKE 'push_%'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotSame([], $lines);
        foreach ($lines as $line) {
            $this->assertStringNotContainsString('secret-device', $line['description'] . $line['context']);
            $this->assertStringNotContainsString('93.184.216.34', $line['description'] . $line['context']);
        }
    }

    public function testAMissingPushClientIsSaidOnceHoweverManyPassesFindItMissing(): void
    {
        $userId = $this->createUserAccount();
        $this->device($userId, 'good');
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);

        // A fresh service each time is what each cron pass is.
        for ($i = 0; $i < 10; $i++) {
            $this->serviceWith(null)->sendPushForNotifications([$notificationId], fn() => true);
        }

        $this->assertSame([['error_class' => 'not_configured']], $this->journalContexts('push_client_unavailable'));
        $this->assertSame('warning', $this->journalLevel('push_client_unavailable'));
    }

    public function testTheExceptionClassOfAFailedConstructionIsTheReason(): void
    {
        $service = $this->serviceWith(null);
        $service->setPushClientFailure(new \InvalidArgumentException('Invalid public key'));
        $notificationId = $this->notifications->create($this->createUserAccount(), null, 'core.system', 'A', 'B', null);

        $service->sendPushForNotifications([$notificationId], fn() => true);
        $service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame([['error_class' => \InvalidArgumentException::class]], $this->journalContexts('push_client_unavailable'));
    }

    public function testAClientThatWorksAgainIsSaidMissingAgainTheNextTimeItBreaks(): void
    {
        $userId = $this->createUserAccount();
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);
        $this->webPush->method('flush')->willReturn((function () { return; yield; })());

        $this->serviceWith(null)->sendPushForNotifications([$notificationId], fn() => true);
        $this->service->sendPushForNotifications([$notificationId], fn() => true);
        $this->serviceWith(null)->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertCount(2, $this->journalContexts('push_client_unavailable'));
    }

    public function testAFailureToKeepTheClientStateNeverBreaksThePass(): void
    {
        $this->pdo->exec('DROP TABLE settings');
        $userId = $this->createUserAccount();
        $notificationId = $this->notifications->create($userId, null, 'core.system', 'A', 'B', null);

        $progress = $this->serviceWith(null)->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame([$notificationId], $progress->attempted);
    }

    private function createUserAccount(): int
    {
        $email = 'user_' . uniqid() . '@test.example';
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([
            $this->encryption->encrypt($email, 'user_accounts.email'),
            $this->encryption->blindIndex($email, 'email'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function device(int $userId, string $name): int
    {
        return $this->subscriptions->create(
            $userId,
            'https://93.184.216.34/' . $name,
            \Base64Url\Base64Url::encode(str_repeat("\x01", 16)),
            \Tests\Support\PushKeys::p256dh()
        );
    }

    /**
     * What the push service answers, device by device: success, gone, status.
     *
     * @param array<string, array{0: bool, 1: bool, 2: int}> $answers
     */
    private function libraryAnswers(array $answers): void
    {
        $this->webPush->method('flush')->willReturnCallback(function () use ($answers): \Generator {
            foreach ($answers as $name => [$success, $expired, $status]) {
                $report = $this->createStub(MessageSentReport::class);
                $report->method('getEndpoint')->willReturn('https://93.184.216.34/' . $name);
                $report->method('isSuccess')->willReturn($success);
                $report->method('isSubscriptionExpired')->willReturn($expired);
                $report->method('getResponse')->willReturn(new Response($status));
                yield $report;
            }
        });
    }

    /** @return list<array<string, mixed>> */
    private function journalContexts(string $type): array
    {
        $stmt = $this->pdo->prepare('SELECT context FROM event_log WHERE event_type = ? ORDER BY id');
        $stmt->execute([$type]);

        return array_map(
            static fn (string $json): array => (array) json_decode($json, true),
            $stmt->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    private function journalLevel(string $type): string
    {
        $stmt = $this->pdo->prepare('SELECT level FROM event_log WHERE event_type = ? ORDER BY id LIMIT 1');
        $stmt->execute([$type]);

        return (string) $stmt->fetchColumn();
    }
}
