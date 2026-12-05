<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

use Core\Security\EncryptionService;

/**
 * Builds the {@see PrivacySubject} every provider receives — the core's
 * job, never a module's (D4).
 *
 * Three starting points, matching what a request (IT-10) may name:
 *
 * - **a member** — the persistent record and everything merged into it,
 *   and their name + birth date keys. **No address and no account**: the
 *   address Desk carries for a child is usually a parent's, and the account
 *   behind it is the parent's. Erasing a child must not erase their
 *   parent's account or mail; whether a member's own account goes with
 *   them is decided by whoever composes the subject — the purge applies D2,
 *   a request names the account as well — with {@see PrivacySubject::with()};
 * - **an account** — the account and the address it signs in with (its id
 *   alone, marked incomplete, when that address does not decrypt);
 * - **an address** — the address, and the accounts that sign in with it.
 *   The subject of a third party (a renter, a sender) is only this.
 */
final class PrivacySubjectResolver
{
    public function __construct(private readonly PrivacySubjectRepository $repository)
    {
    }

    /** Null when no member $memberId exists. */
    public function forMember(int $memberId): ?PrivacySubject
    {
        $rootId = $this->repository->persistentMemberId($memberId);
        if ($rootId === null) {
            return null;
        }
        $memberIds = $this->repository->memberWithAbsorbed($rootId);
        $nameDob = $this->repository->nameDobKeys($memberIds);

        return new PrivacySubject($memberIds, [], [], $nameDob['keys'], $nameDob['complete']);
    }

    /**
     * Null when no account $userAccountId exists. An account whose address
     * does not decrypt is still the subject, by its id alone, and marked
     * incomplete ({@see PrivacySubject::isComplete()}).
     */
    public function forUserAccount(int $userAccountId): ?PrivacySubject
    {
        $account = $this->repository->accountEmail($userAccountId);
        if ($account === null) {
            return null;
        }
        $emails = $account['email'] === null ? [] : [$account['email']];

        return new PrivacySubject([], [$userAccountId], $emails, [], $account['complete']);
    }

    /** Null for an empty address. */
    public function forEmailAddress(string $email): ?PrivacySubject
    {
        $normalized = EncryptionService::normalizeEmailForIndex($email);
        if ($normalized === '') {
            return null;
        }

        return new PrivacySubject([], $this->repository->accountIdsForEmail($normalized), [$normalized]);
    }
}
