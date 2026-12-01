<?php

declare(strict_types=1);

namespace Tests\Modules\Fees\Service;

use Modules\Fees\FeeTariff;
use Modules\Fees\Service\BrevetDetector;
use Modules\Fees\Value\ReconstitutedLine;
use Modules\Leadership\Api\FormationLevel;
use Modules\Leadership\Api\FormationLevelInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Fees\InvoiceVerificationFixture;

#[Group('database')]
final class InvoiceVerificationReportTest extends TestCase
{
    public function testTheIamaCohortIsCountedFromTheFrozenDeskChoice(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(FeeTariff::IAMA);
        $invoice = $fixture->invoice([$fixture->line('COT_IAM_LOCAL', 1900, [$member])]);

        self::assertSame(1, $fixture->service()->reconstitutedLines($invoice)[0]->expectedQuantity);
    }

    public function testAProvenGuestIsCountedWithoutRequiringADeskGuestCode(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(FeeTariff::NORMAL, ['2027-06-01']);
        $invoice = $fixture->invoice([$fixture->line('COT_INVITE', 1100, [$member])]);

        self::assertSame(1, $fixture->service()->reconstitutedLines($invoice)[0]->expectedQuantity);
    }

    public function testAProvenGuestIsNotAlsoCountedOnTheOrdinaryDeskTariff(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(FeeTariff::NORMAL, ['2027-06-01']);
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', 4100, [$member])]);

        self::assertSame(0, $fixture->service()->reconstitutedLines($invoice)[0]->expectedQuantity);
    }

    public function testAKnownPriceErrorIsReportedEvenWithoutASnapshot(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $invoice = $fixture->invoice([$fixture->line('COT_IAM_LOCAL', 2000, [], null, 1)], null);

        self::assertSame(1, $fixture->service()->countDiscrepancies($invoice));
    }

    public function testAnUnrecognisedQualificationDoesNotProveZeroBrevetHolders(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(formation: 'Formulation inconnue');
        $invoice = $fixture->invoice([$fixture->line('RED_ANIM_BREV', -700, [$member])]);
        $levels = new class implements FormationLevelInterface {
            public function resolve(?string $rawFormationLevel): FormationLevel
            {
                return new FormationLevel('unknown', 'Non reconnu', false, false, false);
            }
        };

        self::assertNull(
            $fixture->service(new BrevetDetector($levels))->reconstitutedLines($invoice)[0]->expectedQuantity
        );
    }

    public function testTheFallbackDoesNotInventAQualificationForAnUnreadableWording(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(formation: 'Formulation inconnue');
        $invoice = $fixture->invoice([$fixture->line('RED_ANIM_BREV', -700, [$member])]);

        self::assertNull($fixture->service()->reconstitutedLines($invoice)[0]->expectedQuantity);
    }

    public function testAnUnmappedTariffDoesNotProveThatTheNormalCohortIsEmpty(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member('unmapped');
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', 4100, [$member])]);

        self::assertNull($fixture->service()->reconstitutedLines($invoice)[0]->expectedQuantity);
    }

    public function testAnUnknownMemberSectionCannotBeSilentlyExcludedFromTheBilledSection(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(sectionId: null);
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', 4100, [$member])]);

        self::assertNull($fixture->service()->reconstitutedLines($invoice)[0]->expectedQuantity);
    }

    public function testOldSnapshotFactsAreNotReconstructedFromTheCurrentRoster(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member();
        $snapshotId = $fixture->snapshot();
        $fixture->pdo->prepare(
            'UPDATE fees_roster_snapshot_members SET first_function_start = NULL, function_starts_complete = NULL, '
            . 'present_previous_year = NULL WHERE snapshot_id = ?'
        )->execute([$snapshotId]);
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', 4100, [$member])], $snapshotId);

        self::assertNull($fixture->service()->reconstitutedLines($invoice)[0]->expectedQuantity);
    }

    /** @return iterable<string, array{FeeTariff|string|null, list<?string>, bool, bool, ?int, list<?int>}> */
    public static function frozenCohorts(): iterable
    {
        yield 'IAMA outside guest period' => [FeeTariff::IAMA, ['2026-09-01'], false, false, 0, [0, 1, 0]];
        yield 'guest overrides IAMA' => [FeeTariff::IAMA, ['2027-06-01'], false, false, 0, [0, 0, 1]];
        yield 'IAMA with unknown start' => [FeeTariff::IAMA, [null], false, false, 0, [0, null, null]];
        yield 'previous inactive presence excludes guest' => [FeeTariff::NORMAL, ['2027-06-01'], true, false, 0, [1, 0, 0]];
        yield 'previous import missing' => [FeeTariff::NORMAL, ['2027-06-01'], false, true, 0, [null, 0, null]];
        yield 'ineligible Desk guest' => [FeeTariff::GUEST, ['2026-09-01'], false, false, 0, [null, 0, 0]];
        yield 'Desk guest with unknown start' => [FeeTariff::GUEST, [null], false, false, 0, [null, 0, null]];
        yield 'no Desk tariff outside period' => [null, ['2026-09-01'], false, false, 0, [null, null, 0]];
        yield 'proven guest without Desk tariff' => [null, ['2027-06-01'], false, false, 0, [0, 0, 1]];
        yield 'unknown section only affects possible tariff' => [FeeTariff::IAMA, ['2026-09-01'], false, false, null, [0, null, 0]];
        yield 'known earlier function excludes guest despite missing start' => [
            FeeTariff::IAMA, ['2027-06-01', '2026-09-01', null], false, false, 0, [0, 1, 0],
        ];
    }

    /** @param list<?string> $starts @param list<?int> $expected */
    #[DataProvider('frozenCohorts')]
    public function testOnlyRelevantFrozenUncertaintyPreventsACohortCount(
        FeeTariff|string|null $tariff,
        array $starts,
        bool $previous,
        bool $removePreviousImport,
        ?int $section,
        array $expected
    ): void {
        $fixture = new InvoiceVerificationFixture();
        $fixture->member($tariff, $starts, $section, $previous);
        if ($removePreviousImport) {
            $fixture->pdo->prepare('DELETE FROM import_journal WHERE scout_year_id = ?')
                ->execute([$fixture->previousYearId]);
        }
        $invoice = $fixture->invoice([
            $fixture->line('COT_NORM', 4100),
            $fixture->line('COT_IAM_LOCAL', 1900),
            $fixture->line('COT_INVITE', 1100),
        ]);

        self::assertSame($expected, array_column($fixture->service()->reconstitutedLines($invoice), 'expectedQuantity'));
    }

    public function testAllFiveNamedTariffsCanBeFullyVerified(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $lines = [];
        foreach ([
            [FeeTariff::NORMAL, 'COT_NORM', 4100],
            [FeeTariff::COUPLE, 'COT_COUPLE', 3300],
            [FeeTariff::FAMILY, 'COT_FAM', 2900],
            [FeeTariff::IAMA, 'COT_IAM_LOCAL', 1900],
            [FeeTariff::NORMAL, 'COT_INVITE', 1100],
        ] as [$tariff, $reference, $price]) {
            $member = $fixture->member($tariff, $reference === 'COT_INVITE' ? ['2027-06-01'] : null);
            $lines[] = $fixture->line($reference, $price, [$member]);
        }
        $report = $fixture->service()->report($fixture->invoice($lines));

        self::assertSame([[1, 1, 1, 1, 1], [4100, 3300, 2900, 1900, 1100], 10, true, 0, []], [
            array_column($report->lines, 'expectedQuantity'),
            array_column($report->lines, 'expectedUnitPriceCents'),
            $report->checkedCount(), $report->isConforming(), $report->errorCount(), $report->limits,
        ]);
    }

    /** @return iterable<string, array{?string, ?int, int, ?int}> */
    public static function priceEvidence(): iterable
    {
        yield 'unqualified' => [null, 1900, 1900, null];
        yield 'another season' => ['2025-2026', 1900, 1900, null];
        yield 'known zero is a price' => ['2026-2027', 0, 0, 0];
        yield 'missing price is not zero' => ['2026-2027', null, 0, null];
        yield 'exact confirmed season' => ['2026-2027', 1900, 1900, 1900];
    }

    #[DataProvider('priceEvidence')]
    public function testPriceEvidenceMustBeQualifiedForTheExactStoredSeason(
        ?string $confirmedYear,
        ?int $savedPrice,
        int $billedPrice,
        ?int $expected
    ): void {
        $fixture = new InvoiceVerificationFixture(confirmedYear: $confirmedYear);
        $fixture->tariffs->save(FeeTariff::IAMA, null, $savedPrice);
        $member = $fixture->member(FeeTariff::IAMA);
        $report = $fixture->service()->report($fixture->invoice([
            $fixture->line('COT_IAM_LOCAL', $billedPrice, [$member]),
        ]));

        self::assertSame([$expected, $expected !== null, $expected !== null, 0], [
            $report->lines[0]->expectedUnitPriceCents,
            $report->lines[0]->allChecksMatch(), $report->isConforming(), $report->errorCount(),
        ]);
    }

    public function testTheCurrentScaleIsNotAppliedToAHistoricalInvoice(): void
    {
        $fixture = new InvoiceVerificationFixture('2025-2026', '2026-2027');
        $member = $fixture->member(FeeTariff::IAMA);
        $report = $fixture->service()->report($fixture->invoice([
            $fixture->line('COT_IAM_LOCAL', 1900, [$member]),
        ]));

        self::assertSame([1, null, false, 'Vérification partielle'], [
            $report->lines[0]->expectedQuantity, $report->lines[0]->expectedUnitPriceCents,
            $report->isConforming(), $report->statusLabel(),
        ]);
    }

    /** @return iterable<string, array{string}> */
    public static function independentPrices(): iterable
    {
        foreach (['no snapshot', 'no section', 'negative quantity', 'split cohort'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('independentPrices')]
    public function testPriceErrorsRemainVisibleWhenQuantityCannotBeChecked(string $case): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(FeeTariff::IAMA);
        $lines = [$fixture->line(
            'COT_IAM_LOCAL', 2000, [$member], $case === 'no section' ? null : 'ZX777A1',
            $case === 'negative quantity' ? -1 : 1
        )];
        if ($case === 'split cohort') {
            $lines[] = $fixture->line('COT_IAM_LOCAL', 2100, [$member]);
        }
        $report = $fixture->service()->report($fixture->invoice($lines, $case === 'no snapshot' ? null : 0));

        self::assertSame([null, 1900, 100, $case === 'split cohort' ? 2 : 1, 'Vérification partielle', false], [
            $report->lines[0]->expectedQuantity, $report->lines[0]->expectedUnitPriceCents,
            $report->lines[0]->unitPriceDifferenceCents(), $report->errorCount(),
            $report->statusLabel(), $report->isConforming(),
        ]);
    }

    public function testNoExecutedCheckCanNeverProduceConformity(): void
    {
        $fixture = new InvoiceVerificationFixture(confirmedYear: null);
        $report = $fixture->service()->report($fixture->invoice([
            $fixture->line('COT_IAM_LOCAL', 1900, [], null, 1),
        ], null));

        self::assertSame([0, 0, false, false, 'Non vérifiable', true], [
            $report->checkedCount(), $report->errorCount(), $report->isComplete(),
            $report->isConforming(), $report->statusLabel(), $report->limits !== [],
        ]);
    }

    public function testMatchingQuantityDoesNotHideAnUnconfirmedPrice(): void
    {
        $fixture = new InvoiceVerificationFixture(confirmedYear: null);
        $member = $fixture->member();
        $report = $fixture->service()->report($fixture->invoice([$fixture->line('COT_NORM', 4100, [$member])]));

        self::assertSame([true, false, false, 'Vérification partielle', ReconstitutedLine::UNDETERMINED_PRICE], [
            $report->lines[0]->matches(), $report->lines[0]->allChecksMatch(), $report->isConforming(),
            $report->statusLabel(), $report->lines[0]->priceUndeterminedReason,
        ]);
    }

    public function testASummaryCanMatchCountsWithoutProvingNominativeCompleteness(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $fixture->member();
        $report = $fixture->service()->report($fixture->invoice([$fixture->line('COT_NORM', 4100, [], quantity: 1)]));

        self::assertSame([true, true, false, 0, 'Vérification partielle'], [
            $report->lines[0]->allChecksMatch(), $report->hasUnnamedLines,
            $report->isConforming(), $report->errorCount(), $report->statusLabel(),
        ]);
    }

    public function testAPlannedDepartureIsInformationRatherThanAnInvoiceError(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(leaving: true);
        $report = $fixture->service()->report($fixture->invoice([$fixture->line('COT_NORM', 4100, [$member])]));

        self::assertSame([1, true, true, 0, 'Conforme'], [
            count($report->nominativeDiscrepancies), $report->nominativeDiscrepancies[0]->isInformation(),
            $report->isConforming(), $report->errorCount(), $report->statusLabel(),
        ]);
    }

    public function testEachReportReadsOneContextAndDoesNotMemoizeMutableConfiguration(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $fixture->invoices = new class ($fixture->pdo) extends \Modules\Fees\Repository\InvoiceRepository {
            public int $reads = 0;
            public function findLines(int $invoiceId): array
            {
                ++$this->reads;
                return parent::findLines($invoiceId);
            }
        };
        $fixture->snapshots = new class ($fixture->pdo) extends \Core\Import\RosterSnapshotRepository {
            public int $reads = 0;
            public function findMembers(int $snapshotId): array
            {
                ++$this->reads;
                return parent::findMembers($snapshotId);
            }
        };
        $member = $fixture->member();
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', 4100, [$member])]);
        $service = $fixture->service();
        $first = $service->report($invoice);
        $fixture->tariffs->save(FeeTariff::NORMAL, null, 4200);
        $second = $service->report($invoice);

        self::assertSame([2, 2, 4100, 4200, true, false], [
            $fixture->invoices->reads, $fixture->snapshots->reads,
            $first->lines[0]->expectedUnitPriceCents, $second->lines[0]->expectedUnitPriceCents,
            $first->isConforming(), $second->isConforming(),
        ]);
    }

    public function testVerificationDoesNotRewriteHistoricalInvoiceOrSnapshotRows(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member();
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', 4300, [$member])]);
        $read = static fn(): array => array_map(
            static fn(string $table): array => $fixture->pdo->query('SELECT * FROM ' . $table)->fetchAll(),
            ['fees_invoices', 'fees_invoice_lines', 'fees_roster_snapshot_members']
        );
        $before = $read();
        $fixture->service()->report($invoice);

        self::assertSame($before, $read());
    }
}
