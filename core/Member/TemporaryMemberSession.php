<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Security\SessionStore;

/**
 * Owns the per-session "temporary member" override: one member_years.id an
 * admin has added to their own list of animés for the lifetime of the
 * session, so they can see the site as that member sees it and act on their
 * behalf.
 *
 * The stored value is a member_years.id and the time the override was set.
 * It is NEVER persisted to the database, holds no personal data, and is
 * cleared on logout — modeled on Core\ScoutYear\ScoutYearSession.
 *
 * **It lasts one hour** (MAX_DURATION_SECONDS, issue #2021): past that, get()
 * answers null, and Core\Member\TemporaryMemberExitJournal::endIfExpired()
 * journals the exit and drops it on the next request.
 *
 * One member at a time: set() replaces whatever was there. Role enforcement
 * (admin only) lives in Core\Member\Controller\TemporaryMemberController and
 * in Core\Member\SessionTemporaryMemberProvider, which re-checks the current
 * role on every request — this class only stores and reads the id, mirroring
 * ScoutYearSession and Core\View\ConfigurationMode.
 */
class TemporaryMemberSession
{
    public const MAX_DURATION_SECONDS = 3600;

    private const SESSION_KEY = '_temporary_member';

    /**
     * Store the temporarily-added member for the current session,
     * replacing any previous one and starting its hour again.
     */
    public static function set(int $memberYearId, ?int $now = null): void
    {
        SessionStore::set(self::SESSION_KEY, ['id' => $memberYearId, 'since' => $now ?? time()]);
    }

    /**
     * The temporarily-added member_years.id, or null when none is active —
     * an override past its hour included.
     */
    public static function get(): ?int
    {
        return self::isExpired() ? null : self::stored();
    }

    /**
     * The id held by the session, expired or not: what an exit is journaled
     * against.
     */
    public static function stored(): ?int
    {
        $value = SessionStore::get(self::SESSION_KEY);
        if (is_array($value)) {
            return isset($value['id']) ? (int) $value['id'] : null;
        }

        return $value !== null ? (int) $value : null;
    }

    /** When the override stops by itself, or null when none is held. */
    public static function expiresAt(): ?int
    {
        if (self::stored() === null) {
            return null;
        }
        $value = SessionStore::get(self::SESSION_KEY);

        // An override with no start time (set before the hour existed) is over.
        return (is_array($value) ? (int) ($value['since'] ?? 0) : 0) + self::MAX_DURATION_SECONDS;
    }

    /**
     * Impure: the clock moves, and the session can be reloaded between two calls.
     *
     * @phpstan-impure
     */
    public static function isExpired(?int $now = null): bool
    {
        $expiresAt = self::expiresAt();

        return $expiresAt !== null && ($now ?? time()) >= $expiresAt;
    }

    /**
     * Drop the temporary member. Called on logout, when configuration mode
     * is deactivated, at the end of its hour, and from the banner's own
     * "Retirer" control.
     */
    public static function clear(): void
    {
        SessionStore::remove(self::SESSION_KEY);
    }
}
