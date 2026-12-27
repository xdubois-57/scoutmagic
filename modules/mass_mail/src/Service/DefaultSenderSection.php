<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\MassMail\Service;

use Core\Member\MemberProfile;
use Core\Member\UnitStaffSectionService;
use Core\View\SectionPickerHelper;

/**
 * Which section a new mailing starts from, for somebody who may choose one
 * (chef d'unité and superadmin) — #2124. A preference of the screen, never a
 * right: what a plain chief may send from is SenderAuthorization's.
 *
 * The section of the highest-role member linked to the account; when that
 * gives none of the offered sections (no linked member, no main section, a
 * hidden one), the Staff d'U; and without a Staff d'U, the first section.
 */
final class DefaultSenderSection
{
    /**
     * @param MemberProfile[] $linkedMembers
     * @param array<int, array{id: int, desk_code: string}> $sections
     */
    public static function resolve(array $linkedMembers, array $sections): ?int
    {
        $own = SectionPickerHelper::resolveMainSection($linkedMembers, $sections);
        if ($own !== null) {
            return $own;
        }

        foreach ($sections as $section) {
            if ($section['desk_code'] === UnitStaffSectionService::DESK_CODE) {
                return $section['id'];
            }
        }

        return $sections[0]['id'] ?? null;
    }
}
