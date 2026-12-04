<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Fees\Value;

/**
 * One invoice line with independent quantity and annual reference-price checks.
 *
 * `$expectedQuantity` is **null when the site cannot say**, never zero —
 * and the two are not the same claim. An unknown tariff reference, a line
 * with no section, a global adjustment, a negative quantity: each leaves the count
 * undetermined, `$undeterminedReason` says which, and the screen shows the
 * line without a verdict rather than accusing the federation of billing
 * for nobody.
 *
 * Counts use frozen Desk choices and the shared guest rule, never today's
 * household composition. Price evidence must be qualified for the invoice's
 * stored season. Legacy comparison helpers below retain their quantity-only
 * semantics; complete verdicts explicitly require both applicable checks.
 */
final class ReconstitutedLine
{
    public const UNDETERMINED_UNKNOWN_REFERENCE = 'unknown_reference';
    public const UNDETERMINED_NO_SECTION = 'no_section';
    public const UNDETERMINED_GLOBAL_ADJUSTMENT = 'global_adjustment';
    public const UNDETERMINED_NO_SNAPSHOT = 'no_snapshot';
    public const UNDETERMINED_MULTIPLE_LINES = 'multiple_lines';
    public const UNDETERMINED_LINE_SCOPE = 'line_scope_unknown';
    public const UNDETERMINED_NEGATIVE_QUANTITY = 'negative_quantity';
    public const UNDETERMINED_MEMBERSHIP = 'membership_unknown';
    public const UNDETERMINED_TARIFF = 'tariff_unknown';
    public const UNDETERMINED_MEMBER_SECTION = 'member_section_unknown';
    public const UNDETERMINED_QUALIFICATION = 'qualification_unknown';
    public const UNDETERMINED_PRICE = 'price_unknown';

    public function __construct(
        public readonly string $reference,
        public readonly string $descriptor,
        public readonly ?int $sectionId,
        public readonly ?string $sectionLabel,
        public readonly int $unitPriceCents,
        public readonly int $billedQuantity,
        public readonly int $amountCents,
        public readonly ?int $expectedQuantity,
        public readonly ?string $undeterminedReason,
        public readonly bool $priceCheckRequired = false,
        public readonly ?int $expectedUnitPriceCents = null,
        public readonly ?string $priceUndeterminedReason = null
    ) {
    }

    public function isDetermined(): bool
    {
        return $this->expectedQuantity !== null;
    }

    /** Positive when the federation billed more people than the roster held. */
    public function difference(): ?int
    {
        return $this->expectedQuantity === null ? null : $this->billedQuantity - $this->expectedQuantity;
    }

    public function matches(): bool
    {
        return $this->difference() === 0;
    }

    /** What the difference costs, at the line's own unit price. Null when undetermined. */
    public function differenceCents(): ?int
    {
        $difference = $this->difference();

        return $difference === null ? null : $difference * $this->unitPriceCents;
    }

    /** Unit-price variance, independent of whether a headcount is possible. */
    public function unitPriceDifferenceCents(): ?int
    {
        return $this->expectedUnitPriceCents === null ? null : $this->unitPriceCents - $this->expectedUnitPriceCents;
    }

    public function hasDiscrepancy(): bool
    {
        return ($this->difference() !== null && $this->difference() !== 0)
            || ($this->unitPriceDifferenceCents() !== null && $this->unitPriceDifferenceCents() !== 0);
    }

    public function isFullyDetermined(): bool
    {
        return $this->isDetermined() && (!$this->priceCheckRequired || $this->expectedUnitPriceCents !== null);
    }

    public function allChecksMatch(): bool
    {
        return $this->isFullyDetermined() && !$this->hasDiscrepancy();
    }

    public function verdictLabel(): string
    {
        if ($this->hasDiscrepancy()) {
            return $this->isFullyDetermined() ? 'Écart' : 'Écart — vérification partielle';
        }

        return $this->allChecksMatch() ? 'Conforme' : 'Non déterminable';
    }

    public function quantityLimitLabel(): ?string
    {
        return match ($this->undeterminedReason) {
            self::UNDETERMINED_UNKNOWN_REFERENCE => 'Référence inconnue',
            self::UNDETERMINED_NO_SECTION => 'Sans section',
            self::UNDETERMINED_GLOBAL_ADJUSTMENT => 'Ajustement global',
            self::UNDETERMINED_NO_SNAPSHOT => 'Aucune photographie',
            self::UNDETERMINED_MULTIPLE_LINES => 'Tarif réparti sur plusieurs lignes',
            self::UNDETERMINED_LINE_SCOPE => 'Portée d’une autre ligne inconnue',
            self::UNDETERMINED_NEGATIVE_QUANTITY => 'Quantité négative',
            self::UNDETERMINED_MEMBERSHIP => 'Éligibilité Invités inconnue',
            self::UNDETERMINED_TARIFF => 'Tarif Desk non reconnu',
            self::UNDETERMINED_MEMBER_SECTION => 'Section inconnue dans la photographie',
            self::UNDETERMINED_QUALIFICATION => 'Niveau de formation non reconnu',
            default => null,
        };
    }

    public function priceLimitLabel(): ?string
    {
        return match ($this->priceUndeterminedReason) {
            self::UNDETERMINED_UNKNOWN_REFERENCE => 'Référence inconnue pour le contrôle du prix',
            self::UNDETERMINED_PRICE => 'Prix de référence non confirmé pour cette année scoute',
            default => null,
        };
    }
}
