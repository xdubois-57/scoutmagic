<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\HumanCheck;

use Core\Database\AdvisoryLock;

class HumanCheckRateLimitRepository
{
    private const LOCK_WAIT_SECONDS = 5;

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * created_at is stamped from PHP rather than left to the column's
     * DEFAULT CURRENT_TIMESTAMP, because countSince() and deleteOlderThan()
     * below both filter on it with a bound value computed in PHP. One clock
     * on both sides of that comparison is the whole point: a window whose
     * lower bound sits ahead of every row in the table is a limiter that
     * never fires.
     */
    public function record(string $ipHash, string $formKey): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO human_check_rate_limits (ip_hash, form_key, created_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$ipHash, $formKey, (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
    }

    /**
     * Number of $formKey submissions by this IP hash since $sinceDatetime
     * ('Y-m-d H:i:s') — HumanCheckService compares this against the
     * configured ceiling.
     */
    public function countSince(string $ipHash, string $formKey, string $sinceDatetime): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM human_check_rate_limits WHERE ip_hash = ? AND form_key = ? AND created_at >= ?'
        );
        $stmt->execute([$ipHash, $formKey, $sinceDatetime]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Counts one more submission unless $ceiling is already reached since
     * $sinceDatetime, and says whether it was admitted — the count and the
     * insert as one step, under a lock on this source and form, so that
     * requests sent together cannot all read the count before any added to
     * it (issue #2043). The wait is bounded and the section is two short
     * queries; a lock not obtained refuses: the request is not known to be
     * within the limit.
     */
    public function admit(string $ipHash, string $formKey, string $sinceDatetime, int $ceiling): bool
    {
        $lock = 'human-check:' . $formKey . ':' . $ipHash;
        if (!AdvisoryLock::acquire($this->pdo, $lock, self::LOCK_WAIT_SECONDS)) {
            return false;
        }
        try {
            if ($this->countSince($ipHash, $formKey, $sinceDatetime) >= $ceiling) {
                return false;
            }
            $this->record($ipHash, $formKey);

            return true;
        } finally {
            AdvisoryLock::release($this->pdo, $lock);
        }
    }

    /**
     * Deletes every row older than $beforeDatetime — Task\
     * PurgeHumanCheckRateLimitsHandler's scheduled cleanup.
     */
    public function deleteOlderThan(string $beforeDatetime): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM human_check_rate_limits WHERE created_at < ?');
        $stmt->execute([$beforeDatetime]);

        return $stmt->rowCount();
    }
}
