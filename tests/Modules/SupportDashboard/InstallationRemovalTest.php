<?php

declare(strict_types=1);

namespace Tests\Modules\SupportDashboard;

use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Security\EncryptionService;
use Modules\SupportDashboard\Repository\SupportInstallationRepository;
use Modules\SupportDashboard\Repository\SupportTicketRepository;
use Modules\SupportDashboard\Service\InstallationRemoval;
use Modules\SupportDashboard\Service\StatisticsIntakeService;
use Modules\SupportDashboard\TicketCategory;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Support\StubbornEncryptedFileStorage;

/**
 * A superadmin deleting one installation by hand (#1467): the tickets leave
 * with the row, so their archives — encrypted files the cascade never
 * reaches — must go first, or nothing would ever point at them again.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class InstallationRemovalTest extends TestCase
{
    private \PDO $pdo;
    private SupportInstallationRepository $installations;
    private SupportTicketRepository $tickets;
    private EncryptedFileStorageService $storage;
    private FileRepository $files;
    private InstallationRemoval $removal;
    private string $storagePath;

    protected function setUp(): void
    {
        SupportDashboardTestHelper::ensureAutoloadable();
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        SupportDashboardTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->installations = new SupportInstallationRepository($this->pdo);
        $this->tickets = new SupportTicketRepository($this->pdo, $encryption);
        $this->files = new FileRepository($this->pdo);

        $this->storagePath = sys_get_temp_dir() . '/installation_removal_' . uniqid();
        mkdir($this->storagePath . '/keys', 0o777, true);
        $this->storage = new EncryptedFileStorageService($this->files, $encryption, $this->storagePath);

        $this->removal = new InstallationRemoval($this->installations, $this->tickets, $this->storage);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/support-tickets/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach ([$this->storagePath . '/support-tickets', $this->storagePath . '/keys', $this->storagePath] as $dir) {
            @rmdir($dir);
        }
    }

    public function testTheArchivesOfTheTicketsAreDeletedFromTheDiskAndTheTableBeforeTheRow(): void
    {
        $id = $this->installation('aaaa');
        $withArchive = $this->ticket($id, archive: true);
        $this->ticket($id);
        $this->assertGreaterThan(0, $this->tickets->archiveBytes());
        $record = $this->files->findById((int) $this->tickets->find($withArchive)['archive_file_id']);
        $this->assertNotNull($record);
        $path = $this->storagePath . '/' . $record->relativePath;
        $this->assertFileExists($path);

        $result = $this->removal->remove($id);

        $this->assertSame(['deleted' => true, 'tickets' => 2, 'archives' => 1], $result);
        $this->assertFileDoesNotExist($path);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn(), 'no archive row survives');
        $this->assertNull($this->installations->findById($id));
        // (The tickets themselves leave through the schema's ON DELETE CASCADE,
        // which the SQLite the suite runs on does not enforce: what is
        // checked here is what the cascade can never do — the archives.)
        $this->assertNull($this->tickets->find($withArchive)['archive_file_id']);
        $this->assertSame(0, $this->tickets->archiveBytes(), 'the quota reads the space really occupied');
    }

    /**
     * The disk keeps an archive (issue #1705): the removal stops before the
     * reference and the installation row, so nothing is lost and a second
     * attempt finds everything where it was.
     */
    public function testAnArchiveTheDiskKeepsStopsTheRemovalAndKeepsEverything(): void
    {
        $id = $this->installation('aaaa');
        $withArchive = $this->ticket($id, archive: true);
        $stubborn = new StubbornEncryptedFileStorage(
            $this->files,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            $this->storagePath
        );
        $removal = new InstallationRemoval($this->installations, $this->tickets, $stubborn);

        try {
            $removal->remove($id);
            $this->fail('A file the disk keeps must stop the removal.');
        } catch (\Core\File\StoredFileNotRemovedException) {
            // expected
        }

        $this->assertNotNull($this->installations->findById($id));
        $this->assertNotNull($this->tickets->find($withArchive)['archive_file_id']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
    }

    public function testAnotherInstallationsArchiveIsUntouched(): void
    {
        $gone = $this->installation('aaaa');
        $stays = $this->installation('bbbb');
        $this->ticket($gone, archive: true);
        $survivor = $this->ticket($stays, archive: true);

        $this->removal->remove($gone);

        $this->assertNotNull($this->installations->findById($stays));
        $this->assertNotNull($this->tickets->find($survivor)['archive_file_id']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
    }

    public function testDeletingTheSameRecordTwiceReportsTheSecondAttemptAsANoop(): void
    {
        $id = $this->installation('aaaa');

        $this->assertTrue($this->removal->remove($id)['deleted']);
        $this->assertSame(['deleted' => false, 'tickets' => 0, 'archives' => 0], $this->removal->remove($id));
    }

    private function installation(string $installationId): int
    {
        $payload = [
            'statistics_schema_version' => 1,
            'installation_id' => $installationId,
            'instance_url' => 'https://' . $installationId . '.example.be',
            'scoutmagic' => ['version' => '1.0.33', 'is_dev_build' => false],
        ];

        return $this->installations->register(
            $installationId,
            password_hash('secret', PASSWORD_DEFAULT),
            (string) json_encode($payload),
            StatisticsIntakeService::denormalize($payload)
        );
    }

    private function ticket(int $installationRowId, bool $archive = false): int
    {
        $reference = $this->tickets->create(
            $installationRowId,
            TicketCategory::of('installation'),
            "L'installation s'arrête à l'étape 3.",
            'chef@unite.be',
            '1.0.33',
            '8.4.0'
        );
        $id = (int) $this->tickets->findByReference($reference)['id'];

        if ($archive) {
            $this->tickets->attachArchive($id, $this->storage->store(
                'PK' . str_repeat('x', 64),
                'application/zip',
                'support.zip',
                'support-tickets',
                'superadmin'
            ));
        }

        return $id;
    }
}
