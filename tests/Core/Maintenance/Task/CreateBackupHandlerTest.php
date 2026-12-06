<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\File\FileRepository;
use Core\Maintenance\BackupRepository;
use Core\Maintenance\Task\CreateBackupHandler;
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

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class CreateBackupHandlerTest extends TestCase
{
    private \PDO $pdo;
    private CreateBackupHandler $handler;
    private BackupRepository $backupRepository;
    private TaskContext $context;
    private string $storagePath;
    private int $userId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->backupRepository = new BackupRepository($this->pdo);
        $this->handler = new CreateBackupHandler();

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([$encryption->encrypt('backup-requester@test.example', 'user_accounts.email'), $encryption->blindIndex('backup-requester@test.example', 'email')]);
        $this->userId = (int) $this->pdo->lastInsertId();

        $this->storagePath = sys_get_temp_dir() . '/create_backup_handler_test_' . uniqid();
        mkdir($this->storagePath, 0755, true);

        // The handler resolves the backup row from $context->connection
        // itself (it builds its own BackupRepository), so this must wrap
        // the same SQLite test database as everything else here, not a
        // real MySQL connection — the actual mysqldump/zip generation path
        // needs a live server and isn't exercised by this test class (see
        // BackupServiceTest for that, gated behind @group database + a
        // reachable TEST_DB_* server).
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

    public function testHandleNoOpsWhenBackupIdIsMissing(): void
    {
        $this->handler->handle(['scope' => 'full_config', 'encrypted_password' => 'x'], $this->context);
        $this->addToAssertionCount(1);
    }

    public function testHandleNoOpsWhenScopeIsMissing(): void
    {
        $id = $this->backupRepository->create('full_config', $this->userId);

        $this->handler->handle(['backup_id' => $id, 'encrypted_password' => 'x'], $this->context);

        $this->assertSame('pending', $this->backupRepository->findById($id)->status);
    }

    public function testHandleNoOpsWhenBackupDoesNotExist(): void
    {
        $this->handler->handle(['backup_id' => 999999, 'scope' => 'full_config', 'encrypted_password' => 'x'], $this->context);
        $this->addToAssertionCount(1);
    }

    public function testHandleNoOpsWhenBackupIsAlreadyNotPending(): void
    {
        $id = $this->backupRepository->create('full_config', $this->userId);
        $this->backupRepository->markCompleted($id, 1, null);

        $this->handler->handle(['backup_id' => $id, 'scope' => 'full_config', 'encrypted_password' => 'x'], $this->context);

        // Still completed — the handler must not have touched it again
        // (e.g. reset to in_progress).
        $backup = $this->backupRepository->findById($id);
        $this->assertSame('completed', $backup->status);
    }

    public function testHandleMarksFailedWhenPasswordCannotBeDecoded(): void
    {
        $id = $this->backupRepository->create('full_config', $this->userId);

        $this->handler->handle(['backup_id' => $id, 'scope' => 'full_config', 'encrypted_password' => 'not-valid-base64!!!'], $this->context);

        $backup = $this->backupRepository->findById($id);
        $this->assertSame('failed', $backup->status);
        $this->assertNotNull($backup->errorMessage);
        // backups.error_message is rendered as a title="" tooltip on
        // Configuration > Maintenance, so this write site goes through
        // Core\Exception\UserFacingMessage: the handler catches \Throwable,
        // and an unmarked exception's own words must not reach that page.
        $this->assertStringContainsString(
            'La sauvegarde n\'a pas pu être générée',
            (string) $backup->errorMessage
        );
        $this->assertStringNotContainsString('Mot de passe de sauvegarde illisible', (string) $backup->errorMessage);

        // The journal line a filter on « Erreur » finds: the archive does
        // not exist until somebody relaunches it (issue #1450).
        $levels = $this->pdo->query("SELECT level FROM event_log WHERE event_type = 'backup_failed'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['error'], $levels);
    }

    /**
     * Since IT-03 (issue #619) the password is not in the task: the handler
     * reads the one the site kept when the archive was requested. If it is
     * missing, the archive fails — it is never written with no password,
     * nor with one nobody kept.
     */
    public function testHandleFailsWhenNoPasswordWasKeptForTheArchive(): void
    {
        $id = $this->backupRepository->create('full_config', $this->userId);

        $this->handler->handle(['backup_id' => $id, 'scope' => 'full_config'], $this->context);

        $backup = $this->backupRepository->findById($id);
        $this->assertSame('failed', $backup->status);
        $this->assertStringContainsString('La sauvegarde n\'a pas pu être générée', (string) $backup->errorMessage);
    }

    /**
     * An archive requested in clear — the fallback for a host that cannot
     * encrypt (issue #619, IT-04) — is written with no password; the
     * portable one never is, whatever its payload says.
     */
    public function testAnArchiveRequestedInClearHasNoPasswordButThePortableAlwaysNeedsOne(): void
    {
        $password = new \ReflectionMethod(CreateBackupHandler::class, 'password');
        $payload = ['unencrypted' => true];

        $this->assertNull($password->invoke($this->handler, 1, 'database', $payload, $this->context));

        $this->expectException(\RuntimeException::class);
        $password->invoke($this->handler, 2, \Core\Maintenance\Backup::PORTABLE_TYPE, $payload, $this->context);
    }

    public function testHandleNotifiesRequesterOnFailure(): void
    {
        $id = $this->backupRepository->create('full_config', $this->userId);

        $this->handler->handle(['backup_id' => $id, 'scope' => 'full_config', 'encrypted_password' => 'not-valid-base64!!!'], $this->context);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId);
        $this->assertCount(1, $notifications);
        $this->assertSame('Échec de la sauvegarde', $notifications[0]->title);
        $this->assertSame('core.backup_failed', $notifications[0]->typeId);
    }

    private function stage(string $name): string
    {
        $dir = $this->storagePath . '/maintenance';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir . '/' . $name;
        file_put_contents($path, 'partial');

        return $path;
    }

    /**
     * Issue #1487: the scheduler hands a dead task back after six hours, and
     * the handler then finds its backup still `in_progress`. It used to
     * leave quietly, so the row read « en cours » for ever.
     */
    public function testAReplayOnABackupLeftInProgressClosesItAndCleansUp(): void
    {
        $id = $this->backupRepository->create('full_no_gallery', $this->userId);
        $this->backupRepository->markInProgress($id);
        $other = $this->backupRepository->create('full_no_gallery', $this->userId);
        $this->backupRepository->markInProgress($other);

        $archive = $this->stage("backup_b{$id}_2026-12-06_101010_aaaaaaaaaaaaaaaa.zip");
        $dump = $this->stage("database_b{$id}_2026-12-06_101010_bbbbbbbbbbbbbbbb.sql");
        // Another backup's files, one whose id merely starts the same way,
        // and one written before names carried an id: none is this one's.
        $neighbour = $this->stage("backup_b{$other}_2026-12-06_101010_cccccccccccccccc.zip");
        $prefixed = $this->stage("backup_b{$id}0_2026-12-06_101010_dddddddddddddddd.zip");
        $untagged = $this->stage('backup_2026-12-06_101010_eeeeeeeeeeeeeeee.zip');

        $files = new FileRepository($this->pdo);
        $registered = $files->create("maintenance/backup_b{$id}_2026-12-06_101010_aaaaaaaaaaaaaaaa.zip", 'sauvegarde.zip', 'application/zip', 7, 'backup', null, $this->userId);

        $this->handler->handle(['backup_id' => $id, 'scope' => 'full_no_gallery'], $this->context);

        $backup = $this->backupRepository->findById($id);
        $this->assertSame('failed', $backup->status);
        $this->assertStringContainsString('interrompue', (string) $backup->errorMessage);
        $this->assertFileDoesNotExist($archive);
        $this->assertFileDoesNotExist($dump);
        $this->assertNull($files->findById($registered));
        $this->assertFileExists($neighbour);
        $this->assertFileExists($prefixed);
        $this->assertFileExists($untagged);
        $this->assertSame('in_progress', $this->backupRepository->findById($other)->status);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId);
        $this->assertCount(1, $notifications);
        $this->assertSame('core.backup_failed', $notifications[0]->typeId);

        $line = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'backup_abandoned'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($line);
        $this->assertSame('core', $line['category']);
        $this->assertSame('error', $line['level']);
        $context = json_decode((string) $line['context'], true);
        $this->assertSame($id, $context['backup_id']);
        $this->assertSame($backup->createdAt, $context['started_at']);
        $this->assertSame(2, $context['files_removed']);
        $this->assertSame($this->userId, (int) $line['user_account_id']);
    }

    /**
     * A backup nobody asked for (`requested_by` null: the automatic ones)
     * has no one to tell, and a replay is still closed.
     */
    public function testAnAbandonedBackupWithNoRequesterIsClosedWithoutANotification(): void
    {
        $id = $this->backupRepository->create('full_no_gallery', null);
        $this->backupRepository->markInProgress($id);

        $this->handler->handle(['backup_id' => $id, 'scope' => 'full_no_gallery'], $this->context);

        $this->assertSame('failed', $this->backupRepository->findById($id)->status);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->assertSame([], (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId));
    }

    /**
     * What is not in progress is not this handler's to close: a finished
     * backup keeps its status, its files and its silence.
     */
    public function testAReplayOnAFinishedBackupTouchesNothing(): void
    {
        $id = $this->backupRepository->create('full_no_gallery', $this->userId);
        $this->backupRepository->markCompleted($id, null, null);
        $archive = $this->stage("backup_b{$id}_2026-12-06_101010_aaaaaaaaaaaaaaaa.zip");

        $this->handler->handle(['backup_id' => $id, 'scope' => 'full_no_gallery'], $this->context);

        $this->assertSame('completed', $this->backupRepository->findById($id)->status);
        $this->assertFileExists($archive);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->assertSame([], (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId));
        $this->assertFalse($this->pdo->query("SELECT 1 FROM event_log WHERE event_type = 'backup_abandoned'")->fetch());
    }
}
