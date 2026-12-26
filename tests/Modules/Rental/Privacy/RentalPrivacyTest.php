<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Privacy;

use Core\File\FileRepository;
use Core\Privacy\BusinessReference;
use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacySubject;
use Core\Security\EncryptionService;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\Finance\Api\ReceivableMovement;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Privacy\InboundMailPersonalDataProvider;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\Rental\Privacy\RentalPersonalDataProvider;
use Modules\Rental\Privacy\RentalProcessingDeclarations;
use Modules\Rental\Repository\RentalAggregateRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalDocumentRepository;
use Modules\Rental\Repository\RentalPaymentRepository;
use Modules\Rental\Repository\RentalReminderRepository;
use Modules\Rental\Service\RentalPaymentService;
use Modules\Rental\Service\RentalRetentionService;
use Tests\Modules\Rental\RentalTestHelper;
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

    public function testTheCopyCarriesWhatTheRenterWasGivenAndNotTheManagersWorkingDocuments(): void
    {
        $booking = $this->booking('LOC-1', 'renter@example.org', 'Léa Dupont', 'received');
        $documents = [
            'contract.pdf' => ['contract', 1],
            'signed-copy.pdf' => ['signed_copy', 0],
            'incident.jpg' => ['evidence', 0],
            'paper-sheet.jpg' => ['photo', 0],
        ];
        foreach ($documents as $name => [$type, $forRenter]) {
            $this->pdo->prepare('INSERT INTO rental_documents (booking_id, file_id, document_type, is_for_renter) VALUES (?, ?, ?, ?)')
                ->execute([$booking, $this->file('modules/rental/documents/' . $name), $type, $forRenter]);
        }
        $subject = new PrivacySubject([], [], ['renter@example.org']);
        $provider = new RentalPersonalDataProvider($this->context);

        $export = $provider->export($subject);
        $this->assertSame(
            ['modules/rental/documents/contract.pdf', 'modules/rental/documents/signed-copy.pdf'],
            array_map(static fn($f) => $f->relativePath, $export->files)
        );

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->assertCount(4, $result->filesToDelete, 'Every file of the booking goes with it.');
    }

    /**
     * The fingerprint of an address replaced on somebody else's booking is
     * kept, and said in the preview (issue #2076, review of #2083): it is
     * what keeps that address from filing mail there again.
     */
    public function testTheFingerprintOfAReplacedAddressIsKeptAndSaid(): void
    {
        $foreign = $this->booking('LOC-3', 'other@example.org', 'Tom Martin', 'received');
        // One on the subject's own booking too: it goes with that booking,
        // and is not counted as kept (issue #2094).
        $own = $this->booking('LOC-1', 'renter@example.org', 'Léa Dupont', 'received');
        $retire = $this->pdo->prepare(
            'INSERT INTO rental_booking_retired_emails (booking_id, email_blind_index, retired_at) VALUES (?, ?, ?)'
        );
        foreach ([$foreign, $own] as $bookingId) {
            $retire->execute([
                $bookingId,
                $this->encryption->blindIndex('renter@example.org', 'rental_renter_email'),
                '2026-12-01 10:00:00',
            ]);
        }
        $subject = new PrivacySubject([], [], ['renter@example.org']);
        $provider = new RentalPersonalDataProvider($this->context);

        $line = self::previewLine($provider->erasurePreview($subject, self::erasureContext()), 'retired_addresses');
        $this->assertSame(1, $line->count);
        $this->assertSame(\Core\Privacy\ErasureAction::Keep, $line->action);

        $this->eraseAsPreviewed($provider, $subject);
        $this->assertSame(1, $this->countWhere('rental_booking_retired_emails', 'booking_id = ?', [$foreign]));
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

    public function testAFileAKeptBookingStillNamesStaysAndIsHandedOverToItWhileAnUnsharedOneGoes(): void
    {
        $request = $this->booking('LOC-1', 'renter@example.org', 'Léa Dupont', 'received');
        $contract = $this->booking('LOC-2', 'renter@example.org', 'Léa Dupont', 'confirmed');
        $shared = $this->file('modules/rental/documents/shared.pdf');
        $this->pdo->prepare("UPDATE files SET owner_type = 'rental_document', owner_id = ? WHERE id = ?")->execute([$request, $shared]);
        $unshared = $this->file('modules/rental/documents/unshared.pdf');
        $this->document($request, $shared);
        $this->document($request, $unshared);
        $this->document($contract, $shared);
        $subject = new PrivacySubject([], [], ['renter@example.org']);
        $provider = new RentalPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(['modules/rental/documents/unshared.pdf'], self::paths($preview->files));

        $result = $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(['modules/rental/documents/unshared.pdf'], self::paths($result->filesToDelete));
        $this->assertSame(0, $this->countWhere('files', 'id = ?', [$unshared]));
        $this->assertSame(
            1,
            $this->countWhere('files', 'id = ? AND owner_id = ?', [$shared, $contract]),
            'The kept contract still names it: it stays, and is now filed under that booking.'
        );
        $this->assertSame(1, $this->countWhere('rental_documents', 'booking_id = ? AND file_id = ?', [$contract, $shared]));
    }

    /**
     * A document that came by e-mail points at the message's own file. The
     * mail's provider deletes it with the message, whichever of the two
     * providers runs first; the rental one never does, so it is deleted —
     * and listed — exactly once.
     *
     * @return iterable<string, array{bool}>
     */
    public static function providerOrders(): iterable
    {
        yield 'rental first' => [true];
        yield 'inbound mail first' => [false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerOrders')]
    public function testAFileAMessageStillHoldsIsLeftToTheMailAndDeletedByItInEitherOrder(bool $rentalFirst): void
    {
        $request = $this->booking('LOC-1', 'renter@example.org', 'Léa Dupont', 'received');
        $messages = new InboundMessageRepository($this->pdo, $this->encryption);
        $this->pdo->prepare('INSERT INTO inbound_mailboxes (username_encrypted, password_encrypted) VALUES (?, ?)')->execute([
            $this->encryption->encrypt('unite@example.org', 'inbound_mailboxes.username'),
            $this->encryption->encrypt('secret', 'inbound_mailboxes.password'),
        ]);
        $message = $messages->create(
            (int) $this->pdo->lastInsertId(),
            'INBOX',
            1,
            1,
            'contrat@example.org',
            null,
            'Contrat signé',
            'renter@example.org',
            'Léa Dupont',
            'Bonjour',
            '<p>Bonjour</p>',
            new \DateTimeImmutable('2026-11-20 10:00:00')
        );
        $messages->addLink($message, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $mailFile = $this->file('inbound/contrat.pdf');
        $this->pdo->prepare("UPDATE files SET owner_type = 'inbound_message', owner_id = ? WHERE id = ?")->execute([$message, $mailFile]);
        $messages->addAttachment($message, $mailFile, 'contrat.pdf', 'application/pdf', 10, hash('sha256', 'contrat'));
        $this->pdo->prepare("INSERT INTO rental_documents (booking_id, file_id, document_type, source) VALUES (?, ?, 'unsorted', 'email')")
            ->execute([$request, $mailFile]);
        $subject = new PrivacySubject([], [], ['renter@example.org']);
        $rental = new RentalPersonalDataProvider($this->context);
        $mail = new InboundMailPersonalDataProvider($this->context);
        $context = self::erasureContext()->withDeletedReferences([new BusinessReference('rental', 'LOC-1')]);

        $this->assertSame([], self::paths($rental->erasurePreview($subject, $context)->files), 'The mail\'s file, not the booking\'s.');
        $this->assertSame(['inbound/contrat.pdf'], self::paths($mail->erasurePreview($subject, $context)->files));

        $erase = fn(PersonalDataProvider $provider): ErasureResult => $this->eraseAsPreviewed($provider, $subject, $context);
        if ($rentalFirst) {
            $rentalResult = $erase($rental);
            $mailResult = $erase($mail);
        } else {
            $mailResult = $erase($mail);
            $rentalResult = $erase($rental);
        }

        $this->assertSame([], self::paths($rentalResult->filesToDelete));
        $this->assertSame(['inbound/contrat.pdf'], self::paths($mailResult->filesToDelete));
        $this->assertSame(0, $this->countWhere('files', 'id = ?', [$mailFile]), 'Deleted, not leaked by both.');
        $this->assertSame(0, $this->countWhere('rental_documents', 'file_id = ?', [$mailFile]));
        $this->assertSame(0, $this->countWhere('inbound_messages', 'id = ?', [$message]));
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

    /**
     * A payment the module kept the date of counts in the preview as it does
     * in the purge (#1828), even once Finance no longer holds the movement.
     */
    public function testAKeptPaymentDateIsAnnouncedLikeAnyOtherLastFact(): void
    {
        $subject = new PrivacySubject([], [], ['renter@example.org']);
        $provider = new RentalPersonalDataProvider($this->context);
        $contract = $this->booking('LOC-2', 'renter@example.org', 'Léa Dupont', 'confirmed');
        $atTheStay = self::previewLine($provider->erasurePreview($subject, self::erasureContext()), 'kept_bookings')
            ->keptUntil;
        $this->assertNotNull($atTheStay);

        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date) VALUES ('2028-2029', '2028-09-01', '2029-08-31')"
        );
        (new RentalBookingRepository($this->pdo, $this->encryption))->recordLastPayment($contract, '2029-02-01');

        $keptUntil = self::previewLine($provider->erasurePreview($subject, self::erasureContext()), 'kept_bookings')
            ->keptUntil;
        $this->assertNotNull($keptUntil);
        $this->assertGreaterThan($atTheStay, $keptUntil);
    }

    /**
     * The preview counts from the same last fact as the purge (#1533): a
     * kept booking changed after its stay is announced, and kept, for as
     * much longer as the purge keeps it.
     */
    public function testAKeptBookingChangedLaterIsAnnouncedAndKeptUntilItsLastFactRunsOut(): void
    {
        $subject = new PrivacySubject([], [], ['renter@example.org']);
        $provider = new RentalPersonalDataProvider($this->context);
        $contract = $this->booking('LOC-2', 'renter@example.org', 'Léa Dupont', 'confirmed');
        $atTheStay = self::previewLine($provider->erasurePreview($subject, self::erasureContext()), 'kept_bookings')
            ->keptUntil;
        $this->assertNotNull($atTheStay);

        // The scout year of that change, as an installation running then has it.
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date) VALUES ('2028-2029', '2028-09-01', '2029-08-31')"
        );
        $this->pdo->prepare(
            "INSERT INTO entity_changes (entity_type, entity_id, field_key, source, created_at)
             VALUES ('rental_booking', ?, 'status_changed', 'human', '2029-02-01 10:00:00')"
        )->execute([$contract]);
        $keptUntil = self::previewLine($provider->erasurePreview($subject, self::erasureContext()), 'kept_bookings')
            ->keptUntil;
        $this->assertNotNull($keptUntil);
        $this->assertGreaterThan($atTheStay, $keptUntil);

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

    public function testAConfirmedBookingPaidLaterIsAnnouncedAndKeptUntilItsPaymentRunsOut(): void
    {
        // Confirmed, never closed: no final state to stand for the payment.
        $contract = $this->booking('LOC-2', 'renter@example.org', 'Léa Dupont', 'confirmed');
        $this->pdo->prepare('UPDATE rental_bookings SET rental_receivable_id = 4242 WHERE id = ?')
            ->execute([$contract]);
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date) VALUES ('2029-2030', '2029-09-01', '2030-08-31')"
        );
        $receivables = $this->createStub(ExpectedReceivableInterface::class);
        $receivables->method('getReceivableMovements')->willReturn([
            new ReceivableMovement('', '', null, 30000, true, null, null, null, false, true),
            new ReceivableMovement('2030-03-01', 'Location', 'Léa Dupont', 45000, true, 17),
        ]);
        $subject = new PrivacySubject([], [], ['renter@example.org']);

        $provider = new RentalPersonalDataProvider($this->context, $receivables);
        $keptUntil = self::previewLine($provider->erasurePreview($subject, self::erasureContext()), 'kept_bookings')
            ->keptUntil;
        $this->assertSame(
            '2037-08-31',
            $keptUntil?->format('Y-m-d'),
            'Seven years after the close of the scout year of the payment, not of the stay.'
        );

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
            sys_get_temp_dir(),
            new RentalPaymentService(
                new RentalPaymentRepository($this->pdo, $this->encryption),
                RentalTestHelper::bookingAudit($this->pdo, $this->encryption),
                $this->context->journal,
                $receivables
            )
        );
        $purge->purge($keptUntil->modify('-1 day'));
        $this->assertSame(1, $this->countWhere('rental_bookings', 'id = ?', [$contract]), 'Kept until that date.');
        $purge->purge($keptUntil);
        $this->assertSame(0, $this->countWhere('rental_bookings', 'id = ?', [$contract]), 'Gone on that date.');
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

    /**
     * A superadmin's actions name their account, not a member (issue
     * #1418): erasing the account lets go of every one of those columns,
     * and another account's stay.
     */
    public function testASuperadminsActionsLoseTheirAccountAndAnothersStay(): void
    {
        $booking = $this->booking('LOC-1', 'renter@example.org', 'Léa Dupont', 'confirmed');
        $insert = fn(string $sql, array $values) => $this->pdo->prepare($sql)->execute($values);
        $insert(
            "INSERT INTO rental_blocks (asset_id, start_date, end_date, created_by_account_id)
             VALUES (?, '2026-12-24', '2026-12-26', ?)",
            [$this->assetId, 7]
        );
        $insert(
            'INSERT INTO rental_booking_comments (booking_id, author_account_id, body_encrypted) VALUES (?, ?, ?)',
            [$booking, 7, 'x']
        );
        $insert(
            'INSERT INTO rental_booking_comments (booking_id, author_account_id, body_encrypted) VALUES (?, ?, ?)',
            [$booking, 8, 'x']
        );
        $insert(
            "INSERT INTO rental_booking_milestone_marks (booking_id, milestone_key, marked_by_account_id, marked_at)
             VALUES (?, 'final_settlement', ?, '2027-01-02 10:00:00')",
            [$booking, 7]
        );
        $subject = new PrivacySubject([], [7]);
        $provider = new RentalPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(3, self::lineCount($preview, 'recorded_actions'));
        $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(0, $this->countWhere('rental_blocks', 'created_by_account_id IS NOT NULL'));
        $this->assertSame(0, $this->countWhere('rental_booking_milestone_marks', 'marked_by_account_id IS NOT NULL'));
        $this->assertSame(2, $this->countWhere('rental_booking_comments', 'booking_id = ?', [$booking]), 'They stay.');
        $this->assertSame(1, $this->countWhere('rental_booking_comments', 'author_account_id = ?', [8]));
        $this->assertSame(0, $this->countWhere('rental_booking_comments', 'author_account_id = ?', [7]));
    }

    /**
     * Chantier RGPD, IT-06: the versions of the privacy policy the bookings
     * cite are named once each, so the daily purge never deletes the text a
     * renter took note of — and a booking that recorded no version cites
     * nothing.
     */
    public function testTheBookingsCiteTheVersionsOfThePolicyTheirRentersTookNoteOf(): void
    {
        $provider = new RentalPersonalDataProvider($this->context);
        $this->assertSame([], $provider->citedPolicyVersions());

        $first = $this->booking('LOC-1', 'a@example.org', 'Alice', 'pending');
        $second = $this->booking('LOC-2', 'b@example.org', 'Bruno', 'pending');
        $third = $this->booking('LOC-3', 'c@example.org', 'Chloé', 'pending');
        $this->booking('LOC-4', 'd@example.org', 'Denis', 'pending');
        $cite = $this->pdo->prepare('UPDATE rental_bookings SET privacy_version = ? WHERE id = ?');
        $cite->execute(['0123456789ab', $first]);
        $cite->execute(['0123456789ab', $second]);
        $cite->execute(['ba9876543210', $third]);

        $cited = $provider->citedPolicyVersions();
        sort($cited);
        $this->assertSame(['0123456789ab', 'ba9876543210'], $cited);
    }

    /**
     * What the renter wrote on their tracking page (#1966, lot C) is in
     * their copy, and goes with a booking that is deleted; who wrote
     * « Écrire au locataire » is let go of like any other action.
     */
    public function testTheRentersPageMessagesAreCopiedAndGoWithTheirBooking(): void
    {
        $booking = $this->booking('LOC-1', 'renter@example.org', 'Léa Dupont', 'received');
        (new \Modules\Rental\Repository\RentalRenterMessageRepository($this->pdo, $this->encryption))
            ->create($booking, 'Peut-on arriver à 17h ?', new \DateTimeImmutable('2027-06-01 10:00:00'));
        $subject = new PrivacySubject([], [], ['renter@example.org']);
        $provider = new RentalPersonalDataProvider($this->context);

        $messages = self::block($provider->export($subject), 'Messages écrits depuis votre page de suivi')->records;
        $this->assertSame([['Référence' => 'LOC-1', 'Date' => '2027-06-01 10:00:00', 'Message' => 'Peut-on arriver à 17h ?']], $messages);

        $this->eraseAsPreviewed($provider, $subject);
        $this->assertSame(0, $this->countWhere('rental_booking_renter_messages', 'booking_id = ?', [$booking]));
    }

    public function testAWrittenMessageKeepsItsWordsAndLosesItsAuthor(): void
    {
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $booking = $this->booking('LOC-1', 'renter@example.org', 'Léa Dupont', 'confirmed');
        $this->pdo->prepare(
            "INSERT INTO rental_booking_sent_emails (booking_id, kind, recipient_encrypted, subject_encrypted,
                body_text_encrypted, body_html_encrypted, document_ids, message_id, status, sent_at, author_member_id)
             VALUES (?, 'rental.message', 'x', 'x', 'x', 'x', '', '<m@x>', 'sent', '2027-06-01 10:00:00', ?)"
        )->execute([$booking, $tom]);
        $subject = new PrivacySubject([$tom]);
        $provider = new RentalPersonalDataProvider($this->context);

        $this->assertSame(1, self::lineCount($provider->erasurePreview($subject, self::erasureContext()), 'recorded_actions'));
        $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(1, $this->countWhere('rental_booking_sent_emails', 'booking_id = ? AND author_member_id IS NULL', [$booking]));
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

    private function document(int $booking, int $file): void
    {
        $this->pdo->prepare("INSERT INTO rental_documents (booking_id, file_id, document_type) VALUES (?, ?, 'other')")
            ->execute([$booking, $file]);
    }

    /**
     * @param list<\Core\Privacy\PersonalFile> $files
     * @return list<string>
     */
    private static function paths(array $files): array
    {
        return array_map(static fn($file): string => $file->relativePath, $files);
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
