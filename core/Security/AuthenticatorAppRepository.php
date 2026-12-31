<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Service\DateInput;

/**
 * `account_totp_secrets` (issue #2261): one authenticator app per account,
 * its secret encrypted under its own context, and the last period accepted.
 *
 * The secret leaves this class decrypted only through secretOf(), for the
 * service that computes the codes; find() carries the dates and nothing
 * else.
 */
class AuthenticatorAppRepository
{
    /** The EncryptionService context of the secret: its table and column. */
    public const SECRET_CONTEXT = 'account_totp_secrets.secret';

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    public function find(int $userAccountId): ?AuthenticatorApp
    {
        $stmt = $this->pdo->prepare(
            'SELECT created_at, last_used_at FROM account_totp_secrets WHERE user_account_id = ?'
        );
        $stmt->execute([$userAccountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return new AuthenticatorApp(
            DateInput::requireFromStorage((string) $row['created_at'], 'account_totp_secrets.created_at'),
            DateInput::fromStorage(isset($row['last_used_at']) ? (string) $row['last_used_at'] : null)
        );
    }

    public function exists(int $userAccountId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM account_totp_secrets WHERE user_account_id = ?');
        $stmt->execute([$userAccountId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The raw secret and the last period accepted, or null without an app.
     *
     * @return array{secret: string, last_accepted_period: int|null}|null
     */
    public function secretOf(int $userAccountId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT secret_encrypted, last_accepted_period FROM account_totp_secrets WHERE user_account_id = ?'
        );
        $stmt->execute([$userAccountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'secret' => $this->encryption->decrypt((string) $row['secret_encrypted'], self::SECRET_CONTEXT),
            'last_accepted_period' => $row['last_accepted_period'] === null ? null : (int) $row['last_accepted_period'],
        ];
    }

    /**
     * Write the account's app, replacing the one it had in the same
     * statement: the old app works until this runs, and not after.
     * $acceptedPeriod is the period of the code that proved the new one,
     * so that code cannot be replayed at the next login.
     *
     * @return bool whether an app was replaced (false: a first one)
     */
    public function save(int $userAccountId, string $secret, int $acceptedPeriod): bool
    {
        $encrypted = $this->encryption->encrypt($secret, self::SECRET_CONTEXT);
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        // The ciphertext always differs (a fresh IV), so a row that exists
        // is a row changed: rowCount() means the same on every engine here.
        if ($this->replace($userAccountId, $encrypted, $now, $acceptedPeriod)) {
            return true;
        }

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO account_totp_secrets
                    (user_account_id, secret_encrypted, created_at, last_used_at, last_accepted_period)
                 VALUES (?, ?, ?, NULL, ?)'
            );
            $stmt->bindValue(1, $userAccountId, \PDO::PARAM_INT);
            $stmt->bindValue(2, $encrypted, \PDO::PARAM_LOB);
            $stmt->bindValue(3, $now);
            $stmt->bindValue(4, $acceptedPeriod, \PDO::PARAM_INT);
            $stmt->execute();

            return false;
        } catch (\PDOException $e) {
            // Another request of the same account wrote one in between: this
            // one, proved by its own code, replaces it.
            if ($this->replace($userAccountId, $encrypted, $now, $acceptedPeriod)) {
                return true;
            }
            throw $e;
        }
    }

    /**
     * save(), and $alongside in the same transaction: both are written, or
     * neither (issue #2261, the assistant's app and password).
     *
     * @param \Closure(): bool $alongside false undoes the app too
     * @return bool|null whether an app was replaced; null when $alongside refused
     */
    public function saveAlongside(int $userAccountId, string $secret, int $acceptedPeriod, \Closure $alongside): ?bool
    {
        $this->pdo->beginTransaction();
        try {
            $replaced = $this->save($userAccountId, $secret, $acceptedPeriod);
            if (!$alongside()) {
                $this->pdo->rollBack();
                return null;
            }
            $this->pdo->commit();

            return $replaced;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Take $period as the last one accepted, if it is later than the last
     * one: one conditional UPDATE, so two requests carrying the same code
     * cannot both be accepted.
     */
    public function acceptPeriod(int $userAccountId, int $period): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE account_totp_secrets SET last_accepted_period = ?, last_used_at = ?
             WHERE user_account_id = ? AND (last_accepted_period IS NULL OR last_accepted_period < ?)'
        );
        $stmt->execute([$period, (new \DateTimeImmutable())->format('Y-m-d H:i:s'), $userAccountId, $period]);

        return $stmt->rowCount() === 1;
    }

    /** @return bool whether there was an app to remove */
    public function delete(int $userAccountId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM account_totp_secrets WHERE user_account_id = ?');
        $stmt->execute([$userAccountId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Replace the account's row, if it has one: whether it did.
     *
     * @phpstan-impure a second call can answer otherwise, a row having been
     *                 written in between — the reason save() calls it again.
     */
    private function replace(int $userAccountId, string $encrypted, string $now, int $acceptedPeriod): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE account_totp_secrets
             SET secret_encrypted = ?, created_at = ?, last_used_at = NULL, last_accepted_period = ?
             WHERE user_account_id = ?'
        );
        $stmt->bindValue(1, $encrypted, \PDO::PARAM_LOB);
        $stmt->bindValue(2, $now);
        $stmt->bindValue(3, $acceptedPeriod, \PDO::PARAM_INT);
        $stmt->bindValue(4, $userAccountId, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }
}
