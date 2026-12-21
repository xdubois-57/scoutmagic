<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Repository;

use Modules\Rental\Mail\MessageSource;
use Modules\Rental\Repository\RentalUnreadMessageRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Two requests marking the same message unread at once (#1966, D7), on
 * the engine that reports the collision as SQLSTATE 23000: the second one
 * finds the row the first wrote, which is what it asked for. A write the
 * database refuses for another reason still surfaces.
 */
#[Group('database')]
final class RentalUnreadMessageRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private \PDO $otherSession;
    private RentalUnreadMessageRepository $repository;
    private int $bookingId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->otherSession = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        $this->repository = new RentalUnreadMessageRepository($this->pdo);
        $this->bookingId = RentalMilestoneMarkRepositoryOnMysqlTest::booking($this->pdo);
    }

    public function testTheOtherRequestWritingTheMarkerFirstIsTheSameState(): void
    {
        $at = new \DateTimeImmutable('2027-01-01 10:00');
        $this->pdo->beginTransaction();
        // This request has looked: no marker yet.
        $this->assertFalse($this->repository->isUnread($this->bookingId, MessageSource::INBOUND, 7));
        (new RentalUnreadMessageRepository($this->otherSession))
            ->markUnread($this->bookingId, MessageSource::INBOUND, 7, $at);

        $this->repository->markUnread($this->bookingId, MessageSource::INBOUND, 7, $at);
        $this->pdo->commit();

        $this->assertSame(['inbound:7'], $this->repository->unreadKeys($this->bookingId));
    }

    public function testAWriteTheDatabaseRefusesSurfaces(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER refuse_unread BEFORE INSERT ON rental_booking_unread_messages FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'marque refusée'"
        );

        try {
            $this->repository->markUnread($this->bookingId, MessageSource::PAGE, 3, new \DateTimeImmutable());
            $this->fail('a refused write must not be taken for the other request');
        } catch (\PDOException $e) {
            $this->assertSame('45000', (string) $e->getCode());
        } finally {
            $this->pdo->exec('DROP TRIGGER refuse_unread');
        }

        $this->assertSame([], $this->repository->unreadKeys($this->bookingId));
    }
}
