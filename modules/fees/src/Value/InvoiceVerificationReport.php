<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Fees\Value;

/** Findings and limits travel together: an absence of findings is not proof of conformity. */
final readonly class InvoiceVerificationReport
{
    /**
     * @param list<ReconstitutedLine> $lines
     * @param list<NominativeDiscrepancy> $nominativeDiscrepancies
     * @param list<string> $limits
     */
    public function __construct(
        public array $lines,
        public array $nominativeDiscrepancies,
        public int $unmatchedPeopleCount,
        public bool $hasUnnamedLines,
        public array $limits
    ) {
    }

    /** Diagnostic cardinality for zero/non-zero status; findings can share a cause. */
    public function errorCount(): int
    {
        return $this->lineDiscrepancyCount() + $this->nominativeDiscrepancyCount();
    }

    public function lineDiscrepancyCount(): int
    {
        return count(array_filter($this->lines, static fn(ReconstitutedLine $line): bool => $line->hasDiscrepancy()));
    }

    public function nominativeDiscrepancyCount(): int
    {
        return count(array_filter(
            $this->nominativeDiscrepancies,
            static fn(NominativeDiscrepancy $item): bool => !$item->isInformation()
        ));
    }

    public function checkedCount(): int
    {
        $count = 0;
        foreach ($this->lines as $line) {
            $count += (int) $line->isDetermined() + (int) ($line->expectedUnitPriceCents !== null);
        }

        return $count;
    }

    public function isComplete(): bool
    {
        return $this->lines !== [] && $this->limits === [] && !array_any(
            $this->lines,
            static fn(ReconstitutedLine $line): bool => !$line->isFullyDetermined()
        );
    }

    public function isConforming(): bool
    {
        return $this->isComplete() && $this->errorCount() === 0;
    }

    public function statusLabel(): string
    {
        if ($this->isComplete()) {
            return $this->errorCount() === 0 ? 'Conforme' : 'Vérifiée avec écarts';
        }

        return $this->checkedCount() === 0 && $this->errorCount() === 0 ? 'Non vérifiable' : 'Vérification partielle';
    }
}
