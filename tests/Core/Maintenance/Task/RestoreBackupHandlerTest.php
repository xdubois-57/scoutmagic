<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Maintenance\Portable\PortableKeys;
use Core\Maintenance\Task\RestoreBackupHandler;
use Core\Mail\MailService;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Support\PortableHints;
use Tests\Support\ZipTampering;

/**
 * @group database
 *
 * Like ResetSettingsHandlerTest/InstallUpdateHandlerTest, the safety-backup
 * step (real mysqldump) fails fast against the fake connection used here,
 * so these tests cover the outer guard: nothing about the current install
 * is touched and the requester is notified when even the safety backup
 * can't be taken. Source resolution (server backup lookup, uploaded-zip
 * integrity validation) and the rollback path only run once that backup
 * succeeds, so they are not exercised without a live MySQL server — same
 * accepted trade-off as CreateBackupHandlerTest/InstallUpdateHandlerTest.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RestoreBackupHandlerTest extends TestCase
{
    private \PDO $pdo;
    private RestoreBackupHandler $handler;
    private TaskContext $context;
    private string $storagePath;
    private int $userId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->handler = new RestoreBackupHandler();

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->userId = (int) $this->pdo->lastInsertId();

        $this->storagePath = sys_get_temp_dir() . '/restore_backup_handler_test_' . uniqid();
        mkdir($this->storagePath, 0755, true);

        $connection = Connection::withPdo($this->pdo);
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $journalService = new JournalService(new JournalRepository($this->pdo));
        $userAccountRepository = new UserAccountRepository($this->pdo, $encryption);
        $this->context = new TaskContext(
            $connection,
            $encryption,
            $this->createStub(MailService::class),
            $journalService,
            $settingService,
            $userAccountRepository,
            $this->storagePath,
            new NotificationService(
                new NotificationRepository($this->pdo, $encryption),
                new PushSubscriptionRepository($this->pdo, $encryption),
                new NotificationPreferenceRepository($this->pdo),
                $this->createStub(WebPush::class),
                $settingService,
                $journalService,
                new SchedulerService(new SchedulerRepository($this->pdo)),
                $userAccountRepository
            )
        );
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->storagePath);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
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

    /** A backup as every completing path leaves one: its dump and a sound archive on disk. */
    private function aRestorableBackup(): int
    {
        @mkdir($this->storagePath . '/maintenance', 0755, true);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->storagePath . '/maintenance/b.zip', \ZipArchive::CREATE) === true);
        $zip->addFromString('public/a.txt', 'a');
        $zip->close();
        file_put_contents($this->storagePath . '/maintenance/b.sql', '-- dump');

        $files = new \Core\File\FileRepository($this->pdo);
        $archive = $files->create('maintenance/b.zip', 'b.zip', 'application/zip', 2, 'superadmin', null, null);
        $dump = $files->create('maintenance/b.sql', 'b.sql', 'application/sql', 7, 'superadmin', null, null);
        $backups = new \Core\Maintenance\BackupRepository($this->pdo);
        $backupId = $backups->create('full_no_gallery', $this->userId);
        $backups->markCompleted($backupId, $archive, $dump);

        return $backupId;
    }

    /**
     * A send under way is stopped before the safety copy (#847, part 3),
     * and its half-sent copy at the destination is discarded on a best
     * effort. A destination that refuses the discard — here a local folder
     * whose partial is a link out of it, which the backend will not follow —
     * does not stop the interruption: the local archive still goes, the
     * queue row loses its payload, and the journal says the partial stayed.
     */
    public function testADestinationThatRefusesTheDiscardDoesNotStopTheInterruption(): void
    {
        $destination = $this->storagePath . '/hors-site';
        $elsewhere = $this->storagePath . '/ailleurs/copie-a-ne-pas-toucher.zip';
        mkdir($destination, 0755, true);
        mkdir(dirname($elsewhere), 0755, true);
        file_put_contents($elsewhere, 'hors de la destination');
        symlink($elsewhere, $destination . '/copie.zip.scoutmagic-part');
        $locationId = (new \Core\Storage\Location\StorageLocationRepository($this->pdo, $this->context->encryption))
            ->create(
                \Core\Storage\Location\StorageLocationType::Local,
                'Dossier hors site',
                new \Core\Storage\Location\Config\LocalLocationConfig($destination),
                null
            );

        $archive = $this->storagePath . '/maintenance/hors_site_en_cours.zip';
        mkdir(dirname($archive), 0755, true);
        file_put_contents($archive, 'archive portable');
        $this->pdo->prepare(
            "INSERT INTO scheduled_actions (module_id, task_key, reference, payload, run_at, status)
             VALUES ('core', 'send_remote_backup', 'auto', ?, CURRENT_TIMESTAMP, 'pending')"
        )->execute([
            json_encode(['archive_path' => $archive, 'remote_name' => 'copie.zip', 'location_id' => $locationId]),
        ]);

        $this->handler->handle(['source' => 'server', 'backup_id' => $this->aRestorableBackup()], $this->context);

        $this->assertFileDoesNotExist($archive);
        $this->assertSame('hors de la destination', file_get_contents($elsewhere));
        $this->assertNull(
            $this->pdo->query("SELECT payload FROM scheduled_actions WHERE task_key = 'send_remote_backup'")
                ->fetchColumn()
        );
        $rows = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'remote_backup_interrupted'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('info', $rows[0]['level']);
        $this->assertSame('Envoi hors site interrompu par une restauration', $rows[0]['description']);
        $this->assertSame(
            ['local_copy_removed' => true, 'partial_discarded' => false],
            json_decode((string) $rows[0]['context'], true)
        );
    }

    public function testHandleNotifiesRequesterWhenTheSafetyBackupFails(): void
    {
        $this->handler->handle([
            'source' => 'server',
            'backup_id' => $this->aRestorableBackup(),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId);
        $this->assertCount(1, $notifications);
        $this->assertSame('Échec de la restauration', $notifications[0]->title);
        // Back to where the restore is started from since IT-06 (issue #619).
        $this->assertSame('/config/maintenance/sauvegardes-recentes', $notifications[0]->url);
    }

    public function testHandleJournalsFailureOfTheSafetyBackup(): void
    {
        $this->handler->handle(['source' => 'server', 'backup_id' => $this->aRestorableBackup()], $this->context);

        $rows = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'backup_restore_failed'")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
    }

    /**
     * **A portable archive is refused before the safety backup is taken.**
     *
     * The distinction this test makes is the whole point, and it is
     * visible precisely because the safety backup fails fast against the
     * fake connection used here: if the guard ran late — as the first
     * version did, from inside `resolveSource()` — the handler would have
     * gone through `ensureRoomForDumpAndArchive()`, `createDatabaseDump()`
     * and `createFileBackup(true)` first, and would journal
     * `backup_restore_failed` like every other test in this class. It
     * journals `backup_restore_refused` instead, and nothing else, which
     * can only happen if it returned before touching anything.
     *
     * On a real installation the difference is minutes of dumping and
     * zipping, followed by a rollback that restores the database and the
     * files all over again — for an operation that could never finish.
     */
    public function testAPortableBackupIsRefusedBeforeTheSafetyBackupIsEvenAttempted(): void
    {
        $backupId = (new \Core\Maintenance\BackupRepository($this->pdo))
            ->create(\Core\Maintenance\Backup::PORTABLE_TYPE, $this->userId);
        $this->pdo->prepare("UPDATE backups SET status = 'completed' WHERE id = ?")->execute([$backupId]);

        $this->handler->handle([
            'source' => 'server',
            'backup_id' => $backupId,
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $refused = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'backup_restore_refused'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $refused, 'the refusal has to be recorded');

        $failed = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'backup_restore_failed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(
            0,
            $failed,
            'the safety backup was attempted — so the refusal came too late to save anything'
        );
    }

    /** And the operator is told what a portable archive is actually for. */
    public function testTheRefusalTellsTheRequesterWhatToDoInstead(): void
    {
        $backupId = (new \Core\Maintenance\BackupRepository($this->pdo))
            ->create(\Core\Maintenance\Backup::PORTABLE_TYPE, $this->userId);
        $this->pdo->prepare("UPDATE backups SET status = 'completed' WHERE id = ?")->execute([$backupId]);

        $this->handler->handle([
            'source' => 'server',
            'backup_id' => $backupId,
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId);

        $this->assertCount(1, $notifications);
        $this->assertSame('Restauration impossible', $notifications[0]->title);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function refusedBeforeTheSafetyBackup(): iterable
    {
        // type, archive file on disk => journaled reason
        yield 'an export' => ['database', true, 'export_only'];
        yield 'an archive gone since the request' => ['full_no_gallery', false, 'files_missing'];
    }

    /**
     * #847: an export, and a backup whose archive left the disk between the
     * request and this run, are refused where a portable one is — before
     * the safety backup, which is minutes of work and a rollback for an
     * operation that could never finish.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedBeforeTheSafetyBackup')]
    public function testABackupThatCannotFinishIsRefusedBeforeTheSafetyBackup(
        string $type,
        bool $archiveOnDisk,
        string $reason
    ): void {
        mkdir($this->storagePath . '/maintenance', 0755, true);
        if ($archiveOnDisk) {
            file_put_contents($this->storagePath . '/maintenance/a.zip', 'PK');
        }
        $files = new \Core\File\FileRepository($this->pdo);
        $archive = $files->create('maintenance/a.zip', 'a.zip', 'application/zip', 2, 'superadmin', null, null);
        $backups = new \Core\Maintenance\BackupRepository($this->pdo);
        $backupId = $backups->create($type, $this->userId);
        $backups->markCompleted($backupId, $archive, null);

        $this->handler->handle([
            'source' => 'server',
            'backup_id' => $backupId,
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $refused = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'backup_restore_refused'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $refused);
        $this->assertSame($reason, json_decode((string) $refused[0], true)['reason']);
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'backup_restore_failed'")->fetchColumn(),
            'the safety backup was attempted'
        );
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM backups')->fetchColumn(), 'no safety copy row');

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId);
        $this->assertSame('Restauration impossible', $notifications[0]->title ?? null);
    }

    /** An ordinary backup is not caught by that guard. */
    public function testAnOrdinaryBackupStillReachesTheSafetyBackupStep(): void
    {
        $this->handler->handle(['source' => 'server', 'backup_id' => $this->aRestorableBackup()], $this->context);

        // It fails there, against this fake connection — which is the
        // proof that it got that far.
        $rows = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'backup_restore_failed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
    }

    public function testHandleCleansUpTheUploadedTempFileEvenOnFailure(): void
    {
        $tempPath = $this->storagePath . '/uploaded.zip';
        file_put_contents($tempPath, 'fake-zip-bytes');

        $this->handler->handle(['source' => 'upload', 'uploaded_temp_path' => $tempPath], $this->context);

        $this->assertFileDoesNotExist($tempPath);
    }

    // ── The dump extracted from an uploaded archive (issue #1581) ──────

    /**
     * An archive whose database member is `$sql`, encrypted with
     * `$password` when one is given.
     */
    private function uploadedArchive(string $sql, ?string $password = null): string
    {
        $path = $this->storagePath . '/archive_' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('database.sql', $sql);
        if ($password !== null) {
            $this->assertTrue($zip->setEncryptionName('database.sql', \ZipArchive::EM_AES_256, $password));
        }
        $zip->close();

        return $path;
    }

    private function extractDatabaseDump(string $archive, ?string $password = null): string
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($archive) === true);
        if ($password !== null) {
            $zip->setPassword($password);
        }

        return (new \ReflectionMethod(RestoreBackupHandler::class, 'extractDatabaseDump'))
            ->invoke(null, $zip, $this->storagePath);
    }

    /**
     * Where the clear text of an ENCRYPTED archive's database goes: under
     * `storage/temp`, in a file only this account reads — not in the
     * system's temporary directory, with the default mode, for everybody
     * on a shared host to read.
     */
    public function testTheExtractedDumpIsAPrivateFileUnderStorageTemp(): void
    {
        $archive = $this->uploadedArchive("INSERT INTO t VALUES ('secret');", 'mot de passe');
        // What is there already — another test, another installation — is not ours.
        $inSystemTemp = glob(sys_get_temp_dir() . '/scoutmagic_restore_upload_*') ?: [];

        $dump = $this->extractDatabaseDump($archive, 'mot de passe');

        $this->assertStringStartsWith($this->storagePath . '/temp/restore_dump_', $dump);
        $this->assertSame(0600, fileperms($dump) & 0777);
        $this->assertSame("INSERT INTO t VALUES ('secret');", file_get_contents($dump));
        $this->assertSame($inSystemTemp, glob(sys_get_temp_dir() . '/scoutmagic_restore_upload_*') ?: []);
    }

    public function testAnArchiveWithoutPasswordIsExtractedTheSameWay(): void
    {
        $dump = $this->extractDatabaseDump($this->uploadedArchive('SELECT 1;'));

        $this->assertSame('SELECT 1;', file_get_contents($dump));
        $this->assertSame(0600, fileperms($dump) & 0777);
    }

    /** The wrong password leaves no file: the caller only learns the path of a completed dump. */
    public function testAnUnreadableMemberLeavesNoFileBehind(): void
    {
        $archive = $this->uploadedArchive('SELECT 1;', 'le bon');

        try {
            $this->extractDatabaseDump($archive, 'un autre');
            $this->fail('A wrong password must not extract anything.');
        } catch (\Core\Maintenance\BackupException $e) {
            $this->assertSame('La base de données de cette sauvegarde est illisible.', $e->getMessage());
        }

        $this->assertSame([], glob($this->storagePath . '/temp/*') ?: []);
    }

    /** The right password, but not the bytes that were sealed with it: nothing is restored from them (issue #1924). */
    public function testAnAlteredEncryptedDumpIsRefusedAndLeavesNoFile(): void
    {
        $archive = $this->uploadedArchive(str_repeat("INSERT INTO t VALUES (1);\n", 2000), 'mot de passe');
        ZipTampering::flipLastByteOfFirstMember($archive);

        try {
            $this->extractDatabaseDump($archive, 'mot de passe');
            $this->fail('An altered dump must not be restored.');
        } catch (\Core\Maintenance\BackupException $e) {
            $this->assertSame(
                'La base de données de cette sauvegarde n\'a pas pu être extraite en entier.',
                $e->getMessage()
            );
        }

        $this->assertSame([], glob($this->storagePath . '/temp/*') ?: []);
    }

    public function testAClearDumpWhoseChecksumIsWrongIsRefused(): void
    {
        $archive = $this->uploadedArchive(str_repeat("INSERT INTO t VALUES (1);\n", 2000));
        $zip = new \ZipArchive();
        $zip->open($archive);
        $zip->setCompressionName('database.sql', \ZipArchive::CM_STORE);
        $zip->close();
        ZipTampering::flipLastByteOfFirstMember($archive);

        try {
            $this->extractDatabaseDump($archive);
            $this->fail('An altered dump must not be restored.');
        } catch (\Core\Maintenance\BackupException $e) {
            $this->assertSame(
                'La base de données de cette sauvegarde n\'a pas pu être extraite en entier.',
                $e->getMessage()
            );
        }

        $this->assertSame([], glob($this->storagePath . '/temp/*') ?: []);
    }

    /**
     * The member is read in a stream: a dump of tens of megabytes is
     * extracted with the memory of a buffer, not of the dump.
     */
    public function testALargeDumpIsExtractedWithoutBeingHeldInMemory(): void
    {
        $line = "INSERT INTO t VALUES (1, '" . str_repeat('x', 900) . "');\n";
        $path = $this->storagePath . '/large.zip';
        $source = $this->storagePath . '/large_source.sql';
        $handle = fopen($source, 'wb');
        for ($i = 0; $i < 40000; $i++) {
            fwrite($handle, $line);
        }
        fclose($handle);
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFile($source, 'database.sql');
        $zip->close();
        $this->assertGreaterThan(30 * 1048576, filesize($source));

        gc_collect_cycles();
        // The peak is the process's: an earlier test's must not count here.
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $dump = $this->extractDatabaseDump($path);
        $held = memory_get_peak_usage() - $before;

        $this->assertSame(filesize($source), filesize($dump));
        $this->assertLessThan(12 * 1048576, $held, 'the dump was not read whole into memory');
    }

    /** What an earlier restore killed half way left: swept when the next one starts, past an hour. */
    public function testALeftoverDumpOfAnInterruptedRestoreIsSweptAtTheNextOne(): void
    {
        mkdir($this->storagePath . '/temp', 0700, true);
        $old = $this->storagePath . '/temp/restore_dump_old';
        $recent = $this->storagePath . '/temp/restore_dump_recent';
        $other = $this->storagePath . '/temp/something_else';
        // The uploaded archive of a restore still waiting in the queue is
        // named like this (MaintenanceController::restoreTempPath()): however
        // old, it is the restore's SOURCE, not a leftover.
        $queuedUpload = $this->storagePath . '/temp/restore_upload_queued.zip';
        foreach ([$old, $recent, $other, $queuedUpload] as $file) {
            file_put_contents($file, "INSERT INTO t VALUES ('en clair');");
        }
        touch($old, time() - 7200);
        touch($other, time() - 7200);
        touch($queuedUpload, time() - 7200);

        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $this->uploadedArchive('-- dump'),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($recent, 'a restore may still be reading it');
        $this->assertFileExists($other, 'only what this handler wrote is swept');
        $this->assertFileExists($queuedUpload, 'the uploaded archive of a queued restore is never swept');
    }

    /**
     * **A portable archive with the wrong passphrase is refused before the
     * safety backup**, which is the expensive half.
     *
     * The distinction this asserts is not cosmetic. Refusing late would
     * mean taking a full dump and a gallery-inclusive archive — minutes of
     * work on a real installation — for an operation that could never
     * finish, and the ordinary failure path would then answer the
     * exception with a real rollback, replacing and un-replacing the site.
     * Refused early, the journal carries `portable_restore_refused` and
     * nothing else; refused late it would carry `backup_restore_failed`
     * like every other failure in this class, which is exactly how the two
     * placements are told apart here.
     */
    public function testAPortableUploadWithTheWrongPassphraseIsRefusedBeforeAnythingIsWritten(): void
    {
        $tempPath = $this->portableLookingArchive();

        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $tempPath,
            'encrypted_password' => $this->encryptedPassphrase('une phrase qui n\'ouvre rien'),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $refusals = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'portable_restore_refused'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $refusals, 'the portable archive was not routed to the portable path at all');

        $failures = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'backup_restore_failed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame([], $failures, 'the safety backup was attempted for an archive that was going to be refused');
    }

    /** And the archive does not survive the refusal on disk. */
    public function testARefusedPortableUploadIsDeletedFromDiskToo(): void
    {
        $tempPath = $this->portableLookingArchive();

        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $tempPath,
            'encrypted_password' => $this->encryptedPassphrase('une phrase qui n\'ouvre rien'),
        ], $this->context);

        $this->assertFileDoesNotExist($tempPath);
    }

    /**
     * A zip carrying a genuine portable header and nothing else.
     *
     * The header is written by `PortableKeys` itself rather than typed out
     * here: what this test needs is a file the router really does
     * recognise, and a hand-written comment would be a second opinion
     * about the format that could agree with nothing.
     */
    private function portableLookingArchive(): string
    {
        $path = $this->storagePath . '/portable.zip';

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('database.sql', '-- pas vraiment un dump');
        $this->assertTrue($zip->setArchiveComment(
            PortableKeys::comment(PortableKeys::newDerivation(), PortableHints::sample())
        ));
        $zip->close();

        return $path;
    }

    private function encryptedPassphrase(string $passphrase): string
    {
        return base64_encode($this->context->encryption->encrypt($passphrase, 'backup_password'));
    }
}
