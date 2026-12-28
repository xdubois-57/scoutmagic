<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Task;

use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\TaskContext;
use Modules\Gallery\Repository\MediaRepository;

/**
 * What a photo or video processing does once the scheduler has given up on
 * it (#2148), shared by ProcessPhotoHandler and ProcessVideoHandler: the
 * media is failed, so its tile says so and offers « Réessayer », instead of
 * reading « traitement en cours » for good.
 *
 * Unless another row has taken the media over — a deferral during a move,
 * a retry: that live row is the one working on it, and the row given up on
 * leaves it alone.
 */
final class AbandonedMediaProcessing
{
    /**
     * @param array<string, mixed> $payload
     * @param string $tileMessage what the failed tile says, in French
     * @param string $eventType   the journal event, `photo_processing_failed` or `video_processing_failed`
     * @param string $journalText the journal sentence, in French
     */
    public static function fail(
        array $payload,
        TaskContext $context,
        string $tileMessage,
        string $eventType,
        string $journalText
    ): void {
        $mediaId = (int) ($payload['media_id'] ?? 0);
        if ($mediaId <= 0) {
            return;
        }
        $pdo = $context->connection->getPdo();
        $live = (new SchedulerRepository($pdo))
            ->liveIdsInPayload('gallery', ['process_photo', 'process_video'], 'media_id');
        if (isset($live[$mediaId])) {
            return;
        }
        if ((new MediaRepository($pdo))->failIfUnfinished($mediaId, $tileMessage)) {
            $context->journal->log(
                'gallery',
                $eventType,
                'error',
                $journalText,
                ['media_id' => $mediaId, 'error' => 'abandoned']
            );
        }
    }
}
