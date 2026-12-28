<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Creation;

use Core\Database\ConstraintViolation;

/**
 * `creation_claims`: one row per (owner, action, token) being used or
 * already used — see `schema/core.sql`. The UNIQUE key decides who creates;
 * nothing here reads first and writes after.
 */
class CreationClaimRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    /** @return bool true when this call wrote the row, false when it was there already */
    public function insert(string $owner, string $action, string $token): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO creation_claims (owner_key, action, token, object_id, claimed_at) VALUES (?, ?, ?, NULL, ?)'
        );

        try {
            $stmt->execute([$owner, $action, $token, (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        } catch (\PDOException $e) {
            if (!ConstraintViolation::isDuplicateKey($e)) {
                throw $e;
            }

            return false;
        }

        return true;
    }

    /** The object this token created, or null when it created none (yet). */
    public function findObjectId(string $owner, string $action, string $token): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT object_id FROM creation_claims WHERE owner_key = ? AND action = ? AND token = ?'
        );
        $stmt->execute([$owner, $action, $token]);
        $id = $stmt->fetchColumn();

        return $id === false || $id === null ? null : (int) $id;
    }

    /** Dates a claim from now: the purge goes by that date alone. */
    public function renew(string $owner, string $action, string $token): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE creation_claims SET claimed_at = ? WHERE owner_key = ? AND action = ? AND token = ?'
        );
        $stmt->execute([(new \DateTimeImmutable())->format('Y-m-d H:i:s'), $owner, $action, $token]);
    }

    public function recordObject(string $owner, string $action, string $token, int $objectId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE creation_claims SET object_id = ? WHERE owner_key = ? AND action = ? AND token = ?'
        );
        $stmt->execute([$objectId, $owner, $action, $token]);
    }

    /**
     * Gives back a token that created nothing. The condition is the row's
     * own state, not what the caller remembers: an object recorded inside a
     * transaction that was then rolled back is not recorded.
     */
    public function deleteUnused(string $owner, string $action, string $token): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM creation_claims WHERE owner_key = ? AND action = ? AND token = ? AND object_id IS NULL'
        );
        $stmt->execute([$owner, $action, $token]);
    }

    /** @return int the number of claims dropped */
    public function deleteClaimedBefore(string $cutoff): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM creation_claims WHERE claimed_at < ?');
        $stmt->execute([$cutoff]);

        return $stmt->rowCount();
    }
}
