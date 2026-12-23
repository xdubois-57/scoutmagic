<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Service;

use Core\Geo\GeoPoint;
use Core\Security\Role;
use Modules\Calendar\Api\EventSummary;
use Modules\Covoiturage\Repository\CarpoolRepository;
use Modules\Covoiturage\Repository\OfferRepository;
use Modules\Covoiturage\Service\CarpoolException;
use Modules\Covoiturage\Service\CarpoolService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Covoiturage\CovoiturageTestHelper as H;
use Tests\Modules\Covoiturage\FakeCalendar;
use Tests\Modules\Covoiturage\FakeEventAudience;
use Tests\Modules\Covoiturage\FakeEventLocationWriter;

/**
 * The carpool's place and its events' (#1894): an event's point is taken
 * rather than looked up again, and the events are updated only when the
 * organiser asks, only where they differ, only with the organiser's own
 * calendar rights — all of it, or nothing, carpool included.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class CarpoolEventPlaceTest extends TestCase
{
    private const OHAIN = 'Les Marnières (Ohain)';

    private \PDO $pdo;
    private CarpoolRepository $carpools;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        H::createTables($this->pdo);
        $this->carpools = new CarpoolRepository($this->pdo);
    }

    /**
     * @param list<EventSummary> $events
     */
    private function service(array $events, ?FakeEventLocationWriter $writer): CarpoolService
    {
        return new CarpoolService(
            $this->carpools,
            new OfferRepository($this->pdo, H::encryption()),
            H::sections($this->pdo),
            H::members($this->pdo),
            new FakeCalendar($events),
            FakeEventAudience::openAudience(),
            $writer
        );
    }

    private static function event(int $id, ?string $location, ?GeoPoint $point = null, bool $manual = false): EventSummary
    {
        return new EventSummary($id, 'Sortie ' . $id, 'Louveteaux', H::day(20), H::day(20), null, $location, 20,
            'Louveteaux', point: $point, pointIsManual: $manual);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function input(array $overrides = []): array
    {
        return array_merge([
            'event_ids' => ['1'],
            'address' => self::OHAIN,
            'outbound_date' => H::day(20),
            'return_date' => '',
        ], $overrides);
    }

    private function countCarpools(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM carpools');
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    public function testACarpoolTakesThePointItsEventAlreadyHas(): void
    {
        $service = $this->service([self::event(1, self::OHAIN, new GeoPoint(50.704128, 4.452134))], null);

        $carpool = $this->carpools->findById($service->create(self::input(['address' => '']), H::viewer(1, Role::CHIEF)));

        $this->assertSame(self::OHAIN, $carpool?->address);
        $this->assertSame('50.704128, 4.452134', $carpool?->point?->line());
        $this->assertFalse($carpool?->pointIsManual);
        $this->assertSame(0, $this->carpools->countPendingGeocoding(), 'found already: nothing to look up');
    }

    /** Two non-Latin places are two places, not one empty key (#1894). */
    public function testTheEventsLocationsKeepTwoNonLatinPlacesApart(): void
    {
        $service = $this->service([self::event(1, 'Αθήνα'), self::event(2, 'Σπάρτη'), self::event(3, 'ΑΘΗΝΑ')], null);

        $this->assertSame(['Αθήνα', 'Σπάρτη'], $service->eventLocations([1, 2, 3], H::viewer(1, Role::CHIEF)));
    }

    public function testAHumansEventPointStaysAHumans(): void
    {
        $service = $this->service([self::event(1, self::OHAIN, new GeoPoint(50.704128, 4.452134), true)], null);

        $carpool = $this->carpools->findById($service->create(self::input(), H::viewer(1, Role::CHIEF)));

        $this->assertTrue($carpool?->pointIsManual);
    }

    /** After « Réinitialiser » the carpool takes the event's point, not its lock. */
    public function testAResetTakesTheEventsPointWithoutItsLock(): void
    {
        $service = $this->service([self::event(1, self::OHAIN, new GeoPoint(50.704128, 4.452134), true)], null);
        $id = $service->create(self::input(['latitude' => '50.8', 'longitude' => '4.5', 'point_manual' => '1']), H::viewer(1, Role::CHIEF));
        $carpool = $this->carpools->findById($id);
        \assert($carpool !== null && $carpool->pointIsManual);

        $service->update(
            $carpool,
            self::input(['latitude' => '', 'longitude' => '', 'point_reset' => '1'])
                + ['version' => $carpool->formVersion()],
            H::viewer(1, Role::CHIEF)
        );

        $after = $this->carpools->findById($id);
        $this->assertFalse($after?->pointIsManual);
        $this->assertSame('50.704128, 4.452134', $after?->point?->line());
    }

    public function testAPointPlacedOnTheCarpoolWinsOverTheEvents(): void
    {
        $service = $this->service([self::event(1, self::OHAIN, new GeoPoint(50.704128, 4.452134))], null);

        $id = $service->create(
            self::input(['latitude' => '50.71', 'longitude' => '4.46', 'point_manual' => '1']),
            H::viewer(1, Role::CHIEF)
        );

        $this->assertSame('50.710000, 4.460000', $this->carpools->findById($id)?->point?->line());
    }

    public function testAnEventOfAnotherTextLendsNoPoint(): void
    {
        $service = $this->service([self::event(1, 'Local', new GeoPoint(50.0, 4.0))], null);

        $id = $service->create(self::input(), H::viewer(1, Role::CHIEF));

        $this->assertNull($this->carpools->findById($id)?->point);
        $this->assertSame(1, $this->carpools->countPendingGeocoding());
    }

    public function testUncheckedTheEventsAreLeftAlone(): void
    {
        $writer = new FakeEventLocationWriter();
        $service = $this->service([self::event(1, 'Local')], $writer);

        $service->create(self::input(), H::viewer(1, Role::CHIEF));

        $this->assertSame([], $writer->relocated);
        $this->assertSame(1, $this->countCarpools());
    }

    public function testCheckedOnlyTheEventsThatDifferAreUpdatedWithTheTextAndThePoint(): void
    {
        $writer = new FakeEventLocationWriter();
        $service = $this->service([
            self::event(1, 'Local'),
            self::event(2, self::OHAIN, new GeoPoint(50.704200, 4.452134)),
            self::event(3, self::OHAIN),
        ], $writer);

        $service->create(self::input([
            'event_ids' => ['1', '2', '3'],
            'confirm_locations' => '1',
            'latitude' => '50.704128',
            'longitude' => '4.452134',
            'point_manual' => '1',
            'sync_event_locations' => '1',
            'sync_event_ids' => '3,1',
        ]), H::viewer(7, Role::CHIEF));

        // Event 2 is the same text, its point 8 m away: left alone.
        $this->assertSame([
            ['account' => 7, 'event' => 1, 'location' => self::OHAIN, 'point' => '50.704128, 4.452134', 'manual' => true],
            ['account' => 7, 'event' => 3, 'location' => self::OHAIN, 'point' => '50.704128, 4.452134', 'manual' => true],
        ], $writer->relocated);
    }

    /** The maintainer's decision: the text is copied, the events' point removed. */
    public function testACarpoolWithoutAPointRemovesTheEventsPoint(): void
    {
        $writer = new FakeEventLocationWriter();
        $service = $this->service([self::event(1, 'Local', new GeoPoint(50.0, 4.0))], $writer);

        $service->create(self::input(['sync_event_locations' => '1', 'sync_event_ids' => '1']), H::viewer(1, Role::CHIEF));

        $this->assertCount(1, $writer->relocated);
        $this->assertNull($writer->relocated[0]['point']);
        $this->assertSame(self::OHAIN, $writer->relocated[0]['location']);
    }

    public function testOneEventTheOrganiserMayNotEditRefusesTheWholeSave(): void
    {
        $writer = new FakeEventLocationWriter([1]);
        $service = $this->service([self::event(1, 'Local'), self::event(2, 'Local')], $writer);

        try {
            $service->create(self::input(['event_ids' => ['1', '2'], 'sync_event_locations' => '1']), H::viewer(1, Role::CHIEF));
            $this->fail('A carpool was saved with an event its organiser may not edit.');
        } catch (CarpoolException $e) {
            $this->assertStringContainsString('« Sortie 2 »', $e->getMessage());
            $this->assertStringContainsString('Décochez', $e->getMessage());
        }

        $this->assertSame([], $writer->relocated);
        $this->assertSame(0, $this->countCarpools(), 'nothing saved: the carpool goes with its events');
    }

    public function testACalendarThatRefusesTheWriteLeavesNothingSaved(): void
    {
        $technical = new \RuntimeException('SQLSTATE[HY000]: General error');
        $writer = new FakeEventLocationWriter(null, $technical);
        $service = $this->service([self::event(1, 'Local')], $writer);

        try {
            $service->create(self::input(['sync_event_locations' => '1', 'sync_event_ids' => '1']), H::viewer(1, Role::CHIEF));
            $this->fail('The refusal was swallowed.');
        } catch (CarpoolException $e) {
            $this->assertStringContainsString('Rien n\'a été enregistré', $e->getMessage());
            // A sentence of our own: the calendar's message stays in $previous.
            $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
            $this->assertSame($technical, $e->getPrevious());
        }

        $this->assertSame(0, $this->countCarpools());
    }

    public function testAnEditThatFailsToSyncKeepsTheCarpoolAsItWas(): void
    {
        $id = $this->service([self::event(1, 'Local')], null)->create(self::input(), H::viewer(1, Role::CHIEF));
        $carpool = $this->carpools->findById($id);
        \assert($carpool !== null);

        $writer = new FakeEventLocationWriter(null, new \RuntimeException('Calendrier introuvable.'));
        try {
            $this->service([self::event(1, 'Local')], $writer)->update(
                $carpool,
                self::input(['address' => 'Gîte de Han', 'sync_event_locations' => '1', 'sync_event_ids' => '1'])
                    + ['version' => $carpool->formVersion()],
                H::viewer(1, Role::CHIEF)
            );
            $this->fail('The refusal was swallowed.');
        } catch (CarpoolException) {
        }

        $this->assertSame(self::OHAIN, $this->carpools->findById($id)?->address);
    }

    public function testWithoutTheCalendarNoSyncIsPossible(): void
    {
        $service = $this->service([self::event(1, 'Local')], null);

        $this->expectException(CarpoolException::class);
        $service->create(self::input(['sync_event_locations' => '1']), H::viewer(1, Role::CHIEF));
    }

    public function testAFreeTripIsUnaffected(): void
    {
        $writer = new FakeEventLocationWriter();
        $service = $this->service([], $writer);

        $id = $service->create(self::input(['event_ids' => [], 'sync_event_locations' => '1']), H::viewer(1, Role::CHIEF));

        $this->assertSame(self::OHAIN, $this->carpools->findById($id)?->address);
        $this->assertSame([], $writer->relocated);
    }

    public function testTheFormStateNamesTheDivergingEventsAndTheBlockedOnes(): void
    {
        $writer = new FakeEventLocationWriter([1]);
        $service = $this->service([
            self::event(1, 'Local'),
            self::event(2, null),
            self::event(3, self::OHAIN, new GeoPoint(50.7, 4.45), true),
        ], $writer);

        $state = $service->locationState([1, 2, 3], self::OHAIN, null, H::viewer(1, Role::CHIEF));

        $this->assertSame(['Local', self::OHAIN], $state['locations']);
        $this->assertSame([1, 2], array_column($state['diverging'], 'id'));
        $this->assertSame(['Sortie 2'], $state['blocked']);
        $this->assertSame([['location' => self::OHAIN, 'latitude' => 50.7, 'longitude' => 4.45, 'manual' => true]], $state['points']);
    }

    /**
     * The warning compares with the point the save will adopt: an event of
     * the same text whose point is far from another event's is named before
     * the save, not only rewritten by it.
     */
    public function testTheFormStateComparesWithThePointTheSaveWillAdopt(): void
    {
        $service = $this->service([
            self::event(1, self::OHAIN, new GeoPoint(50.7, 4.45)),
            self::event(2, self::OHAIN, new GeoPoint(50.8, 4.45)),
        ], new FakeEventLocationWriter([1, 2]));

        $state = $service->locationState([1, 2], self::OHAIN, null, H::viewer(1, Role::CHIEF));

        $this->assertSame([2], array_column($state['diverging'], 'id'));
    }

    /**
     * The sentence « celui de ces évènements sera retiré » holds only when the
     * save keeps no point: one adopted from an event of the same text counts.
     */
    public function testTheFormStateCountsThePointTheSaveWillAdopt(): void
    {
        $service = $this->service([
            self::event(1, self::OHAIN, new GeoPoint(50.7, 4.45), true),
            self::event(2, 'Local'),
        ], new FakeEventLocationWriter([1, 2]));

        $adopted = $service->locationState([1, 2], self::OHAIN, null, H::viewer(1, Role::CHIEF));
        $none = $service->locationState([1, 2], 'Ailleurs', null, H::viewer(1, Role::CHIEF));

        $this->assertTrue($adopted['has_point']);
        $this->assertFalse($none['has_point']);
    }

    /**
     * The box confirms the events the organiser was shown: an event whose
     * place changed since the form was drawn is not rewritten unseen.
     */
    public function testTheSaveRefusesAListOtherThanTheOneShown(): void
    {
        $writer = new FakeEventLocationWriter();
        $service = $this->service([self::event(1, 'Local'), self::event(2, 'Gîte de Han')], $writer);

        try {
            $service->create(self::input([
                'event_ids' => ['1', '2'],
                'confirm_locations' => '1',
                'sync_event_locations' => '1',
                'sync_event_ids' => '1',
            ]), H::viewer(1, Role::CHIEF));
            $this->fail('An event the organiser was not shown was rewritten.');
        } catch (CarpoolException $e) {
            $this->assertStringContainsString('cochez de nouveau', $e->getMessage());
        }

        $this->assertSame([], $writer->relocated);
        $this->assertSame(0, $this->countCarpools());
    }
}
