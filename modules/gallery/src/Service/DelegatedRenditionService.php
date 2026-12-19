<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Service;

use Core\Http\Response;
use Modules\Gallery\Api\DelegatedRenditionServer;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;

/**
 * Api\DelegatedRenditionServer: one photo rendition of an owner's delegated
 * album, for an owning module's own route.
 *
 * Finds the media inside the album of the owner the caller resolved, and
 * hands it to DelegatedMediaDelivery — the very delivery
 * Controller\GalleryController::serveMedia() uses for a delegated album, so
 * the guarantees cannot differ between the two routes (issue #1891).
 */
class DelegatedRenditionService implements DelegatedRenditionServer
{
    public function __construct(
        private AlbumRepository $albumRepository,
        private MediaRepository $mediaRepository,
        private DelegatedMediaDelivery $delivery
    ) {
    }

    public function respond(string $ownerType, int $ownerId, int $mediaId, string $size): Response
    {
        if (!in_array($size, self::SIZES, true)) {
            return new Response('Not Found', 404);
        }

        // The album is found from its OWNER, never from the media: a media
        // id a client chose is only ever looked for inside the album of the
        // entity the caller resolved itself.
        $album = $this->albumRepository->findByOwner($ownerType, $ownerId);
        $media = $this->mediaRepository->findById($mediaId);
        if (
            $album === null
            || !$album->isDelegated()
            || $media === null
            || $media->albumId !== $album->id
            || $media->isVideo()
            || $media->processingStatus !== Media::STATUS_DONE
        ) {
            return new Response('Not Found', 404);
        }

        return $this->delivery->deliver($album, $media, $size);
    }
}
