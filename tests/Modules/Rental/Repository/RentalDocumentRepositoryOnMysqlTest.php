<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Repository;

use Core\Security\EncryptionService;
use Modules\Rental\Document\DocumentType;
use Modules\Rental\Document\RentalDocument;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalDocumentRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The lock the answer to a renter's copy is decided under (#708, IT-16),
 * on the engine that actually takes it.
 *
 * `RentalDocumentRepository::withBookingLocked()` holds the booking's row
 * while a countersignature or a refusal checks the copy is still waiting
 * and writes its answer, so two managers answering the same copy at once
 * cannot both file a signed contract. SQLite, the ordinary test engine,
 * takes the method's other branch — no `FOR UPDATE` — so this class runs
 * it on the production schema (`Tests\UsesProductionEngine`) and watches a
 * second session wait.
 */
#[Group('database')]
final class RentalDocumentRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private RentalDocumentRepository $repository;
    private int $bookingId;
    private int $assetId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->repository = new RentalDocumentRepository($this->pdo);

        $this->pdo->exec(
            "INSERT INTO rental_assets (asset_type, name, slug) VALUES ('building', 'Local', 'local')"
        );
        $this->assetId = (int) $this->pdo->lastInsertId();
        $this->bookingId = $this->createBooking('LOC-A2B3C4');
    }

    private function createBooking(string $reference): int
    {
        $bookings = new RentalBookingRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $created = $bookings->create(
            $this->assetId,
            $reference,
            '2027-07-01',
            '2027-07-04',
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
            new \DateTimeImmutable('2027-01-01 10:00:00')
        );

        return $created['id'];
    }

    /**
     * The premise: this connection is not SQLite, so the lock is issued.
     * Were it SQLite, the tests below would pass without testing anything.
     */
    public function testThisEngineTakesTheLockingBranch(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    /** While an answer is being written, a second one waits for the booking. */
    public function testASecondAnswerWaitsWhileTheFirstHoldsTheBooking(): void
    {
        $other = $this->secondConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $blocked = null;
        $this->repository->withBookingLocked($this->bookingId, function () use ($other, &$blocked): void {
            try {
                $other->beginTransaction();
                $probe = $other->prepare('SELECT id FROM rental_bookings WHERE id = ? FOR UPDATE');
                $probe->execute([$this->bookingId]);
                $probe->fetchAll();
                $blocked = false;
            } catch (\PDOException $e) {
                $blocked = str_contains(strtolower($e->getMessage()), 'lock');
            } finally {
                if ($other->inTransaction()) {
                    $other->rollBack();
                }
            }
        });

        $this->assertTrue(
            $blocked,
            'a second session took the booking while an answer held it, so two managers can still '
                . 'countersign the same copy'
        );
    }

    /** A failure inside the work rolls back what it wrote, and releases the booking. */
    public function testAFailureRollsBackAndReleases(): void
    {
        try {
            $this->repository->withBookingLocked($this->bookingId, function (): void {
                $this->pdo->prepare('UPDATE rental_bookings SET units = 9 WHERE id = ?')->execute([$this->bookingId]);
                throw new \RuntimeException('assembly failed');
            });
            $this->fail('the failure was expected to surface');
        } catch (\RuntimeException) {
        }

        $other = $this->secondConnection();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $other->beginTransaction();
        $probe = $other->prepare('SELECT units FROM rental_bookings WHERE id = ? FOR UPDATE');
        $probe->execute([$this->bookingId]);
        $this->assertSame(1, (int) $probe->fetchColumn(), 'nothing written by the failed work remains');
        $other->rollBack();
    }

    /**
     * What a billing document bills (#980, chantier decision 2.8), on the real
     * schema: the three columns round-trip, and a supplement is found by
     * the settlement it bills — the question « Générer » asks under the lock.
     */
    /**
     * The PDF a validated inventory points at is known as such (#989, lot
     * E) — what `RentalDocumentService::delete()` refuses on — and no other
     * document is.
     */
    public function testAnInventoryValidationsDocumentIsKnownAsSigned(): void
    {
        $signed = $this->repository->create($this->bookingId, 41, DocumentType::INVENTORY, 1, true, null, null);
        $other = $this->repository->create($this->bookingId, 42, DocumentType::PHOTO, 1, false, null, null);
        $this->pdo->prepare(
            "INSERT INTO rental_inventory_validations (booking_id, phase, validated_at, renter_signing, document_id)
             VALUES (?, 'arrival', '2027-07-01 15:30:00', 'absent', ?)"
        )->execute([$this->bookingId, $signed]);

        $this->assertTrue($this->repository->isInventoryValidationDocument($signed));
        $this->assertFalse($this->repository->isInventoryValidationDocument($other));
    }

    /**
     * Signed on paper (#989, lot F), the photo of the sheet is known as
     * signed too — on the column the whole schema declares — and the
     * other photos of the booking are not.
     */
    public function testThePhotoOfASheetSignedOnPaperIsKnownAsSigned(): void
    {
        $pdf = $this->repository->create($this->bookingId, 41, DocumentType::INVENTORY, 1, true, null, null);
        $sheet = $this->repository->create($this->bookingId, 43, DocumentType::PHOTO, 1, false, null, null);
        $other = $this->repository->create($this->bookingId, 44, DocumentType::PHOTO, 1, false, null, null);
        $this->pdo->prepare(
            "INSERT INTO rental_inventory_validations
                (booking_id, phase, validated_at, renter_signing, document_id, paper_sheet_document_id)
             VALUES (?, 'arrival', '2027-07-01 15:30:00', 'paper', ?, ?)"
        )->execute([$this->bookingId, $pdf, $sheet]);

        $this->assertTrue($this->repository->isInventoryValidationDocument($pdf));
        $this->assertTrue($this->repository->isInventoryValidationDocument($sheet));
        $this->assertFalse($this->repository->isInventoryValidationDocument($other));
    }

    public function testWhatAnInvoiceAndItsSupplementBillRoundTrips(): void
    {
        $invoiceId = $this->repository->create(
            $this->bookingId,
            1,
            DocumentType::INVOICE,
            1,
            true,
            null,
            null,
            RentalDocument::SOURCE_MANUAL,
            null,
            null,
            null,
            46750
        );
        $supplementId = $this->repository->create(
            $this->bookingId,
            2,
            DocumentType::SUPPLEMENTARY_INVOICE,
            1,
            true,
            null,
            null,
            RentalDocument::SOURCE_MANUAL,
            null,
            null,
            41,
            51750,
            $invoiceId
        );

        $invoice = $this->repository->findById($invoiceId);
        $this->assertNull($invoice?->settlementId);
        $this->assertSame(46750, $invoice?->billedKeptCents);
        $this->assertNull($invoice?->supplementsDocumentId);

        $supplement = $this->repository->findById($supplementId);
        $this->assertSame(DocumentType::SUPPLEMENTARY_INVOICE, $supplement?->type);
        $this->assertSame(41, $supplement?->settlementId);
        $this->assertSame(51750, $supplement?->billedKeptCents);
        $this->assertSame($invoiceId, $supplement?->supplementsDocumentId);

        $this->assertTrue($this->repository->hasSupplementForSettlement($this->bookingId, 41));
        $this->assertFalse($this->repository->hasSupplementForSettlement($this->bookingId, 42));
        // An invoice billing a settlement is not its supplement.
        $this->repository->create(
            $this->bookingId,
            3,
            DocumentType::INVOICE,
            2,
            true,
            null,
            null,
            RentalDocument::SOURCE_MANUAL,
            null,
            null,
            43,
            50000
        );
        $this->assertFalse($this->repository->hasSupplementForSettlement($this->bookingId, 43));
    }

    private function secondConnection(): \PDO
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();

        return self::productionEngineConnection($database)->getPdo();
    }

    /**
     * #1532: a review file is owned by the booking its copy belongs to when
     * it is linked, read in the same statement — on the engine where an
     * UPDATE reading another table through a subquery is the engine's to
     * accept. The copy moved after the file was stored for the old booking:
     * linking hands it to the new one, and a move back follows.
     */
    public function testAReviewFileIsOwnedByTheBookingItsCopyHasWhenLinked(): void
    {
        $other = $this->createBooking('LOC-Z9Y8X7');
        $files = new \Core\File\FileRepository($this->pdo);
        $copyFile = $files->create('rental/documents/c.pdf', 'c.pdf', 'application/pdf', 8, 'identified', 'rental', null);
        $review = $files->create(
            'rental/documents/r.pdf',
            'r.pdf',
            'application/pdf',
            8,
            'identified',
            'rental',
            null,
            false,
            null,
            'rental_document',
            $this->bookingId
        );
        $copy = $this->repository->create($this->bookingId, $copyFile, DocumentType::SIGNED_COPY, 1, false, null, null);

        $this->repository->moveToBooking($copy, $other);
        $this->repository->setReview($copy, $review, true);

        $this->assertSame($other, $files->findById($review)?->ownerId);
        $this->assertNull($files->findById($copyFile)?->ownerId);

        $this->repository->moveToBooking($copy, $this->bookingId);
        $this->assertSame($this->bookingId, $files->findById($review)?->ownerId);
    }

    /**
     * Another connection never reads a copy moved without its review file,
     * nor the reverse: the two writes of a move are one transaction on the
     * production engine. Inside a caller's transaction they are that
     * transaction's, and its rollback takes back both (#1532).
     */
    public function testAnotherConnectionNeverSeesACopyMovedWithoutItsReviewFile(): void
    {
        $other = $this->createBooking('LOC-Q1W2E3');
        $files = new \Core\File\FileRepository($this->pdo);
        $copyFile = $files->create('rental/documents/c.pdf', 'c.pdf', 'application/pdf', 8, 'identified', 'rental', null);
        $review = $files->create(
            'rental/documents/r.pdf',
            'r.pdf',
            'application/pdf',
            8,
            'identified',
            'rental',
            null,
            false,
            null,
            'rental_document',
            $this->bookingId
        );
        $copy = $this->repository->create($this->bookingId, $copyFile, DocumentType::SIGNED_COPY, 1, false, null, null);
        $this->repository->setReview($copy, $review, true);

        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $reader = self::productionEngineConnection($database)->getPdo();
        $seen = static function () use ($reader, $copy, $review): array {
            $booking = $reader->prepare('SELECT booking_id FROM rental_documents WHERE id = ?');
            $booking->execute([$copy]);
            $owner = $reader->prepare('SELECT owner_id FROM files WHERE id = ?');
            $owner->execute([$review]);

            return [(int) $booking->fetchColumn(), (int) $owner->fetchColumn()];
        };

        $this->pdo->beginTransaction();
        $this->repository->moveToBooking($copy, $other);
        $this->assertTrue($this->pdo->inTransaction(), 'the move joined the caller\'s transaction');
        $this->assertSame([$this->bookingId, $this->bookingId], $seen(), 'nothing is visible before the commit');
        $this->pdo->rollBack();
        $this->assertSame([$this->bookingId, $this->bookingId], $seen(), 'the caller\'s rollback takes back both');

        $this->repository->moveToBooking($copy, $other);
        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame([$other, $other], $seen(), 'committed together');
    }
}
