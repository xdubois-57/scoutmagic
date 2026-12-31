<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use Modules\Calendar\Api\ImportedEventSourceInterface;
use Modules\Calendar\Repository\CalendarEvent;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarService;
use Modules\Calendar\Service\ImportedTitleCleanup;
use Modules\Calendar\Service\ImportedTitleNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;

/** « [Dauphins] » taken off the titles copied from the former site (#2264). */
#[Group('database')]
final class ImportedTitleCleanupTest extends TestCase
{
    private \PDO $pdo;
    private CalendarRepository $calendarRepository;
    private CalendarEventRepository $events;
    private CalendarService $calendars;
    private SettingService $settings;
    private int $dauphins;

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
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->dauphins = $this->sectionCalendar('LOU1', 'Dauphins');
        $this->sectionCalendar('LOU2', 'Éléphants d\'Asie');
    }

    /** @return array<string, array{string, string}> */
    public static function titles(): array
    {
        return [
            'the section' => ['[Dauphins] Réunion', 'Réunion'],
            'a remark after it is kept' => ['[Dauphins] [Annulé] Réunion', '[Annulé] Réunion'],
            'no prefix' => ['Réunion', 'Réunion'],
            'a remark alone' => ['[Annulé] Réunion', '[Annulé] Réunion'],
            'case and spacing' => ['  [ DAUPHINS ]Réunion', 'Réunion'],
            'twice' => ['[Dauphins] [Dauphins] Réunion', 'Réunion'],
            'the Desk code' => ['[LOU1] Réunion', 'Réunion'],
            'another section' => ['[Éléphants d\'Asie] Réunion', '[Éléphants d\'Asie] Réunion'],
            'the branch, which several sections share' => ['[Louveteaux] Réunion', '[Louveteaux] Réunion'],
            'a former name' => ['[Dauphins 2019] Réunion', '[Dauphins 2019] Réunion'],
            'nothing would be left' => ['[Dauphins]', '[Dauphins]'],
            'never closed' => ['[Dauphins Réunion', '[Dauphins Réunion'],
            'not at the start' => ['Réunion [Dauphins]', 'Réunion [Dauphins]'],
            'empty brackets' => ['[] Réunion', '[] Réunion'],
            'untouched when nothing is certain' => [' Réunion ', ' Réunion '],
        ];
    }

    #[DataProvider('titles')]
    public function testOnlyTheCalendarsOwnNameIsTakenOff(string $stored, string $expected): void
    {
        $normalizer = new ImportedTitleNormalizer($this->calendars);

        $this->assertSame($expected, $normalizer->normalize($this->dauphins, $stored));
        $this->assertSame($expected, $normalizer->normalize($this->dauphins, $expected), 'a second pass');
    }

    public function testAccentsPunctuationOtherScriptsAndBracketsInAName(): void
    {
        $normalizer = fn(): ImportedTitleNormalizer => new ImportedTitleNormalizer($this->calendars);
        $asia = $this->calendars->addCalendar('Été & camps (juillet)', 'public')->id;
        $greek = $this->calendars->addCalendar('Αθήνα', 'public')->id;
        $brackets = $this->calendars->addCalendar('Staff [unité]', 'public')->id;
        $emoji = $this->calendars->addCalendar('🦊', 'public')->id;

        $this->assertSame('Départ', $normalizer()->normalize($asia, '[ete camps juillet] Départ'));
        $this->assertSame('Départ', $normalizer()->normalize($greek, '[αθήνα] Départ'));
        $this->assertSame('Départ', $normalizer()->normalize($brackets, '[Staff [unité]] Départ'));
        $this->assertSame('Départ', $normalizer()->normalize($emoji, '[🦊] Départ'));
        $this->assertSame('[🦁] Départ', $normalizer()->normalize($emoji, '[🦁] Départ'), 'not every symbol');
        $mixed = $this->calendars->addCalendar('Camp 🦊', 'public')->id;
        $this->assertSame('Départ', $normalizer()->normalize($mixed, '[camp 🦊] Départ'));
        $this->assertSame('[Camp 🦁] Départ', $normalizer()->normalize($mixed, '[Camp 🦁] Départ'));
        $this->assertSame('[Camp] Départ', $normalizer()->normalize($mixed, '[Camp] Départ'));
        $this->assertSame('[X] Départ', $normalizer()->normalize(9999, '[X] Départ'), 'an unknown calendar');
    }

    /** « Camp A » and « Camp-A » read the same once folded: only the exact spelling is certain. */
    public function testTwoNamesThatReadTheSameNeedTheExactSpelling(): void
    {
        $first = $this->calendars->addCalendar('Camp A', 'public')->id;
        $this->calendars->addCalendar('Camp-A', 'public');
        $normalizer = new ImportedTitleNormalizer($this->calendars);

        $this->assertSame('Départ', $normalizer->normalize($first, '[Camp A] Départ'));
        $this->assertSame('[Camp-A] Départ', $normalizer->normalize($first, '[Camp-A] Départ'));
        $this->assertSame('[camp a] Départ', $normalizer->normalize($first, '[camp a] Départ'));
    }

    public function testOnlyImportedEventsAreCleanedAndNothingElseOfThemChanges(): void
    {
        $imported = $this->events->create(
            $this->dauphins,
            '[Dauphins] Réunion',
            '2026-09-12',
            '2026-09-13',
            '14:00:00',
            '17:00:00',
            'Local',
            '[Dauphins] Prévoir un pull',
            null
        );
        $typed = $this->event('[Dauphins] Goûter');
        $before = $this->find($imported);

        $this->assertSame(1, $this->cleanup()->runOnce($this->source([$imported, 9999])));

        $after = $this->find($imported);
        $this->assertSame('Réunion', $after->title);
        $this->assertSame($before->sequence + 1, $after->sequence);
        $this->assertSame(
            [$before->id, $before->calendarId, '2026-09-12', '2026-09-13', '14:00:00', '17:00:00', 'Local',
                '[Dauphins] Prévoir un pull'],
            [$after->id, $after->calendarId, $after->startDate, $after->endDate, $after->startTime, $after->endTime,
                $after->location, $after->description]
        );
        $this->assertSame('[Dauphins] Goûter', $this->find($typed)->title);
    }

    public function testASecondPassChangesNothingAndTheFlagSparesIt(): void
    {
        $id = $this->event('[Dauphins] Réunion');
        $this->assertSame(1, $this->cleanup()->runOnce($this->source([$id])));
        $sequence = $this->find($id)->sequence;

        $this->assertSame(0, $this->cleanup()->clean([$id]));
        $this->assertSame($sequence, $this->find($id)->sequence);

        $asked = new class implements ImportedEventSourceInterface {
            public function importedEventIds(): array
            {
                throw new \LogicException('Asked again.');
            }
        };
        $this->assertSame(0, $this->cleanup()->runOnce($asked));
    }

    public function testASiteThatImportedNothingIsDoneAtOnce(): void
    {
        $id = $this->event('[Dauphins] Réunion');

        $this->assertSame(0, $this->cleanup()->runOnce($this->source([])));
        $this->assertSame('[Dauphins] Réunion', $this->find($id)->title);
        $this->assertSame('1', (string) $this->settings->get(ImportedTitleCleanup::SETTING, 'calendar'));
        $this->assertSame([], $this->journal());
    }

    /** What could not be decided is told — by day and calendar, never by title (it may name somebody). */
    public function testUndecidedTitlesAreJournaledAndLeftAlone(): void
    {
        $ids = [
            $this->event('[Dauphins] Réunion'),
            $this->event('[Annulé] Réunion'),
            $this->event('[Dauphins]'),
            $this->event('[Meute de Zoé] Réunion'),
        ];

        $this->cleanup()->runOnce($this->source($ids));

        $this->assertSame('[Meute de Zoé] Réunion', $this->find($ids[3])->title);
        $journal = $this->journal();
        $this->assertSame(['imported_titles_cleaned', 'imported_titles_undecided'], array_column($journal, 'event_type'));
        $context = json_decode((string) $journal[1]['context'], true);
        $this->assertSame(
            ['count' => 2, 'events' => ['12/09/2026 (Dauphins)', '12/09/2026 (Dauphins)']],
            array_intersect_key($context, ['count' => 1, 'events' => 1])
        );
        $this->assertStringNotContainsString('Zoé', (string) json_encode($journal, JSON_UNESCAPED_UNICODE));
    }

    public function testATitleEditedMeanwhileIsKept(): void
    {
        $id = $this->event('[Dauphins] Réunion');
        $read = $this->find($id);
        $this->events->markRevised($id);

        $this->assertFalse($this->events->retitle($read, 'Réunion'));
        $this->assertSame('[Dauphins] Réunion', $this->find($id)->title);
    }

    /** The geocoding revises an event without touching its title: the only pass must not skip it. */
    public function testAnEventRevisedMeanwhileIsStillCleaned(): void
    {
        $id = $this->event('[Dauphins] Réunion');

        $this->assertSame(1, $this->cleanup($this->eventsChangedMeanwhile(
            fn() => $this->events->markRevised($id)
        ))->clean([$id]));
        $this->assertSame('Réunion', $this->find($id)->title);
    }

    public function testATitleRetypedMeanwhileIsNotOverwritten(): void
    {
        $id = $this->event('[Dauphins] Réunion');

        $this->cleanup($this->eventsChangedMeanwhile(function () use ($id): void {
            $this->events->retitle($this->find($id), 'Grand jeu');
        }))->clean([$id]);

        $this->assertSame('Grand jeu', $this->find($id)->title);
    }

    /** The repository, with $change made once between the reading and the writing. */
    private function eventsChangedMeanwhile(\Closure $change): CalendarEventRepository
    {
        return new class ($this->pdo, $change) extends CalendarEventRepository {
            public function __construct(\PDO $pdo, private ?\Closure $change)
            {
                parent::__construct($pdo);
            }

            public function retitle(CalendarEvent $event, string $title): bool
            {
                $change = $this->change;
                $this->change = null;
                if ($change !== null) {
                    $change();
                }

                return parent::retitle($event, $title);
            }
        };
    }

    private function cleanup(?CalendarEventRepository $events = null): ImportedTitleCleanup
    {
        return new ImportedTitleCleanup(
            $events ?? $this->events,
            $this->calendars,
            $this->settings,
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    /** @param list<int> $ids */
    private function source(array $ids): ImportedEventSourceInterface
    {
        return new class ($ids) implements ImportedEventSourceInterface {
            /** @param list<int> $ids */
            public function __construct(private array $ids)
            {
            }

            public function importedEventIds(): array
            {
                return $this->ids;
            }
        };
    }

    private function event(string $title): int
    {
        return $this->events->create($this->dauphins, $title, '2026-09-12', null, null, null, null, null, null);
    }

    private function find(int $id): CalendarEvent
    {
        return $this->events->findById($id) ?? $this->fail('The event is gone.');
    }

    /** @return list<array<string, mixed>> */
    private function journal(): array
    {
        return $this->pdo->query("SELECT * FROM event_log WHERE category = 'calendar' ORDER BY id")
            ->fetchAll(\PDO::FETCH_ASSOC);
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
