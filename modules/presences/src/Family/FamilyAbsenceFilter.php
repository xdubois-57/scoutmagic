<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

/**
 * What the family page is narrowed to (#1713, D10): one meeting, one child
 * or one section — or nothing, the default view of D9.
 *
 * Read from the page's query string, where the search results and the
 * agenda's link put it (`?evenement=`, `?enfant=`, `?section=`). It is a
 * request, not a right: FamilyAbsencePageService answers « not found » for
 * an id this account does not reach, exactly as for one that does not
 * exist.
 */
final class FamilyAbsenceFilter
{
    public const MEETING = 'evenement';
    public const CHILD = 'enfant';
    public const SECTION = 'section';

    private function __construct(
        public readonly string $kind,
        public readonly int $id
    ) {
    }

    /**
     * The first of the three parameters present, in that order. A
     * parameter that is present but not a positive id is still a filter —
     * on id 0, which nothing matches — so a mangled link answers « not
     * found » rather than quietly showing everything.
     *
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query): ?self
    {
        foreach ([self::MEETING, self::CHILD, self::SECTION] as $kind) {
            if (!array_key_exists($kind, $query)) {
                continue;
            }
            $value = $query[$kind];
            $id = is_string($value) && ctype_digit($value) ? (int) $value : 0;

            return new self($kind, $id);
        }

        return null;
    }

    /** The page's own address for this filter — what a search result links to. */
    public static function url(string $kind, int $id): string
    {
        return FamilyAbsencePageService::PAGE_URL . '?' . $kind . '=' . $id;
    }
}
