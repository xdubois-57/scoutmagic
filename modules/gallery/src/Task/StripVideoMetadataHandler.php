<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Task;

use Core\Config\SettingService;
use Core\File\TemporaryDirectory;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Storage\Location\Backend\ResumableUploadBackend;
use Core\Storage\Location\Backend\StorageBackendInterface;
use Modules\Gallery\Api\GalleryException;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Modules\Gallery\Service\FfmpegAvailability;
use Modules\Gallery\Service\GalleryStorageWiring;
use Modules\Gallery\Service\VideoProcessingService;

/**
 * Takes the metadata out of the video renditions converted before the
 * transcoding did it (issue #1937): a phone's video carries where it was
 * filmed, and ffmpeg copied it into what families play. The streams are
 * copied, never re-encoded. A kept original is left as it is, by the
 * maintainer's decision (SECURITY.md §6).
 *
 * One pass in an installation's life, a few videos per run. It is over only
 * when every video has been dealt with: nothing moves while the cron has no
 * ffmpeg, and a video that fails is kept aside and tried again each day, up
 * to {@see self::MAX_ATTEMPTS} times. A rendition that cannot be read is such
 * a failure: a network mount that is away looks exactly like a missing file.
 */
final class StripVideoMetadataHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'strip_video_metadata';
    public const REFERENCE = 'video-metadata';
    public const DONE_FLAG = 'gallery_video_metadata_stripped';
    public const CURSOR = 'gallery_video_metadata_cursor';
    public const FAILED = 'gallery_video_metadata_failed';
    public const BATCH_SIZE = 3;
    public const RETRY_SECONDS = 86400;
    public const MAX_ATTEMPTS = 30;

    /**
     * @param \Closure|null $run how a command is run, with its limit in seconds; a test passes its own
     */
    public function __construct(private ?\Closure $run = null)
    {
    }

    public static function bootstrap(SchedulerService $scheduler, SettingService $settings): void
    {
        if ($settings->get(self::DONE_FLAG, 'gallery') === '1') {
            return;
        }
        $internal = [
            self::DONE_FLAG => ['boolean', 'Métadonnées retirées des vidéos'],
            self::CURSOR => ['number', 'Avancement du retrait des métadonnées des vidéos'],
            self::FAILED => ['text', 'Vidéos dont les métadonnées restent à retirer'],
        ];
        foreach ($internal as $key => [$type, $label]) {
            $default = $type === 'text' ? '' : '0';
            $description = 'Indicateur interne.';
            $settings->register($key, $default, $type, $label, $description, 'gallery', null, null, false, 999);
        }
        $scheduler->seed('gallery', self::TASK_KEY, self::REFERENCE, new \DateTimeImmutable());
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        $scheduler = SchedulerService::forPdo($pdo);
        if (!(new FfmpegAvailability($context->settings))->check()) {
            $scheduler->rearmAfter('gallery', self::TASK_KEY, self::REFERENCE, self::RETRY_SECONDS);

            return;
        }

        $media = new MediaRepository($pdo);
        $cursor = (int) $context->settings->get(self::CURSOR, 'gallery', 0);
        // Media id => failed attempts, stored as « id:attempts ».
        $failed = [];
        foreach (array_filter(explode(',', (string) $context->settings->get(self::FAILED, 'gallery', ''))) as $entry) {
            [$id, $attempts] = explode(':', $entry) + [1 => '1'];
            $failed[(int) $id] = (int) $attempts;
        }
        $videos = $media->findConvertedVideosAfter($cursor, self::BATCH_SIZE);
        // The walk first; then the videos kept aside, a batch at a time.
        $retrying = $videos === [];
        $attempted = [];
        if ($retrying) {
            $attempted = array_slice($failed, 0, self::BATCH_SIZE, true);
            $videos = array_filter(array_map($media->findById(...), array_keys($attempted)));
            $failed = array_slice($failed, self::BATCH_SIZE, null, true);
        }
        if ($videos === [] && $failed === []) {
            $context->settings->setInternal(self::DONE_FLAG, '1', 'gallery');

            return;
        }

        $albums = new AlbumRepository($pdo, $context->encryption);
        $wiring = GalleryStorageWiring::forTask($context, $albums);
        $tempDir = TemporaryDirectory::createIn($context->storagePath . '/temp', 'gallery_video_strip_');
        $wait = 60;
        $stripped = 0;

        try {
            foreach ($videos as $video) {
                $album = $albums->findById($video->albumId);
                // A location being moved away from is never written to: the
                // video is taken again later.
                if ($album !== null && $album->isMigrating()) {
                    $wait = 3600;
                    if ($retrying) {
                        $failed[$video->id] = $attempted[$video->id];
                        continue;
                    }
                    break;
                }
                try {
                    $location = $album === null ? null : $wiring->galleryLocations->resolveLocationForAlbum($album);
                    if ($location === null) {
                        throw new GalleryException('Emplacement de stockage introuvable pour cet album.');
                    }
                    $this->strip($video, $media, $wiring->backends->create($location), $tempDir);
                    $stripped++;
                } catch (\Throwable $e) {
                    $attempts = ($attempted[$video->id] ?? 0) + 1;
                    $givenUp = $attempts >= self::MAX_ATTEMPTS;
                    if (!$givenUp) {
                        $failed[$video->id] = $attempts;
                    }
                    $context->journal->log(
                        'gallery',
                        'video_metadata_strip_failed',
                        'error',
                        $givenUp
                            ? 'Abandon : supprimez cette vidéo et envoyez-la à nouveau pour retirer ses métadonnées'
                            : 'Les métadonnées d\'une vidéo n\'ont pas pu être retirées',
                        ['media_id' => $video->id, 'attempts' => $attempts, 'error' => $e->getMessage()]
                    );
                }
                // The video is put aside BEFORE the walk moves past it: a run
                // stopped here would otherwise never come back to it.
                if (!$retrying) {
                    $this->keepAside($context, $failed);
                    $context->settings->setInternal(self::CURSOR, (string) $video->id, 'gallery');
                }
            }
        } finally {
            array_map('unlink', glob($tempDir . '/*') ?: []);
            rmdir($tempDir);
        }

        $this->keepAside($context, $failed);
        if ($retrying && $failed === []) {
            $context->settings->setInternal(self::DONE_FLAG, '1', 'gallery');

            return;
        }
        // A retry that stripped nothing waits a day rather than spin.
        if ($retrying && $stripped === 0) {
            $wait = self::RETRY_SECONDS;
        }
        $scheduler->rearmAfter('gallery', self::TASK_KEY, self::REFERENCE, $wait);
    }

    /**
     * @param array<int, int> $failed media id => failed attempts
     */
    private function keepAside(TaskContext $context, array $failed): void
    {
        $entries = array_map(
            static fn(int $id, int $attempts): string => $id . ':' . $attempts,
            array_keys($failed),
            $failed
        );
        $context->settings->setInternal(self::FAILED, implode(',', $entries), 'gallery');
    }

    private function strip(Media $video, MediaRepository $media, StorageBackendInterface $storage, string $dir): void
    {
        $processor = new VideoProcessingService('video/mp4', 0, $this->run);
        foreach (array_filter([$video->mediumPath, $video->largePath]) as $key) {
            $source = $storage->localPath($key);
            if ($source === null) {
                $source = $dir . '/in.mp4';
                file_put_contents($source, $storage->get($key));
            }
            $clean = $dir . '/out.mp4';
            $processor->stripMetadata($source, $clean);
            $this->replace($storage, $key, (string) file_get_contents($clean));
            // Deleted while ffmpeg ran: what was just written goes with it.
            if ($media->findById($video->id) === null) {
                $storage->delete($key);
            }
        }
    }

    /**
     * A file on this disk is written aside and renamed over: a write cut short
     * would otherwise leave families a broken video. An object storage already
     * replaces an object whole.
     */
    private function replace(StorageBackendInterface $storage, string $key, string $contents): void
    {
        if (!$storage instanceof ResumableUploadBackend || $storage->localPath($key) === null) {
            $storage->put($key, $contents, 'video/mp4');

            return;
        }
        $storage->discardPartial($key);
        $storage->beginPartial($key, strlen($contents));
        $storage->appendToPartial($key, $contents);
        $storage->promotePartial($key, 'video/mp4');
    }
}
