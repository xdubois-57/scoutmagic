<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Menu;

use Core\Module\MenuEntry;
use Core\Module\MenuEntryProvider;
use Core\View\MenuBuilder;
use Modules\Presences\Family\FamilyAbsencePageService;
use Modules\Presences\Family\FamilyAbsenceService;

/**
 * The « Absences » entry of Espace membres › Activités (#1713, D1).
 *
 * Contributed here rather than declared as a `label` in module.json
 * because the page concerns only an account linked to at least one animé:
 * a manifest entry is drawn from `role_min` alone, and would offer every
 * identified visitor — an animateur without children, a former parent — a
 * page with nothing on it. The page itself still says so for anyone who
 * reaches it (its empty state): **menu visibility is never a permission**
 * (ARCHITECTURE.md §12), and the route checks every child and meeting on
 * every call.
 *
 * Runs on every request that builds a menu. FamilyAbsenceService::children()
 * answers from the account's linked members, which the core has already
 * read for the same request (MemberService memoises them): it stops there
 * for an account linked to nobody, and otherwise asks which sections those
 * members are animés of in ONE query, whatever the number of sections.
 */
class FamilyAbsenceMenuHookService implements MenuEntryProvider
{
    /** Before « Photos » (20) and « Covoiturage » (25) in the same column. */
    private const ORDER = 15;

    public function __construct(
        private FamilyAbsenceService $absences,
        private int $scoutYearId
    ) {
    }

    public function getMenuEntries(?string $email): array
    {
        if ($email === null || $this->absences->children($email, $this->scoutYearId) === []) {
            return [];
        }

        return [new MenuEntry(
            MenuBuilder::MENU_ESPACE_ANIMES,
            'Absences',
            FamilyAbsencePageService::PAGE_URL,
            'identified',
            self::ORDER,
            false,
            null,
            MenuBuilder::SORT_GROUP_MODULE,
            'bi-calendar-x',
            'activites'
        )];
    }
}
