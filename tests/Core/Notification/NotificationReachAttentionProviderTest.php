<?php

declare(strict_types=1);

namespace Tests\Core\Notification;

use Core\Alert\OperationalAlertService;
use Core\Attention\AttentionPoint;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationReachAttentionProvider;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The attention point that says an operational alert reaches nobody
 * (issue #1579): every active superadmin has switched every channel of
 * the type off, or none is left active, and the alert would trip in
 * silence.
 *
 * Over the real notification service, so the point and the send apply
 * the one rule `recipientsForType()` applies — role, deactivation and
 * channels.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class NotificationReachAttentionProviderTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private NotificationPreferenceRepository $preferences;
    private NotificationReachAttentionProvider $provider;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->preferences = new NotificationPreferenceRepository($this->pdo);

        $service = new NotificationService(
            new NotificationRepository($this->pdo, $this->encryption),
            new PushSubscriptionRepository($this->pdo, $this->encryption),
            $this->preferences,
            $this->createStub(WebPush::class),
            new SettingService(new SettingRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            new RoleResolver(new MemberYearRepository($this->pdo), $this->encryption, $this->pdo),
            new ScoutYearService($this->pdo)
        );
        $this->provider = new NotificationReachAttentionProvider($service);
    }

    private function account(bool $superAdmin, bool $active = true): int
    {
        $email = 'user_' . uniqid() . '@test.example';
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_accounts (email_encrypted, email_blind_index, is_super_admin, is_active) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([
            $this->encryption->encrypt($email, 'user_accounts.email'),
            $this->encryption->blindIndex($email, 'email'),
            $superAdmin ? 1 : 0,
            $active ? 1 : 0,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function switchEverythingOff(int $userAccountId, string $typeId): void
    {
        foreach (['in_app', 'push', 'email'] as $channel) {
            $this->preferences->setChannel($userAccountId, $typeId, $channel, false);
        }
    }

    /** @return string[] */
    private function titles(): array
    {
        return array_map(static fn(AttentionPoint $p): string => $p->title, $this->provider->collect(1));
    }

    public function testNothingIsSaidWhileASuperadminReceivesBothAlerts(): void
    {
        $this->account(superAdmin: true);

        $this->assertSame([], $this->provider->collect(1));
    }

    /**
     * One channel is enough: « Site » and push off, e-mail on, and the
     * alert still reaches somebody.
     */
    public function testASingleChannelLeftOnIsEnough(): void
    {
        $superadmin = $this->account(superAdmin: true);
        $this->preferences->setChannel($superadmin, OperationalAlertService::TYPE_DEFAULT, 'in_app', false);
        $this->preferences->setChannel($superadmin, OperationalAlertService::TYPE_DEFAULT, 'push', false);

        $this->assertSame([], $this->provider->collect(1));
    }

    public function testTheOnlySuperadminSwitchingEveryChannelOffRaisesAnUrgentPoint(): void
    {
        $superadmin = $this->account(superAdmin: true);
        $this->switchEverythingOff($superadmin, OperationalAlertService::TYPE_DEFAULT);

        $points = $this->provider->collect(1);

        $this->assertCount(1, $points);
        $this->assertSame('« Alerte opérationnelle » n\'atteint plus personne', $points[0]->title);
        $this->assertSame(AttentionPoint::SEVERITY_URGENT, $points[0]->severity);
        $this->assertSame('/notifications/preferences', $points[0]->actionUrl);
    }

    /** A deactivated superadmin does not count as somebody the alert reaches. */
    public function testADeactivatedSuperadminDoesNotCount(): void
    {
        $this->account(superAdmin: true, active: false);
        // An ordinary member receives nothing of it either: role_min holds.
        $this->account(superAdmin: false);

        $this->assertCount(2, $this->titles(), 'Both operational alert types reach nobody.');
    }

    /** A second superadmin who still receives it is enough to stay silent. */
    public function testAnotherSuperadminStillReceivingItKeepsThePageSilent(): void
    {
        $muted = $this->account(superAdmin: true);
        $this->switchEverythingOff($muted, OperationalAlertService::TYPE_DEFAULT);
        $this->account(superAdmin: true);

        $this->assertSame([], $this->provider->collect(1));
    }

    /** Push left on alone with no device: the switch is on, nothing would arrive. */
    public function testPushAloneWithoutADeviceRaisesThePoint(): void
    {
        $superadmin = $this->account(superAdmin: true);
        $this->preferences->setChannel($superadmin, OperationalAlertService::TYPE_DEFAULT, 'in_app', false);
        $this->preferences->setChannel($superadmin, OperationalAlertService::TYPE_DEFAULT, 'email', false);

        $this->assertSame(['« Alerte opérationnelle » n\'atteint plus personne'], $this->titles());
    }

    public function testPushAloneWithADeviceKeepsThePageSilent(): void
    {
        $superadmin = $this->account(superAdmin: true);
        $this->preferences->setChannel($superadmin, OperationalAlertService::TYPE_DEFAULT, 'in_app', false);
        $this->preferences->setChannel($superadmin, OperationalAlertService::TYPE_DEFAULT, 'email', false);
        (new PushSubscriptionRepository($this->pdo, $this->encryption))->create(
            $superadmin,
            'https://93.184.216.34/send/' . uniqid(),
            'auth-key',
            'p256dh-key',
            'Téléphone'
        );

        $this->assertSame([], $this->provider->collect(1));
    }
}
