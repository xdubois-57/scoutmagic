<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Gallery\Service;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Storage\Location\Config\LocalLocationConfig;
use Core\Storage\Location\StorageLocationRepository;
use Core\Storage\Location\StorageLocationType;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Modules\Gallery\Service\MediaService;
use Modules\Gallery\Service\StuckMediaRepair;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;

/**
 * The one-time repair of what the scheduler left stuck before #2148: a
 * media « en cours » with no live task is queued again if its original is
 * there, failed if not; an album « en cours de migration » with no live
 * task is failed, so it shows at its origin. A live task is left to run,
 * and a second run changes nothing.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class StuckMediaRepairTest extends TestCase
{
    private \PDO $pdo;
    private string $storagePath;
    private MediaRepository $media;
    private AlbumRepository $albums;
    private SchedulerRepository $scheduler;
    private SettingService $settings;
    private int $albumId;
    private int $locationId;
    private int $authorId;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);
        $this->storagePath = sys_get_temp_dir() . '/gallery_stuck_repair_' . uniqid();
        mkdir($this->storagePath, 0755, true);
        $this->media = new MediaRepository($this->pdo);
        $this->albums = GalleryTestHelper::albumRepository($this->pdo);
        $this->scheduler = new SchedulerRepository($this->pdo);
        $this->settings = new SettingService(new SettingRepository($this->pdo));

        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc', 'idx']);
        $this->authorId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date) VALUES ('2025-2026', '2025-09-01', '2026-08-31')"
        );
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
        $locations = new StorageLocationRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $this->locationId = $locations->create(
            StorageLocationType::Local,
            'Stockage local',
            new LocalLocationConfig('gallery'),
            null
        );
        $this->albumId = $this->newAlbum();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->storagePath);
    }

    private function newAlbum(): int
    {
        return $this->albums->create(
            Album::TYPE_LOCAL,
            'Camp',
            null,
            '2026-01-01',
            null,
            $this->scoutYearId,
            null,
            $this->locationId,
            $this->authorId
        );
    }

    private function mediaWith(bool $original, string $type = Media::TYPE_VIDEO): int
    {
        $relativePath = 'orig_' . uniqid() . '.bin';
        if ($original) {
            file_put_contents($this->storagePath . '/' . $relativePath, 'original');
        }
        $fileId = (new FileRepository($this->pdo))->create(
            $relativePath,
            'clip.mp4',
            'video/mp4',
            8,
            'identified',
            'gallery',
            null
        );

        return $this->media->create($this->albumId, $type, $fileId, 0, 'clip.mp4');
    }

    private function repair(): StuckMediaRepair
    {
        return new StuckMediaRepair(
            $this->pdo,
            $this->media,
            $this->albums,
            new UploadHandler(new FileRepository($this->pdo), $this->storagePath),
            new SchedulerService($this->scheduler),
            $this->settings,
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function queued(string $taskKey, string $payloadKey, int $id): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM scheduled_actions WHERE module_id = 'gallery' AND task_key = ? "
                . "AND status = 'pending' AND payload = ?"
        );
        $stmt->execute([$taskKey, json_encode([$payloadKey => $id])]);

        return (int) $stmt->fetchColumn();
    }

    public function testAStuckMediaWithItsOriginalIsQueuedAgainOnce(): void
    {
        $video = $this->mediaWith(true);
        $this->media->markProcessing($video);
        $photo = $this->mediaWith(true, Media::TYPE_PHOTO);

        $done = $this->repair()->runOnce();

        $this->assertSame(['requeued' => 2, 'failed' => 0, 'albums' => 0], $done);
        $this->assertSame(1, $this->queued('process_video', 'media_id', $video));
        $this->assertSame(1, $this->queued('process_photo', 'media_id', $photo));
    }

    public function testAStuckMediaWithoutItsOriginalIsFailedWithWhatToDo(): void
    {
        $video = $this->mediaWith(false);

        $done = $this->repair()->runOnce();

        $this->assertSame(['requeued' => 0, 'failed' => 1, 'albums' => 0], $done);
        $media = $this->media->findById($video);
        $this->assertSame(Media::STATUS_FAILED, $media->processingStatus);
        $this->assertSame(MediaService::ORIGINAL_MISSING_MESSAGE, $media->processingError);
        $this->assertSame(0, $this->queued('process_video', 'media_id', $video));
    }

    public function testAStuckMoveIsFailedSoTheAlbumShowsAtItsOrigin(): void
    {
        $this->albums->startMigration($this->albumId, $this->locationId + 1000);

        $done = $this->repair()->runOnce();

        $this->assertSame(['requeued' => 0, 'failed' => 0, 'albums' => 1], $done);
        $album = $this->albums->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_FAILED, $album->migrationStatus);
        $this->assertSame($this->locationId, $album->locationId);
    }

    /** What a live task — queued or running — is working on is left to it. */
    public function testWhatALiveTaskIsWorkingOnIsLeftToIt(): void
    {
        $running = $this->mediaWith(false);
        $this->media->markProcessing($running);
        $taskId = $this->scheduler->create(
            'gallery',
            'process_video',
            '2026-01-01 00:00:00',
            json_encode(['media_id' => $running]),
            null
        );
        $this->pdo->prepare("UPDATE scheduled_actions SET status = 'processing' WHERE id = ?")->execute([$taskId]);
        $waiting = $this->mediaWith(true);
        $this->scheduler->create(
            'gallery',
            'process_video',
            '2099-01-01 00:00:00',
            json_encode(['media_id' => $waiting]),
            null
        );
        $this->albums->startMigration($this->albumId, $this->locationId + 1000);
        $this->scheduler->create(
            'gallery',
            'migrate_album_storage',
            '2099-01-01 00:00:00',
            json_encode(['album_id' => $this->albumId]),
            null
        );

        $done = $this->repair()->runOnce();

        $this->assertSame(['requeued' => 0, 'failed' => 0, 'albums' => 0], $done);
        $this->assertSame(Media::STATUS_PROCESSING, $this->media->findById($running)->processingStatus);
        $this->assertSame(1, $this->queued('process_video', 'media_id', $waiting), 'no second processing queued');
        $this->assertSame(Album::MIGRATION_IN_PROGRESS, $this->albums->findById($this->albumId)->migrationStatus);
    }

    /**
     * An upload creates its media, then queues its processing. A repair that
     * read the live tasks before the media would see the media without its
     * task and queue a second processing for it.
     */
    public function testAMediaWhoseUploadQueuesItsTaskMeanwhileIsNotQueuedTwice(): void
    {
        $uploaded = $this->mediaWith(true);
        $scheduler = $this->scheduler;
        $media = new class ($this->pdo, $scheduler, $uploaded) extends MediaRepository {
            public function __construct(\PDO $pdo, private SchedulerRepository $tasks, private int $uploaded)
            {
                parent::__construct($pdo);
            }

            public function findUnfinished(): array
            {
                $found = parent::findUnfinished();
                // The upload's own scheduleAfter() lands right after this read.
                $this->tasks->create(
                    'gallery',
                    'process_video',
                    '2099-01-01 00:00:00',
                    json_encode(['media_id' => $this->uploaded]),
                    null
                );

                return $found;
            }
        };
        $repair = new StuckMediaRepair(
            $this->pdo,
            $media,
            $this->albums,
            new UploadHandler(new FileRepository($this->pdo), $this->storagePath),
            new SchedulerService($this->scheduler),
            $this->settings,
            new JournalService(new JournalRepository($this->pdo))
        );

        $done = $repair->runOnce();

        $this->assertSame(0, $done['requeued']);
        $this->assertSame(1, $this->queued('process_video', 'media_id', $uploaded), 'one processing only');
    }

    /** The journal gives the counts; a second run changes and journals nothing. */
    public function testItRunsOnceAndTheJournalGivesTheCounts(): void
    {
        $this->mediaWith(true);
        $this->mediaWith(false);

        $this->repair()->runOnce();
        $this->mediaWith(true);
        $second = $this->repair()->runOnce();

        $this->assertSame(['requeued' => 0, 'failed' => 0, 'albums' => 0], $second);
        $lines = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'gallery_stuck_media_repaired'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $lines);
        $this->assertSame('warning', $lines[0]['level']);
        $this->assertSame(
            ['requeued' => 1, 'failed' => 1, 'albums' => 0],
            json_decode((string) $lines[0]['context'], true)
        );
    }

    /**
     * Once done, a request reads the flag from the settings it already
     * loaded: the repair runs on every request, and reloading every setting
     * each time would cost every page a query for nothing. Only the read
     * taken under the lock goes back to the database.
     */
    public function testOnceDoneARequestDoesNotReloadTheSettings(): void
    {
        $this->repair()->runOnce();
        $this->settings->get(StuckMediaRepair::SETTING, 'gallery', '0');
        // Behind the cache's back: a reload would see '0' and repair again.
        $this->pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?')
            ->execute(['0', StuckMediaRepair::SETTING]);
        $this->mediaWith(true);

        $this->assertSame(['requeued' => 0, 'failed' => 0, 'albums' => 0], $this->repair()->runOnce());
    }

    /** An installation with nothing stuck journals nothing. */
    public function testNothingStuckJournalsNothing(): void
    {
        $done = $this->media->create($this->albumId, Media::TYPE_PHOTO, 1, 0, null);
        $this->media->markPhotoDone($done, 't', 'm', 'l', 1, 1);

        $this->assertSame(['requeued' => 0, 'failed' => 0, 'albums' => 0], $this->repair()->runOnce());
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'gallery_stuck_media_repaired'"
        )->fetchColumn());
    }
}
