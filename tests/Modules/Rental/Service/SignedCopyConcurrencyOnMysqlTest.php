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
use Core\Signature\AccountSignature;
use Core\Signature\SignatureOrigin;
use Core\Signature\SignaturePng;
use Modules\Rental\Availability\AvailabilityCalculator;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBlockRepository;
use Modules\Rental\Repository\RentalBookingCommentRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalConstraintsRepository;
use Modules\Rental\Repository\RentalDocumentRepository;
use Modules\Rental\Repository\RentalModificationRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalBookingMailService;
use Modules\Rental\Service\RentalBookingService;
use Modules\Rental\Service\RentalDocumentService;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalOccupancyGuard;
use Modules\Rental\Service\RentalOperationsService;
use Modules\Rental\Service\RentalPricingService;
use Modules\Rental\Service\RentalSignedContractService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Rental\RentalTestHelper;
use Tests\UsesProductionEngine;

/**
 * The renter's signed copy against the gestures that race it, on the engine
 * production runs and with **two real connections** (#1966, analysis §2.4).
 *
 * A cancellation and a copy sent at the same moment, a refusal and a
 * countersignature of the same copy: one session acts while the other is
 * inside its gesture, holding the asset's row. The second must wait — and
 * once the first has committed, find the booking abandoned, or the copy
 * answered. SQLite serialises every writer on its own, so
 * `RentalSignedContractServiceTest` shows the rules and never the lock.
 */
#[Group('database')]
final class SignedCopyConcurrencyOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private int $assetId;
    private string $photo;

    /** @var list<string> the renter e-mails the services tried to send */
    private array $mails = [];

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->assetId = (new RentalAssetRepository($this->pdo, self::encryption()))
            ->create('Local', 'Local Saint-Georges', 'local', 60, 1, null, null, null, true);
        $this->photo = (string) tempnam(sys_get_temp_dir(), 'copy-');
        $image = imagecreatetruecolor(60, 80);
        imagejpeg($image, $this->photo);
    }

    protected function tearDown(): void
    {
        @unlink($this->photo);
    }

    /** The premise: the locking branch runs here. On SQLite nothing below would test anything. */
    public function testThisEngineTakesTheLockingBranch(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    /**
     * A copy sent while a manager cancels: it waits on the asset's row,
     * then finds the booking cancelled. No copy is filed on it.
     */
    public function testACopySentWhileTheBookingIsCancelledIsRefused(): void
    {
        $mine = $this->stack($this->pdo);
        $theirs = $this->stack($this->secondConnection());
        $booking = $this->bookingWithItsContractSent();
        $now = new \DateTimeImmutable('2027-02-02 10:00:00');
        $send = fn() => $theirs['contracts']->receiveCopy($booking, $this->asset($theirs), 1, $now);

        $whileHeld = null;
        $hold = function () use ($mine, $booking, $now, $send, &$whileHeld): void {
            $mine['operations']->changeStatus($booking, BookingStatus::CANCELLED, 1, $now);
            $whileHeld = self::outcome($send);
        };
        $mine['bookings']->withAssetLocked($this->assetId, $hold);

        $this->assertSame('waited', $whileHeld, 'the copy did not wait on the asset\'s row');
        $this->assertSame("refused: Aucun contrat n'attend votre signature pour le moment.", self::outcome($send));
        $this->assertSame(0, $this->documentCount('signed_copy'));
    }

    /**
     * A refusal and a countersignature of the same copy: the second waits,
     * then finds the copy answered. One answer, one e-mail.
     */
    public function testARefusalAndACountersignatureOfOneCopyCannotBothLand(): void
    {
        $mine = $this->stack($this->pdo);
        $theirs = $this->stack($this->secondConnection());
        $booking = $this->bookingWithItsContractSent();
        $copyId = $this->copyOf($booking);
        $now = new \DateTimeImmutable('2027-02-02 10:00:00');
        $countersign = fn() => $theirs['contracts']->countersign(
            $booking,
            $this->asset($theirs),
            $copyId,
            new AccountSignature(1, new SignaturePng(self::png()), SignatureOrigin::DrawnNow, false, 'Marie'),
            2,
            $now
        );

        $whileHeld = null;
        $mine['bookings']->withAssetLocked($this->assetId, function () use (
            $mine,
            $booking,
            $copyId,
            $now,
            $countersign,
            &$whileHeld
        ): void {
            $mine['contracts']->refuseCopy($booking, $this->asset($mine), $copyId, 'Page 2 illisible.', 1, $now);
            $whileHeld = self::outcome($countersign);
        });

        $this->assertSame('waited', $whileHeld, 'the countersignature did not wait on the asset\'s row');
        $this->assertSame('refused: Cette copie a déjà reçu une réponse.', self::outcome($countersign));
        $this->assertSame(0, $this->documentCount('signed_contract'));
        $this->assertSame(['refused'], $this->mails);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    /** 'waited', 'landed', or 'refused: <why>'. */
    private static function outcome(\Closure $gesture): string
    {
        try {
            $gesture();

            return 'landed';
        } catch (\PDOException) {
            return 'waited';
        } catch (RentalException $e) {
            return 'refused: ' . $e->getMessage();
        }
    }

    private static function encryption(): EncryptionService
    {
        return new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    private static function png(): string
    {
        ob_start();
        imagepng(imagecreatetruecolor(30, 10));

        return (string) ob_get_clean();
    }

    /**
     * The services one request of the site builds, on one connection —
     * the files and the e-mails as doubles: what races is the lock.
     *
     * @return array{bookings: RentalBookingRepository, operations: RentalOperationsService,
     *     contracts: RentalSignedContractService, assets: RentalAssetRepository}
     */
    private function stack(\PDO $pdo): array
    {
        $journal = new JournalService(new JournalRepository($pdo));
        $bookings = new RentalBookingRepository($pdo, self::encryption());
        $pricing = new RentalPricingService(new RentalPricingRepository($pdo), new RentalPricingEngine(), $journal);
        $availability = new RentalAvailabilityService(
            new AvailabilityCalculator(),
            new RentalConstraintsRepository($pdo),
            [new RentalBookingService($bookings, $journal), new RentalBlockRepository($pdo)]
        );
        $documents = $this->createStub(RentalDocumentService::class);
        $documents->method('readablePath')->willReturn($this->photo);
        $mail = $this->createStub(RentalBookingMailService::class);
        $mail->method('sendCopyRefused')->willReturnCallback(function (): bool {
            $this->mails[] = 'refused';

            return true;
        });
        $mail->method('sendSignedContract')->willReturnCallback(function (): string {
            $this->mails[] = 'signed';

            return '<id@test>';
        });

        return [
            'bookings' => $bookings,
            'operations' => new RentalOperationsService(
                $bookings,
                RentalTestHelper::bookingAudit($pdo, self::encryption()),
                new RentalBookingCommentRepository($pdo, self::encryption()),
                new RentalModificationRepository($pdo),
                $availability,
                $pricing,
                $journal
            ),
            'contracts' => new RentalSignedContractService(
                $documents,
                new RentalDocumentRepository($pdo),
                $this->createStub(\Core\Signature\PersonalSignatureService::class),
                RentalTestHelper::bookingAudit($pdo, self::encryption()),
                $mail,
                $this->createStub(\Core\Pdf\PdfCompressor::class),
                $journal,
                occupancy: new RentalOccupancyGuard($bookings, $availability, $pricing)
            ),
            'assets' => new RentalAssetRepository($pdo, self::encryption()),
        ];
    }

    /**
     * @param array{assets: RentalAssetRepository} $stack
     */
    private function asset(array $stack): RentalAsset
    {
        return $stack['assets']->findById($this->assetId) ?? self::fail('no asset');
    }

    /** A booking of 1–4 July, « Contrat envoyé », its contract sent and its dates held. */
    private function bookingWithItsContractSent(): RentalBooking
    {
        $bookings = new RentalBookingRepository($this->pdo, self::encryption());
        $created = $bookings->create(
            $this->assetId,
            'LOC-K7Q2M4',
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
            new \DateTimeImmutable('2027-02-01 10:00:00')
        );
        $sentAt = new \DateTimeImmutable('2027-02-01 11:00:00');
        $bookings->setStatus($created['id'], BookingStatus::CONTRACT_SENT, $sentAt);
        $bookings->setHold($created['id'], new \DateTimeImmutable('2027-03-01 10:00:00'), HoldOrigin::MANAGER);
        $this->pdo->prepare(
            "INSERT INTO rental_documents (booking_id, file_id, document_type, version, created_at, sent_at)
             VALUES (?, 1, 'contract', 1, ?, ?)"
        )->execute([$created['id'], '2027-02-01 11:00:00', '2027-02-01 11:00:00']);

        return $bookings->findById($created['id']) ?? self::fail('no booking');
    }

    /** The renter's signed copy of that contract, waiting for an answer. */
    private function copyOf(RentalBooking $booking): int
    {
        $this->pdo->prepare(
            "INSERT INTO rental_documents (booking_id, file_id, document_type, version, created_at)
             VALUES (?, 1, 'signed_copy', 1, ?)"
        )->execute([$booking->id, '2027-02-01 12:00:00']);

        return (int) $this->pdo->lastInsertId();
    }

    private function documentCount(string $type): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM rental_documents WHERE document_type = ?');
        $stmt->execute([$type]);

        return (int) $stmt->fetchColumn();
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
