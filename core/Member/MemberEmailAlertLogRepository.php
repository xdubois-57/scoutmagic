<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

/**
 * The security alerts sent about a member's secondary addresses, one row
 * each — what MemberEmailService counts to bound them per member (issue
 * #1531, schema/core.sql: member_email_alert_log). An id and an instant,
 * never an address.
 */
class MemberEmailAlertLogRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /** @param string $since 'Y-m-d H:i:s' */
    public function countSince(int $memberId, string $since): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM member_email_alert_log WHERE member_id = ? AND created_at >= ?'
        );
        $stmt->execute([$memberId, $since]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Records one alert about $memberId, and forgets this member's rows
     * older than $forgetBefore: nothing reads past the window, so the table
     * stays small without a scheduled task.
     *
     * @param string $forgetBefore 'Y-m-d H:i:s'
     */
    public function record(int $memberId, string $forgetBefore): void
    {
        $this->pdo->prepare('DELETE FROM member_email_alert_log WHERE member_id = ? AND created_at < ?')
            ->execute([$memberId, $forgetBefore]);
        $this->pdo->prepare('INSERT INTO member_email_alert_log (member_id, created_at) VALUES (?, ?)')
            ->execute([$memberId, (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
    }
}
