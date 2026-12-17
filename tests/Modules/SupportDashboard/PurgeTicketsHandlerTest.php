<?php

declare(strict_types=1);

namespace Tests\Modules\SupportDashboard;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\DkimManager;
use Core\Mail\MailService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\SupportDashboard\Repository\SupportInstallationRepository;
use Modules\SupportDashboard\Repository\SupportTicketAnalysisRepository;
use Modules\SupportDashboard\Repository\SupportTicketRepository;
use Modules\SupportDashboard\Service\StatisticsIntakeService;
use Modules\SupportDashboard\Task\PurgeTicketsHandler;
use Modules\SupportDashboard\TicketCategory;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Support\UnremovableFiles;

/**
 * Ticket retention (roadmap IT-28).
 *
 * Two clocks, and the properties that matter are about the difference
 * between them: the archive is somebody else's server logs and goes
 * early, the ticket is the corpus and stays. The one case worth pinning
 * hardest is the ticket nobody ever closed — without its own ceiling it
 * would keep its archive for ever, and « on l'a gardée parce que personne
 * n'a cliqué » is not a retention policy.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class PurgeTicketsHandlerTest extends TestCase
{
    private \PDO $pdo;
    private SupportTicketRepository $tickets;
    private EncryptedFileStorageService $storage;
    private FileRepository $files;
    private TaskContext $context;
    private string $storagePath;
    private int $installationId;

    protected function setUp(): void
    {
        SupportDashboardTestHelper::ensureAutoloadable();
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        SupportDashboardTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->tickets = new SupportTicketRepository($this->pdo, $encryption);
        $this->files = new FileRepository($this->pdo);

        $this->storagePath = sys_get_temp_dir() . '/purge_tickets_' . uniqid();
        mkdir($this->storagePath . '/keys', 0o777, true);
        $this->storage = new EncryptedFileStorageService($this->files, $encryption, $this->storagePath);

        $settings = new SettingService(new SettingRepository($this->pdo));
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);

        $this->context = new TaskContext(
            $connection,
            $encryption,
            new MailService('local', 'unite@exemple.be', 'Unité', 'EX', new DkimManager($this->storagePath . '/keys'), 's1'),
            new JournalService(new JournalRepository($this->pdo)),
            $settings,
            new UserAccountRepository($this->pdo, $encryption),
            $this->storagePath
        );

        $payload = [
            'statistics_schema_version' => 1,
            'installation_id' => 'unite-de-test',
            'instance_url' => 'https://unite-de-test.example.be',
            'scoutmagic' => ['version' => '1.0.33', 'is_dev_build' => false],
        ];
        $this->installationId = (new SupportInstallationRepository($this->pdo))->register(
            'unite-de-test',
            password_hash('secret', PASSWORD_DEFAULT),
            (string) json_encode($payload),
            StatisticsIntakeService::denormalize($payload)
        );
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

    public function testAnArchiveGoesNinetyDaysAfterTheTicketIsClosed(): void
    {
        $recent = $this->ticketWithArchive('-100 days', closedRelative: '-80 days');
        $old = $this->ticketWithArchive('-200 days', closedRelative: '-100 days');

        (new PurgeTicketsHandler())->handle([], $this->context);

        $this->assertNotNull($this->tickets->find($recent)['archive_file_id']);
        $this->assertNull($this->tickets->find($old)['archive_file_id']);
    }

    /**
     * The bound that matters. A ticket nobody ever closed is the normal
     * fate of one nobody could reproduce; without this it would keep its
     * archive indefinitely.
     */
    public function testAnArchiveGoesAtTheOneYearCeilingEvenWhenTheTicketWasNeverClosed(): void
    {
        $young = $this->ticketWithArchive('-300 days');
        $old = $this->ticketWithArchive('-400 days');

        (new PurgeTicketsHandler())->handle([], $this->context);

        $this->assertNotNull($this->tickets->find($young)['archive_file_id']);
        $this->assertNull($this->tickets->find($old)['archive_file_id']);
        $this->assertSame(SupportTicketRepository::STATUS_OPEN, $this->tickets->find($old)['status']);
    }

    /**
     * The ticket is the corpus — losing it with the archive would lose
     * the whole point of keeping tickets at all.
     */
    public function testTheTicketAndItsResolutionNoteSurviveTheArchiveDeletion(): void
    {
        // Closed once, with the note — close() only ever moves an OPEN
        // ticket, so closing twice would silently keep the first note.
        $id = $this->ticketWithArchive('-200 days');
        $this->assertTrue(
            $this->tickets->close($id, 'Un cron absent chez eux.', new \DateTimeImmutable('-100 days'))
        );

        (new PurgeTicketsHandler())->handle([], $this->context);

        $ticket = $this->tickets->find($id);
        $this->assertNotNull($ticket);
        $this->assertNull($ticket['archive_file_id']);
        $this->assertNull($ticket['archive_received_at']);
        $this->assertSame('Un cron absent chez eux.', $ticket['resolution_note']);
        $this->assertSame(TicketCategory::of('installation'), $ticket['category']);
    }

    /**
     * Deleting the reference alone would leave an encrypted archive on
     * the receiver's disk that nothing points at and nobody remembers.
     */
    public function testTheFileItselfIsDeletedAndNotJustTheReference(): void
    {
        $id = $this->ticketWithArchive('-400 days');
        $fileId = (int) $this->tickets->find($id)['archive_file_id'];
        $record = $this->files->findById($fileId);
        $this->assertNotNull($record);
        $path = $this->storagePath . '/' . $record->relativePath;
        $this->assertFileExists($path);

        (new PurgeTicketsHandler())->handle([], $this->context);

        $this->assertNull($this->files->findById($fileId));
        $this->assertFileDoesNotExist($path);
    }

    /**
     * The same task context over a storage whose files cannot be removed
     * (issue #1705).
     */
    private function contextOverAStorageThatCannotRemove(): TaskContext
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);

        return new TaskContext(
            $connection,
            $encryption,
            new MailService(
                'local', 'unite@exemple.be', 'Unité', 'EX', new DkimManager($this->storagePath . '/keys'), 's1'
            ),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption),
            UnremovableFiles::root()
        );
    }

    /**
     * An archive the disk will not release keeps its reference and its
     * record, so the next pass finds it again; the run still goes on to the
     * tickets, and says what it could not do.
     */
    public function testAnArchiveThatCannotBeRemovedKeepsItsReferenceForTheNextPass(): void
    {
        $id = $this->ticketWithArchive('-400 days');
        $fileId = (int) $this->tickets->find($id)['archive_file_id'];
        $expiredTicket = $this->ticket('-800 days');

        (new PurgeTicketsHandler())->handle([], $this->contextOverAStorageThatCannotRemove());

        $this->assertSame($fileId, (int) $this->tickets->find($id)['archive_file_id']);
        $this->assertNotNull($this->files->findById($fileId));
        $this->assertNull($this->tickets->find($expiredTicket), 'one stuck file must not hold the rest back');
        $line = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'support_archive_purge_kept'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('warning', $line['level']);
        $this->assertSame(['count' => 1], json_decode((string) $line['context'], true));

        // The disk lets go: the next pass removes it.
        (new PurgeTicketsHandler())->handle([], $this->context);
        $this->assertNull($this->tickets->find($id)['archive_file_id']);
        $this->assertNull($this->files->findById($fileId));
    }

    public function testAnOrphanArchiveThatCannotBeRemovedIsKeptAndSaidNotReportedAsRemoved(): void
    {
        $orphan = $this->storage->store(
            'PK' . str_repeat('y', 64), 'application/zip', 'support.zip', 'support-tickets', 'superadmin'
        );
        $this->ageFile($orphan, '-3 days');

        (new PurgeTicketsHandler())->handle([], $this->contextOverAStorageThatCannotRemove());

        $this->assertNotNull($this->files->findById($orphan));
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'support_orphan_archives_removed'"
        )->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'support_archive_purge_kept'"
        )->fetchColumn());
    }

    public function testTheTicketItselfGoesAtTwoYears(): void
    {
        $keep = $this->ticket('-700 days');
        $drop = $this->ticket('-800 days');

        (new PurgeTicketsHandler())->handle([], $this->context);

        $this->assertNotNull($this->tickets->find($keep));
        $this->assertNull($this->tickets->find($drop));
    }

    /**
     * A stored analysis is a summary OF descriptions: keeping it past
     * their retention would be holding a digest of texts that no longer
     * exist anywhere.
     */
    public function testAnAnalysisNeverOutlivesTheTicketsItSummarises(): void
    {
        $analyses = new SupportTicketAnalysisRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $analyses->store('Trois unités sur un hébergeur sans cron.', 3, new \DateTimeImmutable('-800 days'));

        (new PurgeTicketsHandler())->handle([], $this->context);

        $this->assertNull($analyses->latest());
    }

    /**
     * #1467: an archive nothing points at — what deleting an installation
     * used to leave on the disk — is found and deleted, bytes and row, and
     * the quota stops counting a disk it does not see.
     */
    public function testAnArchiveNoTicketPointsAtIsDeletedFromTheDiskAndTheTable(): void
    {
        $kept = $this->ticketWithArchive('-10 days');
        // As old as the orphan: only « a ticket points at it » spares it, not
        // the grace period.
        $this->ageFile((int) $this->tickets->find($kept)['archive_file_id'], '-3 days');
        $orphan = $this->storage->store('PK' . str_repeat('y', 64), 'application/zip', 'support.zip', 'support-tickets', 'superadmin');
        $this->ageFile($orphan, '-3 days');
        $record = $this->files->findById($orphan);
        $this->assertNotNull($record);
        $path = $this->storagePath . '/' . $record->relativePath;
        $this->assertFileExists($path);

        (new PurgeTicketsHandler())->handle([], $this->context);

        $this->assertFileDoesNotExist($path);
        $this->assertNull($this->files->findById($orphan));
        $this->assertNotNull($this->tickets->find($kept)['archive_file_id'], 'an attached archive is not an orphan');
        $this->assertNotNull($this->files->findById((int) $this->tickets->find($kept)['archive_file_id']));

        $line = $this->pdo->query("SELECT level, context FROM event_log WHERE event_type = 'support_orphan_archives_removed'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('warning', $line['level']);
        $this->assertSame(['count' => 1], json_decode((string) $line['context'], true));
    }

    public function testAnArchiveStoredAMomentAgoIsNotTakenForAnOrphan(): void
    {
        $fresh = $this->storage->store('PK' . str_repeat('z', 64), 'application/zip', 'support.zip', 'support-tickets', 'superadmin');

        (new PurgeTicketsHandler())->handle([], $this->context);

        $this->assertNotNull($this->files->findById($fresh), 'not yet attached is not the same as nothing points at it');
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'support_orphan_archives_removed'")->fetchColumn());
    }

    public function testAFileOutsideTheArchiveDirectoryIsNeverSwept(): void
    {
        $other = $this->storage->store('abc', 'text/plain', 'a.txt', 'somewhere-else', 'superadmin');
        $this->ageFile($other, '-30 days');

        (new PurgeTicketsHandler())->handle([], $this->context);

        $this->assertNotNull($this->files->findById($other));
        @unlink($this->storagePath . '/' . $this->files->findById($other)?->relativePath);
    }

    public function testItAlwaysReschedulesItself(): void
    {
        (new PurgeTicketsHandler())->handle([], $this->context);

        $next = (new SchedulerService(new SchedulerRepository($this->pdo)))
            ->find('support_dashboard', PurgeTicketsHandler::TASK_KEY, PurgeTicketsHandler::REFERENCE);

        $this->assertNotNull($next, 'a purge that stops rescheduling stops running forever');
    }

    private function ageFile(int $fileId, string $relative): void
    {
        $this->pdo->prepare('UPDATE files SET created_at = ? WHERE id = ?')->execute([
            (new \DateTimeImmutable($relative))->format('Y-m-d H:i:s'),
            $fileId,
        ]);
    }

    private function ticket(string $createdRelative): int
    {
        $reference = $this->tickets->create(
            $this->installationId,
            TicketCategory::of('installation'),
            "L'installation s'arrête à l'étape 3.",
            'chef@unite.be',
            '1.0.33',
            '8.4.0'
        );

        $id = (int) $this->tickets->findByReference($reference)['id'];
        $this->pdo->prepare('UPDATE support_tickets SET created_at = ? WHERE id = ?')->execute([
            (new \DateTimeImmutable($createdRelative))->format('Y-m-d H:i:s'),
            $id,
        ]);

        return $id;
    }

    private function ticketWithArchive(string $createdRelative, ?string $closedRelative = null): int
    {
        $id = $this->ticket($createdRelative);

        $this->tickets->attachArchive($id, $this->storage->store(
            'PK' . str_repeat('x', 64),
            'application/zip',
            'support.zip',
            'support-tickets',
            'superadmin'
        ));

        if ($closedRelative !== null) {
            $this->tickets->close($id, null, new \DateTimeImmutable($closedRelative));
        }

        return $id;
    }
}
