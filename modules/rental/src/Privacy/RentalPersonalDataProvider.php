<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Privacy;

use Core\Config\SettingService;
use Core\Photo\ImageVariantService;
use Core\Privacy\BusinessReference;
use Core\Privacy\CitesPolicyVersions;
use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PersonalFile;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Core\Service\DateInput;
use Core\Security\EncryptionService;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Mail\RentalMessageConsumer;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalPrivacyRepository;
use Modules\Rental\Service\RentalPaymentService;
use Modules\Rental\Service\RentalRetentionService;

/**
 * What the rental module holds on a person, copied and erased
 * (docs/privacy/inventory.md, « rental », and section 5).
 *
 * **As a renter** (a third party, found by address, or by the account a
 * request was sent from):
 *
 * - a booking that gave rise to a contract or a payment is **kept** — it
 *   is the unit's contract and accounting record — until the module's own
 *   purge takes it: {@see RentalRetentionService}, `purge_retention_years`
 *   after the close of the scout year of the stay. The preview says until
 *   when. The mail filed under it follows it (inbound mail keeps it);
 * - any other booking is **deleted** now, with its documents, photos and
 *   history, and its reference is reported as a deleted
 *   {@see BusinessReference}, so that inbound mail deletes the mail filed
 *   under it — even with inbound mail switched off;
 * - an address of the person learned for somebody else's booking is
 *   removed from it; that booking stays.
 *
 * Its bookings cite a version of the privacy policy
 * ({@see CitesPolicyVersions}), which the core keeps archived for them.
 *
 * **As a manager** (a member): the management rights are deleted, and every
 * action recorded under their member or account id — a comment, a block,
 * a validation — keeps its content and loses its author. Those columns have
 * no foreign key, so without this they would point at an id that no longer
 * exists.
 */
final class RentalPersonalDataProvider implements PersonalDataProvider, CitesPolicyVersions
{
    private const BOOKINGS = 'bookings';
    private const KEPT_BOOKINGS = 'kept_bookings';
    private const LEARNED_ADDRESSES = 'learned_addresses';
    private const RETIRED_ADDRESSES = 'retired_addresses';
    private const MANAGERS = 'asset_managers';
    private const ACTIONS = 'recorded_actions';

    private RentalPrivacyRepository $repository;

    private EncryptionService $encryption;

    private SettingService $settings;

    private string $storagePath;

    /**
     * Finance's receivables, for the date of a kept booking's last payment
     * (#1533) — resolved as the purge resolves them, so the preview and the
     * purge read the same facts. Null with Finance disabled.
     */
    private ?ExpectedReceivableInterface $receivables;

    public function __construct(TaskContext $context, ?ExpectedReceivableInterface $receivables = null)
    {
        $this->repository = new RentalPrivacyRepository($context->connection->getPdo(), $context->encryption);
        $this->encryption = $context->encryption;
        $this->settings = $context->settings;
        $this->storagePath = $context->storagePath;
        $resolved = $receivables ?? $context->getOptional(ExpectedReceivableInterface::class);
        $this->receivables = $resolved instanceof ExpectedReceivableInterface ? $resolved : null;
    }

    public function moduleId(): string
    {
        return 'rental';
    }

    /**
     * A booking records the version of the privacy policy its renter took
     * note of: the version stays archived while a booking cites it.
     */
    public function citedPolicyVersions(): array
    {
        return $this->repository->citedPolicyVersions();
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $bookingIds = $this->bookingIds($subject);
        $bookings = $this->repository->bookings($bookingIds);
        $references = array_column($bookings, 'reference');

        return new PersonalDataExport([
            new PersonalDataBlock('Réservations des locaux', array_map(static fn(array $row): array => [
                'Référence' => $row['reference'],
                'Bien loué' => $row['asset'],
                'Arrivée' => $row['arrival_date'],
                'Départ' => $row['departure_date'],
                'État' => (BookingStatus::tryFrom($row['status']) ?? BookingStatus::RECEIVED)->label(),
                'Nom' => $row['name'],
                'Adresse e-mail' => $row['email'],
                'Téléphone' => $row['phone'],
                'Organisation' => $row['organisation'],
                'Objet de la location' => $row['purpose'],
                'Commentaire' => $row['comment'],
                'Facturation : nom' => $row['billing_name'],
                'Facturation : adresse' => $row['billing_address'],
                'Facturation : e-mail' => $row['billing_email'],
                'Contact sur place' => $row['on_site_name'],
                'Téléphone du contact sur place' => $row['on_site_phone'],
            ], $bookings), 'Les documents qui vous ont été remis (contrats, factures, états des lieux) et les copies '
                . 'signées que vous avez renvoyées sont joints ; les documents de travail des gestionnaires ne le sont '
                . 'pas.'),
            new PersonalDataBlock('Messages écrits depuis votre page de suivi', array_map(
                static fn(array $row): array => [
                    'Référence' => $row['reference'],
                    'Date' => $row['created_at'],
                    'Message' => $row['body'],
                ],
                $this->repository->renterMessages($bookingIds)
            )),
            new PersonalDataBlock('Réservations où votre adresse a été ajoutée', array_map(
                static fn(array $row): array => ['Référence' => $row['reference']],
                $this->repository->learnedAddressesOf($this->renterIndexes($subject), $bookingIds)
            )),
            new PersonalDataBlock('Biens dont vous êtes gestionnaire', array_map(static fn(array $row): array => [
                'Bien' => $row['asset'],
                'Actif' => $row['active'] ? 'oui' : 'non',
                'Contact montré au locataire' => $row['renter_contact'] ? 'oui' : 'non',
            ], $this->repository->managedAssetsOf($subject->memberIds()))),
        ], array_map(
            static fn(array $file): PersonalFile => new PersonalFile(
                'Pièce d\'une réservation (' . implode(', ', $references) . ')',
                $file['relative_path'],
                $file['encrypted'],
                $file['mime_type']
            ),
            $this->repository->renterFilesOf($bookingIds)
        ));
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        if ($subject->isEmpty()) {
            return ErasurePreview::none();
        }
        $bookingIds = $this->bookingIds($subject);
        $kept = $this->repository->keptBookings($bookingIds);
        $deletable = self::without($bookingIds, array_column($kept, 'id'));
        $files = $this->repository->filesOf($deletable);
        $members = $subject->memberIds();
        $accounts = $subject->userAccountIds();

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::BOOKINGS,
                'Vos demandes de location sans contrat ni paiement, avec leurs échanges, documents et photos',
                ErasureAction::Delete,
                count($deletable)
            ),
            new ErasurePreviewLine(
                self::KEPT_BOOKINGS,
                'Vos locations qui ont donné lieu à un contrat ou à un paiement, avec leurs documents',
                ErasureAction::Keep,
                count($kept),
                'Contrat et pièces comptables de l\'unité : conservés jusqu\'à la suppression automatique des '
                    . 'locations, à la fin du délai compté depuis la fin de l\'année scoute de leur dernier '
                    . 'mouvement (séjour, demande, clôture, modification ou paiement).',
                $this->keptUntil($this->withLastPayment($kept))
            ),
            new ErasurePreviewLine(
                self::LEARNED_ADDRESSES,
                'Votre adresse ajoutée à la réservation d\'une autre personne (la réservation reste)',
                ErasureAction::Delete,
                count($this->repository->learnedAddressesOf($this->renterIndexes($subject), $bookingIds))
            ),
            new ErasurePreviewLine(
                self::RETIRED_ADDRESSES,
                'L\'empreinte de votre adresse, remplacée sur la réservation d\'une autre personne',
                ErasureAction::Keep,
                $this->repository->countRetiredAddressesOf($this->renterIndexes($subject), $bookingIds),
                'Une empreinte, jamais l\'adresse : elle empêche votre adresse de rattacher du courrier à cette '
                    . 'réservation, et disparaît avec elle.'
            ),
            new ErasurePreviewLine(
                self::MANAGERS,
                'Vos droits de gestionnaire d\'un bien loué',
                ErasureAction::Delete,
                $this->repository->countManagersOf($members)
            ),
            new ErasurePreviewLine(
                self::ACTIONS,
                'Actions enregistrées à votre nom dans les locations (commentaires, validations, blocages) : '
                    . 'elles restent, sans votre nom',
                ErasureAction::Anonymise,
                $this->repository->countActionsOf($members, $accounts)
            ),
        ], array_map(
            static fn(string $reference): BusinessReference
                => new BusinessReference(RentalMessageConsumer::CONSUMER_ID, $reference),
            $this->repository->referencesOf($deletable)
        ), $this->personalFiles($files));
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $members = $subject->memberIds();
        $accounts = $subject->userAccountIds();
        // Every lookup before the first write: clearing the account of a
        // kept booking must not hide the bookings to delete.
        $bookingIds = $this->bookingIds($subject);
        $deletable = self::without($bookingIds, array_column($this->repository->keptBookings($bookingIds), 'id'));
        $learned = $this->repository->learnedAddressesOf($this->renterIndexes($subject), $bookingIds);
        $deleted = 0;
        $anonymised = 0;
        $files = [];

        if ($plan->covers(self::LEARNED_ADDRESSES)) {
            $deleted += $this->repository->deleteLearnedAddresses(array_column($learned, 'id'));
        }
        if ($plan->covers(self::ACTIONS)) {
            $anonymised += $this->repository->clearActionsOf($members, $accounts);
        }
        if ($plan->covers(self::BOOKINGS)) {
            $rows = $this->repository->filesOf($deletable);
            $deleted += $this->repository->deleteBookings($deletable, array_column($rows, 'id'));
            $files = $this->personalFiles($rows);
        }
        if ($plan->covers(self::MANAGERS)) {
            $deleted += $this->repository->deleteManagersOf($members);
        }

        return new ErasureResult($deleted, $anonymised, $files);
    }

    /** @return list<int> */
    private function bookingIds(PrivacySubject $subject): array
    {
        return $this->repository->bookingIdsOf($this->renterIndexes($subject), $subject->userAccountIds());
    }

    /** @return list<string> */
    private function renterIndexes(PrivacySubject $subject): array
    {
        return $subject->emailBlindIndexes($this->encryption, RentalBookingRepository::BLIND_INDEX_PURPOSE);
    }

    /**
     * $kept with each booking's last payment counted as a fact (#1533),
     * read from Finance exactly as RentalRetentionService::purge() reads
     * it — a confirmed booking never closed can be paid long after its
     * stay, and the purge waits for that payment to run out too.
     *
     * When Finance cannot answer, the purge keeps the booking until it can;
     * the preview then announces what the booking's own dates give, the
     * earliest the purge could act.
     *
     * @param list<array{id: int, last_fact: string, year_end: ?string, receivable_id: ?int}> $kept
     * @return list<array{id: int, last_fact: string, year_end: ?string, receivable_id: ?int}>
     */
    private function withLastPayment(array $kept): array
    {
        if ($this->receivables === null) {
            return $kept;
        }
        foreach ($kept as $i => $row) {
            if ($row['receivable_id'] === null) {
                continue;
            }
            try {
                $lastPayment = RentalRetentionService::lastPaymentDate($this->receivables->getReceivableMovements(
                    RentalPaymentService::SOURCE_MODULE,
                    $row['receivable_id']
                ));
            } catch (\Throwable) {
                continue;
            }
            if ($lastPayment !== null && $lastPayment > $row['last_fact']) {
                $kept[$i]['last_fact'] = $lastPayment;
                $kept[$i]['year_end'] = $this->repository->yearEndOf($lastPayment);
            }
        }

        return $kept;
    }

    /**
     * When the purge will have taken the last of the kept bookings: the
     * close of the scout year of each one's last fact (#1533), plus the
     * module's retention (a
     * value that is not a positive integer falls back on the default, as
     * the purge itself does).
     *
     * @param list<array{id: int, last_fact: string, year_end: ?string, receivable_id: ?int}> $kept
     */
    private function keptUntil(array $kept): ?\DateTimeImmutable
    {
        if ($kept === []) {
            return null;
        }
        $configured = $this->settings->get(RentalRetentionService::SETTING_RETENTION_YEARS, 'rental');
        $years = is_numeric($configured) && (int) $configured > 0
            ? (int) $configured
            : RentalRetentionService::DEFAULT_RETENTION_YEARS;
        $latest = max(array_map(static fn(array $row): string => $row['year_end'] ?? $row['last_fact'], $kept));

        return DateInput::requireFromStorage($latest, 'a kept booking\'s last fact')
            ->modify('+' . $years . ' years');
    }

    /**
     * The files and, for a photo, the thumbnails that have no row of their own.
     *
     * @param list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}> $rows
     * @return list<PersonalFile>
     */
    private function personalFiles(array $rows): array
    {
        $files = [];
        foreach ($rows as $row) {
            $files[] = new PersonalFile(
                'Pièce d\'une réservation',
                $row['relative_path'],
                $row['encrypted'],
                $row['mime_type']
            );
            foreach (ImageVariantService::derivativeRelativePaths($row['relative_path']) as $derivative) {
                if (is_file($this->storagePath . '/' . $derivative)) {
                    $files[] = new PersonalFile('Miniature d\'une photo d\'une réservation', $derivative, false);
                }
            }
        }

        return $files;
    }

    /**
     * @param list<int> $ids
     * @param list<int> $removed
     * @return list<int>
     */
    private static function without(array $ids, array $removed): array
    {
        return array_values(array_diff($ids, $removed));
    }
}
