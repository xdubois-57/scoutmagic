<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Config\AppClock;
use Core\Service\DateInput;

/**
 * How often an account recently made one gesture that writes to somebody
 * else, for the callers that bound it (issue #1934): a mailing's test send,
 * a seat request taken back, a family's change to one meeting.
 *
 * One table for all of them rather than one per module: an id, a scope and
 * an instant, nothing about what was written or to whom. $scope is the
 * caller's own key, ids included (« covoiturage.withdraw:12 »).
 *
 * Rows older than RETENTION_HOURS go with the next one written, so no
 * window may be longer than that. Times are stamped and compared in PHP:
 * one clock on both sides.
 */
class AccountActionLog
{
    public const RETENTION_HOURS = 24;

    public function __construct(private \PDO $pdo)
    {
    }

    public function record(string $scope, int $userAccountId): void
    {
        $now = AppClock::now();
        $this->pdo->prepare('DELETE FROM account_action_log WHERE created_at < ?')
            ->execute([$now->modify('-' . self::RETENTION_HOURS . ' hours')->format('Y-m-d H:i:s')]);
        $this->pdo->prepare('INSERT INTO account_action_log (user_account_id, scope, created_at) VALUES (?, ?, ?)')
            ->execute([$userAccountId, $scope, $now->format('Y-m-d H:i:s')]);
    }

    /**
     * Records the gesture when the account made it fewer than $max times
     * over the last $minutes; false, and nothing recorded, otherwise.
     *
     * Written first and counted after, up to its own row: requests sent
     * together would all read the same count and all pass if each looked
     * before writing.
     */
    public function claim(string $scope, int $userAccountId, int $max, int $minutes): bool
    {
        $this->record($scope, $userAccountId);
        $id = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM account_action_log
              WHERE user_account_id = ? AND scope = ? AND created_at > ? AND id <= ?'
        );
        $since = AppClock::now()->modify("-{$minutes} minutes")->format('Y-m-d H:i:s');
        $stmt->execute([$userAccountId, $scope, $since, $id]);
        if ((int) $stmt->fetchColumn() <= $max) {
            return true;
        }
        $this->pdo->prepare('DELETE FROM account_action_log WHERE id = ?')->execute([$id]);

        return false;
    }

    /**
     * When the account made this gesture over the last $minutes, oldest first.
     *
     * @return list<\DateTimeImmutable>
     */
    public function recent(string $scope, int $userAccountId, int $minutes): array
    {
        $now = AppClock::now();
        $stmt = $this->pdo->prepare(
            'SELECT created_at FROM account_action_log
              WHERE user_account_id = ? AND scope = ? AND created_at > ? ORDER BY created_at, id'
        );
        $stmt->execute([$userAccountId, $scope, $now->modify("-{$minutes} minutes")->format('Y-m-d H:i:s')]);

        return array_map(
            static fn($at): \DateTimeImmutable => DateInput::requireFromStorage(
                (string) $at,
                'account_action_log.created_at',
                $now->getTimezone()
            ),
            $stmt->fetchAll(\PDO::FETCH_COLUMN)
        );
    }
}
