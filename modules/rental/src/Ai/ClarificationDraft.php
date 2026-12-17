<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

/**
 * The points a request leaves out, as a list and as the draft of the
 * message that asks for them (#1836).
 *
 * The draft is composed **here, from the list**, not asked of the model a
 * second time: one call, one list, and the greeting and the closing the
 * manager would have typed anyway. No name — the manager adds it.
 */
final class ClarificationDraft
{
    /**
     * The model's answer, one point per line, however it dressed them
     * (bullets, numbers, dashes).
     *
     * @return list<string>
     */
    public static function items(string $answer): array
    {
        $items = [];
        foreach (preg_split('/\R/u', $answer) ?: [] as $line) {
            $line = trim((string) preg_replace('/^\s*(?:[-*•–]|\d+[.)])\s*/u', '', $line));
            if ($line !== '') {
                $items[] = $line;
            }
        }

        return $items;
    }

    /** @param list<string> $items */
    public static function message(array $items): string
    {
        return "Bonjour,\n\nMerci pour votre demande. Pour pouvoir y répondre, pourriez-vous nous préciser :\n"
            . implode("\n", array_map(static fn(string $item): string => '- ' . $item, $items))
            . "\n\nMerci d'avance et bien cordialement,";
    }
}
