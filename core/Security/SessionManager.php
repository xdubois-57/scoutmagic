<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Http\RequestScheme;

class SessionManager
{
    // 30 days (Notifications Lot 2 §8) — an installed PWA must not demand
    // a fresh magic link every few days. A session-only cookie (the
    // previous setting, lifetime 0) is wiped by many mobile OSes/browsers
    // on every standalone-app relaunch, which reads to the user as
    // "logged out constantly". gc_maxlifetime is raised to match so PHP's
    // own session GC doesn't purge the server-side session file before
    // the cookie itself expires — a cookie surviving longer than its
    // backing session data would otherwise silently re-log the user out.
    public const COOKIE_LIFETIME_SECONDS = 30 * 24 * 60 * 60;

    /**
     * When the signed-in session's cookie expires, in seconds since the epoch.
     *
     * The cookie carries its lifetime only when the session id is (re)issued —
     * at login — and PHP does not send it again on later visits, so its end is
     * counted from the session's issue time, never from the current request.
     * An unknown or future issue time falls back to $now: the earlier bound.
     */
    public static function cookieExpiresAt(?int $issuedAt, int $now): int
    {
        return min($issuedAt ?? $now, $now) + self::COOKIE_LIFETIME_SECONDS;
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
        ini_set('session.gc_maxlifetime', (string) self::COOKIE_LIFETIME_SECONDS);

        session_start();
        self::reopenIfPurged();
    }

    /**
     * Move off a session file that was deleted while this request waited for
     * its lock (issue #2000).
     *
     * Task\PurgeSessionFilesHandler deletes a file under the lock PHP
     * takes: a request that had already opened it is then given the lock on
     * a file with no name, and all it writes is lost. The file is gone from
     * the directory, and this request still holds what it read: reopening
     * gives it a new id (strict mode refuses the one with no file) and a new
     * cookie, and the data is carried over. Once the lock is ours the purge
     * cannot take the file, so one look is enough.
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
        $data = session_encode();
        session_abort();
        session_start();
        if (is_string($data) && $data !== '') {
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
