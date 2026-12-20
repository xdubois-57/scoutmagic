<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Member\SectionService;
use Core\Geo\GeoPoint;
use Core\Security\Role;
use Modules\Calendar\Service\AccountCalendarRights;
use Modules\Calendar\Service\EventLocationWriter;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Modules\Calendar\Repository\Calendar;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarEventService;
use Modules\Calendar\Service\CalendarNotificationService;
use Modules\Calendar\Service\CalendarService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * Api\EventLocationWriterInterface (#1894): the account's OWN calendar
 * rights, read at each call (AccountCalendarRights), decide which events a
 * carpool organiser may give the carpool's place to.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class EventLocationWriterTest extends TestCase
{
    private \PDO $pdo;
    private CalendarEventService $service;
    private CalendarService $calendarService;
    private CalendarNotificationService $notificationService;
    private CalendarEventRepository $events;
    private int $calendarId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($this->pdo);

        $calendarRepository = new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $eventRepository = new CalendarEventRepository($this->pdo);
        $this->events = $eventRepository;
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
     * @param array{role: Role, sections: list<int>}|null $rights
     */
    private function writer(?array $rights): EventLocationWriter
    {
        $accountRights = $this->createStub(AccountCalendarRights::class);
        $accountRights->method('of')->willReturn($rights);

        return new EventLocationWriter($this->service, $this->events, $accountRights);
    }

    private function eventIn(int $calendarId): int
    {
        return $this->service->createEvent($calendarId, 'Sortie', '2099-05-01', null, null, null, 'Local', null, null, false, Role::ADMIN)->id;
    }

    public function testOnlyTheEventsOfCalendarsTheAccountMayEditAreOffered(): void
    {
        $adminOnly = (new CalendarRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
            ->createSupplementaryCalendar('Direction', false, Calendar::VISIBILITY_ADMIN, 'tok-admin');
        $open = $this->eventIn($this->calendarId);
        $closed = $this->eventIn($adminOnly);

        $this->assertSame([$open], $this->writer(['role' => Role::CHIEF, 'sections' => []])->editableEventIds(5, [$closed, $open]));
        $this->assertSame([$open, $closed], $this->writer(['role' => Role::ADMIN, 'sections' => []])->editableEventIds(5, [$closed, $open]));
        $this->assertSame([], $this->writer(null)->editableEventIds(5, [$open]), 'an account gone edits nothing');
    }

    public function testRelocateWritesThroughTheCalendarsOwnEdit(): void
    {
        $id = $this->eventIn($this->calendarId);

        $this->writer(['role' => Role::CHIEF, 'sections' => []])
            ->relocate(5, $id, 'Les Marnières (Ohain)', new GeoPoint(50.704128, 4.452134), false);

        $event = $this->events->findById($id);
        $this->assertSame('Les Marnières (Ohain)', $event?->location);
        $this->assertSame('50.704128, 4.452134', $event?->point?->line());
        $this->assertSame(1, $event?->sequence);
    }

    public function testRelocateForAnAccountWithoutRightsIsRefused(): void
    {
        $id = $this->eventIn($this->calendarId);

        $this->expectException(\RuntimeException::class);
        $this->writer(null)->relocate(5, $id, 'Ailleurs', null, false);
    }
}
