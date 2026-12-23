<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Notification\NotificationService;
use Core\Pdf\DocumentPdfService;
use Core\Pdf\PdfCompressor;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use Core\Security\UserAccountRepository;
use Core\Signature\AccountSignature;
use Core\Signature\PersonalSignatureRepository;
use Core\Signature\PersonalSignatureService;
use Core\Signature\SignatureException;
use Core\Signature\SignatureImage;
use Core\Signature\SignatureSubmission;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Document\DocumentType;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalDocumentRepository;
use Modules\Rental\Service\RentalBookingMailService;
use Modules\Rental\Service\RentalDocumentService;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalSignedContractService;
use Modules\Rental\Availability\AvailabilityCalculator;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalBlockRepository;
use Modules\Rental\Repository\RentalConstraintsRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalBookingService;
use Modules\Rental\Service\RentalOccupancyGuard;
use Modules\Rental\Service\RentalPricingService;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\Fpdi;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * The contract's two signatures (#708, IT-16): the renter's copy, the
 * manager's answer, and the contract signed by both parties.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RentalSignedContractServiceTest extends TestCase
{
    private \PDO $pdo;
    private string $storagePath;
    private RentalDocumentService $documents;
    private RentalDocumentRepository $documentRepository;
    private PersonalSignatureService $signatures;
    private RentalBookingRepository $bookingRepository;
    private RentalAssetRepository $assetRepository;
    private FileRepository $fileRepository;
    private RentalSignedContractService $service;
    private RentalBookingService $bookingService;
    private int $assetId;

    /** @var list<array{kind: string, booking_id: int, reason?: string, path?: string}> */
    private array $mails = [];

    /** Whether the refusal e-mail goes out; a test turns it off. */
    private bool $refusalMailSucceeds = true;

    /** Whether the signed contract's e-mail goes out; a test turns it off. */
    private bool $signedMailSucceeds = true;

    private RentalBookingMailService $mail;
    private JournalService $journal;
    private RentalPricingService $pricing;
    private EncryptionService $encryption;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->storagePath = sys_get_temp_dir() . '/rental_signed_' . bin2hex(random_bytes(6));
        mkdir($this->storagePath . '/rental/documents', 0755, true);

        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register('site_name', 'Unité Saint-Georges', 'text', 'Nom', 'Description de test.');
        RentalTestHelper::registerSettings($settings);

        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->assetRepository = new RentalAssetRepository($this->pdo, $encryption);
        $this->bookingRepository = new RentalBookingRepository($this->pdo, $encryption);
        $this->documentRepository = new RentalDocumentRepository($this->pdo);
        $this->fileRepository = new FileRepository($this->pdo);
        $this->signatures = new PersonalSignatureService(
            new PersonalSignatureRepository($this->pdo, $encryption),
            $journal,
            new UserAccountRepository($this->pdo, $encryption)
        );
        $editable = new EditableContentService(new EditableContentRepository($this->pdo));

        $this->documents = new RentalDocumentService(
            $this->documentRepository,
            $this->bookingRepository,
            RentalTestHelper::bookingAudit($this->pdo, $encryption),
            $editable,
            $this->fileRepository,
            new \Core\File\EncryptedFileStorageService($this->fileRepository, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)), $this->storagePath),
            new \Core\File\AttachedFileRemover($this->fileRepository, $this->storagePath),
            new DocumentPdfService(),
            new HtmlSanitizer(),
            $settings,
            $journal,
            $this->storagePath
        );

        $mail = $this->createStub(RentalBookingMailService::class);
        $mail->method('sendCopyRefused')->willReturnCallback(
            function (RentalBooking $booking, RentalAsset $asset, string $reason): bool {
                $this->mails[] = ['kind' => 'refused', 'booking_id' => $booking->id, 'reason' => $reason];

                return $this->refusalMailSucceeds;
            }
        );
        $mail->method('sendSignedContract')->willReturnCallback(
            function (RentalBooking $booking, RentalAsset $asset, string $path): string {
                if (!$this->signedMailSucceeds) {
                    throw new \RuntimeException('SMTP down');
                }
                $this->mails[] = ['kind' => 'signed', 'booking_id' => $booking->id, 'path' => $path];

                return '<id@test>';
            }
        );

        $this->bookingService = new RentalBookingService($this->bookingRepository, $journal);
        $this->mail = $mail;
        $this->journal = $journal;
        $this->encryption = $encryption;
        $this->pricing = new RentalPricingService(new RentalPricingRepository($this->pdo), new RentalPricingEngine(), $journal);
        $this->service = $this->buildService(null);

        $this->assetId = $this->assetRepository->create(
            'Local',
            'Local Saint-Georges',
            'local-saint-georges',
            60,
            1,
            '18:00',
            '11:00',
            null,
            true
        );
        // A contract is refused without the asset's address (issue #977).
        $this->assetRepository->saveContractDetails($this->assetId, 'Chemin du Camp 4, 1300 Wavre', 90);
    }

    /** The service as public/index.php wires it, with or without the notifications. */
    private function buildService(
        ?NotificationService $notifications,
        ?\Modules\Rental\Service\ManagerRecipientResolver $recipients = null,
        ?PdfCompressor $pdfRewriter = null
    ): RentalSignedContractService {
        return new RentalSignedContractService(
            $this->documents,
            $this->documentRepository,
            $this->signatures,
            RentalTestHelper::bookingAudit($this->pdo, $this->encryption),
            $this->mail,
            $pdfRewriter ?? new PdfCompressor($this->storagePath . '/temp'),
            $this->journal,
            $notifications,
            $recipients,
            null,
            // As public/index.php wires it: a copy received or refused is a
            // write of an occupation (#927, chantier §2.1).
            new RentalOccupancyGuard(
                $this->bookingRepository,
                new RentalAvailabilityService(
                    new AvailabilityCalculator(),
                    new RentalConstraintsRepository($this->pdo),
                    [$this->bookingService, new RentalBlockRepository($this->pdo)]
                ),
                $this->pricing
            )
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/rental/documents/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storagePath . '/rental/documents');
        @rmdir($this->storagePath . '/rental');
        @rmdir($this->storagePath . '/temp');
        @rmdir($this->storagePath);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function asset(): RentalAsset
    {
        $asset = $this->assetRepository->findById($this->assetId);
        $this->assertNotNull($asset);

        return $asset;
    }

    private function booking(
        bool $contractSent = true,
        ?\Modules\Rental\Pricing\PriceQuote $price = null,
        ?PaymentSettings $paymentSettings = null
    ): RentalBooking {
        $created = $this->bookingRepository->create(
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
            $price,
            null,
            null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-01 10:00:00')
        );
        // ...nor without the renter's (issue #977).
        $this->bookingRepository->saveBillingIdentity($created['id'], ['address' => 'Rue Haute 12, 1000 Bruxelles']);
        $booking = $this->bookingRepository->findById($created['id']);
        $this->assertNotNull($booking);

        $contract = $this->documents->generate(
            $booking,
            $this->asset(),
            DocumentType::CONTRACT,
            $paymentSettings ?? new PaymentSettings()
        );
        if ($contractSent) {
            $this->documents->markSent($contract->id, new \DateTimeImmutable('2027-01-02 10:00:00'));
        }

        return $booking;
    }

    private function storedPhoto(): int
    {
        return $this->storedFile(self::photo(), 'jpg', 'image/jpeg');
    }

    private function storedPdf(string $bytes): int
    {
        return $this->storedFile($bytes, 'pdf', 'application/pdf');
    }

    /** A file the renter sent, stored as the upload handler would. */
    private function storedFile(string $bytes, string $extension, string $mime): int
    {
        $relative = 'rental/documents/' . bin2hex(random_bytes(8)) . '.' . $extension;
        file_put_contents($this->storagePath . '/' . $relative, $bytes);

        return $this->fileRepository->create($relative, 'copie.' . $extension, $mime, strlen($bytes), 'identified', 'rental', null);
    }

    /** A two-page PDF, as a renter's scan might be. */
    private static function twoPagePdf(): string
    {
        $pdf = new \FPDF();
        $pdf->SetFont('Helvetica', '', 12);
        foreach (['Page 1 signée', 'Page 2 signée'] as $text) {
            $pdf->AddPage();
            $pdf->Text(20, 20, $text);
        }

        return (string) $pdf->Output('S');
    }

    private static function photo(int $width = 800, int $height = 600): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    private static function signaturePng(): string
    {
        $image = imagecreatetruecolor(300, 100);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private static function pageCount(string $path): int
    {
        return (new Fpdi())->setSourceFile($path);
    }

    private function account(): int
    {
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['x', bin2hex(random_bytes(8))]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * The signature this account keeps, as the dialog's stored mode hands
     * it over (`PersonalSignatureService::forSigning()`).
     */
    private function stored(int $account): AccountSignature
    {
        return $this->signatures->forSigning($account, new SignatureSubmission(true));
    }

    /** A signature traced in the dialog for this contract alone, the box ticked or not. */
    private function drawnNow(int $account, bool $remember): AccountSignature
    {
        return $this->signatures->forSigning(
            $account,
            new SignatureSubmission(false, 'data:image/png;base64,' . base64_encode(self::signaturePng()), null, $remember)
        );
    }

    // ── 2. The renter's copy ────────────────────────────────────────────

    public function testNoCopyIsExpectedBeforeTheContractHasGone(): void
    {
        $booking = $this->booking(false);

        $this->assertFalse($this->service->acceptsCopy($booking));
        $this->expectException(RentalException::class);
        $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
    }

    public function testACopyIsFiledAndWaitsForAnAnswer(): void
    {
        $booking = $this->booking();

        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));

        $this->assertSame(DocumentType::SIGNED_COPY, $copy->type);
        $this->assertSame($copy->id, $this->service->pendingCopy($booking->id)?->id);
        // A second one waits for the first to be answered.
        $this->assertFalse($this->service->acceptsCopy($booking));
        $this->assertStringContainsString('en cours de vérification', (string) $this->service->whyNoCopy($booking));
    }

    // ── 3. The manager's answer ─────────────────────────────────────────

    public function testARefusalNeedsAReasonOfAtMostThreeHundredCharacters(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));

        foreach (['   ', str_repeat('a', 301)] as $reason) {
            try {
                $this->service->refuseCopy($booking, $this->asset(), $copy->id, $reason, null, new \DateTimeImmutable());
                $this->fail('a refusal without a usable reason went through');
            } catch (RentalException) {
            }
        }

        $this->assertNotNull($this->service->pendingCopy($booking->id));
        $this->assertSame([], $this->mails);
    }

    public function testARefusedCopyStaysOnFileTheRenterIsToldWhyAndMaySendAnother(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));

        $this->service->refuseCopy($booking, $this->asset(), $copy->id, 'La deuxième page n\'est pas signée.', null, new \DateTimeImmutable());

        $refused = $this->documentRepository->findById($copy->id);
        $this->assertTrue($refused?->isRefused());
        $this->assertSame('La deuxième page n\'est pas signée.', $refused?->refusalReason);
        $this->assertSame([['kind' => 'refused', 'booking_id' => $booking->id, 'reason' => 'La deuxième page n\'est pas signée.']], $this->mails);
        $this->assertNull($this->service->pendingCopy($booking->id));
        $this->assertTrue($this->service->acceptsCopy($booking));

        // Refused once: a second refusal of the same copy is not a second e-mail.
        $this->expectException(RentalException::class);
        $this->service->refuseCopy($booking, $this->asset(), $copy->id, 'Encore.', null, new \DateTimeImmutable());
    }

    /**
     * A copy refused, a second one countersigned: the refusal is no longer
     * news. Neither side is told « send another » once both have signed.
     */
    public function testARefusalIsNoLongerSaidOnceTheContractIsSigned(): void
    {
        $booking = $this->booking();
        $first = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $this->service->refuseCopy($booking, $this->asset(), $first->id, 'Illisible.', null, new \DateTimeImmutable());
        $this->assertSame($first->id, $this->service->lastRefusedCopy($booking->id)?->id);

        $second = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());
        $now = new \DateTimeImmutable();
        $this->service->countersign($booking, $this->asset(), $second->id, $this->stored($account), null, $now);

        $this->assertNull($this->service->lastRefusedCopy($booking->id));
    }

    /**
     * The refusal stands when its e-mail does not leave — the renter's page
     * says it — and the caller is told, so the manager can be warned.
     */
    public function testARefusalWhoseEmailFailsStandsAndSaysSo(): void
    {
        $booking = $this->booking();
        $photo = $this->storedFile(self::photo(), 'jpg', 'image/jpeg');
        $copy = $this->service->receiveCopy($booking, $this->asset(), $photo);
        $this->refusalMailSucceeds = false;

        $now = new \DateTimeImmutable();
        $mailed = $this->service->refuseCopy($booking, $this->asset(), $copy->id, 'Illisible.', null, $now);

        $this->assertFalse($mailed);
        $this->assertTrue($this->documentRepository->findById($copy->id)?->isRefused());
    }

    /**
     * A copy that cannot be assembled is left exactly as it was: nothing is
     * filed, and it can still be answered — no half-answered copy.
     */
    public function testACountersignatureThatFailsLeavesTheCopyWaiting(): void
    {
        $booking = $this->booking();
        $photo = $this->storedFile(self::photo(), 'jpg', 'image/jpeg');
        $copy = $this->service->receiveCopy($booking, $this->asset(), $photo);
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());
        $path = $this->documents->storedPath($copy);
        $this->assertIsString($path);
        unlink($path);

        try {
            $now = new \DateTimeImmutable();
            $this->service->countersign($booking, $this->asset(), $copy->id, $this->stored($account), null, $now);
            $this->fail('a copy whose file is gone cannot be countersigned');
        } catch (RentalException) {
        }

        $this->assertNull($this->service->finalContract($booking->id));
        $this->assertSame($copy->id, $this->service->pendingCopy($booking->id)?->id);
    }

    /**
     * Issue #805: a countersignature that fails AFTER the signed contract was
     * filed — here its audit line — rolls the rows back, and the PDF it wrote
     * goes with them: it carries the renter's details and both signatures.
     */
    public function testACountersignatureThatFailsAfterFilingTheContractLeavesNoPdfOnDisk(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());
        $before = glob($this->storagePath . '/rental/documents/*') ?: [];
        $this->pdo->exec(
            "CREATE TRIGGER refuse_audit BEFORE INSERT ON entity_changes BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );

        try {
            $this->service->countersign($booking, $this->asset(), $copy->id, $this->stored($account), null, new \DateTimeImmutable());
            $this->fail('the refused audit line was not reported');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('refused', $e->getMessage());
        }

        $this->assertSame($before, glob($this->storagePath . '/rental/documents/*') ?: []);
        $this->assertNull($this->service->finalContract($booking->id));
        $this->assertSame($copy->id, $this->service->pendingCopy($booking->id)?->id);
    }

    /**
     * Another account's stored signature is no use to this one (issue #926):
     * the account signing reads its own, and without one it signs with a
     * signature given now — which leaves the other's untouched.
     */
    public function testAnotherAccountsStoredSignatureIsNeverUsed(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $mine = $this->account();
        $other = $this->account();
        $this->signatures->save($other, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable('2026-01-01 08:00:00'));

        try {
            $this->stored($mine);
            $this->fail("the other account's signature was read for this one");
        } catch (SignatureException) {
        }

        $this->service->countersign($booking, $this->asset(), $copy->id, $this->drawnNow($mine, false), null, new \DateTimeImmutable());

        $this->assertNotNull($this->service->finalContract($booking->id));
        $this->assertFalse($this->signatures->has($mine));
        $this->assertSame('2026-01-01 08:00:00', $this->signatures->savedAt($other)?->format('Y-m-d H:i:s'));
    }

    // ── Signed now, remembered or not (issue #926) ──────────────────────

    public function testASignatureGivenForThisContractAloneIsKeptNowhere(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();

        $final = $this->service->countersign($booking, $this->asset(), $copy->id, $this->drawnNow($account, false), null, new \DateTimeImmutable());

        $this->assertSame(DocumentType::SIGNED_CONTRACT, $final->type);
        $this->assertFalse($this->signatures->has($account));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM user_account_signatures')->fetchColumn());
    }

    public function testTickedTheSignatureIsKeptInTheAccount(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        $signature = $this->drawnNow($account, true);

        $this->service->countersign($booking, $this->asset(), $copy->id, $signature, null, new \DateTimeImmutable());

        $this->assertSame($signature->png->bytes(), $this->signatures->ownImage($account)?->bytes());
    }

    /**
     * « Signer et mémoriser » is one act: the remembering runs inside the
     * booking's transaction, and a countersignature that fails — here, the
     * renter's file gone — takes it back with everything else.
     */
    public function testARememberingWhoseCountersignatureFailsIsRolledBack(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        $path = $this->documents->storedPath($copy);
        $this->assertIsString($path);
        unlink($path);

        try {
            $this->service->countersign($booking, $this->asset(), $copy->id, $this->drawnNow($account, true), null, new \DateTimeImmutable());
            $this->fail('a copy whose file is gone cannot be countersigned');
        } catch (RentalException $e) {
            $this->assertStringContainsString('introuvable', $e->getMessage());
        }

        $this->assertFalse($this->signatures->has($account), 'nothing is remembered for a signing that failed');
        $this->assertFalse($this->pdo->inTransaction());
        $saved = $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'personal_signature_saved'")->fetchColumn();
        $this->assertSame(0, (int) $saved);
        $this->assertSame($copy->id, $this->service->pendingCopy($booking->id)?->id);
    }

    /**
     * The act is in the core's journal under the signing account, and the
     * booking's history names that account — never a pixel in either.
     */
    public function testTheActIsJournaledAndAuditedForTheSigningAccountWithoutAPixel(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        $signature = $this->drawnNow($account, true);

        $final = $this->service->countersign($booking, $this->asset(), $copy->id, $signature, null, new \DateTimeImmutable('2027-01-05 12:00:00'));

        $stmt = $this->pdo->prepare('SELECT * FROM event_log WHERE event_type = ?');
        $stmt->execute(['personal_signature_document_signed']);
        $entries = $stmt->fetchAll();
        $this->assertCount(1, $entries);
        $this->assertSame($account, (int) $entries[0]['user_account_id']);
        $context = json_decode((string) $entries[0]['context'], true);
        $this->assertSame('rental', $context['module']);
        $this->assertSame('signed_contract', $context['document_type']);
        $this->assertSame($final->id, $context['document_id']);
        $this->assertSame($booking->id, $context['owner_entity_id']);
        $this->assertSame('drawn_now', $context['origin']);
        $this->assertTrue($context['remembered']);

        // Every column as stored, never re-encoded: a context is JSON, which
        // may escape the slashes of a base64 string, and the slash-free
        // start of every base64 PNG is searched for as well.
        $everything = '';
        foreach ($this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $everything .= implode("\n", array_map(static fn(mixed $value): string => (string) $value, $row)) . "\n";
        }
        $this->assertStringNotContainsString('iVBORw0KGgo', $everything);
        $this->assertStringNotContainsString(base64_encode($signature->png->bytes()), $everything);
        $this->assertStringNotContainsString(base64_encode(self::signaturePng()), $everything);

        $audit = $this->pdo->prepare(
            "SELECT actor_user_account_id FROM entity_changes WHERE entity_type = 'rental_booking' AND entity_id = ? AND field_key = 'status_changed'"
        );
        $audit->execute([$booking->id]);
        $this->assertContains($account, array_map('intval', $audit->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /** The page added at the end names the account by its own name, « un gestionnaire » without one. */
    public function testTheAccountsOwnNameSignsTheAddedPage(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        (new UserAccountRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
            ->updateProfile($account, 'Marie', 'Dupont');

        $final = $this->service->countersign($booking, $this->asset(), $copy->id, $this->drawnNow($account, false), null, new \DateTimeImmutable());

        $path = $this->documents->readablePath($final);
        $this->assertIsString($path);
        $text = (string) preg_replace('/\s+/', ' ', (string) (new \Core\File\PdfTextExtractor())->extractText((string) file_get_contents($path)));
        $this->assertStringContainsString(' par Marie Dupont, le ', $text);
    }

    /**
     * A contract already signed carries its own copy of the signature
     * (issue #926, acceptance 7): replacing the account's signature, then
     * deleting it, changes not a byte of the file.
     */
    public function testReplacingOrDeletingTheSignatureLeavesASignedContractUntouched(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());
        $final = $this->service->countersign($booking, $this->asset(), $copy->id, $this->stored($account), null, new \DateTimeImmutable());
        // The stored blob, read afresh each time: a decrypted copy is made
        // once and would not see the file being rewritten.
        $path = $this->documents->storedPath($final);
        $this->assertIsString($path);
        $before = hash_file('sha256', $path);

        $other = imagecreatetruecolor(500, 150);
        imagefill($other, 0, 0, (int) imagecolorallocate($other, 255, 255, 255));
        ob_start();
        imagepng($other);
        $this->signatures->save($account, SignatureImage::fromBytes((string) ob_get_clean()), new \DateTimeImmutable());
        $this->assertSame($before, hash_file('sha256', $path));

        $this->signatures->delete($account);
        $this->assertFalse($this->signatures->has($account));
        $this->assertSame($before, hash_file('sha256', $path));
        $this->assertSame($final->id, $this->service->finalContract($booking->id)?->id);
    }

    // ── The signer is notified (issue #926, decision Q1) ────────────────

    /**
     * What the dispatched notification carried, recorded by a stub — or
     * the stub throws, when `$fails`.
     *
     * @param list<array{type: string, recipients: array<int, array{userAccountId: int, memberId: ?int}>, payload: array<string, mixed>}> $sent
     */
    private function notifications(array &$sent, bool $fails = false): NotificationService
    {
        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('dispatch')->willReturnCallback(
            function (string $type, array $recipients, array $payload) use (&$sent, $fails): void {
                if ($fails) {
                    throw new \RuntimeException('push gateway down for jeanne@example.be');
                }
                $sent[] = ['type' => $type, 'recipients' => $recipients, 'payload' => $payload];
            }
        );

        return $notifications;
    }

    /**
     * The account that signed — and only it — is told which document its
     * signature went on and when, on the application's clock, with a link
     * to the booking's Documents page: no renter, no tracking link.
     */
    public function testTheSigningAccountAloneIsToldWhichDocumentAndWhen(): void
    {
        $sent = [];
        $service = $this->buildService($this->notifications($sent));
        $booking = $this->booking();
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        $other = $this->account();
        $this->signatures->save($other, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());

        // 11:00 UTC is noon in Brussels in January.
        $service->countersign(
            $booking,
            $this->asset(),
            $copy->id,
            $this->drawnNow($account, false),
            null,
            new \DateTimeImmutable('2027-01-05 11:00:00', new \DateTimeZone('UTC'))
        );

        $this->assertCount(1, $sent, 'a copy received notifies nobody here, the countersignature once');
        $this->assertSame(RentalSignedContractService::SIGNED_NOTIFICATION, $sent[0]['type']);
        $this->assertSame('rental.document_signed', $sent[0]['type']);
        $this->assertSame([['userAccountId' => $account, 'memberId' => null]], $sent[0]['recipients']);
        $payload = $sent[0]['payload'];
        $this->assertSame('Contrat signé — Local Saint-Georges', $payload['title']);
        $this->assertSame(
            'Vous avez contresigné le contrat de LOC-K7Q2M4 avec votre signature, le 05/01/2027 à 12:00. '
                . 'Il est rangé dans les Documents de la réservation.',
            $payload['body']
        );
        $this->assertSame('/mes-locations/local-saint-georges/reservations/' . $booking->id . '/documents', $payload['url']);
        $everything = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Jeanne', $everything);
        $this->assertStringNotContainsString('jeanne@example.be', $everything);
        $this->assertStringNotContainsString('/locations/suivi', $everything);
    }

    /**
     * A notification that cannot be created is journaled with ids only and
     * takes nothing back: the contract is countersigned, filed and mailed.
     */
    public function testANotificationThatFailsIsJournaledAndTheCountersignatureStands(): void
    {
        $sent = [];
        $service = $this->buildService($this->notifications($sent, true));
        $booking = $this->booking();
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();

        $final = $service->countersign($booking, $this->asset(), $copy->id, $this->drawnNow($account, true), null, new \DateTimeImmutable());

        $this->assertSame($final->id, $service->finalContract($booking->id)?->id);
        $this->assertNotNull($final->sentAt, 'the renter still receives the signed contract');
        $this->assertTrue($this->signatures->has($account), 'the remembering stands with the countersignature');
        $stmt = $this->pdo->prepare('SELECT * FROM event_log WHERE event_type = ?');
        $stmt->execute(['rental_signer_notification_failed']);
        $entries = $stmt->fetchAll();
        $this->assertCount(1, $entries);
        $this->assertSame('warning', $entries[0]['level']);
        $this->assertSame($account, (int) $entries[0]['user_account_id']);
        $this->assertSame(
            ['booking_id' => $booking->id, 'document_id' => $final->id],
            json_decode((string) $entries[0]['context'], true)
        );
        $this->assertStringNotContainsString('jeanne', strtolower(json_encode($entries, JSON_THROW_ON_ERROR)));
    }

    /**
     * A notification that fails while the journal fails too: the second
     * error goes to the server's log, never up to countersign(), which
     * still mails the renter the contract that is signed.
     */
    public function testANotificationAndItsJournalLineBothFailingStillMailTheRenter(): void
    {
        $sent = [];
        $service = $this->buildService($this->notifications($sent, true));
        $booking = $this->booking();
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        $this->pdo->exec('DROP TABLE event_log');
        $log = (string) tempnam(sys_get_temp_dir(), 'notiflog');
        $previous = ini_set('error_log', $log);

        try {
            $final = $service->countersign($booking, $this->asset(), $copy->id, $this->drawnNow($account, false), null, new \DateTimeImmutable());
            $written = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertNotNull($final->sentAt, 'the renter still receives the signed contract');
        $this->assertStringContainsString(
            'a signer notification failed (RuntimeException) and so did its journal line',
            $written
        );
        $this->assertStringContainsString('booking #' . $booking->id . ', document #' . $final->id, $written);
        $this->assertStringNotContainsString('jeanne', strtolower($written));
    }

    /** The renter's e-mail failing does not keep the signer from being told. */
    public function testTheRentersEmailFailingStillNotifiesTheSigner(): void
    {
        $sent = [];
        $service = $this->buildService($this->notifications($sent));
        $booking = $this->booking();
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        $this->signedMailSucceeds = false;

        $final = $service->countersign($booking, $this->asset(), $copy->id, $this->drawnNow($account, false), null, new \DateTimeImmutable());

        $this->assertNull($final->sentAt);
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'rental_signed_contract_send_failed'")->fetchColumn()
        );
        $this->assertCount(1, $sent);
        $this->assertSame([['userAccountId' => $account, 'memberId' => null]], $sent[0]['recipients']);
    }

    /** A countersignature that fails signed nothing: nobody is told it did. */
    public function testACountersignatureThatFailsNotifiesNobody(): void
    {
        $sent = [];
        $service = $this->buildService($this->notifications($sent));
        $booking = $this->booking();
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $path = $this->documents->storedPath($copy);
        $this->assertIsString($path);
        unlink($path);

        try {
            $service->countersign($booking, $this->asset(), $copy->id, $this->drawnNow($this->account(), false), null, new \DateTimeImmutable());
            $this->fail('a copy whose file is gone cannot be countersigned');
        } catch (RentalException) {
        }

        $this->assertSame([], $sent);
    }

    /**
     * The renter's pages, kept, and ONE page added at the end — never a
     * signature placed on a page whose layout nobody here can know.
     */
    /**
     * A copy signed from a contract the booking has outgrown (#708, IT-20)
     * is answered by nobody — a page opened before the change still posts
     * its id, and a countersignature would file a contract on void terms.
     */
    public function testAReplacedCopyCanNeitherBeCountersignedNorRefused(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPdf(self::twoPagePdf()));
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());
        $this->documentRepository->markSuperseded([$copy->id], new \DateTimeImmutable());

        try {
            $this->service->countersign($booking, $this->asset(), $copy->id, $this->stored($account), null, new \DateTimeImmutable());
            $this->fail('a replaced copy was countersigned');
        } catch (RentalException $e) {
            $this->assertStringContainsString('remplacée', $e->getMessage());
        }
        try {
            $this->service->refuseCopy($booking, $this->asset(), $copy->id, 'Illisible.', null, new \DateTimeImmutable());
            $this->fail('a replaced copy was refused');
        } catch (RentalException $e) {
            $this->assertStringContainsString('remplacée', $e->getMessage());
        }

        $this->assertNull($this->service->finalContract($booking->id));
        $this->assertSame([], $this->mails);
    }

    public function testCountersigningAPdfKeepsItsPagesAndAddsOne(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPdf(self::twoPagePdf()));
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());

        // Opened first, and confirmed: what a host without Ghostscript
        // asks (#1532); with it, neither changes anything.
        $this->service->reviewFileOf($booking, $copy->id);
        $final = $this->service->countersign(
            $booking,
            $this->asset(),
            $copy->id,
            $this->stored($account),
            null,
            new \DateTimeImmutable('2027-01-05 12:00:00'),
            true
        );

        $this->assertSame(DocumentType::SIGNED_CONTRACT, $final->type);
        $path = $this->documents->readablePath($final);
        $this->assertIsString($path);
        $this->assertSame(3, self::pageCount($path));
        $this->assertSame($final->id, $this->service->finalContract($booking->id)?->id);
        $this->assertNull($this->service->pendingCopy($booking->id));

        // Mailed to the renter, and marked as gone.
        $this->assertSame('signed', $this->mails[0]['kind']);
        $this->assertNotNull($this->documentRepository->findById($final->id)?->sentAt);
    }

    public function testCountersigningAPhotoTurnsItIntoAPageAndAddsOne(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());

        $final = $this->service->countersign($booking, $this->asset(), $copy->id, $this->stored($account), null, new \DateTimeImmutable());

        $path = $this->documents->readablePath($final);
        $this->assertIsString($path);
        $this->assertSame(2, self::pageCount($path));
        // Signed by both parties: nothing left to send.
        $this->assertFalse($this->service->acceptsCopy($booking));
    }

    /**
     * A PDF of the kind a phone's scanner writes — its cross-references in
     * a stream, which this build of FPDI refuses — is rewritten once and
     * then countersigned: the renter's own page comes first, at its own
     * size, then the unit's.
     */
    public function testAPdfThisParserCannotReadAsItCameIsRewrittenThenCountersigned(): void
    {
        exec('which gs 2>/dev/null', $out, $exit);
        if ($exit !== 0) {
            $this->markTestSkipped('Ghostscript not available in this environment.');
        }
        $booking = $this->booking();
        $copy = $this->service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedFile(self::pdfWithACrossReferenceStream(), 'pdf', 'application/pdf')
        );
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());

        $final = $this->service->countersign(
            $booking,
            $this->asset(),
            $copy->id,
            $this->stored($account),
            null,
            new \DateTimeImmutable()
        );

        $path = $this->documents->readablePath($final);
        $this->assertIsString($path);
        $pdf = new Fpdi();
        $this->assertSame(2, $pdf->setSourceFile($path));
        $this->assertEqualsWithDelta(
            300 * 25.4 / 72,
            $pdf->getTemplateSize($pdf->importPage(1))['width'],
            0.5,
            'the first page is the renter\'s, at its own size'
        );
    }

    /**
     * A file that starts like a PDF but cannot be read must be refused, not
     * turned by Ghostscript into a blank page and countersigned as the
     * renter's contract (#1213). The copy is left exactly as it was — still
     * waiting for a decision — and no signed contract is filed.
     */
    public function testAnUnreadableCopyThatStartsLikeAPdfIsRefusedAndNothingIsFiled(): void
    {
        exec('which gs 2>/dev/null', $out, $exit);
        if ($exit !== 0) {
            $this->markTestSkipped('Ghostscript not available in this environment.');
        }
        $booking = $this->booking();
        $copy = $this->service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedFile("%PDF-1.7\nthis is not really a pdf, no xref, nothing\n", 'pdf', 'application/pdf')
        );
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());
        $documentsBefore = count($this->documentRepository->findForBooking($booking->id));

        try {
            $this->service->countersign(
                $booking,
                $this->asset(),
                $copy->id,
                $this->stored($account),
                null,
                new \DateTimeImmutable()
            );
            $this->fail('an unreadable copy must not be countersigned');
        } catch (RentalException $e) {
            // Ghostscript drew nothing: the copy waits for the manager's
            // browser (#1947), which cannot read it either.
            $this->assertStringContainsString("Ouvrez d'abord la copie reçue", $e->getMessage());
        }

        $this->assertNotNull($this->service->pendingCopy($booking->id), 'the copy still waits for a decision');
        $this->assertCount(
            $documentsBefore,
            $this->documentRepository->findForBooking($booking->id),
            'no signed contract may be filed'
        );
    }

    // ── What is reviewed is what is countersigned (#1532) ──────────────

    private static function requireGhostscript(): void
    {
        exec('which gs 2>/dev/null', $out, $exit);
        if ($exit !== 0) {
            self::markTestSkipped('Ghostscript not available in this environment.');
        }
    }

    /** A host where Ghostscript does not answer to the site's PHP. */
    private function withoutGhostscript(): RentalSignedContractService
    {
        $rewriter = new class ($this->storagePath . '/temp') extends PdfCompressor {
            public function ghostscriptAvailable(): bool
            {
                return false;
            }

            public function rewriteForImport(string $content): ?string
            {
                return null;
            }
        };

        return $this->buildService(null, null, $rewriter);
    }

    /**
     * Countersigned the way the page does: with the review copy it opened —
     * the one the copy has now (`review_file_id`, #1947).
     */
    private function countersignWithANewSignature(
        RentalBooking $booking,
        int $copyId,
        ?RentalSignedContractService $service = null,
        bool $reviewConfirmed = false
    ): \Modules\Rental\Document\RentalDocument {
        return ($service ?? $this->service)->countersign(
            $booking,
            $this->asset(),
            $copyId,
            $this->drawnNow($this->account(), false),
            null,
            new \DateTimeImmutable('2027-01-05 12:00:00'),
            $reviewConfirmed,
            $this->documentRepository->findById($copyId)?->reviewFileId
        );
    }

    private function pathOf(\Modules\Rental\Document\RentalDocument $document): string
    {
        $path = $this->documents->readablePath($document);
        $this->assertIsString($path);

        return $path;
    }

    private static function textOf(string $path): string
    {
        return (string) preg_replace(
            '/\s+/',
            ' ',
            (new \Smalot\PdfParser\Parser())->parseContent((string) file_get_contents($path))->getText()
        );
    }

    /**
     * The renter signed on screen, and the tool placed the signature as an
     * annotation — not even flagged for printing. FPDI alone dropped it:
     * the contract « signed by both parties » came out without the
     * renter's signature.
     */
    public function testASignaturePlacedAsAnAnnotationIsInTheCountersignedContract(): void
    {
        self::requireGhostscript();
        $booking = $this->booking();
        $copy = $this->service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve, Jeanne Martin'))
        );

        $final = $this->countersignWithANewSignature($booking, $copy->id);

        $text = self::textOf($this->pathOf($final));
        $this->assertStringContainsString('Signature du locataire', $text);
        $this->assertStringContainsString('Lu et approuve, Jeanne Martin', $text);
        $this->assertSame(2, self::pageCount($this->pathOf($final)));
    }

    public function testTheValueOfAFilledFormFieldIsInTheCountersignedContract(): void
    {
        self::requireGhostscript();
        $booking = $this->booking();
        $copy = $this->service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::filledFormField('Jeanne Formulaire'))
        );

        $final = $this->countersignWithANewSignature($booking, $copy->id);

        $this->assertStringContainsString('Jeanne Formulaire', self::textOf($this->pathOf($final)));
    }

    /**
     * The audit's file: the page says 50, a box over it says 500. The
     * manager opens the copy — its review copy, made then — and the
     * contract signed by both parties shows exactly what they saw, which
     * is what a screen showed of the renter's file. The file the renter
     * sent is kept as it came.
     */
    public function testThePriceUnderABoxIsCountersignedAsTheManagerSawIt(): void
    {
        self::requireGhostscript();
        $booking = $this->booking();
        $sent = \Tests\AnnotatedPdf::priceUnderABox();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPdf($sent));

        $opened = $this->service->reviewFileOf($booking, $copy->id);
        $this->assertNotSame($copy->fileId, $opened, 'the manager never opens the file as it came');
        $this->assertSame($opened, $this->service->reviewFileOf($booking, $copy->id), 'made once, then kept');
        $reviewPath = $this->documents->readableFilePath($opened);
        $this->assertIsString($reviewPath);
        $reviewed = (string) hash_file('sha256', $reviewPath);
        $record = $this->fileRepository->findById($opened);
        $this->assertSame('rental_document', $record?->ownerType, 'guarded like every document of the booking');
        $this->assertSame($booking->id, $record?->ownerId);
        $this->assertTrue($this->documentRepository->findById($copy->id)?->reviewFlattened);

        $final = $this->countersignWithANewSignature($booking, $copy->id);

        $finalPath = $this->pathOf($final);
        $this->assertStringContainsString('500,00 EUR', self::textOf($finalPath));
        $shown = \Tests\AnnotatedPdf::pixelsOf($this->pathOf($copy));
        $this->assertNotNull($shown);
        // The review copy shows what a screen showed, and the countersigned page the same.
        $this->assertSame($shown, \Tests\AnnotatedPdf::pixelsOf($reviewPath));
        $this->assertSame($shown, \Tests\AnnotatedPdf::pixelsOf($finalPath));
        $this->assertSame($reviewed, hash_file('sha256', $reviewPath), 'the review copy assembled is the one opened');
        $this->assertSame($opened, $this->documentRepository->findById($copy->id)?->reviewFileId);
        $this->assertSame($sent, file_get_contents($this->pathOf($copy)), 'the renter\'s file stays as it came');
    }

    /**
     * Opening a photo opens the photo: there is nothing to draw in, and
     * nothing is made.
     */
    public function testOpeningAPhotoOpensThePhotoItself(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPhoto());

        $this->assertSame($copy->fileId, $this->service->reviewFileOf($booking, $copy->id));
        $this->assertNull($this->documentRepository->findById($copy->id)?->reviewFileId);
        $this->assertNull($this->withoutGhostscript()->reviewConfirmation($copy));
    }

    /**
     * The added page says what the unit countersigns: the contract sent,
     * its version and day, its total, deposit and security deposit, and
     * both files' SHA-256 — the photo of a paper copy, the common case,
     * gets the same page. The journal line carries the SHA-256 of the
     * contract as filed.
     */
    public function testTheAddedPageSaysWhatTheUnitCountersignsAndTheJournalItsFingerprint(): void
    {
        $booking = $this->booking(
            true,
            new \Modules\Rental\Pricing\PriceQuote([], 45000, 3, 20, 1, \Modules\Rental\Pricing\BillingUnit::PER_NIGHT),
            new PaymentSettings(
                depositMode: \Modules\Rental\Payment\DepositMode::FIXED,
                depositAmountCents: 15000,
                securityDepositEnabled: true,
                securityDepositAmountCents: 20000
            )
        );
        $contract = $this->service->sentContract($booking->id);
        $this->assertNotNull($contract);
        $photo = self::photo();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile($photo, 'jpg', 'image/jpeg'));

        $final = $this->countersignWithANewSignature($booking, $copy->id);

        $path = $this->pathOf($final);
        $text = self::textOf($path);
        $this->assertStringContainsString('Contrat contresigné : version 1, envoyée le 02/01/2027.', $text);
        $this->assertStringContainsString('Prix total : 450,00 €.', $text);
        $this->assertStringContainsString('Acompte : 150,00 €.', $text);
        $this->assertStringContainsString('Caution : 200,00 €.', $text);
        $this->assertStringContainsString('Empreinte SHA-256 du contrat envoyé (version 1) :', $text);
        $this->assertStringContainsString((string) hash_file('sha256', $this->pathOf($contract)), $text);
        $this->assertStringContainsString('Empreinte SHA-256 du fichier reçu du locataire :', $text);
        $this->assertStringContainsString(hash('sha256', $photo), $text);
        $this->assertSame(2, self::pageCount($path), 'a photo is still one page, and the unit\'s');

        $line = $this->pdo
            ->query("SELECT context FROM event_log WHERE event_type = 'personal_signature_document_signed'")
            ->fetchColumn();
        $context = json_decode((string) $line, true);
        $this->assertSame(hash_file('sha256', $path), $context['document_sha256'] ?? null);
    }

    /**
     * A copy answers the contract it was signed from: the page names that
     * contract's version and the figures it printed — a later version
     * included, as a replacement contract is (#927).
     */
    public function testTheAddedPageNamesTheContractTheCopyAnswers(): void
    {
        $booking = $this->booking(
            true,
            new \Modules\Rental\Pricing\PriceQuote([], 30000, 3, 20, 1, \Modules\Rental\Pricing\BillingUnit::PER_NIGHT)
        );
        $second = $this->documents->generate(
            $booking,
            $this->asset(),
            DocumentType::CONTRACT,
            new PaymentSettings(depositMode: \Modules\Rental\Payment\DepositMode::FIXED, depositAmountCents: 9900)
        );
        $this->documents->markSent($second->id, new \DateTimeImmutable('2027-01-03 09:00:00'));
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPhoto());
        $this->assertSame($second->id, $copy->contractDocumentId);

        $text = self::textOf($this->pathOf($this->countersignWithANewSignature($booking, $copy->id)));

        $this->assertStringContainsString('Contrat contresigné : version 2, envoyée le 03/01/2027.', $text);
        $this->assertStringContainsString('Prix total : 300,00 €.', $text);
        $this->assertStringContainsString('Acompte : 99,00 €.', $text);
        $this->assertStringNotContainsString('Caution', $text, 'a figure the contract did not print is not invented');
        $this->assertStringContainsString('Empreinte SHA-256 du contrat envoyé (version 2) :', $text);
        $this->assertStringContainsString((string) hash_file('sha256', $this->pathOf($second)), $text);
    }

    /**
     * No Ghostscript on the host (#1947): the copy is flattened in the
     * manager's browser. Until it is, nothing opens it on the server and
     * nothing countersigns it; once the browser's copy is kept, it is the
     * one opened, flattened, and countersigned once the manager confirms
     * they compared it with the copy received: its pages are bytes a
     * browser sent, which the server cannot check against the renter's.
     */
    public function testWithoutGhostscriptTheBrowsersFlatteningIsReviewedAndCountersigned(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve, Jeanne Martin'))
        );
        $this->assertNull($service->reviewConfirmation($copy));
        $this->assertSame(['pdf' => true, 'reviewFileId' => null, 'flattened' => false], $service->reviewState($copy));

        $prepared = $service->prepareForReview($booking, $copy->id);
        $this->assertSame(
            [
                'state' => 'browser',
                'fileId' => null,
                'flattened' => false,
                'confirmation' => null,
                'originalFileId' => $copy->fileId,
            ],
            $prepared
        );
        try {
            $service->reviewFileOf($booking, $copy->id);
            $this->fail('a copy only the browser can flatten was opened on the server');
        } catch (RentalException $e) {
            $this->assertStringContainsString('préparée dans votre navigateur', $e->getMessage());
        }
        try {
            $this->countersignWithANewSignature($booking, $copy->id, $service, true);
            $this->fail('a copy nobody prepared was countersigned');
        } catch (RentalException $e) {
            $this->assertStringContainsString("Ouvrez d'abord la copie reçue", $e->getMessage());
        }
        $this->assertNull($this->documentRepository->findById($copy->id)?->reviewFileId);

        $kept = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('Lu et approuve, Jeanne Martin')
        );
        $this->assertSame('ready', $kept['state']);
        $this->assertTrue($kept['flattened']);
        $fresh = $this->documentRepository->findById($copy->id);
        $this->assertNotNull($fresh);
        $this->assertSame($kept['fileId'], $fresh->reviewFileId);
        $this->assertTrue($fresh->reviewFlattened);
        $this->assertSame(RentalSignedContractService::REVIEW_BROWSER, $fresh->reviewSource);
        $this->assertSame(RentalSignedContractService::CONFIRM_BROWSER, $kept['confirmation']);
        $this->assertSame(RentalSignedContractService::CONFIRM_BROWSER, $service->reviewConfirmation($fresh));
        $this->assertSame(
            $kept['fileId'],
            $service->reviewFileOf($booking, $copy->id),
            'the browser\'s copy is the one opened'
        );
        $reviewPath = $this->documents->readableFilePath($kept['fileId']);
        $this->assertIsString($reviewPath);
        $this->assertStringContainsString('Lu et approuve', self::textOf($reviewPath));
        $this->assertSame([], $this->mails, 'nothing was sent');

        try {
            $service->countersign(
                $booking,
                $this->asset(),
                $copy->id,
                $this->drawnNow($this->account(), false),
                null,
                new \DateTimeImmutable('2027-01-05 12:00:00'),
                false,
                $kept['fileId']
            );
            $this->fail('pages a browser drew were countersigned unconfirmed');
        } catch (RentalException $e) {
            $this->assertStringContainsString('copie préparée par votre navigateur', $e->getMessage());
        }
        $this->assertSame([], $this->mails, 'nothing was sent');

        $final = $service->countersign(
            $booking,
            $this->asset(),
            $copy->id,
            $this->drawnNow($this->account(), false),
            null,
            new \DateTimeImmutable('2027-01-05 12:00:00'),
            true,
            $kept['fileId']
        );

        $text = self::textOf($this->pathOf($final));
        $this->assertStringContainsString('Lu et approuve, Jeanne Martin', $text);
        $this->assertStringContainsString("telle qu'un écran l'affiche", $text);
        $this->assertSame('signed', $this->mails[0]['kind']);
        $original = $this->documentRepository->findById($copy->id)?->fileId;
        $this->assertSame($copy->fileId, $original, 'the original is kept');
        $journal = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'rental_signed_copy_flattened_in_browser'"
        )->fetchAll();
        $this->assertCount(1, $journal);
        $context = json_decode((string) $journal[0]['context'], true);
        $this->assertSame(
            ['booking_id', 'document_id', 'review_file_id', 'review_sha256'],
            array_keys($context),
            'ids and a hash, never the contract'
        );
    }

    /**
     * Both engines failed (#1947, the maintainer's decision): the manager may
     * still countersign the pages without their annotations — never
     * automatically, only by choosing it, and only once they confirm it in
     * words saying both engines failed.
     */
    public function testWhenBothEnginesFailThePagesAreCountersignedOnlyByChoiceAndConfirmed(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve, Jeanne Martin'))
        );

        $pages = $service->prepareForReview($booking, $copy->id, true);
        $this->assertSame('ready', $pages['state']);
        $this->assertFalse($pages['flattened']);
        $reviewPath = $this->documents->readableFilePath((int) $pages['fileId']);
        $this->assertIsString($reviewPath);
        $this->assertStringNotContainsString('Lu et approuve', self::textOf($reviewPath), 'what the manager sees');
        $fresh = $this->documentRepository->findById($copy->id);
        $this->assertNotNull($fresh);
        $this->assertSame(RentalSignedContractService::REVIEW_PAGES, $fresh->reviewSource);
        $this->assertSame(RentalSignedContractService::CONFIRM_PAGES, $service->reviewConfirmation($fresh));
        $this->assertSame(
            ['pdf' => true, 'reviewFileId' => $pages['fileId'], 'flattened' => false],
            $service->reviewState($fresh)
        );
        $this->assertSame($pages, $service->prepareForReview($booking, $copy->id), 'kept, not made again');

        try {
            $this->countersignWithANewSignature($booking, $copy->id, $service);
            $this->fail('an unconfirmed copy was countersigned');
        } catch (RentalException $e) {
            $this->assertStringContainsString('ni le serveur ni votre navigateur', $e->getMessage());
        }
        $this->assertNull($service->finalContract($booking->id));
        $this->assertSame([], $this->mails, 'nothing was sent');

        $final = $this->countersignWithANewSignature($booking, $copy->id, $service, true);

        $text = self::textOf($this->pathOf($final));
        $this->assertStringContainsString('Signature du locataire', $text);
        $this->assertStringContainsString('sans ses annotations ni ses champs de formulaire', $text);
    }

    /**
     * The pages kept without their annotations are not the last word: the
     * browser flattening them afterwards replaces them, the file they had
     * goes, and a page that opened the unflattened ones cannot countersign
     * the new copy unseen.
     */
    public function testABrowserFlatteningReplacesThePagesAndTheCountersignatureFollowsTheCopyOpened(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Jeanne Martin'))
        );
        $pages = $service->prepareForReview($booking, $copy->id, true);
        $files = $this->storedFileCount();

        $kept = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('Jeanne Martin')
        );

        $this->assertNotSame($pages['fileId'], $kept['fileId']);
        $this->assertTrue($kept['flattened']);
        $this->assertSame($files, $this->storedFileCount(), 'the unflattened pages\' file went with them');
        try {
            $service->countersign(
                $booking,
                $this->asset(),
                $copy->id,
                $this->drawnNow($this->account(), false),
                null,
                new \DateTimeImmutable('2027-01-05 12:00:00'),
                true,
                (int) $pages['fileId']
            );
            $this->fail('a copy replaced since the page opened it was countersigned');
        } catch (RentalException $e) {
            $this->assertStringContainsString("a changé depuis que vous l'avez ouverte", $e->getMessage());
        }
        $this->assertNull($service->finalContract($booking->id));
    }

    /**
     * A flattened review copy already kept — Ghostscript's, or another
     * manager's browser's — is never replaced by a second flattening, nor
     * by the pages without their annotations: the later file goes.
     */
    public function testAFlattenedReviewCopyIsKeptAgainstALaterOne(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Jeanne Martin'))
        );
        $first = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('A')
        );
        $files = $this->storedFileCount();

        $second = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('B')
        );
        $pages = $service->prepareForReview($booking, $copy->id, true);

        $this->assertSame($first, $second);
        $this->assertSame($first, $pages);
        $this->assertSame($files, $this->storedFileCount(), 'nothing more is kept');
    }

    /**
     * A review copy made unflattened before #1947 — a host without
     * Ghostscript imported the pages silently — is not reused as if it were
     * complete, nor countersigned: the copy is prepared again, and the
     * browser's flattening replaces it.
     */
    public function testAnUnflattenedReviewCopyFromBeforeIsPreparedAgain(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Jeanne Martin'))
        );
        $old = $this->documents->storeReviewCopy(self::twoPagePdf(), 'copie-relue-' . $copy->id . '.pdf', $booking->id);
        $this->documentRepository->setReview($copy->id, $old, false);
        $legacy = $this->documentRepository->findById($copy->id);
        $this->assertNotNull($legacy);
        $this->assertNull($legacy->reviewSource);

        $this->assertNull($service->reviewConfirmation($legacy));
        $this->assertSame(['pdf' => true, 'reviewFileId' => null, 'flattened' => false], $service->reviewState($legacy));
        $this->assertSame('browser', $service->prepareForReview($booking, $copy->id)['state']);
        try {
            $this->countersignWithANewSignature($booking, $copy->id, $service, true);
            $this->fail('a review copy from before #1947 was countersigned');
        } catch (RentalException $e) {
            $this->assertStringContainsString('doit être préparée à nouveau', $e->getMessage());
        }

        $kept = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('Jeanne Martin')
        );

        $this->assertNotSame($old, $kept['fileId']);
        $this->assertNull($this->documents->readableFilePath($old), 'the old review copy is gone');
    }

    /**
     * What a browser sends back is untrusted: a copy no longer waiting, a
     * file other than the one it was given, bytes that are not a PDF, that
     * keep a layer, that weigh more than a signed contract may, or that
     * FPDI cannot import are refused, and nothing is kept.
     */
    public function testABrowsersFlatteningIsRefusedWhenItCannotBeTrustedAsAPdfOfThisCopy(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Jeanne Martin'))
        );
        $files = $this->storedFileCount();
        $flattened = \Tests\AnnotatedPdf::signatureFlattened('Jeanne Martin');

        $refusals = [
            'another file' => [$copy->fileId + 1000, $flattened, 'La copie reçue a changé'],
            'not a PDF' => [$copy->fileId, 'GIF89a not a pdf', "n'est pas exploitable"],
            'a layer kept' => [$copy->fileId, \Tests\AnnotatedPdf::layers('cache', 'affiche'), "n'est pas exploitable"],
            // Read as objects since #1955: an annotation left, which FPDI
            // would drop, means the worker did not do its work.
            'an annotation kept' => [$copy->fileId, \Tests\AnnotatedPdf::signatureAsAnnotation('X'), "n'est pas exploitable"],
            'too heavy' => [$copy->fileId, $flattened . str_repeat(' ', RentalSignedContractService::MAX_SIGNED_CONTRACT_BYTES), "n'est pas exploitable"],
            'unreadable' => [$copy->fileId, "%PDF-1.7\nnothing here\n", "n'est pas exploitable"],
        ];
        foreach ($refusals as $case => [$fileId, $bytes, $message]) {
            try {
                $service->keepBrowserReview($booking, $copy->id, $fileId, $bytes);
                $this->fail($case . ': kept');
            } catch (RentalException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $case);
            }
        }
        $this->assertSame($files, $this->storedFileCount());
        $this->assertNull($this->documentRepository->findById($copy->id)?->reviewFileId);

        $service->refuseCopy($booking, $this->asset(), $copy->id, 'Page 2 non signée.', null, new \DateTimeImmutable());
        try {
            $service->keepBrowserReview($booking, $copy->id, $copy->fileId, $flattened);
            $this->fail('a refused copy took a review copy');
        } catch (RentalException $e) {
            $this->assertStringContainsString('déjà reçu une réponse', $e->getMessage());
        }
    }

    /** A photo or a scan is reviewed as it came: nothing to prepare, nothing a browser may replace. */
    public function testAPhotoCopyIsReadyAsItCameAndTakesNoBrowserReview(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedPhoto());

        $this->assertSame(
            [
                'state' => 'ready',
                'fileId' => $copy->fileId,
                'flattened' => true,
                'confirmation' => null,
                'originalFileId' => $copy->fileId,
            ],
            $service->prepareForReview($booking, $copy->id)
        );
        $this->assertFalse($service->reviewState($copy)['pdf']);
        try {
            $service->keepBrowserReview($booking, $copy->id, $copy->fileId, \Tests\AnnotatedPdf::signatureFlattened('X'));
            $this->fail('a photo took a browser review');
        } catch (RentalException $e) {
            $this->assertStringContainsString("n'est pas un PDF", $e->getMessage());
        }
    }

    /**
     * Every way a copy arrives ends in the same review (#1947): the renter's
     * page (receiveCopy) above, and a manager filing one — uploaded on
     * Documents, or an e-mail attachment re-classed as the renter's copy,
     * both through fileCopyFromManager().
     */
    public function testACopyAManagerFiledIsFlattenedInTheBrowserAsTheRentersOwn(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $this->documentRepository->findById($service->fileCopyFromManager(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Jeanne Martin')),
            null,
            false,
            null
        ));
        $this->assertNotNull($copy);

        $this->assertSame('browser', $service->prepareForReview($booking, $copy->id)['state']);
        $kept = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('Jeanne Martin')
        );
        $this->assertTrue($kept['flattened']);
        $final = $this->countersignWithANewSignature($booking, $copy->id, $service, true);
        $this->assertStringContainsString('Jeanne Martin', self::textOf($this->pathOf($final)));
    }

    /**
     * With Ghostscript, nothing is asked: the review copy is made at the
     * countersignature when nobody opened the copy before.
     */
    public function testWithGhostscriptAPdfCopyNeedsNoConfirmation(): void
    {
        self::requireGhostscript();
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPdf(self::twoPagePdf()));

        $this->assertNull($this->service->reviewConfirmation($copy));
        $this->countersignWithANewSignature($booking, $copy->id);

        $this->assertNotNull($this->documentRepository->findById($copy->id)?->reviewFileId);
        $this->assertStringContainsString(
            "telle qu'un écran l'affiche",
            self::textOf($this->pathOf($this->service->finalContract($booking->id) ?? $copy))
        );
    }

    /**
     * A PdfCompressor that does something to the copy while the review copy
     * is being made — between the read of the copy and its link (#1532).
     */
    private function rewriterThatMeanwhile(\Closure $meanwhile): PdfCompressor
    {
        return new class ($this->storagePath . '/temp', $meanwhile) extends PdfCompressor {
            public function __construct(string $temp, private \Closure $meanwhile)
            {
                parent::__construct($temp);
            }

            public function ghostscriptAvailable(): bool
            {
                return true;
            }

            public function rewriteForImport(string $content): ?string
            {
                ($this->meanwhile)();

                return $content;
            }
        };
    }

    /** The review files on disk and in `files`, beyond the copy's own. */
    private function storedFileCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn();
    }

    /**
     * The copy moved to another booking while its review copy was made
     * (an e-mail re-filed, RentalCommunicationService): the file, stored
     * for the booking the copy had, is linked owned by the one it has now.
     */
    public function testAReviewCopyMadeWhileItsCopyMovedBelongsToTheCopysNewBooking(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPdf(self::twoPagePdf()));
        $service = $this->buildService(null, null, $this->rewriterThatMeanwhile(
            fn() => $this->documentRepository->moveToBooking($copy->id, 999)
        ));

        $review = $service->reviewFileOf($booking, $copy->id);

        $this->assertSame($review, $this->documentRepository->findById($copy->id)?->reviewFileId);
        $this->assertSame(999, $this->fileRepository->findById($review)?->ownerId);
    }

    /**
     * A review made while the copy was answered (#1947, review of #1952):
     * another manager countersigned the pages without their annotations
     * while Ghostscript worked. The late flattened copy must not replace
     * the one the countersignature was made from, nor delete its file.
     */
    public function testAReviewCopyFinishedAfterTheCountersignatureLeavesItsReviewAlone(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve'))
        );
        $other = $this->withoutGhostscript();
        $meanwhile = function () use ($other, $booking, $copy): void {
            $other->prepareForReview($booking, $copy->id, true);
            $this->countersignWithANewSignature($booking, $copy->id, $other, true);
        };
        $late = $this->buildService(null, null, $this->rewriterThatMeanwhile($meanwhile));

        try {
            $late->reviewFileOf($booking, $copy->id);
            $this->fail('a review copy replaced the one a countersignature was made from');
        } catch (RentalException $e) {
            $this->assertStringContainsString('déjà reçu une réponse', $e->getMessage());
        }

        $kept = $this->documentRepository->findById($copy->id);
        $this->assertNotNull($kept?->reviewFileId);
        $this->assertSame(RentalSignedContractService::REVIEW_PAGES, $kept->reviewSource);
        $this->assertNotNull($this->documents->readableFilePath($kept->reviewFileId), 'its file is still there');
    }

    /**
     * « Contresigner sans les annotations » is offered after any failure,
     * a network one included (review of #1952): where Ghostscript draws the
     * copy, the last resort keeps its drawing, never the bare pages.
     */
    public function testTheLastResortStillLetsGhostscriptDrawTheCopy(): void
    {
        $service = $this->buildService(null, null, $this->rewriterThatMeanwhile(static function (): void {
        }));
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve'))
        );

        $prepared = $service->prepareForReview($booking, $copy->id, true);

        $this->assertTrue($prepared['flattened']);
        $this->assertSame(
            RentalSignedContractService::REVIEW_GHOSTSCRIPT,
            $this->documentRepository->findById($copy->id)?->reviewSource
        );
    }

    /**
     * The browser's pages are kept only where the server cannot draw its
     * own (review of #1952): posted to a host where Ghostscript draws the
     * copy, they are set aside for Ghostscript's.
     */
    public function testABrowserCopyIsNotKeptWhereGhostscriptDrawsTheCopy(): void
    {
        $service = $this->buildService(null, null, $this->rewriterThatMeanwhile(static function (): void {
        }));
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve'))
        );
        $before = $this->storedFileCount();

        $kept = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('Lu et approuve')
        );

        $this->assertTrue($kept['flattened']);
        $fresh = $this->documentRepository->findById($copy->id);
        $this->assertSame(RentalSignedContractService::REVIEW_GHOSTSCRIPT, $fresh?->reviewSource);
        $this->assertSame($fresh->reviewFileId, $kept['fileId']);
        $this->assertSame($before + 1, $this->storedFileCount(), 'the bytes posted are not stored');
    }

    /**
     * A browser's copy with a page less than the original — a worker that
     * dropped one, or a POST made without the worker — is refused on the
     * server, whatever the page's script checked.
     */
    public function testABrowserCopyWithAPageMissingIsRefused(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedPdf(self::twoPagePdf()));

        try {
            $service->keepBrowserReview(
                $booking,
                $copy->id,
                $copy->fileId,
                \Tests\AnnotatedPdf::signatureFlattened('Lu et approuve')
            );
            $this->fail('a copy with a page missing was kept');
        } catch (RentalException $e) {
            $this->assertStringContainsString('même nombre de pages', $e->getMessage());
        }
        $this->assertNull($this->documentRepository->findById($copy->id)?->reviewFileId);
    }

    /**
     * A browser's copy whose page is not the original's size — a Letter
     * page for an A4 one — is refused on the server (#1955), whatever the
     * worker checked.
     */
    public function testABrowserCopyWithAPageResizedIsRefused(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('X')));
        $letter = new \FPDF('P', 'pt', [612, 792]);
        $letter->AddPage();

        try {
            $service->keepBrowserReview($booking, $copy->id, $copy->fileId, (string) $letter->Output('S'));
            $this->fail('a copy with a page resized was kept');
        } catch (RentalException $e) {
            $this->assertStringContainsString("La page 1 de la copie préparée par votre navigateur n'a pas les dimensions", $e->getMessage());
        }
        $this->assertNull($this->documentRepository->findById($copy->id)?->reviewFileId);
    }

    /**
     * A PDF beyond what a contract can be (#1955) is refused with the
     * limits named, on the path the manager takes when nothing could draw
     * its annotations: its pages as they are.
     */
    public function testAPdfBeyondAHundredPagesIsRefusedWithTheLimitsNamed(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $long = new \FPDF();
        for ($i = 0; $i <= \Modules\Rental\Document\CountersignedContract::MAX_PAGES; $i++) {
            $long->AddPage();
        }
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedPdf((string) $long->Output('S')));

        try {
            $service->prepareForReview($booking, $copy->id, true);
            $this->fail('a copy beyond the limits was prepared');
        } catch (RentalException $e) {
            $this->assertStringContainsString('100 pages au plus, de 3 m de côté au plus', $e->getMessage());
        }
        $this->assertNull($this->documentRepository->findById($copy->id)?->reviewFileId);
    }

    /**
     * A browser's copy beyond what a contract can be is refused with the
     * limits named, before its pages are searched for active content: the
     * bytes are the client's, and a 20 MB PDF can hold far more pages than
     * any contract.
     */
    public function testABrowserCopyBeyondAHundredPagesIsRefusedWithTheLimitsNamed(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedPdf(self::twoPagePdf()));
        $long = new \FPDF();
        for ($i = 0; $i <= \Modules\Rental\Document\CountersignedContract::MAX_PAGES; $i++) {
            $long->AddPage();
        }

        try {
            $service->keepBrowserReview($booking, $copy->id, $copy->fileId, (string) $long->Output('S'));
            $this->fail('a browser copy beyond the limits was kept');
        } catch (RentalException $e) {
            $this->assertStringContainsString('100 pages au plus, de 3 m de côté au plus', $e->getMessage());
        }
        $this->assertNull($this->documentRepository->findById($copy->id)?->reviewFileId);
    }

    /**
     * Ghostscript finished drawing the copy after the manager chose the
     * pages without their annotations (review of #1952): its copy does not
     * replace them, so a form that posts no review id cannot countersign
     * a copy nobody opened.
     */
    public function testGhostscriptFinishingLateDoesNotReplaceThePagesTheManagerChose(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve'))
        );
        $other = $this->withoutGhostscript();
        $pages = null;
        $meanwhile = function () use ($other, $booking, $copy, &$pages): void {
            $pages = $other->prepareForReview($booking, $copy->id, true);
        };
        $late = $this->buildService(null, null, $this->rewriterThatMeanwhile($meanwhile));

        $answer = $late->prepareForReview($booking, $copy->id);

        $this->assertIsArray($pages);
        $this->assertSame($pages['fileId'], $answer['fileId']);
        $this->assertFalse($answer['flattened']);
        $kept = $this->documentRepository->findById($copy->id);
        $this->assertSame(RentalSignedContractService::REVIEW_PAGES, $kept?->reviewSource);
        $this->assertSame($pages['fileId'], $kept->reviewFileId);
    }

    /**
     * The browser's copy, or the pages without their annotations, are
     * countersigned only from the page that opened them: a form loaded
     * before they were prepared posts no review id, and is refused.
     */
    public function testACopyTheBrowserPreparedIsNotCountersignedFromAFormThatNeverSawIt(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve'))
        );
        $kept = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('Lu et approuve')
        );

        try {
            $service->countersign(
                $booking,
                $this->asset(),
                $copy->id,
                $this->drawnNow($this->account(), false),
                null,
                new \DateTimeImmutable('2027-01-05 12:00:00'),
                false,
                null
            );
            $this->fail('a copy the browser prepared was countersigned from a form that never saw it');
        } catch (RentalException $e) {
            $this->assertStringContainsString('a changé depuis que vous l\'avez ouverte', $e->getMessage());
        }
        $this->assertNull($service->finalContract($booking->id));

        $this->assertSame($kept['fileId'], $this->documentRepository->findById($copy->id)?->reviewFileId);
        $this->countersignWithANewSignature($booking, $copy->id, $service, true);
        $this->assertNotNull($service->finalContract($booking->id));
    }

    /**
     * A review copy whose file is gone is no review copy: the step offers
     * to prepare it again rather than a link that leads nowhere.
     */
    public function testAReviewCopyWhoseFileIsGoneIsPreparedAgain(): void
    {
        $service = $this->withoutGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve'))
        );
        $kept = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('Lu et approuve')
        );
        $file = $this->fileRepository->findById($kept['fileId']);
        $this->assertNotNull($file);
        unlink($this->storagePath . '/' . $file->relativePath);
        $this->documents->releaseReadablePaths();

        $fresh = $this->documentRepository->findById($copy->id);
        $this->assertNotNull($fresh);
        $this->assertSame(['pdf' => true, 'reviewFileId' => null, 'flattened' => false], $service->reviewState($fresh));
        $this->assertSame('browser', $service->prepareForReview($booking, $copy->id)['state']);
    }

    /** A copy gone meanwhile is refused, and the file made for it removed. */
    public function testAReviewCopyWhoseCopyIsGoneMeanwhileIsRefusedAndRemoved(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPdf(self::twoPagePdf()));
        $files = $this->storedFileCount();
        $onDisk = count(glob($this->storagePath . '/rental/documents/*') ?: []);
        $service = $this->buildService(null, null, $this->rewriterThatMeanwhile(
            fn() => $this->documentRepository->delete($copy->id)
        ));

        try {
            $service->reviewFileOf($booking, $copy->id);
            $this->fail('a review copy was linked to a copy that is gone');
        } catch (RentalException $e) {
            $this->assertStringContainsString("Cette copie n'existe pas", $e->getMessage());
        }

        $this->assertSame($files, $this->storedFileCount());
        $this->assertCount($onDisk, glob($this->storagePath . '/rental/documents/*') ?: []);
    }

    /** A link the database refuses removes the file made for it. */
    public function testAReviewCopyWhoseLinkFailsIsRemoved(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPdf(self::twoPagePdf()));
        $files = $this->storedFileCount();
        $onDisk = count(glob($this->storagePath . '/rental/documents/*') ?: []);
        $this->pdo->exec(
            'CREATE TRIGGER refuse_review BEFORE UPDATE OF review_file_id ON rental_documents'
                . " BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );
        $service = $this->buildService(null, null, $this->rewriterThatMeanwhile(static function (): void {
        }));

        try {
            $service->reviewFileOf($booking, $copy->id);
            $this->fail('the refused link was not reported');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('refused', $e->getMessage());
        }

        $this->assertSame($files, $this->storedFileCount());
        $this->assertCount($onDisk, glob($this->storagePath . '/rental/documents/*') ?: []);
        $this->assertNull($this->documentRepository->findById($copy->id)?->reviewFileId);
    }

    /**
     * Ghostscript on the host, failing on this file: a non-zero exit, its
     * timeout, « no page processed » — `rewriteForImport()` answers null.
     */
    private function failingGhostscript(): RentalSignedContractService
    {
        $rewriter = new class ($this->storagePath . '/temp') extends PdfCompressor {
            public function ghostscriptAvailable(): bool
            {
                return true;
            }

            public function rewriteForImport(string $content): ?string
            {
                return null;
            }
        };

        return $this->buildService(null, null, $rewriter);
    }

    /**
     * #1913: a file Ghostscript ran out of time on is not handed to it again
     * — the next opening goes straight to the manager's browser.
     */
    public function testAFileGhostscriptRanOutOfTimeOnIsNotRunAgain(): void
    {
        $rewriter = $this->timingOutGhostscript();
        $service = $this->buildService(null, null, $rewriter);
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve, Jeanne Martin'))
        );

        $this->assertSame('browser', $service->prepareForReview($booking, $copy->id)['state']);
        $this->assertSame('browser', $service->prepareForReview($booking, $copy->id)['state']);

        $this->assertSame(1, $rewriter->runs);
        $fresh = $this->documentRepository->findById($copy->id);
        $this->assertTrue($fresh?->ghostscriptTimedOut);
        $this->assertNull($fresh->reviewSource);
    }

    /**
     * #1995: the browser's review copy says who drew it and nothing about
     * Ghostscript — its file gone, the original is still not run again.
     */
    public function testTheTimeoutMarkSurvivesTheBrowserReviewThatFollows(): void
    {
        $rewriter = $this->timingOutGhostscript();
        $service = $this->buildService(null, null, $rewriter);
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve'))
        );
        $service->prepareForReview($booking, $copy->id);
        $this->keepBrowserReviewThenLoseItsFile($service, $booking, $copy);

        $this->assertSame('browser', $service->prepareForReview($booking, $copy->id)['state']);

        $this->assertSame(1, $rewriter->runs);
        $this->assertSame(
            RentalSignedContractService::REVIEW_BROWSER,
            $this->documentRepository->findById($copy->id)?->reviewSource
        );
    }

    /** A row written before #1995 holds the mark in `review_source`: it keeps it through a review. */
    public function testAnOlderTimeoutMarkIsHonouredAndCarriedOver(): void
    {
        $rewriter = $this->timingOutGhostscript();
        $service = $this->buildService(null, null, $rewriter);
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve'))
        );
        $this->pdo->prepare('UPDATE rental_documents SET review_source = ? WHERE id = ?')
            ->execute([RentalSignedContractService::REVIEW_GHOSTSCRIPT_TIMED_OUT, $copy->id]);

        $this->assertSame('browser', $service->prepareForReview($booking, $copy->id)['state']);
        $this->keepBrowserReviewThenLoseItsFile($service, $booking, $copy);
        $this->assertSame('browser', $service->prepareForReview($booking, $copy->id)['state']);

        $this->assertSame(0, $rewriter->runs);
        $this->assertTrue($this->documentRepository->findById($copy->id)?->ghostscriptTimedOut);
    }

    /** A host whose Ghostscript never finishes in time, counting what it is given. */
    private function timingOutGhostscript(): PdfCompressor
    {
        return new class ($this->storagePath . '/temp') extends PdfCompressor {
            public int $runs = 0;

            public function ghostscriptAvailable(): bool
            {
                return true;
            }

            public function rewriteForImport(string $content): ?string
            {
                $this->runs++;

                return null;
            }

            public function rewriteTimedOut(): bool
            {
                return true;
            }
        };
    }

    private function keepBrowserReviewThenLoseItsFile(
        RentalSignedContractService $service,
        RentalBooking $booking,
        \Modules\Rental\Document\RentalDocument $copy
    ): void {
        $kept = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('Lu et approuve')
        );
        $file = $this->fileRepository->findById($kept['fileId']);
        $this->assertNotNull($file);
        unlink($this->storagePath . '/' . $file->relativePath);
        $this->documents->releaseReadablePaths();
    }

    /**
     * Installing Ghostscript never makes things worse: when it fails on a
     * PDF, the copy takes the path of a host without it — flattened in the
     * manager's browser (#1947) — never refused, never countersigned
     * without its annotations unless the manager chooses so. The failure
     * is journaled, ids only.
     */
    public function testWhenGhostscriptFailsOnAFileTheBrowserFlattensIt(): void
    {
        $service = $this->failingGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy(
            $booking,
            $this->asset(),
            $this->storedPdf(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve, Jeanne Martin'))
        );

        // Not made by the countersignature: the manager prepares it first.
        try {
            $this->countersignWithANewSignature($booking, $copy->id, $service, true);
            $this->fail('a copy nobody opened was countersigned');
        } catch (RentalException $e) {
            $this->assertStringContainsString("Ouvrez d'abord la copie reçue", $e->getMessage());
        }
        $this->assertNull($this->documentRepository->findById($copy->id)?->reviewFileId);
        $this->assertSame('browser', $service->prepareForReview($booking, $copy->id)['state']);

        $kept = $service->keepBrowserReview(
            $booking,
            $copy->id,
            $copy->fileId,
            \Tests\AnnotatedPdf::signatureFlattened('Lu et approuve, Jeanne Martin')
        );
        $final = $this->countersignWithANewSignature($booking, $copy->id, $service, true);

        $this->assertTrue($kept['flattened']);
        $this->assertStringContainsString('Lu et approuve, Jeanne Martin', self::textOf($this->pathOf($final)));
        $lines = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'rental_signed_copy_not_flattened'"
        )->fetchAll();
        $this->assertNotEmpty($lines);
        $this->assertSame('warning', $lines[0]['level']);
        $this->assertSame(
            ['booking_id' => $booking->id, 'document_id' => $copy->id],
            json_decode((string) $lines[0]['context'], true)
        );
    }

    /**
     * Ghostscript failing on a file FPDI cannot read either (compressed
     * cross-references): no longer refused at once (#1947) — the browser
     * may still flatten it, and FPDI reads what MuPDF.js writes. Only the
     * pages without their annotations, which need FPDI to read the
     * original, are refused, and nothing is kept.
     */
    public function testAFileNeitherGhostscriptNorFpdiCanReadIsLeftToTheBrowser(): void
    {
        $service = $this->failingGhostscript();
        $booking = $this->booking();
        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedPdf(self::pdfWithACrossReferenceStream()));
        $files = $this->storedFileCount();

        $this->assertSame('browser', $service->prepareForReview($booking, $copy->id)['state']);
        try {
            $service->prepareForReview($booking, $copy->id, true);
            $this->fail('pages FPDI cannot read were kept');
        } catch (RentalException $e) {
            $this->assertStringContainsString("n'a pas pu être repris", $e->getMessage());
        }
        $this->assertSame($files, $this->storedFileCount());
        $this->assertNull($this->documentRepository->findById($copy->id)?->reviewFileId);

        $kept = $service->keepBrowserReview($booking, $copy->id, $copy->fileId, self::twoPagePdf());
        $this->assertSame('ready', $kept['state']);
    }

    /** A copy's review copy goes with it when the document is deleted. */
    public function testDeletingACopyDeletesItsReviewCopy(): void
    {
        self::requireGhostscript();
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPdf(self::twoPagePdf()));
        $review = $this->service->reviewFileOf($booking, $copy->id);
        $reviewFile = $this->fileRepository->findById($review);
        $this->assertNotNull($reviewFile);
        $this->assertTrue($reviewFile->encrypted, 'a review copy is stored encrypted (issue #1733)');
        // The stored bytes, not a decrypted copy of them.
        $reviewPath = $this->storagePath . '/' . $reviewFile->relativePath;
        $this->assertFileExists($reviewPath);

        $this->documents->delete($this->documentRepository->findById($copy->id) ?? $copy);

        $this->assertFileDoesNotExist($reviewPath);
        $this->assertNull($this->fileRepository->findById($review));
    }

    /**
     * A one-page PDF 1.5 whose cross-reference table is a stream, written
     * by hand so the fixture does not depend on the tool that rewrites it.
     */
    private static function pdfWithACrossReferenceStream(): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 400] >>',
        ];
        $pdf = "%PDF-1.5\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number . " 0 obj\n" . $body . "\nendobj\n";
        }
        $offsets[4] = strlen($pdf);
        $rows = pack('CnC', 0, 0, 255);
        foreach ($offsets as $offset) {
            $rows .= pack('CnC', 1, $offset, 0);
        }

        return $pdf . "4 0 obj\n<< /Type /XRef /Size 5 /W [1 2 1] /Root 1 0 R /Length " . strlen($rows) . " >>\n"
            . "stream\n" . $rows . "\nendstream\nendobj\nstartxref\n" . $offsets[4] . "\n%%EOF\n";
    }

    /**
     * The managers cannot be looked up — their table is gone here — and
     * the renter's copy is received all the same: nobody is told, and
     * nothing of it reaches the renter.
     */
    public function testACopyIsReceivedWhenTheManagersCannotBeLookedUp(): void
    {
        $scoutYearId = (int) (new \Core\Config\ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-GEST0001');
        RentalTestHelper::insertMemberYear(
            $this->pdo,
            $this->encryption,
            $memberId,
            $scoutYearId,
            'gestionnaire@test.be'
        );
        $managers = new \Modules\Rental\Repository\RentalAssetManagerRepository($this->pdo);
        $managers->grant($this->assetId, $memberId, false);
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute([
                $this->encryption->encrypt('gestionnaire@test.be', 'user_accounts.email'),
                $this->encryption->blindIndex('gestionnaire@test.be', 'email'),
            ]);
        $resolver = new \Modules\Rental\Service\ManagerRecipientResolver(
            $managers,
            new \Core\Member\MemberAccountResolver(
                new \Core\Import\MemberYearRepository($this->pdo),
                new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption),
                new UserAccountRepository($this->pdo, $this->encryption)
            ),
            $this->journal
        );
        $this->assertCount(1, $resolver->recipientsFor($this->assetId, 'test'), 'the premise: one manager to tell');
        $sent = [];
        $service = $this->buildService($this->notifications($sent), $resolver);
        $booking = $this->booking();
        $this->pdo->exec('DROP TABLE rental_asset_managers');

        $copy = $service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));

        $this->assertSame(DocumentType::SIGNED_COPY, $copy->type);
        $this->assertSame($copy->id, $service->pendingCopy($booking->id)?->id);
        $this->assertSame([], $sent);

        // Nobody was told, and now that is said (#1221): one warning, with
        // the kind of failure and the booking — never a name or an address.
        $entries = $this->pdo->query(
            "SELECT category, level, description, context FROM event_log
             WHERE event_type = 'rental_manager_notification_failed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $entries);
        $this->assertSame('rental', $entries[0]['category']);
        $this->assertSame('warning', $entries[0]['level']);
        $this->assertStringContainsString('PDOException', $entries[0]['description']);
        $this->assertSame(['booking_id' => $booking->id], json_decode((string) $entries[0]['context'], true));
        $this->assertStringNotContainsString('gestionnaire@test.be', serialize($entries));
    }

    /**
     * The managers cannot be told and the journal cannot say so either: the
     * copy is still received, and the failure goes to the server's log (the
     * kind of failure and the booking, never an address).
     */
    public function testACopyIsReceivedWhenNeitherTheManagersNorTheJournalCanBeReached(): void
    {
        $scoutYearId = (int) (new \Core\Config\ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-GEST0002');
        RentalTestHelper::insertMemberYear(
            $this->pdo,
            $this->encryption,
            $memberId,
            $scoutYearId,
            'gestionnaire@test.be'
        );
        $managers = new \Modules\Rental\Repository\RentalAssetManagerRepository($this->pdo);
        $managers->grant($this->assetId, $memberId, false);
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute([
                $this->encryption->encrypt('gestionnaire@test.be', 'user_accounts.email'),
                $this->encryption->blindIndex('gestionnaire@test.be', 'email'),
            ]);
        $resolver = new \Modules\Rental\Service\ManagerRecipientResolver(
            $managers,
            new \Core\Member\MemberAccountResolver(
                new \Core\Import\MemberYearRepository($this->pdo),
                new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption),
                new UserAccountRepository($this->pdo, $this->encryption)
            ),
            $this->journal
        );
        $failingRepository = new class ($this->pdo) extends \Core\Journal\JournalRepository {
            public function insert(
                string $category,
                string $type,
                string $level,
                string $description,
                ?string $contextJson,
                ?int $userId,
                ?string $ipAddress = null
            ): void {
                throw new \PDOException('server has gone away');
            }
        };
        $this->journal = new \Core\Journal\JournalService($failingRepository);
        $sent = [];
        $service = $this->buildService($this->notifications($sent), $resolver);
        $booking = $this->booking();
        $this->pdo->exec('DROP TABLE rental_asset_managers');
        $log = tempnam(sys_get_temp_dir(), 'serverlog');
        $previous = ini_set('error_log', $log);
        try {
            $stored = $this->storedFile(self::photo(), 'jpg', 'image/jpeg');
            $copy = $service->receiveCopy($booking, $this->asset(), $stored);
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $written = (string) file_get_contents($log);
        unlink($log);
        $this->assertSame(DocumentType::SIGNED_COPY, $copy->type);
        $this->assertStringContainsString('managers could not be told of a signed copy (PDOException)', $written);
        $this->assertStringContainsString('neither could the journal (PDOException)', $written);
        $this->assertStringContainsString("booking #{$booking->id}", $written);
        $this->assertStringNotContainsString('gestionnaire@test.be', $written);
    }

    public function testACopyOfAnotherBookingCannotBeAnsweredThroughThisOne(): void
    {
        $mine = $this->booking();
        $copy = $this->service->receiveCopy($mine, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $created = $this->bookingRepository->create(
            $this->assetId,
            'LOC-K7Q2M5',
            '2027-08-01',
            '2027-08-04',
            1,
            20,
            null,
            ['name' => 'Autre', 'email' => 'autre@example.be', 'phone' => null, 'organisation' => null, 'purpose' => null, 'comment' => null],
            null,
            null,
            null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-01 10:00:00')
        );
        $other = $this->bookingRepository->findById($created['id']);
        $this->assertNotNull($other);

        $this->expectException(RentalException::class);
        $this->service->refuseCopy($other, $this->asset(), $copy->id, 'Non.', null, new \DateTimeImmutable());
    }

    // ── Firm hold (#927, chantier §2.1) ─────────────────────────────────

    private function reload(RentalBooking $booking): RentalBooking
    {
        $fresh = $this->bookingRepository->findById($booking->id);
        $this->assertNotNull($fresh);

        return $fresh;
    }

    /** A competing request on the same week, created straight in the table. */
    private function competitor(?\DateTimeImmutable $holdUntil): RentalBooking
    {
        $created = $this->bookingRepository->create(
            $this->assetId,
            'LOC-Q8R9S2',
            '2027-07-02',
            '2027-07-05',
            1,
            10,
            null,
            [
                'name' => 'Paul Durand',
                'email' => 'paul@example.be',
                'phone' => null,
                'organisation' => null,
                'purpose' => null,
                'comment' => null,
            ],
            null,
            $holdUntil,
            $holdUntil !== null ? HoldOrigin::AUTOMATIC : null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-20 10:00:00')
        );

        return $this->reload($this->bookingRepository->findById($created['id']) ?? self::fail('no booking'));
    }

    /**
     * Copy received, before any countersignature or confirmation: the dates
     * are held firmly — past their deadline, by no task released — and the
     * status has not moved.
     */
    public function testACopyReceivedHoldsTheDatesFirmlyAndNoTaskFreesThem(): void
    {
        $booking = $this->booking();
        $this->bookingRepository->setHold($booking->id, new \DateTimeImmutable('2027-01-25 10:00:00'), HoldOrigin::AUTOMATIC);
        $this->service->receiveCopy(
            $this->reload($booking),
            $this->asset(),
            $this->storedFile(self::photo(), 'jpg', 'image/jpeg'),
            new \DateTimeImmutable('2027-01-20 10:00:00')
        );

        $after = new \DateTimeImmutable('2027-02-10 10:00:00');
        $signed = $this->reload($booking);
        $this->assertNotNull($signed->signedCopyReceivedAt);
        $this->assertTrue($signed->holdsFirmly());
        $this->assertTrue($signed->occupiesTheAsset($after), 'the lapsed deadline frees nothing');
        $this->assertSame(BookingStatus::RECEIVED, $signed->status, 'a copy confirms nothing');

        $swept = $this->bookingService->expireLapsedHolds($after);
        $this->assertSame(['released' => 0, 'expired' => 0], $swept);
        $this->assertSame('2027-01-25 10:00:00', $this->reload($booking)->holdUntil?->format('Y-m-d H:i:s'));
        $this->assertCount(1, $this->bookingService->findOccupancies(
            $this->assetId,
            new \DateTimeImmutable('2027-06-01'),
            new \DateTimeImmutable('2027-08-01'),
            $after
        ));
    }

    /**
     * Refused: the dates fall back to a provisional hold lasting at least
     * three days from the refusal.
     */
    public function testARefusedCopyHoldsTheDatesThreeDaysMore(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));

        $refusedAt = new \DateTimeImmutable('2027-02-10 15:00:00');
        $this->service->refuseCopy($booking, $this->asset(), $copy->id, 'Illisible.', null, $refusedAt);

        $refused = $this->reload($booking);
        $this->assertFalse($refused->holdsFirmly());
        $this->assertSame('2027-02-13 15:00:00', $refused->holdUntil?->format('Y-m-d H:i:s'));
        $this->assertSame(HoldOrigin::AUTOMATIC, $refused->holdOrigin);
        $this->assertTrue($refused->occupiesTheAsset(new \DateTimeImmutable('2027-02-13 14:59:00')));
        $this->assertFalse($refused->occupiesTheAsset(new \DateTimeImmutable('2027-02-13 15:01:00')));
    }

    /** Never past the start of the stay, and never shorter than a hold still running. */
    public function testTheRefusalHoldIsCappedAtTheStayAndNeverShortened(): void
    {
        $booking = $this->booking();
        $this->bookingRepository->setHold($booking->id, new \DateTimeImmutable('2027-06-20 10:00:00'), HoldOrigin::MANAGER);
        $copy = $this->service->receiveCopy($this->reload($booking), $this->asset(), $this->storedFile(self::photo(), 'jpg', 'image/jpeg'));
        $this->service->refuseCopy($booking, $this->asset(), $copy->id, 'Illisible.', null, new \DateTimeImmutable('2027-02-10 15:00:00'));
        $kept = $this->reload($booking);
        $this->assertSame('2027-06-20 10:00:00', $kept->holdUntil?->format('Y-m-d H:i:s'), 'never shortened');
        $this->assertSame(HoldOrigin::MANAGER, $kept->holdOrigin, 'an option stays an option');

        // The stay starts on 1 July: refused on 29 June with no hold
        // running, the dates are held until the midnight it starts.
        $unheld = new RentalBooking(...array_merge(get_object_vars($kept), ['holdUntil' => null]));
        $this->assertEquals(
            new \DateTimeImmutable('2027-07-01 00:00:00'),
            RentalOccupancyGuard::holdAfterRefusal($unheld, new \DateTimeImmutable('2027-06-29 09:00:00'))
        );
        $this->assertNull(
            RentalOccupancyGuard::holdAfterRefusal($unheld, new \DateTimeImmutable('2027-07-01 09:00:00')),
            'nothing to hold once the stay has begun'
        );
        $confirmed = new RentalBooking(...array_merge(get_object_vars($unheld), ['status' => BookingStatus::CONFIRMED]));
        $this->assertNull(RentalOccupancyGuard::holdAfterRefusal($confirmed, new \DateTimeImmutable('2027-02-10')));
    }

    /**
     * A renter whose hold lapsed while somebody else took the week cannot
     * make it theirs again by sending a copy: two renters would hold the
     * same dates. Refused before the file is stored, and again under the
     * lock.
     */
    public function testACopyIsRefusedWhenItsDatesWentToSomebodyElse(): void
    {
        $booking = $this->booking();
        $this->bookingRepository->setHold($booking->id, new \DateTimeImmutable('2027-01-15 10:00:00'), HoldOrigin::AUTOMATIC);
        $this->competitor(new \DateTimeImmutable('2027-03-01 10:00:00'));
        $now = new \DateTimeImmutable('2027-01-20 10:00:00');

        $this->assertSame(
            RentalSignedContractService::DATES_NO_LONGER_HELD,
            $this->service->whyNoCopy($this->reload($booking), $this->asset(), $now)
        );

        $this->expectException(RentalException::class);
        $this->expectExceptionMessage(RentalSignedContractService::DATES_NO_LONGER_HELD);
        $this->service->receiveCopy(
            $this->reload($booking),
            $this->asset(),
            $this->storedFile(self::photo(), 'jpg', 'image/jpeg'),
            $now
        );
    }

    /** Its own hold still running, nobody can have taken the dates: the copy is welcome. */
    public function testACopyWithinItsOwnHoldIsWelcome(): void
    {
        $booking = $this->booking();
        $this->bookingRepository->setHold($booking->id, new \DateTimeImmutable('2027-03-15 10:00:00'), HoldOrigin::AUTOMATIC);

        $this->assertNull($this->service->whyNoCopy(
            $this->reload($booking),
            $this->asset(),
            new \DateTimeImmutable('2027-01-20 10:00:00')
        ));
    }

    // ── An abandoned booking (#1966, N2) ────────────────────────────────

    /**
     * Cancelled after its copy arrived — a page opened before the
     * cancellation still posts: neither a refusal nor a countersignature
     * goes through, and no e-mail leaves. The copy stays as it was.
     */
    public function testACopyOfAnAbandonedBookingIsNeitherRefusedNorCountersigned(): void
    {
        $booking = $this->booking();
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPhoto());
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());
        $this->bookingRepository->setStatus($booking->id, BookingStatus::CANCELLED, new \DateTimeImmutable());

        foreach ([
            fn() => $this->service->refuseCopy(
                $booking,
                $this->asset(),
                $copy->id,
                'Illisible.',
                null,
                new \DateTimeImmutable()
            ),
            fn() => $this->service->countersign(
                $booking,
                $this->asset(),
                $copy->id,
                $this->stored($account),
                null,
                new \DateTimeImmutable()
            ),
            fn() => $this->service->countersign(
                $this->reload($booking),
                $this->asset(),
                $copy->id,
                $this->stored($account),
                null,
                new \DateTimeImmutable()
            ),
        ] as $gesture) {
            try {
                $gesture();
                $this->fail('a copy of a cancelled booking was answered');
            } catch (RentalException $e) {
                $this->assertSame('Cette réservation est annulée : sa copie signée ne se traite plus.', $e->getMessage());
            }
        }

        $this->assertSame([], $this->mails);
        $this->assertFalse((bool) $this->documentRepository->findById($copy->id)?->isRefused());
        $this->assertNull($this->service->finalContract($booking->id));
    }

    /** Nor does a manager file a signed copy on one — uploaded, or an attachment reclassified. */
    public function testAManagerFilesNoSignedCopyOnAnAbandonedBooking(): void
    {
        $booking = $this->booking();
        $this->bookingRepository->setStatus($booking->id, BookingStatus::REFUSED, new \DateTimeImmutable());
        $before = count($this->documentRepository->findForBooking($booking->id));

        $this->expectException(RentalException::class);
        $this->expectExceptionMessage('Cette réservation est refusée');
        try {
            $this->service->fileCopyFromManager($booking, $this->asset(), $this->storedPhoto(), null, false, null);
        } finally {
            $this->assertCount($before, $this->documentRepository->findForBooking($booking->id));
        }
    }

    /**
     * A closed booking is not abandoned: its paper copy still comes in
     * after the stay and is countersigned (#1966, analysis §2.1).
     */
    public function testAClosedBookingsCopyIsStillCountersigned(): void
    {
        $booking = $this->booking();
        $this->bookingRepository->setStatus($booking->id, BookingStatus::CLOSED, new \DateTimeImmutable());
        $booking = $this->reload($booking);
        $copy = $this->service->fileCopyFromManager($booking, $this->asset(), $this->storedPhoto(), null, false, null);
        $account = $this->account();
        $this->signatures->save($account, SignatureImage::fromBytes(self::signaturePng()), new \DateTimeImmutable());

        $final = $this->service->countersign($booking, $this->asset(), $copy, $this->stored($account), null, new \DateTimeImmutable());

        $this->assertSame($final->id, $this->service->finalContract($booking->id)?->id);
        $this->assertSame('signed', $this->mails[0]['kind'] ?? null);
    }

    // ── One contract at a time (#1966, N6) ──────────────────────────────

    /**
     * While a copy waits for an answer, no new version of the contract in
     * force may be prepared: the copy answers the one before. Answered —
     * refused here — it may.
     */
    public function testNoNewContractWhileACopyWaitsForItsAnswer(): void
    {
        $booking = $this->booking();
        $this->service->assertNoNewContractWhileACopyWaits($booking->id);
        $copy = $this->service->receiveCopy($booking, $this->asset(), $this->storedPhoto());

        try {
            $this->service->assertNoNewContractWhileACopyWaits($booking->id);
            $this->fail('a new contract was let through while a copy waits');
        } catch (RentalException $e) {
            $this->assertStringContainsString('passez par Modifications', $e->getMessage());
        }

        $this->service->refuseCopy($booking, $this->asset(), $copy->id, 'Page 2 manquante.', null, new \DateTimeImmutable());
        $this->service->assertNoNewContractWhileACopyWaits($booking->id);
    }
}
