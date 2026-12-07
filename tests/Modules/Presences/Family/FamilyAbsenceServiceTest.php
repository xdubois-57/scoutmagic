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
use Modules\Presences\Family\FamilyAbsenceRules;
use Modules\Presences\Family\FamilyAbsenceService;
use Modules\Presences\Family\FamilyChangeResult;
use Modules\Presences\Repository\FamilyNoteRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Presences\PresencesTestHelper;

/**
 * Issue #1713, D2 and D5: which children an account speaks for, which
 * meetings, and the deadlines applied on the server — with every refusal
 * for want of a right the same `not_found`.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class FamilyAbsenceServiceTest extends TestCase
{
    private const PARENT = 'parent@example.org';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private FamilyAbsenceService $service;
    private int $year;
    private int $basile;
    private int $ines;
    private int $stranger;
    private int $meeting;
    private int $otherSectionMeeting;
    private int $inesMeeting;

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

        $this->basile = $this->member('Basile', 'Hargot', 'animated', $louveteaux, self::PARENT);
        $this->ines = $this->member('Inès', 'Hargot', 'animated', $lutins, self::PARENT);
        $this->stranger = $this->member('Côme', 'Rolin', 'animated', $louveteaux, 'autre@example.org');
        // The parent is an animateur too: their own profile is no child (D2).
        $this->member('Marie', 'Hargot', 'chief', $louveteaux, self::PARENT);

        $this->meeting = PresencesTestHelper::createEvent($this->pdo, $louveteauxCalendar, 'Réunion', '2026-03-14');
        $this->inesMeeting = PresencesTestHelper::createEvent($this->pdo, $lutinsCalendar, 'Réunion', '2026-03-21');
        $this->otherSectionMeeting = $this->inesMeeting;
        PresencesTestHelper::createEvent($this->pdo, $louveteauxCalendar, 'Passée', '2026-02-01');

        $this->service = new FamilyAbsenceService(
            new MemberService(
                new MemberYearRepository($this->pdo, $this->encryption),
                new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
            ),
            PresencesTestHelper::sectionService($this->pdo, $this->encryption),
            PresencesTestHelper::calendarService($this->pdo, $this->encryption),
            new FamilyNoteRepository($this->pdo, $this->encryption),
            new FamilyAbsenceRules(true, 24, 24),
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    public function testTheChildrenAreTheLinkedAnimesOnly(): void
    {
        $children = $this->service->children(self::PARENT, $this->year);

        self::assertSame([$this->basile, $this->ines], array_map(static fn($child) => $child->memberId, $children));
        self::assertSame([], $this->service->children('', $this->year));
        self::assertSame([], $this->service->children('personne@example.org', $this->year));
    }

    public function testAMeetingResolvesOnlyOnTheChildsOwnSection(): void
    {
        self::assertNotNull($this->service->resolve(self::PARENT, $this->year, $this->meeting, $this->basile));
        self::assertNull(
            $this->service->resolve(self::PARENT, $this->year, $this->otherSectionMeeting, $this->basile),
            'a meeting of another section'
        );
        self::assertNull(
            $this->service->resolve(self::PARENT, $this->year, $this->meeting, $this->stranger),
            'a child of another family'
        );
        self::assertNull($this->service->resolve(self::PARENT, $this->year, 99999, $this->basile));
    }

    public function testUpcomingMeetingsSkipThoseThatAreOverAndComeSoonestFirst(): void
    {
        $children = $this->service->children(self::PARENT, $this->year);

        $meetings = $this->service->upcomingMeetings($children, $this->at('2026-03-01 10:00'));

        self::assertSame(
            [[$this->meeting, $this->basile], [$this->inesMeeting, $this->ines]],
            array_map(static fn($m) => [$m->event->id, $m->child->memberId], $meetings)
        );
    }

    public function testAnExcuseIsAcceptedBeforeTheDeadlineAndJournaled(): void
    {
        $result = $this->excuse($this->basile, true, '2026-03-12 10:00');

        self::assertTrue($result->accepted());
        self::assertTrue($result->changed);
        self::assertTrue($result->note?->excused);
        self::assertSame(42, $result->note->excusedBy);
        $line = $this->journal('presences_family_excuse');
        self::assertSame(
            ['event_id' => $this->meeting, 'member_id' => $this->basile, 'account_id' => 42, 'action' => 'excuse'],
            $line
        );
    }

    public function testTheSameExcuseTwiceChangesNothing(): void
    {
        $this->excuse($this->basile, true, '2026-03-12 10:00');

        $again = $this->excuse($this->basile, true, '2026-03-14 15:00');

        self::assertTrue($again->accepted(), 'nothing to refuse: the state asked for is the state');
        self::assertFalse($again->changed);
    }

    public function testAnExcusePastTheDeadlineIsRefusedAndJournaled(): void
    {
        $result = $this->excuse($this->basile, true, '2026-03-13 15:00');

        self::assertSame(FamilyChangeResult::TOO_LATE_TO_EXCUSE, $result->outcome);
        self::assertNull($result->note);
        self::assertSame('too_late_to_excuse', $this->journal('presences_family_change_refused')['reason'] ?? null);
    }

    public function testAnExcuseIsWithdrawnPastTheDeadlineButNotOnceStarted(): void
    {
        $this->excuse($this->basile, true, '2026-03-12 10:00');

        self::assertSame(FamilyChangeResult::STARTED, $this->excuse($this->basile, false, '2026-03-14 14:00')->outcome);
        $withdrawn = $this->excuse($this->basile, false, '2026-03-14 13:00');
        self::assertTrue($withdrawn->accepted());
        self::assertNull($withdrawn->note, 'nothing left on the row');
        self::assertNotNull($this->journal('presences_family_withdraw_excuse'));
    }

    public function testAnExcuseOnceTheMeetingIsOverSaysSo(): void
    {
        self::assertSame(FamilyChangeResult::OVER, $this->excuse($this->basile, true, '2026-03-16 10:00')->outcome);
    }

    public function testTheWordIsAcceptedUntilTheEnd(): void
    {
        $during = $this->service->saveComment(
            self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Je viens le chercher à 16 h',
            $this->at('2026-03-14 15:00')
        );
        self::assertTrue($during->accepted());
        self::assertSame('Je viens le chercher à 16 h', $during->note?->comment);
        self::assertNotNull($this->journal('presences_family_save_comment'));
        self::assertStringNotContainsString(
            'chercher',
            (string) $this->pdo->query('SELECT context FROM event_log')->fetchColumn(),
            'the journal never carries the word'
        );

        $after = $this->service->saveComment(
            self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Trop tard', $this->at('2026-03-15 00:00:01')
        );
        self::assertSame(FamilyChangeResult::OVER, $after->outcome);
    }

    public function testABlankWordDeletesIt(): void
    {
        $now = $this->at('2026-03-12 10:00');
        $this->service->saveComment(self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Mot', $now);

        $deleted = $this->service->saveComment(self::PARENT, $this->year, 42, $this->meeting, $this->basile, ' ', $now);

        self::assertTrue($deleted->accepted());
        self::assertNull($deleted->note);
        self::assertNotNull($this->journal('presences_family_delete_comment'));
    }

    public function testAStrangerGetsNotFoundAndNothingIsWritten(): void
    {
        $result = $this->excuse($this->stranger, true, '2026-03-12 10:00');

        self::assertSame(FamilyChangeResult::NOT_FOUND, $result->outcome);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM presences_family_notes')->fetchColumn());
        self::assertSame(
            FamilyChangeResult::NOT_FOUND,
            $this->service->saveComment(
                self::PARENT, $this->year, 42, $this->otherSectionMeeting, $this->basile, 'Mot',
                $this->at('2026-03-12 10:00')
            )->outcome
        );
    }

    private function excuse(int $memberId, bool $excused, string $moment): FamilyChangeResult
    {
        return $this->service->setExcused(
            self::PARENT, $this->year, 42, $this->meeting, $memberId, $excused, $this->at($moment)
        );
    }

    private function at(string $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable($moment, AppClock::zone());
    }

    private function member(string $first, string $last, string $role, int $section, string $email): int
    {
        return PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $this->year, $first, $last, $role, $section, $email
        )['memberId'];
    }

    /**
     * The context of the last journal line of this type, or null.
     *
     * @return array<string, mixed>|null
     */
    private function journal(string $type): ?array
    {
        $stmt = $this->pdo->prepare('SELECT context FROM event_log WHERE event_type = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$type]);
        $context = $stmt->fetchColumn();

        return $context === false ? null : json_decode((string) $context, true);
    }
}
