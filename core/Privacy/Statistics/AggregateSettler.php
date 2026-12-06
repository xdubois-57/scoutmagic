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
 * 2. **No merged cell can be recomputed by subtraction, and no remainder
 *    is a small cell of its own.** A level's total and its kept cells are
 *    read together, so its remainder — the people merged into it — is a
 *    cell too. While that remainder counts fewer than {@see THRESHOLD}
 *    people beside a kept cell, the smallest kept cell of the level is
 *    merged into it. That covers exactly ONE merged cell, which
 *    subtraction would give back: three roles counting 20, 10 and 2 keep
 *    « 20 » and a merged remainder of 12. And two small cells beside a
 *    large one (1, 2 and 30) keep no detail at all, since a remainder of 3
 *    would describe three people. A remainder kept from an earlier pass
 *    therefore counts at least {@see THRESHOLD} people; one more small
 *    cell joins it without a second sacrifice.
 * 3. **The year total is kept only if it reaches the threshold**; under it,
 *    nothing of that measure is kept for the year, and the caller
 *    ({@see ErasedMemberStatisticsRepository::settle()}) discards it —
 *    decision D3: « ce total-là n'est gardé que s'il atteint 5 ».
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

        $kept = [];
        foreach ($totals as $value => $total) {
            if ($total < self::THRESHOLD) {
                $node['own'] += $total;
                unset($node['children'][$value]);
            } else {
                $kept[$value] = $total;
            }
        }
        // A remainder under the threshold beside a kept cell would be read
        // as a cell of its own — and, made of a single merged cell, as that
        // cell. The smallest kept cell joins it; one is always enough, a
        // kept cell counting at least the threshold.
        asort($kept);
        while ($node['own'] > 0 && $node['own'] < self::THRESHOLD && $kept !== []) {
            $value = array_key_first($kept);
            $node['own'] += $kept[$value];
            unset($node['children'][$value], $kept[$value]);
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
