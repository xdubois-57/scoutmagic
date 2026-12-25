<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

/**
 * What an import needs of a line it finds already in the ledger: enough to
 * see that the file now gives it another date (issue #2073), and nothing
 * to decrypt.
 */
final class KnownMovement
{
    public function __construct(
        public readonly int $id,
        public readonly string $transactionDate,
        public readonly float $amount,
        public readonly int $fiscalYearId,
        public readonly bool $fiscalYearByHand
    ) {
    }
}
