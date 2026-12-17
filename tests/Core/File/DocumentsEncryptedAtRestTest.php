<?php

declare(strict_types=1);

namespace Tests\Core\File;

use Core\File\EncryptedFileStorageService;
use Core\File\FileEncryptionMigrator;
use Core\File\FileRepository;
use Core\File\PdfThumbnailCache;
use Core\File\PlainFileCopies;
use Core\File\UploadHandler;
use Core\Photo\ImageVariantService;
use Core\Security\EncryptionService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Documents stored through the upload pipeline, encrypted at rest (issue
 * #1733): the upload, the plaintext copies readers need, and the migration
 * of the files stored before.
 */
#[Group('database')]
final class DocumentsEncryptedAtRestTest extends TestCase
{
    private const CONTENT = "Contrat de location\nNom du locataire : Jeanne Exemple\n";

    private string $root;
    private string $storage;
    private \PDO $pdo;
    private FileRepository $files;
    private EncryptionService $encryption;
    private EncryptedFileStorageService $encrypted;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/scoutmagic_encrypted_docs_' . bin2hex(random_bytes(6));
        $this->storage = $this->root . '/storage';
        mkdir($this->storage . '/temp', 0755, true);

        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            relative_path TEXT NOT NULL,
            original_name TEXT NOT NULL,
            mime_type TEXT NOT NULL,
            size_bytes INTEGER NOT NULL,
            module_id TEXT,
            role_min TEXT NOT NULL DEFAULT "public",
            custom_resolver TEXT,
            encrypted INTEGER NOT NULL DEFAULT 0,
            owner_member_id INTEGER,
            owner_type TEXT,
            owner_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_by INTEGER,
            public_id TEXT UNIQUE
        )');
        $this->files = new FileRepository($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->encrypted = new EncryptedFileStorageService($this->files, $this->encryption, $this->storage);
    }

    protected function tearDown(): void
    {
        $this->delete($this->root);
    }

    public function testAnUploadAskedToBeEncryptedIsNeverOnDiskInClear(): void
    {
        $id = $this->upload($this->handler(withEncryption: true), encrypt: true);

        $file = $this->files->findById($id);
        self::assertNotNull($file);
        self::assertTrue($file->encrypted);
        self::assertSame('owner', $file->ownerType);
        self::assertSame(7, $file->ownerId);
        $moduleId = $this->pdo->prepare('SELECT module_id FROM files WHERE id = ?');
        $moduleId->execute([$id]);
        self::assertSame('rental', $moduleId->fetchColumn());
        self::assertSame(strlen(self::CONTENT), $file->sizeBytes);

        $onDisk = (string) file_get_contents($this->storage . '/' . $file->relativePath);
        self::assertStringNotContainsString('Jeanne', $onDisk);
        self::assertSame(self::CONTENT, $this->encrypted->retrieve($id));
        self::assertSame([], $this->plainFilesUnder($this->storage), 'no clear copy is left behind');
    }

    public function testAnUploadNotAskedToBeEncryptedStaysAsItWas(): void
    {
        $id = $this->upload($this->handler(withEncryption: true), encrypt: false);

        $file = $this->files->findById($id);
        self::assertNotNull($file);
        self::assertFalse($file->encrypted);
        self::assertSame(self::CONTENT, file_get_contents($this->storage . '/' . $file->relativePath));
    }

    public function testAHandlerWithoutTheEncryptedStorageRefusesRatherThanStoreInClear(): void
    {
        try {
            $this->upload($this->handler(withEncryption: false), encrypt: true);
            self::fail('A LogicException was expected.');
        } catch (\LogicException) {
        }

        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
        self::assertSame([], $this->plainFilesUnder($this->storage));
    }

    public function testAPlainCopyOfAnEncryptedFileIsDecryptedAndGoneOnRelease(): void
    {
        $id = $this->encrypted->store(self::CONTENT, 'text/plain', 'contrat.txt', 'docs', 'chief');
        $copies = new PlainFileCopies($this->files, $this->encrypted, $this->storage);

        $path = $copies->pathOf($id);

        self::assertNotNull($path);
        self::assertSame(self::CONTENT, file_get_contents($path));
        self::assertStringStartsWith($this->storage . '/temp/' . PlainFileCopies::PREFIX, $path);
        self::assertSame($path, $copies->pathOf($id), 'one copy per file and instance');

        $copies->release();
        self::assertFileDoesNotExist($path);
    }

    public function testAPlainCopyIsDeletedWhenItsOwnerGoes(): void
    {
        $id = $this->encrypted->store(self::CONTENT, 'text/plain', 'contrat.txt', 'docs', 'chief');
        $copies = new PlainFileCopies($this->files, $this->encrypted, $this->storage);
        $path = $copies->pathOf($id);
        self::assertNotNull($path);

        unset($copies);

        self::assertFileDoesNotExist($path);
    }

    public function testAFileStillInClearIsReadFromACopyTheMigrationCannotChange(): void
    {
        $id = $this->plainFile('docs/plain.txt');
        $copies = new PlainFileCopies($this->files, $this->encrypted, $this->storage);

        $path = $copies->pathOf($id);
        self::assertNotNull($path);
        self::assertStringStartsWith($this->storage . '/temp/' . PlainFileCopies::PREFIX, $path);
        (new FileEncryptionMigrator($this->files, $this->encryption, $this->storage))->encrypt($id);
        self::assertSame(self::CONTENT, file_get_contents($path), 'what the reader holds stays the document');
        self::assertTrue($copies->exists($id));
        self::assertNull($copies->pathOf(999));
        self::assertFalse($copies->exists(999));
    }

    public function testACopyACrashLeftBehindIsSweptAfterAnHour(): void
    {
        $stale = $this->storage . '/temp/' . PlainFileCopies::PREFIX . 'stale';
        $recent = $this->storage . '/temp/' . PlainFileCopies::PREFIX . 'recent';
        $foreign = $this->storage . '/temp/upload_other';
        foreach ([$stale, $recent, $foreign] as $path) {
            file_put_contents($path, 'x');
        }
        touch($stale, time() - PlainFileCopies::STALE_AFTER_SECONDS - 60);
        touch($foreign, time() - PlainFileCopies::STALE_AFTER_SECONDS - 60);

        $id = $this->encrypted->store(self::CONTENT, 'text/plain', 'contrat.txt', 'docs', 'chief');
        (new PlainFileCopies($this->files, $this->encrypted, $this->storage))->pathOf($id);

        self::assertFileDoesNotExist($stale);
        self::assertFileExists($recent);
        self::assertFileExists($foreign, 'only this class\'s own copies are swept');
    }

    /** The hourly core purge sweeps them even when no reader comes along. */
    public function testTheHourlySweepTakesStaleCopiesAndStagedUploadsOnly(): void
    {
        $temp = $this->storage . '/temp/';
        $paths = [
            'copy' => $temp . PlainFileCopies::PREFIX . 'old',
            'upload' => $temp . PlainFileCopies::UPLOAD_PREFIX . 'old',
            'fresh' => $temp . PlainFileCopies::UPLOAD_PREFIX . 'fresh',
            'foreign' => $temp . 'gallery_zip_old',
        ];
        foreach ($paths as $name => $path) {
            file_put_contents($path, 'x');
            if ($name !== 'fresh') {
                touch($path, time() - PlainFileCopies::STALE_AFTER_SECONDS - 60);
            }
        }

        self::assertSame(2, PlainFileCopies::sweepStaleIn($this->storage . '/temp', time()));
        self::assertFileDoesNotExist($paths['copy']);
        self::assertFileDoesNotExist($paths['upload']);
        self::assertFileExists($paths['fresh']);
        self::assertFileExists($paths['foreign']);
    }

    public function testTheMigrationEncryptsInPlaceAndForgetsTheClearDerivatives(): void
    {
        $id = $this->plainFile('docs/contract.pdf');
        $thumbnail = PdfThumbnailCache::pathFor($this->storage, $id);
        @mkdir(dirname($thumbnail), 0755, true);
        file_put_contents($thumbnail, 'jpeg');
        $derivatives = ImageVariantService::derivativeRelativePaths('docs/contract.pdf');
        foreach ($derivatives as $derivative) {
            @mkdir(dirname($this->storage . '/' . $derivative), 0755, true);
            file_put_contents($this->storage . '/' . $derivative, 'variant');
        }

        $outcome = $this->migrator()->encrypt($id);

        self::assertSame(FileEncryptionMigrator::ENCRYPTED, $outcome);
        $file = $this->files->findById($id);
        self::assertNotNull($file);
        self::assertTrue($file->encrypted);
        self::assertSame('docs/contract.pdf', $file->relativePath, 'the row keeps its path');
        self::assertSame(strlen(self::CONTENT), $file->sizeBytes);
        self::assertStringNotContainsString('Jeanne', (string) file_get_contents($this->storage . '/docs/contract.pdf'));
        self::assertSame(self::CONTENT, $this->encrypted->retrieve($id));
        self::assertFileDoesNotExist($thumbnail);
        foreach ($derivatives as $derivative) {
            self::assertFileDoesNotExist($this->storage . '/' . $derivative);
        }
        self::assertSame([], glob($this->storage . '/docs/.encrypting_*') ?: []);
    }

    /** No temporary directory to write in: the nullable answer, never an exception. */
    public function testACopyThatCannotBeWrittenIsNullNotAnException(): void
    {
        $id = $this->plainFile('docs/nowhere.txt');
        rmdir($this->storage . '/temp');
        touch($this->storage . '/temp');

        self::assertNull((new PlainFileCopies($this->files, $this->encrypted, $this->storage))->pathOf($id));
    }

    /** A file the migration encrypts between the row read and the byte read. */
    public function testAFileEncryptedWhileItWasReadIsDecryptedNotCopiedAsCiphertext(): void
    {
        $id = $this->plainFile('docs/racing.txt');
        $migrator = new FileEncryptionMigrator($this->files, $this->encryption, $this->storage);
        $files = new class ($this->pdo, $migrator, $id) extends FileRepository {
            private bool $raced = false;

            public function __construct(\PDO $pdo, private FileEncryptionMigrator $migrator, private int $target)
            {
                parent::__construct($pdo);
            }

            public function findById(int $id): ?\Core\File\FileRecord
            {
                $record = parent::findById($id);
                if ($id === $this->target && !$this->raced) {
                    // The row read says « in clear »; the pass then runs.
                    $this->raced = true;
                    $this->migrator->encrypt($id);
                }

                return $record;
            }
        };
        $storage = new EncryptedFileStorageService($files, $this->encryption, $this->storage);

        $copies = new PlainFileCopies($files, $storage, $this->storage);
        $path = $copies->pathOf($id);
        self::assertNotNull($path);
        self::assertSame(self::CONTENT, file_get_contents($path));
    }

    /** Renamed over, the flag not set yet: the copy is the document, not the blob. */
    public function testACopyTakenBetweenTheRenameAndTheFlagIsDecrypted(): void
    {
        $id = $this->plainFile('docs/between.txt');
        file_put_contents(
            $this->storage . '/docs/between.txt',
            $this->encryption->encrypt(self::CONTENT, 'file_storage')
        );
        $copies = new PlainFileCopies($this->files, $this->encrypted, $this->storage);

        $path = $copies->pathOf($id);
        self::assertNotNull($path);
        self::assertSame(self::CONTENT, file_get_contents($path));
    }

    public function testAPassKilledAfterItsRenameOnlySetsTheFlagNextTime(): void
    {
        $id = $this->plainFile('docs/half.txt');
        // The bytes were replaced, the row never updated.
        file_put_contents(
            $this->storage . '/docs/half.txt',
            $this->encryption->encrypt(self::CONTENT, 'file_storage')
        );

        self::assertSame(FileEncryptionMigrator::ENCRYPTED, $this->migrator()->encrypt($id));
        self::assertSame(self::CONTENT, $this->encrypted->retrieve($id), 'never encrypted twice');
    }

    /** A row deleted while the pass held its bytes: no path recreated for nobody. */
    public function testAFileDeletedDuringThePassIsNotRecreated(): void
    {
        $id = $this->plainFile('docs/deleted.txt');
        $files = new class ($this->pdo) extends FileRepository {
            public function markEncrypted(int $id, int $plaintextSizeBytes): bool
            {
                $this->delete($id);

                return parent::markEncrypted($id, $plaintextSizeBytes);
            }
        };

        $outcome = (new FileEncryptionMigrator($files, $this->encryption, $this->storage))->encrypt($id);

        self::assertSame(FileEncryptionMigrator::MISSING, $outcome);
        self::assertFileDoesNotExist($this->storage . '/docs/deleted.txt');
    }

    public function testTheMigrationLeavesWhatItCannotTake(): void
    {
        $missing = $this->plainFile('docs/gone.txt');
        unlink($this->storage . '/docs/gone.txt');
        $done = $this->encrypted->store(self::CONTENT, 'text/plain', 'contrat.txt', 'docs', 'chief');

        self::assertSame(FileEncryptionMigrator::MISSING, $this->migrator()->encrypt($missing));
        self::assertSame(FileEncryptionMigrator::MISSING, $this->migrator()->encrypt(999));
        self::assertSame(FileEncryptionMigrator::ALREADY, $this->migrator()->encrypt($done));
        self::assertFalse($this->files->findById($missing)?->encrypted ?? true);
    }

    private function migrator(): FileEncryptionMigrator
    {
        return new FileEncryptionMigrator($this->files, $this->encryption, $this->storage);
    }

    private function handler(bool $withEncryption): UploadHandler
    {
        return new class (
            $this->files,
            $this->storage,
            null,
            $withEncryption ? $this->encrypted : null
        ) extends UploadHandler {
            protected function moveFile(string $from, string $to): bool
            {
                return copy($from, $to);
            }
        };
    }

    private function upload(UploadHandler $handler, bool $encrypt): int
    {
        $deposited = $this->root . '/deposited.txt';
        file_put_contents($deposited, self::CONTENT);

        return $handler->handle(
            ['tmp_name' => $deposited, 'name' => 'contrat.txt', 'size' => strlen(self::CONTENT), 'error' => UPLOAD_ERR_OK],
            'docs',
            ['text/plain'],
            1024 * 1024,
            'chief',
            'rental',
            1,
            'owner',
            7,
            encryptAtRest: $encrypt
        );
    }

    private function plainFile(string $relativePath): int
    {
        @mkdir(dirname($this->storage . '/' . $relativePath), 0755, true);
        file_put_contents($this->storage . '/' . $relativePath, self::CONTENT);

        return $this->files->create(
            $relativePath,
            basename($relativePath),
            'text/plain',
            strlen(self::CONTENT),
            'chief',
            'rental',
            null
        );
    }

    /** @return list<string> files whose bytes hold the document in clear */
    private function plainFilesUnder(string $directory): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if ($entry->isFile() && str_contains((string) file_get_contents($entry->getPathname()), 'Jeanne')) {
                $found[] = $entry->getPathname();
            }
        }

        return $found;
    }

    private function delete(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->delete($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
