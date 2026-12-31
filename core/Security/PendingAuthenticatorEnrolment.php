<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * The secret of an authenticator app being added, kept in the session
 * until its first code is right (issue #2261, decision D13).
 *
 * Nothing is written to the account before that code: an enrolment
 * abandoned on any step — the page closed, the phone left in a drawer —
 * changes nothing, and « Changer de téléphone » leaves the old app working
 * meanwhile. The same secret is shown again if the page is reloaded within
 * TTL_SECONDS, so an app that has already scanned it still matches; past
 * that, or for another account signed in on the same browser, a new one
 * is drawn.
 */
final class PendingAuthenticatorEnrolment
{
    private const SESSION_KEY = '_pending_authenticator_enrolment';

    /** Half an hour: ample for installing an app, short for a secret left behind. */
    public const TTL_SECONDS = 1800;

    /** The secret being added for $userAccountId: the pending one if still fresh, otherwise a new one. */
    public static function secretFor(int $userAccountId, ?int $now = null): string
    {
        $now ??= time();
        $pending = self::pendingFor($userAccountId, $now);
        if ($pending !== null) {
            return $pending;
        }

        $secret = random_bytes(Totp::SECRET_BYTES);
        SessionStore::set(self::SESSION_KEY, [
            'user_account_id' => $userAccountId,
            'secret' => base64_encode($secret),
            'started_at' => $now,
        ]);

        return $secret;
    }

    /** The secret pending for $userAccountId, or null — none, another account's, or too old. */
    public static function pendingFor(int $userAccountId, ?int $now = null): ?string
    {
        $pending = SessionStore::get(self::SESSION_KEY);
        if (
            !is_array($pending)
            || ($pending['user_account_id'] ?? null) !== $userAccountId
            || !is_int($pending['started_at'] ?? null)
            || ($now ?? time()) - $pending['started_at'] > self::TTL_SECONDS
            || !is_string($pending['secret'] ?? null)
        ) {
            return null;
        }

        $secret = base64_decode($pending['secret'], true);

        return $secret === false || strlen($secret) !== Totp::SECRET_BYTES ? null : $secret;
    }

    public static function forget(): void
    {
        SessionStore::remove(self::SESSION_KEY);
    }
}
