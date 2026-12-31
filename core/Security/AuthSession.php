<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

class AuthSession
{
    private const SESSION_KEY = '_auth';

    /**
     * When the installed application last had this session's cookie sent
     * again (issue #2261, D17), a Unix timestamp. Outside `_auth` and FIRST
     * in the session (SessionStore::prepend()), so that
     * Task\PurgeSessionFilesHandler reads it at the head of the file without
     * unserializing anything. It is removed wherever PHP sends the cookie
     * itself — login(), logout(), markAuthenticatedNow() — because that
     * cookie carries the browser's 30 days again: the date always names the
     * cookie the browser holds.
     */
    public const COOKIE_EXTENDED_KEY = '_cookie_extended_at';

    /**
     * Log in: store user info in session. Regenerate session ID (SECURITY.md §2).
     * Authenticators pass the server generation captured before verifying
     * credentials; sessions without one cannot survive revalidation.
     *
     * 'issued_at' is what makes server-side revocation possible: it is
     * compared against user_accounts.sessions_valid_from on every request
     * (Core\Security\SessionRevalidator), so a password change can end
     * sessions that PHP's file-based session store gives us no way to
     * enumerate and delete directly.
     *
     * 'authenticated_at' is when this session last PROVED who it is
     * (Core\Security\RecentAuthentication, issue #1115). Every way of
     * logging in ends here — magic link, password, passkey — so a login is
     * by definition that proof. It starts equal to 'issued_at' but the two
     * drift apart: refreshIssuedAt() moves the revocation stamp without
     * moving this one.
     */
    public static function login(
        int $userAccountId,
        string $email,
        string $role,
        ?string $generation = null,
        ?int $credentialsReadAt = null
    ): void {
        SessionStore::ensureWritable();
        session_regenerate_id(true);
        SessionStore::remove(self::COOKIE_EXTENDED_KEY);

        $now = time();
        SessionStore::set(self::SESSION_KEY, [
            'user_account_id' => $userAccountId,
            'email' => $email,
            'role' => $role,
            // The date revocation is judged on. A password login gives the
            // time it READ the password, not the time it finished checking
            // it: a reset committing in between must still end this session
            // (issue #2099).
            'issued_at' => $credentialsReadAt ?? $now,
            'authenticated_at' => $now,
            'generation' => $generation,
        ]);
    }

    /**
     * Log out: clear auth data from session. Regenerate session ID.
     */
    public static function logout(): void
    {
        SessionStore::ensureWritable();

        SessionStore::remove(self::SESSION_KEY, self::COOKIE_EXTENDED_KEY);
        session_regenerate_id(true);
    }

    /**
     * Check if a user is currently authenticated.
     */
    public static function isAuthenticated(): bool
    {
        $auth = SessionStore::get(self::SESSION_KEY, []);
        return isset($auth['user_account_id']);
    }

    /**
     * Get the current user's account ID, or null if not authenticated.
     */
    public static function getUserAccountId(): ?int
    {
        $auth = SessionStore::get(self::SESSION_KEY, []);
        return $auth['user_account_id'] ?? null;
    }

    /**
     * Get the current user's email, or null.
     */
    public static function getEmail(): ?string
    {
        $auth = SessionStore::get(self::SESSION_KEY, []);
        return $auth['email'] ?? null;
    }

    /**
     * Whether $email is this session's own address, compared lower-cased and
     * trimmed (issue #1536). False for a session that is not signed in.
     */
    public static function isOwnAddress(string $email): bool
    {
        $own = self::getEmail();

        return $own !== null && strtolower(trim($own)) === strtolower(trim($email));
    }

    /**
     * Get the current user's effective role, or 'public'.
     */
    public static function getRole(): string
    {
        $auth = SessionStore::get(self::SESSION_KEY, []);
        return $auth['role'] ?? 'public';
    }

    /**
     * Replace the session's cached role — used by Core\Security\
     * SessionRevalidator when re-resolving it against current data, so a
     * demotion takes effect on the member's next request instead of
     * lingering until the 30-day session cookie finally expires.
     */
    public static function setRole(string $role): void
    {
        $before = SessionStore::get(self::SESSION_KEY, []);
        if (!isset($before['user_account_id'])) {
            return;
        }

        $auth = self::reopenedIdentity($before);
        if ($auth === null) {
            return;
        }

        $auth['role'] = $role;
        SessionStore::set(self::SESSION_KEY, $auth);
    }

    /**
     * When this session was established, as a Unix timestamp. Null for a
     * session predating this field (issued before the revocation stamp
     * shipped) — treated as "unknown, therefore revoked" by
     * Core\Security\SessionRevalidator whenever the account carries a
     * sessions_valid_from at all.
     */
    public static function getIssuedAt(): ?int
    {
        $auth = SessionStore::get(self::SESSION_KEY, []);
        $issuedAt = $auth['issued_at'] ?? null;

        return is_int($issuedAt) ? $issuedAt : null;
    }

    /** Legacy or malformed sessions have no trustworthy installation epoch. */
    public static function getGeneration(): ?string
    {
        $auth = SessionStore::get(self::SESSION_KEY, []);
        $value = $auth['generation'] ?? null;

        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1 ? $value : null;
    }

    /**
     * Re-stamp this session as issued now. Called right after a member
     * changes their OWN password: the change revokes every session for the
     * account, and this exempts the tab they are actively using — the
     * usual "you stay logged in here, everywhere else is signed out".
     *
     * It does NOT count as a fresh authentication (authenticatedAt() is
     * left alone): it also runs after a FIRST password is set, which
     * proves nothing about who is at the keyboard. A caller that has just
     * checked a secret — the current password — says so itself with
     * markAuthenticatedNow().
     *
     * **$at is the stamp of the write that authorises the refresh, never the
     * time the refresh happens to run.** Between the write and this call
     * another request may have signed everywhere out; re-issuing at « now »
     * would date the session after that revocation and revive it. Re-issued at
     * the write's own stamp it stays dated before any later revocation, while
     * still equal to its own stamp, which is not revoked (review of #1374).
     */
    public static function refreshIssuedAt(?int $at = null): void
    {
        $before = SessionStore::get(self::SESSION_KEY, []);
        if (!isset($before['user_account_id'])) {
            return;
        }

        $auth = self::reopenedIdentity($before);
        if ($auth === null) {
            return;
        }

        $auth['issued_at'] = $at ?? time();
        SessionStore::set(self::SESSION_KEY, $auth);
    }

    /**
     * When this session last proved who it is — a login by any method, or
     * markAuthenticatedNow() — as a Unix timestamp. Null for a session
     * that predates this field, which therefore never counts as recent.
     */
    public static function authenticatedAt(): ?int
    {
        $auth = SessionStore::get(self::SESSION_KEY, []);
        $at = $auth['authenticated_at'] ?? null;

        return is_int($at) ? $at : null;
    }

    /**
     * When the browser last received this session's cookie from PHP, as a
     * Unix timestamp — the start of its 30-day lifetime, since PHP sends the
     * cookie only when the id is (re)issued (the installed application's
     * extension is cookieExtendedAt(), counted on top of it). The id rotates
     * exactly where 'authenticated_at' is stamped: login() and
     * markAuthenticatedNow().
     * Not 'issued_at': refreshIssuedAt() moves that without a new cookie.
     * A session predating 'authenticated_at' falls back to 'issued_at'.
     */
    public static function cookieIssuedAt(): ?int
    {
        return self::authenticatedAt() ?? self::getIssuedAt();
    }

    /**
     * When the installed application last had this session's cookie sent
     * again, or null when it never did since the cookie was last issued.
     */
    public static function cookieExtendedAt(): ?int
    {
        $at = SessionStore::get(self::COOKIE_EXTENDED_KEY);

        return is_int($at) ? $at : null;
    }

    /**
     * Send this signed-in session's cookie again with the installed
     * application's lifetime, and date it (issue #2261, D17). Answers
     * whether it did.
     *
     * Only ever lengthens a session already held: nothing happens without
     * an identity, and the session is reopened first and must still hold the
     * same one (reopenedIdentity()). Neither 'issued_at' nor
     * 'authenticated_at' moves, so sessions_valid_from still ends it, and an
     * extension never counts as a proof of identity. The session is reopened
     * only on the day's due request, and checked again once reopened: when
     * another request extended it meanwhile, nothing is sent twice.
     */
    public static function extendCookie(int $now): bool
    {
        // Read from the copy in memory first: on the other requests of the
        // day, the session file is neither reopened nor locked again.
        if (!SessionManager::isDueForExtension(self::cookieExtendedAt(), $now)) {
            return false;
        }
        $before = SessionStore::get(self::SESSION_KEY, []);
        if (!is_array($before) || !isset($before['user_account_id']) || self::reopenedIdentity($before) === null) {
            return false;
        }
        // Read again from the reopened session: another request may have
        // extended it since this one read its copy.
        $reopenedAt = SessionStore::get(self::COOKIE_EXTENDED_KEY);
        if (!SessionManager::isDueForExtension(is_int($reopenedAt) ? $reopenedAt : null, $now)) {
            return false;
        }
        if (!SessionManager::sendExtendedCookie($now)) {
            return false;
        }

        SessionStore::prepend(self::COOKIE_EXTENDED_KEY, $now);

        return true;
    }

    /**
     * Record that this already-signed-in session has just proved its
     * identity again: a magic link for the same account collected while
     * signed in, or the current password checked by « Mon compte ».
     *
     * It rotates the session id, as login() does: the fresh window is
     * what lets the session add a passkey or a device credential, and a
     * copy of the old cookie (a shared computer, a stolen session) must
     * not share in it. With the old id destroyed, only the request that
     * proved itself keeps the session. Everything else in it stays.
     *
     * **The session is reopened FIRST, and what is stamped is what the
     * reopened session holds** (#1256) — never the copy this request read
     * before reopening it. `public/index.php` closes the session early, so
     * `$_SESSION` is a snapshot by the time this runs, and another request
     * may have signed it out, or renewed it, in between: that renewal is
     * precisely what the old id's destruction is for. Writing the snapshot
     * back would put the identity of a session that no longer exists into
     * the one the cookie now designates, with a fresh window on it — the
     * right to add a passkey, handed to the very copy of the cookie this
     * method exists to shut out. When the reopened session no longer holds
     * the same account and generation, nothing is written and the id is not
     * rotated: nothing was proved.
     *
     * Answers whether the stamp was written, so a caller that records the
     * reconfirmation (AuthController::admit(), issue #1458) records nothing
     * when it was not. Callers that only stamp may ignore it.
     */
    public static function markAuthenticatedNow(): bool
    {
        $before = SessionStore::get(self::SESSION_KEY, []);
        if (!isset($before['user_account_id'])) {
            return false;
        }

        $auth = self::reopenedIdentity($before);
        if ($auth === null) {
            return false;
        }

        session_regenerate_id(true);
        SessionStore::remove(self::COOKIE_EXTENDED_KEY);

        $auth['authenticated_at'] = time();
        SessionStore::set(self::SESSION_KEY, $auth);

        return true;
    }

    /**
     * Whether the last proof of identity is at most $seconds old. False
     * when signed out, when the session predates the field, and when the
     * stamp lies in the future (a clock stepped backwards proves nothing).
     *
     * @param int|null $now the current Unix time; null reads the clock
     */
    public static function authenticatedWithin(int $seconds, ?int $now = null): bool
    {
        if (!self::isAuthenticated()) {
            return false;
        }
        $at = self::authenticatedAt();
        if ($at === null) {
            return false;
        }
        $age = ($now ?? time()) - $at;

        return $age >= 0 && $age <= $seconds;
    }

    /**
     * Store linked member year IDs in session.
     *
     * @param int[] $memberYearIds
     */
    public static function setLinkedMembers(array $memberYearIds): void
    {
        $auth = self::reopenedIdentity(SessionStore::get(self::SESSION_KEY, []));
        if ($auth === null) {
            return;
        }

        $auth['linked_members'] = $memberYearIds;
        SessionStore::set(self::SESSION_KEY, $auth);
    }

    /**
     * Get linked member year IDs from session.
     *
     * @return int[]
     */
    public static function getLinkedMembers(): array
    {
        $auth = SessionStore::get(self::SESSION_KEY, []);
        return $auth['linked_members'] ?? [];
    }

    /**
     * Reopens the session and hands back the `_auth` it holds NOW — or null
     * when that is no longer the identity this request started from (#1256).
     *
     * **Why every write of `_auth` goes through here.** `public/index.php`
     * closes the session at once, so `$_SESSION` is a snapshot the whole
     * request long, and a write that reads it, reopens the session and then
     * stores the snapshot overwrites what another request did in between:
     * a sign-out, an id renewal, another account's session. `session_start()`
     * replaces `$_SESSION` with what is stored, so what is returned here is
     * the stored truth, and the caller changes THAT.
     *
     * Same identity means the same account and the same installation
     * generation. Anything else — the session emptied, another account,
     * another generation — is not ours to write to, and the caller stops.
     * A session that held no identity at all before (the caller has none to
     * defend) is compared on that: it must still hold none.
     *
     * @param mixed $before `_auth` as this request read it before reopening
     * @return array<string, mixed>|null
     */
    private static function reopenedIdentity(mixed $before): ?array
    {
        $before = is_array($before) ? $before : [];

        SessionStore::ensureWritable();

        $after = SessionStore::get(self::SESSION_KEY, []);
        $after = is_array($after) ? $after : [];

        if (($after['user_account_id'] ?? null) !== ($before['user_account_id'] ?? null)
            || ($after['generation'] ?? null) !== ($before['generation'] ?? null)
        ) {
            return null;
        }

        return $after;
    }
}
