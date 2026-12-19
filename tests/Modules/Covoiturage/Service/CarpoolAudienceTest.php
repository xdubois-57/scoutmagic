<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Service;

use Core\Security\Role;
use Modules\Calendar\Api\EventAudienceLookupInterface as Levels;
use Modules\Covoiturage\Repository\Carpool;
use Modules\Covoiturage\Repository\CarpoolEvent;
use Modules\Covoiturage\Service\CarpoolAudience;
use Modules\Covoiturage\Service\CarpoolViewer;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Covoiturage\FakeEventAudience;

/**
 * Who a carpool is for (#1893): the union of what its events' « Mes
 * évènements » give, a trip without an event open to all identified, and
 * anything the calendar cannot vouch for closed rather than opened.
 */
final class CarpoolAudienceTest extends TestCase
{
    private const LOUVETEAUX_PARENT = 'louveteaux@test.be';
    private const ECLAIREURS_PARENT = 'eclaireurs@test.be';
    private const BALADINS_PARENT = 'baladins@test.be';

    private FakeEventAudience $calendar;
    private CarpoolAudience $audience;

    protected function setUp(): void
    {
        $this->calendar = new FakeEventAudience(
            [
                701 => Levels::LEVEL_PUBLIC, // The Louveteaux party
                702 => Levels::LEVEL_PUBLIC, // The Éclaireurs party
                703 => Levels::LEVEL_CHIEF,  // The chiefs' meeting
            ],
            [
                self::LOUVETEAUX_PARENT => [701],
                self::ECLAIREURS_PARENT => [702],
            ]
        );
        $this->audience = new CarpoolAudience($this->calendar);
    }

    public function testATripWithoutAnEventIsForEverybody(): void
    {
        $this->assertSame(
            [1 => CarpoolAudience::FREE],
            $this->audience->statesFor([$this->carpool(1)], $this->viewer(self::BALADINS_PARENT))
        );
    }

    public function testACarpoolIsForTheFamiliesItsEventConcernsAndNotForAnotherSection(): void
    {
        $carpool = $this->carpool(1, 701);

        $this->assertSame([1 => CarpoolAudience::CONCERNED], $this->audience->statesFor([$carpool], $this->viewer(self::LOUVETEAUX_PARENT)));
        $this->assertSame([1 => CarpoolAudience::OUTSIDE], $this->audience->statesFor([$carpool], $this->viewer(self::BALADINS_PARENT)));
    }

    public function testSeveralEventsOfOneLevelMakeAUnion(): void
    {
        $carpool = $this->carpool(1, 701, 702);

        $this->assertSame([1 => CarpoolAudience::CONCERNED], $this->audience->statesFor([$carpool], $this->viewer(self::LOUVETEAUX_PARENT)));
        $this->assertSame([1 => CarpoolAudience::CONCERNED], $this->audience->statesFor([$carpool], $this->viewer(self::ECLAIREURS_PARENT)));
        $this->assertSame([1 => CarpoolAudience::OUTSIDE], $this->audience->statesFor([$carpool], $this->viewer(self::BALADINS_PARENT)));
    }

    /**
     * A public event beside an animateurs' one: a union would show the
     * families the animateurs' activity — nobody gets it on the events'
     * ground, not even a family the public event concerns.
     */
    public function testEventsOfDifferentLevelsCloseTheCarpool(): void
    {
        $carpool = $this->carpool(1, 701, 703);

        $this->assertSame([1 => CarpoolAudience::MIXED], $this->audience->statesFor([$carpool], $this->viewer(self::LOUVETEAUX_PARENT)));
        $this->assertSame([1 => CarpoolAudience::MIXED], $this->audience->problemsOf([$carpool]));
    }

    /** An event that vanished is never read as « no event ». */
    public function testAnEventTheCalendarNoLongerKnowsClosesTheCarpool(): void
    {
        $carpool = $this->carpool(1, 701, 799);

        $this->assertSame([1 => CarpoolAudience::UNRESOLVED], $this->audience->statesFor([$carpool], $this->viewer(self::LOUVETEAUX_PARENT)));
        $this->assertSame([1 => CarpoolAudience::UNRESOLVED], $this->audience->problemsOf([$carpool]));
    }

    public function testWithoutTheCalendarModuleACarpoolWithEventsIsClosedAndAFreeTripIsNot(): void
    {
        $audience = new CarpoolAudience(null);

        $this->assertSame(
            [1 => CarpoolAudience::UNRESOLVED, 2 => CarpoolAudience::FREE],
            $audience->statesFor([$this->carpool(1, 701), $this->carpool(2)], $this->viewer(self::LOUVETEAUX_PARENT))
        );
        $this->assertFalse($audience->isHomogeneous([701]));
    }

    public function testASoundCarpoolHasNoProblem(): void
    {
        $this->assertSame([], $this->audience->problemsOf([$this->carpool(1, 701, 702), $this->carpool(2)]));
    }

    /**
     * One page, a fixed number of questions to the calendar — never one per
     * carpool: two, and a third when an event lets the reader in.
     */
    public function testAWholeListCostsAFixedNumberOfCallsToTheCalendar(): void
    {
        $carpools = [];
        for ($id = 1; $id <= 30; $id++) {
            $carpools[] = $this->carpool($id, 701);
        }

        $this->audience->statesFor($carpools, $this->viewer(self::BALADINS_PARENT));
        $this->assertSame(2, $this->calendar->calls);

        $this->calendar->calls = 0;
        $this->audience->statesFor($carpools, $this->viewer(self::LOUVETEAUX_PARENT));
        $this->assertSame(3, $this->calendar->calls);
    }

    /**
     * Two chiefs' events, and one of their calendars made public between the
     * calendar's two answers: the concern sees it public, the levels saw it
     * restricted. Neither calendar lets the family in — before, both events
     * are the chiefs'; after, the carpool is mixed — so the combination
     * must not either.
     */
    public function testACalendarChangedBetweenTheTwoAnswersLetsNobodyIn(): void
    {
        $this->calendar->setLevel(701, Levels::LEVEL_CHIEF);
        $this->calendar->afterConcerning = static function (FakeEventAudience $calendar): void {
            $calendar->setLevel(701, Levels::LEVEL_PUBLIC);
        };

        $this->assertSame(
            [1 => CarpoolAudience::UNRESOLVED],
            $this->audience->statesFor([$this->carpool(1, 701, 703)], $this->viewer(self::LOUVETEAUX_PARENT))
        );
    }

    public function testOnlyEventsOfOneLevelMayShareACarpool(): void
    {
        $this->assertTrue($this->audience->isHomogeneous([701, 702]));
        $this->assertFalse($this->audience->isHomogeneous([701, 703]));
        $this->assertFalse($this->audience->isHomogeneous([701, 799]));
        $this->assertTrue($this->audience->isHomogeneous([]));

        // Told apart for the organiser: a level that differs, or one the
        // calendar cannot give (#1903 review).
        $this->assertSame(CarpoolAudience::MIXED, $this->audience->selectionProblem([701, 703]));
        $this->assertSame(CarpoolAudience::UNRESOLVED, $this->audience->selectionProblem([799]));
        $this->assertSame(CarpoolAudience::UNRESOLVED, $this->audience->selectionProblem([701, 799]));
        $this->assertNull($this->audience->selectionProblem([701, 702]));
    }

    /**
     * Opening a carpool: its audience, then whoever manages it, then whoever
     * already takes part in it — the maintainer's decision on #1893 keeps a
     * family on the trip it is on.
     */
    public function testWhoMayOpenACarpool(): void
    {
        $carpool = $this->carpool(1, 701, 703);
        $parent = $this->viewer(self::BALADINS_PARENT);

        $this->assertTrue($parent->mayConsult($this->carpool(2), CarpoolAudience::FREE, false));
        $this->assertTrue($parent->mayConsult($carpool, CarpoolAudience::CONCERNED, false));
        $this->assertFalse($parent->mayConsult($carpool, CarpoolAudience::OUTSIDE, false));
        $this->assertFalse($parent->mayConsult($carpool, CarpoolAudience::MIXED, false));
        $this->assertFalse($parent->mayConsult($carpool, CarpoolAudience::UNRESOLVED, false));
        $this->assertTrue($parent->mayConsult($carpool, CarpoolAudience::UNRESOLVED, true), 'a family already on the trip keeps it');

        $staffdu = new CarpoolViewer(9, 'staffdu@test.be', Role::ADMIN, 1);
        $this->assertTrue($staffdu->mayConsult($carpool, CarpoolAudience::MIXED, false));

        $staffOfTheSection = new CarpoolViewer(8, 'chef@test.be', Role::CHIEF, 1, [20]);
        $this->assertTrue($staffOfTheSection->mayConsult($carpool, CarpoolAudience::OUTSIDE, false));
        $staffElsewhere = new CarpoolViewer(7, 'autre@test.be', Role::CHIEF, 1, [30]);
        $this->assertFalse($staffElsewhere->mayConsult($carpool, CarpoolAudience::OUTSIDE, false));

        $creator = new CarpoolViewer(6, 'createur@test.be', Role::CHIEF, 1);
        $this->assertTrue($creator->mayConsult($this->carpoolWith(3, [701], createdBy: 6), CarpoolAudience::OUTSIDE, false));
        // A family is never a manager, even of its own section's carpool.
        $familyOfTheCreatorsSection = new CarpoolViewer(5, 'famille@test.be', Role::IDENTIFIED, 1, [20]);
        $this->assertFalse($familyOfTheCreatorsSection->mayConsult(
            $this->carpoolWith(4, [702], sectionId: 20),
            CarpoolAudience::OUTSIDE,
            false
        ));
    }

    private function carpool(int $id, int ...$eventIds): Carpool
    {
        return $this->carpoolWith($id, $eventIds);
    }

    /**
     * @param list<int> $eventIds
     */
    private function carpoolWith(int $id, array $eventIds, ?int $createdBy = null, ?int $sectionId = null): Carpool
    {
        $events = array_map(
            static fn(int $eventId): CarpoolEvent => new CarpoolEvent($eventId, 'Évènement ' . $eventId, 20, 'Louveteaux'),
            $eventIds
        );

        return new Carpool($id, 'Plaine de Basse-Wavre', null, false, '2026-03-14', null, $sectionId, $createdBy, $events);
    }

    private function viewer(string $email): CarpoolViewer
    {
        return new CarpoolViewer(1, $email, Role::IDENTIFIED, 1);
    }
}
