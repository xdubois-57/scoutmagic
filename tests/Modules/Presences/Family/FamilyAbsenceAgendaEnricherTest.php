<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Family;

use Core\Config\AppClock;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Core\Url\ShortUrlRepository;
use Core\Url\ShortUrlService;
use Modules\Calendar\Api\VirtualEventViewer;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarPersonalTokenRepository;
use Modules\Calendar\Service\EventDescriptionEnricherRegistry;
use Modules\Calendar\Service\PersonalFeedService;
use Modules\Presences\Family\FamilyAbsenceAgendaEnricher;
use Modules\Presences\Family\FamilyAbsenceRules;
use Modules\Presences\Family\FamilyAbsenceService;
use Modules\Presences\Repository\FamilyNoteRepository;
use Modules\Presences\Repository\PresenceEventLinkRepository;
use Modules\Presences\Service\EventLinkCodes;
use Modules\Presences\Service\PresenceSheetLinkService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Presences\PresencesTestHelper;

/**
 * Issue #1713, D13: « Prévenir d'une absence » in a parent's own agenda —
 * for a reader with a child in the meeting's section, while the meeting is
 * not over, with one code per meeting kept from one generation to the next.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class FamilyAbsenceAgendaEnricherTest extends TestCase
{
    private const BASE = 'https://sv025.be';
    private const PARENT = 'parent@example.org';
    private const CHIEF_PARENT = 'akela@example.org';
    private const CHIEF = 'bagheera@example.org';
    private const OTHER_PARENT = 'lutin@example.org';
    private const LINE = '#^Prévenir d\'une absence : https://sv025\.be/s/([A-Za-z0-9]{6})$#';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private int $year;
    private int $meeting;
    private int $pastMeeting;
    private int $lutinsMeeting;
    private int $staffMeeting;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        PresencesTestHelper::createTables($this->pdo);
        $this->encryption = PresencesTestHelper::encryption();

        $this->year = PresencesTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $branch = PresencesTestHelper::createBranch($this->pdo, 'LOU', 'Louveteaux', 20);
        $louveteaux = PresencesTestHelper::createSection($this->pdo, $branch, 'LOU1', 'Louveteaux 1');
        $lutins = PresencesTestHelper::createSection($this->pdo, $branch, 'LUT1', 'Lutins 1');
        $louveteauxCalendar = PresencesTestHelper::createSectionCalendar($this->pdo, $louveteaux);
        $lutinsCalendar = PresencesTestHelper::createSectionCalendar($this->pdo, $lutins);

        $this->member('Basile', 'Hargot', 'animated', $louveteaux, self::PARENT);
        // A parent who also staffs the section of their child.
        $this->member('Léon', 'Rolin', 'animated', $louveteaux, self::CHIEF_PARENT);
        $this->member('Akéla', 'Rolin', 'chief', $louveteaux, self::CHIEF_PARENT);
        // An animateur with no child: their own profile is no child (D2).
        $this->member('Bagheera', 'Lenoir', 'chief', $louveteaux, self::CHIEF);
        // A parent whose child is in another section.
        $this->member('Inès', 'Mertens', 'animated', $lutins, self::OTHER_PARENT);

        $this->meeting = PresencesTestHelper::createEvent($this->pdo, $louveteauxCalendar, 'Réunion', '2026-03-14');
        $this->pastMeeting = PresencesTestHelper::createEvent($this->pdo, $louveteauxCalendar, 'Passée', '2026-02-01');
        $this->lutinsMeeting = PresencesTestHelper::createEvent($this->pdo, $lutinsCalendar, 'Réunion', '2026-03-21');
        $this->staffMeeting = PresencesTestHelper::createEvent(
            $this->pdo,
            PresencesTestHelper::createSupplementaryCalendar($this->pdo, 'Animateurs'),
            'Réunion de staff',
            '2026-03-10'
        );
    }

    public function testAParentGetsOneLineUnderTheirChildsMeetingAndNowhereElse(): void
    {
        $lines = $this->describe(self::PARENT);

        self::assertSame([$this->meeting], array_keys($lines));
        self::assertCount(1, $lines[$this->meeting]);
        self::assertMatchesRegularExpression(self::LINE, $lines[$this->meeting][0]);
    }

    /** The code leads to the families' page, already filtered on the meeting. */
    public function testTheCodeLeadsToTheFamiliesPageFilteredOnTheMeeting(): void
    {
        $code = $this->codeIn($this->describe(self::PARENT)[$this->meeting][0]);

        self::assertSame(
            '/presences/absences?evenement=' . $this->meeting,
            (new ShortUrlService(new ShortUrlRepository($this->pdo, $this->encryption)))->resolve($code)
        );
    }

    public function testAReaderWithNoChildInTheMeetingsSectionGetsNoLine(): void
    {
        self::assertSame([], $this->describe(self::CHIEF), 'an animateur of the section with no child');
        self::assertSame(
            [$this->lutinsMeeting],
            array_keys($this->describe(self::OTHER_PARENT)),
            'a parent of another section'
        );
        self::assertSame([], $this->describe('personne@example.org'), 'a reader linked to nobody');
    }

    public function testAMeetingThatIsOverLosesItsLine(): void
    {
        self::assertArrayNotHasKey($this->pastMeeting, $this->describe(self::PARENT));

        // The day after the meeting, the same feed no longer carries it.
        self::assertSame([], $this->describe(self::PARENT, '2026-03-15 00:00:01'));
        self::assertArrayHasKey($this->meeting, $this->describe(self::PARENT, '2026-03-14 23:59:59'));
    }

    /** No identified reader — the unit feed, a calendar's own feed. */
    public function testAFeedWithoutAReaderGetsNoLineAndMintsNothing(): void
    {
        $viewer = new VirtualEventViewer(Role::PUBLIC, null, $this->year);

        self::assertSame([], $this->enricher()->describeEvents($this->allEvents(), $viewer));
        self::assertSame(0, $this->linkCount());
    }

    public function testWithoutABaseUrlNoLineIsOffered(): void
    {
        self::assertSame([], $this->describe(self::PARENT, '2026-03-01 10:00', ''));
        self::assertSame(0, $this->linkCount());
    }

    /**
     * Minted at the first generation, reused at every one after, and the
     * same for every parent: the code names a meeting, not a reader.
     */
    public function testTheCodeIsReusedFromOneGenerationToTheNext(): void
    {
        $first = $this->describe(self::PARENT)[$this->meeting][0];
        $second = $this->describe(self::PARENT)[$this->meeting][0];
        $otherParent = $this->describe(self::CHIEF_PARENT)[$this->meeting][0];

        self::assertSame($first, $second);
        self::assertSame($first, $otherParent);
        self::assertSame(1, $this->linkCount());
    }

    /**
     * The whole personal feed, with the real sheet link and the real
     * enricher: a parent who staffs the section reads « Prendre les
     * présences » then « Prévenir d'une absence », two codes leading to
     * two pages.
     */
    public function testAParentWhoStaffsTheSectionGetsBothLinesInThatOrder(): void
    {
        $description = $this->feedDescription(self::CHIEF_PARENT);

        $sheet = strpos($description, 'Prendre les présences : ' . self::BASE . '/s/');
        $family = strpos($description, 'Prévenir d\'une absence : ' . self::BASE . '/s/');
        self::assertNotFalse($sheet, $description);
        self::assertNotFalse($family, $description);
        self::assertLessThan($family, $sheet);
        $kinds = $this->pdo->prepare(
            'SELECT kind FROM presences_event_links WHERE calendar_event_id = ? ORDER BY kind'
        );
        $kinds->execute([$this->meeting]);
        self::assertSame(['family', 'sheet'], $kinds->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testAParentAloneGetsOnlyTheFamilyLineInTheirFeed(): void
    {
        $description = $this->feedDescription(self::PARENT);

        self::assertStringNotContainsString('Prendre les présences', $description);
        self::assertMatchesRegularExpression(self::LINE, $description);
    }

    /**
     * @return array<int, list<string>>
     */
    private function describe(string $email, string $now = '2026-03-01 10:00', string $base = self::BASE): array
    {
        return $this->enricher($now, $base)->describeEvents(
            $this->allEvents(),
            new VirtualEventViewer(Role::IDENTIFIED, $email, $this->year)
        );
    }

    /** @return list<int> */
    private function allEvents(): array
    {
        return [$this->meeting, $this->pastMeeting, $this->lutinsMeeting, $this->staffMeeting];
    }

    private function enricher(string $now = '2026-03-01 10:00', string $base = self::BASE): FamilyAbsenceAgendaEnricher
    {
        $calendar = PresencesTestHelper::calendarService($this->pdo, $this->encryption);

        return new FamilyAbsenceAgendaEnricher(
            new FamilyAbsenceService(
                $this->memberService(),
                PresencesTestHelper::sectionService($this->pdo, $this->encryption),
                $calendar,
                PresencesTestHelper::eventAudience($this->pdo, $this->encryption),
                new FamilyNoteRepository($this->pdo, $this->encryption),
                new FamilyAbsenceRules(true, 24, 24),
                new JournalService(new JournalRepository($this->pdo))
            ),
            $calendar,
            new EventLinkCodes(new PresenceEventLinkRepository($this->pdo), $this->shortUrls()),
            $base,
            static fn(): \DateTimeImmutable => new \DateTimeImmutable($now, AppClock::zone())
        );
    }

    /** The description of the meeting in $email's personal ICS feed. */
    private function feedDescription(string $email): string
    {
        $calendar = PresencesTestHelper::calendarService($this->pdo, $this->encryption);
        $enrichers = new EventDescriptionEnricherRegistry();
        $enrichers->register($this->enricher());
        $tokens = new CalendarPersonalTokenRepository($this->pdo, $this->encryption);
        $feed = new PersonalFeedService(
            $tokens,
            $calendar,
            new CalendarEventRepository($this->pdo),
            new RoleResolver(new MemberYearRepository($this->pdo), $this->encryption, $this->pdo),
            $this->memberService(),
            new UserAccountRepository($this->pdo, $this->encryption),
            PresencesTestHelper::sectionService($this->pdo, $this->encryption),
            null,
            new PresenceSheetLinkService(
                PresencesTestHelper::sheetService($this->pdo, $this->encryption, $calendar),
                new PresenceEventLinkRepository($this->pdo),
                $this->shortUrls(),
                self::BASE
            ),
            null,
            $enrichers
        );

        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')->execute([
            $this->encryption->encrypt($email, 'user_accounts.email'),
            $this->encryption->blindIndex(strtolower($email), 'email'),
        ]);
        $token = $feed->getOrCreateToken((int) $this->pdo->lastInsertId());

        foreach ($feed->getEventsForToken($token, $this->year) as $event) {
            if ($event->id === $this->meeting) {
                return (string) $event->description;
            }
        }
        self::fail('The meeting is not in the feed.');
    }

    private function memberService(): MemberService
    {
        return new MemberService(
            new MemberYearRepository($this->pdo, $this->encryption),
            new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
        );
    }

    private function shortUrls(): ShortUrlService
    {
        return new ShortUrlService(new ShortUrlRepository($this->pdo, $this->encryption));
    }

    private function codeIn(string $line): string
    {
        self::assertSame(1, preg_match(self::LINE, $line, $match), $line);

        return $match[1];
    }

    private function linkCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM presences_event_links')->fetchColumn();
    }

    private function member(string $first, string $last, string $role, int $section, string $email): void
    {
        PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $this->year, $first, $last, $role, $section, $email
        );
    }
}
