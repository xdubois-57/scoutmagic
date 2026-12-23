<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Family;

use Core\Config\AppClock;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberAccountResolver;
use Core\Member\MemberEmailRepository;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\StaffedSectionRepository;
use Core\Member\SectionStaffAuthorizationService;
use Core\Notification\NotificationService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Presences\Family\FamilyAbsenceRules;
use Modules\Presences\Family\FamilyAbsenceService;
use Modules\Presences\Family\FamilyChangeNotifier;
use Modules\Presences\Family\FamilyChangeResult;
use Modules\Presences\Repository\FamilyNoteRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Presences\PresencesTestHelper;

/**
 * Issue #1713, D14: a family's change made less than
 * `family_late_change_notify_hours` before the start tells the staff of
 * the child's section — that section's animateurs only, never the word.
 *
 * Everything below the notification service is real: the section roster,
 * the staff rule and the accounts, so « who is told » is the production
 * answer and not a mock's.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class FamilyChangeNotifierTest extends TestCase
{
    private const PARENT = 'marie.dupont@example.org';
    private const WORD = 'Elle a de la fièvre depuis hier soir';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private int $year;
    private int $louveteaux;
    private int $lea;
    private int $meeting;
    private int $parentAccount;
    private int $akelaAccount;
    private int $akelaMember;

    /** @var list<array{type: string, recipients: array<mixed>, payload: array<string, mixed>, actor: ?int}> */
    private array $sent = [];
    private ?\Throwable $failure = null;
    private bool $dropJournalOnFailure = false;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        PresencesTestHelper::createTables($this->pdo);
        $this->encryption = PresencesTestHelper::encryption();

        $this->year = PresencesTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $branch = PresencesTestHelper::createBranch($this->pdo, 'LOU', 'Louveteaux', 20);
        $this->louveteaux = PresencesTestHelper::createSection($this->pdo, $branch, 'LOU1', 'Louveteaux');
        $lutins = PresencesTestHelper::createSection($this->pdo, $branch, 'LUT1', 'Lutins');
        $calendar = PresencesTestHelper::createSectionCalendar($this->pdo, $this->louveteaux);

        $this->lea = $this->member('Léa', 'Dupont', 'animated', $this->louveteaux, self::PARENT);
        $this->akelaMember = $this->member('Akela', 'Martin', 'chief', $this->louveteaux, 'akela@example.org');
        // An animateur of the section with no account: nobody to deliver to.
        $this->member('Baloo', 'Lefèvre', 'chief', $this->louveteaux, 'baloo@example.org');
        // The chief of another section, with an account: never told.
        $this->member('Hathi', 'Rolin', 'chief', $lutins, 'hathi@example.org');

        $this->parentAccount = $this->account(self::PARENT, 'Marie', 'Dupont');
        $this->akelaAccount = $this->account('akela@example.org', 'Akela', 'Martin');
        $this->account('hathi@example.org', 'Hathi', 'Rolin');

        // Saturday 14 March 2026 at 14:00.
        $this->meeting = PresencesTestHelper::createEvent($this->pdo, $calendar, 'Jeux de Noël', '2026-03-14');
    }

    public function testTheTypeIsDeclaredForTheStaffWithTheEmailOffByDefault(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/presences/module.json'),
            true
        );
        $types = array_column($manifest['notifications'], null, 'id');

        $type = $types[FamilyChangeNotifier::TYPE_ID] ?? null;
        self::assertNotNull($type);
        self::assertSame('Absence signalée par une famille', $type['label']);
        self::assertSame('Présences', $type['group']);
        self::assertSame('chief', $type['role_min']);
        self::assertSame(
            ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
            $type['channels']
        );
    }

    public function testAnExcuseWithinTheThresholdTellsTheSectionStaff(): void
    {
        // 42 h before the start: before the 24 h deadline, within the 48 h.
        $result = $this->service(48)->setExcused(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, true,
            $this->at('2026-03-12 20:00')
        );

        self::assertTrue($result->accepted());
        self::assertTrue($result->staffNotified, 'the page says the staff was told');
        self::assertCount(1, $this->sent);
        self::assertSame(FamilyChangeNotifier::TYPE_ID, $this->sent[0]['type']);
        self::assertSame(
            [
                'title' => 'Louveteaux — Jeux de Noël (sam. 14/03)',
                'body' => 'Léa Dupont : absence signalée par Marie Dupont à 20:00.',
                'url' => '/chefs/presences/feuille/' . $this->meeting,
            ],
            $this->sent[0]['payload']
        );
        self::assertSame($this->parentAccount, $this->sent[0]['actor'], 'no push to the author of the change');
    }

    public function testAChangeBeforeTheThresholdTellsNobody(): void
    {
        // 52 h before the start, the threshold being 48 h.
        $result = $this->service(48)->setExcused(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, true,
            $this->at('2026-03-12 10:00')
        );

        self::assertTrue($result->changed);
        self::assertFalse($result->staffNotified);
        self::assertSame([], $this->sent);
    }

    public function testAThresholdOfZeroTellsNobodyEvenAtTheLastMinute(): void
    {
        $service = $this->service(0);
        $now = $this->at('2026-03-14 13:59');

        self::assertTrue(
            $service->saveComment(
                self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, self::WORD, $now
            )->changed
        );
        self::assertSame([], $this->sent);
    }

    public function testAWithdrawnExcuseSaysSoWithItsAuthorAndTime(): void
    {
        $service = $this->service(24);
        $service->setExcused(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, true,
            $this->at('2026-03-10 10:00')
        );
        self::assertSame([], $this->sent, 'the excuse itself was early');

        $service->setExcused(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, false,
            $this->at('2026-03-14 09:40')
        );

        self::assertCount(1, $this->sent);
        self::assertSame('Léa Dupont : excuse retirée par Marie Dupont à 09:40.', $this->sent[0]['payload']['body']);
    }

    public function testTheWordIsAnnouncedButNeverQuoted(): void
    {
        $service = $this->service(24);
        $this->comment($service, self::WORD, '2026-03-14 10:00');
        $this->comment($service, 'Finalement elle vient', '2026-03-14 11:00');
        $this->comment($service, '', '2026-03-14 12:00');

        self::assertSame(
            [
                'Léa Dupont : nouveau mot de la famille, écrit par Marie Dupont à 10:00.',
                'Léa Dupont : mot de la famille modifié par Marie Dupont à 11:00.',
                'Léa Dupont : mot de la famille supprimé par Marie Dupont à 12:00.',
            ],
            array_map(static fn(array $sent): string => $sent['payload']['body'], $this->sent)
        );
        $journal = $this->pdo->query('SELECT description || context FROM event_log')->fetchAll(\PDO::FETCH_COLUMN);
        $everything = json_encode($this->sent, JSON_UNESCAPED_UNICODE) . implode('', $journal);
        self::assertStringNotContainsString('fièvre', $everything);
        self::assertStringNotContainsString('Finalement', $everything);
    }

    public function testOnlyTheAnimateursOfTheSectionWithAnAccountAreTold(): void
    {
        $this->service(48)->setExcused(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, true,
            $this->at('2026-03-13 10:00')
        );

        self::assertSame(
            [['userAccountId' => $this->akelaAccount, 'memberId' => $this->lea]],
            $this->sent[0]['recipients'] ?? null,
            'not the chief of another section, not the parent, not an animateur without an account;'
                . ' the notification is about the child, so it carries her, not its recipient'
        );
    }

    /**
     * An animateur is a member: the account of a confirmed secondary
     * address they sign in with is told too, once (#2015); a pending one,
     * which signs in as nobody, is not.
     */
    public function testEveryAccountOfAnAnimateurIsTold(): void
    {
        $emails = new MemberEmailRepository($this->pdo, $this->encryption);
        $emails->create($this->akelaMember, 'akela.perso@example.org', 'manual', 'valid', null, null);
        $emails->create($this->akelaMember, 'akela.attente@example.org', 'manual', 'pending', null, null);
        $personal = $this->account('akela.perso@example.org', 'Akela', 'Martin');
        $this->account('akela.attente@example.org', 'Akela', 'Martin');

        $this->service(48)->setExcused(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, true,
            $this->at('2026-03-13 10:00')
        );

        $told = array_column($this->sent[0]['recipients'] ?? [], 'userAccountId');
        sort($told);
        self::assertSame([$this->akelaAccount, $personal], $told);
    }

    /** A late change nobody could be told of: the page must not say the staff was. */
    public function testALateChangeWithNobodyToTellIsNotAnnouncedAsNotified(): void
    {
        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$this->akelaAccount]);

        $result = $this->service(48)->setExcused(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, true,
            $this->at('2026-03-13 10:00')
        );

        self::assertTrue($result->changed);
        self::assertFalse($result->staffNotified);
        self::assertSame([], $this->sent);
    }

    /**
     * A deactivated account is no recipient: dispatch() would drop it
     * silently, and the page would claim the staff was told.
     */
    public function testADeactivatedStaffAccountIsNotCountedAsTold(): void
    {
        $this->pdo->prepare('UPDATE user_accounts SET is_active = 0 WHERE id = ?')->execute([$this->akelaAccount]);

        self::assertSame([], $this->notifier()->recipients($this->louveteaux, $this->year));
        $result = $this->service(48)->setExcused(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, true,
            $this->at('2026-03-13 10:00')
        );

        self::assertTrue($result->changed);
        self::assertFalse($result->staffNotified);
        self::assertSame([], $this->sent);
    }

    /** An animateur who has left the section is no longer told. */
    public function testTheRosterIsReadAtTheYearOfTheChange(): void
    {
        self::assertSame([], $this->notifier()->recipients($this->louveteaux, $this->year + 1));
        self::assertCount(1, $this->notifier()->recipients($this->louveteaux, $this->year));
    }

    public function testNothingIsSentForAChangeThatChangedNothingOrWasRefused(): void
    {
        $service = $this->service(24);

        // Nothing to withdraw: the state asked for is the state.
        $service->setExcused(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, false,
            $this->at('2026-03-14 09:00')
        );
        // Past the 24 h deadline: refused.
        $refused = $service->setExcused(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, true,
            $this->at('2026-03-14 09:00')
        );

        self::assertSame(FamilyChangeResult::TOO_LATE_TO_EXCUSE, $refused->outcome);
        self::assertSame([], $this->sent);
    }

    public function testAFailedNotificationKeepsTheFamilysChange(): void
    {
        $this->failure = new \RuntimeException('Léa Dupont : ' . self::WORD);
        $service = $this->service(24);

        $result = $this->comment($service, self::WORD, '2026-03-14 10:00');

        self::assertTrue($result->accepted());
        self::assertFalse($result->staffNotified, 'the page never claims a notification that failed');
        self::assertSame(self::WORD, $result->note?->comment);
        self::assertSame(
            self::WORD,
            (new FamilyNoteRepository($this->pdo, $this->encryption))->find($this->meeting, $this->lea)?->comment
        );
        $stmt = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'presences_family_notify_failed'"
        );
        $line = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($line);
        self::assertSame('warning', $line['level']);
        self::assertSame(
            [
                'event_id' => $this->meeting,
                'member_id' => $this->lea,
                'account_id' => $this->parentAccount,
                'action' => FamilyChangeNotifier::NEW_COMMENT,
                'error' => \RuntimeException::class,
            ],
            json_decode((string) $line['context'], true)
        );
        self::assertStringNotContainsString('Dupont', $line['description'] . $line['context']);
        self::assertStringNotContainsString('fièvre', $line['description'] . $line['context']);
    }

    /** A journal that fails in turn still leaves the family's change saved and accepted. */
    public function testAFailedNotificationAndAFailedJournalKeepTheFamilysChange(): void
    {
        $this->failure = new \RuntimeException('Léa Dupont : ' . self::WORD);
        $this->dropJournalOnFailure = true;
        $service = $this->service(24);

        $result = $this->comment($service, self::WORD, '2026-03-14 10:00');

        self::assertTrue($result->accepted());
        self::assertSame(
            self::WORD,
            (new FamilyNoteRepository($this->pdo, $this->encryption))->find($this->meeting, $this->lea)?->comment
        );
    }

    public function testAnAccountWithoutANameIsTheFamily(): void
    {
        $this->pdo->prepare(
            'UPDATE user_accounts SET first_name_encrypted = NULL, last_name_encrypted = NULL WHERE id = ?'
        )->execute([$this->parentAccount]);

        $this->comment($this->service(24), self::WORD, '2026-03-14 10:00');

        self::assertSame(
            'Léa Dupont : nouveau mot de la famille, écrit par la famille à 10:00.',
            $this->sent[0]['payload']['body']
        );
    }

    private function comment(FamilyAbsenceService $service, string $word, string $moment): FamilyChangeResult
    {
        return $service->saveComment(
            self::PARENT, $this->year, $this->parentAccount, $this->meeting, $this->lea, $word, $this->at($moment)
        );
    }

    private function service(int $notifyHours): FamilyAbsenceService
    {
        return new FamilyAbsenceService(
            new MemberService(
                new MemberYearRepository($this->pdo, $this->encryption),
                new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
            ),
            PresencesTestHelper::sectionService($this->pdo, $this->encryption),
            PresencesTestHelper::calendarService($this->pdo, $this->encryption),
            PresencesTestHelper::eventAudience($this->pdo, $this->encryption),
            new FamilyNoteRepository($this->pdo, $this->encryption),
            new FamilyAbsenceRules(true, 24, $notifyHours),
            new JournalService(new JournalRepository($this->pdo)),
            $this->notifier()
        );
    }

    private function notifier(): FamilyChangeNotifier
    {
        $notifications = $this->createMock(NotificationService::class);
        $notifications->method('dispatch')->willReturnCallback(
            function (string $type, array $recipients, array $payload, ?int $actor = null): void {
                if ($this->failure !== null) {
                    if ($this->dropJournalOnFailure) {
                        $this->pdo->exec('DROP TABLE event_log');
                    }
                    throw $this->failure;
                }
                $this->sent[] = [
                    'type' => $type, 'recipients' => $recipients, 'payload' => $payload, 'actor' => $actor,
                ];
            }
        );
        $sections = PresencesTestHelper::sectionService($this->pdo, $this->encryption);

        return new FamilyChangeNotifier(
            $notifications,
            $sections,
            new SectionStaffAuthorizationService(
                new StaffedSectionRepository(
                    Connection::withPdo($this->pdo),
                    $this->encryption,
                    new MemberEmailRepository($this->pdo, $this->encryption)
                ),
                $sections
            ),
            new UserAccountRepository($this->pdo, $this->encryption),
            $this->encryption,
            new MemberAccountResolver(
                new MemberYearRepository($this->pdo),
                new MemberEmailRepository($this->pdo, $this->encryption),
                new UserAccountRepository($this->pdo, $this->encryption)
            )
        );
    }

    private function at(string $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable($moment, AppClock::zone());
    }

    /**
     * With the address stored encrypted too, as the Desk import stores it:
     * the staff roster reads it from there.
     */
    private function member(string $first, string $last, string $role, int $section, string $email): int
    {
        $created = PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $this->year, $first, $last, $role, $section, $email
        );
        $this->pdo->prepare('UPDATE member_years SET email_encrypted = ? WHERE id = ?')
            ->execute([$this->encryption->encrypt($email, 'member_years.email'), $created['memberYearId']]);

        return $created['memberId'];
    }

    private function account(string $email, string $first, string $last): int
    {
        $this->pdo->prepare(
            'INSERT INTO user_accounts (email_encrypted, email_blind_index, first_name_encrypted, last_name_encrypted)
             VALUES (?, ?, ?, ?)'
        )->execute([
            $this->encryption->encrypt($email, 'user_accounts.email'),
            $this->encryption->blindIndex($email, 'email'),
            $this->encryption->encrypt($first, 'user_accounts.first_name'),
            $this->encryption->encrypt($last, 'user_accounts.last_name'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
