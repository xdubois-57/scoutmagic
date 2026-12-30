<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Reminder;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Reminder\ReminderKind;
use Modules\Rental\Reminder\ReminderPlanner;
use Modules\Rental\Repository\RentalAssetManagerRepository;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalComplianceRepository;
use Modules\Rental\Repository\RentalReminderRepository;
use Modules\Rental\Service\RentalComplianceService;
use Modules\Rental\Service\RentalReminderService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * Sending the reminders, down the right channel, once (§6.29).
 *
 * Two rules carry this file:
 *
 * - **Two channels that must never be confused.** `NotificationService`
 *   targets `user_accounts`; a renter has none, so their one reminder is an
 *   email. Dispatching it as a notification would not fail — it would
 *   silently reach nobody.
 * - **Once.** The task runs daily and asks the same questions every
 *   morning. A unit that gets the same notification thirty times learns to
 *   ignore the channel, which is worse than not reminding at all.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RentalReminderServiceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalBookingRepository $bookingRepository;
    private RentalAssetRepository $assetRepository;
    private RentalAssetManagerRepository $managerRepository;
    private RentalComplianceService $complianceService;
    private RentalReminderRepository $reminderRepository;
    private int $assetId;
    private int $scoutYearId;

    /** @var array<int, array{typeId: string, recipients: array<int, array{userAccountId: int, memberId: ?int}>, payload: array<string, mixed>}> */
    private array $dispatched = [];

    /** @var array<int, string> booking references whose renter was emailed */
    private array $emailed = [];

    /**
     * What the practical-info email was handed as « Vos contacts sur place »,
     * one entry per email (issue #1597).
     *
     * @var array<int, array<int, array{display_name: string, phone: ?string}>>
     */
    private array $contactsSent = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->bookingRepository = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->assetRepository = new RentalAssetRepository($this->pdo, $this->encryption);
        $this->managerRepository = new RentalAssetManagerRepository($this->pdo);
        $this->reminderRepository = new RentalReminderRepository($this->pdo);

        $settingService = new SettingService(new SettingRepository($this->pdo));
        $stmt = $this->pdo->prepare(
            'INSERT INTO settings (module_id, setting_key, setting_value, setting_type, label, description)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            'rental',
            RentalComplianceService::SETTING_LABEL_SUGGESTIONS,
            'Attestation incendie',
            'text',
            'Intitulés',
            'Suggestions.',
        ]);

        $this->complianceService = new RentalComplianceService(
            new RentalComplianceRepository($this->pdo),
            $settingService,
            new JournalService(new JournalRepository($this->pdo))
        );

        $this->scoutYearId = (new \Core\Config\ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $this->assetId = $this->assetRepository->create(
            'Local',
            'Local Saint-Georges',
            'local-saint-georges',
            60,
            1,
            '18:00',
            '11:00',
            null,
            true
        );
    }

    // ── Test doubles ────────────────────────────────────────────────────

    private function notificationService(): \Core\Notification\NotificationService
    {
        $service = $this->createStub(\Core\Notification\NotificationService::class);
        $service->method('dispatch')->willReturnCallback(
            function (string $typeId, array $recipients, array $payload) : void {
                $this->dispatched[] = ['typeId' => $typeId, 'recipients' => $recipients, 'payload' => $payload];
            }
        );

        return $service;
    }

    private function mailService(bool $succeeds = true): \Modules\Rental\Service\RentalBookingMailService
    {
        $service = $this->createStub(\Modules\Rental\Service\RentalBookingMailService::class);
        $service->method('sendPracticalInfo')->willReturnCallback(
            function (
                RentalBooking $booking,
                \Modules\Rental\Repository\RentalAsset $asset,
                array $contacts = []
            ) use ($succeeds): bool {
                if ($succeeds) {
                    $this->emailed[] = $booking->reference;
                    $this->contactsSent[] = $contacts;
                }

                return $succeeds;
            }
        );

        return $service;
    }

    /** Every account of a member, as production resolves it (#2015). */
    private function memberAccounts(): \Core\Member\MemberAccountResolver
    {
        return new \Core\Member\MemberAccountResolver(
            new MemberYearRepository($this->pdo),
            new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption),
            new UserAccountRepository($this->pdo, $this->encryption)
        );
    }

    private function service(
        ?\Core\Notification\NotificationService $notifications = null,
        ?\Modules\Rental\Service\RentalBookingMailService $mail = null
    ): RentalReminderService {
        return new RentalReminderService(
            $this->bookingRepository,
            $this->assetRepository,
            $this->managerRepository,
            $this->complianceService,
            $this->reminderRepository,
            new ReminderPlanner(),
            $this->memberAccounts(),
            new JournalService(new JournalRepository($this->pdo)),
            $notifications,
            null,
            null,
            null,
            $mail
        );
    }

    /**
     * The same service, with the renter contacts wired — which is how the
     * task handler and `public/index.php` build it, and the only way the
     * practical-info email can name anybody (issue #1597).
     */
    private function serviceWithRenterContacts(
        \Modules\Rental\Service\RentalBookingMailService $mail
    ): RentalReminderService {
        $connection = \Core\Database\Connection::withPdo($this->pdo);
        $journal = new JournalService(new JournalRepository($this->pdo));

        return new RentalReminderService(
            $this->bookingRepository,
            $this->assetRepository,
            $this->managerRepository,
            $this->complianceService,
            $this->reminderRepository,
            new ReminderPlanner(),
            $this->memberAccounts(),
            $journal,
            mailService: $mail,
            managerService: new \Modules\Rental\Service\RentalManagerService(
                $this->managerRepository,
                new \Core\Member\MemberService(
                    new MemberYearRepository($this->pdo),
                    new \Core\Member\Repository\MemberProfileRepository($connection, $this->encryption)
                ),
                $journal
            ),
            scoutYearService: new \Core\Config\ScoutYearService($this->pdo)
        );
    }

    /**
     * The same service, with the per-asset overrides wired — which is how
     * `public/index.php` builds it, and the only way the compliance window
     * can be anything but the shipped sixty days.
     */
    private function serviceWithOverrides(
        ?\Core\Notification\NotificationService $notifications = null
    ): RentalReminderService {
        return new RentalReminderService(
            $this->bookingRepository,
            $this->assetRepository,
            $this->managerRepository,
            $this->complianceService,
            $this->reminderRepository,
            new ReminderPlanner(),
            $this->memberAccounts(),
            new JournalService(new JournalRepository($this->pdo)),
            $notifications,
            null,
            null,
            null,
            null,
            new \Modules\Rental\Repository\RentalAssetReminderRepository($this->pdo),
            new SettingService(new SettingRepository($this->pdo))
        );
    }

    /**
     * Declare a reminder's unit-wide default the way the module does —
     * **scoped to `rental`**, which is the whole point of the two tests
     * below.
     */
    private function saveUnitDefault(ReminderKind $kind, int $days): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO settings (module_id, setting_key, setting_value, setting_type, label, description)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            'rental',
            $kind->settingKey(),
            (string) $days,
            'number',
            $kind->label(),
            'Délai.',
        ]);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function addManagerWithAccount(string $email): int
    {
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-' . strtoupper(substr(md5($email), 0, 8)));
        RentalTestHelper::insertMemberYear($this->pdo, $this->encryption, $memberId, $this->scoutYearId, $email);
        $this->managerRepository->grant($this->assetId, $memberId, false);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([
            $this->encryption->encrypt($email, 'user_accounts.email'),
            $this->encryption->blindIndex(strtolower($email), 'email'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function addManagerNamed(
        string $email,
        string $firstName,
        string $lastName,
        bool $isRenterContact,
        ?int $assetId = null
    ): void {
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-' . strtoupper(substr(md5($email), 0, 8)));
        RentalTestHelper::insertMemberYear(
            $this->pdo,
            $this->encryption,
            $memberId,
            $this->scoutYearId,
            $email,
            $firstName,
            null,
            $lastName
        );
        $this->managerRepository->grant($assetId ?? $this->assetId, $memberId, $isRenterContact);
    }

    private function addManagerWithoutAccount(string $email): void
    {
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-' . strtoupper(substr(md5($email), 0, 8)));
        RentalTestHelper::insertMemberYear($this->pdo, $this->encryption, $memberId, $this->scoutYearId, $email);
        $this->managerRepository->grant($this->assetId, $memberId, false);
    }

    private function createBooking(
        string $reference = 'LOC-K7Q2M4',
        string $arrival = '2027-07-01',
        string $departure = '2027-07-04',
        BookingStatus $status = BookingStatus::CONFIRMED,
        string $receivedAt = '2027-01-01 10:00:00'
    ): RentalBooking {
        $created = $this->bookingRepository->create(
            $this->assetId,
            $reference,
            $arrival,
            $departure,
            1,
            20,
            null,
            [
                'name' => 'Jeanne Martin',
                'email' => 'jeanne@example.be',
                'phone' => null,
                'organisation' => null,
                'purpose' => null,
                'comment' => null,
            ],
            null,
            null,
            null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            new \DateTimeImmutable($receivedAt)
        );

        if ($status !== BookingStatus::RECEIVED) {
            $this->bookingRepository->setStatus($created['id'], $status, new \DateTimeImmutable($receivedAt));
        }

        $booking = $this->bookingRepository->findById($created['id']);
        $this->assertNotNull($booking);

        return $booking;
    }

    /**
     * @return string[]
     */
    private function dispatchedTypeIds(): array
    {
        return array_map(static fn(array $entry) => $entry['typeId'], $this->dispatched);
    }

    // ── The two channels (§6.29) ────────────────────────────────────────

    public function testAnInternalReminderGoesToTheManagersOfThatAsset(): void
    {
        $accountId = $this->addManagerWithAccount('chef@unite.be');
        $this->createBooking(arrival: '2027-07-10', departure: '2027-07-13');

        $this->service($this->notificationService(), $this->mailService())
            ->run(new \DateTimeImmutable('2027-07-01'));

        $contractMissing = array_values(array_filter(
            $this->dispatched,
            static fn(array $e) => $e['typeId'] === ReminderKind::CONTRACT_MISSING->notificationTypeId()
        ));

        $this->assertCount(1, $contractMissing);
        $this->assertSame([['userAccountId' => $accountId, 'memberId' => null]], array_map(
            static fn(array $r) => ['userAccountId' => $r['userAccountId'], 'memberId' => null],
            $contractMissing[0]['recipients']
        ));
    }

    public function testWithoutTheStayFeaturesNoInventoryIsEverChased(): void
    {
        // There is no inventory to be missing, so chasing one would be
        // chasing a manager for something the site does not offer them.
        $this->addManagerWithAccount('chef@unite.be');
        $this->createBooking(arrival: '2027-06-30', departure: '2027-07-04');

        $this->service($this->notificationService(), $this->mailService())
            ->run(new \DateTimeImmutable('2027-07-02'));

        $this->assertNotContains(
            ReminderKind::ARRIVAL_INVENTORY->notificationTypeId(),
            $this->dispatchedTypeIds()
        );
    }

    /**
     * An asset with nothing to walk has its minimal inventory to sign
     * (#989, lot G), and it is chased like any other — a mark stored for
     * the step before counts for nothing: an inventory is never ticked.
     */
    public function testAMinimalInventoryIsChasedAndAnOldTickStopsNothing(): void
    {
        $this->addManagerWithAccount('chef@unite.be');
        $booking = $this->createBooking(arrival: '2027-06-30', departure: '2027-07-04');
        $marks = new \Modules\Rental\Repository\RentalMilestoneMarkRepository($this->pdo);
        $marks->mark($booking->id, \Modules\Rental\Booking\BookingMilestones::ARRIVAL_INVENTORY, null, new \DateTimeImmutable('2027-06-30'));
        $stay = $this->createStub(\Modules\Rental\Service\RentalStayService::class);
        $stay->method('keepsInventoryFor')->willReturn(false);
        $stay->method('inventoryValidations')->willReturn([]);
        $stay->method('settlementsFor')->willReturn([]);

        (new RentalReminderService(
            $this->bookingRepository,
            $this->assetRepository,
            $this->managerRepository,
            $this->complianceService,
            $this->reminderRepository,
            new ReminderPlanner(),
            $this->memberAccounts(),
            new JournalService(new JournalRepository($this->pdo)),
            $this->notificationService(),
            stayService: $stay,
            markRepository: $marks
        ))->run(new \DateTimeImmutable('2027-07-02'));

        $this->assertContains(ReminderKind::ARRIVAL_INVENTORY->notificationTypeId(), $this->dispatchedTypeIds());
    }

    public function testTheRentersReminderGoesByEmailAndNeverAsANotification(): void
    {
        // The distinction §6.29 is emphatic about: a renter has no
        // user_account, so a notification would silently reach nobody.
        $this->addManagerWithAccount('chef@unite.be');
        $booking = $this->createBooking(arrival: '2027-07-05', departure: '2027-07-08');

        $this->service($this->notificationService(), $this->mailService())
            ->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertSame([$booking->reference], $this->emailed);
        $this->assertNotContains(
            ReminderKind::PRACTICAL_INFO->notificationTypeId(),
            $this->dispatchedTypeIds()
        );
    }

    /**
     * « Vos contacts sur place » never appeared in the practical-info email:
     * the pass called sendPracticalInfo() with no third argument, so the list
     * was always empty (issue #1597). The managers flagged as the renter's
     * contact are named in it; the others are not.
     */
    public function testThePracticalInfoEmailNamesTheManagersMarkedAsRenterContacts(): void
    {
        $this->addManagerNamed('paul@unite.be', 'Paul', 'Durand', isRenterContact: true);
        $this->addManagerNamed('anne@unite.be', 'Anne', 'Leroy', isRenterContact: false);
        $booking = $this->createBooking(arrival: '2027-07-05', departure: '2027-07-08');

        $this->serviceWithRenterContacts($this->mailService())->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertSame([$booking->reference], $this->emailed);
        $this->assertCount(1, $this->contactsSent);
        $names = implode(' | ', array_column($this->contactsSent[0], 'display_name'));
        $this->assertStringContainsString('Paul', $names, 'the flagged manager is the renter\'s contact');
        $this->assertStringNotContainsString('Anne', $names, 'a manager nobody flagged is not shown to the renter');
        $this->assertCount(1, $this->contactsSent[0]);
    }

    public function testThePracticalInfoEmailStillGoesWhenNoManagerIsMarkedAsRenterContact(): void
    {
        $this->addManagerNamed('anne@unite.be', 'Anne', 'Leroy', isRenterContact: false);
        $booking = $this->createBooking(arrival: '2027-07-05', departure: '2027-07-08');

        $this->serviceWithRenterContacts($this->mailService())->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertSame([$booking->reference], $this->emailed);
        $this->assertSame([[]], $this->contactsSent);
    }

    /**
     * A contact is the one of the asset the booking is for, not of the unit:
     * another hall's flagged manager is nobody the renter should call.
     */
    public function testAnotherAssetsRenterContactIsNotNamedInThePracticalInfoEmail(): void
    {
        $otherAssetId = $this->assetRepository->create(
            'Autre',
            'Autre local',
            'autre-local',
            30,
            1,
            '18:00',
            '11:00',
            null,
            true
        );
        $this->addManagerNamed('paul@unite.be', 'Paul', 'Durand', isRenterContact: true, assetId: $otherAssetId);
        $this->createBooking(arrival: '2027-07-05', departure: '2027-07-08');

        $this->serviceWithRenterContacts($this->mailService())->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertSame([[]], $this->contactsSent);
    }

    /**
     * A manager whose stored data cannot be read must not cost the renter
     * their reminder: the lookup throwing used to leave the claim recorded,
     * and a practical-info email is said once — so it was suppressed for
     * good, and the rest of the pass with it. The email goes without the
     * block, as it did before the contacts existed, and the failure is
     * journaled without a name.
     */
    public function testAFailingContactLookupStillSendsThePracticalInfoWithoutContacts(): void
    {
        $managers = $this->createStub(\Modules\Rental\Service\RentalManagerService::class);
        $managers->method('listRenterContactsForAsset')->willThrowException(new \RuntimeException('cannot decrypt'));
        $booking = $this->createBooking(arrival: '2027-07-05', departure: '2027-07-08');

        $service = new RentalReminderService(
            $this->bookingRepository,
            $this->assetRepository,
            $this->managerRepository,
            $this->complianceService,
            $this->reminderRepository,
            new ReminderPlanner(),
            $this->memberAccounts(),
            new JournalService(new JournalRepository($this->pdo)),
            mailService: $this->mailService(),
            managerService: $managers,
            scoutYearService: new \Core\Config\ScoutYearService($this->pdo)
        );
        $service->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertSame([$booking->reference], $this->emailed);
        $this->assertSame([[]], $this->contactsSent);
        $logged = $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'rental_reminder_contacts_unreadable'"
        )->fetchColumn();
        $this->assertSame(1, (int) $logged, 'the unit can see that the block was left out');
    }

    public function testEveryInternalReminderTypeIsDeclaredInTheManifest(): void
    {
        // NotificationService throws on an undeclared type — a runtime
        // failure for a code-level mistake, and one that would only show up
        // the day a particular reminder first came due.
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/rental/module.json'),
            true
        );
        $this->assertIsArray($manifest);

        $declared = array_column($manifest['notifications'] ?? [], 'id');

        foreach (RentalReminderService::declaredNotificationTypeIds() as $typeId) {
            $this->assertContains($typeId, $declared, $typeId . ' is dispatched but never declared.');
        }
    }

    public function testAManagerWithNoAccountIsSkippedRatherThanGuessedAt(): void
    {
        $this->addManagerWithoutAccount('jamais.connecte@unite.be');
        $this->createBooking(arrival: '2027-07-10', departure: '2027-07-13');

        $this->service($this->notificationService(), $this->mailService())
            ->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertSame([], $this->dispatched);
    }

    /**
     * The reminders follow the same rule as a new request (#708, IT-05):
     * with nobody on the asset to tell, the Staff d'U is told.
     */
    public function testWithNoReachableManagerAReminderGoesToTheStaff(): void
    {
        $this->addManagerWithoutAccount('jamais.connecte@unite.be');
        $staffMember = RentalTestHelper::insertMember($this->pdo, 'D-STAFFDU');
        RentalTestHelper::insertMemberYear($this->pdo, $this->encryption, $staffMember, $this->scoutYearId, 'staffdu@unite.be');
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')->execute([
            $this->encryption->encrypt('staffdu@unite.be', 'user_accounts.email'),
            $this->encryption->blindIndex('staffdu@unite.be', 'email'),
        ]);
        $staffAccount = (int) $this->pdo->lastInsertId();
        $this->createBooking(arrival: '2027-07-10', departure: '2027-07-13');

        $service = new RentalReminderService(
            $this->bookingRepository,
            $this->assetRepository,
            $this->managerRepository,
            $this->complianceService,
            $this->reminderRepository,
            new ReminderPlanner(),
            $this->memberAccounts(),
            new JournalService(new JournalRepository($this->pdo)),
            $this->notificationService(),
            recipientResolver: new \Modules\Rental\Service\ManagerRecipientResolver(
                $this->managerRepository,
                $this->memberAccounts(),
                new JournalService(new JournalRepository($this->pdo)),
                static fn(): array => [$staffMember]
            )
        );
        $service->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertNotSame([], $this->dispatched);
        foreach ($this->dispatched as $dispatch) {
            $this->assertSame([$staffAccount], array_column($dispatch['recipients'], 'userAccountId'));
        }
    }

    /**
     * A step ticked by hand stops its reminder (#708, IT-14): a signed
     * copy handed over in person is not chased as « Copie signée du contrat
     * non reçue » (IT-16).
     */
    public function testAStepTickedByHandIsNotChased(): void
    {
        $this->addManagerWithAccount('chef@unite.be');
        $booking = $this->createBooking(arrival: '2027-07-10', departure: '2027-07-13');
        $marks = new \Modules\Rental\Repository\RentalMilestoneMarkRepository($this->pdo);
        // The contract reminder chases the renter's signed copy (#708,
        // IT-16): ticking that step by hand stops it.
        $marks->mark($booking->id, \Modules\Rental\Booking\BookingMilestones::SIGNED_COPY_RECEIVED, null, new \DateTimeImmutable('2027-06-20'));

        $service = new RentalReminderService(
            $this->bookingRepository,
            $this->assetRepository,
            $this->managerRepository,
            $this->complianceService,
            $this->reminderRepository,
            new ReminderPlanner(),
            $this->memberAccounts(),
            new JournalService(new JournalRepository($this->pdo)),
            $this->notificationService(),
            documentService: $this->createStub(\Modules\Rental\Service\RentalDocumentService::class),
            markRepository: $marks
        );
        $service->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertNotContains(
            ReminderKind::CONTRACT_MISSING->notificationTypeId(),
            array_column($this->dispatched, 'typeId')
        );
    }

    /**
     * The daily pass brings a debt written off and paid since into the
     * receivable (#2216, part B) — and a failure there never stops the
     * reminders.
     */
    public function testTheDailyPassCollectsAbandonedDebtsPaidLateWhateverHappens(): void
    {
        $payments = $this->createMock(\Modules\Rental\Service\RentalPaymentService::class);
        $payments->expects($this->once())->method('collectAbandonedDebtsPaidLate')
            ->willThrowException(new \RuntimeException('Finance down'));
        $this->addManagerWithAccount('chef@unite.be');
        $this->complianceService->add($this->assetId, 'Attestation incendie', '2027-07-15', null);

        $service = new RentalReminderService(
            $this->bookingRepository,
            $this->assetRepository,
            $this->managerRepository,
            $this->complianceService,
            $this->reminderRepository,
            new ReminderPlanner(),
            $this->memberAccounts(),
            new JournalService(new JournalRepository($this->pdo)),
            $this->notificationService(),
            paymentService: $payments
        );

        $this->assertSame(1, $service->run(new \DateTimeImmutable('2027-07-01')));
        $this->assertContains(ReminderKind::COMPLIANCE_EXPIRING->notificationTypeId(), $this->dispatchedTypeIds());
        $journal = (string) json_encode($this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC));
        $this->assertStringContainsString('rental_abandoned_debt_pass_failed', $journal);
        $this->assertStringNotContainsString('Finance down', $journal);
    }

    /**
     * The renter's own reminder before the hold ends (#708, IT-16) goes out
     * while their copy is awaited — and no longer once the manager ticked
     * « Contrat signé reçu » by hand: a copy handed over in person.
     */
    public function testTheSignedCopyReminderStopsOnceTheCopyIsTickedByHand(): void
    {
        $sentFor = function (bool $tickedByHand): array {
            $booking = $this->createBooking(
                reference: $tickedByHand ? 'LOC-K7Q2M5' : 'LOC-K7Q2M6',
                arrival: '2027-07-10',
                departure: '2027-07-13',
                status: BookingStatus::CONTRACT_SENT
            );
            $this->bookingRepository->setHold(
                $booking->id,
                new \DateTimeImmutable('2027-06-03 12:00:00'),
                \Modules\Rental\Booking\HoldOrigin::AUTOMATIC
            );
            $marks = new \Modules\Rental\Repository\RentalMilestoneMarkRepository($this->pdo);
            if ($tickedByHand) {
                $marks->mark($booking->id, \Modules\Rental\Booking\BookingMilestones::SIGNED_COPY_RECEIVED, null, new \DateTimeImmutable('2027-05-30'));
            }

            $contract = new \Modules\Rental\Document\RentalDocument(
                1,
                $booking->id,
                1,
                \Modules\Rental\Document\DocumentType::CONTRACT,
                1,
                true,
                'contrat.pdf',
                100,
                new \DateTimeImmutable('2027-05-20'),
                null,
                new \DateTimeImmutable('2027-05-20')
            );
            $documents = $this->createStub(\Modules\Rental\Service\RentalDocumentService::class);
            $documents->method('forBooking')->willReturn([$contract]);

            $reminded = [];
            $mail = $this->createStub(\Modules\Rental\Service\RentalBookingMailService::class);
            $mail->method('sendSignedCopyReminder')->willReturnCallback(
                function (RentalBooking $b) use (&$reminded): bool {
                    $reminded[] = $b->reference;

                    return true;
                }
            );

            $service = new RentalReminderService(
                $this->bookingRepository,
                $this->assetRepository,
                $this->managerRepository,
                $this->complianceService,
                $this->reminderRepository,
                new ReminderPlanner(),
                $this->memberAccounts(),
                new JournalService(new JournalRepository($this->pdo)),
                $this->notificationService(),
                documentService: $documents,
                mailService: $mail,
                markRepository: $marks
            );
            $service->run(new \DateTimeImmutable('2027-06-01'));

            return array_values(array_filter($reminded, static fn(string $r): bool => $r === $booking->reference));
        };

        $this->assertSame(['LOC-K7Q2M6'], $sentFor(false), 'the path is reached while the copy is awaited');
        $this->assertSame([], $sentFor(true));
    }

    public function testWithoutANotificationServiceNothingInternalIsClaimedAsSent(): void
    {
        // Nothing went out, so nothing has been said: the claim is released
        // rather than leaving the reminder permanently suppressed by a
        // failure nobody saw.
        $this->addManagerWithAccount('chef@unite.be');
        $booking = $this->createBooking(arrival: '2027-07-10', departure: '2027-07-13');

        $this->service(null, $this->mailService())->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertFalse($this->reminderRepository->hasBeenSent(
            'booking',
            $booking->id,
            ReminderKind::CONTRACT_MISSING
        ));
    }

    public function testAFailedRenterEmailIsNotRecordedAsSentEither(): void
    {
        $this->addManagerWithAccount('chef@unite.be');
        $booking = $this->createBooking(arrival: '2027-07-05', departure: '2027-07-08');

        $this->service($this->notificationService(), $this->mailService(succeeds: false))
            ->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertFalse($this->reminderRepository->hasBeenSent(
            'booking',
            $booking->id,
            ReminderKind::PRACTICAL_INFO
        ));
    }

    // ── Once, and only once ─────────────────────────────────────────────

    public function testTheSameReminderIsNotSentTwice(): void
    {
        $this->addManagerWithAccount('chef@unite.be');
        $this->createBooking(arrival: '2027-07-10', departure: '2027-07-13');

        $service = $this->service($this->notificationService(), $this->mailService());
        $service->run(new \DateTimeImmutable('2027-07-01'));
        $firstRun = count($this->dispatched);

        $service->run(new \DateTimeImmutable('2027-07-02'));

        $this->assertGreaterThan(0, $firstRun);
        $this->assertCount($firstRun, $this->dispatched, 'A second day must not repeat what was already said.');
    }

    public function testTwoOverlappingRunsStillSendOnce(): void
    {
        // Shared hosting makes an overlap entirely possible when one run is
        // slow. The claim is a compare-and-set, so the loser does nothing.
        $this->addManagerWithAccount('chef@unite.be');
        $booking = $this->createBooking();

        $today = new \DateTimeImmutable('2027-07-02');

        $this->assertTrue($this->reminderRepository->claim('booking', $booking->id, ReminderKind::ARRIVAL_INVENTORY, $today));
        $this->assertFalse($this->reminderRepository->claim('booking', $booking->id, ReminderKind::ARRIVAL_INVENTORY, $today));
    }

    public function testForgettingAReminderLetsItFireAgain(): void
    {
        // The case this exists for: a manager pushes a due date back a
        // month, and the warning they already got is about a deadline that
        // no longer exists.
        $booking = $this->createBooking();
        $today = new \DateTimeImmutable('2027-07-02');

        $this->reminderRepository->claim('booking', $booking->id, ReminderKind::DEPOSIT_MISSING, $today);
        $this->reminderRepository->forget('booking', $booking->id, ReminderKind::DEPOSIT_MISSING);

        $this->assertTrue($this->reminderRepository->claim('booking', $booking->id, ReminderKind::DEPOSIT_MISSING, $today));
    }

    public function testDifferentRemindersAboutOneBookingDoNotSuppressEachOther(): void
    {
        $booking = $this->createBooking();
        $today = new \DateTimeImmutable('2027-07-02');

        $this->assertTrue($this->reminderRepository->claim('booking', $booking->id, ReminderKind::DEPOSIT_MISSING, $today));
        $this->assertTrue($this->reminderRepository->claim('booking', $booking->id, ReminderKind::CONTRACT_MISSING, $today));
    }

    // ── …unless it is worth asking again (IT-07) ────────────────────────

    /**
     * Money that has not arrived is worth asking about a second time: the
     * answer can change between two Mondays. The cadence lives in the
     * claim's WHERE clause rather than in a loosened unique index — that
     * index is matched by NAME and never dropped, so redefining it would
     * have changed nothing at all on an installed site.
     */
    public function testAnUnpaidDepositIsChasedAgainAfterTheCadenceHasPassed(): void
    {
        $booking = $this->createBooking();

        $this->assertTrue($this->reminderRepository->claim(
            'booking',
            $booking->id,
            ReminderKind::DEPOSIT_MISSING,
            new \DateTimeImmutable('2027-06-01'),
            7
        ));

        $this->assertTrue($this->reminderRepository->claim(
            'booking',
            $booking->id,
            ReminderKind::DEPOSIT_MISSING,
            new \DateTimeImmutable('2027-06-08'),
            7
        ));
    }

    public function testTheSameReminderIsStillRefusedBeforeTheCadenceHasPassed(): void
    {
        $booking = $this->createBooking();

        $this->reminderRepository->claim(
            'booking',
            $booking->id,
            ReminderKind::DEPOSIT_MISSING,
            new \DateTimeImmutable('2027-06-01'),
            7
        );

        $this->assertFalse($this->reminderRepository->claim(
            'booking',
            $booking->id,
            ReminderKind::DEPOSIT_MISSING,
            new \DateTimeImmutable('2027-06-05'),
            7
        ));
    }

    /**
     * Carried forward, never duplicated: a table growing one row per send
     * is a table `RentalRetentionService` then has to purge, and the unique
     * index is what stops two overlapping ticks both sending.
     */
    public function testARepeatedReminderCarriesItsRowForwardRatherThanAddingOne(): void
    {
        $booking = $this->createBooking();

        $this->reminderRepository->claim('booking', $booking->id, ReminderKind::DEPOSIT_MISSING, new \DateTimeImmutable('2027-06-01'), 7);
        $this->reminderRepository->claim('booking', $booking->id, ReminderKind::DEPOSIT_MISSING, new \DateTimeImmutable('2027-06-08'), 7);

        $stmt = $this->pdo->prepare(
            'SELECT sent_on FROM rental_reminders_sent
             WHERE subject_type = ? AND subject_id = ? AND reminder_key = ?'
        );
        $stmt->execute(['booking', $booking->id, ReminderKind::DEPOSIT_MISSING->value]);
        $rows = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertSame(['2027-06-08'], $rows);
    }

    /**
     * An inventory nobody recorded will still be true next week, and saying
     * it every Monday teaches the unit to ignore the whole channel — which
     * is worse than not reminding at all (§6.29).
     */
    public function testAReminderWithNoCadenceIsStillSaidOnlyOnce(): void
    {
        $booking = $this->createBooking();

        $this->assertTrue($this->reminderRepository->claim(
            'booking',
            $booking->id,
            ReminderKind::ARRIVAL_INVENTORY,
            new \DateTimeImmutable('2027-06-01')
        ));
        $this->assertFalse($this->reminderRepository->claim(
            'booking',
            $booking->id,
            ReminderKind::ARRIVAL_INVENTORY,
            new \DateTimeImmutable('2027-08-01')
        ));
    }

    // ── The compliance register (§6.33) ─────────────────────────────────

    public function testAnExpiringRegisterEntryReachesTheAssetsManagers(): void
    {
        $accountId = $this->addManagerWithAccount('chef@unite.be');
        $this->complianceService->add($this->assetId, 'Attestation incendie', '2027-07-15', null);

        $this->service($this->notificationService(), $this->mailService())
            ->run(new \DateTimeImmutable('2027-07-01'));

        $compliance = array_values(array_filter(
            $this->dispatched,
            static fn(array $e) => $e['typeId'] === ReminderKind::COMPLIANCE_EXPIRING->notificationTypeId()
        ));

        $this->assertCount(1, $compliance);
        $this->assertSame($accountId, $compliance[0]['recipients'][0]['userAccountId']);
        $this->assertStringContainsString('Attestation incendie', (string) $compliance[0]['payload']['body']);
    }

    public function testAWarnedRegisterEntryIsStampedSoTomorrowStaysQuiet(): void
    {
        $this->addManagerWithAccount('chef@unite.be');
        $id = $this->complianceService->add($this->assetId, 'Attestation incendie', '2027-07-15', null);

        $service = $this->service($this->notificationService(), $this->mailService());
        $service->run(new \DateTimeImmutable('2027-07-01'));
        $service->run(new \DateTimeImmutable('2027-07-02'));

        $compliance = array_filter(
            $this->dispatched,
            static fn(array $e) => $e['typeId'] === ReminderKind::COMPLIANCE_EXPIRING->notificationTypeId()
        );

        $this->assertCount(1, $compliance);
        $this->assertSame(
            '2027-07-01',
            (new RentalComplianceRepository($this->pdo))->findById($id)?->remindedOn
        );
    }

    /**
     * **The unit's own default is read, which it was not.**
     *
     * `SettingService::get()` keys its cache on
     * `($moduleId ?? '_core_') . '::' . $key`, so an unscoped read looks up
     * a row this module never writes. It does not fail — it returns null —
     * and every reminder quietly ran on the value shipped in
     * `ReminderKind::defaultDays()` while the « Rappels » screen displayed
     * the number the unit had saved. The two disagreed and neither said so.
     *
     * Nothing caught it because every other test here sets its delays
     * through `rental_asset_reminders`, which is a different table and a
     * different code path. This one goes through the settings, which is
     * what an installation that never opened an asset's section uses for
     * all twelve.
     */
    public function testTheUnitsOwnDefaultIsWhatDecides(): void
    {
        $this->addManagerWithAccount('chef@unite.be');
        // Shipped: sixty days. The unit says ten.
        $this->saveUnitDefault(ReminderKind::COMPLIANCE_EXPIRING, 10);

        // Thirty days out: inside the shipped window, outside the unit's.
        $this->complianceService->add($this->assetId, 'Attestation incendie', '2027-07-31', null);

        $this->serviceWithOverrides($this->notificationService())
            ->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertSame([], array_values(array_filter(
            $this->dispatched,
            static fn(array $e) => $e['typeId'] === ReminderKind::COMPLIANCE_EXPIRING->notificationTypeId()
        )));
    }

    /**
     * **An asset that asks to be warned earlier is actually asked earlier.**
     *
     * The window is applied per asset, but the query that finds the entries
     * runs before any asset is known — so it has to widen to the most
     * generous one configured anywhere. Without that, an asset set to
     * ninety days would never even be offered the entry: the planner would
     * have accepted it and never seen it, and the setting would look like
     * it did nothing for the second time in this file's history.
     */
    public function testAnAssetConfiguredWiderThanTheShippedWindowIsStillServed(): void
    {
        $this->addManagerWithAccount('chef@unite.be');
        (new \Modules\Rental\Repository\RentalAssetReminderRepository($this->pdo))->save(
            $this->assetId,
            ReminderKind::COMPLIANCE_EXPIRING,
            90,
            true
        );

        // Eighty days out: outside the shipped sixty, inside this asset's
        // ninety.
        $this->complianceService->add($this->assetId, 'Attestation incendie', '2027-09-19', null);

        $this->serviceWithOverrides($this->notificationService())
            ->run(new \DateTimeImmutable('2027-07-01'));

        $compliance = array_values(array_filter(
            $this->dispatched,
            static fn(array $e) => $e['typeId'] === ReminderKind::COMPLIANCE_EXPIRING->notificationTypeId()
        ));

        $this->assertCount(1, $compliance);
        $this->assertStringContainsString('Attestation incendie', (string) $compliance[0]['payload']['body']);
    }

    /**
     * And one that asks to be warned later stays quiet until then — the
     * direction a manager notices, because it is the one they changed the
     * setting for.
     */
    public function testAnAssetConfiguredNarrowerStaysQuietUntilItsOwnWindow(): void
    {
        $this->addManagerWithAccount('chef@unite.be');
        (new \Modules\Rental\Repository\RentalAssetReminderRepository($this->pdo))->save(
            $this->assetId,
            ReminderKind::COMPLIANCE_EXPIRING,
            10,
            true
        );

        // Thirty days out: inside the shipped sixty, outside this asset's
        // ten.
        $this->complianceService->add($this->assetId, 'Attestation incendie', '2027-07-31', null);

        $service = $this->serviceWithOverrides($this->notificationService());
        $service->run(new \DateTimeImmutable('2027-07-01'));

        $this->assertSame([], array_values(array_filter(
            $this->dispatched,
            static fn(array $e) => $e['typeId'] === ReminderKind::COMPLIANCE_EXPIRING->notificationTypeId()
        )));

        // And speaks up once the date comes into its own range.
        $this->serviceWithOverrides($this->notificationService())
            ->run(new \DateTimeImmutable('2027-07-25'));

        $this->assertCount(1, array_values(array_filter(
            $this->dispatched,
            static fn(array $e) => $e['typeId'] === ReminderKind::COMPLIANCE_EXPIRING->notificationTypeId()
        )));
    }

    // ── Nothing personal reaches a notification (§6.29) ──────────────────

    public function testNoDispatchedPayloadEverNamesTheRenter(): void
    {
        $this->addManagerWithAccount('chef@unite.be');
        $this->createBooking(arrival: '2027-06-30', departure: '2027-07-04');

        $this->service($this->notificationService(), $this->mailService())
            ->run(new \DateTimeImmutable('2027-07-20'));

        $this->assertNotSame([], $this->dispatched);

        foreach ($this->dispatched as $entry) {
            $text = json_encode($entry['payload'], JSON_UNESCAPED_UNICODE);
            $this->assertIsString($text);
            $this->assertStringNotContainsString('Jeanne', $text);
            $this->assertStringNotContainsString('jeanne@example.be', $text);
        }
    }

    public function testTheJournalRecordsTheReminderWithoutAnyPersonalData(): void
    {
        $this->addManagerWithAccount('chef@unite.be');
        $this->createBooking(arrival: '2027-07-10', departure: '2027-07-13');

        $this->service($this->notificationService(), $this->mailService())
            ->run(new \DateTimeImmutable('2027-07-01'));

        $rows = $this->pdo->query("SELECT description, context FROM event_log WHERE event_type = 'rental_reminder_sent'")
            ->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertNotSame([], $rows);
        foreach ($rows as $row) {
            $text = (string) $row['description'] . (string) $row['context'];
            $this->assertStringNotContainsString('Jeanne', $text);
            $this->assertStringNotContainsString('jeanne@example.be', $text);
        }
    }
}
