<?php

declare(strict_types=1);

namespace Tests\Core\Security\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\SessionManager;
use Core\Security\Task\PurgeSessionFilesHandler;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Issue #1537: PHP's own collector often never empties the session
 * directory, and every cookieless request leaves a file there — so this
 * task does: files past the cookie's lifetime, empty files past a day,
 * bounded per pass.
 */
#[Group('database')]
class PurgeSessionFilesHandlerTest extends TestCase
{
    private \PDO $pdo;
    private TaskContext $context;
    private string $directory;
    private int $now;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->context = new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption),
            sys_get_temp_dir()
        );
        $this->directory = sys_get_temp_dir() . '/sessions-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);
        $this->now = time();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);
    }

    public function testStaleAndAbandonedFilesGoAndLiveOnesStay(): void
    {
        $expired = $this->file('sess_expired', 'auth|a:0:{}', SessionManager::COOKIE_LIFETIME_SECONDS + 60);
        $abandoned = $this->file('sess_abandoned', '', PurgeSessionFilesHandler::EMPTY_FILE_MAX_AGE_SECONDS + 60);
        $freshEmpty = $this->file('sess_fresh_empty', '', 600);
        $signedIn = $this->file('sess_signed_in', 'auth|a:0:{}', 20 * 86400);
        $other = $this->file('not-a-session', '', SessionManager::COOKIE_LIFETIME_SECONDS + 60);

        $result = (new PurgeSessionFilesHandler($this->directory))->purge($this->now);

        $this->assertSame(['deleted' => 2, 'complete' => true, 'skip' => 0], $result);
        $this->assertFileDoesNotExist($expired);
        $this->assertFileDoesNotExist($abandoned);
        $this->assertFileExists($freshEmpty);
        $this->assertFileExists($signedIn, 'a session within its cookie lifetime is somebody still signed in');
        $this->assertFileExists($other, 'only PHP\'s own session files are this task\'s to judge');
    }

    public function testAPassStopsAtItsBoundAndSaysSo(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->file('sess_old' . $i, '', PurgeSessionFilesHandler::EMPTY_FILE_MAX_AGE_SECONDS + 60);
        }
        $handler = new PurgeSessionFilesHandler($this->directory);

        $first = $handler->purge($this->now, 3);
        $second = $handler->purge($this->now, 3);

        $this->assertSame(['deleted' => 3, 'complete' => false, 'skip' => 0], $first);
        $this->assertSame(['deleted' => 2, 'complete' => true, 'skip' => 0], $second);
        $this->assertSame([], glob($this->directory . '/sess_*'));
    }

    /**
     * More live sessions than one pass looks at must not hide the stale
     * file behind them: each pass starts where the previous one stopped.
     */
    public function testLiveSessionsAheadOfTheBoundDoNotHideTheStaleOnes(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->file('sess_live' . $i, 'auth|a:0:{}', 3600);
        }
        $stale = $this->file('sess_stale', '', PurgeSessionFilesHandler::EMPTY_FILE_MAX_AGE_SECONDS + 60);
        $handler = new PurgeSessionFilesHandler($this->directory);

        $skip = 0;
        $deleted = 0;
        for ($pass = 1; $pass <= 11; $pass++) {
            $result = $handler->purge($this->now, 1, $skip);
            $deleted += $result['deleted'];
            $skip = $result['skip'];
            if ($result['complete']) {
                break;
            }
        }

        $this->assertSame(1, $deleted);
        $this->assertFileDoesNotExist($stale);
        $this->assertCount(10, glob($this->directory . '/sess_live*') ?: []);
    }

    public function testTheTaskStartsFromTheOffsetItWasHanded(): void
    {
        $stale = $this->file('sess_stale', '', PurgeSessionFilesHandler::EMPTY_FILE_MAX_AGE_SECONDS + 60);

        (new PurgeSessionFilesHandler($this->directory))->handle(['skip' => 1], $this->context);

        $this->assertFileExists($stale, 'the one file was a previous pass\'s, passed over');
        $scheduled = (new SchedulerService(new SchedulerRepository($this->pdo)))->find(
            'core',
            PurgeSessionFilesHandler::TASK_KEY,
            PurgeSessionFilesHandler::REFERENCE
        );
        $this->assertNotNull($scheduled);
        $this->assertSame([], json_decode((string) $scheduled['payload'], true) ?: [], 'a complete pass starts over');
    }

    public function testAFileInUseIsLeftAlone(): void
    {
        $held = $this->file('sess_held', '', PurgeSessionFilesHandler::EMPTY_FILE_MAX_AGE_SECONDS + 60);
        $lock = fopen($held, 'r+');
        $this->assertNotFalse($lock);
        flock($lock, LOCK_EX);

        try {
            $result = (new PurgeSessionFilesHandler($this->directory))->purge($this->now);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->assertSame(0, $result['deleted']);
        $this->assertFileExists($held, 'a request holding the file is using it');
    }

    public function testTheTaskJournalsACountAndReschedulesItself(): void
    {
        $this->file('sess_abandoned', '', PurgeSessionFilesHandler::EMPTY_FILE_MAX_AGE_SECONDS + 60);

        (new PurgeSessionFilesHandler($this->directory))->handle([], $this->context);

        $entry = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE event_type = 'session_files_purged'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($entry);
        $this->assertStringNotContainsString('sess_', (string) json_encode($entry), 'a session id is a credential');

        $scheduled = (new SchedulerService(new SchedulerRepository($this->pdo)))->find(
            'core',
            PurgeSessionFilesHandler::TASK_KEY,
            PurgeSessionFilesHandler::REFERENCE
        );
        $this->assertNotNull($scheduled);
        $this->assertSame('pending', $scheduled['status']);
    }

    public function testAMissingDirectoryIsNothingToDo(): void
    {
        $result = (new PurgeSessionFilesHandler($this->directory . '/absent'))->purge($this->now);

        $this->assertSame(['deleted' => 0, 'complete' => true, 'skip' => 0], $result);
    }

    private function file(string $name, string $content, int $ageSeconds): string
    {
        $path = $this->directory . '/' . $name;
        file_put_contents($path, $content);
        touch($path, $this->now - $ageSeconds);

        return $path;
    }
}
