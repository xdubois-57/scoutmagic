<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Task;

use Core\Exception\UserFacingMessage;
use Core\File\TemporaryDirectory;
use Core\File\FileRepository;
use Core\Scheduler\TaskContext;
use Core\Scheduler\AbandonAwareTaskHandler;
use Core\Scheduler\SchedulerRepository;
use Core\Storage\Location\FileTransfer;
use Modules\Gallery\Api\GalleryException;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\MediaRepository;
use Modules\Gallery\Service\GalleryStorageWiring;
use Modules\Gallery\Service\VideoProcessingService;

/**
 * Background video transcode (module spec) — requires ffmpeg/ffprobe
 * (Service\FfmpegAvailability, checked before scheduling by Service\
 * MediaService::upload(); if the binaries later disappear from the server
 * between upload and processing, this fails gracefully like any other
 * processing error).
 */
class ProcessVideoHandler implements AbandonAwareTaskHandler
{
    /** What the tile says when the failure has no sentence fit for the animateur. */
    public const GENERIC_FAILURE_MESSAGE = 'Le traitement de cette vidéo a échoué.';

    /**
     * @param \Closure|null $run how a command is run, with its limit in seconds:
     *                           ShellExecutor::run() unless a test passes its
     *                           own. A scheduler resolves a handler with
     *                           `new $class()`, so it is never given one.
     */
    public function __construct(private ?\Closure $run = null)
    {
    }

    /** What the tile says once the scheduler has given up on the task (#2148). */
    public const INTERRUPTED_MESSAGE = 'Le traitement de cette vidéo a été interrompu plusieurs fois.';

    /**
     * The scheduler gave up: each pass that ran this task died under it.
     * The media is failed, so its tile says so and offers « Réessayer »,
     * instead of reading « traitement en cours » for good.
     *
     * @param array<string, mixed> $payload
     */
    public function onAbandoned(array $payload, TaskContext $context): void
    {
        $mediaId = (int) ($payload['media_id'] ?? 0);
        if ($mediaId <= 0) {
            return;
        }
        $pdo = $context->connection->getPdo();
        // Another row has taken the media over — a deferral during a move,
        // a retry: it is not this row's to fail.
        if (isset((new SchedulerRepository($pdo))->liveIdsInPayload('gallery', ['process_photo', 'process_video'], 'media_id')[$mediaId])) {
            return;
        }
        $failed = (new MediaRepository($pdo))->failIfUnfinished($mediaId, self::INTERRUPTED_MESSAGE);
        if ($failed) {
            $context->journal->log(
                'gallery',
                'video_processing_failed',
                'error',
                'Traitement d\'une vidéo abandonné : il a été interrompu plusieurs fois.',
                ['media_id' => $mediaId, 'error' => 'abandoned']
            );
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $mediaId = (int) ($payload['media_id'] ?? 0);
        if ($mediaId <= 0) {
            return;
        }

        $pdo = $context->connection->getPdo();
        $mediaRepository = new MediaRepository($pdo);
        $fileRepository = new FileRepository($pdo);
        $albumRepository = new AlbumRepository($pdo, $context->encryption);

        $media = $mediaRepository->findById($mediaId);
        if ($media === null || $media->processingStatus === 'done') {
            return;
        }

        $album = $albumRepository->findById($media->albumId);
        // Never write renditions into a location a migration is in the middle
        // of moving away from — see Task\MediaProcessingGate.
        if ($album !== null && $album->isMigrating()) {
            if ((new MediaProcessingGate())->deferWhileMigrating(
                'process_video',
                $mediaId,
                $album->id,
                $payload,
                $context
            )) {
                return;
            }
            $mediaRepository->markFailed($mediaId);
            $context->journal->log(
                'gallery',
                'video_processing_failed',
                'error',
                'Échec du traitement d\'une vidéo',
                ['media_id' => $mediaId, 'album_id' => $media->albumId, 'error' => 'Migration de stockage toujours en '
                    . 'cours.']
            );
            return;
        }

        $mediaRepository->markProcessing($mediaId);

        // Created INSIDE the try below, so that a directory that cannot be
        // made (storage/temp unwritable) fails the media and journals it like
        // any other failure, instead of leaving it « processing » for good.
        $tempDir = null;

        // What an interrupted worker left in `storage/temp` (no longer reaped
        // by the system): hours old, far beyond the longest transcoding.
        TemporaryDirectory::sweepOlderThan($context->storagePath . '/temp', 'gallery_video_', 6 * 3600);

        try {
            // Under `storage/temp`, mode 0700 (issue #1581): the working
            // copies are the member's video and its renditions, which a
            // shared /tmp — default mode 0755 — handed to the other accounts
            // of the host.
            $tempDir = TemporaryDirectory::createIn($context->storagePath . '/temp', 'gallery_video_' . $mediaId . '_');
            $sourceTempPath = $tempDir . '/source';

            $file = $fileRepository->findById($media->fileId);
            if ($file === null) {
                throw new GalleryException('Fichier original introuvable.');
            }

            $sourcePath = $context->storagePath . '/' . $file->relativePath;
            if (!is_file($sourcePath)) {
                throw new GalleryException('Fichier original illisible.');
            }
            copy($sourcePath, $sourceTempPath);

            $maxDuration = (int) $context->settings->get('gallery_max_video_duration_sec', 'gallery', 1800);
            // Every ffprobe/ffmpeg step is bounded, and the input's format is
            // imposed from the type the upload detected (issue #1584).
            $video = new VideoProcessingService($file->mimeType, $maxDuration, $this->run);
            $probe = $video->probe($sourceTempPath);

            if ($probe['durationSeconds'] > $maxDuration) {
                throw new GalleryException('Cette vidéo dépasse la durée maximale autorisée.');
            }

            $posterTempPath = $tempDir . '/poster.jpg';
            $video->extractPoster($sourceTempPath, $posterTempPath);

            $mediumTempPath = $tempDir . '/med.mp4';
            $video->transcode($sourceTempPath, $mediumTempPath, 720);

            $largeTempPath = null;
            if ($probe['height'] > 720) {
                $largeTempPath = $tempDir . '/lg.mp4';
                $video->transcode($sourceTempPath, $largeTempPath, 1080);
            }

            if ($album === null) {
                throw new GalleryException('Album introuvable pour ce média.');
            }
            // Resolved through the service so an album that has no
            // location yet is put on the default rather than failed
            // outright.
            $storageWiring = GalleryStorageWiring::forTask($context, $albumRepository);
            $location = $storageWiring->galleryLocations->resolveLocationForAlbum($album);
            if ($location === null) {
                throw new GalleryException('Emplacement de stockage introuvable pour cet album.');
            }
            $storage = $storageWiring->backends->create($location);
            $thumbKey = "{$media->albumId}/thumb_{$mediaId}.jpg";
            $mediumKey = "{$media->albumId}/med_{$mediaId}.mp4";
            // Through FileTransfer, never as a string (#2148): a 1080p
            // rendition held whole was a fatal on a 128 MB memory_limit,
            // and the fatal took the rest of the scheduler pass with it.
            FileTransfer::upload($storage, $thumbKey, $posterTempPath, 'image/jpeg');
            FileTransfer::upload($storage, $mediumKey, $mediumTempPath, 'video/mp4');

            $largeKey = null;
            if ($largeTempPath !== null) {
                $largeKey = "{$media->albumId}/lg_{$mediaId}.mp4";
                FileTransfer::upload($storage, $largeKey, $largeTempPath, 'video/mp4');
            }

            $keepOriginal = (bool) $context->settings->get('gallery_keep_original_video', 'gallery', false);
            $originalKey = null;
            if ($keepOriginal) {
                $originalKey = "{$media->albumId}/orig_{$mediaId}." . pathinfo($file->relativePath, PATHINFO_EXTENSION);
                FileTransfer::upload($storage, $originalKey, $sourceTempPath, $file->mimeType);
            }

            $mediaRepository->markVideoDone(
                $mediaId,
                $thumbKey,
                $mediumKey,
                $largeKey,
                $originalKey,
                $probe[
                    'width'
                ],
                $probe['height'],
                $probe['durationSeconds']
            );

            // Module spec: drop the staging original's bytes once processed,
            // unless the admin opted to keep a served copy (above). The
            // files-table row itself lives until the media is deleted
            // (Service\StoredFileCleaner).
            @unlink($sourcePath);
        } catch (\Throwable $e) {
            // The tile shows this text, so it is gated here, at the write
            // site: only a UserFacingException's sentence survives. A video
            // that outran its time limit says so (issue #1584).
            $mediaRepository->markFailed($mediaId, UserFacingMessage::from($e, self::GENERIC_FAILURE_MESSAGE));
            $context->journal->log(
                'gallery',
                'video_processing_failed',
                'error',
                'Échec du traitement d\'une vidéo',
                ['media_id' => $mediaId, 'album_id' => $media->albumId, 'error' => $e->getMessage()]
            );
        } finally {
            if ($tempDir !== null) {
                $this->removeDirectory($tempDir);
            }
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($dir);
    }
}
