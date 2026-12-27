<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\ErrorHandler;
use PHPUnit\Framework\TestCase;

/**
 * PHP's own error log never stays under the document root (issue #2104).
 */
final class ErrorLogConfinementTest extends TestCase
{
    private string $root;

    private string $previous;

    protected function setUp(): void
    {
        $this->previous = (string) ini_get('error_log');
        ini_set('log_errors', '1');
        $this->root = sys_get_temp_dir() . '/errorlog-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/public', 0777, true);
        mkdir($this->root . '/storage', 0777, true);
        touch($this->root . '/public/index.php');
        touch($this->root . '/public/cron.php');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previous);
        ini_set('log_errors', '1');
        (new \ReflectionProperty(ErrorHandler::class, 'loggingOff'))->setValue(null, false);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testARelativeSettingIsMovedUnderStorage(): void
    {
        ini_set('error_log', 'error_log');

        $target = ErrorHandler::confineErrorLog($this->root, $this->root . '/public');

        $this->assertSame($this->root . '/storage/logs/' . ErrorHandler::PHP_ERROR_LOG, $target);
        $this->assertSame($target, ini_get('error_log'));
        $this->assertDirectoryExists($this->root . '/storage/logs');
    }

    public function testAnAbsolutePathUnderTheDocumentRootIsMoved(): void
    {
        ini_set('error_log', $this->root . '/public/error_log');

        $target = ErrorHandler::confineErrorLog($this->root, $this->root . '/public');

        $this->assertSame($this->root . '/storage/logs/' . ErrorHandler::PHP_ERROR_LOG, ini_get('error_log'));
        $this->assertNotNull($target);
    }

    public function testALayoutBRootIsServedButItsStorageIsNot(): void
    {
        // Layout B: the whole tree is the document root, storage/ refused.
        touch($this->root . '/index.php');
        ini_set('error_log', $this->root . '/error_log');
        $this->assertNotNull(ErrorHandler::confineErrorLog($this->root, $this->root . '/public'));

        $kept = $this->root . '/storage/logs/host-chosen.log';
        ini_set('error_log', $kept);
        $this->assertNull(ErrorHandler::confineErrorLog($this->root, $this->root . '/public'));
        $this->assertSame($kept, ini_get('error_log'));
    }

    public function testAnAbsolutePathOutsideTheDocumentRootIsTheHostsChoice(): void
    {
        $elsewhere = sys_get_temp_dir() . '/host-php-errors.log';
        ini_set('error_log', $elsewhere);

        $this->assertNull(ErrorHandler::confineErrorLog($this->root, $this->root . '/public'));
        $this->assertSame($elsewhere, ini_get('error_log'));
    }

    public function testSyslogIsKept(): void
    {
        ini_set('error_log', 'syslog');

        $this->assertNull(ErrorHandler::confineErrorLog($this->root, $this->root . '/public'));
        $this->assertSame('syslog', ini_get('error_log'));
    }

    public function testAnEmptySettingOnTheCommandLineKeepsWritingToStderr(): void
    {
        // Under a web SAPI an empty setting is moved too; the suite runs on
        // the command line, where empty means stderr — what cron.php wants.
        ini_set('error_log', '');

        $this->assertNull(ErrorHandler::confineErrorLog($this->root, $this->root . '/public'));
        $this->assertSame('', ini_get('error_log'));
    }

    /**
     * No directory can be made under storage/ (a file stands where it should
     * be, whoever runs the suite): the system logger, which nothing serves,
     * for automatic logging and explicit `error_log()` calls alike — and a
     * later register() turning `log_errors` back on does not reopen the
     * served file (review of PR #2132).
     */
    public function testNoWritableStorageFallsBackToTheSystemLogger(): void
    {
        rmdir($this->root . '/storage');
        touch($this->root . '/storage');
        ini_set('error_log', $this->root . '/public/error_log');

        $this->assertSame('syslog', ErrorHandler::confineErrorLog($this->root, $this->root . '/public'));
        $this->assertSame('syslog', ini_get('error_log'));
        ini_set('log_errors', '1');
        error_log('ScoutMagic test #2104: this line goes to the system logger');
        $this->assertFileDoesNotExist($this->root . '/public/error_log', 'nothing writes to the served file');
    }

    /** When even the system logger does not take, logging goes off rather than serving the file. */
    public function testNoWritableStorageAndNoSystemLoggerTurnsLoggingOff(): void
    {
        rmdir($this->root . '/storage');
        touch($this->root . '/storage');
        ini_set('error_log', 'error_log');

        $this->assertNull(ErrorHandler::confineErrorLog(
            $this->root,
            $this->root . '/public',
            static fn (string $target): bool => false
        ));
        $this->assertSame('0', ini_get('log_errors'));

        // …and the second register() of public/index.php keeps it off —
        // played as a second call, so no handler is installed here.
        $registered = new \ReflectionProperty(ErrorHandler::class, 'registered');
        $was = $registered->getValue();
        $registered->setValue(null, true);
        try {
            ErrorHandler::register(false);
        } finally {
            $registered->setValue(null, $was);
        }
        $this->assertSame('0', ini_get('log_errors'));
    }

    /**
     * A setting the host locked (`php_admin_value error_log error_log`):
     * `ini_set()` does not take, and nothing claims the log moved.
     */
    public function testASettingTheHostLockedIsNotAnnouncedAsMoved(): void
    {
        ini_set('error_log', 'error_log');

        $this->assertNull(ErrorHandler::confineErrorLog(
            $this->root,
            $this->root . '/public',
            static fn (string $target): bool => false
        ));
        $this->assertSame('error_log', ini_get('error_log'));
        $this->assertSame('1', ini_get('log_errors'), 'a refused name keeps logging');
    }

    /**
     * Locked on a served file the rules do not refuse: anyone could read it,
     * so logging goes off for the request (review of PR #2132).
     */
    public function testALockedNameTheRulesDoNotRefuseSwitchesLoggingOff(): void
    {
        ini_set('error_log', $this->root . '/public/php_errors.txt');

        $this->assertNull(ErrorHandler::confineErrorLog(
            $this->root,
            $this->root . '/public',
            static fn (string $target): bool => false
        ));
        $this->assertSame('0', ini_get('log_errors'));
    }

    /** A dotfile is refused by both `.htaccess` files too: it is kept. */
    public function testALockedDotfileKeepsLogging(): void
    {
        ini_set('error_log', $this->root . '/public/.php_errors');

        ErrorHandler::confineErrorLog($this->root, $this->root . '/public', static fn (string $target): bool => false);
        $this->assertSame('1', ini_get('log_errors'));
    }
}
