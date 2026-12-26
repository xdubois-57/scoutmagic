<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Database\ConstraintViolation;

/** `firewall_used_puzzles`: the puzzles already spent, kept until they expire (D7). */
class UsedPuzzleRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /** False when it was spent before: the primary key decides, so two answers sent at once cannot both pass. */
    public function spend(string $challenge, \DateTimeImmutable $expiresAt): bool
    {
        try {
            $this->pdo->prepare('INSERT INTO firewall_used_puzzles (challenge, expires_at) VALUES (?, ?)')
                ->execute([$challenge, $expiresAt->format('Y-m-d H:i:s')]);

            return true;
        } catch (\PDOException $e) {
            if (ConstraintViolation::isDuplicateKey($e)) {
                return false;
            }
            throw $e;
        }
    }

    public function deleteExpired(\DateTimeImmutable $now): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM firewall_used_puzzles WHERE expires_at <= ?');
        $stmt->execute([$now->format('Y-m-d H:i:s')]);

        return $stmt->rowCount();
    }
}
