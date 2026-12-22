<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Service\DateInput;
use Modules\Rental\Availability\AvailabilityCalculator;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBlockRepository;
use Modules\Rental\Repository\RentalBookingCommentRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalConstraintsRepository;
use Modules\Rental\Repository\RentalModificationRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalBookingService;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalOperationsService;
use Modules\Rental\Service\RentalPricingService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Rental\RentalTestHelper;
use Tests\UsesProductionEngine;

/**
 * The expiry sweep against the gestures that race it, on the engine
 * production runs and with **two real connections** (#1966, N1, N14).
 *
 * The sweep reads its list of lapsed holds without any lock. Between that
 * read and its write, a manager may confirm the booking, a renter's copy
 * may arrive, an option may be renewed: each of these was reproduced
 * landing under an EXPIRED status, or a hold wiped, before the sweep
 * decided under the asset's lock on the booking read again there. Here the
 * other gesture is made on a second connection, committed, at exactly that
 * moment — a repository whose `findWithLapsedHold()` lets it in once the
 * sweep has read — so the race is deterministic.
 */
#[Group('database')]
final class HoldExpiryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const NOW = '2027-02-10 10:00:00';

    private \PDO $pdo;
    private int $assetId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->assetId = (new RentalAssetRepository($this->pdo, self::encryption()))
            ->create('Local', 'Local Saint-Georges', 'local', 60, 1, null, null, null, true);
        $this->stack($this->pdo)['pricing']->saveAssetPricing($this->assetId, 'per_night', 12000, null, null);
    }

    /** The premise: the locking branch runs here, and `rowCount()` counts changed rows. */
    public function testThisEngineTakesTheLockingBranch(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));

        $booking = $this->request($this->stack($this->pdo));
        $bookings = new RentalBookingRepository($this->pdo, self::encryption());
        $until = $bookings->findById($booking->id)?->holdUntil;
        $this->assertNotNull($until);
        $this->assertTrue($bookings->clearHoldIf($booking->id, $until), 'a matched row is a changed row');
        $this->assertFalse($bookings->clearHoldIf($booking->id, $until), 'and none is left to change');
    }

    /** An option confirmed between the sweep's read and its write stays confirmed. */
    public function testAConfirmationAfterTheSweepsReadIsNotExpired(): void
    {
        $theirs = $this->stack($this->secondConnection());
        $booking = $this->lapsedOption();
        $now = new \DateTimeImmutable(self::NOW);

        $result = $this->sweep(function () use ($theirs, $booking, $now): void {
            $theirs['operations']->confirm(
                $theirs['bookings']->findById($booking->id) ?? self::fail('no booking'),
                $theirs['assets']->findById($this->assetId) ?? self::fail('no asset'),
                2,
                $now
            );
        });

        $this->assertSame(['released' => 0, 'expired' => 0], $result);
        $this->assertSame(BookingStatus::CONFIRMED, $this->reload($booking)->status);
        $this->assertNull($this->reload($booking)->finalAt);
        $this->assertSame([], $this->history($booking, 'Expirée'));
    }

    /** A signed copy received between the read and the write holds the dates firmly: not expired. */
    public function testACopyReceivedAfterTheSweepsReadIsNotExpired(): void
    {
        $other = $this->secondConnection();
        $booking = $this->lapsedOption();

        $result = $this->sweep(function () use ($other, $booking): void {
            $other->prepare(
                "INSERT INTO rental_documents (booking_id, file_id, document_type, created_at)
                 VALUES (?, 1, 'signed_copy', ?)"
            )->execute([$booking->id, '2027-02-10 09:59:00']);
        });

        $held = $this->reload($booking);
        $this->assertSame(['released' => 0, 'expired' => 0], $result);
        $this->assertSame(BookingStatus::RECEIVED, $held->status);
        $this->assertTrue($held->holdsFirmly());
        $this->assertNotNull($held->holdUntil, 'its deadline is kept, for a refused copy to fall back on');
    }

    /**
     * An automatic hold renewed as an option between the read and the
     * write keeps its new deadline — not wiped, and not remembered as the
     * lapse of the old one.
     */
    public function testAHoldRenewedAfterTheSweepsReadIsKept(): void
    {
        $theirs = $this->stack($this->secondConnection());
        $booking = $this->request($this->stack($this->pdo));
        $this->assertSame(HoldOrigin::AUTOMATIC, $booking->holdOrigin);
        $now = new \DateTimeImmutable(self::NOW);

        $result = $this->sweep(function () use ($theirs, $booking, $now): void {
            $theirs['operations']->placeOption(
                $theirs['bookings']->findById($booking->id) ?? self::fail('no booking'),
                $theirs['assets']->findById($this->assetId) ?? self::fail('no asset'),
                new \DateTimeImmutable('2027-03-01 18:00:00'),
                2,
                $now
            );
        });

        $renewed = $this->reload($booking);
        $this->assertSame(['released' => 0, 'expired' => 0], $result);
        $this->assertSame('2027-03-01 18:00:00', $renewed->holdUntil?->format('Y-m-d H:i:s'));
        $this->assertSame(HoldOrigin::MANAGER, $renewed->holdOrigin);
        $this->assertNull($renewed->holdLapsedAt);
    }

    /**
     * The sweep decides under the asset's lock: a confirmation trying to
     * land while it writes waits for it, then finds the booking expired —
     * one decision or the other, never both.
     */
    public function testAConfirmationWaitsForTheSweepsWrite(): void
    {
        $theirs = $this->stack($this->secondConnection());
        $booking = $this->lapsedOption();
        $now = new \DateTimeImmutable(self::NOW);
        $confirm = function () use ($theirs, $booking, $now): void {
            $theirs['operations']->confirm(
                $theirs['bookings']->findById($booking->id) ?? self::fail('no booking'),
                $theirs['assets']->findById($this->assetId) ?? self::fail('no asset'),
                2,
                $now
            );
        };

        $whileHeld = null;
        $result = $this->sweep(null, function () use ($confirm, &$whileHeld): void {
            try {
                $confirm();
                $whileHeld = 'landed';
            } catch (\PDOException) {
                $whileHeld = 'waited';
            } catch (RentalException $e) {
                $whileHeld = 'refused: ' . $e->getMessage();
            }
        });

        $this->assertSame('waited', $whileHeld, 'the confirmation did not wait on the asset\'s row');
        $this->assertSame(['released' => 0, 'expired' => 1], $result);
        $this->assertSame(BookingStatus::EXPIRED, $this->reload($booking)->status);
        $this->assertCount(1, $this->history($booking, 'Expirée'), 'the expiry is in the history (N3)');
        try {
            $confirm();
            $this->fail('an expired booking was confirmed');
        } catch (RentalException) {
            $this->assertSame(BookingStatus::EXPIRED, $this->reload($booking)->status);
        }
    }

    /**
     * « Lever le blocage » from a page drawn before another manager renewed
     * the option on another connection (N14): the renewed option stays,
     * and the history does not say it was lifted.
     */
    public function testLiftingAHoldFromAStalePageKeepsTheOptionPlacedSince(): void
    {
        $mine = $this->stack($this->pdo);
        $theirs = $this->stack($this->secondConnection());
        $booking = $this->request($mine);
        $page = $this->reload($booking);
        $now = new \DateTimeImmutable('2027-02-01 11:00:00');

        $theirs['operations']->placeOption(
            $theirs['bookings']->findById($booking->id) ?? self::fail('no booking'),
            $theirs['assets']->findById($this->assetId) ?? self::fail('no asset'),
            new \DateTimeImmutable('2027-03-01 18:00:00'),
            2,
            $now
        );

        try {
            $mine['operations']->clearHold($page, 1, $page->holdUntil);
            $this->fail('a stale page lifted the option placed since');
        } catch (RentalException $e) {
            $this->assertStringContainsString('rechargez-la', $e->getMessage());
        }

        $this->assertSame('2027-03-01 18:00:00', $this->reload($booking)->holdUntil?->format('Y-m-d H:i:s'));
        $lifted = $this->pdo->prepare(
            "SELECT COUNT(*) FROM entity_changes WHERE entity_type = 'rental_booking' AND entity_id = ?
               AND field_key = 'hold_cleared'"
        );
        $lifted->execute([$booking->id]);
        $this->assertSame(0, (int) $lifted->fetchColumn());
    }

    /**
     * The compare-and-set itself, on this engine: a status, a deadline or
     * a copy that changed since the read matches no row.
     */
    public function testTheExpiryWritesOnlyOverWhatItRead(): void
    {
        $bookings = new RentalBookingRepository($this->pdo, self::encryption());
        $booking = $this->lapsedOption();
        $lapsed = $this->reload($booking)->holdUntil ?? self::fail('no hold');
        $now = new \DateTimeImmutable(self::NOW);

        $this->assertFalse($bookings->expireLapsedOption($booking->id, BookingStatus::CONTRACT_SENT, $lapsed, $now));
        $this->assertFalse($bookings->expireLapsedOption($booking->id, BookingStatus::RECEIVED, $now, $now));
        $this->assertFalse($bookings->releaseLapsedHold($booking->id, $now));
        $this->assertSame(BookingStatus::RECEIVED, $this->reload($booking)->status);

        $this->assertTrue($bookings->expireLapsedOption($booking->id, BookingStatus::RECEIVED, $lapsed, $now));
        $expired = $this->reload($booking);
        $this->assertSame(BookingStatus::EXPIRED, $expired->status);
        $this->assertNull($expired->holdUntil);
        $this->assertSame(self::NOW, $expired->finalAt?->format('Y-m-d H:i:s'));
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private static function encryption(): EncryptionService
    {
        return new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    /**
     * The sweep, on this connection, with `$afterTheRead` run (on the
     * other connection) once it has read its list, and `$whileWriting`
     * run inside the asset's lock just before its expiry write.
     *
     * @return array{released: int, expired: int}
     */
    private function sweep(?\Closure $afterTheRead, ?\Closure $whileWriting = null): array
    {
        $bookings = new class ($this->pdo, self::encryption(), $afterTheRead, $whileWriting)
            extends RentalBookingRepository {
            public function __construct(
                \PDO $pdo,
                EncryptionService $encryption,
                private ?\Closure $afterTheRead,
                private ?\Closure $whileWriting
            ) {
                parent::__construct($pdo, $encryption);
            }

            public function findWithLapsedHold(\DateTimeImmutable $now, int $limit = 200): array
            {
                $found = parent::findWithLapsedHold($now, $limit);
                if ($this->afterTheRead !== null) {
                    ($this->afterTheRead)();
                }

                return $found;
            }

            public function expireLapsedOption(
                int $id,
                BookingStatus $expected,
                \DateTimeImmutable $lapsedHold,
                \DateTimeImmutable $now
            ): bool {
                if ($this->whileWriting !== null) {
                    ($this->whileWriting)();
                }

                return parent::expireLapsedOption($id, $expected, $lapsedHold, $now);
            }
        };

        return (new RentalBookingService(
            $bookings,
            new JournalService(new JournalRepository($this->pdo)),
            new RentalModificationRepository($this->pdo),
            RentalTestHelper::bookingAudit($this->pdo, self::encryption())
        ))->expireLapsedHolds(new \DateTimeImmutable(self::NOW));
    }

    /** A request whose manager's option lapsed on 5 February. */
    private function lapsedOption(): RentalBooking
    {
        $booking = $this->request($this->stack($this->pdo));
        (new RentalBookingRepository($this->pdo, self::encryption()))
            ->setHold($booking->id, new \DateTimeImmutable('2027-02-05 10:00:00'), HoldOrigin::MANAGER);

        return $this->reload($booking);
    }

    /**
     * The services one request of the site builds, on one connection.
     *
     * @return array{bookings: RentalBookingRepository, booking: RentalBookingService,
     *     availability: RentalAvailabilityService, pricing: RentalPricingService,
     *     operations: RentalOperationsService, assets: RentalAssetRepository}
     */
    private function stack(\PDO $pdo): array
    {
        $journal = new JournalService(new JournalRepository($pdo));
        $bookings = new RentalBookingRepository($pdo, self::encryption());
        $booking = new RentalBookingService($bookings, $journal);
        $pricing = new RentalPricingService(new RentalPricingRepository($pdo), new RentalPricingEngine(), $journal);
        $availability = new RentalAvailabilityService(
            new AvailabilityCalculator(),
            new RentalConstraintsRepository($pdo),
            [$booking, new RentalBlockRepository($pdo)]
        );

        return [
            'bookings' => $bookings,
            'booking' => $booking,
            'availability' => $availability,
            'pricing' => $pricing,
            'operations' => new RentalOperationsService(
                $bookings,
                RentalTestHelper::bookingAudit($pdo, self::encryption()),
                new RentalBookingCommentRepository($pdo, self::encryption()),
                new RentalModificationRepository($pdo),
                $availability,
                $pricing,
                $journal
            ),
            'assets' => new RentalAssetRepository($pdo, self::encryption()),
        ];
    }

    /**
     * A public request for 1–4 July, sent on 1 February with a five-day
     * automatic hold.
     *
     * @param array{bookings: RentalBookingRepository, booking: RentalBookingService,
     *     availability: RentalAvailabilityService, pricing: RentalPricingService,
     *     operations: RentalOperationsService, assets: RentalAssetRepository} $stack
     */
    private function request(array $stack): RentalBooking
    {
        $now = new \DateTimeImmutable('2027-02-01 10:00:00');
        $asset = $stack['assets']->findById($this->assetId) ?? self::fail('no asset');
        $check = static fn(): array => $stack['availability']->validateRange(
            $asset,
            BillingUnit::PER_NIGHT,
            DateInput::requireFromStorage('2027-07-01', 'arrival'),
            DateInput::requireFromStorage('2027-07-04', 'departure'),
            1,
            $now->setTime(0, 0),
            now: $now
        );

        return $stack['booking']->createFromPublicRequest(
            $this->assetId,
            '2027-07-01',
            '2027-07-04',
            1,
            10,
            null,
            [
                'name' => 'Jeanne Martin',
                'email' => 'jeanne@example.be',
                'phone' => '+32 495 11 22 33',
                'organisation' => null,
                'purpose' => 'Week-end',
                'comment' => null,
            ],
            null,
            ['conditions_version' => 'v1', 'conditions_text' => 'x', 'privacy_version' => 'v1', 'privacy_text' => 'y'],
            $now,
            5,
            $check
        )['booking'];
    }

    private function reload(RentalBooking $booking): RentalBooking
    {
        return (new RentalBookingRepository($this->pdo, self::encryption()))->findById($booking->id)
            ?? self::fail('no booking');
    }

    /**
     * The booking's history lines moving its status to `$to`.
     *
     * @return list<\Core\Audit\AuditEntry>
     */
    private function history(RentalBooking $booking, string $to): array
    {
        return array_values(array_filter(
            RentalTestHelper::bookingHistory($this->pdo, self::encryption(), $booking->id),
            static fn(\Core\Audit\AuditEntry $entry): bool => $entry->fieldKey === 'status_changed'
                && $entry->toValue === $to
        ));
    }

    private function secondConnection(): \PDO
    {
        $current = $this->pdo->prepare('SELECT DATABASE()');
        $current->execute();
        $other = self::productionEngineConnection((string) $current->fetchColumn())->getPdo();
        $other->prepare('SET SESSION innodb_lock_wait_timeout = 1')->execute();

        return $other;
    }
}
