<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Task;

use Core\File\TemporaryDirectory;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\AbandonAwareTaskHandler;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Modules\Gallery\Service\AlbumReadme;
use Core\Storage\Location\FileTransfer;
use Core\Storage\Location\StorageLocation;
use Core\Storage\Location\StorageLocationRepository;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\Backend\StorageBackendInterface;

/**
 * Background storage migration (module spec: "the gallery is not available
 * [...] and the photos at the source location are deleted only when the
 * migration is finished") — triggered from Configuration > Galerie
 * (superadmin) via Controller\GalleryConfigController::migrateAlbumStorage().
 * Copies every
 * rendition of every media row from the album's current storage location to
 * migration_target_id, verifying each file immediately after
 * writing it (one at a time — never holding every file's bytes in memory
 * simultaneously, some renditions are full-size videos).
 *
 * Safety invariant: the source is only ever touched (deleted) after EVERY
 * file has been copied AND verified — any failure anywhere aborts
 * immediately, leaves location_id completely untouched (still
 * pointing at the fully intact source), and never deletes anything from
 * either side, so a retry can simply resume (the destination's partial
 * copy is harmless orphaned data, safely overwritten by the retry).
 */
class MigrateAlbumStorageHandler implements AbandonAwareTaskHandler
{
    /**
     * How long one pass copies before handing back (#2148), checked between
     * media. Twenty seconds, as the storage repatriation does: a pass runs
     * other tasks too, and a large album simply takes more passes.
     */
    public const PASS_BUDGET_SECONDS = 20;

    /**
     * $storageBackendFactory is normally left null (SchedulerRunner
     * instantiates every handler with `new $handlerClass()`, matching every
     * other handler in this module) and built fresh from $context on each
     * call — injectable only so tests can substitute a mock destination
     * backend to exercise the mid-migration failure paths, which a real
     * LocalStorageBackend can't be made to fail on demand for a single
     * specific file.
     */
    public function __construct(
        private ?StorageBackendFactory $storageBackendFactory = null,
        private ?float $passBudgetSeconds = null
    ) {
    }

    /**
     * The scheduler gave up on the move (#2148): the album is failed, which
     * makes it visible again at its origin — where every file still is,
     * since the origin is emptied only after the switch — and lets the move
     * be started again by hand.
     *
     * @param array<string, mixed> $payload
     */
    public function onAbandoned(array $payload, TaskContext $context): void
    {
        $albumId = (int) ($payload['album_id'] ?? 0);
        if ($albumId <= 0) {
            return;
        }
        $pdo = $context->connection->getPdo();
        // The move handed on to a later pass, or a new move started since:
        // a live row has it, and this one is not its to fail.
        $live = (new SchedulerRepository($pdo))->liveIdsInPayload('gallery', ['migrate_album_storage'], 'album_id');
        if (isset($live[$albumId])) {
            return;
        }
        $failed = (new AlbumRepository($pdo, $context->encryption))->failMigrationIfInProgress(
            $albumId,
            "Le déplacement de cet album a été interrompu plusieurs fois : l'album reste à son emplacement "
                . "d'origine, relancez le déplacement."
        );
        if (!$failed) {
            return;
        }
        $context->journal->log(
            'gallery',
            'album_storage_migration_failed',
            'warning',
            "Migration de l'album #{$albumId} abandonnée : elle a été interrompue plusieurs fois.",
            ['album_id' => $albumId, 'side' => 'scheduler', 'error' => 'abandoned']
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $albumId = (int) ($payload['album_id'] ?? 0);
        if ($albumId <= 0) {
            return;
        }

        $pdo = $context->connection->getPdo();
        $albumRepository = new AlbumRepository($pdo, $context->encryption);
        $mediaRepository = new MediaRepository($pdo);
        $storageLocationRepository = new StorageLocationRepository($pdo, $context->encryption);
        $storageBackendFactory = $this->storageBackendFactory ?? new StorageBackendFactory(
            $storageLocationRepository,
            $context->storagePath
        );

        $album = $albumRepository->findById($albumId);
        if (
            $album === null
            || $album->migrationStatus !== Album::MIGRATION_IN_PROGRESS
            || $album->migrationTargetId === null
        ) {
            return;
        }

        $targetLocation = $storageLocationRepository->findById($album->migrationTargetId);
        if ($targetLocation === null) {
            // Deleted out from under an in-progress migration — nothing
            // safe to do; leave the album as-is for an admin to pick a new
            // target and retry.
            return;
        }
        $sourceLocation = $album->locationId !== null
            ? $storageLocationRepository->findById($album->locationId)
            : null;
        if ($sourceLocation === null) {
            // Marked failed, NOT returned from silently. A bare return
            // here left `migration_status` at 'in_progress' for ever: the
            // album stayed unavailable, and every retry was refused by the
            // « une migration est déjà en cours » guard that reads the
            // same column. A migration that cannot start has to say so, or
            // it is indistinguishable from one still running.
            $albumRepository->failMigration(
                $albumId,
                "L'emplacement d'origine de cet album est introuvable — la migration n'a pas pu commencer."
            );

            return;
        }

        $sourceBackend = $storageBackendFactory->create($sourceLocation);
        $targetBackend = $storageBackendFactory->create($targetLocation);

        $sourceAlbumDirectory = $this->localAlbumDirectory($storageBackendFactory, $sourceLocation, $albumId);
        if (
            !$this->targetIsSomewhereElse(
                $context,
                $albumRepository,
                $albumId,
                $sourceBackend,
                $targetBackend,
                $sourceAlbumDirectory
            )
        ) {
            return;
        }

        // **Bounded per pass, resumed at the next media** (#2148). An album
        // of films outlasts any single pass, so after PASS_BUDGET_SECONDS the
        // task hands back and is queued again, carrying the last media
        // whose files are all copied and verified. In id order, which a
        // move does not change: nothing is added to an album while it moves.
        $afterMediaId = max(0, (int) ($payload['after_media_id'] ?? 0));
        $deadline = microtime(true) + ($this->passBudgetSeconds ?? self::PASS_BUDGET_SECONDS);
        $medias = $mediaRepository->findByAlbumId($albumId);
        usort($medias, static fn(Media $a, Media $b): int => $a->id <=> $b->id);

        $tempDir = null;
        // A pass killed in the middle of a file (time limit, memory) never
        // reaches the `finally` below, so its copy stays in storage/temp:
        // whoever stages files there sweeps its own prefix, as the video
        // task does.
        TemporaryDirectory::sweepOlderThan($context->storagePath . '/temp', 'gallery_migration_', 6 * 3600);

        try {
            $copiedThisPass = false;
            $lastDone = $afterMediaId;
            foreach ($medias as $media) {
                // **The cursor is a hint, never a proof** (#2148 review).
                // Between two passes the target's folder can change under
                // the same location, or the row can be an earlier move's,
                // replayed by the scheduler against a later one. So a media
                // the cursor calls done is skipped only if each of its files
                // is still on the target at the source's size; otherwise it
                // is copied and verified again, like any other.
                if (
                    $media->id <= $afterMediaId
                    && $this->stillOnTarget($media, $sourceBackend, $targetBackend)
                ) {
                    continue;
                }
                if ($copiedThisPass && microtime(true) >= $deadline) {
                    $this->continueLater($context, $albumRepository, $albumId, $lastDone);

                    return;
                }
                foreach ($this->pathsOf($media) as $path) {
                    $copied = $this->copyOneFile(
                        $context,
                        $albumRepository,
                        $album,
                        $media,
                        $path,
                        $sourceBackend,
                        $targetBackend,
                        $tempDir
                    );
                    if (!$copied) {
                        return;
                    }
                }
                $copiedThisPass = true;
                $lastDone = $media->id;
            }
        } finally {
            if ($tempDir !== null) {
                $this->removeDirectory($tempDir);
            }
        }

        // **The album folder's LISEZMOI follows it** (#474). Written at
        // the destination before the album is switched over, like the
        // media; best effort, since the album works without it — and the
        // one at the source goes with the cleanup below. A delegated album
        // never had one.
        if (!$album->isDelegated()) {
            (new AlbumReadme($context->settings, $context->journal))->write($album, $targetBackend);
        }

        $albumRepository->completeMigration($albumId, $targetLocation->id);

        $context->journal->log(
            'gallery',
            'album_storage_migrated',
            'info',
            "Album #{$albumId} migré de « {$sourceLocation->label} » vers « {$targetLocation->label} »",
            ['album_id' => $albumId, 'from_location_id' => $sourceLocation->id, 'to_location_id' => $targetLocation->id]
        );

        // Best-effort cleanup only — the album is already fully functional
        // at the new location by this point; a failure here is harmless
        // orphaned data at the old location, never re-surfaced as a
        // migration error (module spec: the migration itself already
        // succeeded, this is just tidying up after it).
        //
        // **Swallowed, but no longer silent** (#484). This is the most
        // destructive `deletePrefix()` call in the application — it
        // removes an album from a location that still holds OTHER albums
        // — and it was the one call whose outcome nothing recorded. The
        // migration stays successful either way; what changes is that an
        // operator asking « why is the old location still full » has an
        // entry to find.
        try {
            $sourceBackend->deletePrefix((string) $albumId);
        } catch (\Throwable $e) {
            $context->journal->log(
                'gallery',
                'album_storage_cleanup_failed',
                'warning',
                "Album #{$albumId} migré, mais son ancienne copie n'a pas pu être supprimée de "
                . "« {$sourceLocation->label} »",
                [
                    'album_id' => $albumId,
                    'from_location_id' => $sourceLocation->id,
                    'error' => $e->getMessage(),
                ]
            );
        }
    }

    /**
     * Whether the target really is another place than the source (#2148).
     *
     * **Two locations can be one folder.** Comparing location ids, or even
     * configurations, misses a symbolic link, two addresses of the same
     * share, a bucket reached through two endpoints. A move between them
     * « copies » each file onto itself, then the cleanup deletes the album
     * from the source — which is the target. So before anything is copied,
     * a small marker with a random name is written at the target and looked
     * for at the source: found there, the two are one place, the move is
     * refused and nothing is deleted. It asks the storages themselves, so
     * it holds for every type, whatever the configuration says.
     *
     * **Inside the album's own folder counts too.** A target whose root is
     * the source's album folder, or below it, is emptied by the cleanup
     * just as surely: the cleanup deletes that folder. The marker is
     * looked for one level down as well, and for two folders on this
     * server their resolved paths settle it at any depth.
     *
     * The marker is always removed again. A failure to write it, or to look
     * for it, fails the move the way a file that cannot be copied does.
     */
    private function targetIsSomewhereElse(
        TaskContext $context,
        AlbumRepository $albumRepository,
        int $albumId,
        StorageBackendInterface $sourceBackend,
        StorageBackendInterface $targetBackend,
        ?string $sourceAlbumDirectory
    ): bool {
        $marker = $albumId . '/.same-place-check-' . bin2hex(random_bytes(8));

        try {
            $targetBackend->put($marker, 'ScoutMagic', 'text/plain');
        } catch (\Throwable $e) {
            // A write that failed can still have left a file behind.
            $this->removeMarker($targetBackend, $marker);
            $this->failBeforeAnyCopy(
                $context,
                $albumRepository,
                $albumId,
                "L'emplacement cible n'accepte pas l'écriture : la migration n'a pas pu commencer, "
                    . "l'album reste sur son emplacement d'origine.",
                'target',
                $e
            );

            return false;
        }

        try {
            $samePlace = $sourceBackend->exists($marker)
                || $sourceBackend->exists($albumId . '/' . $marker)
                || $this->isWithin($targetBackend->localPath($marker), $sourceAlbumDirectory);
        } catch (\Throwable $e) {
            $this->removeMarker($targetBackend, $marker);
            $this->failBeforeAnyCopy(
                $context,
                $albumRepository,
                $albumId,
                "L'emplacement d'origine n'a pas pu être lu : la migration n'a pas pu commencer, "
                    . "l'album reste sur son emplacement d'origine.",
                'source',
                $e
            );

            return false;
        }

        $this->removeMarker($targetBackend, $marker);
        if (!$samePlace) {
            return true;
        }

        $albumRepository->failMigration(
            $albumId,
            "Ces deux emplacements désignent le même endroit : il n'y a rien à déplacer, "
                . "l'album reste où il est."
        );
        $context->journal->log(
            'gallery',
            'album_storage_migration_failed',
            'warning',
            "Migration de l'album #{$albumId} refusée : l'emplacement cible est le même endroit que "
                . "l'emplacement d'origine.",
            ['album_id' => $albumId, 'side' => 'same_place']
        );

        return false;
    }

    /**
     * The resolved folder of the album at a local source, or null when the
     * source is not a folder on this server or the album has none yet.
     */
    private function localAlbumDirectory(
        StorageBackendFactory $factory,
        StorageLocation $location,
        int $albumId
    ): ?string {
        try {
            $root = $factory->localDirectoryFor($location);
        } catch (\Throwable) {
            return null;
        }
        if ($root === null) {
            return null;
        }
        $directory = realpath($root . '/' . $albumId);

        return $directory === false ? null : $directory;
    }

    /** Whether the file at $path, resolved, lies inside $directory. */
    private function isWithin(?string $path, ?string $directory): bool
    {
        if ($path === null || $directory === null) {
            return false;
        }
        $resolved = realpath($path);

        return $resolved !== false && str_starts_with($resolved, rtrim($directory, '/') . '/');
    }

    /** Best effort: a marker left behind is a few bytes, never a reason to fail. */
    private function removeMarker(StorageBackendInterface $backend, string $marker): void
    {
        try {
            $backend->delete($marker);
        } catch (\Throwable) {
            // Nothing else to do: the next check writes another name.
        }
    }

    /** As {@see failOnAFile()}, before any media file was touched. */
    private function failBeforeAnyCopy(
        TaskContext $context,
        AlbumRepository $albumRepository,
        int $albumId,
        string $sentence,
        string $side,
        \Throwable $e
    ): void {
        $albumRepository->failMigration($albumId, $sentence);
        $context->journal->log(
            'gallery',
            'album_storage_migration_failed',
            'warning',
            "Migration de l'album #{$albumId} interrompue avant toute copie : l'emplacement "
                . ($side === 'source' ? "d'origine n'a pas pu être lu." : "cible n'accepte pas l'écriture."),
            ['album_id' => $albumId, 'side' => $side, 'error' => $e::class]
        );
    }

    /**
     * Copies one file and verifies it by size and MD5 (#2148), never holding
     * it whole: read and written through {@see FileTransfer}, by slices.
     *
     * A file on this server's disk is read where it is; one elsewhere is
     * first brought into $tempDir. A copy that does not match is removed
     * from the target, so a later attempt never meets it as finished.
     *
     * @return bool false when the move failed, the failure already recorded
     */
    private function copyOneFile(
        TaskContext $context,
        AlbumRepository $albumRepository,
        Album $album,
        Media $media,
        string $path,
        StorageBackendInterface $sourceBackend,
        StorageBackendInterface $targetBackend,
        ?string &$tempDir
    ): bool {
        $localCopy = null;
        try {
            $sourceFile = $sourceBackend->localPath($path);
            if ($sourceFile === null) {
                // Staged only for a source that is not on this disk, and a
                // staging folder that cannot be made fails the move like
                // any unreadable file — the album is released either way.
                $tempDir ??= TemporaryDirectory::createIn(
                    $context->storagePath . '/temp',
                    'gallery_migration_' . $album->id . '_'
                );
                $localCopy = $tempDir . '/file';
                FileTransfer::download($sourceBackend, $path, $localCopy);
                $sourceFile = $localCopy;
            }
            $sourceSize = filesize($sourceFile);
            $sourceMd5 = md5_file($sourceFile);
            if ($sourceSize === false || $sourceMd5 === false) {
                throw new \RuntimeException("Source file could not be read: {$path}");
            }
        } catch (\Throwable $e) {
            if ($localCopy !== null) {
                @unlink($localCopy);
            }
            $this->failOnAFile(
                $context,
                $albumRepository,
                $album->id,
                $media,
                $path,
                'source',
                "Un fichier de l'album n'a pas pu être lu sur l'emplacement source.",
                $e
            );

            return false;
        }

        try {
            FileTransfer::upload($targetBackend, $path, $sourceFile, $this->guessMimeType($path));
            $matches = $targetBackend->size($path) === $sourceSize
                && hash_equals($sourceMd5, FileTransfer::md5($targetBackend, $path));
        } catch (\Throwable $e) {
            $this->failOnAFile(
                $context,
                $albumRepository,
                $album->id,
                $media,
                $path,
                'target',
                "Un fichier de l'album n'a pas pu être écrit sur l'emplacement cible.",
                $e
            );

            return false;
        } finally {
            if ($localCopy !== null) {
                @unlink($localCopy);
            }
        }

        if ($matches) {
            return true;
        }

        try {
            $targetBackend->delete($path);
        } catch (\Throwable) {
            // Best effort: the move fails either way, and the next attempt
            // writes this file again.
        }
        // The third place a migration fails, and it named the internal
        // path and the media number on the badge — the same screen text
        // #1280 took the other two off (#1242). A French sentence and
        // nothing else; the file goes to the journal beside it.
        $albumRepository->failMigration(
            $album->id,
            "Un fichier de l'album est différent après copie : la migration a été interrompue, "
                . "l'album reste sur son emplacement d'origine."
        );
        $context->journal->log(
            'gallery',
            'album_storage_migration_failed',
            'warning',
            "Migration de l'album #{$album->id} interrompue : la copie d'un fichier ne correspond pas "
                . "à l'original.",
            ['album_id' => $album->id, 'media_id' => $media->id, 'path' => $path, 'side' => 'verify']
        );

        return false;
    }

    /** Queues the rest of the move for the next pass, after $afterMediaId. */
    /**
     * Queues the next pass. A refused hand-off fails the move rather than
     * leaving the album « en cours » with nothing left to finish it: the
     * album stays at its origin, usable, and the move can be started again.
     */
    private function continueLater(
        TaskContext $context,
        AlbumRepository $albumRepository,
        int $albumId,
        int $afterMediaId
    ): bool {
        try {
            (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))->scheduleAfter(
                'gallery',
                'migrate_album_storage',
                0,
                ['album_id' => $albumId, 'after_media_id' => $afterMediaId],
                'album_migration_' . $albumId
            );

            return true;
        } catch (\Throwable $e) {
            $albumRepository->failMigration(
                $albumId,
                "Le déplacement de l'album n'a pas pu se poursuivre : l'album reste à son emplacement "
                    . "d'origine, relancez le déplacement."
            );
            $context->journal->log(
                'gallery',
                'album_storage_migration_failed',
                'warning',
                "Migration de l'album #{$albumId} interrompue : la passe suivante n'a pas pu être planifiée.",
                ['album_id' => $albumId, 'side' => 'scheduler', 'error' => $e::class]
            );

            return false;
        }
    }

    /**
     * Whether every file of a media is on the target at its size at the
     * source. A size either side cannot give is a no.
     */
    private function stillOnTarget(
        Media $media,
        StorageBackendInterface $sourceBackend,
        StorageBackendInterface $targetBackend
    ): bool {
        try {
            foreach ($this->pathsOf($media) as $path) {
                $size = $sourceBackend->size($path);
                if ($size === null || $targetBackend->size($path) !== $size) {
                    return false;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private function removeDirectory(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            if (is_file($entry)) {
                @unlink($entry);
            }
        }
        @rmdir($dir);
    }

    /**
     * Fails the migration on a file that could not be read or written.
     *
     * **What the badge shows is a French sentence and nothing else** (#1280).
     * `migration_error` is rendered in a tooltip for the staff, and the
     * message of an exception from the storage library is English, names an
     * internal path and, depending on the backend, a bucket, an account or
     * the provider's own answer — a screen never shows a library's text. The
     * cause is not lost: it is journaled beside, at `warning`, with the
     * media, the path and the exception's class, and never its message.
     */
    private function failOnAFile(
        TaskContext $context,
        AlbumRepository $albumRepository,
        int $albumId,
        Media $media,
        string $path,
        string $side,
        string $sentence,
        \Throwable $e
    ): void {
        $albumRepository->failMigration($albumId, $sentence);

        $context->journal->log(
            'gallery',
            'album_storage_migration_failed',
            'warning',
            "Migration de l'album #{$albumId} interrompue : un fichier n'a pas pu être "
                . ($side === 'source' ? 'lu' : 'écrit') . '.',
            [
                'album_id' => $albumId,
                'media_id' => $media->id,
                'path' => $path,
                'side' => $side,
                'error' => $e::class,
            ]
        );
    }

    /**
     * @return string[]
     */
    private function pathsOf(Media $media): array
    {
        return array_values(array_filter(
            [$media->thumbPath, $media->mediumPath, $media->largePath, $media->originalPath],
            fn(?string $p) => $p !== null
        ));
    }

    private function guessMimeType(string $path): string
    {
        return match (strtolower((string) pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            default => 'application/octet-stream',
        };
    }
}
