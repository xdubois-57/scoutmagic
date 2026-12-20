<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Service;

use Core\Geo\GeoPoint;
use Modules\Calendar\Api\EventSummary;
use Modules\Covoiturage\Service\CarpoolLocationCheck;
use PHPUnit\Framework\TestCase;

/**
 * When a carpool's place is not its events' (#1894): the rule the
 * warning, the box and the save share.
 */
final class CarpoolLocationCheckTest extends TestCase
{
    private const OHAIN = 'Les Marnières (Ohain)';

    private static function event(int $id, ?string $location, ?GeoPoint $point = null, bool $manual = false): EventSummary
    {
        return new EventSummary($id, 'Évènement ' . $id, 'Louveteaux', '2026-07-01', '2026-07-01', null, $location,
            point: $point, pointIsManual: $manual);
    }

    /**
     * @param list<EventSummary> $events
     * @return list<int>
     */
    private static function ids(string $address, ?GeoPoint $point, array $events): array
    {
        return array_map(
            static fn(EventSummary $e): int => $e->id,
            CarpoolLocationCheck::diverging($address, $point, $events)
        );
    }

    public function testASingleEventWithAnotherPlaceDiverges(): void
    {
        $this->assertSame([1], self::ids(self::OHAIN, null, [self::event(1, 'Local')]));
    }

    public function testSeveralEventsSharingAnotherPlaceAllDiverge(): void
    {
        $this->assertSame([1, 2], self::ids(self::OHAIN, null, [self::event(1, 'Local'), self::event(2, 'Local')]));
    }

    public function testAnEventWithoutALocationDiverges(): void
    {
        $this->assertSame([2], self::ids(self::OHAIN, null, [self::event(1, self::OHAIN), self::event(2, null)]));
    }

    public function testFormattingAloneIsNoDivergence(): void
    {
        $this->assertSame([], self::ids(self::OHAIN, null, [self::event(1, '  les marnieres  (OHAIN) ')]));
    }

    public function testWithoutAPointOnTheCarpoolOnlyTheTextCounts(): void
    {
        $this->assertSame([], self::ids(self::OHAIN, null, [self::event(1, self::OHAIN, new GeoPoint(10.0, 10.0))]));
    }

    public function testPointsCloserThanTheToleranceAreTheSamePlace(): void
    {
        $carpool = new GeoPoint(50.704128, 4.452134);
        // About 80 m north, and about 120 m north.
        $near = self::event(1, self::OHAIN, new GeoPoint(50.704848, 4.452134));
        $far = self::event(2, self::OHAIN, new GeoPoint(50.705208, 4.452134));

        $this->assertSame([2], self::ids(self::OHAIN, $carpool, [$near, $far]));
    }

    public function testAnEventWithoutAPointDivergesFromACarpoolThatHasOne(): void
    {
        $this->assertSame([1], self::ids(self::OHAIN, new GeoPoint(50.7, 4.45), [self::event(1, self::OHAIN)]));
    }

    public function testNoAddressYetIsNothingToCompare(): void
    {
        $this->assertSame([], self::ids('  ', null, [self::event(1, 'Local')]));
    }

    public function testTheEventPointTakenIsTheOneOfTheSameText(): void
    {
        $events = [
            self::event(1, 'Local', new GeoPoint(50.0, 4.0)),
            self::event(2, ' les marnières (ohain)', new GeoPoint(50.704128, 4.452134), true),
        ];

        $taken = CarpoolLocationCheck::eventPointFor(self::OHAIN, $events);

        $this->assertSame('50.704128, 4.452134', $taken['point']->line() ?? null);
        $this->assertTrue($taken['manual'] ?? false);
        $this->assertNull(CarpoolLocationCheck::eventPointFor('Ailleurs', $events));
    }

    /** A non-Latin address is a place like any other, not an empty one. */
    public function testANonLatinAddressStillComparesAndLendsItsPoint(): void
    {
        $point = new GeoPoint(37.98, 23.72);
        $events = [self::event(1, 'Αθήνα', $point), self::event(2, 'Σπάρτη')];

        $this->assertSame([2], self::ids('Αθήνα', null, $events));
        $this->assertSame($point, CarpoolLocationCheck::eventPointFor('ΑΘΉΝΑ', $events)['point'] ?? null);
    }
}
