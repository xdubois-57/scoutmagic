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
     * former site's export (issue #2222) — and that will be trusted alone
     * to designate a movement, its marker read whatever its case and
     * spacing: the LAST marker must be followed by digits
     * and nothing else up to a space or the end. A last marker followed by
     * a word, digits glued to letters (`0042ABC`) or the start of a number
     * a spreadsheet rounded (`2,61201E+12`) is null — never a part of it,
     * and never an earlier marker's digits, which may be the payer's.
     */
    public static function extractWhole(string $details, string $communication): ?string
    {
        // The same test as extract() for who wrote the marker; the marker
        // itself read whatever its case and spacing — the export is a
        // spreadsheet's copy of the bank's text, not the bank's own CSV,
        // whose reading BnpParser keeps exactly as it was.
        $labels = '/REFERENCE\s*BANQUE/iu';
        if (preg_match_all($labels, $details) <= preg_match_all($labels, $communication)
            // The token is read in a lookahead: a bare label right before
            // the bank's marker must not swallow that marker's first word
            // and hide it (#2038).
            || preg_match_all('/REFERENCE\s*BANQUE(?=(?:\s*:\s*(\S*))?)/iu', $details, $tokens) < 1
        ) {
            return null;
        }
        $last = $tokens[1][array_key_last($tokens[1])];

        return preg_match('/^\d+$/', $last) === 1 ? $last : null;
    }

    /** Whether the text names a bank reference at all, readable or not. */
    public static function isMentioned(string $text): bool
    {
        return preg_match('/REFERENCE\s*BANQUE/iu', $text) === 1;
    }
}
