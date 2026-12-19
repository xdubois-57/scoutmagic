<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Gallery;

use Core\Http\Response;
use Modules\Gallery\Api\DelegatedAlbum;
use Modules\Gallery\Api\DelegatedAlbumManager;
use Modules\Gallery\Api\DelegatedMedia;
use Modules\Gallery\Api\DelegatedRenditionServer;
use Modules\Gallery\Api\GalleryException;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Service\RentalException;

/**
 * The photo album of one rental asset (issue #1891): a DELEGATED gallery
 * album, owner type `rental_asset`, owner id the asset's id — one per
 * asset, by the gallery's own unique (owner_type, owner_id).
 *
 * **Not a second gallery.** Storage, resizing, metadata stripping, quotas
 * and the delivery of the bytes are the gallery module's, reached only
 * through its `Api\`. This class adds what is the rental module's own
 * business: which asset, that only photos go in, which photo is the cover
 * a visitor sees.
 *
 * **The gallery is optional.** Both collaborators are null when the
 * gallery module is off, and then {@see isAvailable()} is false and every
 * reader answers "no photo" — the asset's pages render exactly as before,
 * and nothing is destroyed: the album stays where it is, found again when
 * the module comes back.
 *
 * **Who may see what is decided by the callers**, on the asset they
 * resolved (RentalAsset::isPubliclyVisible(), RentalAuthorizationService);
 * like the gallery API it wraps, this performs no authorisation.
 */
class RentalAssetAlbum
{
    public const OWNER_TYPE = 'rental_asset';

    /** What a manager may upload: photos only, as the gallery accepts them. */
    public const PHOTO_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private ?DelegatedAlbumManager $albums = null,
        private ?DelegatedRenditionServer $renditions = null,
        // Where the first photo is recorded (has_photo_album), so that a
        // permanent deletion knows there is an album to remove even while
        // the gallery is off. Null only in tests that never add a photo.
        private ?RentalAssetRepository $assets = null
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->albums !== null && $this->renditions !== null;
    }

    /** The asset's album, or null — never created by a read. */
    public function find(RentalAsset $asset): ?DelegatedAlbum
    {
        return $this->albums?->findAlbum(self::OWNER_TYPE, $asset->id);
    }

    /**
     * The asset's media, in the order the manager chose.
     *
     * @return DelegatedMedia[]
     */
    public function media(RentalAsset $asset): array
    {
        $album = $this->find($asset);
        if ($album === null || $this->albums === null) {
            return [];
        }

        return $this->albums->listMedia($album->id);
    }

    /**
     * The photos a visitor can be shown: processed photos only, in order.
     *
     * @return DelegatedMedia[]
     */
    public function readyPhotos(RentalAsset $asset): array
    {
        return array_values(array_filter(
            $this->media($asset),
            static fn(DelegatedMedia $m): bool => self::isReadyPhoto($m)
        ));
    }

    /**
     * The photo that stands for the asset — the manager's choice while it
     * is a ready photo, otherwise the first ready one, otherwise none. A
     * cover deleted or still being processed therefore falls back on its
     * own, and an album with nothing ready has no cover at all: no empty
     * box, no broken image.
     */
    public function coverMediaId(RentalAsset $asset): ?int
    {
        $album = $this->find($asset);
        if ($album === null) {
            return null;
        }

        $ready = $this->readyPhotos($asset);
        foreach ($ready as $media) {
            if ($media->id === $album->coverMediaId) {
                return $media->id;
            }
        }

        return $ready[0]->id ?? null;
    }

    /**
     * Adds one photo, creating the album on the first one.
     *
     * The type is checked here, on the bytes, before the gallery sees the
     * file: the gallery would also accept a video, and this album is photos
     * only (no video is ever served publicly by the rental routes either).
     *
     * @param array<string, mixed> $uploadedFile a $_FILES entry
     * @throws RentalException with a French sentence for the manager
     */
    public function addPhoto(RentalAsset $asset, array $uploadedFile, int $accountId): DelegatedMedia
    {
        if ($this->albums === null) {
            throw new RentalException('Le module Galerie n\'est pas activé.');
        }

        $tmp = (string) ($uploadedFile['tmp_name'] ?? '');
        $mime = $tmp !== '' && is_file($tmp) ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) : '';
        if (!in_array($mime, self::PHOTO_MIME_TYPES, true)) {
            throw new RentalException('Seules les photos (JPEG, PNG ou WebP) peuvent être ajoutées.');
        }

        try {
            $album = $this->albums->ensureAlbum(
                self::OWNER_TYPE,
                $asset->id,
                $asset->name,
                date('Y-m-d'),
                $accountId
            );
            $this->assets?->markPhotoAlbum($asset->id);

            return $this->albums->addMedia($album->id, $uploadedFile, $accountId);
        } catch (GalleryException $e) {
            throw new RentalException($e->getMessage(), 0, $e);
        }
    }

    /** @throws RentalException */
    public function deleteMedia(RentalAsset $asset, int $mediaId): void
    {
        $this->onAlbum($asset, fn(DelegatedAlbum $album) => $this->albums?->deleteMedia($album->id, $mediaId));
    }

    /** @throws RentalException */
    public function setCover(RentalAsset $asset, int $mediaId): void
    {
        $this->onAlbum($asset, fn(DelegatedAlbum $album) => $this->albums?->setCover($album->id, $mediaId));
    }

    /**
     * @param array<int, int> $orderedMediaIds
     * @throws RentalException
     */
    public function reorder(RentalAsset $asset, array $orderedMediaIds): void
    {
        $this->onAlbum(
            $asset,
            fn(DelegatedAlbum $album) => $this->albums?->reorderMedia($album->id, $orderedMediaIds)
        );
    }

    /**
     * Deletes the album and every stored object of it — for an asset that
     * is itself being deleted for good. Nothing to do without an album.
     */
    public function deleteAlbumOf(int $assetId): void
    {
        if ($this->albums === null) {
            return;
        }
        $album = $this->albums->findAlbum(self::OWNER_TYPE, $assetId);
        if ($album !== null) {
            $this->albums->deleteAlbum($album->id);
        }
    }

    /**
     * One rendition of one of the asset's photos — a 404 for anything that
     * is not a processed photo of THIS asset's album, or without the
     * gallery. The caller has decided the visitor may see the asset.
     */
    public function serve(RentalAsset $asset, int $mediaId, string $size): Response
    {
        if ($this->renditions === null) {
            return new Response('Not Found', 404);
        }

        return $this->renditions->respond(self::OWNER_TYPE, $asset->id, $mediaId, $size);
    }

    public static function isReadyPhoto(DelegatedMedia $media): bool
    {
        return $media->mediaType !== 'video' && $media->processingStatus === 'done';
    }

    /**
     * @param callable(DelegatedAlbum): mixed $action
     * @throws RentalException
     */
    private function onAlbum(RentalAsset $asset, callable $action): void
    {
        $album = $this->find($asset);
        if ($album === null) {
            throw new RentalException('Ce bien n\'a pas encore de photo.');
        }

        try {
            $action($album);
        } catch (GalleryException $e) {
            throw new RentalException($e->getMessage(), 0, $e);
        }
    }
}
