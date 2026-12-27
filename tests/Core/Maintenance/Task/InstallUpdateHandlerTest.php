<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Task;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Maintenance\BackupService;
use Core\Maintenance\Task\InstallUpdateHandler;
use Core\Maintenance\UpdateException;
use Core\Maintenance\UpdateHistoryRepository;
use Core\Mail\MailService;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 *
 * The full success/rollback pipeline (real mysqldump/mysql/ZipArchive I/O)
 * is exercised by Core\Maintenance\BackupServiceTest, gated behind a real
 * TEST_DB_* server — InstallUpdateHandler only orchestrates calls into
 * BackupService, so these tests cover its own logic (status transitions,
 * no-op guards, notifications, temp-directory cleanup) using a connection
 * with no real database, which makes the safety-backup step itself fail
 * fast — the same trade-off already made in CreateBackupHandlerTest.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class InstallUpdateHandlerTest extends TestCase
{
    /**
     * A genuine release asset of the repository the settings name
     * (owner/repo, see setUp()): handle() refuses any other address before
     * it does any work, so a test about what happens AFTER that must use one.
     */
    private const ARTIFACT_URL = 'https://github.com/owner/repo/releases/download/v1.1.0/scoutmagic.zip';

    private \PDO $pdo;
    private InstallUpdateHandler $handler;
    private UpdateHistoryRepository $updateHistoryRepository;
    private TaskContext $context;
    private string $storagePath;
    private int $userId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->updateHistoryRepository = new UpdateHistoryRepository($this->pdo);
        $this->handler = new InstallUpdateHandler();

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->userId = (int) $this->pdo->lastInsertId();

        $settingRepository = new SettingRepository($this->pdo);
        $settings = new SettingService($settingRepository);
        $settings->register('site_version', '0.0.0', 'text', 'Version', 'Version', null, null, null, false);
        $settings->register('update_github_owner', '', 'text', 'Owner', 'Owner');
        $settings->register('update_github_repo', '', 'text', 'Repo', 'Repo');
        $settings->set('update_github_owner', 'owner');
        $settings->set('update_github_repo', 'repo');

        $this->storagePath = sys_get_temp_dir() . '/install_update_handler_test_' . uniqid();
        mkdir($this->storagePath, 0755, true);

        // Fake credentials — the safety backup step (mysqldump) fails fast
        // against these, which is exactly the branch these tests exercise
        // (see class docblock).
        $connection = Connection::withPdo($this->pdo);
        $journalService = new JournalService(new JournalRepository($this->pdo));
        $userAccountRepository = new UserAccountRepository($this->pdo, $encryption);

        $this->context = new TaskContext(
            $connection,
            $encryption,
            $this->createStub(MailService::class),
            $journalService,
            $settings,
            $userAccountRepository,
            $this->storagePath,
            new NotificationService(
                new NotificationRepository($this->pdo, $encryption),
                new PushSubscriptionRepository($this->pdo, $encryption),
                new NotificationPreferenceRepository($this->pdo),
                $this->createStub(WebPush::class),
                $settings,
                $journalService,
                new SchedulerService(new SchedulerRepository($this->pdo)),
                $userAccountRepository
            )
        );
    }

    public function testHandleNoOpsWhenHistoryIdIsMissing(): void
    {
        $this->handler->handle(['download_url' => self::ARTIFACT_URL], $this->context);
        $this->addToAssertionCount(1);
    }

    public function testHandleNoOpsWhenDownloadUrlIsMissing(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);

        $this->handler->handle(['history_id' => $id], $this->context);

        $this->assertSame('pending', $this->updateHistoryRepository->findById($id)->status);
    }

    public function testHandleNoOpsWhenHistoryDoesNotExist(): void
    {
        $this->handler->handle(['history_id' => 999999, 'download_url' => self::ARTIFACT_URL], $this->context);
        $this->addToAssertionCount(1);
    }

    public function testHandleNoOpsWhenHistoryIsAlreadyNotPending(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);
        $this->updateHistoryRepository->markCompleted($id);

        $this->handler->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        $this->assertSame('completed', $this->updateHistoryRepository->findById($id)->status);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function foreignDownloadUrls(): array
    {
        return [
            'release asset of another repository' => ['https://github.com/other/depot/releases/download/v1.1.0/x.zip'],
            'archive of a pull request of the configured repository' => [
                'https://api.github.com/repos/owner/repo/zipball/refs/pull/7/head',
            ],
            'archive of a commit' => [
                'https://api.github.com/repos/owner/repo/zipball/0123456789abcdef0123456789abcdef01234567',
            ],
            'off GitHub' => ['https://example.test/artifact.zip'],
        ];
    }

    /**
     * An address cached before the repository binding existed reaches the
     * handler through a task payload. It is refused FIRST — before the
     * artifact probe, the lock, the closing of other rows and the safety
     * backup — and the row ends failed with its own message, not with the
     * backup's.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignDownloadUrls')]
    public function testHandleRefusesAForeignDownloadUrlBeforeDoingAnyWork(string $url): void
    {
        $stuckId = $this->updateHistoryRepository->create('1.0.0', 'dev-stuck', false, null);
        $this->updateHistoryRepository->setStatus($stuckId, 'downloading');
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);

        $probing = new class extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            public int $probes = 0;

            protected function probeArtifactStatus(string $url): ?int
            {
                $this->probes++;

                return 200;
            }
        };
        $probing->handle(
            ['history_id' => $id, 'download_url' => $url, 'wait_for_artifact_until' => time() + 600],
            $this->context
        );

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertStringContainsString('dépôt configuré', (string) $history->errorMessage);
        $this->assertStringNotContainsString('sauvegarde', (string) $history->errorMessage);
        $this->assertNull($history->backupId);
        $this->assertSame(0, $probing->probes, 'the foreign address must not even be probed');
        $this->assertSame(
            'downloading',
            $this->updateHistoryRepository->findById($stuckId)->status,
            'no other row may be closed on behalf of an install that never started'
        );
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM backups')->fetchColumn(),
            'no safety backup may be taken for a refused address'
        );

        $logged = $this->pdo->query(
            "SELECT level FROM event_log WHERE category = 'core' AND event_type = 'update_failed'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('security', $logged);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId);
        $this->assertCount(1, $notifications);
        $this->assertSame('Échec de la mise à jour', $notifications[0]->title);
    }

    public function testHandleStillGoesPastTheRepositoryCheckForTheConfiguredRepository(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);

        $this->handler->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        // Past the new check and into the work: it fails LATER, while
        // preparing the safety backup (fake credentials, see the class
        // docblock), with that step's message and not the refusal's.
        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertStringNotContainsString('dépôt configuré', (string) $history->errorMessage);
        $this->assertStringNotContainsString('Installation refusée', (string) $history->errorMessage);
    }

    public function testHandleMarksFailedAndNotifiesWhenTheSafetyBackupFails(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);

        $this->handler->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertNotNull($history->errorMessage);
        $this->assertNull($history->backupId);
        // update_history.error_message reaches a title="" tooltip on
        // Configuration > Maintenance, so what a caught \Throwable happened
        // to say never lands there verbatim — see
        // Core\Exception\UserFacingMessage.
        $this->assertStringNotContainsString('SQLSTATE', (string) $history->errorMessage);
        $this->assertStringNotContainsString('/', (string) $history->errorMessage);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId);
        $this->assertCount(1, $notifications);
        $this->assertSame('Échec de la mise à jour', $notifications[0]->title);
    }

    /**
     * The update's safety copy, with real files (issue #1504): the handler
     * builds its own BackupService, so the seam hands it one that writes
     * into `$dir` and, on demand, fails at the archive step. The download
     * hands back a file that is not an archive, so a copy that succeeds goes
     * on to roll back at the unpacking, without touching the network.
     */
    private function handlerWritingBackupsTo(string $dir, bool $archiveFails): InstallUpdateHandler
    {
        return new class ($dir, $archiveFails) extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            public function __construct(private string $dir, private bool $archiveFails)
            {
            }

            protected function newBackupService(TaskContext $context): \Core\Maintenance\BackupServiceInterface
            {
                return new DumpWritingBackupService($this->dir, $this->archiveFails);
            }

            protected function attemptDownload(string $url, string $destPath): array
            {
                // Fetched before the safety copy since #1884, so the failure
                // that exercises the rollback has to come after it: a file
                // that is not an archive fails at the unpacking.
                file_put_contents($destPath, 'ceci n\'est pas une archive');

                return [true, 200, ''];
            }
        };
    }

    /**
     * An archive that fails leaves the export of the database behind, and
     * no row references it for the retention to purge: every failed update
     * attempt kept a whole copy of the database on the disk.
     */
    public function testASafetyCopyWhoseArchiveFailsLeavesNoDatabaseExportOnDisk(): void
    {
        $dir = $this->storagePath . '/maintenance';
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);

        $this->handlerWritingBackupsTo($dir, true)
            ->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertNull($history->backupId);
        $this->assertSame([], glob($dir . '/*.sql') ?: [], 'the unreferenced export was left on the disk');
    }

    /**
     * The other direction: once the copy exists and is referenced, a later
     * failure rolls back FROM it — deleting it there would delete the only
     * thing the rollback restores.
     */
    public function testASafetyCopyThatWasTakenIsKeptWhenTheInstallFailsAfterwards(): void
    {
        $dir = $this->storagePath . '/maintenance';
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);

        $this->handlerWritingBackupsTo($dir, false)
            ->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('rolled_back', $history->status);
        $this->assertNotNull($history->backupId);
        $dumps = glob($dir . '/*.sql') ?: [];
        $this->assertCount(1, $dumps, 'the safety copy a rollback restores from must stay');
        $backup = (new \Core\Maintenance\BackupRepository($this->pdo))->findById((int) $history->backupId);
        $this->assertNotNull($backup);
        $file = (new \Core\File\FileRepository($this->pdo))->findById((int) $backup->dbDumpFileId);
        $this->assertSame($dumps[0], $this->storagePath . '/' . $file->relativePath);
    }

    /**
     * A row left stuck in a non-terminal status by a crashed/superseded
     * attempt must be cleaned up the moment a NEW update genuinely starts
     * — even though this test's own attempt then immediately fails too
     * (fake DB creds, see class docblock), that failure happens strictly
     * AFTER the stuck sibling row is already marked failed, so this
     * assertion holds regardless.
     */
    public function testHandleMarksAnyOtherStuckUpdateAsFailedBeforeStartingItsOwnWork(): void
    {
        $stuckId = $this->updateHistoryRepository->create('1.0.0', 'dev-stuck', false, null);
        $this->updateHistoryRepository->setStatus($stuckId, 'downloading');

        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);
        $this->handler->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        $this->assertSame('failed', $this->updateHistoryRepository->findById($stuckId)->status);
    }

    public function testHandleRemovesLeftoverTempDirectoryEvenOnFailure(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);

        $tempDir = $this->storagePath . '/temp/update_' . $id;
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir . '/stray.txt', 'leftover from a previous crashed run');

        $this->handler->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        $this->assertDirectoryDoesNotExist($tempDir);
    }

    public function testHandleAcceptsABranchSourceTypeInThePayloadWithoutError(): void
    {
        // Full success path can't run here (see class docblock — the
        // safety-backup step fails fast against fake DB credentials before
        // ever reaching the branch-specific install logic) — this only
        // confirms the new field doesn't break the existing early pipeline.
        $id = $this->updateHistoryRepository->create('1.0.0', 'dev-a1b2c3d', false, $this->userId);

        $this->handler->handle(
            ['history_id' => $id, 'download_url' => self::ARTIFACT_URL, 'source_type' => 'branch'],
            $this->context
        );

        $this->assertSame('failed', $this->updateHistoryRepository->findById($id)->status);
    }

    // ── Waiting for an artifact CI has not published yet ────────────────

    /** The URL Core\Maintenance\GitHubWebhookService builds for a push. */
    private const DEV_ARTIFACT_URL =
        'https://github.com/owner/repo/releases/download/dev-latest/scoutmagic-dev-a1b2c3d.zip';

    /**
     * A handler whose artifact probe answers $status without touching the
     * network. probeArtifactStatus() is `protected` for exactly this — the
     * decision under test is what the handler does with the answer, and
     * the redirect walk that produces it is covered separately above.
     */
    private function handlerProbing(?int $status): InstallUpdateHandler
    {
        return new class ($status) extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            public function __construct(private ?int $probeStatus)
            {
            }

            protected function probeArtifactStatus(string $url): ?int
            {
                return $this->probeStatus;
            }

            // The archive is fetched before the safety backup (#1884): an
            // install that is let through reaches the download, which must
            // not reach the network from a test.
            protected function attemptDownload(string $url, string $destPath): array
            {
                file_put_contents($destPath, 'ceci n\'est pas une archive');

                return [true, 200, ''];
            }
        };
    }

    /**
     * The development channel schedules its install from the push webhook,
     * which fires the instant the commit lands — one to three minutes
     * before CI has finished building and uploading the artifact. The
     * first attempt therefore finds nothing, and must cost nothing: no
     * backup, no status change, just this same task queued again.
     */
    public function testAnArtifactNotPublishedYetReschedulesTheSameTaskAndChangesNothing(): void
    {
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);
        $payload = [
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ];

        $this->handlerProbing(404)->handle($payload, $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        // Still 'pending', and that is safe: Maintenance\AbandonedInstallSweeper
        // only closes a pending row that NO queued scheduled action points
        // at, and the retry below points at this one.
        $this->assertSame('pending', $history->status);
        $this->assertNull($history->backupId, 'nothing may be backed up while merely waiting');

        $queued = (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10);
        $this->assertCount(1, $queued);
        $retried = json_decode((string) $queued[0]['payload'], true);
        $this->assertSame($payload['download_url'], $retried['download_url']);
        $this->assertSame($payload['wait_for_artifact_until'], $retried['wait_for_artifact_until']);
        $this->assertSame('release', $retried['source_type']);
        // Same reference, so a newer push still supersedes this attempt
        // (GitHubWebhookService::supersedeQueuedInstall() finds the queued
        // task by reference) instead of leaving two installs due at once.
        $this->assertSame('push_install', $queued[0]['reference']);
    }

    /**
     * Past the deadline the wait ends and the row is marked failed, because
     * an install cannot stay 'pending' for ever — but **it does not follow
     * that the build is broken**, and the message must not say so (issue
     * #683). Twice, measured, the archive was published 8 to 10 minutes
     * after the site gave up: the build had succeeded and GitHub's runner
     * queue was full. So this asserts the wording as carefully as the
     * status.
     *
     * There is still deliberately NO fallback to GitHub's zipball of the
     * commit: that archive carries no vendor/, and installing it is exactly
     * the silent dependency drift this channel was rebuilt to remove.
     */
    public function testAnArtifactThatNeverAppearedFailsTheUpdateInsteadOfWaitingForever(): void
    {
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);

        $this->handlerProbing(404)->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() - 1,
            'reference' => 'push_install',
        ], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertNull($history->backupId, 'the update stopped before touching anything');

        // Names what is missing and where, in French, without the URL, a
        // filesystem path or any library text — the message is rendered as
        // a title="" tooltip on Configuration > Maintenance.
        $message = (string) $history->errorMessage;
        $this->assertStringContainsString('dev-latest', $message);
        $this->assertStringContainsString('scoutmagic-dev-a1b2c3d.zip', $message);
        $this->assertStringNotContainsString('https://', $message);

        // It says the archive was not READY IN TIME, names the queue as the
        // usual reason, and promises what happens next — and it no longer
        // tells anybody to rerun a build that, in every case measured, had
        // succeeded (issue #683). « jamais été publiée » goes too: the
        // archive usually IS published, minutes later.
        $this->assertStringContainsString('pas prête à temps', $message);
        $this->assertStringContainsString('file d\'attente', $message);
        $this->assertStringContainsString('Rien n\'a été modifié', $message);
        $this->assertStringNotContainsString(
            'relancez la construction',
            $message,
            'the message still asks for a rebuild, which was wrong in both measured cases'
        );
        $this->assertStringNotContainsString(
            'jamais été publiée',
            $message,
            'the message still asserts the archive was never published, which is usually false'
        );

        // Nothing left queued: the wait is over, not paused.
        $this->assertCount(0, (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10));

        // The detail an operator needs to find the failed build IS
        // journaled, unlike the tooltip.
        $row = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'update_failed' ORDER BY id DESC LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        // `error`, not `warning`: past the deadline nothing is retried, so
        // this version waits for somebody to push again (#1559 review).
        $this->assertSame('error', $row['level']);
        $context = json_decode((string) $row['context'], true);
        $this->assertSame(self::DEV_ARTIFACT_URL, $context['download_url']);
        $this->assertSame(404, $context['http_status']);
    }

    /**
     * A handler whose existence probe answers 200 and whose download answers
     * $download, with a safety copy that writes real files into $dir — so
     * « no backup was taken » is something the disk can contradict.
     *
     * @param array{0: bool, 1: int|null, 2: string} $download
     */
    private function handlerWhoseDownloadAnswers(string $dir, array $download): InstallUpdateHandler
    {
        return new class ($dir, $download) extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            /** @param array{0: bool, 1: int|null, 2: string} $download */
            public function __construct(private string $dir, private array $download)
            {
            }

            protected function probeArtifactStatus(string $url): ?int
            {
                return 200;
            }

            protected function newBackupService(TaskContext $context): \Core\Maintenance\BackupServiceInterface
            {
                return new DumpWritingBackupService($this->dir, false);
            }

            protected function attemptDownload(string $url, string $destPath): array
            {
                return $this->download;
            }
        };
    }

    /**
     * **The failure of issue #1884.** The probe (HEAD) says the archive is
     * there, the download (GET) is answered 404 — GitHub's asset hosts keep
     * serving a 404 for a while after publishing. With the wait still open
     * that is « not yet », exactly like a probe's 404: the same task is
     * queued again and nothing is backed up, restored or announced. It used
     * to be taken after the safety copy, so it rolled the site back and told
     * two accounts the update had failed, for an install that had touched
     * nothing.
     */
    public function testADownloadThatIsAnsweredNotFoundWhileTheWaitIsOpenReschedulesWithoutABackup(): void
    {
        $dir = $this->storagePath . '/maintenance';
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, $this->userId);
        $payload = [
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ];

        $this->handlerWhoseDownloadAnswers($dir, [false, 404, 'HTTP 404'])->handle($payload, $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('pending', $history->status, 'a missing archive is a wait, not a failure');
        $this->assertNull($history->backupId);
        $this->assertSame([], glob($dir . '/*.sql') ?: [], 'a safety copy was taken for an archive that was not there');

        $queued = (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10);
        $this->assertCount(1, $queued);
        $retried = json_decode((string) $queued[0]['payload'], true);
        $this->assertSame($payload['wait_for_artifact_until'], $retried['wait_for_artifact_until']);
        $this->assertSame('push_install', $queued[0]['reference']);

        $events = $this->pdo->query('SELECT event_type, context FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $types = array_column($events, 'event_type');
        $this->assertContains('update_artifact_pending', $types);
        $this->assertNotContains('update_rolled_back', $types);
        $this->assertNotContains('update_failed', $types);
        $pending = $events[array_search('update_artifact_pending', $types, true)];
        $this->assertSame(404, json_decode((string) $pending['context'], true)['http_status']);
        $this->assertSame(
            [],
            (new NotificationRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
                ->findByUserAccountId($this->userId),
            'nobody is told an update failed while it is only waiting'
        );
    }

    /**
     * The same 404 once the wait has run out ends the update as the probe's
     * does — one failed row, the explanation about the queue, nothing taken
     * and nothing to roll back.
     */
    public function testADownloadThatIsAnsweredNotFoundAfterTheWaitFailsWithoutABackupOrARollback(): void
    {
        $dir = $this->storagePath . '/maintenance';
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);

        $this->handlerWhoseDownloadAnswers($dir, [false, 404, 'HTTP 404'])->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() - 1,
            'reference' => 'push_install',
        ], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertNull($history->backupId);
        $this->assertSame([], glob($dir . '/*.sql') ?: []);
        $this->assertStringContainsString('pas prête à temps', (string) $history->errorMessage);
        $this->assertCount(
            0,
            (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10)
        );
        $types = $this->pdo->query('SELECT event_type FROM event_log')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('update_failed', $types);
        $this->assertNotContains('update_rolled_back', $types);
    }

    /**
     * A release asset was published before its install was ever scheduled:
     * no deadline in the payload, so a 404 is the answer and not a delay —
     * and, like every failure before the safety copy, it rolls nothing back.
     * The sentence is the download's own.
     */
    public function testAReleaseDownloadThatIsNotFoundFailsAtOnceWithoutABackupOrARollback(): void
    {
        $dir = $this->storagePath . '/maintenance';
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);

        $this->handlerWhoseDownloadAnswers($dir, [false, 404, 'HTTP 404'])
            ->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertNull($history->backupId);
        $this->assertSame([], glob($dir . '/*.sql') ?: []);
        $this->assertStringContainsString('téléchargement', (string) $history->errorMessage);
        $this->assertCount(
            0,
            (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10)
        );
        $types = $this->pdo->query('SELECT event_type FROM event_log')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('update_failed', $types);
        $this->assertNotContains('update_rolled_back', $types);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId);
        $this->assertCount(1, $notifications);
        $this->assertSame('Échec de la mise à jour', $notifications[0]->title);
    }

    /**
     * Any other reason the archive cannot be fetched — here a 400, which is
     * neither a 404 nor a transient status, so download() does not spend its
     * retry window on it — ends the update before the copy too.
     */
    public function testADownloadThatFailsForAnotherReasonFailsWithoutABackupOrARollback(): void
    {
        $dir = $this->storagePath . '/maintenance';
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);

        $this->handlerWhoseDownloadAnswers($dir, [false, 400, 'HTTP 400'])->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertNull($history->backupId);
        $this->assertSame([], glob($dir . '/*.sql') ?: []);
        $this->assertStringContainsString('HTTP 400', (string) $history->errorMessage);
        $types = $this->pdo->query('SELECT event_type FROM event_log')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertNotContains('update_rolled_back', $types);
    }

    /**
     * @return array<string, array{0: int, 1: array{0: bool, 1: int|null, 2: string}}>
     */
    public static function downloadsFailingWhileSuperseded(): array
    {
        return [
            'not found, wait still open' => [600, [false, 404, 'HTTP 404']],
            'not found, wait over' => [-1, [false, 404, 'HTTP 404']],
            'another failure' => [600, [false, 400, 'HTTP 400']],
        ];
    }

    /**
     * The row stays « pending » while the archive is fetched, so a newer push
     * can mark it « Ignorée » during the download. The failure that follows
     * must not be written over that marker, must not queue an obsolete retry
     * and must not tell anybody the update failed.
     *
     * @param array{0: bool, 1: int|null, 2: string} $download
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('downloadsFailingWhileSuperseded')]
    public function testADownloadFailingWhileTheInstallIsSupersededStandsDown(int $waitSeconds, array $download): void
    {
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, $this->userId);

        $handler = new class (new UpdateHistoryRepository($this->pdo), $id, $download) extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            /** @param array{0: bool, 1: int|null, 2: string} $download */
            public function __construct(
                private UpdateHistoryRepository $history,
                private int $historyId,
                private array $download
            ) {
            }

            protected function probeArtifactStatus(string $url): ?int
            {
                return 200;
            }

            protected function attemptDownload(string $url, string $destPath): array
            {
                // The newer push lands while the archive is being fetched.
                $this->history->markSkipped($this->historyId, 'Installation remplacée : un push plus récent.');

                return $this->download;
            }
        };

        $handler->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + $waitSeconds,
            'reference' => 'push_install',
        ], $this->context);

        $this->assertSame('skipped', $this->updateHistoryRepository->findById($id)->status);
        $this->assertCount(
            0,
            (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10),
            'a superseded install queued a retry'
        );
        $types = $this->pdo->query('SELECT event_type FROM event_log')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('update_superseded_while_waiting', $types);
        $this->assertNotContains('update_failed', $types);
        $this->assertSame(
            [],
            (new NotificationRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
                ->findByUserAccountId($this->userId)
        );
    }

    /**
     * Issue #2044: the downloaded archive is compared with the digest GitHub
     * publishes for it, before the safety copy. A different digest refuses
     * the install: a `security` line, the row failed, no backup taken, and
     * the fact the maintenance page shows as an attention point — for a
     * release as for a development build. No digest at all fails too, as
     * an ordinary error (the next test).
     *
     * @return array<string, array{string, string, ?string}>
     */
    public static function digestsThatRefuse(): array
    {
        return [
            'release, another digest' => ['1.1.0', self::ARTIFACT_URL, str_repeat('0', 64)],
            'development build, another digest' => ['dev-a1b2c3d', self::DEV_ARTIFACT_URL, str_repeat('f', 64)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('digestsThatRefuse')]
    public function testAnArchiveThatIsNotTheOneGitHubPublishesIsRefusedBeforeTheBackup(
        string $versionTo,
        string $url,
        ?string $published
    ): void {
        $this->context->settings->register('update_integrity_refusal', '', 'text', 'R', 'R', null, null, null, false);
        $dir = $this->storagePath . '/maintenance';
        $id = $this->updateHistoryRepository->create('1.0.0', $versionTo, false, null);
        $handler = new class ($dir, $published) extends InstallUpdateHandler {
            public bool $backedUp = false;

            public function __construct(private string $dir, private ?string $published)
            {
            }

            protected function probeArtifactStatus(string $url): ?int
            {
                return 200;
            }

            protected function newBackupService(TaskContext $context): \Core\Maintenance\BackupServiceInterface
            {
                return new DumpWritingBackupService($this->dir, false);
            }

            protected function claimForBackup(UpdateHistoryRepository $updateHistory, int $historyId): bool
            {
                $this->backedUp = true;

                return parent::claimForBackup($updateHistory, $historyId);
            }

            protected function attemptDownload(string $url, string $destPath): array
            {
                file_put_contents($destPath, 'an archive someone replaced');

                return [true, 200, ''];
            }

            protected function publishedDigest(string $downloadUrl, string $artifactPath, TaskContext $context): ?string
            {
                return $this->published;
            }
        };

        $handler->handle([
            'history_id' => $id,
            'download_url' => $url,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
        ], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertStringContainsString('empreinte', (string) $history->errorMessage);
        $this->assertNull($history->backupId);
        $this->assertFalse($handler->backedUp, 'no safety copy for an archive that is refused');
        $this->assertSame(1, $this->securityRefusalLines());
        $fact = json_decode((string) $this->context->settings->get('update_integrity_refusal'), true);
        $this->assertSame($versionTo, $fact['version'] ?? null);
    }

    /**
     * A release whose asset upload failed resolves to the zipball, which
     * GitHub never hashes (review of #2058): nothing is installed, but the
     * row fails as an ordinary error — no `security` line, no attention
     * point saying the archive was replaced, which nothing here shows.
     */
    public function testAnArchiveWithNoPublishedDigestFailsWithoutAnIntegrityAlert(): void
    {
        $this->context->settings->register('update_integrity_refusal', '', 'text', 'R', 'R', null, null, null, false);
        $dir = $this->storagePath . '/maintenance';
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, null);
        $handler = new class ($dir) extends InstallUpdateHandler {
            public bool $backedUp = false;

            public function __construct(private string $dir)
            {
            }

            protected function probeArtifactStatus(string $url): ?int
            {
                return 200;
            }

            protected function newBackupService(TaskContext $context): \Core\Maintenance\BackupServiceInterface
            {
                return new DumpWritingBackupService($this->dir, false);
            }

            protected function claimForBackup(UpdateHistoryRepository $updateHistory, int $historyId): bool
            {
                $this->backedUp = true;

                return parent::claimForBackup($updateHistory, $historyId);
            }

            protected function attemptDownload(string $url, string $destPath): array
            {
                file_put_contents($destPath, 'a zipball GitHub never hashed');

                return [true, 200, ''];
            }

            protected function publishedDigest(string $downloadUrl, string $artifactPath, TaskContext $context): ?string
            {
                return null;
            }
        };

        $handler->handle([
            'history_id' => $id,
            'download_url' => self::ARTIFACT_URL,
            'source_type' => 'release',
        ], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertStringContainsString('aucune empreinte', (string) $history->errorMessage);
        $this->assertNull($history->backupId);
        $this->assertFalse($handler->backedUp, 'nothing unverifiable reaches the safety copy');
        $this->assertSame(0, $this->securityRefusalLines());
        $this->assertSame('', (string) $this->context->settings->get('update_integrity_refusal'));
    }

    /**
     * A newer push can supersede the install while its archive downloads:
     * a refusal that follows leaves the « Ignorée » marker, records no
     * attention point and tells nobody (issue #2044, review of #2058).
     */
    public function testARefusalWhileTheInstallIsSupersededStandsDown(): void
    {
        $this->context->settings->register('update_integrity_refusal', '', 'text', 'R', 'R', null, null, null, false);
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, $this->userId);
        $handler = new class (new UpdateHistoryRepository($this->pdo), $id) extends InstallUpdateHandler {
            public function __construct(private UpdateHistoryRepository $history, private int $historyId)
            {
            }

            protected function probeArtifactStatus(string $url): ?int
            {
                return 200;
            }

            protected function attemptDownload(string $url, string $destPath): array
            {
                $this->history->markSkipped($this->historyId, 'Installation remplacée : un push plus récent.');
                file_put_contents($destPath, 'an archive');

                return [true, 200, ''];
            }

            protected function publishedDigest(string $downloadUrl, string $artifactPath, TaskContext $context): ?string
            {
                return str_repeat('0', 64);
            }
        };

        $handler->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ], $this->context);

        $this->assertSame('skipped', $this->updateHistoryRepository->findById($id)->status);
        $this->assertSame('', (string) $this->context->settings->get('update_integrity_refusal'));
        $this->assertSame(
            [],
            (new NotificationRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))
                ->findByUserAccountId($this->userId)
        );
    }

    /**
     * `dev-latest` is deleted and recreated by every development build, so
     * the asset just downloaded can be gone when its digest is read. That
     * is a missing artifact, never a refusal: the install waits as for a
     * 404 of the download, with no `security` line and no attention point.
     */
    public function testAnAssetGoneFromTheReleaseWaitsInsteadOfBeingRefused(): void
    {
        $this->context->settings->register('update_integrity_refusal', '', 'text', 'R', 'R', null, null, null, false);
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);
        $handler = new class extends InstallUpdateHandler {
            protected function probeArtifactStatus(string $url): ?int
            {
                return 200;
            }

            protected function attemptDownload(string $url, string $destPath): array
            {
                file_put_contents($destPath, 'an archive');

                return [true, 200, ''];
            }

            protected function publishedDigest(string $downloadUrl, string $artifactPath, TaskContext $context): ?string
            {
                throw new \Core\Maintenance\ArtifactNotAvailableException('La version ne contient plus l\'archive.');
            }
        };

        $handler->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ], $this->context);

        $this->assertNotSame('failed', $this->updateHistoryRepository->findById($id)->status);
        $this->assertCount(
            1,
            (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10),
            'the install waits for its archive, as for a 404'
        );
        $this->assertSame(0, $this->securityRefusalLines());
        $this->assertSame('', (string) $this->context->settings->get('update_integrity_refusal'));
    }

    /**
     * The row the refusal writes is declared by public/cron.php too, where
     * the install runs: a site whose cron ran before any web request would
     * otherwise have no row to write, and no attention point.
     */
    public function testTheRefusalSettingIsDeclaredReadOnlyByBothEntryPoints(): void
    {
        $repository = new \Core\Config\SettingRepository(\Tests\DatabaseTestHelper::createTestDatabase());
        InstallUpdateHandler::registerIntegrityRefusalSetting(new \Core\Config\SettingService($repository));

        $row = $repository->findByModuleAndKey(null, InstallUpdateHandler::INTEGRITY_REFUSAL_SETTING);
        $this->assertIsArray($row);
        $this->assertSame('', (string) $row['setting_value']);
        $this->assertFalse((bool) $row['editable']);
        foreach (['public/cron.php', 'public/index.php'] as $entryPoint) {
            $this->assertStringContainsString(
                'InstallUpdateHandler::registerIntegrityRefusalSetting($settingService);',
                (string) file_get_contents(dirname(__DIR__, 4) . '/' . $entryPoint),
                $entryPoint . ' does not declare the refusal setting'
            );
        }
    }

    /** The `security` lines a refused archive wrote, read through a prepared statement. */
    private function securityRefusalLines(): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ? AND level = ?');
        $statement->execute(['update_failed', 'security']);

        return (int) $statement->fetchColumn();
    }

    /** The digest GitHub publishes is read for the release and asset the address names. */
    public function testThePublishedDigestIsReadForTheReleaseAndAssetTheAddressNames(): void
    {
        $handler = new class extends InstallUpdateHandler {
            /** @var list<string> */
            public array $asked = [];

            protected function httpClient(): \Core\Http\BoundedHttpClient
            {
                $asked = &$this->asked;

                return new class ($asked) extends \Core\Http\BoundedHttpClient {
                    /** @param list<string> $asked */
                    public function __construct(private array &$asked)
                    {
                    }

                    public function request(
                        string $method,
                        string $url,
                        array $headers = [],
                        ?string $body = null,
                        float $timeoutSeconds = 10.0,
                        ?float $connectTimeoutSeconds = null,
                        ?int $maxBytes = null,
                        int $maxRedirects = 0
                    ): \Core\Http\BoundedHttpResponse {
                        $this->asked[] = $url;

                        return new \Core\Http\BoundedHttpResponse(
                            ['HTTP/1.1 200 OK'],
                            (string) json_encode(['tag_name' => 'v1.1.0', 'assets' => [
                                ['name' => 'bootstrap.php', 'digest' => 'sha256:' . str_repeat('b', 64)],
                                ['name' => 'scoutmagic.zip', 'digest' => 'sha256:' . str_repeat('A', 64)],
                            ]])
                        );
                    }
                };
            }
        };
        $read = new \ReflectionMethod(InstallUpdateHandler::class, 'publishedDigest');

        $this->assertSame(str_repeat('a', 64), $read->invoke($handler, self::ARTIFACT_URL, '/nowhere', $this->context));
        $this->assertSame(['https://api.github.com/repos/owner/repo/releases/tags/v1.1.0'], $handler->asked);
        // The settings read as every other reader reads them: trimmed.
        $this->context->settings->set('update_github_owner', ' owner ');
        $this->context->settings->set('update_github_repo', "repo\t");
        $this->assertSame(str_repeat('a', 64), $read->invoke($handler, self::ARTIFACT_URL, '/nowhere', $this->context));
        $this->context->settings->set('update_github_owner', 'owner');
        $this->context->settings->set('update_github_repo', 'repo');
        $this->assertNull(
            $read->invoke($handler, 'https://api.github.com/repos/owner/repo/zipball/v1.1.0', '/x', $this->context),
            'a zipball has no published digest'
        );
        $this->assertNull(
            $read->invoke(
                $handler,
                'https://github.com/other/repo/releases/download/v1.1.0/scoutmagic.zip',
                '/x',
                $this->context
            ),
            'another repository is never asked'
        );
        $this->assertCount(2, $handler->asked, 'only the two addresses of the configured repository were read');
    }

    /**
     * The other half of the ordering: when the archive IS fetched, it is the
     * download that comes first and the claim for the safety copy that comes
     * after — and the update goes on from there, here to its failure at the
     * unpacking, which is a rollback from that copy as before.
     */
    public function testTheArchiveIsFetchedBeforeTheSafetyCopyIsClaimed(): void
    {
        $dir = $this->storagePath . '/maintenance';
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);

        $handler = new class ($dir) extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            /** @var list<string> */
            public array $steps = [];

            public function __construct(private string $dir)
            {
            }

            protected function probeArtifactStatus(string $url): ?int
            {
                return 200;
            }

            protected function newBackupService(TaskContext $context): \Core\Maintenance\BackupServiceInterface
            {
                return new DumpWritingBackupService($this->dir, false);
            }

            protected function attemptDownload(string $url, string $destPath): array
            {
                $this->steps[] = 'download';
                file_put_contents($destPath, 'ceci n\'est pas une archive');

                return [true, 200, ''];
            }

            protected function claimForBackup(UpdateHistoryRepository $updateHistory, int $historyId): bool
            {
                $this->steps[] = 'backup';

                return parent::claimForBackup($updateHistory, $historyId);
            }
        };

        $handler->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ], $this->context);

        $this->assertSame(['download', 'backup'], $handler->steps);
        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('rolled_back', $history->status);
        $this->assertNotNull($history->backupId);
    }

    /**
     * A probe that fails for a transient reason — rate limit, refused
     * connection (null), a 5xx — is "not there yet", never fatal: only the
     * deadline ends the wait. Otherwise one GitHub hiccup would fail an
     * update whose artifact was sitting there all along.
     *
     * @return array<string, array{0: int|null}>
     */
    public static function transientProbeFailures(): array
    {
        return [
            'no response at all' => [null],
            'rate limited' => [403],
            'GitHub having a moment' => [503],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transientProbeFailures')]
    public function testATransientProbeFailureIsTreatedAsAbsentAndRetried(?int $status): void
    {
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);

        $this->handlerProbing($status)->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ], $this->context);

        $this->assertSame('pending', $this->updateHistoryRepository->findById($id)->status);
        $this->assertCount(1, (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10));
    }

    /**
     * The artifact is there — the wait is over and the normal pipeline
     * runs. It still fails here, at the safety-backup step, because this
     * class deliberately runs against fake database credentials (see the
     * class docblock); reaching THAT failure is the proof it got past the
     * wait, since a still-waiting install never leaves 'pending'.
     */
    public function testAPublishedArtifactLetsTheInstallProceed(): void
    {
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);

        $this->handlerProbing(200)->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        // It failed on the DATABASE dump, i.e. inside the safety-backup
        // step — not on the artifact, which is the point.
        $this->assertStringContainsString('base de données', (string) $history->errorMessage);
        $this->assertStringNotContainsString('jamais été publiée', (string) $history->errorMessage);
        $this->assertCount(0, (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10));
    }

    /**
     * **The other half of #689: the claimed handler stands down by itself.**
     *
     * A push that lands while this handler probes GitHub marks the history row
     * « Ignorée » but cannot cancel the scheduled row, which is already
     * claimed — so that row is the only place the news arrives.
     *
     * **The window has to be forced from inside the probe, and the first
     * version of this test did not.** Marking the row « Ignorée » BEFORE
     * calling handle() proves nothing: `handle()` already returns on any
     * status but `pending` (see its own guard), so the test passed with the
     * guard under test removed — vacuous. The push does not land before the
     * handler starts; it lands while the HEAD request is in flight, which is
     * what `handlerSupersededMidProbe()` reproduces.
     */
    public function testAnInstallSupersededDuringItsProbeNeitherRetriesNorInstalls(): void
    {
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);

        // 404, so the retry path is the one that would fire without the guard.
        $this->handlerSupersededMidProbe($id, 404)->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ], $this->context);

        $this->assertSame(
            'skipped',
            $this->updateHistoryRepository->findById($id)->status,
            'the superseded install overwrote its own « Ignorée » status'
        );
        $this->assertCount(
            0,
            (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10),
            'a superseded install queued a retry, so two installs are due at once'
        );
    }

    /**
     * And it stands down even when the archive IS there — the case that would
     * actually install an older commit over a newer one, so the guard sits
     * before the « artifact published » branch rather than after it.
     */
    public function testASupersededInstallDoesNotProceedEvenWithItsArtifactPublished(): void
    {
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);

        $this->handlerSupersededMidProbe($id, 200)->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ], $this->context);

        // Still « Ignorée »: had it proceeded it would have reached the
        // safety-backup step and failed there, as the other tests in this
        // class do against fake database credentials.
        $this->assertSame('skipped', $this->updateHistoryRepository->findById($id)->status);
        $this->assertNull($this->updateHistoryRepository->findById($id)->backupId);
    }

    /**
     * **And the same news arriving LATER still stops it** (raised in review of
     * #691). The re-read above closes the waiting window; it does not close the
     * one after it — the install lock, `markOtherInProgressAsFailed()` and an
     * uncached disk walk all run before the first history write. A push landing
     * there marks the row « Ignorée », and the guarded claim is what refuses to
     * overwrite it.
     *
     * The seam supplies only the timing a test cannot otherwise reach: the real
     * `claimPendingForBackup()` still decides, so what passes here is the
     * production `WHERE … AND status = 'pending'` rather than a stub of it.
     */
    public function testAnInstallSupersededDuringItsBackupPreparationStandsDown(): void
    {
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);

        $handler = new class (new UpdateHistoryRepository($this->pdo), $id) extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            public function __construct(private UpdateHistoryRepository $repo, private int $rowId)
            {
            }

            protected function probeArtifactStatus(string $url): ?int
            {
                return 200;
            }

            protected function attemptDownload(string $url, string $destPath): array
            {
                file_put_contents($destPath, 'ceci n\'est pas une archive');

                return [true, 200, ''];
            }

            protected function claimForBackup(UpdateHistoryRepository $updateHistory, int $historyId): bool
            {
                // The push lands HERE: after the artifact re-read, before the
                // first write. Then the real claim runs and must refuse.
                $this->repo->markSkipped($this->rowId, 'Installation remplacée : un push plus récent.');

                return parent::claimForBackup($updateHistory, $historyId);
            }
        };

        $handler->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() + 600,
            'reference' => 'push_install',
        ], $this->context);

        $this->assertSame(
            'skipped',
            $this->updateHistoryRepository->findById($id)->status,
            'the install overwrote the « Ignorée » a newer push had just written'
        );
        $this->assertNull(
            $this->updateHistoryRepository->findById($id)->backupId,
            'a superseded install went on to take a safety backup'
        );
    }

    /**
     * A handler whose artifact probe has the side effect a newer push would
     * have: it marks this install « Ignorée », exactly as
     * `GitHubWebhookService::supersedeQueuedInstall()` does, while the handler
     * is between its own status guard and its decision to retry or install.
     * That is the window #689 is about, and the only way to be inside it.
     */
    private function handlerSupersededMidProbe(int $historyId, ?int $status): InstallUpdateHandler
    {
        return new class ($status, new UpdateHistoryRepository($this->pdo), $historyId) extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            public function __construct(
                private ?int $probeStatus,
                private UpdateHistoryRepository $history,
                private int $historyId
            ) {
            }

            protected function probeArtifactStatus(string $url): ?int
            {
                $this->history->markSkipped($this->historyId, 'Installation remplacée : un push plus récent.');

                return $this->probeStatus;
            }
        };
    }

    /**
     * A stable-release install — and any task queued before this field
     * existed — carries no deadline, and must never be probed or delayed:
     * its artifact was published before the install was ever scheduled.
     */
    public function testAnInstallWithNoDeadlineIsNeverMadeToWait(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);

        // A probe answering 404 would reschedule if it were consulted.
        $this->handlerProbing(404)->handle(
            ['history_id' => $id, 'download_url' => self::ARTIFACT_URL],
            $this->context
        );

        $this->assertSame('failed', $this->updateHistoryRepository->findById($id)->status);
        $this->assertCount(0, (new SchedulerRepository($this->pdo))->findByModuleAndTaskKey('core', 'install_update', 10));
    }

    /**
     * The artifact is unpacked over the live PHP tree, so download() refuses
     * any non-GitHub URL before the first byte is fetched — the outermost
     * layer of the H1 self-update integrity fix. Tested via reflection since
     * the guard throws immediately (no network), well before the retry loop.
     */
    /**
     * The rollback that actually worked is the one nobody could diagnose.
     * `markRolledBack()` writes a deliberately vague user-facing string
     * (UserFacingMessage's rule: no class name, no file path, no library
     * text on a page) promising the detail is in the event journal — and
     * the journal entry did not carry it. Six identical production
     * rollbacks on scoutmagic.be were readable only by reasoning about the
     * diff, because `Error: Unknown named parameter $backupCreated`
     * existed in no record at all: not the journal, not update_history,
     * and not the server log, since the handler catches the throwable.
     *
     * So this asserts the promise rather than the wording: the message,
     * the class and the throw site are all in the entry, and none of them
     * leaks into what the page shows.
     */
    public function testASuccessfulRollbackJournalsTheErrorThatCausedIt(): void
    {
        $historyId = $this->updateHistoryRepository->create('dev-8e3b6c1', 'dev-63afd86', false, $this->userId);
        $history = $this->updateHistoryRepository->findById($historyId);
        $this->assertNotNull($history);

        // The restore itself must SUCCEED: the entry under test is the one
        // written after it, and a failing restore takes the other branch.
        $backupService = $this->createMock(BackupService::class);
        $backupService->expects($this->once())->method('restoreDatabase');
        $backupService->expects($this->once())->method('restoreFiles');

        $error = new \Error('Unknown named parameter $backupCreated');

        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'rollbackToSafetyBackup');
        $method->setAccessible(true);
        $method->invoke(
            $this->handler,
            $historyId,
            $history,
            $this->context,
            $this->updateHistoryRepository,
            $backupService,
            $this->storagePath . '/dump.sql',
            $this->storagePath . '/files.zip',
            null,
            $error,
            0
        );

        $row = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'update_rolled_back' ORDER BY id DESC LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'a completed rollback must be journaled');

        $context = json_decode((string) $row['context'], true);
        $this->assertSame('dev-8e3b6c1', $context['version_from']);
        $this->assertSame('dev-63afd86', $context['version_to']);
        $this->assertSame('Unknown named parameter $backupCreated', $context['error']);
        $this->assertSame('Error', $context['error_class']);
        $this->assertStringStartsWith('InstallUpdateHandlerTest.php:', $context['error_at']);
    }

    /**
     * The counterpart, and the reason the detail goes in the journal and
     * not in `markRolledBack()`: that string is rendered as a title=""
     * tooltip on Configuration > Maintenance, so it must stay free of the
     * exception's own text.
     */
    /**
     * The safety copy is encrypted since IT-03b (issue #619): the rollback
     * hands its password to restoreFiles(), or it could not open it.
     */
    public function testTheRollbackOpensTheSafetyCopyWithItsPassword(): void
    {
        $historyId = $this->updateHistoryRepository->create('dev-8e3b6c1', 'dev-63afd86', false, $this->userId);
        $history = $this->updateHistoryRepository->findById($historyId);
        $this->assertNotNull($history);

        $backupService = $this->createMock(BackupService::class);
        $backupService->expects($this->once())
            ->method('restoreFiles')
            ->with($this->storagePath . '/files.zip', 'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678');

        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'rollbackToSafetyBackup');
        $method->invoke(
            $this->handler,
            $historyId,
            $history,
            $this->context,
            $this->updateHistoryRepository,
            $backupService,
            $this->storagePath . '/dump.sql',
            $this->storagePath . '/files.zip',
            'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678',
            new \RuntimeException('install failed'),
            0
        );
    }

    public function testTheDetailStaysOutOfWhatTheMaintenancePageShows(): void
    {
        $historyId = $this->updateHistoryRepository->create('dev-8e3b6c1', 'dev-63afd86', false, $this->userId);
        $history = $this->updateHistoryRepository->findById($historyId);
        $this->assertNotNull($history);

        $backupService = $this->createStub(BackupService::class);

        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'rollbackToSafetyBackup');
        $method->setAccessible(true);
        $method->invoke(
            $this->handler,
            $historyId,
            $history,
            $this->context,
            $this->updateHistoryRepository,
            $backupService,
            $this->storagePath . '/dump.sql',
            $this->storagePath . '/files.zip',
            null,
            new \Error('Unknown named parameter $backupCreated'),
            0
        );

        $after = $this->updateHistoryRepository->findById($historyId);
        $this->assertNotNull($after);
        $this->assertSame('rolled_back', $after->status);
        $this->assertStringNotContainsString('backupCreated', (string) $after->errorMessage);
        $this->assertStringContainsString('journal des événements', (string) $after->errorMessage);
    }

    /**
     * Issue #1261: the address is bound to the release the history row
     * announces. The asset of an OLDER release of the very same repository —
     * a genuine address, on GitHub, of the configured repository — is refused
     * before any work is done, exactly like a foreign one.
     */
    public function testHandleRefusesTheAssetOfAnotherReleaseOfTheConfiguredRepository(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '2.0.0', false, $this->userId);

        $probing = new class extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            public int $probes = 0;

            protected function probeArtifactStatus(string $url): ?int
            {
                $this->probes++;

                return 200;
            }
        };
        $probing->handle(
            [
                'history_id' => $id,
                'download_url' => 'https://github.com/owner/repo/releases/download/v1.0.5/scoutmagic.zip',
                'wait_for_artifact_until' => time() + 600,
            ],
            $this->context
        );

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history->status);
        $this->assertStringContainsString('dépôt configuré', (string) $history->errorMessage);
        $this->assertSame(0, $probing->probes);
        $this->assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'update_failed' AND level = 'security'"
            )->fetchColumn()
        );
    }

    /**
     * @return array<string, array{string, string, bool}> version announced, URL, accepted
     */
    public static function announcedVersionsAndAddresses(): array
    {
        $asset = 'https://github.com/owner/repo/releases/download/';

        return [
            'its own tag, v-prefixed' => ['2.0.0', $asset . 'v2.0.0/x.zip', true],
            'its own tag, bare' => ['2.0.0', $asset . '2.0.0/x.zip', true],
            'its own tag, upper-case V' => ['2.0.0', $asset . 'V2.0.0/x.zip', true],
            'the version written with a v' => ['v2.0.0', $asset . 'v2.0.0/x.zip', true],
            'another release' => ['2.0.0', $asset . 'v1.0.0/x.zip', false],
            'a development build, rolling release' => ['dev-a1b2c3d', $asset . 'dev-latest/x.zip', true],
            'a development build, foreign repository' => [
                'dev-a1b2c3d',
                'https://github.com/other/depot/releases/download/dev-latest/x.zip',
                false,
            ],
            'a release announced as a development build' => ['2.0.0', $asset . 'dev-latest/x.zip', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('announcedVersionsAndAddresses')]
    public function testDownloadAcceptsOnlyTheAssetOfTheAnnouncedVersion(
        string $versionTo,
        string $url,
        bool $accepted
    ): void {
        $handler = new class extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            protected function attemptDownload(string $url, string $destPath): array
            {
                return [true, 200, ''];
            }
        };
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'download');
        $method->setAccessible(true);

        if (!$accepted) {
            $this->expectException(UpdateException::class);
            $this->expectExceptionMessage('dépôt configuré');
        }
        $method->invoke($handler, $url, $this->storagePath . '/temp/a.zip', $this->context, $versionTo);
        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{string, string, string, bool}> VERSION in the archive, announced, source type, refused
     */
    public static function archiveVersions(): array
    {
        return [
            'the announced release' => ['2.0.0', '2.0.0', 'release', false],
            'announced with a v' => ['2.0.0', 'v2.0.0', 'release', false],
            'an older release under a newer number' => ['1.0.5', '2.0.0', 'release', true],
            'an archive without a VERSION' => ['', '2.0.0', 'release', true],
            'a development build is not compared' => ['1.0.5', 'dev-a1b2c3d', 'release', false],
            'a branch archive is not compared' => ['1.0.5', '2.0.0', 'branch', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('archiveVersions')]
    public function testAnArchiveThatIsNotTheAnnouncedReleaseIsRefusedBeforeInstalling(
        string $contained,
        string $announced,
        string $sourceType,
        bool $refused
    ): void {
        $root = $this->storagePath . '/extracted_' . uniqid();
        mkdir($root, 0755, true);
        if ($contained !== '') {
            file_put_contents($root . '/VERSION', $contained . "\n");
        }
        $id = $this->updateHistoryRepository->create('1.0.0', $announced, false, $this->userId);
        $history = $this->updateHistoryRepository->findById($id);
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'assertArchiveIsTheAnnouncedRelease');
        $method->setAccessible(true);

        if ($refused) {
            $this->expectException(UpdateException::class);
            $this->expectExceptionMessage('ne correspond pas à la version annoncée');
        }
        try {
            $method->invoke($this->handler, $root, $sourceType, $history, $this->context);
            $this->addToAssertionCount(1);
        } finally {
            $logged = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'update_failed' AND level = 'security'"
            )->fetchColumn();
            $this->assertSame($refused ? 1 : 0, $logged);
        }
    }

    /**
     * Issue #1938 — runs the manifest step and the copy exactly as handle()
     * chains them, on a throwaway live tree and a throwaway archive.
     *
     * @param array<string, string> $live files of the installed version
     * @param array<string, string>|null $archive files of the new version; null manifest = none shipped
     * @param array<string, string> $operatorFiles written to the live tree AFTER its manifest, so in none
     * @return string the live root
     */
    private function updateTreeWith(array $live, ?array $archive, bool $liveHasManifest, string $sourceType = 'release', array $operatorFiles = []): string
    {
        $base = sys_get_temp_dir() . '/manifest_update_' . uniqid();
        $src = $base . '/src';
        $dest = $base . '/live';
        foreach ([[$live, $dest], [$archive ?? [], $src]] as [$files, $root]) {
            foreach ($files as $path => $content) {
                @mkdir(dirname($root . '/' . $path), 0755, true);
                file_put_contents($root . '/' . $path, $content);
            }
        }
        @mkdir($src, 0755, true);
        if ($liveHasManifest) {
            \Core\Maintenance\FileManifest::write(
                $dest,
                \Core\Maintenance\FileManifest::serialize(\Core\Maintenance\FileManifest::build($dest))
            );
        }
        foreach ($operatorFiles as $path => $content) {
            @mkdir(dirname($dest . '/' . $path), 0755, true);
            file_put_contents($dest . '/' . $path, $content);
        }
        if ($archive !== null && $sourceType === 'release') {
            \Core\Maintenance\FileManifest::write(
                $src,
                \Core\Maintenance\FileManifest::serialize(\Core\Maintenance\FileManifest::build($src))
            );
        }
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);
        $history = $this->updateHistoryRepository->findById($id);

        $prepare = new \ReflectionMethod(InstallUpdateHandler::class, 'prepareFileManifest');
        $prepare->setAccessible(true);
        $install = new \ReflectionMethod(InstallUpdateHandler::class, 'installFiles');
        $install->setAccessible(true);
        $obsolete = $prepare->invoke($this->handler, $src, $dest, $sourceType, $history, $this->context);
        $install->invoke($this->handler, $src, $dest);
        \Core\Maintenance\FileManifest::prune($dest, $obsolete);

        return $dest;
    }

    public function testAnUpdateDeletesTheFilesAndModulesTheNewVersionNoLongerShips(): void
    {
        $dest = $this->updateTreeWith(
            [
                'core/App.php' => 'old',
                'public/legacy.php' => 'x',
                'modules/gone/module.json' => '{}',
                'modules/gone/schema.sql' => 'CREATE TABLE gone (id INT);',
                'storage/keys/master.key' => 'secret',
            ],
            ['core/App.php' => 'new'],
            true
        );

        $this->assertSame('new', file_get_contents($dest . '/core/App.php'));
        $this->assertFileDoesNotExist($dest . '/public/legacy.php');
        $this->assertDirectoryDoesNotExist($dest . '/modules/gone');
        $this->assertFileExists($dest . '/storage/keys/master.key');
    }

    /**
     * The helper above chains the steps by hand; this pins that handle()
     * chains them the same way — verified before the copy, pruned after it.
     */
    public function testHandleVerifiesTheManifestBeforeTheCopyAndPrunesAfterIt(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/core/Maintenance/Task/InstallUpdateHandler.php');
        $prepare = strpos($source, '$this->prepareFileManifest(');
        $copy = strpos($source, '$this->installFiles($sourceRoot');
        $prune = strpos($source, 'FileManifest::prune($basePath');

        $this->assertNotFalse($prepare);
        $this->assertTrue($prepare < $copy && $copy < $prune, 'verify, then copy, then prune');
    }

    public function testAnOperatorsOwnFileIsNeverDeletedByAnUpdate(): void
    {
        $dest = $this->updateTreeWith(
            ['core/App.php' => 'old', 'public/legacy.php' => 'x'],
            ['core/App.php' => 'new'],
            true,
            'release',
            ['public/operator.txt' => 'mine']
        );

        $this->assertFileDoesNotExist($dest . '/public/legacy.php');
        $this->assertSame('mine', file_get_contents($dest . '/public/operator.txt'));
    }

    public function testTheFirstUpdateToAManifestVersionDeletesNothing(): void
    {
        $dest = $this->updateTreeWith(['core/App.php' => 'old', 'public/legacy.php' => 'x'], ['core/App.php' => 'new'], false);

        $this->assertFileExists($dest . '/public/legacy.php');
    }

    /** The first update to a version that ships a manifest: nothing to compare, nothing deleted. */
    public function testAnArchiveWithoutAManifestOnASiteWithoutOneDeletesNothing(): void
    {
        $dest = $this->updateTreeWith(['core/App.php' => 'old', 'public/legacy.php' => 'x'], null, false);

        $this->assertFileExists($dest . '/public/legacy.php');
    }

    /**
     * Issue #2044: once the installed version has a manifest, every later
     * one does — an archive without one, or with one that does not parse,
     * is refused before anything is copied, with a `security` line.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('manifestsThatAreNotOne')]
    public function testAnArchiveWithoutAReadableManifestIsRefusedOnASiteThatHasOne(?string $manifest): void
    {
        $base = sys_get_temp_dir() . '/manifest_missing_' . uniqid();
        mkdir($base . '/src/core', 0755, true);
        mkdir($base . '/live/core', 0755, true);
        file_put_contents($base . '/live/core/App.php', 'old');
        \Core\Maintenance\FileManifest::write(
            $base . '/live',
            \Core\Maintenance\FileManifest::serialize(\Core\Maintenance\FileManifest::build($base . '/live'))
        );
        file_put_contents($base . '/src/core/App.php', 'new');
        if ($manifest !== null) {
            file_put_contents($base . '/src/' . \Core\Maintenance\FileManifest::PATH, $manifest);
        }
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);
        $history = $this->updateHistoryRepository->findById($id);
        $prepare = new \ReflectionMethod(InstallUpdateHandler::class, 'prepareFileManifest');

        try {
            $prepare->invoke($this->handler, $base . '/src', $base . '/live', 'release', $history, $this->context);
            $this->fail('An archive without a readable manifest must be refused.');
        } catch (\Core\Maintenance\UpdateRefusedException $e) {
            $this->assertStringContainsString('liste de fichiers lisible', $e->getMessage());
        }

        $this->assertSame('old', file_get_contents($base . '/live/core/App.php'));
        $this->assertSame(1, $this->securityRefusalLines());
    }

    /** @return array<string, array{?string}> */
    public static function manifestsThatAreNotOne(): array
    {
        return [
            'no manifest' => [null],
            'one illegible line' => ["scoutmagic-files-v1\nnot a manifest line\n"],
            'no header' => ["0000000000000000000000000000000000000000000000000000000000000000  core/App.php\n"],
        ];
    }

    public function testADevelopmentBranchArchiveGetsAManifestGeneratedFromItself(): void
    {
        $dest = $this->updateTreeWith(
            ['core/App.php' => 'old', 'public/legacy.php' => 'x'],
            ['core/App.php' => 'new'],
            true,
            'branch'
        );

        $this->assertFileDoesNotExist($dest . '/public/legacy.php');
        $this->assertSame(['core/App.php'], array_keys(\Core\Maintenance\FileManifest::read($dest) ?? []));
    }

    public function testAnArchiveThatDoesNotMatchItsManifestIsRefusedBeforeAnythingIsCopied(): void
    {
        $base = sys_get_temp_dir() . '/manifest_tampered_' . uniqid();
        mkdir($base . '/src/core', 0755, true);
        mkdir($base . '/live/core', 0755, true);
        file_put_contents($base . '/live/core/App.php', 'old');
        file_put_contents($base . '/src/core/App.php', 'new');
        \Core\Maintenance\FileManifest::write(
            $base . '/src',
            \Core\Maintenance\FileManifest::serialize(\Core\Maintenance\FileManifest::build($base . '/src'))
        );
        file_put_contents($base . '/src/core/App.php', 'tampered');
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);
        $history = $this->updateHistoryRepository->findById($id);
        $prepare = new \ReflectionMethod(InstallUpdateHandler::class, 'prepareFileManifest');
        $prepare->setAccessible(true);

        try {
            $prepare->invoke($this->handler, $base . '/src', $base . '/live', 'release', $history, $this->context);
            $this->fail('A tampered archive must be refused.');
        } catch (\Core\Maintenance\UpdateRefusedException $e) {
            $this->assertStringContainsString('incomplète ou altérée', $e->getMessage());
        }

        $this->assertSame('old', file_get_contents($base . '/live/core/App.php'));
        $logged = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'update_failed' AND level = 'security'"
        )->fetchColumn();
        $this->assertSame(1, $logged);
    }

    /**
     * Issue #1271: an update gives a layout-B site's root `.htaccess` the
     * rules of the new release, and says so — and a site whose file cannot
     * be edited is told in the journal, never failed.
     */
    public function testAnUpdateRefreshesTheRootHtaccessOfALayoutBSiteAndJournalsIt(): void
    {
        $root = sys_get_temp_dir() . '/install_update_htaccess_' . uniqid();
        mkdir($root . '/public', 0755, true);
        mkdir($root . '/storage', 0755, true);
        file_put_contents($root . '/index.php', "<?php // stub\n");
        file_put_contents($root . '/public/index.php', "<?php // front controller\n");
        file_put_contents(
            $root . '/.htaccess',
            "RewriteEngine On\n" . \Core\Maintenance\RootHtaccessUpgrader::PREVIOUS_DIRECTORY_RULE . "\n"
        );
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);
        $history = $this->updateHistoryRepository->findById($id);
        $context = new TaskContext(
            $this->context->connection,
            $this->context->encryption,
            $this->context->mailService,
            $this->context->journal,
            $this->context->settings,
            $this->context->userAccounts,
            $root . '/storage'
        );
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'refreshRootHtaccess');
        $method->setAccessible(true);

        try {
            $method->invoke($this->handler, $root, $context, $history);

            $this->assertStringContainsString(
                \Core\Maintenance\RootHtaccessUpgrader::DIRECTORY_RULE,
                (string) file_get_contents($root . '/.htaccess')
            );
            $line = $this->pdo->query(
                "SELECT level FROM event_log WHERE event_type = 'update_htaccess_upgraded'"
            )->fetchColumn();
            $this->assertSame('info', $line);

            // Edited by hand into something unrecognisable: untouched, and a warning says what to do.
            file_put_contents($root . '/.htaccess', "RewriteEngine On\n");
            $method->invoke($this->handler, $root, $context, $history);
            $this->assertSame("RewriteEngine On\n", (string) file_get_contents($root . '/.htaccess'));
            $this->assertSame(
                'warning',
                $this->pdo->query(
                    "SELECT level FROM event_log WHERE event_type = 'update_htaccess_unrecognised'"
                )->fetchColumn()
            );
        } finally {
            @unlink($root . '/.htaccess');
            @unlink($root . '/index.php');
            @unlink($root . '/public/index.php');
            @rmdir($root . '/public');
            @rmdir($root . '/storage');
            @rmdir($root);
        }
    }

    public function testAnUpdateOfALayoutASiteWritesNothingToTheJournalAboutTheHtaccess(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);
        $history = $this->updateHistoryRepository->findById($id);
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'refreshRootHtaccess');
        $method->setAccessible(true);

        $method->invoke($this->handler, $this->storagePath, $this->context, $history);

        $logged = $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type LIKE 'update_htaccess_%'");
        $this->assertSame(0, (int) $logged->fetchColumn());
    }

    /**
     * Issue #2139: the export an earlier restore left at the root of the
     * site goes with the update that brings the fix, and the journal says
     * so; a file of that name the site did not write stays.
     */
    public function testAnUpdateRemovesTheExportAnEarlierRestoreLeftAtTheRoot(): void
    {
        $root = sys_get_temp_dir() . '/install_update_leftover_' . uniqid();
        mkdir($root);
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'removeLeftoverDatabaseDump');

        try {
            file_put_contents($root . '/database.sql', "-- written by hand\n");
            $method->invoke($this->handler, $root, $this->context);
            $this->assertFileExists($root . '/database.sql');

            file_put_contents($root . '/database.sql', \Core\Maintenance\LeftoverDatabaseDump::HEADER . "\n--\n");
            $method->invoke($this->handler, $root, $this->context);

            $this->assertFileDoesNotExist($root . '/database.sql');
            $this->assertSame(
                'security',
                $this->pdo->query(
                    "SELECT level FROM event_log WHERE event_type = 'leftover_database_dump_removed'"
                )->fetchColumn()
            );
        } finally {
            @unlink($root . '/database.sql');
            @rmdir($root);
        }
    }

    public function testDownloadRefusesANonGitHubUrlBeforeFetching(): void
    {
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'download');
        $method->setAccessible(true);

        $dest = $this->storagePath . '/temp/should_never_be_written.zip';

        // The specific "refused" message (not a generic download failure)
        // proves the URL was rejected up front rather than merely failing to
        // connect after the retry window.
        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('URL de mise à jour refusée');
        try {
            $method->invoke($this->handler, 'https://evil.example/artifact.zip', $dest, $this->context, '1.1.0');
        } finally {
            $this->assertFileDoesNotExist($dest, 'a refused URL must never write the destination file');
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function downloadUrlsOfAnotherRepository(): array
    {
        return [
            'release asset' => ['https://github.com/other/depot/releases/download/v9.9.9/x.zip'],
            'zipball' => ['https://api.github.com/repos/other/depot/zipball/v9.9.9'],
            'archive' => ['https://codeload.github.com/other/depot/zip/refs/heads/main'],
        ];
    }

    /**
     * An URL cached before the repository check existed (or written by any
     * other path) is re-checked at the moment it would be fetched: a GitHub
     * URL of a repository this site is not configured to update from is
     * refused before the first byte, whatever put it there.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('downloadUrlsOfAnotherRepository')]
    public function testDownloadRefusesAGitHubUrlOfAnotherRepositoryBeforeFetching(string $url): void
    {
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'download');
        $method->setAccessible(true);
        $dest = $this->storagePath . '/temp/should_never_be_written.zip';

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('dépôt configuré');
        try {
            $method->invoke($this->handler, $url, $dest, $this->context, '1.1.0');
        } finally {
            $this->assertFileDoesNotExist($dest);
        }
    }

    public function testDownloadRefusesEveryUrlWhenNoRepositoryIsConfigured(): void
    {
        $this->context->settings->set('update_github_owner', '');
        $this->context->settings->set('update_github_repo', '');
        $this->context->settings->clearCache();

        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'download');
        $method->setAccessible(true);

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('dépôt configuré');
        $method->invoke(
            $this->handler,
            'https://github.com/owner/repo/releases/download/v1/x.zip',
            $this->storagePath . '/temp/never.zip',
            $this->context,
            '1'
        );
    }

    public function testDownloadAcceptsTheConfiguredRepositoryPastTheUrlCheck(): void
    {
        $handler = new class extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            protected function attemptDownload(string $url, string $destPath): array
            {
                return [true, 200, ''];
            }
        };
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'download');
        $method->setAccessible(true);

        // Returns normally: the URL is the configured repository's, and the
        // (stubbed) transport succeeds.
        $method->invoke(
            $handler,
            'https://github.com/owner/repo/releases/download/v1/x.zip',
            $this->storagePath . '/temp/ok.zip',
            $this->context,
            '1'
        );
        $this->addToAssertionCount(1);
    }

    /**
     * A GitHub download legitimately redirects across GitHub's own hosts, but
     * every hop is re-validated: a redirect (or an initial URL) pointing off
     * GitHub aborts the attempt instead of being followed. attemptDownload()
     * checks the allowlist as the first thing in its per-hop loop, so a
     * non-GitHub URL returns the refusal reason without any network call.
     */
    public function testAttemptDownloadRefusesAHopToANonGitHubHost(): void
    {
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'attemptDownload');
        $method->setAccessible(true);

        [$ok, $status, $reason] = $method->invoke(
            $this->handler,
            'https://evil.example/artifact.zip',
            $this->storagePath . '/temp/never.zip'
        );

        $this->assertFalse($ok);
        $this->assertNull($status);
        $this->assertSame('redirection hors GitHub refusée', $reason);
    }

    public function testParseLocationHeaderReturnsTheLastLocationCaseInsensitively(): void
    {
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'parseLocationHeader');
        $method->setAccessible(true);

        $this->assertSame(
            'https://codeload.github.com/owner/repo/zip/refs/tags/v1.2.3',
            $method->invoke($this->handler, [
                'HTTP/1.1 302 Found',
                'Location: https://example.invalid/first',
                'LOCATION: https://codeload.github.com/owner/repo/zip/refs/tags/v1.2.3',
            ])
        );
        $this->assertNull($method->invoke($this->handler, ['HTTP/1.1 200 OK']));
        $this->assertNull($method->invoke($this->handler, null));
    }

    /**
     * The actual behavior guaranteed by source_type "branch" — resolving
     * GitHub's single wrapping "{owner}-{repo}-{sha}/" directory before
     * installFiles() runs — is pure filesystem logic with no DB/network
     * dependency, so it's tested directly here rather than through the
     * full handle() pipeline (which this test class's own fake-DB-creds
     * constraint can't reach past the safety-backup step — see above).
     */
    private function invokeResolveBranchArchiveRoot(string $extractedDir): string
    {
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'resolveBranchArchiveRoot');
        $method->setAccessible(true);

        return $method->invoke($this->handler, $extractedDir);
    }

    public function testResolveBranchArchiveRootDescendsIntoTheSingleWrappingDirectory(): void
    {
        $extractedDir = $this->storagePath . '/extracted_wrapped';
        $wrapped = $extractedDir . '/owner-repo-a1b2c3d';
        mkdir($wrapped, 0755, true);
        file_put_contents($wrapped . '/composer.json', '{}');

        $root = $this->invokeResolveBranchArchiveRoot($extractedDir);

        $this->assertSame($wrapped, $root);
    }

    public function testResolveBranchArchiveRootLeavesAFlatArchiveUnchanged(): void
    {
        $extractedDir = $this->storagePath . '/extracted_flat';
        mkdir($extractedDir, 0755, true);
        mkdir($extractedDir . '/core', 0755, true);
        mkdir($extractedDir . '/modules', 0755, true);
        file_put_contents($extractedDir . '/composer.json', '{}');

        $root = $this->invokeResolveBranchArchiveRoot($extractedDir);

        $this->assertSame($extractedDir, $root);
    }

    public function testResolveBranchArchiveRootLeavesASingleTopLevelFileUnchanged(): void
    {
        // A single top-level entry that is a FILE (not a directory) must
        // never be treated as a wrapping directory.
        $extractedDir = $this->storagePath . '/extracted_single_file';
        mkdir($extractedDir, 0755, true);
        file_put_contents($extractedDir . '/README.md', 'hello');

        $root = $this->invokeResolveBranchArchiveRoot($extractedDir);

        $this->assertSame($extractedDir, $root);
    }

    /**
     * Same "pure filesystem logic, tested directly via reflection" pattern
     * as resolveBranchArchiveRoot() above — the full pipeline can't reach
     * this step either (fake DB creds fail the safety-backup step first).
     */
    private function invokeClearCompiledTemplateCache(string $storagePath): void
    {
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'clearCompiledTemplateCache');
        $method->setAccessible(true);

        $method->invoke($this->handler, $storagePath);
    }

    public function testClearCompiledTemplateCacheRemovesTheTwigCacheDirectory(): void
    {
        $cacheDir = $this->storagePath . '/temp/twig_cache';
        mkdir($cacheDir, 0755, true);
        file_put_contents($cacheDir . '/abcdef1234.php', '<?php // pre-update compiled template');

        $this->invokeClearCompiledTemplateCache($this->storagePath);

        $this->assertDirectoryDoesNotExist($cacheDir);
    }

    public function testClearCompiledTemplateCacheWipesEveryVersionSubdirectoryUnconditionally(): void
    {
        // Core\View\TwigFactory namespaces its cache by installed version
        // (storage/temp/twig_cache/{version}) — a stable release directory
        // and a development-mode "dev-{sha}" one can legitimately coexist
        // (e.g. someone switched auto_update_level back and forth). The
        // clear must not be scoped to "whichever version we're installing
        // right now": it sweeps the whole tree, so nothing accumulates and
        // a re-install of the exact same version is never served leftover
        // compiled output from a previous, possibly-interrupted attempt.
        $cacheRoot = $this->storagePath . '/temp/twig_cache';
        mkdir($cacheRoot . '/1.0.22', 0755, true);
        mkdir($cacheRoot . '/dev-a1b2c3d', 0755, true);
        file_put_contents($cacheRoot . '/1.0.22/abcdef1234.php', '<?php // stable release, compiled');
        file_put_contents($cacheRoot . '/dev-a1b2c3d/1234abcdef.php', '<?php // dev build, compiled');

        $this->invokeClearCompiledTemplateCache($this->storagePath);

        $this->assertDirectoryDoesNotExist($cacheRoot);
    }

    public function testClearCompiledTemplateCacheHasNoSourceTypeOrVersionParameter(): void
    {
        // Structural guarantee behind "even for a development commit
        // install": the method has no way to special-case source_type
        // ('release' vs 'branch') or compare versions, because it isn't
        // given either — handle() calls it identically on both paths.
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'clearCompiledTemplateCache');

        $this->assertCount(1, $method->getParameters());
        $this->assertSame('storagePath', $method->getParameters()[0]->getName());
    }

    public function testClearCompiledTemplateCacheIsANoOpWhenTheCacheDirDoesNotExistYet(): void
    {
        // A fresh install (or a storage/temp already cleared) has no
        // twig_cache directory at all — must not throw.
        $this->invokeClearCompiledTemplateCache($this->storagePath);
        $this->addToAssertionCount(1);
    }

    /**
     * Same reflection pattern as the two groups above — installFiles() and
     * its copyRecursive() are pure filesystem logic the full pipeline
     * can't reach here (the safety-backup step fails first on fake DB
     * credentials).
     */
    private function invokeInstallFiles(string $sourceDir, string $destDir): void
    {
        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'installFiles');
        $method->setAccessible(true);

        $method->invoke($this->handler, $sourceDir, $destDir);
    }

    public function testInstallFilesCopiesTheWholeTreeExceptStorageAndVersion(): void
    {
        $source = $this->storagePath . '/src';
        $dest = $this->storagePath . '/dest';
        mkdir($source . '/core/View', 0755, true);
        mkdir($source . '/storage', 0755, true);
        mkdir($dest, 0755, true);
        file_put_contents($source . '/core/View/TwigFactory.php', '<?php // new');
        file_put_contents($source . '/VERSION', '9.9.9');
        file_put_contents($source . '/storage/keep.txt', 'live data');

        $this->invokeInstallFiles($source, $dest);

        $this->assertSame('<?php // new', file_get_contents($dest . '/core/View/TwigFactory.php'));
        $this->assertFileDoesNotExist($dest . '/VERSION', 'VERSION is written separately, once the rest succeeded');
        $this->assertFileDoesNotExist($dest . '/storage/keep.txt', 'storage/ holds live data an update never touches');
    }

    public function testInstallFilesThrowsWhenAFileCannotBeWritten(): void
    {
        // The regression this guards: copy()'s return value used to be
        // discarded, so one unwritable file was skipped silently, the
        // install "succeeded", nothing rolled back, and VERSION was
        // written over a half-updated tree — which took the Maintenance
        // page down with "Unknown 'markdown' filter" (new template
        // installed, previous TwigFactory left behind).
        $source = $this->storagePath . '/src';
        $dest = $this->storagePath . '/dest';
        mkdir($source . '/core', 0755, true);
        mkdir($dest, 0755, true);
        file_put_contents($source . '/core/TwigFactory.php', '<?php // new');
        // Destination parent is a regular file, so copy() into it fails —
        // a failure mode that holds even when the test runs as root, which
        // a chmod-based one would not.
        file_put_contents($dest . '/core', 'not a directory');

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('partiellement appliquée');

        $this->invokeInstallFiles($source, $dest);
    }

    public function testInstallFilesStopsAtTheFirstFailureInsteadOfContinuingSilently(): void
    {
        $source = $this->storagePath . '/src';
        $dest = $this->storagePath . '/dest';
        mkdir($source, 0755, true);
        mkdir($dest, 0755, true);
        file_put_contents($source . '/a.php', '<?php // a');
        mkdir($source . '/b', 0755, true);
        file_put_contents($source . '/b/inner.php', '<?php // inner');
        // Blocks the b/ directory from being created at the destination.
        file_put_contents($dest . '/b', 'not a directory');

        try {
            $this->invokeInstallFiles($source, $dest);
            $this->fail('installFiles() should have thrown on the unwritable directory');
        } catch (UpdateException $e) {
            $this->assertStringContainsString('partiellement appliquée', $e->getMessage());
        }

        // The throw is what hands control to rollbackToSafetyBackup(); the
        // point is that it happens at all, not that nothing was copied
        // before it (scandir order decides that).
        $this->assertFileDoesNotExist($dest . '/b/inner.php');
    }

    // ── What the admin is told, and what they are not ───────────────────

    public function testTheFailureNamesTheFileRelativeToTheInstallRoot(): void
    {
        // Naming the file is the whole point: an interrupted update with
        // no file in it leaves the admin with a broken site and nowhere to
        // start. Naming the absolute path was the reason it could not be
        // shown to them — that prefix is the hosting account, and often a
        // customer id above it.
        $source = $this->storagePath . '/src';
        $dest = $this->storagePath . '/dest';
        mkdir($source . '/core/View', 0755, true);
        mkdir($dest . '/core', 0755, true);
        file_put_contents($source . '/core/View/TwigFactory.php', '<?php // new');
        // Blocks core/View specifically, so the message has a path with
        // more than one segment in it to get right.
        file_put_contents($dest . '/core/View', 'not a directory');

        try {
            $this->invokeInstallFiles($source, $dest);
            $this->fail('installFiles() should have thrown');
        } catch (UpdateException $e) {
            $this->assertStringContainsString('core/View', $e->getMessage());
            $this->assertStringNotContainsString($dest, $e->getMessage());
            $this->assertStringNotContainsString($this->storagePath, $e->getMessage());
        }
    }

    public function testTheFailureIsWrittenForTheAdminWhoHasToFixIt(): void
    {
        $source = $this->storagePath . '/src';
        $dest = $this->storagePath . '/dest';
        mkdir($source . '/core', 0755, true);
        mkdir($dest, 0755, true);
        file_put_contents($source . '/core/Thing.php', '<?php');
        file_put_contents($dest . '/core', 'not a directory');

        try {
            $this->invokeInstallFiles($source, $dest);
            $this->fail('installFiles() should have thrown');
        } catch (UpdateException $e) {
            // French, whole sentences, and it says what to go and check —
            // which is what lets the class be a UserFacingException at
            // all (tests/Core/Exception/UserFacingExceptionInventoryTest).
            $this->assertStringContainsString("droits d'écriture", $e->getMessage());
            $this->assertStringContainsString('espace disque', $e->getMessage());
            // No raw PHP warning: error_get_last() at this point is not
            // reliably the warning from the suppressed call above it.
            $this->assertStringNotContainsString('mkdir(', $e->getMessage());
            $this->assertStringNotContainsString('Permission denied', $e->getMessage());
        }
    }

    /**
     * @return string[]
     */
    private function replacedPhpFiles(): array
    {
        $property = new \ReflectionProperty(InstallUpdateHandler::class, 'replacedPhpFiles');
        $property->setAccessible(true);

        /** @var string[] $value */
        $value = $property->getValue($this->handler);

        return $value;
    }

    /**
     * The list OPcache invalidation is driven from. Without it the handler
     * would have to evict the whole shared cache — impolite on hosting
     * where one pool serves several sites.
     */
    public function testInstallFilesRecordsEveryPhpFileItReplaced(): void
    {
        $source = $this->storagePath . '/src';
        $dest = $this->storagePath . '/dest';
        mkdir($source . '/core/Help', 0755, true);
        mkdir($source . '/modules/rental/help', 0755, true);
        mkdir($dest, 0755, true);
        file_put_contents($source . '/core/Help/HelpFrontMatterParser.php', '<?php // new');
        file_put_contents($source . '/modules/rental/help/gerer-les-locations.md', '---');
        file_put_contents($source . '/composer.json', '{}');

        $this->invokeInstallFiles($source, $dest);

        // Exactly the compiled-code files, and nothing else: the Markdown
        // topic and the JSON manifest are read from disk on every request
        // and were never compiled, so there is nothing to invalidate.
        $this->assertSame(
            [$dest . '/core/Help/HelpFrontMatterParser.php'],
            $this->replacedPhpFiles()
        );
    }

    /**
     * A resumed migration re-enters the handler without re-running the
     * copy. If the list survived from the previous attempt, that second
     * pass would invalidate paths it never touched.
     */
    public function testInstallFilesStartsItsListFreshOnEveryRun(): void
    {
        $source = $this->storagePath . '/src';
        $dest = $this->storagePath . '/dest';
        mkdir($source . '/core', 0755, true);
        mkdir($dest, 0755, true);
        file_put_contents($source . '/core/First.php', '<?php');

        $this->invokeInstallFiles($source, $dest);
        $this->assertCount(1, $this->replacedPhpFiles());

        unlink($source . '/core/First.php');
        file_put_contents($source . '/core/Second.php', '<?php');
        $this->invokeInstallFiles($source, $dest);

        $this->assertSame([$dest . '/core/Second.php'], $this->replacedPhpFiles());
    }

    /**
     * The regression this closes: for up to `opcache.revalidate_freq`
     * seconds after an update, PHP kept executing the previous version of
     * every class against the templates and help topics the same update
     * had just replaced — old Core\Help\HelpFrontMatterParser against a
     * new topic returned 500 on every route for 54 seconds on the real
     * site. The sweep must also survive a host with no OPcache at all,
     * which is why nothing here is allowed to throw.
     */
    public function testStaleCompiledCodeIsDroppedAndTheListReleased(): void
    {
        $source = $this->storagePath . '/src';
        $dest = $this->storagePath . '/dest';
        mkdir($source . '/core', 0755, true);
        mkdir($dest, 0755, true);
        file_put_contents($source . '/core/Thing.php', '<?php');

        $this->invokeInstallFiles($source, $dest);
        $this->assertNotEmpty($this->replacedPhpFiles());

        $method = new \ReflectionMethod(InstallUpdateHandler::class, 'dropStaleCompiledCode');
        $method->setAccessible(true);
        $method->invoke($this->handler);

        $this->assertSame([], $this->replacedPhpFiles(), 'the list is released once it has been acted on');
    }

    /**
     * A superadmin account plus a TaskContext whose NotificationService can
     * actually resolve roles — the shape a real install runs in, and the
     * only shape in which the automatic-update types' role_min means
     * anything (the shared context in setUp() has no RoleResolver, so it
     * degrades to "every recipient allowed").
     *
     * @return array{0: int, 1: TaskContext}
     */
    private function superadminAndRoleAwareContext(): array
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $email = 'super@test.example';
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_accounts (email_encrypted, email_blind_index, is_super_admin) VALUES (?, ?, 1)'
        );
        $stmt->execute([
            $encryption->encrypt($email, 'user_accounts.email'),
            $encryption->blindIndex($email, 'email'),
        ]);
        $superadminId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");

        $journalService = new JournalService(new JournalRepository($this->pdo));
        $userAccountRepository = new UserAccountRepository($this->pdo, $encryption);
        $settings = new SettingService(new SettingRepository($this->pdo));

        $context = new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            $journalService,
            $settings,
            $userAccountRepository,
            $this->storagePath,
            new NotificationService(
                new NotificationRepository($this->pdo, $encryption),
                new PushSubscriptionRepository($this->pdo, $encryption),
                new NotificationPreferenceRepository($this->pdo),
                $this->createStub(WebPush::class),
                $settings,
                $journalService,
                new SchedulerService(new SchedulerRepository($this->pdo)),
                $userAccountRepository,
                new RoleResolver(new MemberYearRepository($this->pdo), $encryption, $this->pdo),
                new ScoutYearService($this->pdo)
            )
        );

        return [$superadminId, $context];
    }

    /**
     * The bug this whole feature exists for: a dev build installed from a
     * push webhook has no requester, and used to notify nobody at all —
     * several could install overnight leaving nothing but journal entries.
     */
    public function testAnInstallNobodyRequestedNotifiesTheDeclaredAudience(): void
    {
        [$superadminId, $context] = $this->superadminAndRoleAwareContext();
        $id = $this->updateHistoryRepository->create('1.0.0', 'dev-a1b2c3d', false, null);

        $this->handler->handle(
            ['history_id' => $id, 'download_url' => self::ARTIFACT_URL, 'source_type' => 'branch'],
            $context
        );

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($superadminId);
        $this->assertCount(1, $notifications);
        $this->assertSame('core.update_failed', $notifications[0]->typeId);
        $this->assertSame('Échec de la mise à jour', $notifications[0]->title);
    }

    /**
     * **And the notification says the same thing as the history row**
     * (issue #683). The two texts are written in different places, one line
     * apart, and only the history one was covered — so the push notification
     * could have gone on telling a superadmin their build had failed long
     * after the tooltip stopped. A dev install from a push has no requester,
     * which is exactly when this notification is the only thing anybody
     * sees.
     */
    public function testTheFailureNotificationDoesNotBlameTheBuildEither(): void
    {
        [$superadminId, $context] = $this->superadminAndRoleAwareContext();
        $id = $this->updateHistoryRepository->create('dev-0000000', 'dev-a1b2c3d', false, null);

        $this->handlerProbing(404)->handle([
            'history_id' => $id,
            'download_url' => self::DEV_ARTIFACT_URL,
            'source_type' => 'release',
            'wait_for_artifact_until' => time() - 1,
            'reference' => 'push_install',
        ], $context);

        $notifications = (new NotificationRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        ))->findByUserAccountId($superadminId);

        $this->assertCount(1, $notifications);
        $this->assertSame('core.update_failed', $notifications[0]->typeId);
        $body = $notifications[0]->body;
        $this->assertStringContainsString('pas prête à temps', $body);
        $this->assertStringContainsString('file d\'attente', $body);
        $this->assertStringContainsString('Rien n\'a été modifié', $body);
        $this->assertStringNotContainsString(
            'jamais été publiée',
            $body,
            'the notification still asserts the archive was never published'
        );
        $this->assertStringNotContainsString('relancez la construction', $body);
    }

    /**
     * An admin is offered the same type but has to ask for it — nothing
     * arrives while they have never touched the switch.
     */
    public function testAnInstallNobodyRequestedLeavesAnAccountBelowRoleMinAlone(): void
    {
        [, $context] = $this->superadminAndRoleAwareContext();
        $id = $this->updateHistoryRepository->create('1.0.0', 'dev-a1b2c3d', false, null);

        $this->handler->handle(
            ['history_id' => $id, 'download_url' => self::ARTIFACT_URL, 'source_type' => 'branch'],
            $context
        );

        // $this->userId is the plain account created in setUp(): no
        // superadmin flag, no member_year, so RoleResolver puts it at
        // "identified" — below the types' 'admin' role_min.
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->assertCount(
            0,
            (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId)
        );
    }

    /**
     * A manual "Installer maintenant" still answers its own requester
     * directly, and only them — the broadcast would otherwise tell the
     * superadmin who clicked the button about it a second time.
     */
    public function testARequestedInstallStillNotifiesOnlyItsRequester(): void
    {
        [$superadminId, $context] = $this->superadminAndRoleAwareContext();
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);

        $this->handler->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $context);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $repository = new NotificationRepository($this->pdo, $encryption);

        $requesterNotifications = $repository->findByUserAccountId($this->userId);
        $this->assertCount(1, $requesterNotifications);
        $this->assertSame('Échec de la mise à jour', $requesterNotifications[0]->title);

        $this->assertCount(0, $repository->findByUserAccountId($superadminId));
    }

    /**
     * Telling the requester is the last thing a failed update does, and a
     * notification store that refuses (its table gone) must not undo what
     * came before: the row is failed, and the journal says the notice
     * could not leave rather than nothing at all.
     */
    public function testANotificationThatCannotBeSentIsJournaledAndTheUpdateStillRecordedAsFailed(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);
        $this->pdo->exec('DROP TABLE notifications');

        $this->handler->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        $this->assertSame('failed', $this->updateHistoryRepository->findById($id)?->status);
        $row = $this->pdo->query(
            "SELECT level, description, context, user_account_id FROM event_log
             WHERE event_type = 'update_notification_failed'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'a notice that could not leave left no trace');
        $this->assertSame('error', $row['level']);
        $this->assertSame('La notification de fin de mise à jour n\'a pas pu être envoyée', $row['description']);
        $this->assertSame($this->userId, (int) $row['user_account_id']);
        $context = json_decode((string) $row['context'], true);
        $this->assertSame('core.update_failed', $context['type_id']);
        $this->assertStringContainsString('notifications', (string) $context['error']);
    }

    /**
     * A migration resumed on a later pass that fails, with no safety copy
     * recorded to roll back to: the row says so in a sentence that names
     * nothing internal, the journal keeps the detail, and the requester is
     * told a person has to step in.
     */
    public function testAResumedMigrationThatFailsWithoutASafetyCopyAsksForAPerson(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);
        $this->updateHistoryRepository->setStatus($id, 'migrating');

        $this->handler->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history?->status);
        $this->assertSame(
            'Échec de la migration, et la sauvegarde de sécurité est introuvable pour une restauration automatique. '
            . 'Consultez le journal des événements pour le détail — une intervention manuelle est nécessaire.',
            $history?->errorMessage
        );
        $row = $this->pdo->query("SELECT level, context FROM event_log WHERE event_type = 'update_failed'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        // A person has to step in: `error`, never `info` (issue #1450).
        $this->assertSame('error', $row['level']);
        $this->assertStringContainsString('SQLSTATE', (string) json_decode((string) $row['context'], true)['error']);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId);
        $this->assertCount(1, $notifications);
        $this->assertSame('Échec critique de la mise à jour', $notifications[0]->title);
    }

    /**
     * The same resumed failure, with a safety copy recorded but its files
     * gone from the disk since: the rollback cannot restore from them, and
     * the row, the journal and the requester all say that the rollback
     * failed too — never that the previous version is back.
     */
    public function testAResumedMigrationWhoseSafetyCopyLeftTheDiskReportsTheFailedRollback(): void
    {
        $id = $this->updateHistoryRepository->create('1.0.0', '1.1.0', false, $this->userId);
        $files = new \Core\File\FileRepository($this->pdo);
        $backups = new \Core\Maintenance\BackupRepository($this->pdo);
        $zipId = $files->create(
            'maintenance/files_parti.zip',
            'sauvegarde.zip',
            'application/zip',
            10,
            'admin',
            null,
            null
        );
        $dumpId = $files->create(
            'maintenance/database_parti.sql',
            'database.sql',
            'application/sql',
            10,
            'admin',
            null,
            null
        );
        $backupId = $backups->create('auto_update', $this->userId);
        $backups->markCompleted($backupId, $zipId, $dumpId);
        $this->updateHistoryRepository->setBackupId($id, $backupId);
        $this->updateHistoryRepository->setStatus($id, 'migrating');

        $this->handler->handle(['history_id' => $id, 'download_url' => self::ARTIFACT_URL], $this->context);

        $history = $this->updateHistoryRepository->findById($id);
        $this->assertSame('failed', $history?->status);
        $this->assertSame(
            'Échec de la mise à jour et de la restauration automatique. Fichier de sauvegarde introuvable.',
            $history?->errorMessage
        );
        $types = $this->pdo->query('SELECT event_type FROM event_log ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('update_rollback_failed', $types);
        $this->assertNotContains('update_rolled_back', $types);
        // « intervention manuelle nécessaire » — the one line of all that
        // must be found by a filter on « Erreur » (issue #1450).
        $levels = $this->pdo->query(
            "SELECT DISTINCT level FROM event_log WHERE event_type IN ('update_failed', 'update_rollback_failed')"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['error'], $levels);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $notifications = (new NotificationRepository($this->pdo, $encryption))->findByUserAccountId($this->userId);
        $this->assertCount(1, $notifications);
        $this->assertSame('Échec critique de la mise à jour', $notifications[0]->title);
    }
}
