<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Parser;

/**
 * The reference BNP Paribas Fortis writes in the « Détails » of a movement
 * (`REFERENCE BANQUE : 2612010000001`): what BnpParser stores as the
 * movement's `bank_reference`, and what the data migration reads in a
 * former site's export to find that movement again (issue #2222). One rule
 * for both, so that a reference read in one place is the one stored by the
 * other.
 */
final class BnpBankReference
{
    /**
     * The LAST "REFERENCE BANQUE :" of « Détails » (#2038). The payer's own
     * communication comes before the bank's reference in that field, so a
     * payer who writes "REFERENCE BANQUE : <a reference already on the
     * account>" made the first occurrence theirs — and insertOrSkip() then
     * set their payment aside as a duplicate, without a trace.
     *
     * Digits only, as the bank writes it, kept as a string: leading zeros
     * included. With `\S+`, a payer who wrote the bare label « REFERENCE
     * BANQUE : » made the scan capture the next word — « REFERENCE », the
     * start of the bank's own marker — and step over that marker, so every
     * such payer got the same constant key.
     *
     * The bank wrote a reference only if « Détails » holds more of these
     * labels than the payer's own « Communication » does: on a row where
     * the bank wrote none, the last one is the payer's, and the row has no
     * reference: null (#2073).
     */
    public static function extract(string $details, string $communication): ?string
    {
        $labels = '/REFERENCE\s*BANQUE/iu';
        $writtenByBank = preg_match_all($labels, $details) > preg_match_all($labels, $communication);
        if ($writtenByBank && preg_match_all('/REFERENCE BANQUE\s*:\s*(\d+)/u', $details, $matches) > 0) {
            return $matches[1][array_key_last($matches[1])];
        }

        return null;
    }

    /**
     * extract(), for a « Détails » that went through a spreadsheet — a
     * former site's export (issue #2222): null when the digits after the
     * bank's marker are the start of a rounded number (`2,61201E+12`),
     * which would otherwise leave a few of them as the reference. The
     * statement import itself refuses such a file whole (#2159).
     */
    public static function extractWhole(string $details, string $communication): ?string
    {
        if (preg_match('/REFERENCE\s*BANQUE\s*:\s*\d+\s*(?:[.,]\d|[eE]\+?\d)/iu', $details) === 1) {
            return null;
        }

        return self::extract($details, $communication);
    }

    /** Whether the text names a bank reference at all, readable or not. */
    public static function isMentioned(string $text): bool
    {
        return preg_match('/REFERENCE\s*BANQUE/iu', $text) === 1;
    }
}
