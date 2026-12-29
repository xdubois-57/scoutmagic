<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Repository;

class MediaRepository
{
    /** gallery_media.processing_error is a VARCHAR(255). */
    public const PROCESSING_ERROR_MAX_LENGTH = 255;

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * The media of $albumId whose original is the `files` row $fileId —
     * Api\DelegatedAlbumManager::findMediaIdForOriginal().
     */
    public function findIdByAlbumAndFileId(int $albumId, int $fileId): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM gallery_media WHERE album_id = ? AND file_id = ? LIMIT 1');
        $stmt->execute([$albumId, $fileId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function findById(int $id): ?Media
    {
        $stmt = $this->pdo->prepare('SELECT * FROM gallery_media WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * @return Media[]
     */
    public function findByAlbumId(int $albumId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM gallery_media WHERE album_id = ? ORDER BY sort_order ASC, id ASC');
        $stmt->execute([$albumId]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The most recent processed photos of a set of albums, newest first,
     * minus the ones already picked — the second half of the photo picker
     * (Service\PhotoPickerService). Photos only: a video is a reel, with
     * its own rules.
     *
     * @param int[] $albumIds
     * @param int[] $excludedIds
     * @return Media[]
     */
    public function findRecentPhotos(array $albumIds, array $excludedIds, int $limit): array
    {
        if ($albumIds === [] || $limit <= 0) {
            return [];
        }

        $sql = 'SELECT * FROM gallery_media WHERE media_type = ? AND processing_status = ? AND album_id IN ('
            . implode(',', array_fill(0, count($albumIds), '?')) . ')';
        $params = array_merge([Media::TYPE_PHOTO, Media::STATUS_DONE], array_values($albumIds));
        if ($excludedIds !== []) {
            $sql .= ' AND id NOT IN (' . implode(',', array_fill(0, count($excludedIds), '?')) . ')';
            $params = array_merge($params, array_values($excludedIds));
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY created_at DESC, id DESC LIMIT ?');
        foreach ($params as $index => $value) {
            $stmt->bindValue($index + 1, $value);
        }
        $stmt->bindValue(count($params) + 1, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function countByAlbumId(int $albumId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM gallery_media WHERE album_id = ?');
        $stmt->execute([$albumId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * The rank a newly uploaded media should take to land last in the album.
     * Deliberately MAX(sort_order) + 1 rather than COUNT(*): after any
     * deletion the two disagree, and a count-derived rank then collides with
     * an existing row (so did five parallel uploads all reading the same
     * count), silently scrambling the order a chief had arranged.
     */
    public function nextSortOrder(int $albumId): int
    {
        $stmt = $this->pdo->prepare('SELECT MAX(sort_order) FROM gallery_media WHERE album_id = ?');
        $stmt->execute([$albumId]);
        $max = $stmt->fetchColumn();

        return $max !== null && $max !== false ? ((int) $max) + 1 : 0;
    }

    public function create(
        int $albumId,
        string $mediaType,
        int $fileId,
        int $sortOrder,
        ?string $originalFilename
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO gallery_media (album_id, media_type, file_id, processing_status, sort_order, '
                . 'original_filename, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$albumId, $mediaType, $fileId, Media::STATUS_PENDING, $sortOrder, $originalFilename,
            date('Y-m-d H:i:s')]);
        return (int) $this->pdo->lastInsertId();
    }

    public function markProcessing(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE gallery_media SET processing_status = ?, processing_error = NULL WHERE id = ?'
        );
        $stmt->execute([Media::STATUS_PROCESSING, $id]);
    }

    /**
     * Every media still waiting or being processed (#2148,
     * `Service\StuckMediaRepair`).
     *
     * @return Media[]
     */
    public function findUnfinished(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM gallery_media WHERE processing_status IN (?, ?) ORDER BY id');
        $stmt->execute([Media::STATUS_PENDING, Media::STATUS_PROCESSING]);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Fails a media only if it is still waiting or being processed — never
     * one already done, or failed for a reason of its own (#2148).
     *
     * @return bool whether this call failed it
     */
    public function failIfUnfinished(int $id, string $error): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE gallery_media SET processing_status = ?, processing_error = ? WHERE id = ? '
                . 'AND processing_status IN (?, ?)'
        );
        $stmt->execute([
            Media::STATUS_FAILED,
            mb_substr($error, 0, self::PROCESSING_ERROR_MAX_LENGTH),
            $id,
            Media::STATUS_PENDING,
            Media::STATUS_PROCESSING,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Puts a failed media back in the queue, once: of two « Réessayer » sent
     * together, only the first finds it failed (#2148). Counts the retry, and
     * refuses once Media::MAX_RETRIES is reached.
     *
     * @return bool whether this call put it back
     */
    public function requeueFailed(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE gallery_media SET processing_status = ?, processing_error = NULL, retry_count = retry_count + 1 '
                . 'WHERE id = ? AND processing_status = ? AND retry_count < ?'
        );
        $stmt->execute([Media::STATUS_PENDING, $id, Media::STATUS_FAILED, Media::MAX_RETRIES]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Undoes requeueFailed() when its task could not be queued: the media is
     * failed again with its reason, and the retry it never had is given back.
     *
     * @param string|null $error the reason it had before, as markFailed() takes it
     */
    public function undoRequeue(int $id, ?string $error): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE gallery_media SET processing_status = ?, processing_error = ?, '
                . 'retry_count = CASE WHEN retry_count > 0 THEN retry_count - 1 ELSE 0 END WHERE id = ?'
        );
        $stmt->execute([
            Media::STATUS_FAILED,
            $error !== null ? mb_substr($error, 0, self::PROCESSING_ERROR_MAX_LENGTH) : null,
            $id,
        ]);
    }

    /**
     * @param string|null $error why, in French, for the animateur who sees the
     *                           failed media. Shown as written: the CALLER
     *                           gates it (Core\Exception\UserFacingMessage),
     *                           this method only bounds it to the column.
     */
    public function markFailed(int $id, ?string $error = null): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE gallery_media SET processing_status = ?, processing_error = ? WHERE id = ?'
        );
        $stmt->execute([
            Media::STATUS_FAILED,
            $error !== null ? mb_substr($error, 0, self::PROCESSING_ERROR_MAX_LENGTH) : null,
            $id,
        ]);
    }

    public function markPhotoDone(
        int $id,
        string $thumbPath,
        string $mediumPath,
        string $largePath,
        int $width,
        int $height
    ): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE gallery_media SET processing_status = ?, processing_error = NULL, thumb_path = ?, medium_path = ?, '
                . 'large_path = ?, width = ?, height = ? WHERE id = ?'
        );
        $stmt->execute([Media::STATUS_DONE, $thumbPath, $mediumPath, $largePath, $width, $height, $id]);
    }

    public function markVideoDone(
        int $id,
        string $thumbPath,
        string $mediumPath,
        ?string $largePath,
        ?string $originalPath,
        int $width,
        int $height,
        int $durationSeconds
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE gallery_media SET processing_status = ?, thumb_path = ?, medium_path = ?, large_path = ?, '
                . 'original_path = ?, width = ?, height = ?, duration_seconds = ? WHERE id = ?'
        );
        $stmt->execute([Media::STATUS_DONE, $thumbPath, $mediumPath, $largePath, $originalPath, $width, $height,
            $durationSeconds, $id]);
    }

    /**
     * Re-parents one media to another album, rewriting in the SAME statement
     * the four rendition paths and the rank it takes there. The three travel
     * together on purpose: a rendition key embeds the album id it was
     * written under ("{albumId}/med_{mediaId}.jpg"), so a row whose album_id
     * moved while its paths did not is a row whose objects the source
     * album's deletePrefix() is still free to destroy.
     */
    public function moveToAlbum(
        int $mediaId,
        int $toAlbumId,
        ?string $thumbPath,
        ?string $mediumPath,
        ?string $largePath,
        ?string $originalPath,
        int $sortOrder
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE gallery_media SET album_id = ?, thumb_path = ?, medium_path = ?, large_path = ?, '
            . 'original_path = ?, sort_order = ? WHERE id = ?'
        );
        $stmt->execute([$toAlbumId, $thumbPath, $mediumPath, $largePath, $originalPath, $sortOrder, $mediaId]);
    }

    /**
     * Writes $orderedMediaIds' positions as sort_order 0..n-1. Scoped to
     * $albumId in the WHERE clause as a second line of defence: the caller
     * (Service\MediaService::reorder()) already validates that every id
     * belongs to the album, and this makes a future caller that forgets to
     * a no-op rather than a cross-album write.
     *
     * @param int[] $orderedMediaIds
     */
    public function reorder(int $albumId, array $orderedMediaIds): void
    {
        $stmt = $this->pdo->prepare('UPDATE gallery_media SET sort_order = ? WHERE id = ? AND album_id = ?');
        foreach (array_values($orderedMediaIds) as $index => $mediaId) {
            $stmt->execute([$index, $mediaId, $albumId]);
        }
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM gallery_media WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * The converted videos after a media id, oldest first (issue #1937).
     *
     * @return Media[]
     */
    public function findConvertedVideosAfter(int $id, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM gallery_media WHERE id > ? AND media_type = ? AND processing_status = ? ORDER BY id LIMIT ?'
        );
        $stmt->bindValue(1, $id, \PDO::PARAM_INT);
        $stmt->bindValue(2, Media::TYPE_VIDEO);
        $stmt->bindValue(3, Media::STATUS_DONE);
        $stmt->bindValue(4, max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();

        return array_map($this->hydrate(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Media
    {
        return new Media(
            id: (int) $row['id'],
            albumId: (int) $row['album_id'],
            mediaType: (string) $row['media_type'],
            fileId: (int) $row['file_id'],
            thumbPath: $row['thumb_path'] !== null ? (string) $row['thumb_path'] : null,
            mediumPath: $row['medium_path'] !== null ? (string) $row['medium_path'] : null,
            largePath: $row['large_path'] !== null ? (string) $row['large_path'] : null,
            originalPath: $row['original_path'] !== null ? (string) $row['original_path'] : null,
            processingStatus: (string) $row['processing_status'],
            width: $row['width'] !== null ? (int) $row['width'] : null,
            height: $row['height'] !== null ? (int) $row['height'] : null,
            durationSeconds: $row['duration_seconds'] !== null ? (int) $row['duration_seconds'] : null,
            sortOrder: (int) $row['sort_order'],
            originalFilename: $row['original_filename'] !== null ? (string) $row['original_filename'] : null,
            createdAt: (string) $row['created_at'],
            processingError: isset($row['processing_error']) ? (string) $row['processing_error'] : null,
            retryCount: (int) ($row['retry_count'] ?? 0)
        );
    }
}
