<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Rental\Availability\AvailabilityCalculator;
use Modules\Rental\Booking\ModificationTerms;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalConstraintsRepository;
use Modules\Rental\Repository\RentalDocumentRepository;
use Modules\Rental\Repository\RentalModificationRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalModificationService;
use Modules\Rental\Service\RentalOccupancyGuard;
use Modules\Rental\Service\RentalPricingService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * How far into the past a manager may move a stay, and the trace a move
 * there leaves outside the booking (#1533).
 *
 * A stay typed in after the fact is a real use — a booking taken by phone —
 * so the bound is not today: it is the first day of the scout year before
 * this one. And whatever moves a stay to a departure already past writes a
 * line in the site journal, which the retention purge does not touch.
 */
#[Group('database')]
final class RentalModificationDateBoundTest extends TestCase
{
    /** In the scout year 2026-2027: the previous one starts on 2025-09-01. */
    private const NOW = '2026-12-14 10:00:00';

    private \PDO $pdo;
    private RentalAsset $asset;
    private RentalBookingRepository $bookings;
    private RentalModificationService $service;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $assets = new RentalAssetRepository($this->pdo, $encryption);
        $this->bookings = new RentalBookingRepository($this->pdo, $encryption);
        $assetId = $assets->create('Local', 'Local Saint-Georges', 'local', 60, 1, null, null, null, true);
        $this->asset = $assets->findById($assetId) ?? self::fail('no asset');

        $pricing = new RentalPricingService(
            new RentalPricingRepository($this->pdo),
            new RentalPricingEngine(),
            $journal
        );
        $availability = new RentalAvailabilityService(
            new AvailabilityCalculator(),
            new RentalConstraintsRepository($this->pdo)
        );
        $this->service = new RentalModificationService(
            $this->bookings,
            new RentalModificationRepository($this->pdo),
            new RentalDocumentRepository($this->pdo),
            new RentalOccupancyGuard($this->bookings, $availability, $pricing),
            $availability,
            $pricing,
            RentalTestHelper::bookingAudit($this->pdo, $encryption),
            $journal
        );
    }

    public function testAStayMovedBeforeThePreviousScoutYearIsRefused(): void
    {
        $booking = $this->booking('2027-07-01', '2027-07-04');

        try {
            $this->service->applyDirectly(
                $booking,
                $this->asset,
                $this->terms('2010-01-01', '2010-01-02'),
                7,
                $this->now()
            );
            $this->fail('a stay moved to 2010 was accepted');
        } catch (RentalException $e) {
            $this->assertStringContainsString('01/09/2025', $e->getMessage());
        }

        $this->assertSame('2027-07-04', $this->reload($booking)->departureDate);
    }

    public function testTheSameBoundHoldsForAReplacementContractProject(): void
    {
        $booking = $this->booking('2027-07-01', '2027-07-04');

        $this->expectException(RentalException::class);
        $this->service->saveProject(
            $booking,
            $this->asset,
            null,
            $this->terms('2025-08-30', '2025-08-31'),
            7,
            $this->now()
        );
    }

    public function testAStayEnteredAfterTheFactWithinTheBoundIsAccepted(): void
    {
        $booking = $this->booking('2027-07-01', '2027-07-04');

        // Departing on the first day of the previous scout year: the bound itself.
        $this->service->applyDirectly(
            $booking,
            $this->asset,
            $this->terms('2025-08-31', '2025-09-01'),
            7,
            $this->now()
        );

        $this->assertSame('2025-09-01', $this->reload($booking)->departureDate);
    }

    public function testAnOlderStayWhoseDatesDoNotMoveStillTakesAChangeOfGroup(): void
    {
        $booking = $this->booking('2024-07-01', '2024-07-04');

        $this->service->applyDirectly(
            $booking,
            $this->asset,
            $this->terms('2024-07-01', '2024-07-04', 30),
            7,
            $this->now()
        );

        $this->assertSame(30, $this->reload($booking)->estimatedPersons);
        $this->assertSame([], $this->journalLines());
    }

    public function testAMoveIntoThePastLeavesASecurityLineInTheSiteJournal(): void
    {
        $booking = $this->booking('2027-07-01', '2027-07-04');

        $this->service->applyDirectly(
            $booking,
            $this->asset,
            $this->terms('2026-11-01', '2026-11-03'),
            7,
            $this->now()
        );

        $lines = $this->journalLines();
        $this->assertCount(1, $lines);
        $this->assertSame('security', $lines[0]['level']);
        $context = json_decode((string) $lines[0]['context'], true);
        $this->assertSame([
            'booking_id' => $booking->id,
            'reference' => 'LOC-A2B3C4',
            'from_arrival' => '2027-07-01',
            'from_departure' => '2027-07-04',
            'to_arrival' => '2026-11-01',
            'to_departure' => '2026-11-03',
            'member_id' => 7,
        ], $context);
        $this->assertStringNotContainsString('Jeanne', (string) $lines[0]['context'] . $lines[0]['description']);
    }

    public function testAMoveThatStaysInTheFutureLeavesNoSuchLine(): void
    {
        $booking = $this->booking('2027-07-01', '2027-07-04');

        $this->service->applyDirectly(
            $booking,
            $this->asset,
            $this->terms('2027-08-01', '2027-08-04'),
            7,
            $this->now()
        );

        $this->assertSame([], $this->journalLines());
    }

    /** Issue #2151: a modification prices the quantity it asks for, per item and day. */
    #[\PHPUnit\Framework\Attributes\TestWith([1, 16000, '1 pièce × 4 jours'])]
    #[\PHPUnit\Framework\Attributes\TestWith([3, 48000, '3 pièces × 4 jours'])]
    public function testAModificationBillsTheAskedQuantityPerItemAndDay(int $units, int $total, string $label): void
    {
        $assets = new RentalAssetRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $id = $assets->create('Matériel', 'Tentes', 'tentes', null, 8, null, null, null, true);
        (new RentalPricingRepository($this->pdo))->saveAssetPricing($id, BillingUnit::PER_ITEM_DAY, 4000, null, null);

        $terms = $this->service->termsFor(
            $this->booking('2027-07-01', '2027-07-04'),
            $assets->findById($id) ?? self::fail('no asset'),
            '2027-07-01',
            '2027-07-04',
            20,
            $units,
            null,
            null
        );

        $this->assertSame($total, $terms->price->totalCents);
        $this->assertSame($label, $terms->price->lines[0]->label);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }

    private function terms(string $arrival, string $departure, int $persons = 20): ModificationTerms
    {
        return new ModificationTerms(
            $arrival,
            $departure,
            1,
            $persons,
            new PriceQuote([], 48000, 3, $persons, 1, BillingUnit::PER_NIGHT)
        );
    }

    private function booking(string $arrival, string $departure): RentalBooking
    {
        $created = $this->bookings->create(
            $this->asset->id,
            'LOC-A2B3C4',
            $arrival,
            $departure,
            1,
            20,
            null,
            [
                'name' => 'Jeanne Martin',
                'email' => 'jeanne@example.be',
                'phone' => null,
                'organisation' => null,
                'purpose' => null,
                'comment' => null,
            ],
            null,
            null,
            null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            new \DateTimeImmutable('2026-12-01 10:00:00')
        );

        return $this->bookings->findById($created['id']) ?? self::fail('no booking');
    }

    private function reload(RentalBooking $booking): RentalBooking
    {
        return $this->bookings->findById($booking->id) ?? self::fail('booking gone');
    }

    /** @return list<array<string, mixed>> */
    private function journalLines(): array
    {
        $stmt = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'rental_booking_moved_to_past'"
        );

        return $stmt === false ? [] : $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
