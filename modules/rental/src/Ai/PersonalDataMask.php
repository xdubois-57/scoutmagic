<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

/**
 * Takes the e-mail addresses and phone numbers out of a text before it
 * leaves the site for an AI provider (#1836).
 *
 * **One function, applied before every call that carries free text** — a
 * renter's message, a thread — so that what is sent is what the unit's
 * privacy notice says is sent. It is a net, not a guarantee: a name typed in
 * a sentence is not recognisable by a pattern, which is why none of these
 * helpers is ever given the renter's own name field, and why the text that is
 * sent is written down in `modules/rental/PRIVACY.md`.
 */
final class PersonalDataMask
{
    public const EMAIL = '[adresse e-mail]';
    public const PHONE = '[téléphone]';

    /** A phone number has at least this many digits; fewer is a date, a price, an index. */
    private const MIN_PHONE_DIGITS = 8;

    public const NAME = '[nom]';

    /** A word of a name shorter than this is a particle (« de », « le »), not a name. */
    private const MIN_NAME_WORD = 3;

    /**
     * Ordinary words of an organisation's name (« Les Scouts de Nulle Part »)
     * that are masked only inside the whole name, never alone: alone they
     * would garble « les 3 jours » or « à part le samedi » for the model.
     */
    private const COMMON_WORDS = [
        'les', 'des', 'aux', 'une', 'sur', 'par', 'pour', 'dans', 'avec', 'sans', 'chez', 'vers',
        'part', 'the', 'and', 'van', 'der', 'den', 'het', 'een',
    ];

    /**
     * The renter's known name, and the organisation's, wherever a message
     * repeats them — a decision e-mail opens « Bonjour Jeanne Martin, ».
     * The whole name and each of its words are replaced, whatever the case.
     *
     * @param list<string> $names
     */
    public static function names(string $text, array $names): string
    {
        $needles = [];
        foreach ($names as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            $needles[] = $name;
            foreach (preg_split('/[\s,;\'’\-]+/u', $name) ?: [] as $word) {
                $common = in_array(mb_strtolower($word), self::COMMON_WORDS, true);
                if (mb_strlen($word) >= self::MIN_NAME_WORD && !$common) {
                    $needles[] = $word;
                }
            }
        }
        // The longest first: « Jeanne Martin » before « Jeanne ».
        usort($needles, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach (array_unique($needles) as $needle) {
            $text = (string) preg_replace(
                '/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/iu',
                self::NAME,
                $text
            );
        }

        return $text;
    }

    public static function mask(string $text): string
    {
        // « \s » under /u is ASCII only: a number written with non-breaking
        // spaces (an e-mail's &nbsp;, French typography's U+202F) would split
        // into runs too short to be recognised.
        $text = (string) preg_replace('/[\x{00A0}\x{2007}\x{202F}]/u', ' ', $text);
        $text = (string) preg_replace('/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.\p{L}{2,}/u', self::EMAIL, $text);

        return (string) preg_replace_callback(
            '/(?<![\p{L}\p{N}])\+?\(?\d[\d\s.\/()\-]{6,}\d(?![\p{L}\p{N}])/u',
            static fn(array $match): string => !self::isDateOrRange($match[0])
                && preg_match_all('/\d/', $match[0]) >= self::MIN_PHONE_DIGITS
                    ? self::PHONE
                    : $match[0],
            $text
        );
    }

    /** « 12/07/2028 », « 12-07-2028 » or a range of dates: « 12/07/2028 - 19/07/2028 », « 12/07-19/07 ». */
    private static function isDateOrRange(string $run): bool
    {
        if (preg_match('/^\d{1,2}([\/.\-])\d{1,2}\1\d{2,4}$/', $run) === 1) {
            return true;
        }
        $parts = preg_split('/\s*-\s*/', trim($run)) ?: [];

        return count($parts) > 1 && array_filter(
            $parts,
            static fn(string $part): bool => preg_match('/^\d{1,2}([\/.])\d{1,2}(\1\d{2,4})?$/', $part) !== 1
        ) === [];
    }
}
