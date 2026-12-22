<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Service\InfoRequestedMigration;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * « Demander une précision » is gone (#1966, D2): the bookings left
 * « Informations demandées » go back to « Demande reçue », once, with a
 * line in their history — their status only.
 */
#[Group('database')]
final class InfoRequestedMigrationTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalBookingRepository $bookings;
    private SettingService $settings;
    private int $assetId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->bookings = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->pdo->prepare('INSERT INTO rental_assets (asset_type, name, slug) VALUES (?, ?, ?)')
            ->execute(['building', 'Local', 'local']);
        $this->assetId = (int) $this->pdo->lastInsertId();
    }

    public function testABookingLeftInformationRequestedGoesBackToReceivedOnce(): void
    {
        $asked = $this->booking('LOC-A2B3C4', BookingStatus::INFO_REQUESTED);
        $confirmed = $this->booking('LOC-A2B3C5', BookingStatus::CONFIRMED);

        $this->assertSame(1, $this->migration()->runOnce());
        $this->assertSame(0, $this->migration()->runOnce(), 'once per installation');

        $this->assertSame(BookingStatus::RECEIVED, $this->bookings->findById($asked)?->status);
        $this->assertSame(BookingStatus::CONFIRMED, $this->bookings->findById($confirmed)?->status);
        $this->assertSame([], $this->bookings->idsInStatus(BookingStatus::INFO_REQUESTED));
    }

    /** The analysis's own case (§5 C): a signed copy came in, so the hold is firm. */
    public function testItsSignedCopyAndItsFirmHoldStayAsTheyWere(): void
    {
        $id = $this->booking('LOC-A2B3C4', BookingStatus::INFO_REQUESTED);
        $until = new \DateTimeImmutable('2027-03-01 18:00:00');
        $this->bookings->setHold($id, $until, HoldOrigin::MANAGER);
        $this->pdo->prepare(
            'INSERT INTO rental_documents (booking_id, file_id, document_type, source) VALUES (?, ?, ?, ?)'
        )->execute([$id, 9, 'signed_copy', 'renter']);
        $this->assertTrue($this->bookings->findById($id)?->holdsFirmly());

        $this->migration()->runOnce();

        $booking = $this->bookings->findById($id);
        $this->assertNotNull($booking);
        $this->assertEquals($until, $booking->holdUntil);
        $this->assertSame(HoldOrigin::MANAGER, $booking->holdOrigin);
        $documents = $this->pdo->prepare('SELECT COUNT(*) FROM rental_documents WHERE booking_id = ?');
        $documents->execute([$id]);
        $this->assertSame(1, (int) $documents->fetchColumn());
        $this->assertNotNull($booking->signedCopyReceivedAt);
        $this->assertTrue($booking->holdsFirmly());
    }

    public function testEachMoveIsSaidInTheHistoryAndTheJournalWithoutTheRenter(): void
    {
        $id = $this->booking('LOC-A2B3C4', BookingStatus::INFO_REQUESTED);

        $this->migration()->runOnce();

        $history = RentalTestHelper::bookingHistory($this->pdo, $this->encryption, $id);
        $this->assertCount(1, $history);
        $this->assertSame(BookingAudit::STATUS_CHANGED, $history[0]->fieldKey);
        $this->assertSame('Informations demandées', $history[0]->fromValue);
        $this->assertSame('Demande reçue', $history[0]->toValue);

        $journal = (string) json_encode($this->journalLines());
        $this->assertStringContainsString('LOC-A2B3C4', $journal);
        $this->assertStringNotContainsString('Jeanne', $journal);
    }

    /**
     * The move, its history and its journal line are one write: a journal
     * that fails takes the move and the history back, and the next run
     * completes all three.
     */
    public function testAFailureHalfWayIsRolledBackAndTheNextRunCompletesIt(): void
    {
        $id = $this->booking('LOC-A2B3C4', BookingStatus::INFO_REQUESTED);
        $failingJournal = $this->createStub(JournalService::class);
        $failingJournal->method('log')->willThrowException(new \PDOException('journal gone'));

        try {
            $this->migration($failingJournal)->runOnce();
            $this->fail('the failure must surface, so the flag stays unset');
        } catch (\PDOException) {
            // expected
        }

        $this->assertSame(BookingStatus::INFO_REQUESTED, $this->bookings->findById($id)?->status);
        $this->assertSame([], RentalTestHelper::bookingHistory($this->pdo, $this->encryption, $id));

        $this->assertSame(1, $this->migration()->runOnce());
        $this->assertSame(BookingStatus::RECEIVED, $this->bookings->findById($id)?->status);
        $this->assertCount(1, RentalTestHelper::bookingHistory($this->pdo, $this->encryption, $id));
        $this->assertCount(1, $this->journalLines());
    }

    /** @return list<array<string, mixed>> */
    private function journalLines(): array
    {
        $stmt = $this->pdo->prepare('SELECT description, context FROM event_log WHERE event_type = ?');
        $stmt->execute(['rental_info_requested_migrated']);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function migration(?JournalService $journal = null): InfoRequestedMigration
    {
        return new InfoRequestedMigration(
            $this->bookings,
            RentalTestHelper::bookingAudit($this->pdo, $this->encryption),
            $this->settings,
            $journal ?? new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function booking(string $reference, BookingStatus $status): int
    {
        $created = $this->bookings->create(
            $this->assetId, $reference, '2027-07-17', '2027-07-20', 1, 20, null,
            ['name' => 'Jeanne Martin', 'email' => 'jeanne@example.be', 'phone' => null, 'organisation' => null,
                'purpose' => null, 'comment' => null],
            null, null, null, 'v1', str_repeat('0', 64), 'v1', str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-01 10:00:00')
        );
        $this->bookings->setStatus($created['id'], $status, new \DateTimeImmutable('2027-01-02 10:00:00'));

        return $created['id'];
    }
}
