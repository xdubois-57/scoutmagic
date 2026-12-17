<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Task;

use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Security\UserAccountRepository;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Modules\Rental\Task\EncryptDocumentsHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * Which of a booking's files the migration of issue #1733 encrypts: its
 * documents, their review copies and the compliance items — never the
 * photos of a reading or of the premises, which stay in clear.
 */
#[Group('database')]
final class EncryptDocumentsHandlerTest extends TestCase
{
    private \PDO $pdo;
    private string $storage;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        $this->storage = sys_get_temp_dir() . '/rental-encrypt-docs-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/rental', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storage . '/rental/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storage . '/rental');
        @rmdir($this->storage);
    }

    public function testTheDocumentsAreSelectedAndThePhotosLeftInClear(): void
    {
        $contract = $this->file('contract');
        $photo = $this->file('photo');
        $reading = $this->file('reading');
        $review = $this->file('review');
        $compliance = $this->file('compliance');
        $alreadyEncrypted = $this->file('encrypted', encrypted: true);
        $unrelated = $this->file('unrelated');

        $this->document($contract, 'contract', $review);
        $this->document($photo, 'photo');
        $this->document($reading, 'meter_reading');
        $this->document($alreadyEncrypted, 'invoice');
        $this->pdo->prepare('INSERT INTO rental_compliance_items (asset_id, label, file_id) VALUES (1, ?, ?)')
            ->execute(['Assurance', $compliance]);

        self::assertSame([$contract, $review, $compliance], $this->selected(0));
        self::assertSame([$review, $compliance], $this->selected($contract), 'the cursor resumes after it');
        self::assertNotContains($unrelated, $this->selected(0));
    }

    public function testABatchEncryptsTheSelectedFilesAndEndsTheRound(): void
    {
        $contract = $this->file('contract');
        $photo = $this->file('photo');
        $this->document($contract, 'contract');
        $this->document($photo, 'photo');

        $next = (new \ReflectionMethod(EncryptDocumentsHandler::class, 'encryptBatch'))
            ->invoke(new EncryptDocumentsHandler(), $this->pdo, $this->context(), 0);

        self::assertNull($next, 'fewer than a batch: the round is over');
        $files = new FileRepository($this->pdo);
        self::assertTrue($files->findById($contract)?->encrypted);
        self::assertFalse($files->findById($photo)?->encrypted);
        self::assertSame('photo', file_get_contents($this->storage . '/rental/photo'));
        self::assertNotSame('contract', file_get_contents($this->storage . '/rental/contract'));
        self::assertSame([], $this->selected(0));
    }

    /** @return list<int> */
    private function selected(int $after): array
    {
        /** @var list<int> */
        return (new \ReflectionMethod(EncryptDocumentsHandler::class, 'plainDocumentIdsAfter'))
            ->invoke(new EncryptDocumentsHandler(), $this->pdo, $after, 50);
    }

    private function file(string $name, bool $encrypted = false): int
    {
        file_put_contents($this->storage . '/rental/' . $name, $name);
        $this->pdo->prepare(
            'INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, encrypted)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute(['rental/' . $name, $name . '.pdf', 'application/pdf', strlen($name), 'chief', $encrypted ? 1 : 0]);

        return (int) $this->pdo->lastInsertId();
    }

    private function document(int $fileId, string $type, ?int $reviewFileId = null): void
    {
        $this->pdo->prepare(
            'INSERT INTO rental_documents (booking_id, file_id, document_type, review_file_id) VALUES (1, ?, ?, ?)'
        )->execute([$fileId, $type, $reviewFileId]);
    }

    private function context(): TaskContext
    {
        return new TaskContext(
            Connection::withPdo($this->pdo),
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            $this->createStub(MailService::class),
            $this->createStub(JournalService::class),
            $this->createStub(SettingService::class),
            $this->createStub(UserAccountRepository::class),
            $this->storage
        );
    }
}
