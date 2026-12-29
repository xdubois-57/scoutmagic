<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Service;

use Core\Config\SettingService;
use Core\Database\AdvisoryLock;
use Core\File\UploadHandler;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;

/**
 * Puts right, once per installation, what the scheduler left stuck before
 * it learnt to say so (#2148, `Core\Scheduler\AbandonAwareTaskHandler`).
 *
 * A task the scheduler gave up on left its video or photo « traitement en
 * cours » and its album « en cours de migration » for good. Only those
 * with no live task are touched — a media or an album a task is still
 * queued for, or running, is left to it:
 *
 * - a media whose original is still on the server is queued again, once:
 *   if it fails again, it stays failed and offers « Réessayer » ;
 * - one whose original is gone is failed, with the sentence that says to
 *   delete it and send it again ;
 * - an album is failed, which makes it visible again at its origin — the
 *   origin is emptied only after the switch — and the move is started
 *   again by hand.
 *
 * The shape of `Modules\Rental\Service\InfoRequestedMigration`: run from
 * the composition root behind an internal `settings` flag. One repair runs
 * at a time, under an advisory lock, and reads the flag again once it holds
 * it; every request goes through here before its route, so a move is not
 * started while a repair is deciding which albums are stuck — unless that
 * repair outlasts the bounded wait, the residual window #2195 tracks. A failure is
 * conditional on the state it repairs, so a run interrupted half-way fails
 * each row at most once. The journal gives the counts.
 */
final class StuckMediaRepair
{
    public const SETTING = 'gallery_stuck_media_repaired';

    private const LOCK_NAME = 'gallery_stuck_media_repair';

    /** A repair is a few queries; a request waits this long for one already running. */
    private const LOCK_WAIT_SECONDS = 10;

    public const ALBUM_MESSAGE = "Le déplacement de cet album a été interrompu : l'album reste à son emplacement "
        . "d'origine, relancez le déplacement.";

    public function __construct(
        private \PDO $pdo,
        private MediaRepository $mediaRepository,
        private AlbumRepository $albumRepository,
        private UploadHandler $uploadHandler,
        private SchedulerService $schedulerService,
        private SettingService $settingService,
        private JournalService $journalService
    ) {
    }

    /**
     * @return array{requeued: int, failed: int, albums: int} what THIS call
     *         changed — all zero once it has run
     */
    public function runOnce(): array
    {
        $this->settingService->register(
            self::SETTING,
            '0',
            'boolean',
            'Réparation des médias et albums bloqués effectuée',
            'Marque interne : indique que les médias et albums restés « en cours » sans tâche ont été '
                . 'réparés après la mise à jour. Jamais modifié à la main.',
            'gallery',
            null,
            null,
            false
        );
        $done = ['requeued' => 0, 'failed' => 0, 'albums' => 0];
        if ((string) $this->settingService->get(self::SETTING, 'gallery', '0') === '1') {
            return $done;
        }
        // One repair at a time, and the flag read again under the lock: a
        // request that waited here finds it done, and only THEN goes on to
        // its route — so no move can be started between this repair's
        // look at the live tasks and its failing of a stuck album.
        if (!AdvisoryLock::acquire($this->pdo, self::LOCK_NAME, self::LOCK_WAIT_SECONDS)) {
            return $done;
        }
        try {
            if ($this->alreadyDone()) {
                return $done;
            }
            $done = $this->repair();
        } finally {
            AdvisoryLock::release($this->pdo, self::LOCK_NAME);
        }

        return $done;
    }

    /**
     * Read from the database, under the lock only: another request may have
     * just finished the repair. Every other request takes the cached read
     * above, so the settings are not reloaded on each page.
     *
     * @phpstan-impure
     */
    private function alreadyDone(): bool
    {
        $this->settingService->clearCache();

        return (string) $this->settingService->get(self::SETTING, 'gallery', '0') === '1';
    }

    /** @return array{requeued: int, failed: int, albums: int} */
    private function repair(): array
    {
        $done = ['requeued' => 0, 'failed' => 0, 'albums' => 0];
        $scheduler = new SchedulerRepository($this->pdo);

        // The data first, the live tasks after, here as for the albums
        // below: an upload queues its processing right after creating its
        // media, so the later snapshot is the one that sees that task.
        $unfinished = $this->mediaRepository->findUnfinished();
        $liveMedia = $scheduler->liveIdsInPayload('gallery', ['process_photo', 'process_video'], 'media_id');
        foreach ($unfinished as $media) {
            if (isset($liveMedia[$media->id])) {
                continue;
            }
            if ($this->uploadHandler->storedFileExists($media->fileId)) {
                $taskKey = $media->mediaType === Media::TYPE_VIDEO ? 'process_video' : 'process_photo';
                $this->schedulerService->scheduleAfter('gallery', $taskKey, 0, ['media_id' => $media->id]);
                $done['requeued']++;
            } elseif ($this->mediaRepository->failIfUnfinished($media->id, MediaService::ORIGINAL_MISSING_MESSAGE)) {
                $done['failed']++;
            }
        }

        // The albums first, the live tasks after: a move started meanwhile
        // queues its task right after its status, so the later snapshot is
        // the one more likely to see it.
        $migrating = $this->albumRepository->findMigrating();
        $liveAlbums = $scheduler->liveIdsInPayload('gallery', ['migrate_album_storage'], 'album_id');
        foreach ($migrating as $album) {
            if (!isset($liveAlbums[$album->id]) && $this->albumRepository->failMigrationIfInProgress(
                $album->id,
                self::ALBUM_MESSAGE
            )) {
                $done['albums']++;
            }
        }

        $this->settingService->setInternal(self::SETTING, '1', 'gallery');
        if ($done !== ['requeued' => 0, 'failed' => 0, 'albums' => 0]) {
            $this->journalService->log(
                'gallery',
                'gallery_stuck_media_repaired',
                'warning',
                "Galerie réparée après la mise à jour : {$done['requeued']} média(s) relancé(s), "
                    . "{$done['failed']} en échec faute de fichier d'origine, {$done['albums']} album(s) "
                    . 'déverrouillé(s) à leur emplacement d\'origine.',
                $done
            );
        }

        return $done;
    }
}
