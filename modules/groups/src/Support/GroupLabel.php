<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Support;

use Modules\Groups\Repository\DiscussionGroup;

/**
 * How a group is NAMED on screen: its own name, plus its OWN scout year in
 * parentheses whenever it is tied to one.
 *
 *     Louveteaux (2025-2026)
 *
 * A section group is named after its section alone ("Louveteaux") and a
 * unit runs one per year, so the name by itself says nothing about which
 * year's conversation is being read — while the archives tab, the group
 * list and a search result routinely put several of them side by side.
 *
 * ALWAYS the group's own year (issue #1685), whatever year the session is
 * in: it used to be added for the session's year only, so next year's
 * groups and every archive showed a bare « Louveteaux » that nobody could
 * tell from this year's. A group tied to no year at all — an invitation
 * group meant to outlive a school year — gets nothing, because there is
 * nothing true to add.
 *
 * One place, called from the Controllers rather than reimplemented in
 * Twig, so the page title, the breadcrumb, the header and the list can
 * never start naming the same group differently. The label itself is
 * resolved by Service\GroupArchiveRule::yearLabelOf(), which reads every
 * year once per request: this stays a pure function of what it is given.
 */
final class GroupLabel
{
    public static function withYear(DiscussionGroup $group, ?string $ownScoutYearLabel): string
    {
        $label = trim((string) $ownScoutYearLabel);
        if ($group->scoutYearId === null || $label === '' || str_contains($group->name, $label)) {
            // A group a chief already named "Louveteaux 2025-2026" says
            // it once, not twice.
            return $group->name;
        }

        return $group->name . ' (' . $label . ')';
    }
}
