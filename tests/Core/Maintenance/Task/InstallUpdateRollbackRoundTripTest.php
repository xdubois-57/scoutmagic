<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Maintenance\BackupRepository;
use Core\Maintenance\BackupService;
use Core\Maintenance\Task\InstallUpdateHandler;
use Core\Maintenance\UpdateHistoryRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerRunner;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The automatic rollback of an update, with its queue actually restored
 * (issue #1463).
 *
 * The safety copy is taken in the middle of the pass that starts the
 * update, while that pass holds other rows `processing`. A migration that
 * fails on a LATER pass restores that copy — and with it a queue whose
 * rows have run since. These tests run the real scheduler, the real
 * handler and a real dump and restore, on a throwaway database of their
 * own (a restore drops and reloads a schema) and a throwaway file tree
 * (restoreFiles() extracts over the parent of the storage path), the way
 * {@see RestoreBackupRoundTripTest} does.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class InstallUpdateRollbackRoundTripTest extends TestCase
{
    use UsesProductionEngine;

    private const ARTIFACT_URL = 'https://github.com/owner/repo/releases/download/v1.1.0/scoutmagic.zip';

    private ?Connection $connection = null;
    private ?\PDO $server = null;
    private string $database = '';
    private string $storagePath = '';

    /** @var \ArrayObject<string, int> task key => runs */
    private \ArrayObject $runs;

    protected function setUp(): void
    {
        $this->runs = new \ArrayObject();
        $server = self::productionEngineConnection()->getPdo();
        $this->database = 'scoutmagic_rollback_' . bin2hex(random_bytes(6));
        $server->exec('CREATE DATABASE `' . $this->database . '`');
        $this->server = $server;
        $this->connection = self::productionEngineConnection($this->database);
        $this->createSchema();

        $base = sys_get_temp_dir() . '/scoutmagic_rollback_' . bin2hex(random_bytes(6));
        $this->storagePath = $base . '/storage';
        mkdir($this->storagePath . '/backups', 0o777, true);
        // An empty ZipArchive is never written: the copy needs one file.
        mkdir($base . '/public', 0o777, true);
        file_put_contents($base . '/public/index.php', "<?php // fixture\n");

        $settings = new SettingService(new SettingRepository($this->pdo()));
        $settings->register('update_github_owner', '', 'text', 'Owner', 'Fixture.');
        $settings->register('update_github_repo', '', 'text', 'Repo', 'Fixture.');
        $settings->set('update_github_owner', 'owner');
        $settings->set('update_github_repo', 'repo');
        InstallUpdateHandler::registerIntegrityRefusalSetting($settings);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null && $this->database !== '') {
            $this->server->exec('DROP DATABASE IF EXISTS `' . $this->database . '`');
        }
        if ($this->storagePath !== '') {
            $this->removeTree(dirname($this->storagePath));
        }
    }

    /**
     * The ticket's scenario. The copy holds the update's own row, a
     * recurring chain and a one-shot task, all `processing`; the pass went
     * on to run the other two and the chain re-armed itself. A later pass
     * resumes the migration, which fails, and rolls back.
     *
     * Nothing of the copy runs again — neither on that pass nor on the
     * next, where releaseNeverStarted() would have handed the two claimed
     * rows straight back — and the chain is not frozen either: it has its
     * one pending row, which the next pass runs.
     */
    public function testAResumedMigrationThatRollsBackReplaysNothingOfTheCopy(): void
    {
        $history = new UpdateHistoryRepository($this->pdo());
        $historyId = $history->create('1.0.0', '1.1.0', false, null);
        $history->setStatus($historyId, 'backing_up');
        $claimedAt = (new \DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:s');
        $install = $this->row('install_update', 'push', 'processing', $claimedAt, $this->installPayload($historyId), true);
        $chain = $this->row('tache_recurrente', 'auto', 'processing', $claimedAt, '{"curseur": 42}');
        $oneShot = $this->row('tache_ponctuelle', null, 'processing', $claimedAt);

        $backupId = $this->takeSafetyCopy();

        // The rest of that pass, and the passes since.
        $history->setBackupId($historyId, $backupId);
        $history->setStatus($historyId, 'migrating');
        $this->pdo()->exec("UPDATE scheduled_actions SET status = 'done' WHERE id IN ({$install}, {$chain}, {$oneShot})");
        $this->row('tache_recurrente', 'auto', 'pending', (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'));
        $resumeId = $this->row(
            'install_update',
            null,
            'pending',
            (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
            $this->installPayload($historyId)
        );

        // No `site_version` setting in this database: the migration has
        // nothing to do, and the completion that follows throws — the
        // rollback runs for real.
        $rollbackPass = $this->runner(new InstallUpdateHandler());
        $rollbackPass->processOverdue();

        $this->assertSame('rolled_back', $history->findById($historyId)?->status);
        $this->assertSame([], $this->runs->getArrayCopy(), 'nothing of the copy ran on the rollback\'s own pass');
        $this->assertTrue($rollbackPass->passStopped(), 'another database: the pass ends there (#1440)');
        $this->assertSame(
            [['tache_recurrente', 'auto', null, 'pending']],
            $this->liveRows(),
            'one pending row per chain, and nothing else live'
        );
        $this->assertSame('done', $this->statusOf($resumeId), 'the running row kept its id for the scheduler');
        $this->assertSame('canceled', $this->statusOf($install));
        $this->assertSame('canceled', $this->statusOf($oneShot));

        $line = $this->journalLine('update_rollback_tasks_reset');
        $this->assertSame('core', $line['category']);
        $this->assertSame('warning', $line['level']);
        // Key order is not part of the contract: MySQL's JSON type stores
        // an object's keys sorted by length, SQLite keeps them as written.
        $context = json_decode((string) $line['context'], true);
        $this->assertIsArray($context);
        ksort($context);
        $this->assertSame(['cancelled' => 3, 'rearmed' => 1, 'update_history_id' => $historyId], $context);

        $this->runner(new InstallUpdateHandler())->processOverdue();

        $this->assertSame(1, $this->runs['tache_recurrente'] ?? 0, 'the chain runs at once, not six hours on');
        $this->assertSame(0, $this->runs['tache_ponctuelle'] ?? 0, 'a one-shot task of the copy is never replayed');
    }

    /**
     * The initial attempt is the other case, and the reset would be wrong
     * there: its copy was taken by this very pass and nothing ran since,
     * so the rows the pass claimed after the update are still to run, once.
     * Not by this pass, though (issue #1440): the rollback has just put
     * files back under this process, so the pass ends and hands them back
     * to the next one.
     */
    public function testARollbackOnTheAttemptThatTookTheCopyHandsWhatThePassClaimedToTheNextOne(): void
    {
        $history = new UpdateHistoryRepository($this->pdo());
        $historyId = $history->create('1.0.0', '1.1.0', false, null);
        $due = (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
        $install = $this->row('install_update', null, 'pending', $due, $this->installPayload($historyId));
        $oneShot = $this->row('tache_ponctuelle', null, 'pending', $due);

        $failingDownload = new class extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            protected function attemptDownload(string $url, string $destPath): array
            {
                // Fetched before the safety copy since #1884: the failure that
                // makes this attempt roll back has to come after it, so the
                // file is not an archive and the unpacking fails.
                file_put_contents($destPath, 'ceci n\'est pas une archive');

                return [true, 200, ''];
            }
        };
        $pass = $this->runner($failingDownload);
        $pass->processOverdue();

        $this->assertSame('rolled_back', $history->findById($historyId)?->status);
        $this->assertTrue($pass->passStopped());
        $this->assertSame(0, $this->runs['tache_ponctuelle'] ?? 0, 'not run on the files the rollback put back');
        $this->assertSame('pending', $this->statusOf($oneShot), 'handed back, since the copy is this pass\'s own');
        $this->assertSame('done', $this->statusOf($install));
        $this->assertNotContains(
            'update_rollback_tasks_reset',
            $this->pdo()->query('SELECT event_type FROM event_log')->fetchAll(\PDO::FETCH_COLUMN)
        );
        $context = json_decode((string) $this->journalLine('scheduler_pass_stopped')['context'], true);
        $this->assertSame(1, $context['released']);

        $this->runner($failingDownload)->processOverdue();

        $this->assertSame(1, $this->runs['tache_ponctuelle'] ?? 0, 'run once, by the next pass');
    }

    /**
     * Issue #1440, the ticket's scenario: an update installs its files and
     * returns, and the pass used to go on with the tasks it had claimed —
     * classes half from the old version, half from the new one. The pass
     * ends with the install; the tasks after it wait for the next pass,
     * which loads only the new files, and so does the migration.
     */
    public function testAnInstalledUpdateEndsItsPassAndHandsTheOtherTasksBack(): void
    {
        $history = new UpdateHistoryRepository($this->pdo());
        $historyId = $history->create('1.0.0', '1.1.0', false, null);
        $due = (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
        $install = $this->row('install_update', null, 'pending', $due, $this->installPayload($historyId));
        $oneShot = $this->row('tache_ponctuelle', null, 'pending', $due);
        $chain = $this->row('tache_recurrente', 'auto', 'pending', $due);

        $announcedRelease = new class extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            protected function attemptDownload(string $url, string $destPath): array
            {
                $zip = new \ZipArchive();
                $zip->open($destPath, \ZipArchive::CREATE);
                $zip->addFromString('VERSION', "1.1.0\n");
                $zip->addFromString('public/index.php', "<?php // the new release\n");
                $zip->close();

                return [true, 200, ''];
            }
        };
        $pass = $this->runner($announcedRelease);
        $pass->processOverdue();

        $this->assertSame(
            "<?php // the new release\n",
            file_get_contents(dirname($this->storagePath) . '/public/index.php'),
            'the files were installed'
        );
        $this->assertSame('migrating', $history->findById($historyId)?->status);
        $this->assertTrue($pass->passStopped());
        $this->assertSame([], $this->runs->getArrayCopy(), 'no task ran on the mixture of old and new code');
        $this->assertSame('done', $this->statusOf($install));
        $this->assertSame('pending', $this->statusOf($oneShot));
        $this->assertSame('pending', $this->statusOf($chain));

        $line = $this->journalLine('scheduler_pass_stopped');
        $this->assertSame('info', $line['level']);
        $context = json_decode((string) $line['context'], true);
        $this->assertIsArray($context);
        ksort($context);
        $this->assertSame(
            ['abandoned' => 0, 'released' => 2, 'task_id' => $install, 'task_key' => 'install_update'],
            $context
        );
    }

    /**
     * Issue #1873: a push that arrived while a development build was being
     * installed was ignored (`update_in_progress`), and nothing came back
     * for it. The install, once complete, reads the branch's head once and
     * queues it when the branch moved — as an ordinary push install.
     */
    public function testACompletedDevelopmentInstallQueuesTheHeadTheBranchReachedMeanwhile(): void
    {
        $settings = $this->devChannelSettings();
        $completed = $this->installDevBuild('aaaaaaa1111111111111111111111111111111111', 'bbbbbbb2222222222222222222222222222222222');

        $this->assertSame('completed', $completed, 'the install itself is unaffected');
        $queued = array_values(array_filter(
            $this->liveRows(),
            static fn (array $row): bool => $row[0] === 'install_update'
        ));
        $this->assertCount(1, $queued);
        $this->assertSame('push_install', $queued[0][1]);
        $this->assertStringContainsString('scoutmagic-dev-bbbbbbb.zip', (string) $queued[0][2]);
        $this->assertSame('dev-bbbbbbb', $settings->get(\Core\Maintenance\DevBranchObservation::LATEST_KEY));
    }

    public function testACompletedDevelopmentInstallOfTheHeadQueuesNothingMore(): void
    {
        $this->devChannelSettings();
        $settings = new SettingService(new SettingRepository($this->pdo()));
        $settings->setInternal(InstallUpdateHandler::INTEGRITY_REFUSAL_SETTING, '{"version":"dev-0000000"}');
        $completed = $this->installDevBuild('aaaaaaa1111111111111111111111111111111111', 'aaaaaaa1111111111111111111111111111111111');

        $this->assertSame('completed', $completed);
        $this->assertSame(
            '',
            (string) (new SettingService(new SettingRepository($this->pdo())))
                ->get(InstallUpdateHandler::INTEGRITY_REFUSAL_SETTING),
            'an install that succeeds clears the attention point of an earlier refusal (issue #2044)'
        );
        $this->assertSame([], array_filter(
            $this->liveRows(),
            static fn (array $row): bool => $row[0] === 'install_update'
        ));
    }

    public function testACatchUpThatCannotReachGitHubLeavesTheInstallCompleted(): void
    {
        $this->devChannelSettings();
        $completed = $this->installDevBuild('aaaaaaa1111111111111111111111111111111111', null);

        $this->assertSame('completed', $completed);
        $this->assertSame([], array_filter(
            $this->liveRows(),
            static fn (array $row): bool => $row[0] === 'install_update'
        ));
    }

    public function testACatchUpWhoseFailureCannotEvenBeJournaledLeavesTheInstallCompleted(): void
    {
        $this->devChannelSettings();
        $history = new UpdateHistoryRepository($this->pdo());
        $historyId = $history->create('1.0.0', 'dev-aaaaaaa', false, null);
        $due = (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
        $payload = [
            'history_id' => $historyId,
            'download_url' => \Core\Maintenance\GitHubWebhookService::devArtifactUrl('owner/repo', 'aaaaaaa1111111111111111111111111111111111'),
            'source_type' => 'release',
            'reference' => 'push_install',
        ];
        $this->row('install_update', 'push_install', 'pending', $due, (string) json_encode($payload));

        $handler = new class extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            protected function attemptDownload(string $url, string $destPath): array
            {
                $zip = new \ZipArchive();
                $zip->open($destPath, \ZipArchive::CREATE);
                $zip->addFromString('VERSION', "dev-aaaaaaa\n");
                $zip->addFromString('public/index.php', "<?php // the development build\n");
                $zip->close();

                return [true, 200, ''];
            }

            protected function newWebhookService(
                TaskContext $context,
                UpdateHistoryRepository $updateHistoryRepository
            ): \Core\Maintenance\GitHubWebhookService {
                // The catch-up fails, and so would the line reporting it.
                $context->connection->getPdo()->exec('DROP TABLE event_log');
                throw new \RuntimeException('catch-up impossible');
            }
        };

        $this->runner($handler)->processOverdue();
        $this->assertSame('migrating', $history->findById($historyId)?->status);

        // The migration pass run directly, not through the scheduler, which
        // would catch an exception escaping the handler and hide it: none
        // may escape an install that is done.
        $handler->handle($payload, $this->context());

        $this->assertSame('completed', $history->findById($historyId)?->status);
    }

    /**
     * Issue #1862. The migration pass of an update is the first to meet a
     * guarded drop (`DROP EMPTY COLUMN`) whose column still holds a value:
     * nothing is lost, the update completes, and the wait is written down —
     * the schema hash is cached afterwards, so no later pass could.
     */
    public function testAnUpdateJournalsAGuardedDropThatIsStillWaiting(): void
    {
        $this->devChannelSettings();

        $status = $this->installDevBuild(
            'aaaaaaa1111111111111111111111111111111111',
            'aaaaaaa1111111111111111111111111111111111',
            fn () => $this->declareAGuardedDrop(holdsAValue: true)
        );

        $this->assertSame('completed', $status, 'A drop that waits never fails the update.');
        $this->assertSame(
            ['table' => 'drop_probe', 'column' => 'legacy'],
            json_decode($this->journalLine('schema_drop_deferred')['context'], true)
        );
        $this->assertSame('info', $this->journalLine('schema_drop_deferred')['level']);
    }

    public function testAnUpdateJournalsAGuardedDropThatRan(): void
    {
        $this->devChannelSettings();

        $status = $this->installDevBuild(
            'aaaaaaa1111111111111111111111111111111111',
            'aaaaaaa1111111111111111111111111111111111',
            fn () => $this->declareAGuardedDrop(holdsAValue: false)
        );

        $this->assertSame('completed', $status);
        $this->assertSame(
            ['table' => 'drop_probe', 'column' => 'legacy'],
            json_decode($this->journalLine('schema_drop_executed')['context'], true)
        );
    }

    /**
     * A one-table schema with a guarded drop of its `legacy` column, laid
     * in the file tree the migration reads, and the table as an older
     * version left it — with the column, and a value in it or not.
     */
    private function declareAGuardedDrop(bool $holdsAValue): void
    {
        $schema = dirname($this->storagePath) . '/schema';
        mkdir($schema, 0o777, true);
        file_put_contents(
            $schema . '/core.sql',
            "CREATE TABLE drop_probe (\n    id INT UNSIGNED NOT NULL AUTO_INCREMENT,\n"
            . "    PRIMARY KEY (id)\n) ENGINE=InnoDB;\n"
        );
        file_put_contents($schema . '/drops.sql', "ALTER TABLE drop_probe DROP EMPTY COLUMN legacy;\n");

        $this->pdo()->prepare('CREATE TABLE drop_probe (id INT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . 'legacy VARCHAR(50) NULL, PRIMARY KEY (id)) ENGINE=InnoDB')->execute();
        $this->pdo()->prepare('INSERT INTO drop_probe (legacy) VALUES (?)')
            ->execute([$holdsAValue ? 'valeur fictive' : null]);
    }

    private function devChannelSettings(): SettingService
    {
        $settings = new SettingService(new SettingRepository($this->pdo()));
        $settings->register('auto_update_enabled', '0', 'boolean', 'D', 'D');
        $settings->register('auto_update_level', 'patch', 'select', 'D', 'D', null, null, ['patch', 'minor', 'major', 'dev']);
        $settings->register('dev_update_branch', 'main', 'text', 'D', 'D');
        // finishInstall() records the installed version there.
        $settings->register('site_version', '', 'text', 'D', 'D');
        foreach ([
            \Core\Maintenance\DevBranchObservation::CHECKED_AT_KEY,
            \Core\Maintenance\DevBranchObservation::LATEST_KEY,
            \Core\Maintenance\DevBranchObservation::SOURCE_KEY,
        ] as $key) {
            $settings->register($key, '', 'text', 'D', 'D');
        }
        $settings->set('auto_update_enabled', '1');
        $settings->set('auto_update_level', 'dev');

        return $settings;
    }

    /**
     * Installs the development build of $installed over two passes (files,
     * then migration), with GitHub reporting $head as the branch's head —
     * null for « unreachable ». Answers the history row's final status.
     * $beforeMigration runs between the two passes: the files are in place,
     * the migration has not run.
     */
    private function installDevBuild(string $installed, ?string $head, ?callable $beforeMigration = null): string
    {
        $history = new UpdateHistoryRepository($this->pdo());
        $versionTo = 'dev-' . substr($installed, 0, 7);
        $historyId = $history->create('1.0.0', $versionTo, false, null);
        $due = (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
        $this->row('install_update', 'push_install', 'pending', $due, (string) json_encode([
            'history_id' => $historyId,
            'download_url' => \Core\Maintenance\GitHubWebhookService::devArtifactUrl('owner/repo', $installed),
            'source_type' => 'release',
            'reference' => 'push_install',
        ]));

        $handler = new class ($versionTo, $head) extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            public function __construct(private string $versionTo, private ?string $head)
            {
            }

            protected function attemptDownload(string $url, string $destPath): array
            {
                $zip = new \ZipArchive();
                $zip->open($destPath, \ZipArchive::CREATE);
                $zip->addFromString('VERSION', $this->versionTo . "\n");
                $zip->addFromString('public/index.php', "<?php // the development build\n");
                $zip->close();

                return [true, 200, ''];
            }

            protected function newWebhookService(
                TaskContext $context,
                UpdateHistoryRepository $updateHistoryRepository
            ): \Core\Maintenance\GitHubWebhookService {
                return new \Core\Maintenance\GitHubWebhookService(
                    $context->settings,
                    new \Core\Scheduler\SchedulerService(new SchedulerRepository($context->connection->getPdo())),
                    $updateHistoryRepository,
                    $context->journal,
                    dirname($context->storagePath),
                    new FixedHeadReleaseClient($this->head)
                );
            }
        };

        $this->runner($handler)->processOverdue();
        $this->assertSame('migrating', $history->findById($historyId)?->status, 'first pass: the files');
        if ($beforeMigration !== null) {
            $beforeMigration();
        }
        $this->runner($handler)->processOverdue();

        return (string) $history->findById($historyId)?->status;
    }

    /**
     * Issue #1261: an archive that is not the announced release is refused
     * before a file is replaced. Nothing was changed, so nothing is restored:
     * a restore would put the database back to its state from before the
     * refusal was journaled and the `security` line would disappear with it.
     */
    public function testAnArchiveOfAnotherReleaseIsRefusedWithoutARollbackAndTheJournalKeepsIt(): void
    {
        $history = new UpdateHistoryRepository($this->pdo());
        $historyId = $history->create('1.0.0', '1.1.0', false, null);
        $due = (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
        $this->row('install_update', null, 'pending', $due, $this->installPayload($historyId));

        $olderRelease = new class extends InstallUpdateHandler {
            use \Tests\Support\PublishesTheDownloadedDigest;
            protected function attemptDownload(string $url, string $destPath): array
            {
                $zip = new \ZipArchive();
                $zip->open($destPath, \ZipArchive::CREATE);
                $zip->addFromString('VERSION', "1.0.5\n");
                $zip->addFromString('public/index.php', "<?php // the older release\n");
                $zip->close();

                return [true, 200, ''];
            }
        };
        $this->runner($olderRelease)->processOverdue();

        $row = $history->findById($historyId);
        $this->assertSame('failed', $row?->status, 'refused, not rolled back');
        $this->assertStringContainsString('ne correspond pas à la version annoncée', (string) $row?->errorMessage);
        // Kept through the gate and the masking of issue #1752: the sentence
        // the refusal was written with, and nothing an address or a URL.
        $this->assertSame(
            'L\'archive téléchargée ne correspond pas à la version annoncée : aucune mise à jour n\'a été installée.',
            $row?->errorMessage
        );
        $this->assertSame(
            "<?php // fixture\n",
            file_get_contents(dirname($this->storagePath) . '/public/index.php'),
            'no file of the archive was installed'
        );
        $line = $this->journalLine('update_failed');
        $this->assertSame('security', $line['level'], 'the refusal survives: nothing restored the database');
        $this->assertSame('1.0.5', json_decode((string) $line['context'], true)['archive_version']);
        $fact = json_decode((string) (new SettingService(new SettingRepository($this->pdo())))
            ->get(InstallUpdateHandler::INTEGRITY_REFUSAL_SETTING), true);
        $this->assertSame('1.1.0', $fact['version'] ?? null, 'a refusal after the backup leaves its attention point');
    }

    // ── fixture ───────────────────────────────────────────────────────

    private function runner(InstallUpdateHandler $install): SchedulerRunner
    {
        $journal = new JournalService(new JournalRepository($this->pdo()));
        $runner = new SchedulerRunner(new SchedulerRepository($this->pdo()), $journal);
        $runner->setTaskContext($this->context());
        $runner->registerHandler('core', 'install_update', $install);
        foreach (['tache_recurrente', 'tache_ponctuelle'] as $taskKey) {
            $runner->registerHandler('core', $taskKey, $this->counting($taskKey));
        }

        return $runner;
    }

    private function counting(string $taskKey): TaskHandlerInterface
    {
        return new class ($taskKey, $this->runs) implements TaskHandlerInterface {
            /** @param \ArrayObject<string, int> $runs */
            public function __construct(private string $taskKey, private \ArrayObject $runs)
            {
            }

            public function handle(array $payload, TaskContext $context): void
            {
                $this->runs[$this->taskKey] = ($this->runs[$this->taskKey] ?? 0) + 1;
            }
        };
    }

    private function installPayload(int $historyId): string
    {
        return (string) json_encode(
            ['history_id' => $historyId, 'download_url' => self::ARTIFACT_URL, 'source_type' => 'release']
        );
    }

    /**
     * A scheduled row as the scheduler leaves it: `processing` rows carry
     * the claim, and the one running carries its start as well.
     */
    private function row(
        string $taskKey,
        ?string $reference,
        string $status,
        string $runAt,
        ?string $payload = null,
        bool $started = false
    ): int {
        $claimed = $status === 'processing' ? $runAt : null;
        $this->pdo()->prepare(
            'INSERT INTO scheduled_actions (module_id, task_key, reference, payload, run_at, status, claimed_at, started_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute(['core', $taskKey, $reference, $payload, $runAt, $status, $claimed, $started ? $runAt : null]);

        return (int) $this->pdo()->lastInsertId();
    }

    /** A safety copy as the handler registers one: a dump, an archive in clear, a completed row. */
    private function takeSafetyCopy(): int
    {
        $service = new BackupService($this->connection, $this->storagePath, dirname($this->storagePath));
        $dump = $service->createDatabaseDump();
        $zip = $service->createFileBackup();

        $backups = new BackupRepository($this->pdo());
        $files = new FileRepository($this->pdo());
        $backupId = $backups->create('auto_update', null);
        $register = fn (string $path, string $name, string $mime): int => $files->create(
            ltrim(substr($path, strlen($this->storagePath)), '/'),
            $name,
            $mime,
            (int) filesize($path),
            \Core\Maintenance\Backup::FILE_ROLE,
            null,
            null
        );
        $backups->markCompleted(
            $backupId,
            $register($zip, 'sauvegarde.zip', 'application/zip'),
            $register($dump, 'database.sql', 'application/sql')
        );

        return $backupId;
    }

    /**
     * @return list<array{0: string, 1: ?string, 2: ?string, 3: string}>
     */
    private function liveRows(): array
    {
        $rows = $this->pdo()->query(
            "SELECT task_key, reference, payload, status FROM scheduled_actions
             WHERE status IN ('pending', 'processing') ORDER BY id"
        )->fetchAll(\PDO::FETCH_NUM);

        return array_map(
            static fn (array $row): array => [(string) $row[0], $row[1], $row[2], (string) $row[3]],
            $rows
        );
    }

    private function statusOf(int $id): string
    {
        $stmt = $this->pdo()->prepare('SELECT status FROM scheduled_actions WHERE id = ?');
        $stmt->execute([$id]);

        return (string) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private function journalLine(string $eventType): array
    {
        $stmt = $this->pdo()->prepare(
            'SELECT category, level, context FROM event_log WHERE event_type = ? ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$eventType]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "no « {$eventType} » line in the journal");

        return $row;
    }

    private function pdo(): \PDO
    {
        $this->assertNotNull($this->connection);

        return $this->connection->getPdo();
    }

    private function context(): TaskContext
    {
        $this->assertNotNull($this->connection);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        return new TaskContext(
            $this->connection,
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo())),
            new SettingService(new SettingRepository($this->pdo())),
            new UserAccountRepository($this->pdo(), $encryption),
            $this->storagePath
        );
    }

    /** The real core schema, as RestoreBackupRoundTripTest::createSchema() loads it. */
    private function createSchema(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $sql = (string) file_get_contents(dirname(__DIR__, 4) . '/schema/core.sql');
        $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (explode(';', $sql) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($path);
    }
}

/**
 * A GitHub client whose only answer is the branch's head (null: GitHub
 * cannot be reached).
 */
final class FixedHeadReleaseClient implements \Core\Maintenance\GitHubReleaseClientInterface
{
    public function __construct(private ?string $head)
    {
    }

    public function getLatestRelease(): ?\Core\Maintenance\ReleaseInfo
    {
        return null;
    }

    public function getReleaseByTag(string $tag): ?\Core\Maintenance\ReleaseInfo
    {
        return null;
    }

    public function listReleases(): array
    {
        return [];
    }

    public function composerLockChanged(string $base, string $head): bool
    {
        return false;
    }

    public function getLatestCommit(string $branch): ?\Core\Maintenance\CommitInfo
    {
        if ($this->head === null) {
            throw new \Core\Maintenance\UpdateException('GitHub injoignable');
        }

        return new \Core\Maintenance\CommitInfo($this->head, 'message', 'https://github.com/owner/repo/commit/' . $this->head);
    }

    public function getCommit(string $sha): ?\Core\Maintenance\CommitInfo
    {
        return null;
    }
}

