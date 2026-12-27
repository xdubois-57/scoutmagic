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
    private const PATTERN = '/^\s*[+-]?(\d+)(?:[.,](\d+))?\s*[eE]([+-]?\d+)\s*$/';

    /** « 1,03195E+11 », « 1.03195e+011 »: a number in a spreadsheet's scientific notation. */
    public static function isRounded(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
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
        if (preg_match(self::PATTERN, $rounded, $m) !== 1 || preg_match('/^\d+$/', $exact) !== 1) {
            return false;
        }
        if (str_starts_with(trim($rounded), '-')) {
            return false;
        }

        $mantissa = ltrim($m[1] . $m[2], '0');
        $integerDigits = strlen(ltrim($m[1], '0'));
        $significant = ltrim($exact, '0');
        if ($mantissa === '' || $integerDigits === 0 || $significant === '') {
            return false;
        }
        if (strlen($significant) !== $integerDigits + (int) $m[3] || strlen($significant) < strlen($mantissa)) {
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
