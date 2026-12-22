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
use Core\Storage\Location\Backend\StorageBackendInterface;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Modules\Gallery\Service\GalleryStorageWiring;
use Modules\Gallery\Service\VideoProcessingService;

/**
 * Takes the metadata out of the video renditions converted before the
 * transcoding did it (issue #1937): a phone's video carries where it was
 * filmed, and ffmpeg copied it into what families play. The streams are
 * copied, never re-encoded. A kept original is left as it is, by the
 * maintainer's decision (SECURITY.md §6).
 *
 * One pass in an installation's life, a few videos per run.
 */
final class StripVideoMetadataHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'strip_video_metadata';
    public const REFERENCE = 'video-metadata';
    public const DONE_FLAG = 'gallery_video_metadata_stripped';
    public const CURSOR = 'gallery_video_metadata_cursor';
    public const BATCH_SIZE = 3;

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
        ];
        foreach ($internal as $key => [$type, $label]) {
            $settings->register($key, '0', $type, $label, 'Indicateur interne.', 'gallery', null, null, false, 999);
        }
        $scheduler->seed('gallery', self::TASK_KEY, self::REFERENCE, new \DateTimeImmutable());
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        $media = new MediaRepository($pdo);
        $cursor = (int) $context->settings->get(self::CURSOR, 'gallery', 0);
        $videos = $media->findConvertedVideosAfter($cursor, self::BATCH_SIZE);

        if ($videos === []) {
            $context->settings->setInternal(self::DONE_FLAG, '1', 'gallery');

            return;
        }

        $albums = new AlbumRepository($pdo, $context->encryption);
        $wiring = GalleryStorageWiring::forTask($context, $albums);
        $tempDir = TemporaryDirectory::createIn($context->storagePath . '/temp', 'gallery_video_strip_');
        $wait = 60;

        try {
            foreach ($videos as $video) {
                $album = $albums->findById($video->albumId);
                // A location being moved away from is never written to: the
                // cursor stays, and this video is taken again later.
                if ($album !== null && $album->isMigrating()) {
                    $wait = 3600;
                    break;
                }
                try {
                    $location = $album === null ? null : $wiring->galleryLocations->resolveLocationForAlbum($album);
                    if ($location !== null) {
                        $this->strip($video, $wiring->backends->create($location), $tempDir);
                    }
                } catch (\Throwable $e) {
                    $context->journal->log(
                        'gallery',
                        'video_metadata_strip_failed',
                        'error',
                        'Les métadonnées d\'une vidéo n\'ont pas pu être retirées',
                        ['media_id' => $video->id, 'error' => $e->getMessage()]
                    );
                }
                $context->settings->setInternal(self::CURSOR, (string) $video->id, 'gallery');
            }
        } finally {
            array_map('unlink', glob($tempDir . '/*') ?: []);
            rmdir($tempDir);
        }

        SchedulerService::forPdo($pdo)->rearmAfter('gallery', self::TASK_KEY, self::REFERENCE, $wait);
    }

    private function strip(Media $video, StorageBackendInterface $storage, string $dir): void
    {
        $processor = new VideoProcessingService('video/mp4', 0, $this->run);
        foreach (array_filter([$video->mediumPath, $video->largePath]) as $key) {
            $source = $dir . '/in.mp4';
            $clean = $dir . '/out.mp4';
            file_put_contents($source, $storage->get($key));
            $processor->stripMetadata($source, $clean);
            $storage->put($key, (string) file_get_contents($clean), 'video/mp4');
        }
    }
}
