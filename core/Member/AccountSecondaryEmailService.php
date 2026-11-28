<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Config\ScoutYearService;

/**
 * The secondary addresses on the member records an account's address
 * reaches — what « Déconnecter partout » and the password-reset page list,
 * with a way to remove each (issue #1531).
 *
 * A confirmed secondary address is a login identity of its own, on its
 * own `user_accounts` row, carrying the member's role (SECURITY.md §2).
 * Revoking this account's sessions, passkeys, devices and password
 * therefore leaves it standing: someone who held this account's session
 * long enough to add and confirm an address of their own keeps the
 * member's access through it. So the two gestures that take an account
 * back show these addresses.
 *
 * **Listed, never removed on their own.** Unlike a passkey, an address on
 * a child's record is very often the other parent's: removing them all by
 * default would cut a family off to protect against an attacker who is,
 * most of the time, not there. The holder ticks what they do not
 * recognise. What is removed is therefore NAMED — the opposite of
 * Core\Security\AccountAccessRevoker's rule — and only an id this class
 * itself lists for the account can be removed: a tampered id is ignored.
 *
 * The account's own address is never listed: removing it from a record
 * would take the account's own access to that member away, which is not
 * what either gesture is for.
 *
 * @phpstan-type ListedAddress array{id: int, email: string, status: string, member_id: int, member_name: string}
 */
class AccountSecondaryEmailService
{
    public function __construct(
        private MemberService $memberService,
        private MemberEmailRepository $memberEmails,
        private MemberEmailService $memberEmailService,
        private ScoutYearService $scoutYearService
    ) {
    }

    /**
     * Every self-added (`manual`) address — pending, valid or inactive —
     * on the records of the members $accountEmail is a current address of,
     * the account's own address excepted. Grouped by member, in the order
     * the members were found.
     *
     * @return list<ListedAddress>
     */
    public function listForAccount(string $accountEmail): array
    {
        $own = strtolower(trim($accountEmail));
        if ($own === '') {
            return [];
        }

        $memberIds = $this->memberService->memberIdsReachedBy($own, $this->yearIds());
        if ($memberIds === []) {
            return [];
        }
        $names = $this->memberService->findNamesForMembers($memberIds);

        $listed = [];
        foreach ($memberIds as $memberId) {
            foreach ($this->memberEmails->findByMember($memberId) as $row) {
                if ($row->source !== MemberEmail::SOURCE_MANUAL || strtolower(trim($row->email)) === $own) {
                    continue;
                }
                $listed[] = [
                    'id' => $row->id,
                    'email' => $row->email,
                    'status' => $row->status,
                    'member_id' => $memberId,
                    'member_name' => $names[$memberId] ?? 'Membre',
                ];
            }
        }

        return $listed;
    }

    /**
     * Remove the addresses named in $ids, among those listForAccount()
     * lists for $accountEmail right now. Each removal is the member page's
     * own (MemberEmailService::deleteEmail(), journaled
     * `member_email_deleted`), so the address loses its access exactly as
     * if the holder had removed it there.
     *
     * @param list<int> $ids
     * @return int how many were removed
     */
    public function removeForAccount(string $accountEmail, array $ids, ?int $actorId): int
    {
        if ($ids === []) {
            return 0;
        }

        $removed = 0;
        foreach ($this->listForAccount($accountEmail) as $address) {
            if (!in_array($address['id'], $ids, true)) {
                continue;
            }
            try {
                $this->memberEmailService->deleteEmail($address['member_id'], $address['id'], $actorId);
                $removed++;
            } catch (MemberEmailException) {
                // Gone or changed in between: nothing left to remove.
            }
        }

        return $removed;
    }

    /**
     * The current scout year and the one before: the records an address
     * signs in through during the transition between two years too.
     *
     * @return list<int>
     */
    private function yearIds(): array
    {
        try {
            return array_values(array_map('intval', $this->scoutYearService->currentAndPreviousYearIds()));
        } catch (\Throwable) {
            return [];
        }
    }
}
