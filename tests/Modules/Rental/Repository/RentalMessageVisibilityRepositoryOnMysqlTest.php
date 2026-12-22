<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Repository;

use Modules\Rental\Mail\MessageSource;
use Modules\Rental\Repository\RentalMessageVisibilityRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The managers' decisions about what the renter sees (#1998), on the table
 * schema.sql really creates: the last decision stands alone, and none
 * outlives its booking.
 */
#[Group('database')]
final class RentalMessageVisibilityRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private RentalMessageVisibilityRepository $repository;
    private int $bookingId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->repository = new RentalMessageVisibilityRepository($this->pdo);
        $this->bookingId = RentalMilestoneMarkRepositoryOnMysqlTest::booking($this->pdo);
    }

    public function testTheLastDecisionReplacesTheOneBefore(): void
    {
        $at = new \DateTimeImmutable('2027-01-01 10:00');
        $this->repository->decide($this->bookingId, MessageSource::SENT, 7, true, $at);
        $this->repository->decide($this->bookingId, MessageSource::SENT, 7, false, $at);
        $this->repository->decide($this->bookingId, MessageSource::PAGE, 7, true, $at);

        $this->assertEqualsCanonicalizing(
            ['sent:7' => false, 'page:7' => true],
            $this->repository->decisionsFor($this->bookingId)
        );

        $this->repository->forget($this->bookingId, MessageSource::SENT, 7);
        $this->assertSame(['page:7' => true], $this->repository->decisionsFor($this->bookingId));
    }

    public function testTheDecisionsGoWithTheBooking(): void
    {
        $this->repository->decide($this->bookingId, MessageSource::INBOUND, 7, true, new \DateTimeImmutable());
        $this->pdo->prepare('DELETE FROM rental_bookings WHERE id = ?')->execute([$this->bookingId]);

        $this->assertSame([], $this->repository->decisionsFor($this->bookingId));
    }
}
