<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Core\Journal\JournalService;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Gallery\RentalAssetAlbum;


/**
 * Asset lifecycle: create, edit the "général" section, archive, restore.
 *
 * Never reads `$_POST`/`$_SESSION` (ARCHITECTURE.md §13) — the Controller
 * reads the request and passes plain values in.
 *
 * **Each configuration section saves independently** (roadmap §6.4), so
 * `updateGeneral()` touches only the general fields. It is not an
 * "update the asset" method and must not grow into one: a two-hundred-field
 * single form is precisely what the module's configuration screen is
 * designed against, and a partial post that blanked a field the operator
 * could not even see would be the bug that follows from it.
 */
class RentalAssetService
{
    /**
     * The types a unit can let something out as, unless it configures its
     * own list (`asset_type_suggestions`).
     *
     * A **closed** list, offered as a `<select>`: "type" is what the public
     * index groups by and what a contract prints, so a free-text field
     * produced "Local", "local" and "Local scout" as three different kinds
     * of the same thing, and a typo was invisible until it reached a
     * document. The list stays in configuration rather than in an enum
     * precisely so a unit that lets out something nobody anticipated can
     * add it — once, deliberately, instead of retyping it per asset.
     */
    public const DEFAULT_TYPES = [
        'Local',
        'Salle',
        'Terrain',
        'Terrain de camp',
        'Tente',
        'Remorque',
        'Matériel',
        'Autre',
    ];

    /**
     * @param string[] $allowedTypes The closed list this install accepts.
     *   Empty falls back to DEFAULT_TYPES, so a misconfigured setting can
     *   never leave a unit unable to create anything at all.
     */
    public function __construct(
        private RentalAssetRepository $assetRepository,
        private RentalSlugGenerator $slugGenerator,
        private JournalService $journal,
        private array $allowedTypes = self::DEFAULT_TYPES,
        /**
         * The asset's photo album (issue #1891), removed with the asset.
         * Defaulted to one without the gallery, so existing constructions
         * keep working — and refuse to delete an asset that has photos.
         */
        private RentalAssetAlbum $album = new RentalAssetAlbum()
    ) {
    }

    /**
     * The configured comma-separated list, as an array.
     *
     * Here rather than in the composition root because the same parsing has
     * to hold for whoever reads the setting next, and a second copy is how
     * one of them starts trimming differently from the other.
     *
     * @return string[]
     */
    public static function parseTypeList(string $raw): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn(string $type) => $type !== ''
        ));
    }

    /**
     * The closed list, ready for a `<select>`.
     *
     * @return string[]
     */
    public function allowedTypes(): array
    {
        $types = array_values(array_filter(
            array_map('trim', $this->allowedTypes),
            static fn(string $type) => $type !== ''
        ));

        return $types !== [] ? $types : self::DEFAULT_TYPES;
    }

    /**
     * @throws RentalException on invalid input, with a user-facing French message.
     */
    public function create(
        string $name,
        string $assetType,
        ?int $capacity,
        int $quantity,
        ?string $arrivalTime,
        ?string $departureTime,
        ?string $emergencyPhone,
        bool $isPublic,
        ?int $userId = null,
        ?\Modules\Rental\Pricing\BillingUnit $billingUnit = null
    ): int {
        $name = trim($name);
        $assetType = trim($assetType);

        $this->validate($name, $assetType, $capacity, $quantity, $arrivalTime, $departureTime);

        $id = $this->assetRepository->create(
            $assetType,
            $name,
            $this->slugGenerator->generate($name),
            $capacity,
            $quantity,
            self::normalizeTime($arrivalTime),
            self::normalizeTime($departureTime),
            $emergencyPhone,
            $isPublic,
            $billingUnit
        );

        // The asset's own name is a chief's label for a building, not
        // personal data, so it is safe in the journal — the emergency phone
        // deliberately is not, and never appears here.
        $this->journal->log(
            'rental',
            'rental_asset_created',
            'info',
            'Bien de location créé : ' . $name,
            ['asset_id' => $id],
            $userId
        );

        return $id;
    }

    /**
     * @throws RentalException
     */
    public function updateGeneral(
        int $assetId,
        string $name,
        string $assetType,
        ?int $capacity,
        int $quantity,
        ?string $arrivalTime,
        ?string $departureTime,
        ?string $emergencyPhone,
        bool $isPublic,
        ?int $userId = null
    ): void {
        $asset = $this->requireAsset($assetId);

        $name = trim($name);
        $assetType = trim($assetType);
        $this->validate($name, $assetType, $capacity, $quantity, $arrivalTime, $departureTime);

        // The slug is minted once and kept: renaming an asset must not
        // break a link a renter already holds. It is only ever regenerated
        // when the stored slug is somehow empty (data predating this rule,
        // or an import), which is a repair, not a rename.
        $slug = $asset->slug !== '' ? $asset->slug : $this->slugGenerator->generate($name, $assetId);

        $this->assetRepository->updateGeneral(
            $assetId,
            $assetType,
            $name,
            $slug,
            $capacity,
            $quantity,
            self::normalizeTime($arrivalTime),
            self::normalizeTime($departureTime),
            $emergencyPhone,
            $isPublic
        );

        $this->journal->log(
            'rental',
            'rental_asset_updated',
            'info',
            'Bien de location modifié : ' . $name,
            ['asset_id' => $assetId],
            $userId
        );
    }

    /**
     * Archiving is the only way an asset ever leaves circulation once it has
     * any history: it disappears from public view and from new bookings
     * while staying fully readable to its managers, who still have past
     * bookings to settle. Deleting it instead would destroy the history the
     * accounting exercise and the retention aggregate both depend on
     * (roadmap §6.1, §6.35).
     */
    public function archive(int $assetId, ?int $userId = null): void
    {
        $asset = $this->requireAsset($assetId);
        $this->assetRepository->setArchived($assetId, true);

        $this->journal->log(
            'rental',
            'rental_asset_archived',
            'info',
            'Bien de location archivé : ' . $asset->name,
            ['asset_id' => $assetId],
            $userId
        );
    }

    public function restore(int $assetId, ?int $userId = null): void
    {
        $asset = $this->requireAsset($assetId);
        $this->assetRepository->setArchived($assetId, false);

        $this->journal->log(
            'rental',
            'rental_asset_restored',
            'info',
            'Bien de location désarchivé : ' . $asset->name,
            ['asset_id' => $assetId],
            $userId
        );
    }

    /**
     * Hard-deletes an asset that has no history whatsoever — the "I just
     * created this by mistake" case, and nothing else.
     *
     * Managers are not history: a grant is a configuration choice, and its
     * `ON DELETE CASCADE` cleans it up. Anything that records what actually
     * happened (a booking, and later its documents and ledger lines) makes
     * the asset undeletable, and archive() is the answer instead. Later
     * iterations extend hasHistory() as they add those tables; the method
     * exists now so there is exactly one place to extend.
     *
     * @throws RentalException when the asset has history.
     */
    public function delete(int $assetId, ?int $userId = null): void
    {
        // The check and the deletion are ONE decision, taken under the
        // asset's lock — the one every writer of a booking takes (#1307).
        // Between a check made outside it and the DELETE, a booking could
        // be validated, missed by the check and then taken with the asset by
        // `ON DELETE CASCADE`. The asset is read again under the lock too: it
        // may have gone while this request waited.
        $asset = $this->assetRepository->withAssetLocked($assetId, function () use ($assetId): RentalAsset {
            $asset = $this->requireAsset($assetId);

            if ($this->hasHistory($assetId)) {
                throw new RentalException(
                    'Ce bien a un historique de réservations : il peut être archivé, mais pas supprimé.'
                );
            }

            // Its photos go with it, through the gallery (issue #1891). With
            // the gallery off they cannot, and deleting the asset anyway
            // would leave them stored with nothing pointing at them.
            if (!$this->album->isAvailable() && $this->assetRepository->hasPhotoAlbum($assetId)) {
                throw new RentalException(
                    'Ce bien a une galerie photo : activez le module Galerie pour le supprimer avec ses photos, '
                    . 'ou archivez-le.'
                );
            }

            $this->assetRepository->delete($assetId);

            return $asset;
        });

        // After the row is gone and the lock released: removing stored
        // photos cannot be rolled back, so it never happens for a deletion
        // that was refused. The album is found by the asset's id, which
        // outlives the row. A failure leaves the asset deleted and says so.
        try {
            $this->album->deleteAlbumOf($assetId);
        } catch (\Throwable $e) {
            $this->journal->log(
                'rental',
                'rental_asset_album_delete_failed',
                'warning',
                'Bien supprimé, mais sa galerie photo n\'a pas pu être supprimée : ' . $asset->name,
                ['asset_id' => $assetId, 'error' => $e::class],
                $userId
            );
        }

        $this->journal->log(
            'rental',
            'rental_asset_deleted',
            'info',
            'Bien de location supprimé : ' . $asset->name,
            ['asset_id' => $assetId],
            $userId
        );
    }

    /**
     * Whether anything records what actually happened to this asset, making
     * it archivable but not deletable.
     *
     * Today that is its bookings, of any status — a cancelled one records
     * what happened too — and the bookings' own dependants (documents,
     * payments, stay data) cascade from them. Every table that records
     * history without hanging off a booking adds its check here, which is
     * why deletion goes through this one gate.
     */
    public function hasHistory(int $assetId): bool
    {
        return $this->assetRepository->hasBookings($assetId);
    }

    public function requireAsset(int $assetId): RentalAsset
    {
        $asset = $this->assetRepository->findById($assetId);
        if ($asset === null) {
            throw new RentalException("Ce bien n'existe pas ou plus.");
        }

        return $asset;
    }

    /**
     * @throws RentalException
     */
    private function validate(
        string $name,
        string $assetType,
        ?int $capacity,
        int $quantity,
        ?string $arrivalTime,
        ?string $departureTime
    ): void {
        if ($name === '') {
            throw new RentalException('Le nom du bien est obligatoire.');
        }

        if ($assetType === '') {
            throw new RentalException('Le type du bien est obligatoire.');
        }

        // Checked HERE, not only in the form: the `<select>` is what an
        // operator sees, and a closed list a POST can step around is not a
        // closed list at all.
        if (!in_array($assetType, $this->allowedTypes(), true)) {
            throw new RentalException(
                'Ce type de bien n\'existe pas. Choisissez-en un dans la liste, ou ajoutez le vôtre '
                . 'dans « Configuration > Locations ».'
            );
        }

        if ($quantity < 1) {
            throw new RentalException('La quantité doit valoir au moins 1.');
        }

        if ($capacity !== null && $capacity < 1) {
            throw new RentalException('La capacité doit être vide ou valoir au moins 1.');
        }

        foreach ([$arrivalTime, $departureTime] as $time) {
            if ($time !== null && trim($time) !== '' && self::normalizeTime($time) === null) {
                throw new RentalException("L'heure doit être au format HH:MM.");
            }
        }
    }

    /**
     * `HH:MM`, or null for "not set". A browser `<input type="time">` can
     * submit `HH:MM:SS`, so seconds are accepted and dropped rather than
     * rejected — the stored value is always the same shape whatever the
     * browser sent.
     */
    public static function normalizeTime(?string $time): ?string
    {
        $time = $time !== null ? trim($time) : '';
        if ($time === '') {
            return null;
        }

        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $time, $matches) !== 1) {
            return null;
        }

        return $matches[1] . ':' . $matches[2];
    }
}
