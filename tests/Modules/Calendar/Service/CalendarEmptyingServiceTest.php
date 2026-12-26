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
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Modules\Calendar\Api\CalendarEmptyingGuardInterface;
use Modules\Calendar\Api\EmptiedCalendarCleanupInterface;
use Modules\Calendar\Repository\Calendar;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarEmptyingRegistry;
use Modules\Calendar\Service\CalendarEmptyingService;
use Modules\Calendar\Service\CalendarEventService;
use Modules\Calendar\Service\CalendarException;
use Modules\Calendar\Service\CalendarNotificationService;
use Modules\Calendar\Service\CalendarRetroAutoCreateService;
use Modules\Calendar\Service\CalendarService;
use Modules\Presences\Api\PresenceEventCleanupInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;

/**
 * « Supprimer tous les évènements » of one calendar (issue #2112): what goes,
 * what stays, and the cases where nothing may go.
 */
#[Group('database')]
final class CalendarEmptyingServiceTest extends TestCase
{
    private const TODAY = '2026-06-15';

    private \PDO $pdo;
    private CalendarRepository $calendars;
    private CalendarEventRepository $events;
    private CalendarService $calendarService;
    private SchedulerService $scheduler;
    private CalendarEmptyingRegistry $registry;
    private CalendarEmptyingService $service;
    /** @var \ArrayObject<int, int> the events whose attendance was forgotten */
    private \ArrayObject $forgottenSheets;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $this->calendars = new CalendarRepository($this->pdo, $encryption);
        $this->events = new CalendarEventRepository($this->pdo);
        $this->calendarService = new CalendarService(
            $this->calendars,
            $this->events,
            new SectionService(
                new SectionRepository($connection),
                new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
            ),
            new CalendarUnitFeedTokenRepository($this->pdo, $encryption)
        );
        $this->scheduler = new SchedulerService(new SchedulerRepository($this->pdo));
        $this->forgottenSheets = new \ArrayObject();
        $this->registry = new CalendarEmptyingRegistry();
        $this->service = new CalendarEmptyingService(
            $this->events,
            $this->calendarService,
            new CalendarEventService(
                $this->events,
                $this->calendarService,
                new CalendarNotificationService(
                    $this->scheduler,
                    new SettingService(new SettingRepository($this->pdo)),
                    $this->calendarService,
                    $this->events
                ),
                new CalendarRetroAutoCreateService($this->scheduler),
                new class ($this->forgottenSheets) implements PresenceEventCleanupInterface {
                    /** @param \ArrayObject<int, int> $forgotten */
                    public function __construct(private \ArrayObject $forgotten)
                    {
                    }

                    public function forgetEvent(int $eventId): void
                    {
                        $this->forgotten->append($eventId);
                    }
                },
                $this->pdo
            ),
            $this->registry,
            $this->pdo
        );
    }

    public function testTheContentsCountWhatIsOverApartFromWhatIsNot(): void
    {
        $camp = $this->supplementary('Camps');
        $this->supplementary('Vide');
        $this->event($camp, '2026-06-14');
        $this->event($camp, '2026-06-10', '2026-06-15');
        $this->event($camp, self::TODAY);
        $this->event($camp, '2027-01-01');

        $contents = $this->service->contents(new \DateTimeImmutable(self::TODAY));

        $this->assertSame([$camp], array_keys($contents), 'An empty calendar is absent.');
        $this->assertSame([1, 3, 4], [$contents[$camp]->past, $contents[$camp]->upcoming, $contents[$camp]->total()]);
    }

    public function testASectionCalendarASupplementaryOneAndTheDefaultOneAreAllEmptied(): void
    {
        $default = $this->calendars->createSupplementaryCalendar('Animateurs', true, Calendar::VISIBILITY_CHIEF, 'tok');
        $calendars = [$this->sectionCalendar(), $this->supplementary('Camps'), $default];

        foreach ($calendars as $calendarId) {
            $this->event($calendarId, '2020-01-01');
            $this->event($calendarId, '2999-01-01');

            $this->assertSame(2, $this->empty($calendarId));
            $this->assertSame([], $this->events->findByCalendarId($calendarId));
        }
    }

    public function testOnlyThatCalendarIsEmptiedAndItKeepsItsSettingsAndItsLink(): void
    {
        $emptied = $this->supplementary('Camps');
        $other = $this->supplementary('Fêtes');
        $this->calendarService->updateEditRoleMin($emptied, 'admin');
        $this->event($emptied, '2026-01-01');
        $kept = $this->event($other, '2026-01-01');
        $before = $this->calendars->findById($emptied);

        $this->empty($emptied);

        $this->assertEquals($before, $this->calendars->findById($emptied));
        $this->assertNotNull($this->events->findById($kept));
        // The deletion of the calendar itself is offered again.
        $this->calendarService->delete($emptied);
        $this->assertNull($this->calendars->findById($emptied));
    }

    public function testRemindersRetroCreationsAndAttendanceGoWithTheEvents(): void
    {
        $calendar = $this->sectionCalendar();
        $other = $this->supplementary('Fêtes');
        $first = $this->event($calendar, '2999-01-01');
        $second = $this->event($calendar, '2999-01-02');
        $kept = $this->event($other, '2999-01-01');
        foreach ([$first, $second, $kept] as $id) {
            $this->schedule(CalendarNotificationService::TASK_KEY, 'event-' . $id);
            $this->schedule(CalendarNotificationService::REMINDER_TASK_KEY, 'event-reminder-' . $id);
            $this->schedule(CalendarRetroAutoCreateService::TASK_KEY, 'event-' . $id);
        }

        $this->empty($calendar);

        $pending = $this->pdo->query("SELECT reference FROM scheduled_actions WHERE status = 'pending' ORDER BY id")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['event-' . $kept, 'event-reminder-' . $kept, 'event-' . $kept], $pending);
        $this->assertSame([$first, $second], $this->forgottenSheets->getArrayCopy());
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn(),
            'Emptying a calendar announces nothing.'
        );
    }

    public function testACalendarThatChangedSinceItWasShownIsRefusedAndKept(): void
    {
        $calendar = $this->supplementary('Camps');
        $this->event($calendar, '2026-01-01');
        $shown = $this->service->contents()[$calendar]->fingerprint;
        $this->event($calendar, '2026-02-01');

        $this->assertRefused($calendar, $shown, 'ajoutés ou supprimés', 2);
    }

    public function testASecondClickFindsAnEmptyCalendarAndSaysSo(): void
    {
        $calendar = $this->supplementary('Camps');
        $this->event($calendar, '2026-01-01');
        $shown = $this->service->contents()[$calendar]->fingerprint;
        $this->service->empty($calendar, $shown);

        $this->assertRefused($calendar, $shown, 'déjà plus aucun évènement', 0);
    }

    public function testAnUnknownCalendarIsRefused(): void
    {
        $this->expectException(CalendarException::class);
        $this->expectExceptionMessage('Calendrier introuvable.');
        $this->service->empty(9999, '');
    }

    public function testAModuleThatObjectsKeepsEveryEvent(): void
    {
        $calendar = $this->supplementary('Camps');
        $id = $this->event($calendar, '2999-01-01');
        $guard = $this->createMock(CalendarEmptyingGuardInterface::class);
        $guard->expects($this->once())->method('refusalFor')->with([$id])->willReturn('Un covoiturage en dépend.');
        $this->registry->registerGuard($guard);

        $shown = $this->service->contents()[$calendar]->fingerprint;
        $this->assertRefused($calendar, $shown, 'Un covoiturage en dépend.', 1);
        $this->assertSame([], $this->forgottenSheets->getArrayCopy());
    }

    public function testAFailureOnTheWayUndoesEverything(): void
    {
        $calendar = $this->supplementary('Camps');
        $id = $this->event($calendar, '2999-01-01');
        $this->event($calendar, '2999-01-02');
        $this->schedule(CalendarNotificationService::TASK_KEY, 'event-' . $id);
        $cleanup = $this->createStub(EmptiedCalendarCleanupInterface::class);
        $cleanup->method('forgetEmptiedEvents')->willThrowException(new \RuntimeException('table gone'));
        $this->registry->registerCleanup($cleanup);

        try {
            $this->empty($calendar);
            $this->fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('table gone', $e->getMessage());
        }

        $this->assertCount(2, $this->events->findByCalendarId($calendar));
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE status = 'pending'")->fetchColumn()
        );
        $this->assertFalse($this->pdo->inTransaction());
    }

    private function empty(int $calendarId): int
    {
        return $this->service->empty($calendarId, $this->service->contents()[$calendarId]->fingerprint);
    }

    private function assertRefused(int $calendarId, string $fingerprint, string $reason, int $kept): void
    {
        try {
            $this->service->empty($calendarId, $fingerprint);
            $this->fail('The calendar was emptied.');
        } catch (CalendarException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }
        $this->assertCount($kept, $this->events->findByCalendarId($calendarId));
    }

    private function supplementary(string $name): int
    {
        return $this->calendarService->addCalendar($name, Calendar::VISIBILITY_PUBLIC)->id;
    }

    private function sectionCalendar(): int
    {
        $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)')
            ->execute(['LOU', 'Louveteaux', 10]);
        $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)')
            ->execute(['LOU01', (int) $this->pdo->lastInsertId(), 'Meute']);

        return $this->calendars->createSectionCalendar((int) $this->pdo->lastInsertId(), Calendar::VISIBILITY_PUBLIC);
    }

    private function event(int $calendarId, string $start, ?string $end = null): int
    {
        return $this->events->create($calendarId, 'Sortie', $start, $end, null, null, null, null, null);
    }

    private function schedule(string $task, string $reference): void
    {
        $this->scheduler->schedule('calendar', $task, new \DateTimeImmutable('2999-01-01'), [], $reference);
    }
}
