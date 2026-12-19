<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Gallery;

use Modules\Gallery\Api\DelegatedAlbumDescriber;
use Modules\Rental\Repository\RentalAssetRepository;

/**
 * Names a rental asset's album on the gallery's storage administration
 * (Configuration › Galerie, the superadmin's list of delegated albums to
 * migrate between locations) — « Location : Local Saint-Georges » rather
 * than « rental_asset #3 » (issue #1891).
 *
 * **There is deliberately no access checker beside it.** A delegated album
 * the gallery's registry has no checker for is refused on every one of the
 * gallery's own routes (`/gallery/media/…`, its download) and left out of
 * the photo picker — which is exactly what this album needs: its photos are
 * served by the rental module's own routes, after the rental module's own
 * decision, and it must never appear in a general selector of albums.
 */
final class RentalAssetAlbumDescriber implements DelegatedAlbumDescriber
{
    public function __construct(private RentalAssetRepository $assets)
    {
    }

    public function supports(string $ownerType): bool
    {
        return $ownerType === RentalAssetAlbum::OWNER_TYPE;
    }

    public function describe(int $ownerId): ?string
    {
        $asset = $this->assets->findById($ownerId);

        return $asset !== null ? 'Location : ' . $asset->name : null;
    }
}
