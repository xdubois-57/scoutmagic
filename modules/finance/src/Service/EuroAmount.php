<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

/**
 * An amount as a Belgian bank or a treasurer writes it: "." as thousands
 * separator, "," as decimal separator (e.g. "1.234,56" or plain "35,98").
 *
 * Only unambiguous shapes are read, and anything else is null (#2038),
 * because each other reading is a guess:
 *
 *  - with a decimal comma, the dots are thousands separators, in groups of
 *    three ("1.234,56");
 *  - without one, a single "." followed by one or two digits is the decimal
 *    point ("35.98" — stripping it once turned that into 3598,00 €), and
 *    several dots in groups of three are thousands separators ("1.234.567");
 *  - "1.234" is refused: a decimal point with three digits after it is
 *    1,234 € or 1 234 €, and nothing says which. So are "1e3", "0x1A" and
 *    the like, which is_numeric() accepted;
 *  - and so is an amount beyond MAX, which the column cannot hold.
 */
final class EuroAmount
{
    /**
     * The largest amount `finance_transactions.amount` and
     * `finance_balance_checkpoints.balance` hold — DECIMAL(12, 2) in
     * modules/finance/schema.sql. Beyond it the insert fails in the
     * database, or is clamped where the server is not strict.
     */
    public const MAX = 9999999999.99;

    public static function parse(string $raw): ?float
    {
        $raw = trim($raw);

        if (preg_match('/^-?(?:\d{1,3}(?:\.\d{3})+|\d+),\d{1,2}$/', $raw) === 1) {
            $normalized = str_replace(['.', ','], ['', '.'], $raw);
        } elseif (preg_match('/^-?\d+(?:\.\d{1,2})?$/', $raw) === 1) {
            $normalized = $raw;
        } elseif (preg_match('/^-?\d{1,3}(?:\.\d{3}){2,}$/', $raw) === 1) {
            $normalized = str_replace('.', '', $raw);
        } else {
            return null;
        }

        $amount = (float) $normalized;

        return abs($amount) > self::MAX ? null : $amount;
    }

    /** The same, as a person types it: spaces between the thousands and a final « € » are presentation. */
    public static function parseTyped(string $raw): ?float
    {
        $space = '[\s\x{00A0}\x{202F}]';
        $raw = (string) preg_replace("/^{$space}+|{$space}*€?{$space}*$/u", '', $raw);
        // Between groups of three only: « 1,2 3 » is a slip, not 1,23.
        if (preg_match("/^-?\d{1,3}(?:{$space}\d{3})+(?:[.,]\d{1,2})?$/u", $raw) === 1) {
            $raw = (string) preg_replace("/{$space}/u", '', $raw);
        }

        return self::parse($raw);
    }
}
