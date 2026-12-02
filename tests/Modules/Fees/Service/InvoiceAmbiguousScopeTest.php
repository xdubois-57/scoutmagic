<?php

declare(strict_types=1);

namespace Tests\Modules\Fees\Service;

use Modules\Fees\FeeTariff;
use Modules\Fees\Invoice\InvoiceLine;
use Modules\Fees\Invoice\InvoicePerson;
use Modules\Fees\Value\NominativeDiscrepancy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Fees\InvoiceVerificationFixture;

#[Group('database')]
final class InvoiceAmbiguousScopeTest extends TestCase
{
    public function testAnImpossibleTariffIsReportedWithoutInventingAnExactExpectedTariff(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(starts: [null]);
        $missing = $fixture->member(FeeTariff::FAMILY, previous: true);
        $report = $fixture->service()->report($fixture->invoice([
            $fixture->line('COT_FAM', 2900, [$member]),
        ]));

        self::assertSame([1, [
            [NominativeDiscrepancy::NOT_ON_INVOICE, $missing['id'], 'Famille', -2900],
            [NominativeDiscrepancy::DIFFERENT_CATEGORY, $member['id'], null, null],
        ]], [
            $report->lines[0]->expectedQuantity,
            array_map(static fn(NominativeDiscrepancy $item): array => [
                $item->kind, $item->memberId, $item->rosterCategoryLabel, $item->costCents,
            ], $report->nominativeDiscrepancies),
        ]);
    }

    /** @return iterable<string, array{bool, int}> */
    public static function unlocatedReductions(): iterable
    {
        foreach ([true, false] as $named) {
            foreach ([1, 0, -1] as $quantity) {
                if ($named && $quantity === 0) {
                    continue;
                }
                yield ($named ? 'named' : 'summary') . ' ' . $quantity => [$named, $quantity];
            }
        }
    }

    #[DataProvider('unlocatedReductions')]
    public function testOnlyPositiveUnlocatedReductionsCoverQualifiedMembers(bool $named, int $quantity): void
    {
        $fixture = new InvoiceVerificationFixture();
        $one = $fixture->member(formation: 'Breveté');
        $two = $fixture->member(formation: 'Breveté');
        $report = $fixture->service()->report($fixture->invoice([
            $fixture->line('COT_NORM', 4100, [$one, $two]),
            $fixture->line('RED_ANIM_BREV', -700, [$one]),
            $fixture->line('RED_ANIM_BREV', -700, $named ? [$two] : [], null, $quantity),
        ]));

        self::assertSame([$quantity > 0 ? null : 2, $quantity > 0 ? [] : [$two['id']]], [
            $report->lines[1]->expectedQuantity,
            array_map(static fn(NominativeDiscrepancy $item): int => $item->memberId,
                $report->nominativeDiscrepancies),
        ]);
    }

    /** @return iterable<string, array{int}> */
    public static function unlocatedFees(): iterable
    {
        yield 'positive summary' => [1];
        yield 'zero summary' => [0];
        yield 'credit' => [-1];
    }

    #[DataProvider('unlocatedFees')]
    public function testAnUnlocatedSummaryKeepsKnownCountsAndPricesWithoutInventingMissingPeople(int $quantity): void
    {
        $fixture = new InvoiceVerificationFixture();
        $one = $fixture->member(previous: true);
        $missingNormal = $fixture->member(previous: true);
        $iama = $fixture->member(FeeTariff::IAMA, previous: true);
        $missingIama = $fixture->member(FeeTariff::IAMA, previous: true);
        $report = $fixture->service()->report($fixture->invoice([
            $fixture->line('COT_NORM', 4200, [$one]),
            $fixture->line('COT_NORM', 4100, [], null, $quantity),
            $fixture->line('COT_IAM_LOCAL', 1900, [$iama]),
        ]));

        self::assertSame([$quantity > 0 ? null : 2,
            $quantity > 0 ? 'Portée d’une autre ligne inconnue' : null, 4100, 100, 2,
            $quantity > 0 ? [] : [$missingNormal['id'], $missingIama['id']]], [
            $report->lines[0]->expectedQuantity, $report->lines[0]->quantityLimitLabel(),
            $report->lines[0]->expectedUnitPriceCents,
            $report->lines[0]->unitPriceDifferenceCents(), $report->lines[2]->expectedQuantity,
            array_map(static fn(NominativeDiscrepancy $item): int => $item->memberId,
                $report->nominativeDiscrepancies),
        ]);
    }

    /** @return iterable<string, array{bool}> */
    public static function opaqueLists(): iterable
    {
        yield 'unnamed summary' => [false];
        yield 'unmatched person' => [true];
    }

    #[DataProvider('opaqueLists')]
    public function testAnUnidentifiedChargeCanHideAnIamaMemberBilledAtTheWrongTariff(bool $unmatched): void
    {
        $fixture = new InvoiceVerificationFixture();
        $normal = $fixture->member(previous: true);
        $missingNormal = $fixture->member(previous: true);
        $iama = $fixture->member(FeeTariff::IAMA, previous: true);
        $misbilled = $fixture->member(FeeTariff::IAMA, previous: true);
        $normalLine = $fixture->line('COT_NORM', 4100, [$normal]);
        $iamaLine = $fixture->line('COT_IAM_LOCAL', 1900, [$iama]);
        $opaqueLine = new InvoiceLine('COT_NORM', 'Cotisation fictive', null, 4100, 1, 4100,
            $unmatched ? [new InvoicePerson('FictifAbsent', 'EssaiAbsent', '2000-01-01', null)] : []);
        $identifiedLine = $fixture->line('COT_NORM', 4100, [$misbilled], null);
        $before = $fixture->service()->report($fixture->invoice([$normalLine, $opaqueLine, $iamaLine]));
        $after = $fixture->service()->report($fixture->invoice([$normalLine, $identifiedLine, $iamaLine]));

        self::assertSame([[], [
            [NominativeDiscrepancy::NOT_ON_INVOICE, $missingNormal['id'], -4100],
            [NominativeDiscrepancy::DIFFERENT_CATEGORY, $misbilled['id'], 2200],
        ]], array_map(static fn($report): array => array_map(
            static fn(NominativeDiscrepancy $item): array => [$item->kind, $item->memberId, $item->costCents],
            $report->nominativeDiscrepancies
        ), [$before, $after]));
    }

    #[DataProvider('opaqueLists')]
    public function testAnUnidentifiedReductionCanCoverAMemberInADifferentSection(bool $unmatched): void
    {
        $fixture = new InvoiceVerificationFixture();
        $one = $fixture->member(formation: 'Breveté');
        $two = $fixture->member(formation: 'Breveté');
        $fee = $fixture->line('COT_NORM', 4100, [$one, $two]);
        $reduction = $fixture->line('RED_ANIM_BREV', -700, [$one]);
        $opaqueLine = new InvoiceLine('RED_ANIM_BREV', 'Réduction animateur breveté', 'ZX777B1', -700, 1, -700,
            $unmatched ? [new InvoicePerson('FictifAbsent', 'EssaiAbsent', '2000-01-01', null)] : []);
        $identifiedLine = $fixture->line('RED_ANIM_BREV', -700, [$two], 'ZX777B1');
        $before = $fixture->service()->report($fixture->invoice([$fee, $reduction, $opaqueLine]));
        $after = $fixture->service()->report($fixture->invoice([$fee, $reduction, $identifiedLine]));

        self::assertSame([[], [], [2, 0], [2, 0]], [
            $before->nominativeDiscrepancies, $after->nominativeDiscrepancies,
            array_column(array_slice($before->lines, 1), 'expectedQuantity'),
            array_column(array_slice($after->lines, 1), 'expectedQuantity'),
        ]);
    }

    /** @return iterable<string, array{bool}> */
    public static function unknownTariffSections(): iterable
    {
        yield 'same section' => [true];
        yield 'different section' => [false];
    }

    #[DataProvider('unknownTariffSections')]
    public function testAnUnknownTariffCannotSplitAQuantityInADisjointSection(bool $sameSection): void
    {
        $fixture = new InvoiceVerificationFixture();
        $one = $fixture->member(previous: true);
        $two = $fixture->member(previous: true);
        $report = $fixture->service()->report($fixture->invoice([
            $fixture->line('COT_NORM', 4100, [$one]),
            $fixture->line('FICTIF_INCONNU', 4100, [$two], $sameSection ? 'ZX777A1' : 'ZX777B1'),
        ]));

        self::assertSame([$sameSection ? null : 2, 4100], [
            $report->lines[0]->expectedQuantity, $report->lines[0]->expectedUnitPriceCents,
        ]);
    }

    #[DataProvider('unknownTariffSections')]
    public function testKnownNominativeErrorsRemainVisibleWithoutAnyLineCheck(bool $differentSection): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(leaving: true);
        $report = $fixture->service()->report($fixture->invoice([
            $fixture->line('FICTIF_INCONNU', 4100, [$member], $differentSection ? 'ZX777B1' : 'ZX777A1'),
        ]));

        self::assertSame([0, $differentSection ? 1 : 0,
            $differentSection ? 'Vérification partielle' : 'Non vérifiable'], [
            $report->checkedCount(), $report->errorCount(), $report->statusLabel(),
        ]);
    }
}
