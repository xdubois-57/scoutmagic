<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Statistics;

use Core\Privacy\Statistics\AggregateSettler;
use PHPUnit\Framework\TestCase;

/**
 * The threshold of decision D3 (RGPD chantier, IT-04): a cell under five
 * goes up a level, and no merged cell can be recomputed by subtracting the
 * kept cells from a kept total.
 */
final class AggregateSettlerTest extends TestCase
{
    /** The maintainer's example: three roles at 20, 10 and 2. */
    public function testThreeRolesAtTwentyTenAndTwoKeepTwentyAndAMergedTwelve(): void
    {
        $original = [self::cell(['animateur'], 2), self::cell(['anime'], 20), self::cell(['autre'], 10)];
        $settled = AggregateSettler::settle($original, 1);

        $this->assertSame([
            ['dims' => [null], 'people' => 12],
            ['dims' => ['anime'], 'people' => 20],
        ], $settled);
        $this->assertNothingMergedCanBeRecomputed($original, $settled, 1);
    }

    public function testCellsAtTheThresholdAreKeptAsTheyAre(): void
    {
        $settled = AggregateSettler::settle([self::cell(['anime'], 5), self::cell(['animateur'], 7)], 1);

        $this->assertSame([
            ['dims' => ['animateur'], 'people' => 7],
            ['dims' => ['anime'], 'people' => 5],
        ], $settled);
    }

    /** Two small cells make a remainder of three people: beside « 30 », it would describe them. */
    public function testARemainderUnderFiveTakesTheSmallestKeptCellWithIt(): void
    {
        $original = [self::cell(['a'], 1), self::cell(['b'], 2), self::cell(['c'], 30)];
        $settled = AggregateSettler::settle($original, 1);

        $this->assertSame([['dims' => [null], 'people' => 33]], $settled);
        $this->assertNothingMergedCanBeRecomputed($original, $settled, 1);
    }

    /** Two small cells that reach five together keep the large one apart. */
    public function testTwoSmallCellsReachingFiveTogetherLeaveTheOthersDetailed(): void
    {
        $original = [self::cell(['a'], 2), self::cell(['b'], 3), self::cell(['c'], 30)];
        $settled = AggregateSettler::settle($original, 1);

        $this->assertSame([['dims' => [null], 'people' => 5], ['dims' => ['c'], 'people' => 30]], $settled);
        $this->assertNothingMergedCanBeRecomputed($original, $settled, 1);
    }

    /**
     * A remainder of one person met by a large named cell (PR #1694
     * review): published as « 1 » beside « anime = 30 », it would name its
     * person without any subtraction. The named cell joins it.
     */
    public function testARemainderOfOnePersonIsNeverPublishedBesideANamedCell(): void
    {
        $settled = AggregateSettler::settle([self::cell([null], 1), self::cell(['anime'], 30)], 1);

        $this->assertSame([['dims' => [null], 'people' => 31]], $settled);
    }

    public function testAYearUnderTheThresholdKeepsNothing(): void
    {
        $this->assertSame([], AggregateSettler::settle([self::cell(['anime', '3'], 4)], 2));
        $this->assertSame([], AggregateSettler::settle([], 2));
    }

    /** A section under five goes up into its role; the role itself is judged at its own level. */
    public function testASmallSectionGoesUpIntoItsRoleAndTheRuleHoldsAtEachLevel(): void
    {
        $original = [
            self::cell(['anime', '1'], 12),
            self::cell(['anime', '2'], 9),
            self::cell(['anime', '3'], 3),
            self::cell(['animateur', '1'], 6),
        ];
        $settled = AggregateSettler::settle($original, 2);

        // anime: section 3 (3) merged, and the smallest remaining (9) with it.
        $this->assertSame([
            ['dims' => ['animateur', '1'], 'people' => 6],
            ['dims' => ['anime', null], 'people' => 12],
            ['dims' => ['anime', '1'], 'people' => 12],
        ], $settled);
        $this->assertNothingMergedCanBeRecomputed($original, $settled, 2);
    }

    /** An earlier pass's remainder counts as a merged cell: one more small cell needs no second sacrifice. */
    public function testAnEarlierRemainderCountsAsAMergedCell(): void
    {
        $settled = AggregateSettler::settle([
            self::cell([null], 12),
            self::cell(['anime'], 20),
            self::cell(['animateur'], 1),
        ], 1);

        $this->assertSame([['dims' => [null], 'people' => 13], ['dims' => ['anime'], 'people' => 20]], $settled);
    }

    public function testPendingAndSettledCellsOfTheSameDimensionsAreAddedFirst(): void
    {
        $settled = AggregateSettler::settle([
            self::cell(['anime'], 4),
            self::cell(['anime'], 1),
            self::cell(['animateur'], 5),
        ], 1);

        $this->assertSame([['dims' => ['animateur'], 'people' => 5], ['dims' => ['anime'], 'people' => 5]], $settled);
    }

    /** Pyramid depth: branch, gender, year in the branch. */
    public function testThePyramidMergesUpToTheBranchAndGender(): void
    {
        $original = [
            self::cell(['louveteaux', 'female', '1'], 6),
            self::cell(['louveteaux', 'female', '2'], 6),
            self::cell(['louveteaux', 'female', '3'], 2),
            self::cell(['louveteaux', 'male', '1'], 8),
            self::cell(['louveteaux', 'male', '2'], 7),
        ];
        $settled = AggregateSettler::settle($original, 3);

        // Girls of the 3rd year (2) merged, and the smallest remaining year
        // of the girls (6) with them: « filles, année non précisée : 8 ».
        $this->assertContains(['dims' => ['louveteaux', 'female', null], 'people' => 8], $settled);
        $this->assertNothingMergedCanBeRecomputed($original, $settled, 3);
    }

    public function testANegativeCountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AggregateSettler::settle([self::cell(['anime'], -1)], 1);
    }

    /**
     * The rule, checked against the cells that went in: at every level, a
     * remainder hides either nothing or at least two cells of that level —
     * so subtracting the kept cells from the total never gives one cell.
     * And settling again changes nothing.
     *
     * @param list<array{dims: list<?string>, people: int}> $original every
     *        dimension given
     * @param list<array{dims: list<?string>, people: int}> $settled
     */
    private function assertNothingMergedCanBeRecomputed(array $original, array $settled, int $depth): void
    {
        $this->assertSame($settled, AggregateSettler::settle($settled, $depth), 'Settling is a fixed point.');
        $this->assertSame(
            array_sum(array_column($original, 'people')),
            array_sum(array_column($settled, 'people')),
            'Nobody is lost by merging.'
        );
        foreach ($settled as $cell) {
            $this->assertGreaterThanOrEqual(AggregateSettler::THRESHOLD, $cell['people'], 'No kept cell is under five.');
            $level = array_search(null, $cell['dims'], true);
            if ($level === false) {
                continue;
            }
            $prefix = array_slice($cell['dims'], 0, $level);
            $hidden = [];
            foreach ($original as $row) {
                if (array_slice($row['dims'], 0, $level) !== $prefix) {
                    continue;
                }
                $value = $row['dims'][$level];
                $kept = false;
                foreach ($settled as $other) {
                    if (array_slice($other['dims'], 0, $level + 1) === [...$prefix, $value]) {
                        $kept = true;
                        break;
                    }
                }
                if (!$kept) {
                    $hidden[(string) $value] = true;
                }
            }
            $this->assertGreaterThanOrEqual(
                2,
                count($hidden),
                'The remainder under « ' . implode('/', $prefix) . ' » hides a single cell.'
            );
        }
    }

    /**
     * @param list<?string> $dims
     * @return array{dims: list<?string>, people: int}
     */
    private static function cell(array $dims, int $people): array
    {
        return ['dims' => $dims, 'people' => $people];
    }
}
