<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

/**
 * push_subscription_request_log — one row per request to register a device
 * for push, for Core\Notification\PushSubscriptionThrottle's per-account
 * budget. See the table's own comment in schema/core.sql.
 *
 * created_at is stamped from PHP rather than left to the column's default,
 * for the reason Core\Help\Assistant\AssistantRateLimitRepository gives:
 * countSince() and purgeOlderThan() compare against a bound computed in
 * PHP, and one clock on both sides of that comparison is the whole point.
 */
class PushSubscriptionRequestLogRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    public function record(int $userAccountId): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO push_subscription_request_log (user_account_id, created_at) VALUES (?, ?)'
        );
        $stmt->execute([$userAccountId, (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
    }

    public function countSince(int $userAccountId, string $sinceDatetime): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM push_subscription_request_log WHERE user_account_id = ? AND created_at >= ?'
        );
        $stmt->execute([$userAccountId, $sinceDatetime]);

        return (int) $stmt->fetchColumn();
    }

    public function purgeOlderThan(string $beforeDatetime): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM push_subscription_request_log WHERE created_at < ?');
        $stmt->execute([$beforeDatetime]);
    }
}
