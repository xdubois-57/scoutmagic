<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Mail;

use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Notification\NotificationService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Mail\NewMessageNotifier;
use Modules\Rental\Repository\RentalAssetManagerRepository;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Service\ManagerRecipientResolver;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * « Nouveau message du locataire » (#720): who is told, and what they are
 * told — the booking, never the sender or the subject.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class NewMessageNotifierTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalAssetRepository $assets;
    private RentalAssetManagerRepository $managers;
    private RentalBookingRepository $bookings;
    private UserAccountRepository $accounts;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->assets = new RentalAssetRepository($this->pdo, $this->encryption);
        $this->managers = new RentalAssetManagerRepository($this->pdo);
        $this->bookings = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $this->scoutYearId = (new \Core\Config\ScoutYearService($this->pdo))->getCurrentYear()['id'];
    }

    public function testTheAssetsManagersAreToldWhichBookingAndWhereToReadIt(): void
    {
        $assetId = $this->asset('Local Saint-Georges', 'local-saint-georges');
        $accountId = $this->manager($assetId, 'gestionnaire@unite.be');
        $booking = $this->booking($assetId, 'LOC-K7Q2MX');

        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())->method('dispatch')->with(
            'rental.new_message',
            $this->callback(static fn(array $recipients): bool
                => array_column($recipients, 'userAccountId') === [$accountId]),
            $this->callback(static fn(array $payload): bool
                => $payload['title'] === 'Nouveau message du locataire — Local Saint-Georges'
                && str_contains($payload['body'], 'LOC-K7Q2MX')
                && $payload['url'] === '/mes-locations/local-saint-georges/reservations/' . $booking->id . '/messages')
        );

        $this->notifier($notifications)->messageFiled($booking, true);
    }

    /**
     * Issue #1121: a message whose sender the receiving server did not
     * vouch for is still announced, but never as « du locataire ».
     */
    public function testAnUnverifiedSenderIsAnnouncedAsPresentingItselfAsTheRenter(): void
    {
        $assetId = $this->asset('Local Saint-Georges', 'local-saint-georges');
        $this->manager($assetId, 'gestionnaire@unite.be');
        $booking = $this->booking($assetId, 'LOC-K7Q2MX');

        $payloads = [];
        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('dispatch')->willReturnCallback(
            static function (string $type, array $recipients, array $payload) use (&$payloads): void {
                $payloads[] = $payload;
            }
        );

        $this->notifier($notifications)->messageFiled($booking, false);

        $this->assertCount(1, $payloads);
        $this->assertSame(
            'Message non vérifié se présentant comme le locataire — Local Saint-Georges',
            $payloads[0]['title']
        );
        $this->assertStringContainsString("n'a pas confirmé son expéditeur", $payloads[0]['body']);
    }

    public function testNeitherTheSenderNorTheSubjectTravels(): void
    {
        $assetId = $this->asset('Local Saint-Georges', 'local-saint-georges');
        $this->manager($assetId, 'gestionnaire@unite.be');
        $booking = $this->booking($assetId, 'LOC-K7Q2MX');

        $payloads = [];
        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('dispatch')->willReturnCallback(
            static function (string $type, array $recipients, array $payload) use (&$payloads): void {
                $payloads[] = $payload;
            }
        );

        $this->notifier($notifications)->messageFiled($booking, true);

        $this->assertCount(1, $payloads);
        foreach (['Jeanne', 'Martin', 'jeanne@example.be'] as $secret) {
            $this->assertStringNotContainsString($secret, implode(' ', $payloads[0]));
        }
    }

    public function testAnAssetNobodyCanBeToldAboutTellsNobody(): void
    {
        $assetId = $this->asset('Local Saint-Georges', 'local-saint-georges');
        $this->manager($assetId, 'sans-compte@unite.be', withAccount: false);
        $booking = $this->booking($assetId, 'LOC-K7Q2MX');

        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->never())->method('dispatch');

        $this->notifier($notifications)->messageFiled($booking, true);
    }

    /**
     * A message written on the tracking page (#1966): announced once, by
     * the same notification, naming the booking and nothing it says.
     */
    public function testAPageMessageIsAnnouncedOnceWithoutItsText(): void
    {
        $assetId = $this->asset('Local Saint-Georges', 'local-saint-georges');
        $this->manager($assetId, 'gestionnaire@unite.be');
        $booking = $this->booking($assetId, 'LOC-K7Q2MX');

        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())->method('dispatch')->with(
            'rental.new_message',
            $this->anything(),
            $this->callback(static fn(array $payload): bool
                => $payload['title'] === 'Nouveau message du locataire — Local Saint-Georges'
                && str_contains($payload['body'], 'page de suivi de la réservation LOC-K7Q2MX')
                && !str_contains(implode(' ', $payload), 'Jeanne'))
        );

        $this->notifier($notifications)->messageWritten($booking);
    }

    /**
     * The case reported in #2015, end to end: a manager has a Desk account
     * and a confirmed secondary one, the latter a super-administrator. The
     * renter's message lands in BOTH bells, once each, with the link to the
     * booking's « Messages »; another asset's manager and a
     * super-administrator who manages nothing hear nothing.
     */
    public function testEveryAccountOfTheManagerFindsTheMessageInItsBell(): void
    {
        $assetId = $this->asset('Local Saint-Georges', 'local-saint-georges');
        $otherAsset = $this->asset('Chalet', 'chalet');
        $desk = $this->manager($assetId, 'gestionnaire@unite.be');
        $memberId = (int) $this->pdo->query('SELECT MAX(member_id) FROM rental_asset_managers')->fetchColumn();
        (new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption))->create(
            $memberId,
            'perso@exemple.be',
            \Core\Member\MemberEmail::SOURCE_MANUAL,
            \Core\Member\MemberEmail::STATUS_VALID,
            null,
            null
        );
        $secondary = $this->accounts->create('perso@exemple.be', true)->id;
        $otherManager = $this->manager($otherAsset, 'chalet@unite.be');
        $bystander = $this->accounts->create('admin@unite.be', true)->id;
        $booking = $this->booking($assetId, 'LOC-K7Q2MX');

        $this->notifier($this->realNotifications())->messageFiled($booking, true);

        $repository = new \Core\Notification\NotificationRepository($this->pdo, $this->encryption);
        foreach ([$desk, $secondary] as $accountId) {
            $this->assertNotNull($accountId);
            $records = $repository->findByUserAccountId($accountId);
            $this->assertCount(1, $records, 'one notification per account, never a duplicate');
            $this->assertSame(NewMessageNotifier::TYPE, $records[0]->typeId);
            $this->assertSame(
                '/mes-locations/local-saint-georges/reservations/' . $booking->id . '/messages',
                $records[0]->url
            );
        }
        $this->assertNotNull($otherManager);
        $this->assertSame([], $repository->findByUserAccountId($otherManager));
        $this->assertSame([], $repository->findByUserAccountId($bystander));
    }

    private function realNotifications(): NotificationService
    {
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $scheduler = new \Core\Scheduler\SchedulerService(new \Core\Scheduler\SchedulerRepository($this->pdo));
        $memberEmails = new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption);
        $service = new NotificationService(
            new \Core\Notification\NotificationRepository($this->pdo, $this->encryption),
            new \Core\Notification\PushSubscriptionRepository($this->pdo, $this->encryption),
            new \Core\Notification\NotificationPreferenceRepository($this->pdo),
            null,
            $settings,
            $journal,
            $scheduler,
            $this->accounts,
            new \Core\Security\RoleResolver(
                new MemberYearRepository($this->pdo),
                $this->encryption,
                $this->pdo,
                $memberEmails
            ),
            new \Core\Config\ScoutYearService($this->pdo)
        );
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/rental/module.json'),
            true
        );
        $service->registerModuleTypes('rental', $manifest['notifications']);

        return $service;
    }

    public function testTheTypeIsDeclaredInTheManifest(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/rental/module.json'),
            true
        );

        $this->assertContains(NewMessageNotifier::TYPE, array_column($manifest['notifications'], 'id'));
        $this->assertNotContains('rental.mail_proposition', array_column($manifest['notifications'], 'id'));
    }

    public function testAFailureIsJournaledWithoutItsTextAndNeverThrown(): void
    {
        $assetId = $this->asset('Local Saint-Georges', 'local-saint-georges');
        $this->manager($assetId, 'gestionnaire@unite.be');
        $booking = $this->booking($assetId, 'LOC-K7Q2MX');

        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('dispatch')->willThrowException(
            new \RuntimeException('SMTP refused jeanne@example.be')
        );

        $this->notifier($notifications)->messageFiled($booking, true);

        $row = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'rental_new_message_not_sent'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'the failure must leave a trace an operator can find');
        $this->assertSame('error', $row['level']);
        $this->assertStringContainsString('LOC-K7Q2MX', (string) $row['description']);
        $this->assertStringContainsString('RuntimeException', (string) $row['description']);
        $this->assertStringNotContainsString('jeanne@example.be', (string) $row['description'] . $row['context']);
    }

    private function notifier(NotificationService $notifications): NewMessageNotifier
    {
        return new NewMessageNotifier(
            $notifications,
            new ManagerRecipientResolver(
                $this->managers,
                new \Core\Member\MemberAccountResolver(
                    new MemberYearRepository($this->pdo),
                    new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption),
                    $this->accounts
                ),
                new JournalService(new JournalRepository($this->pdo))
            ),
            $this->assets,
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function asset(string $name, string $slug): int
    {
        return $this->assets->create($name, $name, $slug, 60, 1, '18:00', '11:00', null, true);
    }

    private function manager(int $assetId, string $email, bool $withAccount = true): ?int
    {
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-' . strtoupper(substr(md5($email . $assetId), 0, 8)));
        RentalTestHelper::insertMemberYear($this->pdo, $this->encryption, $memberId, $this->scoutYearId, $email);
        $this->managers->grant($assetId, $memberId, false);

        return $withAccount ? $this->accounts->create($email)->id : null;
    }

    private function booking(int $assetId, string $reference): RentalBooking
    {
        $created = $this->bookings->create(
            $assetId, $reference, '2027-07-01', '2027-07-04', 1, 20, null,
            ['name' => 'Jeanne Martin', 'email' => 'jeanne@example.be', 'phone' => null, 'organisation' => null, 'purpose' => null, 'comment' => null],
            null, null, null, 'v1', str_repeat('0', 64), 'v1', str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-01 10:00:00')
        );
        $booking = $this->bookings->findById($created['id']);
        $this->assertNotNull($booking);

        return $booking;
    }
}
