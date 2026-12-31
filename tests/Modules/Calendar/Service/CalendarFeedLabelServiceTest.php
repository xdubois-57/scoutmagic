<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarService;
use Modules\Calendar\Repository\CalendarFeedLabelRepository;
use Modules\Calendar\Service\CalendarFeedLabelService;
use Modules\Calendar\Service\FeedLabels;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;

/** The calendar names the feeds write, and the revision that announces a new one (#2264). */
#[Group('database')]
final class CalendarFeedLabelServiceTest extends TestCase
{
    private \PDO $pdo;
    private CalendarRepository $calendarRepository;
    private CalendarEventRepository $events;
    private CalendarService $calendars;
    private CalendarFeedLabelService $labels;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $this->calendarRepository = new CalendarRepository($this->pdo, $encryption);
        $this->events = new CalendarEventRepository($this->pdo);
        $this->calendars = new CalendarService(
            $this->calendarRepository,
            $this->events,
            new SectionService(
                new SectionRepository($connection),
                new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
            ),
            new CalendarUnitFeedTokenRepository($this->pdo, $encryption)
        );
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 20)");
        $this->labels = new CalendarFeedLabelService($this->calendars, new CalendarFeedLabelRepository($this->pdo));
    }

    public function testEachCalendarIsCalledByItsConfiguredName(): void
    {
        $dauphins = $this->sectionCalendar('LOU1', 'Dauphins');
        $staff = $this->calendars->addCalendar('Animateurs', 'public')->id;

        $labels = $this->labels->current();

        $this->assertSame('[Dauphins] Réunion', $labels->summary($dauphins, 'Réunion'));
        $this->assertSame('[Animateurs] Réunion', $labels->summary($staff, 'Réunion'));
    }

    /** « Unité complète » carries a hidden or inactive section's events: they say whose they are (#2256). */
    public function testAHiddenOrInactiveSectionKeepsItsName(): void
    {
        $hidden = $this->sectionCalendar('LOU1', 'Dauphins');
        $inactive = $this->sectionCalendar('LOU2', 'Otaries');
        $this->pdo->exec("UPDATE sections SET is_visible = 0 WHERE desk_code = 'LOU1'");
        $this->pdo->exec("UPDATE sections SET is_active = 0 WHERE desk_code = 'LOU2'");

        $labels = $this->labels->current();

        $this->assertSame('[Dauphins] Réunion', $labels->summary($hidden, 'Réunion'));
        $this->assertSame('[Otaries] Réunion', $labels->summary($inactive, 'Réunion'));
    }

    /** Neither empty brackets nor the Desk code: the branch, then a plain word. */
    public function testAnUnnamedCalendarFallsBackOnSomethingReadable(): void
    {
        $unnamed = $this->sectionCalendar('SV025LOU1', null);
        $blank = $this->calendars->addCalendar('Camps', 'public')->id;
        $this->pdo->prepare("UPDATE calendar_calendars SET name = '  ' WHERE id = ?")->execute([$blank]);

        $labels = $this->labels->current();

        $this->assertSame('[Louveteaux] Réunion', $labels->summary($unnamed, 'Réunion'));
        $this->assertSame('[Calendrier] Réunion', $labels->summary($blank, 'Réunion'));

        $this->pdo->exec("UPDATE age_branches SET label = ''");
        $this->assertSame('[Section] Réunion', $this->labels->current()->summary($unnamed, 'Réunion'));
    }

    public function testANameOnSeveralLinesIsWrittenOnOne(): void
    {
        $id = $this->sectionCalendar('LOU1', " Dauphins\n  bleus ");

        $this->assertSame('[Dauphins bleus] Réunion', $this->labels->current()->summary($id, 'Réunion'));
    }

    public function testATitleAlreadyCarryingExactlyThePrefixGetsNoSecondOne(): void
    {
        $labels = new FeedLabels([1 => 'Dauphins'], 1, new \DateTimeImmutable());

        $this->assertSame('[Dauphins] Réunion', $labels->summary(1, '[Dauphins] Réunion'));
        $this->assertSame('[Dauphins] [Annulé] Réunion', $labels->summary(1, '[Annulé] Réunion'));
        $this->assertSame('[Dauphins] [Dauphins bleus] Réunion', $labels->summary(1, '[Dauphins bleus] Réunion'));
        $this->assertSame('Réunion', $labels->summary(9, 'Réunion'), 'a calendar nobody knows gets no brackets');
    }

    /** Every agenda already subscribed holds the bare titles: the first feed is a new revision for all. */
    public function testTheFirstFeedIsANewRevision(): void
    {
        $this->sectionCalendar('LOU1', 'Dauphins');

        $labels = $this->labels->current(new \DateTimeImmutable('2027-01-02 10:00:00'));

        $this->assertSame(4, $labels->sequence(3));
        $this->assertSame(
            '2027-01-02 10:00:00',
            $labels->lastModified(new \DateTimeImmutable('2026-05-01 08:00:00'))->format('Y-m-d H:i:s')
        );
        $this->assertSame(
            '2027-03-01 08:00:00',
            $labels->lastModified(new \DateTimeImmutable('2027-03-01 08:00:00'))->format('Y-m-d H:i:s'),
            'an event edited since keeps its own date'
        );
    }

    /** Renaming a section touches no event row: only the revision tells the agendas. */
    public function testARenamedSectionIsANewRevisionOnce(): void
    {
        $id = $this->sectionCalendar('LOU1', 'Dauphins');
        $before = $this->labels->current(new \DateTimeImmutable('2027-01-02 10:00:00'));
        $this->pdo->exec("UPDATE sections SET name = 'Dauphins bleus'");

        $renamed = $this->labels->current(new \DateTimeImmutable('2027-02-03 11:00:00'));
        $later = $this->labels->current(new \DateTimeImmutable('2027-03-04 12:00:00'));

        $this->assertSame('[Dauphins bleus] Réunion', $renamed->summary($id, 'Réunion'));
        $this->assertSame($before->revision + 1, $renamed->revision);
        $this->assertSame($renamed->revision, $later->revision);
        $this->assertSame('2027-02-03 11:00:00', $later->changedAt->format('Y-m-d H:i:s'));
    }

    /** No title in any agenda changed. */
    public function testANewOrRemovedCalendarIsNoNewRevision(): void
    {
        $this->sectionCalendar('LOU1', 'Dauphins');
        $before = $this->labels->current();
        $added = $this->calendars->addCalendar('Camps', 'public')->id;
        $this->assertSame($before->revision, $this->labels->current()->revision);

        $this->pdo->prepare("UPDATE calendar_calendars SET name = 'Grands camps' WHERE id = ?")->execute([$added]);
        $this->assertSame($before->revision + 1, $this->labels->current()->revision, 'the new one is followed too');

        $this->pdo->prepare('DELETE FROM calendar_calendars WHERE id = ?')->execute([$added]);
        $this->assertSame($before->revision + 1, $this->labels->current()->revision);
    }

    /**
     * Another feed, after a renaming, stores the new names while this one is
     * being built: old names never leave with the new revision.
     */
    public function testNamesNeverLeaveWithARevisionThatIsNotTheirs(): void
    {
        $id = $this->sectionCalendar('LOU1', 'Dauphins');
        $first = $this->labels->current();
        $race = function (): void {
            $this->pdo->exec("UPDATE sections SET name = 'Dauphins bleus'");
            $this->labels->current();
        };
        $repository = new class ($this->pdo, $race) extends CalendarFeedLabelRepository {
            public function __construct(\PDO $pdo, private ?\Closure $race)
            {
                parent::__construct($pdo);
            }

            public function find(): ?array
            {
                $row = parent::find();
                $race = $this->race;
                $this->race = null;
                if ($race !== null) {
                    $race();
                }

                return $row;
            }
        };

        $raced = (new CalendarFeedLabelService($this->calendars, $repository))->current();

        $this->assertSame('[Dauphins bleus] Réunion', $raced->summary($id, 'Réunion'));
        $this->assertSame($first->revision + 1, $raced->revision, 'the renaming is counted once');
    }

    /** Beaten at every attempt, a feed serves the stored names under their own revision. */
    public function testAFeedBeatenAtEveryAttemptServesTheStoredNamesAndRevision(): void
    {
        $id = $this->sectionCalendar('LOU1', 'Dauphins');
        $this->labels->current();
        $renames = 0;
        $rename = function () use (&$renames): void {
            $renames++;
            $this->pdo->prepare('UPDATE sections SET name = ?')->execute(["Dauphins {$renames}"]);
            $this->labels->current();
            // Renamed once more, so this feed always finds a name to store.
            $this->pdo->prepare('UPDATE sections SET name = ?')->execute(["Dauphins {$renames} bis"]);
        };
        $rename();
        $repository = new class ($this->pdo, $rename) extends CalendarFeedLabelRepository {
            public function __construct(\PDO $pdo, private \Closure $rename)
            {
                parent::__construct($pdo);
            }

            public function replace(int $readRevision, array $labels, ?\DateTimeImmutable $changedAt): void
            {
                ($this->rename)();
                parent::replace($readRevision, $labels, $changedAt);
            }
        };

        $beaten = (new CalendarFeedLabelService($this->calendars, $repository))->current();

        $stored = (new CalendarFeedLabelRepository($this->pdo))->find();
        $this->assertNotNull($stored);
        $this->assertGreaterThan(2, $renames, 'every attempt was beaten');
        $this->assertSame($stored['revision'], $beaten->revision);
        $this->assertSame("[{$stored['labels'][$id]}] Réunion", $beaten->summary($id, 'Réunion'));
        $this->assertGreaterThan($beaten->revision, $this->labels->current()->revision);
    }

    /** Two feeds that read the same revision count one renaming once. */
    public function testAReplacementOverAnOlderRevisionIsIgnored(): void
    {
        $repository = new CalendarFeedLabelRepository($this->pdo);
        $now = new \DateTimeImmutable('2027-01-02 10:00:00');
        $repository->insertFirst([1 => 'A'], $now);
        $repository->insertFirst([1 => 'Z'], $now);
        $repository->replace(1, [1 => 'B'], $now);
        $repository->replace(1, [1 => 'B'], $now);

        $this->assertSame(
            ['labels' => [1 => 'B'], 'revision' => 2, 'changed_at' => '2027-01-02 10:00:00'],
            $repository->find()
        );
    }

    /** A section with its calendar; the calendar's id. */
    private function sectionCalendar(string $deskCode, ?string $name): int
    {
        $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, 1, ?)')
            ->execute([$deskCode, $name]);
        $sectionId = (int) $this->pdo->lastInsertId();
        $this->calendars->ensureSectionCalendars();

        return ($this->calendarRepository->findBySectionId($sectionId) ?? $this->fail('No calendar.'))->id;
    }
}
