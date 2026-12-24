<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Service\TextNormalizerService;

/**
 * The one comparison key for "is this the same person?" —
 * surname + first name + date of birth, normalised.
 *
 * **Name AND first name AND date of birth, never two of the three.** Twins
 * share a surname and a birth date; a family often reuses a first name
 * across generations. Any pair of the three produces false matches that a
 * human then has to disprove, one by one, which is how a matching feature
 * stops being used.
 *
 * It was born in `Modules\Registration` — matching a registration request
 * against an imported member — and lived there as a static method on that
 * module's repository. It is core's now, for the reason
 * `ARCHITECTURE.md` §7.4 gives and `Core\Member\FeeEstimationService`
 * already illustrated: a rule about members belongs to the core, and a
 * second consumer (`Core\Member\Duplicate\DuplicateMemberDetector`) must
 * not have to reach into an optional module for it. Two normalisations of
 * "the same person" would be two normalisations one edit away from
 * disagreeing, and a blind index that misses reports "not found" rather
 * than failing.
 *
 * **Comparison only, never displayed.** The output is fed to
 * `EncryptionService::blindIndex()` and compared; it is not a name.
 */
final class NameDobKey
{
    /**
     * The blind-index context the registration module has always used for
     * this key. Shared deliberately: two consumers asking the same
     * question have to land on the same index, or one of them silently
     * never matches.
     */
    public const BLIND_INDEX_CONTEXT = 'registration_name_dob';

    /**
     * The blind-index context of {@see spelling()}: its own, so that an
     * index of one key can never be compared with an index of the other.
     */
    public const SPELLING_BLIND_INDEX_CONTEXT = 'registration_name_dob_spelling';

    /**
     * Which rules {@see spelling()} follows, stored beside every index of it:
     * an index of an older version is computed again before it is compared
     * (`RegistrationRequestRepository::fillMissingSpellingIndexes()`). Raise
     * it with any change that makes two names meet, or part, differently.
     * 2: the Latin letters without a decomposition (issue #2076).
     */
    public const SPELLING_VERSION = 2;

    /**
     * The exact key. `TextNormalizerService::normalizeName()` collapses
     * the spacing and the final lowercase pass drops the case — **and
     * nothing else**: an accent, a hyphen or an apostrophe still makes two
     * different keys (« Léa » is not « Lea »). That is what the automatic
     * reconciliation links on, so it stays strict: a looser one would hand
     * out access with nobody deciding (issue #2029).
     */
    public static function normalize(string $lastName, string $firstName, string $birthDate): string
    {
        $fold = static fn(string $s): string => mb_strtolower(TextNormalizerService::normalizeName($s), 'UTF-8');

        return $fold($lastName) . '|' . $fold($firstName) . '|' . trim($birthDate);
    }

    /**
     * The accented letters TextNormalizerService's own map leaves to
     * ext-intl, which a host may not have (#2029). Here and not there:
     * that map also feeds the household address index, stored once on a
     * registration request, which a wider map would stop matching.
     *
     * @var array<string, string>
     */
    private const MORE_ACCENTS = [
        'ĉ' => 'c', 'ċ' => 'c', 'ď' => 'd', 'ĝ' => 'g', 'ğ' => 'g', 'ġ' => 'g', 'ģ' => 'g', 'ĥ' => 'h',
        'ĩ' => 'i', 'ĭ' => 'i', 'ĵ' => 'j', 'ķ' => 'k', 'ĺ' => 'l', 'ļ' => 'l', 'ľ' => 'l', 'ą' => 'a',
        'ņ' => 'n', 'ň' => 'n', 'ŏ' => 'o', 'ő' => 'o', 'ŕ' => 'r', 'ŗ' => 'r', 'ř' => 'r',
        'ś' => 's', 'ŝ' => 's', 'ş' => 's', 'š' => 's', 'ș' => 's', 'ţ' => 't', 'ť' => 't', 'ț' => 't',
        'ũ' => 'u', 'ŭ' => 'u', 'ű' => 'u', 'ų' => 'u', 'ŵ' => 'w', 'ŷ' => 'y',
    ];

    /**
     * Latin letters that have no decomposition, so that neither the maps
     * above nor `Normalizer` reach them (issue #2076): « Michał » and
     * « Michal » were two people. Folded the way a keyboard without them
     * types the name, the same with or without ext-intl. Lower case only:
     * words() lowers the name first, and `I` lowers to `i`, never to `ı`.
     *
     * @var array<string, string>
     */
    private const NO_DECOMPOSITION = [
        'ł' => 'l', 'ŀ' => 'l', 'ı' => 'i', 'đ' => 'd', 'ð' => 'd', 'þ' => 'th', 'ħ' => 'h', 'ŧ' => 't',
    ];

    /**
     * The same three values whatever the spelling (issue #2029): accents
     * (composed or decomposed), hyphens, apostrophes and spaces do not
     * count, so « Lea Du-pont » and « Léa Dupont » share a key. For a
     * check that REFUSES or HOLDS something — never for one that links or
     * gives access by itself, which is what {@see normalize()} is for.
     *
     * Two texts equal under normalize() are equal here as well. A name
     * with no letter and no digit at all keeps its exact form, so that two
     * such names never meet on an empty one.
     */
    public static function spelling(string $lastName, string $firstName, string $birthDate): string
    {
        return self::spellingOf($lastName) . '|' . self::spellingOf($firstName) . '|' . trim($birthDate);
    }

    /**
     * $name in lower case, without accents, its words separated by one
     * space: what a comparison of names that ignores the spelling reads.
     */
    public static function words(string $name): string
    {
        return TextNormalizerService::placeKey(
            strtr(mb_strtolower($name, 'UTF-8'), self::MORE_ACCENTS + self::NO_DECOMPOSITION)
        );
    }

    private static function spellingOf(string $name): string
    {
        $letters = str_replace(' ', '', self::words($name));

        return $letters !== '' ? $letters : mb_strtolower(TextNormalizerService::normalizeName($name), 'UTF-8');
    }
}
