<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Privacy;

use Core\File\FileRepository;
use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\PrivacySubject;
use Core\Security\EncryptionService;
use Modules\Rental\Privacy\RentalPersonalDataProvider;
use Modules\Rental\Privacy\RentalProcessingDeclarations;
use Modules\Rental\Repository\RentalAggregateRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalDocumentRepository;
use Modules\Rental\Repository\RentalReminderRepository;
use Modules\Rental\Service\RentalRetentionService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The rental module's answer to the RGPD contract (chantier #1672, IT-03):
 * a renter's booking without contract nor payment is deleted and its
 * reference handed on, so inbound mail deletes the mail filed under it; one
 * with a contract is kept until the module's purge, and the preview says
 * until when; a manager's `*_member_id` columns, which have no foreign key,
 * are let go of.
 */
#[Group('database')]
final class RentalPrivacyTest extends ModulePrivacyTestCase
{
    private int $assetId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec("INSERT INTO rental_assets (asset_type, name, slug) VALUES ('local', 'Local Baden', 'local-baden')");
        $this->assetId = (int) $this->pdo->lastInsertId();
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete('rental', new RentalProcessingDeclarations(), new RentalPersonalDataProvider($this->context));
    }

    public function testOneRentersBookingsAndOneManagersAssetsAreReturnedAndNotAnothers(): void
    {
        $this->booking('LOC-1', 'renter@example.org', 'Léa Dupont', 'received');
        $this->booking('LOC-2', 'other@example.org', 'Tom Martin', 'received');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->pdo->prepare('INSERT INTO rental_asset_managers (asset_id, member_id) VALUES (?, ?)')->execute([$this->assetId, $tom]);

        $renter = (new RentalPersonalDataProvider($this->context))->export(new PrivacySubject([], [], ['Renter@Example.org']));
        $bookings = self::block($renter, 'Réservations des locaux')->records;
        $this->assertSame(['LOC-1'], array_column($bookings, 'Référence'));
        $this->assertSame('Léa Dupont', $bookings[0]['Nom']);
        $this->assertSame('Local Baden', $bookings[0]['Bien loué']);

        $manager = (new RentalPersonalDataProvider($this->context))->export(new PrivacySubject([$tom]));
        $this->assertSame(['Local Baden'], array_column(self::block($manager, 'Biens dont vous êtes gestionnaire')->records, 'Bien'));
        $this->assertSame([], array_filter($manager->blocks, static fn($b) => $b->title === 'Réservations des locaux'));
    }

    public function testARequestIsDeletedWithItsFilesAndReferenceWhileAContractIsKeptUntilThePurge(): void
    {
        $request = $this->booking('LOC-1', 'renter@example.org', 'Léa Dupont', 'received');
        $fileId = $this->file('modules/rental/documents/request.pdf');
        $this->pdo->prepare("INSERT INTO rental_documents (booking_id, file_id, document_type) VALUES (?, ?, 'other')")
            ->execute([$request, $fileId]);
        $contract = $this->booking('LOC-2', 'renter@example.org', 'Léa Dupont', 'confirmed');
        $foreign = $this->booking('LOC-3', 'other@example.org', 'Tom Martin', 'received');
        $this->pdo->prepare('INSERT INTO rental_booking_emails (booking_id, email_encrypted, email_blind_index) VALUES (?, ?, ?)')
            ->execute([$foreign, 'x', $this->encryption->blindIndex('renter@example.org', 'rental_renter_email')]);
        $subject = new PrivacySubject([], [], ['renter@example.org']);
        $provider = new RentalPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'bookings'));
        $this->assertSame(1, self::lineCount($preview, 'kept_bookings'));
        $this->assertSame(1, self::lineCount($preview, 'learned_addresses'));
        $this->assertSame(
            '2034-08-31',
            self::previewLine($preview, 'kept_bookings')->keptUntil?->format('Y-m-d'),
            'Seven years after the close of the scout year of the stay, as the purge counts.'
        );
        $this->assertSame(['rental' => ['LOC-1']], self::references($preview->deletedReferences));
        $this->assertSame(['modules/rental/documents/request.pdf'], array_map(static fn($f) => $f->relativePath, $preview->files));

        $result = $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(['modules/rental/documents/request.pdf'], array_map(static fn($f) => $f->relativePath, $result->filesToDelete));
        $this->assertSame(0, $this->countWhere('rental_bookings', 'id = ?', [$request]));
        $this->assertSame(0, $this->countWhere('files', 'id = ?', [$fileId]));
        $this->assertSame(1, $this->countWhere('rental_bookings', 'id = ?', [$contract]), 'The contract is the unit\'s record.');
        $this->assertSame(1, $this->countWhere('rental_bookings', 'id = ?', [$foreign]), 'Somebody else\'s booking stays.');
        $this->assertSame(0, $this->countWhere('rental_booking_emails', 'booking_id = ?', [$foreign]));
    }

    /**
     * The date a kept contract carries (`keptUntil`) is enforced by the
     * module's own purge (RGPD IT-04): not a day before it, on the day itself.
     */
    public function testTheKeptContractGoesOnTheDateThePreviewAnnounced(): void
    {
        $contract = $this->booking('LOC-2', 'renter@example.org', 'Léa Dupont', 'confirmed');
        $subject = new PrivacySubject([], [], ['renter@example.org']);
        $provider = new RentalPersonalDataProvider($this->context);
        $keptUntil = self::previewLine($provider->erasurePreview($subject, self::erasureContext()), 'kept_bookings')->keptUntil;
        $this->assertNotNull($keptUntil);
        $this->eraseAsPreviewed($provider, $subject);
        $purge = new RentalRetentionService(
            new RentalBookingRepository($this->pdo, $this->encryption),
            new RentalDocumentRepository($this->pdo),
            new RentalAggregateRepository($this->pdo),
            new RentalReminderRepository($this->pdo),
            $this->context->settings,
            $this->context->journal,
            $this->pdo,
            new FileRepository($this->pdo),
            null,
            sys_get_temp_dir()
        );

        $purge->purge($keptUntil->modify('-1 day'));
        $this->assertSame(1, $this->countWhere('rental_bookings', 'id = ?', [$contract]), 'Kept until the date announced.');

        $purge->purge($keptUntil);
        $this->assertSame(0, $this->countWhere('rental_bookings', 'id = ?', [$contract]), 'Gone on the date announced.');
    }

    public function testAManagersActionsLoseTheirAuthorAndTheCoreCanDeleteTheMember(): void
    {
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $absorbed = $this->member('DESK-2B', 'Martin', 'Tom');
        $this->merge($absorbed, $tom);
        $other = $this->member('DESK-3', 'Durand', 'Max');
        $booking = $this->booking('LOC-1', 'renter@example.org', 'Léa Dupont', 'confirmed');
        $this->pdo->prepare('INSERT INTO rental_asset_managers (asset_id, member_id) VALUES (?, ?)')->execute([$this->assetId, $tom]);
        $this->pdo->prepare('INSERT INTO rental_asset_managers (asset_id, member_id) VALUES (?, ?)')->execute([$this->assetId, $other]);
        $this->pdo->prepare("INSERT INTO rental_blocks (asset_id, start_date, end_date, created_by_member_id) VALUES (?, '2026-12-24', '2026-12-26', ?)")
            ->execute([$this->assetId, $absorbed]);
        $this->pdo->prepare('INSERT INTO rental_booking_comments (booking_id, author_member_id, body_encrypted) VALUES (?, ?, ?)')
            ->execute([$booking, $tom, 'x']);
        $this->pdo->prepare('INSERT INTO rental_booking_comments (booking_id, author_member_id, body_encrypted) VALUES (?, ?, ?)')
            ->execute([$booking, $other, 'x']);
        $subject = new PrivacySubject([$tom, $absorbed]);
        $provider = new RentalPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'asset_managers'));
        $this->assertSame(2, self::lineCount($preview, 'recorded_actions'));
        $this->assertSame(0, self::lineCount($preview, 'bookings'));

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame([1, 2], [$result->deleted, $result->anonymised]);
        $this->assertSame(0, $this->countWhere('members', 'id IN (?, ?)', [$tom, $absorbed]));
        $this->assertSame(1, $this->countWhere('rental_blocks', 'created_by_member_id IS NULL'), 'The block stays, nameless.');
        $this->assertSame(2, $this->countWhere('rental_booking_comments', 'booking_id = ?', [$booking]));
        $this->assertSame(1, $this->countWhere('rental_booking_comments', 'author_member_id = ?', [$other]));
        $this->assertSame(1, $this->countWhere('rental_asset_managers', 'member_id = ?', [$other]));
    }

    private function booking(string $reference, string $email, string $name, string $status): int
    {
        $normalized = EncryptionService::normalizeEmailForIndex($email);
        $this->pdo->prepare(
            "INSERT INTO rental_bookings (asset_id, reference, arrival_date, departure_date, status,
                renter_name_encrypted, renter_email_encrypted, renter_email_blind_index, tracking_token_encrypted)
             VALUES (?, ?, '2027-07-10', '2027-07-20', ?, ?, ?, ?, 'x')"
        )->execute([
            $this->assetId,
            $reference,
            $status,
            $this->encryption->encrypt($name, 'rental_bookings.renter_name'),
            $this->encryption->encrypt($normalized, 'rental_bookings.renter_email'),
            $this->encryption->blindIndex($normalized, 'rental_renter_email'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param list<\Core\Privacy\BusinessReference> $references
     * @return array<string, list<string>>
     */
    private static function references(array $references): array
    {
        $byConsumer = [];
        foreach ($references as $reference) {
            $byConsumer[$reference->consumerId][] = $reference->reference;
        }

        return $byConsumer;
    }
}
