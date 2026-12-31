<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Http\RequestScheme;
use Core\Security\Task\PurgeSessionFilesHandler;

class SessionManager
{
    // 30 days (Notifications Lot 2 §8) — an installed PWA must not demand
    // a fresh magic link every few days. A session-only cookie (the
    // previous setting, lifetime 0) is wiped by many mobile OSes/browsers
    // on every standalone-app relaunch, which reads to the user as
    // "logged out constantly". In a browser it is counted from the sign-in
    // and never prolonged; the installed application gets more below.
    public const COOKIE_LIFETIME_SECONDS = 30 * 24 * 60 * 60;

    /**
     * How long the installed application's session lives after its last use
     * (issue #2261, D17): the cookie is sent again with this lifetime when a
     * request says it comes from the installed application, at most once per
     * INSTALLED_APP_RENEWAL_INTERVAL_SECONDS. `gc_maxlifetime` is this, the
     * longest a session file may still be needed, so PHP's own collector,
     * where it runs, never deletes one first; Task\PurgeSessionFilesHandler
     * applies each rule to its own file.
     */
    public const INSTALLED_APP_IDLE_LIFETIME_SECONDS = 90 * 24 * 60 * 60;

    /** The installed application's cookie is sent again at most this often. */
    public const INSTALLED_APP_RENEWAL_INTERVAL_SECONDS = 24 * 60 * 60;

    /**
     * When the signed-in session's cookie expires, in seconds since the epoch.
     *
     * The cookie carries its lifetime only when it is sent, and PHP sends it
     * only when the session id is (re)issued — at login — so its end is
     * counted from the session's issue time, never from the current request.
     * An unknown or future issue time falls back to $now: the earlier bound.
     *
     * $extendedAt is when the installed application last had the cookie sent
     * again (AuthSession::cookieExtendedAt()): its end is then counted from
     * there, with the installed application's lifetime. One older than the
     * issue time predates the cookie the browser holds, and counts for
     * nothing; one in the future counts from $now.
     */
    public static function cookieExpiresAt(?int $issuedAt, int $now, ?int $extendedAt = null): int
    {
        $issuedAt = min($issuedAt ?? $now, $now);
        if ($extendedAt === null || $extendedAt < $issuedAt) {
            return $issuedAt + self::COOKIE_LIFETIME_SECONDS;
        }

        return min($extendedAt, $now) + self::INSTALLED_APP_IDLE_LIFETIME_SECONDS;
    }

    /**
     * Whether the installed application's cookie is due to be sent again: it
     * never was, or not for a day. A date in the future (a clock stepped
     * back) is due too, so that the next one is dated right.
     */
    public static function isDueForExtension(?int $extendedAt, int $now): bool
    {
        return $extendedAt === null
            || $extendedAt > $now
            || $now - $extendedAt >= self::INSTALLED_APP_RENEWAL_INTERVAL_SECONDS;
    }

    /**
     * The options the session cookie is sent again with, from $now: the
     * flags start() set, and the installed application's lifetime.
     *
     * @return array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string}
     */
    public static function extendedCookieOptions(int $now): array
    {
        $params = session_get_cookie_params();

        return [
            'expires' => $now + self::INSTALLED_APP_IDLE_LIFETIME_SECONDS,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'],
        ];
    }

    /**
     * Send the open session's cookie again, to live the installed
     * application's lifetime from $now. Same name, same id, same flags: the
     * browser only learns a later end. False when it could not be sent;
     * true without sending anything when no cookie carries the session.
     */
    public static function sendExtendedCookie(int $now): bool
    {
        if (!filter_var(ini_get('session.use_cookies'), FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }
        $id = session_id();
        $name = session_name();
        if (!self::isActive() || $id === false || $id === '' || $name === false || headers_sent()) {
            return false;
        }

        return setcookie($name, $id, self::extendedCookieOptions($now));
    }

    /**
     * Where the session files live. PHP's own collector is not counted on
     * to empty it (issue #1537): Debian and Ubuntu ship with
     * `session.gc_probability = 0` and only clean their own directory, so
     * Task\PurgeSessionFilesHandler does it.
     */
    public static function savePath(): string
    {
        return dirname(__DIR__, 2) . '/storage/temp/sessions';
    }

    /**
     * Whether this cookie names a session the site still has. A made-up or
     * expired id has none: opening it would only create a new one.
     *
     * Only PHP's `files` handler has a file to look for; with another one the
     * answer is « maybe », and that is yes.
     */
    public static function mayHold(string $id): bool
    {
        if (preg_match('/^[A-Za-z0-9,-]{1,256}$/D', $id) !== 1) {
            return false;
        }

        return ini_get('session.save_handler') !== 'files' || is_file(self::savePath() . '/sess_' . $id);
    }

    /**
     * Start the session with secure settings.
     * Called once in the front controller boot sequence.
     */
    public static function start(): void
    {
        if (self::isActive()) {
            return;
        }

        $isHttps = RequestScheme::enforcesHttps($_SERVER);

        // Use a dedicated session save path to avoid OS-level temp cleanup issues
        $savePath = self::savePath();
        if (!is_dir($savePath)) {
            mkdir($savePath, 0700, true);
        }

        ini_set('session.save_path', $savePath);
        // Task\PurgeSessionFilesHandler reads this format to tell a passing
        // visit from a signed-in one (issue #1918): set, not assumed.
        ini_set('session.serialize_handler', 'php');
        ini_set('session.name', SessionlessRequest::COOKIE_NAME);
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_secure', $isHttps ? '1' : '0');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_lifetime', (string) self::COOKIE_LIFETIME_SECONDS);
        // The longest a file may be needed: a session file deleted before its
        // cookie expires would silently sign the user out.
        ini_set('session.gc_maxlifetime', (string) self::INSTALLED_APP_IDLE_LIFETIME_SECONDS);

        // Reopened in the same request (the id is kept after the early
        // close): PHP would send the cookie again with the 30-day lifetime,
        // replacing the installed application's extension or renewing a
        // cookie it never renews otherwise (issue #2261). What this request
        // had already sent stays the last word.
        $id = session_id();
        $reopened = $id !== false && $id !== '';
        $kept = self::sentCookieHeaders();
        session_start();
        if ($reopened) {
            self::restoreCookieHeaders($kept);
        }
        self::reopenIfPurged();
    }

    /**
     * The Set-Cookie headers this request has queued so far.
     *
     * @return list<string>
     */
    private static function sentCookieHeaders(): array
    {
        return array_values(preg_grep('/^Set-Cookie:/i', headers_list()) ?: []);
    }

    /**
     * Put back exactly the Set-Cookie headers queued before a session_start()
     * that should not have sent one.
     *
     * @param list<string> $kept
     */
    private static function restoreCookieHeaders(array $kept): void
    {
        if (headers_sent()) {
            return;
        }
        header_remove('Set-Cookie');
        foreach ($kept as $header) {
            header($header, false);
        }
    }

    /**
     * Put back a session file that was deleted while this request waited for
     * its lock (issue #2000).
     *
     * Task\PurgeSessionFilesHandler deletes a file under the lock PHP
     * takes: a request that had already opened it is then given the lock on
     * a file with no name, and all it writes is lost. The file is recreated
     * under the same id and reopened with the data this request read.
     *
     * Only for a session holding nothing but the passing keys, the one kind
     * the purge deletes while it is still valid. A file also goes when a
     * sign-in or a sign-out retires its id: what a waiting request read
     * then may carry the account, and is never brought back. No cookie is
     * sent either, so this request cannot replace the one those just set.
     *
     * Only PHP's `files` handler has a file to look for.
     */
    public static function reopenIfPurged(): void
    {
        $id = session_id();
        if (!self::isActive() || $id === false || $id === '' || ini_get('session.save_handler') !== 'files') {
            return;
        }

        $path = ini_get('session.save_path') . '/sess_' . $id;
        clearstatcache(true, $path);
        if (file_exists($path)) {
            return;
        }
        // Encoded and decoded whole: `$_SESSION` is SessionStore's to touch.
        $data = (string) session_encode();
        if (!PurgeSessionFilesHandler::isPassing($data)) {
            return;
        }

        session_abort();
        if (!@touch($path) || !@chmod($path, 0600)) {
            // Nothing to put back: carry on with a session as PHP opens it.
            session_start();

            return;
        }

        $kept = self::sentCookieHeaders();
        $started = session_start();
        self::restoreCookieHeaders($kept);
        if ($started && $data !== '') {
            session_decode($data);
        }
    }

    /**
     * Check if a session is active.
     */
    public static function isActive(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }
}
