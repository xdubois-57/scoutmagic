<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Import\MemberYearRepository;
use Core\Security\UserAccountRepository;

/**
 * "Which logins can read a notification addressed to this member?"
 *
 * The answer is the two sources login itself resolves (SECURITY.md §2),
 * in the same order: the member's Desk address first, then every
 * confirmed secondary address they added themselves. For a young member
 * the Desk address is a parent's, which is exactly why a payment
 * reminder addressed to the child reaches the adult who pays — and why a
 * teenager who added their own address gets it too rather than instead.
 *
 * Extracted to core because three callers need the same list and a second
 * copy is a second answer waiting to disagree: Modules\Groups\Service\
 * GroupRecipientResolver (who could be sitting behind this membership)
 * and Modules\Finance\Service\FamilyPaymentService (who to tell about an
 * unpaid receivable) both delegate here.
 *
 * A member with no account at all yields an empty list — an animé with no
 * login of their own is the common case for a young member, not an error.
 *
 * **The recipient of a notification decides which method (#2015).** A
 * notification addressed to a MEMBER — the manager of an asset, the
 * animateur of a section, a member mentioned by name — goes to every
 * account accountIdsForMember() or accountIdsForMembers() returns, each
 * then held to the object's own access check by the caller. One addressed
 * to an ACCOUNT — the author of a post, a moderator, a super-administrator,
 * the owner of a session — goes to that account alone and never comes here:
 * an account is not widened to the other logins of the members it carries.
 * One addressed to an ADDRESS resolves the account of that exact address
 * (UserAccountRepository::findByBlindIndex()), never a member's audience.
 * accountIdForMember() is for the rare question that really is « the one
 * address their mail goes to », never for « who is told ».
 *
 * An address reaches the member the way login itself does
 * (Core\Security\RoleResolver): the Desk address unless that exact
 * (member, address) pair carries an explicitly `inactive` override — such
 * an account is not this member's, and must not hear about them — and
 * every confirmed (`valid`, `manual`) secondary address. Nothing here
 * creates an account: an address that never logged in has none, and is
 * told nothing.
 */
class MemberAccountResolver
{
    public function __construct(
        private MemberYearRepository $memberYearRepository,
        private MemberEmailRepository $memberEmailRepository,
        private UserAccountRepository $userAccountRepository
    ) {
    }

    /**
     * Every account that can log in as this member, Desk address first.
     *
     * @return int[]
     */
    public function accountIdsForMember(int $memberId): array
    {
        $ids = [];
        foreach ($this->blindIndexesForMember($memberId) as $blindIndex) {
            $account = $this->userAccountRepository->findByBlindIndex($blindIndex);
            if ($account !== null && !in_array($account->id, $ids, true)) {
                $ids[] = $account->id;
            }
        }

        return $ids;
    }

    /**
     * The batched twin of accountIdsForMember(), for an audience of many
     * members: four queries whatever their number. A member with no
     * account is absent from the result.
     *
     * @param int[] $memberIds
     * @return array<int, list<int>> member id => account ids, Desk first
     */
    public function accountIdsForMembers(array $memberIds): array
    {
        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        if ($memberIds === []) {
            return [];
        }

        $desk = $this->memberYearRepository->findMostRecentEmailBlindIndexesForMembers($memberIds);
        $secondary = $this->memberEmailRepository->findValidBlindIndexesByMemberIds($memberIds);
        $inactive = $this->memberEmailRepository->findInactiveBlindIndexesByMemberIds($memberIds);

        $indexesByMember = [];
        foreach ($memberIds as $memberId) {
            $indexes = [];
            $deskIndex = $desk[$memberId] ?? '';
            if ($deskIndex !== '' && !in_array($deskIndex, $inactive[$memberId] ?? [], true)) {
                $indexes[] = $deskIndex;
            }
            $indexes = [...$indexes, ...($secondary[$memberId] ?? [])];
            $indexesByMember[$memberId] = array_values(array_unique($indexes));
        }

        $accountByIndex = $this->userAccountRepository->findIdsByBlindIndexes(
            array_merge(...array_values($indexesByMember))
        );
        $accounts = [];
        foreach ($indexesByMember as $memberId => $indexes) {
            $ids = [];
            foreach ($indexes as $index) {
                if (isset($accountByIndex[$index]) && !in_array($accountByIndex[$index], $ids, true)) {
                    $ids[] = $accountByIndex[$index];
                }
            }
            if ($ids !== []) {
                $accounts[$memberId] = $ids;
            }
        }

        return $accounts;
    }

    /**
     * accountIdsForMembers() less the deactivated accounts: who can still
     * be TOLD. A caller that falls back to somebody else when a member has
     * nobody to tell asks this one, or a member whose only account was
     * deactivated keeps the fallback away and nobody is told.
     *
     * @param int[] $memberIds
     * @return array<int, list<int>> member id => active account ids, Desk first
     */
    public function activeAccountIdsForMembers(array $memberIds): array
    {
        $accountsByMember = $this->accountIdsForMembers($memberIds);
        if ($accountsByMember === []) {
            return [];
        }
        $active = $this->userAccountRepository->findActiveIds(array_merge(...array_values($accountsByMember)));

        $result = [];
        foreach ($accountsByMember as $memberId => $accountIds) {
            $kept = array_values(array_filter($accountIds, static fn(int $id): bool => in_array($id, $active, true)));
            if ($kept !== []) {
                $result[$memberId] = $kept;
            }
        }

        return $result;
    }

    /**
     * The one account their mail goes to, or null when they have none.
     * Not « who is told about this member »: that is every account
     * accountIdsForMember() returns.
     */
    public function accountIdForMember(int $memberId): ?int
    {
        return $this->accountIdsForMember($memberId)[0] ?? null;
    }

    /**
     * The e-mail blind indexes that reach this member, Desk first.
     *
     * @return string[]
     */
    public function blindIndexesForMember(int $memberId): array
    {
        $indexes = [];

        $deskIndex = $this->memberYearRepository->findMostRecentEmailBlindIndexForMember($memberId);
        if (
            $deskIndex !== null && $deskIndex !== ''
            && !$this->memberEmailRepository->isBlindIndexInactiveForMember($memberId, $deskIndex)
        ) {
            $indexes[] = $deskIndex;
        }

        foreach ($this->memberEmailRepository->findValidBlindIndexesByMember($memberId) as $secondaryIndex) {
            $indexes[] = $secondaryIndex;
        }

        return array_values(array_unique($indexes));
    }
}
