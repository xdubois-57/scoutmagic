<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Fees\Service;

use Core\Config\ScoutYearService;
use Core\Import\RosterSnapshotMember;
use Core\Import\RosterSnapshotRepository;
use Core\Member\HouseholdFeeCategory;
use Core\Member\SectionService;
use Core\Service\DateInput;
use Modules\Fees\FeeTariff;
use Modules\Fees\HouseholdCategoryLabel;
use Modules\Fees\Invoice\InvoiceLine;
use Modules\Fees\Repository\HouseholdDetailRepository;
use Modules\Fees\Repository\InvoiceRepository;
use Modules\Fees\Value\InvoiceVerificationContext;
use Modules\Fees\Value\InvoiceVerificationReport;
use Modules\Fees\Value\NominativeDiscrepancy;
use Modules\Fees\Value\ReconstitutedLine;
use Modules\Fees\Value\StoredInvoice;
use Modules\Fees\Value\StoredInvoiceLine;

/**
 * Counts use the frozen Desk choice and shared guest eligibility rule.
 * Ordinary household categories are never recalculated from today's roster.
 * Prices are independently checked against the scale qualified for this
 * document's stored season; missing evidence stays explicit in the report.
 *
 * Departures remain in the headcount: Desk held those people when billed.
 */
class InvoiceVerificationService
{
    public function __construct(
        private InvoiceRepository $invoices,
        private RosterSnapshotRepository $snapshots,
        private HouseholdTariffService $tariffs,
        private SectionService $sections,
        private HouseholdDetailRepository $names,
        private TariffConfigurationService $configuration,
        private ScoutYearService $years,
        private ?BrevetDetector $brevets = null
    ) {
        $this->brevets ??= new BrevetDetector();
    }

    /** @return list<ReconstitutedLine> */
    public function reconstitutedLines(StoredInvoice $invoice): array
    {
        return $this->reconstitutedFor($this->context($invoice));
    }

    /** Shared checks and limits; decrypt names only for views that display them. */
    public function report(StoredInvoice $invoice, bool $includeNames = true): InvoiceVerificationReport
    {
        $context = $this->context($invoice);
        $lines = $this->reconstitutedFor($context);
        [$unmatched, $unnamed, $limits] = $this->nominativeLimits($context);
        foreach ($lines as $line) {
            $limits = array_merge($limits, array_filter([$line->quantityLimitLabel(), $line->priceLimitLabel()]));
        }

        $discrepancies = $this->nominativeFor($context);

        return new InvoiceVerificationReport(
            $lines,
            $includeNames ? $this->withNames($discrepancies, $invoice->scoutYearId) : $discrepancies,
            $unmatched,
            $unnamed,
            array_values(array_unique($limits))
        );
    }

    /** @return array{int, bool, list<string>} */
    private function nominativeLimits(InvoiceVerificationContext $context): array
    {
        $unmatched = 0;
        $unnamed = false;
        $limits = [];
        foreach ($context->lines as $line) {
            $unmatched += $line->unmatchedPeopleCount;
            if ($line->nature === InvoiceLine::NATURE_ADJUSTMENT) {
                continue;
            }
            if (!$line->hasNominativeList()) {
                $unnamed = true;
                $limits[] = 'Liste nominative absente : les personnes manquantes ne peuvent pas être identifiées';
            }
            foreach ($line->memberIds as $id) {
                $member = $context->members[$id] ?? null;
                if ($member === null || $member->sectionId === null) {
                    $limits[] = 'Certaines personnes facturées ne peuvent pas être comparées à la photographie';
                } elseif ($line->nature === InvoiceLine::NATURE_FEE && count($context->possibleTariffs[$id]) !== 1) {
                    $limits[] = 'Tarif applicable non déterminable pour certaines personnes facturées';
                }
            }
        }
        if ($unmatched > 0) {
            $limits[] = 'Personnes non reconnues : les personnes manquantes ne peuvent pas être identifiées';
        }

        return [$unmatched, $unnamed, $limits];
    }

    private function context(StoredInvoice $invoice): InvoiceVerificationContext
    {
        $year = (string) ($this->years->findById($invoice->scoutYearId)['label'] ?? '');
        $period = $this->configuration->periodForYear($year);
        $members = $invoice->snapshotId === null ? null : $this->indexByMemberId(
            $this->snapshots->findMembers($invoice->snapshotId)
        );
        $possibilities = [];
        $reasons = [];
        $qualifications = [];
        foreach ($members ?? [] as $id => $member) {
            [$possibilities[$id], $reasons[$id]] = $this->possibleTariffsFor($member, $year, $period);
            $qualifications[$id] = $this->brevets->qualifiesForDiscount($member->formationLevel);
        }
        $prices = [];
        if ($this->configuration->referenceYear() === $year) {
            foreach (FeeTariff::cases() as $tariff) {
                $prices[$tariff->value] = $this->tariffs->amountCentsFor($tariff);
            }
        }

        return new InvoiceVerificationContext(
            $this->invoices->findLines($invoice->id),
            $members,
            $possibilities,
            $reasons,
            $qualifications,
            $this->sectionLabels(),
            $prices
        );
    }

    /**
     * @param array{from: \DateTimeImmutable, until: \DateTimeImmutable}|null $period
     * @return array{list<FeeTariff>, string}
     */
    private function possibleTariffsFor(RosterSnapshotMember $member, string $year, ?array $period): array
    {
        $raw = $this->tariffs->tariffForFeeCategoryId($member->feeCategoryId);
        $guest = GuestTariffRule::evaluate($member->membershipFacts, $year, $period);
        if ($guest->qualifies === true) {
            return [[FeeTariff::GUEST], ReconstitutedLine::UNDETERMINED_MEMBERSHIP];
        }
        if ($raw !== null && $raw !== FeeTariff::GUEST) {
            return [$guest->qualifies === null ? [$raw, FeeTariff::GUEST] : [$raw],
                ReconstitutedLine::UNDETERMINED_MEMBERSHIP];
        }
        // An ineligible Desk guest code does not identify an ordinary household tariff.
        $possible = [FeeTariff::NORMAL, FeeTariff::COUPLE, FeeTariff::FAMILY];
        if ($raw === null) {
            $possible[] = FeeTariff::IAMA;
        }
        if ($guest->qualifies === null) {
            $possible[] = FeeTariff::GUEST;
        }

        return [$possible, $raw === null || $guest->qualifies === false
            ? ReconstitutedLine::UNDETERMINED_TARIFF : ReconstitutedLine::UNDETERMINED_MEMBERSHIP];
    }

    /** @return list<ReconstitutedLine> */
    private function reconstitutedFor(InvoiceVerificationContext $context): array
    {
        $groupCounts = [];
        foreach ($context->lines as $line) {
            if ($line->quantity < 0) {
                continue;
            }
            $key = self::quantityGroup($line);
            $groupCounts[$key] = ($groupCounts[$key] ?? 0) + 1;
        }

        return array_map(
            fn(StoredInvoiceLine $line): ReconstitutedLine => $this->reconstitute(
                $line,
                $context,
                ($groupCounts[self::quantityGroup($line)] ?? 0) > 1,
                self::hasAmbiguousQuantityScope($line, $context->lines)
            ),
            $context->lines
        );
    }

    /** @param list<StoredInvoiceLine> $lines */
    private static function hasAmbiguousQuantityScope(StoredInvoiceLine $line, array $lines): bool
    {
        return array_any(
            $lines,
            static fn(StoredInvoiceLine $other): bool => $other->id !== $line->id
                && $other->quantity > 0 && $other->nature === $line->nature
                && ($other->sectionId === null || $other->sectionId === $line->sectionId)
                && self::hasCompatibleUnknownAxis($line, $other)
        );
    }

    private static function hasCompatibleUnknownAxis(StoredInvoiceLine $line, StoredInvoiceLine $other): bool
    {
        if ($line->nature === InvoiceLine::NATURE_REDUCTION) {
            return self::mentionsBrevet($line) && self::mentionsBrevet($other) && $other->sectionId === null;
        }
        if ($line->nature !== InvoiceLine::NATURE_FEE) {
            return false;
        }
        $category = FeeCategoryClassifier::classifyTariff($line->reference, $line->descriptor);
        $otherCategory = FeeCategoryClassifier::classifyTariff($other->reference, $other->descriptor);

        return $category !== null && ($otherCategory === null
            || ($other->sectionId === null && $otherCategory === $category));
    }

    private static function quantityGroup(StoredInvoiceLine $line): string
    {
        $tariff = $line->reference;
        if ($line->nature === InvoiceLine::NATURE_FEE) {
            $category = FeeCategoryClassifier::classifyTariff($line->reference, $line->descriptor);
            if ($category !== null) {
                $tariff = $category->value;
            }
        } elseif (self::mentionsBrevet($line)) {
            $tariff = 'brevet';
        }

        return $line->nature . '|' . ($line->sectionId ?? '-') . '|' . strtoupper($tariff);
    }

    /** Counts known line errors; quantity-only callers never need to decrypt names. */
    public function countDiscrepancies(StoredInvoice $invoice): int
    {
        return count(array_filter(
            $this->reconstitutedLines($invoice),
            static fn(ReconstitutedLine $line): bool => $line->hasDiscrepancy()
        ));
    }

    /** @return list<NominativeDiscrepancy> */
    public function nominativeDiscrepancies(StoredInvoice $invoice): array
    {
        return $this->withNames($this->nominativeFor($this->context($invoice)), $invoice->scoutYearId);
    }

    /** @return list<NominativeDiscrepancy> */
    private function nominativeFor(InvoiceVerificationContext $context): array
    {
        if ($context->members === null) {
            return [];
        }
        $prices = $this->pricesByCategory($context->lines);
        $billedCohorts = $this->billedCohorts($context->lines);
        $found = [];
        $billed = [];
        foreach ($context->lines as $line) {
            if ($line->nature !== InvoiceLine::NATURE_FEE) {
                continue;
            }
            $billedCategory = FeeCategoryClassifier::classifyTariff($line->reference, $line->descriptor);
            foreach ($line->memberIds as $memberId) {
                $billed[$memberId] = true;
                $member = $context->members[$memberId] ?? null;
                // A credit reverses an old charge, not a new billing of this person.
                if ($member === null || $line->quantity < 0) {
                    continue;
                }
                $possible = $context->possibleTariffs[$memberId];
                $rosterCategory = count($possible) === 1 ? $possible[0] : null;
                $billedSection = $context->sectionLabels[$line->sectionId] ?? null;
                $rosterSection = $context->sectionLabels[$member->sectionId] ?? null;
                if ($member->leaving) {
                    $found[] = $this->discrepancy(
                        NominativeDiscrepancy::BILLED_BUT_LEAVING,
                        $memberId,
                        $billedSection,
                        $rosterSection,
                        $billedCategory,
                        $rosterCategory,
                        $line->unitPriceCents
                    );
                }
                if ($line->sectionId !== null && $member->sectionId !== null
                    && $line->sectionId !== $member->sectionId) {
                    $found[] = $this->discrepancy(
                        NominativeDiscrepancy::DIFFERENT_SECTION,
                        $memberId,
                        $billedSection,
                        $rosterSection,
                        $billedCategory,
                        $rosterCategory,
                        null
                    );
                }
                if ($billedCategory !== null && !in_array($billedCategory, $possible, true)) {
                    $expectedPrice = $rosterCategory === null ? null : ($prices[$rosterCategory->value] ?? null);
                    $found[] = $this->discrepancy(
                        NominativeDiscrepancy::DIFFERENT_CATEGORY,
                        $memberId,
                        $billedSection,
                        $rosterSection,
                        $billedCategory,
                        $rosterCategory,
                        $expectedPrice === null ? null : $line->unitPriceCents - $expectedPrice
                    );
                }
            }
        }
        foreach ($this->missingFromInvoice($context, $billed, $billedCohorts) as [$member, $category]) {
            $found[] = $this->discrepancy(
                NominativeDiscrepancy::NOT_ON_INVOICE,
                $member->memberId,
                null,
                $context->sectionLabels[$member->sectionId] ?? null,
                null,
                $category,
                isset($prices[$category->value]) ? -$prices[$category->value] : null
            );
        }
        foreach ($this->brevetsNotReduced($context) as [$member, $reductionCents]) {
            $possible = $context->possibleTariffs[$member->memberId];
            $found[] = $this->discrepancy(
                NominativeDiscrepancy::BREVET_REDUCTION_MISSING,
                $member->memberId,
                null,
                $context->sectionLabels[$member->sectionId] ?? null,
                null,
                count($possible) === 1 ? $possible[0] : null,
                abs($reductionCents)
            );
        }

        return $found;
    }

    /**
     * How many people the document billed that this site could not tie to
     * a member. Not a nominative discrepancy — there is no name to show,
     * by construction — but the number belongs on the report, because a
     * verification of 40 people that quietly checked 34 is worse than no
     * verification.
     */
    public function unmatchedPeopleCount(StoredInvoice $invoice): int
    {
        $count = 0;
        foreach ($this->invoices->findLines($invoice->id) as $line) {
            $count += $line->unmatchedPeopleCount;
        }

        return $count;
    }

    /** Summaries allow count checks, but cannot establish nominative coverage. */
    public function hasUnnamedLines(StoredInvoice $invoice): bool
    {
        foreach ($this->invoices->findLines($invoice->id) as $line) {
            if ($line->nature !== InvoiceLine::NATURE_ADJUSTMENT && !$line->hasNominativeList()) {
                return true;
            }
        }

        return false;
    }


    /**
     * Absence requires an actually named, unambiguous section/tariff cohort.
     * @param array<int, true> $billed
     * @param array<string, true> $billedCohorts
     * @return list<array{RosterSnapshotMember, FeeTariff}>
     */
    private function missingFromInvoice(InvoiceVerificationContext $context, array $billed, array $billedCohorts): array
    {
        $missing = [];
        foreach ($context->members ?? [] as $member) {
            if (isset($billed[$member->memberId]) || $member->sectionId === null) {
                continue;
            }
            $possible = $context->possibleTariffs[$member->memberId];
            if (count($possible) !== 1) {
                continue;
            }
            $category = $possible[0];
            if (isset($billedCohorts[$member->sectionId . '|' . $category->value])) {
                $missing[] = [$member, $category];
            }
        }

        return $missing;
    }

    /** @return list<array{RosterSnapshotMember, int}> */
    private function brevetsNotReduced(InvoiceVerificationContext $context): array
    {
        $reduced = [];
        $unitPriceBySection = [];
        $summarisedSections = [];
        $unlocatedReduction = false;
        foreach ($context->lines as $line) {
            if (
                $line->nature !== InvoiceLine::NATURE_REDUCTION
                || !self::mentionsBrevet($line)
            ) {
                continue;
            }
            if (self::hasUnidentifiedPeople($line)) {
                return [];
            }
            if ($line->sectionId === null) {
                $unlocatedReduction = $unlocatedReduction || $line->unmatchedPeopleCount > 0;
                if ($line->quantity > 0) {
                    foreach ($line->memberIds as $memberId) {
                        $reduced[$memberId] = true;
                    }
                }
                continue;
            }
            if (!$line->hasNominativeList() || $line->quantity < 0 || $line->unmatchedPeopleCount > 0) {
                $summarisedSections[$line->sectionId] = true;
                continue;
            }
            if (isset($unitPriceBySection[$line->sectionId])) {
                $summarisedSections[$line->sectionId] = true;
            }
            $unitPriceBySection[$line->sectionId] = $line->unitPriceCents;
            foreach ($line->memberIds as $memberId) {
                $reduced[$memberId] = true;
            }
        }
        if ($unlocatedReduction) {
            return [];
        }
        $unitPriceBySection = array_diff_key($unitPriceBySection, $summarisedSections);
        $missing = [];
        foreach ($context->members ?? [] as $member) {
            if (isset($reduced[$member->memberId]) || $context->qualifications[$member->memberId] !== true) {
                continue;
            }
            if (array_key_exists($member->sectionId ?? 0, $unitPriceBySection)) {
                $missing[] = [$member, $unitPriceBySection[$member->sectionId ?? 0]];
            }
        }

        return $missing;
    }

    /**
     * Nominal costing uses only unambiguous prices on this document's named lines.
     * @param list<StoredInvoiceLine> $lines
     * @return array<string, int>
     */
    private function pricesByCategory(array $lines): array
    {
        $prices = [];
        $ambiguous = [];
        foreach ($lines as $line) {
            if ($line->nature !== InvoiceLine::NATURE_FEE || !$line->hasNominativeList() || $line->quantity < 0) {
                continue;
            }
            $category = FeeCategoryClassifier::classifyTariff($line->reference, $line->descriptor);
            if ($category === null) {
                continue;
            }
            if (isset($prices[$category->value]) && $prices[$category->value] !== $line->unitPriceCents) {
                $ambiguous[$category->value] = true;
            }
            $prices[$category->value] = $line->unitPriceCents;
        }

        return array_diff_key($prices, $ambiguous);
    }

    /**
     * @param list<StoredInvoiceLine> $lines
     * @return array<string, true>
     */
    private function billedCohorts(array $lines): array
    {
        $cohorts = [];
        $counts = [];
        $reversed = [];
        $summarisedSections = [];
        $unmatchedCohorts = [];
        foreach ($lines as $line) {
            if ($line->nature !== InvoiceLine::NATURE_FEE) {
                continue;
            }
            if (self::hasUnidentifiedPeople($line)) {
                return [];
            }
            if ($line->unmatchedPeopleCount > 0) {
                $category = FeeCategoryClassifier::classifyTariff($line->reference, $line->descriptor);
                $unmatchedCohorts[] = [$line->sectionId, $category?->value];
            }
            $key = self::quantityGroup($line);
            if ($line->quantity < 0) {
                $reversed[$key] = true;
            } else {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        foreach ($lines as $line) {
            if ($line->nature === InvoiceLine::NATURE_FEE && $line->sectionId !== null) {
                if (!$line->hasNominativeList()) {
                    $summarisedSections[$line->sectionId] = true;
                }
                $category = FeeCategoryClassifier::classifyTariff($line->reference, $line->descriptor);
                if ($category !== null && $line->hasNominativeList() && $line->quantity >= 0
                    && $line->unmatchedPeopleCount === 0 && ($counts[self::quantityGroup($line)] ?? 0) === 1
                    && !isset($reversed[self::quantityGroup($line)])) {
                    $cohorts[$line->sectionId . '|' . $category->value] = true;
                }
            }
        }

        return array_filter(
            $cohorts,
            static function (string $key) use ($summarisedSections, $unmatchedCohorts): bool {
                [$section, $tariff] = explode('|', $key);
                if (isset($summarisedSections[(int) $section])) {
                    return false;
                }
                // An unknown axis can match every value on that axis, not an empty cohort.
                return !array_any(
                    $unmatchedCohorts,
                    static fn(array $cohort): bool => ($cohort[0] === null || $cohort[0] === (int) $section)
                        && ($cohort[1] === null || $cohort[1] === $tariff)
                );
            },
            ARRAY_FILTER_USE_KEY
        );
    }

    /** A positive line can hide a missing person even if its declared tariff or section is wrong. */
    private static function hasUnidentifiedPeople(StoredInvoiceLine $line): bool
    {
        return $line->quantity > 0 && (!$line->hasNominativeList() || $line->unmatchedPeopleCount > 0);
    }

    /**
     * @param list<RosterSnapshotMember> $members
     * @return array<int, RosterSnapshotMember>
     */
    private function indexByMemberId(array $members): array
    {
        $indexed = [];
        foreach ($members as $member) {
            $indexed[$member->memberId] = $member;
        }

        return $indexed;
    }

    private function discrepancy(
        string $kind,
        int $memberId,
        ?string $billedSectionLabel,
        ?string $rosterSectionLabel,
        ?FeeTariff $billedCategory,
        ?FeeTariff $rosterCategory,
        ?int $costCents
    ): NominativeDiscrepancy {
        return new NominativeDiscrepancy(
            $kind,
            $memberId,
            '',
            '',
            null,
            $billedSectionLabel,
            $rosterSectionLabel,
            self::categoryLabel($billedCategory),
            self::categoryLabel($rosterCategory),
            $costCents
        );
    }

    /** Preserve established household labels while exposing IAmA and guests. */
    private static function categoryLabel(?FeeTariff $tariff): ?string
    {
        $household = $tariff === null ? null : HouseholdFeeCategory::tryFrom($tariff->value);

        return $household === null ? $tariff?->label() : HouseholdCategoryLabel::for($household);
    }

    /**
     * The names, fetched once for the whole report and grafted on at the
     * end — neither the snapshot nor a stored invoice holds one, on
     * purpose, so this is the single join back to a readable person.
     *
     * @param NominativeDiscrepancy[] $discrepancies
     * @return NominativeDiscrepancy[]
     */
    private function withNames(array $discrepancies, int $scoutYearId): array
    {
        if ($discrepancies === []) {
            return [];
        }

        $names = $this->names->findNamesByMemberId(
            array_map(static fn(NominativeDiscrepancy $d): int => $d->memberId, $discrepancies),
            $scoutYearId
        );

        $named = array_map(
            static function (NominativeDiscrepancy $d) use ($names): NominativeDiscrepancy {
                $name = $names[$d->memberId] ?? ['first_name' => '', 'last_name' => '', 'totem' => null];

                return new NominativeDiscrepancy(
                    $d->kind,
                    $d->memberId,
                    $name['first_name'],
                    $name['last_name'],
                    $name['totem'],
                    $d->billedSectionLabel,
                    $d->rosterSectionLabel,
                    $d->billedCategoryLabel,
                    $d->rosterCategoryLabel,
                    $d->costCents
                );
            },
            $discrepancies
        );

        usort(
            $named,
            static fn(NominativeDiscrepancy $a, NominativeDiscrepancy $b): int
                => [$a->rank(), $a->lastName, $a->firstName] <=> [$b->rank(), $b->lastName, $b->firstName]
        );

        return $named;
    }

    /**
     * How far apart the roster the invoice was checked against and the
     * invoice itself are, in days — shown rather than hidden, because one
     * day of drift is enough to produce differences that are not
     * differences.
     */
    public function snapshotDateGapInDays(StoredInvoice $invoice): ?int
    {
        if ($invoice->snapshotId === null || $invoice->issueDate === null) {
            return null;
        }

        foreach ($this->snapshots->findAllForYear($invoice->scoutYearId) as $snapshot) {
            if ($snapshot->id !== $invoice->snapshotId) {
                continue;
            }
            $issued = DateInput::fromStorage($invoice->issueDate);
            if ($issued === null) {
                return null;
            }

            return (int) $issued->diff($snapshot->takenAt->setTime(0, 0))->format('%r%a');
        }

        return null;
    }


    private function reconstitute(
        StoredInvoiceLine $line,
        InvoiceVerificationContext $context,
        bool $multipleLines,
        bool $ambiguousScope
    ): ReconstitutedLine {
        $sectionLabel = $line->sectionId === null
            ? null : ($context->sectionLabels[$line->sectionId] ?? $line->sectionCode);
        $expected = null;
        $reason = null;
        if ($context->members === null) {
            $reason = ReconstitutedLine::UNDETERMINED_NO_SNAPSHOT;
        } elseif ($line->nature === InvoiceLine::NATURE_ADJUSTMENT) {
            $reason = ReconstitutedLine::UNDETERMINED_GLOBAL_ADJUSTMENT;
        } elseif ($line->quantity < 0) {
            $reason = ReconstitutedLine::UNDETERMINED_NEGATIVE_QUANTITY;
        } elseif ($line->sectionId === null) {
            $reason = ReconstitutedLine::UNDETERMINED_NO_SECTION;
        } else {
            [$expected, $reason] = $this->expectedQuantity($line, $context);
            if ($multipleLines) {
                $expected = null;
                $reason = ReconstitutedLine::UNDETERMINED_MULTIPLE_LINES;
            } elseif ($ambiguousScope) {
                $expected = null;
                $reason = ReconstitutedLine::UNDETERMINED_LINE_SCOPE;
            }
        }
        $priceRequired = $line->nature === InvoiceLine::NATURE_FEE;
        $category = $priceRequired ? FeeCategoryClassifier::classifyTariff($line->reference, $line->descriptor) : null;
        $price = $category === null ? null : ($context->prices[$category->value] ?? null);
        $priceReason = !$priceRequired || $price !== null ? null : ($category === null
            ? ReconstitutedLine::UNDETERMINED_UNKNOWN_REFERENCE : ReconstitutedLine::UNDETERMINED_PRICE);

        return new ReconstitutedLine(
            $line->reference,
            $line->descriptor,
            $line->sectionId,
            $sectionLabel,
            $line->unitPriceCents,
            $line->quantity,
            $line->amountCents,
            $expected,
            $reason,
            $priceRequired,
            $price,
            $priceReason
        );
    }

    /** @return array{int|null, string|null} Unknown evidence affects only potentially relevant cohorts. */
    private function expectedQuantity(StoredInvoiceLine $line, InvoiceVerificationContext $context): array
    {
        $reduction = $line->nature === InvoiceLine::NATURE_REDUCTION;
        $category = FeeCategoryClassifier::classifyTariff($line->reference, $line->descriptor);
        if ($reduction ? !self::mentionsBrevet($line) : $category === null) {
            return [null, ReconstitutedLine::UNDETERMINED_UNKNOWN_REFERENCE];
        }
        $count = 0;
        foreach ($context->members ?? [] as $id => $member) {
            if ($member->sectionId !== null && $member->sectionId !== $line->sectionId) {
                continue;
            }
            $matches = self::memberMatchesCohort($id, $category, $reduction, $context);
            if ($matches === false) {
                continue;
            }
            if ($member->sectionId === null) {
                return [null, ReconstitutedLine::UNDETERMINED_MEMBER_SECTION];
            }
            if ($matches === null) {
                return [
                    null,
                    $reduction ? ReconstitutedLine::UNDETERMINED_QUALIFICATION : $context->tariffReasons[$id]
                ];
            }
            $count++;
        }

        return [$count, null];
    }

    private static function memberMatchesCohort(
        int $memberId,
        ?FeeTariff $category,
        bool $reduction,
        InvoiceVerificationContext $context
    ): ?bool {
        if ($reduction) {
            return $context->qualifications[$memberId];
        }
        $possible = $context->possibleTariffs[$memberId];
        if (!in_array($category, $possible, true)) {
            return false;
        }

        return count($possible) === 1 ? true : null;
    }

    /** Document vocabulary is independent of the unit's mapping of people's qualifications. */
    private static function mentionsBrevet(StoredInvoiceLine $line): bool
    {
        return BrevetDetector::mentionsBrevet($line->reference . ' ' . $line->descriptor);
    }

    /** @return array<int, string> */
    private function sectionLabels(): array
    {
        $labels = [];
        foreach ($this->sections->getAllWithBranches(true) as $section) {
            $labels[(int) $section['id']] = (string) ($section['name'] ?? $section['desk_code']);
        }

        return $labels;
    }
}
