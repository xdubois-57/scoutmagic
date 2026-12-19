<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Api;

use Core\Http\Response;

/**
 * Hands out one processed rendition of a photo of a delegated album, for an
 * owning module that serves it on a route of its own (issue #1891: the
 * public photo album of a rental asset).
 *
 * **Why a module needs this rather than `/gallery/media/{id}/{size}`.**
 * That route is `identified` and decides through the gallery's registry of
 * delegated-album checkers, which other readers of that registry share —
 * the photo picker among them. A module whose photos are public for SOME
 * owners at SOME times (a published asset) cannot open that route to
 * anonymous visitors without opening it for every delegated album, nor say
 * yes in the registry without surfacing its album in general pickers. So it
 * decides on its own route, on its own entity, and asks this for the bytes.
 *
 * **What it serves, and what it refuses.** Only a thumb, medium or large
 * rendition ({@see SIZES}), only of a PHOTO whose processing is done, and
 * only when the media belongs to the delegated album owned by exactly
 * ($ownerType, $ownerId) — never an original, never a video, never a media
 * named by a client-chosen album. Everything else is the same 404, so
 * nothing can be enumerated. The delivery is the delegated one: a short
 * presigned URL or a stream through the application, `Cache-Control:
 * private, no-store`, never a location serving permanent public URLs.
 *
 * **It performs no authorisation**, like DelegatedAlbumManager: the caller
 * has already decided that its visitor may see this owner's photos.
 */
interface DelegatedRenditionServer
{
    /** The renditions this hands out: never `original`. */
    public const SIZES = ['thumb', 'medium', 'large'];

    public function respond(string $ownerType, int $ownerId, int $mediaId, string $size): Response;
}
