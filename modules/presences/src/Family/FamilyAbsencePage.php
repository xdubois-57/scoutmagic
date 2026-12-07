<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

/**
 * Everything the family page draws (#1713): its cards, the filter it is
 * narrowed to if any, and whether the account has a child at all — the
 * last deciding between an empty list and the explicit empty state of D1.
 */
final class FamilyAbsencePage
{
    /**
     * @param list<FamilyAbsenceCard> $cards
     */
    public function __construct(
        public readonly bool $hasChildren,
        public readonly array $cards,
        public readonly ?string $filterLabel = null
    ) {
    }
}
