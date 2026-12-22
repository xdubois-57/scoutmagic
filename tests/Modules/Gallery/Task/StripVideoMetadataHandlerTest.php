<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\System\CronExecutionFacts;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Security\UserAccountRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Storage\Location\Config\LocalLocationConfig;
use Core\Storage\Location\StorageLocationRepository;
use Core\Storage\Location\StorageLocationType;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Modules\Gallery\Task\StripVideoMetadataHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;

/** Issue #1937: the renditions made before the metadata was removed. */
#[Group('database')]
final class StripVideoMetadataHandlerTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private SettingService $settings;
    private string $storagePath;
    private int $mediaId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->storagePath = sys_get_temp_dir() . '/gallery_strip_test_' . uniqid();
        mkdir($this->storagePath . '/temp', 0755, true);

        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc', 'idx']);
        $authorId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date) VALUES ('2025-2026', '2025-09-01', '2026-08-31')"
        );
        $scoutYearId = (int) $this->pdo->lastInsertId();
        $locationId = (new StorageLocationRepository($this->pdo, $this->encryption))->create(
            StorageLocationType::Local,
            'Stockage local',
            new LocalLocationConfig('gallery'),
            null
        );
        $albumId = GalleryTestHelper::albumRepository($this->pdo)->create(
            Album::TYPE_LOCAL,
            'Camp',
            null,
            '2026-01-01',
            null,
            $scoutYearId,
            null,
            $locationId,
            $authorId
        );

        $this->pdo->prepare(
            'INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES (?, ?, ?, ?, ?)'
        )->execute(['gallery/a.mp4', 'a.mp4', 'video/mp4', 1, 'identified']);
        $media = new MediaRepository($this->pdo);
        $this->mediaId = $media->create($albumId, Media::TYPE_VIDEO, (int) $this->pdo->lastInsertId(), 0, 'a.mp4');
        $media->markVideoDone($this->mediaId, 't.jpg', 'gallery/med.mp4', null, null, 640, 360, 2);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storagePath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($this->storagePath);
    }

    public function testEachRenditionIsRewrittenOnceThenThePassEnds(): void
    {
        $scheduler = new SchedulerService(new SchedulerRepository($this->pdo));
        StripVideoMetadataHandler::bootstrap($scheduler, $this->settings);
        $rendition = $this->storagePath . '/gallery/gallery/med.mp4';
        mkdir(dirname($rendition), 0755, true);
        file_put_contents($rendition, 'with position');
        $handler = new StripVideoMetadataHandler(static function (string $command): array {
            preg_match("/-movflags \+faststart '([^']+)'/", $command, $output);
            file_put_contents($output[1], 'without position');

            return ['returnCode' => 0, 'output' => ''];
        });

        $this->cronHasFfmpeg();

        $handler->handle([], $this->context());

        $this->assertSame('without position', file_get_contents($rendition));
        $this->assertSame((string) $this->mediaId, $this->setting(StripVideoMetadataHandler::CURSOR));
        $this->assertSame('0', $this->setting(StripVideoMetadataHandler::DONE_FLAG));

        $handler->handle([], $this->context());

        $this->assertSame('1', $this->setting(StripVideoMetadataHandler::DONE_FLAG));
    }

    public function testNothingMovesWhileTheCronHasNoFfmpeg(): void
    {
        StripVideoMetadataHandler::bootstrap(
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->settings
        );

        (new StripVideoMetadataHandler())->handle([], $this->context());

        $this->assertSame('0', $this->setting(StripVideoMetadataHandler::CURSOR));
        $this->assertSame('0', $this->setting(StripVideoMetadataHandler::DONE_FLAG));
    }

    /** A video that fails keeps the pass open until it is stripped. */
    public function testAFailedVideoIsKeptAsideAndTriedAgain(): void
    {
        StripVideoMetadataHandler::bootstrap(
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->settings
        );
        $rendition = $this->storagePath . '/gallery/gallery/med.mp4';
        mkdir(dirname($rendition), 0755, true);
        file_put_contents($rendition, 'with position');
        $this->cronHasFfmpeg();
        $failing = new StripVideoMetadataHandler(static fn(): array => ['returnCode' => 1, 'output' => '']);

        $failing->handle([], $this->context());
        $failing->handle([], $this->context());

        $this->assertSame($this->mediaId . ':2', $this->setting(StripVideoMetadataHandler::FAILED));
        $this->assertSame('0', $this->setting(StripVideoMetadataHandler::DONE_FLAG));

        $working = new StripVideoMetadataHandler(static function (string $command): array {
            preg_match("/-movflags \+faststart '([^']+)'/", $command, $output);
            file_put_contents($output[1], 'without position');

            return ['returnCode' => 0, 'output' => ''];
        });
        $working->handle([], $this->context());

        $this->assertSame('without position', file_get_contents($rendition));
        $this->assertSame('1', $this->setting(StripVideoMetadataHandler::DONE_FLAG));
    }

    /** A video nothing can strip is given up on, so the pass can end. */
    public function testAVideoThatNeverSucceedsIsGivenUpOn(): void
    {
        StripVideoMetadataHandler::bootstrap(
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->settings
        );
        $rendition = $this->storagePath . '/gallery/gallery/med.mp4';
        mkdir(dirname($rendition), 0755, true);
        file_put_contents($rendition, 'with position');
        $this->cronHasFfmpeg();
        $failing = new StripVideoMetadataHandler(static fn(): array => ['returnCode' => 1, 'output' => '']);

        for ($run = 0; $run < StripVideoMetadataHandler::MAX_ATTEMPTS; $run++) {
            $failing->handle([], $this->context());
        }

        $this->assertSame('', $this->setting(StripVideoMetadataHandler::FAILED));
        $this->assertSame('1', $this->setting(StripVideoMetadataHandler::DONE_FLAG));
    }

    /** A rendition that cannot be read is kept for another day, never taken as done. */
    public function testAnUnreadableRenditionIsKeptAsideNotTakenAsDone(): void
    {
        StripVideoMetadataHandler::bootstrap(
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->settings
        );
        $this->cronHasFfmpeg();
        $handler = new StripVideoMetadataHandler(static fn(): array => ['returnCode' => 0, 'output' => '']);

        $handler->handle([], $this->context());
        $handler->handle([], $this->context());

        $this->assertSame($this->mediaId . ':2', $this->setting(StripVideoMetadataHandler::FAILED));
        $this->assertSame('0', $this->setting(StripVideoMetadataHandler::DONE_FLAG));
    }

    private function cronHasFfmpeg(): void
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        CronExecutionFacts::register($settings);
        $facts = new CronExecutionFacts(
            time(),
            'cli',
            true,
            true,
            'exec',
            'code 0',
            '/usr/bin/ffmpeg',
            '/usr/bin/ffprobe'
        );
        $settings->setInternal(CronExecutionFacts::SETTING, (string) json_encode($facts->toArray()));
    }

    private function setting(string $key): string
    {
        return (string) (new SettingService(new SettingRepository($this->pdo)))->get($key, 'gallery');
    }

    private function context(): TaskContext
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
}
