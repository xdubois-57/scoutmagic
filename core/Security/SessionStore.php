<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * The single place that touches $_SESSION for writes/removals. Application
 * code should never write to $_SESSION directly — public/index.php calls
 * session_write_close() early (before the DB connection/migration) to
 * avoid holding the session file lock for the whole request, which leaves
 * session_status() as PHP_SESSION_NONE for the rest of the request even
 * though $_SESSION itself stays populated and readable in memory. A write
 * made without reopening the session first is silently lost (never
 * persisted) — this class makes that impossible to forget by reopening
 * internally on every write/remove, instead of relying on each call site
 * to remember the guard (see the CsrfGuard/FlashMessage/WebAuthnService/
 * SetupController regressions this exact mistake caused).
 *
 * Reads never need to reopen anything: $_SESSION stays populated in
 * memory for the whole request regardless of write-close state.
 */
final class SessionStore
{
    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        self::ensureWritable();
        $_SESSION[$key] = $value;
    }

    /**
     * Set $key as the session's FIRST key, wherever it was before. For the
     * one value a reader of the raw file must find without parsing the rest
     * (AuthSession::COOKIE_EXTENDED_KEY, read by Task\PurgeSessionFilesHandler):
     * PHP writes the keys in their order, and later writes of other keys keep
     * it.
     */
    public static function prepend(string $key, mixed $value): void
    {
        self::ensureWritable();
        unset($_SESSION[$key]);
        $_SESSION = [$key => $value] + $_SESSION;
    }

    public static function remove(string ...$keys): void
    {
        self::ensureWritable();
        foreach ($keys as $key) {
            unset($_SESSION[$key]);
        }
    }

    /**
     * Reopens the session for writing if it was already closed. Exposed
     * for the rare caller that needs to pair a $_SESSION write with
     * another session function (e.g. session_regenerate_id()) —
     * set()/remove() already call this internally for the common case.
     */
    /**
     * Opens the session if this request did not — through SessionManager,
     * never a bare session_start() (issue #1537). A request served without
     * a session (Core\Security\SessionlessRequest) that ends up writing
     * one after all, a 404 page rendering a CSRF token for instance, must
     * get the same hardened cookie and the same directory as every other:
     * PHP's defaults would set PHPSESSID without HttpOnly, Secure or
     * SameSite, and write it where the session purge never looks.
     */
    public static function ensureWritable(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            SessionManager::start();
        }
    }
}
