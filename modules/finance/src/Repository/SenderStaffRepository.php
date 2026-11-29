<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

use Core\Badge\BadgeRepository;
use Core\Badge\BadgeService;
use Core\Member\MemberEmailRepository;
use Core\Security\EncryptionService;

/**
 * « Cette adresse est-elle celle d'un membre du staff, cette année-là ? »
 * — the question that decides whether a receipt from the mail may be
 * matched to a movement without anybody confirming (#1526).
 *
 * **Staff, here, is wider than the sender rule's and narrower than a
 * role.** It counts, for one scout year and on an active member year:
 *
 *  - a chief, an admin or the steward (`intendant`) of a section — exactly
 *    who `Mail\SenderStaffAccountResolver` files on, the Staff d'U section
 *    included once its membership is synced;
 *  - a chef d'unité (a function of role `admin`) with no section yet — the
 *    Staff d'U before `UnitStaffSectionService::syncMembership()` ran;
 *  - whoever carries the active `Trésorier` badge, with or without a
 *    function in a section: the treasurer is who forwards most invoices.
 *
 * An animé is none of these, whatever their section: the role filter is
 * what keeps their own `member_functions` row from reading as staff (the
 * trap `StaffedSectionRepository` documents).
 *
 * The address reaches a member two ways, as everywhere on the site: the
 * Desk address on `member_years`, and a confirmed secondary address
 * (`member_emails`, `valid` only — a pending one proves nothing).
 *
 * One statement with joins and no subquery: what the engine decides here
 * is nothing SQLite and MySQL disagree on.
 */
class SenderStaffRepository
{
    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption,
        private MemberEmailRepository $memberEmails,
        private BadgeRepository $badges
    ) {
    }

    public function isStaffOrTreasurer(string $email, int $scoutYearId): bool
    {
        $email = strtolower(trim($email));
        if ($email === '' || !str_contains($email, '@')) {
            return false;
        }

        $blindIndex = $this->encryption->blindIndex($email, 'email');
        $memberIds = $this->memberEmails->findMemberIdsByValidBlindIndex($blindIndex);
        $memberClause = $memberIds === []
            ? ''
            : ' OR my.member_id IN (' . implode(',', array_fill(0, count($memberIds), '?')) . ')';

        // Zero matches no badge: a unit without the badge, or with it
        // deactivated, has no treasurer this way (issue #1107's rule).
        $badge = $this->badges->findByName(BadgeService::BADGE_TREASURER);
        $treasurerBadgeId = $badge !== null && $badge->isActive ? $badge->id : 0;

        $stmt = $this->pdo->prepare(
            'SELECT 1
               FROM member_years my
          LEFT JOIN member_functions mf ON mf.member_year_id = my.id
          LEFT JOIN functions f ON f.id = mf.function_id
          LEFT JOIN member_badges mb ON mb.member_year_id = my.id AND mb.badge_id = ?
              WHERE (my.email_blind_index = ?' . $memberClause . ")
                AND my.scout_year_id = ?
                AND my.is_active = 1
                AND (
                    (f.role IN ('chief', 'admin', 'intendant') AND mf.section_id IS NOT NULL)
                    OR f.role = 'admin'
                    OR mb.badge_id IS NOT NULL
                )
              LIMIT 1"
        );
        $stmt->execute([$treasurerBadgeId, $blindIndex, ...$memberIds, $scoutYearId]);

        return $stmt->fetchColumn() !== false;
    }
}
