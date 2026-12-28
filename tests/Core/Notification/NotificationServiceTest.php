<?php

declare(strict_types=1);

namespace Tests\Core\Notification;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Notification\NotificationMailer;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\NotificationType;
use Core\Notification\PushSubscriptionRepository;
use Core\Notification\VapidKeyPairFactory;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
// This class builds its doubles once (in setUp() or a shared helper) and
// hands the same ones to every test: some tests set expectations on
// them, the others only need their answers, and PHPUnit would report
// each of those as a mock with no expectation (issue #665).
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class NotificationServiceTest extends TestCase
{
    private \PDO $pdo;
    private NotificationRepository $notificationRepository;
    private PushSubscriptionRepository $subscriptionRepository;
    private NotificationPreferenceRepository $preferenceRepository;
    private SchedulerRepository $schedulerRepository;
    private WebPush $webPush;
    private SettingService $settingService;
    private NotificationService $service;
    private UserAccountRepository $userAccountRepository;
    private EncryptionService $encryption;

    /** A type declared only for these tests via registerModuleTypes(). */
    private const TEST_TYPE = 'test_module.thing_happened';

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->notificationRepository = new NotificationRepository($this->pdo, $this->encryption);
        $this->subscriptionRepository = new PushSubscriptionRepository($this->pdo, $this->encryption);
        $this->preferenceRepository = new NotificationPreferenceRepository($this->pdo);
        $this->schedulerRepository = new SchedulerRepository($this->pdo);
        $this->webPush = $this->createMock(WebPush::class);
        $this->settingService = new SettingService(new SettingRepository($this->pdo));
        $this->userAccountRepository = new UserAccountRepository($this->pdo, $this->encryption);

        $this->service = new NotificationService(
            $this->notificationRepository,
            $this->subscriptionRepository,
            $this->preferenceRepository,
            $this->webPush,
            $this->settingService,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService($this->schedulerRepository),
            $this->userAccountRepository
        );

        $this->service->registerModuleTypes('test_module', [[
            'id' => self::TEST_TYPE,
            'label' => 'Chose arrivée',
            'description' => 'desc',
            'group' => 'Test',
            'role_min' => 'identified',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
        ]]);
    }

    private function createUserAccount(): int
    {
        $email = 'user_' . uniqid() . '@test.example';
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([$this->encryption->encrypt($email, 'user_accounts.email'), $this->encryption->blindIndex($email, 'email')]);

        return (int) $this->pdo->lastInsertId();
    }

    // --- notify() — Iteration 1 legacy path, unchanged behavior ---

    public function testNotifyCreatesANotificationRecordEvenWithNoSubscriptions(): void
    {
        $userId = $this->createUserAccount();
        $this->webPush->expects($this->never())->method('queueNotification');

        $this->service->notify($userId, 'Titre', 'Corps', '/some/path');

        $records = $this->notificationRepository->findByUserAccountId($userId);
        $this->assertCount(1, $records);
        $this->assertSame('Titre', $records[0]->title);
        $this->assertSame('core.system', $records[0]->typeId);
        $this->assertFalse($records[0]->isRead());
    }

    /**
     * Only a path of this site is stored as a notification's address
     * (#1274): every reader of it — the centre, the e-mail, the push — then
     * follows the site's own path or none.
     */
    public function testAnAddressThatIsNotAPathOfThisSiteIsNotStored(): void
    {
        $userId = $this->createUserAccount();

        $this->service->notify($userId, 'Externe', 'Corps', 'https://exemple.org/');
        $this->service->notify($userId, 'Relative', 'Corps', '//exemple.org');
        $this->service->dispatch(self::TEST_TYPE, [['userAccountId' => $userId, 'memberId' => null]], [
            'title' => 'Envoyée', 'body' => 'Corps', 'url' => 'javascript:alert(1)',
        ]);
        $this->service->notify($userId, 'Interne', 'Corps', '/calendrier/12');

        $urls = [];
        foreach ($this->notificationRepository->findByUserAccountId($userId) as $record) {
            $urls[$record->title] = $record->url;
        }
        ksort($urls);
        $this->assertSame(
            ['Envoyée' => null, 'Externe' => null, 'Interne' => '/calendrier/12', 'Relative' => null],
            $urls
        );
    }

    public function testNotifyQueuesAndFlushesForEveryRegisteredDevice(): void
    {
        $userId = $this->createUserAccount();
        $this->service->subscribe($userId, 'https://93.184.216.34/device-1', 'auth1', 'p256dh1');
        $this->service->subscribe($userId, 'https://93.184.216.34/device-2', 'auth2', 'p256dh2');

        $this->webPush->expects($this->exactly(2))->method('queueNotification');
        $this->webPush->method('flush')->willReturn((function () { return; yield; })());

        $this->service->notify($userId, 'Titre', 'Corps');
    }

    /**
     * Regression: an invalid VAPID config used to be an uncaught exception
     * straight out of WebPush's own constructor at the composition root,
     * taking down every single page load. $webPush is now nullable there
     * specifically so push delivery can degrade silently instead — this
     * proves that degradation actually holds for a subscribed device.
     */
    public function testNotifyNeverCrashesWithSubscribedDevicesWhenWebPushIsNull(): void
    {
        $service = new NotificationService(
            $this->notificationRepository,
            $this->subscriptionRepository,
            $this->preferenceRepository,
            null,
            $this->settingService,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService($this->schedulerRepository),
            $this->userAccountRepository
        );

        $userId = $this->createUserAccount();
        $service->subscribe($userId, 'https://93.184.216.34/device-1', 'auth1', 'p256dh1');

        $service->notify($userId, 'Titre', 'Corps');

        $records = $this->notificationRepository->findByUserAccountId($userId);
        $this->assertCount(1, $records);
    }

    /**
     * A title that is not valid UTF-8 — a module that cut a name in the
     * middle of a character — cannot become a push payload: no device is
     * sent anything, and the notification is still kept in the app.
     */
    public function testATitleThatIsNotUtf8IsKeptInTheAppAndPushedToNoDevice(): void
    {
        $userId = $this->createUserAccount();
        $this->service->subscribe($userId, 'https://93.184.216.34/device-1', 'auth1', 'p256dh1');
        $this->webPush->expects($this->never())->method('queueNotification');
        $this->webPush->expects($this->never())->method('flush');

        $this->service->notify($userId, "Inscription de Jos\xC3", 'Corps');

        $records = $this->notificationRepository->findByUserAccountId($userId);
        $this->assertCount(1, $records);
        $this->assertSame("Inscription de Jos\xC3", $records[0]->title);
    }

    /**
     * A payload no cut can bring under the limit — here an address as long
     * as the whole push — is the one the push library would refuse for
     * every device in turn. It is not pushed at all (a long BODY is cut
     * to fit instead, #1241, and then reaches the encryption: this test
     * once used one, and its fake keys made the library throw); `notify()`
     * does not fail, nothing is left queued, and the notification is kept.
     */
    public function testAPayloadThePushLibraryRefusesIsSkippedForEveryDevice(): void
    {
        $vapid = VapidKeyPairFactory::createValid();
        $webPush = new WebPush(['VAPID' => [
            'subject' => 'mailto:unite@example.org',
            'publicKey' => $vapid['publicKey'],
            'privateKey' => $vapid['privateKey'],
        ]]);
        $service = new NotificationService(
            $this->notificationRepository,
            $this->subscriptionRepository,
            $this->preferenceRepository,
            $webPush,
            $this->settingService,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService($this->schedulerRepository),
            $this->userAccountRepository
        );
        $userId = $this->createUserAccount();
        $service->subscribe($userId, 'https://93.184.216.34/device-1', 'auth1', 'p256dh1');
        $service->subscribe($userId, 'https://93.184.216.34/device-2', 'auth2', 'p256dh2');

        $service->notify($userId, 'Titre', 'Court.', '/' . str_repeat('x', 5000));

        $this->assertSame(0, $webPush->countPendingNotifications());
        $this->assertCount(1, $this->notificationRepository->findByUserAccountId($userId));
    }

    // --- registerModuleTypes()/getAllDeclaredTypes()/findType() ---

    public function testGetAllDeclaredTypesIncludesCoreAndModuleTypes(): void
    {
        $types = $this->service->getAllDeclaredTypes();
        $ids = array_map(fn(NotificationType $t) => $t->id, $types);

        $this->assertContains('core.backup_completed', $ids);
        $this->assertContains(self::TEST_TYPE, $ids);
    }

    public function testFindTypeReturnsNullForUndeclaredType(): void
    {
        $this->assertNull($this->service->findType('nope.does_not_exist'));
    }

    /**
     * Manual, superadmin-triggered "notify iOS users to reinstall" type
     * (Core\Http\Controller\SettingsController::notifyIosLogoUpdate(), see
     * ARCHITECTURE §8.23) — open to every identified account, since the
     * site has no way to know which accounts are actually on iOS.
     */
    public function testUnitLogoUpdatedIosTypeIsDeclaredAndOpenToEveryIdentifiedAccount(): void
    {
        $type = $this->service->findType('core.unit_logo_updated_ios');

        $this->assertNotNull($type);
        $this->assertSame('identified', $type->roleMin);
    }

    // --- dispatch() ---

    public function testDispatchRejectsAnUndeclaredType(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->dispatch('nope.undeclared', [], ['title' => 'T', 'body' => 'B']);
    }

    public function testDispatchCreatesOneNotificationPerRecipient(): void
    {
        $userA = $this->createUserAccount();
        $userB = $this->createUserAccount();

        $this->service->dispatch(self::TEST_TYPE, [
            ['userAccountId' => $userA, 'memberId' => null],
            ['userAccountId' => $userB, 'memberId' => null],
        ], ['title' => 'Titre', 'body' => 'Corps']);

        $this->assertCount(1, $this->notificationRepository->findByUserAccountId($userA));
        $this->assertCount(1, $this->notificationRepository->findByUserAccountId($userB));
    }

    /**
     * A send writes ONE journal line carrying how many accounts it reached
     * (issue #1451) — not one per recipient, which made an announcement to
     * 150 accounts 150 identical lines. No name, no address in it.
     */
    public function testADispatchToSeveralAccountsWritesOneJournalLineWithTheCount(): void
    {
        $accounts = [];
        for ($i = 0; $i < 5; $i++) {
            $accounts[] = ['userAccountId' => $this->createUserAccount(), 'memberId' => null];
        }

        $this->service->dispatch(self::TEST_TYPE, $accounts, ['title' => 'Titre', 'body' => 'Corps']);

        $this->assertSame(
            [['type_id' => self::TEST_TYPE, 'recipients' => 5]],
            $this->journalContexts('notification_sent')
        );
        $description = (string) $this->pdo->query(
            "SELECT description FROM event_log WHERE event_type = 'notification_sent'"
        )->fetchColumn();
        $this->assertSame('Notification envoyée à 5 compte(s)', $description);
    }

    /** Accounts, not rows: a parent notified for three children is one account. */
    public function testThreeMembersOfOneAccountCountAsOneAccount(): void
    {
        $members = [];
        foreach (['M1', 'M2', 'M3'] as $deskId) {
            $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('{$deskId}')");
            $members[] = (int) $this->pdo->lastInsertId();
        }
        $parent = $this->createUserAccount();

        $this->service->dispatch(self::TEST_TYPE, array_map(
            static fn (int $memberId): array => ['userAccountId' => $parent, 'memberId' => $memberId],
            $members
        ), ['title' => 'Titre', 'body' => 'Corps']);

        $this->assertCount(3, $this->notificationRepository->findByUserAccountId($parent));
        $this->assertSame(
            [['type_id' => self::TEST_TYPE, 'recipients' => 1]],
            $this->journalContexts('notification_sent')
        );
    }

    /**
     * A recipient that throws half-way does not erase the line of the rows
     * already written — nothing rolls them back — and the caller still
     * sees the failure.
     */
    public function testASendThatFailsHalfWayStillJournalsTheAccountsAlreadyReached(): void
    {
        $first = $this->createUserAccount();
        $second = $this->createUserAccount();
        $repository = new class ($this->pdo, $this->encryption) extends NotificationRepository {
            private int $calls = 0;

            public function create(
                int $userAccountId,
                ?int $memberId,
                string $typeId,
                string $title,
                string $body,
                ?string $url = null,
                bool $shownInCentre = true,
                ?string $senderKey = null
            ): int {
                if (++$this->calls === 2) {
                    throw new \PDOException('SQLSTATE[23000]: the member is gone');
                }

                return parent::create($userAccountId, $memberId, $typeId, $title, $body, $url, $shownInCentre);
            }
        };
        $service = new NotificationService(
            $repository,
            $this->subscriptionRepository,
            $this->preferenceRepository,
            $this->webPush,
            $this->settingService,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService($this->schedulerRepository),
            $this->userAccountRepository
        );
        $service->registerModuleTypes('test_module', [[
            'id' => self::TEST_TYPE,
            'label' => 'Chose arrivée',
            'description' => 'desc',
            'group' => 'Test',
            'role_min' => 'identified',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
        ]]);

        try {
            $service->dispatch(self::TEST_TYPE, [
                ['userAccountId' => $first, 'memberId' => null],
                ['userAccountId' => $second, 'memberId' => null],
            ], ['title' => 'Titre', 'body' => 'Corps']);
            $this->fail('A row the database refuses must reach the caller.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('the member is gone', $e->getMessage());
        }

        $this->assertCount(1, $this->notificationRepository->findByUserAccountId($first));
        $this->assertSame(
            [['type_id' => self::TEST_TYPE, 'recipients' => 1]],
            $this->journalContexts('notification_sent')
        );
    }

    /** A send every recipient was filtered out of reached nobody, and says nothing. */
    public function testADispatchThatReachedNobodyWritesNoJournalLine(): void
    {
        $this->service->dispatch(self::TEST_TYPE, [], ['title' => 'Titre', 'body' => 'Corps']);

        $this->assertSame([], $this->journalContexts('notification_sent'));
    }

    public function testDispatchCreatesASeparateNotificationPerMemberForTheSameAccount(): void
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D1')");
        $member1 = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D2')");
        $member2 = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D3')");
        $member3 = (int) $this->pdo->lastInsertId();

        $parent = $this->createUserAccount();

        $this->service->dispatch(self::TEST_TYPE, [
            ['userAccountId' => $parent, 'memberId' => $member1],
            ['userAccountId' => $parent, 'memberId' => $member2],
            ['userAccountId' => $parent, 'memberId' => $member3],
        ], ['title' => 'Titre', 'body' => 'Corps']);

        $records = $this->notificationRepository->findByUserAccountId($parent);
        $this->assertCount(3, $records);
        $memberIds = array_map(fn($r) => $r->memberId, $records);
        $this->assertEqualsCanonicalizing([$member1, $member2, $member3], $memberIds);
    }

    public function testDispatchNeverSchedulesPushForTheActorButStillCreatesTheirRow(): void
    {
        $actor = $this->createUserAccount();
        $other = $this->createUserAccount();

        $this->service->dispatch(self::TEST_TYPE, [
            ['userAccountId' => $actor, 'memberId' => null],
            ['userAccountId' => $other, 'memberId' => null],
        ], ['title' => 'Titre', 'body' => 'Corps'], $actor);

        $this->assertCount(1, $this->notificationRepository->findByUserAccountId($actor));

        $scheduled = $this->schedulerRepository->findByModuleAndTaskKey('core', 'send_notifications', 10);
        $this->assertCount(1, $scheduled);
        $payload = json_decode((string) $scheduled[0]['payload'], true);
        $ids = $payload['notification_ids'];
        $otherNotificationId = $this->notificationRepository->findByUserAccountId($other)[0]->id;
        $this->assertSame([$otherNotificationId], $ids);
    }

    public function testDispatchSkipsARecipientBelowTheTypesRoleMin(): void
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $scoutYearId = (int) $this->pdo->lastInsertId();

        // A type requiring "chief" — a plain identified member must be skipped.
        $this->service->registerModuleTypes('test_module', [[
            'id' => 'test_module.chief_only',
            'label' => 'L', 'description' => 'D', 'group' => 'G', 'role_min' => 'chief',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
        ]]);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $roleResolver = new RoleResolver($memberYearRepo, $encryption, $this->pdo);
        $scoutYearService = new \Core\Config\ScoutYearService($this->pdo);

        $service = new NotificationService(
            $this->notificationRepository,
            $this->subscriptionRepository,
            $this->preferenceRepository,
            $this->webPush,
            $this->settingService,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService($this->schedulerRepository),
            $this->userAccountRepository,
            $roleResolver,
            $scoutYearService
        );
        $service->registerModuleTypes('test_module', [[
            'id' => 'test_module.chief_only',
            'label' => 'L', 'description' => 'D', 'group' => 'G', 'role_min' => 'chief',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
        ]]);

        // No linked member_year at all for this account => resolves to "identified".
        $userId = $this->createUserAccount();

        $service->dispatch('test_module.chief_only', [
            ['userAccountId' => $userId, 'memberId' => null],
        ], ['title' => 'T', 'body' => 'B']);

        $this->assertCount(0, $this->notificationRepository->findByUserAccountId($userId));
    }

    /**
     * Real production bug: a user_accounts row whose email_encrypted
     * predates a master key rotation (or is otherwise corrupted) throws
     * Core\Security\DecryptionException from findById() — dispatch()'s
     * own role re-check must swallow that for the one affected recipient
     * rather than let it crash the whole request and block every other,
     * healthy recipient.
     */
    public function testDispatchSkipsAnUndecryptableAccountWithoutCrashingAndStillNotifiesOthers(): void
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $roleResolver = new RoleResolver($memberYearRepo, $encryption, $this->pdo);
        $scoutYearService = new \Core\Config\ScoutYearService($this->pdo);

        $service = new NotificationService(
            $this->notificationRepository,
            $this->subscriptionRepository,
            $this->preferenceRepository,
            $this->webPush,
            $this->settingService,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService($this->schedulerRepository),
            $this->userAccountRepository,
            $roleResolver,
            $scoutYearService
        );
        $service->registerModuleTypes('test_module', [[
            'id' => 'test_module.for_everyone',
            'label' => 'L', 'description' => 'D', 'group' => 'G', 'role_min' => 'identified',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
        ]]);

        // A row whose ciphertext can never decrypt under this key — same
        // shape as an account whose data predates a master key rotation.
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([random_bytes(40), bin2hex(random_bytes(32))]);
        $corruptedUserId = (int) $this->pdo->lastInsertId();

        $healthyUserId = $this->createUserAccount();
        // An account that can still sign in: without it, issue #1915 skips it.
        $this->pdo->exec('UPDATE user_accounts SET is_super_admin = 1 WHERE id = ' . $healthyUserId);

        $service->dispatch('test_module.for_everyone', [
            ['userAccountId' => $corruptedUserId, 'memberId' => null],
            ['userAccountId' => $healthyUserId, 'memberId' => null],
        ], ['title' => 'T', 'body' => 'B']);

        $this->assertCount(0, $this->notificationRepository->findByUserAccountId($corruptedUserId));
        $this->assertCount(1, $this->notificationRepository->findByUserAccountId($healthyUserId));
    }

    /**
     * Issue #1915: an account that would be refused at the login page (its
     * address removed from the record, or its family gone) gets nothing from
     * a dispatch, and keeps no push device.
     */
    public function testAnAccountThatCanNoLongerSignInGetsNothingAndLosesItsPushDevices(): void
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) "
            . "VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $service = $this->serviceWithLoginGate();
        $goneId = $this->createUserAccount();
        $stillId = $this->createUserAccount();
        $this->pdo->exec('UPDATE user_accounts SET is_super_admin = 1 WHERE id = ' . $stillId);
        $this->subscriptionRepository->create($goneId, 'https://push.example/gone', 'auth', 'p256');
        $this->subscriptionRepository->create($stillId, 'https://push.example/still', 'auth', 'p256');

        $service->dispatch('test_module.for_everyone', [
            ['userAccountId' => $goneId, 'memberId' => null],
            ['userAccountId' => $stillId, 'memberId' => null],
        ], ['title' => 'T', 'body' => 'B']);

        $this->assertCount(0, $this->notificationRepository->findByUserAccountId($goneId));
        $this->assertCount(1, $this->notificationRepository->findByUserAccountId($stillId));
        $this->assertSame([$stillId], array_keys($this->subscriptionRepository->findUserAccountIdsWithSubscription()));
    }

    public function testTheDailySweepRemovesOnlyTheDevicesOfAccountsThatCanNoLongerSignIn(): void
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) "
            . "VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $service = $this->serviceWithLoginGate();
        $goneId = $this->createUserAccount();
        $stillId = $this->createUserAccount();
        $this->pdo->exec('UPDATE user_accounts SET is_super_admin = 1 WHERE id = ' . $stillId);
        $this->subscriptionRepository->create($goneId, 'https://push.example/gone', 'auth', 'p256');
        $this->subscriptionRepository->create($stillId, 'https://push.example/still', 'auth', 'p256');

        $this->assertSame(1, $service->pruneDevicesOfShutOutAccounts());
        $this->assertSame([$stillId], array_keys($this->subscriptionRepository->findUserAccountIdsWithSubscription()));
        $this->assertSame(0, $service->pruneDevicesOfShutOutAccounts());
    }

    private function serviceWithLoginGate(): NotificationService
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $service = new NotificationService(
            $this->notificationRepository,
            $this->subscriptionRepository,
            $this->preferenceRepository,
            $this->webPush,
            $this->settingService,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService($this->schedulerRepository),
            $this->userAccountRepository,
            new RoleResolver(new MemberYearRepository($this->pdo), $encryption, $this->pdo),
            new \Core\Config\ScoutYearService($this->pdo)
        );
        $service->registerModuleTypes('test_module', [[
            'id' => 'test_module.for_everyone',
            'label' => 'L', 'description' => 'D', 'group' => 'G', 'role_min' => 'identified',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
        ]]);

        return $service;
    }

    // --- channelEnabled() ---

    public function testChannelEnabledLockedOnIgnoresAnyPreference(): void
    {
        $type = new NotificationType('t', 'L', 'D', 'G', 'identified', ['in_app' => 'on', 'push' => 'on', 'email' => 'off']);
        $userId = $this->createUserAccount();
        $this->preferenceRepository->setChannel($userId, 't', 'push', false);

        $this->assertTrue($this->service->channelEnabled($userId, $type, 'push'));
    }

    public function testChannelEnabledLockedOffIgnoresAnyPreference(): void
    {
        $type = new NotificationType('t', 'L', 'D', 'G', 'identified', ['in_app' => 'on', 'push' => 'off', 'email' => 'off']);
        $userId = $this->createUserAccount();
        $this->preferenceRepository->setChannel($userId, 't', 'push', true);

        $this->assertFalse($this->service->channelEnabled($userId, $type, 'push'));
    }

    public function testChannelEnabledUsesMemberOverrideWhenSet(): void
    {
        $type = new NotificationType('t', 'L', 'D', 'G', 'identified', ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off']);
        $userId = $this->createUserAccount();
        $this->preferenceRepository->setChannel($userId, 't', 'push', false);

        $this->assertFalse($this->service->channelEnabled($userId, $type, 'push'));
    }

    public function testChannelEnabledFallsBackToTypeDefaultWhenNoPreference(): void
    {
        $type = new NotificationType('t', 'L', 'D', 'G', 'identified', ['in_app' => 'default_on', 'push' => 'default_off', 'email' => 'default_off']);
        $userId = $this->createUserAccount();

        $this->assertFalse($this->service->channelEnabled($userId, $type, 'push'));
        $this->assertTrue($this->service->channelEnabled($userId, $type, 'in_app'));
    }

    // --- quiet hours ---

    public function testResolveQuietHoursFallsBackToGlobalSetting(): void
    {
        $this->settingService->register('notifications_quiet_hours_start', '22:00', 'text', 'L', 'D');
        $this->settingService->register('notifications_quiet_hours_end', '07:00', 'text', 'L', 'D');
        $userId = $this->createUserAccount();

        $this->assertSame(['22:00', '07:00'], $this->service->resolveQuietHours($userId));
    }

    public function testResolveQuietHoursUsesAccountOverrideWhenBothSet(): void
    {
        $userId = $this->createUserAccount();
        $this->userAccountRepository->updateNotificationSettings($userId, '23:00', '06:00', false);

        $this->assertSame(['23:00', '06:00'], $this->service->resolveQuietHours($userId));
    }

    public function testResolvePushRunAtReturnsNowWhenOutsideTheWindow(): void
    {
        $userId = $this->createUserAccount();
        // A window that can never contain "now" in any timezone edge case:
        // 1 minute wide, in the past relative to "now" being outside it is
        // guaranteed by picking a window equal to the current minute minus
        // a day-independent offset is fragile — instead assert the simpler
        // invariant: a window start == end is always "disabled" (never
        // delays), which resolvePushRunAt must honor.
        $this->userAccountRepository->updateNotificationSettings($userId, '00:00', '00:00', false);

        $runAt = $this->service->resolvePushRunAt($userId);

        $this->assertLessThanOrEqual(1, abs($runAt->getTimestamp() - time()));
    }

    public function testResolvePushRunAtDelaysUntilWindowEndWhenInsideAnOvernightWindow(): void
    {
        $userId = $this->createUserAccount();
        // end 2 minutes from now (comfortably satisfies "now < end" with
        // margin against second-level flakiness) and start 30 minutes from
        // now (comfortably later than end, so start > end triggers the
        // overnight-wrap branch rather than the same-day one) — this is
        // only mistaken for a same-day window in the ~28 minutes before
        // midnight, an accepted, narrow theoretical flake window.
        $now = new \DateTimeImmutable();
        $end = $now->modify('+2 minutes')->format('H:i');
        $start = $now->modify('+30 minutes')->format('H:i');
        $this->userAccountRepository->updateNotificationSettings($userId, $start, $end, false);

        $runAt = $this->service->resolvePushRunAt($userId);

        $this->assertGreaterThan(time(), $runAt->getTimestamp());
    }

    // --- discretion mode + payload composition ---

    public function testSendPushForNotificationsSubstitutesGenericPayloadInDiscretionMode(): void
    {
        $userId = $this->createUserAccount();
        $this->userAccountRepository->updateNotificationSettings($userId, null, null, true);
        $this->service->subscribe($userId, 'https://93.184.216.34/device', 'auth', 'p256dh');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'Real Title', 'Real Body', null);

        $capturedPayload = null;
        $this->webPush->expects($this->once())->method('queueNotification')
            ->willReturnCallback(function ($subscription, $payload) use (&$capturedPayload) {
                $capturedPayload = json_decode((string) $payload, true);
            });
        $this->webPush->method('flush')->willReturn((function () { return; yield; })());

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertNotNull($capturedPayload);
        $this->assertStringNotContainsString('Real Title', json_encode($capturedPayload));
        $this->assertStringNotContainsString('Real Body', json_encode($capturedPayload));
        $this->assertSame('', $capturedPayload['body']);
    }

    public function testSendPushForNotificationsIncludesRealTitleWithoutDiscretion(): void
    {
        $userId = $this->createUserAccount();
        $this->service->subscribe($userId, 'https://93.184.216.34/device', 'auth', 'p256dh');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'Real Title', 'Real Body', null);

        $capturedPayload = null;
        $this->webPush->method('queueNotification')->willReturnCallback(function ($subscription, $payload) use (&$capturedPayload) {
            $capturedPayload = json_decode((string) $payload, true);
        });
        $this->webPush->method('flush')->willReturn((function () { return; yield; })());

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame('Real Title', $capturedPayload['title']);
        $this->assertSame('Real Body', $capturedPayload['body']);
        $this->assertSame($notificationId, $capturedPayload['notification_id']);
    }

    /**
     * Every payload names its recipient (issue #1123) so that the service
     * worker can refuse to show it on a device another account — or
     * nobody — is now signed in on. The name is the opaque tag the page
     * hands the worker, never the account id or its address.
     */
    public function testEveryPushPayloadCarriesTheRecipientTagAndNeverTheRawId(): void
    {
        $userId = $this->createUserAccount();
        $this->userAccountRepository->updateNotificationSettings($userId, null, null, true);
        $this->service->subscribe($userId, 'https://93.184.216.34/device', 'auth', 'p256dh');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'T', 'B', null);

        $capturedPayload = null;
        $capture = function ($subscription, $payload) use (&$capturedPayload): void {
            $capturedPayload = json_decode((string) $payload, true);
        };
        $this->webPush->method('queueNotification')->willReturnCallback($capture);
        $this->webPush->method('flush')->willReturn((function () { return; yield; })());

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertIsArray($capturedPayload);
        $this->assertSame($this->subscriptionRepository->recipientTag($userId), $capturedPayload['recipient']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $capturedPayload['recipient']);
        $this->assertNotSame((string) $userId, $capturedPayload['recipient']);
        $this->assertArrayNotHasKey('user_account_id', $capturedPayload);
        // Discretion mode is untouched by the tag.
        $this->assertSame('Nouvelle notification', $capturedPayload['title']);
        $this->assertSame('', $capturedPayload['body']);
    }

    public function testSendPushForNotificationsStopsWhenBudgetIsExhausted(): void
    {
        $userId = $this->createUserAccount();
        $id1 = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
        $id2 = $this->notificationRepository->create($userId, null, 'core.system', 'C', 'D', null);

        $calls = 0;
        $progress = $this->service->sendPushForNotifications([$id1, $id2], function () use (&$calls) {
            $calls++;
            return $calls <= 1;
        });

        $this->assertSame([$id1], $progress->attempted);
    }

    // --- keys the library cannot decode (issue #1313) ---

    /** A browser's `auth` secret: 16 octets, unpadded base64url. */
    private static function validAuthKey(): string
    {
        return \Base64Url\Base64Url::encode(str_repeat("\x01", 16));
    }

    /** A browser's `p256dh` key: an uncompressed point, 65 octets from `0x04`. */
    private static function validP256dhKey(): string
    {
        return \Tests\Support\PushKeys::p256dh();
    }

    /**
     * What the library does with a batch holding one device whose keys
     * cannot be decoded: it prepares the whole batch before sending the
     * first request, so flush() throws and nothing of the batch leaves.
     * Queued endpoints are recorded; a flush with a bad one throws, one
     * without sends every queued device and reports success.
     *
     * @param list<string> $badEndpoints
     * @param list<string> $sent filled with the endpoints that were sent
     * @param list<string> $queued the library's queue
     * @param list<string> $rejectedEndpoints sent, but turned away by the push service
     */
    private function libraryThatCannotDecode(
        array $badEndpoints,
        array &$sent,
        array &$queued,
        array $rejectedEndpoints = []
    ): void
    {
        $this->webPush->method('queueNotification')
            ->willReturnCallback(function ($subscription) use (&$queued): void {
                $queued[] = $subscription->getEndpoint();
            });
        $this->webPush->method('flush')->willReturnCallback(
            function () use (&$queued, &$sent, $badEndpoints, $rejectedEndpoints): \Generator {
                $batch = $queued;
                $queued = [];
                if (array_intersect($batch, $badEndpoints) !== []) {
                    throw new \InvalidArgumentException('Invalid data provided');
                }
                foreach ($batch as $endpoint) {
                    $sent[] = $endpoint;
                    $report = $this->createStub(MessageSentReport::class);
                    $report->method('getEndpoint')->willReturn($endpoint);
                    $report->method('isSuccess')->willReturn(!in_array($endpoint, $rejectedEndpoints, true));
                    yield $report;
                }
            }
        );
    }

    /** The journal lines of one type, as [context] rows. @return list<array<string, mixed>> */
    private function journalContexts(string $type): array
    {
        $stmt = $this->pdo->prepare('SELECT context FROM event_log WHERE event_type = ?');
        $stmt->execute([$type]);

        return array_map(
            static fn (string $json): array => (array) json_decode($json, true),
            $stmt->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /**
     * **One device with undecodable keys no longer takes the batch with
     * it.** The batch fails, the device whose keys do not decode is found,
     * counted a failure and journaled — the subscription id and the kind of
     * error, never a key — and the others are sent in the same run.
     */
    public function testADeviceWhoseKeysCannotBeDecodedDoesNotStopTheOthers(): void
    {
        $userId = $this->createUserAccount();
        $bad = $this->subscriptionRepository->create($userId, 'https://93.184.216.34/bad', 'auth1', 'p256dh1');
        $good = $this->subscriptionRepository->create(
            $userId,
            'https://93.184.216.34/good',
            self::validAuthKey(),
            self::validP256dhKey()
        );
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
        $sent = [];
        $queued = [];
        $this->libraryThatCannotDecode(['https://93.184.216.34/bad'], $sent, $queued);

        $progress = $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame(['https://93.184.216.34/good'], $sent, 'The valid device is sent its push.');
        $this->assertSame([$notificationId], $progress->attempted);
        $this->assertSame(1, $this->subscriptionRepository->findById($bad)?->failureCount, 'Counted a failure.');
        $this->assertSame(0, $this->subscriptionRepository->findById($good)?->failureCount);
        $this->assertNotNull($this->subscriptionRepository->findById($good)?->lastSuccessAt);

        $contexts = $this->journalContexts('push_subscription_unusable');
        $this->assertSame([['subscription_id' => $bad, 'error' => \InvalidArgumentException::class]], $contexts);
        $this->assertSame([], $this->journalContexts('push_flush_failed'));
        $log = (string) $this->pdo->query('SELECT GROUP_CONCAT(context) FROM event_log')->fetchColumn();
        foreach (['auth1', 'p256dh1', 'bad', self::validAuthKey()] as $secret) {
            $this->assertStringNotContainsString($secret, $log, 'No key and no endpoint in the journal.');
        }
    }

    /** The device that never works is purged like any other, under the same removal rule. */
    public function testADeviceWhoseKeysCannotBeDecodedIsPurgedAtTheThreshold(): void
    {
        $userId = $this->createUserAccount();
        $bad = $this->subscriptionRepository->create($userId, 'https://93.184.216.34/bad', 'auth1', 'p256dh1');
        $this->subscriptionRepository->create(
            $userId,
            'https://93.184.216.34/good',
            self::validAuthKey(),
            self::validP256dhKey()
        );
        $sent = [];
        $queued = [];
        $this->libraryThatCannotDecode(['https://93.184.216.34/bad'], $sent, $queued);

        for ($i = 0; $i < PushSubscriptionRepository::FAILURE_THRESHOLD; $i++) {
            if ($i === PushSubscriptionRepository::FAILURE_THRESHOLD - 1) {
                $this->assertNotNull($this->subscriptionRepository->findById($bad), 'Kept while the streak is new.');
                $this->ageFailureStreaks();
            }
            $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
            $this->service->sendPushForNotifications([$notificationId], fn() => true);
        }

        $this->assertNull($this->subscriptionRepository->findById($bad), 'Gone once it has failed long enough.');
        $this->assertCount(PushSubscriptionRepository::FAILURE_THRESHOLD, $sent, 'The other device got every push.');
    }

    /** Makes every running failure streak old enough to cost its device (issue #2187). */
    private function ageFailureStreaks(): void
    {
        $this->pdo->exec(
            "UPDATE push_subscriptions SET first_failure_at = '2020-01-01 00:00:00' WHERE first_failure_at IS NOT NULL"
        );
    }

    /**
     * A burst of refusals, as during an outage of the push service, removes
     * no device (issue #2187): the pass that reports them keeps all three.
     */
    public function testABurstOfRefusalsDuringAnOutageRemovesNoDevice(): void
    {
        $userId = $this->createUserAccount();
        $ids = [];
        foreach (['one', 'two', 'three'] as $name) {
            $ids[] = $this->subscriptionRepository->create(
                $userId,
                'https://93.184.216.34/' . $name,
                self::validAuthKey(),
                self::validP256dhKey()
            );
        }
        $sent = [];
        $queued = [];
        $this->libraryThatCannotDecode([], $sent, $queued, array_map(
            static fn (string $name): string => 'https://93.184.216.34/' . $name,
            ['one', 'two', 'three']
        ));

        for ($i = 0; $i < 15; $i++) {
            $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
            $this->service->sendPushForNotifications([$notificationId], fn() => true);
        }

        $this->assertCount(45, $sent);
        foreach ($ids as $id) {
            $this->assertSame(15, $this->subscriptionRepository->findById($id)?->failureCount);
        }
    }

    /** A batch with nothing but a bad device: counted, nothing sent, and not reported as a library failure. */
    public function testALoneDeviceWithUndecodableKeysIsCountedAndNothingIsSent(): void
    {
        $userId = $this->createUserAccount();
        $bad = $this->subscriptionRepository->create($userId, 'https://93.184.216.34/bad', 'auth1', 'p256dh1');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
        $sent = [];
        $queued = [];
        $this->libraryThatCannotDecode(['https://93.184.216.34/bad'], $sent, $queued);

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame([], $sent);
        $this->assertSame(1, $this->subscriptionRepository->findById($bad)?->failureCount);
        $this->assertCount(1, $this->journalContexts('push_subscription_unusable'));
        $this->assertSame([], $this->journalContexts('push_flush_failed'));
    }

    /**
     * **A refusal no key explains is traced to its device** (issue #1918):
     * the devices are sent one at a time, the one the library refuses is
     * counted, and the others are sent.
     */
    public function testADeviceTheKeysDoNotExplainIsIsolatedByOneAtATimeSending(): void
    {
        $userId = $this->createUserAccount();
        $good = $this->createUsableDevice($userId, 'https://93.184.216.34/good');
        $bad = $this->createUsableDevice($userId, 'https://93.184.216.34/bad');
        $other = $this->createUsableDevice($userId, 'https://93.184.216.34/other');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
        $sent = [];
        $queued = [];
        $this->libraryThatCannotDecode(['https://93.184.216.34/bad'], $sent, $queued);

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame(['https://93.184.216.34/good', 'https://93.184.216.34/other'], $sent);
        $this->assertSame(1, $this->subscriptionRepository->findById($bad)?->failureCount);
        $this->assertSame(0, $this->subscriptionRepository->findById($good)?->failureCount);
        $this->assertSame(0, $this->subscriptionRepository->findById($other)?->failureCount);
        $this->assertSame(
            [['subscription_id' => $bad, 'error' => \InvalidArgumentException::class]],
            $this->journalContexts('push_subscription_unusable')
        );
        $this->assertSame([], $this->journalContexts('push_flush_failed'));
    }

    /** Refused one by one too, it is the installation's fault: no device pays for it. */
    public function testARefusalOfEveryDeviceCountsAgainstNone(): void
    {
        $userId = $this->createUserAccount();
        $first = $this->createUsableDevice($userId, 'https://93.184.216.34/first');
        $second = $this->createUsableDevice($userId, 'https://93.184.216.34/second');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
        $sent = [];
        $queued = [];
        $this->libraryThatCannotDecode(
            ['https://93.184.216.34/first', 'https://93.184.216.34/second'],
            $sent,
            $queued
        );

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame([], $sent);
        $this->assertSame(0, $this->subscriptionRepository->findById($first)?->failureCount);
        $this->assertSame(0, $this->subscriptionRepository->findById($second)?->failureCount);
        $this->assertSame([], $this->journalContexts('push_subscription_unusable'));
        $this->assertCount(1, $this->journalContexts('push_flush_failed'));
    }

    /** An answer is not a delivery: with nothing accepted, the refused device pays for nothing. */
    public function testARefusalBesideADeviceThatIsNotDeliveredCountsAgainstNone(): void
    {
        $userId = $this->createUserAccount();
        $rejected = $this->createUsableDevice($userId, 'https://93.184.216.34/rejected');
        $bad = $this->createUsableDevice($userId, 'https://93.184.216.34/bad');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
        $sent = [];
        $queued = [];
        $this->libraryThatCannotDecode(
            ['https://93.184.216.34/bad'],
            $sent,
            $queued,
            ['https://93.184.216.34/rejected']
        );

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame(0, $this->subscriptionRepository->findById($bad)?->failureCount);
        $this->assertSame(1, $this->subscriptionRepository->findById($rejected)?->failureCount);
        $this->assertSame([], $this->journalContexts('push_subscription_unusable'));
        $this->assertCount(1, $this->journalContexts('push_flush_failed'));
    }

    /** Sending one at a time stops with the budget, and what is left is still owed. */
    public function testIsolatingStopsWithTheBudgetAndKeepsTheRestOwed(): void
    {
        $userId = $this->createUserAccount();
        $this->createUsableDevice($userId, 'https://93.184.216.34/first');
        $this->createUsableDevice($userId, 'https://93.184.216.34/bad');
        $this->createUsableDevice($userId, 'https://93.184.216.34/last');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
        $sent = [];
        $queued = [];
        $this->libraryThatCannotDecode(['https://93.184.216.34/bad'], $sent, $queued);
        $polls = 0;

        $progress = $this->service->sendPushForNotifications(
            [$notificationId],
            function () use (&$polls): bool {
                return ++$polls < 2;
            }
        );

        $this->assertSame(['https://93.184.216.34/first'], $sent);
        $this->assertArrayHasKey($notificationId, $progress->unsentDevices);
    }

    /** The device that stays unusable is journaled when it first fails and when it goes, not at every send. */
    public function testAnUnusableDeviceIsNotJournaledAtEveryNotification(): void
    {
        $userId = $this->createUserAccount();
        $this->subscriptionRepository->create($userId, 'https://93.184.216.34/bad', 'auth1', 'p256dh1');
        $sent = [];
        $queued = [];
        $this->libraryThatCannotDecode(['https://93.184.216.34/bad'], $sent, $queued);

        for ($i = 0; $i < PushSubscriptionRepository::FAILURE_THRESHOLD; $i++) {
            if ($i === PushSubscriptionRepository::FAILURE_THRESHOLD - 1) {
                $this->ageFailureStreaks();
            }
            $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
            $this->service->sendPushForNotifications([$notificationId], fn() => true);
        }

        $this->assertCount(2, $this->journalContexts('push_subscription_unusable'));
    }

    /**
     * **With the real library** (issue #1918): a key of the right shape that is
     * not a point of the curve — kept from before the check — no longer costs
     * the account's valid device its push.
     */
    public function testAnOffCurveKeyAlreadyStoredDoesNotBlockTheOtherDevicesWithTheRealLibrary(): void
    {
        $vapid = VapidKeyPairFactory::createValid();
        $http = new class implements \Psr\Http\Client\ClientInterface {
            /** @var list<string> */
            public array $posted = [];

            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $this->posted[] = (string) $request->getUri();

                return new \GuzzleHttp\Psr7\Response(201);
            }
        };
        $webPush = new WebPush(['VAPID' => [
            'subject' => 'mailto:unite@example.org',
            'publicKey' => $vapid['publicKey'],
            'privateKey' => $vapid['privateKey'],
        ]], [], $http);
        $service = new NotificationService(
            $this->notificationRepository,
            $this->subscriptionRepository,
            $this->preferenceRepository,
            $webPush,
            $this->settingService,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService($this->schedulerRepository),
            $this->userAccountRepository
        );
        $userId = $this->createUserAccount();
        $valid = $this->createUsableDevice($userId, 'https://93.184.216.34/valid');
        $offCurve = $this->subscriptionRepository->create(
            $userId,
            'https://93.184.216.34/off-curve',
            self::validAuthKey(),
            \Base64Url\Base64Url::encode("\x04" . str_repeat("\x02", 64))
        );
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);

        $service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame(['https://93.184.216.34/valid'], $http->posted);
        $this->assertSame(0, $this->subscriptionRepository->findById($valid)?->failureCount);
        $this->assertSame(1, $this->subscriptionRepository->findById($offCurve)?->failureCount);
    }

    private function createUsableDevice(int $userId, string $endpoint): int
    {
        return $this->subscriptionRepository->create($userId, $endpoint, self::validAuthKey(), self::validP256dhKey());
    }

    /**
     * A refusal no device's keys explain is journaled once, with the kind of
     * error, and nothing is sent again: an exception that is not about a key
     * must not loop, and no device is blamed for it.
     */
    public function testAFailureNoKeyExplainsIsJournaledOnceAndNotRetried(): void
    {
        $userId = $this->createUserAccount();
        $device = $this->subscriptionRepository->create(
            $userId,
            'https://93.184.216.34/good',
            self::validAuthKey(),
            self::validP256dhKey()
        );
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
        $this->webPush->expects($this->once())->method('flush')
            ->willReturnCallback(function (): \Generator {
                throw new \RuntimeException('library refused');
                yield; // @phpstan-ignore deadCode.unreachable
            });

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame([['error' => \RuntimeException::class]], $this->journalContexts('push_flush_failed'));
        $this->assertSame([], $this->journalContexts('push_subscription_unusable'));
        $this->assertSame(0, $this->subscriptionRepository->findById($device)?->failureCount, 'No device is blamed.');
    }

    /**
     * **Only the library's own refusal is recovered from.** An exception from
     * what the service does with a report (here the budget callback, in the
     * same spot as a database failing under `recordSuccess()`) is not a
     * refused batch: it goes up to the caller, which reschedules, exactly as
     * before — it is neither swallowed nor journaled as the library's, which
     * would drop the devices after it without a word.
     */
    public function testAFailureOfTheBookkeepingIsNotTakenForTheLibrarys(): void
    {
        $userId = $this->createUserAccount();
        foreach (['a', 'b'] as $name) {
            $this->subscriptionRepository->create(
                $userId,
                'https://93.184.216.34/' . $name,
                self::validAuthKey(),
                self::validP256dhKey()
            );
        }
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
        $this->webPush->method('flush')->willReturnCallback(function (): \Generator {
            foreach (['a', 'b'] as $name) {
                $report = $this->createStub(MessageSentReport::class);
                $report->method('getEndpoint')->willReturn('https://93.184.216.34/' . $name);
                $report->method('isSuccess')->willReturn(true);
                yield $report;
            }
        });
        $polls = 0;

        try {
            $this->service->sendPushForNotifications([$notificationId], function () use (&$polls): bool {
                // Polled before the notification, then after the first device.
                if (++$polls === 2) {
                    throw new \RuntimeException('bookkeeping failed');
                }

                return true;
            });
            $this->fail('The failure must reach the caller.');
        } catch (\RuntimeException $e) {
            $this->assertSame('bookkeeping failed', $e->getMessage());
        }

        $this->assertSame([], $this->journalContexts('push_flush_failed'), 'Not blamed on the library.');
        $this->assertSame([], $this->journalContexts('push_subscription_unusable'));
    }

    /** If the library refuses the second try as well, it is said and left there. */
    public function testAFailureThatSurvivesTheRetryIsJournaledAndStops(): void
    {
        $userId = $this->createUserAccount();
        $this->subscriptionRepository->create($userId, 'https://93.184.216.34/bad', 'auth1', 'p256dh1');
        $this->subscriptionRepository->create(
            $userId,
            'https://93.184.216.34/good',
            self::validAuthKey(),
            self::validP256dhKey()
        );
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);
        $this->webPush->expects($this->exactly(2))->method('flush')
            ->willReturnCallback(function (): \Generator {
                throw new \RuntimeException('library refused');
                yield; // @phpstan-ignore deadCode.unreachable
            });

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertCount(1, $this->journalContexts('push_subscription_unusable'));
        $this->assertSame([['error' => \RuntimeException::class]], $this->journalContexts('push_flush_failed'));
    }

    public function testFlushMarksAnExpiredSubscriptionDeleted(): void
    {
        $userId = $this->createUserAccount();
        $subId = $this->subscriptionRepository->create($userId, 'https://93.184.216.34/gone', 'auth', 'p256dh');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);

        $expiredReport = $this->createStub(MessageSentReport::class);
        $expiredReport->method('isSubscriptionExpired')->willReturn(true);
        $expiredReport->method('isSuccess')->willReturn(false);
        $expiredReport->method('getEndpoint')->willReturn('https://93.184.216.34/gone');
        $this->webPush->method('flush')->willReturn((function () use ($expiredReport) { yield $expiredReport; })());

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertNull($this->subscriptionRepository->findById($subId));
    }

    /**
     * **A subscription address is checked again at send time** (#1269,
     * SECURITY.md §17). Any signed-in member chooses it, and the push
     * library resolves it itself when it connects: one that now leads
     * inside the hosting network is removed, like a « gone » device, and
     * nothing is sent to it. The other device still gets its push.
     */
    public function testASubscriptionWhoseAddressIsNoLongerPublicIsRemovedWithoutSending(): void
    {
        $userId = $this->createUserAccount();
        $rebound = $this->subscriptionRepository->create($userId, 'https://10.0.0.5/push/device', 'auth', 'p256dh');
        // A public literal: kept and sent whether or not this installation
        // can resolve names the way the push client does.
        $kept = $this->subscriptionRepository->create($userId, 'https://93.184.216.34/device', 'auth2', 'p256dh2');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);

        $sentTo = [];
        $this->webPush->method('queueNotification')
            ->willReturnCallback(function ($subscription) use (&$sentTo): void {
                $sentTo[] = $subscription->getEndpoint();
            });
        $this->webPush->method('flush')->willReturn((function () { return; yield; })());

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertSame(['https://93.184.216.34/device'], $sentTo);
        $this->assertNull($this->subscriptionRepository->findById($rebound));
        $this->assertNotNull($this->subscriptionRepository->findById($kept));
    }

    /**
     * **And a subscription whose address merely went unanswered is kept**
     * (#1269 review). Deleting it would end the member's push for good —
     * the browser never registers again by itself — over what may be a
     * resolver blink. Where we resolve as the client does it is sent; where
     * we cannot, it is skipped this time. Either way the row stays.
     */
    public function testASubscriptionWhoseAddressDoesNotResolveRightNowIsKept(): void
    {
        $userId = $this->createUserAccount();
        $silent = $this->subscriptionRepository->create($userId, 'https://push-inexistant.example.org/device', 'auth', 'p256dh');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);

        $resolvesAsTheClient = function_exists('socket_addrinfo_lookup') && function_exists('socket_addrinfo_explain');
        $this->webPush->expects($resolvesAsTheClient ? $this->once() : $this->never())
            ->method('queueNotification');
        $this->webPush->method('flush')->willReturn((function () { return; yield; })());

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertNotNull($this->subscriptionRepository->findById($silent));
    }

    /**
     * **A DNS filter's « blocked » costs nobody a subscription** (#1269
     * review). Pi-hole or AdGuard answer a blocklisted push service with
     * `0.0.0.0`; nothing is sent there, and the device is kept for the day
     * the filter lets it through.
     */
    public function testASubscriptionTheResolverSinkholedIsSkippedAndKept(): void
    {
        $userId = $this->createUserAccount();
        $filtered = $this->subscriptionRepository->create($userId, 'https://0.0.0.0/device', 'auth', 'p256dh');
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);

        $this->webPush->expects($this->never())->method('queueNotification');
        $this->webPush->method('flush')->willReturn((function () { return; yield; })());

        $this->service->sendPushForNotifications([$notificationId], fn() => true);

        $this->assertNotNull($this->subscriptionRepository->findById($filtered));
    }

    // --- subscribe/unsubscribe (device_label, idempotency) ---

    public function testSubscribeIsIdempotentForTheSameEndpoint(): void
    {
        $userId = $this->createUserAccount();

        $this->service->subscribe($userId, 'https://93.184.216.34/device', 'auth-old', 'p256dh-old', 'Chrome sur Android');
        $this->service->subscribe($userId, 'https://93.184.216.34/device', 'auth-new', 'p256dh-new', 'Chrome sur Android');

        $subscriptions = $this->subscriptionRepository->findByUserAccountId($userId);
        $this->assertCount(1, $subscriptions);
        $this->assertSame('auth-new', $subscriptions[0]->authKey);
        $this->assertSame('Chrome sur Android', $subscriptions[0]->deviceLabel);
    }

    /**
     * One endpoint is one account (issue #1123): a device a second person
     * subscribes on stops receiving the first person's notifications.
     */
    public function testSubscribeRemovesEveryOtherAccountsRowForTheSameEndpoint(): void
    {
        $first = $this->createUserAccount();
        $second = $this->createUserAccount();
        $this->service->subscribe($first, 'https://93.184.216.34/shared', 'auth-1', 'p256dh-1');
        $this->service->subscribe($first, 'https://93.184.216.34/first-only', 'auth-2', 'p256dh-2');

        $this->service->subscribe($second, 'https://93.184.216.34/shared', 'auth-3', 'p256dh-3');

        $firstRows = $this->subscriptionRepository->findByUserAccountId($first);
        $this->assertCount(1, $firstRows);
        $this->assertSame('https://93.184.216.34/first-only', $firstRows[0]->endpoint);
        $secondRows = $this->subscriptionRepository->findByUserAccountId($second);
        $this->assertCount(1, $secondRows);
        $this->assertSame('auth-3', $secondRows[0]->authKey);
    }

    /**
     * At most MAX_DEVICES_PER_ACCOUNT devices per account (issue #1529).
     * The eleventh registration is accepted — a new phone always works —
     * and the OLDEST registration is the one that goes.
     */
    public function testTheRegistrationPastTheCapRemovesTheOldestDevice(): void
    {
        $userId = $this->createUserAccount();
        for ($i = 0; $i <= NotificationService::MAX_DEVICES_PER_ACCOUNT; $i++) {
            $this->service->subscribe($userId, 'https://93.184.216.34/device-' . $i, 'auth' . $i, 'p256dh' . $i);
        }

        $endpoints = $this->endpointsOf($userId);
        $this->assertCount(NotificationService::MAX_DEVICES_PER_ACCOUNT, $endpoints);
        $this->assertNotContains('https://93.184.216.34/device-0', $endpoints, 'The oldest registration goes.');
        $this->assertContains(
            'https://93.184.216.34/device-' . NotificationService::MAX_DEVICES_PER_ACCOUNT,
            $endpoints,
            'The new device is never the one refused.'
        );
        $this->assertContains('https://93.184.216.34/device-1', $endpoints);
    }

    /**
     * « Oldest » is the oldest registration: a device that registered
     * again (its browser rotated its keys) is new again, and the next
     * device evicts the one after it.
     */
    public function testADeviceThatRegisteredAgainIsNoLongerTheOldest(): void
    {
        $userId = $this->createUserAccount();
        for ($i = 0; $i < NotificationService::MAX_DEVICES_PER_ACCOUNT; $i++) {
            $this->service->subscribe($userId, 'https://93.184.216.34/device-' . $i, 'auth' . $i, 'p256dh' . $i);
        }
        $this->service->subscribe($userId, 'https://93.184.216.34/device-0', 'auth-new', 'p256dh-new');

        $this->service->subscribe($userId, 'https://93.184.216.34/new-phone', 'auth', 'p256dh');

        $endpoints = $this->endpointsOf($userId);
        $this->assertCount(NotificationService::MAX_DEVICES_PER_ACCOUNT, $endpoints);
        $this->assertContains('https://93.184.216.34/device-0', $endpoints);
        $this->assertNotContains('https://93.184.216.34/device-1', $endpoints);
        $this->assertContains('https://93.184.216.34/new-phone', $endpoints);
    }

    public function testTheCapCountsOneAccountsDevicesOnly(): void
    {
        $first = $this->createUserAccount();
        $second = $this->createUserAccount();
        $this->service->subscribe($second, 'https://93.184.216.34/second-account', 'auth', 'p256dh');
        for ($i = 0; $i <= NotificationService::MAX_DEVICES_PER_ACCOUNT; $i++) {
            $this->service->subscribe($first, 'https://93.184.216.34/device-' . $i, 'auth' . $i, 'p256dh' . $i);
        }

        $this->assertSame(['https://93.184.216.34/second-account'], $this->endpointsOf($second));
        $this->assertCount(NotificationService::MAX_DEVICES_PER_ACCOUNT, $this->endpointsOf($first));
    }

    /**
     * The send budget also applies between two devices of one account
     * (issue #1529): once it is spent, the devices not yet reached are
     * handed back — not dropped — and the notification is not counted as
     * attempted, since it is still owed to them.
     */
    public function testTheBudgetStopsBetweenTwoDevicesAndHandsTheRestBack(): void
    {
        $userId = $this->createUserAccount();
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = $this->subscriptionRepository->create($userId, 'https://93.184.216.34/d' . $i, 'auth', 'p256dh');
        }
        $notificationId = $this->notificationRepository->create($userId, null, 'core.system', 'A', 'B', null);

        $queued = [];
        $this->webPush->method('queueNotification')
            ->willReturnCallback(function ($subscription) use (&$queued): void {
                $queued[] = $subscription->getEndpoint();
            });
        $sent = [];
        $this->webPush->method('flush')->willReturnCallback(function () use (&$queued, &$sent): \Generator {
            foreach ($queued as $endpoint) {
                $sent[] = $endpoint;
                $report = $this->createStub(MessageSentReport::class);
                $report->method('getEndpoint')->willReturn($endpoint);
                $report->method('isSuccess')->willReturn(true);
                yield $report;
            }
        });

        // Before the notification, then after the first device: spent.
        $polls = 0;
        $progress = $this->service->sendPushForNotifications([$notificationId], function () use (&$polls): bool {
            return ++$polls <= 1;
        });

        $this->assertSame(['https://93.184.216.34/d0'], $sent, 'Nothing leaves once the budget is spent.');
        $this->assertSame([], $progress->attempted);
        $this->assertSame([$notificationId], array_keys($progress->unsentDevices));
        $this->assertSame(
            [
                $this->subscriptionRepository->findById($ids[1])?->endpointBlindIndex,
                $this->subscriptionRepository->findById($ids[2])?->endpointBlindIndex,
            ],
            $progress->unsentDevices[$notificationId]->endpointBlindIndexes,
            'The devices still owed are named by endpoint, never by row alone.'
        );

        // The follow-up sends to the devices still owed, and to them only.
        $queued = [];
        $sent = [];
        $progress = $this->service->sendPushForNotifications(
            [$notificationId],
            static fn (): bool => true,
            $progress->unsentDevices
        );

        $this->assertSame(['https://93.184.216.34/d1', 'https://93.184.216.34/d2'], $sent);
        $this->assertSame([$notificationId], $progress->attempted);
        $this->assertSame([], $progress->unsentDevices);
    }

    /**
     * @return list<string>
     */
    private function endpointsOf(int $userId): array
    {
        return array_values(array_map(
            static fn ($subscription): string => $subscription->endpoint,
            $this->subscriptionRepository->findByUserAccountId($userId)
        ));
    }

    public function testForgetDeviceRemovesTheEndpointForEveryAccount(): void
    {
        $first = $this->createUserAccount();
        $second = $this->createUserAccount();
        $this->subscriptionRepository->create($first, 'https://93.184.216.34/shared', 'auth-1', 'p256dh-1');
        $this->subscriptionRepository->create($second, 'https://93.184.216.34/shared', 'auth-2', 'p256dh-2');
        $this->subscriptionRepository->create($second, 'https://93.184.216.34/kept', 'auth-3', 'p256dh-3');

        $this->assertTrue($this->service->forgetDevice('https://93.184.216.34/shared'));

        $this->assertSame([], $this->subscriptionRepository->findByUserAccountId($first));
        $this->assertCount(1, $this->subscriptionRepository->findByUserAccountId($second));
    }

    public function testForgetDeviceIgnoresSomethingThatIsNotAnEndpoint(): void
    {
        $userId = $this->createUserAccount();
        $this->subscriptionRepository->create($userId, 'http://push.example/plain', 'auth', 'p256dh');

        $this->assertFalse($this->service->forgetDevice('http://push.example/plain'));
        $this->assertFalse($this->service->forgetDevice(''));
        $this->assertCount(1, $this->subscriptionRepository->findByUserAccountId($userId));
    }

    public function testIsPlausibleEndpointAcceptsRealPushServicesAndBoundsTheLength(): void
    {
        $this->assertTrue(NotificationService::isPlausibleEndpoint('https://fcm.googleapis.com/fcm/send/abc:APA91b'));
        $this->assertTrue(NotificationService::isPlausibleEndpoint('https://web.push.apple.com/QGuQyavXutnMf'));
        $this->assertTrue(NotificationService::isPlausibleEndpoint('https://93.184.216.34/' . str_repeat('a', 2000)));
        $this->assertFalse(NotificationService::isPlausibleEndpoint('https://93.184.216.34/' . str_repeat('a', 2100)));
        $this->assertFalse(NotificationService::isPlausibleEndpoint('https://'));
        $this->assertFalse(NotificationService::isPlausibleEndpoint(' https://93.184.216.34/x'));
    }

    public function testUnsubscribeRemovesOnlyThatEndpoint(): void
    {
        $userId = $this->createUserAccount();
        $this->service->subscribe($userId, 'https://93.184.216.34/keep', 'auth1', 'p256dh1');
        $this->service->subscribe($userId, 'https://93.184.216.34/drop', 'auth2', 'p256dh2');

        $this->service->unsubscribe($userId, 'https://93.184.216.34/drop');

        $remaining = $this->subscriptionRepository->findByUserAccountId($userId);
        $this->assertCount(1, $remaining);
        $this->assertSame('https://93.184.216.34/keep', $remaining[0]->endpoint);
    }

    public function testUnsubscribeAllRemovesEveryDevice(): void
    {
        $userId = $this->createUserAccount();
        $this->service->subscribe($userId, 'https://93.184.216.34/a', 'auth1', 'p256dh1');
        $this->service->subscribe($userId, 'https://93.184.216.34/b', 'auth2', 'p256dh2');

        $this->service->unsubscribeAll($userId);

        $this->assertSame([], $this->subscriptionRepository->findByUserAccountId($userId));
    }

    // --- the email channel (ARCHITECTURE.md §8.24) ---

    /**
     * A NotificationMailer over a mocked transport, plus the list of
     * sends it saw. The Twig environment is the real one: an email whose
     * template does not compile is a failure worth catching here.
     *
     * The recorder is an ArrayObject rather than a by-reference array:
     * destructuring the return value copies a referenced element, which
     * would hand every test an empty snapshot.
     *
     * @param ?\Throwable $throwOnSend when set, every send() raises it
     * @return array{0: NotificationMailer, 1: \ArrayObject<int, array<string, string>>}
     */
    private function recordingMailer(?\Throwable $throwOnSend = null): array
    {
        /** @var \ArrayObject<int, array<string, string>> $sent */
        $sent = new \ArrayObject();
        $mailService = $this->createStub(MailService::class);
        $expectation = $mailService->method('send');
        if ($throwOnSend !== null) {
            $expectation->willThrowException($throwOnSend);
        } else {
            $expectation->willReturnCallback(
                function (string $to, string $subject, string $bodyHtml, string $bodyText) use ($sent): void {
                    $sent[] = ['to' => $to, 'subject' => $subject, 'html' => $bodyHtml, 'text' => $bodyText];
                }
            );
        }

        $mailer = new NotificationMailer(
            $mailService,
            EmailTemplateRendererFactory::overTestDatabase(
                $this->pdo,
                \Core\View\TwigFactory::create(dirname(__DIR__, 3) . '/core/View/templates')
            ),
            'Unité Test',
            'https://example.test'
        );

        return [$mailer, $sent];
    }

    private function enableEmailChannel(int $userAccountId, string $typeId): void
    {
        $this->preferenceRepository->setChannel($userAccountId, $typeId, 'email', true);
    }

    public function testDispatchSchedulesNoEmailTaskWhenTheChannelIsAtItsDefaultOff(): void
    {
        $userId = $this->createUserAccount();

        $this->service->dispatch(self::TEST_TYPE, [
            ['userAccountId' => $userId, 'memberId' => null],
        ], ['title' => 'Titre', 'body' => 'Corps']);

        $this->assertSame([], $this->schedulerRepository->findByModuleAndTaskKey('core', 'send_notification_emails', 10));
    }

    public function testDispatchSchedulesTheEmailTaskOnlyForRecipientsWhoTurnedTheChannelOn(): void
    {
        $wantsEmail = $this->createUserAccount();
        $doesNot = $this->createUserAccount();
        $this->enableEmailChannel($wantsEmail, self::TEST_TYPE);

        $this->service->dispatch(self::TEST_TYPE, [
            ['userAccountId' => $wantsEmail, 'memberId' => null],
            ['userAccountId' => $doesNot, 'memberId' => null],
        ], ['title' => 'Titre', 'body' => 'Corps']);

        $scheduled = $this->schedulerRepository->findByModuleAndTaskKey('core', 'send_notification_emails', 10);
        $this->assertCount(1, $scheduled);
        $payload = json_decode((string) $scheduled[0]['payload'], true);
        $expected = $this->notificationRepository->findByUserAccountId($wantsEmail)[0]->id;
        $this->assertSame([$expected], $payload['notification_ids']);
    }

    /**
     * The actor gets the row, never the outbound copies — the same rule
     * push already followed, now that a second channel exists to break it.
     */
    public function testDispatchNeverEmailsTheActorForTheirOwnAction(): void
    {
        $actor = $this->createUserAccount();
        $this->enableEmailChannel($actor, self::TEST_TYPE);

        $this->service->dispatch(self::TEST_TYPE, [
            ['userAccountId' => $actor, 'memberId' => null],
        ], ['title' => 'Titre', 'body' => 'Corps'], $actor);

        $this->assertCount(1, $this->notificationRepository->findByUserAccountId($actor));
        $this->assertSame([], $this->schedulerRepository->findByModuleAndTaskKey('core', 'send_notification_emails', 10));
    }

    /**
     * Quiet hours hold push back and nothing else: the email task is
     * scheduled with no delay even in the middle of the window
     * (specifications.md §13.3).
     */
    public function testQuietHoursDelayPushButNeverEmail(): void
    {
        $userId = $this->createUserAccount();
        $this->enableEmailChannel($userId, self::TEST_TYPE);
        // A window around "now", so it is inside it at any hour. 00:00–23:59
        // was not: it left out the minute before midnight, and CI met it.
        $now = new \DateTimeImmutable();
        $this->settingService->register('notifications_quiet_hours_start', $now->modify('-1 hour')->format('H:i'), 'text', 'L', 'D');
        $this->settingService->register('notifications_quiet_hours_end', $now->modify('+1 hour')->format('H:i'), 'text', 'L', 'D');

        $this->service->dispatch(self::TEST_TYPE, [
            ['userAccountId' => $userId, 'memberId' => null],
        ], ['title' => 'Titre', 'body' => 'Corps']);

        $push = $this->schedulerRepository->findByModuleAndTaskKey('core', 'send_notifications', 10);
        $email = $this->schedulerRepository->findByModuleAndTaskKey('core', 'send_notification_emails', 10);
        $this->assertCount(1, $push);
        $this->assertCount(1, $email);
        $this->assertGreaterThan(
            strtotime((string) $email[0]['run_at']),
            strtotime((string) $push[0]['run_at']),
            'Push must be held until the window ends; email must go now.'
        );
    }

    public function testSendEmailsRendersTheNotificationToTheAccountsOwnAddress(): void
    {
        $userId = $this->createUserAccount();
        $notificationId = $this->notificationRepository->create($userId, null, self::TEST_TYPE, 'Nouvel album', 'Trois photos ajoutées', '/gallery/42');
        [$mailer, $sent] = $this->recordingMailer();

        $attempted = $this->service->sendEmailsForNotifications([$notificationId], static fn(): bool => true, $mailer);

        $this->assertSame([$notificationId], $attempted);
        $this->assertCount(1, $sent);
        $this->assertSame($this->userAccountRepository->findById($userId)->email, $sent[0]['to']);
        $this->assertSame('Nouvel album', $sent[0]['subject']);
        $this->assertStringContainsString('Trois photos ajoutées', $sent[0]['text']);
        // A same-origin path becomes a real address an email client can open.
        $this->assertStringContainsString('https://example.test/gallery/42', $sent[0]['text']);
    }

    /**
     * The whole point of email_sent_at: a handler rescheduled mid-batch,
     * or simply run twice on the same ids, must never mail anybody twice.
     */
    public function testSendEmailsNeverSendsTheSameNotificationTwice(): void
    {
        $userId = $this->createUserAccount();
        $notificationId = $this->notificationRepository->create($userId, null, self::TEST_TYPE, 'Titre', 'Corps', null);
        [$mailer, $sent] = $this->recordingMailer();

        $this->service->sendEmailsForNotifications([$notificationId], static fn(): bool => true, $mailer);
        $this->service->sendEmailsForNotifications([$notificationId], static fn(): bool => true, $mailer);

        $this->assertCount(1, $sent);
        $this->assertNotNull($this->notificationRepository->findById($notificationId)->emailSentAt);
    }

    /**
     * The time budget is what keeps a section-wide mailing off one
     * request: whatever it cut short comes back as "not attempted", which
     * is what the handler reschedules.
     */
    public function testSendEmailsStopsAtTheTimeBudgetAndLeavesTheRestUnclaimed(): void
    {
        $userId = $this->createUserAccount();
        $first = $this->notificationRepository->create($userId, null, self::TEST_TYPE, 'Un', 'Corps', null);
        $second = $this->notificationRepository->create($userId, null, self::TEST_TYPE, 'Deux', 'Corps', null);
        [$mailer, $sent] = $this->recordingMailer();

        $calls = 0;
        $attempted = $this->service->sendEmailsForNotifications(
            [$first, $second],
            static function () use (&$calls): bool { return $calls++ < 1; },
            $mailer
        );

        $this->assertSame([$first], $attempted);
        $this->assertCount(1, $sent);
        $this->assertNull($this->notificationRepository->findById($second)->emailSentAt);
    }

    /**
     * Discretion is a statement about screens other people can read, and
     * a mail notification lands on the same lock screen a push does — so
     * it strips the email exactly as it strips the push payload.
     */
    public function testDiscretionStripsTheSubjectAndBodyOfTheEmail(): void
    {
        $userId = $this->createUserAccount();
        $this->pdo->prepare('UPDATE user_accounts SET notification_discretion = 1 WHERE id = ?')->execute([$userId]);
        $notificationId = $this->notificationRepository->create($userId, null, self::TEST_TYPE, 'Résultat médical de Kaa', 'Détail sensible', null);
        [$mailer, $sent] = $this->recordingMailer();

        $this->service->sendEmailsForNotifications([$notificationId], static fn(): bool => true, $mailer);

        $this->assertCount(1, $sent);
        // A subject that says where, not « Nouvelle notification » — the
        // bare alarm a phishing kit sends — and the rubric, never the
        // content (issue #1765, D).
        $this->assertSame('Un message vous attend dans votre espace', $sent[0]['subject']);
        $this->assertStringContainsString('rubrique « Test »', $sent[0]['text']);
        $this->assertStringNotContainsString('Kaa', $sent[0]['html']);
        $this->assertStringNotContainsString('Détail sensible', $sent[0]['html']);
        $this->assertStringNotContainsString('Détail sensible', $sent[0]['text']);
    }

    /**
     * A transport failure is journaled and NOT retried: a retry cannot
     * tell "never left" from "left, then the connection dropped", and the
     * notification is in the recipient's centre either way.
     */
    public function testAFailedSendIsJournaledAndNotRetried(): void
    {
        $userId = $this->createUserAccount();
        $notificationId = $this->notificationRepository->create($userId, null, self::TEST_TYPE, 'Titre', 'Corps', null);
        [$mailer] = $this->recordingMailer(new MailException('SMTP connect() failed'));

        $this->service->sendEmailsForNotifications([$notificationId], static fn(): bool => true, $mailer);

        $this->assertNotNull(
            $this->notificationRepository->findById($notificationId)->emailSentAt,
            'The claim stays: a failed send is never re-attempted.'
        );

        $entries = $this->pdo->query("SELECT event_type, level FROM event_log WHERE event_type = 'notification_email_failed'")->fetchAll();
        $this->assertCount(1, $entries);
        // Never re-attempted, as asserted above: `error` (issue #1450).
        $this->assertSame('error', $entries[0]['level']);
    }

    /**
     * An account with no readable address must not leave the row stamped
     * as if an email had gone out — the claim is released so a later run,
     * once the address is fixed, still sends it.
     */
    public function testAnUnsendableRecipientReleasesItsClaim(): void
    {
        $userId = $this->createUserAccount();
        $notificationId = $this->notificationRepository->create($userId, null, self::TEST_TYPE, 'Titre', 'Corps', null);
        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$userId]);
        [$mailer, $sent] = $this->recordingMailer();

        $this->service->sendEmailsForNotifications([$notificationId], static fn(): bool => true, $mailer);

        $this->assertCount(0, $sent);
        $record = $this->notificationRepository->findById($notificationId);
        $this->assertTrue($record === null || $record->emailSentAt === null);
    }

    // --- Types that must leave the site (issue #1579) ---

    /**
     * The service as the composition root builds it for these tests: the
     * real role resolver, so `role_min: superadmin` is judged rather than
     * waved through, a real mailer factory over a recording transport, and
     * a WebPush that records what it is asked to queue.
     *
     * @param \ArrayObject<int, string> $mailed every address a message left for
     * @param \ArrayObject<int, string> $pushed every push payload queued
     */
    private function alertService(\ArrayObject $mailed, \ArrayObject $pushed): NotificationService
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        // A zero-width window is no quiet hours at all: the push goes now,
        // whatever the hour the suite runs at (the default is 22:00–07:00).
        $this->settingService->register('notifications_quiet_hours_start', '12:00', 'text', 'L', 'D');
        $this->settingService->register('notifications_quiet_hours_end', '12:00', 'text', 'L', 'D');

        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willReturnCallback(static function (string $to) use ($mailed): void {
            $mailed[] = $to;
        });
        $webPush = $this->createStub(WebPush::class);
        $webPush->method('queueNotification')->willReturnCallback(
            static function ($subscription, ?string $payload = null) use ($pushed): bool {
                $pushed[] = (string) $payload;

                return true;
            }
        );
        $journal = new JournalService(new JournalRepository($this->pdo));

        return new NotificationService(
            $this->notificationRepository,
            $this->subscriptionRepository,
            $this->preferenceRepository,
            $webPush,
            $this->settingService,
            $journal,
            new SchedulerService($this->schedulerRepository),
            $this->userAccountRepository,
            new RoleResolver(new MemberYearRepository($this->pdo), $this->encryption, $this->pdo),
            new \Core\Config\ScoutYearService($this->pdo),
            null,
            new \Core\Notification\NotificationMailerFactory($mailService, $this->pdo, $this->settingService, $journal)
        );
    }

    private function createSuperAdmin(bool $active = true, bool $withDevice = true, ?string $email = null): int
    {
        $email ??= 'super_' . uniqid() . '@test.example';
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_accounts (email_encrypted, email_blind_index, is_super_admin, is_active) VALUES (?, ?, 1, ?)'
        );
        $stmt->execute([
            $this->encryption->encrypt($email, 'user_accounts.email'),
            $this->encryption->blindIndex($email, 'email'),
            $active ? 1 : 0,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        // A device, so a push resolved on has somewhere to go.
        if ($withDevice) {
            $this->subscriptionRepository->create($id, 'https://93.184.216.34/send/' . uniqid(), 'auth-key', 'p256dh-key', 'Téléphone');
        }

        return $id;
    }

    private function setChannels(int $userAccountId, string $typeId, bool $inApp, bool $push, bool $email): void
    {
        $this->preferenceRepository->setChannel($userAccountId, $typeId, 'in_app', $inApp);
        $this->preferenceRepository->setChannel($userAccountId, $typeId, 'push', $push);
        $this->preferenceRepository->setChannel($userAccountId, $typeId, 'email', $email);
    }

    /**
     * @return iterable<string, array{bool, bool, bool}>
     */
    public static function channelCombinations(): iterable
    {
        foreach ([true, false] as $inApp) {
            foreach ([true, false] as $push) {
                foreach ([true, false] as $email) {
                    $name = sprintf('site %s, push %s, mail %s', $inApp ? 'on' : 'off', $push ? 'on' : 'off', $email ? 'on' : 'off');
                    yield $name => [$inApp, $push, $email];
                }
            }
        }
    }

    /**
     * The defect, as a test: a superadmin with « Site » off fell out of the
     * operational alert's list whatever the other two said, and so received
     * it by no channel at all. Kept now as soon as ANY channel is on.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('channelCombinations')]
    public function testAnOperationalAlertKeepsASuperadminAsSoonAsAnyChannelIsOn(bool $inApp, bool $push, bool $email): void
    {
        $service = $this->alertService(new \ArrayObject(), new \ArrayObject());
        $superadmin = $this->createSuperAdmin();
        $this->setChannels($superadmin, \Core\Alert\OperationalAlertService::TYPE_DEFAULT, $inApp, $push, $email);

        $recipients = array_column(
            $service->recipientsForType(\Core\Alert\OperationalAlertService::TYPE_DEFAULT),
            'userAccountId'
        );

        $this->assertSame($inApp || $push || $email ? [$superadmin] : [], $recipients);
        $this->assertSame($inApp || $push || $email, $service->hasRecipientForType(\Core\Alert\OperationalAlertService::TYPE_DEFAULT));
    }

    /**
     * The alert about e-mail cannot use e-mail (locked off), so for it a
     * superadmin is kept by « Site » or push — and push alone is enough.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('channelCombinations')]
    public function testTheMailAlertKeepsASuperadminBySiteOrPushAlone(bool $inApp, bool $push, bool $email): void
    {
        $service = $this->alertService(new \ArrayObject(), new \ArrayObject());
        $superadmin = $this->createSuperAdmin();
        $this->preferenceRepository->setChannel($superadmin, \Core\Alert\OperationalAlertService::TYPE_MAIL, 'in_app', $inApp);
        $this->preferenceRepository->setChannel($superadmin, \Core\Alert\OperationalAlertService::TYPE_MAIL, 'push', $push);

        $recipients = array_column(
            $service->recipientsForType(\Core\Alert\OperationalAlertService::TYPE_MAIL),
            'userAccountId'
        );

        $this->assertSame($inApp || $push ? [$superadmin] : [], $recipients);
    }

    /**
     * Ordinary broadcasts keep their rule exactly: « Site » off takes the
     * account out, whatever push and e-mail say.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('channelCombinations')]
    public function testAnOrdinaryBroadcastStillDecidesOnSiteAlone(bool $inApp, bool $push, bool $email): void
    {
        $service = $this->alertService(new \ArrayObject(), new \ArrayObject());
        $superadmin = $this->createSuperAdmin();
        $this->setChannels($superadmin, 'core.update_installed', $inApp, $push, $email);

        $recipients = array_column($service->recipientsForType('core.update_installed'), 'userAccountId');

        $this->assertSame($inApp ? [$superadmin] : [], $recipients);
    }

    /** A deactivated superadmin cannot sign in to act on an alert, and is not told it. */
    public function testAnOperationalAlertLeavesOutADeactivatedSuperadmin(): void
    {
        $service = $this->alertService(new \ArrayObject(), new \ArrayObject());
        $active = $this->createSuperAdmin();
        $this->createSuperAdmin(active: false);

        $this->assertSame(
            [$active],
            array_column($service->recipientsForType(\Core\Alert\OperationalAlertService::TYPE_DEFAULT), 'userAccountId')
        );
    }

    /**
     * Sent to a deactivated account by name — not only through a broadcast
     * audience — a notification reaches it by no channel (issue #1537): no
     * centre row, no push, no e-mail. RoleResolver's super-admin shortcut
     * does not read is_active, so the role check alone let it through.
     */
    public function testADeactivatedAccountNamedAsRecipientGetsNothing(): void
    {
        $mailed = new \ArrayObject();
        $pushed = new \ArrayObject();
        $service = $this->alertService($mailed, $pushed);
        $active = $this->createSuperAdmin();
        $inactive = $this->createSuperAdmin(active: false);
        foreach ([$active, $inactive] as $id) {
            $this->setChannels($id, 'core.update_installed', true, true, true);
        }

        $service->dispatch(
            'core.update_installed',
            [['userAccountId' => $active], ['userAccountId' => $inactive]],
            ['title' => 'Mise à jour', 'body' => 'Installée.']
        );

        $rows = $this->pdo->query('SELECT user_account_id FROM notifications')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([$active], array_map('intval', $rows));
    }

    /** Built without RoleResolver, the service still reads whether the account is active. */
    public function testWithoutARoleResolverADeactivatedAccountStillGetsNothing(): void
    {
        $active = $this->createUserAccount();
        $inactive = $this->createUserAccount();
        $this->pdo->exec('UPDATE user_accounts SET is_active = 0 WHERE id = ' . $inactive);

        $this->service->dispatch(
            self::TEST_TYPE,
            [['userAccountId' => $active, 'memberId' => null], ['userAccountId' => $inactive, 'memberId' => null]],
            ['title' => 'Titre', 'body' => 'Corps', 'url' => '/']
        );

        $rows = $this->pdo->query('SELECT user_account_id FROM notifications')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([$active], array_map('intval', $rows));
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM scheduled_actions WHERE payload LIKE '%\"user_account_id\":{$inactive}%'"
            )->fetchColumn(),
            'nothing queued for the deactivated account'
        );
    }

    /** All three channels on: one centre row, one e-mail, one push — never two of any. */
    public function testWithEveryChannelOnTheAlertDeliversEachChannelExactlyOnce(): void
    {
        $mailed = new \ArrayObject();
        $pushed = new \ArrayObject();
        $service = $this->alertService($mailed, $pushed);
        $superadmin = $this->createSuperAdmin();
        $this->setChannels($superadmin, \Core\Alert\OperationalAlertService::TYPE_DEFAULT, true, true, true);

        $service->dispatch(
            \Core\Alert\OperationalAlertService::TYPE_DEFAULT,
            $service->recipientsForType(\Core\Alert\OperationalAlertService::TYPE_DEFAULT),
            ['title' => 'Disque presque plein', 'body' => 'Corps', 'url' => '/config/maintenance']
        );

        $centre = $this->notificationRepository->findByUserAccountId($superadmin);
        $this->assertCount(1, $centre);
        $this->assertTrue($centre[0]->shownInCentre);
        $this->assertSame(1, $this->notificationRepository->countUnread($superadmin));
        $this->assertCount(1, $mailed);
        $this->assertCount(1, $pushed);
        $this->assertSame((int) $this->pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn(), 1);
    }

    /**
     * « Site » off, push and e-mail on: both leave, and nothing appears in
     * the bell or the list — the row that carried them is hidden and read.
     */
    public function testWithSiteOffTheAlertStillLeavesButShowsNothingInTheCentre(): void
    {
        $mailed = new \ArrayObject();
        $pushed = new \ArrayObject();
        $service = $this->alertService($mailed, $pushed);
        $superadmin = $this->createSuperAdmin();
        $this->setChannels($superadmin, \Core\Alert\OperationalAlertService::TYPE_DEFAULT, false, true, true);

        $service->dispatch(
            \Core\Alert\OperationalAlertService::TYPE_DEFAULT,
            $service->recipientsForType(\Core\Alert\OperationalAlertService::TYPE_DEFAULT),
            ['title' => 'Disque presque plein', 'body' => 'Corps', 'url' => '/config/maintenance']
        );

        $this->assertCount(1, $mailed);
        $this->assertCount(1, $pushed);
        $this->assertSame([], $this->notificationRepository->findByUserAccountId($superadmin));
        $this->assertSame(0, $this->notificationRepository->countByUserAccountId($superadmin));
        $this->assertSame(0, $this->notificationRepository->countUnread($superadmin));
        $this->assertSame([], $this->notificationRepository->findRecentUnread($superadmin));
    }

    /** Every channel off, even handed in directly: nothing is written at all. */
    public function testWithEveryChannelOffTheAlertWritesNothing(): void
    {
        $mailed = new \ArrayObject();
        $pushed = new \ArrayObject();
        $service = $this->alertService($mailed, $pushed);
        $superadmin = $this->createSuperAdmin();
        $this->setChannels($superadmin, \Core\Alert\OperationalAlertService::TYPE_DEFAULT, false, false, false);

        $service->dispatch(
            \Core\Alert\OperationalAlertService::TYPE_DEFAULT,
            [['userAccountId' => $superadmin, 'memberId' => null]],
            ['title' => 'T', 'body' => 'B']
        );

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn());
        $this->assertCount(0, $mailed);
        $this->assertCount(0, $pushed);
    }

    /** An ordinary type keeps writing its centre row with « Site » off, as before. */
    public function testAnOrdinaryTypeStillWritesItsCentreRowWithSiteOff(): void
    {
        $userId = $this->createUserAccount();
        $this->preferenceRepository->setChannel($userId, self::TEST_TYPE, 'in_app', false);

        $this->service->dispatch(self::TEST_TYPE, [['userAccountId' => $userId, 'memberId' => null]], [
            'title' => 'Titre', 'body' => 'Corps',
        ]);

        $records = $this->notificationRepository->findByUserAccountId($userId);
        $this->assertCount(1, $records);
        $this->assertTrue($records[0]->shownInCentre);
        $this->assertFalse($records[0]->isRead());
    }

    /** Only the two operational alert types carry the flag; a module type never can. */
    public function testOnlyTheOperationalAlertsMustLeaveTheSite(): void
    {
        $flagged = [];
        foreach ($this->service->getAllDeclaredTypes() as $type) {
            if ($type->mustLeaveSite) {
                $flagged[] = $type->id;
            }
        }
        sort($flagged);

        $this->assertSame(
            [\Core\Alert\OperationalAlertService::TYPE_DEFAULT, \Core\Alert\OperationalAlertService::TYPE_MAIL],
            $flagged
        );
    }

    /**
     * A switch is not a road (review of #1579): push on — its default —
     * with no subscribed device reaches nobody, so a superadmin whose only
     * channel left is push, and who never subscribed a device, is not a
     * recipient, and a send to them writes nothing at all.
     */
    public function testPushAloneWithoutADeviceIsNotAWayToReachASuperadmin(): void
    {
        $mailed = new \ArrayObject();
        $pushed = new \ArrayObject();
        $service = $this->alertService($mailed, $pushed);
        $superadmin = $this->createSuperAdmin(withDevice: false);
        $this->setChannels($superadmin, \Core\Alert\OperationalAlertService::TYPE_DEFAULT, false, true, false);

        $this->assertSame([], $service->recipientsForType(\Core\Alert\OperationalAlertService::TYPE_DEFAULT));
        $this->assertFalse($service->hasRecipientForType(\Core\Alert\OperationalAlertService::TYPE_DEFAULT));

        $service->dispatch(
            \Core\Alert\OperationalAlertService::TYPE_DEFAULT,
            [['userAccountId' => $superadmin, 'memberId' => null]],
            ['title' => 'T', 'body' => 'B']
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn());
    }

    public function testPushAloneWithADeviceReachesTheSuperadmin(): void
    {
        $pushed = new \ArrayObject();
        $service = $this->alertService(new \ArrayObject(), $pushed);
        $superadmin = $this->createSuperAdmin(withDevice: true);
        $this->setChannels($superadmin, \Core\Alert\OperationalAlertService::TYPE_DEFAULT, false, true, false);

        $recipients = $service->recipientsForType(\Core\Alert\OperationalAlertService::TYPE_DEFAULT);
        $this->assertSame([$superadmin], array_column($recipients, 'userAccountId'));

        $service->dispatch(\Core\Alert\OperationalAlertService::TYPE_DEFAULT, $recipients, ['title' => 'T', 'body' => 'B']);
        $this->assertCount(1, $pushed);
    }

    public function testEmailAloneWithAnAddressReachesTheSuperadmin(): void
    {
        $mailed = new \ArrayObject();
        $service = $this->alertService($mailed, new \ArrayObject());
        $superadmin = $this->createSuperAdmin(withDevice: false, email: 'seul@test.example');
        $this->setChannels($superadmin, \Core\Alert\OperationalAlertService::TYPE_DEFAULT, false, false, true);

        $recipients = $service->recipientsForType(\Core\Alert\OperationalAlertService::TYPE_DEFAULT);
        $this->assertSame([$superadmin], array_column($recipients, 'userAccountId'));

        $service->dispatch(\Core\Alert\OperationalAlertService::TYPE_DEFAULT, $recipients, ['title' => 'T', 'body' => 'B']);
        $this->assertSame(['seul@test.example'], $mailed->getArrayCopy());
    }

    /** E-mail on, but no address to send it to: the mail path refuses it, so it does not count. */
    public function testEmailAloneWithoutAnAddressIsNotAWayToReachASuperadmin(): void
    {
        $service = $this->alertService(new \ArrayObject(), new \ArrayObject());
        $superadmin = $this->createSuperAdmin(withDevice: false, email: '');
        $this->setChannels($superadmin, \Core\Alert\OperationalAlertService::TYPE_DEFAULT, false, false, true);

        $this->assertSame([], $service->recipientsForType(\Core\Alert\OperationalAlertService::TYPE_DEFAULT));
    }

    /**
     * One person repeating a gesture stops reaching the other at the hourly
     * ceiling, and the journal says so once, not once per attempt (#1934).
     */
    public function testOnePersonCannotFloodAnotherWithOneType(): void
    {
        $actor = $this->createUserAccount();
        $target = $this->createUserAccount();
        $ceiling = NotificationService::HOURLY_CEILING_PER_SENDER;

        for ($i = 0; $i < $ceiling + 3; $i++) {
            $this->dispatchFrom($actor, $target);
        }

        $this->assertSame($ceiling, $this->rowsOf($target));
        $this->assertCount(1, $this->journalContexts('notification_capped'));

        // Somebody else still reaches them, and this actor somebody else.
        $other = $this->createUserAccount();
        $this->dispatchFrom($other, $target);
        $this->dispatchFrom($actor, $other);
        $this->assertSame($ceiling + 1, $this->rowsOf($target));
        $this->assertSame(1, $this->rowsOf($other));
    }

    /**
     * Requests sent together all read the count before any of them wrote:
     * a first count that sees nothing must not let the send through.
     */
    public function testGesturesSentTogetherDoNotPassTheCeiling(): void
    {
        $actor = $this->createUserAccount();
        $target = $this->createUserAccount();
        for ($i = 0; $i < NotificationService::HOURLY_CEILING_PER_SENDER; $i++) {
            $this->dispatchFrom($actor, $target);
        }
        $this->notificationRepository = new class ($this->pdo, $this->encryption) extends NotificationRepository {
            public function countBySenderKeys(array $senderKeys, \DateTimeImmutable $since): array
            {
                return [];
            }
        };
        $late = new NotificationService(
            $this->notificationRepository,
            $this->subscriptionRepository,
            $this->preferenceRepository,
            $this->webPush,
            $this->settingService,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService($this->schedulerRepository),
            $this->userAccountRepository
        );
        $late->registerModuleTypes('test_module', [[
            'id' => self::TEST_TYPE,
            'label' => 'Chose arrivée',
            'description' => 'desc',
            'group' => 'Test',
            'role_min' => 'identified',
            'channels' => ['in_app' => 'on', 'push' => 'default_on', 'email' => 'default_on'],
        ]]);
        $queued = (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn();

        $late->dispatch(self::TEST_TYPE, [
            ['userAccountId' => $target, 'memberId' => null],
            ['userAccountId' => $target, 'memberId' => null],
        ], ['title' => 'Titre', 'body' => 'Corps'], $actor);

        $this->assertSame(NotificationService::HOURLY_CEILING_PER_SENDER, $this->rowsOf($target));
        $this->assertSame(
            $queued,
            (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn(),
            'neither push nor e-mail queued'
        );
    }

    public function testTheCeilingReopensOnceTheHourIsPast(): void
    {
        $actor = $this->createUserAccount();
        $target = $this->createUserAccount();
        for ($i = 0; $i < NotificationService::HOURLY_CEILING_PER_SENDER; $i++) {
            $this->dispatchFrom($actor, $target);
        }
        $this->pdo->prepare('UPDATE notifications SET created_at = ?')
            ->execute([(new \DateTimeImmutable('-61 minutes'))->format('Y-m-d H:i:s')]);

        $this->dispatchFrom($actor, $target);

        $this->assertSame(NotificationService::HOURLY_CEILING_PER_SENDER + 1, $this->rowsOf($target));
    }

    /** A send with no actor is the site's own: a reminder run is never cut. */
    public function testTheSitesOwnSendsHaveNoCeilingAndNoSenderKey(): void
    {
        $target = $this->createUserAccount();
        for ($i = 0; $i < NotificationService::HOURLY_CEILING_PER_SENDER + 1; $i++) {
            $this->dispatchFrom(null, $target);
        }

        $this->assertSame(NotificationService::HOURLY_CEILING_PER_SENDER + 1, $this->rowsOf($target));
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(sender_key) FROM notifications')->fetchColumn()
        );
    }

    private function dispatchFrom(?int $actor, int $target): void
    {
        $this->service->dispatch(
            self::TEST_TYPE,
            [['userAccountId' => $target, 'memberId' => null]],
            ['title' => 'Titre', 'body' => 'Corps'],
            $actor
        );
    }

    private function rowsOf(int $account): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_account_id = ?');
        $stmt->execute([$account]);

        return (int) $stmt->fetchColumn();
    }
}
