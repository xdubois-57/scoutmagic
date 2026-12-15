<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

/**
 * One spelling of a recipient domain, shared by whoever writes a routing
 * rule and whoever matches one (issue #1831).
 *
 * **The two ends must normalise identically**, or an exception typed as
 * « Dupont-Famille.be. » would never match the address it was written for.
 * Lower case, surrounding spaces and a final dot removed, and an
 * internationalised name turned into its ASCII form (`xn--…`) when `intl`
 * is installed. Without `intl` a non-ASCII name is left as typed, which
 * `isPlausible()` then refuses: the screen asks for the `xn--` form rather
 * than storing a key nothing would ever match (finding C6).
 */
final class MailDomainName
{
    public static function normalize(string $domain): string
    {
        $domain = rtrim(mb_strtolower(trim($domain)), '.');
        if ($domain === '' || preg_match('/[^\x00-\x7F]/', $domain) !== 1) {
            return $domain;
        }

        if (!function_exists('idn_to_ascii')) {
            return $domain;
        }

        $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return is_string($ascii) && $ascii !== '' ? strtolower($ascii) : $domain;
    }

    /** The domain half of an address, normalised; '' for anything that is not one. */
    public static function ofAddress(string $address): string
    {
        $at = strrpos($address, '@');
        if ($at === false) {
            return '';
        }

        return self::normalize(substr($address, $at + 1));
    }

    /**
     * Whether this could be the right-hand side of an address at all — a
     * shape check, never a resolution: routing mail for a domain that does
     * not resolve today is not a mistake this site is entitled to correct.
     */
    public static function isPlausible(string $domain): bool
    {
        return $domain !== ''
            && strlen($domain) <= 253
            && preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $domain) === 1;
    }
}
