<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Geo\PointSubmission;
use Core\Member\SectionService;
use Core\Security\Role;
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
 * An event's point (#1894): the dialog's six picker fields, under the same
 * rules as the carpool's (Core\Geo\PointSubmission), and the location's
 * own rule — another text is another place.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class CalendarEventPointTest extends TestCase
{
    private const PLACE = 'Rue des Grottes 12, Han-sur-Lesse';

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

    private static function day(int $inDays = 10): string
    {
        return (new \DateTimeImmutable($inDays . ' days'))->format('Y-m-d');
    }

    private static function today(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d');
    }

    /**
     * @param array<string, string> $fields
     */
    private function create(array $fields, ?string $location = self::PLACE): int
    {
        return $this->service->createEvent(
            $this->calendarId,
            'Sortie',
            self::day(),
            null,
            null,
            null,
            $location,
            null,
            null,
            false,
            Role::ADMIN,
            [],
            PointSubmission::fromInput($fields, (string) $location)
        )->id;
    }

    /**
     * @param array<string, string>|null $fields null: a save that carries no point at all
     */
    private function update(int $id, ?string $location, ?array $fields): void
    {
        $this->service->updateEvent(
            $id,
            $this->calendarId,
            'Sortie',
            self::day(),
            null,
            null,
            null,
            $location,
            null,
            false,
            null,
            Role::ADMIN,
            [],
            $fields === null ? null : PointSubmission::fromInput($fields, (string) $location)
        );
    }

    /** @return array<string, string> */
    private static function automatic(string $lat, string $lng, string $for = self::PLACE): array
    {
        return ['latitude' => $lat, 'longitude' => $lng, 'point_automatic' => '1', 'point_address' => $for];
    }

    /** @return array<string, string> */
    private static function manual(string $lat, string $lng): array
    {
        return ['latitude' => $lat, 'longitude' => $lng, 'point_manual' => '1'];
    }

    public function testAPointPlacedOnTheMapIsAHumansAndLeavesTheQueue(): void
    {
        $id = $this->create(self::manual('50.12', '5.19'));

        $event = $this->events->findById($id);
        $this->assertSame('50.120000, 5.190000', $event?->point?->line());
        $this->assertTrue($event?->pointIsManual);
        $this->assertSame(0, $this->events->countPendingGeocoding(self::today()));
    }

    public function testThePointTheLookupFoundIsAutomaticAndStamped(): void
    {
        $id = $this->create(self::automatic('50.12', '5.19'));

        $event = $this->events->findById($id);
        $this->assertSame('50.120000, 5.190000', $event?->point?->line());
        $this->assertFalse($event?->pointIsManual);
        $this->assertSame(0, $this->events->countPendingGeocoding(self::today()));
    }

    public function testWithoutAPointTheLocationWaitsForTheTask(): void
    {
        $id = $this->create([]);

        $this->assertNull($this->events->findById($id)?->point);
        $this->assertSame($id, $this->events->findNextToGeocode(self::today())?->id);
    }

    public function testAPinFoundForAnotherTextIsNotThisLocationsPoint(): void
    {
        $id = $this->create(self::automatic('50.12', '5.19', 'Domaine de Mozet'));

        $this->assertNull($this->events->findById($id)?->point);
        $this->assertSame(1, $this->events->countPendingGeocoding(self::today()));
    }

    public function testAnotherLocationForgetsTheAutomaticPointAndQueuesTheEventAgain(): void
    {
        $id = $this->create(self::automatic('50.12', '5.19'));

        $this->update($id, 'Domaine de Mozet', null);

        $this->assertNull($this->events->findById($id)?->point);
        $this->assertSame($id, $this->events->findNextToGeocode(self::today())?->id);
    }

    public function testAnotherLocationKeepsAPointPlacedByHand(): void
    {
        $id = $this->create(self::manual('50.12', '5.19'));

        $this->update($id, 'Domaine de Mozet', null);

        $this->assertSame('50.120000, 5.190000', $this->events->findById($id)?->point?->line());
        $this->assertTrue($this->events->findById($id)?->pointIsManual);
    }

    public function testTheSameTextSpelledDifferentlyIsTheSamePlace(): void
    {
        $id = $this->create(self::automatic('50.12', '5.19'));

        $this->update($id, '  rue des grottes 12,  HAN-SUR-LESSE ', null);

        $this->assertSame('50.120000, 5.190000', $this->events->findById($id)?->point?->line());
    }

    public function testASaveWithoutPointFieldsLeavesThePointAlone(): void
    {
        $id = $this->create(self::manual('50.12', '5.19'));

        $this->update($id, self::PLACE, []);

        $this->assertSame('50.120000, 5.190000', $this->events->findById($id)?->point?->line());
    }

    public function testResetGivesThePointBackToTheLocation(): void
    {
        $id = $this->create(self::manual('50.12', '5.19'));

        $this->update($id, self::PLACE, ['latitude' => '', 'longitude' => '', 'point_reset' => '1']);

        $event = $this->events->findById($id);
        $this->assertNull($event?->point);
        $this->assertFalse($event?->pointIsManual);
        $this->assertSame($id, $this->events->findNextToGeocode(self::today())?->id);
    }

    /**
     * A point moved on its own is not news for the families (the
     * notification compares the fields they read), but subscribed agendas
     * must take it: the ICS SEQUENCE goes up.
     */
    public function testMovingOnlyThePointNotifiesNobodyButBumpsTheSequence(): void
    {
        $id = $this->create(self::manual('50.12', '5.19'));
        $before = $this->events->findById($id);
        \assert($before !== null);

        $this->update($id, self::PLACE, self::manual('50.2', '5.3'));

        $after = $this->events->findById($id);
        \assert($after !== null);
        $this->assertSame('50.200000, 5.300000', $after->point?->line());
        $this->assertGreaterThan($before->sequence, $after->sequence);
        $this->assertFalse($this->notificationService->isVisibleChange($before, $after));
    }

    public function testTheGeocodingQueueIgnoresAHumansEmptyLock(): void
    {
        // Defensive: a row locked without a point (the old « Retirer »)
        // is never handed to the task.
        $id = $this->create([]);
        $this->events->points()->setManual($id, null, new \DateTimeImmutable());

        $this->assertSame(0, $this->events->countPendingGeocoding(self::today()));
        $this->assertNull($this->events->findById($id)?->point);
    }

    /**
     * Api\EventLocationWriterInterface's write (#1894): the text and the
     * point, every other field as it was, the ICS SEQUENCE bumped.
     */
    public function testRelocatingChangesTheTextAndThePointAndNothingElse(): void
    {
        $id = $this->service->createEvent(
            // Seconds, as an imported event carries them: kept as they are.
            $this->calendarId, 'Grand jeu', self::day(), self::day(11), '14:00:30', '17:30:00', 'Local', 'Prévoir un pique-nique',
            null, true, Role::ADMIN
        )->id;
        $before = $this->events->findById($id);
        \assert($before !== null);

        $after = $this->service->relocateEvent(
            $id, 'Les Marnières (Ohain)', new \Core\Geo\GeoPoint(50.704128, 4.452134), true, 9, Role::ADMIN, []
        );

        $this->assertSame('Les Marnières (Ohain)', $after->location);
        $this->assertSame('50.704128, 4.452134', $after->point?->line());
        $this->assertTrue($after->pointIsManual);
        $this->assertGreaterThan($before->sequence, $after->sequence);
        foreach (['calendarId', 'title', 'startDate', 'endDate', 'startTime', 'endTime', 'description', 'autoCreateRetro'] as $field) {
            $this->assertSame($before->{$field}, $after->{$field}, $field);
        }
    }

    public function testRelocatingWithAFoundPointLiftsAHumansLock(): void
    {
        $id = $this->create(self::manual('50.12', '5.19'));

        $after = $this->service->relocateEvent($id, 'Domaine de Mozet', new \Core\Geo\GeoPoint(50.4, 4.9), false, null, Role::ADMIN, []);

        $this->assertSame('50.400000, 4.900000', $after->point?->line());
        $this->assertFalse($after->pointIsManual);
        $this->assertSame(0, $this->events->countPendingGeocoding(self::today()));
    }

    /** « Retirer le point »: a carpool without one removes the event's, a human's included. */
    public function testRelocatingWithoutAPointRemovesItAndQueuesTheText(): void
    {
        $id = $this->create(self::manual('50.12', '5.19'));

        $after = $this->service->relocateEvent($id, 'Domaine de Mozet', null, false, null, Role::ADMIN, []);

        $this->assertNull($after->point);
        $this->assertFalse($after->pointIsManual);
        $this->assertSame($id, $this->events->findNextToGeocode(self::today())?->id);
    }

    public function testRelocatingIsRefusedWhereTheCalendarIsNotTheEditors(): void
    {
        $adminOnly = (new CalendarRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
            ->createSupplementaryCalendar('Direction', false, Calendar::VISIBILITY_ADMIN, 'tok-admin');
        $id = $this->service->createEvent($adminOnly, 'Conseil', self::day(), null, null, null, 'Local', null, null, false, Role::ADMIN)->id;

        try {
            $this->service->relocateEvent($id, 'Ailleurs', null, false, null, Role::CHIEF, []);
            $this->fail('A chief relocated an event of a calendar they may not edit.');
        } catch (\Modules\Calendar\Service\CalendarException) {
        }

        $this->assertSame('Local', $this->events->findById($id)?->location);
    }

    public function testATooLongTextIsRefusedAsInTheDialog(): void
    {
        $id = $this->create([]);

        $this->expectException(\Modules\Calendar\Service\CalendarException::class);
        $this->service->relocateEvent($id, str_repeat('x', 300), null, false, null, Role::ADMIN, []);
    }

    /** fold() reads both as empty: the place key tells them apart. */
    public function testAnotherNonLatinLocationForgetsTheAutomaticPoint(): void
    {
        $id = $this->create(self::automatic('37.98', '23.72', 'Αθήνα'), 'Αθήνα');
        $this->assertNotNull($this->events->findById($id)?->point);

        $this->update($id, 'Σπάρτη', null);

        $this->assertNull($this->events->findById($id)?->point);
    }
}
