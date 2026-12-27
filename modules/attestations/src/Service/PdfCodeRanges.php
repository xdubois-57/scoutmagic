<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Service;

/**
 * What a font says of its codes, range by range, as the file writes it
 * (issue #2126).
 *
 * A range stays a range: « 0000 to FFFF » is one entry here and sixty-five
 * thousand once written out, which a few fonts on one page are enough to turn
 * into more memory than the site has.
 *
 * Two ranges giving one code two meanings leave no way to know which one a
 * viewer follows: looking anything up is then refused.
 */
final class PdfCodeRanges
{
    /** @var list<array{0: int, 1: int, 2: string|list<string>}> first code, last code, value or one per code */
    private array $ranges = [];

    private bool $isSorted = true;

    /** @param string|list<string> $value the same for every code, or one for each */
    public function add(int $first, int $last, string|array $value): void
    {
        if ($last >= $first) {
            $this->ranges[] = [$first, $last, $value];
            $this->isSorted = false;
        }
    }

    /**
     * What is said of a code, and how far into its range it is.
     *
     * @return array{0: string, 1: int}|null null when no range holds it
     *
     * @throws \UnexpectedValueException when ranges overlap
     */
    public function find(int $code): ?array
    {
        $this->sort();

        [$low, $high] = [0, count($this->ranges) - 1];
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            [$first, $last, $value] = $this->ranges[$middle];
            if ($code < $first) {
                $high = $middle - 1;
            } elseif ($code > $last) {
                $low = $middle + 1;
            } else {
                $offset = $code - $first;
                $found = is_array($value) ? ($value[$offset] ?? null) : $value;

                return $found === null ? null : [$found, is_array($value) ? 0 : $offset];
            }
        }

        return null;
    }

    private function sort(): void
    {
        if ($this->isSorted) {
            return;
        }

        usort($this->ranges, static fn(array $one, array $other): int => $one[0] <=> $other[0]);
        $reached = -1;
        foreach ($this->ranges as [$first, $last]) {
            if ($first <= $reached) {
                throw new \UnexpectedValueException('A code with two meanings.');
            }
            $reached = $last;
        }
        $this->isSorted = true;
    }
}
