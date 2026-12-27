<?php

declare(strict_types=1);

namespace Modules\Finance\Parser;

/**
 * What a spreadsheet leaves of a long number it opened (issue #2159): a CSV
 * re-saved by Excel turns a communication of digits into « 1,03195E+11 »,
 * whose dropped digits are lost. The importer refuses such a file, and a
 * movement imported with one before is repaired from the bank's original
 * only when the original's digits round to exactly what was kept.
 */
final class SpreadsheetRounding
{
    /**
     * One digit, then the ones kept, then the power of ten: how a spreadsheet
     * writes a number too long to show whole.
     */
    private const PATTERN = '/^\s*([1-9])(?:[.,](\d+))?\s*[eE]\+?(\d+)\s*$/';

    /**
     * Below twelve digits a spreadsheet writes the number whole, so a smaller
     * power of ten is not its rounding.
     */
    private const SMALLEST_EXPONENT = 11;

    /**
     * « 1,03195E+11 », « 1.03195e+011 »: what a spreadsheet writes for a
     * number of twelve digits or more. A communication is the payer's text,
     * so only that shape counts: « 1E5 » or « -2,5E+3 » is text as written.
     */
    public static function isRounded(string $value): bool
    {
        return preg_match(self::PATTERN, $value, $m) === 1 && (int) $m[3] >= self::SMALLEST_EXPONENT;
    }

    /**
     * Whether $exact, a run of digits, is what $rounded was before the
     * spreadsheet rounded it: as many digits (leading zeros aside, which a
     * number drops), and its first ones rounding to the ones that were kept.
     * Anything else — another number, text, a negative or fractional value —
     * is not, and nothing is repaired from it.
     */
    public static function isRoundingOf(string $rounded, string $exact): bool
    {
        if (!self::isRounded($rounded) || preg_match(self::PATTERN, $rounded, $m) !== 1
            || preg_match('/^\d+$/', $exact) !== 1) {
            return false;
        }

        $mantissa = $m[1] . $m[2];
        $significant = ltrim($exact, '0');
        if (strlen($significant) !== 1 + (int) $m[3] || strlen($significant) < strlen($mantissa)) {
            return false;
        }

        $kept = strlen($mantissa);
        $head = substr($significant, 0, $kept);
        $next = (int) ($significant[$kept] ?? '0');
        if ($next >= 5) {
            $head = self::incremented($head);
        }

        return $head === $mantissa;
    }

    /** A run of digits plus one, on as many digits as it can keep. */
    private static function incremented(string $digits): string
    {
        $carry = 1;
        for ($i = strlen($digits) - 1; $i >= 0 && $carry === 1; $i--) {
            $digit = (int) $digits[$i] + 1;
            $carry = intdiv($digit, 10);
            $digits[$i] = (string) ($digit % 10);
        }

        return $carry === 1 ? '1' . $digits : $digits;
    }
}
