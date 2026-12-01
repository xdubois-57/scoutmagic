<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Fees\Value;

use Core\Import\RosterSnapshotMember;
use Modules\Fees\FeeTariff;

/** One read of the document and its frozen evidence, local to a report invocation. */
final readonly class InvoiceVerificationContext
{
    /**
     * @param list<StoredInvoiceLine> $lines
     * @param array<int, RosterSnapshotMember>|null $members
     * @param array<int, list<FeeTariff>> $possibleTariffs
     * @param array<int, string> $tariffReasons
     * @param array<int, bool|null> $qualifications
     * @param array<int, string> $sectionLabels
     * @param array<string, int|null> $prices
     */
    public function __construct(
        public array $lines,
        public ?array $members,
        public array $possibleTariffs,
        public array $tariffReasons,
        public array $qualifications,
        public array $sectionLabels,
        public array $prices
    ) {
    }
}
