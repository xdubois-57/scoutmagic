<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Service;

use Core\Http\Response;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\Media;

/**
 * How the bytes of a delegated album's media are handed out, once the
 * caller has decided the visitor may have them.
 *
 * Two callers: Controller\GalleryController::serveMedia() for a delegated
 * album, after its registry said yes, and DelegatedRenditionService for an
 * owning module's own route (issue #1891). One delivery path for both, so
 * the guarantees below cannot differ between them.
 */
class DelegatedMediaDelivery
{
    /**
     * A presigned URL is a bearer credential for as long as it is valid,
     * hence a few minutes rather than the hour an ordinary album's
     * `<img src>` gets.
     */
    public const PRESIGN_TTL = '+5 minutes';

    public function __construct(
        private GalleryLocationService $galleryLocationService,
        private StorageBackendFactory $storageBackendFactory,
        /**
         * Where a media read from elsewhere is spooled: `storage/temp`, the
         * same for both callers (#2148). Required, so a caller that forgets
         * it fails PHPStan instead of falling back to the system directory.
         */
        private string $temporaryDirectory
    ) {
    }

    /**
     * The bytes of $size of $media, which the caller has already allowed.
     *
     * No ETag and no max-age, unlike an ordinary album: every answer,
     * redirect included, is `private, no-store`, so no shared cache or
     * service worker keeps a delegated media or the URL it points to — and
     * a media whose owner stops showing it is not served again from a
     * cache.
     */
    public function deliver(Album $album, Media $media, string $size): Response
    {
        if ($album->isMigrating()) {
            return new Response('Album en cours de migration.', 503);
        }

        // Covers both an unknown $size and a still-pending/failed media
        // (Repository\Media's derived paths are null until processing
        // marks it done) — never a 500 either way.
        $path = MediaService::pathForSize($media, $size);
        if ($path === null) {
            return new Response('Not Found', 404);
        }

        $location = $this->galleryLocationService->resolveLocationForAlbum($album);
        if ($location === null) {
            return new Response('Not Found', 404);
        }

        // DelegatedAlbumService::ensureAlbum() refuses a location serving
        // permanent public URLs, because such a URL is world-readable and
        // defeats the access control entirely. That holds only at creation:
        // a superadmin adding a public URL to the location later would turn
        // the short presign below into a permanent link. Re-asserted here,
        // where the bytes are handed out (SECURITY.md § Gallery), and asked
        // of the LOCATION, which every kind of storage has to answer.
        if ($location->servesPubliclyWithoutExpiry()) {
            return new Response('Not Found', 404);
        }

        $backend = $this->storageBackendFactory->create($location);

        // Minted for this one request, never stored or logged. Null means
        // this destination cannot hand the visitor anything, so the bytes
        // go out through here instead — the ordinary case for the local
        // disk.
        $url = $backend->directUrl($path, self::PRESIGN_TTL);
        if ($url !== null) {
            return (new Response('', 302))
                ->setHeader('Location', $url)
                ->setHeader('Cache-Control', 'private, no-store');
        }

        $localPath = $backend->localPath($path);
        $file = $localPath ?? MediaSpool::toTemporaryFile(
            $backend,
            $path,
            $this->temporaryDirectory
        );
        if ($file === null || !is_file($file)) {
            return new Response('Not Found', 404);
        }

        // Off the disk, or through a working file read in slices and deleted
        // once sent (#2148) — never the whole video in memory.
        return (new Response())
            ->setBodyFile($file, $localPath === null)
            ->setHeader('Content-Type', $media->isVideo() && $size !== 'thumb' ? 'video/mp4' : 'image/jpeg')
            ->setHeader('Content-Length', (string) (filesize($file) ?: 0))
            ->setHeader('Cache-Control', 'private, no-store');
    }
}
