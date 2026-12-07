<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

use Core\Member\MemberProfile;

/**
 * One child a family may speak for (#1713, D2): a member linked to the
 * account's address who is an animé of $sectionId at the effective scout
 * year — the composition the attendance sheet itself offers.
 */
final class FamilyChild
{
    public function __construct(
        public readonly int $memberId,
        public readonly int $sectionId,
        public readonly MemberProfile $profile
    ) {
    }

    /** « Totem (Prénom Nom) » or « Prénom Nom » — the site's rule (D12). */
    public function displayName(): string
    {
        return $this->profile->getDisplayNameFull($this->sectionId);
    }
}
