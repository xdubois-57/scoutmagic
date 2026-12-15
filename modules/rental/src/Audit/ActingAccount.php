<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Audit;

/**
 * The account behind the actions of this request that name no member
 * (issue #1418).
 *
 * A superadmin acts in Locations as their account, never as a member
 * (issue #1355, D3): the first member linked to their address may be a
 * child they are the parent of. Every `*_by_member_id` column then stays
 * empty, and the `*_by_account_id` column beside it names the account —
 * the same account the booking's history names ({@see BookingAudit}).
 *
 * One instance per request, shared by BookingAudit and every repository
 * that records an author: the controller sets it once, from the session,
 * and nothing a form carries ever reaches it. Left unset — the scheduler,
 * a manager who is a member — every account column stays empty, so an
 * automatic action keeps having no author.
 */
final class ActingAccount
{
    private ?int $accountId = null;

    /**
     * From now on, in this request, an action recorded without a member is
     * this account's.
     */
    public function actAs(?int $accountId): void
    {
        $this->accountId = $accountId !== null && $accountId > 0 ? $accountId : null;
    }

    public function accountId(): ?int
    {
        return $this->accountId;
    }

    /**
     * The account to record beside `$memberId`: none when a member is
     * named — a member stays the author, D3 never derives one from the
     * other — and the acting account otherwise.
     */
    public function besideMember(?int $memberId): ?int
    {
        return $memberId === null ? $this->accountId : null;
    }
}
