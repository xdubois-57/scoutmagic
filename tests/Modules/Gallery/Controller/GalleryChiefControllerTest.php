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
use Tests\RequestWithInput;
use Core\Import\MemberYearRepository;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\Gallery\Controller\GalleryChiefController;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\MediaRepository;
use Core\Storage\Location\StorageLocation;
use Core\Storage\Location\StorageLocationRepository;
use Modules\Gallery\Service\AlbumService;
use Modules\Gallery\Service\FfmpegAvailability;
use Modules\Gallery\Service\GalleryAccessService;
use Modules\Gallery\Service\MediaService;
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
use Modules\Gallery\Service\GalleryLocationService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class GalleryChiefControllerTest extends TestCase
{
    private GalleryLocationService $galleryLocationService;

    private \PDO $pdo;
    private GalleryChiefController $controller;
    private AlbumRepository $albumRepository;
    private MediaRepository $mediaRepository;
    private StorageLocationRepository $storageLocationRepository;
    private int $authorId;
    private int $scoutYearId;
    private int $locationId;
    private int $sectionId;
    private Environment $twig;
    private AlbumService $albumService;
    private MediaService $mediaService;
    private SectionService $sectionService;
    private SettingService $settingService;
    private StorageLocationService $storageLocationService;
    private string $chunkStorageDir;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $this->albumRepository = GalleryTestHelper::albumRepository($this->pdo);
        $this->mediaRepository = new MediaRepository($this->pdo);
        $memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, $memberBadgeRepository)
);
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $memberService = new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $encryption)
);
        $scoutYearService = new ScoutYearService($this->pdo);
        $settingService = $this->createStub(SettingService::class);
        $settingService->method('get')->willReturnCallback(fn($key, $module, $default) => $default);

        $accessService = $this->createStub(GalleryAccessService::class);
        $accessService->method('canManageAlbum')->willReturn(true);
        $accessService->method('getManagedSectionIds')->willReturn([]);
        $this->storageLocationRepository = new StorageLocationRepository($this->pdo, $encryption);
        $storageLocationRepository = $this->storageLocationRepository;
        $storageBackendFactory = $this->createStub(StorageBackendFactory::class);
        $storageWiring = GalleryStorageWiring::build(
                $this->pdo, $encryption, $settingService, sys_get_temp_dir(), $this->albumRepository
            );
        $storageLocationService = $storageWiring->locationService;
        $this->galleryLocationService = $storageWiring->galleryLocations;

        $schedulerService = new SchedulerService(new SchedulerRepository($this->pdo));
        $uploadHandler = new UploadHandler(new FileRepository($this->pdo), sys_get_temp_dir());
        $albumService = new AlbumService(
            $this->albumRepository, $this->mediaRepository, $accessService, $this->createStub(UrlMetadataFetcher::class),
            $storageBackendFactory, $storageLocationRepository, $storageLocationService, $this->galleryLocationService, $scoutYearService, $settingService,
            $schedulerService, $uploadHandler
        );
        $mediaService = new MediaService(
            $this->mediaRepository, $this->albumRepository, $uploadHandler, $schedulerService,
            $settingService, $accessService, $storageBackendFactory, $this->galleryLocationService, $this->createStub(FfmpegAvailability::class)
        );
        $this->albumService = $albumService;
        $this->mediaService = $mediaService;
        $this->sectionService = $sectionService;
        $this->settingService = $settingService;
        $this->storageLocationService = $storageLocationService;

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->authorId = (int) $this->pdo->lastInsertId();

        $this->locationId = $storageLocationRepository->create(
            StorageLocationType::Local, 'Stockage local', new LocalLocationConfig('gallery'), null
        );

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)');
        $stmt->execute([$branchId, 'MEUTE_A', 'Meute A']);
        $this->sectionId = (int) $this->pdo->lastInsertId();

        $moduleViews = dirname(__DIR__, 4) . '/modules/gallery/views';
        $twig = TestTwig::create(['gallery' => $moduleViews]);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'chief');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/gallery/create');
        $twig->addGlobal('route_breadcrumb', ['label' => 'Nouvel album', 'parents' => ["Espace animateurs"]]);
        $twig->addGlobal('csp_nonce', 'test-nonce');

        $this->twig = $twig;
        $this->chunkStorageDir = sys_get_temp_dir() . '/gallery_chunk_test_' . uniqid();
        mkdir($this->chunkStorageDir, 0755, true);
        $this->controller = new GalleryChiefController(
            $twig, $albumService, $mediaService, $this->mediaRepository, $accessService, $sectionService, $settingService,
            $storageLocationRepository, $storageLocationService, $this->galleryLocationService, new \Core\File\ChunkedUploadStore($this->chunkStorageDir),
            journal: new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo)),
            creations: new \Core\Creation\CreationGuard(new \Core\Creation\CreationClaimRepository($this->pdo))
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login($this->authorId, 'chief@test.be', 'chief');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        foreach (glob($this->chunkStorageDir . '/temp/chunked_uploads/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->chunkStorageDir . '/temp/chunked_uploads');
        @rmdir($this->chunkStorageDir . '/temp');
        @rmdir($this->chunkStorageDir);
    }

    private function csrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        return $token;
    }

    /**
     * A controller wired to an access service that refuses every album — the
     * "a chief who does not manage this section" case. The album/media
     * services keep the permissive mock, so what is under test is the
     * controller's own guard, not theirs.
     */
    private function controllerDenyingEveryAlbum(?\Core\Journal\JournalService $journal = null): GalleryChiefController
    {
        $accessService = $this->createStub(GalleryAccessService::class);
        $accessService->method('canManageAlbum')->willReturn(false);
        $accessService->method('getManagedSectionIds')->willReturn([]);

        return new GalleryChiefController(
            $this->twig, $this->albumService, $this->mediaService, $this->mediaRepository, $accessService,
            $this->sectionService, $this->settingService, $this->storageLocationRepository, $this->storageLocationService, $this->galleryLocationService,
            new \Core\File\ChunkedUploadStore($this->chunkStorageDir),
            journal: $journal
        );
    }

    private function createExternalAlbum(): int
    {
        return $this->albumRepository->create(
            Album::TYPE_EXTERNAL, 'Album externe', null, '2026-01-01', null, $this->scoutYearId,
            'https://photos.example.org/album', null, $this->authorId
        );
    }

    private function createLocalAlbum(): int
    {
        return $this->albumRepository->create(Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
    }

    private function createDelegatedAlbum(): int
    {
        return $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Album délégué', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId,
            $this->authorId, 'some_owner_type', 42
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonRequest(array $data, string $path = '/gallery/1/delete'): Request
    {
        $request = new RequestWithInput('POST', $path, [], [], [], [], json_encode($data));
        return $request;
    }

    public function testManageListsAllAlbums(): void
    {
        $this->createLocalAlbum();

        $response = $this->controller->manage(new Request('GET', '/gallery/manage', [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Camp', $response->getBody());
    }

    public function testStoreRequiresCsrf(): void
    {
        $request = new Request('POST', '/gallery', [], ['title' => 'Camp', 'album_date' => '2026-01-01', '_csrf_token' => 'bad'], [], []);

        $response = $this->controller->store($request, []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
    }

    public function testStoreCreatesLocalAlbumAndRedirects(): void
    {
        $token = $this->csrfToken();
        $request = new Request('POST', '/gallery', [], [
            'type' => 'local', 'title' => 'Camp d\'été', 'album_date' => '2026-07-01', '_csrf_token' => $token,
        ], [], []);

        $response = $this->controller->store($request, []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM gallery_albums')->fetchColumn());
    }

    public function testStoreAlwaysUsesTheDefaultStorageLocationEvenIfClientSendsAnother(): void
    {
        $otherLocationId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Autre emplacement', new LocalLocationConfig('gallery2'), null
        );
        $token = $this->csrfToken();
        // A malicious/buggy client sending location_id must never
        // influence which location is actually used — the field simply
        // isn't read by the controller anymore.
        $request = new Request('POST', '/gallery', [], [
            'type' => 'local', 'title' => 'Camp d\'été', 'album_date' => '2026-07-01',
            'location_id' => (string) $otherLocationId, '_csrf_token' => $token,
        ], [], []);

        $this->controller->store($request, []);

        $albumId = (int) $this->pdo->query('SELECT id FROM gallery_albums ORDER BY id DESC LIMIT 1')->fetchColumn();
        $this->assertSame($this->locationId, $this->albumRepository->findById($albumId)->locationId);
    }

    public function testStoreRejectsEmptyTitleWith422(): void
    {
        $token = $this->csrfToken();
        $request = new Request('POST', '/gallery', [], [
            'type' => 'local', 'title' => '', 'album_date' => '2026-07-01', '_csrf_token' => $token,
        ], [], []);

        $response = $this->controller->store($request, []);

        $this->assertSame(422, $response->getStatusCode());
    }

    /**
     * module.json's role_min only says "a chief"; WHICH sections that chief
     * manages is this module's own rule, enforced on every write path but not
     * here — so the form used to render another section's whole media grid to
     * a chief who cannot touch any of it, contradicting the can_edit flag
     * manage() computes for the very link that leads here.
     */
    public function testEditReturns403WhenTheChiefDoesNotManageTheAlbumsSection(): void
    {
        $id = $this->createLocalAlbum();

        $response = $this->controllerDenyingEveryAlbum()->edit(
            new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []),
            ['id' => (string) $id]
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testEditStillReturns404ForAnUnknownAlbumEvenWhenAccessIsDenied(): void
    {
        $response = $this->controllerDenyingEveryAlbum()->edit(
            new Request('GET', '/gallery/999/edit', [], [], [], []),
            ['id' => '999']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * Another module's action ("Partager") shows on the edit page of an
     * existing album, through the registry — never on the creation form,
     * and not at all when nothing is registered.
     */
    public function testEditShowsTheActionsOtherModulesContribute(): void
    {
        $id = $this->createLocalAlbum();
        $registry = new \Modules\Gallery\Service\AlbumActionRegistry();
        $registry->register(new class implements \Modules\Gallery\Api\AlbumActionProviderInterface {
            public function actionsFor(int $albumId): array
            {
                return [new \Modules\Gallery\Api\AlbumAction(
                    'Partager',
                    '/medias-sociaux/nouvelle/album/' . $albumId,
                    'bi-share',
                    true
                )];
            }

            public function noteFor(int $albumId): ?\Modules\Gallery\Api\AlbumNote
            {
                return null;
            }
        });
        $withActions = new GalleryChiefController(
            $this->twig, $this->albumService, $this->mediaService, $this->mediaRepository,
            $this->createConfiguredStub(GalleryAccessService::class, ['canManageAlbum' => true, 'getManagedSectionIds' => []]),
            $this->sectionService, $this->settingService, $this->storageLocationRepository, $this->storageLocationService,
            $this->galleryLocationService, new \Core\File\ChunkedUploadStore($this->chunkStorageDir), albumActions: $registry
        );

        $html = $withActions->edit(new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []), ['id' => (string) $id])
            ->getBody();
        $this->assertStringContainsString('data-album-actions', $html);
        $this->assertStringContainsString('href="/medias-sociaux/nouvelle/album/' . $id . '"', $html);
        // An icon-only action keeps its label where a screen reader and a
        // hovering pointer can both find it, and nowhere else.
        $this->assertStringContainsString('aria-label="Partager"', $html);
        $this->assertStringContainsString('title="Partager"', $html);
        $this->assertStringNotContainsString('</i> Partager', $html);

        $plain = $this->controller->edit(new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []), ['id' => (string) $id])
            ->getBody();
        $this->assertStringNotContainsString('data-album-actions', $plain);
    }

    public function testEditIsAllowedForAManagedAlbum(): void
    {
        $id = $this->createLocalAlbum();

        $response = $this->controller->edit(
            new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []),
            ['id' => (string) $id]
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * A failed media kept its spinner on the edit page for good, which is
     * exactly the « en traitement » the animateur was left with (issue
     * #1449). It now shows the warning sign and the reason the task wrote.
     */
    public function testEditShowsWhyAMediaFailedInsteadOfASpinner(): void
    {
        $id = $this->createLocalAlbum();
        $fileId = (new FileRepository($this->pdo))->create('gallery/x.jpg', 'x.jpg', 'image/jpeg', 1, 'identified', 'gallery', null);
        $mediaId = $this->mediaRepository->create($id, 'photo', $fileId, 0, 'x.jpg');
        $this->mediaRepository->markFailed($mediaId, 'Cette photo est trop lourde pour être traitée par le serveur.');

        $html = $this->controller->edit(new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []), ['id' => (string) $id])
            ->getBody();

        $this->assertStringContainsString('Cette photo est trop lourde pour être traitée par le serveur.', $html);
        $this->assertStringContainsString('bi-exclamation-triangle', $html);
        $this->assertStringNotContainsString('spinner-border', $html);
    }

    public function testEditShowsAGenericReasonForAMediaFailedWithoutOne(): void
    {
        $id = $this->createLocalAlbum();
        $fileId = (new FileRepository($this->pdo))->create('gallery/x.jpg', 'x.jpg', 'image/jpeg', 1, 'identified', 'gallery', null);
        $mediaId = $this->mediaRepository->create($id, 'video', $fileId, 0, 'x.mp4');
        $this->mediaRepository->markFailed($mediaId);

        $html = $this->controller->edit(new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []), ['id' => (string) $id])
            ->getBody();

        $this->assertStringContainsString('<p class="small text-danger mt-1 mb-0">Échec du traitement</p>', $html);
    }

    /**
     * An album that pins no location sits on the default and has not been
     * told so. The edit page read the raw column, so it announced « Non
     * défini » about an album whose files are plainly somewhere — the
     * same defect fixed on the configuration screen, on the one other
     * page that prints a location.
     *
     * Opening a form must also write nothing: resolving pins the album,
     * which is right before touching its files and wrong for a page that
     * is only being looked at.
     */
    public function testEditNamesTheDefaultLocationForAnAlbumThatPinsNoneAndWritesNothing(): void
    {
        $id = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId
        );
        $this->storageLocationRepository->setDefault($this->locationId);
        $expected = $this->storageLocationRepository->findById($this->locationId)?->label;
        $this->assertNotNull($expected);

        $body = $this->controller->edit(
            new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []),
            ['id' => (string) $id]
        )->getBody();

        $this->assertStringContainsString($expected, $body);
        $this->assertStringNotContainsString('Non défini', $body);
        $this->assertNull($this->albumRepository->findById($id)?->locationId);
    }

    /**
     * The delete button used to be nested inside the "type == local" block, so
     * there was simply no way to delete an external album from the UI even
     * though the route always accepted it.
     */
    public function testEditRendersTheDeleteButtonForAnExternalAlbum(): void
    {
        $id = $this->createExternalAlbum();

        $body = $this->controller->edit(
            new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []),
            ['id' => (string) $id]
        )->getBody();

        $this->assertStringContainsString('gallery-delete-album', $body);
        $this->assertStringContainsString('/gallery/' . $id . '/delete', $body);
    }

    public function testEditStillRendersTheDeleteButtonForALocalAlbum(): void
    {
        $id = $this->createLocalAlbum();

        $body = $this->controller->edit(
            new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []),
            ['id' => (string) $id]
        )->getBody();

        $this->assertStringContainsString('gallery-delete-album', $body);
    }

    /**
     * The list used to print a hardcoded "Section spécifique" for every scoped
     * album, so it never told a chief which section an album belonged to.
     */
    public function testManageShowsTheRealSectionName(): void
    {
        $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Camp meute', null, '2026-01-01', $this->sectionId, $this->scoutYearId,
            null, $this->locationId, $this->authorId
        );

        $body = $this->controller->manage(new Request('GET', '/gallery/manage', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Meute A', $body);
        $this->assertStringNotContainsString('Section spécifique', $body);
    }

    public function testManageLabelsAUnitWideAlbumAsSuch(): void
    {
        $this->createLocalAlbum();

        $body = $this->controller->manage(new Request('GET', '/gallery/manage', [], [], [], []), [])->getBody();

        $this->assertStringContainsString("Toute l'unité", $body);
    }

    public function testEditReturns404ForUnknownAlbum(): void
    {
        $response = $this->controller->edit(new Request('GET', '/gallery/999/edit', [], [], [], []), ['id' => '999']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testEditBreadcrumbShowsTheRealAlbumTitle(): void
    {
        // modules/gallery/module.json's /gallery/{id}/edit route only
        // declares the static "Modifier l'album" label — the edit page's
        // own breadcrumb_current (album title) is what actually surfaces
        // in the trail, same pattern as News's editorContext().
        $id = $this->createLocalAlbum();

        $response = $this->controller->edit(new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []), ['id' => (string) $id]);

        $this->assertMatchesRegularExpression(
            '/aria-current="page">\s*Camp\s*</',
            $response->getBody()
        );
    }

    public function testCreateBreadcrumbFallsBackToStaticLabel(): void
    {
        // No album yet on the create page — breadcrumb_current is null,
        // so the route's static breadcrumb.label applies via Twig's
        // default() filter.
        $response = $this->controller->create(new Request('GET', '/gallery/create', [], [], [], []), []);

        $this->assertMatchesRegularExpression(
            '/aria-current="page">\s*Nouvel album\s*</',
            $response->getBody()
        );
    }

    public function testAlbumFormNoLongerHasABackButton(): void
    {
        // The breadcrumb now covers navigating back to the album list —
        // the page's own "Retour" button to /gallery/manage was removed.
        $id = $this->createLocalAlbum();

        $response = $this->controller->edit(new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []), ['id' => (string) $id]);

        $this->assertStringNotContainsString('Retour', $response->getBody());
        $this->assertStringNotContainsString('/gallery/manage', $response->getBody());
    }

    public function testUpdateChangesTitle(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();
        $request = new Request('POST', '/gallery/' . $id, [], [
            'title' => 'Nouveau titre', 'album_date' => '2026-01-01', '_csrf_token' => $token,
        ], [], []);

        $response = $this->controller->update($request, ['id' => (string) $id]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Nouveau titre', $this->albumRepository->findById($id)->title);
    }

    public function testDeleteRequiresCsrf(): void
    {
        $id = $this->createLocalAlbum();
        $response = $this->controller->delete($this->jsonRequest(['_csrf_token' => 'bad']), ['id' => (string) $id]);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testDeleteRemovesTheAlbum(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();
        $backend = $this->createStub(\Core\Storage\Location\Backend\StorageBackendInterface::class);

        $response = $this->controller->delete($this->jsonRequest(['_csrf_token' => $token]), ['id' => (string) $id]);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertNull($this->albumRepository->findById($id));
    }

    public function testUploadMediaReturns404ForUnknownAlbum(): void
    {
        $token = $this->csrfToken();
        $request = new Request('POST', '/gallery/999/media', [], ['_csrf_token' => $token], [], []);

        $response = $this->controller->uploadMedia($request, ['id' => '999']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testUploadMediaReturns400WhenNoFileSent(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();
        $request = new Request('POST', '/gallery/' . $id . '/media', [], ['_csrf_token' => $token], [], []);

        $response = $this->controller->uploadMedia($request, ['id' => (string) $id]);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testUploadMediaSucceedsWithAFile(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();

        $path = tempnam(sys_get_temp_dir(), 'gallery_test_') . '.jpg';
        $image = imagecreatetruecolor(10, 10);
        imagejpeg($image, $path);
        imagedestroy($image);
        $_FILES['file'] = ['name' => 'photo.jpg', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path), 'type' => 'image/jpeg'];

        $request = new Request('POST', '/gallery/' . $id . '/media', [], ['_csrf_token' => $token], [], []);
        $response = $this->controller->uploadMedia($request, ['id' => (string) $id]);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame(1, $this->mediaRepository->countByAlbumId($id));

        unset($_FILES['file']);
    }

    public function testReorderMediaValidatesIds(): void
    {
        $id = $this->createLocalAlbum();
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('a', 'a', 'image/jpeg', 1, 'identified')");
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();
        $this->mediaRepository->create($id, 'photo', $fileId, 0, null);
        $token = $this->csrfToken();

        $response = $this->controller->reorderMedia($this->jsonRequest(['ordered_ids' => [999999], '_csrf_token' => $token]), ['id' => (string) $id]);

        $this->assertSame(422, $response->getStatusCode());
    }

    public function testDeleteMediaReturns404WhenMediaBelongsToAnotherAlbum(): void
    {
        $id1 = $this->createLocalAlbum();
        $id2 = $this->albumRepository->create(Album::TYPE_LOCAL, 'Autre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('a', 'a', 'image/jpeg', 1, 'identified')");
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();
        $mediaId = $this->mediaRepository->create($id2, 'photo', $fileId, 0, null);
        $token = $this->csrfToken();

        $response = $this->controller->deleteMedia($this->jsonRequest(['_csrf_token' => $token]), ['id' => (string) $id1, 'media_id' => (string) $mediaId]);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testSetCoverRequiresCsrf(): void
    {
        $id = $this->createLocalAlbum();
        $response = $this->controller->setCover($this->jsonRequest(['media_id' => 1, '_csrf_token' => 'bad']), ['id' => (string) $id]);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testRefreshOgReturnsErrorForLocalAlbum(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();

        $response = $this->controller->refreshOg($this->jsonRequest(['_csrf_token' => $token]), ['id' => (string) $id]);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testEditNeverRendersMigrationUiOnTheChiefPage(): void
    {
        // Migration is triggered from Configuration > Galerie (superadmin)
        // now — see GalleryConfigControllerTest — never from this page,
        // even when another location is available to migrate to.
        $id = $this->createLocalAlbum();
        $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Autre emplacement', new LocalLocationConfig('gallery2'), null
        );

        $response = $this->controller->edit(new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []), ['id' => (string) $id]);

        $this->assertStringNotContainsString('gallery-migrate-start', $response->getBody());
    }

    public function testEditHidesUploadZoneAndShowsUnavailableWhileMigrating(): void
    {
        $id = $this->createLocalAlbum();
        $targetId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Autre emplacement', new LocalLocationConfig('gallery2'), null
        );
        $this->albumRepository->startMigration($id, $targetId);

        $response = $this->controller->edit(new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []), ['id' => (string) $id]);

        $this->assertStringContainsString('Album indisponible', $response->getBody());
        $this->assertStringNotContainsString('gallery-upload-zone', $response->getBody());
    }

    public function testEditReturns404ForADelegatedAlbum(): void
    {
        $id = $this->createDelegatedAlbum();

        $response = $this->controller->edit(new Request('GET', '/gallery/' . $id . '/edit', [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testUpdateReturns404ForADelegatedAlbum(): void
    {
        $id = $this->createDelegatedAlbum();
        $token = $this->csrfToken();
        $request = new Request('POST', '/gallery/' . $id, [], [
            'title' => 'Nouveau titre', 'album_date' => '2026-01-01', '_csrf_token' => $token,
        ], [], []);

        $response = $this->controller->update($request, ['id' => (string) $id]);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testUploadMediaReturns404ForADelegatedAlbum(): void
    {
        $id = $this->createDelegatedAlbum();
        $token = $this->csrfToken();
        $request = new Request('POST', '/gallery/' . $id . '/media', [], ['_csrf_token' => $token], [], []);

        $response = $this->controller->uploadMedia($request, ['id' => (string) $id]);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testReorderMediaReturns404ForADelegatedAlbum(): void
    {
        $id = $this->createDelegatedAlbum();
        $token = $this->csrfToken();

        $response = $this->controller->reorderMedia($this->jsonRequest(['ordered_ids' => [], '_csrf_token' => $token]), ['id' => (string) $id]);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDeleteMediaReturns404ForADelegatedAlbum(): void
    {
        $id = $this->createDelegatedAlbum();
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('a', 'a', 'image/jpeg', 1, 'identified')");
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();
        $mediaId = $this->mediaRepository->create($id, 'photo', $fileId, 0, null);
        $token = $this->csrfToken();

        $response = $this->controller->deleteMedia($this->jsonRequest(['_csrf_token' => $token]), ['id' => (string) $id, 'media_id' => (string) $mediaId]);

        $this->assertSame(404, $response->getStatusCode());
    }

    // --- Chunked upload (audit M2) ---

    private const CHUNK_UPLOAD_ID = 'dddddddddddddddddddddddddddddddd';

    /**
     * Puts $bytes into a temp file registered as this request's uploaded
     * chunk, and returns the matching Request. Caller must unset
     * $_FILES['file'] when done (mirrors testUploadMediaSucceedsWithAFile).
     */
    private function chunkRequest(int $albumId, string $bytes, int $offset, bool $isLast, string $token, string $name = 'video.jpg'): Request
    {
        $path = tempnam(sys_get_temp_dir(), 'gallery_chunk_');
        file_put_contents($path, $bytes);
        $_FILES['file'] = ['name' => 'chunk', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes), 'type' => 'application/octet-stream'];

        return new Request('POST', '/gallery/' . $albumId . '/media', [], [
            '_csrf_token' => $token,
            'upload_id' => self::CHUNK_UPLOAD_ID,
            'chunk_offset' => (string) $offset,
            'last' => $isLast ? '1' : '0',
            'name' => $name,
        ], [], []);
    }

    public function testChunkedUploadAssemblesAndCreatesTheMedia(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();

        // A real JPEG split in two — the assembled file must pass the same
        // real-MIME validation as a single-POST upload.
        $imgPath = tempnam(sys_get_temp_dir(), 'gallery_test_') . '.jpg';
        $image = imagecreatetruecolor(10, 10);
        imagejpeg($image, $imgPath);
        imagedestroy($image);
        $bytes = (string) file_get_contents($imgPath);
        unlink($imgPath);
        $half = intdiv(strlen($bytes), 2);

        $first = $this->controller->uploadMedia($this->chunkRequest($id, substr($bytes, 0, $half), 0, false, $token), ['id' => (string) $id]);
        $firstDecoded = json_decode($first->getBody(), true);
        $this->assertTrue($firstDecoded['success']);
        $this->assertSame($half, $firstDecoded['received']);
        $this->assertSame(0, $this->mediaRepository->countByAlbumId($id));

        $second = $this->controller->uploadMedia($this->chunkRequest($id, substr($bytes, $half), $half, true, $token), ['id' => (string) $id]);
        $secondDecoded = json_decode($second->getBody(), true);

        $this->assertTrue($secondDecoded['success']);
        $this->assertArrayHasKey('media_id', $secondDecoded);
        $this->assertSame(1, $this->mediaRepository->countByAlbumId($id));
        // The assembled temp file is discarded after being consumed.
        $this->assertSame([], glob($this->chunkStorageDir . '/temp/chunked_uploads/*.part') ?: []);

        unset($_FILES['file']);
    }

    public function testChunkedUploadRejectsAnOutOfOrderChunkWith409AndTheRealSize(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();

        $this->controller->uploadMedia($this->chunkRequest($id, 'abcdef', 0, false, $token), ['id' => (string) $id]);
        $response = $this->controller->uploadMedia($this->chunkRequest($id, 'ghijkl', 100, false, $token), ['id' => (string) $id]);

        $this->assertSame(409, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertSame(6, $decoded['received']);

        unset($_FILES['file']);
    }

    public function testChunkedUploadReChecksAuthorisationOnEveryChunk(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();

        // MediaService::assertCanUpload() is the chunk path's gate, so the
        // DENYING access service must sit inside MediaService here (the
        // shared setUp keeps a permissive one there).
        $accessService = $this->createStub(GalleryAccessService::class);
        $accessService->method('canManageAlbum')->willReturn(false);
        $accessService->method('getManagedSectionIds')->willReturn([]);
        $denyingMediaService = new MediaService(
            $this->mediaRepository, $this->albumRepository,
            new UploadHandler(new FileRepository($this->pdo), sys_get_temp_dir()),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->settingService, $accessService, $this->createStub(StorageBackendFactory::class),
            $this->galleryLocationService, $this->createStub(FfmpegAvailability::class)
        );
        $denying = new GalleryChiefController(
            $this->twig, $this->albumService, $denyingMediaService, $this->mediaRepository, $accessService,
            $this->sectionService, $this->settingService, $this->storageLocationRepository, $this->storageLocationService, $this->galleryLocationService,
            new \Core\File\ChunkedUploadStore($this->chunkStorageDir)
        );

        $response = $denying->uploadMedia($this->chunkRequest($id, 'abcdef', 0, false, $token), ['id' => (string) $id]);

        // Refused BEFORE any byte lands on disk — an unauthorised caller
        // cannot consume temp space chunk by chunk.
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame([], glob($this->chunkStorageDir . '/temp/chunked_uploads/*.part') ?: []);

        unset($_FILES['file']);
    }

    public function testChunkedUploadRequiresCsrfOnEveryChunk(): void
    {
        $id = $this->createLocalAlbum();

        $response = $this->controller->uploadMedia($this->chunkRequest($id, 'abcdef', 0, false, 'bad-token'), ['id' => (string) $id]);

        $this->assertSame(403, $response->getStatusCode());

        unset($_FILES['file']);
    }

    public function testChunkedUploadReturns500WhenTheStoreIsNotWired(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();
        $withoutStore = new GalleryChiefController(
            $this->twig, $this->albumService, $this->mediaService, $this->mediaRepository,
            $this->createConfiguredStub(GalleryAccessService::class, ['canManageAlbum' => true, 'getManagedSectionIds' => []]),
            $this->sectionService, $this->settingService, $this->storageLocationRepository, $this->storageLocationService, $this->galleryLocationService
        );

        $response = $withoutStore->uploadMedia($this->chunkRequest($id, 'abcdef', 0, false, $token), ['id' => (string) $id]);

        $this->assertSame(500, $response->getStatusCode());

        unset($_FILES['file']);
    }

    // --- what a chief reads when it refuses (issue #449, batch 4) ---
    //
    // Seven of this controller's twelve catch bodies had never been executed.
    // They differ in shape from the three batches before this one: most answer
    // JSON — `{success: false, error: <the reason>}` with 422 — with two
    // exceptions. `update()` re-renders the form with the reason, and the
    // chunk-resume branch answers 409 with a `received` byte count, because a
    // browser mid-upload needs to know where to carry on from.
    //
    // `public/assets/js/gallery.js` reads that `error` field at every display
    // site, falling back to a generic sentence when it is absent. So the reason
    // travelling in that field IS what a chief reads, and each test below
    // asserts it, never just the status.
    //
    // No double throws anything here. Every test below reaches its branch
    // through ordinary bad input or a real row state: an emptied title, an
    // album mid-migration, a media upload aimed at an external album, a cover
    // taken from another album, a chunk posted with a malformed upload id.
    //
    // In particular none of them goes through `controllerDenyingEveryAlbum()`,
    // which swaps the controller's own guard and keeps the permissive services
    // (its docblock says so) — see the note on the first test below.

    /**
     * `update()` is the odd one out: it re-renders the form with the reason
     * rather than answering JSON, because this route is a real form POST and
     * the chief must get their fields back rather than a blank page. The 422
     * is what tells a browser (and a crawler) the submission was rejected.
     */
    public function testUpdateBringsTheFormBackWithTheReasonRatherThanRedirecting(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();

        // AlbumService::update() validates the title before anything else, so
        // an emptied one refuses through the real service with no access
        // service involved. (`controllerDenyingEveryAlbum()` would not reach
        // this branch: it swaps the controller's own guard and keeps the
        // permissive services, as its docblock says.)
        $response = $this->controller->update(
            new Request('POST', '/gallery/' . $id, [], [
                '_csrf_token' => $token,
                'title' => '   ',
                'album_date' => '2026-02-01',
            ], [], []),
            ['id' => (string) $id]
        );

        $this->assertSame(422, $response->getStatusCode());
        $body = $response->getBody();
        // The sentence itself, not the word « titre » — that one is also in
        // the form's permanent « Sous-titre (optionnel) » label, so it would
        // be satisfied by a page carrying no reason at all.
        $this->assertStringContainsString('Le titre est obligatoire', $body, 'the reason is not on the page');
        // The refusal keeps the form rather than redirecting away from it.
        $this->assertStringContainsString('<form', $body);
        $this->assertSame('Camp', $this->albumRepository->findById($id)?->title, 'the title changed anyway');
    }

    /**
     * Deleting an album whose storage migration is still running is refused,
     * and the reason says to come back later — `Task\MigrateAlbumStorageHandler`
     * is copying those very files, and a deletion underneath it aborts the
     * migration for nothing. A real row state, not a doubled service.
     */
    public function testDeletingAnAlbumMidMigrationSaysToComeBackLater(): void
    {
        $id = $this->createLocalAlbum();
        $this->markAlbumAsMigrating($id);
        $token = $this->csrfToken();

        $response = $this->controller->delete(
            $this->jsonRequest(['_csrf_token' => $token], '/gallery/' . $id . '/delete'),
            ['id' => (string) $id]
        );

        $this->assertSame(422, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertStringContainsString('migration est en cours', $decoded['error']);
        $this->assertStringContainsString('réessayez', $decoded['error'], 'the chief is not told what to do next');
        $this->assertNotNull($this->albumRepository->findById($id), 'the album was deleted anyway');
    }

    /**
     * An external album is a link to somebody else's gallery, so it holds no
     * media of its own. The refusal names that rather than leaving the upload
     * zone spinning — and no double is involved: the real MediaService decides.
     */
    public function testUploadingToAnExternalAlbumSaysWhyItCannotHoldMedia(): void
    {
        $id = $this->createExternalAlbum();
        $token = $this->csrfToken();

        $path = tempnam(sys_get_temp_dir(), 'gallery_test_') . '.jpg';
        $image = imagecreatetruecolor(10, 10);
        imagejpeg($image, $path);
        imagedestroy($image);
        $_FILES['file'] = ['name' => 'photo.jpg', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path), 'type' => 'image/jpeg'];

        try {
            $response = $this->controller->uploadMedia(
                new Request('POST', '/gallery/' . $id . '/media', [], ['_csrf_token' => $token], [], []),
                ['id' => (string) $id]
            );
        } finally {
            unset($_FILES['file']);
            @unlink($path);
        }

        $this->assertSame(422, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertStringContainsString('album externe', $decoded['error']);
        $this->assertSame(0, $this->mediaRepository->countByAlbumId($id));
    }

    /**
     * **The refusal that only arrives once every chunk has.** A chunked upload
     * is authorised on each chunk, but the file itself is only judged when the
     * last one completes it — so a type the gallery does not accept costs the
     * whole transfer before anybody learns why. That makes this the branch
     * whose reason matters most, and it was never executed.
     *
     * Not reachable through an external album, which `assertCanUpload()`
     * refuses on the first chunk (a different branch, already covered): this
     * one needs the authorisation to pass and the assembled bytes to fail.
     */
    public function testAChunkedUploadOfADisallowedTypeSaysWhyOnceItIsWhole(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();

        try {
            $response = $this->controller->uploadMedia(
                // Plain text, assembled in one go and announced as the last
                // chunk: the real MIME check runs on the finished file.
                $this->chunkRequest($id, 'ceci n\'est pas une image', 0, true, $token, 'notes.txt'),
                ['id' => (string) $id]
            );
        } finally {
            unset($_FILES['file']);
        }

        $this->assertSame(422, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertStringContainsString('Type de fichier non autorisé', $decoded['error']);
        $this->assertSame(0, $this->mediaRepository->countByAlbumId($id), 'the media was created anyway');
    }

    /**
     * **A malformed upload id fails twice**, and that second failure is the
     * branch. `ChunkedUploadStore::appendChunk()` refuses an id that is not 32
     * hex characters, and the handler then asks how many bytes it already has
     * — which goes through the same validation and refuses again. The guard
     * turns that into `received: 0` instead of a 500, so the browser learns
     * where to resume from (nowhere) rather than nothing at all.
     *
     * Reachable without any double: the id travels in the request body.
     */
    public function testAMalformedUploadIdStillReportsWhereToResumeFrom(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();

        $path = tempnam(sys_get_temp_dir(), 'gallery_chunk_');
        file_put_contents($path, 'des octets');
        $_FILES['file'] = ['name' => 'chunk', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => 10, 'type' => 'application/octet-stream'];

        try {
            $response = $this->controller->uploadMedia(
                new Request('POST', '/gallery/' . $id . '/media', [], [
                    '_csrf_token' => $token,
                    'upload_id' => 'pas-un-identifiant-hexadecimal',
                    'chunk_offset' => '0',
                    'last' => '0',
                ], [], []),
                ['id' => (string) $id]
            );
        } finally {
            unset($_FILES['file']);
            @unlink($path);
        }

        $this->assertSame(409, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertStringContainsString("Identifiant d'envoi invalide", $decoded['error']);
        $this->assertSame(0, $decoded['received'], 'the browser is not told to resume from a byte count it cannot have');
    }

    /**
     * The same migration guard one level down: MediaService::delete() refuses
     * while the album's files are being copied, for the reason written beside
     * it — « a deletion underneath it aborts the migration for no good reason ».
     */
    public function testDeletingAMediaMidMigrationSaysToComeBackLater(): void
    {
        $albumId = $this->createLocalAlbum();
        $mediaId = $this->createPhotoIn($albumId);
        $this->markAlbumAsMigrating($albumId);
        $token = $this->csrfToken();

        $response = $this->controller->deleteMedia(
            $this->jsonRequest(['_csrf_token' => $token], '/gallery/' . $albumId . '/media/' . $mediaId . '/delete'),
            ['id' => (string) $albumId, 'media_id' => (string) $mediaId]
        );

        $this->assertSame(422, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertStringContainsString('migration', $decoded['error']);
        $this->assertStringContainsString('réessayez', $decoded['error'], 'the chief is not told to come back');
        $this->assertNotNull($this->mediaRepository->findById($mediaId), 'the media was deleted anyway');
    }

    /**
     * One photo row in this album, with the `files` row it points at — the
     * media repository takes a file id, never a path.
     */
    private function createPhotoIn(int $albumId): int
    {
        $this->pdo->prepare(
            'INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) '
                . "VALUES ('gallery/photo.jpg', 'photo.jpg', 'image/jpeg', 1, 'identified')"
        )->execute();

        return $this->mediaRepository->create(
            $albumId,
            'photo',
            (int) $this->pdo->lastInsertId(),
            $this->mediaRepository->nextSortOrder($albumId),
            'photo.jpg'
        );
    }

    /**
     * Puts the album in the state a running storage migration leaves it in.
     * Written straight to the column the repository itself sets
     * (AlbumRepository::startMigration), rather than running a migration.
     */
    private function markAlbumAsMigrating(int $albumId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE gallery_albums SET migration_status = ? WHERE id = ?'
        );
        $statement->execute([Album::MIGRATION_IN_PROGRESS, $albumId]);
    }

    /**
     * **The cover cannot be borrowed from another album**, and the refusal says
     * so rather than silently doing nothing. Same family as issue #582 in
     * finance: a route that names two things must check they belong together —
     * here `AlbumService::setCover()` does, which is what this pins.
     */
    public function testACoverTakenFromAnotherAlbumIsRefusedWithItsReason(): void
    {
        $albumId = $this->createLocalAlbum();
        $otherAlbumId = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Autre camp', null, '2026-03-01', null, $this->scoutYearId, null,
            $this->locationId, $this->authorId
        );
        $foreignMediaId = $this->createPhotoIn($otherAlbumId);
        $token = $this->csrfToken();

        $response = $this->controller->setCover(
            $this->jsonRequest(
                ['_csrf_token' => $token, 'media_id' => $foreignMediaId],
                '/gallery/' . $albumId . '/cover'
            ),
            ['id' => (string) $albumId]
        );

        $this->assertSame(422, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertStringContainsString("n'appartient pas à cet album", $decoded['error']);
        $this->assertNull($this->albumRepository->findById($albumId)?->coverMediaId, 'a foreign media became the cover');
    }
    // ————— The journal line of each album and media gesture (issue #1459) —————

    /**
     * @return list<array<string, mixed>> the gallery's journal lines, oldest first, context decoded
     */
    private function galleryJournal(): array
    {
        $rows = $this->pdo->query("SELECT * FROM event_log WHERE category = 'gallery' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static function (array $row): array {
            $row['context'] = json_decode((string) $row['context'], true);

            return $row;
        }, $rows);
    }

    private function createMediaIn(int $albumId): int
    {
        $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES (?, 'secret-name.jpg', 'image/jpeg', 1, 'identified')")
            ->execute([uniqid('gallery/', true)]);

        return $this->mediaRepository->create($albumId, 'photo', (int) $this->pdo->lastInsertId(), 0, null);
    }

    /** « Réessayer » (#2148) checks its token like every other gesture. */
    public function testRetryMediaRequiresCsrf(): void
    {
        $albumId = $this->createLocalAlbum();
        $mediaId = $this->createPhotoIn($albumId);

        $response = $this->controller->retryMedia(
            $this->jsonRequest(['_csrf_token' => 'bad']),
            ['id' => (string) $albumId, 'media_id' => (string) $mediaId]
        );

        $this->assertSame(400, $response->getStatusCode());
    }

    /** A media of another album is not found through this one. */
    public function testRetryMediaReturns404ForAMediaOfAnotherAlbum(): void
    {
        $albumId = $this->createLocalAlbum();
        $otherId = $this->createLocalAlbum();
        $mediaId = $this->createPhotoIn($otherId);

        $response = $this->controller->retryMedia(
            $this->jsonRequest(['_csrf_token' => $this->csrfToken()]),
            ['id' => (string) $albumId, 'media_id' => (string) $mediaId]
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    /** Pressed on a media whose original is gone, the answer says what to do, and nothing is journaled. */
    public function testRetryMediaWithoutItsOriginalSaysToSendItAgain(): void
    {
        $albumId = $this->createLocalAlbum();
        $mediaId = $this->createMediaIn($albumId);
        $this->mediaRepository->markFailed($mediaId, 'Le traitement de cette photo a échoué.');

        $response = $this->controller->retryMedia(
            $this->jsonRequest(['_csrf_token' => $this->csrfToken()]),
            ['id' => (string) $albumId, 'media_id' => (string) $mediaId]
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            \Modules\Gallery\Service\MediaService::ORIGINAL_MISSING_MESSAGE,
            json_decode($response->getBody(), true)['error']
        );
        $this->assertSame([], array_filter(
            $this->galleryJournal(),
            static fn(array $row): bool => $row['event_type'] === 'media_retried'
        ));
    }

    /** With its original, the media is queued again and the gesture journaled, without a name. */
    public function testRetryMediaQueuesItAgainAndJournalsTheGesture(): void
    {
        $albumId = $this->createLocalAlbum();
        $relativePath = 'gallery_retry_' . uniqid() . '.jpg';
        file_put_contents(sys_get_temp_dir() . '/' . $relativePath, 'original');
        try {
            $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) "
                . "VALUES (?, 'secret-name.jpg', 'image/jpeg', 8, 'identified')")->execute([$relativePath]);
            $mediaId = $this->mediaRepository->create($albumId, 'photo', (int) $this->pdo->lastInsertId(), 0, null);
            $this->mediaRepository->markFailed($mediaId, 'Le traitement de cette photo a échoué.');

            $response = $this->controller->retryMedia(
                $this->jsonRequest(['_csrf_token' => $this->csrfToken()]),
                ['id' => (string) $albumId, 'media_id' => (string) $mediaId]
            );
        } finally {
            @unlink(sys_get_temp_dir() . '/' . $relativePath);
        }

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('pending', $this->mediaRepository->findById($mediaId)->processingStatus);
        $lines = array_values(array_filter(
            $this->galleryJournal(),
            static fn(array $row): bool => $row['event_type'] === 'media_retried'
        ));
        $this->assertCount(1, $lines);
        $this->assertSame(['album_id' => $albumId, 'count' => 1], $lines[0]['context']);
    }

    /**
     * A media no longer failed — a stale page, a second press after the
     * first went through: the answer lets the page reload, and the journal
     * records no retry that never happened.
     */
    public function testRetryMediaOnAMediaNoLongerFailedJournalsNothing(): void
    {
        $albumId = $this->createLocalAlbum();
        $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) "
            . "VALUES ('gallery_done.jpg', 'done.jpg', 'image/jpeg', 8, 'identified')")->execute();
        $mediaId = $this->mediaRepository->create($albumId, 'photo', (int) $this->pdo->lastInsertId(), 0, null);

        $response = $this->controller->retryMedia(
            $this->jsonRequest(['_csrf_token' => $this->csrfToken()]),
            ['id' => (string) $albumId, 'media_id' => (string) $mediaId]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], array_values(array_filter(
            $this->galleryJournal(),
            static fn(array $row): bool => $row['event_type'] === 'media_retried'
        )));
    }

    public function testCreatingAnAlbumWritesAnAlbumCreatedLineWithItsIdAndAuthorButNoTitle(): void
    {
        $token = $this->csrfToken();
        $this->controller->store(new Request('POST', '/gallery', [], [
            'type' => 'local', 'title' => 'Camp secret d\'été', 'album_date' => '2026-07-01', '_csrf_token' => $token,
        ], [], []), []);

        $lines = $this->galleryJournal();
        $this->assertCount(1, $lines);
        $this->assertSame('album_created', $lines[0]['event_type']);
        $this->assertSame('info', $lines[0]['level']);
        $this->assertSame($this->authorId, (int) $lines[0]['user_account_id']);
        $albumId = (int) $this->pdo->query('SELECT id FROM gallery_albums')->fetchColumn();
        $this->assertSame(['album_id' => $albumId], $lines[0]['context']);
        $this->assertStringNotContainsString('secret', json_encode($lines[0], JSON_THROW_ON_ERROR));
    }

    public function testARefusedCreationWritesNoLine(): void
    {
        $token = $this->csrfToken();
        $this->controller->store(new Request('POST', '/gallery', [], [
            'type' => 'local', 'title' => '', 'album_date' => '2026-07-01', '_csrf_token' => $token,
        ], [], []), []);

        $this->assertSame([], $this->galleryJournal());
    }

    public function testUpdatingAnAlbumWritesAnAlbumUpdatedLineNamingTheChangedFieldsOnly(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();
        $this->controller->update(new Request('POST', '/gallery/' . $id, [], [
            'title' => 'Titre confidentiel', 'album_date' => '2026-02-02', '_csrf_token' => $token,
        ], [], []), ['id' => (string) $id]);

        $lines = $this->galleryJournal();
        $this->assertCount(1, $lines);
        $this->assertSame('album_updated', $lines[0]['event_type']);
        $this->assertSame($this->authorId, (int) $lines[0]['user_account_id']);
        $this->assertSame(['album_id' => $id, 'changed' => ['title', 'album_date']], $lines[0]['context']);
        $this->assertStringNotContainsString('confidentiel', json_encode($lines[0], JSON_THROW_ON_ERROR));
    }

    public function testASaveThatChangesNothingWritesNoLine(): void
    {
        $id = $this->createLocalAlbum();
        $token = $this->csrfToken();
        $this->controller->update(new Request('POST', '/gallery/' . $id, [], [
            'title' => 'Camp', 'album_date' => '2026-01-01', '_csrf_token' => $token,
        ], [], []), ['id' => (string) $id]);

        $this->assertSame([], $this->galleryJournal());
    }

    public function testDeletingAnAlbumWritesAnAlbumDeletedLineWithTheNumberOfMediaLost(): void
    {
        $id = $this->createLocalAlbum();
        $this->createMediaIn($id);
        $this->createMediaIn($id);
        $token = $this->csrfToken();

        $this->controller->delete($this->jsonRequest(['_csrf_token' => $token]), ['id' => (string) $id]);

        $lines = $this->galleryJournal();
        $this->assertCount(1, $lines);
        $this->assertSame('album_deleted', $lines[0]['event_type']);
        $this->assertSame($this->authorId, (int) $lines[0]['user_account_id']);
        $this->assertSame(['album_id' => $id, 'media_count' => 2], $lines[0]['context']);
        $this->assertStringNotContainsString('Camp', json_encode($lines[0], JSON_THROW_ON_ERROR));
    }

    public function testARefusedDeletionWritesNoLine(): void
    {
        $response = $this->controller->delete(
            $this->jsonRequest(['_csrf_token' => $this->csrfToken()]),
            ['id' => '999']
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame([], $this->galleryJournal());
    }

    public function testDeletingAMediaWritesOneMediaDeletedLineWithoutItsName(): void
    {
        $id = $this->createLocalAlbum();
        $mediaId = $this->createMediaIn($id);
        $token = $this->csrfToken();

        $response = $this->controller->deleteMedia(
            $this->jsonRequest(['_csrf_token' => $token]),
            ['id' => (string) $id, 'media_id' => (string) $mediaId]
        );

        $this->assertTrue(json_decode($response->getBody(), true)['success']);
        $lines = $this->galleryJournal();
        $this->assertCount(1, $lines);
        $this->assertSame('media_deleted', $lines[0]['event_type']);
        $this->assertSame($this->authorId, (int) $lines[0]['user_account_id']);
        $this->assertSame(['album_id' => $id, 'count' => 1], $lines[0]['context']);
        $this->assertStringNotContainsString('secret-name', json_encode($lines[0], JSON_THROW_ON_ERROR));
    }

    public function testAFinishedBatchWritesOneMediaUploadedLineCountingOnlyTheAlbumsOwnMedia(): void
    {
        $id = $this->createLocalAlbum();
        $other = $this->albumRepository->create(Album::TYPE_LOCAL, 'Autre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $mine = [$this->createMediaIn($id), $this->createMediaIn($id), $this->createMediaIn($id)];
        $foreign = $this->createMediaIn($other);
        $token = $this->csrfToken();

        $response = $this->controller->recordUploadedMedia(
            $this->jsonRequest(['_csrf_token' => $token, 'media_ids' => [...$mine, $foreign, 99999]]),
            ['id' => (string) $id]
        );

        $this->assertSame(['success' => true, 'count' => 3], json_decode($response->getBody(), true));
        $lines = $this->galleryJournal();
        $this->assertCount(1, $lines);
        $this->assertSame('media_uploaded', $lines[0]['event_type']);
        $this->assertSame($this->authorId, (int) $lines[0]['user_account_id']);
        $this->assertSame(['album_id' => $id, 'count' => 3], $lines[0]['context']);
    }

    public function testAnIdSentTwiceIsCountedOnce(): void
    {
        $id = $this->createLocalAlbum();
        $other = $this->albumRepository->create(Album::TYPE_LOCAL, 'Autre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $mine = $this->createMediaIn($id);
        $foreign = $this->createMediaIn($other);

        $response = $this->controller->recordUploadedMedia(
            $this->jsonRequest(['_csrf_token' => $this->csrfToken(), 'media_ids' => [$mine, $mine, $foreign]]),
            ['id' => (string) $id]
        );

        $this->assertSame(['success' => true, 'count' => 1], json_decode($response->getBody(), true));
        $this->assertSame(['album_id' => $id, 'count' => 1], $this->galleryJournal()[0]['context']);
    }

    public function testAJournalThatCannotBeWrittenDoesNotTurnASavedGestureIntoAnError(): void
    {
        $repository = $this->createStub(\Core\Journal\JournalRepository::class);
        $repository->method('insert')->willThrowException(new \RuntimeException('journal down'));
        $accessService = $this->createStub(GalleryAccessService::class);
        $accessService->method('canManageAlbum')->willReturn(true);
        $accessService->method('getManagedSectionIds')->willReturn([]);
        $controller = new GalleryChiefController(
            $this->twig, $this->albumService, $this->mediaService, $this->mediaRepository, $accessService,
            $this->sectionService, $this->settingService, $this->storageLocationRepository, $this->storageLocationService, $this->galleryLocationService,
            new \Core\File\ChunkedUploadStore($this->chunkStorageDir),
            journal: new \Core\Journal\JournalService($repository)
        );
        $id = $this->createLocalAlbum();
        $mediaId = $this->createMediaIn($id);
        $logFile = tempnam(sys_get_temp_dir(), 'errlog');
        $previous = ini_set('error_log', $logFile);

        try {
            $response = $controller->recordUploadedMedia(
                $this->jsonRequest(['_csrf_token' => $this->csrfToken(), 'media_ids' => [$mediaId]]),
                ['id' => (string) $id]
            );
            $log = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($logFile);
        }

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true, 'count' => 1], json_decode($response->getBody(), true));
        $this->assertStringContainsString('could not journal media_uploaded', $log);
        $this->assertStringContainsString('journal down', $log);
    }

    public function testABatchOfForeignIdsWritesNoLine(): void
    {
        $id = $this->createLocalAlbum();
        $other = $this->albumRepository->create(Album::TYPE_LOCAL, 'Autre', null, '2026-01-01', null, $this->scoutYearId, null, $this->locationId, $this->authorId);
        $foreign = $this->createMediaIn($other);

        $response = $this->controller->recordUploadedMedia(
            $this->jsonRequest(['_csrf_token' => $this->csrfToken(), 'media_ids' => [$foreign]]),
            ['id' => (string) $id]
        );

        $this->assertSame(['success' => true, 'count' => 0], json_decode($response->getBody(), true));
        $this->assertSame([], $this->galleryJournal());
    }

    public function testTheBatchCallRequiresCsrfAnExistingAlbumAndTheRightToManageIt(): void
    {
        $id = $this->createLocalAlbum();

        $this->assertSame(
            400,
            $this->controller->recordUploadedMedia($this->jsonRequest(['_csrf_token' => 'bad', 'media_ids' => [1]]), ['id' => (string) $id])->getStatusCode()
        );
        $this->assertSame(
            404,
            $this->controller->recordUploadedMedia($this->jsonRequest(['_csrf_token' => $this->csrfToken(), 'media_ids' => [1]]), ['id' => '999'])->getStatusCode()
        );
        // A media of the album itself and a real journal: were the refusal
        // checked after the line is written, this test would see it.
        $mediaId = $this->createMediaIn($id);
        $this->assertSame(
            403,
            $this->controllerDenyingEveryAlbum(new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo)))->recordUploadedMedia(
                $this->jsonRequest(['_csrf_token' => $this->csrfToken(), 'media_ids' => [$mediaId]]),
                ['id' => (string) $id]
            )->getStatusCode()
        );
        $this->assertSame(
            400,
            $this->controller->recordUploadedMedia($this->jsonRequest(['_csrf_token' => $this->csrfToken(), 'media_ids' => ['x']]), ['id' => (string) $id])->getStatusCode()
        );
        $this->assertSame([], $this->galleryJournal());
    }

    /** Issue #2144: a double tap is one album; a refused one is corrected and sent again. */
    public function testTheSameSendTwiceIsOneAlbumAndLeadsToIt(): void
    {
        $body = [
            'type' => 'local', 'album_date' => '2026-07-01', '_csrf_token' => $this->csrfToken(),
            'creation_token' => \Core\Creation\CreationToken::draw(),
        ];
        $send = fn (string $title): \Core\Http\Response => $this->controller->store(
            new Request('POST', '/gallery', [], $body + ['title' => $title], [], []),
            []
        );

        $this->assertSame(422, $send('')->getStatusCode());
        $first = $send('Camp');
        $second = $send('Camp');

        $id = (int) $this->pdo->query('SELECT MIN(id) FROM gallery_albums')->fetchColumn();
        $this->assertSame('/gallery/' . $id . '/edit', $first->getHeaders()['Location'] ?? null);
        $this->assertSame('/gallery/' . $id . '/edit', $second->getHeaders()['Location'] ?? null);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM gallery_albums')->fetchColumn());
        $this->assertCount(1, $this->galleryJournal(), 'and one line');
    }
}
