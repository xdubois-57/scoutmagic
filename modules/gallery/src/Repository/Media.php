<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Repository;

final class Media
{
    public const TYPE_PHOTO = 'photo';
    public const TYPE_VIDEO = 'video';

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    /**
     * « Réessayer » queues a failed media again at most this many times
     * (#2148): each retry is a new task row whose attempts start at zero, so
     * without a cap a file that kills the scheduler pass could be sent back
     * to it for ever, at no cost to whoever presses.
     */
    public const MAX_RETRIES = 3;

    public function __construct(
        public readonly int $id,
        public readonly int $albumId,
        public readonly string $mediaType,
        public readonly int $fileId,
        public readonly ?string $thumbPath,
        public readonly ?string $mediumPath,
        public readonly ?string $largePath,
        public readonly ?string $originalPath,
        public readonly string $processingStatus,
        public readonly ?int $width,
        public readonly ?int $height,
        public readonly ?int $durationSeconds,
        public readonly int $sortOrder,
        public readonly ?string $originalFilename,
        public readonly string $createdAt,
        // Why processing failed, in French, for the animateur; null unless
        // processingStatus is 'failed' (and on rows failed before it existed).
        public readonly ?string $processingError = null,
        // How many times « Réessayer » queued it again (#2148).
        public readonly int $retryCount = 0
    ) {
    }

    /** Whether « Réessayer » may still queue it: at most MAX_RETRIES times (#2148). */
    public function hasRetriesLeft(): bool
    {
        return $this->retryCount < self::MAX_RETRIES;
    }

    public function isVideo(): bool
    {
        return $this->mediaType === self::TYPE_VIDEO;
    }
}
