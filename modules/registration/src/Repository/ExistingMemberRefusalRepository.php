<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Repository;

/**
 * registration_existing_member_refusals — the « enfant déjà membre »
 * refusals of the public form, counted per account and per address by
 * Service\ExistingMemberProbeLimiter (issue #1518, #1575 review). The
 * three operations of every rate-limit table in this tree
 * (ConfirmationSendRepository): record one, count since an instant, delete
 * before an instant — the count twice, once per axis.
 *
 * Every instant is passed in by the caller, already formatted on the
 * application clock ('Y-m-d H:i:s', Core\Config\AppClock): nothing here
 * reads the server's NOW() or leans on a column default, so the row and
 * the window it is compared with can never come from two different clocks.
 * The address arrives as its blind index; this class never sees it.
 */
class ExistingMemberRefusalRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /** One refusal, of a signed-in account ($userAccountId) or of an anonymous visitor (null). */
    public function record(?int $userAccountId, string $ipHash, string $at): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO registration_existing_member_refusals (user_account_id, ip_hash, created_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$userAccountId, $ipHash, $at]);
    }

    /** Refusals of this account at or after $sinceDatetime, whatever address it used. */
    public function countForAccountSince(int $userAccountId, string $sinceDatetime): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM registration_existing_member_refusals WHERE user_account_id = ? AND created_at >= ?'
        );
        $stmt->execute([$userAccountId, $sinceDatetime]);

        return (int) $stmt->fetchColumn();
    }

    /** Refusals from this address at or after $sinceDatetime, signed in or not, whatever the account. */
    public function countForAddressSince(string $ipHash, string $sinceDatetime): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM registration_existing_member_refusals WHERE ip_hash = ? AND created_at >= ?'
        );
        $stmt->execute([$ipHash, $sinceDatetime]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Deletes every row older than $beforeDatetime — Task\
     * PurgeConfirmationSendsHandler's daily sweep. Returns how many went.
     */
    public function deleteOlderThan(string $beforeDatetime): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM registration_existing_member_refusals WHERE created_at < ?');
        $stmt->execute([$beforeDatetime]);

        return $stmt->rowCount();
    }
}
