<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Money\TypedAmount;

/**
 * {@see TypedAmount} for the bank statements: the same reading, in the euros
 * `finance_transactions` stores, and nothing beyond what its column holds.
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

    /** An amount in a bank's file: "1.234,56", "35,98" or "35.98" (#2038). */
    public static function parse(string $raw): ?float
    {
        return self::euros(TypedAmount::bareCents(trim($raw)));
    }

    /** The same, as a person types it: spaces between the thousands and « € » are presentation. */
    public static function parseTyped(string $raw): ?float
    {
        return self::euros(TypedAmount::cents($raw));
    }

    private static function euros(?int $cents): ?float
    {
        return $cents === null || abs($cents) > (int) round(self::MAX * 100) ? null : $cents / 100.0;
    }
}
