<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

/**
 * Whether the sender's name and the subject's tag visibly name the same
 * unit (issue #1765).
 *
 * Every subject starts with `[short_name]` (`MailService`), and every
 * message shows the sender's name beside it. « Unité du Petit Ry » next to
 * « [25SV] » reads as two senders — the shape a spoofed message has — and
 * nothing used to say so. This is a heuristic for a **warning**, never a
 * block: it answers « coherent » whenever it cannot tell, so it only
 * speaks up when the two plainly share nothing.
 *
 * Coherent when either is empty, when the tag is a run of whole words of the name
 * (« Saint-Exemple » / « [Saint-Exemple] »), or when the tag is the name's
 * initials, with or without its small words (« Unité Saint-Exemple » /
 * « [USE] » or « [SE] »).
 */
final class SenderNameCoherence
{
    /**
     * The words an abbreviation usually leaves out.
     */
    private const SMALL_WORDS = ['de', 'du', 'des', 'la', 'le', 'les', 'l', 'd', 'et', 'en', 'a', 'au', 'aux'];

    /**
     * The words that say what kind of group it is rather than which one.
     */
    private const GENERIC_WORDS = ['unite', 'groupe', 'scouts', 'scout', 'guides', 'guide', 'troupe', 'meute'];

    public static function isCoherent(string $fromName, string $shortName): bool
    {
        $nameWords = self::words($fromName);
        $tag = implode('', self::words($shortName));
        if ($nameWords === [] || $tag === '') {
            return true;
        }

        // Whole words only: the tag must be a run of consecutive words of
        // the name, never a substring straddling two of them (« ted » in
        // « UniTE Du »).
        $count = count($nameWords);
        for ($start = 0; $start < $count; $start++) {
            $run = '';
            for ($end = $start; $end < $count && strlen($run) < strlen($tag); $end++) {
                $run .= $nameWords[$end];
                if ($run === $tag) {
                    return true;
                }
            }
        }

        $meaningful = array_values(array_filter(
            $nameWords,
            static fn(string $word): bool => !in_array($word, self::SMALL_WORDS, true)
        ));
        $specific = array_values(array_filter(
            $meaningful,
            static fn(string $word): bool => !in_array($word, self::GENERIC_WORDS, true)
        ));

        foreach ([$nameWords, $meaningful, $specific] as $words) {
            if ($words !== [] && self::initials($words) === $tag) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lowercase ASCII words, accents dropped and everything else a
     * separator — « Unité Saint-Géry » is `unite`, `saint`, `gery`.
     *
     * @return list<string>
     */
    private static function words(string $value): array
    {
        // Through the project's own accent map, never iconv, whose
        // transliteration depends on the C library: a quote it may leave
        // before a letter must not become part of a word.
        $ascii = \Core\Service\TextNormalizerService::withoutAccents(mb_strtolower($value, 'UTF-8'));

        return array_values(array_filter(
            preg_split('/[^a-z0-9]+/', $ascii) ?: [],
            static fn(string $word): bool => $word !== ''
        ));
    }

    /**
     * @param list<string> $words
     */
    private static function initials(array $words): string
    {
        return implode('', array_map(static fn(string $word): string => $word[0], $words));
    }
}
