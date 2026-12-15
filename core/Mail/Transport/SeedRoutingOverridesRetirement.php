<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

use Core\Journal\JournalService;

/**
 * The journal line of the one-time removal of the seed boxes' old routing
 * map (issue #1831, decision D3).
 *
 * The map is deleted, not migrated: it could not say whether a person or
 * the automatism had made each choice, and the boxes propose again if their
 * measurements still hold. What the journal keeps is **how many** choices
 * went — never which domains (SECURITY.md §11). The deletion itself is in
 * `public/index.php`, next to the other retired settings, where
 * `Tests\Architecture\PrunedSettingsAreNoLongerDeclaredTest` can see it.
 */
final class SeedRoutingOverridesRetirement
{
    /**
     * @param string|null $raw the stored map, or null when the installation
     *                         never had the setting — nothing to say then
     */
    public static function journal(?JournalService $journal, ?string $raw): void
    {
        if ($raw === null) {
            return;
        }

        $count = self::countEntries($raw);

        try {
            $journal?->log(
                'core',
                'mail_seed_routing_overrides_retired',
                'info',
                'Ancien routage par domaine supprimé (' . $count . ' choix)',
                ['removed' => $count]
            );
        } catch (\Throwable) {
            // A boot step: a journal that cannot be written must not take
            // the request with it.
        }
    }

    /** How many relay choices a stored map held; an unreadable one held none. */
    public static function countEntries(string $raw): int
    {
        if (trim($raw) === '') {
            return 0;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 0;
        }

        return is_array($decoded) ? count($decoded) : 0;
    }
}
