<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Http\Request;
use Core\Import\MemberYearRepository;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Gallery\Controller\GalleryController;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\MediaRepository;
use Core\Storage\Location\StorageLocation;
use Core\Storage\Location\StorageLocationRepository;
use Modules\Gallery\Api\DelegatedAlbumAccessChecker;
use Modules\Gallery\Api\DelegatedMediaAccessChecker;
use Modules\Gallery\Service\AlbumService;
use Modules\Gallery\Service\DelegatedAlbumAccessRegistry;
use Modules\Gallery\Service\FfmpegAvailability;
use Modules\Gallery\Service\GalleryAccessService;
use Modules\Gallery\Service\MediaService;
use Modules\Gallery\Service\ZipDownloadLimiter;
use Modules\Gallery\Repository\ZipDownloadRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Http\UrlMetadataFetcher;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\StorageLocationService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;
use Tests\TestTwig;
use Twig\Environment;
use Modules\Gallery\Service\GalleryStorageWiring;
use Core\Storage\Location\StorageLocationType;
use Core\Storage\Location\Config\LocalLocationConfig;
use Core\Storage\Location\Config\ObjectStorageLocationConfig;
use Core\Storage\Location\Config\WebDavLocationConfig;
use Core\Storage\Location\Backend\WebDavBackend;
use Core\Storage\Location\Backend\WebDav\WebDavClient;
use Tests\Core\Storage\Location\Backend\WebDav\FakeWebDavServer;
use Modules\Gallery\Service\GalleryLocationService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class GalleryControllerTest extends TestCase
{
    private GalleryLocationService $galleryLocationService;

    private \PDO $pdo;
    private GalleryController $controller;
    private AlbumRepository $albumRepository;
    private MediaRepository $mediaRepository;
    private MediaService $mediaService;
    private AlbumService $albumService;
    private StorageBackendFactory $storageBackendFactory;
    private StorageLocationService $storageLocationService;
    private StorageLocationRepository $storageLocationRepository;
    private Environment $twig;
    private MemberService $memberService;
    private SectionService $sectionService;
    private ScoutYearService $scoutYearService;
    private int $authorId;
    private int $scoutYearId;
    private int $sectionId;
    private int $locationId;
    private ZipDownloadLimiter $zipDownloadLimiter;
    private JournalService $journalService;

    protected function setUp(): void
    {
        $this->spoolsBefore = glob(sys_get_temp_dir() . '/' . \Modules\Gallery\Service\MediaSpool::PREFIX . '*') ?: [];
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $this->albumRepository = GalleryTestHelper::albumRepository($this->pdo);
        $this->mediaRepository = new MediaRepository($this->pdo);
        $memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $this->sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, $memberBadgeRepository)
);
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $this->memberService = new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $encryption)
);
        $this->scoutYearService = new ScoutYearService($this->pdo);
        $settingService = $this->createStub(SettingService::class);
        $settingService->method('get')->willReturnCallback(fn($key, $module, $default) => $default);

        $accessService = new GalleryAccessService($this->memberService, $this->sectionService, $this->scoutYearService);
        $this->storageLocationRepository = new StorageLocationRepository($this->pdo, $encryption);
        $this->storageBackendFactory = $this->createStub(StorageBackendFactory::class);
        $storageWiring = GalleryStorageWiring::build(
                $this->pdo, $encryption, $settingService, sys_get_temp_dir(), $this->albumRepository
            );
        $this->storageLocationService = $storageWiring->locationService;
        $this->galleryLocationService = $storageWiring->galleryLocations;

        $uploadHandler = new UploadHandler(new FileRepository($this->pdo), sys_get_temp_dir());
        $this->albumService = new AlbumService(
            $this->albumRepository, $this->mediaRepository, $accessService, $this->createStub(UrlMetadataFetcher::class),
            $this->storageBackendFactory, $this->storageLocationRepository, $this->storageLocationService, $this->galleryLocationService, $this->scoutYearService, $settingService,
            $this->createStub(SchedulerService::class), $uploadHandler
        );
        $this->mediaService = new MediaService(
            $this->mediaRepository, $this->albumRepository, $uploadHandler, new SchedulerService(new SchedulerRepository($this->pdo)),
            $settingService, $accessService, $this->storageBackendFactory, $this->galleryLocationService, $this->createStub(FfmpegAvailability::class)
        );

        $this->locationId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Stockage local', new LocalLocationConfig('gallery'), null
        );

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)');
        $stmt->execute([$branchId, 'MEUTE_A', 'Meute A']);
        $this->sectionId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->authorId = (int) $this->pdo->lastInsertId();

        $moduleViews = dirname(__DIR__, 4) . '/modules/gallery/views';
        $this->twig = TestTwig::create(['gallery' => $moduleViews]);
        $this->twig->addGlobal('site_name', 'Test');
        $this->twig->addGlobal('is_authenticated', true);
        $this->twig->addGlobal('current_user_role', 'identified');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('cookie_consent_given', true);
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('csp_nonce', 'test-nonce');

        $this->zipDownloadLimiter = new ZipDownloadLimiter(new ZipDownloadRepository($this->pdo));
        $this->journalService = new JournalService(new JournalRepository($this->pdo));

        $this->controller = new GalleryController(
            $this->twig, $this->albumService, $this->mediaService, $this->mediaRepository, $this->memberService,
            $this->sectionService, $this->scoutYearService, $this->storageBackendFactory, $this->storageLocationService,
            $this->galleryLocationService, $this->zipDownloadLimiter, $this->journalService
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'member@test.be', 'identified');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        // The working files a response would delete once sent (#2148): no
        // response is sent here, so the test removes what it made.
        foreach (glob(sys_get_temp_dir() . '/' . \Modules\Gallery\Service\MediaSpool::PREFIX . '*') ?: [] as $file) {
            if (!in_array($file, $this->spoolsBefore, true)) {
                @unlink($file);
            }
        }
    }

    /** @var string[] working files already there before this test */
    private array $spoolsBefore = [];

    private function createLocalAlbum(?int $sectionId = null): int
    {
        return $this->albumRepository->create(Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', $sectionId, $this->scoutYearId, null, $this->locationId, $this->authorId);
    }

    private function createDelegatedAlbum(int $locationId): int
    {
        return $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Album délégué', null, '2026-01-01', null, $this->scoutYearId, null, $locationId,
            $this->authorId, 'some_owner_type', 42
        );
    }

    /**
     * The serving-time guard must be asked of the LOCATION, never of one
     * backend's own fields.
     *
     * SECURITY.md requires this re-check because the invariant is only
     * enforced at album creation otherwise. It was written as « is this an
     * S3 configuration carrying a public prefix », which answers « no »
     * for every kind of storage that did not exist when it was written —
     * and answering « no » here hands out the bytes. This test stands in
     * for that future kind: a location whose configuration says it serves
     * publicly, and which is nothing the controller has heard of.
     */
    public function testServeMediaRefusesADelegatedAlbumOnAnyLocationThatSaysItServesPublicly(): void
    {
        $locationId = $this->createPrivateS3Location();
        $albumId = $this->createDelegatedAlbum($locationId);
        $mediaId = $this->createDoneMedia($albumId);

        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->expects($this->never())->method('directUrl');
        $backend->expects($this->never())->method('get');
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $galleryLocations = $this->createStub(GalleryLocationService::class);
        $galleryLocations->method('resolveLocationForAlbum')->willReturn(
            $this->locationWhoseConfigServesPublicly($locationId)
        );

        $controller = new GalleryController(
            $this->twig, $this->albumService, $this->mediaService, $this->mediaRepository, $this->memberService,
            $this->sectionService, $this->scoutYearService, $this->storageBackendFactory,
            $this->storageLocationService, $galleryLocations, $this->zipDownloadLimiter, $this->journalService,
            $this->allowingRegistry()
        );

        $response = $controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'thumb']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * A location of no kind in particular, whose configuration answers the
     * one question that decides this — so the test cannot pass merely
     * because the controller recognised an S3 record.
     */
    private function locationWhoseConfigServesPublicly(int $id): StorageLocation
    {
        $config = new class implements \Core\Storage\Location\Config\LocationConfig {
            public function toArray(): array
            {
                return [];
            }

            public function describe(): string
            {
                return 'un stockage inconnu de ce contrôleur';
            }

            public function servesPubliclyWithoutExpiry(): bool
            {
                return true;
            }

            public function target(): string
            {
                return 'inconnu';
            }
        };

        return new StorageLocation(
            $id,
            StorageLocationType::Local,
            'Emplacement public',
            false,
            $config,
            false,
            null,
            null,
            null,
            '2026-01-01 00:00:00'
        );
    }

    private function controllerWithRegistry(DelegatedAlbumAccessRegistry $registry): GalleryController
    {
        return new GalleryController(
            $this->twig, $this->albumService, $this->mediaService, $this->mediaRepository, $this->memberService,
            $this->sectionService, $this->scoutYearService, $this->storageBackendFactory, $this->storageLocationService,
            $this->galleryLocationService,
            $this->zipDownloadLimiter,
            $this->journalService,
            $registry
        );
    }

    private function allowingRegistry(): DelegatedAlbumAccessRegistry
    {
        $checker = $this->createStub(DelegatedAlbumAccessChecker::class);
        $checker->method('supports')->willReturn(true);
        $checker->method('isAllowed')->willReturn(true);
        return new DelegatedAlbumAccessRegistry([$checker]);
    }

    private function denyingRegistry(): DelegatedAlbumAccessRegistry
    {
        $checker = $this->createStub(DelegatedAlbumAccessChecker::class);
        $checker->method('supports')->willReturn(true);
        $checker->method('isAllowed')->willReturn(false);
        return new DelegatedAlbumAccessRegistry([$checker]);
    }

    public function testShowReturns404ForADelegatedAlbum(): void
    {
        $id = $this->createDelegatedAlbum($this->locationId);

        $response = $this->controller->show(new Request('GET', '/gallery/' . $id, [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDownloadZipReturns404ForADelegatedAlbum(): void
    {
        $id = $this->createDelegatedAlbum($this->locationId);

        $response = $this->controller->downloadZip(new Request('GET', '/gallery/' . $id . '/download', [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * @return array<string, string[]>
     */
    public static function mediaSizeProvider(): array
    {
        return [
            'thumb' => ['thumb'],
            'medium' => ['medium'],
            'large' => ['large'],
            'original' => ['original'],
        ];
    }

    /**
     * A photo media never gets an original_path (Repository\
     * MediaRepository::markPhotoDone() sets thumb/medium/large only; only
     * markVideoDone() also sets original) — so exercising "original"
     * across the data-provider tests below needs a video-typed media
     * instead, transparently to the caller.
     */
    private function createDoneMediaForSize(int $albumId, string $size): int
    {
        if ($size !== 'original') {
            return $this->createDoneMedia($albumId);
        }

        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('a', 'a', 'video/mp4', 1, 'identified')");
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();
        $mediaId = $this->mediaRepository->create($albumId, 'video', $fileId, 0, null);
        $this->mediaRepository->markVideoDone($mediaId, 'thumb.jpg', 'med.mp4', 'lg.mp4', 'orig.mp4', 100, 100, 30);
        return $mediaId;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mediaSizeProvider')]
    public function testServeMediaOnLocalStorageStreamsForAnAllowedMemberOfADelegatedAlbum(string $size): void
    {
        $albumId = $this->createDelegatedAlbum($this->locationId);
        $mediaId = $this->createDoneMediaForSize($albumId, $size);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('fake-delegated-bytes');
        $backend->method('size')->willReturn(strlen('fake-delegated-bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $controller = $this->controllerWithRegistry($this->allowingRegistry());

        $response = $controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/' . $size, [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => $size]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('fake-delegated-bytes', $response->getBody());
        $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
    }

    /**
     * A delegated album on a storage that hands out no URL: read in slices
     * into a working file deleted once sent (#2148), still `no-store`.
     */
    public function testADelegatedMediaOnARemoteStorageGoesThroughAWorkingFile(): void
    {
        $albumId = $this->createDelegatedAlbum($this->locationId);
        $mediaId = $this->createDoneMediaForSize($albumId, 'medium');
        $backend = $this->createMock(\Core\Storage\Location\Backend\RangeReadableBackend::class);
        $backend->method('size')->willReturn(9 * 1024 * 1024);
        $backend->method('directUrl')->willReturn(null);
        $backend->expects($this->never())->method('get');
        $backend->expects($this->exactly(2))->method('getRange')->willReturnCallback(
            static fn(string $key, int $offset, int $length): string => str_repeat('d', $length)
        );
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controllerWithRegistry($this->allowingRegistry())->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/medium', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'medium']
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(9 * 1024 * 1024, filesize((string) $response->getBodyFilePath()));
        $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
        $this->assertTrue((new \ReflectionProperty($response, 'deleteBodyFileAfterSend'))->getValue($response));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mediaSizeProvider')]
    public function testServeMediaOnLocalStorageReturns404ForANonMemberOfADelegatedAlbum(string $size): void
    {
        $albumId = $this->createDelegatedAlbum($this->locationId);
        $mediaId = $this->createDoneMediaForSize($albumId, $size);
        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->expects($this->never())->method('get');
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $controller = $this->controllerWithRegistry($this->denyingRegistry());

        $response = $controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/' . $size, [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => $size]
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * Issue #1119: the owner can withhold ONE media of an album the reader
     * may otherwise open — a group, the image of a post moderation hid —
     * and the bytes are never read for it.
     */
    public function testServeMediaReturns404ForAMediaTheOwnerWithholds(): void
    {
        $albumId = $this->createDelegatedAlbum($this->locationId);
        $mediaId = $this->createDoneMedia($albumId);
        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->expects($this->never())->method('get');
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $controller = $this->controllerWithRegistry($this->withholdingRegistry($mediaId));

        $response = $controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'thumb']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDownloadMediaReturns404ForAMediaTheOwnerWithholds(): void
    {
        $albumId = $this->createDelegatedAlbum($this->locationId);
        $mediaId = $this->createDoneMedia($albumId);
        $controller = $this->controllerWithRegistry($this->withholdingRegistry($mediaId));

        $response = $controller->downloadMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/download', [], [], [], []),
            ['media_id' => (string) $mediaId]
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    /** Allows the album, withholds the one media $withheld. */
    private function withholdingRegistry(int $withheld): DelegatedAlbumAccessRegistry
    {
        return new DelegatedAlbumAccessRegistry([
            new class ($withheld) implements DelegatedAlbumAccessChecker, DelegatedMediaAccessChecker {
                public function __construct(private int $withheld)
                {
                }

                public function supports(string $ownerType): bool
                {
                    return true;
                }

                public function isAllowed(int $ownerId, Role $currentRole, array $linkedMemberIds): bool
                {
                    return true;
                }

                public function isMediaAllowed(
                    int $ownerId,
                    int $mediaId,
                    Role $currentRole,
                    array $linkedMemberIds,
                    ?int $userAccountId
                ): bool {
                    return $mediaId !== $this->withheld;
                }
            },
        ]);
    }

    public function testServeMediaReturns404ForADelegatedAlbumWithAnUnregisteredOwnerType(): void
    {
        $albumId = $this->createDelegatedAlbum($this->locationId);
        $mediaId = $this->createDoneMedia($albumId);
        // No checker at all in the registry — same fail-closed contract as
        // a checker that actively denies (Service\DelegatedAlbumAccessRegistryTest).
        $controller = $this->controllerWithRegistry(new DelegatedAlbumAccessRegistry([]));

        $response = $controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'thumb']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    // ————— A media that lives on a WebDAV share (IT-06) —————

    /**
     * **A share hands out no signed URL, so the site serves the bytes
     * itself** — down the same path the server's own disk has always
     * used. Nothing in `serveMedia()` is WebDAV-aware, and this is the
     * test that says so: it asks a real {@see WebDavBackend}, over a fake
     * share, through the ordinary endpoint.
     */
    public function testAMediaOnAWebDavShareIsServedByTheSiteItself(): void
    {
        $share = new FakeWebDavServer();
        $backend = $this->webDavBackendFor($share);
        $backend->put('med.mp4', 'les-octets-de-la-video', 'video/mp4');
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $mediaId = $this->createDoneVideo($this->createAlbumOn($this->createWebDavLocation()));

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/medium', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'medium']
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('les-octets-de-la-video', $response->getBody());
        $this->assertSame('video/mp4', $response->getHeaders()['Content-Type']);
        $this->assertSame('bytes', $response->getHeaders()['Accept-Ranges']);
    }

    /**
     * **And the video can be moved around in, which is the whole reason
     * this type exists next to Google Drive.** A share answers `Range:`,
     * so a player that scrubs to the middle gets a 206 carrying that
     * slice rather than the film from byte zero.
     */
    public function testAVideoOnAWebDavShareCanBeSeekedIn(): void
    {
        $share = new FakeWebDavServer();
        $backend = $this->webDavBackendFor($share);
        $backend->put('med.mp4', '0123456789abcdefghij', 'video/mp4');
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $mediaId = $this->createDoneVideo($this->createAlbumOn($this->createWebDavLocation()));

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/medium', [], [], [], [
                'HTTP_RANGE' => 'bytes=10-14',
            ]),
            ['media_id' => (string) $mediaId, 'size' => 'medium']
        );

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('abcde', $response->getBody());
        $this->assertSame('bytes 10-14/20', $response->getHeaders()['Content-Range']);
    }

    /**
     * **A 206 never contradicts itself, even when the share answers
     * short.**
     *
     * The range read tolerates an end falling short of the one requested,
     * on purpose: `ProtectedCopier` walks a file in fixed slices and its
     * last one always overruns the end, so refusing a clamped answer
     * would fail the final chunk of nearly every file. But this caller
     * has already clamped its own end to the object's size, so a short
     * body here is the share falling short — a stale size, a truncated
     * transfer, a server-side ceiling.
     *
     * Announcing the end that was ASKED for beside a `Content-Length`
     * taken from the shorter body hands the player a header that does not
     * describe its payload, which is precisely what the range checks
     * exist to prevent. So the header is built from the bytes in hand.
     */
    public function testAShortSliceFromAShareStillYieldsAConsistent206(): void
    {
        $share = new FakeWebDavServer();
        $backend = $this->webDavBackendFor($share);
        $backend->put('med.mp4', '0123456789abcdefghij', 'video/mp4');
        // The share answers the 206 it was asked for, but with three
        // bytes where five were requested — and says so in its own
        // `Content-Range`, which is what makes it a clamp rather than a
        // lie the read would refuse outright.
        $share->sliceOverride = 'abc';
        $share->contentRangeOverride = 'bytes 10-12/20';
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $mediaId = $this->createDoneVideo($this->createAlbumOn($this->createWebDavLocation()));

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/medium', [], [], [], [
                'HTTP_RANGE' => 'bytes=10-14',
            ]),
            ['media_id' => (string) $mediaId, 'size' => 'medium']
        );

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('abc', $response->getBody());
        $this->assertSame('bytes 10-12/20', $response->getHeaders()['Content-Range']);
        $this->assertSame('3', $response->getHeaders()['Content-Length']);
        $this->assertSame(
            strlen($response->getBody()),
            (int) $response->getHeaders()['Content-Length'],
            'the announced length must be the length actually served'
        );
    }

    /**
     * A share that has lost the file answers 404, and the visitor gets a
     * 404 — never the transport's own words, which would name the host,
     * the collection and the account this site writes as.
     */
    public function testAMediaMissingFromTheShareIsANotFoundAndNotAStackTrace(): void
    {
        $share = new FakeWebDavServer();
        $this->storageBackendFactory->method('create')->willReturn($this->webDavBackendFor($share));
        $mediaId = $this->createDoneVideo($this->createAlbumOn($this->createWebDavLocation()));

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/medium', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'medium']
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString($share->baseUrl, $response->getBody());
        $this->assertStringNotContainsString('unite', $response->getBody());
    }

    /**
     * A share that lost one file: the archive carries the media it still
     * has, and the lost one is left out rather than failing the download.
     */
    public function testAZipLeavesOutAMediaTheShareHasLostAndKeepsTheOthers(): void
    {
        $share = new FakeWebDavServer();
        $backend = $this->webDavBackendFor($share);
        $backend->put('lg.jpg', 'les-octets-de-la-photo', 'image/jpeg');
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $albumId = $this->createAlbumOn($this->createWebDavLocation());
        // The lost one first, so the archive has to go past it.
        $this->createDoneVideo($albumId);
        $this->createDoneMediaNamed($albumId, 'IMG_0001.JPG');

        $response = $this->controller->downloadZip(
            new Request('GET', '/gallery/' . $albumId . '/download', [], [], [], []),
            ['id' => (string) $albumId]
        );

        $this->assertSame(200, $response->getStatusCode());
        $zipPath = (string) $response->getBodyFilePath();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $entries = $zip->numFiles;
        $first = $zip->getFromIndex(0);
        $zip->close();
        @unlink($zipPath);
        // The photo it still has, then the notice that says one is missing.
        $this->assertSame(2, $entries);
        $this->assertSame('les-octets-de-la-photo', $first);
    }

    public function testDownloadingAMediaTheShareHasLostIsANotFound(): void
    {
        $share = new FakeWebDavServer();
        $this->storageBackendFactory->method('create')->willReturn($this->webDavBackendFor($share));
        $mediaId = $this->createDoneMediaNamed($this->createAlbumOn($this->createWebDavLocation()), 'IMG_0001.JPG');

        $response = $this->controller->downloadMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/download', [], [], [], []),
            ['media_id' => (string) $mediaId]
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Not Found', $response->getBody());
        $this->assertArrayNotHasKey('Content-Disposition', $response->getHeaders());
    }

    /**
     * A share that answers a `Range:` request with the whole file: the slice
     * cannot be read, and the visitor gets a 404 rather than the share's
     * words or a payload its header would not describe.
     */
    public function testASeekOnAShareThatIgnoresRangesIsANotFound(): void
    {
        $share = new FakeWebDavServer();
        $backend = $this->webDavBackendFor($share);
        $backend->put('med.mp4', '0123456789abcdefghij', 'video/mp4');
        $share->ignoresRange = true;
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $mediaId = $this->createDoneVideo($this->createAlbumOn($this->createWebDavLocation()));

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/medium', [], [], [], [
                'HTTP_RANGE' => 'bytes=10-14',
            ]),
            ['media_id' => (string) $mediaId, 'size' => 'medium']
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Not Found', $response->getBody());
        $this->assertArrayNotHasKey('Content-Range', $response->getHeaders());
    }

    public function testADelegatedMediaTheShareHasLostIsANotFound(): void
    {
        $share = new FakeWebDavServer();
        $this->storageBackendFactory->method('create')->willReturn($this->webDavBackendFor($share));
        $mediaId = $this->createDoneMedia($this->createDelegatedAlbum($this->createWebDavLocation()));

        $response = $this->controllerWithRegistry($this->allowingRegistry())->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/medium', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'medium']
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Not Found', $response->getBody());
        $this->assertStringNotContainsString($share->baseUrl, $response->getBody());
    }

    private function webDavBackendFor(FakeWebDavServer $share): WebDavBackend
    {
        return new WebDavBackend(
            new WebDavClient($share->transport()),
            new WebDavLocationConfig($share->baseUrl, 'unite'),
            'mot-de-passe-application'
        );
    }

    private function createWebDavLocation(): int
    {
        return $this->storageLocationRepository->create(
            StorageLocationType::WebDav,
            'Nextcloud de l\'unité',
            new WebDavLocationConfig('https://cloud.example.org/dav/scoutmagic', 'unite'),
            'mot-de-passe-application'
        );
    }

    private function createAlbumOn(int $locationId): int
    {
        return $this->albumRepository->create(
            Album::TYPE_LOCAL,
            'Camp',
            null,
            '2026-01-01',
            null,
            $this->scoutYearId,
            null,
            $locationId,
            $this->authorId
        );
    }

    private function createPrivateS3Location(): int
    {
        return $this->storageLocationRepository->create(
            StorageLocationType::ObjectStorage, 'Bucket privé', new ObjectStorageLocationConfig(
                'https://s3.example.com', 'eu', 'bucket', 'ak', 'custom', null
            ), 'sk'
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mediaSizeProvider')]
    public function testServeMediaOnS3RedirectsToAFreshPresignedUrlForAnAllowedMemberOfADelegatedAlbum(string $size): void
    {
        $locationId = $this->createPrivateS3Location();
        $albumId = $this->createDelegatedAlbum($locationId);
        $mediaId = $this->createDoneMediaForSize($albumId, $size);
        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->expects($this->once())->method('directUrl')
            ->with($this->anything(), '+5 minutes')
            ->willReturn('https://s3.example.com/bucket/presigned?sig=abc');
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $controller = $this->controllerWithRegistry($this->allowingRegistry());

        $response = $controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/' . $size, [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => $size]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://s3.example.com/bucket/presigned?sig=abc', $response->getHeaders()['Location']);
        $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
    }

    /**
     * Service\DelegatedAlbumService::ensureAlbum() refuses to create a
     * delegated album on a location with a public URL, because a public URL
     * is world-readable and defeats the access control. That invariant was
     * only enforced at creation time — a superadmin adding an s3_public_url
     * to the location afterwards silently turned the short-lived presign
     * into a permanent, unauthenticated link (ObjectStorageBackend::url()
     * ignores the TTL when a public URL is set). Re-asserted where the bytes
     * are handed out.
     */
    public function testServeMediaRefusesADelegatedAlbumWhoseLocationBecamePublic(): void
    {
        $locationId = $this->createPrivateS3Location();
        $albumId = $this->createDelegatedAlbum($locationId);
        $mediaId = $this->createDoneMedia($albumId);

        // The later superadmin edit that broke the invariant: a public
        // URL prefix added to a location a delegated album already sits
        // on. Written through the repository rather than by hand, so the
        // test breaks if the record's shape changes underneath it.
        $this->storageLocationRepository->update(
            $locationId,
            'Bucket privé',
            new ObjectStorageLocationConfig(
                'https://s3.example.com',
                'eu',
                'bucket',
                'ak',
                'custom',
                'https://cdn.example.com'
            ),
            null
        );

        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->expects($this->never())->method('directUrl');
        $backend->expects($this->never())->method('get');
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $controller = $this->controllerWithRegistry($this->allowingRegistry());

        $response = $controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'thumb']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mediaSizeProvider')]
    public function testServeMediaOnS3Returns404ForANonMemberOfADelegatedAlbum(string $size): void
    {
        $locationId = $this->createPrivateS3Location();
        $albumId = $this->createDelegatedAlbum($locationId);
        $mediaId = $this->createDoneMediaForSize($albumId, $size);
        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->expects($this->never())->method('directUrl');
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $controller = $this->controllerWithRegistry($this->denyingRegistry());

        $response = $controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/' . $size, [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => $size]
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testServeMediaOnDelegatedAlbumUsesAShorterPresignTtlThanTheOrdinaryDefault(): void
    {
        // Module spec: the delegated TTL must be short — distinct from and
        // shorter than ObjectStorageBackend::url()'s ordinary +1 hour default.
        $locationId = $this->createPrivateS3Location();
        $albumId = $this->createDelegatedAlbum($locationId);
        $mediaId = $this->createDoneMedia($albumId);
        $usedTtl = null;
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('directUrl')->willReturnCallback(function (string $key, string $ttl = '+1 hour') use (&$usedTtl) {
            $usedTtl = $ttl;
            return 'https://s3.example.com/x';
        });
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $controller = $this->controllerWithRegistry($this->allowingRegistry());

        $controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'thumb']
        );

        $this->assertNotNull($usedTtl);
        $this->assertNotSame('+1 hour', $usedTtl);
        $this->assertSame('+5 minutes', $usedTtl);
    }

    public function testIndexShowsUnitWideAlbum(): void
    {
        $this->createLocalAlbum(null);

        $response = $this->controller->index(new Request('GET', '/gallery', [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Camp', $response->getBody());
    }

    public function testIndexHidesSectionScopedAlbumFromUnlinkedMember(): void
    {
        $this->createLocalAlbum($this->sectionId);

        $response = $this->controller->index(new Request('GET', '/gallery', [], [], [], []), []);

        $this->assertStringNotContainsString('Camp', $response->getBody());
    }

    public function testIndexShowsSectionScopedAlbumToAChiefRegardlessOfTheirOwnSections(): void
    {
        $this->createLocalAlbum($this->sectionId);
        AuthSession::login(1, 'chief@test.be', 'chief');

        $response = $this->controller->index(new Request('GET', '/gallery', [], [], [], []), []);

        $this->assertStringContainsString('Camp', $response->getBody());
    }

    public function testShowReturns404ForUnknownAlbum(): void
    {
        $response = $this->controller->show(new Request('GET', '/gallery/999', [], [], [], []), ['id' => '999']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testShowReturns403ForSectionScopedAlbumWhenNotLinked(): void
    {
        $id = $this->createLocalAlbum($this->sectionId);

        $response = $this->controller->show(new Request('GET', '/gallery/' . $id, [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testShowRendersLocalAlbumMediaGrid(): void
    {
        $id = $this->createLocalAlbum(null);

        $response = $this->controller->show(new Request('GET', '/gallery/' . $id, [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Camp', $response->getBody());
    }

    /**
     * Issue #1449: the failed tile carries the reason in its label, not only
     * a bare « Échec du traitement ».
     */
    public function testShowLabelsAFailedTileWithItsReason(): void
    {
        $id = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneMedia($id);
        $this->mediaRepository->markFailed($mediaId, 'Cette photo est trop lourde.');

        $html = $this->controller->show(new Request('GET', '/gallery/' . $id, [], [], [], []), ['id' => (string) $id])
            ->getBody();

        // The title is a hover hint only: left readable by assistive technology it would become a
        // second source of the name (the title of a text-less element is its name of last resort).
        $this->assertStringContainsString(
            'title="Échec du traitement : Cette photo est trop lourde." aria-hidden="true"',
            $html,
        );
        // The reason also reaches a screen reader — inside the tile's one accessible name (#1513),
        // not as a second, separate hidden copy of it.
        $this->assertStringContainsString('échec du traitement : Cette photo est trop lourde.</span>', $html);
        $this->assertStringNotContainsString('<span class="visually-hidden">Échec du traitement', $html);
    }

    /**
     * Issue #1513: a tile is a button holding only a picture with an empty
     * `alt`, so without a name of its own a screen reader said « bouton »
     * once per medium. The name says what it is and which one of how many.
     */
    public function testShowNamesEachTileByItsKindAndItsRank(): void
    {
        $id = $this->createLocalAlbum(null);
        $this->createDoneMediaNamed($id, 'IMG_0001.JPG');
        $this->createDoneMediaForSize($id, 'original');
        $this->createDoneMediaNamed($id, 'IMG_0003.JPG');

        $html = $this->controller->show(new Request('GET', '/gallery/' . $id, [], [], [], []), ['id' => (string) $id])
            ->getBody();

        $this->assertStringContainsString('<span class="visually-hidden">Photo 1 sur 3</span>', $html);
        $this->assertStringContainsString('<span class="visually-hidden">Vidéo 2 sur 3</span>', $html);
        $this->assertStringContainsString('<span class="visually-hidden">Photo 3 sur 3</span>', $html);
    }

    /** A tile that is not simply ready says so in its name, and a failed one says why. */
    public function testShowNamesATileThatFailedOrIsStillBeingProcessed(): void
    {
        $id = $this->createLocalAlbum(null);
        $failed = $this->createDoneMedia($id);
        $this->mediaRepository->markFailed($failed, 'Cette photo est trop lourde.');
        $this->mediaRepository->create($id, 'photo', $this->fileIdOf($failed), 0, null);

        $html = $this->controller->show(new Request('GET', '/gallery/' . $id, [], [], [], []), ['id' => (string) $id])
            ->getBody();

        $this->assertStringContainsString(
            '<span class="visually-hidden">Photo 1 sur 2 — échec du traitement : Cette photo est trop lourde.</span>',
            $html
        );
        $this->assertStringContainsString('<span class="visually-hidden">Photo 2 sur 2 — traitement en cours</span>', $html);
    }

    public function testShowRedirectsToExternalUrlForExternalAlbum(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_EXTERNAL, 'Album externe', null, '2026-01-01', null, $this->scoutYearId, 'https://example.com/album', null, $this->authorId);

        $response = $this->controller->show(new Request('GET', '/gallery/' . $id, [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://example.com/album', $response->getHeaders()['Location']);
    }

    public function testServeMediaReturns404WhenMediaDoesNotExist(): void
    {
        $response = $this->controller->serveMedia(new Request('GET', '/gallery/media/999/thumb', [], [], [], []), ['media_id' => '999', 'size' => 'thumb']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testServeMediaReturns404WhenSizeNotYetProcessed(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('a', 'a', 'image/jpeg', 1, 'identified')");
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();
        $mediaId = $this->mediaRepository->create($albumId, 'photo', $fileId, 0, null);

        $response = $this->controller->serveMedia(new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []), ['media_id' => (string) $mediaId, 'size' => 'thumb']);

        $this->assertSame(404, $response->getStatusCode());
    }

    /** The file a media row points at — for a second row over the same upload. */
    private function fileIdOf(int $mediaId): int
    {
        $stmt = $this->pdo->prepare('SELECT file_id FROM gallery_media WHERE id = ?');
        $stmt->execute([$mediaId]);

        return (int) $stmt->fetchColumn();
    }

    private function createDoneMedia(int $albumId): int
    {
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('a', 'a', 'image/jpeg', 1, 'identified')");
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();
        $mediaId = $this->mediaRepository->create($albumId, 'photo', $fileId, 0, null);
        $this->mediaRepository->markPhotoDone($mediaId, 'thumb.jpg', 'med.jpg', 'lg.jpg', 100, 100);
        return $mediaId;
    }

    public function testServeMediaReturnsTheFileWithAnEtagOnFirstRequest(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneMedia($albumId);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('fake-image-bytes');
        $backend->method('size')->willReturn(strlen('fake-image-bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->serveMedia(new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []), ['media_id' => (string) $mediaId, 'size' => 'thumb']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('fake-image-bytes', $response->getBody());
        $this->assertArrayHasKey('ETag', $response->getHeaders());
    }

    public function testServeMediaReturns304AndSkipsStorageWhenEtagMatches(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneMedia($albumId);
        $etag = '"' . md5('thumb.jpg') . '"';
        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->expects($this->never())->method('get');
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $request = new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], ['HTTP_IF_NONE_MATCH' => $etag]);
        $response = $this->controller->serveMedia($request, ['media_id' => (string) $mediaId, 'size' => 'thumb']);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getBody());
    }

    public function testDownloadZipReturns404ForExternalAlbum(): void
    {
        $id = $this->albumRepository->create(Album::TYPE_EXTERNAL, 'Externe', null, '2026-01-01', null, $this->scoutYearId, 'https://example.com', null, $this->authorId);

        $response = $this->controller->downloadZip(new Request('GET', '/gallery/' . $id . '/download', [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDownloadZipReturns403ForSectionScopedAlbumWhenNotLinked(): void
    {
        $id = $this->createLocalAlbum($this->sectionId);
        $this->createDoneMedia($id);

        $response = $this->controller->downloadZip(new Request('GET', '/gallery/' . $id . '/download', [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testDownloadZipReturns404WhenNoMediaIsDone(): void
    {
        $id = $this->createLocalAlbum(null);

        $response = $this->controller->downloadZip(new Request('GET', '/gallery/' . $id . '/download', [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDownloadZipAnswersGracefullyWhenNoTemporaryFileCanBeCreated(): void
    {
        $id = $this->createLocalAlbum(null);
        $this->createDoneMedia($id);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('bytes');
        $backend->method('size')->willReturn(strlen('bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        // A "directory" located under a regular file can never be created.
        $blocker = tempnam(sys_get_temp_dir(), 'zip_blocker_');
        $controller = new GalleryController(
            $this->twig, $this->albumService, $this->mediaService, $this->mediaRepository, $this->memberService,
            $this->sectionService, $this->scoutYearService, $this->storageBackendFactory, $this->storageLocationService,
            $this->galleryLocationService, $this->zipDownloadLimiter, $this->journalService,
            new \Modules\Gallery\Service\DelegatedAlbumAccessRegistry(), [], $blocker . '/temp'
        );

        try {
            $response = $controller->downloadZip(new Request('GET', '/gallery/' . $id . '/download', [], [], [], []), ['id' => (string) $id]);
        } finally {
            @unlink($blocker);
        }

        $this->assertSame(500, $response->getStatusCode());
    }

    public function testDownloadZipSweepsStaleArchivesLeftInTheTemporaryDirectory(): void
    {
        $id = $this->createLocalAlbum(null);
        $this->createDoneMedia($id);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('bytes');
        $backend->method('size')->willReturn(strlen('bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $dir = sys_get_temp_dir() . '/gallery_sweep_' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $stale = $dir . '/gallery_zip_abandoned';
        $recent = $dir . '/gallery_zip_inprogress';
        file_put_contents($stale, 'x');
        file_put_contents($recent, 'x');
        touch($stale, time() - 24 * 3600);
        $controller = new GalleryController(
            $this->twig, $this->albumService, $this->mediaService, $this->mediaRepository, $this->memberService,
            $this->sectionService, $this->scoutYearService, $this->storageBackendFactory, $this->storageLocationService,
            $this->galleryLocationService, $this->zipDownloadLimiter, $this->journalService,
            new \Modules\Gallery\Service\DelegatedAlbumAccessRegistry(), [], $dir
        );

        $response = $controller->downloadZip(new Request('GET', '/gallery/' . $id . '/download', [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFileDoesNotExist($stale);
        $this->assertFileExists($recent);

        @unlink((string) $response->getBodyFilePath());
        @unlink($recent);
        @rmdir($dir);
    }

    /**
     * #2148: the 512 MB limit is checked on the sizes the storage
     * announces, before a single file is read — an album past it used to be
     * read up to the limit, then refused.
     */
    public function testAZipPastTheLimitIsRefusedBeforeAnyFileIsRead(): void
    {
        $id = $this->createLocalAlbum(null);
        $this->createDoneMediaNamed($id, 'IMG_0001.JPG');
        $this->createDoneMediaNamed($id, 'IMG_0002.JPG');
        $backend = $this->createMock(\Core\Storage\Location\Backend\RangeReadableBackend::class);
        $backend->method('size')->willReturn(300 * 1024 * 1024);
        $backend->expects($this->never())->method('get');
        $backend->expects($this->never())->method('getRange');
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->downloadZip(
            new Request('GET', '/gallery/' . $id . '/download', [], [], [], []),
            ['id' => (string) $id]
        );

        $this->assertSame(413, $response->getStatusCode());
        $this->assertStringContainsString('trop volumineux', $response->getBody());
    }

    /**
     * A remote storage that hands the visitor no URL: the rendition is read
     * in 8 MiB slices into a working file the response deletes once sent,
     * never through get() — a whole film in memory (#2148).
     */
    public function testARemoteRenditionIsServedFromAWorkingFileReadInSlices(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneVideo($albumId);
        $size = 20 * 1024 * 1024;
        $backend = $this->createMock(\Core\Storage\Location\Backend\RangeReadableBackend::class);
        $backend->method('size')->willReturn($size);
        $backend->method('localPath')->willReturn(null);
        $backend->expects($this->never())->method('get');
        $backend->expects($this->exactly(3))->method('getRange')->willReturnCallback(
            static fn(string $key, int $offset, int $length): string => str_repeat('v', $length)
        );
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/medium', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'medium']
        );

        $file = (string) $response->getBodyFilePath();
        try {
            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringStartsWith(\Modules\Gallery\Service\MediaSpool::PREFIX, basename($file));
            $this->assertSame($size, filesize($file));
            $this->assertSame((string) $size, $response->getHeaders()['Content-Length']);
            $this->assertSame('bytes', $response->getHeaders()['Accept-Ranges']);
            $this->assertTrue((new \ReflectionProperty($response, 'deleteBodyFileAfterSend'))->getValue($response));
        } finally {
            @unlink($file);
        }
    }

    /** The same for « Télécharger », with its name: the bytes travel through a working file, not memory. */
    public function testARemoteDownloadKeepsItsNameAndGoesThroughAWorkingFile(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneMediaNamed($albumId, 'IMG_0001.JPG');
        $backend = $this->createMock(\Core\Storage\Location\Backend\RangeReadableBackend::class);
        $backend->method('size')->willReturn(5);
        $backend->expects($this->never())->method('get');
        $backend->method('getRange')->willReturn('large');
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->downloadMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/download', [], [], [], []),
            ['media_id' => (string) $mediaId]
        );

        $file = (string) $response->getBodyFilePath();
        try {
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('large', file_get_contents($file));
            $this->assertStringContainsString('attachment; filename="', $response->getHeaders()['Content-Disposition']);
            $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
        } finally {
            @unlink($file);
        }
    }

    /** A storage that cannot be read leaves no working file behind, and answers 404. */
    public function testAnUnreadableRemoteRenditionLeavesNoWorkingFile(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneVideo($albumId);
        $backend = $this->createStub(\Core\Storage\Location\Backend\RangeReadableBackend::class);
        $backend->method('size')->willReturn(1024);
        $backend->method('getRange')->willThrowException(new \RuntimeException('share gone'));
        $this->storageBackendFactory->method('create')->willReturn($backend);
        $before = glob(sys_get_temp_dir() . '/' . \Modules\Gallery\Service\MediaSpool::PREFIX . '*') ?: [];

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/medium', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'medium']
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(
            $before,
            glob(sys_get_temp_dir() . '/' . \Modules\Gallery\Service\MediaSpool::PREFIX . '*') ?: []
        );
    }

    /** A `Range` request on a remote storage reads that portion only (#2148). */
    public function testARangeOnARemoteStorageReadsThatPortionOnly(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneVideo($albumId);
        $backend = $this->createMock(\Core\Storage\Location\Backend\RangeReadableBackend::class);
        $backend->method('supports')->willReturn(true);
        $backend->method('size')->willReturn(900 * 1024 * 1024);
        $backend->expects($this->never())->method('get');
        $backend->expects($this->once())->method('getRange')->with('med.mp4', 1000, 100)
            ->willReturn(str_repeat('r', 100));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/medium', [], [], [], ['HTTP_RANGE' => 'bytes=1000-1099']),
            ['media_id' => (string) $mediaId, 'size' => 'medium']
        );

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame(str_repeat('r', 100), $response->getBody());
    }

    public function testDownloadZipReturnsAZipContainingEachDoneMedia(): void
    {
        $id = $this->createLocalAlbum(null);
        $this->createDoneMedia($id);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('fake-large-image-bytes');
        $backend->method('size')->willReturn(strlen('fake-large-image-bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->downloadZip(new Request('GET', '/gallery/' . $id . '/download', [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/zip', $response->getHeaders()['Content-Type']);

        // The archive is streamed straight off disk now (audit M10), so read
        // it from the response's body file rather than the in-memory body.
        $zipPath = $response->getBodyFilePath();
        $this->assertNotNull($zipPath);
        $zip = new \ZipArchive();
        $zip->open((string) $zipPath);
        $this->assertSame(1, $zip->numFiles);
        $this->assertSame('fake-large-image-bytes', $zip->getFromIndex(0));
        $zip->close();
        @unlink((string) $zipPath);
    }

    // --- downloading ONE media ------------------------------------------

    public function testDownloadMediaStreamsTheLargeRenditionUnderItsZipName(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneMediaNamed($albumId, 'IMG_1234.JPG');
        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        // The best rendition kept for a photo, which is what the album's
        // own zip puts in the archive for this media too.
        $backend->expects($this->once())->method('get')->with('lg.jpg')->willReturn('fake-large-image-bytes');
        $backend->method('size')->willReturn(strlen('fake-large-image-bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->downloadMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/download', [], [], [], []),
            ['media_id' => (string) $mediaId]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('fake-large-image-bytes', $response->getBody());
        $this->assertSame('image/jpeg', $response->getHeaders()['Content-Type']);
        $this->assertSame(
            'attachment; filename="IMG_1234_' . $mediaId . '.jpg"',
            $response->getHeaders()['Content-Disposition']
        );
    }

    /**
     * The point of the whole naming rule: two photos a phone both called
     * IMG_1234 must not overwrite each other in somebody's downloads
     * folder — and each must match what the album's zip calls it.
     */
    public function testTwoMediaWithTheSameOriginalNameDownloadAsTwoDifferentFiles(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $first = $this->createDoneMediaNamed($albumId, 'IMG_1234.jpg');
        $second = $this->createDoneMediaNamed($albumId, 'IMG_1234.jpg');
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('bytes');
        $backend->method('size')->willReturn(strlen('bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $names = [];
        foreach ([$first, $second] as $mediaId) {
            $response = $this->controller->downloadMedia(
                new Request('GET', '/gallery/media/' . $mediaId . '/download', [], [], [], []),
                ['media_id' => (string) $mediaId]
            );
            $names[] = $response->getHeaders()['Content-Disposition'];
        }

        $this->assertNotSame($names[0], $names[1]);
        $this->assertSame('attachment; filename="IMG_1234_' . $first . '.jpg"', $names[0]);
        $this->assertSame('attachment; filename="IMG_1234_' . $second . '.jpg"', $names[1]);
    }

    /**
     * …and the archive agrees with them, entry for entry. This is the
     * assertion that keeps the two paths from drifting: they call one
     * naming rule (Service\MediaFileName).
     */
    public function testTheZipNamesItsEntriesExactlyAsEachMediaDownloadsOnItsOwn(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $first = $this->createDoneMediaNamed($albumId, 'IMG_1234.jpg');
        $second = $this->createDoneMediaNamed($albumId, 'IMG_1234.jpg');
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('bytes');
        $backend->method('size')->willReturn(strlen('bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->downloadZip(
            new Request('GET', '/gallery/' . $albumId . '/download', [], [], [], []),
            ['id' => (string) $albumId]
        );

        $zipPath = (string) $response->getBodyFilePath();
        $zip = new \ZipArchive();
        $zip->open($zipPath);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($zipPath);

        $this->assertSame(['IMG_1234_' . $first . '.jpg', 'IMG_1234_' . $second . '.jpg'], $entries);
    }

    public function testDownloadMediaRefusesASectionScopedAlbumTheMemberIsNotLinkedTo(): void
    {
        $albumId = $this->createLocalAlbum($this->sectionId);
        $mediaId = $this->createDoneMedia($albumId);

        $response = $this->controller->downloadMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/download', [], [], [], []),
            ['media_id' => (string) $mediaId]
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * A delegated album belongs to another module, and gallery answers
     * 404 rather than 403 there — the same rule serveMedia() follows, so
     * a download URL cannot confirm that a discussion group's photo
     * exists.
     */
    public function testDownloadMediaAnswersNotFoundForADelegatedAlbumTheCallerMayNotSee(): void
    {
        $albumId = $this->createDelegatedAlbum($this->locationId);
        $mediaId = $this->createDoneMedia($albumId);

        $response = $this->controller->downloadMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/download', [], [], [], []),
            ['media_id' => (string) $mediaId]
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDownloadMediaAnswersNotFoundForAMediaStillProcessing(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('a', 'a', 'image/jpeg', 1, 'identified')");
        $stmt->execute();
        $mediaId = $this->mediaRepository->create($albumId, 'photo', (int) $this->pdo->lastInsertId(), 0, 'pending.jpg');

        $response = $this->controller->downloadMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/download', [], [], [], []),
            ['media_id' => (string) $mediaId]
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDownloadMediaRefusesWhileTheAlbumIsMigrating(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneMedia($albumId);
        $this->albumRepository->startMigration($albumId, $this->locationId);

        $response = $this->controller->downloadMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/download', [], [], [], []),
            ['media_id' => (string) $mediaId]
        );

        $this->assertSame(503, $response->getStatusCode());
    }

    private function createDoneMediaNamed(int $albumId, string $originalFilename): int
    {
        // A distinct relative_path per row: `files` is unique on it, and
        // these tests deliberately create two media whose ORIGINAL names
        // collide.
        $stmt = $this->pdo->prepare(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min)
             VALUES (?, ?, 'image/jpeg', 1, 'identified')"
        );
        $stmt->execute(['gallery/' . uniqid('f', true), $originalFilename]);
        $mediaId = $this->mediaRepository->create($albumId, 'photo', (int) $this->pdo->lastInsertId(), 0, $originalFilename);
        $this->mediaRepository->markPhotoDone($mediaId, 'thumb.jpg', 'med.jpg', 'lg.jpg', 100, 100);

        return $mediaId;
    }

    public function testShowMarksAMigratingAlbumUnavailableAndHidesMedia(): void
    {
        $id = $this->createLocalAlbum(null);
        $this->createDoneMedia($id);
        $this->albumRepository->startMigration($id, $this->locationId);

        $response = $this->controller->show(new Request('GET', '/gallery/' . $id, [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('migration', $response->getBody());
    }

    public function testShowServesNormallyWhenMigrationHasFailed(): void
    {
        $id = $this->createLocalAlbum(null);
        $this->createDoneMedia($id);
        $this->albumRepository->startMigration($id, $this->locationId);
        $this->albumRepository->failMigration($id, 'boom');
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('fake-image-bytes');
        $backend->method('size')->willReturn(strlen('fake-image-bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->show(new Request('GET', '/gallery/' . $id, [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('migration en cours', $response->getBody());
    }

    public function testServeMediaReturns503WhileMigrating(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneMedia($albumId);
        $this->albumRepository->startMigration($albumId, $this->locationId);

        $response = $this->controller->serveMedia(new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []), ['media_id' => (string) $mediaId, 'size' => 'thumb']);

        $this->assertSame(503, $response->getStatusCode());
    }

    /**
     * module.json's role_min on this route only establishes that the caller
     * is an identified member — WHICH albums they may see is this module's own
     * section scoping, which show() and downloadZip() both applied and
     * serveMedia() did not. Media ids are sequential, so every section-scoped
     * album's photos were readable by any logged-in member.
     */
    public function testServeMediaReturns403ForSectionScopedAlbumWhenNotLinked(): void
    {
        $albumId = $this->createLocalAlbum($this->sectionId);
        $mediaId = $this->createDoneMedia($albumId);
        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->expects($this->never())->method('get');
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'thumb']
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testServeMediaSpendsNoStorageCallOnAForbiddenAlbumEvenWithAMatchingEtag(): void
    {
        $albumId = $this->createLocalAlbum($this->sectionId);
        $mediaId = $this->createDoneMedia($albumId);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $this->storageBackendFactory->method('create')->willReturn($backend);

        // The 304 short-circuit must sit behind the authorization check, not
        // in front of it — otherwise it confirms the rendition exists.
        $request = new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], [
            'HTTP_IF_NONE_MATCH' => '"' . md5('thumb.jpg') . '"',
        ]);
        $response = $this->controller->serveMedia($request, ['media_id' => (string) $mediaId, 'size' => 'thumb']);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testServeMediaServesASectionScopedAlbumToAChief(): void
    {
        $albumId = $this->createLocalAlbum($this->sectionId);
        $mediaId = $this->createDoneMedia($albumId);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('fake-image-bytes');
        $backend->method('size')->willReturn(strlen('fake-image-bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);
        AuthSession::login(1, 'chief@test.be', 'chief');

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'thumb']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testServeMediaStillServesAUnitWideAlbumToAPlainMember(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneMedia($albumId);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('fake-image-bytes');
        $backend->method('size')->willReturn(strlen('fake-image-bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'thumb']
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('fake-image-bytes', $response->getBody());
    }

    /**
     * @param array<string, string> $server
     */
    private function serveMediaWithRange(int $mediaId, string $size, array $server, int $objectSize, string $slice): \Core\Http\Response
    {
        // Mocked as a RANGE-READABLE backend, not the plain interface:
        // getRange() lives on the capability, and a backend without it
        // makes the controller ignore the header — which is the right
        // behaviour and not what these cases are about.
        $backend = $this->createStub(\Core\Storage\Location\Backend\RangeReadableBackend::class);
        $backend->method('supports')->willReturn(true);
        $backend->method('size')->willReturn($objectSize);
        // **The double answers the length it was asked for**, filling it
        // with $slice. A stub that returned six bytes for an eight-megabyte
        // request used to be harmless here, because the response announced
        // the range REQUESTED; now that the header is built from the bytes
        // in hand, such a stub would assert a short read rather than the
        // cap or the suffix arithmetic these cases are about. A genuinely
        // short answer is a behaviour of its own and is tested as one, on a
        // real backend over a fake share.
        $backend->method('getRange')->willReturnCallback(
            static function (string $key, int $offset, int $length) use ($slice): string {
                if ($slice === '') {
                    return '';
                }

                return substr(str_repeat($slice, intdiv($length, strlen($slice)) + 1), 0, $length);
            }
        );
        $backend->method('get')->willReturn(str_repeat('x', $objectSize));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        return $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/' . $size, [], [], [], $server),
            ['media_id' => (string) $mediaId, 'size' => $size]
        );
    }

    private function createDoneVideo(int $albumId): int
    {
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('v', 'v', 'video/mp4', 1, 'identified')");
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();
        $mediaId = $this->mediaRepository->create($albumId, 'video', $fileId, 0, null);
        $this->mediaRepository->markVideoDone($mediaId, 'poster.jpg', 'med.mp4', 'lg.mp4', null, 1920, 1080, 30);

        return $mediaId;
    }

    /**
     * Without Range support a video was only ever served whole: the entire
     * transcode into memory per request, and no seeking in the player (every
     * scrub restarted the download at byte zero).
     */
    public function testServeMediaAnswersARangeRequestWithA206(): void
    {
        $mediaId = $this->createDoneVideo($this->createLocalAlbum(null));

        $response = $this->serveMediaWithRange($mediaId, 'medium', ['HTTP_RANGE' => 'bytes=10-19'], 1000, '0123456789');

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('bytes 10-19/1000', $response->getHeaders()['Content-Range']);
        $this->assertSame('bytes', $response->getHeaders()['Accept-Ranges']);
        $this->assertSame('video/mp4', $response->getHeaders()['Content-Type']);
        $this->assertSame('0123456789', $response->getBody());
    }

    /**
     * Browsers open a video with "Range: bytes=0-", i.e. everything. Honouring
     * that literally is what pulled a whole 1080p transcode into memory.
     */
    public function testServeMediaCapsAnOpenEndedRange(): void
    {
        $mediaId = $this->createDoneVideo($this->createLocalAlbum(null));
        $hugeObject = 100 * 1024 * 1024;

        $response = $this->serveMediaWithRange($mediaId, 'medium', ['HTTP_RANGE' => 'bytes=0-'], $hugeObject, 'sliced');

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('bytes 0-8388607/' . $hugeObject, $response->getHeaders()['Content-Range']);
    }

    public function testServeMediaAnswersASuffixRange(): void
    {
        $mediaId = $this->createDoneVideo($this->createLocalAlbum(null));

        $response = $this->serveMediaWithRange($mediaId, 'medium', ['HTTP_RANGE' => 'bytes=-100'], 1000, 'tail');

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('bytes 900-999/1000', $response->getHeaders()['Content-Range']);
    }

    public function testServeMediaRejectsAnUnsatisfiableRangeWith416(): void
    {
        $mediaId = $this->createDoneVideo($this->createLocalAlbum(null));

        $response = $this->serveMediaWithRange($mediaId, 'medium', ['HTTP_RANGE' => 'bytes=5000-'], 1000, '');

        $this->assertSame(416, $response->getStatusCode());
        $this->assertSame('bytes */1000', $response->getHeaders()['Content-Range']);
    }

    /**
     * RFC 9110 lets a server ignore a Range it does not implement, so an
     * unsupported form must fall through to the ordinary full response rather
     * than fail.
     *
     * @dataProvider unsupportedRangeHeaders
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsupportedRangeHeaders')]
    public function testServeMediaFallsBackToAFullResponseForAnUnsupportedRange(string $header): void
    {
        $mediaId = $this->createDoneVideo($this->createLocalAlbum(null));

        // The whole object, read in slices of the storage (#2148): the
        // double fills each slice it is asked for with 'x'.
        $response = $this->serveMediaWithRange($mediaId, 'medium', ['HTTP_RANGE' => $header], 20, 'x');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(str_repeat('x', 20), $response->getBody());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsupportedRangeHeaders(): array
    {
        return [
            'multi-range' => ['bytes=0-1,4-5'],
            'other unit' => ['items=0-1'],
            'malformed' => ['bytes=abc'],
            'no bounds' => ['bytes=-'],
        ];
    }

    public function testServeMediaAdvertisesRangeSupportOnAFullResponse(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $mediaId = $this->createDoneMedia($albumId);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('fake-image-bytes');
        $backend->method('size')->willReturn(strlen('fake-image-bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->serveMedia(
            new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []),
            ['media_id' => (string) $mediaId, 'size' => 'thumb']
        );

        $this->assertSame('bytes', $response->getHeaders()['Accept-Ranges']);
    }

    /**
     * Emitted from a string expression, autoescaping turned the quotes into
     * &quot;, leaving the browser with a named target of «"_blank"» and no
     * noopener protection at all — on a link to an arbitrary third-party site.
     */
    public function testExternalAlbumLinkCarriesRealTargetAndNoopenerAttributes(): void
    {
        $this->albumRepository->create(
            Album::TYPE_EXTERNAL, 'Album externe', null, '2026-01-01', null, $this->scoutYearId,
            'https://photos.example.org/album', null, $this->authorId
        );

        $body = $this->controller->index(new Request('GET', '/gallery', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('target="_blank"', $body);
        $this->assertStringContainsString('rel="noopener noreferrer"', $body);
        $this->assertStringNotContainsString('target=&quot;_blank&quot;', $body);
    }

    public function testLocalAlbumLinkCarriesNoTargetAttribute(): void
    {
        $this->createLocalAlbum(null);

        $body = $this->controller->index(new Request('GET', '/gallery', [], [], [], []), [])->getBody();

        // Scoped to the album's own anchor, not the whole page: the site
        // footer carries a GitHub link that legitimately has
        // target="_blank", so a page-wide assertion can never pass no
        // matter how the album link is rendered.
        $this->assertSame(
            1,
            preg_match('#<a href="/gallery/\d+"[^>]*>#', $body, $albumAnchor),
            'the local album link should be rendered as a plain in-app href'
        );
        $this->assertStringNotContainsString('target=', $albumAnchor[0]);
    }

    /**
     * A title made entirely of non-ASCII characters slugified to the empty
     * string, so the browser was handed a bare ".zip".
     */
    public function testDownloadZipFallsBackToAUsableFilenameForANonAsciiTitle(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, '夏', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId
        );
        $this->createDoneMedia($id);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('bytes');
        $backend->method('size')->willReturn(strlen('bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->downloadZip(
            new Request('GET', '/gallery/' . $id . '/download', [], [], [], []),
            ['id' => (string) $id]
        );

        $this->assertSame(
            'attachment; filename="album-' . $id . '.zip"',
            $response->getHeaders()['Content-Disposition']
        );
    }

    public function testDownloadZipSlugifiesAnAccentedTitle(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Camp d\'été 2026 !', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId
        );
        $this->createDoneMedia($id);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('bytes');
        $backend->method('size')->willReturn(strlen('bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $response = $this->controller->downloadZip(
            new Request('GET', '/gallery/' . $id . '/download', [], [], [], []),
            ['id' => (string) $id]
        );

        $this->assertSame('attachment; filename="camp-d-t-2026.zip"', $response->getHeaders()['Content-Disposition']);
    }

    /**
     * Every entry used to be buffered in memory by addFromString() until
     * close(); each rendition is now spooled to a temp file and added by path,
     * and the finished archive is streamed straight off disk (audit M10). The
     * spool files must be gone as soon as downloadZip() returns; the one
     * remaining temp file is the archive itself, which the Response deletes
     * when it is sent.
     */
    public function testDownloadZipLeavesNoTemporaryFilesBehind(): void
    {
        $id = $this->createLocalAlbum(null);
        $this->createDoneMedia($id);
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn('fake-large-image-bytes');
        $backend->method('size')->willReturn(strlen('fake-large-image-bytes'));
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $spoolBefore = glob(sys_get_temp_dir() . '/gallery_zip_spool*') ?: [];
        $response = $this->controller->downloadZip(
            new Request('GET', '/gallery/' . $id . '/download', [], [], [], []),
            ['id' => (string) $id]
        );

        $this->assertSame(200, $response->getStatusCode());

        // No spool directory left behind.
        $this->assertSame($spoolBefore, glob(sys_get_temp_dir() . '/gallery_zip_spool*') ?: []);

        // The archive the response streams exists now and is removed when sent.
        $zipPath = $response->getBodyFilePath();
        $this->assertNotNull($zipPath);
        $this->assertFileExists((string) $zipPath);

        ob_start();
        $response->send();
        ob_end_clean();

        $this->assertFileDoesNotExist((string) $zipPath, 'the streamed archive is deleted after send()');
    }

    public function testIndexMarksAMigratingAlbumUnavailable(): void
    {
        $id = $this->createLocalAlbum(null);
        $this->albumRepository->startMigration($id, $this->locationId);

        $response = $this->controller->index(new Request('GET', '/gallery', [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('indisponible', mb_strtolower($response->getBody()));
    }

    // ————— The visibility period on the direct routes (issue #1112, SEC-013) —————

    /**
     * The scout year $n years before the current one — counted from the
     * year the application itself calls current (today's date), so these
     * tests mean the same thing whatever year they run in.
     */
    private function yearsAgo(int $n): int
    {
        $currentStart = (int) substr($this->scoutYearService->getCurrentYear()['label'], 0, 4);
        $start = $currentStart - $n;

        return $this->scoutYearService->ensureYear($start . '-' . ($start + 1));
    }

    private function createLocalAlbumIn(int $scoutYearId, ?int $sectionId): int
    {
        return $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Camp', null, '2022-01-01', $sectionId, $scoutYearId, null, $this->locationId,
            $this->authorId
        );
    }

    /**
     * The logged-in parent (member@test.be) becomes the address of an animé
     * of $sectionId this year — so that section is one of their linked
     * sections, the way a real parent's is.
     */
    private function linkParentToSection(int $sectionId): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('M1112')");
        $memberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, '
            . 'email_encrypted, email_blind_index, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $memberId, $this->yearsAgo(0),
            $encryption->encrypt('Léa', 'member_years.first_name'),
            $encryption->encrypt('Dupont', 'member_years.last_name'),
            $encryption->encrypt('member@test.be', 'member_years.email'),
            $encryption->blindIndex('member@test.be', 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('LOUV', 'Louveteau', 'identified', 1)"
        );
        $functionId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) '
            . 'VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $sectionId]);
    }

    private function backendServing(string $bytes): void
    {
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->method('get')->willReturn($bytes);
        $backend->method('size')->willReturn(strlen($bytes));
        $backend->method('size')->willReturn(strlen($bytes));
        $this->storageBackendFactory->method('create')->willReturn($backend);
    }

    /**
     * @return array<string, int> route => status code
     */
    private function statusOnEveryDirectRoute(int $albumId, int $mediaId): array
    {
        $statuses = [
            'show' => $this->controller->show(
                new Request('GET', '/gallery/' . $albumId, [], [], [], []),
                ['id' => (string) $albumId]
            )->getStatusCode(),
            'downloadZip' => $this->controller->downloadZip(
                new Request('GET', '/gallery/' . $albumId . '/download', [], [], [], []),
                ['id' => (string) $albumId]
            ),
            'downloadMedia' => $this->controller->downloadMedia(
                new Request('GET', '/gallery/media/' . $mediaId . '/download', [], [], [], []),
                ['media_id' => (string) $mediaId]
            )->getStatusCode(),
            'serveMedia' => $this->controller->serveMedia(
                new Request('GET', '/gallery/media/' . $mediaId . '/thumb', [], [], [], []),
                ['media_id' => (string) $mediaId, 'size' => 'thumb']
            )->getStatusCode(),
        ];
        $zip = $statuses['downloadZip'];
        $statuses['downloadZip'] = $zip->getStatusCode();
        if ($zip->getBodyFilePath() !== null) {
            @unlink((string) $zip->getBodyFilePath());
        }

        return $statuses;
    }

    private const REFUSED_EVERYWHERE = [
        'show' => 403, 'downloadZip' => 403, 'downloadMedia' => 403, 'serveMedia' => 403,
    ];

    private const SERVED_EVERYWHERE = [
        'show' => 200, 'downloadZip' => 200, 'downloadMedia' => 200, 'serveMedia' => 200,
    ];

    /**
     * The defect: the list kept a parent to two years, the direct routes
     * did not — a unit album from four years ago opened, zipped and served
     * to anybody logged in who counted ids.
     */
    public function testAUnitAlbumFromFourYearsAgoIsRefusedToAParentOnEveryDirectRoute(): void
    {
        $albumId = $this->createLocalAlbumIn($this->yearsAgo(4), null);
        $mediaId = $this->createDoneMedia($albumId);
        $this->backendServing('old-bytes');

        $this->assertSame(self::REFUSED_EVERYWHERE, $this->statusOnEveryDirectRoute($albumId, $mediaId));
    }

    public function testTheParentsOwnSectionsAlbumFromFourYearsAgoIsRefusedToo(): void
    {
        $this->linkParentToSection($this->sectionId);
        $albumId = $this->createLocalAlbumIn($this->yearsAgo(4), $this->sectionId);
        $mediaId = $this->createDoneMedia($albumId);
        $this->backendServing('old-bytes');

        $this->assertSame(self::REFUSED_EVERYWHERE, $this->statusOnEveryDirectRoute($albumId, $mediaId));
    }

    /**
     * The refusal is the one another section's album gets: the readable 403
     * page with its sentence, not a 404.
     */
    public function testTheRefusalOfAnOldAlbumIsTheUsualReadable403(): void
    {
        $albumId = $this->createLocalAlbumIn($this->yearsAgo(4), null);

        $response = $this->controller->show(
            new Request('GET', '/gallery/' . $albumId, [], [], [], []),
            ['id' => (string) $albumId]
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('pas accessible avec votre compte', $response->getBody());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function lastYearsAlbumProvider(): array
    {
        return ['a unit album' => [false], 'an album of the parent\'s own section' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lastYearsAlbumProvider')]
    public function testLastYearsAlbumIsServedToTheParent(bool $ofTheParentsSection): void
    {
        $this->linkParentToSection($this->sectionId);
        $this->backendServing('recent-bytes');
        $albumId = $this->createLocalAlbumIn($this->yearsAgo(1), $ofTheParentsSection ? $this->sectionId : null);
        $mediaId = $this->createDoneMedia($albumId);

        $this->assertSame(self::SERVED_EVERYWHERE, $this->statusOnEveryDirectRoute($albumId, $mediaId));
    }

    public function testAChiefOpensAnAlbumFromFourYearsAgo(): void
    {
        $albumId = $this->createLocalAlbumIn($this->yearsAgo(4), $this->sectionId);
        $mediaId = $this->createDoneMedia($albumId);
        $this->backendServing('old-bytes');
        AuthSession::login(1, 'chief@test.be', 'chief');

        $this->assertSame(self::SERVED_EVERYWHERE, $this->statusOnEveryDirectRoute($albumId, $mediaId));
    }

    /**
     * The list says the same thing as the routes: the old album is not
     * listed, last year's is.
     */
    public function testTheListShowsLastYearsAlbumAndNotTheOldOne(): void
    {
        $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Album de l an dernier', null, '2025-01-01', null, $this->yearsAgo(1),
            null, $this->locationId, $this->authorId
        );
        $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Album ancien', null, '2022-01-01', null, $this->yearsAgo(4),
            null, $this->locationId, $this->authorId
        );

        $body = $this->controller->index(new Request('GET', '/gallery', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Album de l an dernier', $body);
        $this->assertStringNotContainsString('Album ancien', $body);
    }

    // ————— The ZIP limit and its journal line (issue #1112) —————

    private function downloadZipOf(int $albumId): \Core\Http\Response
    {
        $response = $this->controller->downloadZip(
            new Request('GET', '/gallery/' . $albumId . '/download', [], [], [], []),
            ['id' => (string) $albumId]
        );
        if ($response->getBodyFilePath() !== null) {
            @unlink((string) $response->getBodyFilePath());
        }

        return $response;
    }

    public function testTheTenthZipWithinTheHourIsServedAndTheEleventhRefusedWith429(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $this->createDoneMedia($albumId);
        $this->backendServing('bytes');

        for ($i = 1; $i <= 10; $i++) {
            $this->assertSame(200, $this->downloadZipOf($albumId)->getStatusCode(), "ZIP #{$i}");
        }
        $refused = $this->downloadZipOf($albumId);

        $this->assertSame(429, $refused->getStatusCode());
        $this->assertStringContainsString(
            'Vous avez téléchargé beaucoup d&#039;albums en peu de temps — réessayez dans une heure.',
            $refused->getBody()
        );
        $this->assertSame('3600', $refused->getHeaders()['Retry-After']);
    }

    /**
     * Refused before any archive work: the storage is never read.
     */
    public function testARefusedZipReadsNothingFromStorage(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $this->createDoneMedia($albumId);
        $limiter = new ZipDownloadLimiter(new ZipDownloadRepository($this->pdo));
        for ($i = 0; $i < ZipDownloadLimiter::LIMIT; $i++) {
            $limiter->tryAcquire(1);
        }
        $backend = $this->createMock(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $backend->expects($this->never())->method('get');
        $this->storageBackendFactory->method('create')->willReturn($backend);

        $this->assertSame(429, $this->downloadZipOf($albumId)->getStatusCode());
    }

    /**
     * An album the caller may not see is refused for that reason, and
     * spends none of their budget.
     */
    public function testARefusedAlbumDoesNotSpendTheZipBudget(): void
    {
        $albumId = $this->createLocalAlbumIn($this->yearsAgo(4), null);

        $this->assertSame(403, $this->downloadZipOf($albumId)->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM gallery_zip_downloads')->fetchColumn());
    }

    public function testAZipDownloadWritesOneInfoJournalLineWithTheAlbumIdOnly(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $this->createDoneMedia($albumId);
        $this->backendServing('bytes');

        $this->assertSame(200, $this->downloadZipOf($albumId)->getStatusCode());

        $rows = $this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('gallery', $rows[0]['category']);
        $this->assertSame('gallery_album_zip_downloaded', $rows[0]['event_type']);
        $this->assertSame('info', $rows[0]['level']);
        $this->assertSame(1, (int) $rows[0]['user_account_id']);
        $this->assertSame(
            ['album_id' => $albumId, 'expected' => 1, 'included' => 1],
            json_decode((string) $rows[0]['context'], true)
        );
    }

    /** A storage that fails on command: the first $failures reads throw, the others serve $bytes. */
    private function backendFailingFirst(int $failures, string $bytes): void
    {
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);
        $calls = 0;
        $backend->method('get')->willReturnCallback(
            static function () use (&$calls, $failures, $bytes): string {
                if (++$calls <= $failures) {
                    throw new \RuntimeException('storage unavailable: gallery/secret-name.jpg');
                }

                return $bytes;
            }
        );
        $backend->method('size')->willReturn(strlen($bytes));
        $this->storageBackendFactory->method('create')->willReturn($backend);
    }

    /**
     * No media could be read: a readable error, not an empty archive, the
     * hourly budget intact, and a line the support can find.
     */
    public function testAZipOfWhichNothingCanBeReadIsAnErrorAndSpendsNoBudget(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $this->createDoneMediaNamed($albumId, 'IMG_0001.JPG');
        $this->createDoneMediaNamed($albumId, 'IMG_0002.JPG');
        $this->backendFailingFirst(PHP_INT_MAX, 'unused');

        $response = $this->downloadZipOf($albumId);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringContainsString('illisibles', $response->getBody());
        $this->assertNull($response->getBodyFilePath(), 'no archive is handed over');
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM gallery_zip_downloads')->fetchColumn());
        $rows = $this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('gallery_album_zip_unreadable', $rows[0]['event_type']);
        $this->assertSame('warning', $rows[0]['level']);
        $this->assertSame(1, (int) $rows[0]['user_account_id']);
        $this->assertSame(
            ['album_id' => $albumId, 'expected' => 2, 'included' => 0],
            json_decode((string) $rows[0]['context'], true)
        );
        $this->assertStringNotContainsString('secret-name', (string) $rows[0]['context']);
        $this->assertStringNotContainsString('IMG_000', (string) $rows[0]['context']);
    }

    /** Giving the attempt back also leaves the earlier ones alone. */
    public function testAnUnreadableZipGivesBackOnlyItsOwnAttempt(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $this->createDoneMedia($albumId);
        $this->pdo->prepare('INSERT INTO gallery_zip_downloads (user_account_id, created_at) VALUES (1, ?)')
            ->execute([\Core\Config\AppClock::now()->modify('-5 minutes')->format('Y-m-d H:i:s')]);
        $this->backendFailingFirst(PHP_INT_MAX, 'unused');

        $this->downloadZipOf($albumId);

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM gallery_zip_downloads')->fetchColumn());
    }

    /** Part of the album could not be read: the archive is handed over, says so, and the line is a warning. */
    public function testAZipThatLacksSomeMediaSaysSoInsideAndInTheJournal(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $this->createDoneMediaNamed($albumId, 'IMG_0001.JPG');
        $this->createDoneMediaNamed($albumId, 'IMG_0002.JPG');
        $this->createDoneMediaNamed($albumId, 'IMG_0003.JPG');
        $this->backendFailingFirst(2, 'the-photo');

        $response = $this->controller->downloadZip(
            new Request('GET', '/gallery/' . $albumId . '/download', [], [], [], []),
            ['id' => (string) $albumId]
        );

        $this->assertSame(200, $response->getStatusCode());
        $zipPath = (string) $response->getBodyFilePath();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $notice = (string) $zip->getFromName('ARCHIVE_INCOMPLETE.txt');
        $zip->close();
        @unlink($zipPath);

        $this->assertCount(2, $names, 'one photo and the notice');
        $this->assertStringContainsString('2 médias sur 3 n\'ont pas pu être lus', $notice);
        $this->assertStringNotContainsString('IMG_000', $notice);
        $this->assertStringNotContainsString('secret-name', $notice);
        $row = $this->pdo->query('SELECT * FROM event_log')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('gallery_album_zip_downloaded', $row['event_type']);
        $this->assertSame('warning', $row['level']);
        $this->assertSame(
            ['album_id' => $albumId, 'expected' => 3, 'included' => 1],
            json_decode((string) $row['context'], true)
        );
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM gallery_zip_downloads')->fetchColumn());
    }

    /**
     * The controller of this test, its archive writing made to fail on
     * command: $failEntries entries are refused (a full disk), and the
     * final write is refused when $failClose.
     */
    private function controllerWithArchiveWriteFailing(int $failEntries, bool $failClose): GalleryController
    {
        return new class (
            $this->twig, $this->albumService, $this->mediaService, $this->mediaRepository, $this->memberService,
            $this->sectionService, $this->scoutYearService, $this->storageBackendFactory, $this->storageLocationService,
            $this->galleryLocationService, $this->zipDownloadLimiter, $this->journalService,
            $failEntries, $failClose
        ) extends GalleryController {
            private int $failEntries;
            private bool $failClose;

            public function __construct(
                mixed $twig, mixed $albums, mixed $media, mixed $mediaRepository, mixed $members, mixed $sections,
                mixed $years, mixed $factory, mixed $locations, mixed $galleryLocations, mixed $limiter, mixed $journal,
                int $failEntries, bool $failClose
            ) {
                parent::__construct(
                    $twig, $albums, $media, $mediaRepository, $members, $sections, $years, $factory, $locations,
                    $galleryLocations, $limiter, $journal
                );
                $this->failEntries = $failEntries;
                $this->failClose = $failClose;
            }

            protected function addSpooledEntry(\ZipArchive $zip, string $spoolPath, string $entryName): bool
            {
                if ($this->failEntries > 0) {
                    $this->failEntries--;

                    return false;
                }

                return parent::addSpooledEntry($zip, $spoolPath, $entryName);
            }

            protected function closeArchive(\ZipArchive $zip): bool
            {
                if ($this->failClose) {
                    $zip->unchangeAll();
                    $zip->close();

                    return false;
                }

                return parent::closeArchive($zip);
            }
        };
    }

    /** A media whose entry could not be written is a missing media, never a complete archive. */
    public function testAnEntryThatCouldNotBeWrittenCountsAsMissing(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $this->createDoneMediaNamed($albumId, 'IMG_0001.JPG');
        $this->createDoneMediaNamed($albumId, 'IMG_0002.JPG');
        $this->backendServing('the-photo');

        $response = $this->controllerWithArchiveWriteFailing(1, false)->downloadZip(
            new Request('GET', '/gallery/' . $albumId . '/download', [], [], [], []),
            ['id' => (string) $albumId]
        );

        $this->assertSame(200, $response->getStatusCode());
        $zipPath = (string) $response->getBodyFilePath();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $notice = (string) $zip->getFromName('ARCHIVE_INCOMPLETE.txt');
        $this->assertSame(2, $zip->numFiles, 'one photo and the notice');
        $zip->close();
        @unlink($zipPath);

        $this->assertStringContainsString('1 média sur 2', $notice);
        $row = $this->pdo->query('SELECT * FROM event_log')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('warning', $row['level']);
        $this->assertSame(
            ['album_id' => $albumId, 'expected' => 2, 'included' => 1],
            json_decode((string) $row['context'], true)
        );
    }

    /** Every entry refused: the same answer as an album nothing of which could be read. */
    public function testAZipWhoseEveryEntryWasRefusedIsAnErrorAndSpendsNoBudget(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $this->createDoneMediaNamed($albumId, 'IMG_0001.JPG');
        $this->backendServing('the-photo');

        $response = $this->controllerWithArchiveWriteFailing(5, false)->downloadZip(
            new Request('GET', '/gallery/' . $albumId . '/download', [], [], [], []),
            ['id' => (string) $albumId]
        );

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM gallery_zip_downloads')->fetchColumn());
    }

    /** An archive that could not be written out is not handed over, and is not counted. */
    public function testAnArchiveThatCouldNotBeFinalisedIsNotHandedOverNorCounted(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $this->createDoneMedia($albumId);
        $this->backendServing('the-photo');

        $response = $this->controllerWithArchiveWriteFailing(0, true)->downloadZip(
            new Request('GET', '/gallery/' . $albumId . '/download', [], [], [], []),
            ['id' => (string) $albumId]
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertNull($response->getBodyFilePath());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM gallery_zip_downloads')->fetchColumn());
        $rows = $this->pdo->query('SELECT event_type, level FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame([['event_type' => 'gallery_album_zip_unreadable', 'level' => 'warning']], $rows);
    }

    /** Nothing failed: the archive carries no notice. */
    public function testACompleteZipCarriesNoNotice(): void
    {
        $albumId = $this->createLocalAlbum(null);
        $this->createDoneMedia($albumId);
        $this->backendServing('bytes');

        $response = $this->controller->downloadZip(
            new Request('GET', '/gallery/' . $albumId . '/download', [], [], [], []),
            ['id' => (string) $albumId]
        );

        $zipPath = (string) $response->getBodyFilePath();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $this->assertFalse($zip->getFromName('ARCHIVE_INCOMPLETE.txt'));
        $this->assertSame(1, $zip->numFiles);
        $zip->close();
        @unlink($zipPath);
    }

    public function testARefusedZipWritesNoJournalLine(): void
    {
        $albumId = $this->createLocalAlbumIn($this->yearsAgo(4), null);

        $this->downloadZipOf($albumId);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn());
    }
}
