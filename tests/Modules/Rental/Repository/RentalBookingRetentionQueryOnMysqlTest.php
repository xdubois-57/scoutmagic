<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Repository;

use Core\Security\EncryptionService;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Rental\RentalTestHelper;
use Tests\UsesProductionEngine;

/**
 * The retention purge's query on the engine production runs (#1533).
 *
 * `findOutOfRetention()` compares DATE and DATETIME columns with the day
 * after the cutoff and reads core's `entity_changes` in a correlated
 * subquery: SQLite compares text, MySQL and MariaDB compare temporal
 * values, and the boundary — an entry on the cutoff day at 23:59 — is
 * where the two could part.
 */
#[Group('database')]
final class RentalBookingRetentionQueryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const CUTOFF = '2018-08-31';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalBookingRepository $bookings;
    private int $assetId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->bookings = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->assetId = (new RentalAssetRepository($this->pdo, $this->encryption))
            ->create('Local', 'Local Saint-Georges', 'local', 60, 1, null, null, null, true);
    }

    /**
     * The premise, checked on its own (AGENTS.md): this engine compares a
     * DATETIME column with the day after the cutoff as a point in time, so
     * the last second of the cutoff day is before it and midnight is not.
     * A test built on a premise nobody checked would fail, or pass, below
     * without saying why.
     */
    public function testThisEngineComparesTheCutoffTemporally(): void
    {
        $lastSecond = $this->booking('LOC-8G9H2J', '2018-07-04', '2018-08-31 23:59:59', null);
        $midnight = $this->booking('LOC-9H2J3K', '2018-07-04', '2018-09-01 00:00:00', null);
        $stmt = $this->pdo->prepare(
            "SELECT id FROM rental_bookings WHERE received_at < '2018-09-01 00:00:00' AND id IN (?, ?)"
        );
        $stmt->execute([$lastSecond, $midnight]);

        $this->assertSame([$lastSecond], array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testOnlyABookingWhoseEveryFactIsOutOfRetentionIsReturned(): void
    {
        $this->booking('LOC-2A3B4C', '2018-07-04', '2018-06-01 10:00:00', '2018-07-05 09:00:00');
        $this->booking('LOC-3B4C5D', '2010-01-02', '2025-11-03 10:00:00', null);
        $this->booking('LOC-4C5D6E', '2018-07-04', '2018-06-01 10:00:00', '2018-09-01 00:00:00');
        $recentHistory = $this->booking('LOC-5D6E7F', '2018-07-04', '2018-06-01 10:00:00', '2018-07-05 09:00:00');
        $this->historyAt($recentHistory, '2018-09-01 00:00:00');
        $lastMinute = $this->booking('LOC-6E7F8G', '2018-07-04', '2018-06-01 10:00:00', '2018-08-31 23:59:59');
        $this->historyAt($lastMinute, '2018-08-31 23:59:59');
        $this->booking('LOC-7F8G9H', '2018-09-01', '2018-06-01 10:00:00', null);

        $found = array_map(
            static fn($booking): string => $booking->reference,
            $this->bookings->findOutOfRetention(self::CUTOFF)
        );

        $this->assertSame(['LOC-2A3B4C', 'LOC-6E7F8G'], $found);
    }

    public function testTheLastPaymentOnTheCutoffDayIsOutOfRetentionAndTheNextDayIsNot(): void
    {
        $onTheDay = $this->booking('LOC-8G9H2J', '2018-07-04', '2018-06-01 10:00:00', null);
        $dayAfter = $this->booking('LOC-9H2J3K', '2018-07-04', '2018-06-01 10:00:00', null);
        $this->bookings->recordLastPayment($onTheDay, self::CUTOFF);
        $this->bookings->recordLastPayment($dayAfter, '2018-09-01');

        $found = array_map(
            static fn($booking): string => $booking->reference,
            $this->bookings->findOutOfRetention(self::CUTOFF)
        );

        $this->assertSame(['LOC-8G9H2J'], $found);
    }

    private function booking(string $reference, string $departure, string $receivedAt, ?string $finalAt): int
    {
        $created = $this->bookings->create(
            $this->assetId,
            $reference,
            $departure,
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
            new \DateTimeImmutable($receivedAt)
        );
        if ($finalAt !== null) {
            $this->bookings->setStatus($created['id'], BookingStatus::CLOSED, new \DateTimeImmutable($finalAt));
        }

        return $created['id'];
    }

    private function historyAt(int $bookingId, string $at): void
    {
        RentalTestHelper::bookingAudit($this->pdo, $this->encryption)
            ->record($bookingId, 'status_changed', 'Confirmé', 'Clôturé', null, null);
        $stmt = $this->pdo->prepare(
            "UPDATE entity_changes SET created_at = ? WHERE entity_type = 'rental_booking' AND entity_id = ?"
        );
        $stmt->execute([$at, $bookingId]);
    }
}
