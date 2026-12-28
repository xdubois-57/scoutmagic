<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Maintenance\BackupService;
use Core\Maintenance\BackupServiceInterface;
use Core\Maintenance\Portable\PortableArchive;
use Core\Maintenance\Portable\PortableArchiveHints;
use Core\Maintenance\Task\FullResetHandler;
use Core\Mail\MailService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerRunner;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Storage\Location\Config\LocalLocationConfig;
use Core\Storage\Location\StorageLocationRepository;
use Core\Storage\Location\StorageLocationType;
use Core\Security\EncryptionService;
use Core\Security\SecretManager;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The archive is the real one; only the database export is faked, so these
 * tests exercise FullResetHandler's own
 * truncate/wipe/preserve logic for real, against a real (SQLite) database
 * and a real synthetic storage/ tree — without needing a live MySQL server.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class FullResetHandlerTest extends TestCase
{
    private \PDO $pdo;
    private string $basePath;
    private string $storagePath;
    private TaskContext $context;
    private string $masterKey;
    private string $resetPassword;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->basePath = sys_get_temp_dir() . '/full_reset_handler_test_' . uniqid();
        $this->storagePath = $this->basePath . '/storage';
        mkdir($this->storagePath . '/keys', 0755, true);
        mkdir($this->storagePath . '/config', 0755, true);
        mkdir($this->storagePath . '/uploads', 0755, true);
        mkdir($this->basePath . '/schema', 0755, true);
        // A real key and secrets file: the reset reads the safety copy's
        // password from them (issue #619, IT-03b) before erasing them.
        $secrets = new \Core\Security\SecretManager(
            $this->storagePath . '/keys/master.key',
            $this->storagePath . '/config/secrets.enc'
        );
        rmdir($this->storagePath . '/keys');
        $secrets->generateMasterKey();
        $secrets->writeSecrets(['db_password' => 'x']);
        $this->masterKey = (string) file_get_contents($this->storagePath . '/keys/master.key');
        $this->resetPassword = \Core\Maintenance\BackupPasswords::forStorage($this->storagePath)->fullResetPassword();
        file_put_contents($this->storagePath . '/uploads/doc.pdf', 'fake-pdf-bytes');

        $connection = Connection::withPdo($this->pdo);
        $settings = new SettingService(new SettingRepository($this->pdo));

        $this->context = new TaskContext(
            $connection,
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $settings,
            new UserAccountRepository($this->pdo, $encryption),
            $this->storagePath
        );
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->basePath);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $child = $path . '/' . $entry;
                is_dir($child) && !is_link($child) ? $this->removeTree($child) : @unlink($child);
            }
        }
        @rmdir($path);
    }

    /**
     * The real portable archive, over a database export of three bytes: the
     * test database is SQLite, which the dumper does not read.
     */
    private function fakeBackupService(bool $canEncrypt = true): BackupServiceInterface
    {
        return new class (
            $this->context->connection,
            $this->storagePath,
            $this->basePath,
            $canEncrypt
        ) extends BackupService {
            public function __construct(
                Connection $connection,
                private readonly string $storage,
                string $basePath,
                private readonly bool $canEncrypt
            ) {
                parent::__construct($connection, $storage, $basePath);
            }

            public function createDatabaseDump(): string
            {
                $dir = $this->storage . '/maintenance';
                if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                    throw new \RuntimeException('maintenance/ cannot be written');
                }
                $path = $dir . '/database_' . bin2hex(random_bytes(4)) . '.sql';
                file_put_contents($path, '-- fake dump');

                return $path;
            }

            public function estimateDatabaseDumpBytes(): int
            {
                return 12;
            }

            public function supportsZipEncryption(): bool
            {
                return $this->canEncrypt;
            }
        };
    }

    /** The one archive the reset left, wherever it put it. */
    private function safetyCopy(): string
    {
        $files = glob($this->storagePath . '/maintenance/*') ?: [];
        $this->assertCount(1, $files, 'one archive in storage/maintenance, and nothing beside it');
        $this->assertStringEndsWith('.zip', $files[0]);

        return $files[0];
    }

    /** @return array<string, mixed> the context of the one line of this type */
    private function journalContext(string $type, string $level): array
    {
        $statement = $this->pdo->prepare('SELECT level, context FROM event_log WHERE event_type = ?');
        $statement->execute([$type]);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows, $type);
        $this->assertSame($level, $rows[0]['level']);
        $context = json_decode((string) $rows[0]['context'], true);
        $this->assertIsArray($context);

        return $context;
    }

    private function seedAnAccount(): void
    {
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc', 'idx']);
    }

    private function assertNothingWasErased(): void
    {
        $this->assertSame('1', (string) $this->pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());
        $this->assertFileExists($this->storagePath . '/config/secrets.enc');
        $this->assertSame($this->masterKey, file_get_contents($this->storagePath . '/keys/master.key'));
        $this->assertFileExists($this->storagePath . '/uploads/doc.pdf');
    }

    public function testHandleWipesAllTableData(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->assertSame('1', (string) $this->pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());

        $handler = new FullResetHandler($this->fakeBackupService());
        $handler->handle([], $this->context);

        $this->assertSame('0', (string) $this->pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());
    }

    /**
     * Issue #1440: the reset empties every table under the pass that runs
     * it, and the pass used to go on with the tasks it had claimed —
     * writing into a database meant to be blank. It ends with the reset,
     * and the rows it held are gone with the rest.
     */
    public function testAResetEndsItsPassAndRunsNothingItHadClaimed(): void
    {
        $repository = new SchedulerRepository($this->pdo);
        $due = (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
        $resetId = $repository->create('core', 'full_reset', $due, null, null);
        $repository->create('core', 'tache_ponctuelle', $due, null, null);
        $repository->create('core', 'tache_ponctuelle', $due, null, null);

        $counting = new class implements TaskHandlerInterface {
            public int $calls = 0;

            public function handle(array $payload, TaskContext $context): void
            {
                $this->calls++;
            }
        };
        $runner = new SchedulerRunner($repository, $this->context->journal);
        $runner->setTaskContext($this->context);
        $runner->registerHandler('core', 'full_reset', new FullResetHandler($this->fakeBackupService()));
        $runner->registerHandler('core', 'tache_ponctuelle', $counting);

        $runner->processOverdue();

        $this->assertTrue($runner->passStopped());
        $this->assertSame(0, $counting->calls, 'nothing ran against the emptied database');
        $this->assertSame(
            '0',
            (string) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn(),
            'nothing was written back for the rows the reset emptied'
        );
        $context = json_decode(
            (string) $this->pdo->query(
                "SELECT context FROM event_log WHERE event_type = 'scheduler_pass_stopped'"
            )->fetchColumn(),
            true
        );
        $this->assertIsArray($context);
        ksort($context);
        $this->assertSame(
            ['abandoned' => 2, 'released' => 0, 'task_id' => $resetId, 'task_key' => 'full_reset'],
            $context
        );
    }

    /**
     * The copy does not move while the tables are emptied (issue #1464): it
     * already is where it will be found, and no export in clear is beside
     * it. Observed from inside the reset, by a SQLite function a trigger
     * calls on the first row it empties.
     */
    public function testTheSafetyCopyIsAlreadyInPlaceWhenTheTablesAreEmptied(): void
    {
        $this->seedAnAccount();
        $seen = null;
        $maintenance = $this->storagePath . '/maintenance';
        $this->pdo->sqliteCreateFunction('probe_copy', static function () use (&$seen, $maintenance): int {
            $seen ??= array_map(
                static fn(string $path): array => [$path, filesize($path)],
                glob($maintenance . '/*') ?: []
            );

            return 1;
        });
        $this->pdo->exec(
            'CREATE TRIGGER probe_before_erase BEFORE DELETE ON user_accounts BEGIN SELECT probe_copy(); END'
        );

        (new FullResetHandler($this->fakeBackupService()))->handle([], $this->context);

        $copy = $this->safetyCopy();
        $this->assertSame([[$copy, filesize($copy)]], $seen);
        $this->assertSame(filemtime($copy), FullResetHandler::oldestCopyWrittenAt($this->storagePath));
        $this->assertSame(['safety_copy_kept' => true], $this->journalContext('full_reset_performed', 'security'));
    }

    /**
     * Issue #2138: master.key goes with the rest. Kept, it opened nothing —
     * the keys of the personal columns are in secrets.enc — and the
     * installation wizard refused to install over it.
     */
    public function testHandleDeletesBothKeyFiles(): void
    {
        $handler = new FullResetHandler($this->fakeBackupService());
        $handler->handle([], $this->context);

        $this->assertFileDoesNotExist($this->storagePath . '/config/secrets.enc');
        $this->assertFileDoesNotExist($this->storagePath . '/keys/master.key');
    }

    public function testHandleDeletesOtherStorageFiles(): void
    {
        $handler = new FullResetHandler($this->fakeBackupService());
        $handler->handle([], $this->context);

        $this->assertFileDoesNotExist($this->storagePath . '/uploads/doc.pdf');
    }

    /**
     * **A declared storage location survives the wipe, and it has to.**
     *
     * Until D10 the safety copy taken in step 1 contained it, so deleting
     * it here was reversible. It no longer does — no archive carries a
     * declared location — and wiping it would have made this operation
     * quietly more destructive than it had ever been, with no archive and
     * no warning between an administrator and the only copy of six years
     * of photographs.
     *
     * The undeclared folder in the same tree is asserted in the same
     * test on purpose: what survives is the DECLARATION, not a name, and
     * a reset that spared all of `storage/` would be a reset that reset
     * nothing.
     */
    public function testADeclaredLocationSurvivesTheWipeAndAnUndeclaredFolderDoesNot(): void
    {
        $this->declareLocation('Galerie', 'gallery');
        mkdir($this->storagePath . '/gallery/1', 0755, true);
        file_put_contents($this->storagePath . '/gallery/1/photo.jpg', 'fake-jpeg-bytes');

        $handler = new FullResetHandler($this->fakeBackupService());
        $handler->handle([], $this->context);

        $this->assertFileExists(
            $this->storagePath . '/gallery/1/photo.jpg',
            'A reset destroyed a declared location that no archive covers.'
        );
        $this->assertSame('fake-jpeg-bytes', file_get_contents($this->storagePath . '/gallery/1/photo.jpg'));
        $this->assertFileDoesNotExist($this->storagePath . '/uploads/doc.pdf');
    }

    /**
     * The locations are read BEFORE the tables are emptied.
     *
     * Step 2 truncates `storage_locations`; asking afterwards which
     * directories were declared answers "none", and step 4 would then
     * delete every one of them. The bug would be invisible in any test
     * that declared nothing, which is why this one declares a location
     * whose folder is nested two levels deep — the shallow case is
     * already covered above, and a nested one also exercises the
     * recursion's preserve check rather than only its first level.
     */
    public function testALocationNestedUnderAnotherFolderAlsoSurvives(): void
    {
        $this->declareLocation('Disque monté', 'media/photos');
        mkdir($this->storagePath . '/media/photos', 0755, true);
        file_put_contents($this->storagePath . '/media/photos/holiday.jpg', 'fake-jpeg-on-a-nas');
        file_put_contents($this->storagePath . '/media/README.txt', 'not-a-location');

        $handler = new FullResetHandler($this->fakeBackupService());
        $handler->handle([], $this->context);

        $this->assertFileExists($this->storagePath . '/media/photos/holiday.jpg');
        $this->assertFileDoesNotExist(
            $this->storagePath . '/media/README.txt',
            'Only the declared folder is spared, not the one that happens to contain it.'
        );
    }

    /**
     * Declares a local storage location the way a real installation does.
     */
    private function declareLocation(string $label, string $path): void
    {
        (new StorageLocationRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        ))->create(StorageLocationType::Local, $label, new LocalLocationConfig($path), null);
    }

    /**
     * The archive's own key must open its own secrets: a restore refuses the
     * pair otherwise, and by then nothing else would be left.
     */
    public function testACopyWhoseKeyDoesNotOpenItsSecretsStopsEverything(): void
    {
        $this->seedAnAccount();
        $service = new class (
            $this->context->connection,
            $this->storagePath,
            $this->basePath,
            $this->fakeBackupService()
        ) extends BackupService {
            public function __construct(
                Connection $connection,
                private readonly string $storage,
                string $basePath,
                private readonly BackupServiceInterface $whole
            ) {
                parent::__construct($connection, $storage, $basePath);
            }

            public function createPortableBackup(
                string $passphrase,
                PortableArchiveHints $hints,
                ?string $installationId
            ): array {
                $keyFile = $this->storage . '/keys/master.key';
                $key = (string) file_get_contents($keyFile);
                file_put_contents($keyFile, random_bytes(32));
                try {
                    return $this->whole->createPortableBackup($passphrase, $hints, $installationId);
                } finally {
                    file_put_contents($keyFile, $key);
                }
            }
        };

        $this->handleExpectingTheFailureToReachTheScheduler(new FullResetHandler($service));

        $this->assertNothingWasErased();
        $this->assertSame('copy_not_usable', $this->journalContext('full_reset_aborted', 'error')['reason']);
    }

    /** The copy cannot take its name: the export beside it must not outlive the attempt. */
    public function testACopyThatCannotBeRenamedLeavesNoExportInClear(): void
    {
        $this->seedAnAccount();
        $service = new class (
            $this->context->connection,
            $this->storagePath,
            $this->basePath
        ) extends BackupService {
            public function __construct(
                Connection $connection,
                private readonly string $storage,
                string $basePath
            ) {
                parent::__construct($connection, $storage, $basePath);
            }

            public function supportsZipEncryption(): bool
            {
                return true;
            }

            public function createPortableBackup(
                string $passphrase,
                PortableArchiveHints $hints,
                ?string $installationId
            ): array {
                $dir = $this->storage . '/maintenance';
                @mkdir($dir, 0755, true);
                file_put_contents($dir . '/database_left.sql', '-- dump in clear');

                return ['zipPath' => $dir . '/gone.zip', 'dbDumpPath' => $dir . '/database_left.sql'];
            }
        };

        $this->handleExpectingTheFailureToReachTheScheduler(new FullResetHandler($service));

        $this->assertNothingWasErased();
        $this->assertFileDoesNotExist($this->storagePath . '/maintenance/database_left.sql');
    }

    /** A link inside storage/ is another name for the same copy, not another file. */
    public function testALinkToTheCopysFolderDoesNotCostTheCopy(): void
    {
        @mkdir($this->storagePath . '/maintenance', 0755, true);
        symlink($this->storagePath . '/maintenance', $this->storagePath . '/alias');

        (new FullResetHandler($this->fakeBackupService()))->handle([], $this->context);

        $this->safetyCopy();
        $this->assertSame(['safety_copy_kept' => true], $this->journalContext('full_reset_performed', 'security'));
        @unlink($this->storagePath . '/alias');
    }

    /**
     * The copy is a portable backup (issue #2138): opened with the password
     * the reset page revealed, it gives back the database AND the keys the
     * reset has just erased — without which every name in it is ciphertext.
     */
    public function testTheSafetyCopyIsAPortableBackupCarryingTheKeysThatWereErased(): void
    {
        $secretsFile = (string) file_get_contents($this->storagePath . '/config/secrets.enc');

        (new FullResetHandler($this->fakeBackupService()))->handle([], $this->context);

        $archive = PortableArchive::open($this->safetyCopy(), $this->resetPassword);
        $archive->verifyDeclaredMembers();
        $this->assertSame('-- fake dump', stream_get_contents($archive->databaseDumpStream()));
        $this->assertSame(
            ['storage/keys/master.key' => $this->masterKey, 'storage/config/secrets.enc' => $secretsFile],
            $archive->unsealSecrets()
        );
        $this->assertContains('storage/uploads/doc.pdf', $archive->restorableEntries());
        $archive->close();
    }

    /**
     * A host whose libzip cannot encrypt can make no portable backup: the
     * reset leaves no copy at all — and above all no export in clear.
     */
    public function testAHostThatCannotEncryptLeavesNoCopyAndNoExportInClear(): void
    {
        $this->seedAnAccount();

        (new FullResetHandler($this->fakeBackupService(canEncrypt: false)))
            ->handle([FullResetHandler::WITHOUT_COPY_ACCEPTED => true], $this->context);

        $this->assertSame('0', (string) $this->pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());
        $this->assertSame([], glob($this->storagePath . '/maintenance/*'));
        $this->assertSame(['safety_copy_kept' => false], $this->journalContext('full_reset_performed', 'security'));
        $this->assertStringContainsString(
            'Aucune copie de sécurité',
            (string) $this->pdo->query('SELECT description FROM event_log')->fetchColumn()
        );
    }

    /** Asked by the page, and again here: nobody agreed, nothing is erased. */
    public function testWithoutEncryptionNothingIsErasedUnlessTheMissingCopyWasAccepted(): void
    {
        $this->seedAnAccount();

        $message = $this->handleExpectingTheFailureToReachTheScheduler(
            new FullResetHandler($this->fakeBackupService(canEncrypt: false))
        );

        $this->assertStringEndsWith('Rien n\'a été effacé.', $message);
        $this->assertNothingWasErased();
        $context = $this->journalContext('full_reset_aborted', 'error');
        $this->assertSame(['confirm', 'not_confirmed'], [$context['step'], $context['reason']]);
    }

    /**
     * No password revealed, no reset: the copy would be one nobody can
     * open, and the reset erases the only place its password was kept.
     */
    public function testWithoutARevealedPasswordNothingIsErased(): void
    {
        (new SecretManager(
            $this->storagePath . '/keys/master.key',
            $this->storagePath . '/config/secrets.enc'
        ))->writeSecrets(['db_password' => 'x']);
        $this->seedAnAccount();

        $this->handleExpectingTheFailureToReachTheScheduler(new FullResetHandler($this->fakeBackupService()));

        $this->assertNothingWasErased();
        $this->assertSame('confirm', $this->journalContext('full_reset_aborted', 'error')['step']);
    }

    /**
     * Issue #1464: storage/maintenance cannot receive the copy — here a file
     * stands in its place. Everything stops before the first erasing, and
     * the journal names the account that asked.
     */
    public function testACopyThatCannotBeWrittenStopsEverythingBeforeTheFirstErasing(): void
    {
        $this->seedAnAccount();
        file_put_contents($this->storagePath . '/maintenance', 'not a directory');

        $message = $this->handleExpectingTheFailureToReachTheScheduler(
            new FullResetHandler($this->fakeBackupService()),
            ['requested_by_user_account_id' => 1]
        );

        $this->assertSame('La copie de sécurité n\'a pas pu être créée. Rien n\'a été effacé.', $message);
        $this->assertNothingWasErased();
        $context = $this->journalContext('full_reset_aborted', 'error');
        $this->assertSame(['copy', 'copy_not_created'], [$context['step'], $context['reason']]);
        $this->assertSame('1', (string) $this->pdo->query(
            "SELECT user_account_id FROM event_log WHERE event_type = 'full_reset_aborted'"
        )->fetchColumn());
    }

    /**
     * An archive cut short — a disk full at the last write says nothing —
     * is found before anything is erased, and is not left behind either.
     */
    public function testACopyCutShortStopsEverythingBeforeTheFirstErasing(): void
    {
        $this->seedAnAccount();
        $service = new class (
            $this->context->connection,
            $this->storagePath,
            $this->basePath,
            $this->fakeBackupService()
        ) extends BackupService {
            public function __construct(
                Connection $connection,
                string $storage,
                string $basePath,
                private readonly BackupServiceInterface $whole
            ) {
                parent::__construct($connection, $storage, $basePath);
            }

            public function createPortableBackup(
                string $passphrase,
                PortableArchiveHints $hints,
                ?string $installationId
            ): array {
                $result = $this->whole->createPortableBackup($passphrase, $hints, $installationId);
                $bytes = (string) file_get_contents($result['zipPath']);
                file_put_contents($result['zipPath'], substr($bytes, 0, intdiv(strlen($bytes), 2)));

                return $result;
            }
        };

        $this->handleExpectingTheFailureToReachTheScheduler(new FullResetHandler($service));

        $this->assertNothingWasErased();
        $this->assertSame([], glob($this->storagePath . '/maintenance/*'));
        $context = $this->journalContext('full_reset_aborted', 'error');
        $this->assertSame(['check', 'copy_not_usable'], [$context['step'], $context['reason']]);
    }

    /**
     * A failure before anything was erased is thrown on to the scheduler,
     * which marks the task failed: the screen polling it must not report a
     * reset that did not happen as done.
     *
     * @param array<string, mixed> $payload
     */
    private function handleExpectingTheFailureToReachTheScheduler(
        FullResetHandler $handler,
        array $payload = []
    ): string {
        try {
            $handler->handle($payload, $this->context);
        } catch (\Core\Maintenance\BackupException $e) {
            return $e->getMessage();
        }

        $this->fail('A reset refused before erasing anything must fail its task.');
    }

    public function testHandleRecreatesEmptyDirectoryStructure(): void
    {
        $handler = new FullResetHandler($this->fakeBackupService());
        $handler->handle([], $this->context);

        $this->assertDirectoryExists($this->storagePath . '/keys');
        $this->assertDirectoryExists($this->storagePath . '/config');
        $this->assertDirectoryExists($this->storagePath . '/temp');
    }

    public function testHandleWritesTheFirstJournalEntryOfTheNewInstallation(): void
    {
        $handler = new FullResetHandler($this->fakeBackupService());
        $handler->handle([], $this->context);

        $rows = $this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('full_reset_performed', $rows[0]['event_type']);
        $this->assertNull($rows[0]['user_account_id']);
        $this->assertStringNotContainsString('emplacement', (string) $rows[0]['description']);
        $this->assertStringContainsString(
            'storage/maintenance/' . basename($this->safetyCopy()),
            (string) $rows[0]['description']
        );
    }

    /**
     * The journal names what is still on the disk.
     *
     * An entry saying only « retour à l'état d'installation neuve » would
     * be read, by whoever comes to the journal after a reset, as an empty
     * disk — and the folders it left are exactly the ones with something
     * irreplaceable in them.
     */
    public function testTheJournalSaysAFolderWasKeptWhenOneWas(): void
    {
        $this->declareLocation('Galerie', 'gallery');
        mkdir($this->storagePath . '/gallery', 0755, true);

        $handler = new FullResetHandler($this->fakeBackupService());
        $handler->handle([], $this->context);

        $rows = $this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertStringContainsString('1 emplacement de stockage conservé', (string) $rows[0]['description']);
        $this->assertStringContainsString('aucune archive', (string) $rows[0]['description']);
    }

    /**
     * A refusal before anything was erased must reach the scheduler as the
     * refusal itself, even when the journal that should record it is gone:
     * the operator is told why nothing happened, not that a table is missing.
     */
    public function testARefusalStillReachesTheSchedulerWhenTheJournalIsGone(): void
    {
        (new \Core\Security\SecretManager(
            $this->storagePath . '/keys/master.key',
            $this->storagePath . '/config/secrets.enc'
        ))->writeSecrets(['db_password' => 'x']);
        $this->pdo->exec('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (\'enc\', \'idx\')');
        $this->pdo->exec('DROP TABLE event_log');

        try {
            (new FullResetHandler($this->fakeBackupService()))->handle([], $this->context);
            $this->fail('A reset refused before erasing anything must fail its task.');
        } catch (\Core\Maintenance\BackupException $e) {
            $this->assertSame(
                'Le mot de passe de la copie de sécurité n\'a pas été affiché. Rien n\'a été effacé.',
                $e->getMessage()
            );
        }

        $this->assertSame('1', (string) $this->pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());
        $this->assertFileExists($this->storagePath . '/config/secrets.enc');
    }

    /**
     * Once erasing has begun there is nobody left to tell: a journal that
     * refuses every line (here a trigger, as a full disk or a broken table
     * would) costs the record, never the reset — the task completes, the
     * data is gone and the safety copy is where the page says it is.
     */
    public function testAJournalThatRefusesEveryLineDoesNotFailAResetAlreadyUnderWay(): void
    {
        $this->pdo->exec('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (\'enc\', \'idx\')');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_every_journal_line BEFORE INSERT ON event_log
             BEGIN SELECT RAISE(ABORT, 'journal refused'); END"
        );

        (new FullResetHandler($this->fakeBackupService()))->handle([], $this->context);

        $this->assertSame('0', (string) $this->pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());
        $this->assertFileDoesNotExist($this->storagePath . '/config/secrets.enc');
        $this->assertCount(1, glob($this->storagePath . '/maintenance/full_reset_copy_*.zip') ?: []);
        $this->assertSame('0', (string) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn());
    }
}
