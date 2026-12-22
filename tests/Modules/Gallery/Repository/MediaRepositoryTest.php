<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery\Repository;

use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MediaRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private MediaRepository $repository;
    private int $albumId;
    private int $fileId;
    private int $scoutYearId;
    private int $authorId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);
        $this->repository = new MediaRepository($this->pdo);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->authorId = (int) $this->pdo->lastInsertId();
        $authorId = $this->authorId;

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2025-2026', '2025-09-01', '2026-08-31')");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $albumRepository = GalleryTestHelper::albumRepository($this->pdo);
        $this->albumId = $albumRepository->create(Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $this->scoutYearId, null, null, $authorId);

        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, module_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute(['gallery/orig/a.jpg', 'a.jpg', 'image/jpeg', 1000, 'identified', 'gallery', $authorId]);
        $this->fileId = (int) $this->pdo->lastInsertId();
    }

    public function testCreateAndFindById(): void
    {
        $id = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, 'photo.jpg');

        $media = $this->repository->findById($id);

        $this->assertNotNull($media);
        $this->assertSame($this->albumId, $media->albumId);
        $this->assertSame(Media::STATUS_PENDING, $media->processingStatus);
        $this->assertSame('photo.jpg', $media->originalFilename);
        $this->assertFalse($media->isVideo());
    }

    public function testFindByAlbumIdOrdersBySortOrder(): void
    {
        $id2 = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 1, 'second.jpg');
        $id1 = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, 'first.jpg');

        $media = $this->repository->findByAlbumId($this->albumId);

        $this->assertCount(2, $media);
        $this->assertSame($id1, $media[0]->id);
        $this->assertSame($id2, $media[1]->id);
    }

    public function testCountByAlbumId(): void
    {
        $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, null);
        $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 1, null);

        $this->assertSame(2, $this->repository->countByAlbumId($this->albumId));
    }

    public function testMarkProcessingAndFailed(): void
    {
        $id = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, null);

        $this->repository->markProcessing($id);
        $this->assertSame(Media::STATUS_PROCESSING, $this->repository->findById($id)->processingStatus);

        $this->repository->markFailed($id);
        $this->assertSame(Media::STATUS_FAILED, $this->repository->findById($id)->processingStatus);
    }

    public function testMarkFailedRecordsTheReasonAndProcessingAgainClearsIt(): void
    {
        $id = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, null);
        $this->assertNull($this->repository->findById($id)->processingError);

        $this->repository->markFailed($id, 'Cette photo est trop lourde.');
        $this->assertSame('Cette photo est trop lourde.', $this->repository->findById($id)->processingError);

        $this->repository->markProcessing($id);
        $this->assertNull($this->repository->findById($id)->processingError);

        $this->repository->markFailed($id, 'Encore.');
        $this->repository->markPhotoDone($id, 'thumb.jpg', 'med.jpg', 'lg.jpg', 10, 10);
        $this->assertNull($this->repository->findById($id)->processingError);
    }

    public function testMarkFailedBoundsTheReasonToItsColumn(): void
    {
        $id = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, null);

        $this->repository->markFailed($id, str_repeat('é', 400));

        $this->assertSame(
            MediaRepository::PROCESSING_ERROR_MAX_LENGTH,
            mb_strlen((string) $this->repository->findById($id)->processingError)
        );
    }

    public function testMarkPhotoDoneSetsAllFields(): void
    {
        $id = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, null);

        $this->repository->markPhotoDone($id, 'thumb.jpg', 'med.jpg', 'lg.jpg', 1920, 1080);

        $media = $this->repository->findById($id);
        $this->assertSame(Media::STATUS_DONE, $media->processingStatus);
        $this->assertSame('thumb.jpg', $media->thumbPath);
        $this->assertSame('med.jpg', $media->mediumPath);
        $this->assertSame('lg.jpg', $media->largePath);
        $this->assertSame(1920, $media->width);
        $this->assertSame(1080, $media->height);
    }

    public function testMarkVideoDoneSetsAllFields(): void
    {
        $id = $this->repository->create($this->albumId, Media::TYPE_VIDEO, $this->fileId, 0, null);

        $this->repository->markVideoDone($id, 'poster.jpg', 'med.mp4', 'lg.mp4', 'orig.mov', 1920, 1080, 42);

        $media = $this->repository->findById($id);
        $this->assertSame(Media::STATUS_DONE, $media->processingStatus);
        $this->assertSame('poster.jpg', $media->thumbPath);
        $this->assertSame('med.mp4', $media->mediumPath);
        $this->assertSame('lg.mp4', $media->largePath);
        $this->assertSame('orig.mov', $media->originalPath);
        $this->assertSame(42, $media->durationSeconds);
    }

    public function testReorderUpdatesSortOrder(): void
    {
        $id1 = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, null);
        $id2 = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 1, null);

        $this->repository->reorder($this->albumId, [$id2, $id1]);

        $media = $this->repository->findByAlbumId($this->albumId);
        $this->assertSame($id2, $media[0]->id);
        $this->assertSame($id1, $media[1]->id);
    }

    /**
     * The album id in the WHERE clause is a second line of defence behind
     * Service\MediaService::reorder()'s own validation: an id from another
     * album must be a no-op, never a cross-album write.
     */
    public function testReorderIgnoresAnIdFromAnotherAlbum(): void
    {
        $otherAlbumId = (GalleryTestHelper::albumRepository($this->pdo))->create(
            Album::TYPE_LOCAL, 'Autre', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId
        );
        $mine = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, null);
        $theirs = $this->repository->create($otherAlbumId, Media::TYPE_PHOTO, $this->fileId, 7, null);

        $this->repository->reorder($this->albumId, [$theirs, $mine]);

        $this->assertSame(7, $this->repository->findById($theirs)->sortOrder);
        $this->assertSame(1, $this->repository->findById($mine)->sortOrder);
    }

    /**
     * Service\MediaService::upload() used to derive a new media's rank from
     * COUNT(*), which disagrees with MAX(sort_order) as soon as anything has
     * been deleted — the new row then collided with an existing rank.
     */
    public function testNextSortOrderIsBasedOnTheMaximumNotTheCount(): void
    {
        $first = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, null);
        $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 1, null);
        $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 2, null);

        $this->repository->delete($first);

        // COUNT(*) would say 2 here, colliding with the existing rank 2.
        $this->assertSame(3, $this->repository->nextSortOrder($this->albumId));
    }

    public function testNextSortOrderIsZeroForAnEmptyAlbum(): void
    {
        $this->assertSame(0, $this->repository->nextSortOrder($this->albumId));
    }

    public function testNextSortOrderIgnoresOtherAlbums(): void
    {
        $otherAlbumId = (GalleryTestHelper::albumRepository($this->pdo))->create(
            Album::TYPE_LOCAL, 'Autre', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId
        );
        $this->repository->create($otherAlbumId, Media::TYPE_PHOTO, $this->fileId, 42, null);

        $this->assertSame(0, $this->repository->nextSortOrder($this->albumId));
    }

    public function testDeleteRemovesMedia(): void
    {
        $id = $this->repository->create($this->albumId, Media::TYPE_PHOTO, $this->fileId, 0, null);

        $this->repository->delete($id);

        $this->assertNull($this->repository->findById($id));
    }

    /** Issue #1937: the walk over the converted videos, oldest first, past a cursor. */
    public function testConvertedVideosAfterAreDoneVideosPastTheCursorUpToTheLimit(): void
    {
        $create = fn(string $type): int => $this->repository->create($this->albumId, $type, $this->fileId, 0, null);
        $done = function (int $id): int {
            $this->repository->markVideoDone($id, 't.jpg', 'm.mp4', null, null, 640, 360, 2);

            return $id;
        };
        $first = $done($create(Media::TYPE_VIDEO));
        $create(Media::TYPE_VIDEO); // still pending
        $this->repository->markPhotoDone($create(Media::TYPE_PHOTO), 't.jpg', 'm.jpg', 'l.jpg', 1, 1);
        $second = $done($create(Media::TYPE_VIDEO));
        $third = $done($create(Media::TYPE_VIDEO));
        $ids = fn(int $after, int $limit): array => array_map(
            static fn(Media $media): int => $media->id,
            $this->repository->findConvertedVideosAfter($after, $limit)
        );

        $this->assertSame([$first, $second], $ids(0, 2));
        $this->assertSame([$second, $third], $ids($first, 5));
        $this->assertSame([], $ids($third, 5));
    }
}
