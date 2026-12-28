<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Service;

use Core\Config\SettingService;
use Core\Exception\UserFacingMessage;
use Core\File\UploadException;
use Core\File\UploadHandler;
use Core\Scheduler\SchedulerService;
use Core\Security\Role;
use Modules\Gallery\Api\GalleryException;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\StorageCapability;

class MediaService
{
    /** @var string[] */
    private const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];
    /** @var string[] */
    private const VIDEO_MIMES = ['video/mp4', 'video/quicktime', 'video/webm'];

    /**
     * $storedFileCleaner is what lets delete() actually reclaim an original
     * upload's bytes; it is trailing and nullable so a caller that doesn't
     * wire it degrades to the old "leave the original behind" behaviour
     * instead of failing to construct.
     */
    public function __construct(
        private MediaRepository $mediaRepository,
        private AlbumRepository $albumRepository,
        private UploadHandler $uploadHandler,
        private SchedulerService $schedulerService,
        private SettingService $settingService,
        private GalleryAccessService $accessService,
        private StorageBackendFactory $storageBackendFactory,
        private GalleryLocationService $galleryLocationService,
        private FfmpegAvailability $ffmpegAvailability,
        private ?StoredFileCleaner $storedFileCleaner = null
    ) {
    }

    /**
     * @param array<string, mixed> $uploadedFile $_FILES entry
     * @throws GalleryException on an invalid file, a disabled type,
     *                           over-quota, a migration in flight, or a
     *                           permission failure
     */
    public function upload(Album $album, array $uploadedFile, Role $role, string $email, ?int $accountId): Media
    {
        $this->assertCanUpload($album, $role, $email);

        return $this->store($album, $uploadedFile, $accountId);
    }

    /**
     * The authorisation/state gate upload() applies, callable on its own so
     * the chunked-upload path (Controller\GalleryChiefController) can refuse
     * an unauthorised caller on EVERY chunk — not only once the last chunk
     * asks for the media to be created — keeping temp-disk consumption
     * gated exactly like the upload itself (audit M2).
     *
     * @throws GalleryException when this caller may not upload to this album
     */
    public function assertCanUpload(Album $album, Role $role, string $email): void
    {
        if ($album->isDelegated()) {
            // Ordinary, access-checked uploads never touch a delegated
            // album — only addWithoutAuthorisationCheck() below does,
            // called exclusively by Service\DelegatedAlbumService.
            throw new GalleryException('Album introuvable.');
        }
        if (!$album->isLocal()) {
            throw new GalleryException('Cet album n\'accepte pas de médias (album externe).');
        }
        if (!$this->accessService->canManageAlbum($role, $album->sectionId, $email)) {
            throw new GalleryException('Vous ne gérez pas cette section.');
        }
        // A media uploaded mid-migration is processed against the album's
        // CURRENT (source) location, which Task\MigrateAlbumStorageHandler
        // has already walked past — completeMigration() then flips the album
        // onto the target and deletes the source prefix, taking the new
        // media's renditions with it. Refuse the upload instead.
        $this->assertNotMigrating($album);
    }

    /**
     * Adds a media to an already-resolved, already-authorised album — no
     * canManageAlbum() call, no isLocal() gate: only ever called by
     * Service\DelegatedAlbumService (Api\DelegatedAlbumManager's
     * implementation), which has already confirmed the album is its own
     * delegated one and that the caller may write to it — gallery's own
     * section-based authorisation simply does not apply to a delegated
     * album (Api\DelegatedAlbumManager's docblock). The quota, MIME/size
     * limits and processing scheduling below are resource management, not
     * authorisation, and stay identical either way.
     *
     * @param array<string, mixed> $uploadedFile $_FILES entry
     * @throws GalleryException on an invalid file, a disabled type, or over-quota
     */
    public function addWithoutAuthorisationCheck(Album $album, array $uploadedFile, ?int $accountId): Media
    {
        return $this->store($album, $uploadedFile, $accountId);
    }

    /**
     * @param array<string, mixed> $uploadedFile $_FILES entry
     * @throws GalleryException on an invalid file, a disabled type, or over-quota
     */
    private function store(Album $album, array $uploadedFile, ?int $accountId): Media
    {
        $maxMedia = (int) $this->settingService->get('gallery_max_media_per_album', 'gallery', 200);
        if ($maxMedia < 1) {
            throw new GalleryException('La limite de médias par album est mal configurée — prévenez un '
                . 'administrateur.');
        }
        if ($this->mediaRepository->countByAlbumId($album->id) >= $maxMedia) {
            throw new GalleryException("Cet album a atteint la limite de {$maxMedia} médias.");
        }

        $tmpName = (string) ($uploadedFile['tmp_name'] ?? '');
        $mimeType = $tmpName !== '' && is_file($tmpName)
            ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmpName)
            : '';
        $isVideo = in_array($mimeType, self::VIDEO_MIMES, true);
        $isPhoto = in_array($mimeType, self::PHOTO_MIMES, true);

        if (!$isPhoto && !$isVideo) {
            throw new GalleryException('Type de fichier non autorisé.');
        }
        if ($isVideo && !$this->videoUploadAllowed()) {
            throw new GalleryException('L\'envoi de vidéos est désactivé.');
        }
        if ($isVideo) {
            $this->assertTheAlbumCanServeAVideo($album);
        }

        $maxBytes = $isVideo
            ? (int) $this->settingService->get('gallery_max_video_upload_mb', 'gallery', 2048) * 1024 * 1024
            : (int) $this->settingService->get('gallery_max_photo_upload_mb', 'gallery', 30) * 1024 * 1024;
        $allowedMimes = $isVideo ? self::VIDEO_MIMES : self::PHOTO_MIMES;

        try {
            // A delegated album's original is scoped by the same
            // owner_type/owner_id as the album itself (null/null for an
            // ordinary album, unchanged) — so /files/{id} is governed by
            // the exact same ownership check as /gallery/media/{id}/{size},
            // instead of stopping at the flat 'identified' floor below.
            $fileId = $this->uploadHandler->handle(
                $uploadedFile,
                "gallery/{$album->id}/orig",
                $allowedMimes,
                $maxBytes,
                'identified',
                'gallery',
                $accountId,
                $album->ownerType,
                $album->ownerId
            );
        } catch (UploadException $e) {
            // Core\File\UploadException is a Core\Exception\UserFacingException
            // — « Le fichier dépasse la taille maximale de 30 Mo. » is
            // precisely what the chief needs and would be a shame to
            // replace with a generic sentence. Routing it through the helper
            // makes that a checked claim instead of an assumption: the day
            // UploadException stops being marked, this fallback is what
            // reaches the page.
            throw new GalleryException(
                UserFacingMessage::from(
                    $e,
                    'Ce fichier n\'a pas pu être envoyé — vérifiez son format et sa taille, puis réessayez.'
                ),
                0,
                $e
            );
        }

        $sortOrder = $this->mediaRepository->nextSortOrder($album->id);
        // Bounded to the column, like `files.original_name` (issue #1937).
        $originalFilename = isset($uploadedFile['name'])
            ? UploadHandler::boundedOriginalName((string) $uploadedFile['name'])
            : null;
        $mediaId = $this->mediaRepository->create(
            $album->id,
            $isVideo ? Media::TYPE_VIDEO : Media::TYPE_PHOTO,
            $fileId,
            $sortOrder,
            $originalFilename
        );

        // First upload becomes the album cover automatically (module spec:
        // "cover selection") — the chief can still change it later. A
        // delegated album is never rendered through gallery's own views
        // (excluded from every listing), so this is harmless bookkeeping
        // for that case, not a UI feature it actually gets.
        if ($album->coverMediaId === null) {
            $this->albumRepository->setCoverMediaId($album->id, $mediaId);
        }

        $taskKey = $isVideo ? 'process_video' : 'process_photo';
        $this->schedulerService->scheduleAfter('gallery', $taskKey, 0, ['media_id' => $mediaId]);

        $created = $this->mediaRepository->findById($mediaId);
        \assert($created !== null);

        return $created;
    }

    /**
     * @throws GalleryException when the current chief doesn't manage this
     *                           album, or a migration is in flight
     */
    public function delete(Media $media, Album $album, Role $role, string $email): void
    {
        if ($album->isDelegated()) {
            throw new GalleryException('Album introuvable.');
        }
        if (!$this->accessService->canManageAlbum($role, $album->sectionId, $email)) {
            throw new GalleryException('Vous ne gérez pas cette section.');
        }
        // Task\MigrateAlbumStorageHandler is copying these very files; a
        // deletion underneath it aborts the migration for no good reason.
        $this->assertNotMigrating($album);

        $this->remove($media, $album);
    }

    /** Shown instead of « Réessayer » when there is nothing left to process again (#2148). */
    public const ORIGINAL_MISSING_MESSAGE =
        'Le fichier d\'origine n\'est plus disponible : supprimez ce média et renvoyez-le.';

    /** What the tile says once « Réessayer » was used Media::MAX_RETRIES times (#2148). */
    public const RETRIES_EXHAUSTED_MESSAGE =
        'Ce média a déjà été relancé plusieurs fois sans succès : supprimez-le et renvoyez-le.';

    /**
     * Whether a failed media can be processed again: its original is still
     * on the server. A processed media's original is removed (#2148).
     */
    public function originalAvailable(Media $media): bool
    {
        return $this->uploadHandler->storedFileExists($media->fileId);
    }

    /**
     * « Réessayer » on a failed media (#2148): queued again from the
     * original still on the server, without sending the file again.
     *
     * Pressed twice, it queues one processing: only the first press finds
     * the media failed (`MediaRepository::requeueFailed()`), the second
     * one finds it waiting and does nothing.
     *
     * @return bool whether a processing was queued — false when the media
     *              was no longer failed, so the caller journals nothing
     * @throws GalleryException when the current chief does not manage the
     *                          album, it is being moved, or the original is gone
     */
    public function retry(Media $media, Album $album, Role $role, string $email): bool
    {
        if ($album->isDelegated()) {
            throw new GalleryException('Album introuvable.');
        }
        if (!$this->accessService->canManageAlbum($role, $album->sectionId, $email)) {
            throw new GalleryException('Vous ne gérez pas cette section.');
        }
        $this->assertNotMigrating($album);
        if ($media->processingStatus !== Media::STATUS_FAILED) {
            return false;
        }
        if (!$this->originalAvailable($media)) {
            throw new GalleryException(self::ORIGINAL_MISSING_MESSAGE);
        }
        if (!$media->hasRetriesLeft()) {
            throw new GalleryException(self::RETRIES_EXHAUSTED_MESSAGE);
        }
        if (!$this->mediaRepository->requeueFailed($media->id)) {
            return false;
        }
        $taskKey = $media->mediaType === Media::TYPE_VIDEO ? 'process_video' : 'process_photo';
        try {
            $this->schedulerService->scheduleAfter('gallery', $taskKey, 0, ['media_id' => $media->id]);
        } catch (\Throwable $e) {
            // Waiting with no task to run it would never move again: the
            // media goes back to failed, with its reason, and the retry it
            // never had is given back, so « Réessayer » stays offered.
            $this->mediaRepository->undoRequeue($media->id, $media->processingError);
            throw $e;
        }

        return true;
    }

    /**
     * Removes a media from an already-resolved, already-authorised
     * delegated album — same "no gallery authorisation" contract as
     * addWithoutAuthorisationCheck() above. Only ever called by
     * Service\DelegatedAlbumService.
     */
    public function deleteWithoutAuthorisationCheck(Media $media, Album $album): void
    {
        $this->remove($media, $album);
    }

    private function remove(Media $media, Album $album): void
    {
        if ($album->isLocal()) {
            $location = $this->galleryLocationService->resolveLocationForAlbum($album);
            if ($location !== null) {
                $backend = $this->storageBackendFactory->create($location);
                foreach ([$media->thumbPath, $media->mediumPath, $media->largePath, $media->originalPath] as $path) {
                    if ($path !== null) {
                        $backend->delete($path);
                    }
                }
            }
            $this->removeFromMigrationTarget($media, $album);
        }

        if ($album->coverMediaId === $media->id) {
            $this->albumRepository->setCoverMediaId($album->id, null);
        }

        // gallery_media first: files(id) is referenced by
        // gallery_media.file_id with no ON DELETE clause, so the child row
        // has to be gone before the parent can be.
        $this->mediaRepository->delete($media->id);
        $this->storedFileCleaner?->delete($media->fileId);
    }

    /**
     * @param int[] $orderedMediaIds
     * @throws GalleryException when the list doesn't match the album's
     *                           media exactly, a migration is in flight, or
     *                           on a permission failure
     */
    public function reorder(Album $album, array $orderedMediaIds, Role $role, string $email): void
    {
        if ($album->isDelegated()) {
            throw new GalleryException('Album introuvable.');
        }
        if (!$this->accessService->canManageAlbum($role, $album->sectionId, $email)) {
            throw new GalleryException('Vous ne gérez pas cette section.');
        }
        $this->assertNotMigrating($album);

        $existingIds = array_map(fn(Media $m) => $m->id, $this->mediaRepository->findByAlbumId($album->id));
        // array_unique BEFORE intersecting: array_intersect keeps duplicates
        // from its first argument, so a payload of [7, 7, 7] against an album
        // of three media used to pass the count check below and then rewrite
        // media #7's rank three times, leaving the other two untouched.
        $submittedIds = array_values(array_unique($orderedMediaIds));
        $validIds = array_values(array_intersect($submittedIds, $existingIds));
        if (count($validIds) !== count($existingIds)) {
            throw new GalleryException('Liste de médias invalide.');
        }

        $this->mediaRepository->reorder($album->id, $validIds);
    }

    /**
     * Public URL for a given rendition — routed through this app's own
     * access-controlled endpoint for local storage, or straight to the
     * object storage (public prefix or a pre-signed URL) for S3, so a
     * configured CDN/public bucket isn't needlessly proxied through PHP.
     *
     * Never called for a delegated album: its media are addressed only
     * through Controller\GalleryController::serveMedia(), which consults
     * Service\DelegatedAlbumAccessRegistry before revealing anything — an
     * S3 URL minted here would bypass that check entirely, handing out
     * either a public-bucket link or an hour-long presigned one with no
     * ownership check at all. Every caller (Service\
     * GalleryMemberQueryService, Controller\GalleryController/
     * GalleryChiefController) only ever reaches an album via
     * AlbumRepository::findAll()/findVisible() or a controller's own
     * isDelegated() guard, both of which already exclude delegated
     * albums — this null return is the defense-in-depth backstop for that
     * invariant, not the primary enforcement.
     */
    public function resolveUrl(Media $media, Album $album, string $size): ?string
    {
        if ($album->isDelegated()) {
            return null;
        }

        $path = self::pathForSize($media, $size);
        if ($path === null) {
            return null;
        }

        $location = $this->galleryLocationService->resolveLocationForAlbum($album);
        if ($location === null) {
            return null;
        }

        // stableDirectUrl(), not directUrl(): a page's thumbnails must keep
        // the same URL across renders or the browser can never cache them.
        // Null means this destination cannot serve a visitor itself — the
        // local disk, and every destination without signed URLs — so the
        // gallery's own access-controlled route does the serving. That
        // fallback is the whole reason the backend answers null instead of
        // each new kind of storage inventing a serving path of its own.
        return $this->storageBackendFactory->create($location)->stableDirectUrl($path)
            ?? '/gallery/media/' . $media->id . '/' . $size;
    }

    /**
     * The storage key backing one named rendition, or null when that
     * rendition doesn't exist (not processed yet, or a video original the
     * admin chose not to keep). Static and shared so resolveUrl() and
     * Controller\GalleryController::serveMedia() can never drift apart on
     * which sizes exist.
     */
    public static function pathForSize(Media $media, string $size): ?string
    {
        return match ($size) {
            'thumb' => $media->thumbPath,
            'medium' => $media->mediumPath,
            'large' => $media->largePath,
            'original' => $media->originalPath,
            default => null,
        };
    }

    /**
     * Video uploads are only actually possible when both the setting is
     * on AND ffmpeg/ffprobe are present on the server (module spec:
     * "gallery_allow_video is effectively forced to false regardless of
     * DB setting" when FFmpeg is missing).
     */
    public function videoUploadAllowed(): bool
    {
        return (bool) $this->settingService->get(
            'gallery_allow_video',
            'gallery',
            true
        ) && $this->ffmpegAvailability->check();
    }

    /**
     * **A refusal, not a warning, and it is the capability that decides.**
     *
     * A player moves inside a film with `Range:` requests. A storage that
     * cannot answer one — Google Drive today — lets a visitor START a
     * video and never seek in it: the timeline is dead, and on a phone
     * that usually means the film simply does not play. That is not a
     * slower album, it is a feature that does not work, so the upload is
     * refused at the door rather than accepted into a state nobody can
     * use (D3: the consequence is what the screen says, never the
     * capability's name).
     *
     * **Keyed on `RangeRead`, never on the type.** Writing « if Google
     * Drive » here would be the table-that-lies `StorageLocationType`
     * warns about: the day Drive gains ranged reads, or a fifth type
     * arrives without them, this sentence would be wrong in one direction
     * or the other and nothing would say so. Asking the capability makes
     * the refusal follow the backends.
     *
     * A location that cannot be resolved at all is NOT refused here: that
     * is the album's own problem and it already has its own failure, and
     * turning « I cannot tell » into « no » would block uploads on a
     * transient lookup.
     *
     * @throws GalleryException when the album's storage cannot serve a range
     */
    private function assertTheAlbumCanServeAVideo(Album $album): void
    {
        $location = $this->galleryLocationService->resolveLocationForAlbum($album);
        if ($location === null || $location->supports(StorageCapability::RangeRead)) {
            return;
        }

        throw new GalleryException(sprintf(
            'L\'emplacement « %s » ne sait pas %s : une vidéo qui y serait déposée ne pourrait pas '
            . 'être parcourue, et resterait illisible pour les visiteurs. Déplacez cet album vers un '
            . 'autre emplacement, ou n\'y déposez que des photos.',
            $location->label,
            StorageCapability::RangeRead->frenchDescription()
        ));
    }

    /**
     * A move copies the album over several passes (#2148), so a media
     * deleted between two of them — which a delegated album's owner can
     * still do — may already have its files at the target. Its row goes,
     * so no pass will ever name those files again: they are removed here,
     * best effort, since the deletion at the origin is what was asked.
     */
    private function removeFromMigrationTarget(Media $media, Album $album): void
    {
        $target = $this->galleryLocationService->migrationTargetFor($album);
        if ($target === null) {
            return;
        }
        try {
            $backend = $this->storageBackendFactory->create($target);
            foreach ([$media->thumbPath, $media->mediumPath, $media->largePath, $media->originalPath] as $path) {
                if ($path !== null) {
                    $backend->delete($path);
                }
            }
        } catch (\Throwable $e) {
            error_log('Gallery: a deleted media could not be removed from the move target: ' . $e::class);
        }
    }

    /**
     * @throws GalleryException when a storage migration is in flight for $album
     */
    private function assertNotMigrating(Album $album): void
    {
        if ($album->isMigrating()) {
            throw new GalleryException('Une migration de stockage est en cours pour cet album — réessayez une fois '
                . 'celle-ci terminée.');
        }
    }
}
