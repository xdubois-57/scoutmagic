<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member\Duplicate;

use Core\Database\ConstraintViolation;
use Core\Member\NameDobKey;

/**
 * Finds members who exist twice under two Desk identifiers: those an import
 * has just created, or — on request — across the whole history.
 *
 * **The mistake, and why it is worth code.** Somebody leaves, comes back
 * a year later, and is created as a NEW person in Desk instead of having
 * their old record reopened. New `desk_id`, new `members` row — and
 * photos, badges, private documents, section periods, totem and every
 * file scoped by `files.owner_member_id` stay attached to the abandoned
 * identity. The returning member's page is empty and nothing explains
 * why. It is not supposed to happen; it is an ordinary human error, and
 * the damage is silent and delayed.
 *
 * **Runs after the commit, never inside it.** The comparison decrypts
 * names and birth dates in bulk — the same technique
 * `Modules\Registration\Service\ReconciliationService` uses, recomputing
 * the blind index in memory with no persisted column — and that is one
 * more reason not to hold the import's transaction open across it. It is
 * also why the result is stored rather than recomputed on every page
 * view: the attention point that surfaces it has to stay bounded.
 *
 * **After an import, only the members it created, only against earlier
 * years.** Desk guarantees `desk_id` uniqueness within an export, so there
 * is nothing to find inside one season. That reading misses a season
 * imported after a later one (a migration), which is what
 * {@see detectAll()} is for (issue #2128).
 */
class DuplicateMemberDetector
{
    public function __construct(
        private DuplicateMemberRepository $repository
    ) {
    }

    /**
     * Detect and record duplicate candidates for the members created by
     * one import.
     *
     * Returns how many new candidates were recorded. A pair somebody has
     * already decided about is left alone — re-proposing "these are two
     * different people" after every import is exactly how a list stops
     * being read.
     *
     * @param int[] $createdMemberIds `members.id` values this import inserted
     */
    public function detect(array $createdMemberIds, int $scoutYearId): int
    {
        $createdMemberIds = array_values(array_unique(array_filter($createdMemberIds)));
        if ($createdMemberIds === []) {
            return 0;
        }

        $newcomers = $this->keysFor($this->repository->findIdentitiesForMembers($createdMemberIds, $scoutYearId));
        if ($newcomers === []) {
            return 0;
        }

        $earlier = $this->keysFor($this->repository->findIdentitiesBeforeYear($scoutYearId));

        $recorded = 0;
        foreach ($newcomers as $key => $newMemberIds) {
            foreach ($newMemberIds as $duplicateMemberId) {
                foreach ($earlier[$key] ?? [] as $keptMemberId) {
                    if ($keptMemberId === $duplicateMemberId) {
                        continue;
                    }
                    $recorded += $this->propose($keptMemberId, $duplicateMemberId);
                }
            }
        }

        return $recorded;
    }

    /**
     * Search the whole history, whatever the order the seasons were
     * imported in. The fiche whose history starts first is the one kept.
     *
     * Members are grouped by their key, so only namesakes born the same
     * day are ever paired — never every member with every other. A pair
     * present in the same scout year is proposed too: the merge refuses it,
     * and the page says so.
     *
     * Returns how many new candidates were recorded, or null when a search
     * is already running.
     */
    public function detectAll(): ?int
    {
        return $this->repository->exclusively(function (): int {
            $recorded = 0;
            foreach ($this->keysFor($this->repository->findAllIdentities()) as $memberIds) {
                foreach ($memberIds as $position => $keptMemberId) {
                    foreach (array_slice($memberIds, $position + 1) as $duplicateMemberId) {
                        $recorded += $this->propose($keptMemberId, $duplicateMemberId);
                    }
                }
            }

            return $recorded;
        });
    }

    /** Record the pair unless it is already known: 1 when recorded, else 0. */
    private function propose(int $keptMemberId, int $duplicateMemberId): int
    {
        if ($this->repository->hasPair($keptMemberId, $duplicateMemberId)) {
            return 0;
        }

        // A shared address makes a doubtful pair much more likely to be one
        // person — and never proves it, since siblings share one too.
        // Recorded as a hint for whoever decides, never as a reason to
        // propose the pair in the first place.
        $sameAddress = $this->repository->shareAnAddress($keptMemberId, $duplicateMemberId);

        try {
            $this->repository->recordCandidate($keptMemberId, $duplicateMemberId, $sameAddress);
        } catch (\PDOException $e) {
            // An import recording the same pair meanwhile — it takes no
            // lock — hits the unique index: already proposed, carry on.
            $alreadyThere = ConstraintViolation::isDuplicateKey($e)
                && $this->repository->hasPair($keptMemberId, $duplicateMemberId);
            if (!$alreadyThere) {
                throw $e;
            }

            return 0;
        }

        return 1;
    }

    /**
     * Group member ids by their name+dob blind index.
     *
     * A member with no birth date is skipped rather than matched on name
     * alone: "Dupont Jean" is not enough to propose merging two people's
     * whole history.
     *
     * @param array<int, array{member_id: int, first_name: string, last_name: string, birth_date: ?string}> $identities
     * @return array<string, int[]>
     */
    private function keysFor(array $identities): array
    {
        $byKey = [];
        foreach ($identities as $identity) {
            if ($identity['birth_date'] === null || $identity['birth_date'] === '') {
                continue;
            }

            $normalized = NameDobKey::normalize(
                $identity['last_name'],
                $identity['first_name'],
                $identity['birth_date']
            );
            $blindIndex = $this->repository->nameDobKeyFor($normalized);

            $byKey[$blindIndex][$identity['member_id']] = $identity['member_id'];
        }

        return array_map('array_values', $byKey);
    }
}
