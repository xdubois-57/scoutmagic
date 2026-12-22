<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Document;

/**
 * What changed between two versions of a template, paragraph by paragraph,
 * as plain text (issue #1921). The formatting is not compared: what a renter
 * is told is in the words.
 */
final class TemplateDiff
{
    /** Beyond this many paragraphs a side, the two are shown whole, unmatched. */
    private const MAX_LINES = 800;

    /**
     * @return list<array{kind: 'same'|'removed'|'added', text: string}>
     */
    public static function lines(string $previousHtml, string $currentHtml): array
    {
        $old = self::paragraphs($previousHtml);
        $new = self::paragraphs($currentHtml);

        if (count($old) > self::MAX_LINES || count($new) > self::MAX_LINES) {
            return [...self::all('removed', $old), ...self::all('added', $new)];
        }

        // Longest common subsequence, filled from the end so that the walk
        // below reads both texts forwards.
        $common = array_fill(0, count($old) + 1, array_fill(0, count($new) + 1, 0));
        for ($i = count($old) - 1; $i >= 0; $i--) {
            for ($j = count($new) - 1; $j >= 0; $j--) {
                $common[$i][$j] = $old[$i] === $new[$j]
                    ? $common[$i + 1][$j + 1] + 1
                    : max($common[$i + 1][$j], $common[$i][$j + 1]);
            }
        }

        $result = [];
        $i = 0;
        $j = 0;
        while ($i < count($old) && $j < count($new)) {
            if ($old[$i] === $new[$j]) {
                $result[] = ['kind' => 'same', 'text' => $old[$i]];
                $i++;
                $j++;
            } elseif ($common[$i + 1][$j] >= $common[$i][$j + 1]) {
                $result[] = ['kind' => 'removed', 'text' => $old[$i]];
                $i++;
            } else {
                $result[] = ['kind' => 'added', 'text' => $new[$j]];
                $j++;
            }
        }

        return [
            ...$result,
            ...self::all('removed', array_slice($old, $i)),
            ...self::all('added', array_slice($new, $j)),
        ];
    }

    /**
     * @param 'removed'|'added' $kind
     * @param string[] $lines
     * @return list<array{kind: 'removed'|'added', text: string}>
     */
    private static function all(string $kind, array $lines): array
    {
        return array_values(array_map(static fn(string $text): array => ['kind' => $kind, 'text' => $text], $lines));
    }

    /** @return list<string> */
    private static function paragraphs(string $html): array
    {
        // A line break in the source is a space on the page, not a paragraph.
        $html = (string) preg_replace('/[\r\n\t]+/', ' ', $html);
        $broken = (string) preg_replace('~<\s*(?:br|/p|/div|/li|/td|/th|/tr|/h[1-6])\b[^>]*>~i', "\n", $html);
        $text = html_entity_decode(strip_tags($broken), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
