<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Family;

use Core\Config\AppClock;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Member\TemporaryMemberProviderInterface;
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
    private int $strangerYear;
    private int $louveteaux;
    private int $lutins;
    private int $louveteauxCalendar;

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
        $stranger = PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $this->year, 'Côme', 'Rolin', 'animated', $louveteaux, 'autre@example.org'
        );
        $this->stranger = $stranger['memberId'];
        $this->strangerYear = $stranger['memberYearId'];
        $this->louveteaux = $louveteaux;
        $this->lutins = $lutins;
        $this->louveteauxCalendar = $louveteauxCalendar;
        // The parent is an animateur too: their own profile is no child (D2).
        $this->member('Marie', 'Hargot', 'chief', $louveteaux, self::PARENT);

        $this->meeting = PresencesTestHelper::createEvent($this->pdo, $louveteauxCalendar, 'Réunion', '2026-03-14');
        $this->inesMeeting = PresencesTestHelper::createEvent($this->pdo, $lutinsCalendar, 'Réunion', '2026-03-21');
        $this->otherSectionMeeting = $this->inesMeeting;
        PresencesTestHelper::createEvent($this->pdo, $louveteauxCalendar, 'Passée', '2026-02-01');

        $this->service = $this->service();
    }

    private function service(?TemporaryMemberProviderInterface $temporary = null): FamilyAbsenceService
    {
        return new FamilyAbsenceService(
            new MemberService(
                new MemberYearRepository($this->pdo, $this->encryption),
                new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption),
                $temporary
            ),
            PresencesTestHelper::sectionService($this->pdo, $this->encryption),
            PresencesTestHelper::calendarService($this->pdo, $this->encryption),
            PresencesTestHelper::eventAudience($this->pdo, $this->encryption),
            new FamilyNoteRepository($this->pdo, $this->encryption),
            new FamilyAbsenceRules(true, 24, 24),
            new JournalService(new JournalRepository($this->pdo)),
            null,
            new \Core\Security\AccountActionLog($this->pdo)
        );
    }

    /**
     * Past the bound the change is refused — said, and nothing saved — so
     * what the staff was told stays what is recorded (#1934).
     */
    public function testExcusingAndWithdrawingInALoopIsRefusedNotSilenced(): void
    {
        for ($i = 1; $i <= FamilyAbsenceService::EXCUSE_CHANGES_PER_HOUR; $i++) {
            self::assertTrue($this->excuse($this->basile, $i % 2 === 1, '2026-03-12 10:00')->accepted());
        }
        $lines = $this->journalLines();

        $refused = $this->excuse($this->basile, true, '2026-03-12 10:00');

        self::assertSame(FamilyChangeResult::TOO_MANY_CHANGES, $refused->outcome);
        self::assertFalse($refused->note->excused ?? false);
        self::assertSame($lines, $this->journalLines(), 'a refused attempt writes no line');

        $word = $this->service->saveComment(
            self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Il viendra finalement',
            $this->at('2026-03-12 10:00')
        );
        self::assertTrue($word->accepted(), 'the word has its own bound: it can still tell the staff');
    }

    public function testTheWordIsBoundedOnItsOwn(): void
    {
        $save = fn(int $i): FamilyChangeResult => $this->service->saveComment(
            self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Mot ' . $i, $this->at('2026-03-12 10:00')
        );
        for ($i = 1; $i <= FamilyAbsenceService::WORD_CHANGES_PER_HOUR; $i++) {
            self::assertTrue($save($i)->accepted());
        }

        self::assertSame(FamilyChangeResult::TOO_MANY_CHANGES, $save(0)->outcome);
    }

    private function journalLines(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn();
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

        $meetings = $this->service->upcomingMeetings(self::PARENT, $this->year, $children, $this->at('2026-03-01 10:00'));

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

    /**
     * Issue #2042: a late excuse tried over and over wrote a line each time.
     * The first ones are kept, the refusal is always given.
     */
    public function testLateRefusalsStopBeingJournaledPastTheirBound(): void
    {
        for ($i = 0; $i < 60; $i++) {
            self::assertSame(
                FamilyChangeResult::TOO_LATE_TO_EXCUSE,
                $this->excuse($this->basile, true, '2026-03-13 15:00')->outcome
            );
        }

        self::assertSame(FamilyAbsenceService::REFUSALS_JOURNALED_PER_HOUR, $this->journalLines());
        self::assertTrue(
            $this->service->saveComment(
                self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Il sera absent',
                $this->at('2026-03-13 15:00')
            )->accepted(),
            'late attempts spend nothing of the changes still allowed'
        );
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
        self::assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM presences_family_notes')->fetchColumn(),
            'a refused word is not written either'
        );
    }

    /**
     * #1933. A section calendar this account may not see — reserved to the
     * Staff d'U here, the parent being an animateur — lists none of its
     * meetings, resolves none, and takes neither an excuse nor a word,
     * exactly as the calendar page and the personal feed hide it. Opened
     * again, the same meetings come back.
     */
    public function testAMeetingOnACalendarTheAccountCannotSeeDoesNotExistHere(): void
    {
        $this->pdo->prepare("UPDATE calendar_calendars SET visibility = 'admin' WHERE id = ?")
            ->execute([$this->louveteauxCalendar]);
        $now = $this->at('2026-03-01 10:00');
        $children = $this->service->children(self::PARENT, $this->year);

        self::assertSame(
            [$this->inesMeeting],
            array_map(
                static fn(\Modules\Presences\Family\FamilyMeeting $m): int => $m->event->id,
                $this->service->upcomingMeetings(self::PARENT, $this->year, $children, $now)
            ),
            'only the Lutins meeting is listed'
        );
        self::assertNull($this->service->resolve(self::PARENT, $this->year, $this->meeting, $this->basile));
        self::assertNull($this->service->meetingConcerning(self::PARENT, $this->year, $this->meeting));

        self::assertSame(FamilyChangeResult::NOT_FOUND, $this->excuse($this->basile, true, '2026-03-12 10:00')->outcome);
        self::assertSame(
            FamilyChangeResult::NOT_FOUND,
            $this->service->saveComment(
                self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Mot', $this->at('2026-03-12 10:00')
            )->outcome
        );
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM presences_family_notes');
        $count->execute();
        self::assertSame(0, (int) $count->fetchColumn());

        $this->pdo->prepare("UPDATE calendar_calendars SET visibility = 'chief' WHERE id = ?")
            ->execute([$this->louveteauxCalendar]);
        self::assertNotNull(
            $this->service->resolve(self::PARENT, $this->year, $this->meeting, $this->basile),
            'an animateur sees a calendar reserved to the animateurs'
        );
    }

    /**
     * A support override (ARCHITECTURE.md §8.42) shows the site as the
     * member sees it; it does not make the admin the child's family.
     */
    public function testATemporaryMemberIsNoChildOfTheFamily(): void
    {
        $override = new class ($this->strangerYear) implements TemporaryMemberProviderInterface {
            public function __construct(private int $memberYearId)
            {
            }

            public function resolveMemberYearId(string $email): ?int
            {
                return $this->memberYearId;
            }
        };
        $service = $this->service($override);

        self::assertNotContains(
            $this->stranger,
            array_map(static fn($child) => $child->memberId, $service->children(self::PARENT, $this->year))
        );
        self::assertSame(
            FamilyChangeResult::NOT_FOUND,
            $service->setExcused(
                self::PARENT, $this->year, 42, $this->meeting, $this->stranger, true, $this->at('2026-03-12 10:00')
            )->outcome
        );
    }

    public function testAChildInTwoSectionsReachesTheMeetingsOfBoth(): void
    {
        $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id)
             SELECT member_year_id, function_id, ? FROM member_functions
              WHERE member_year_id = (SELECT id FROM member_years WHERE member_id = ?)'
        )->execute([$this->lutins, $this->basile]);

        self::assertNotNull($this->service->resolve(self::PARENT, $this->year, $this->meeting, $this->basile));
        self::assertNotNull($this->service->resolve(self::PARENT, $this->year, $this->inesMeeting, $this->basile));
    }

    public function testNotesAreReadForTheGivenChildrenOnly(): void
    {
        $now = $this->at('2026-03-12 10:00');
        $this->service->saveComment(self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Basile', $now);
        (new FamilyNoteRepository($this->pdo, $this->encryption))
            ->saveComment($this->meeting, $this->stranger, 'Un autre enfant', 7);

        $meetings = $this->service->upcomingMeetings(self::PARENT, $this->year, $this->service->children(self::PARENT, $this->year), $now);
        $notes = $this->service->notesFor(self::PARENT, $this->year, $meetings);

        self::assertSame([$this->basile], array_keys($notes[$this->meeting]));
        self::assertSame('Basile', $notes[$this->meeting][$this->basile]->comment);
    }

    /**
     * Another family's word is not even read: its row is never fetched, so a
     * ciphertext that cannot be decrypted there does not reach this family.
     */
    public function testAnotherFamilysWordIsNeverDecrypted(): void
    {
        $now = $this->at('2026-03-12 10:00');
        $this->service->saveComment(self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Basile', $now);
        (new FamilyNoteRepository($this->pdo, $this->encryption))
            ->saveComment($this->meeting, $this->stranger, 'Un autre enfant', 7);
        $this->pdo->prepare('UPDATE presences_family_notes SET comment_encrypted = ? WHERE member_id = ?')
            ->execute(['x', $this->stranger]);

        $meetings = $this->service->upcomingMeetings(self::PARENT, $this->year, $this->service->children(self::PARENT, $this->year), $now);
        $notes = $this->service->notesFor(self::PARENT, $this->year, $meetings);

        self::assertSame([$this->meeting => [$this->basile]], array_map(array_keys(...), $notes));
    }

    /** A meeting kept from earlier reads nothing once the account no longer reaches the child. */
    public function testNotesAreNotReadOnceAccessIsLost(): void
    {
        $now = $this->at('2026-03-12 10:00');
        $this->service->saveComment(self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Basile', $now);
        $meetings = $this->service->upcomingMeetings(self::PARENT, $this->year, $this->service->children(self::PARENT, $this->year), $now);
        self::assertNotSame([], $meetings);

        self::assertSame([], $this->service->notesFor('quelquun.dautre@example.org', $this->year, $meetings));
    }

    /** The cut-off follows the end the calendar stores, not the end of the day. */
    public function testTheWordClosesAtTheStoredEndTime(): void
    {
        $this->pdo->prepare('UPDATE calendar_events SET end_time = ? WHERE id = ?')->execute(['16:00', $this->meeting]);

        self::assertTrue($this->service->saveComment(
            self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Avant', $this->at('2026-03-14 15:59')
        )->accepted());
        self::assertSame(FamilyChangeResult::OVER, $this->service->saveComment(
            self::PARENT, $this->year, 42, $this->meeting, $this->basile, 'Après', $this->at('2026-03-14 16:00:01')
        )->outcome);
    }

    /** A word cut at the limit on a space is stored as compared: sending it again changes nothing. */
    public function testALongWordSentTwiceChangesNothingTheSecondTime(): void
    {
        $word = str_repeat('a', 499) . ' b';
        $now = $this->at('2026-03-12 10:00');

        $first = $this->service->saveComment(self::PARENT, $this->year, 42, $this->meeting, $this->basile, $word, $now);
        $again = $this->service->saveComment(self::PARENT, $this->year, 42, $this->meeting, $this->basile, $word, $now);

        self::assertTrue($first->changed);
        self::assertTrue($again->accepted());
        self::assertFalse($again->changed);
        self::assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'presences_family_save_comment'"
            )->fetchColumn()
        );
    }

    /** The bound is the account's: another child and meeting add no lines. */
    public function testRefusalsShareOneBoundAcrossChildrenAndMeetings(): void
    {
        for ($i = 0; $i < FamilyAbsenceService::REFUSALS_JOURNALED_PER_HOUR; $i++) {
            $this->excuse($this->basile, true, '2026-03-13 15:00');
        }

        $other = $this->service->setExcused(
            self::PARENT, $this->year, 42, $this->inesMeeting, $this->ines, true, $this->at('2026-03-20 15:00')
        );

        self::assertSame(FamilyChangeResult::TOO_LATE_TO_EXCUSE, $other->outcome);
        self::assertSame(FamilyAbsenceService::REFUSALS_JOURNALED_PER_HOUR, $this->journalLines());
    }

    /** The window is an hour: lines written 59 minutes ago still count. */
    public function testRefusalsOfTheSameHourStillCount(): void
    {
        for ($i = 0; $i < FamilyAbsenceService::REFUSALS_JOURNALED_PER_HOUR; $i++) {
            $this->excuse($this->basile, true, '2026-03-13 15:00');
        }
        $this->pdo->prepare('UPDATE account_action_log SET created_at = ?')
            ->execute([AppClock::now()->modify('-59 minutes')->format('Y-m-d H:i:s')]);

        $this->excuse($this->basile, true, '2026-03-13 15:00');

        self::assertSame(FamilyAbsenceService::REFUSALS_JOURNALED_PER_HOUR, $this->journalLines());
    }

    /** Refusals have their own counter: every change of the hour stays open. */
    public function testLateAttemptsSpendNoneOfTheExcuseChanges(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->excuse($this->basile, true, '2026-03-13 15:00');
        }

        for ($i = 0; $i < FamilyAbsenceService::EXCUSE_CHANGES_PER_HOUR; $i++) {
            self::assertTrue($this->excuse($this->basile, $i % 2 === 0, '2026-03-12 10:00')->changed);
        }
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
