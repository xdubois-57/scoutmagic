<?php

declare(strict_types=1);

namespace Tests\Modules\Fees\Service;

use Modules\Fees\FeeTariff;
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
    public function testAnUnlocatedSummaryLimitsOnlyCompatiblePositiveFeeCohorts(int $quantity): void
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
            $quantity > 0 ? [$missingIama['id']] : [$missingNormal['id'], $missingIama['id']]], [
            $report->lines[0]->expectedQuantity, $report->lines[0]->quantityLimitLabel(),
            $report->lines[0]->expectedUnitPriceCents,
            $report->lines[0]->unitPriceDifferenceCents(), $report->lines[2]->expectedQuantity,
            array_map(static fn(NominativeDiscrepancy $item): int => $item->memberId,
                $report->nominativeDiscrepancies),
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
