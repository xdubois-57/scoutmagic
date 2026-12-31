<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * What the « connexion renforcée » (issue #2261) reads and writes on an
 * account: the holder's own choice, `user_accounts.strong_auth_chosen_at`,
 * and whether the two pieces it needs are there — a password and an
 * authenticator app. One query for the three, since every sign-in and every
 * request of a signed-in session asks.
 */
class StrongAuthRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * The facts the policy decides from, or null for an unknown account.
     *
     * @return array{chosen: bool, has_password: bool, has_app: bool}|null
     */
    public function factsOf(int $userAccountId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.strong_auth_chosen_at, a.password_hash,
                    EXISTS (SELECT 1 FROM account_totp_secrets t WHERE t.user_account_id = a.id) AS has_app
             FROM user_accounts a WHERE a.id = ?'
        );
        $stmt->execute([$userAccountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'chosen' => ($row['strong_auth_chosen_at'] ?? null) !== null,
            'has_password' => ($row['password_hash'] ?? null) !== null,
            'has_app' => (bool) $row['has_app'],
        ];
    }

    /**
     * The same facts for every active account at once — the unit staff's
     * counter on Membres › Sécurité de la connexion (decision D7). One query,
     * whatever the number of accounts; a deactivated account cannot sign in
     * and is left out.
     *
     * @return array<int, array{chosen: bool, has_password: bool, has_app: bool}> by account id
     */
    public function factsOfActiveAccounts(): array
    {
        $stmt = $this->pdo->query(
            'SELECT a.id, a.strong_auth_chosen_at, a.password_hash,
                    EXISTS (SELECT 1 FROM account_totp_secrets t WHERE t.user_account_id = a.id) AS has_app
             FROM user_accounts a WHERE a.is_active = 1 ORDER BY a.id'
        );
        \assert($stmt !== false);
        $facts = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $facts[(int) $row['id']] = [
                'chosen' => ($row['strong_auth_chosen_at'] ?? null) !== null,
                'has_password' => ($row['password_hash'] ?? null) !== null,
                'has_app' => (bool) $row['has_app'],
            ];
        }

        return $facts;
    }

    /** Record the holder's choice; false when it was already recorded. */
    public function choose(int $userAccountId, \DateTimeImmutable $at): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts SET strong_auth_chosen_at = ? WHERE id = ? AND strong_auth_chosen_at IS NULL'
        );
        $stmt->execute([$at->format('Y-m-d H:i:s'), $userAccountId]);

        return $stmt->rowCount() > 0;
    }

    /** Forget the holder's choice; false when there was none. */
    public function unchoose(int $userAccountId): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE user_accounts SET strong_auth_chosen_at = NULL WHERE id = ? AND strong_auth_chosen_at IS NOT NULL'
        );
        $stmt->execute([$userAccountId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * The address no longer reaches any member (DetachedCredentialsService,
     * issue #2043): the choice and the app were the former holder's, and
     * left behind they would lock out whoever receives the address next —
     * the choice refusing the link, the app asking a code only the former
     * holder's phone produces. Both go with the password, in the caller's
     * transaction.
     */
    public function retire(int $userAccountId): void
    {
        $this->pdo->prepare('UPDATE user_accounts SET strong_auth_chosen_at = NULL WHERE id = ?')
            ->execute([$userAccountId]);
        $this->pdo->prepare('DELETE FROM account_totp_secrets WHERE user_account_id = ?')
            ->execute([$userAccountId]);
    }
}
