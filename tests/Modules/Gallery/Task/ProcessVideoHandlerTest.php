<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Core\Storage\Location\StorageLocation;
use Core\Storage\Location\StorageLocationRepository;
use Core\System\ShellExecutor;
use Modules\Gallery\Service\VideoProcessingService;
use Modules\Gallery\Task\ProcessVideoHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;
use Core\Storage\Location\StorageLocationType;
use Core\Storage\Location\Config\LocalLocationConfig;

/**
 * @group database
 *
 * FFmpeg isn't installed in this environment (Service\FfmpegAvailability
 * correctly reports it as unavailable — see FfmpegAvailabilityTest), so
 * only the graceful-failure paths are exercisable here; the actual
 * transcode pipeline needs a real server with ffmpeg/ffprobe to verify
 * end-to-end.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ProcessVideoHandlerTest extends TestCase
{
    private \PDO $pdo;
    private string $storagePath;
    private EncryptionService $encryption;
    private MediaRepository $mediaRepository;
    private int $albumId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->storagePath = sys_get_temp_dir() . '/gallery_video_task_test_' . uniqid();
        mkdir($this->storagePath, 0755, true);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $authorId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2025-2026', '2025-09-01', '2026-08-31')");
        $scoutYearId = (int) $this->pdo->lastInsertId();

        $locationId = (new StorageLocationRepository($this->pdo, $this->encryption))->create(
            StorageLocationType::Local, 'Stockage local', new LocalLocationConfig('gallery'), null
        );
        $this->albumId = (GalleryTestHelper::albumRepository($this->pdo))->create(Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $scoutYearId, null, $locationId, $authorId);
        $this->mediaRepository = new MediaRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->removeRecursively($this->storagePath);
    }

    private function removeRecursively(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($dir);
    }

    private function buildContext(): TaskContext
    {
        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            $this->storagePath
        );
    }

    public function testIsANoOpWhenTheMediaRowDoesNotExist(): void
    {
        // A video deleted between the queueing and the run: no other
        // media row is transcoded, failed or logged in its place.
        $untouched = $this->createPendingVideo();

        (new ProcessVideoHandler())->handle(['media_id' => 999999], $this->buildContext());

        $this->assertSame(Media::STATUS_PENDING, $this->mediaRepository->findById($untouched)->processingStatus);
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'video_processing_failed'"
        )->fetchColumn());
    }

    public function testMarksFailedWithoutFfmpegAvailable(): void
    {
        $relativePath = 'gallery/' . $this->albumId . '/orig/test.mp4';
        $fullPath = $this->storagePath . '/' . $relativePath;
        mkdir(dirname($fullPath), 0755, true);
        file_put_contents($fullPath, 'not a real video');

        $fileId = (new FileRepository($this->pdo))->create($relativePath, 'test.mp4', 'video/mp4', 17, 'identified', 'gallery', null);
        $mediaId = $this->mediaRepository->create($this->albumId, Media::TYPE_VIDEO, $fileId, 0, 'test.mp4');

        (new ProcessVideoHandler())->handle(['media_id' => $mediaId], $this->buildContext());

        $this->assertSame(Media::STATUS_FAILED, $this->mediaRepository->findById($mediaId)->processingStatus);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'video_processing_failed'")->fetchColumn());
        // Nothing processes it again: `error`, never `info` (issue #1450).
        $this->assertSame(
            'error',
            $this->pdo->query("SELECT level FROM event_log WHERE event_type = 'video_processing_failed'")->fetchColumn()
        );
    }

    /**
     * Same invariant as Task\ProcessPhotoHandler: never write renditions into
     * a location Task\MigrateAlbumStorageHandler is moving away from — the
     * post-migration source cleanup would delete them. Testable without ffmpeg
     * because the guard sits ahead of every transcode.
     */
    public function testDefersAndKeepsTheMediaPendingWhileTheAlbumIsMigrating(): void
    {
        $mediaId = $this->createPendingVideo();
        $targetId = (new StorageLocationRepository($this->pdo, $this->encryption))->create(
            StorageLocationType::Local, 'Cible', new LocalLocationConfig('gallery2'), null
        );
        (GalleryTestHelper::albumRepository($this->pdo))->startMigration($this->albumId, $targetId);

        (new ProcessVideoHandler())->handle(['media_id' => $mediaId], $this->buildContext());

        $this->assertSame(Media::STATUS_PENDING, $this->mediaRepository->findById($mediaId)->processingStatus);
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'process_video'")->fetchColumn()
        );
    }

    public function testGivesUpAndFailsTheMediaOnceTheDeferralBudgetIsSpent(): void
    {
        $mediaId = $this->createPendingVideo();
        $targetId = (new StorageLocationRepository($this->pdo, $this->encryption))->create(
            StorageLocationType::Local, 'Cible', new LocalLocationConfig('gallery2'), null
        );
        (GalleryTestHelper::albumRepository($this->pdo))->startMigration($this->albumId, $targetId);

        (new ProcessVideoHandler())->handle(['media_id' => $mediaId, 'migration_deferrals' => 10], $this->buildContext());

        $this->assertSame(Media::STATUS_FAILED, $this->mediaRepository->findById($mediaId)->processingStatus);
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'process_video'")->fetchColumn()
        );
    }

    /**
     * No temp directory may be created on the deferral path — the guard returns
     * before any staging work starts.
     */
    public function testDeferringLeavesNoTemporaryDirectoryBehind(): void
    {
        $mediaId = $this->createPendingVideo();
        $targetId = (new StorageLocationRepository($this->pdo, $this->encryption))->create(
            StorageLocationType::Local, 'Cible', new LocalLocationConfig('gallery2'), null
        );
        (GalleryTestHelper::albumRepository($this->pdo))->startMigration($this->albumId, $targetId);

        (new ProcessVideoHandler())->handle(['media_id' => $mediaId], $this->buildContext());

        $this->assertSame([], glob($this->storagePath . '/temp/gallery_video_' . $mediaId . '_*') ?: []);
        $this->assertSame([], glob(sys_get_temp_dir() . '/gallery_video_' . $mediaId . '_*') ?: []);
    }

    /**
     * Where the working copies go (issue #1581): under `storage/temp`, never
     * in a shared directory — and when that directory cannot be made, the
     * media fails and says so, it is not left « en traitement » by an
     * exception raised before the handler's own failure handling.
     */
    public function testAWorkingDirectoryThatCannotBeMadeFailsTheMediaAndSaysSo(): void
    {
        $mediaId = $this->createPendingVideo();
        // `temp` is a file: the directory under it cannot be created.
        file_put_contents($this->storagePath . '/temp', 'not a directory');

        (new ProcessVideoHandler())->handle(['media_id' => $mediaId], $this->buildContext());

        $this->assertSame(Media::STATUS_FAILED, $this->mediaRepository->findById($mediaId)->processingStatus);
        $this->assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'video_processing_failed'"
        )->fetchColumn());
    }

    /**
     * `storage/temp` is no longer reaped by the system: a working directory
     * an interrupted worker left there is swept by the next one.
     */
    public function testSweepsAWorkingDirectoryAnInterruptedWorkerLeftBehind(): void
    {
        $mediaId = $this->createPendingVideo();
        $stale = $this->storagePath . '/temp/gallery_video_999_abcdef';
        mkdir($stale, 0700, true);
        file_put_contents($stale . '/source', 'x');
        touch($stale . '/source', time() - 24 * 3600);
        touch($stale, time() - 24 * 3600);

        (new ProcessVideoHandler())->handle(['media_id' => $mediaId], $this->buildContext());

        $this->assertDirectoryDoesNotExist($stale);
    }

    /**
     * Issue #1584: a video whose processing outruns its limit fails cleanly —
     * the tile says why, the journal has the line, and the handler returns, so
     * the next task of the scheduler pass runs.
     */
    public function testAVideoThatOutrunsItsTimeLimitFailsCleanlyAndTheHandlerReturns(): void
    {
        $mediaId = $this->createPendingVideo();
        $other = $this->createPendingVideo('other.mp4');
        $commands = [];
        $handler = new ProcessVideoHandler(function (string $command, int $timeout) use (&$commands): array {
            $commands[] = [$command, $timeout];

            return ['returnCode' => ShellExecutor::TIMED_OUT_RETURN_CODE, 'output' => ''];
        });

        $handler->handle(['media_id' => $mediaId], $this->buildContext());

        $media = $this->mediaRepository->findById($mediaId);
        $this->assertSame(Media::STATUS_FAILED, $media->processingStatus);
        $this->assertSame(VideoProcessingService::TIMED_OUT_MESSAGE, $media->processingError);
        // It stopped at the first step that timed out: nothing else was started.
        $this->assertCount(1, $commands);
        $this->assertSame(VideoProcessingService::PROBE_TIMEOUT_SECONDS, $commands[0][1]);
        $this->assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'video_processing_failed'"
        )->fetchColumn());
        $context = json_decode(
            (string) $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'video_processing_failed'")->fetchColumn(),
            true
        );
        $this->assertSame(VideoProcessingService::TIMED_OUT_MESSAGE, $context['error']);
        // The pass goes on: another video of the queue is untouched by this one's failure.
        $this->assertSame(Media::STATUS_PENDING, $this->mediaRepository->findById($other)->processingStatus);
    }

    public function testTheTranscodingLimitFollowsTheUnitsMaximumDuration(): void
    {
        $mediaId = $this->createPendingVideo();
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register('gallery_max_video_duration_sec', '1800', 'number', 'Durée', 'Durée', 'gallery');
        $settings->set('gallery_max_video_duration_sec', '900', 'gallery');
        $probe = (string) json_encode(['streams' => [['width' => 640, 'height' => 360]], 'format' => ['duration' => '5']]);
        $seen = [];
        $handler = new ProcessVideoHandler(function (string $command, int $timeout) use (&$seen, $probe): array {
            $seen[] = [$command, $timeout];
            if (str_starts_with($command, 'ffprobe')) {
                return ['returnCode' => 0, 'output' => $probe];
            }
            if (str_contains($command, '-frames:v 1')) {
                // The poster: written where the service asked for it.
                preg_match("~'([^']+poster\\.jpg)' 2>&1$~", $command, $path);
                file_put_contents($path[1], 'poster');

                return ['returnCode' => 0, 'output' => ''];
            }

            return ['returnCode' => ShellExecutor::TIMED_OUT_RETURN_CODE, 'output' => ''];
        });

        $handler->handle(['media_id' => $mediaId], $this->buildContext());

        // probe 30 s, poster 60 s, then the transcoding: twice the 900 s the unit allows.
        $this->assertSame([30, 60, 1800], array_column($seen, 1));
        $this->assertStringContainsString(' -t 900 ', $seen[2][0]);
        $this->assertStringContainsString("-f 'mov'", $seen[0][0]);
        $this->assertSame(Media::STATUS_FAILED, $this->mediaRepository->findById($mediaId)->processingStatus);
    }

    public function testAFailureWithNoSentenceForTheAnimateurShowsTheGenericOne(): void
    {
        $mediaId = $this->createPendingVideo();
        $handler = new ProcessVideoHandler(static function (): array {
            throw new \RuntimeException('SQLSTATE secret detail at /var/www/storage/x');
        });

        $handler->handle(['media_id' => $mediaId], $this->buildContext());

        $media = $this->mediaRepository->findById($mediaId);
        $this->assertSame(Media::STATUS_FAILED, $media->processingStatus);
        $this->assertSame(ProcessVideoHandler::GENERIC_FAILURE_MESSAGE, $media->processingError);
    }

    /**
     * A row that took the video over — a deferral during a move, a retry —
     * is still live: the row given up on leaves the video to it.
     */
    public function testTheAbandonHookLeavesAVideoAnotherLiveTaskHasTakenOver(): void
    {
        $mediaId = $this->createPendingVideo();
        (new \Core\Scheduler\SchedulerRepository($this->pdo))->create(
            'gallery',
            'process_video',
            '2099-01-01 00:00:00',
            (string) json_encode(['media_id' => $mediaId]),
            null
        );

        (new ProcessVideoHandler())->onAbandoned(['media_id' => $mediaId], $this->buildContext());

        $this->assertSame(Media::STATUS_PENDING, $this->mediaRepository->findById($mediaId)->processingStatus);
    }

    private function createPendingVideo(string $name = 'test.mp4'): int
    {
        $relativePath = 'gallery/' . $this->albumId . '/orig/' . $name;
        $fullPath = $this->storagePath . '/' . $relativePath;
        if (!is_dir(dirname($fullPath))) {
            mkdir(dirname($fullPath), 0755, true);
        }
        file_put_contents($fullPath, 'not a real video');
        $fileId = (new FileRepository($this->pdo))->create($relativePath, $name, 'video/mp4', 17, 'identified', 'gallery', null);

        return $this->mediaRepository->create($this->albumId, Media::TYPE_VIDEO, $fileId, 0, $name);
    }
    /**
     * #2148: the scheduler gave up on the task — each pass that ran it died
     * under it. The video is failed with a sentence that says so, instead
     * of « traitement en cours » for good, and the journal has a line.
     */
    public function testAVideoTheSchedulerGaveUpOnIsFailed(): void
    {
        $mediaId = $this->createPendingVideo();
        $this->mediaRepository->markProcessing($mediaId);

        (new ProcessVideoHandler())->onAbandoned(['media_id' => $mediaId], $this->buildContext());

        $media = $this->mediaRepository->findById($mediaId);
        $this->assertSame(Media::STATUS_FAILED, $media->processingStatus);
        $this->assertSame(ProcessVideoHandler::INTERRUPTED_MESSAGE, $media->processingError);
        $this->assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'video_processing_failed'"
        )->fetchColumn());
    }

    /** A video done meanwhile, or another media, is never touched by the hook. */
    public function testTheAbandonHookLeavesADoneVideoAndTheOthersAlone(): void
    {
        $done = $this->createPendingVideo('done.mp4');
        $this->mediaRepository->markVideoDone($done, 't.jpg', 'm.mp4', null, null, 10, 10, 1);
        $other = $this->createPendingVideo('other.mp4');

        (new ProcessVideoHandler())->onAbandoned(['media_id' => $done], $this->buildContext());

        $this->assertSame(Media::STATUS_DONE, $this->mediaRepository->findById($done)->processingStatus);
        $this->assertSame(Media::STATUS_PENDING, $this->mediaRepository->findById($other)->processingStatus);
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'video_processing_failed'"
        )->fetchColumn());
    }
}
