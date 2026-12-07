<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

/**
 * One meeting on the family page, with a row per child of the account who
 * is concerned (#1713, D9): two children of the same section share the
 * card rather than each getting a copy of it.
 */
final class FamilyAbsenceCard
{
    /**
     * @param list<FamilyAbsenceRow> $rows
     */
    public function __construct(
        public readonly int $eventId,
        public readonly string $title,
        public readonly string $branchLabel,
        public readonly string $sectionLabel,
        public readonly string $when,
        public readonly bool $over,
        public readonly array $rows
    ) {
    }
}
