<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Value;

/**
 * One function a member held in one scout year, as Desk recorded it, with
 * the role the site gives that function (Correspondances Desk).
 */
final class HeldFunction
{
    public function __construct(
        public readonly int $functionId,
        public readonly string $label,
        public readonly string $role,
        public readonly bool $roleConfirmed,
        public readonly bool $isMain,
        public readonly ?string $sectionCode,
        public readonly ?string $sectionLabel
    ) {
    }
}
