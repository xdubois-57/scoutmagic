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
 * task does: files past the cookie's lifetime, passing files (empty, or a
 * visit's own keys only, issue #1918) past a day, bounded per pass.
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

    /** @return array<string, array{string}> */
    public static function passing(): array
    {
        return [
            'the CSRF token a page view writes' => ['_csrf_token|s:64:"' . str_repeat('a', 64) . '";'],
            'and the page to return to after signing in' => [
                '_login_return|s:13:"/members/|;"x";_csrf_token|s:64:"' . str_repeat('b', 64) . '";',
            ],
            'a passkey challenge never answered' => [
                'webauthn_auth_challenge|a:2:{s:9:"challenge";s:44:"' . str_repeat('d', 43) . '=";'
                . 's:9:"issued_at";i:1766500000;}_csrf_token|s:64:"' . str_repeat('d', 64) . '";',
            ],
            'a flash message never shown' => [
                '_flash_message|a:2:{s:4:"type";s:5:"error";s:7:"message";s:9:"Expiré !";}'
                . '_csrf_token|s:64:"' . str_repeat('c', 64) . '";',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('passing')]
    public function testAVisitThatLeftOnlyItsOwnKeysGoesAfterADay(string $data): void
    {
        $old = $this->file('sess_old', $data, PurgeSessionFilesHandler::PASSING_FILE_MAX_AGE_SECONDS + 60);
        $fresh = $this->file('sess_new', $data, 3600);

        (new PurgeSessionFilesHandler($this->directory))->purge($this->now);

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($fresh);
    }

    /** @return array<string, array{string}> */
    public static function notPassing(): array
    {
        $token = '_csrf_token|s:64:"' . str_repeat('a', 64) . '";';

        return [
            'a signed-in session' => ['auth|a:1:{s:5:"email";s:11:"a@example.be";}' . $token],
            'a sign-in link awaited' => [$token . '_pending_magic_link|i:12;'],
            'a key this does not know' => [$token . 'something|s:1:"x";'],
            'a passkey being registered' => [
                $token . 'webauthn_challenge|a:2:{s:9:"challenge";s:1:"x";s:9:"issued_at";i:1;}',
            ],
            'an integer never ended' => ['webauthn_auth_challenge|i:12'],
            'a value cut short' => ['_csrf_token|s:64:"abc'],
            'a length that lies' => ['_csrf_token|s:2:"abc";'],
            'an array never closed' => ['_flash_message|a:1:{s:4:"type";s:5:"error";'],
            'an object' => ['_flash_message|O:8:"stdClass":0:{}'],
            'larger than any visit writes' => [
                '_login_return|s:20000:"/' . str_repeat('a', 19999) . '";',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notPassing')]
    public function testAnythingElseKeepsItsThirtyDays(string $data): void
    {
        $old = $this->file('sess_old', $data, 20 * 86400);

        $result = (new PurgeSessionFilesHandler($this->directory))->purge($this->now);

        $this->assertSame(0, $result['deleted']);
        $this->assertFileExists($old);
    }

    /**
     * What the purge reads is what PHP writes, not what a test supposes it
     * writes. Alone in its process: a session cannot start once PHPUnit has
     * printed anything.
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testTheFormatIsTheOnePhpWrites(): void
    {
        $previous = $_SESSION ?? null;
        ini_set('session.serialize_handler', 'php');
        session_save_path($this->directory);
        session_id('written' . bin2hex(random_bytes(8)));
        session_start(['use_cookies' => 0, 'use_strict_mode' => 0, 'cache_limiter' => '']);
        \Core\Security\CsrfGuard::generateToken();
        \Core\Http\FlashMessage::set('error', 'Votre session a expiré.');
        \Core\Security\LoginReturn::remember('/mon-compte');
        $file = $this->directory . '/sess_' . session_id();
        session_write_close();
        $_SESSION = $previous;
        touch($file, $this->now - PurgeSessionFilesHandler::PASSING_FILE_MAX_AGE_SECONDS - 60);

        (new PurgeSessionFilesHandler($this->directory))->purge($this->now);

        $this->assertFileDoesNotExist($file);
    }

    public function testStaleAndAbandonedFilesGoAndLiveOnesStay(): void
    {
        $expired = $this->file('sess_expired', 'auth|a:0:{}', SessionManager::COOKIE_LIFETIME_SECONDS + 60);
        $abandoned = $this->file('sess_abandoned', '', PurgeSessionFilesHandler::PASSING_FILE_MAX_AGE_SECONDS + 60);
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

    /**
     * Issue #2261 (D17): the installed application's session lives 90 days
     * after its last extension, so its file is kept while a browser session's
     * file of the same age goes — the rule SessionRevalidator applies.
     */
    public function testAnInstalledAppSessionOutlivesABrowserOneUntilNinetyDays(): void
    {
        $day = 86400;
        $browser = $this->file('sess_browser', '_auth|a:0:{}', 35 * $day);
        $installed = $this->file('sess_installed', $this->extended($this->now - 40 * $day), 35 * $day);
        $lastDay = $this->file('sess_last_day', $this->extended($this->now - 89 * $day), 89 * $day);
        $spentMarker = $this->file('sess_spent', $this->extended($this->now - 91 * $day), 60 * $day);
        $tooOld = $this->file('sess_too_old', $this->extended($this->now), 91 * $day);

        $result = (new PurgeSessionFilesHandler($this->directory))->purge($this->now);

        $this->assertSame(3, $result['deleted']);
        $this->assertFileDoesNotExist($browser, 'a browser session ends 30 days after its sign-in');
        $this->assertFileExists($installed, 'an installed app session extended 40 days ago is live');
        $this->assertFileExists($lastDay, 'and still on its 89th day');
        $this->assertFileDoesNotExist($spentMarker, 'an extension more than 90 days old has expired');
        $this->assertFileDoesNotExist($tooOld, 'past 90 days idle, nothing is read and the file goes');
    }

    /** @return array<string, array{string}> */
    public static function notAnExtension(): array
    {
        $at = (string) time();

        return [
            'the date further in the file, inside a value a visitor typed' => [
                '_login_return|s:33:"_cookie_extended_at|i:' . $at . ';";_auth|a:0:{}',
            ],
            'the date after another key' => ['_auth|a:0:{}_cookie_extended_at|i:' . $at . ';'],
            'a date that is not an integer' => ['_cookie_extended_at|s:10:"' . $at . '";_auth|a:0:{}'],
        ];
    }

    /** Only the session's FIRST key, an integer, counts as an extension. */
    #[\PHPUnit\Framework\Attributes\DataProvider('notAnExtension')]
    public function testOnlyTheFirstKeyCountsAsAnExtension(string $data): void
    {
        $file = $this->file('sess_forged', $data, 35 * 86400);

        (new PurgeSessionFilesHandler($this->directory))->purge($this->now);

        $this->assertFileDoesNotExist($file);
    }

    /**
     * The extension's date is the first key of the file PHP really writes,
     * even when other keys were written before and after it. Alone in its
     * process: a session cannot start once PHPUnit has printed anything.
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testTheExtensionIsTheFirstKeyOfTheFilePhpWrites(): void
    {
        $previous = $_SESSION ?? null;
        ini_set('session.serialize_handler', 'php');
        session_save_path($this->directory);
        session_id('extended' . bin2hex(random_bytes(8)));
        session_start(['use_cookies' => 0, 'use_strict_mode' => 0, 'cache_limiter' => '']);
        \Core\Security\CsrfGuard::generateToken();
        \Core\Security\AuthSession::login(7, 'pwa@example.com', 'identified', str_repeat('a', 64));
        $this->assertTrue(\Core\Security\AuthSession::extendCookie($this->now - 40 * 86400));
        \Core\Http\FlashMessage::set('success', 'Enregistré.');
        $file = $this->directory . '/sess_' . session_id();
        session_write_close();
        $_SESSION = $previous;
        touch($file, $this->now - 35 * 86400);

        (new PurgeSessionFilesHandler($this->directory))->purge($this->now);

        $this->assertFileExists($file);
        $this->assertStringStartsWith('_cookie_extended_at|i:', (string) file_get_contents($file));
    }

    public function testAPassStopsAtItsBoundAndSaysSo(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->file('sess_old' . $i, '', PurgeSessionFilesHandler::PASSING_FILE_MAX_AGE_SECONDS + 60);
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
        $stale = $this->file('sess_stale', '', PurgeSessionFilesHandler::PASSING_FILE_MAX_AGE_SECONDS + 60);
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
        $stale = $this->file('sess_stale', '', PurgeSessionFilesHandler::PASSING_FILE_MAX_AGE_SECONDS + 60);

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
        $held = $this->file('sess_held', '', PurgeSessionFilesHandler::PASSING_FILE_MAX_AGE_SECONDS + 60);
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
        $this->file('sess_abandoned', '', PurgeSessionFilesHandler::PASSING_FILE_MAX_AGE_SECONDS + 60);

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

    /** A signed-in session the installed application extended at $at, as PHP writes it. */
    private function extended(int $at): string
    {
        return '_cookie_extended_at|i:' . $at . ';_auth|a:1:{s:15:"user_account_id";i:7;}';
    }

    private function file(string $name, string $content, int $ageSeconds): string
    {
        $path = $this->directory . '/' . $name;
        file_put_contents($path, $content);
        touch($path, $this->now - $ageSeconds);

        return $path;
    }
}
