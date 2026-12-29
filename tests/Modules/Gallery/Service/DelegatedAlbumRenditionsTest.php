<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Gallery\Service;

use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Security\EncryptionService;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\Config\LocalLocationConfig;
use Core\Storage\Location\StorageLocationRepository;
use Core\Storage\Location\StorageLocationType;
use Modules\Gallery\Api\GalleryException;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\MediaRepository;
use Modules\Gallery\Service\DelegatedAlbumService;
use Modules\Gallery\Service\DelegatedMediaDelivery;
use Modules\Gallery\Service\DelegatedRenditionService;
use Modules\Gallery\Service\FfmpegAvailability;
use Modules\Gallery\Service\GalleryAccessService;
use Modules\Gallery\Service\GalleryLocationService;
use Modules\Gallery\Service\GalleryStorageWiring;
use Modules\Gallery\Service\MediaService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;

/**
 * The delegated-album API an owning module needs to run a photo album of
 * its own (issue #1891): choosing the cover, reordering, and having one
 * processed rendition served on its own route — against the real gallery
 * stack and a real local storage.
 */
#[Group('database')]
final class DelegatedAlbumRenditionsTest extends TestCase
{
    private const OWNER = 'test_owner';

    private \PDO $pdo;
    private AlbumRepository $albumRepo;
    private MediaRepository $mediaRepo;
    private StorageBackendFactory $backends;
    private GalleryLocationService $galleryLocations;
    private StorageLocationRepository $locations;
    private DelegatedAlbumService $albums;
    private int $accountId;
    private string $storagePath;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) "
            . "VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)"
        );
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc', 'idx']);
        $this->accountId = (int) $this->pdo->lastInsertId();

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->locations = new StorageLocationRepository($this->pdo, $encryption);
        $this->albumRepo = GalleryTestHelper::albumRepository($this->pdo);
        $this->mediaRepo = new MediaRepository($this->pdo);

        $this->storagePath = sys_get_temp_dir() . '/delegated_renditions_' . uniqid();
        mkdir($this->storagePath, 0755, true);
        $this->backends = new StorageBackendFactory($this->locations, $this->storagePath);
        $this->locations->create(StorageLocationType::Local, 'Stockage local', new LocalLocationConfig('gallery'), null);

        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(fn($key, $module, $default) => $default);
        $wiring = GalleryStorageWiring::build($this->pdo, $encryption, $settings, $this->storagePath, $this->albumRepo);
        $this->galleryLocations = $wiring->galleryLocations;
        $mediaService = new MediaService(
            $this->mediaRepo,
            $this->albumRepo,
            new UploadHandler(new FileRepository($this->pdo), $this->storagePath),
            $this->createStub(\Core\Scheduler\SchedulerService::class),
            $settings,
            $this->createStub(GalleryAccessService::class),
            $this->backends,
            $this->galleryLocations,
            $this->createStub(FfmpegAvailability::class)
        );
        $this->albums = new DelegatedAlbumService(
            $this->albumRepo,
            $this->mediaRepo,
            $mediaService,
            $this->locations,
            $wiring->locationService,
            $this->galleryLocations,
            $this->backends,
            new ScoutYearService($this->pdo)
        );
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storagePath));
    }

    /** @return array<string, mixed> */
    private function image(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'renditions_') . '.jpg';
        $image = imagecreatetruecolor(10, 10);
        imagejpeg($image, $path);
        imagedestroy($image);

        return ['name' => 'photo.jpg', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path), 'type' => 'image/jpeg'];
    }

    private function albumOf(int $ownerId): int
    {
        return $this->albums->ensureAlbum(self::OWNER, $ownerId, 'Album', '2026-01-01', $this->accountId)->id;
    }

    /** Adds a photo and marks it processed, with a real thumb on disk. */
    private function processedPhoto(int $albumId, string $bytes = 'THUMB'): int
    {
        $media = $this->albums->addMedia($albumId, $this->image(), $this->accountId);
        $thumb = $albumId . '/thumb/' . $media->id . '.jpg';
        $album = $this->albumRepo->findById($albumId);
        self::assertNotNull($album);
        $location = $this->galleryLocations->resolveLocationForAlbum($album);
        self::assertNotNull($location);
        $this->backends->create($location)->put($thumb, $bytes, 'image/jpeg');
        $this->pdo->prepare(
            "UPDATE gallery_media SET processing_status = 'done', thumb_path = ?, medium_path = ?, large_path = ? WHERE id = ?"
        )->execute([$thumb, $thumb, $thumb, $media->id]);

        return $media->id;
    }

    private function server(): DelegatedRenditionService
    {
        return new DelegatedRenditionService(
            $this->albumRepo,
            $this->mediaRepo,
            new DelegatedMediaDelivery($this->galleryLocations, $this->backends, sys_get_temp_dir())
        );
    }

    public function testTheCoverIsTheFirstPhotoUntilAnotherIsChosen(): void
    {
        $albumId = $this->albumOf(1);
        $first = $this->processedPhoto($albumId);
        $second = $this->processedPhoto($albumId);

        $this->assertSame($first, $this->albums->findAlbum(self::OWNER, 1)?->coverMediaId);

        $this->albums->setCover($albumId, $second);
        $this->assertSame($second, $this->albums->findAlbum(self::OWNER, 1)?->coverMediaId);

        $this->albums->setCover($albumId, null);
        $this->assertNull($this->albums->findAlbum(self::OWNER, 1)?->coverMediaId);
    }

    public function testAMediaOfAnotherAlbumCannotBecomeTheCover(): void
    {
        $albumId = $this->albumOf(1);
        $foreign = $this->processedPhoto($this->albumOf(2));

        $this->expectException(GalleryException::class);
        $this->albums->setCover($albumId, $foreign);
    }

    public function testReorderPutsTheMediaInTheGivenOrder(): void
    {
        $albumId = $this->albumOf(1);
        $a = $this->processedPhoto($albumId);
        $b = $this->processedPhoto($albumId);
        $c = $this->processedPhoto($albumId);

        $this->albums->reorderMedia($albumId, [$c, $a, $b]);

        $this->assertSame([$c, $a, $b], array_map(fn($m) => $m->id, $this->albums->listMedia($albumId)));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function badOrders(): array
    {
        return ['partial' => ['partial'], 'duplicate' => ['duplicate'], 'foreign' => ['foreign']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badOrders')]
    public function testAnOrderThatIsNotExactlyTheAlbumIsRefused(string $case): void
    {
        $albumId = $this->albumOf(1);
        $a = $this->processedPhoto($albumId);
        $b = $this->processedPhoto($albumId);
        $foreign = $this->processedPhoto($this->albumOf(2));

        $order = match ($case) {
            'partial' => [$b],
            'duplicate' => [$a, $a, $b],
            default => [$b, $a, $foreign],
        };

        try {
            $this->albums->reorderMedia($albumId, $order);
            $this->fail('The order should have been refused.');
        } catch (GalleryException) {
            $this->assertSame([$a, $b], array_map(fn($m) => $m->id, $this->albums->listMedia($albumId)));
        }
    }

    public function testARenditionOfTheOwnersAlbumIsServedPrivatelyAndUncached(): void
    {
        $mediaId = $this->processedPhoto($this->albumOf(1), 'THE-THUMB');

        $response = $this->server()->respond(self::OWNER, 1, $mediaId, 'thumb');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('THE-THUMB', $response->getBody());
        $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control'] ?? null);
    }

    /**
     * Everything that is not a processed photo rendition of THIS owner's
     * album is the same 404.
     */
    public function testEverythingElseIsTheSameNotFound(): void
    {
        $albumId = $this->albumOf(1);
        $mediaId = $this->processedPhoto($albumId);
        $otherOwnersMedia = $this->processedPhoto($this->albumOf(2));
        $pending = $this->albums->addMedia($albumId, $this->image(), $this->accountId)->id;
        $video = $this->processedPhoto($albumId);
        $this->pdo->prepare("UPDATE gallery_media SET media_type = 'video' WHERE id = ?")->execute([$video]);

        $server = $this->server();
        $this->assertSame(404, $server->respond(self::OWNER, 1, $otherOwnersMedia, 'thumb')->getStatusCode());
        $this->assertSame(404, $server->respond(self::OWNER, 3, $mediaId, 'thumb')->getStatusCode());
        $this->assertSame(404, $server->respond('other_owner', 1, $mediaId, 'thumb')->getStatusCode());
        $this->assertSame(404, $server->respond(self::OWNER, 1, $mediaId, 'original')->getStatusCode());
        $this->assertSame(404, $server->respond(self::OWNER, 1, $mediaId, 'download')->getStatusCode());
        $this->assertSame(404, $server->respond(self::OWNER, 1, $pending, 'thumb')->getStatusCode());
        $this->assertSame(404, $server->respond(self::OWNER, 1, $video, 'thumb')->getStatusCode());
        $this->assertSame(404, $server->respond(self::OWNER, 1, 999999, 'thumb')->getStatusCode());
    }

    /** An ordinary album is never served through this door. */
    public function testAnOrdinaryAlbumIsNeverServed(): void
    {
        $mediaId = $this->processedPhoto($this->albumOf(1));
        $this->pdo->exec('UPDATE gallery_albums SET owner_type = NULL, owner_id = NULL');

        $this->assertSame(404, $this->server()->respond(self::OWNER, 1, $mediaId, 'thumb')->getStatusCode());
    }
}
