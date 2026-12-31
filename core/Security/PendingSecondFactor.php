<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * « Mot de passe juste, code attendu » (issue #2261, decision D10): what a
 * password login of an account with an authenticator app leaves in the
 * session while the code is typed. Nobody is signed in by it —
 * AuthSession::login() is called only once the code is right, by
 * AuthController::admit().
 *
 * **Bound to this session, and to the page that typed the password.**
 * Like PendingMagicLink's poll token, remember() hands that page a token
 * of 32 random bytes, of which the session keeps only the SHA-256; the
 * code is accepted with it and without it is refused. A copy of the
 * session cookie therefore cannot finish somebody else's login either.
 *
 * **Five minutes**, from the password: past TTL_SECONDS the password is
 * asked again. The state also records what the session must be dated from
 * — the instant the password was read (PasswordAuthMethod::attempt()) —
 * so a password changed while the code was being typed still ends the
 * session the code opens (issue #2099).
 */
final class PendingSecondFactor
{
    private const SESSION_KEY = '_pending_second_factor';

    public const TTL_SECONDS = 300;

    /**
     * @return string the token for the page that typed the password, and nobody else
     */
    public static function remember(
        int $userAccountId,
        string $email,
        ?string $generation,
        ?string $policyShown,
        ?int $credentialsReadAt,
        ?int $now = null
    ): string {
        $token = bin2hex(random_bytes(32));
        SessionStore::set(self::SESSION_KEY, [
            'user_account_id' => $userAccountId,
            'email' => $email,
            'generation' => $generation,
            'policy_shown' => $policyShown,
            'credentials_read_at' => $credentialsReadAt,
            'started_at' => $now ?? time(),
            'token_hash' => hash('sha256', $token),
        ]);

        return $token;
    }

    /**
     * The pending login $token belongs to, or null: no pending login, a
     * token that is not this page's, another installation generation, or
     * more than TTL_SECONDS since the password. Read, not spent — a wrong
     * code may be typed again — and forgotten by forget() once used.
     *
     * @return array{user_account_id: int, email: string, policy_shown: string|null,
     *               credentials_read_at: int|null}|null
     */
    public static function find(?string $token, ?string $generation, ?int $now = null): ?array
    {
        $pending = SessionStore::get(self::SESSION_KEY);
        if (!is_array($pending) || !is_string($token) || $token === '') {
            return null;
        }
        $tokenHash = $pending['token_hash'] ?? null;
        if (!is_string($tokenHash) || !hash_equals($tokenHash, hash('sha256', $token))) {
            return null;
        }
        if (!is_int($pending['started_at'] ?? null) || ($now ?? time()) - $pending['started_at'] > self::TTL_SECONDS) {
            return null;
        }
        $storedGeneration = $pending['generation'] ?? null;
        if ($generation !== null && (!is_string($storedGeneration) || !hash_equals($generation, $storedGeneration))) {
            return null;
        }
        if (!is_int($pending['user_account_id'] ?? null) || !is_string($pending['email'] ?? null)) {
            return null;
        }

        return [
            'user_account_id' => $pending['user_account_id'],
            'email' => $pending['email'],
            'policy_shown' => is_string($pending['policy_shown'] ?? null) ? $pending['policy_shown'] : null,
            'credentials_read_at' => is_int($pending['credentials_read_at'] ?? null)
                ? $pending['credentials_read_at']
                : null,
        ];
    }

    public static function forget(): void
    {
        SessionStore::remove(self::SESSION_KEY);
    }
}
