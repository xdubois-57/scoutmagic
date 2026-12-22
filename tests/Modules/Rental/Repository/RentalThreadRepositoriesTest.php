<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Repository;

use Core\Security\EncryptionService;
use Modules\Rental\Mail\MessageSource;
use Modules\Rental\Repository\RentalRenterMessageRepository;
use Modules\Rental\Repository\RentalUnreadMessageRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * The two tables of a booking's thread (#1966, lot C): the renter's page
 * messages, encrypted, and the unit-wide unread markers.
 */
#[Group('database')]
final class RentalThreadRepositoriesTest extends TestCase
{
    private \PDO $pdo;
    private RentalRenterMessageRepository $messages;
    private RentalUnreadMessageRepository $unread;
    private int $bookingId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->messages = new RentalRenterMessageRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $this->unread = new RentalUnreadMessageRepository($this->pdo);
        $this->bookingId = RentalMilestoneMarkRepositoryOnMysqlTest::booking($this->pdo);
    }

    public function testAPageMessageIsReadBackOldestFirstAndOnlyByItsBooking(): void
    {
        $second = $this->messages->create($this->bookingId, 'Deuxième', new \DateTimeImmutable('2027-01-02 10:00'));
        $first = $this->messages->create($this->bookingId, 'Premier', new \DateTimeImmutable('2027-01-01 10:00'));

        $this->assertSame(['Premier', 'Deuxième'], array_map(
            static fn($m): string => $m->body,
            $this->messages->findForBooking($this->bookingId)
        ));
        $this->assertTrue($this->messages->belongsTo($this->bookingId, $first));
        $this->assertFalse($this->messages->belongsTo($this->bookingId + 1, $second));
        $this->assertSame(1, $this->messages->countSince($this->bookingId, new \DateTimeImmutable('2027-01-01 12:00')));
    }

    public function testTheBodyIsNeverStoredInTheClear(): void
    {
        $this->messages->create($this->bookingId, 'Notre code est 4521', new \DateTimeImmutable());

        $stmt = $this->pdo->prepare('SELECT body_encrypted FROM rental_booking_renter_messages WHERE booking_id = ?');
        $stmt->execute([$this->bookingId]);
        $raw = (string) $stmt->fetchColumn();
        $this->assertStringNotContainsString('4521', $raw);
    }

    public function testUnreadMarkersAreOnePerMessageAndCountedPerBooking(): void
    {
        $at = new \DateTimeImmutable('2027-01-01 10:00');
        $this->unread->markUnread($this->bookingId, MessageSource::PAGE, 3, $at);
        $this->unread->markUnread($this->bookingId, MessageSource::PAGE, 3, $at);
        $this->unread->markUnread($this->bookingId, MessageSource::INBOUND, 3, $at);

        $keys = $this->unread->unreadKeys($this->bookingId);
        sort($keys);
        $this->assertSame(['inbound:3', 'page:3'], $keys);
        $this->assertSame([$this->bookingId => 2], $this->unread->countsFor([$this->bookingId, 999]));
        $this->assertSame([], $this->unread->countsFor([]));

        $this->unread->markRead($this->bookingId, MessageSource::PAGE, 3);
        $this->assertTrue($this->unread->isUnread($this->bookingId, MessageSource::INBOUND, 3));
        $this->assertFalse($this->unread->isUnread($this->bookingId, MessageSource::PAGE, 3));

        $this->unread->markAllRead($this->bookingId);
        $this->assertSame([], $this->unread->unreadKeys($this->bookingId));
    }

    /** The dashboard's banner (#1966, D7): how many, and since when the latest one. */
    public function testTheSummarySaysHowManyAndWhenTheLatestBecameUnread(): void
    {
        $this->assertSame(['count' => 0, 'latest' => null], $this->unread->summaryFor($this->bookingId));

        $this->unread->markUnread($this->bookingId, MessageSource::PAGE, 3, new \DateTimeImmutable('2026-12-19 08:00:00'));
        $this->unread->markUnread($this->bookingId, MessageSource::INBOUND, 9, new \DateTimeImmutable('2026-12-20 17:30:00'));

        $summary = $this->unread->summaryFor($this->bookingId);
        $this->assertSame(2, $summary['count']);
        $this->assertSame('2026-12-20 17:30:00', $summary['latest']?->format('Y-m-d H:i:s'));
        $this->assertSame(['count' => 0, 'latest' => null], $this->unread->summaryFor(999));
    }

    public function testDeletingTheBookingTakesItsThreadAlong(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $id = $this->messages->create($this->bookingId, 'Bonjour', new \DateTimeImmutable());
        $this->unread->markUnread($this->bookingId, MessageSource::PAGE, $id, new \DateTimeImmutable());

        $this->pdo->prepare('DELETE FROM rental_bookings WHERE id = ?')->execute([$this->bookingId]);

        $this->assertSame([], $this->messages->findForBooking($this->bookingId));
        $this->assertSame([], $this->unread->unreadKeys($this->bookingId));
    }
}
