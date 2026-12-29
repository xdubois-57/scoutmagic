<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Core\Storage\Location\StorageLocation;
use Core\Storage\Location\StorageLocationRepository;
use Core\Storage\Location\Backend\LocalStorageBackend;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\Backend\RangeReadableBackend;
use Core\Storage\Location\Backend\ServerSideCopyBackend;
use Core\Storage\Location\Backend\StorageBackendInterface;
use Modules\Gallery\Task\MigrateAlbumStorageHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;
use Core\Storage\Location\StorageLocationType;
use Core\Storage\Location\Config\LocalLocationConfig;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MigrateAlbumStorageHandlerTest extends TestCase
{
    private \PDO $pdo;
    private string $storagePath;
    private EncryptionService $encryption;
    private AlbumRepository $albumRepository;
    private MediaRepository $mediaRepository;
    private StorageLocationRepository $storageLocationRepository;
    private int $sourceId;
    private int $targetId;
    private int $albumId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->storagePath = sys_get_temp_dir() . '/gallery_migration_test_' . uniqid();
        mkdir($this->storagePath, 0755, true);

        $this->albumRepository = GalleryTestHelper::albumRepository($this->pdo);
        $this->mediaRepository = new MediaRepository($this->pdo);
        $this->storageLocationRepository = new StorageLocationRepository($this->pdo, $this->encryption);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $authorId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2025-2026', '2025-09-01', '2026-08-31')");
        $scoutYearId = (int) $this->pdo->lastInsertId();

        $this->sourceId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Source', new LocalLocationConfig('source'), null
        );
        $this->targetId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Cible', new LocalLocationConfig('target'), null
        );

        $this->albumId = $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $scoutYearId, null, $this->sourceId, $authorId
        );
    }

    protected function tearDown(): void
    {
        $this->removeRecursively($this->storagePath);
    }

    private function removeRecursively(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($dir);
    }

    /**
     * Creates one media row with thumb/medium/large renditions physically
     * present at the source location, distinct content per path.
     */
    private function createMediaWithFiles(): int
    {
        $mediaId = $this->mediaRepository->create($this->albumId, Media::TYPE_PHOTO, 1, 0, 'test.jpg');
        $thumbPath = "{$this->albumId}/thumb_{$mediaId}.jpg";
        $mediumPath = "{$this->albumId}/med_{$mediaId}.jpg";
        $largePath = "{$this->albumId}/lg_{$mediaId}.jpg";

        $sourceBackend = new LocalStorageBackend($this->storagePath . '/source');
        $sourceBackend->put($thumbPath, "thumb-bytes-{$mediaId}", 'image/jpeg');
        $sourceBackend->put($mediumPath, "medium-bytes-{$mediaId}", 'image/jpeg');
        $sourceBackend->put($largePath, "large-bytes-{$mediaId}", 'image/jpeg');

        $this->mediaRepository->markPhotoDone($mediaId, $thumbPath, $mediumPath, $largePath, 100, 100);

        return $mediaId;
    }

    private function startMigration(): void
    {
        $this->albumRepository->startMigration($this->albumId, $this->targetId);
    }

    /** @return array{level: string, description: string, context: string} */
    private function failureEntry(): array
    {
        $entry = $this->pdo
            ->query("SELECT level, description, context FROM event_log WHERE event_type = 'album_storage_migration_failed'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($entry, 'the failed migration must leave its cause in the journal');

        return $entry;
    }

    private function buildContext(?StorageBackendFactory $storageBackendFactory = null): TaskContext
    {
        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            $this->storagePath
        );
    }

    public function testSuccessfulMigrationMovesEveryFileAndUpdatesTheAlbum(): void
    {
        $mediaId = $this->createMediaWithFiles();
        $this->startMigration();

        (new MigrateAlbumStorageHandler())->handle(['album_id' => $this->albumId], $this->buildContext());

        $targetBackend = new LocalStorageBackend($this->storagePath . '/target');
        $this->assertSame("thumb-bytes-{$mediaId}", $targetBackend->get("{$this->albumId}/thumb_{$mediaId}.jpg"));
        $this->assertSame("medium-bytes-{$mediaId}", $targetBackend->get("{$this->albumId}/med_{$mediaId}.jpg"));
        $this->assertSame("large-bytes-{$mediaId}", $targetBackend->get("{$this->albumId}/lg_{$mediaId}.jpg"));

        $sourceBackend = new LocalStorageBackend($this->storagePath . '/source');
        $this->assertFalse($sourceBackend->exists("{$this->albumId}/thumb_{$mediaId}.jpg"));
        $this->assertFalse($sourceBackend->exists("{$this->albumId}/med_{$mediaId}.jpg"));
        $this->assertFalse($sourceBackend->exists("{$this->albumId}/lg_{$mediaId}.jpg"));

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame($this->targetId, $album->locationId);
        $this->assertSame(Album::MIGRATION_NONE, $album->migrationStatus);
        $this->assertNull($album->migrationTargetId);
        $this->assertNull($album->migrationError);

        $entry = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'album_storage_migrated'")->fetch();
        $this->assertNotFalse($entry);
    }

    /**
     * **The album's LISEZMOI follows it** (#474): written at the
     * destination, and gone from the source with the rest of the folder —
     * where it is the file an operator reads to know which album a
     * numbered folder is.
     */
    public function testTheReadmeIsWrittenAtTheDestination(): void
    {
        $this->createMediaWithFiles();
        $sourceBackend = new LocalStorageBackend($this->storagePath . '/source');
        $sourceBackend->put("{$this->albumId}/LISEZMOI.txt", 'ancien', 'text/plain');
        $this->startMigration();

        (new MigrateAlbumStorageHandler())->handle(['album_id' => $this->albumId], $this->buildContext());

        $targetBackend = new LocalStorageBackend($this->storagePath . '/target');
        $this->assertStringContainsString('Album : Camp', $targetBackend->get("{$this->albumId}/LISEZMOI.txt"));
        $this->assertFalse($sourceBackend->exists("{$this->albumId}/LISEZMOI.txt"));
    }

    /**
     * The single most important assertion in this whole feature: when the
     * destination fails partway through, the source is left byte-for-byte
     * intact and the album keeps pointing at it.
     */
    public function testDestinationWriteFailureLeavesTheSourceFullyIntact(): void
    {
        $mediaId = $this->createMediaWithFiles();
        $this->startMigration();

        // Put 1 is the same-place marker, put 2 the first rendition: the
        // failure comes after one file has really been copied.
        $factory = $this->factoryFailingOnNthDestinationPut(3);
        (new MigrateAlbumStorageHandler($factory))->handle(['album_id' => $this->albumId], $this->buildContext());
        $this->assertTrue(
            (new LocalStorageBackend($this->storagePath . '/target'))->exists("{$this->albumId}/thumb_{$mediaId}.jpg"),
            'one rendition reached the target before the failure'
        );

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_FAILED, $album->migrationStatus);
        // The badge says what failed in French, with neither the path nor the
        // library's message (#1280); the journal keeps the cause.
        $this->assertSame(
            "Un fichier de l'album n'a pas pu être écrit sur l'emplacement cible.",
            $album->migrationError
        );
        $this->assertStringNotContainsString('Simulated destination write failure', (string) $album->migrationError);
        $this->assertSame($this->sourceId, $album->locationId, 'location_id must stay pinned to the source');
        $entry = $this->failureEntry();
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame('target', $context['side']);
        $this->assertSame($mediaId, $context['media_id']);
        $this->assertSame(\RuntimeException::class, $context['error']);
        $this->assertStringNotContainsString('Simulated destination write failure', (string) $entry['description']);

        $sourceBackend = new LocalStorageBackend($this->storagePath . '/source');
        $this->assertSame("thumb-bytes-{$mediaId}", $sourceBackend->get("{$this->albumId}/thumb_{$mediaId}.jpg"));
        $this->assertSame("medium-bytes-{$mediaId}", $sourceBackend->get("{$this->albumId}/med_{$mediaId}.jpg"));
        $this->assertSame("large-bytes-{$mediaId}", $sourceBackend->get("{$this->albumId}/lg_{$mediaId}.jpg"));
    }

    /**
     * Same safety requirement when the write itself "succeeds" but the
     * self-verification read-back reveals corrupted content.
     */
    public function testVerificationMismatchLeavesTheSourceFullyIntact(): void
    {
        $mediaId = $this->createMediaWithFiles();
        $this->startMigration();

        $factory = $this->factoryCorruptingDestinationReads();
        (new MigrateAlbumStorageHandler($factory))->handle(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_FAILED, $album->migrationStatus);
        $this->assertStringContainsString('différent après copie', (string) $album->migrationError);
        // The third place a migration fails, and the one that still named the
        // internal path and the media number on the badge (#1242): a French
        // sentence and nothing else, the file goes to the journal beside it.
        $this->assertStringNotContainsString("{$this->albumId}/", (string) $album->migrationError);
        $this->assertStringNotContainsString("#{$mediaId}", (string) $album->migrationError);
        $this->assertSame($this->sourceId, $album->locationId);

        $entry = $this->failureEntry();
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame('verify', $context['side']);
        $this->assertSame($mediaId, $context['media_id']);
        $this->assertStringStartsWith("{$this->albumId}/", $context['path']);

        $sourceBackend = new LocalStorageBackend($this->storagePath . '/source');
        $this->assertSame("thumb-bytes-{$mediaId}", $sourceBackend->get("{$this->albumId}/thumb_{$mediaId}.jpg"));
        // The copy that did not match is gone (#2148): a later attempt never
        // meets it as finished.
        $this->assertFalse(
            (new LocalStorageBackend($this->storagePath . '/target'))->exists($context['path'])
        );
    }

    /**
     * A rendition the source has lost stops the migration where it stands:
     * the album fails, keeps pointing at its source, and the rest of the
     * source is untouched. What the badge shows is a French sentence and
     * nothing else (#1280): never the storage library's own message, which is
     * in English and names an internal path. The cause goes to the journal.
     */
    public function testAFileMissingAtTheSourceFailsTheMigrationAndKeepsTheSource(): void
    {
        $mediaId = $this->createMediaWithFiles();
        $mediumPath = "{$this->albumId}/med_{$mediaId}.jpg";
        unlink($this->storagePath . '/source/' . $mediumPath);
        $this->startMigration();

        (new MigrateAlbumStorageHandler())->handle(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_FAILED, $album->migrationStatus);
        $this->assertSame(
            "Un fichier de l'album n'a pas pu être lu sur l'emplacement source.",
            $album->migrationError
        );
        $this->assertStringNotContainsString($mediumPath, (string) $album->migrationError);
        $this->assertStringNotContainsString('Stored file not found', (string) $album->migrationError);
        $this->assertSame($this->sourceId, $album->locationId);

        $sourceBackend = new LocalStorageBackend($this->storagePath . '/source');
        $this->assertSame("large-bytes-{$mediaId}", $sourceBackend->get("{$this->albumId}/lg_{$mediaId}.jpg"));
        $targetBackend = new LocalStorageBackend($this->storagePath . '/target');
        $this->assertFalse($targetBackend->exists("{$this->albumId}/lg_{$mediaId}.jpg"));
        $this->assertFalse(
            (bool) $this->pdo->query("SELECT 1 FROM event_log WHERE event_type = 'album_storage_migrated'")->fetch()
        );

        $entry = $this->failureEntry();
        $this->assertSame('warning', $entry['level']);
        $this->assertSame(
            [
                'album_id' => $this->albumId,
                'media_id' => $mediaId,
                'path' => $mediumPath,
                'side' => 'source',
                'error' => \RuntimeException::class,
            ],
            json_decode((string) $entry['context'], true)
        );
        $this->assertStringNotContainsString('Stored file not found', (string) $entry['description']);
    }

    /**
     * Two locations on one folder (#2148): the task « copied » each file
     * onto itself and the cleanup then deleted the album. The marker it
     * writes at the target before any copy is found at the source, so the
     * move is refused and every file is still there.
     */
    public function testAMoveToTheSameFolderUnderAnotherNameIsRefusedAndDeletesNothing(): void
    {
        $twinId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Même dossier', new LocalLocationConfig('source/'), null
        );
        $this->assertNothingIsLostMovingTo($twinId);
    }

    /** The same, through a symbolic link no configuration shows. */
    public function testAMoveToTheSameFolderThroughASymbolicLinkIsRefusedAndDeletesNothing(): void
    {
        mkdir($this->storagePath . '/source', 0755, true);
        symlink($this->storagePath . '/source', $this->storagePath . '/link');
        $linkId = $this->storageLocationRepository->create(
            StorageLocationType::Local, 'Lien', new LocalLocationConfig('link'), null
        );
        try {
            $this->assertNothingIsLostMovingTo($linkId);
        } finally {
            unlink($this->storagePath . '/link');
        }
    }

    /**
     * A target inside the source's album folder: the copies land under it,
     * and the cleanup that deletes the album folder at the source would
     * take them along. Refused, at any depth.
     */
    public function testATargetInsideTheAlbumFolderOfTheSourceIsRefusedAndDeletesNothing(): void
    {
        foreach (["source/{$this->albumId}", "source/{$this->albumId}/deeper/still"] as $i => $root) {
            mkdir($this->storagePath . '/' . $root, 0755, true);
            $nestedId = $this->storageLocationRepository->create(
                StorageLocationType::Local, "Imbriqué {$i}", new LocalLocationConfig($root), null
            );
            $this->pdo->exec('DELETE FROM event_log');
            $this->assertNothingIsLostMovingTo($nestedId, $i === 0);
        }
    }

    /** A target that refuses every write fails the move before any copy. */
    public function testATargetThatRefusesTheMarkerFailsTheMoveBeforeAnyCopy(): void
    {
        $mediaId = $this->createMediaWithFiles();
        $this->startMigration();

        (new MigrateAlbumStorageHandler($this->factoryFailingOnNthDestinationPut(1)))
            ->handle(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_FAILED, $album->migrationStatus);
        $this->assertSame($this->sourceId, $album->locationId);
        $this->assertStringContainsString("n'accepte pas l'écriture", (string) $album->migrationError);
        $source = new LocalStorageBackend($this->storagePath . '/source');
        $this->assertTrue($source->exists("{$this->albumId}/thumb_{$mediaId}.jpg"));
        $this->assertSame('target', json_decode($this->failureEntry()['context'], true)['side']);
    }

    /**
     * #2148: the scheduler gave up on the move. The album is failed, so it
     * is shown again at its origin — every file is still there — and the
     * move can be started again; the journal says it was abandoned.
     */
    public function testAMoveTheSchedulerGaveUpOnLeavesTheAlbumAtItsOrigin(): void
    {
        $this->createMediaWithFiles();
        $this->startMigration();

        (new MigrateAlbumStorageHandler())->onAbandoned(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_FAILED, $album->migrationStatus);
        $this->assertNotSame($this->targetId, $album->locationId, 'the album stays where its files are');
        $this->assertStringContainsString('abandoned', $this->failureEntry()['context']);
    }

    /** A move already finished, or never started, is not touched by the hook. */
    public function testTheAbandonHookLeavesAnAlbumNotMovingAlone(): void
    {
        (new MigrateAlbumStorageHandler())->onAbandoned(['album_id' => $this->albumId], $this->buildContext());

        $this->assertNotSame(Album::MIGRATION_FAILED, $this->albumRepository->findById($this->albumId)->migrationStatus);
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'album_storage_migration_failed'"
        )->fetchColumn());
    }

    /** The move handed on to a later pass is still live: the row given up on leaves the album to it. */
    public function testTheAbandonHookLeavesAMoveAnotherLiveTaskCarriesOn(): void
    {
        $this->createMediaWithFiles();
        $this->startMigration();
        (new \Core\Scheduler\SchedulerRepository($this->pdo))->create(
            'gallery',
            'migrate_album_storage',
            '2099-01-01 00:00:00',
            (string) json_encode(['album_id' => $this->albumId, 'after_media_id' => 1]),
            null
        );

        (new MigrateAlbumStorageHandler())->onAbandoned(['album_id' => $this->albumId], $this->buildContext());

        $this->assertSame(Album::MIGRATION_IN_PROGRESS, $this->albumRepository->findById($this->albumId)->migrationStatus);
    }

    private function assertNothingIsLostMovingTo(int $twinId, bool $createMedia = true): void
    {
        $mediaId = $createMedia
            ? $this->createMediaWithFiles()
            : (int) $this->pdo->query('SELECT MAX(id) FROM gallery_media')->fetchColumn();
        $this->albumRepository->startMigration($this->albumId, $twinId);

        (new MigrateAlbumStorageHandler())->handle(['album_id' => $this->albumId], $this->buildContext());

        $source = new LocalStorageBackend($this->storagePath . '/source');
        $this->assertSame("thumb-bytes-{$mediaId}", $source->get("{$this->albumId}/thumb_{$mediaId}.jpg"));
        $this->assertSame("medium-bytes-{$mediaId}", $source->get("{$this->albumId}/med_{$mediaId}.jpg"));
        $this->assertSame("large-bytes-{$mediaId}", $source->get("{$this->albumId}/lg_{$mediaId}.jpg"));
        $this->assertSame(
            [],
            glob($this->storagePath . "/source/{$this->albumId}/.same-place-check-*") ?: [],
            'the marker is removed again'
        );

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame($this->sourceId, $album->locationId);
        $this->assertSame(Album::MIGRATION_FAILED, $album->migrationStatus);
        $this->assertStringContainsString('même endroit', (string) $album->migrationError);
        $this->assertSame('same_place', json_decode($this->failureEntry()['context'], true)['side']);
        $this->assertFalse(
            (bool) $this->pdo->query("SELECT 1 FROM event_log WHERE event_type = 'album_storage_migrated'")->fetch()
        );
    }

    /**
     * A move is bounded per pass (#2148): out of time after a media, the
     * task queues the rest, carrying the last media done, and the album
     * stays « en cours » at its origin. The next pass resumes there.
     */
    public function testAMoveOutOfTimeResumesAtTheNextMediaOnTheNextPass(): void
    {
        $first = $this->createMediaWithFiles();
        $second = $this->createMediaWithFiles();
        $this->startMigration();

        (new MigrateAlbumStorageHandler(null, 0.0))->handle(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_IN_PROGRESS, $album->migrationStatus);
        $this->assertSame($this->sourceId, $album->locationId);
        $target = new LocalStorageBackend($this->storagePath . '/target');
        $this->assertTrue($target->exists("{$this->albumId}/thumb_{$first}.jpg"));
        $this->assertFalse($target->exists("{$this->albumId}/thumb_{$second}.jpg"));
        $statement = $this->pdo->prepare('SELECT payload FROM scheduled_actions WHERE task_key = ?');
        $statement->execute(['migrate_album_storage']);
        $queued = $statement->fetchColumn();
        $payload = json_decode((string) $queued, true);
        $this->assertSame(['album_id' => $this->albumId, 'after_media_id' => $first], $payload);

        (new MigrateAlbumStorageHandler())->handle($payload, $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_NONE, $album->migrationStatus);
        $this->assertSame($this->targetId, $album->locationId);
        $this->assertSame("large-bytes-{$second}", $target->get("{$this->albumId}/lg_{$second}.jpg"));
        $this->assertSame("large-bytes-{$first}", $target->get("{$this->albumId}/lg_{$first}.jpg"));
    }

    /**
     * The cursor is a hint (#2148 review): the target's folder emptied
     * between two passes — reattached elsewhere under the same location —
     * and the media the cursor covers is copied again, not skipped.
     */
    public function testAResumedMoveCopiesAgainWhatTheTargetNoLongerHas(): void
    {
        $first = $this->createMediaWithFiles();
        $second = $this->createMediaWithFiles();
        $this->startMigration();
        (new MigrateAlbumStorageHandler(null, 0.0))->handle(['album_id' => $this->albumId], $this->buildContext());
        $this->removeRecursively($this->storagePath . '/target');

        (new MigrateAlbumStorageHandler())->handle(
            ['album_id' => $this->albumId, 'after_media_id' => $first],
            $this->buildContext()
        );

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame($this->targetId, $album->locationId);
        $target = new LocalStorageBackend($this->storagePath . '/target');
        $this->assertSame("large-bytes-{$first}", $target->get("{$this->albumId}/lg_{$first}.jpg"));
        $this->assertSame("large-bytes-{$second}", $target->get("{$this->albumId}/lg_{$second}.jpg"));
    }

    /**
     * A next pass the scheduler refuses to queue fails the move: the album
     * is not left « en cours » with nothing to finish it.
     */
    public function testAHandOffTheSchedulerRefusesFailsTheMove(): void
    {
        $this->createMediaWithFiles();
        $this->createMediaWithFiles();
        $this->startMigration();
        $this->pdo->exec('DROP TABLE scheduled_actions');

        (new MigrateAlbumStorageHandler(null, 0.0))->handle(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_FAILED, $album->migrationStatus);
        $this->assertSame($this->sourceId, $album->locationId);
    }

    /** A source on this disk is read where it is: nothing is staged. */
    public function testALocalSourceNeedsNoStagingFolder(): void
    {
        $this->createMediaWithFiles();
        $this->startMigration();
        // A staging folder could not be made here at all.
        file_put_contents($this->storagePath . '/temp', 'not a directory');

        (new MigrateAlbumStorageHandler())->handle(['album_id' => $this->albumId], $this->buildContext());

        $this->assertSame($this->targetId, $this->albumRepository->findById($this->albumId)->locationId);
    }

    /** A staging folder that cannot be made releases the album, failed. */
    public function testAStagingFolderThatCannotBeMadeFailsTheMove(): void
    {
        $this->createMediaWithFiles();
        $this->startMigration();
        file_put_contents($this->storagePath . '/temp', 'not a directory');

        (new MigrateAlbumStorageHandler($this->factorySourceRefusingToPrune()))
            ->handle(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_FAILED, $album->migrationStatus);
        $this->assertSame($this->sourceId, $album->locationId);
    }

    /**
     * A pass killed in the middle of a file leaves its copy in
     * storage/temp; the next move sweeps it once it is old, and leaves a
     * recent one — possibly another pass's — alone.
     */
    public function testACopyLeftByAKilledPassIsSweptOnceOld(): void
    {
        $old = $this->storagePath . '/temp/gallery_migration_77_abcdef';
        $recent = $this->storagePath . '/temp/gallery_migration_78_abcdef';
        foreach ([$old, $recent] as $dir) {
            mkdir($dir, 0700, true);
            file_put_contents($dir . '/file', 'une copie interrompue');
        }
        touch($old . '/file', time() - 24 * 3600);
        touch($old, time() - 24 * 3600);
        $this->createMediaWithFiles();
        $this->startMigration();

        (new MigrateAlbumStorageHandler())->handle(['album_id' => $this->albumId], $this->buildContext());

        $this->assertDirectoryDoesNotExist($old);
        $this->assertDirectoryExists($recent);
    }

    public function testIsANoOpWhenMigrationStatusIsNone(): void
    {
        $this->createMediaWithFiles();
        // migration_status stays 'none' — never started.

        (new MigrateAlbumStorageHandler())->handle(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_NONE, $album->migrationStatus);
        $this->assertSame($this->sourceId, $album->locationId);
    }

    public function testIsANoOpForADeletedAlbum(): void
    {
        // An album deleted between the queueing and the run: the album
        // that is actually migrating must not be moved in its place.
        $this->createMediaWithFiles();
        $this->startMigration();

        (new MigrateAlbumStorageHandler())->handle(['album_id' => 999999], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_IN_PROGRESS, $album->migrationStatus);
        $this->assertSame($this->sourceId, $album->locationId);
    }

    public function testIsANoOpWhenTheTargetLocationWasDeletedMidFlight(): void
    {
        $this->createMediaWithFiles();
        $this->startMigration();
        $this->storageLocationRepository->delete($this->targetId);

        (new MigrateAlbumStorageHandler())->handle(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        // Left exactly as-is for an admin to notice and retry with a valid target.
        $this->assertSame(Album::MIGRATION_IN_PROGRESS, $album->migrationStatus);
        $this->assertSame($this->sourceId, $album->locationId);
    }

    /**
     * The pass cannot start without a source, and saying so is the whole
     * point: this used to be a bare `return`, so the task « succeeded »,
     * `migration_status` never left 'in_progress', and the retry guard
     * that reads the same column refused every attempt to try again. The
     * album was frozen — unavailable for uploads, edits and serving —
     * with nothing anywhere saying why.
     */
    public function testAMissingSourceLocationFailsTheMigrationInsteadOfFreezingIt(): void
    {
        $this->createMediaWithFiles();
        $this->startMigration();
        // The source vanishing under an in-flight migration: the one way
        // a row can reach the handler with nothing to read from.
        $this->pdo->exec('UPDATE gallery_albums SET location_id = NULL WHERE id = ' . $this->albumId);

        (new MigrateAlbumStorageHandler())->handle(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_FAILED, $album->migrationStatus);
        // A failed migration does not block availability, so the album is
        // usable again — and retryable, which is what actually matters.
        $this->assertNotNull($album->migrationError);
    }

    public function testARetryAfterAFailedMigrationSucceeds(): void
    {
        $mediaId = $this->createMediaWithFiles();
        $this->startMigration();

        $failingFactory = $this->factoryFailingOnNthDestinationPut(3);
        (new MigrateAlbumStorageHandler($failingFactory))->handle(['album_id' => $this->albumId], $this->buildContext());
        $this->assertSame(Album::MIGRATION_FAILED, $this->albumRepository->findById($this->albumId)->migrationStatus);

        // Admin retries — same trigger action, source untouched so this is safe.
        $this->albumRepository->startMigration($this->albumId, $this->targetId);
        (new MigrateAlbumStorageHandler())->handle(['album_id' => $this->albumId], $this->buildContext());

        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame(Album::MIGRATION_NONE, $album->migrationStatus);
        $this->assertSame($this->targetId, $album->locationId);

        $targetBackend = new LocalStorageBackend($this->storagePath . '/target');
        $this->assertSame("thumb-bytes-{$mediaId}", $targetBackend->get("{$this->albumId}/thumb_{$mediaId}.jpg"));
        $this->assertSame("medium-bytes-{$mediaId}", $targetBackend->get("{$this->albumId}/med_{$mediaId}.jpg"));
        $this->assertSame("large-bytes-{$mediaId}", $targetBackend->get("{$this->albumId}/lg_{$mediaId}.jpg"));
    }

    /**
     * **A cleanup that fails no longer fails in silence** (#484).
     *
     * This is the most destructive `deletePrefix()` in the application —
     * the location it prunes still holds OTHER albums — and it was the one
     * call whose outcome nothing recorded: the `catch` swallowed the
     * throwable without a word. The migration itself stays successful,
     * which is right; what changes is that « why is the old location still
     * full » has an answer.
     *
     * The source backend is the one decorated here, not the destination:
     * everything up to the cleanup must succeed for the swallow to be
     * reached at all.
     */
    public function testACleanupThatFailsIsJournaledAndDoesNotFailTheMigration(): void
    {
        $mediaId = $this->createMediaWithFiles();
        $this->startMigration();

        $factory = $this->factorySourceRefusingToPrune();
        (new MigrateAlbumStorageHandler($factory))->handle(['album_id' => $this->albumId], $this->buildContext());

        // The migration succeeded: the album points at the destination and
        // the files are there.
        $album = $this->albumRepository->findById($this->albumId);
        $this->assertSame($this->targetId, $album->locationId);
        $this->assertSame(Album::MIGRATION_NONE, $album->migrationStatus);
        $this->assertNull($album->migrationError);
        $targetBackend = new LocalStorageBackend($this->storagePath . '/target');
        $this->assertSame("medium-bytes-{$mediaId}", $targetBackend->get("{$this->albumId}/med_{$mediaId}.jpg"));

        // And the failed tidying left a trace.
        $entry = $this->pdo
            ->query("SELECT * FROM event_log WHERE event_type = 'album_storage_cleanup_failed'")
            ->fetch();
        $this->assertNotFalse($entry, 'a cleanup failure on a shared location was swallowed without a word');
        $this->assertSame('gallery', $entry['category']);
        $this->assertSame('warning', $entry['level']);
        $this->assertStringContainsString((string) $this->albumId, (string) $entry['description']);
        $this->assertStringContainsString('"album_id":' . $this->albumId, (string) $entry['context']);
        $this->assertStringContainsString('"from_location_id":' . $this->sourceId, (string) $entry['context']);

        // The successful migration is still recorded, and it comes first:
        // the tidying is an epilogue, not a condition.
        $migrated = $this->pdo
            ->query("SELECT * FROM event_log WHERE event_type = 'album_storage_migrated'")
            ->fetch();
        $this->assertNotFalse($migrated);
        $this->assertLessThan((int) $entry['id'], (int) $migrated['id']);
    }

    /**
     * The source backend refuses to prune, everything else being real.
     */
    private function factorySourceRefusingToPrune(): StorageBackendFactory
    {
        $sourceId = $this->sourceId;
        $storagePath = $this->storagePath;

        $factory = $this->createStub(StorageBackendFactory::class);
        $factory->method('create')->willReturnCallback(
            function (StorageLocation $location) use ($sourceId, $storagePath): StorageBackendInterface {
                if ($location->id === $sourceId) {
                    return new RefusingToPruneBackend(new LocalStorageBackend($storagePath . '/source'));
                }

                return new LocalStorageBackend($storagePath . '/target');
            }
        );

        return $factory;
    }

    /**
     * A real LocalStorageBackend can't be made to fail on demand for one
     * specific file, so the destination backend is swapped for a decorator
     * that throws once a given number of successful puts have happened —
     * the source backend is always the real, untouched one.
     */
    private function factoryFailingOnNthDestinationPut(int $failOnPutNumber): StorageBackendFactory
    {
        return $this->factoryWithDestination(
            fn(LocalStorageBackend $real) => new FailingPutBackend($real, $failOnPutNumber)
        );
    }

    /**
     * A destination decorator whose put() genuinely writes, but whose get()
     * always returns tampered bytes — simulating a storage backend that
     * silently corrupts data on write.
     */
    private function factoryCorruptingDestinationReads(): StorageBackendFactory
    {
        return $this->factoryWithDestination(fn(LocalStorageBackend $real) => new CorruptingReadBackend($real));
    }

    /**
     * A factory that hands back the real source backend and whatever
     * $decorate makes of the real destination one.
     *
     * @param callable(LocalStorageBackend): StorageBackendInterface $decorate
     */
    private function factoryWithDestination(callable $decorate): StorageBackendFactory
    {
        $sourceId = $this->sourceId;
        $storagePath = $this->storagePath;

        $factory = $this->createStub(StorageBackendFactory::class);
        $factory->method('create')->willReturnCallback(
            function (StorageLocation $location) use ($sourceId, $storagePath, $decorate) {
                if ($location->id === $sourceId) {
                    return new LocalStorageBackend($storagePath . '/source');
                }

                return $decorate(new LocalStorageBackend($storagePath . '/target'));
            }
        );

        return $factory;
    }
}

/**
 * Everything forwarded to a real local backend, so that a test double only
 * has to say what it changes.
 *
 * A named class rather than an anonymous one per test: the interface has
 * capability methods as well as the common floor, and three anonymous
 * copies of the forwarding meant three places to update every time it
 * moved — which is exactly how they came to be declaring a capability
 * whose method they no longer had.
 */
abstract class DecoratedLocalBackend implements RangeReadableBackend, ServerSideCopyBackend
{
    public function __construct(protected LocalStorageBackend $real)
    {
    }

    public function capabilities(): array
    {
        return $this->real->capabilities();
    }

    public function supports(\Core\Storage\Location\StorageCapability $capability): bool
    {
        return $this->real->supports($capability);
    }

    public function put(string $key, string $contents, string $mimeType): void
    {
        $this->real->put($key, $contents, $mimeType);
    }

    public function get(string $key): string
    {
        return $this->real->get($key);
    }

    public function localPath(string $key): ?string
    {
        // Null on purpose in every double: it forces the buffered read
        // path, so whatever a subclass changes about the bytes is actually
        // exercised instead of being streamed straight off the disk.
        return null;
    }

    public function size(string $key): ?int
    {
        return $this->real->size($key);
    }

    public function getRange(string $key, int $offset, int $length): string
    {
        return $this->real->getRange($key, $offset, $length);
    }

    public function copy(string $fromKey, string $toKey): void
    {
        $this->real->copy($fromKey, $toKey);
    }

    public function delete(string $key): void
    {
        $this->real->delete($key);
    }

    public function deletePrefix(string $prefix): void
    {
        $this->real->deletePrefix($prefix);
    }

    public function list(string $prefix, ?string $cursor = null, int $limit = 1000): \Core\Storage\Location\StorageListing
    {
        return $this->real->list($prefix, $cursor, $limit);
    }

    public function announcedChecksum(string $key): ?string
    {
        return $this->real->announcedChecksum($key);
    }

    public function directUrl(string $key, string $ttl = '+1 hour'): ?string
    {
        return $this->real->directUrl($key, $ttl);
    }

    public function stableDirectUrl(string $key): ?string
    {
        return $this->real->stableDirectUrl($key);
    }

    public function exists(string $key): bool
    {
        return $this->real->exists($key);
    }

    public function testConnection(): ?string
    {
        return $this->real->testConnection();
    }
}

/** Throws on the Nth put, having really written the ones before it. */
final class FailingPutBackend extends DecoratedLocalBackend
{
    private int $putCount = 0;

    public function __construct(LocalStorageBackend $real, private int $failOnPutNumber)
    {
        parent::__construct($real);
    }

    public function put(string $key, string $contents, string $mimeType): void
    {
        $this->putCount++;
        if ($this->putCount === $this->failOnPutNumber) {
            throw new \RuntimeException('Simulated destination write failure');
        }
        parent::put($key, $contents, $mimeType);
    }
}

/**
 * Writes honestly and reads back tampered bytes — a storage that corrupts
 * silently.
 *
 * EVERY read path reports the same corruption, not just get(): the handler
 * happens to verify through get() today, but a double that corrupted only
 * that one path would let a future switch to size()/getRange() pass this
 * test for the wrong reason — no mismatch detected because the double
 * stopped simulating one.
 */
/**
 * Deletes one key happily and refuses to prune a folder — the one failure
 * the migration's epilogue has to survive, and now to report (#484).
 */
final class RefusingToPruneBackend extends DecoratedLocalBackend
{
    public function deletePrefix(string $prefix): void
    {
        throw new \RuntimeException('Simulated cleanup failure on the source location');
    }
}

final class CorruptingReadBackend extends DecoratedLocalBackend
{
    public function get(string $key): string
    {
        return parent::get($key) . '-corrupted';
    }

    public function size(string $key): ?int
    {
        return strlen($this->get($key));
    }

    public function getRange(string $key, int $offset, int $length): string
    {
        return substr($this->get($key), $offset, $length);
    }
}
