<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Security\EncryptionService;

/**
 * The PROJECTED household count, and only that one.
 *
 * Two counts exist and they answer different questions (ARCHITECTURE.md
 * §8.34): what Desk contains today, which is what the federation bills,
 * and what it will contain once the known movements are encoded. This
 * repository owns the second. The first lives in Core\Member\Household\
 * HouseholdRepository, which reports member_years.leaving instead of
 * filtering on it — the two are deliberately separate reads rather than
 * one flagged method, so a caller cannot get the wrong one by passing the
 * wrong boolean.
 */
class FeeEstimationRepository
{
    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * The key a household is identified by: the blind index of its
     * normalized address.
     *
     * **Derived here rather than by the caller** (SECURITY.md §5,
     * ARCHITECTURE.md §13). It used to be computed in
     * {@see \Core\Member\FeeEstimationService}, which meant a Service knew
     * the purpose string `'address'` — and a purpose string is the one part
     * of a blind index that must never be guessed twice: two layers writing
     * it from memory is how an index silently stops matching the rows it was
     * built for. One layer owns it, and it is the one that already owns the
     * encryption dependency.
     *
     * It is returned as a {@see \Core\Member\Household\HouseholdKey}
     * because {@see \Modules\Registration\Api\HouseholdRegistrationCountProvider}
     * counts per household: the Service relays an identity the module can
     * store and compare but never derive (issue #630). It must equal
     * {@see \Core\Member\Household\HouseholdRepository::keyForAddress()}
     * for the same address; HouseholdServiceTest pins that.
     */
    public function householdKeyFor(string $normalizedAddress): \Core\Member\Household\HouseholdKey
    {
        return \Core\Member\Household\HouseholdKey::fromStorable(
            $this->encryption->blindIndex($normalizedAddress, 'address')
        );
    }

    /**
     * The member_years whose household is at this normalized address blind
     * index — the same rule as the Desk count
     * ({@see \Core\Member\Household\HouseholdRepository::householdAddressCondition()})
     * — for the given scout year, excluding anyone marked leaving (Core\
     * Member\DepartureService) — a household member who won't be back
     * shouldn't inflate the suggested fee category.
     *
     * Deliberately NOT what the federation bills: Desk still holds a
     * member marked leaving, so an invoice or an encoded fee category is
     * compared against Core\Member\Household\Household::deskSize(), never
     * against this.
     */
    public function countProjectedHouseholdMembers(string $addressBlindIndex, int $scoutYearId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(my.id)
             FROM member_years my
             JOIN member_addresses ma ON ma.member_year_id = my.id
             WHERE ma.address_normalized_blind_index = ?
               AND my.scout_year_id = ?
               AND my.is_active = 1
               AND my.leaving = 0
               AND ' . \Core\Member\Household\HouseholdRepository::householdAddressCondition('ma')
        );
        $stmt->execute([$addressBlindIndex, $scoutYearId]);

        return (int) $stmt->fetchColumn();
    }
}
