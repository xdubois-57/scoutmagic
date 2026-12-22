<?php

declare(strict_types=1);

namespace Tests\Core\File;

use Core\File\FileRepository;
use Core\File\UploadException;
use Core\File\UploadHandler;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\Group('database')]
class UploadHandlerTest extends TestCase
{
    private string $tmpDir;
    private string $tmpRoot;
    private TestUploadHandler $handler;
    private \PDO $pdo;

    protected function setUp(): void
    {
        // Nested rather than directly under the system temp directory:
        // `DiskBudget` charges a declared quota for `storage/`'s whole
        // parent tree, so a flat temp directory would drag in everything
        // else on the machine.
        $this->tmpRoot = sys_get_temp_dir() . '/scoutmagic_upload_test_' . uniqid();
        $this->tmpDir = $this->tmpRoot . '/storage';
        mkdir($this->tmpDir, 0755, true);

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

        $repo = new FileRepository($this->pdo);
        $this->handler = new TestUploadHandler($repo, $this->tmpDir);
    }

    protected function tearDown(): void
    {
        $this->recursiveDelete($this->tmpRoot);
    }

    public function testSuccessfulUploadCreatesFileAndRecord(): void
    {
        $tmpFile = $this->createTempImage();

        $fileId = $this->handler->handle(
            ['tmp_name' => $tmpFile, 'name' => 'photo.jpg', 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
            'test',
            ['image/jpeg', 'image/png'],
            10 * 1024 * 1024,
            'public',
            null,
            1
        );

        $this->assertGreaterThan(0, $fileId);

        // Verify file exists in storage
        $stmt = $this->pdo->prepare('SELECT relative_path FROM files WHERE id = ?');
        $stmt->execute([$fileId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertFileExists($this->tmpDir . '/' . $row['relative_path']);
    }

    /** A move cut short (disk full, a size limit) leaves nothing behind in storage. */
    public function testAMoveCutShortLeavesNoPartialFile(): void
    {
        $tmpFile = $this->createTempImage();
        $handler = new class (new FileRepository($this->pdo), $this->tmpDir) extends UploadHandler {
            protected function moveFile(string $from, string $to): bool
            {
                file_put_contents($to, 'part');

                return false;
            }
        };

        try {
            $handler->handle(
                ['tmp_name' => $tmpFile, 'name' => 'photo.jpg', 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
                'test',
                ['image/jpeg', 'image/png'],
                10 * 1024 * 1024,
                'public',
                null,
                1,
                null,
                null,
                false
            );
            $this->fail('the failed move went through');
        } catch (UploadException) {
        }

        $this->assertSame([], glob($this->tmpDir . '/test/*') ?: []);
    }

    public function testRejectedMimeTypeThrowsException(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($tmpFile, 'not an image');

        $this->expectException(UploadException::class);
        $this->expectExceptionMessage('non autorisé');

        $this->handler->handle(
            ['tmp_name' => $tmpFile, 'name' => 'evil.txt', 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
            'test',
            ['image/jpeg'],
            10 * 1024 * 1024,
            'public'
        );
    }

    public function testFileSizeLimitThrowsException(): void
    {
        $tmpFile = $this->createTempImage();

        $this->expectException(UploadException::class);
        $this->expectExceptionMessage('taille maximale');

        $this->handler->handle(
            ['tmp_name' => $tmpFile, 'name' => 'photo.jpg', 'size' => 20 * 1024 * 1024, 'error' => UPLOAD_ERR_OK],
            'test',
            ['image/jpeg'],
            1, // 1 byte max
            'public'
        );
    }

    public function testGeneratedFilenameIsRandom(): void
    {
        $tmpFile1 = $this->createTempImage();
        $tmpFile2 = $this->createTempImage();

        $id1 = $this->handler->handle(
            ['tmp_name' => $tmpFile1, 'name' => 'photo.jpg', 'size' => filesize($tmpFile1), 'error' => UPLOAD_ERR_OK],
            'test',
            ['image/jpeg'],
            10 * 1024 * 1024,
            'public'
        );

        $id2 = $this->handler->handle(
            ['tmp_name' => $tmpFile2, 'name' => 'photo.jpg', 'size' => filesize($tmpFile2), 'error' => UPLOAD_ERR_OK],
            'test',
            ['image/jpeg'],
            10 * 1024 * 1024,
            'public'
        );

        $stmt = $this->pdo->prepare('SELECT relative_path FROM files WHERE id IN (?, ?)');
        $stmt->execute([$id1, $id2]);
        $rows = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(2, $rows);
        $this->assertNotSame($rows[0], $rows[1]);
    }

    public function testExifDataStrippedFromJpeg(): void
    {
        // Create a JPEG with EXIF
        $tmpFile = tempnam(sys_get_temp_dir(), 'exif');
        $img = imagecreatetruecolor(100, 100);
        imagejpeg($img, $tmpFile, 90);
        imagedestroy($img);

        $fileId = $this->handler->handle(
            ['tmp_name' => $tmpFile, 'name' => 'exif.jpg', 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
            'test',
            ['image/jpeg'],
            10 * 1024 * 1024,
            'public'
        );

        $stmt = $this->pdo->prepare('SELECT relative_path FROM files WHERE id = ?');
        $stmt->execute([$fileId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $storedPath = $this->tmpDir . '/' . $row['relative_path'];

        // Verify it's a valid JPEG (GD re-encoded)
        $this->assertNotFalse(@imagecreatefromjpeg($storedPath));
    }

    public function testExifOrientationIsAppliedBeforeStripping(): void
    {
        // A landscape-dimensioned JPEG (20x10) tagged as EXIF orientation 6
        // (rotate 90° CW to display upright) — the phone-camera case: pixels
        // are stored sideways, the tag says how to fix it on display. Once
        // EXIF is stripped, that tag is gone, so orientation must be baked
        // into the pixels first or the photo stays sideways forever.
        $tmpFile = tempnam(sys_get_temp_dir(), 'exif_orientation');
        file_put_contents($tmpFile, $this->createJpegWithOrientation(20, 10, 6));

        $fileId = $this->handler->handle(
            ['tmp_name' => $tmpFile, 'name' => 'photo.jpg', 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
            'test',
            ['image/jpeg'],
            10 * 1024 * 1024,
            'public'
        );

        $stmt = $this->pdo->prepare('SELECT relative_path FROM files WHERE id = ?');
        $stmt->execute([$fileId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $storedPath = $this->tmpDir . '/' . $row['relative_path'];

        $stored = imagecreatefromjpeg($storedPath);
        $this->assertNotFalse($stored);
        // A 90° rotation swaps the dimensions: 20x10 becomes 10x20.
        $this->assertSame(10, imagesx($stored));
        $this->assertSame(20, imagesy($stored));
    }

    public function testOwnerTypeAndOwnerIdArePropagatedToTheFileRow(): void
    {
        $tmpFile = $this->createTempImage();

        $fileId = $this->handler->handle(
            ['tmp_name' => $tmpFile, 'name' => 'photo.jpg', 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
            'test', ['image/jpeg'], 10 * 1024 * 1024, 'identified', 'gallery', 1,
            'discussion_group', 42
        );

        $stmt = $this->pdo->prepare('SELECT owner_type, owner_id FROM files WHERE id = ?');
        $stmt->execute([$fileId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('discussion_group', $row['owner_type']);
        $this->assertSame(42, (int) $row['owner_id']);
    }

    public function testOwnerTypeAndOwnerIdDefaultToNull(): void
    {
        $tmpFile = $this->createTempImage();

        $fileId = $this->handler->handle(
            ['tmp_name' => $tmpFile, 'name' => 'photo.jpg', 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
            'test', ['image/jpeg'], 10 * 1024 * 1024, 'public'
        );

        $stmt = $this->pdo->prepare('SELECT owner_type, owner_id FROM files WHERE id = ?');
        $stmt->execute([$fileId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['owner_type']);
        $this->assertNull($row['owner_id']);
    }

    /**
     * A name longer than `files.original_name` holds is cut, its extension
     * kept (issue #1466): a sender or a browser can supply any name.
     */
    public function testANameLongerThanTheColumnIsCutKeepingItsExtension(): void
    {
        $tmpFile = $this->createTempImage();
        $long = str_repeat('é', 300) . '.jpg';

        $fileId = $this->handler->handle(
            ['tmp_name' => $tmpFile, 'name' => $long, 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
            'test', ['image/jpeg'], 10 * 1024 * 1024, 'public'
        );

        $name = (string) $this->pdo->query("SELECT original_name FROM files WHERE id = {$fileId}")->fetchColumn();
        $this->assertSame(UploadHandler::MAX_ORIGINAL_NAME, mb_strlen($name, 'UTF-8'));
        $this->assertStringEndsWith('é.jpg', $name);
    }

    /** Bytes that are not UTF-8, a path and control characters never reach the row. */
    public function testANameIsMadeValidUtf8WithoutPathOrControlCharacters(): void
    {
        $this->assertSame('facture?.pdf', UploadHandler::boundedOriginalName("../../dossier/fac\x01ture\xFF.pdf"));
        $this->assertSame('file', UploadHandler::boundedOriginalName("\x00\x1F"));
        $this->assertSame('releve.pdf', UploadHandler::boundedOriginalName('C:\\Users\\x\\releve.pdf'));
    }

    /**
     * A row the database refuses leaves no file in storage/ (issue #1466):
     * the bytes were already moved, and nothing would ever point at them.
     */
    public function testARowTheDatabaseRefusesLeavesNoFileBehind(): void
    {
        $repository = new class ($this->pdo) extends FileRepository {
            public function create(
                string $relativePath,
                string $originalName,
                string $mimeType,
                int $sizeBytes,
                string $roleMin = 'public',
                ?string $moduleId = null,
                ?int $createdBy = null,
                bool $encrypted = false,
                ?int $ownerMemberId = null,
                ?string $ownerType = null,
                ?int $ownerId = null
            ): int {
                throw new \PDOException('SQLSTATE[22001]: Data too long for column original_name');
            }
        };
        $handler = new TestUploadHandler($repository, $this->tmpDir);
        $tmpFile = $this->createTempImage();

        try {
            $handler->handle(
                ['tmp_name' => $tmpFile, 'name' => 'photo.jpg', 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
                'test', ['image/jpeg'], 10 * 1024 * 1024, 'public'
            );
            $this->fail('The refusal must reach the caller.');
        } catch (\PDOException) {
        }

        $this->assertSame([], glob($this->tmpDir . '/test/*') ?: []);
    }

    public function testAStoredNameKeepsItsJoinersAndLosesTheOtherInvisibleCharacters(): void
    {
        // Persian « letters », spelled with a zero width non-joiner.
        $persian = "\u{0646}\u{0627}\u{0645}\u{0647}\u{200C}\u{0647}\u{0627}.jpg";
        $this->assertSame($persian, UploadHandler::boundedOriginalName($persian));

        $family = "\u{1F468}\u{200D}\u{1F467}.png";
        $this->assertSame($family, UploadHandler::boundedOriginalName($family));

        // Direction controls, a zero width space and a byte order mark go.
        $this->assertSame(
            'facturefdp.exe',
            UploadHandler::boundedOriginalName("\u{FEFF}facture\u{202E}fdp\u{2066}\u{200B}.exe")
        );
        $this->assertSame('file', UploadHandler::boundedOriginalName("\u{200C}\u{200D}"));
        // The cut must not leave the joiners alone either.
        $this->assertSame('file', UploadHandler::boundedOriginalName(str_repeat("\u{200C}", 255) . 'a'));
    }

    public function testUploadErrorThrowsException(): void
    {
        $this->expectException(UploadException::class);
        $this->handler->handle(
            ['tmp_name' => '', 'name' => 'file.jpg', 'size' => 0, 'error' => UPLOAD_ERR_NO_FILE],
            'test',
            ['image/jpeg'],
            10 * 1024 * 1024,
            'public'
        );
    }

    /**
     * A decompression bomb — a PNG announcing 40 000 × 40 000 pixels — is
     * refused as an upload error in the guard's own French words, before
     * GD allocates for it: no row, and nothing kept on disk.
     */
    public function testAnImageOverThePixelCeilingIsRefusedAsAnUploadException(): void
    {
        $tmpFile = $this->tmpRoot . '/bomb.png';
        file_put_contents(
            $tmpFile,
            "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 40000, 40000) . "\x08\x02\x00\x00\x00"
                . str_repeat("\x00", 64)
        );

        try {
            $this->handler->handle(
                ['tmp_name' => $tmpFile, 'name' => 'bombe.png', 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
                'test',
                ['image/png'],
                10 * 1024 * 1024,
                'public'
            );
            $this->fail('A decompression bomb must be refused.');
        } catch (UploadException $e) {
            $this->assertSame(
                'Image trop grande (40000×40000 pixels) : la limite est de 50 mégapixels.',
                $e->getMessage()
            );
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
        $this->assertSame([], glob($this->tmpDir . '/test/*') ?: []);
    }

    private function createTempImage(): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'img');
        $img = imagecreatetruecolor(10, 10);
        imagejpeg($img, $tmpFile);
        imagedestroy($img);
        return $tmpFile;
    }

    /**
     * Builds a JPEG of the given pixel dimensions with a hand-packed EXIF
     * APP1 segment declaring the given Orientation tag — GD itself has no
     * API to write EXIF, so this constructs the minimal TIFF/IFD structure
     * (little-endian "II" byte order, one Orientation SHORT entry) and
     * splices it right after the SOI marker, same placement real cameras use.
     */
    private function createJpegWithOrientation(int $width, int $height, int $orientation): string
    {
        $img = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($img, null, 90);
        $jpegData = (string) ob_get_clean();
        imagedestroy($img);

        $tiffHeader = 'II' . pack('v', 0x002A) . pack('V', 8);
        $entry = pack('v', 0x0112) . pack('v', 3) . pack('V', 1) . pack('v', $orientation) . pack('v', 0);
        $ifd = pack('v', 1) . $entry . pack('V', 0);
        $exifPayload = "Exif\x00\x00" . $tiffHeader . $ifd;
        $app1 = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;

        return substr($jpegData, 0, 2) . $app1 . substr($jpegData, 2);
    }

    /**
     * A full disk must refuse the upload as an UploadException, not as
     * some other type: every caller in this repository catches that one
     * and nothing else, so a different exception here turns a full disk
     * into a 500 on every upload surface at once.
     */
    public function testAnUploadThatWouldNotFitIsRefusedAsAnUploadException(): void
    {
        $pdo = \Tests\DatabaseTestHelper::createTestDatabase();
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($pdo));
        $settings->register(\Core\Storage\DiskBudget::QUOTA_SETTING, '', 'text', 'Quota', 'Quota');
        // A quota already smaller than what the upload plus the safety
        // margin needs.
        $settings->set(\Core\Storage\DiskBudget::QUOTA_SETTING, '1 Mo');

        $handler = new TestUploadHandler(
            new FileRepository($this->pdo),
            $this->tmpDir,
            new \Core\Storage\DiskBudget($this->tmpDir, $settings)
        );

        $tmpFile = $this->createTempImage();

        try {
            $handler->handle(
                ['tmp_name' => $tmpFile, 'name' => 'photo.jpg', 'size' => filesize($tmpFile), 'error' => UPLOAD_ERR_OK],
                'test',
                ['image/jpeg', 'image/png'],
                10 * 1024 * 1024,
                'public'
            );
            $this->fail('Expected the upload to be refused.');
        } catch (UploadException $e) {
            $this->assertStringContainsString('espace disque', $e->getMessage());
            // The sentence is written at the wrap site; the shortfall
            // travels as the cause, for the journal (AGENTS.md
            // § Exception messages that reach a visitor).
            $this->assertInstanceOf(\Core\Storage\InsufficientDiskSpaceException::class, $e->getPrevious());
        } finally {
            @unlink($tmpFile);
        }

        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn(),
            'nothing should have been written'
        );
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) return;
        $items = scandir($dir);
        if ($items === false) return;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->recursiveDelete($path) : unlink($path);
        }
        rmdir($dir);
    }
}

/**
 * Test subclass that overrides moveFile to use copy instead of move_uploaded_file.
 */
class TestUploadHandler extends UploadHandler
{
    protected function moveFile(string $from, string $to): bool
    {
        return copy($from, $to);
    }
}
