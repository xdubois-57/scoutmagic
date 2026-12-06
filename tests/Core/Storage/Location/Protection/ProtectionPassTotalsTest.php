<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Storage\Location\Protection;

use Core\Storage\Location\Protection\ProtectionPassResult;
use Core\Storage\Location\Protection\ProtectionPassTotals;
use PHPUnit\Framework\TestCase;

/**
 * The running sum of a pass spread over several runs (issue #1457).
 */
final class ProtectionPassTotalsTest extends TestCase
{
    /**
     * @param array<string, string> $failures
     * @param array<string, int> $codes
     */
    private function slice(int $copied, array $failures = [], array $codes = []): ProtectionPassResult
    {
        return ProtectionPassResult::finished('inventory', '2026-09-01 02:00:00', 0, $copied, $failures, $codes);
    }

    private function sweep(int $absent = 0, int $deleted = 0, bool $refused = false): ProtectionPassResult
    {
        return ProtectionPassResult::finishedSweep('2026-09-01 02:00:00', $absent, $deleted, $refused);
    }

    public function testSlicesAreSummedAndTheirReasonsMerged(): void
    {
        $totals = (new ProtectionPassTotals())
            ->plus($this->slice(5, ['12/a.jpg' => 'x'], ['transfer_error' => 1]))
            ->plus($this->sweep(1, 2))
            ->plus($this->slice(7, ['12/b.jpg' => 'y', '12/c.jpg' => 'z'], ['transfer_error' => 1, 'size_mismatch' => 1]));

        $this->assertSame(12, $totals->copied);
        $this->assertSame(3, $totals->failed);
        $this->assertSame(1, $totals->markedAbsent);
        $this->assertSame(2, $totals->deleted);
        $this->assertSame(3, $totals->slices);
        $this->assertSame(['size_mismatch' => 1, 'transfer_error' => 2], $totals->failureReasons);
    }

    public function testARefusalInAnySliceStaysARefusalOfThePass(): void
    {
        $totals = (new ProtectionPassTotals())
            ->plus($this->sweep(0, 0, true))
            ->plus($this->slice(0));

        $this->assertTrue($totals->refusedMassDisappearance);
    }

    public function testItSurvivesTheRoundTripThroughTheColumn(): void
    {
        $totals = (new ProtectionPassTotals())
            ->plus($this->slice(3, ['12/a.jpg' => 'x'], ['checksum_mismatch' => 1]))
            ->plus($this->sweep(4, 5, true));

        $back = ProtectionPassTotals::fromJson($totals->toJson());

        $this->assertEquals($totals, $back);
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function unreadableColumns(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'not json' => ['{oops'],
            'a scalar' => ['42'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableColumns')]
    public function testAnUnreadableColumnIsAPassThatStartsFromZero(?string $json): void
    {
        $this->assertEquals(new ProtectionPassTotals(), ProtectionPassTotals::fromJson($json));
    }

    public function testNonsenseValuesInsideTheColumnAreDropped(): void
    {
        $totals = ProtectionPassTotals::fromJson((string) json_encode([
            'copied' => -4,
            'failed' => 'many',
            'slices' => 2,
            'failure_reasons' => ['transfer_error' => 2, 'bad' => 'x', 'zero' => 0, 7 => 3],
        ]));

        $this->assertSame(0, $totals->copied);
        $this->assertSame(0, $totals->failed);
        $this->assertSame(2, $totals->slices);
        $this->assertSame(['transfer_error' => 2], $totals->failureReasons);
    }

    public function testTheJournalContextCarriesCountsAndCodesOnly(): void
    {
        $context = (new ProtectionPassTotals(3, 1, 0, 0, 2, false, ['transfer_error' => 1]))->toArray();

        $this->assertSame(
            ['copied', 'failed', 'marked_absent', 'deleted', 'slices', 'failure_reasons', 'refused_mass_disappearance'],
            array_keys($context)
        );
    }
}
