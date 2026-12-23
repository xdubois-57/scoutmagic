<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

/**
 * The draft of the message asking the renter for the points left to ask
 * (#1836), once they have been held to the booking (`MissingInformation`,
 * #2002).
 *
 * The draft is composed **here, from the list**, not asked of the model a
 * second time: one call, one list — the same one the card shows — and the
 * greeting and the closing the manager would have typed anyway. No name —
 * the manager adds it.
 */
final class ClarificationDraft
{
    /** @param list<string> $items */
    public static function message(array $items): string
    {
        return "Bonjour,\n\nPour compléter votre demande, pourriez-vous nous préciser :\n"
            . implode("\n", array_map(static fn(string $item): string => '- ' . $item, $items))
            . "\n\nMerci d'avance et bien cordialement,";
    }
}
