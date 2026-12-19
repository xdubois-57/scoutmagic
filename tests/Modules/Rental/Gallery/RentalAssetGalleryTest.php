<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Gallery;

use Core\Config\AppConfig;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\FrontController;
use Core\Http\Response;
use Core\Http\Router;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\View\MonthGrid\DayStateGridBuilder;
use Core\View\TwigFactory;
use Modules\Gallery\Api\DelegatedAlbum;
use Modules\Gallery\Api\DelegatedAlbumManager;
use Modules\Gallery\Api\DelegatedMedia;
use Modules\Gallery\Api\DelegatedRenditionServer;
use Modules\Gallery\Api\GalleryException;
use Modules\Rental\Availability\AvailabilityCalculator;
use Modules\Rental\Controller\RentalGalleryController;
use Modules\Rental\Controller\RentalPublicController;
use Modules\Rental\Gallery\RentalAssetAlbum;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalAssetManagerRepository;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalConstraintsRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Service\RentalAssetService;
use Modules\Rental\Service\RentalAuthorizationService;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalPricingService;
use Modules\Rental\Service\RentalSlugGenerator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\RequestWithInput;
use Tests\Modules\Rental\RentalTestHelper;
use Twig\Environment;

/**
 * A rental asset's photo album (issue #1891), through the real router and
 * front controller: who may manage it, who may see it, what a visitor is
 * served, and what happens to it when the asset goes.
 *
 * The gallery itself is replaced by an in-memory double of its two Api\
 * interfaces — what the rental module is allowed to know of it. The
 * gallery's own side (cover, order, the rendition it serves) is held by
 * Tests\Modules\Gallery\Service\DelegatedAlbumRenditionsTest.
 */
#[Group('database')]
final class RentalAssetGalleryTest extends TestCase
{
    private \PDO $pdo;
    private Environment $twig;
    private EncryptionService $encryption;
    private RentalAssetRepository $assets;
    private RentalAssetManagerRepository $managers;
    private RentalAuthorizationService $authorization;
    private \Core\ScoutYear\ScoutYearResolver $years;
    private int $scoutYearId;
    private InMemoryAlbums $albums;
    private RecordingRenditions $renditions;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $settings = new SettingService(new SettingRepository($this->pdo));
        $scoutYears = new ScoutYearService($this->pdo);
        $this->scoutYearId = $scoutYears->getCurrentYear()['id'];
        $this->years = new \Core\ScoutYear\ScoutYearResolver($scoutYears, $settings, new MemberYearRepository($this->pdo));

        $this->assets = new RentalAssetRepository($this->pdo, $this->encryption);
        $this->managers = new RentalAssetManagerRepository($this->pdo);
        $this->authorization = new RentalAuthorizationService(
            new MemberService(
                new MemberYearRepository($this->pdo),
                new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
            ),
            $this->assets,
            $this->managers
        );

        $root = dirname(__DIR__, 4);
        $this->twig = TwigFactory::create($root . '/core/View/templates', false, [
            'rental' => $root . '/modules/rental/views',
            'gallery' => $root . '/modules/gallery/views',
        ]);
        foreach ([
            'site_name' => 'Unité Test',
            'is_authenticated' => true,
            'current_user_role' => 'identified',
            'config_mode' => false,
            'cookie_consent_given' => true,
            'menus' => null,
            'current_path' => '/locations',
            'csp_nonce' => 'test-nonce',
            'rental_gallery_available' => true,
        ] as $name => $value) {
            $this->twig->addGlobal($name, $value);
        }

        $this->albums = new InMemoryAlbums();
        $this->renditions = new RecordingRenditions();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_POST = [];
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function album(bool $available = true): RentalAssetAlbum
    {
        return $available
            ? new RentalAssetAlbum($this->albums, $this->renditions, $this->assets)
            : new RentalAssetAlbum(null, null, $this->assets);
    }

    private function createAsset(string $slug, bool $public = true): int
    {
        return $this->assets->create('Local', ucfirst($slug), $slug, null, 1, null, null, null, $public);
    }

    private function loginAsManagerOf(string $slug): void
    {
        $asset = $this->assets->findBySlug($slug);
        self::assertNotNull($asset);
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-MGR-' . $asset->id);
        RentalTestHelper::insertMemberYear(
            $this->pdo,
            $this->encryption,
            $memberId,
            $this->scoutYearId,
            'manager-' . $slug . '@test.be'
        );
        $this->managers->grant($asset->id, $memberId, false);
        AuthSession::login(7, 'manager-' . $slug . '@test.be', 'identified');
    }

    /** A ready photo already in the asset's album. */
    private function photo(int $assetId, string $status = 'done', string $type = 'photo'): int
    {
        return $this->albums->seed($assetId, $status, $type);
    }

    /** @param array<string, mixed> $body */
    private function call(
        string $method,
        string $routePath,
        string $path,
        string $action,
        string $roleMin,
        array $body = [],
        ?string $rawJson = null,
        bool $galleryAvailable = true,
        string $controller = RentalGalleryController::class
    ): Response {
        $router = new Router();
        $router->addRoute($method, $routePath, $controller, $action, $roleMin);
        $configFile = sys_get_temp_dir() . '/test_rental_gallery_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $album = $this->album($galleryAvailable);
        $front = new FrontController($router, $this->twig, new AppConfig($configFile));
        $front->registerController(
            $controller,
            $controller === RentalGalleryController::class
                ? new RentalGalleryController($this->twig, $this->assets, $this->authorization, $this->years, $album)
                : $this->publicController($album)
        );

        $_POST = $body;
        $response = $front->handle(
            new RequestWithInput($method, $path, [], $body, [], [], $rawJson ?? '', $_FILES['file'] ?? null)
        );
        $_POST = [];
        @unlink($configFile);

        return $response;
    }

    private function publicController(RentalAssetAlbum $album): RentalPublicController
    {
        $availability = new RentalAvailabilityService(
            new AvailabilityCalculator(),
            new RentalConstraintsRepository($this->pdo),
            []
        );

        return new RentalPublicController(
            $this->twig,
            $this->assets,
            $this->authorization,
            $this->years,
            $availability,
            new RentalPricingService(
                new RentalPricingRepository($this->pdo),
                new RentalPricingEngine(),
                new JournalService(new JournalRepository($this->pdo))
            ),
            new DayStateGridBuilder(),
            new \Modules\Rental\Service\RentalConditionsService(
                new \Modules\Rental\Repository\RentalConditionsVersionRepository($this->pdo),
                new \Core\View\EditableContentService(new \Core\View\EditableContentRepository($this->pdo))
            ),
            $album
        );
    }

    private function managePage(string $slug, bool $galleryAvailable = true): Response
    {
        return $this->call('GET', '/mes-locations/{slug}/galerie', '/mes-locations/' . $slug . '/galerie', 'manage', 'identified', galleryAvailable: $galleryAvailable);
    }

    private function publicPage(string $slug, bool $galleryAvailable = true): Response
    {
        return $this->call('GET', '/locations/{slug}/galerie', '/locations/' . $slug . '/galerie', 'show', 'public', galleryAvailable: $galleryAvailable);
    }

    private function mediaRoute(string $slug, int $mediaId, string $size = 'medium'): Response
    {
        return $this->call(
            'GET',
            '/locations/{slug}/galerie/media/{media_id}/{size}',
            '/locations/' . $slug . '/galerie/media/' . $mediaId . '/' . $size,
            'media',
            'public'
        );
    }

    /** @param array<string, mixed> $data */
    private function jsonAction(string $slug, string $suffix, string $routeSuffix, string $action, array $data, bool $withToken = true): Response
    {
        if ($withToken) {
            $data['_csrf_token'] = CsrfGuard::generateToken();
        }

        return $this->call(
            'POST',
            '/mes-locations/{slug}/galerie/' . $routeSuffix,
            '/mes-locations/' . $slug . '/galerie/' . $suffix,
            $action,
            'identified',
            [],
            (string) json_encode($data)
        );
    }

    private function upload(string $slug, string $path, string $name): Response
    {
        $_FILES['file'] = ['name' => $name, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path), 'type' => 'image/jpeg'];
        $response = $this->call(
            'POST',
            '/mes-locations/{slug}/galerie/photos',
            '/mes-locations/' . $slug . '/galerie/photos',
            'upload',
            'identified',
            ['_csrf_token' => CsrfGuard::generateToken()]
        );
        unset($_FILES['file']);

        return $response;
    }

    private function jpeg(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rental_photo_') . '.jpg';
        $image = imagecreatetruecolor(8, 8);
        imagejpeg($image, $path);
        imagedestroy($image);

        return $path;
    }

    // ── Managing ────────────────────────────────────────────────────────

    /** A manager who is not staff reaches the page from the asset's rail. */
    public function testAManagerWhoIsNotStaffManagesThePhotos(): void
    {
        $assetId = $this->createAsset('local');
        $this->photo($assetId);
        $this->loginAsManagerOf('local');

        $response = $this->managePage('local');
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Ces photos sont publiques', $body);
        $this->assertStringContainsString('data-upload-url="/mes-locations/local/galerie/photos"', $body);
        $this->assertStringContainsString('href="/mes-locations/local/galerie"', $body, 'The rail offers « Galerie photo ».');
        $this->assertStringContainsString('/locations/local/galerie/media/', $body);
    }

    /** Another asset's manager, an ordinary member, a chief who manages nothing: 404, and nothing changes. */
    public function testOnlyTheAssetsManagersMayManageItsPhotos(): void
    {
        $assetId = $this->createAsset('local');
        $mediaId = $this->photo($assetId);
        $this->createAsset('autre');

        foreach (['manager', 'member', 'chief'] as $who) {
            match ($who) {
                'manager' => $this->loginAsManagerOf('autre'),
                'member' => AuthSession::login(8, 'member@test.be', 'identified'),
                default => AuthSession::login(9, 'chief@test.be', 'chief'),
            };

            $this->assertSame(404, $this->managePage('local')->getStatusCode(), $who);
            $this->assertSame(404, $this->jsonAction('local', 'photos/' . $mediaId . '/supprimer', 'photos/{media_id}/supprimer', 'delete', [])->getStatusCode(), $who);
            $this->assertSame(404, $this->jsonAction('local', 'couverture', 'couverture', 'cover', ['media_id' => $mediaId])->getStatusCode(), $who);
            $this->assertSame(404, $this->upload('local', $this->jpeg(), 'photo.jpg')->getStatusCode(), $who);
        }

        $this->assertCount(1, $this->albums->mediaOf($assetId));
        $this->assertSame([], $this->albums->calls);
    }

    public function testAPhotoIsAddedAndTheAlbumRecorded(): void
    {
        $assetId = $this->createAsset('local');
        $this->loginAsManagerOf('local');

        $response = $this->upload('local', $this->jpeg(), 'salle.jpg');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertCount(1, $this->albums->mediaOf($assetId));
        $this->assertTrue($this->assets->hasPhotoAlbum($assetId));
    }

    /** Photos only: a file that is not an image never reaches the gallery. */
    public function testWhatIsNotAPhotoIsRefused(): void
    {
        $assetId = $this->createAsset('local');
        $this->loginAsManagerOf('local');
        $path = tempnam(sys_get_temp_dir(), 'rental_text_');
        file_put_contents($path, 'not an image');

        $response = $this->upload('local', $path, 'photo.jpg');

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Seules les photos', (string) $response->getBody());
        $this->assertSame([], $this->albums->mediaOf($assetId));
        $this->assertFalse($this->assets->hasPhotoAlbum($assetId));
    }

    public function testCoverOrderAndDeletionReachTheAssetsOwnAlbum(): void
    {
        $assetId = $this->createAsset('local');
        $a = $this->photo($assetId);
        $b = $this->photo($assetId);
        $this->loginAsManagerOf('local');

        $this->assertSame(200, $this->jsonAction('local', 'couverture', 'couverture', 'cover', ['media_id' => $b])->getStatusCode());
        $this->assertSame(200, $this->jsonAction('local', 'ordre', 'ordre', 'reorder', ['ordered_ids' => [$b, $a]])->getStatusCode());
        $this->assertSame(200, $this->jsonAction('local', 'photos/' . $a . '/supprimer', 'photos/{media_id}/supprimer', 'delete', [])->getStatusCode());

        $this->assertSame($b, $this->albums->albumFor($assetId)?->coverMediaId);
        $this->assertSame([$b], array_map(fn(DelegatedMedia $m) => $m->id, $this->albums->mediaOf($assetId)));
    }

    /** A photo of another asset's album is refused by the gallery, and said so. */
    public function testAPhotoOfAnotherAssetCannotBeTouched(): void
    {
        $this->createAsset('local');
        $this->photo($this->createAsset('local-a'));
        $foreign = $this->photo($this->createAsset('autre'));
        $this->loginAsManagerOf('local');
        $this->photo((int) $this->assets->findBySlug('local')?->id);

        $response = $this->jsonAction('local', 'photos/' . $foreign . '/supprimer', 'photos/{media_id}/supprimer', 'delete', []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertCount(1, $this->albums->mediaOf((int) $this->assets->findBySlug('autre')?->id));
    }

    public function testAnActionWithoutTheCsrfTokenChangesNothing(): void
    {
        $assetId = $this->createAsset('local');
        $mediaId = $this->photo($assetId);
        $this->loginAsManagerOf('local');

        $response = $this->jsonAction('local', 'photos/' . $mediaId . '/supprimer', 'photos/{media_id}/supprimer', 'delete', [], false);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertCount(1, $this->albums->mediaOf($assetId));
    }

    /** Without the gallery module there is no album page, and no entry in the rail. */
    public function testWithoutTheGalleryThereIsNoAlbumAnywhere(): void
    {
        $assetId = $this->createAsset('local');
        $this->photo($assetId);
        $this->loginAsManagerOf('local');

        $this->assertSame(404, $this->managePage('local', false)->getStatusCode());
        $this->assertSame(404, $this->publicPage('local', false)->getStatusCode());

        AuthSession::logout();
        $show = (string) $this->call('GET', '/locations/{slug}', '/locations/local', 'show', 'public', galleryAvailable: false, controller: RentalPublicController::class)->getBody();
        $this->assertStringNotContainsString('Galerie photo', $show);
    }

    // ── Seeing ──────────────────────────────────────────────────────────

    /** A published asset's photos, without a login: ready photos only, no download control. */
    public function testAnAnonymousVisitorSeesAPublishedAssetsPhotos(): void
    {
        $assetId = $this->createAsset('local');
        $ready = $this->photo($assetId);
        $this->photo($assetId, 'pending');
        $this->photo($assetId, 'done', 'video');

        $response = $this->publicPage('local');
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('/locations/local/galerie/media/' . $ready . '/thumb', $body);
        $this->assertSame(1, substr_count($body, 'gallery-lightbox-trigger'));
        $this->assertStringContainsString('data-download-url=""', $body);
        $this->assertStringNotContainsString('/gallery/media/', $body);
    }

    public function testTheMediaRouteServesTheResolvedAssetsAlbumOnly(): void
    {
        $assetId = $this->createAsset('local');
        $mediaId = $this->photo($assetId);

        $response = $this->mediaRoute('local', $mediaId, 'large');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([[RentalAssetAlbum::OWNER_TYPE, $assetId, $mediaId, 'large']], $this->renditions->calls);
    }

    /**
     * Unpublished or archived: a plain 404 to a visitor, and nothing asked
     * of the gallery — while its managers keep their preview.
     */
    public function testAnAssetThatIsNotPublicShowsNothingToAVisitor(): void
    {
        $hiddenId = $this->createAsset('cache', false);
        $hidden = $this->photo($hiddenId);
        $archivedId = $this->createAsset('archive');
        $archived = $this->photo($archivedId);
        $this->assets->setArchived($archivedId, true);

        $this->assertSame(404, $this->publicPage('cache')->getStatusCode());
        $this->assertSame(404, $this->mediaRoute('cache', $hidden)->getStatusCode());
        $this->assertSame(404, $this->publicPage('archive')->getStatusCode());
        $this->assertSame(404, $this->mediaRoute('archive', $archived)->getStatusCode());
        $this->assertSame(404, $this->mediaRoute('inconnu', $hidden)->getStatusCode());
        $this->assertSame([], $this->renditions->calls);

        $this->loginAsManagerOf('cache');
        $this->assertSame(200, $this->publicPage('cache')->getStatusCode());
        $this->assertSame(200, $this->mediaRoute('cache', $hidden)->getStatusCode());
    }

    /** The asset's page: a « Galerie photo » box with its cover, only when there is one. */
    public function testTheAssetPageShowsTheCoverBoxOnlyWithAReadyPhoto(): void
    {
        $assetId = $this->createAsset('local');
        $this->createAsset('vide');
        $pending = $this->photo($assetId, 'pending');

        $show = fn(string $slug): string => (string) $this->call('GET', '/locations/{slug}', '/locations/' . $slug, 'show', 'public', controller: RentalPublicController::class)->getBody();

        $this->assertStringNotContainsString('Galerie photo', $show('local'), 'Nothing ready: no box.');
        $this->assertStringNotContainsString('Galerie photo', $show('vide'));
        $this->assertSame([], $this->albums->createdFor, 'A page view never creates an album.');

        $ready = $this->photo($assetId);
        $body = $show('local');
        $this->assertStringContainsString('Galerie photo', $body);
        $this->assertStringContainsString('/locations/local/galerie/media/' . $ready . '/medium', $body);
        $this->assertStringContainsString('href="/locations/local/galerie"', $body);
        $this->assertStringNotContainsString('/galerie/media/' . $pending . '/', $body);
        $this->assertStringContainsString('Voir la photo', $body, 'One photo: singular, no « les 1 ».');

        $this->photo($assetId);
        $this->assertStringContainsString('Voir les 2 photos', $show('local'));
    }

    /** The cover: the chosen photo while it is ready, otherwise the first ready one. */
    public function testTheCoverFallsBackToTheFirstReadyPhoto(): void
    {
        $assetId = $this->createAsset('local');
        $first = $this->photo($assetId);
        $chosen = $this->photo($assetId);
        $this->albums->setCover($this->albums->albumFor($assetId)->id ?? 0, $chosen);
        $asset = $this->assets->findById($assetId);
        self::assertNotNull($asset);

        $this->assertSame($chosen, $this->album()->coverMediaId($asset));

        $this->albums->setStatus($chosen, 'processing');
        $this->assertSame($first, $this->album()->coverMediaId($asset));

        $this->albums->setStatus($first, 'failed');
        $this->assertNull($this->album()->coverMediaId($asset));
    }

    /** /locations: the cover above each asset that has one, nothing for the others. */
    public function testTheListShowsACoverAboveTheAssetsThatHaveOne(): void
    {
        $withId = $this->createAsset('avec');
        $cover = $this->photo($withId);
        $this->createAsset('sans');

        $body = (string) $this->call('GET', '/locations', '/locations', 'index', 'public', controller: RentalPublicController::class)->getBody();

        $this->assertStringContainsString('src="/locations/avec/galerie/media/' . $cover . '/medium"', $body);
        $this->assertSame(1, substr_count($body, 'card-img-top'));
    }

    // ── The asset going ─────────────────────────────────────────────────

    private function assetService(bool $galleryAvailable): RentalAssetService
    {
        return new RentalAssetService(
            $this->assets,
            new RentalSlugGenerator($this->assets),
            new JournalService(new JournalRepository($this->pdo)),
            RentalAssetService::DEFAULT_TYPES,
            $this->album($galleryAvailable)
        );
    }

    public function testDeletingAnAssetDeletesItsAlbum(): void
    {
        $assetId = $this->createAsset('local');
        $this->photo($assetId);
        $this->assets->markPhotoAlbum($assetId);

        $this->assetService(true)->delete($assetId);

        $this->assertNull($this->assets->findById($assetId));
        $this->assertNull($this->albums->albumFor($assetId));
    }

    /** With the gallery off, an asset that has photos is not deleted: they would be left behind. */
    public function testAnAssetWithPhotosIsNotDeletedWhileTheGalleryIsOff(): void
    {
        $assetId = $this->createAsset('local');
        $this->assets->markPhotoAlbum($assetId);
        $plainId = $this->createAsset('sans-photo');

        try {
            $this->assetService(false)->delete($assetId);
            $this->fail('The deletion should have been refused.');
        } catch (RentalException $e) {
            $this->assertStringContainsString('activez le module Galerie', $e->getMessage());
        }
        $this->assertNotNull($this->assets->findById($assetId));

        $this->assetService(false)->delete($plainId);
        $this->assertNull($this->assets->findById($plainId));
    }
}

/**
 * The gallery's DelegatedAlbumManager, in memory: one album per owner,
 * the same refusals as the real one for a media of another album.
 */
final class InMemoryAlbums implements DelegatedAlbumManager
{
    /** @var array<int, array{owner: int, cover: ?int}> album id => owner, cover */
    private array $albums = [];
    /** @var array<int, array{album: int, status: string, type: string, order: int}> */
    private array $media = [];
    private int $nextId = 100;
    /** @var array<int, string> every write call, for the "nothing changed" assertions */
    public array $calls = [];
    /** @var array<int, int> owners whose album ensureAlbum() created */
    public array $createdFor = [];

    public function seed(int $ownerId, string $status, string $type): int
    {
        $albumId = $this->albumIdFor($ownerId) ?? $this->create($ownerId);
        $id = $this->nextId++;
        $this->media[$id] = ['album' => $albumId, 'status' => $status, 'type' => $type, 'order' => $id];
        if ($this->albums[$albumId]['cover'] === null) {
            $this->albums[$albumId]['cover'] = $id;
        }

        return $id;
    }

    public function setStatus(int $mediaId, string $status): void
    {
        $this->media[$mediaId]['status'] = $status;
    }

    public function albumFor(int $ownerId): ?DelegatedAlbum
    {
        return $this->findAlbum(RentalAssetAlbum::OWNER_TYPE, $ownerId);
    }

    /** @return DelegatedMedia[] */
    public function mediaOf(int $ownerId): array
    {
        $albumId = $this->albumIdFor($ownerId);

        return $albumId === null ? [] : $this->listMedia($albumId);
    }

    public function ensureAlbum(string $ownerType, int $ownerId, string $title, string $albumDate, int $createdBy, ?int $locationId = null): DelegatedAlbum
    {
        $this->calls[] = 'ensureAlbum';
        $albumId = $this->albumIdFor($ownerId);
        if ($albumId === null) {
            $this->createdFor[] = $ownerId;
            $albumId = $this->create($ownerId);
        }

        return $this->dto($albumId);
    }

    public function findAlbum(string $ownerType, int $ownerId): ?DelegatedAlbum
    {
        $albumId = $ownerType === RentalAssetAlbum::OWNER_TYPE ? $this->albumIdFor($ownerId) : null;

        return $albumId === null ? null : $this->dto($albumId);
    }

    public function findMediaIdForOriginal(int $albumId, int $fileId): ?int
    {
        return null;
    }

    public function addMedia(int $albumId, array $uploadedFile, ?int $accountId): DelegatedMedia
    {
        $this->calls[] = 'addMedia';
        $id = $this->nextId++;
        $this->media[$id] = ['album' => $albumId, 'status' => 'pending', 'type' => 'photo', 'order' => $id];

        return $this->mediaDto($id);
    }

    public function listMedia(int $albumId): array
    {
        $rows = array_filter($this->media, fn(array $m) => $m['album'] === $albumId);
        uasort($rows, fn(array $a, array $b) => $a['order'] <=> $b['order']);

        return array_map(fn(int $id) => $this->mediaDto($id), array_keys($rows));
    }

    public function deleteMedia(int $albumId, int $mediaId): void
    {
        $this->calls[] = 'deleteMedia';
        $this->own($albumId, $mediaId);
        unset($this->media[$mediaId]);
        if ($this->albums[$albumId]['cover'] === $mediaId) {
            $this->albums[$albumId]['cover'] = null;
        }
    }

    public function setCover(int $albumId, ?int $mediaId): void
    {
        $this->calls[] = 'setCover';
        if ($mediaId !== null) {
            $this->own($albumId, $mediaId);
        }
        $this->albums[$albumId]['cover'] = $mediaId;
    }

    public function reorderMedia(int $albumId, array $orderedMediaIds): void
    {
        $this->calls[] = 'reorderMedia';
        foreach (array_values($orderedMediaIds) as $rank => $id) {
            $this->own($albumId, $id);
            $this->media[$id]['order'] = $rank;
        }
    }

    public function moveMedia(string $ownerType, int $fromAlbumId, int $toAlbumId): int
    {
        return 0;
    }

    public function deleteAlbum(int $albumId): void
    {
        $this->calls[] = 'deleteAlbum';
        unset($this->albums[$albumId]);
        $this->media = array_filter($this->media, fn(array $m) => $m['album'] !== $albumId);
    }

    public function videoUploadAllowed(): bool
    {
        return false;
    }

    private function albumIdFor(int $ownerId): ?int
    {
        foreach ($this->albums as $id => $album) {
            if ($album['owner'] === $ownerId) {
                return $id;
            }
        }

        return null;
    }

    private function create(int $ownerId): int
    {
        $id = $this->nextId++;
        $this->albums[$id] = ['owner' => $ownerId, 'cover' => null];

        return $id;
    }

    private function own(int $albumId, int $mediaId): void
    {
        if (($this->media[$mediaId]['album'] ?? null) !== $albumId) {
            throw new GalleryException('Ce média n\'appartient pas à cet album.');
        }
    }

    private function dto(int $albumId): DelegatedAlbum
    {
        return new DelegatedAlbum($albumId, 'Album', '2026-01-01', $this->albums[$albumId]['cover']);
    }

    private function mediaDto(int $id): DelegatedMedia
    {
        $m = $this->media[$id];

        return new DelegatedMedia($id, $m['type'], $m['status'], $m['order'], 'photo.jpg', '2026-01-01 00:00:00');
    }
}

/** The gallery's DelegatedRenditionServer, recording what it was asked. */
final class RecordingRenditions implements DelegatedRenditionServer
{
    /** @var array<int, array{0: string, 1: int, 2: int, 3: string}> */
    public array $calls = [];

    public function respond(string $ownerType, int $ownerId, int $mediaId, string $size): Response
    {
        $this->calls[] = [$ownerType, $ownerId, $mediaId, $size];

        return new Response('BYTES');
    }
}
