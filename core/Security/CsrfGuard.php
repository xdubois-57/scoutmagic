<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

class CsrfGuard
{
    private const TOKEN_KEY = '_csrf_token';

    /**
     * Whether this request handed in a token that was refused and none that
     * was accepted — what the application firewall counts as a refused form
     * (Core\Security\Firewall, #2108). Kept here because ~120 controllers
     * refuse in their own words and none reports it.
     */
    private static bool $refused = false;
    private static bool $accepted = false;

    public static function refusedThisRequest(): bool
    {
        return self::$refused && !self::$accepted;
    }

    /** For the tests, which serve several requests in one process. */
    public static function forgetOutcome(): void
    {
        self::$refused = false;
        self::$accepted = false;
    }

    /**
     * Get or generate a CSRF token. Reuses existing session token if present.
     */
    public static function generateToken(): string
    {
        $existing = SessionStore::get(self::TOKEN_KEY);
        if (!empty($existing)) {
            return $existing;
        }

        $token = bin2hex(random_bytes(32));
        SessionStore::set(self::TOKEN_KEY, $token);

        return $token;
    }

    /**
     * Validate a submitted token against the session token.
     * Returns true if valid, false if invalid or missing.
     */
    public static function validateToken(?string $submittedToken): bool
    {
        $valid = self::matches($submittedToken);
        if ($valid) {
            self::$accepted = true;
        } else {
            self::$refused = true;
        }

        return $valid;
    }

    private static function matches(?string $submittedToken): bool
    {
        if ($submittedToken === null || $submittedToken === '') {
            return false;
        }

        $sessionToken = SessionStore::get(self::TOKEN_KEY);

        if ($sessionToken === null) {
            return false;
        }

        return hash_equals($sessionToken, $submittedToken);
    }

    /**
     * Validate CSRF token from either form body or X-CSRF-Token header.
     * Checks body field first, then header.
     */
    public static function validateRequest(): bool
    {
        // Check form body
        $bodyToken = $_POST[self::TOKEN_KEY] ?? null;
        if (is_string($bodyToken) && self::validateToken($bodyToken)) {
            return true;
        }

        // Check X-CSRF-Token header
        $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (is_string($headerToken) && self::validateToken($headerToken)) {
            return true;
        }

        return false;
    }
}
