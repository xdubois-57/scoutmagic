<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\SessionManager;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class SessionManagerTest extends TestCase
{
    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public function testStartStartsASession(): void
    {
        $this->assertNotSame(PHP_SESSION_ACTIVE, session_status());

        @SessionManager::start();

        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
    }

    public function testIsActiveReturnsCorrectState(): void
    {
        $this->assertFalse(SessionManager::isActive());

        @SessionManager::start();

        $this->assertTrue(SessionManager::isActive());
    }

    public function testOnlyACookieThatNamesASessionMayHoldOne(): void
    {
        @SessionManager::start();
        $id = (string) session_id();
        session_write_close();

        $this->assertTrue(SessionManager::mayHold($id));
        $this->assertFalse(SessionManager::mayHold(str_repeat('0', 32)));
        $this->assertFalse(SessionManager::mayHold(''));
        $this->assertFalse(SessionManager::mayHold('../sessions/sess_' . $id));

        session_start();
    }

    /** Another handler has no file to look for: only what cannot be an id is ruled out. */
    #[RunInSeparateProcess]
    public function testWithAnotherHandlerAWellFormedIdMayHoldOne(): void
    {
        session_set_save_handler(new \SessionHandler());

        $this->assertSame('user', ini_get('session.save_handler'));
        $this->assertTrue(SessionManager::mayHold(str_repeat('0', 32)));
        $this->assertFalse(SessionManager::mayHold(''));
    }

    public function testStartDoesNotRestartActiveSession(): void
    {
        @SessionManager::start();
        $sessionId = session_id();

        @SessionManager::start();

        $this->assertSame($sessionId, session_id());
    }

    /**
     * Issue #2000: the purge deleted the file while this request waited for
     * its lock. What it writes must land in a file that still has a name.
     */
    #[RunInSeparateProcess]
    public function testAPurgedPassingSessionIsPutBackUnderTheSameId(): void
    {
        @SessionManager::start();
        $_SESSION['_csrf_token'] = 'kept';
        $id = session_id();
        $path = ini_get('session.save_path') . '/sess_' . $id;
        unlink($path);

        @SessionManager::reopenIfPurged();

        $this->assertSame($id, session_id());
        $this->assertSame('kept', $_SESSION['_csrf_token']);
        session_write_close();
        $this->assertStringContainsString('kept', (string) file_get_contents($path));
        unlink($path);
    }

    /** A sign-out removes the file too: the account it held stays signed out. */
    #[RunInSeparateProcess]
    public function testAnAccountSessionWhoseFileIsGoneIsNotBroughtBack(): void
    {
        @SessionManager::start();
        $_SESSION['_auth'] = ['user_account_id' => 1];
        $path = ini_get('session.save_path') . '/sess_' . session_id();
        unlink($path);

        @SessionManager::reopenIfPurged();

        $this->assertFileDoesNotExist($path);
    }

    public function testASessionWhoseFileIsThereKeepsItsId(): void
    {
        @SessionManager::start();
        $id = session_id();

        SessionManager::reopenIfPurged();

        $this->assertSame($id, session_id());
    }

    public function testStartConfiguresALongLivedCookieForInstalledPwaSessions(): void
    {
        @SessionManager::start();

        $thirtyDaysInSeconds = 30 * 24 * 60 * 60;
        $this->assertSame((string) $thirtyDaysInSeconds, ini_get('session.cookie_lifetime'));
        $this->assertSame((string) $thirtyDaysInSeconds, ini_get('session.gc_maxlifetime'));
    }

    public function testCookieExpiryCountsFromLoginNotFromTheCurrentVisit(): void
    {
        // Logged in 29 days ago: the cookie ends tomorrow, not 30 days from now.
        $now = 1_800_000_000;
        $issuedAt = $now - 29 * 86400;

        $this->assertSame(
            $issuedAt + SessionManager::COOKIE_LIFETIME_SECONDS,
            SessionManager::cookieExpiresAt($issuedAt, $now)
        );
    }

    public function testCookieExpiryFallsBackToNowWhenTheIssueTimeIsUnknownOrInTheFuture(): void
    {
        $now = 1_800_000_000;

        $expected = $now + SessionManager::COOKIE_LIFETIME_SECONDS;
        $this->assertSame($expected, SessionManager::cookieExpiresAt(null, $now));
        $this->assertSame($expected, SessionManager::cookieExpiresAt($now + 500, $now));
    }
}
