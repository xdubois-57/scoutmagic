<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Service\IbanLengths;

/**
 * Shared IBAN normalization/validation for both an account's own IBAN
 * (Service\FinanceService::createAccount()/updateAccount() — always
 * expected to be a complete, real IBAN) and a rule's counterparty
 * account condition (Controller\ConfigRuleController — the config
 * page's own help text explicitly allows a partial fragment, e.g. just
 * a bank's sort-code prefix, not only a full IBAN). normalize() is
 * always safe to apply (strips spaces, uppercases); isValidFullIban()
 * is a real ISO 13616 mod-97 checksum check and is only meaningful —
 * and only ever called — against a value that is actually meant to be
 * a complete IBAN, never a deliberate fragment.
 */
class IbanNormalizer
{
    /**
     * Uppercases and strips everything but letters/digits — safe to
     * apply to any value, including a deliberate partial fragment.
     */
    public static function normalize(string $iban): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $iban) ?? '');
    }

    /**
     * Groups an IBAN into blocks of four for DISPLAY — "BE71 0961 2345
     * 6769" — which is how the format is printed everywhere outside a
     * database, and how somebody checks it against their bank statement.
     *
     * **Display only, and this matters.** The blind index is computed on
     * the normalize()d form, so a formatted value reaching blindIndex()
     * or a column would make every IBAN search silently stop matching —
     * silently, because nothing errors: the lookup simply returns
     * nothing, for ever. Format at the last possible moment, in the
     * template or the response, never on the way in.
     *
     * normalize()s first, so it is safe to call on a value that is
     * already grouped, differently grouped, or lower-case.
     */
    public static function format(string $iban): string
    {
        $normalized = self::normalize($iban);

        return $normalized === '' ? '' : trim(chunk_split($normalized, 4, ' '));
    }

    /**
     * True length-and-checksum ISO 13616 validation — $iban must already
     * be normalize()d. Only call this against a value meant to be a
     * complete IBAN.
     */
    public static function isValidFullIban(string $iban): bool
    {
        if (preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{6,30}$/', $iban) !== 1) {
            return false;
        }

        $countryCode = substr($iban, 0, 2);
        $expectedLength = IbanLengths::BY_COUNTRY[$countryCode] ?? null;
        if ($expectedLength !== null && strlen($iban) !== $expectedLength) {
            return false;
        }

        return self::mod97($iban) === 1;
    }

    /**
     * Whether $iban (already normalize()d) is long enough to plausibly
     * be a complete IBAN rather than a deliberate fragment — the
     * shortest real IBAN in circulation (Norway) is 15 characters.
     * Controller\ConfigRuleController uses this to decide whether a
     * rule's counterparty account condition should be checksum-validated
     * at all.
     */
    public static function looksLikeFullIban(string $iban): bool
    {
        return strlen($iban) >= 15;
    }

    /**
     * ISO 13616 mod-97 check: move the first 4 characters to the end,
     * convert each letter to two digits (A=10 … Z=35), then compute the
     * resulting decimal number modulo 97 — a valid IBAN always yields 1.
     * Done piecewise (never building the full, potentially 30+ digit
     * number as a single int) since PHP integers can't safely hold it.
     */
    private static function mod97(string $iban): int
    {
        $rearranged = substr($iban, 4) . substr($iban, 0, 4);

        $numeric = '';
        foreach (str_split($rearranged) as $char) {
            $numeric .= ctype_alpha($char) ? (string) (ord($char) - ord('A') + 10) : $char;
        }

        $remainder = 0;
        foreach (str_split($numeric) as $digit) {
            $remainder = ($remainder * 10 + (int) $digit) % 97;
        }

        return $remainder;
    }
}
