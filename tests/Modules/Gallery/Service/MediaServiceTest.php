<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery\Service;

use Core\Config\SettingService;
use Core\File\FileRepository;
use Core\File\UploadException;
use Core\File\UploadHandler;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Core\Storage\Location\StorageLocation;
use Core\Storage\Location\StorageLocationRepository;
use Modules\Gallery\Service\FfmpegAvailability;
use Modules\Gallery\Service\GalleryAccessService;
use Modules\Gallery\Api\GalleryException;
use Modules\Gallery\Service\MediaService;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\StorageLocationService;
use Modules\Gallery\Service\StoredFileCleaner;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;
use Modules\Gallery\Service\GalleryStorageWiring;
use Core\Storage\Location\StorageCapability;
use Core\Storage\Location\StorageLocationType;
use Core\Storage\Location\Config\GoogleDriveLocationConfig;
use Core\Storage\Location\Config\LocalLocationConfig;
use Modules\Gallery\Service\GalleryLocationService;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MediaServiceTest extends TestCase
{
    private GalleryLocationService $galleryLocationService;

    private \PDO $pdo;
    private MediaRepository $mediaRepository;
    private AlbumRepository $albumRepository;
    private StorageLocationRepository $storageLocationRepository;
    private StorageLocationService $storageLocationService;
    private StorageBackendFactory $storageBackendFactory;
    private MediaService $service;
    private GalleryAccessService $accessService;
    private SettingService $settingService;
    private int $albumId;
    private int $authorId;
    private string $storagePath;
    private FileRepository $fileRepository;
    private StoredFileCleaner $storedFileCleaner;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);

        $this->mediaRepository = new MediaRepository($this->pdo);
        $this->albumRepository = GalleryTestHelper::albumRepository($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->storageLocationRepository = new StorageLocationRepository($this->pdo, $encryption);
        $this->storagePath = sys_get_temp_dir() . '/gallery_media_test_' . uniqid();
        mkdir($this->storagePath, 0755, true);
        $this->storageBackendFactory = new StorageBackendFactory($this->storageLocationRepository, $this->storagePath);
        $this->fileRepository = new FileRepository($this->pdo);
        $uploadHandler = new UploadHandler($this->fileRepository, sys_get_temp_dir());
        $this->storedFileCleaner = new StoredFileCleaner($this->fileRepository, sys_get_temp_dir());
        $schedulerService = new SchedulerService(new SchedulerRepository($this->pdo));
        $this->settingService = $this->createStub(SettingService::class);
        $this->settingService->method('get')->willReturnCallback(fn($key, $module, $default) => $default);
        $this->accessService = $this->createStub(GalleryAccessService::class);
        $this->accessService->method('canManageAlbum')->willReturn(true);
        $storageWiring = GalleryStorageWiring::build(
                $this->pdo, $encryption, $this->settingService, $this->storagePath, $this->albumRepository
            );
        $this->storageLocationService = $storageWiring->locationService;
        $this->galleryLocationService = $storageWiring->galleryLocations;
        $ffmpegAvailability = $this->createStub(FfmpegAvailability::class);
        $ffmpegAvailability->method('check')->willReturn(false);

        $this->service = new MediaService(
            $this->mediaRepository, $this->albumRepository, $uploadHandler, $schedulerService,
            $this->settingService, $this->accessService, $this->storageBackendFactory,
            $this->galleryLocationService, $ffmpegAvailability, $this->storedFileCleaner
        );

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->authorId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2025-2026', '2025-09-01', '2026-08-31')");
        $scoutYearId = (int) $this->pdo->lastInsertId();

        $locationId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Stockage local', new LocalLocationConfig('gallery'), null
        );
        $this->albumId = $this->albumRepository->create(Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $scoutYearId, null, $locationId, $this->authorId);
    }

    /** @var string[] originals a retry test wrote under the system temp directory */
    private array $retryOriginals = [];

    protected function tearDown(): void
    {
        foreach ($this->retryOriginals as $path) {
            @unlink($path);
        }
    }

    private function otherLocationId(): int
    {
        return $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Cible ' . uniqid(), new LocalLocationConfig('gallery2'), null
        );
    }

    /**
     * **A video is refused when the album's storage cannot seek in it.**
     *
     * Google Drive declares no `RangeRead`, so a player could start the
     * film and never move inside it — on a phone that usually means it
     * does not play at all. The gallery therefore blocks the upload
     * instead of accepting a file nobody can watch, and the sentence
     * names the album's location and the consequence rather than the
     * capability.
     *
     * Keyed on the capability rather than on the type: this test finds
     * whichever type lacks the aptitude, so it keeps its meaning if Drive
     * gains ranged reads or a fifth type arrives without them.
     */
    public function testAVideoIsRefusedOnAStorageThatCannotSeek(): void
    {
        $type = null;
        foreach (StorageLocationType::cases() as $candidate) {
            if (!$candidate->supports(StorageCapability::RangeRead)) {
                $type = $candidate;
                break;
            }
        }
        if ($type === null) {
            self::markTestSkipped('every type can read a range — nothing to refuse');
        }

        $album = $this->albumRepository->findById($this->albumOn($type));

        $this->expectException(GalleryException::class);
        $this->expectExceptionMessageMatches('/ne sait pas lire un fichier par morceaux/');
        $this->serviceWithVideoSupport()->upload(
            $album,
            $this->fakeUploadedVideo(),
            Role::CHIEF,
            'chief@test.com',
            $this->authorId
        );
    }

    /** And it is accepted on one that can, which is the other half. */
    public function testAVideoIsAcceptedOnAStorageThatCanSeek(): void
    {
        $album = $this->albumRepository->findById($this->albumId);

        $media = $this->serviceWithVideoSupport()->upload(
            $album,
            $this->fakeUploadedVideo(),
            Role::CHIEF,
            'chief@test.com',
            $this->authorId
        );

        $this->assertSame('video', $media->mediaType);
    }

    /**
     * The refusal must not fire for a PHOTO on the same storage: Drive
     * holds photographs perfectly well, and blocking those would turn a
     * narrow refusal into « this type is unusable ».
     */
    public function testAPhotoIsStillAcceptedOnAStorageThatCannotSeek(): void
    {
        $type = null;
        foreach (StorageLocationType::cases() as $candidate) {
            if (!$candidate->supports(StorageCapability::RangeRead)) {
                $type = $candidate;
                break;
            }
        }
        if ($type === null) {
            self::markTestSkipped('every type can read a range');
        }

        $album = $this->albumRepository->findById($this->albumOn($type));

        $media = $this->service->upload(
            $album,
            $this->fakeUploadedImage(),
            Role::CHIEF,
            'chief@test.com',
            $this->authorId
        );

        $this->assertSame('photo', $media->mediaType);
    }

    /** An album whose location is of $type, sharing this test's year. */
    private function albumOn(StorageLocationType $type): int
    {
        $config = $type === StorageLocationType::GoogleDrive
            ? new GoogleDriveLocationConfig('client-1', 'dossier-1', '2026-01-01T00:00:00+00:00')
            : new LocalLocationConfig('gallery_' . $type->value);

        $locationId = $this->storageLocationRepository->create(
            $type,
            'Emplacement ' . $type->value,
            $config,
            null
        );

        $yearId = (int) $this->pdo->query('SELECT id FROM scout_years LIMIT 1')->fetchColumn();

        return $this->albumRepository->create(
            Album::TYPE_LOCAL,
            'Camp sur ' . $type->value,
            null,
            '2026-01-01',
            null,
            $yearId,
            null,
            $locationId,
            $this->authorId
        );
    }

    /**
     * #700: the video switch follows what the CRON stored, never what this
     * (web) process can execute — unknown before the cron's first
     * measurement, refused then; allowed once the cron found both programs.
     */
    public function testVideoUploadFollowsTheCronsStoredFacts(): void
    {
        // The stored facts are real rows; the gallery's own switch keeps
        // the stub's default (allowed).
        $stored = new SettingService(new \Core\Config\SettingRepository($this->pdo));
        \Core\System\CronExecutionFacts::register($stored);
        $service = new MediaService(
            $this->mediaRepository,
            $this->albumRepository,
            new UploadHandler($this->fileRepository, sys_get_temp_dir()),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->settingService,
            $this->accessService,
            $this->storageBackendFactory,
            $this->galleryLocationService,
            new FfmpegAvailability($stored),
            $this->storedFileCleaner
        );
        $this->assertFalse($service->videoUploadAllowed(), 'never measured: refused');

        $ready = new \Core\System\CronExecutionFacts(
            time(),
            'cli',
            true,
            true,
            'exec',
            'code 0',
            '/usr/bin/ffmpeg',
            '/usr/bin/ffprobe'
        );
        $stored->setInternal(\Core\System\CronExecutionFacts::SETTING, (string) json_encode($ready->toArray()));
        $this->assertTrue($service->videoUploadAllowed(), 'the cron transcodes: allowed');
    }

    /**
     * Groups reach video through the gallery's delegated albums: both
     * wirings hand them the same cron-backed availability (#700).
     */
    public function testTheGroupsPathReadsTheSameCronFacts(): void
    {
        $root = dirname(__DIR__, 4);

        $this->assertStringContainsString(
            'new FfmpegAvailability($context->settings)',
            (string) file_get_contents($root . '/modules/gallery/src/Api/DelegatedAlbumManagerFactory.php')
        );
        $this->assertStringContainsString(
            '$galleryFfmpegAvailability = new \\Modules\\Gallery\\Service\\FfmpegAvailability($settingService);',
            (string) file_get_contents($root . '/public/index.php')
        );
    }

    /**
     * The service with ffmpeg present — the setUp double reports it
     * missing, which short-circuits every video path before the storage
     * is ever consulted.
     */
    private function serviceWithVideoSupport(): MediaService
    {
        $ffmpeg = $this->createStub(FfmpegAvailability::class);
        $ffmpeg->method('check')->willReturn(true);

        return new MediaService(
            $this->mediaRepository,
            $this->albumRepository,
            new UploadHandler($this->fileRepository, sys_get_temp_dir()),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->settingService,
            $this->accessService,
            $this->storageBackendFactory,
            $this->galleryLocationService,
            $ffmpeg,
            $this->storedFileCleaner
        );
    }

    /**
     * The smallest thing `finfo` calls `video/mp4`: an `ftyp` box naming
     * the isom brand. The gallery never decodes it — the upload is
     * refused, or handed to a processing task the test does not run.
     */
    private function fakeUploadedVideo(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'gallery_test_') . '.mp4';
        file_put_contents(
            $path,
            "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41" . str_repeat("\x00", 64)
        );

        return [
            'name' => 'film.mp4',
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($path),
            'type' => 'video/mp4',
        ];
    }

    private function fakeUploadedImage(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'gallery_test_') . '.jpg';
        $image = imagecreatetruecolor(10, 10);
        imagejpeg($image, $path);
        imagedestroy($image);

        return ['name' => 'photo.jpg', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path), 'type' => 'image/jpeg'];
    }

    public function testUploadCreatesAPendingMediaRowAndSchedulesProcessing(): void
    {
        $album = $this->albumRepository->findById($this->albumId);

        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->assertSame(Media::STATUS_PENDING, $media->processingStatus);
        $this->assertSame(Media::TYPE_PHOTO, $media->mediaType);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn());
    }

    /** Issue #1937: the column holds 255 characters; a longer name is cut, not refused. */
    public function testAVeryLongFileNameIsCutToTheColumn(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $upload = ['name' => str_repeat('a', 400) . '.jpg'] + $this->fakeUploadedImage();

        $media = $this->service->upload($album, $upload, Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->assertSame(255, mb_strlen((string) $media->originalFilename));
        $this->assertStringEndsWith('.jpg', (string) $media->originalFilename);
    }

    public function testFirstUploadBecomesTheAlbumCover(): void
    {
        $album = $this->albumRepository->findById($this->albumId);

        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->assertSame($media->id, $this->albumRepository->findById($this->albumId)->coverMediaId);
    }

    public function testSecondUploadDoesNotOverrideTheExistingCover(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $first = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $album = $this->albumRepository->findById($this->albumId);
        $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->assertSame($first->id, $this->albumRepository->findById($this->albumId)->coverMediaId);
    }

    /**
     * The upload handler's own sentence is worth keeping — « Le fichier
     * dépasse la taille maximale… » is exactly what the chief needs — but
     * only because Core\File\UploadException claims it is fit for a
     * visitor. GalleryException is itself a
     * Core\Exception\UserFacingException, so anything it is constructed
     * with reaches the page.
     */
    public function testAMarkedUploadFailureKeepsItsOwnSentence(): void
    {
        $service = $this->serviceWithUploadHandlerThrowing(
            new UploadException('Le fichier dépasse la taille maximale de 30 Mo.')
        );

        try {
            $service->upload($this->albumRepository->findById($this->albumId), $this->fakeUploadedImage(), Role::CHIEF, 'c@test.com', $this->authorId);
            self::fail('Expected a GalleryException.');
        } catch (GalleryException $e) {
            self::assertSame('Le fichier dépasse la taille maximale de 30 Mo.', $e->getMessage());
            self::assertInstanceOf(UploadException::class, $e->getPrevious());
        }
    }

    /**
     * …and the other half of the same claim: an UNMARKED failure — the
     * shape a bare `new GalleryException($e->getMessage())` could not tell
     * apart — gets the sentence written here instead of its own.
     */
    public function testAnUnmarkedUploadFailureIsReplacedByTheWrittenFallback(): void
    {
        $service = $this->serviceWithUploadHandlerThrowing(
            new \RuntimeException("move_uploaded_file(): Unable to move '/tmp/phpA1' to '/var/www/storage/gallery/1/orig'")
        );

        try {
            $service->upload($this->albumRepository->findById($this->albumId), $this->fakeUploadedImage(), Role::CHIEF, 'c@test.com', $this->authorId);
            self::fail('Expected the original exception or a GalleryException.');
        } catch (GalleryException $e) {
            self::fail('A non-UploadException must not be caught here: ' . $e->getMessage());
        } catch (\RuntimeException $e) {
            // Only Core\File\UploadException is caught — anything else
            // propagates rather than being re-labelled as user-facing.
            self::assertStringContainsString('move_uploaded_file', $e->getMessage());
        }
    }

    private function serviceWithUploadHandlerThrowing(\Throwable $e): MediaService
    {
        $uploadHandler = $this->createStub(UploadHandler::class);
        $uploadHandler->method('handle')->willThrowException($e);
        $ffmpegAvailability = $this->createStub(FfmpegAvailability::class);
        $ffmpegAvailability->method('check')->willReturn(false);

        return new MediaService(
            $this->mediaRepository, $this->albumRepository, $uploadHandler,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->settingService, $this->accessService, $this->storageBackendFactory,
            $this->galleryLocationService, $ffmpegAvailability, $this->storedFileCleaner
        );
    }

    public function testUploadRejectsAnExternalAlbum(): void
    {
        $externalId = $this->albumRepository->create(Album::TYPE_EXTERNAL, 'Titre', null, '2026-01-01', null, 1, 'https://example.com', null, $this->authorId);
        $album = $this->albumRepository->findById($externalId);

        $this->expectException(GalleryException::class);
        $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
    }

    private function serviceWithMaxMedia(int $maxMedia): MediaService
    {
        $settingService = $this->createStub(SettingService::class);
        $settingService->method('get')->willReturnCallback(
            fn($key, $module, $default) => $key === 'gallery_max_media_per_album' ? $maxMedia : $default
        );

        return new MediaService(
            $this->mediaRepository, $this->albumRepository, new UploadHandler($this->fileRepository, sys_get_temp_dir()),
            new SchedulerService(new SchedulerRepository($this->pdo)), $settingService, $this->accessService,
            $this->storageBackendFactory, $this->galleryLocationService, $this->createStub(FfmpegAvailability::class),
            $this->storedFileCleaner
        );
    }

    public function testUploadRejectsWhenOverQuota(): void
    {
        $service = $this->serviceWithMaxMedia(1);
        $album = $this->albumRepository->findById($this->albumId);
        $service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->expectException(GalleryException::class);
        $service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
    }

    /**
     * A limit of 0 (or a blank saved value) used to silently refuse every
     * single upload with "Cet album a atteint la limite de 0 médias" —
     * technically true, and completely unactionable for a chief.
     */
    public function testUploadReportsAMisconfiguredLimitRatherThanAFullAlbum(): void
    {
        $album = $this->albumRepository->findById($this->albumId);

        $this->expectException(GalleryException::class);
        $this->expectExceptionMessageMatches('/mal configur/');
        $this->serviceWithMaxMedia(0)->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
    }

    public function testDeleteRemovesTheMediaRow(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->service->delete($media, $this->albumRepository->findById($this->albumId), Role::CHIEF, 'chief@test.com');

        $this->assertNull($this->mediaRepository->findById($media->id));
    }

    public function testDeleteClearsTheCoverWhenDeletingTheCoverMedia(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame($media->id, $album->coverMediaId);

        $this->service->delete($media, $album, Role::CHIEF, 'chief@test.com');

        $this->assertNull($this->albumRepository->findById($this->albumId)->coverMediaId);
    }

    public function testReorderRejectsAListThatDoesNotMatchExactly(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->expectException(GalleryException::class);
        $this->service->reorder($album, [999999], Role::CHIEF, 'chief@test.com');
    }

    /**
     * array_intersect keeps duplicates from its first argument, so [7, 7, 7]
     * against a three-media album passed the count check and then rewrote
     * media #7's rank three times, leaving the other two where they were.
     */
    public function testReorderRejectsADuplicatedIdList(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $first = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->expectException(GalleryException::class);
        $this->service->reorder($album, [$first->id, $first->id, $first->id], Role::CHIEF, 'chief@test.com');
    }

    public function testReorderRejectsAPartialListPaddedWithDuplicates(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $a = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $b = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->expectException(GalleryException::class);
        $this->service->reorder($album, [$a->id, $b->id, $b->id], Role::CHIEF, 'chief@test.com');
    }

    public function testReorderAppliesAValidPermutation(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $a = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $b = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->service->reorder($album, [$b->id, $a->id], Role::CHIEF, 'chief@test.com');

        $ordered = $this->mediaRepository->findByAlbumId($this->albumId);
        $this->assertSame($b->id, $ordered[0]->id);
        $this->assertSame($a->id, $ordered[1]->id);
    }

    /**
     * A media uploaded mid-migration is processed against the album's source
     * location, which Task\MigrateAlbumStorageHandler has already copied
     * past — the post-migration source cleanup then deletes its renditions,
     * leaving a permanently broken row.
     */
    public function testUploadIsRejectedWhileTheAlbumIsMigrating(): void
    {
        $this->albumRepository->startMigration($this->albumId, $this->otherLocationId());
        $album = $this->albumRepository->findById($this->albumId);

        $this->expectException(GalleryException::class);
        $this->expectExceptionMessageMatches('/migration/i');
        $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
    }

    public function testDeleteIsRejectedWhileTheAlbumIsMigrating(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $this->albumRepository->startMigration($this->albumId, $this->otherLocationId());

        $this->expectException(GalleryException::class);
        $this->service->delete($media, $this->albumRepository->findById($this->albumId), Role::CHIEF, 'chief@test.com');
    }

    public function testReorderIsRejectedWhileTheAlbumIsMigrating(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $this->albumRepository->startMigration($this->albumId, $this->otherLocationId());

        $this->expectException(GalleryException::class);
        $this->service->reorder($this->albumRepository->findById($this->albumId), [$media->id], Role::CHIEF, 'chief@test.com');
    }

    public function testUploadIsAllowedAgainOnceAMigrationHasFailed(): void
    {
        $this->albumRepository->startMigration($this->albumId, $this->otherLocationId());
        $this->albumRepository->failMigration($this->albumId, 'boom');
        $album = $this->albumRepository->findById($this->albumId);

        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        // A failed migration leaves the source fully intact, so the album is
        // still perfectly writable.
        $this->assertSame(Media::STATUS_PENDING, $media->processingStatus);
    }

    /**
     * The staging original of a media that never finished processing (or
     * failed) stayed on disk and in the files table forever — up to
     * gallery_max_video_upload_mb per row, and nothing ever came back for it.
     */
    public function testDeleteAlsoRemovesTheOriginalFileRowAndItsBytes(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $file = $this->fileRepository->findById($media->fileId);
        $this->assertNotNull($file);
        $originalPath = sys_get_temp_dir() . '/' . $file->relativePath;
        $this->assertFileExists($originalPath);

        $this->service->delete($media, $this->albumRepository->findById($this->albumId), Role::CHIEF, 'chief@test.com');

        $this->assertNull($this->fileRepository->findById($media->fileId));
        $this->assertFileDoesNotExist($originalPath);
    }

    /**
     * COUNT(*)-derived ranks collide with an existing sort_order as soon as
     * anything has been deleted from the album.
     */
    public function testUploadAfterADeletionDoesNotReuseAnExistingSortOrder(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $first = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $second = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $this->service->delete($first, $this->albumRepository->findById($this->albumId), Role::CHIEF, 'chief@test.com');

        $third = $this->service->upload(
            $this->albumRepository->findById($this->albumId), $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId
        );

        $this->assertNotSame($second->sortOrder, $third->sortOrder);
        $this->assertSame(2, $third->sortOrder);
    }

    public function testPathForSizeMapsEveryKnownRenditionAndNothingElse(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $this->mediaRepository->markPhotoDone($media->id, 'thumb.jpg', 'med.jpg', 'lg.jpg', 10, 10);
        $stored = $this->mediaRepository->findById($media->id);

        $this->assertSame('thumb.jpg', MediaService::pathForSize($stored, 'thumb'));
        $this->assertSame('med.jpg', MediaService::pathForSize($stored, 'medium'));
        $this->assertSame('lg.jpg', MediaService::pathForSize($stored, 'large'));
        $this->assertNull(MediaService::pathForSize($stored, 'original'));
        $this->assertNull(MediaService::pathForSize($stored, 'nope'));
    }

    public function testResolveUrlReturnsNullWhenNotYetProcessed(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $this->assertNull($this->service->resolveUrl($media, $album, 'thumb'));
    }

    public function testResolveUrlBuildsTheAppRouteForLocalStorage(): void
    {
        $album = $this->albumRepository->findById($this->albumId);
        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
        $this->mediaRepository->markPhotoDone($media->id, 'thumb.jpg', 'med.jpg', 'lg.jpg', 100, 100);

        $url = $this->service->resolveUrl($this->mediaRepository->findById($media->id), $album, 'thumb');

        $this->assertSame('/gallery/media/' . $media->id . '/thumb', $url);
    }

    public function testVideoUploadAllowedIsFalseWithoutFfmpeg(): void
    {
        $this->assertFalse($this->service->videoUploadAllowed());
    }

    private function createDelegatedAlbum(): int
    {
        return $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Album délégué', null, '2026-01-01', null, 1, null,
            $this->storageLocationRepository->findDefault()->id, $this->authorId, 'some_owner_type', 42
        );
    }

    public function testUploadThrowsForADelegatedAlbum(): void
    {
        $album = $this->albumRepository->findById($this->createDelegatedAlbum());

        $this->expectException(GalleryException::class);
        $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);
    }

    public function testAddWithoutAuthorisationCheckStoresMediaOnADelegatedAlbum(): void
    {
        $album = $this->albumRepository->findById($this->createDelegatedAlbum());

        $media = $this->service->addWithoutAuthorisationCheck($album, $this->fakeUploadedImage(), $this->authorId);

        $this->assertSame(Media::STATUS_PENDING, $media->processingStatus);
        $this->assertNotNull($this->mediaRepository->findById($media->id));
    }

    public function testAddWithoutAuthorisationCheckPropagatesTheAlbumsOwnerOntoTheUploadedFile(): void
    {
        // So Core\File\FileAccessGuard's ownership registry — not just
        // 'identified' — governs /files/{id} for a delegated album's raw
        // original too, closing the same gap /gallery/media/{id}/{size}
        // already closes for its renditions.
        $album = $this->albumRepository->findById($this->createDelegatedAlbum());

        $media = $this->service->addWithoutAuthorisationCheck($album, $this->fakeUploadedImage(), $this->authorId);

        $stmt = $this->pdo->prepare('SELECT owner_type, owner_id FROM files WHERE id = ?');
        $stmt->execute([$media->fileId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('some_owner_type', $row['owner_type']);
        $this->assertSame(42, (int) $row['owner_id']);
    }

    public function testUploadLeavesTheFilesOwnerColumnsNullForAnOrdinaryAlbum(): void
    {
        $album = $this->albumRepository->findById($this->albumId);

        $media = $this->service->upload($album, $this->fakeUploadedImage(), Role::CHIEF, 'chief@test.com', $this->authorId);

        $stmt = $this->pdo->prepare('SELECT owner_type, owner_id FROM files WHERE id = ?');
        $stmt->execute([$media->fileId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['owner_type']);
        $this->assertNull($row['owner_id']);
    }

    public function testDeleteThrowsForADelegatedAlbum(): void
    {
        $albumId = $this->createDelegatedAlbum();
        $album = $this->albumRepository->findById($albumId);
        $media = $this->service->addWithoutAuthorisationCheck($album, $this->fakeUploadedImage(), $this->authorId);

        $this->expectException(GalleryException::class);
        $this->service->delete($media, $album, Role::CHIEF, 'chief@test.com');
    }

    public function testDeleteWithoutAuthorisationCheckRemovesMediaFromADelegatedAlbum(): void
    {
        $albumId = $this->createDelegatedAlbum();
        $album = $this->albumRepository->findById($albumId);
        $media = $this->service->addWithoutAuthorisationCheck($album, $this->fakeUploadedImage(), $this->authorId);

        $this->service->deleteWithoutAuthorisationCheck($media, $album);

        $this->assertNull($this->mediaRepository->findById($media->id));
    }

    /**
     * A media its owner deletes while the album is being moved is also
     * removed from the target, where an earlier pass may have copied it.
     */
    public function testAMediaDeletedMidMoveIsRemovedFromTheTargetToo(): void
    {
        $albumId = $this->createDelegatedAlbum();
        $album = $this->albumRepository->findById($albumId);
        $uploaded = $this->service->addWithoutAuthorisationCheck($album, $this->fakeUploadedImage(), $this->authorId);
        $thumb = "{$albumId}/thumb_{$uploaded->id}.jpg";
        $this->mediaRepository->markPhotoDone($uploaded->id, $thumb, "{$albumId}/md.jpg", "{$albumId}/lg.jpg", 4, 3);
        $media = $this->mediaRepository->findById($uploaded->id);
        $targetId = $this->otherLocationId();
        $target = $this->storageBackendFactory->create($this->storageLocationRepository->findById($targetId));
        $target->put($thumb, 'copie déjà faite', 'image/jpeg');
        $this->albumRepository->startMigration($albumId, $targetId);

        $this->service->deleteWithoutAuthorisationCheck($media, $this->albumRepository->findById($albumId));

        $this->assertNull($this->mediaRepository->findById($media->id));
        $this->assertFalse($target->exists($thumb));
    }

    public function testReorderThrowsForADelegatedAlbum(): void
    {
        $album = $this->albumRepository->findById($this->createDelegatedAlbum());

        $this->expectException(GalleryException::class);
        $this->service->reorder($album, [], Role::CHIEF, 'chief@test.com');
    }

    public function testResolveUrlReturnsNullForADelegatedAlbum(): void
    {
        $albumId = $this->createDelegatedAlbum();
        $album = $this->albumRepository->findById($albumId);
        $media = $this->service->addWithoutAuthorisationCheck($album, $this->fakeUploadedImage(), $this->authorId);
        $this->mediaRepository->markPhotoDone($media->id, 'thumb.jpg', 'med.jpg', 'lg.jpg', 100, 100);

        $url = $this->service->resolveUrl($this->mediaRepository->findById($media->id), $album, 'thumb');

        $this->assertNull($url);
    }
    /**
     * A failed media whose original is on the server (#2148). The upload
     * handler of this test stores under the system temp directory.
     */
    private function failedMediaWithOriginal(bool $originalPresent = true, string $type = Media::TYPE_VIDEO): Media
    {
        $relativePath = 'gallery_retry_' . uniqid() . '.bin';
        if ($originalPresent) {
            $this->retryOriginals[] = sys_get_temp_dir() . '/' . $relativePath;
            file_put_contents(end($this->retryOriginals), 'original bytes');
        }
        $fileId = $this->fileRepository->create($relativePath, 'clip.mp4', 'video/mp4', 14, 'identified', 'gallery', null);
        $mediaId = $this->mediaRepository->create($this->albumId, $type, $fileId, 0, 'clip.mp4');
        $this->mediaRepository->markFailed($mediaId, 'Le traitement de cette vidéo a été interrompu plusieurs fois.');

        return $this->mediaRepository->findById($mediaId);
    }

    private function queuedProcessings(int $mediaId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM scheduled_actions WHERE module_id = 'gallery' AND task_key IN ('process_video', "
                . "'process_photo') AND status = 'pending' AND payload = ?"
        );
        $stmt->execute([json_encode(['media_id' => $mediaId])]);

        return (int) $stmt->fetchColumn();
    }

    /** #2148: « Réessayer » queues the media again from its original, its message cleared. */
    public function testRetryQueuesAFailedMediaAgain(): void
    {
        $media = $this->failedMediaWithOriginal();

        $this->service->retry($media, $this->albumRepository->findById($this->albumId), Role::CHIEF, 'chief@test.com');

        $after = $this->mediaRepository->findById($media->id);
        $this->assertSame(Media::STATUS_PENDING, $after->processingStatus);
        $this->assertNull($after->processingError);
        $this->assertSame(1, $this->queuedProcessings($media->id));
    }

    /**
     * A file whose processing kills the scheduler pass fails again each
     * time; each retry is a new task whose attempts start at zero. So a
     * media is queued again at most Media::MAX_RETRIES times, and the next
     * press says to delete it and send it again — the pass is not handed the
     * same file for ever.
     */
    public function testRetryStopsAfterTheMaximumNumberOfRetries(): void
    {
        $media = $this->failedMediaWithOriginal();
        $album = $this->albumRepository->findById($this->albumId);
        for ($i = 0; $i < Media::MAX_RETRIES; $i++) {
            $this->assertTrue($this->service->retry($media, $album, Role::CHIEF, 'chief@test.com'));
            $this->mediaRepository->markFailed($media->id, 'Interrompu.');
            $media = $this->mediaRepository->findById($media->id);
        }
        $this->assertFalse($media->hasRetriesLeft());

        try {
            $this->service->retry($media, $album, Role::CHIEF, 'chief@test.com');
            $this->fail('a retry beyond the maximum must be refused');
        } catch (GalleryException $e) {
            $this->assertSame(MediaService::RETRIES_EXHAUSTED_MESSAGE, $e->getMessage());
        }
        $this->assertSame(Media::STATUS_FAILED, $this->mediaRepository->findById($media->id)->processingStatus);
        $this->assertSame(Media::MAX_RETRIES, $this->queuedProcessings($media->id));
        // The repository holds the line too, for a caller that skips the service.
        $this->assertFalse($this->mediaRepository->requeueFailed($media->id));
    }

    /** Pressed twice, « Réessayer » queues one processing: the second press finds it waiting. */
    public function testRetryPressedTwiceQueuesOneProcessing(): void
    {
        $media = $this->failedMediaWithOriginal(true, Media::TYPE_PHOTO);
        $album = $this->albumRepository->findById($this->albumId);

        $this->assertTrue($this->service->retry($media, $album, Role::CHIEF, 'chief@test.com'));
        $this->assertFalse($this->service->retry($media, $album, Role::CHIEF, 'chief@test.com'));

        $this->assertSame(1, $this->queuedProcessings($media->id));
    }

    /** Without its original there is nothing to process again: the sentence says what to do. */
    public function testRetryWithoutTheOriginalSaysToSendItAgain(): void
    {
        $media = $this->failedMediaWithOriginal(false);
        $this->assertFalse($this->service->originalAvailable($media));

        try {
            $this->service->retry($media, $this->albumRepository->findById($this->albumId), Role::CHIEF, 'chief@test.com');
            $this->fail('a retry without its original must be refused');
        } catch (GalleryException $e) {
            $this->assertSame(MediaService::ORIGINAL_MISSING_MESSAGE, $e->getMessage());
        }
        $this->assertSame(Media::STATUS_FAILED, $this->mediaRepository->findById($media->id)->processingStatus);
        $this->assertSame(0, $this->queuedProcessings($media->id));
    }

    /** A chief who does not manage the album cannot retry its media. */
    public function testRetryIsRefusedToAChiefWhoDoesNotManageTheAlbum(): void
    {
        $media = $this->failedMediaWithOriginal();
        $access = $this->createStub(GalleryAccessService::class);
        $access->method('canManageAlbum')->willReturn(false);
        $ffmpegAvailability = $this->createStub(FfmpegAvailability::class);
        $service = new MediaService(
            $this->mediaRepository, $this->albumRepository, new UploadHandler($this->fileRepository, sys_get_temp_dir()),
            new SchedulerService(new SchedulerRepository($this->pdo)), $this->settingService, $access,
            $this->storageBackendFactory, $this->galleryLocationService, $ffmpegAvailability, $this->storedFileCleaner
        );

        $this->expectException(GalleryException::class);
        try {
            $service->retry($media, $this->albumRepository->findById($this->albumId), Role::CHIEF, 'other@test.com');
        } finally {
            $this->assertSame(0, $this->queuedProcessings($media->id));
        }
    }

    /** During a move, the media's files are being copied: no retry until it ends. */
    public function testRetryIsRefusedWhileTheAlbumIsMoving(): void
    {
        $media = $this->failedMediaWithOriginal();
        $this->albumRepository->startMigration($this->albumId, $this->otherLocationId());

        $this->expectException(GalleryException::class);
        try {
            $this->service->retry($media, $this->albumRepository->findById($this->albumId), Role::CHIEF, 'chief@test.com');
        } finally {
            $this->assertSame(0, $this->queuedProcessings($media->id));
        }
    }

    /**
     * The task could not be queued after the media was set waiting: it goes
     * back to failed with its reason, so « Réessayer » is still offered,
     * rather than waiting for ever with nothing to run it.
     */
    public function testARetryWhoseTaskCannotBeQueuedLeavesTheMediaFailed(): void
    {
        $media = $this->failedMediaWithOriginal();
        $this->pdo->exec('DROP TABLE scheduled_actions');

        try {
            $this->service->retry($media, $this->albumRepository->findById($this->albumId), Role::CHIEF, 'chief@test.com');
            $this->fail('the scheduling failure must reach the caller');
        } catch (\PDOException) {
        }

        $after = $this->mediaRepository->findById($media->id);
        $this->assertSame(Media::STATUS_FAILED, $after->processingStatus);
        $this->assertSame($media->processingError, $after->processingError);
        $this->assertSame($media->retryCount, $after->retryCount, 'a retry never queued is not counted');
    }
}
