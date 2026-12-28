<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery\Service;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Core\Security\UserAccountRepository;
use Minishlink\WebPush\WebPush;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\MediaRepository;
use Core\Storage\Location\StorageLocation;
use Core\Storage\Location\StorageLocationRepository;
use Modules\Gallery\Service\AlbumService;
use Modules\Gallery\Service\GalleryAccessService;
use Modules\Gallery\Api\GalleryException;
use Core\Http\UrlMetadata;
use Core\Http\UrlMetadataFetcher;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\StorageLocationService;
use Modules\Gallery\Service\StoredFileCleaner;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;
use Modules\Gallery\Service\GalleryStorageWiring;
use Core\Storage\Location\StorageLocationType;
use Core\Storage\Location\Config\LocalLocationConfig;
use Core\Storage\Location\Config\WebDavLocationConfig;
use Core\Storage\Location\Config\ObjectStorageLocationConfig;
use Modules\Gallery\Service\GalleryLocationService;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
// This class builds its doubles once (in setUp() or a shared helper) and
// hands the same ones to every test: some tests set expectations on
// them, the others only need their answers, and PHPUnit would report
// each of those as a mock with no expectation (issue #665).
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class AlbumServiceTest extends TestCase
{
    private GalleryLocationService $galleryLocationService;

    private \PDO $pdo;
    private AlbumRepository $albumRepository;
    private StorageLocationRepository $storageLocationRepository;
    private StorageLocationService $storageLocationService;
    private AlbumService $service;
    private GalleryAccessService $accessService;
    private StorageBackendFactory $storageBackendFactory;
    private SchedulerService $schedulerService;
    private UploadHandler $uploadHandler;
    private FileRepository $fileRepository;
    private StoredFileCleaner $storedFileCleaner;
    private MediaRepository $mediaRepository;
    private int $authorId;
    private int $scoutYearId;
    private int $sectionId;
    private int $locationId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);

        $this->albumRepository = GalleryTestHelper::albumRepository($this->pdo);
        $this->mediaRepository = new MediaRepository($this->pdo);
        $mediaRepository = $this->mediaRepository;
        $this->accessService = $this->createStub(GalleryAccessService::class);
        $this->accessService->method('canManageAlbum')->willReturn(true);
        // A page carrying no Open Graph tag: the shape fetch() answers then,
        // where an unconfigured double would answer [] and leave every key
        // undefined.
        $ogScraperService = $this->createStub(UrlMetadataFetcher::class);
        $ogScraperService->method('fetch')->willReturn(new UrlMetadata(null, null, null, null));
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->storageLocationRepository = new StorageLocationRepository($this->pdo, $encryption);
        $this->storageBackendFactory = $this->createMock(StorageBackendFactory::class);
        $settingService = $this->createStub(SettingService::class);
        $settingService->method('get')->willReturnCallback(fn($key, $module, $default) => $default);
        $storageWiring = GalleryStorageWiring::build(
                $this->pdo, $encryption, $settingService, sys_get_temp_dir(), $this->albumRepository
            );
        $this->storageLocationService = $storageWiring->locationService;
        $this->galleryLocationService = $storageWiring->galleryLocations;

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->authorId = (int) $this->pdo->lastInsertId();

        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}')");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
        $scoutYearService = new ScoutYearService($this->pdo);

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)');
        $stmt->execute([$branchId, 'MEUTE_A', 'Meute A']);
        $this->sectionId = (int) $this->pdo->lastInsertId();

        $this->locationId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Stockage local', new LocalLocationConfig('gallery'), null
        );

        $this->schedulerService = $this->createMock(SchedulerService::class);
        $this->fileRepository = new FileRepository($this->pdo);
        $this->uploadHandler = new UploadHandler($this->fileRepository, sys_get_temp_dir());
        $this->storedFileCleaner = new StoredFileCleaner($this->fileRepository, sys_get_temp_dir());

        $this->service = new AlbumService(
            $this->albumRepository, $mediaRepository, $this->accessService, $ogScraperService,
            $this->storageBackendFactory, $this->storageLocationRepository, $this->storageLocationService,
            $this->galleryLocationService,
            $scoutYearService, $settingService, $this->schedulerService, $this->uploadHandler,
            null, null, $this->storedFileCleaner
        );
    }

    public function testCreateLocalAlbum(): void
    {
        $album = $this->service->create(
            Album::TYPE_LOCAL, 'Camp', 'Semaine 1', '2026-07-01', $this->sectionId, null, $this->authorId, Role::CHIEF, 'chief@test.com'
        );

        $this->assertSame('Camp', $album->title);
        $this->assertSame($this->scoutYearId, $album->scoutYearId);
        $this->assertSame($this->locationId, $album->locationId);
    }

    public function testCreateAlwaysUsesTheDefaultLocationRegardlessOfHowManyExist(): void
    {
        $otherLocationId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Autre emplacement', new LocalLocationConfig('gallery2'), null
        );
        // $this->locationId (created first in setUp) stays the default —
        // creating a second location never changes that.
        $this->assertNotSame($otherLocationId, $this->locationId);

        $album = $this->service->create(Album::TYPE_LOCAL, 'Titre', null, '2026-07-01', null, null, $this->authorId, Role::CHIEF, 'chief@test.com');

        $this->assertSame($this->locationId, $album->locationId);
    }

    public function testCreateRejectsEmptyTitle(): void
    {
        $this->expectException(GalleryException::class);
        $this->service->create(Album::TYPE_LOCAL, '   ', null, '2026-07-01', null, null, $this->authorId, Role::CHIEF, 'chief@test.com');
    }

    public function testCreateRejectsInvalidType(): void
    {
        $this->expectException(GalleryException::class);
        $this->service->create('bogus', 'Titre', null, '2026-07-01', null, null, $this->authorId, Role::CHIEF, 'chief@test.com');
    }

    public function testCreateExternalAlbumRequiresAUrl(): void
    {
        $this->expectException(GalleryException::class);
        $this->service->create(Album::TYPE_EXTERNAL, 'Titre', null, '2026-07-01', null, null, $this->authorId, Role::CHIEF, 'chief@test.com');
    }

    public function testCreateExternalAlbumFetchesTitleFromOgDataWhenTitleIsBlank(): void
    {
        $ogScraperService = $this->createStub(UrlMetadataFetcher::class);
        $ogScraperService->method('fetch')->willReturn(new UrlMetadata('Album de la famille Dupont', null, 'Desc', 'https://example.com/img.jpg'));
        $settingService = $this->settingServiceAllowingEverything();
        $service = new AlbumService(
            $this->albumRepository, new MediaRepository($this->pdo), $this->accessService,
            $ogScraperService, $this->storageBackendFactory, $this->storageLocationRepository,
            $this->storageLocationService, $this->galleryLocationService, new ScoutYearService($this->pdo), $settingService, $this->schedulerService, $this->uploadHandler
        );

        $album = $service->create(Album::TYPE_EXTERNAL, '', null, '2026-07-01', null, 'https://example.com/album', $this->authorId, Role::CHIEF, 'chief@test.com');

        $this->assertSame('Album de la famille Dupont', $album->title);
        $this->assertSame('Album de la famille Dupont', $album->ogTitle);
    }

    public function testCreateExternalAlbumCachesTheOgImageLocallyInsteadOfHotlinkingIt(): void
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagejpeg($image);
        $jpegBytes = ob_get_clean();
        imagedestroy($image);

        $ogScraperService = $this->createMock(UrlMetadataFetcher::class);
        $ogScraperService->method('fetch')->willReturn(new UrlMetadata('Titre', null, 'Desc', 'https://example.com/img.jpg'));
        $ogScraperService->expects($this->once())->method('fetchImageBytes')->with('https://example.com/img.jpg')->willReturn($jpegBytes);
        $service = new AlbumService(
            $this->albumRepository, new MediaRepository($this->pdo), $this->accessService,
            $ogScraperService, $this->storageBackendFactory, $this->storageLocationRepository,
            $this->storageLocationService, $this->galleryLocationService, new ScoutYearService($this->pdo), $this->settingServiceAllowingEverything(),
            $this->schedulerService, $this->uploadHandler
        );

        $album = $service->create(Album::TYPE_EXTERNAL, 'Titre', null, '2026-07-01', null, 'https://example.com/album', $this->authorId, Role::CHIEF, 'chief@test.com');

        $this->assertNotNull($album->ogImageFileId);
        $stmt = $this->pdo->prepare('SELECT mime_type FROM files WHERE id = ?');
        $stmt->execute([$album->ogImageFileId]);
        $this->assertSame('image/jpeg', $stmt->fetchColumn());
    }

    public function testCreateExternalAlbumLeavesOgImageFileIdNullWhenTheImageDownloadFails(): void
    {
        $ogScraperService = $this->createStub(UrlMetadataFetcher::class);
        $ogScraperService->method('fetch')->willReturn(new UrlMetadata('Titre', null, 'Desc', 'https://example.com/img.jpg'));
        $ogScraperService->method('fetchImageBytes')->willReturn(null);
        $service = new AlbumService(
            $this->albumRepository, new MediaRepository($this->pdo), $this->accessService,
            $ogScraperService, $this->storageBackendFactory, $this->storageLocationRepository,
            $this->storageLocationService, $this->galleryLocationService, new ScoutYearService($this->pdo), $this->settingServiceAllowingEverything(),
            $this->schedulerService, $this->uploadHandler
        );

        $album = $service->create(Album::TYPE_EXTERNAL, 'Titre', null, '2026-07-01', null, 'https://example.com/album', $this->authorId, Role::CHIEF, 'chief@test.com');

        $this->assertNull($album->ogImageFileId);
    }

    public function testCreateExternalAlbumRequiresATitleWhenOgFetchYieldsNoTitle(): void
    {
        $ogScraperService = $this->createStub(UrlMetadataFetcher::class);
        $ogScraperService->method('fetch')->willReturn(new UrlMetadata('', null, '', ''));
        $service = new AlbumService(
            $this->albumRepository, new MediaRepository($this->pdo), $this->accessService,
            $ogScraperService, $this->storageBackendFactory, $this->storageLocationRepository,
            $this->storageLocationService, $this->galleryLocationService, new ScoutYearService($this->pdo), $this->settingServiceAllowingEverything(), $this->schedulerService, $this->uploadHandler
        );

        $this->expectException(GalleryException::class);
        $service->create(Album::TYPE_EXTERNAL, '', null, '2026-07-01', null, 'https://example.com/album', $this->authorId, Role::CHIEF, 'chief@test.com');
    }

    public function testCreateExternalAlbumKeepsAnExplicitTitleEvenWhenOgDataDiffers(): void
    {
        $ogScraperService = $this->createStub(UrlMetadataFetcher::class);
        $ogScraperService->method('fetch')->willReturn(new UrlMetadata('Titre de la page', null, '', ''));
        $service = new AlbumService(
            $this->albumRepository, new MediaRepository($this->pdo), $this->accessService,
            $ogScraperService, $this->storageBackendFactory, $this->storageLocationRepository,
            $this->storageLocationService, $this->galleryLocationService, new ScoutYearService($this->pdo), $this->settingServiceAllowingEverything(), $this->schedulerService, $this->uploadHandler
        );

        $album = $service->create(Album::TYPE_EXTERNAL, 'Mon titre à moi', null, '2026-07-01', null, 'https://example.com/album', $this->authorId, Role::CHIEF, 'chief@test.com');

        $this->assertSame('Mon titre à moi', $album->title);
    }

    public function testCreateRejectsWhenTheChiefDoesNotManageTheSection(): void
    {
        $accessService = $this->createStub(GalleryAccessService::class);
        $accessService->method('canManageAlbum')->willReturn(false);
        $service = new AlbumService(
            $this->albumRepository, new MediaRepository($this->pdo), $accessService,
            $this->createStub(UrlMetadataFetcher::class), $this->storageBackendFactory, $this->storageLocationRepository,
            $this->storageLocationService, $this->galleryLocationService, new ScoutYearService($this->pdo), $this->settingServiceAllowingEverything(), $this->schedulerService, $this->uploadHandler
        );

        $this->expectException(GalleryException::class);
        $service->create(Album::TYPE_LOCAL, 'Titre', null, '2026-07-01', $this->sectionId, null, $this->authorId, Role::CHIEF, 'chief@test.com');
    }

    public function testUpdateChangesTitle(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);

        $updated = $this->service->update($id, 'Nouveau titre', null, '2026-01-01', null, null, Role::CHIEF, 'chief@test.com');

        $this->assertSame('Nouveau titre', $updated->title);
    }

    public function testUpdateThrowsWhenAlbumDoesNotExist(): void
    {
        $this->expectException(GalleryException::class);
        $this->service->update(999999, 'Titre', null, '2026-01-01', null, null, Role::CHIEF, 'chief@test.com');
    }

    public function testDeleteRemovesTheAlbum(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->expects($this->once())->method('deletePrefix')->with((string) $id);
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $this->service->delete($id, Role::CHIEF, 'chief@test.com');

        $this->assertNull($this->albumRepository->findById($id));
    }

    public function testDeleteExternalAlbumNeverTouchesStorage(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_EXTERNAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, 'https://example.com', null, $this->authorId);
        $this->storageBackendFactory->expects($this->never())->method('create');

        $this->service->delete($id, Role::CHIEF, 'chief@test.com');

        $this->assertNull($this->albumRepository->findById($id));
    }

    public function testSetCoverRejectsMediaFromAnotherAlbum(): void
    {
        $id1 = $this->albumRepository->create(Album::TYPE_LOCAL, 'Album 1', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $id2 = $this->albumRepository->create(Album::TYPE_LOCAL, 'Album 2', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('a', 'a', 'image/jpeg', 1, 'identified')");
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();
        $mediaRepository = new MediaRepository($this->pdo);
        $mediaId = $mediaRepository->create($id2, 'photo', $fileId, 0, null);

        $this->expectException(GalleryException::class);
        $this->service->setCover($id1, $mediaId, Role::CHIEF, 'chief@test.com');
    }

    public function testCreateLocalAlbumUsesTheAutoBackfilledLocationWhenNoneExistsYet(): void
    {
        // A brand new PDO/tables with zero locations — createTestDatabase()
        // gives an independent in-memory DB so no backfill can silently
        // create one behind this test's back. create() itself must trigger
        // ensureLegacyLocationBackfilled() so a fresh/upgraded install
        // always has somewhere to put a local album's media.
        $pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($pdo);
        $stmt = $pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $authorId = (int) $pdo->lastInsertId();
        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear();
        $pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}')");

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $storageLocationRepository = new StorageLocationRepository($pdo, $encryption);
        $albumRepository = GalleryTestHelper::albumRepository($pdo);
        $storageBackendFactory = $this->createStub(StorageBackendFactory::class);
        $settingService = $this->settingServiceAllowingEverything();
        // Deliberately its OWN connection: this case is about an
        // installation with no location declared at all, which the shared
        // fixture always has.
        $storageWiring = GalleryStorageWiring::build(
            $pdo,
            $encryption,
            $settingService,
            sys_get_temp_dir(),
            $albumRepository
        );
        $storageLocationService = $storageWiring->locationService;
        $galleryLocationService = $storageWiring->galleryLocations;
        $service = new AlbumService(
            $albumRepository, new MediaRepository($pdo), $this->accessService,
            $this->createStub(UrlMetadataFetcher::class), $storageBackendFactory, $storageLocationRepository,
            $storageLocationService, $galleryLocationService, new ScoutYearService($pdo), $settingService,
            $this->schedulerService, new UploadHandler(new FileRepository($pdo), sys_get_temp_dir())
        );

        $this->assertSame([], $storageLocationRepository->findAll());

        $album = $service->create(Album::TYPE_LOCAL, 'Titre', null, '2026-07-01', null, null, $authorId, Role::CHIEF, 'chief@test.com');

        $backfilled = $storageLocationRepository->findDefault();
        $this->assertNotNull($backfilled);
        $this->assertSame($backfilled->id, $album->locationId);
    }

    /**
     * An album whose `location_id` is still null does not live nowhere: it
     * lives on the default and has not been told so. Comparing the target
     * against the raw null let « migrer vers le défaut » read as a move to
     * a DIFFERENT location, and the pass that followed found no source to
     * read from — leaving the album at 'in_progress' for ever, unavailable
     * and un-retryable, since the retry guard reads that same column.
     */
    public function testMigratingAnUnpinnedAlbumToItsOwnDefaultIsRefusedRatherThanStarted(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId
        );
        $this->storageLocationRepository->setDefault($this->locationId);
        $this->storageLocationRepository->recordCheckResult($this->locationId, true, null);

        try {
            $this->service->startMigration($id, $this->locationId, Role::CHIEF, 'chief@test.com');
            $this->fail('Migrating an album onto the location it already resolves to must be refused.');
        } catch (GalleryException $e) {
            $this->assertStringContainsString('différent', $e->getMessage());
        }

        $this->assertSame(Album::MIGRATION_NONE, $this->albumRepository->findById($id)?->migrationStatus);
    }

    public function testMigratingAnUnpinnedAlbumElsewhereFirstPinsItToItsRealSource(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId
        );
        $this->storageLocationRepository->setDefault($this->locationId);
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Ailleurs', new LocalLocationConfig('gallery2'), null
        );
        $this->storageLocationRepository->recordCheckResult($targetId, true, null);

        $this->service->startMigration($id, $targetId, Role::CHIEF, 'chief@test.com');

        $album = $this->albumRepository->findById($id);
        // Resolving wrote the source down, so the background pass has
        // somewhere to read from instead of aborting.
        $this->assertSame($this->locationId, $album?->locationId);
        $this->assertSame($targetId, $album?->migrationTargetId);
        $this->assertSame(Album::MIGRATION_IN_PROGRESS, $album?->migrationStatus);
    }

    /**
     * Two locations configured on one folder are one place (#2148): the move
     * is refused at the form, before any task is scheduled.
     */
    public function testAMoveToAnotherLocationOnTheSameFolderIsRefusedAtTheForm(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId,
            $this->authorId
        );
        $twinId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Même dossier', new LocalLocationConfig('gallery/'), null
        );
        $this->storageLocationRepository->recordCheckResult($twinId, true, null);
        $this->schedulerService->expects($this->never())->method('scheduleAfter');

        try {
            $this->service->startMigration($id, $twinId, Role::CHIEF, 'chief@test.com');
            $this->fail('A move between two locations on the same folder must be refused.');
        } catch (GalleryException $e) {
            $this->assertSame(
                'Ces deux emplacements désignent le même endroit : il n\'y a rien à déplacer.',
                $e->getMessage()
            );
        }

        $this->assertSame(Album::MIGRATION_NONE, $this->albumRepository->findById($id)?->migrationStatus);
    }

    /**
     * One WebDAV address can hold a separate space per account: two
     * locations on the same URL with different accounts are not refused at
     * the form — the task's own check asks the storages.
     */
    public function testTwoWebDavAccountsOnTheSameAddressAreNotRefusedAtTheForm(): void
    {
        $url = 'https://cloud.example.org/remote.php/dav/files/scoutmagic';
        $sourceId = $this->storageLocationRepository->create(
            StorageLocationType::WebDav, 'Compte A', new WebDavLocationConfig($url, 'compte-a'), 'secret-a'
        );
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::WebDav, 'Compte B', new WebDavLocationConfig($url, 'compte-b'), 'secret-b'
        );
        $this->storageLocationRepository->recordCheckResult($targetId, true, null);
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $sourceId,
            $this->authorId
        );

        $this->service->startMigration($id, $targetId, Role::CHIEF, 'chief@test.com');

        $this->assertSame(Album::MIGRATION_IN_PROGRESS, $this->albumRepository->findById($id)?->migrationStatus);
    }

    public function testStartMigrationSchedulesTheTaskAndMarksInProgress(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Autre emplacement', new LocalLocationConfig('gallery2'), null
        );
        $this->storageLocationRepository->recordCheckResult($targetId, true, null);

        $this->schedulerService->expects($this->once())->method('scheduleAfter')
            ->with('gallery', 'migrate_album_storage', 0, ['album_id' => $id], 'album_migration_' . $id);

        $this->service->startMigration($id, $targetId, Role::CHIEF, 'chief@test.com');

        $album = $this->albumRepository->findById($id);
        $this->assertSame(Album::MIGRATION_IN_PROGRESS, $album->migrationStatus);
        $this->assertSame($targetId, $album->migrationTargetId);
    }

    public function testADelegatedAlbumCanBeMovedByAnAdministrator(): void
    {
        // The whole reason delegated albums were made visible on the storage
        // page: they occupy a real location and somebody has to be able to
        // move them. Gallery still neither browses nor edits them.
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Photos du groupe', null, '2026-01-01', null,
            $this->scoutYearId, null, $this->locationId, $this->authorId,
            'discussion_group', 7
        );
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Autre emplacement', new LocalLocationConfig('gallery2'), null
        );
        $this->storageLocationRepository->recordCheckResult($targetId, true, null);

        $this->service->startMigration($id, $targetId, Role::SUPERADMIN, 'admin@test.com');

        $this->assertSame(Album::MIGRATION_IN_PROGRESS, $this->albumRepository->findById($id)->migrationStatus);
    }

    public function testADelegatedAlbumIsNotAChiefsToMove(): void
    {
        // Section management says nothing about an album another module owns
        // and access-controls: this is an administrator's call, and the rule
        // lives in the service rather than only in the route.
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Photos du groupe', null, '2026-01-01', null,
            $this->scoutYearId, null, $this->locationId, $this->authorId,
            'discussion_group', 7
        );
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Autre emplacement', new LocalLocationConfig('gallery2'), null
        );
        $this->storageLocationRepository->recordCheckResult($targetId, true, null);

        $this->expectException(GalleryException::class);
        $this->expectExceptionMessageMatches('/administrateur/');

        $this->service->startMigration($id, $targetId, Role::CHIEF, 'chief@test.com');
    }

    public function testADelegatedAlbumIsNeverMovedOntoAPublicUrlLocation(): void
    {
        // The invariant DelegatedAlbumService::ensureAlbum() enforces at
        // creation, enforced again at every move: migrating a group's photos
        // onto a public-prefix bucket would publish them to anyone holding
        // the URL, silently and for ever.
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Photos du groupe', null, '2026-01-01', null,
            $this->scoutYearId, null, $this->locationId, $this->authorId,
            'discussion_group', 7
        );
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::ObjectStorage, 'Bucket public', new ObjectStorageLocationConfig(
                'https://s3.test', 'eu', 'bucket', 'ak', 'custom', 'https://cdn.test'
            ), 'sk'
        );
        $this->storageLocationRepository->recordCheckResult($targetId, true, null);

        $this->expectException(GalleryException::class);
        $this->expectExceptionMessageMatches('/URL publique/');

        $this->service->startMigration($id, $targetId, Role::SUPERADMIN, 'admin@test.com');
    }

    public function testAnOrdinaryAlbumMayStillGoToAPublicUrlLocation(): void
    {
        // The restriction is about delegated albums, not about public
        // locations: an ordinary album on a CDN is a supported setup.
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null,
            $this->scoutYearId, null, $this->locationId, $this->authorId
        );
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::ObjectStorage, 'Bucket public', new ObjectStorageLocationConfig(
                'https://s3.test', 'eu', 'bucket', 'ak', 'custom', 'https://cdn.test'
            ), 'sk'
        );
        $this->storageLocationRepository->recordCheckResult($targetId, true, null);

        $this->service->startMigration($id, $targetId, Role::CHIEF, 'chief@test.com');

        $this->assertSame(Album::MIGRATION_IN_PROGRESS, $this->albumRepository->findById($id)->migrationStatus);
    }

    public function testDelegatedAlbumsAreListedForAdministrationAndNowhereElse(): void
    {
        $ordinary = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null,
            $this->scoutYearId, null, $this->locationId, $this->authorId
        );
        $delegated = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Photos du groupe', null, '2026-01-01', null,
            $this->scoutYearId, null, $this->locationId, $this->authorId,
            'discussion_group', 7
        );

        $manageIds = array_map(fn(Album $a) => $a->id, $this->service->findAllForManage());
        $adminIds = array_map(fn(Album $a) => $a->id, $this->service->findDelegatedForAdministration());

        $this->assertContains($ordinary, $manageIds);
        $this->assertNotContains($delegated, $manageIds, 'Gallery never browses or edits a delegated album.');
        $this->assertSame([$delegated], $adminIds);
    }

    public function testStartMigrationRejectsAnUnhealthyTarget(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::ObjectStorage, 'Bucket cassé', new ObjectStorageLocationConfig(
                'https://x', 'eu', 'bucket', 'ak', 'custom', null
            ), 'sk'
        );
        $this->storageLocationRepository->recordCheckResult($targetId, false, 'Connexion refusée.');

        $this->expectException(GalleryException::class);
        $this->service->startMigration($id, $targetId, Role::CHIEF, 'chief@test.com');
    }

    public function testStartMigrationRejectsTheSameLocationAsCurrent(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);

        $this->expectException(GalleryException::class);
        $this->service->startMigration($id, $this->locationId, Role::CHIEF, 'chief@test.com');
    }

    public function testStartMigrationRejectsWhenAlreadyInProgress(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Autre emplacement', new LocalLocationConfig('gallery2'), null
        );
        $this->storageLocationRepository->recordCheckResult($targetId, true, null);
        $this->albumRepository->startMigration($id, $targetId);

        $this->expectException(GalleryException::class);
        $this->service->startMigration($id, $targetId, Role::CHIEF, 'chief@test.com');
    }

    public function testStartMigrationRejectsAnExternalAlbum(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_EXTERNAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, 'https://example.com', null, $this->authorId);
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Autre emplacement', new LocalLocationConfig('gallery2'), null
        );
        $this->storageLocationRepository->recordCheckResult($targetId, true, null);

        $this->expectException(GalleryException::class);
        $this->service->startMigration($id, $targetId, Role::CHIEF, 'chief@test.com');
    }

    public function testDeleteRejectsAnAlbumMidMigration(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $this->albumRepository->startMigration($id, $this->locationId);

        $this->expectException(GalleryException::class);
        $this->service->delete($id, Role::CHIEF, 'chief@test.com');
    }

    public function testUpdateThrowsForADelegatedAlbum(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId,
            $this->authorId, 'some_owner_type', 42
        );

        $this->expectException(GalleryException::class);
        $this->service->update($id, 'Nouveau titre', null, '2026-01-01', null, null, Role::CHIEF, 'chief@test.com');
    }

    public function testDeleteThrowsForADelegatedAlbum(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId,
            $this->authorId, 'some_owner_type', 42
        );

        $this->expectException(GalleryException::class);
        $this->service->delete($id, Role::CHIEF, 'chief@test.com');
    }

    public function testSetCoverThrowsForADelegatedAlbum(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId,
            $this->authorId, 'some_owner_type', 42
        );
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('a', 'a', 'image/jpeg', 1, 'identified')");
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();
        $mediaId = (new MediaRepository($this->pdo))->create($id, 'photo', $fileId, 0, null);

        $this->expectException(GalleryException::class);
        $this->service->setCover($id, $mediaId, Role::CHIEF, 'chief@test.com');
    }

    public function testStartMigrationThrowsForADelegatedAlbum(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId,
            $this->authorId, 'some_owner_type', 42
        );
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Autre emplacement', new LocalLocationConfig('gallery2'), null
        );
        $this->storageLocationRepository->recordCheckResult($targetId, true, null);

        $this->expectException(GalleryException::class);
        $this->service->startMigration($id, $targetId, Role::CHIEF, 'chief@test.com');
    }

    private function settingServiceAllowingEverything(): SettingService
    {
        $settingService = $this->createStub(SettingService::class);
        $settingService->method('get')->willReturnCallback(fn($key, $module, $default) => $default);
        return $settingService;
    }

    /**
     * An external album's link is rendered as an ordinary href on the member
     * gallery and the member page. FILTER_VALIDATE_URL accepts
     * "javascript:alert(1)", so the scheme has to be an explicit allowlist —
     * otherwise a chief-level account can store XSS aimed at every identified
     * member.
     *
     * @dataProvider unsafeExternalUrls
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeExternalUrls')]
    public function testCreateRejectsAnExternalUrlThatIsNotHttp(string $url): void
    {
        $this->expectException(GalleryException::class);
        $this->service->create(
            Album::TYPE_EXTERNAL, 'Titre', null, '2026-07-01', null, $url, $this->authorId, Role::CHIEF, 'chief@test.com'
        );
    }

    /**
     * @dataProvider unsafeExternalUrls
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeExternalUrls')]
    public function testUpdateRejectsAnExternalUrlThatIsNotHttp(string $url): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_EXTERNAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, 'https://example.com/album', null, $this->authorId
        );

        $this->expectException(GalleryException::class);
        $this->service->update($id, 'Titre', null, '2026-01-01', null, $url, Role::CHIEF, 'chief@test.com');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeExternalUrls(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'javascript with newline' => ["java\nscript:alert(1)"],
            'data url' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='],
            'file' => ['file:///etc/passwd'],
            'vbscript' => ['vbscript:msgbox(1)'],
            'scheme-relative' => ['//evil.example/album'],
            'no scheme at all' => ['evil.example/album'],
            'scheme without host' => ['https:///album'],
        ];
    }

    public function testCreateKeepsAValidHttpsExternalUrl(): void
    {
        $album = $this->service->create(
            Album::TYPE_EXTERNAL, 'Titre', null, '2026-07-01', null, '  https://photos.example.org/album  ',
            $this->authorId, Role::CHIEF, 'chief@test.com'
        );

        $this->assertSame('https://photos.example.org/album', $album->externalUrl);
    }

    public function testCreateAcceptsAPlainHttpExternalUrl(): void
    {
        $album = $this->service->create(
            Album::TYPE_EXTERNAL, 'Titre', null, '2026-07-01', null, 'http://photos.example.org/album',
            $this->authorId, Role::CHIEF, 'chief@test.com'
        );

        $this->assertSame('http://photos.example.org/album', $album->externalUrl);
    }

    /**
     * A local album has no link of its own — one posted on the side must not
     * be persisted.
     */
    public function testCreateDropsAnExternalUrlPostedForALocalAlbum(): void
    {
        $album = $this->service->create(
            Album::TYPE_LOCAL, 'Camp', null, '2026-07-01', null, 'javascript:alert(1)',
            $this->authorId, Role::CHIEF, 'chief@test.com'
        );

        $this->assertNull($album->externalUrl);
    }

    public function testCreateRejectsAnOverLongTitle(): void
    {
        $this->expectException(GalleryException::class);
        $this->expectExceptionMessageMatches('/255/');
        $this->service->create(
            Album::TYPE_LOCAL, str_repeat('a', 256), null, '2026-07-01', null, null, $this->authorId, Role::CHIEF, 'chief@test.com'
        );
    }

    public function testCreateRejectsAnOverLongSubtitle(): void
    {
        $this->expectException(GalleryException::class);
        $this->service->create(
            Album::TYPE_LOCAL, 'Camp', str_repeat('b', 256), '2026-07-01', null, null, $this->authorId, Role::CHIEF, 'chief@test.com'
        );
    }

    public function testCreateRejectsAnOverLongExternalUrl(): void
    {
        $this->expectException(GalleryException::class);
        $this->service->create(
            Album::TYPE_EXTERNAL, 'Titre', null, '2026-07-01', null, 'https://example.org/' . str_repeat('c', 500),
            $this->authorId, Role::CHIEF, 'chief@test.com'
        );
    }

    public function testUpdateRejectsAnOverLongTitle(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId
        );

        $this->expectException(GalleryException::class);
        $this->service->update($id, str_repeat('a', 256), null, '2026-01-01', null, null, Role::CHIEF, 'chief@test.com');
    }

    /**
     * A scraped title is third-party text of unbounded length; truncating it
     * beats a PDOException on a VARCHAR(255) column, and the chief never
     * typed it in the first place.
     */
    public function testAnOverLongScrapedTitleIsTruncatedRatherThanRejected(): void
    {
        $longImageUrl = 'https://example.com/' . str_repeat('d', 600) . '.jpg';
        $ogScraperService = $this->createMock(UrlMetadataFetcher::class);
        $ogScraperService->method('fetch')->willReturn(new UrlMetadata(str_repeat('é', 400), null, 'Desc', $longImageUrl));
        // The image download must be attempted with the FULL url, never the
        // clipped one — a truncated url fetches nothing.
        $ogScraperService->expects($this->once())->method('fetchImageBytes')->with($longImageUrl)->willReturn(null);
        $service = $this->serviceWithScraper($ogScraperService);

        $album = $service->create(
            Album::TYPE_EXTERNAL, '', null, '2026-07-01', null, 'https://example.com/album', $this->authorId, Role::CHIEF, 'chief@test.com'
        );

        $this->assertSame(255, mb_strlen($album->title));
        $this->assertSame(255, mb_strlen((string) $album->ogTitle));
        $this->assertSame(500, mb_strlen((string) $album->ogImageUrl));
    }

    public function testSetCoverIsRejectedWhileTheAlbumIsMigrating(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId
        );
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('cover', 'a', 'image/jpeg', 1, 'identified')");
        $stmt->execute();
        $mediaId = $this->mediaRepository->create($id, 'photo', (int) $this->pdo->lastInsertId(), 0, null);
        $this->albumRepository->startMigration($id, $this->locationId);

        $this->expectException(GalleryException::class);
        $this->expectExceptionMessageMatches('/migration/i');
        $this->service->setCover($id, $mediaId, Role::CHIEF, 'chief@test.com');
    }

    /**
     * Deleting an album removed its renditions from the storage backend but
     * never the staging originals behind its media rows, nor the cached
     * og:image of an external album — both survived indefinitely.
     */
    public function testDeleteAlsoRemovesEveryMediaOriginal(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId
        );
        $fileIds = [];
        foreach (['one', 'two'] as $name) {
            $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute(["gallery/{$id}/orig/{$name}.jpg", "{$name}.jpg", 'image/jpeg', 10, 'identified']);
            $fileId = (int) $this->pdo->lastInsertId();
            $fileIds[] = $fileId;
            $this->mediaRepository->create($id, 'photo', $fileId, 0, null);
        }
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $this->service->delete($id, Role::CHIEF, 'chief@test.com');

        $this->assertSame([], $this->mediaRepository->findByAlbumId($id));
        foreach ($fileIds as $fileId) {
            $this->assertNull($this->fileRepository->findById($fileId), 'original file row still present');
        }
    }

    public function testDeleteAlsoRemovesTheCachedOgImageOfAnExternalAlbum(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute(['gallery/9/og/cover.jpg', 'og_image', 'image/jpeg', 10, 'identified']);
        $ogFileId = (int) $this->pdo->lastInsertId();
        $id = $this->albumRepository->create(
            Album::TYPE_EXTERNAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, 'https://example.com/album', null, $this->authorId
        );
        $this->albumRepository->updateOgMetadata($id, 'Titre', 'Desc', 'https://example.com/img.jpg', $ogFileId);

        $this->service->delete($id, Role::CHIEF, 'chief@test.com');

        $this->assertNull($this->fileRepository->findById($ogFileId));
    }

    /**
     * Every "Rafraîchir l'aperçu" click cached a new og:image and abandoned
     * the previous one.
     */
    public function testRefreshOgDiscardsThePreviousCachedImage(): void
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagejpeg($image);
        $jpegBytes = (string) ob_get_clean();
        imagedestroy($image);

        $ogScraperService = $this->createStub(UrlMetadataFetcher::class);
        $ogScraperService->method('fetch')->willReturn(new UrlMetadata('Titre', null, 'Desc', 'https://example.com/img.jpg'));
        $ogScraperService->method('fetchImageBytes')->willReturn($jpegBytes);
        $service = $this->serviceWithScraper($ogScraperService);

        $album = $service->create(
            Album::TYPE_EXTERNAL, 'Titre', null, '2026-07-01', null, 'https://example.com/album', $this->authorId, Role::CHIEF, 'chief@test.com'
        );
        $firstFileId = $album->ogImageFileId;
        $this->assertNotNull($firstFileId);

        $refreshed = $service->refreshOg($album->id, Role::CHIEF, 'chief@test.com');

        $this->assertNotSame($firstFileId, $refreshed->ogImageFileId);
        $this->assertNull($this->fileRepository->findById($firstFileId), 'superseded og image still present');
        $this->assertNotNull($this->fileRepository->findById((int) $refreshed->ogImageFileId));
    }

    private function serviceWithScraper(UrlMetadataFetcher $ogScraperService): AlbumService
    {
        return new AlbumService(
            $this->albumRepository, $this->mediaRepository, $this->accessService, $ogScraperService,
            $this->storageBackendFactory, $this->storageLocationRepository, $this->storageLocationService,
            $this->galleryLocationService,
            new ScoutYearService($this->pdo), $this->settingServiceAllowingEverything(), $this->schedulerService,
            $this->uploadHandler, null, null, $this->storedFileCleaner
        );
    }

    public function testCreateDispatchesAlbumPublishedToEveryAccountExceptTheAuthor(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $userAccountRepository = new UserAccountRepository($this->pdo, $encryption);
        $notificationRepository = new NotificationRepository($this->pdo, $encryption);
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $notificationService = new NotificationService(
            $notificationRepository,
            new PushSubscriptionRepository($this->pdo, $encryption),
            new NotificationPreferenceRepository($this->pdo),
            $this->createStub(WebPush::class),
            $settingService,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $userAccountRepository
        );
        $notificationService->registerModuleTypes('gallery', [[
            'id' => 'gallery.album_published', 'label' => 'Nouvel album', 'description' => 'd',
            'group' => 'Galerie', 'role_min' => 'identified',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
        ]]);

        $other = $userAccountRepository->create('other-member@test.com')->id;
        $outsider = $userAccountRepository->create('outsider@test.com')->id;
        // #223: the audience of a SECTION album is that section's members
        // and the cadres — the very people GalleryController::isVisible()
        // lets open it. It used to be every account of the unit, so the
        // album's title reached notification centres whose owners then got
        // a 403 on the link.
        $this->memberOfTheSection($userAccountRepository, 'other-member@test.com');
        // The author's own account was created straight in setUp() with a
        // literal blind index, so it is joined on that.
        $this->memberOfTheSectionByBlindIndex('idx');

        $service = new AlbumService(
            $this->albumRepository, new MediaRepository($this->pdo), $this->accessService, $this->createStub(UrlMetadataFetcher::class),
            $this->storageBackendFactory, $this->storageLocationRepository, $this->storageLocationService,
            $this->galleryLocationService,
            new ScoutYearService($this->pdo), $this->settingServiceAllowingEverything(), $this->schedulerService, $this->uploadHandler,
            $notificationService, $userAccountRepository, null, null,
            new \Core\Member\SectionAccountRepository($this->pdo)
        );

        $album = $service->create(
            Album::TYPE_LOCAL, 'Camp', null, '2026-07-01', $this->sectionId, null, $this->authorId, Role::CHIEF, 'chief@test.com'
        );

        $authorNotifications = $notificationRepository->findByUserAccountId($this->authorId);
        $otherNotifications = $notificationRepository->findByUserAccountId($other);
        $this->assertCount(1, $authorNotifications); // row created, just no push (actor exclusion)
        $this->assertCount(1, $otherNotifications);
        $this->assertSame('gallery.album_published', $otherNotifications[0]->typeId);
        $this->assertSame($album->title, $otherNotifications[0]->body);
        $this->assertSame(
            [],
            $notificationRepository->findByUserAccountId($outsider),
            "an account outside the section was told about an album it cannot open",
        );
    }

    /**
     * @return array{0: AlbumService, 1: NotificationRepository, 2: UserAccountRepository}
     */
    private function publishingService(bool $withSectionResolver = true, ?int $publicYearId = null): array
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new UserAccountRepository($this->pdo, $encryption);
        $notifications = new NotificationRepository($this->pdo, $encryption);
        $notificationService = new NotificationService(
            $notifications,
            new PushSubscriptionRepository($this->pdo, $encryption),
            new NotificationPreferenceRepository($this->pdo),
            $this->createStub(WebPush::class),
            new SettingService(new SettingRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $accounts
        );
        $notificationService->registerModuleTypes('gallery', [[
            'id' => 'gallery.album_published', 'label' => 'Nouvel album', 'description' => 'd',
            'group' => 'Galerie', 'role_min' => 'identified',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
        ]]);

        $service = new AlbumService(
            $this->albumRepository, new MediaRepository($this->pdo), $this->accessService, $this->createStub(UrlMetadataFetcher::class),
            $this->storageBackendFactory, $this->storageLocationRepository, $this->storageLocationService,
            $this->galleryLocationService,
            new ScoutYearService($this->pdo), $this->settingServiceAllowingEverything(), $this->schedulerService, $this->uploadHandler,
            $notificationService, $accounts, null, null,
            $withSectionResolver ? new \Core\Member\SectionAccountRepository($this->pdo) : null,
            $this->authorizationYears($publicYearId)
        );

        return [$service, $notifications, $accounts];
    }

    /** The authorization years as the site resolves them, the public year optionally set by an administrator. */
    private function authorizationYears(?int $publicYearId): \Core\ScoutYear\AuthorizationYearService
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register(
            \Core\ScoutYear\ScoutYearResolver::SETTING_PUBLIC_YEAR,
            '0',
            'number',
            'Public',
            'Public year id',
            null,
            '^[0-9]+$',
            null,
            false
        );
        if ($publicYearId !== null) {
            $settings->setInternal(\Core\ScoutYear\ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $publicYearId);
        }

        return new \Core\ScoutYear\AuthorizationYearService(new ScoutYearService($this->pdo), $settings);
    }

    private function newSection(string $code, string $name): int
    {
        $branch = $this->pdo->prepare('SELECT id FROM age_branches LIMIT 1');
        $branch->execute();
        $branchId = (int) $branch->fetchColumn();
        $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)')->execute([$branchId, $code, $name]);

        return (int) $this->pdo->lastInsertId();
    }

    /** A member of $sectionId holding $role, whose Desk address is $email. */
    private function memberHolding(string $email, int $sectionId, string $role = 'identified', ?int $yearId = null): int
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute(['T' . uniqid()]);
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
             email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId, $yearId ?? $this->scoutYearId,
            $encryption->encrypt('Prénom', 'member_years.first_name'),
            $encryption->encrypt('Nom', 'member_years.last_name'),
            $encryption->encrypt($email, 'member_years.email'),
            $encryption->blindIndex(strtolower($email), 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT OR IGNORE INTO functions (desk_code, label, role, confirmed) VALUES (?, ?, ?, 1)')
            ->execute(['R_' . $role, $role, $role]);
        $function = $this->pdo->prepare('SELECT id FROM functions WHERE desk_code = ?');
        $function->execute(['R_' . $role]);
        $functionId = (int) $function->fetchColumn();
        $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, ?, ?)')
            ->execute([$memberYearId, $functionId, $sectionId]);

        return $memberId;
    }

    private function publish(AlbumService $service, ?int $sectionId, string $date = '2026-07-01'): void
    {
        $service->create(Album::TYPE_LOCAL, 'Camp', null, $date, $sectionId, null, $this->authorId, Role::CHIEF, 'chief@test.com');
    }

    /**
     * Issue #1348. A section's album is announced to the accounts personally
     * linked to the section — not to the cadres and super-administrators the
     * old audience added to EVERY section, which put « Nouvel album » in the
     * notification centre of an administrator who is the parent of children
     * in other sections.
     */
    public function testASectionAlbumIsAnnouncedToTheLinkedAccountsAndNotToTheRolesOfOtherSections(): void
    {
        [$service, $notifications, $accounts] = $this->publishingService();
        $seeonee = $this->newSection('SEE', 'Seeonee');
        $parent = $accounts->create('parent@test.com')->id;
        $this->memberHolding('parent@test.com', $this->sectionId);
        // The reported account: an administrator, parent in ANOTHER section.
        $adminParent = $accounts->create('admin-parent@test.com')->id;
        $this->memberHolding('admin-parent@test.com', $seeonee);
        $this->memberHolding('admin-parent@test.com', $seeonee, 'admin');
        $chiefElsewhere = $accounts->create('chief-elsewhere@test.com')->id;
        $this->memberHolding('chief-elsewhere@test.com', $seeonee, 'chief');
        $super = $accounts->create('super@test.com')->id;
        $this->pdo->prepare('UPDATE user_accounts SET is_super_admin = 1 WHERE id = ?')->execute([$super]);

        $this->publish($service, $this->sectionId);

        $this->assertCount(1, $notifications->findByUserAccountId($parent));
        foreach ([$adminParent, $chiefElsewhere, $super] as $notTold) {
            $this->assertSame([], $notifications->findByUserAccountId($notTold), "account {$notTold}");
        }
    }

    /** A chef of the section is linked like anybody else: they hold a function in it. */
    public function testALinkedChiefIsTold(): void
    {
        [$service, $notifications, $accounts] = $this->publishingService();
        $chief = $accounts->create('chief@test.com')->id;
        $this->memberHolding('chief@test.com', $this->sectionId, 'chief');

        $this->publish($service, $this->sectionId);

        $this->assertCount(1, $notifications->findByUserAccountId($chief));
    }

    public function testAConfirmedSecondaryAddressIsToldAndSeveralChildrenGiveOneNotification(): void
    {
        [$service, $notifications, $accounts] = $this->publishingService();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $teen = $accounts->create('teen@test.com')->id;
        $pending = $accounts->create('pending@test.com')->id;
        $child = $this->memberHolding('family@test.com', $this->sectionId);
        $emails = new \Core\Member\MemberEmailRepository($this->pdo, $encryption);
        $emails->create($child, 'teen@test.com', \Core\Member\MemberEmail::SOURCE_MANUAL, \Core\Member\MemberEmail::STATUS_VALID, null, null);
        $emails->create($child, 'pending@test.com', \Core\Member\MemberEmail::SOURCE_MANUAL, \Core\Member\MemberEmail::STATUS_PENDING, null, null);
        $twins = $accounts->create('twins@test.com')->id;
        $this->memberHolding('twins@test.com', $this->sectionId);
        $this->memberHolding('twins@test.com', $this->sectionId);

        $this->publish($service, $this->sectionId);

        $this->assertCount(1, $notifications->findByUserAccountId($teen));
        $this->assertSame([], $notifications->findByUserAccountId($pending), 'a pending address links nobody');
        $this->assertCount(1, $notifications->findByUserAccountId($twins));
    }

    /**
     * Access control stays the gallery's: a member opens only the albums of the
     * current and the previous year (AlbumVisibility), so a parent is not
     * announced an album the page would refuse them — while a linked chef,
     * who sees every year, is.
     */
    public function testAnAlbumOlderThanThePreviousYearIsNotAnnouncedToParents(): void
    {
        [$service, $notifications, $accounts] = $this->publishingService();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2019-2020', '2019-09-01', '2020-08-31')");
        $oldYear = (int) $this->pdo->lastInsertId();
        // The previous year is the one just before the current in the list: a
        // year in between keeps 2019-2020 out of the period a member may open.
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2024-2025', '2024-09-01', '2025-08-31')");
        // Linked in the album's own year, as the audience is resolved for it.
        $parent = $accounts->create('parent@test.com')->id;
        $this->memberHolding('parent@test.com', $this->sectionId, 'identified', $oldYear);
        $chief = $accounts->create('chief@test.com')->id;
        $this->memberHolding('chief@test.com', $this->sectionId, 'chief', $oldYear);
        // …and still a chef today, which is what lets them open every year.
        $this->memberHolding('chief@test.com', $this->sectionId, 'chief');

        // Filed in 2019-2020 — long before the previous year.
        $this->publish($service, $this->sectionId, '2019-11-15');

        $this->assertSame([], $notifications->findByUserAccountId($parent), 'the page would answer 403');
        $this->assertCount(1, $notifications->findByUserAccountId($chief));
    }

    /** Review of #1379: a linked chef reached by a secondary address still opens, and is told of, an old album. */
    public function testAnOldAlbumIsAnnouncedToALinkedChiefReachedBySecondaryAddress(): void
    {
        [$service, $notifications, $accounts] = $this->publishingService();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2019-2020', '2019-09-01', '2020-08-31')");
        $oldYear = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2024-2025', '2024-09-01', '2025-08-31')");
        $chief = $accounts->create('chief-login@test.com')->id;
        $oldMember = $this->memberHolding('family@test.com', $this->sectionId, 'chief', $oldYear);
        $currentMember = $this->memberHolding('family@test.com', $this->sectionId, 'chief');
        $emails = new \Core\Member\MemberEmailRepository($this->pdo, $encryption);
        foreach ([$oldMember, $currentMember] as $memberId) {
            $emails->create($memberId, 'chief-login@test.com', \Core\Member\MemberEmail::SOURCE_MANUAL, \Core\Member\MemberEmail::STATUS_VALID, null, null);
        }

        $this->publish($service, $this->sectionId, '2019-11-15');

        $this->assertCount(1, $notifications->findByUserAccountId($chief));
    }

    /**
     * Review of #1379: the album's age window says WHICH albums are old, not
     * who may open them. A chef of the PREVIOUS year only is a parent today —
     * the page would answer 403 — so is not told; a chef of the current year is.
     */
    public function testAnOldAlbumIsNotAnnouncedToAFormerChiefOfThePreviousYear(): void
    {
        [$service, $notifications, $accounts] = $this->publishingService();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2019-2020', '2019-09-01', '2020-08-31')");
        $oldYear = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2024-2025', '2024-09-01', '2025-08-31')");
        $previousYear = (int) $this->pdo->lastInsertId();
        $former = $accounts->create('former@test.com')->id;
        $this->memberHolding('former@test.com', $this->sectionId, 'identified', $oldYear);
        $this->memberHolding('former@test.com', $this->sectionId, 'chief', $previousYear);
        $current = $accounts->create('current@test.com')->id;
        $this->memberHolding('current@test.com', $this->sectionId, 'identified', $oldYear);
        $this->memberHolding('current@test.com', $this->sectionId, 'chief');

        $this->publish($service, $this->sectionId, '2019-11-15');

        $this->assertSame([], $notifications->findByUserAccountId($former), 'a chef of last year is a parent today');
        $this->assertCount(1, $notifications->findByUserAccountId($current));
    }

    /**
     * Review of #1379, the narrow case: an administrator advanced the public
     * year before 1 September, so the date-computed year is no longer one the
     * roles are resolved over. A chef of THAT year only is a parent as far as
     * the gallery page goes — it would answer 403 — so is not told; a chef of
     * the public year is.
     */
    public function testAnOldAlbumFollowsTheAuthorizationYearsWhenThePublicYearWasAdvancedEarly(): void
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2019-2020', '2019-09-01', '2020-08-31')");
        $oldYear = (int) $this->pdo->lastInsertId();
        // A year in between, so that 2019-2020 is not « the previous year ».
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2024-2025', '2024-09-01', '2025-08-31')");
        $nextLabel = ScoutYearService::labelForDate(new \DateTimeImmutable('+1 year'));
        $stmt = $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)');
        $stmt->execute([$nextLabel, substr($nextLabel, 0, 4) . '-09-01', substr($nextLabel, 5, 4) . '-08-31']);
        $publicYear = (int) $this->pdo->lastInsertId();
        [$service, $notifications, $accounts] = $this->publishingService(true, $publicYear);

        $dateYearChief = $accounts->create('date-year@test.com')->id;
        $this->memberHolding('date-year@test.com', $this->sectionId, 'identified', $oldYear);
        $this->memberHolding('date-year@test.com', $this->sectionId, 'chief');
        $publicYearChief = $accounts->create('public-year@test.com')->id;
        $this->memberHolding('public-year@test.com', $this->sectionId, 'identified', $oldYear);
        $this->memberHolding('public-year@test.com', $this->sectionId, 'chief', $publicYear);

        $this->publish($service, $this->sectionId, '2019-11-15');

        $this->assertSame([], $notifications->findByUserAccountId($dateYearChief));
        $this->assertCount(1, $notifications->findByUserAccountId($publicYearChief));
    }

    /**
     * Review of #1379: the age rule is the gallery's, not the section's. A
     * unit-wide album outside the current and the previous scout year is
     * refused to a parent just the same, so its title is not announced to
     * every account — only to the cadres, who see every year.
     */
    public function testAnOldAlbumWithoutASectionIsAnnouncedOnlyToTheCadres(): void
    {
        [$service, $notifications, $accounts] = $this->publishingService();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2019-2020', '2019-09-01', '2020-08-31')");
        // A year in between, so that 2019-2020 is not « the previous year ».
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2024-2025', '2024-09-01', '2025-08-31')");
        $parent = $accounts->create('parent@test.com')->id;
        $this->memberHolding('parent@test.com', $this->sectionId);
        $unlinked = $accounts->create('unlinked@test.com')->id;
        $chief = $accounts->create('chief-now@test.com')->id;
        $this->memberHolding('chief-now@test.com', $this->sectionId, 'chief');

        $this->publish($service, null, '2019-11-15');

        $this->assertSame([], $notifications->findByUserAccountId($parent), 'the page would answer 403');
        $this->assertSame([], $notifications->findByUserAccountId($unlinked));
        $this->assertCount(1, $notifications->findByUserAccountId($chief));
    }

    /** Without the resolver the cadres cannot be named: an old unit-wide album tells nobody, never everybody. */
    public function testAnOldAlbumWithoutASectionTellsNobodyWithoutTheResolver(): void
    {
        [$service, $notifications, $accounts] = $this->publishingService(false);
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2019-2020', '2019-09-01', '2020-08-31')");
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2024-2025', '2024-09-01', '2025-08-31')");
        $parent = $accounts->create('parent@test.com')->id;

        $this->publish($service, null, '2019-11-15');

        $this->assertSame([], $notifications->findByUserAccountId($parent));
    }

    /** A unit-wide album keeps its audience: every account. */
    public function testAnAlbumWithoutASectionIsStillAnnouncedToTheWholeUnit(): void
    {
        [$service, $notifications, $accounts] = $this->publishingService();
        $parent = $accounts->create('parent@test.com')->id;
        $unlinked = $accounts->create('unlinked@test.com')->id;

        $this->publish($service, null);

        $this->assertCount(1, $notifications->findByUserAccountId($parent));
        $this->assertCount(1, $notifications->findByUserAccountId($unlinked));
    }

    /** Without the resolver a section album tells nobody, never a wider audience. */
    public function testASectionAlbumWithoutTheResolverTellsNobody(): void
    {
        [$service, $notifications, $accounts] = $this->publishingService(false);
        $parent = $accounts->create('parent@test.com')->id;
        $this->memberHolding('parent@test.com', $this->sectionId);

        $this->publish($service, $this->sectionId);

        $this->assertSame([], $notifications->findByUserAccountId($parent));
    }

    /**
     * #235. `create()` filed every album in the date-computed public year:
     * not the chief's preview, not their staff year, not even the album's
     * own date. An album « of » November 2024, created in a preview of
     * 2024-2025, landed in 2026-2027 — invisible from the year the chief
     * believed they were filling.
     */
    public function testAnAlbumIsFiledInTheYearItsOwnDateFallsIn(): void
    {
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date)"
            . " VALUES ('2024-2025', '2024-09-01', '2025-08-31')"
        );
        $pastYearId = (int) $this->pdo->lastInsertId();

        $album = $this->service->create(
            Album::TYPE_LOCAL,
            'Camp 2024',
            null,
            '2024-11-15',
            $this->sectionId,
            null,
            $this->authorId,
            Role::CHIEF,
            'chief@test.com'
        );

        $this->assertSame($pastYearId, $this->albumRepository->findById($album->id)?->scoutYearId);
    }

    /**
     * And when the album's date names no year this installation knows, the
     * year the chief is working in — their preview or their staff year —
     * rather than the public one.
     */
    public function testAnAlbumOfAnUnknownYearFallsBackOnTheYearTheChiefIsWorkingIn(): void
    {
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date)"
            . " VALUES ('2019-2020', '2019-09-01', '2020-08-31')"
        );
        $previewYearId = (int) $this->pdo->lastInsertId();

        $album = $this->service->create(
            Album::TYPE_LOCAL,
            'Album sans année connue',
            null,
            '2015-11-15',
            $this->sectionId,
            null,
            $this->authorId,
            Role::CHIEF,
            'chief@test.com',
            $previewYearId
        );

        $this->assertSame($previewYearId, $this->albumRepository->findById($album->id)?->scoutYearId);
    }

    /**
     * Makes $email a member of the album's section, which is what puts its
     * account in that album's audience.
     */
    private function memberOfTheSection(UserAccountRepository $accounts, string $email): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->memberOfTheSectionByBlindIndex($encryption->blindIndex($email, 'email'));
    }

    /** @see self::memberOfTheSection() */
    private function memberOfTheSectionByBlindIndex(string $blindIndex): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute(['T' . uniqid()]);
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                 email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId,
            $this->scoutYearId,
            $encryption->encrypt('Prénom', 'member_years.first_name'),
            $encryption->encrypt('Nom', 'member_years.last_name'),
            $encryption->encrypt('membre@test.example', 'member_years.email'),
            $blindIndex,
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('MEMBRE" . uniqid() . "', 'Membre', 'identified', 1)");
        $functionId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, ?, ?)'
        );
        $stmt->execute([$memberYearId, $functionId, $this->sectionId]);
    }
}
