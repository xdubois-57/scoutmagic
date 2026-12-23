<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Calendar\Repository\Calendar;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarEventService;
use Modules\Calendar\Service\CalendarException;
use Modules\Calendar\Service\CalendarNotificationService;
use Modules\Calendar\Service\CalendarService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class CalendarEventServiceTest extends TestCase
{
    private \PDO $pdo;
    private CalendarEventService $service;
    private CalendarService $calendarService;
    private CalendarNotificationService $notificationService;
    private int $calendarId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($this->pdo);

        $calendarRepository = new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $eventRepository = new CalendarEventRepository($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository(Connection::withPdo($this->pdo)),
    new MemberProfileRepository(Connection::withPdo($this->pdo), new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), new MemberBadgeRepository($this->pdo))
);
        $this->calendarService = new CalendarService($calendarRepository, $eventRepository, $sectionService, new CalendarUnitFeedTokenRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))));
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $settingService->register('notify_multiday_events_enabled', '0', 'boolean', 'Rappels', 'desc', 'calendar');
        $settingService->register('notify_multiday_events_days_before', '14', 'text', 'Délai', 'desc', 'calendar');
        $notificationService = new CalendarNotificationService(
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $settingService,
            $this->calendarService,
            $eventRepository
        );
        $this->notificationService = $notificationService;
        $this->service = new CalendarEventService($eventRepository, $this->calendarService, $notificationService);

        $this->calendarId = $calendarRepository->createSupplementaryCalendar('Animateurs', true, Calendar::VISIBILITY_PUBLIC, 'tok');
    }

    /**
     * getViewableCalendars() deliberately excludes supplementary
     * calendars a chief cannot see — but the write paths only checked that
     * the calendar EXISTED, and calendar_id/event_id arrive in the request
     * body. A chief could therefore post an admin-only calendar's id and
     * create events in it, move events into it, or delete events out of it.
     */
    public function testAChiefCannotCreateAnEventInAnAdminOnlyCalendar(): void
    {
        $adminOnlyId = $this->createAdminOnlyCalendar();

        $this->assertNotContains(
            $adminOnlyId,
            array_map(static fn(Calendar $c) => $c->id, $this->service->getViewableCalendars(Role::CHIEF)),
            'precondition: the calendar is outside a chief\'s viewable set'
        );

        $this->expectException(CalendarException::class);
        $this->service->createEvent($adminOnlyId, 'Intrus', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF);
    }

    public function testAnAdminCanCreateAnEventInAnAdminOnlyCalendar(): void
    {
        $adminOnlyId = $this->createAdminOnlyCalendar();

        $event = $this->service->createEvent($adminOnlyId, 'Réunion CU', '2026-03-15', null, null, null, null, null, null, false, Role::ADMIN);

        $this->assertSame($adminOnlyId, $event->calendarId);
    }

    public function testAChiefCannotMoveAnEventIntoAnAdminOnlyCalendar(): void
    {
        $adminOnlyId = $this->createAdminOnlyCalendar();
        $event = $this->service->createEvent($this->calendarId, 'Sortie', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF);

        $this->expectException(CalendarException::class);
        $this->service->updateEvent($event->id, $adminOnlyId, 'Sortie', '2026-03-15', null, null, null, null, null, false, null, Role::CHIEF);
    }

    /**
     * The other end of the move: an event already living in a calendar the
     * chief may not touch must not be draggable OUT of it either.
     */
    public function testAChiefCannotMoveAnEventOutOfAnAdminOnlyCalendar(): void
    {
        $adminOnlyId = $this->createAdminOnlyCalendar();
        $event = $this->service->createEvent($adminOnlyId, 'Réunion CU', '2026-03-15', null, null, null, null, null, null, false, Role::ADMIN);

        $this->expectException(CalendarException::class);
        $this->service->updateEvent($event->id, $this->calendarId, 'Réunion CU', '2026-03-15', null, null, null, null, null, false, null, Role::CHIEF);
    }

    public function testAChiefCannotDeleteAnEventInAnAdminOnlyCalendar(): void
    {
        $adminOnlyId = $this->createAdminOnlyCalendar();
        $event = $this->service->createEvent($adminOnlyId, 'Réunion CU', '2026-03-15', null, null, null, null, null, null, false, Role::ADMIN);

        try {
            $this->service->deleteEvent($event->id, Role::CHIEF);
            $this->fail('expected the delete to be refused');
        } catch (CalendarException) {
            // expected — and the event must still be there
        }

        $this->assertNotNull((new CalendarEventRepository($this->pdo))->findById($event->id));
    }

    public function testAChiefKeepsFullAccessToCalendarsInTheirEditableSet(): void
    {
        $event = $this->service->createEvent($this->calendarId, 'Sortie', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF);
        $updated = $this->service->updateEvent($event->id, $this->calendarId, 'Sortie modifiée', '2026-03-16', null, null, null, null, null, false, null, Role::CHIEF);

        $this->assertSame('Sortie modifiée', $updated->title);

        $this->service->deleteEvent($event->id, Role::CHIEF);
        $this->assertNull((new CalendarEventRepository($this->pdo))->findById($event->id));
    }

    /**
     * The role-less "system caller" short-circuit is GONE: its one caller
     * (the SOS module's calendar sync) was replaced by virtual events
     * (§7.6), so a missing viewer role now fails closed like every other
     * way of not proving write access — a call site that forgets the
     * argument is denied, never granted.
     */
    public function testACallerWithNoViewerRoleIsDeniedEveryWrite(): void
    {
        $adminOnlyId = $this->createAdminOnlyCalendar();

        $this->expectException(CalendarException::class);
        $this->service->createEvent($adminOnlyId, 'Permanence SOS', '2026-03-15', null, null, null, null, null, null);
    }

    private function createAdminOnlyCalendar(): int
    {
        return (new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
            ->createSupplementaryCalendar('Direction', false, Calendar::VISIBILITY_ADMIN, 'tok-admin');
    }

    public function testCreateEventSucceeds(): void
    {
        $event = $this->service->createEvent($this->calendarId, 'Réunion', '2026-03-15', null, '14:00', '16:00', 'Local', 'Desc', 5, false, Role::CHIEF);

        $this->assertSame('Réunion', $event->title);
        $this->assertSame('2026-03-15', $event->startDate);
        $this->assertSame(5, $event->createdBy);
    }

    public function testCreateEventRejectsEmptyTitle(): void
    {
        $this->expectException(CalendarException::class);
        $this->service->createEvent($this->calendarId, '  ', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF);
    }

    public function testCreateEventRejectsInvalidStartDate(): void
    {
        $this->expectException(CalendarException::class);
        $this->service->createEvent($this->calendarId, 'Title', 'not-a-date', null, null, null, null, null, null, false, Role::CHIEF);
    }

    public function testCreateEventRejectsEndDateBeforeStartDate(): void
    {
        $this->expectException(CalendarException::class);
        $this->service->createEvent($this->calendarId, 'Title', '2026-03-15', '2026-03-10', null, null, null, null, null, false, Role::CHIEF);
    }

    public function testCreateEventAcceptsEndDateEqualToStartDate(): void
    {
        $event = $this->service->createEvent($this->calendarId, 'Title', '2026-03-15', '2026-03-15', null, null, null, null, null, false, Role::CHIEF);
        $this->assertSame('2026-03-15', $event->endDate);
    }

    public function testCreateEventRejectsUnknownCalendar(): void
    {
        $this->expectException(CalendarException::class);
        $this->service->createEvent(9999, 'Title', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF);
    }

    public function testCreateEventTreatsEmptyOptionalFieldsAsNull(): void
    {
        $event = $this->service->createEvent($this->calendarId, 'Title', '2026-03-15', '', '', '', '', '', null, false, Role::CHIEF);

        $this->assertNull($event->endDate);
        $this->assertNull($event->startTime);
        $this->assertNull($event->endTime);
        $this->assertNull($event->location);
        $this->assertNull($event->description);
    }

    // ── The import's checks, on every write (#1511) ─────────────────────

    private function create(
        string $title = 'Réunion',
        ?string $endDate = null,
        ?string $startTime = null,
        ?string $endTime = null,
        ?string $location = null
    ): \Modules\Calendar\Repository\CalendarEvent {
        return $this->service->createEvent(
            $this->calendarId,
            $title,
            '2026-03-15',
            $endDate,
            $startTime,
            $endTime,
            $location,
            null,
            null,
            false,
            Role::CHIEF
        );
    }

    private function update(
        int $id,
        ?string $startTime,
        ?string $endTime,
        ?string $location = null
    ): \Modules\Calendar\Repository\CalendarEvent {
        return $this->service->updateEvent(
            $id,
            $this->calendarId,
            'Réunion',
            '2026-03-15',
            null,
            $startTime,
            $endTime,
            $location,
            null,
            false,
            null,
            Role::CHIEF
        );
    }

    public function testATitleOrALocationPastItsColumnIsRefusedWithASentence(): void
    {
        try {
            $this->create(title: str_repeat('é', CalendarEventService::MAX_TITLE_LENGTH + 1));
            $this->fail('A title past 200 characters was accepted.');
        } catch (CalendarException $e) {
            $this->assertSame('Le titre est trop long (200 caractères au maximum).', $e->getMessage());
        }

        $event = $this->create();
        try {
            $this->update($event->id, null, null, str_repeat('x', CalendarEventService::MAX_LOCATION_LENGTH + 1));
            $this->fail('A location past 255 characters was accepted.');
        } catch (CalendarException $e) {
            $this->assertSame('La localisation est trop longue (255 caractères au maximum).', $e->getMessage());
        }

        // Exactly the column's width is fine, counted in characters.
        $title = str_repeat('é', CalendarEventService::MAX_TITLE_LENGTH);
        $this->assertSame($title, $this->create(title: $title)->title);
    }

    public function testAnEndTimeBeforeTheStartOnOneDayIsRefused(): void
    {
        foreach ([null, '2026-03-15'] as $endDate) {
            try {
                $this->create(endDate: $endDate, startTime: '16:00', endTime: '14:00');
                $this->fail('An end time before the start time was accepted.');
            } catch (CalendarException $e) {
                $this->assertSame("L'heure de fin doit être postérieure à l'heure de début.", $e->getMessage());
            }
        }

        // Over two days the end time may be the earlier hour, and the same
        // hour written both ways is one time.
        $overnight = $this->create(endDate: '2026-03-16', startTime: '20:00', endTime: '08:00');
        $this->assertSame('2026-03-16', $overnight->endDate);
        $this->create(startTime: '10:00', endTime: '10:00:00');

        $event = $this->create(startTime: '14:00', endTime: '16:00');
        $this->expectException(CalendarException::class);
        $this->update($event->id, '16:00', '15:59');
    }

    /**
     * #1511 point 4: an hour the feeds cannot read is never stored — a
     * posted `25:00` used to be, and every feed carrying the event then
     * failed to build.
     */
    public function testAnHourOutOfRangeIsNeverStored(): void
    {
        $cases = [
            ['25:00', null, 'Heure de début invalide.'],
            ['10:00', '10:60', 'Heure de fin invalide.'],
            ['soon', null, 'Heure de début invalide.'],
        ];
        foreach ($cases as [$start, $end, $message]) {
            try {
                $this->create(startTime: $start, endTime: $end);
                $this->fail("The hour {$start}/{$end} was accepted.");
            } catch (CalendarException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM calendar_events')->fetchColumn());
    }

    /** As the import already did: an all-day event has no end time to keep. */
    public function testAnEndTimeWithoutAStartTimeIsDropped(): void
    {
        $event = $this->create(endTime: '16:00');

        $this->assertNull($event->startTime);
        $this->assertNull($event->endTime);
    }

    public function testUpdateEventChangesFields(): void
    {
        $event = $this->service->createEvent($this->calendarId, 'Old', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF);

        $updated = $this->service->updateEvent($event->id, $this->calendarId, 'New', '2026-03-20', null, '10:00', '12:00', 'Loc', 'Desc', false, null, Role::CHIEF);

        $this->assertSame('New', $updated->title);
        $this->assertSame('2026-03-20', $updated->startDate);
        $this->assertSame(1, $updated->sequence);
    }

    public function testUpdateEventRejectsUnknownEvent(): void
    {
        $this->expectException(CalendarException::class);
        $this->service->updateEvent(9999, $this->calendarId, 'Title', '2026-03-15', null, null, null, null, null, false, null, Role::CHIEF);
    }

    public function testDeleteEventRemovesIt(): void
    {
        $event = $this->service->createEvent($this->calendarId, 'Title', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF);

        $this->service->deleteEvent($event->id, Role::CHIEF);

        $this->expectException(CalendarException::class);
        $this->service->updateEvent($event->id, $this->calendarId, 'x', '2026-01-01', null, null, null, null, null, false, null, Role::CHIEF);
    }

    public function testDeleteEventRejectsUnknownEvent(): void
    {
        $this->expectException(CalendarException::class);
        $this->service->deleteEvent(9999, Role::CHIEF);
    }

    public function testEverySectionCalendarStaysVIEWABLEByAnyChief(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute(['BAL', 'Baladins', 10]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute(['BAL01', $branchId, 'Renards']);

        $this->calendarService->ensureSectionCalendars();

        $viewable = $this->service->getViewableCalendars(Role::CHIEF);

        $sectionCalendars = array_filter($viewable, fn(Calendar $c) => $c->isSectionCalendar());
        $this->assertCount(1, $sectionCalendars);
    }

    public function testViewableExcludesAdminOnlySupplementaryCalendarsForPlainChief(): void
    {
        $this->calendarService->addCalendar('AdminOnly', Calendar::VISIBILITY_ADMIN);

        $viewable = $this->service->getViewableCalendars(Role::CHIEF);

        $names = array_map(fn(Calendar $c) => $c->name, $viewable);
        $this->assertNotContains('AdminOnly', $names);
    }

    public function testViewableIncludesAdminOnlyCalendarsForAdminRole(): void
    {
        $this->calendarService->addCalendar('AdminOnly', Calendar::VISIBILITY_ADMIN);

        $viewable = $this->service->getViewableCalendars(Role::ADMIN);

        $names = array_map(fn(Calendar $c) => $c->name, $viewable);
        $this->assertContains('AdminOnly', $names);
    }

    // --- IT-02: a section calendar is WRITTEN only by an animateur of that
    // section, while everybody keeps SEEING all of them ---

    /**
     * @return array{0: int, 1: int} [sectionId, its calendar id]
     */
    private function createSectionWithCalendar(string $deskCode, string $name, int $sortOrder): array
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute([$deskCode . '_BR', $name, $sortOrder]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute([$deskCode, $branchId, $name]);
        $sectionId = (int) $this->pdo->lastInsertId();

        $this->calendarService->ensureSectionCalendars();

        foreach ($this->calendarService->getSectionCalendars() as $calendar) {
            if ($calendar->sectionId === $sectionId) {
                return [$sectionId, $calendar->id];
            }
        }

        self::fail('no calendar was created for section ' . $deskCode);
    }

    public function testASectionCalendarIsEditableOnlyByAnAnimateurOfThatSection(): void
    {
        [$mineId, $mineCalendar] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        [, $theirsCalendar] = $this->createSectionWithCalendar('ECL01', 'Éclaireurs', 30);

        $editable = array_map(
            static fn(Calendar $c) => $c->id,
            $this->service->getEditableCalendars(Role::CHIEF, [$mineId])
        );

        $this->assertContains($mineCalendar, $editable);
        $this->assertNotContains($theirsCalendar, $editable);
    }

    public function testBothSectionCalendarsStayViewableToTheSameAnimateur(): void
    {
        [, $mineCalendar] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        [, $theirsCalendar] = $this->createSectionWithCalendar('ECL01', 'Éclaireurs', 30);

        $viewable = array_map(static fn(Calendar $c) => $c->id, $this->service->getViewableCalendars(Role::CHIEF));

        $this->assertContains($mineCalendar, $viewable);
        $this->assertContains($theirsCalendar, $viewable, 'narrowing the WRITE must never narrow the READ');
    }

    /** As a calendar reserved before issue #2034 is stored: written by the repository. */
    private function reserveToTheChefsDUnite(int $calendarId): void
    {
        $repository = new CalendarRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $repository->updateVisibility($calendarId, Calendar::VISIBILITY_ADMIN);
        $repository->updateEditRoleMin($calendarId, Calendar::EDIT_ROLE_ADMIN);
    }

    /**
     * Maintainer's decision on #1928: a section calendar set to « Les chefs
     * d'unité » is hidden from the animateurs, its own section's included;
     * the chefs d'unité keep it. The write set follows, since it starts
     * from the viewable one.
     */
    public function testASectionCalendarReservedToTheChefsDUniteIsHiddenFromTheAnimateurs(): void
    {
        [$sectionId, $calendarId] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        [, $openCalendarId] = $this->createSectionWithCalendar('ECL01', 'Éclaireurs', 30);
        // A calendar set so before issue #2034 keeps it; the service no longer offers it.
        $this->reserveToTheChefsDUnite($calendarId);

        $ids = static fn(array $calendars): array => array_map(static fn(Calendar $c) => $c->id, $calendars);

        $this->assertNotContains($calendarId, $ids($this->service->getViewableCalendars(Role::CHIEF)));
        $this->assertContains($openCalendarId, $ids($this->service->getViewableCalendars(Role::CHIEF)));
        $this->assertNotContains($calendarId, $ids($this->service->getEditableCalendars(Role::CHIEF, [$sectionId])));
        $this->assertContains($calendarId, $ids($this->service->getViewableCalendars(Role::ADMIN)));
        $this->assertContains($calendarId, $ids($this->service->getEditableCalendars(Role::ADMIN, [$sectionId])));
    }

    public function testAnAnimateurCannotWriteInAHiddenSectionCalendarEvenOfTheirOwnSection(): void
    {
        [$sectionId, $calendarId] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        // A calendar set so before issue #2034 keeps it; the service no longer offers it.
        $this->reserveToTheChefsDUnite($calendarId);

        $this->expectException(CalendarException::class);
        $this->service->createEvent(
            $calendarId,
            'Intrus',
            '2026-03-15',
            null,
            null,
            null,
            null,
            null,
            null,
            false,
            Role::CHIEF,
            [$sectionId]
        );
    }

    public function testASupplementaryCalendarNeedsNoSectionAtAll(): void
    {
        // $this->calendarId is the 'Animateurs' supplementary calendar the
        // fixture creates: no section, so an animateur with zero staffed
        // sections still writes in it.
        $editable = array_map(static fn(Calendar $c) => $c->id, $this->service->getEditableCalendars(Role::CHIEF, []));

        $this->assertContains($this->calendarId, $editable);
    }

    public function testCreatingInAnotherSectionsCalendarIsRefused(): void
    {
        [$mineId] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        [, $theirsCalendar] = $this->createSectionWithCalendar('ECL01', 'Éclaireurs', 30);

        $this->expectException(CalendarException::class);
        $this->service->createEvent($theirsCalendar, 'Intrus', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF, [$mineId]);
    }

    public function testAnEventCannotBeMovedOutOfAnotherSectionsCalendar(): void
    {
        [$mineId, $mineCalendar] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        [$theirsId, $theirsCalendar] = $this->createSectionWithCalendar('ECL01', 'Éclaireurs', 30);

        // Created as the other section's own animateur, legitimately.
        $event = $this->service->createEvent($theirsCalendar, 'Leur réunion', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF, [$theirsId]);

        $this->expectException(CalendarException::class);
        $this->service->updateEvent($event->id, $mineCalendar, 'Détourné', '2026-03-15', null, null, null, null, null, false, null, Role::CHIEF, [$mineId]);
    }

    public function testDeletingAnotherSectionsEventIsRefused(): void
    {
        [$mineId] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        [$theirsId, $theirsCalendar] = $this->createSectionWithCalendar('ECL01', 'Éclaireurs', 30);

        $event = $this->service->createEvent($theirsCalendar, 'Leur réunion', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF, [$theirsId]);

        $this->expectException(CalendarException::class);
        $this->service->deleteEvent($event->id, Role::CHIEF, [$mineId]);
    }

    public function testTheAnimateurOfTheSectionWritesInItNormally(): void
    {
        [$mineId, $mineCalendar] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);

        $event = $this->service->createEvent($mineCalendar, 'Ma réunion', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF, [$mineId]);

        $this->assertSame($mineCalendar, $event->calendarId);
        $this->service->deleteEvent($event->id, Role::CHIEF, [$mineId]);
    }

    // --- IT-03: edit_role_min, the OTHER half of the conjunction. Seeing
    // and writing are two questions, and this column answers the second ---

    public function testTheDefaultEditRoleReproducesTheOldBehaviourExactly(): void
    {
        [$mineId, $mineCalendar] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);

        // Nothing set it: a freshly created calendar is 'chief', which is
        // what every calendar behaved like before the column existed.
        $this->assertSame(
            Calendar::EDIT_ROLE_CHIEF,
            $this->calendarService->findById($mineCalendar)->editRoleMin
        );
        $this->assertContains(
            $mineCalendar,
            array_map(static fn(Calendar $c) => $c->id, $this->service->getEditableCalendars(Role::CHIEF, [$mineId]))
        );
    }

    public function testRaisingEditRoleToAdminKeepsTheCalendarVISIBLEToAnimateurs(): void
    {
        [$mineId, $mineCalendar] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        $this->calendarService->updateEditRoleMin($mineCalendar, Calendar::EDIT_ROLE_ADMIN);

        // The whole point of the column: still seen, no longer written.
        $this->assertContains(
            $mineCalendar,
            array_map(static fn(Calendar $c) => $c->id, $this->service->getViewableCalendars(Role::CHIEF))
        );
        $this->assertNotContains(
            $mineCalendar,
            array_map(static fn(Calendar $c) => $c->id, $this->service->getEditableCalendars(Role::CHIEF, [$mineId]))
        );
    }

    public function testAChefDUniteStillWritesInAnAdminOnlyCalendar(): void
    {
        [, $mineCalendar] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        $this->calendarService->updateEditRoleMin($mineCalendar, Calendar::EDIT_ROLE_ADMIN);

        $editable = array_map(
            static fn(Calendar $c) => $c->id,
            // admin/superadmin get every section from the authorization
            // service, which the controller passes in.
            $this->service->getEditableCalendars(Role::ADMIN, [1, 2, 3])
        );

        $this->assertContains($mineCalendar, $editable);
    }

    public function testTheWriteIsRefusedOnTheServerNotJustHiddenFromThePicker(): void
    {
        [$mineId, $mineCalendar] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        $this->calendarService->updateEditRoleMin($mineCalendar, Calendar::EDIT_ROLE_ADMIN);

        $this->expectException(CalendarException::class);
        $this->service->createEvent($mineCalendar, 'Intrus', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF, [$mineId]);
    }

    public function testBothHalvesAreRequired(): void
    {
        // Animating the section is not enough when edit_role_min says
        // admin, and clearing edit_role_min is not enough without the
        // section: the rule is a conjunction, not a fallback.
        [$mineId, $mineCalendar] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);
        [, $theirsCalendar] = $this->createSectionWithCalendar('ECL01', 'Éclaireurs', 30);
        $this->calendarService->updateEditRoleMin($mineCalendar, Calendar::EDIT_ROLE_ADMIN);

        $editable = array_map(
            static fn(Calendar $c) => $c->id,
            $this->service->getEditableCalendars(Role::CHIEF, [$mineId])
        );

        $this->assertNotContains($mineCalendar, $editable, 'right section, wrong role');
        $this->assertNotContains($theirsCalendar, $editable, 'right role, wrong section');
    }

    /**
     * The former role-less "system caller" short-circuit let a session-less
     * caller write in ANY calendar, staffed sections notwithstanding. Its
     * one caller (the SOS calendar sync) is gone — duty periods are virtual
     * events now (§7.6) — so the same call is refused everywhere, section
     * calendars included.
     */
    public function testACallerWithNoRoleIsDeniedSectionCalendarsToo(): void
    {
        [, $anyCalendar] = $this->createSectionWithCalendar('BAL01', 'Baladins', 10);

        $this->expectException(CalendarException::class);
        $this->service->createEvent($anyCalendar, 'Permanence SOS', '2026-03-15', null, null, null, null, null, null);
    }

    /**
     * Deleting an evening has to take its attendance sheet with it, and
     * nothing at the database level can do that: `presences_records`
     * carries no foreign key into `calendar_events`, because a module
     * never constrains another module's table. So the call has to be
     * here, before the row goes — or the states and the encrypted
     * comments of a deleted evening stay in the table for ever,
     * unreachable from any screen and therefore never erased.
     */
    public function testDeletingAnEventTellsPresencesToForgetIt(): void
    {
        $cleanup = $this->createMock(\Modules\Presences\Api\PresenceEventCleanupInterface::class);
        $service = new CalendarEventService(
            new CalendarEventRepository($this->pdo),
            $this->calendarService,
            $this->notificationService,
            null,
            $cleanup
        );
        $event = $service->createEvent(
            $this->calendarId, 'Réunion', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF
        );
        $cleanup->expects($this->once())->method('forgetEvent')->with($event->id);

        $service->deleteEvent($event->id, Role::CHIEF);
    }

    /**
     * And with the module off there is nothing to forget: the calendar
     * deletes exactly as it always did.
     */
    public function testDeletingAnEventWithoutPresencesIsTheDeleteItAlwaysWas(): void
    {
        $event = $this->service->createEvent(
            $this->calendarId, 'Réunion', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF
        );

        $this->service->deleteEvent($event->id, Role::CHIEF);

        $this->assertNull((new CalendarEventRepository($this->pdo))->findById($event->id));
    }

    /**
     * A delete that fails part-way rolls back what it had already undone:
     * the reminder it cancelled first is pending again, the event is still
     * on the calendar, and the transaction it opened is closed.
     */
    public function testADeleteThatFailsPartWayRollsBackTheCancelledReminder(): void
    {
        $scheduler = new SchedulerService(new SchedulerRepository($this->pdo));
        $service = new CalendarEventService(
            new CalendarEventRepository($this->pdo),
            $this->calendarService,
            $this->notificationService,
            null,
            null,
            $this->pdo
        );
        $event = $service->createEvent(
            $this->calendarId, 'Réunion', '2026-03-15', null, null, null, null, null, null, false, Role::CHIEF
        );
        $scheduler->schedule(
            CalendarNotificationService::MODULE_ID,
            CalendarNotificationService::REMINDER_TASK_KEY,
            new \DateTimeImmutable('+1 day'),
            ['event_id' => $event->id],
            'event-reminder-' . $event->id
        );
        $this->pdo->exec(
            'CREATE TRIGGER refuse_event_delete BEFORE DELETE ON calendar_events '
            . "BEGIN SELECT RAISE(ABORT, 'event delete refused'); END"
        );

        try {
            $service->deleteEvent($event->id, Role::CHIEF);
            $this->fail('The refused delete must reach the caller.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('event delete refused', $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertNotNull((new CalendarEventRepository($this->pdo))->findById($event->id));
        $reminder = $scheduler->find(
            CalendarNotificationService::MODULE_ID,
            CalendarNotificationService::REMINDER_TASK_KEY,
            'event-reminder-' . $event->id
        );
        $this->assertNotNull($reminder);
        $this->assertSame('pending', $reminder['status']);
    }
}
