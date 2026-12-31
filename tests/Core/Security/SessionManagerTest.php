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

    /**
     * The cookie PHP sends carries the browser's 30 days; the files are kept
     * as long as the installed application's 90 may need them (issue #2261).
     */
    public function testStartConfiguresThirtyDayCookiesAndKeepsFilesForNinety(): void
    {
        @SessionManager::start();

        $thirtyDaysInSeconds = 30 * 24 * 60 * 60;
        $this->assertSame((string) $thirtyDaysInSeconds, ini_get('session.cookie_lifetime'));
        $this->assertSame((string) (90 * 24 * 60 * 60), ini_get('session.gc_maxlifetime'));
    }

    /** D17: 90 days after the last extension, whatever the sign-in's age. */
    public function testAnExtendedCookieExpiresNinetyDaysAfterItsLastExtension(): void
    {
        $now = 1_800_000_000;
        $issuedAt = $now - 200 * 86400;
        $extendedAt = $now - 10 * 86400;

        $this->assertSame(
            $extendedAt + 90 * 86400,
            SessionManager::cookieExpiresAt($issuedAt, $now, $extendedAt)
        );
        $this->assertSame(
            $now + SessionManager::INSTALLED_APP_IDLE_LIFETIME_SECONDS,
            SessionManager::cookieExpiresAt($issuedAt, $now, $now + 500),
            'an extension dated in the future counts from now'
        );
    }

    /**
     * An extension older than the cookie the browser holds — PHP sent a new
     * one since, with its 30 days — counts for nothing.
     */
    public function testAnExtensionOlderThanTheIssuedCookieIsIgnored(): void
    {
        $now = 1_800_000_000;
        $issuedAt = $now - 5 * 86400;

        $this->assertSame(
            $issuedAt + SessionManager::COOKIE_LIFETIME_SECONDS,
            SessionManager::cookieExpiresAt($issuedAt, $now, $issuedAt - 1)
        );
    }

    /** At most once a day. */
    public function testTheCookieIsExtendedAtMostOnceADay(): void
    {
        $now = 1_800_000_000;

        $this->assertTrue(SessionManager::isDueForExtension(null, $now), 'never extended');
        $this->assertFalse(SessionManager::isDueForExtension($now, $now));
        $this->assertFalse(SessionManager::isDueForExtension($now - 86399, $now));
        $this->assertTrue(SessionManager::isDueForExtension($now - 86400, $now));
        $this->assertTrue(SessionManager::isDueForExtension($now + 60, $now), 'a clock stepped back');
    }

    /** Sent again with the flags start() set, only its end moves. */
    #[RunInSeparateProcess]
    public function testTheExtendedCookieKeepsTheSessionCookieFlags(): void
    {
        @SessionManager::start();
        $now = 1_800_000_000;

        $options = SessionManager::extendedCookieOptions($now);

        $this->assertSame($now + 90 * 86400, $options['expires']);
        $this->assertTrue($options['httponly']);
        $this->assertSame('Lax', $options['samesite']);
        $this->assertSame(session_get_cookie_params()['secure'], $options['secure']);
        $this->assertSame(session_get_cookie_params()['path'], $options['path']);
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
