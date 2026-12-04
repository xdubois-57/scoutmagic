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
final class InvoiceNominativeScopeTest extends TestCase
{
    /** @return iterable<string, array{FeeTariff, string, int, ?array}> */
    public static function limitedTariffs(): iterable
    {
        yield 'guests only' => [FeeTariff::NORMAL, 'COT_INVITE', 1100, ['2027-06-01']];
        yield 'IAMA only' => [FeeTariff::IAMA, 'COT_IAM_LOCAL', 1900, null];
    }

    /** @param list<string>|null $starts */
    #[DataProvider('limitedTariffs')]
    public function testAnInvoiceDoesNotAccuseMembersOfOtherTariffCohorts(
        FeeTariff $tariff,
        string $reference,
        int $price,
        ?array $starts
    ): void {
        $fixture = new InvoiceVerificationFixture();
        $billed = $fixture->member($tariff, $starts);
        $fixture->member();
        $invoice = $fixture->invoice([$fixture->line($reference, $price, [$billed])]);

        self::assertSame([], $fixture->service()->nominativeDiscrepancies($invoice));
    }

    public function testAnActualGuestOmissionUsesTheGuestCohortAndDocumentPrice(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $billed = $fixture->member(FeeTariff::NORMAL, ['2027-06-01']);
        $missing = $fixture->member(FeeTariff::IAMA, ['2027-06-01']);
        $fixture->member();
        $invoice = $fixture->invoice([$fixture->line('COT_INVITE', 1100, [$billed])]);
        $items = $fixture->service()->nominativeDiscrepancies($invoice);

        self::assertSame([[NominativeDiscrepancy::NOT_ON_INVOICE, $missing['id'], -1100]], array_map(
            static fn(NominativeDiscrepancy $item): array => [$item->kind, $item->memberId, $item->costCents], $items
        ));
    }

    public function testAnUnmatchedPersonMayBeTheApparentlyMissingMember(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $billed = $fixture->member();
        $fixture->member();
        $unknown = ['person' => new InvoicePerson('FictifAbsent', 'EssaiAbsent', '2000-01-01', null)];
        $line = new InvoiceLine('COT_NORM', 'Cotisation de test', 'ZX777A1', 4100, 2, 8200, [
            $billed['person'], $unknown['person'],
        ]);
        $report = $fixture->service()->report($fixture->invoice([$line]));

        self::assertSame([[], 1, false], [
            $report->nominativeDiscrepancies, $report->unmatchedPeopleCount, $report->isConforming(),
        ]);
    }

    public function testAnUnmatchedReductionCannotAccuseAnotherQualifiedMember(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $billed = $fixture->member(formation: 'BACV');
        $fixture->member(formation: 'Woodbadge');
        $line = new InvoiceLine('RED_ANIM_BREV', 'Réduction animateur breveté', 'ZX777A1', -700, 2, -1400, [
            $billed['person'], new InvoicePerson('FictifAbsent', 'EssaiAbsent', '2000-01-01', null),
        ]);

        self::assertSame([], $fixture->service()->nominativeDiscrepancies($fixture->invoice([$line])));
    }

    /** @return iterable<string, array{string}> */
    public static function ambiguousCoverage(): iterable
    {
        foreach (['summary', 'split', 'credit'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('ambiguousCoverage')]
    public function testAmbiguousCoverageDoesNotInventMissingPeople(string $case): void
    {
        $fixture = new InvoiceVerificationFixture();
        $billed = $fixture->member();
        $other = $fixture->member();
        $lines = [$fixture->line('COT_NORM', 4100, [$billed], quantity: $case === 'credit' ? -1 : 1)];
        if ($case === 'summary') {
            $lines[] = $fixture->line('COT_FAM', 2900, [], quantity: 1);
        } elseif ($case === 'split') {
            $lines[] = $fixture->line('COT_NORM', 4100, [$billed]);
        }
        $invoice = $fixture->invoice($lines);

        self::assertSame([], $fixture->service()->nominativeDiscrepancies($invoice));
    }

    /** @return iterable<string, array{int, int, ?int}> */
    public static function documentPrices(): iterable
    {
        yield 'conflicting prices cannot be chosen arbitrarily' => [2900, 3000, null];
        yield 'equal document prices are usable' => [2900, 2900, 1200];
        yield 'zero is a document price' => [0, 0, 4100];
    }

    #[DataProvider('documentPrices')]
    public function testNominativeCostUsesOnlyAUniquePriceFromThisDocument(int $first, int $second, ?int $expected): void
    {
        $fixture = new InvoiceVerificationFixture();
        $wrong = $fixture->member(FeeTariff::FAMILY);
        $one = $fixture->member(FeeTariff::FAMILY);
        $two = $fixture->member(FeeTariff::FAMILY);
        $invoice = $fixture->invoice([
            $fixture->line('COT_NORM', 4100, [$wrong]),
            $fixture->line('COT_FAM', $first, [$one]),
            $fixture->line('COT_FAM', $second, [$two]),
        ]);

        self::assertSame([[NominativeDiscrepancy::DIFFERENT_CATEGORY, $wrong['id'], $expected]], array_map(
            static fn(NominativeDiscrepancy $item): array => [$item->kind, $item->memberId, $item->costCents],
            $fixture->service()->nominativeDiscrepancies($invoice)
        ));
    }

    public function testUnknownEligibilityDoesNotInventAnExactExpectedCategory(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(FeeTariff::NORMAL, [null]);
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', 4100, [$member])]);

        self::assertSame([], $fixture->service()->nominativeDiscrepancies($invoice));
    }

    public function testUnknownSectionsDoNotProveAMissingReduction(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(sectionId: null, formation: 'BACV');
        $fixture->member(sectionId: null, formation: 'Woodbadge');
        $invoice = $fixture->invoice([$fixture->line('RED_ANIM_BREV', -700, [$member], null)]);

        self::assertSame([], $fixture->service()->nominativeDiscrepancies($invoice));
    }

    public function testACreditPreventsAnExhaustiveCoverageClaimForTheSameCohort(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member();
        $fixture->member();
        $invoice = $fixture->invoice([
            $fixture->line('COT_NORM', 4100, [$member]),
            $fixture->line('COT_NORM', 4100, [$member], quantity: -1),
        ]);

        self::assertSame([], $fixture->service()->nominativeDiscrepancies($invoice));
    }

    public function testACreditIsNotANewAccusationAboutCategorySectionOrDeparture(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(FeeTariff::FAMILY, sectionId: $fixture->otherSectionId, leaving: true);
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', 4100, [$member], quantity: -1)]);
        $report = $fixture->service()->report($invoice);

        self::assertSame([[], 0, 'Vérification partielle'], [
            $report->nominativeDiscrepancies, $report->errorCount(), $report->statusLabel(),
        ]);
    }
    /** @return iterable<string, array{string, ?string}> */
    public static function unlocatedPeople(): iterable
    {
        yield 'unknown tariff' => ['FICTIF_INCONNU', 'ZX777A1'];
        yield 'unknown section' => ['COT_NORM', null];
        yield 'both unknown' => ['FICTIF_INCONNU', null];
    }

    #[DataProvider('unlocatedPeople')]
    public function testAnUnlocatedPersonMayBelongToAnyCompatibleBilledCohort(string $reference, ?string $section): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member();
        $fixture->member();
        $billedLine = $fixture->line('COT_NORM', 4100, [$member]);
        $unmatchedLine = new InvoiceLine($reference, 'Cotisation fictive', $section, 4100, 1, 4100, [
            new InvoicePerson('FictifAbsent', 'EssaiAbsent', '2000-01-01', null),
        ]);
        $report = $fixture->service()->report($fixture->invoice([$billedLine, $unmatchedLine]));

        self::assertSame([[], 1, 'Vérification partielle'], [
            $report->nominativeDiscrepancies, $report->unmatchedPeopleCount, $report->statusLabel(),
        ]);
    }

    public function testAnUnlocatedReductionCannotAccuseAnotherQualifiedMember(): void
    {
        $fixture = new InvoiceVerificationFixture();
        $member = $fixture->member(formation: 'BACV');
        $fixture->member(formation: 'Woodbadge');
        $billedLine = $fixture->line('RED_ANIM_BREV', -700, [$member]);
        $unmatchedLine = new InvoiceLine('RED_ANIM_BREV', 'Réduction animateur breveté', null, -700, 1, -700, [
            new InvoicePerson('FictifAbsent', 'EssaiAbsent', '2000-01-01', null),
        ]);
        $invoice = $fixture->invoice([$billedLine, $unmatchedLine]);

        self::assertSame([], $fixture->service()->nominativeDiscrepancies($invoice));
    }

}
