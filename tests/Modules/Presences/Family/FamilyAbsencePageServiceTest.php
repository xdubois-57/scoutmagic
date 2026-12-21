<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Family;

use Modules\Presences\Family\FamilyAbsenceCard;
use Modules\Presences\Family\FamilyAbsenceFilter;
use Modules\Presences\Family\FamilyAbsencePage;
use Modules\Presences\Family\FamilyAbsenceRow;
use Modules\Presences\Family\FamilyAbsenceRules;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1713, the families' page: the default view (D9), the filters and
 * the search (D10) limited to the account's own children, the names (D12)
 * and every sentence of D5 and D8 — at the four moments the mock-up shows:
 * before the deadline, past it, during the meeting, after it.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class FamilyAbsencePageServiceTest extends TestCase
{
    private const BEFORE = '2026-12-08 10:00';
    private const LATE = '2026-12-11 20:00';
    private const DURING = '2026-12-12 15:00';
    private const AFTER = '2026-12-12 18:00';

    private FamilyAbsenceFixture $unit;

    protected function setUp(): void
    {
        $this->unit = new FamilyAbsenceFixture();
    }

    public function testByDefaultTheNextTwoMeetingsOfEachChildGroupedByMeeting(): void
    {
        $page = $this->page(null, self::BEFORE);

        self::assertTrue($page->hasChildren);
        self::assertNull($page->filterLabel);
        self::assertSame(
            [$this->unit->jeux, $this->unit->hike, $this->unit->veillee],
            array_map(static fn(FamilyAbsenceCard $card): int => $card->eventId, $page->cards),
            'two meetings per child: the third Louveteaux one waits for the search, the past one is gone'
        );
        self::assertSame(
            ['Frère gris (Hugo Dupont)', 'Léa Dupont'],
            $this->names($page->cards[0]),
            'two children of the same section share the card, named by the site\'s rule (D12)'
        );
        self::assertSame('Louveteaux', $page->cards[0]->branchLabel);
        self::assertSame('Meute Seeonee', $page->cards[0]->sectionLabel);
        self::assertSame('12 décembre 2026 · 14:00–17:30', $page->cards[0]->when);
    }

    public function testAnotherFamilysChildIsNeverOnThePage(): void
    {
        foreach ($this->page(null, self::BEFORE)->cards as $card) {
            self::assertNotContains('Côme Rolin', $this->names($card));
        }
    }

    public function testAnAccountWithoutChildrenGetsTheEmptyStateNotAnError(): void
    {
        $page = $this->unit->pageService()->build(
            FamilyAbsenceFixture::STAFF_ONLY,
            $this->unit->year,
            null,
            FamilyAbsenceFixture::at(self::BEFORE)
        );

        self::assertNotNull($page);
        self::assertFalse($page->hasChildren, 'an animateur linked only to their own profile has no child (D2)');
    }

    /**
     * #1933. The Louveteaux calendar reserved to the animateurs: the page,
     * a link to one of its meetings and the search all answer as if its
     * meetings did not exist, as the calendar page does for this parent.
     */
    public function testAMeetingOnACalendarReservedToTheAnimateursIsNotOnThePage(): void
    {
        $this->unit->pdo->prepare("UPDATE calendar_calendars SET visibility = 'chief' WHERE section_id = ?")
            ->execute([$this->unit->louveteaux]);

        self::assertSame(
            [$this->unit->hike],
            array_map(static fn(FamilyAbsenceCard $card): int => $card->eventId, $this->page(null, self::BEFORE)->cards)
        );
        self::assertNull($this->unit->pageService()->build(
            FamilyAbsenceFixture::PARENT,
            $this->unit->year,
            FamilyAbsenceFilter::fromQuery(['evenement' => (string) $this->unit->veillee]),
            FamilyAbsenceFixture::at(self::BEFORE)
        ));
        self::assertSame([], $this->search('19/12')['meetings']);
    }

    public function testAMeetingFilterShowsThatMeetingAndAChip(): void
    {
        $page = $this->page(['evenement' => (string) $this->unit->veillee], self::BEFORE);

        self::assertSame([$this->unit->veillee], array_map(static fn($card) => $card->eventId, $page->cards));
        self::assertSame('19/12/2026 — Veillée de Noël', $page->filterLabel);
    }

    public function testAChildFilterShowsAllTheirUpcomingMeetings(): void
    {
        $page = $this->page(['enfant' => (string) $this->unit->lea], self::BEFORE);

        self::assertSame(
            [$this->unit->jeux, $this->unit->veillee, $this->unit->rentree],
            array_map(static fn($card) => $card->eventId, $page->cards)
        );
        self::assertSame('Léa Dupont', $page->filterLabel);
        self::assertSame(['Léa Dupont'], $this->names($page->cards[0]), 'her brother is filtered out');
    }

    public function testASectionFilterShowsThatSectionsMeetingsForItsChildren(): void
    {
        $page = $this->page(['section' => (string) $this->unit->eclaireurs], self::BEFORE);

        self::assertSame([$this->unit->hike], array_map(static fn($card) => $card->eventId, $page->cards));
        self::assertSame('Troupe Saint-Michel', $page->filterLabel);
    }

    /**
     * Per-object refusals: the caller turns each of these into a 404.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unreachableFilters(): array
    {
        return [
            'a meeting of a section without a child of this account' => ['evenement', 'lutinsMeeting'],
            'another family\'s child' => ['enfant', 'stranger'],
            'a section without a child of this account' => ['section', 'lutins'],
            'a meeting that does not exist' => ['evenement', 'none'],
            'a mangled id' => ['enfant', 'mangled'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreachableFilters')]
    public function testAFilterOnSomethingNotTheAccountsIsNotFound(string $kind, string $target): void
    {
        $id = match ($target) {
            'none' => '999999',
            'mangled' => '12abc',
            default => (string) $this->unit->{$target},
        };

        self::assertNull($this->unit->pageService()->build(
            FamilyAbsenceFixture::PARENT,
            $this->unit->year,
            FamilyAbsenceFilter::fromQuery([$kind => $id]),
            FamilyAbsenceFixture::at(self::BEFORE)
        ));
    }

    public function testAMeetingThatIsOverStillOpensFromItsLinkReadOnly(): void
    {
        $page = $this->page(['evenement' => (string) $this->unit->past], self::BEFORE);
        $row = $page->cards[0]->rows[0];

        self::assertTrue($page->cards[0]->over);
        self::assertTrue($row->excuseLocked);
        self::assertTrue($row->commentLocked);
        self::assertNull($row->hint);
        self::assertNull($row->warning);
    }

    public function testBeforeTheDeadlineTheSwitchIsOpenAndSaysUntilWhen(): void
    {
        $row = $this->leaAtJeux(self::BEFORE);

        self::assertFalse($row->excuseLocked);
        self::assertFalse($row->commentLocked);
        self::assertSame('Vous pouvez excuser jusqu\'au 11/12/2026 à 14:00.', $row->hint);
        self::assertNull($row->warning);
    }

    public function testWithoutTheLimitExcusingIsOpenUntilTheStart(): void
    {
        $this->unit = new FamilyAbsenceFixture(new FamilyAbsenceRules(false, 24, 24));

        $row = $this->leaAtJeux(self::LATE);

        self::assertFalse($row->excuseLocked);
        self::assertSame('Vous pouvez excuser jusqu\'au début de la réunion.', $row->hint);
    }

    public function testPastTheDeadlineTheFamilyIsToldWhomToTell(): void
    {
        $row = $this->leaAtJeux(self::LATE);

        self::assertTrue($row->excuseLocked);
        self::assertNull($row->hint);
        self::assertSame(
            'Trop tard pour excuser en ligne (délai : 11/12/2026 à 14:00). Prévenez le staff : meute@example.org.',
            $row->warning
        );
        // Akela leads the Louveteaux and has a GSM: a leader's personal
        // number is never shown to the families.
        self::assertStringNotContainsString(FamilyAbsenceFixture::MOBILE, (string) $row->warning);
    }

    public function testASectionWithoutContactsStillSaysToTellTheStaff(): void
    {
        $page = $this->page(['evenement' => (string) $this->unit->hike], self::LATE);

        self::assertStringEndsWith('Prévenez le staff de la section.', (string) $page->cards[0]->rows[0]->warning);
    }

    public function testPastTheDeadlineAnExcuseCanStillBeWithdrawnAndSaysWhoGaveIt(): void
    {
        $this->excuseLea('2026-12-07 21:12');

        $row = $this->leaAtJeux(self::LATE);

        self::assertTrue($row->excused);
        self::assertFalse($row->excuseLocked, 'withdrawing stays open until the start (D5)');
        self::assertSame('Excusé par Marie Dupont le 07/12/2026 à 21:12.', $row->excuseMeta);
        self::assertSame(
            'Le délai pour excuser est passé ; vous pouvez encore retirer l\'excuse jusqu\'au début de la réunion.',
            $row->hint
        );
        self::assertNull($row->warning);
    }

    public function testDuringTheMeetingOnlyTheWordStaysOpen(): void
    {
        $row = $this->leaAtJeux(self::DURING);

        self::assertTrue($row->excuseLocked);
        self::assertFalse($row->commentLocked);
        self::assertSame(
            'La réunion a commencé : l\'excuse ne peut plus changer. '
            . 'Vous pouvez encore écrire un mot jusqu\'à 17:30.',
            $row->hint
        );
    }

    public function testTheWordIsShownWithItsAuthor(): void
    {
        $this->unit->absences()->saveComment(
            FamilyAbsenceFixture::PARENT, $this->unit->year, $this->unit->parentAccount,
            $this->unit->jeux, $this->unit->lea, 'Fièvre depuis ce matin.',
            FamilyAbsenceFixture::at('2026-12-07 21:15')
        );
        $this->unit->pinNoteTimes('comment_at', '2026-12-07 21:15:00');

        $row = $this->leaAtJeux(self::BEFORE);

        self::assertSame('Fièvre depuis ce matin.', $row->comment);
        self::assertSame('Écrit par Marie Dupont le 07/12/2026 à 21:15.', $row->commentMeta);
    }

    public function testAfterTheMeetingTheWholeRowIsReadOnly(): void
    {
        $this->excuseLea('2026-12-07 21:12');
        $page = $this->page(['evenement' => (string) $this->unit->jeux], self::AFTER);
        $row = $page->cards[0]->rows[1];

        self::assertTrue($page->cards[0]->over);
        self::assertTrue($row->excused);
        self::assertTrue($row->excuseLocked);
        self::assertTrue($row->commentLocked);
    }

    public function testTheRowAfterARefusalIsTheRealState(): void
    {
        $result = $this->unit->absences()->setExcused(
            FamilyAbsenceFixture::PARENT, $this->unit->year, $this->unit->parentAccount,
            $this->unit->jeux, $this->unit->lea, true, FamilyAbsenceFixture::at(self::LATE)
        );

        $row = $this->unit->pageService()->rowAfter($result, $this->unit->year, FamilyAbsenceFixture::at(self::LATE));

        self::assertNotNull($row);
        self::assertSame(
            ['excused' => false, 'excuse_locked' => true],
            array_intersect_key($row->toArray(), ['excused' => 0, 'excuse_locked' => 0])
        );
        self::assertNotNull($row->warning);
    }

    public function testTheSearchAlreadyAnswersOnAnEmptyFieldWithTheAccountsOwnOnly(): void
    {
        $results = $this->search('');

        self::assertSame(
            ['Frère gris (Hugo Dupont)', 'Léa Dupont', 'Tom Dupont'],
            array_column($results['children'], 'label')
        );
        self::assertSame(['Meute Seeonee', 'Troupe Saint-Michel'], array_column($results['sections'], 'label'));
        self::assertNotContains(
            '12/12/2026 — Goûter des Lutins',
            array_column($results['meetings'], 'label'),
            'a meeting of a section none of the children is in'
        );
        self::assertNotContains('28/11/2026 — Réunion de novembre', array_column($results['meetings'], 'label'));
        self::assertSame('/presences/absences?enfant=' . $this->unit->hugo, $results['children'][0]['url']);
    }

    public function testTheSearchFindsAChildByTotemAndNeverAnotherFamilysChild(): void
    {
        self::assertSame(['Frère gris (Hugo Dupont)'], array_column($this->search('frere gris')['children'], 'label'));
        self::assertSame([], $this->search('Rolin')['children']);
        self::assertSame([], $this->search('Lutins')['meetings']);
    }

    public function testTheSearchFindsAMeetingByItsDate(): void
    {
        self::assertSame(
            ['/presences/absences?evenement=' . $this->unit->veillee],
            array_column($this->search('19/12')['meetings'], 'url')
        );
        self::assertSame(
            ['/presences/absences?evenement=' . $this->unit->rentree],
            array_column($this->search('janvier')['meetings'], 'url')
        );
    }

    public function testTheSearchOfAnAccountWithoutChildrenIsEmpty(): void
    {
        self::assertSame(
            ['meetings' => [], 'children' => [], 'sections' => []],
            $this->unit->pageService()->search(
                FamilyAbsenceFixture::STAFF_ONLY, $this->unit->year, '', FamilyAbsenceFixture::at(self::BEFORE)
            )
        );
    }

    /**
     * @param array<string, string>|null $query
     */
    private function page(?array $query, string $moment): FamilyAbsencePage
    {
        $page = $this->unit->pageService()->build(
            FamilyAbsenceFixture::PARENT,
            $this->unit->year,
            $query === null ? null : FamilyAbsenceFilter::fromQuery($query),
            FamilyAbsenceFixture::at($moment)
        );
        self::assertNotNull($page);

        return $page;
    }

    private function leaAtJeux(string $moment): FamilyAbsenceRow
    {
        foreach ($this->page(['enfant' => (string) $this->unit->lea], $moment)->cards as $card) {
            if ($card->eventId === $this->unit->jeux) {
                return $card->rows[0];
            }
        }
        self::fail('Léa\'s Jeux de Noël row is missing');
    }

    private function excuseLea(string $moment): void
    {
        self::assertTrue($this->unit->absences()->setExcused(
            FamilyAbsenceFixture::PARENT, $this->unit->year, $this->unit->parentAccount,
            $this->unit->jeux, $this->unit->lea, true, FamilyAbsenceFixture::at($moment)
        )->accepted());
        $this->unit->pinNoteTimes('excused_at', FamilyAbsenceFixture::at($moment)->format('Y-m-d H:i:s'));
    }

    /**
     * @return array<string, list<array{url: string, label: string, detail: string}>>
     */
    private function search(string $query): array
    {
        return $this->unit->pageService()->search(
            FamilyAbsenceFixture::PARENT, $this->unit->year, $query, FamilyAbsenceFixture::at(self::BEFORE)
        );
    }

    /**
     * @return list<string>
     */
    private function names(FamilyAbsenceCard $card): array
    {
        return array_map(static fn(FamilyAbsenceRow $row): string => $row->childName, $card->rows);
    }
}
