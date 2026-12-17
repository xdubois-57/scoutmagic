<?php

declare(strict_types=1);

namespace Tests\Core\File;

use Core\File\EncryptedFileStorageService;
use Core\File\FileAccessGuard;
use Core\File\FileRepository;
use Core\File\StoredFileNotRemovedException;
use Core\Security\EncryptionService;
use Core\Security\Role;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnremovableFiles;
use Tests\Support\UnsearchableAfterUnlinkFiles;
use Tests\Support\UnsearchableFiles;

#[\PHPUnit\Framework\Attributes\Group('database')]
class EncryptedFileStorageServiceTest extends TestCase
{
    private \PDO $pdo;
    private FileRepository $fileRepository;
    private EncryptedFileStorageService $service;
    private string $storagePath;

    protected function setUp(): void
    {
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

        $this->fileRepository = new FileRepository($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->storagePath = sys_get_temp_dir() . '/finance_encrypted_test_' . uniqid();
        $this->service = new EncryptedFileStorageService($this->fileRepository, $encryption, $this->storagePath);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->storagePath)) {
            $this->removeDirectory($this->storagePath);
        }
    }

    private function removeDirectory(string $dir): void
    {
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    public function testStoreAndRetrieveRoundTrip(): void
    {
        $content = "%PDF-1.4 fake pdf binary content \x00\x01\x02";

        $fileId = $this->service->store($content, 'application/pdf', 'facture.pdf', 'finance/receipts', 'intendant');

        $this->assertGreaterThan(0, $fileId);
        $this->assertSame($content, $this->service->retrieve($fileId));
    }

    public function testStoredFileMarkedEncryptedInFileRecord(): void
    {
        $fileId = $this->service->store('content', 'application/pdf', 'a.pdf', 'finance/receipts', 'intendant');

        $file = $this->fileRepository->findById($fileId);
        $this->assertTrue($file->encrypted);
    }

    public function testContentNeverStoredInPlaintextOnDisk(): void
    {
        $secret = 'this exact string must never appear on disk unencrypted';
        $fileId = $this->service->store($secret, 'application/pdf', 'a.pdf', 'finance/receipts', 'intendant');

        $file = $this->fileRepository->findById($fileId);
        $onDisk = file_get_contents($this->storagePath . '/' . $file->relativePath);

        $this->assertStringNotContainsString($secret, $onDisk);
    }

    public function testRetrieveThrowsForUnknownFileId(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->service->retrieve(9999);
    }

    public function testDeleteRemovesFileFromDiskAndRecord(): void
    {
        $fileId = $this->service->store('content', 'application/pdf', 'a.pdf', 'finance/receipts', 'intendant');
        $file = $this->fileRepository->findById($fileId);
        $diskPath = $this->storagePath . '/' . $file->relativePath;
        $this->assertFileExists($diskPath);

        $this->service->delete($fileId);

        $this->assertFileDoesNotExist($diskPath);
        $this->assertNull($this->fileRepository->findById($fileId));
    }

    public function testDeleteBlobRemovesTheBytesAndLeavesTheRecordForTheCallerToDelete(): void
    {
        $fileId = $this->service->store('content', 'application/pdf', 'a.pdf', 'finance/receipts', 'intendant');
        $file = $this->fileRepository->findById($fileId);
        $diskPath = $this->storagePath . '/' . $file->relativePath;

        $this->service->deleteBlob($file);

        $this->assertFileDoesNotExist($diskPath);
        $this->assertNotNull($this->fileRepository->findById($fileId));
    }

    public function testDeleteBlobOfABlobAlreadyGoneIsANoOp(): void
    {
        $fileId = $this->service->store('content', 'application/pdf', 'a.pdf', 'finance/receipts', 'intendant');
        $file = $this->fileRepository->findById($fileId);
        $this->service->deleteBlob($file);

        $this->service->deleteBlob($file);

        $this->addToAssertionCount(1);
    }

    /**
     * A service whose files cannot be removed (issue #1705), and the id of
     * a record naming one — what a read-only volume or a lock leaves.
     *
     * @return array{0: EncryptedFileStorageService, 1: int}
     */
    private function storageThatCannotRemove(): array
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $service = new EncryptedFileStorageService($this->fileRepository, $encryption, UnremovableFiles::root());
        $fileId = $this->fileRepository->create(
            'finance/receipts/stuck.pdf.enc',
            'stuck.pdf',
            'application/pdf',
            7,
            'intendant',
            null,
            null,
            true
        );

        return [$service, $fileId];
    }

    public function testDeleteBlobThatCannotUnlinkRaisesInsteadOfPretendingItWentThrough(): void
    {
        [$service, $fileId] = $this->storageThatCannotRemove();
        $file = $this->fileRepository->findById($fileId);

        $this->expectException(StoredFileNotRemovedException::class);

        $service->deleteBlob($file);
    }

    public function testDeleteKeepsTheRecordWhenTheBytesCannotBeRemoved(): void
    {
        [$service, $fileId] = $this->storageThatCannotRemove();

        try {
            $service->delete($fileId);
            $this->fail('A file that stays on the disk must not be reported deleted.');
        } catch (StoredFileNotRemovedException $e) {
            // The record is what lets a later pass find the file and try
            // again; without it the bytes would be unreachable for good.
            $this->assertNotNull($this->fileRepository->findById($fileId));
            $this->assertStringNotContainsString('stuck', $e->getMessage());
        }
    }

    public function testTryDeleteReportsFalseAndKeepsTheRecordInsteadOfThrowing(): void
    {
        [$service, $fileId] = $this->storageThatCannotRemove();

        $this->assertFalse($service->tryDelete($fileId));
        $this->assertNotNull($this->fileRepository->findById($fileId));
    }

    public function testTryDeleteOfARemovableFileDeletesBothAndReportsTrue(): void
    {
        $fileId = $this->service->store('content', 'application/pdf', 'a.pdf', 'finance/receipts', 'intendant');
        $file = $this->fileRepository->findById($fileId);

        $this->assertTrue($this->service->tryDelete($fileId));

        $this->assertFileDoesNotExist($this->storagePath . '/' . $file->relativePath);
        $this->assertNull($this->fileRepository->findById($fileId));
    }

    public function testTryDeleteOfAnUnknownFileIsTrueBecauseNothingRemains(): void
    {
        $this->assertTrue($this->service->tryDelete(9999));
    }

    public function testDeleteOfUnknownFileIdIsANoOp(): void
    {
        $this->service->delete(9999);
        $this->addToAssertionCount(1);
    }

    public function testExtensionMappedFromKnownMimeTypes(): void
    {
        $fileId = $this->service->store('x', 'image/jpeg', 'photo.jpg', 'finance/receipts', 'intendant');
        $file = $this->fileRepository->findById($fileId);

        $this->assertStringEndsWith('.jpg.enc', $file->relativePath);
    }

    /**
     * A directory the process may not search answers « no such file » for a
     * file that is there: the absence cannot be believed, so the record is
     * kept instead of going with bytes nobody looked at.
     */
    public function testAFileInADirectoryThatCannotBeSearchedIsNotTakenForAbsent(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $service = new EncryptedFileStorageService($this->fileRepository, $encryption, UnsearchableFiles::root());
        $fileId = $this->fileRepository->create(
            'finance/receipts/hidden.pdf.enc', 'hidden.pdf', 'application/pdf', 7, 'intendant', null, null, true
        );

        $this->assertFalse($service->tryDelete($fileId));
        $this->assertNotNull($this->fileRepository->findById($fileId));
    }

    public function testAFileThatIsReallyAbsentIsStillDeletedQuietly(): void
    {
        $fileId = $this->fileRepository->create(
            'finance/receipts/gone.pdf.enc', 'gone.pdf', 'application/pdf', 7, 'intendant', null, null, true
        );

        $this->assertTrue($this->service->tryDelete($fileId));
        $this->assertNull($this->fileRepository->findById($fileId));
    }

    /**
     * Its caller has dropped the reference: the kept record must not still
     * hand the bytes to the member it was scoped to (issue #1705).
     */
    public function testTryDeleteRaisesTheAccessFloorOfTheRecordItKeeps(): void
    {
        [$service, $fileId] = $this->storageThatCannotRemove();

        $this->assertFalse($service->tryDelete($fileId));

        $this->assertSame('superadmin', $this->fileRepository->findById($fileId)?->roleMin);
    }

    public function testDeleteAloneLeavesTheAccessFloorAsItWas(): void
    {
        [$service, $fileId] = $this->storageThatCannotRemove();

        try {
            $service->delete($fileId);
        } catch (StoredFileNotRemovedException) {
            // expected: the caller still references the file
        }

        $this->assertSame('intendant', $this->fileRepository->findById($fileId)?->roleMin);
    }

    /** The directory loses its search right as the removal fails: « gone » cannot be believed. */
    public function testAFileThatSeemsGoneBecauseTheDirectoryBecameUnsearchableIsKept(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $service = new EncryptedFileStorageService(
            $this->fileRepository, $encryption, UnsearchableAfterUnlinkFiles::root()
        );
        $fileId = $this->fileRepository->create(
            'finance/receipts/vanishing.pdf.enc', 'vanishing.pdf', 'application/pdf', 7, 'intendant', null, null, true
        );

        $this->assertFalse($service->tryDelete($fileId));
        $this->assertNotNull($this->fileRepository->findById($fileId));
    }

    /**
     * What the guard answers once a withdrawn file's bytes stayed: the member
     * it was scoped to is refused where he was let in before, whichever
     * caller dropped the reference (issue #1705).
     */
    public function testTheMemberAFileWasScopedToIsRefusedOnceItsBytesStayedAfterWithdrawal(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $service = new EncryptedFileStorageService($this->fileRepository, $encryption, UnremovableFiles::root());
        $fileId = $this->fileRepository->create(
            'attestations/documents/stuck.pdf.enc', 'stuck.pdf', 'application/pdf', 7, 'identified',
            'attestations', null, true, 42
        );
        $member = new FileAccessGuard($this->fileRepository, Role::IDENTIFIED, [42]);
        $this->assertNotNull($member->check($fileId), 'the linked member could download it before');

        $service->tryDelete($fileId);

        $this->assertNull($member->check($fileId));
        $this->assertNull((new FileAccessGuard($this->fileRepository, Role::CHIEF, []))->check($fileId));
        $this->assertNotNull($this->fileRepository->findById($fileId));
    }
}
