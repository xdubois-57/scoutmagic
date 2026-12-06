<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Statistics;

/**
 * The threshold of decision D3 (docs/privacy/inventory.md), applied to the
 * cells of ONE measure of ONE scout year. Pure: rows in, rows out.
 *
 * A row is a cell: its dimensions, most general first, and a count of
 * people. A NULL dimension means « merged at this level »: the row with
 * dimensions `['animateur', null]` holds the animateurs of every section
 * that was too small to be kept on its own. The levels are therefore a
 * tree — year, then dim1, then dim2… — and settling walks it bottom-up:
 *
 * 1. **A cell under {@see THRESHOLD} people is merged into its parent**,
 *    with everything below it.
 * 2. **No merged cell can be recomputed by subtraction.** The parent's
 *    total and its kept cells are read together, so when exactly ONE cell
 *    of a level is merged, the smallest remaining cell of that level is
 *    merged too. Three roles counting 20, 10 and 2 keep « 20 » and a merged
 *    remainder of 12. A level that already held merged people from an
 *    earlier pass counts that remainder as one more merged cell: it is
 *    itself made of at least two cells, or it would have been merged above.
 * 3. **The year total is kept only if it reaches the threshold**; under it,
 *    nothing of that measure is kept for the year. (The caller,
 *    {@see ErasedMemberStatisticsRepository::settle()}, keeps such a year's bare
 *    total aside, unread, until later erasures bring it to the threshold;
 *    it then comes back as the year's remainder, with no detail at all.)
 *
 * Rows sharing their dimensions are summed first, so pending cells written
 * by the erasures of a pass and the settled cells of earlier passes are
 * settled together.
 */
final class AggregateSettler
{
    public const THRESHOLD = 5;

    /**
     * @param int $depth the number of dimensions of the measure
     * @param list<array{dims: list<?string>, people: int}> $rows
     * @return list<array{dims: list<?string>, people: int}> every dims list
     *         padded to $depth, in a stable order
     */
    public static function settle(array $rows, int $depth): array
    {
        if ($depth < 1) {
            throw new \InvalidArgumentException('A measure has at least one dimension.');
        }
        $root = self::node();
        foreach ($rows as $row) {
            if ($row['people'] < 0) {
                throw new \InvalidArgumentException('A cell never counts a negative number of people.');
            }
            $node = &$root;
            for ($level = 0; $level < $depth; $level++) {
                $value = $row['dims'][$level] ?? null;
                if ($value === null) {
                    break;
                }
                $node['children'][$value] ??= self::node();
                $node = &$node['children'][$value];
            }
            $node['own'] += $row['people'];
            unset($node);
        }

        $total = self::settleNode($root);
        if ($total < self::THRESHOLD) {
            return [];
        }

        $out = [];
        self::flatten($root, [], $depth, $out);

        return $out;
    }

    /** @return array{own: int, children: array<string, mixed>} */
    private static function node(): array
    {
        return ['own' => 0, 'children' => []];
    }

    /**
     * Settles the subtree in place; returns its total.
     *
     * @param array{own: int, children: array<string, mixed>} $node
     */
    private static function settleNode(array &$node): int
    {
        if ($node['children'] === []) {
            return $node['own'];
        }

        /** @var array<string, int> $totals */
        $totals = [];
        foreach (array_keys($node['children']) as $value) {
            /** @var array{own: int, children: array<string, mixed>} $child */
            $child = &$node['children'][$value];
            $totals[(string) $value] = self::settleNode($child);
            unset($child);
        }

        $merged = [];
        foreach ($totals as $value => $total) {
            if ($total < self::THRESHOLD) {
                $merged[] = $value;
            }
        }
        $alreadyMerged = $node['own'] > 0 ? 1 : 0;
        $kept = array_diff_key($totals, array_flip($merged));
        if (count($merged) + $alreadyMerged === 1 && $merged !== [] && $kept !== []) {
            asort($kept);
            $merged[] = (string) array_key_first($kept);
        }

        foreach ($merged as $value) {
            $node['own'] += $totals[$value];
            unset($node['children'][$value]);
        }

        $total = $node['own'];
        foreach (array_keys($node['children']) as $value) {
            $total += $totals[(string) $value];
        }

        return $total;
    }

    /**
     * @param array{own: int, children: array<string, mixed>} $node
     * @param list<string> $prefix
     * @param list<array{dims: list<?string>, people: int}> $out
     */
    private static function flatten(array $node, array $prefix, int $depth, array &$out): void
    {
        if ($node['own'] > 0) {
            $out[] = ['dims' => array_pad($prefix, $depth, null), 'people' => $node['own']];
        }
        $values = array_map('strval', array_keys($node['children']));
        sort($values, SORT_STRING);
        foreach ($values as $value) {
            /** @var array{own: int, children: array<string, mixed>} $child */
            $child = $node['children'][$value];
            self::flatten($child, [...$prefix, $value], $depth, $out);
        }
    }
}
