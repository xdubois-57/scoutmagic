<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Core\File\AttachedFileRemover;
use Core\Journal\JournalService;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Repository\RentalStayRepository;
use Modules\Rental\Stay\Incident;
use Modules\Rental\Stay\IncidentBasis;
use Modules\Rental\Stay\IncidentDecision;
use Modules\Rental\Stay\InventoryKind;
use Modules\Rental\Stay\MeterConsumption;
use Modules\Rental\Stay\MeterKind;
use Modules\Rental\Stay\MeterReading;
use Modules\Rental\Stay\ReadingPhase;
use Modules\Rental\Stay\RenterIncidents;
use Modules\Rental\Stay\Settlement;
use Modules\Rental\Stay\SettlementCalculator;
use Modules\Rental\Stay\SettlementLine;
use Modules\Rental\Support;

/**
 * The stay itself (§6.21–§6.23): what was read, what was found, what it all
 * comes to.
 *
 * **The financial decision stays human, everywhere.** An incident becomes a
 * charge only because a manager said so; a settlement becomes binding only
 * because a manager validated it; a meter that reads backwards produces a
 * warning rather than a number. Nothing here decides money on its own.
 *
 * **A settlement never touches the agreed price.** `Stay\
 * SettlementCalculator` takes the agreed quote as an input and returns new
 * lines; this service persists those lines into `rental_settlements` and
 * never calls `setAgreedPrice()`. The separation is structural, not a rule
 * to remember.
 *
 * **A validated settlement is immutable.** Recomputing after validation
 * produces a new version beside it, exactly like a contract.
 *
 * Never reads `$_POST`/`$_SESSION`, and never puts a renter's identity in
 * the journal — incidents are journaled by booking and amount only, which
 * is why their descriptions are encrypted in the first place.
 */
class RentalStayService
{
    /** The longest « En attente de… » a decision keeps (#980). */
    public const INCIDENT_AWAITING_MAX = 200;
    /** The longest reference — an insurer's file number. */
    public const INCIDENT_REFERENCE_MAX = 100;
    /** The longest reason for not billing a damage. */
    public const INCIDENT_WAIVE_REASON_MAX = 500;

    /** The photos one incident keeps (#989): an overall view, then close-ups. */
    public const MAX_INCIDENT_PHOTOS = 5;

    /** Why an incident's photos no longer change (#989). */
    public const INCIDENT_PHOTOS_FROZEN = "L'état des lieux de sortie est validé : les photos des incidents ne se "
        . 'modifient plus.';

    /** Why a settlement does not validate while a damage is assessed (#980). */
    public const SETTLEMENT_WAITS_FOR_ASSESSMENT = "Un dégât est en cours d'évaluation : le décompte se valide "
        . "une fois l'incident tranché, sur la page État des lieux.";
    /** Why a version computed from other decisions does not validate (#980). */
    public const SETTLEMENT_OUTDATED = 'Ce décompte ne reflète pas les incidents tels qu\'ils sont tranchés : '
        . 'enregistrez-en un nouveau pour le valider.';

    public function __construct(
        private RentalStayRepository $stayRepository,
        private BookingAudit $bookingAudit,
        private RentalPricingService $pricingService,
        private SettlementCalculator $calculator,
        private JournalService $journal,
        /**
         * Optional (§6.19): null without the Finance module, in which case
         * "already paid" is zero and the settlement is a statement of what
         * is owed rather than of what is left.
         */
        private ?RentalPaymentService $paymentService = null,
        /**
         * Deletes the file of a photo taken off a reading or an incident
         * (#989), with its thumbnail. Null leaves the file in place — a
         * `files` row nothing points at — which is what a caller with no
         * storage (a scheduled task reading the stay) can live with.
         */
        private ?AttachedFileRemover $fileRemover = null
    ) {
    }

    // ── Meters (§6.22) ──────────────────────────────────────────────────

    /**
     * @throws RentalException
     */
    public function addMeter(
        int $assetId,
        string $label,
        MeterKind $kind,
        string $unit,
        ?int $feeId,
        int $sortOrder = 0
    ): int {
        $label = trim($label);
        if ($label === '') {
            throw new RentalException('Un compteur a besoin d\'un nom.');
        }

        return $this->stayRepository->createMeter(
            $assetId,
            $label,
            $kind,
            trim($unit) !== '' ? trim($unit) : $kind->defaultUnit(),
            $feeId,
            $sortOrder
        );
    }

    /**
     * @return \Modules\Rental\Stay\RentalMeter[]
     */
    public function metersFor(int $assetId, bool $activeOnly = true): array
    {
        return $this->stayRepository->findMeters($assetId, $activeOnly);
    }

    /**
     * Retires a meter rather than deleting it: readings already taken
     * against it are evidence for a settlement.
     */
    public function retireMeter(int $assetId, int $meterId): void
    {
        $meter = $this->stayRepository->findMeter($meterId);
        if ($meter === null || $meter->assetId !== $assetId) {
            return;
        }

        $this->stayRepository->deactivateMeter($meterId);
    }

    /**
     * @throws RentalException
     */
    public function recordReading(
        RentalBooking $booking,
        int $assetId,
        int $meterId,
        ReadingPhase $phase,
        ?string $rawValue,
        \DateTimeImmutable $readAt,
        ?int $fileId,
        ?string $comment,
        ?int $actorMemberId
    ): void {
        // A reading belongs to its inventory (#708, IT-17): frozen with it
        // once validated, and the departure one waits for the arrival.
        $this->assertPhaseOpen($booking->id, $phase);

        $meter = $this->stayRepository->findMeter($meterId);
        // The asset check is the guard that matters: a meter id alone must
        // not let a manager of one asset write onto another's booking.
        if ($meter === null || $meter->assetId !== $assetId) {
            throw new RentalException("Ce compteur n'existe pas pour ce bien.");
        }

        $value = MeterReading::parse($rawValue);
        if ($value === null) {
            throw new RentalException('Le relevé doit être un nombre, par exemple 1234,567.');
        }

        if ($value < 0) {
            throw new RentalException('Un index de compteur ne peut pas être négatif.');
        }

        // A reading keeps one photo (#989): a new one replaces the old,
        // whose file goes rather than staying behind with nothing pointing
        // at it.
        $replacedFileId = $fileId !== null
            ? $this->stayRepository->findReading($booking->id, $meterId, $phase)?->fileId
            : null;

        $saved = $this->stayRepository->saveReading(
            $booking->id,
            $meterId,
            $phase,
            $value,
            $readAt,
            $fileId,
            $comment,
            $actorMemberId
        );
        if (!$saved) {
            // Validated by someone else since the check above — the write
            // itself refused it — or a correction that changed nothing.
            $this->assertPhaseOpen($booking->id, $phase);
        }

        if ($saved && $replacedFileId !== null && $replacedFileId !== $fileId) {
            $this->fileRemover?->removeOrphan($replacedFileId);
        }

        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::STATUS_CHANGED,
            null,
            $meter->label . ' : ' . MeterReading::format($value),
            'Relevé ' . mb_strtolower($phase->label()),
            $actorMemberId
        );
    }

    /**
     * Takes the photo off a reading (#989), until its phase is validated —
     * then the renter holds the PDF it was read into. The file goes with
     * its thumbnail.
     *
     * @throws RentalException
     */
    public function removeReadingPhoto(
        RentalBooking $booking,
        int $assetId,
        int $meterId,
        ReadingPhase $phase
    ): void {
        $this->assertPhaseOpen($booking->id, $phase);

        $meter = $this->stayRepository->findMeter($meterId);
        if ($meter === null || $meter->assetId !== $assetId) {
            throw new RentalException("Ce compteur n'existe pas pour ce bien.");
        }

        $reading = $this->stayRepository->findReading($booking->id, $meterId, $phase);
        if ($reading === null || $reading->fileId === null) {
            throw new RentalException("Ce relevé n'a pas de photo.");
        }

        if (!$this->stayRepository->clearReadingPhoto($reading->id, $booking->id, $reading->fileId, $phase)) {
            // Validated by someone else since the check above: the write
            // itself refused it. Or the photo was already replaced.
            $this->assertPhaseOpen($booking->id, $phase);
            throw new RentalException("Ce relevé n'a pas de photo.");
        }

        $this->fileRemover?->removeOrphan($reading->fileId);
    }

    /**
     * Every meter of the asset paired with its two readings and its cost.
     *
     * @return MeterConsumption[]
     */
    public function consumptionsFor(RentalBooking $booking, int $assetId): array
    {
        $fees = $this->pricingService->loadSettings($assetId)->fees;
        $readings = $this->stayRepository->findReadings($booking->id);

        $consumptions = [];
        foreach ($this->stayRepository->findMeters($assetId) as $meter) {
            $consumptions[] = MeterConsumption::of(
                $meter,
                $readings[$meter->id . '.' . ReadingPhase::ARRIVAL->value] ?? null,
                $readings[$meter->id . '.' . ReadingPhase::DEPARTURE->value] ?? null,
                SettlementCalculator::feeFor($meter->feeId, $fees)
            );
        }

        return $consumptions;
    }

    // ── Inventory (§6.23) ───────────────────────────────────────────────

    /**
     * Adds an item at the end of the asset's checklist (#708, IT-10).
     *
     * @throws RentalException
     */
    public function addInventoryItem(
        int $assetId,
        string $label,
        InventoryKind $kind = InventoryKind::QUANTITY,
        ?int $expectedCount = null
    ): int {
        $label = trim($label);
        if ($label === '') {
            throw new RentalException("Un élément d'inventaire a besoin d'un libellé.");
        }

        return $this->stayRepository->createInventoryItem(
            $assetId,
            mb_substr($label, 0, 160),
            $kind,
            self::expectedCountFor($kind, $expectedCount)
        );
    }

    /**
     * @return array<int, array{id: int, label: string, kind: InventoryKind, expected_count: ?int, sort_order: int}>
     */
    public function inventoryTemplateFor(int $assetId): array
    {
        return $this->stayRepository->findInventoryItems($assetId);
    }

    /**
     * @return array{id: int, label: string, kind: InventoryKind, expected_count: ?int, sort_order: int}|null
     */
    public function inventoryItem(int $assetId, int $itemId): ?array
    {
        return $this->stayRepository->findInventoryItem($assetId, $itemId);
    }

    /**
     * Changes an item's sort or expected count, in place on the Gabarits
     * page (#708, IT-10). Copies already frozen in a booking do not move.
     *
     * @throws RentalException
     */
    public function updateInventoryItem(int $assetId, int $itemId, InventoryKind $kind, ?int $expectedCount): void
    {
        if ($this->stayRepository->findInventoryItem($assetId, $itemId) === null) {
            throw new RentalException("Cet élément n'existe pas dans le modèle de ce bien.");
        }

        $this->stayRepository->updateInventoryItemKind($itemId, $kind, self::expectedCountFor($kind, $expectedCount));
    }

    /**
     * The order a manager dragged the checklist into — the order copied
     * into each booking at confirmation.
     *
     * @param int[] $itemIds
     */
    public function reorderInventory(int $assetId, array $itemIds): void
    {
        $this->stayRepository->reorderInventoryItems($assetId, $itemIds);
    }

    /**
     * @throws RentalException
     */
    public function removeInventoryItem(int $assetId, int $itemId): void
    {
        // The asset check is the guard that matters: an item id alone must
        // not let a manager of one asset empty another's checklist.
        if ($this->stayRepository->findInventoryItem($assetId, $itemId) === null) {
            throw new RentalException("Cet élément n'existe pas dans le modèle de ce bien.");
        }

        $this->stayRepository->deactivateInventoryItem($itemId);
    }

    /**
     * @throws RentalException
     */
    private static function expectedCountFor(InventoryKind $kind, ?int $expectedCount): ?int
    {
        $count = $kind->normaliseCount($expectedCount);
        if ($count !== null && ($count < 1 || $count > 65535)) {
            throw new RentalException('Le nombre attendu doit être un nombre entier d\'au moins 1.');
        }

        return $count;
    }

    /**
     * Copies the asset's checklist into the booking — called at
     * confirmation (§6.23).
     *
     * Idempotent, and deliberately so: confirmation can be reached more than
     * once in a booking's life, and re-snapshotting would overwrite a
     * completed inventory with blanks.
     */
    public function snapshotInventory(RentalBooking $booking, int $assetId): bool
    {
        return $this->stayRepository->snapshotInventory($booking->id, $assetId);
    }

    /**
     * @return array<
     *     int,
     *     array{
     *         id: int,
     *         label: string,
     *         kind: InventoryKind,
     *         expected_count: ?int,
     *         sort_order: int,
     *         arrival_value: ?string,
     *         departure_value: ?string,
     *         arrival_note: ?string,
     *         departure_note: ?string
     *     }
     * >
     */
    public function inventoryFor(int $bookingId): array
    {
        return $this->stayRepository->findBookingInventory($bookingId);
    }

    /**
     * Whether this asset's inventories are kept on the site (#708, IT-17):
     * it has items to check or meters to read. Without either, each
     * walk-through is a minimal inventory (#989, lot G): one statement,
     * signed on the same screen.
     */
    public function keepsInventory(int $assetId): bool
    {
        return $this->inventoryTemplateFor($assetId) !== [] || $this->metersFor($assetId) !== [];
    }

    /**
     * The same question for one booking, read from what that booking will
     * actually be walked against: its own checklist once copied at the
     * confirmation (the asset's template may have changed since, either
     * way), the template before then; the asset's meters either way, since
     * meters are read live rather than copied. What the page, the
     * dashboard's steps, the reminders and the validation all agree on.
     */
    public function keepsInventoryFor(RentalBooking $booking): bool
    {
        $lines = $this->stayRepository->isInventorySnapshotted($booking->id)
            ? $this->inventoryFor($booking->id)
            : $this->inventoryTemplateFor($booking->assetId);

        return $lines !== [] || $this->metersFor($booking->assetId) !== [];
    }

    /**
     * The phases validated on this booking (#708, IT-17), keyed by phase.
     *
     * @return array<string, array{
     *     validated_at: \DateTimeImmutable,
     *     validated_by_member_id: ?int,
     *     validated_by_account_id: ?int,
     *     renter_signing: ?\Modules\Rental\Stay\RenterSigning,
     *     document_id: ?int,
     *     document_sha256: ?string,
     *     paper_sheet_document_id: ?int,
     *     scope: \Modules\Rental\Stay\InventoryScope,
     *     remark: ?string
     * }>
     */
    public function inventoryValidations(int $bookingId): array
    {
        return $this->stayRepository->findInventoryValidations($bookingId);
    }

    /**
     * What was found on one line (#708, IT-17): the value, which IS the
     * check, and the note beside it.
     *
     * Refused on a phase already validated — the renter holds its PDF —
     * and on the departure while the arrival is not validated: the
     * departure is read against the arrival.
     *
     * @throws RentalException
     */
    public function setInventoryValue(
        RentalBooking $booking,
        int $inventoryId,
        ReadingPhase $phase,
        string $rawValue,
        ?string $note
    ): void {
        // A checklist row id alone must not let a manager write onto
        // another booking's inventory.
        $line = null;
        foreach ($this->inventoryFor($booking->id) as $row) {
            if ($row['id'] === $inventoryId) {
                $line = $row;
            }
        }
        if ($line === null) {
            throw new RentalException("Cet élément n'appartient pas à cette réservation.");
        }

        $this->assertPhaseOpen($booking->id, $phase);

        try {
            $value = $line['kind']->parseValue($rawValue);
        } catch (\InvalidArgumentException $e) {
            throw new RentalException($line['label'] . ' : ' . $e->getMessage());
        }

        if (!$this->stayRepository->setInventoryValue($inventoryId, $phase, $value, $note)) {
            // Validated by someone else since the check above — the write
            // itself refused it — or a save that changed nothing.
            $this->assertPhaseOpen($booking->id, $phase);
        }
    }

    /**
     * Whether this phase may still be written: not validated, nor frozen
     * by a later phase, and — at the departure — once the arrival is
     * validated. There is no other way into the departure: an inventory
     * is never ticked by hand (#989, lot G), and an asset with nothing to
     * walk validates a minimal one.
     *
     * @throws RentalException
     */
    public function assertPhaseOpen(int $bookingId, ReadingPhase $phase): void
    {
        $validations = $this->inventoryValidations($bookingId);
        if (isset($validations[$phase->value])) {
            throw new RentalException(
                "L'état des lieux " . ($phase === ReadingPhase::ARRIVAL ? "d'entrée" : 'de sortie')
                . ' est validé et envoyé au locataire : il ne se modifie plus.'
            );
        }
        // The departure's PDF is read against the arrival: frozen with it,
        // whatever the arrival's own row says.
        foreach ($phase->frozenBy() as $later) {
            if ($later !== $phase && isset($validations[$later->value])) {
                throw new RentalException(
                    "L'état des lieux de sortie est validé et envoyé au locataire : celui d'entrée, sur lequel "
                    . 'il se lit, ne se modifie plus.'
                );
            }
        }
        if ($phase === ReadingPhase::DEPARTURE && !isset($validations[ReadingPhase::ARRIVAL->value])) {
            throw new RentalException("L'état des lieux de sortie commence une fois celui d'entrée validé.");
        }
    }

    /**
     * Freezes a phase (#708, IT-17). False when it already was.
     *
     * `$accountId` signed it and `$renterSigning` is what the renter did
     * (#989, lot E); `$scope` and `$remark` what a minimal one stated
     * (lot G). See `RentalStayRepository::recordInventoryValidation()`.
     */
    public function recordInventoryValidation(
        RentalBooking $booking,
        ReadingPhase $phase,
        \DateTimeImmutable $at,
        ?int $actorMemberId,
        ?int $accountId = null,
        \Modules\Rental\Stay\RenterSigning $renterSigning = \Modules\Rental\Stay\RenterSigning::ON_SITE,
        \Modules\Rental\Stay\InventoryScope $scope = \Modules\Rental\Stay\InventoryScope::FULL,
        ?string $remark = null
    ): bool {
        return $this->stayRepository->recordInventoryValidation(
            $booking->id,
            $phase,
            $at,
            $actorMemberId,
            $accountId,
            $renterSigning,
            $scope,
            $remark
        );
    }

    /**
     * The validation's PDF, and the SHA-256 of its file as filed (#989, lot
     * E) — and, signed on paper, the photo of the signed sheet (lot F).
     */
    public function attachInventoryDocument(
        RentalBooking $booking,
        ReadingPhase $phase,
        int $documentId,
        ?string $documentSha256 = null,
        ?int $paperSheetDocumentId = null
    ): void {
        $this->stayRepository->setInventoryValidationDocument(
            $booking->id,
            $phase,
            $documentId,
            $documentSha256,
            $paperSheetDocumentId
        );
    }

    // ── Incidents (§6.23) ───────────────────────────────────────────────

    /**
     * @param list<int> $fileIds its photos (#989), up to MAX_INCIDENT_PHOTOS
     * @throws RentalException
     */
    public function reportIncident(
        RentalBooking $booking,
        string $description,
        ?int $proposedAmountCents,
        array $fileIds,
        ?int $actorMemberId
    ): int {
        $description = trim($description);
        if ($description === '') {
            throw new RentalException('Décrivez ce qui a été constaté.');
        }

        if (count($fileIds) > self::MAX_INCIDENT_PHOTOS) {
            throw new RentalException(self::tooManyPhotos());
        }

        // Observed during the stay, until the departure inventory closes
        // it (#708, IT-17); deciding one stays possible after, since that
        // is a billing decision, not an observation.
        $closed = new RentalException(
            "L'état des lieux de sortie est validé : un incident ne se constate plus. Ceux déjà constatés se "
            . 'tranchent toujours.'
        );
        if (isset($this->inventoryValidations($booking->id)[ReadingPhase::DEPARTURE->value])) {
            throw $closed;
        }

        if ($proposedAmountCents !== null && $proposedAmountCents < 0) {
            throw new RentalException('Un montant ne peut pas être négatif.');
        }

        $id = $this->stayRepository->createIncident(
            $booking->id,
            $description,
            $proposedAmountCents,
            $fileIds,
            $actorMemberId
        );
        if ($id === null) {
            // Validated by someone else since the check above: the insert
            // itself refused it.
            throw $closed;
        }

        // Amount and ids only. The description is encrypted precisely
        // because it is about a renter's group (SECURITY.md §5).
        $this->journal->log(
            'rental',
            'rental_incident_reported',
            'info',
            'Incident constaté sur ' . $booking->reference,
            [
                'booking_id' => $booking->id,
                'incident_id' => $id,
                'proposed_cents' => $proposedAmountCents,
                'photos' => count($fileIds),
            ]
        );

        return $id;
    }

    /**
     * Adds photos to an incident already observed (#989, decision Q5),
     * until the departure inventory is validated — its PDF lists the
     * incidents, frozen with it — and up to MAX_INCIDENT_PHOTOS in all.
     * All or none.
     *
     * @param list<int> $fileIds
     * @throws RentalException
     */
    public function addIncidentPhotos(
        RentalBooking $booking,
        int $incidentId,
        array $fileIds,
        ?int $actorMemberId
    ): void {
        if ($fileIds === []) {
            throw new RentalException('Choisissez une photo à ajouter.');
        }

        $incident = $this->stayRepository->findIncident($incidentId);
        // The booking check is the guard that matters: an incident id
        // alone must not let a manager of one asset write onto another's.
        if ($incident === null || $incident->bookingId !== $booking->id) {
            throw new RentalException("Cet incident n'appartient pas à cette réservation.");
        }

        $this->assertIncidentPhotosOpen($booking->id);

        if (count($incident->photos) + count($fileIds) > self::MAX_INCIDENT_PHOTOS) {
            throw new RentalException(self::tooManyPhotos(true));
        }

        $added = $this->stayRepository->addIncidentPhotos(
            $incidentId,
            $booking->id,
            $fileIds,
            $actorMemberId,
            self::MAX_INCIDENT_PHOTOS
        );
        if (!$added) {
            // Something changed since the checks above, and the write
            // itself refused it: say which.
            $this->assertIncidentPhotosOpen($booking->id);
            throw new RentalException(self::tooManyPhotos(true));
        }

        $this->journal->log(
            'rental',
            'rental_incident_photo_added',
            'info',
            'Photo ajoutée à un incident de ' . $booking->reference,
            ['booking_id' => $booking->id, 'incident_id' => $incidentId, 'photos' => count($fileIds)]
        );
    }

    /**
     * Removes one photo of an incident (#989, decision Q5), until the
     * departure inventory is validated. The file goes with its thumbnail.
     *
     * @throws RentalException
     */
    public function removeIncidentPhoto(RentalBooking $booking, int $photoId): void
    {
        $photo = $this->stayRepository->findIncidentPhoto($photoId);
        if ($photo === null || $photo->bookingId !== $booking->id) {
            throw new RentalException("Cette photo n'appartient pas à cette réservation.");
        }

        $this->assertIncidentPhotosOpen($booking->id);

        if (!$this->stayRepository->deleteIncidentPhoto($photoId, $booking->id)) {
            // Validated by someone else since the check above — the write
            // itself refused it — or already removed.
            $this->assertIncidentPhotosOpen($booking->id);
            throw new RentalException("Cette photo n'appartient pas à cette réservation.");
        }

        $this->fileRemover?->removeOrphan($photo->fileId);

        $this->journal->log(
            'rental',
            'rental_incident_photo_removed',
            'info',
            "Photo retirée d'un incident de " . $booking->reference,
            ['booking_id' => $booking->id, 'incident_id' => $photo->incidentId, 'photo_id' => $photoId]
        );
    }

    /**
     * @throws RentalException
     */
    private function assertIncidentPhotosOpen(int $bookingId): void
    {
        if (isset($this->inventoryValidations($bookingId)[ReadingPhase::DEPARTURE->value])) {
            throw new RentalException(self::INCIDENT_PHOTOS_FROZEN);
        }
    }

    private static function tooManyPhotos(bool $toAnExistingIncident = false): string
    {
        return 'Un incident garde ' . self::MAX_INCIDENT_PHOTOS . ' photos au plus'
            . ($toAnExistingIncident ? " : retirez-en une avant d'en ajouter une autre." : '.');
    }

    /**
     * Records a manager's decision about a damage, in one of its three
     * states (#980) — « En cours d'évaluation » included: that is where
     * what the assessment waits for and its reference are written, and a
     * decided incident may go back to it.
     *
     * The three texts are optional and encrypted (repository). The reason
     * for not billing is kept only with « Ne pas facturer »; what an
     * assessment waits for and its reference stay whatever the state, an
     * insurer's file number being worth keeping once the damage is billed.
     * None of them reaches the history or the journal.
     *
     * @throws RentalException
     */
    public function decideIncident(
        RentalBooking $booking,
        int $incidentId,
        IncidentDecision $decision,
        ?int $decidedAmountCents,
        ?int $actorMemberId,
        ?string $awaiting = null,
        ?string $reference = null,
        ?string $waiveReason = null
    ): void {
        $incident = $this->stayRepository->findIncident($incidentId);
        if ($incident === null || $incident->bookingId !== $booking->id) {
            throw new RentalException("Cet incident n'existe pas.");
        }

        if ($decidedAmountCents !== null && $decidedAmountCents < 0) {
            throw new RentalException('Un montant ne peut pas être négatif.');
        }

        $awaiting = self::boundedText($awaiting, self::INCIDENT_AWAITING_MAX, '« En attente de… »');
        $reference = self::boundedText($reference, self::INCIDENT_REFERENCE_MAX, 'La référence');
        $waiveReason = $decision === IncidentDecision::WAIVE
            ? self::boundedText($waiveReason, self::INCIDENT_WAIVE_REASON_MAX, 'Le motif')
            : null;

        $this->stayRepository->decideIncident(
            $incidentId,
            $decision,
            $decidedAmountCents,
            $actorMemberId,
            $awaiting,
            $reference,
            $waiveReason
        );

        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::STATUS_CHANGED,
            $incident->decision->label(),
            $decision->label(),
            $decision === IncidentDecision::PENDING ? "Incident en cours d'évaluation" : 'Incident tranché',
            $actorMemberId
        );

        $this->journal->log(
            'rental',
            'rental_incident_decided',
            'info',
            'Incident tranché sur ' . $booking->reference . ' : ' . $decision->value,
            [
                'booking_id' => $booking->id,
                'incident_id' => $incidentId,
                'amount_cents' => $decidedAmountCents ?? $incident->proposedAmountCents,
            ]
        );
    }

    /**
     * A decision's optional text, trimmed — null when blank, refused when
     * longer than the form allows.
     *
     * @throws RentalException
     */
    private static function boundedText(?string $text, int $max, string $what): ?string
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > $max) {
            throw new RentalException($what . ' tient en ' . $max . ' caractères au plus.');
        }

        return $text;
    }

    /**
     * @return Incident[]
     */
    public function incidentsFor(int $bookingId): array
    {
        return $this->stayRepository->findIncidents($bookingId);
    }

    /**
     * « Incidents et dégâts » on the renter's tracking page (#980, §22.5):
     * the decided incidents — what was observed, when, billed or not — and
     * whether one is still being assessed.
     *
     * Built by its own query rather than filtered from `incidentsFor()`,
     * which decrypts every description: an assessment in progress must
     * never be constructed for this page, not merely left out of it
     * (ARCHITECTURE.md §7.6, rule 3). Nor does a waive reason travel.
     */
    public function renterIncidents(int $bookingId): RenterIncidents
    {
        return $this->stayRepository->findRenterIncidents($bookingId);
    }

    /**
     * The booking's incidents still being assessed, oldest first (#980):
     * while there is one, the settlement does not validate and the
     * security deposit stays held. Ids only — nothing is decrypted.
     *
     * @return list<int>
     */
    public function pendingIncidentIds(int $bookingId): array
    {
        return $this->stayRepository->pendingIncidentIds($bookingId);
    }

    public function hasIncidentUnderAssessment(int $bookingId): bool
    {
        return $this->stayRepository->pendingIncidentIds($bookingId) !== [];
    }

    /**
     * The fingerprint of the booking's incidents as they stand
     * (`Stay\IncidentBasis`): what a settlement version records, and what
     * it must still match to validate (#980). A caller that writes a
     * version by other means records this too.
     */
    public function incidentBasisHash(int $bookingId): string
    {
        return IncidentBasis::hashOf($this->stayRepository->findIncidents($bookingId));
    }

    /**
     * The unvalidated versions of this booking that no longer match its
     * incidents — the ones whose « Valider » gives way to a sentence (#980).
     *
     * @param Settlement[] $settlements
     * @return list<int> their ids
     */
    public function outdatedSettlementIds(int $bookingId, array $settlements): array
    {
        $current = null;
        $outdated = [];
        foreach ($settlements as $settlement) {
            if ($settlement->isValidated || $settlement->bookingId !== $bookingId) {
                continue;
            }
            $current ??= $this->incidentBasisHash($bookingId);
            if ($settlement->isOutdatedFor($current)) {
                $outdated[] = $settlement->id;
            }
        }

        return $outdated;
    }

    // ── The final settlement (§6.21) ────────────────────────────────────

    /**
     * Computes what the stay comes to, **without storing anything**.
     *
     * The preview a manager reads before deciding to record it. Separate
     * from `recordSettlement()` on purpose: looking must not create a
     * version, or a manager who opens the page twice ends up with two.
     *
     * With the booking's single receivable (issue #927), what was paid
     * includes the security deposit, so the balance is measured against the
     * kept amount: negative, it is everything to pay back, the deposit's
     * return included. The deposit is the one snapshotted on the booking
     * when the receivable was raised, not today's setting.
     *
     * @param SettlementLine[] $manualLines
     * @return array{
     *     lines: SettlementLine[],
     *     total_cents: int,
     *     kept_cents: int,
     *     balance_cents: int,
     *     security_deposit_withheld_cents: int,
     *     security_deposit_return_cents: int,
     *     paid_includes_security_deposit: bool,
     *     security_deposit_held_cents: ?int
     * }
     */
    public function previewSettlement(
        RentalBooking $booking,
        int $assetId,
        ?int $finalPersons,
        array $manualLines = [],
        ?PaymentSettings $paymentSettings = null
    ): array {
        $paymentSettings ??= $this->paymentService?->settingsFor($assetId) ?? new PaymentSettings();
        $paymentStatus = $this->paymentService?->statusFor($booking, $paymentSettings);
        $onReceivable = ($paymentStatus['communication'] ?? null) !== null;

        $computed = $this->calculator->compute(
            // Carrying the minimum it was made under, which a per-person
            // base line recomputed on the real head count never goes below.
            $booking->effectivePrice()?->withMinimumsFrom($this->pricingService->loadSettings($assetId)),
            $finalPersons,
            $this->consumptionsFor($booking, $assetId),
            $this->stayRepository->findIncidents($booking->id),
            $manualLines,
            (int) ($paymentStatus['received_cents'] ?? 0),
            $onReceivable
                ? ($paymentStatus['security_deposit']['amount_cents'] ?? null)
                : $paymentSettings->securityDepositAmount(),
            $onReceivable,
            $booking->estimatedPersons
        );

        // What of the security deposit the unit actually holds — all of it
        // once the agreed total came in, nothing before — so a refund of
        // overpaid rent is never called the deposit on screen.
        $computed['security_deposit_held_cents'] = $onReceivable
            ? (int) ($paymentStatus['security_deposit']['received_cents'] ?? 0)
            : null;

        return $computed;
    }

    /**
     * Records a new settlement version.
     *
     * Always a new version, never an edit: the previous one may already have
     * been sent, and §6.21 requires a change after validation to be
     * historised rather than applied in place.
     *
     * @param SettlementLine[] $manualLines
     * @throws RentalException
     */
    public function recordSettlement(
        RentalBooking $booking,
        int $assetId,
        ?int $finalPersons,
        array $manualLines,
        ?int $actorMemberId,
        ?PaymentSettings $paymentSettings = null
    ): Settlement {
        if ($finalPersons !== null && $finalPersons < 0) {
            throw new RentalException('Le nombre de participants ne peut pas être négatif.');
        }

        $paymentSettings ??= $this->paymentService?->settingsFor($assetId) ?? new PaymentSettings();
        // Read BEFORE the lines are computed (#980): a decision landing in
        // between then outdates the version, which is refused at
        // validation — never the other way round, a fingerprint newer than
        // the lines it vouches for.
        $incidentBasisHash = $this->incidentBasisHash($booking->id);
        $computed = $this->previewSettlement($booking, $assetId, $finalPersons, $manualLines, $paymentSettings);

        $version = $this->stayRepository->claimNextSettlementVersion($booking->id);
        $paymentStatus = $this->paymentService?->statusFor($booking, $paymentSettings);

        $id = $this->stayRepository->createSettlement(
            $booking->id,
            $version,
            $finalPersons,
            $computed['lines'],
            $computed['total_cents'],
            (int) ($paymentStatus['received_cents'] ?? 0),
            $computed['balance_cents'],
            $computed['security_deposit_withheld_cents'],
            $computed['security_deposit_return_cents'],
            $actorMemberId,
            $computed['kept_cents'],
            $incidentBasisHash
        );

        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::PRICE_CHANGED,
            null,
            Support::euros($computed['total_cents']),
            'Décompte final v' . $version,
            $actorMemberId
        );

        $this->journal->log(
            'rental',
            'rental_settlement_recorded',
            'info',
            'Décompte final v' . $version . ' pour ' . $booking->reference,
            [
                'booking_id' => $booking->id,
                'settlement_id' => $id,
                'total_cents' => $computed['total_cents'],
                'balance_cents' => $computed['balance_cents'],
            ]
        );

        $settlement = $this->stayRepository->findSettlement($id);
        if ($settlement === null) {
            throw new RentalException("Le décompte n'a pas pu être enregistré.");
        }

        return $settlement;
    }

    /**
     * Validates a settlement, making it immutable — and brings the
     * booking's receivable to the amount it keeps (issue #927), so what
     * was received beyond it, the security deposit to give back first,
     * reads as an overpayment in Finances. The agreed price is untouched.
     *
     * The validation stands even if Finance fails afterwards: the payment
     * service journals that and says so in the booking's history.
     *
     * @throws RentalException
     */
    public function validateSettlement(
        RentalBooking $booking,
        int $settlementId,
        ?int $actorMemberId
    ): void {
        $settlement = $this->stayRepository->findSettlement($settlementId);
        if ($settlement === null || $settlement->bookingId !== $booking->id) {
            throw new RentalException("Ce décompte n'existe pas.");
        }

        // Refused, cancelled or expired since: its receivable is at 0, and
        // validating would bring it back up for a stay that is over.
        if ($booking->status->isAbandoned()) {
            throw new RentalException(
                'Cette réservation est ' . mb_strtolower($booking->status->label())
                . ' : son décompte ne se valide plus, et rien ne lui est plus demandé.'
            );
        }

        // A newer version already validated is the one that holds: an
        // older one validated afterwards would push its obsolete figure
        // onto the receivable.
        foreach ($this->stayRepository->findSettlements($booking->id) as $other) {
            if ($other->isValidated && $other->version > $settlement->version) {
                throw new RentalException(
                    'Le décompte v' . $other->version . ' est déjà validé : la v' . $settlement->version
                    . ' est dépassée et ne se valide plus.'
                );
            }
        }

        // A damage still being assessed holds the settlement — and with it
        // the security deposit — until it is decided (#980, chantier §2.4);
        // so does a decision taken since this version was recorded, whose
        // figures it does not carry (Settlement::isOutdatedFor()).
        if (!$settlement->isValidated) {
            if ($this->stayRepository->pendingIncidentIds($booking->id) !== []) {
                throw new RentalException(self::SETTLEMENT_WAITS_FOR_ASSESSMENT);
            }
            if ($settlement->isOutdatedFor($this->incidentBasisHash($booking->id))) {
                throw new RentalException(self::SETTLEMENT_OUTDATED);
            }
        }

        // The security deposit's share, derived from the money as it
        // stands now (#980, chantier §2.3): the refund owed comes first out
        // of the deposit. Only on the booking's single receivable — without
        // one the deposit is held by hand and the version keeps its figures.
        $securityDeposit = $this->securityDepositAtValidation($booking, $settlement);

        if (!$this->stayRepository->withBookingLocked(
            $booking->id,
            fn(): bool => $this->stayRepository->validateSettlement(
                $settlementId,
                $actorMemberId,
                $securityDeposit,
                $settlement->keptCents()
            )
        )) {
            // Sent back to its assessment since the check above: the write
            // itself refused it.
            if (!$settlement->isValidated && $this->stayRepository->pendingIncidentIds($booking->id) !== []) {
                throw new RentalException(self::SETTLEMENT_WAITS_FOR_ASSESSMENT);
            }
            if ($this->stayRepository->findSettlement($settlementId)?->isValidated !== true) {
                // Cancelled, refused or expired while this page was open.
                throw new RentalException('Cette réservation a changé entre-temps. Rechargez la page avant d\'agir.');
            }
            // Already validated: saying so beats silently re-stamping a
            // document somebody may already have acted on.
            throw new RentalException('Ce décompte est déjà validé. Enregistrez-en un nouveau pour le corriger.');
        }

        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::STATUS_CHANGED,
            null,
            'Décompte v' . $settlement->version . ' validé',
            'Décompte final',
            $actorMemberId
        );

        $this->paymentService?->settleAmount(
            $booking,
            $settlement->keptCents(),
            $actorMemberId,
            $securityDeposit['withheld_cents'] ?? $settlement->securityDepositWithheldCents ?? 0
        );
    }

    /**
     * @return array{withheld_cents: int, return_cents: int}|null null without the booking's single receivable
     */
    private function securityDepositAtValidation(RentalBooking $booking, Settlement $settlement): ?array
    {
        if ($this->paymentService === null) {
            return null;
        }

        $status = $this->paymentService->statusFor(
            $booking,
            $this->paymentService->settingsFor($booking->assetId)
        );
        if (($status['communication'] ?? null) === null) {
            return null;
        }

        return SettlementCalculator::securityDepositAtSettlement(
            $status['security_deposit']['amount_cents'] ?? null,
            (int) $status['received_cents'],
            $settlement->keptCents()
        );
    }

    /**
     * @return Settlement[]
     */
    public function settlementsFor(int $bookingId): array
    {
        return $this->stayRepository->findSettlements($bookingId);
    }

    public function latestSettlement(int $bookingId): ?Settlement
    {
        return $this->stayRepository->findLatestSettlement($bookingId);
    }

    // ── A decision taken after validation (#980, chantier decision 2.8) ─────────

    /**
     * The booking's latest validated settlement — the one that holds, and
     * the one an invoice bills.
     *
     * @param Settlement[]|null $settlements the booking's, when the caller has them
     */
    public function latestValidatedSettlement(int $bookingId, ?array $settlements = null): ?Settlement
    {
        $latest = null;
        foreach ($settlements ?? $this->stayRepository->findSettlements($bookingId) as $settlement) {
            if ($settlement->bookingId === $bookingId && $settlement->isValidated
                && ($latest === null || $settlement->version > $latest->version)
            ) {
                $latest = $settlement;
            }
        }

        return $latest;
    }

    /**
     * Whether an incident was decided after the latest validated settlement
     * in a way it does not carry — what « Le décompte validé ne tient pas
     * compte de la décision du … » says on « Facture » — and, if so, that
     * settlement and the date of the latest such decision.
     *
     * Null when nothing was decided since; when the incidents came back to
     * what the settlement was computed from (its fingerprint matches); and
     * when a version recorded after that decision already carries it —
     * its own « Valider » is then the next step, not a banner.
     *
     * @param Settlement[] $settlements the booking's
     * @return array{settlement: Settlement, decided_at: \DateTimeImmutable}|null
     */
    public function decisionAfterValidation(int $bookingId, array $settlements): ?array
    {
        $validated = $this->latestValidatedSettlement($bookingId, $settlements);
        if ($validated === null || $validated->validatedAt === null) {
            return null;
        }

        $incidents = $this->stayRepository->findIncidents($bookingId);
        $decidedAt = null;
        foreach ($incidents as $incident) {
            if ($incident->decidedAt !== null && $incident->decidedAt > $validated->validatedAt
                && ($decidedAt === null || $incident->decidedAt > $decidedAt)
            ) {
                $decidedAt = $incident->decidedAt;
            }
        }
        if ($decidedAt === null) {
            return null;
        }

        $current = IncidentBasis::hashOf($incidents);
        if ($validated->incidentBasisHash !== null && hash_equals($validated->incidentBasisHash, $current)) {
            return null;
        }
        foreach ($settlements as $settlement) {
            if (!$settlement->isValidated && $settlement->version > $validated->version
                && $settlement->createdAt >= $decidedAt && !$settlement->isOutdatedFor($current)
            ) {
                return null;
            }
        }

        return ['settlement' => $validated, 'decided_at' => $decidedAt];
    }

    /**
     * Records a version that takes the latest validated settlement's lines
     * and the incidents as they are decided now (#980, chantier decision 2.8, Q12):
     * the participants, the consumptions, the gesture and every other line
     * are carried across as validated; only the incident lines are those of
     * today — a damage charged since appears, one waived since goes. The
     * validated version stays as it is.
     *
     * The fingerprint is read before the lines, like `recordSettlement()`
     * does, so the version validates under lot C's rules and no other.
     *
     * @throws RentalException
     */
    public function recordSettlementFromValidated(
        RentalBooking $booking,
        int $assetId,
        ?int $actorMemberId,
        ?PaymentSettings $paymentSettings = null
    ): Settlement {
        $validated = $this->latestValidatedSettlement($booking->id);
        if ($validated === null) {
            throw new RentalException('Aucun décompte validé à reprendre : enregistrez un décompte.');
        }

        $paymentSettings ??= $this->paymentService?->settingsFor($assetId) ?? new PaymentSettings();
        $incidentBasisHash = $this->incidentBasisHash($booking->id);

        $carried = array_values(array_filter(
            $validated->lines,
            static fn(SettlementLine $line): bool => $line->origin !== SettlementLine::ORIGIN_INCIDENT
        ));

        $paymentStatus = $this->paymentService?->statusFor($booking, $paymentSettings);
        $onReceivable = ($paymentStatus['communication'] ?? null) !== null;
        $receivedCents = (int) ($paymentStatus['received_cents'] ?? 0);

        // No quote and no consumptions: what they gave is in the carried
        // lines already, as validated. The incidents give today's lines.
        $computed = $this->calculator->compute(
            null,
            null,
            [],
            $this->stayRepository->findIncidents($booking->id),
            $carried,
            $receivedCents,
            $onReceivable
                ? ($paymentStatus['security_deposit']['amount_cents'] ?? null)
                : $paymentSettings->securityDepositAmount(),
            $onReceivable
        );

        $version = $this->stayRepository->claimNextSettlementVersion($booking->id);
        $id = $this->stayRepository->createSettlement(
            $booking->id,
            $version,
            $validated->finalPersons,
            self::inSettlementOrder($computed['lines']),
            $computed['total_cents'],
            $receivedCents,
            $computed['balance_cents'],
            $computed['security_deposit_withheld_cents'],
            $computed['security_deposit_return_cents'],
            $actorMemberId,
            $computed['kept_cents'],
            $incidentBasisHash
        );

        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::PRICE_CHANGED,
            null,
            Support::euros($computed['total_cents']),
            'Décompte final v' . $version . ' (repris de la v' . $validated->version . ')',
            $actorMemberId
        );

        $this->journal->log(
            'rental',
            'rental_settlement_recorded',
            'info',
            'Décompte final v' . $version . ' pour ' . $booking->reference,
            [
                'booking_id' => $booking->id,
                'settlement_id' => $id,
                'from_settlement_id' => $validated->id,
                'total_cents' => $computed['total_cents'],
                'balance_cents' => $computed['balance_cents'],
            ]
        );

        return $this->stayRepository->findSettlement($id)
            ?? throw new RentalException("Le décompte n'a pas pu être enregistré.");
    }

    /**
     * The order `SettlementCalculator` writes lines in — the stay, the
     * damage, then what a manager added — so a carried version reads like
     * any other. Stable within each group.
     *
     * @param SettlementLine[] $lines
     * @return SettlementLine[]
     */
    private static function inSettlementOrder(array $lines): array
    {
        $rank = static fn(SettlementLine $line): int => match ($line->origin) {
            SettlementLine::ORIGIN_AGREED, SettlementLine::ORIGIN_PER_PERSON, SettlementLine::ORIGIN_METER => 0,
            SettlementLine::ORIGIN_INCIDENT => 1,
            default => 2,
        };
        usort($lines, static fn(SettlementLine $a, SettlementLine $b): int => $rank($a) <=> $rank($b));

        return $lines;
    }
}
