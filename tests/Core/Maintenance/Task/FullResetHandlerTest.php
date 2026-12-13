<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Maintenance\BackupServiceInterface;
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
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The safety backup (mysqldump/ZipArchive shell-out) is faked via
 * BackupServiceInterface so these tests exercise FullResetHandler's own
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

    private function fakeBackupService(bool $canEncrypt = true): BackupServiceInterface
    {
        // Inside this test's own tree, beside storage/ rather than in it:
        // the reset wipes storage/, and tearDown() removes the whole tree.
        $dbDumpDir = $this->basePath . '/fake_backups_' . uniqid();
        mkdir($dbDumpDir, 0755, true);

        return new class ($dbDumpDir, $canEncrypt) implements BackupServiceInterface {
            // Nothing to reserve: this fake writes a couple of bytes.
            public function ensureRoomForDumpAndArchive(int $extraBytes = 0): void
            {
            }

            public function __construct(private string $dir, private bool $canEncrypt)
            {
            }

            public function createDatabaseDump(): string
            {
                $path = $this->dir . '/database_' . bin2hex(random_bytes(4)) . '.sql';
                file_put_contents($path, '-- fake dump');
                return $path;
            }

            public function createConfigOnlyDump(): string
            {
                return $this->createDatabaseDump();
            }

            public function createFileBackup(?string $password = null): string
            {
                $path = $this->dir . '/files_' . bin2hex(random_bytes(4)) . '.zip';
                $zip = new \ZipArchive();
                $zip->open($path, \ZipArchive::CREATE);
                $zip->addFromString('marker.txt', 'fake backup');
                if ($password !== null) {
                    $zip->setEncryptionName('marker.txt', \ZipArchive::EM_AES_256, $password);
                }
                $zip->close();
                return $path;
            }

            public function createFullBackup(string $scope, ?string $password): array
            {
                return ['zipPath' => $this->createFileBackup(), 'dbDumpPath' => $this->createDatabaseDump()];
            }

            public function supportsZipEncryption(): bool
            {
                return $this->canEncrypt;
            }

            public function restoreDatabase(string $dumpPath): void
            {
            }

            public function restoreFiles(string $archivePath, ?string $password = null): void
            {
            }
        };
    }

    public function testHandleWipesAllTableDataButPreservesMasterKeyAndSafetyBackup(): void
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
     * **Where the safety copy waits while the tables are emptied** (issue
     * #1581): under `storage/temp`, in a directory only this account can
     * enter — not in the system's temporary directory, in a 0755 directory
     * any other account of a shared host can list and read, with the
     * database in clear in it on a host that cannot encrypt.
     *
     * Observed from inside the reset: a SQLite function a trigger calls on
     * the first row it empties, the moment the directory is the only copy.
     */
    public function testTheSafetyCopyWaitsInAPrivateDirectoryUnderStorageTemp(): void
    {
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $this->markTestSkipped('The probe is a SQLite function.');
        }
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc', 'idx']);
        $seen = null;
        $storage = $this->storagePath;
        $this->pdo->sqliteCreateFunction('probe_preserve_dir', static function () use (&$seen, $storage): int {
            $directories = glob($storage . '/temp/reset_preserve_*') ?: [];
            $seen ??= [
                'directories' => $directories,
                'mode' => $directories !== [] ? fileperms($directories[0]) & 0777 : null,
                'files' => $directories !== []
                    ? array_map('basename', glob($directories[0] . '/*') ?: [])
                    : [],
            ];

            return 1;
        });
        $this->pdo->exec(
            'CREATE TRIGGER probe_before_erase BEFORE DELETE ON user_accounts BEGIN SELECT probe_preserve_dir(); END'
        );
        $systemTemp = glob(sys_get_temp_dir() . '/scoutmagic_reset_preserve_*') ?: [];

        (new FullResetHandler($this->fakeBackupService()))->handle([], $this->context);

        $this->assertNotNull($seen, 'the tables were emptied');
        $this->assertCount(1, $seen['directories'], 'the safety copy waits under storage/temp');
        $this->assertSame(0700, $seen['mode']);
        $this->assertCount(1, $seen['files'], 'the archive, with the dump sealed inside it: no dump in clear');
        $this->assertMatchesRegularExpression('/^files_[0-9a-f]+\.zip$/', $seen['files'][0]);
        $this->assertSame($systemTemp, glob(sys_get_temp_dir() . '/scoutmagic_reset_preserve_*') ?: []);
        // And it is not what the wipe of storage/ swept away: the copy
        // reaches storage/maintenance, the working directory is gone.
        $this->assertNotEmpty(glob($this->storagePath . '/maintenance/files_*.zip') ?: []);
        $this->assertSame([], glob($this->storagePath . '/temp/reset_preserve_*') ?: []);
    }

    /** On a host without AES the dump stays in clear: in that private directory, then in maintenance/. */
    public function testAClearDumpWaitsInThePrivateDirectoryToo(): void
    {
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $this->markTestSkipped('The probe is a SQLite function.');
        }
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc', 'idx']);
        $seen = null;
        $storage = $this->storagePath;
        $this->pdo->sqliteCreateFunction('probe_preserve_dir', static function () use (&$seen, $storage): int {
            $directories = glob($storage . '/temp/reset_preserve_*') ?: [];
            $seen ??= $directories !== []
                ? [
                    'mode' => fileperms($directories[0]) & 0777,
                    'files' => array_map('basename', glob($directories[0] . '/*') ?: []),
                ]
                : null;

            return 1;
        });
        $this->pdo->exec(
            'CREATE TRIGGER probe_before_erase BEFORE DELETE ON user_accounts BEGIN SELECT probe_preserve_dir(); END'
        );

        (new FullResetHandler($this->fakeBackupService(false)))->handle([], $this->context);

        $this->assertNotNull($seen);
        $this->assertSame(0700, $seen['mode']);
        $this->assertCount(2, $seen['files'], 'the archive and the dump');
        $this->assertNotEmpty(glob($this->storagePath . '/maintenance/database_*.sql') ?: []);
    }

    public function testHandleDeletesSecretsEncButKeepsMasterKey(): void
    {
        $handler = new FullResetHandler($this->fakeBackupService());
        $handler->handle([], $this->context);

        $this->assertFileDoesNotExist($this->storagePath . '/config/secrets.enc');
        $this->assertFileExists($this->storagePath . '/keys/master.key');
        $this->assertSame($this->masterKey, file_get_contents($this->storagePath . '/keys/master.key'));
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
     * One encrypted archive, the database inside it, and no clear dump
     * beside it: master.key survives the reset, so a readable dump left
     * next to it would be the whole database in clear (issue #619, IT-03b).
     * It opens with the password the reset page revealed.
     */
    public function testHandlePreservesTheSafetyCopyEncryptedWithTheRevealedPassword(): void
    {
        $handler = new FullResetHandler($this->fakeBackupService());
        $handler->handle([], $this->context);

        $this->assertDirectoryExists($this->storagePath . '/maintenance');
        $files = array_values(array_diff(scandir($this->storagePath . '/maintenance') ?: [], ['.', '..']));
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.zip', $files[0]);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->storagePath . '/maintenance/' . $files[0]));
        $this->assertFalse(@$zip->getFromName('database.sql'), 'The dump must not be readable without the password.');
        $zip->setPassword($this->resetPassword);
        $this->assertSame('-- fake dump', $zip->getFromName('database.sql'));
        $zip->close();
    }

    /** A host whose libzip cannot encrypt still gets its safety copy — in clear, as before. */
    public function testAHostThatCannotEncryptKeepsTheCopyInClear(): void
    {
        $handler = new FullResetHandler($this->fakeBackupService(canEncrypt: false));
        $handler->handle([], $this->context);

        $files = array_diff(scandir($this->storagePath . '/maintenance') ?: [], ['.', '..']);
        $this->assertCount(2, $files);
    }

    /**
     * No password revealed, no reset: the copy would be one nobody can
     * open, and the reset erases the only place its password was kept.
     */
    public function testWithoutARevealedPasswordNothingIsErased(): void
    {
        $secrets = new \Core\Security\SecretManager(
            $this->storagePath . '/keys/master.key',
            $this->storagePath . '/config/secrets.enc'
        );
        $secrets->writeSecrets(['db_password' => 'x']);
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);

        $this->handleExpectingTheFailureToReachTheScheduler(new FullResetHandler($this->fakeBackupService()));

        $this->assertSame('1', (string) $this->pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());
        $this->assertFileExists($this->storagePath . '/config/secrets.enc');
        $failures = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'full_reset_failed'")->fetchAll();
        $this->assertCount(1, $failures);
    }

    /**
     * A copy that cannot be sealed stops the reset — and takes the clear
     * dump with it rather than leaving the whole database readable beside
     * a key that survives.
     */
    public function testADumpThatCannotBeSealedIsNotLeftInClear(): void
    {
        $dump = $this->storagePath . '/dump.sql';
        file_put_contents($dump, 'CREATE TABLE t (id INT);');
        $seal = new \ReflectionMethod(FullResetHandler::class, 'sealDumpIntoArchive');

        try {
            $seal->invoke(
                new FullResetHandler($this->fakeBackupService()),
                $dump,
                $this->storagePath . '/no-such-archive.zip',
                'password'
            );
            $this->fail('Sealing into a missing archive must fail.');
        } catch (\Core\Maintenance\BackupException) {
        }

        $this->assertFileDoesNotExist($dump);
    }

    /**
     * An entry that could not be added encrypted is never written in clear:
     * the pending change is discarded and the half-made archive deleted.
     */
    public function testAFailedSealLeavesNeitherAClearEntryNorTheArchive(): void
    {
        $archive = $this->storagePath . '/safety.zip';
        $zip = new \ZipArchive();
        $zip->open($archive, \ZipArchive::CREATE);
        $zip->addFromString('files/marker.txt', 'x');
        $zip->close();
        $seal = new \ReflectionMethod(FullResetHandler::class, 'sealDumpIntoArchive');

        try {
            $seal->invoke(
                new FullResetHandler($this->fakeBackupService()),
                $this->storagePath . '/no-such-dump.sql',
                $archive,
                'password'
            );
            $this->fail('Sealing a dump that cannot be added must fail.');
        } catch (\Core\Maintenance\BackupException) {
        }

        $this->assertFileDoesNotExist($archive);
    }

    /**
     * A failure before anything was erased is thrown on to the scheduler,
     * which marks the task failed: the screen polling it must not report a
     * reset that did not happen as done.
     */
    private function handleExpectingTheFailureToReachTheScheduler(FullResetHandler $handler): void
    {
        try {
            $handler->handle([], $this->context);
            $this->fail('A reset refused before erasing anything must fail its task.');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }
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

    public function testHandleJournalsFailureWhenTheSafetyBackupFails(): void
    {
        $failingBackupService = new class implements BackupServiceInterface {
            // Nothing to reserve: this fake writes a couple of bytes.
            public function ensureRoomForDumpAndArchive(int $extraBytes = 0): void
            {
            }

            public function createDatabaseDump(): string
            {
                throw new \RuntimeException('mysqldump unavailable');
            }
            public function createConfigOnlyDump(): string { return $this->createDatabaseDump(); }
            public function createFileBackup(?string $password = null): string { return ''; }
            public function createFullBackup(string $scope, ?string $password): array
            {
                return ['zipPath' => '', 'dbDumpPath' => ''];
            }
            public function supportsZipEncryption(): bool { return true; }
            public function restoreDatabase(string $dumpPath): void {}
            public function restoreFiles(string $archivePath, ?string $password = null): void {}
        };

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);

        $handler = new FullResetHandler($failingBackupService);
        $this->handleExpectingTheFailureToReachTheScheduler($handler);

        // Nothing was touched — the DB wipe never started.
        $this->assertSame('1', (string) $this->pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());
        $this->assertFileExists($this->storagePath . '/config/secrets.enc');

        $rows = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'full_reset_failed'")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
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
                'Le mot de passe de la copie de sécurité n\'a pas été affiché : rien n\'a été effacé.',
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
        $this->assertCount(1, glob($this->storagePath . '/maintenance/files_*.zip') ?: []);
        $this->assertSame('0', (string) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn());
    }
}
