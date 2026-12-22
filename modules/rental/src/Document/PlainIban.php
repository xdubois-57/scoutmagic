<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Document;

/**
 * IBANs written out in clear in a contract or invoice template (issue
 * #1921): the account a template states by hand, where the `{{ iban }}`
 * keyword is the normal way. Only a valid IBAN counts (country length and
 * ISO 13616 mod-97 checksum), so a phone number or a reference is not one.
 */
final class PlainIban
{
    /** IBAN length per country (SWIFT registry), for the countries looked for. */
    private const LENGTHS = [
        'AD' => 24, 'AT' => 20, 'BE' => 16, 'BG' => 22, 'CH' => 21, 'CY' => 28, 'CZ' => 24, 'DE' => 22,
        'DK' => 18, 'EE' => 20, 'ES' => 24, 'FI' => 18, 'FR' => 27, 'GB' => 22, 'GI' => 23, 'GR' => 27,
        'HR' => 21, 'HU' => 28, 'IE' => 22, 'IS' => 26, 'IT' => 27, 'LI' => 21, 'LT' => 20, 'LU' => 20,
        'LV' => 21, 'MC' => 27, 'MT' => 31, 'NL' => 18, 'NO' => 15, 'PL' => 28, 'PT' => 25, 'RO' => 24,
        'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27, 'VA' => 22,
    ];

    /** Uppercased, without spaces or punctuation: the form two IBANs are compared in. */
    public static function normalize(string $iban): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $iban));
    }

    /**
     * Every distinct IBAN written in $html, normalised. Spaces, dots and
     * hyphens between the characters are tolerated, and markup inside the
     * number does not hide it.
     *
     * @return string[]
     */
    public static function foundIn(string $html): array
    {
        // Block boundaries separate two numbers; inline markup does not.
        $broken = (string) preg_replace('~<\s*(?:br|/p|/div|/li|/td|/th|/tr|/h[1-6])\b[^>]*>~i', "\n", $html);
        $text = html_entity_decode(strip_tags($broken), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[\h.\-\x{2010}-\x{2015}\x{200B}]+/u', ' ', $text);

        preg_match_all('/(?<![A-Za-z0-9])(?=([A-Za-z]{2} ?\d ?\d(?: ?[A-Za-z0-9]){11,30}))/', $text, $matches);

        $found = [];
        foreach ($matches[1] as $candidate) {
            $compact = self::normalize($candidate);
            $length = self::LENGTHS[substr($compact, 0, 2)] ?? null;
            if ($length === null || strlen($compact) < $length) {
                continue;
            }
            $iban = substr($compact, 0, $length);
            if (self::checksumHolds($iban)) {
                $found[$iban] = $iban;
            }
        }

        return array_values($found);
    }

    /**
     * Whether $html states an IBAN other than the asset's account — every
     * written IBAN when the asset has no account to match.
     */
    public static function statesAnotherThan(string $html, ?string $accountIban): bool
    {
        $account = self::normalize((string) $accountIban);
        foreach (self::foundIn($html) as $iban) {
            if ($iban !== $account) {
                return true;
            }
        }

        return false;
    }

    private static function checksumHolds(string $iban): bool
    {
        $remainder = 0;
        foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $character) {
            $value = ctype_digit($character) ? $character : (string) (ord($character) - 55);
            foreach (str_split($value) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return $remainder === 1;
    }
}
