<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

use Core\Template\HtmlTextExtractor;

/**
 * The automatic description of a page (#2191, decision D5): the start of
 * its text, without its markup, cut at a word before 160 characters — the
 * length a search engine shows. No new field to fill in: what the page
 * says is what it is described by.
 */
final class Excerpt
{
    public const MAX_LENGTH = 160;

    /** Null when there is no text at all: an empty description is no description. */
    public static function of(?string $html, int $max = self::MAX_LENGTH): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }
        // A table cell, a list item or a quotation ends where the next
        // begins: HtmlTextExtractor separates paragraphs and headings, and
        // `<td>Scouts</td><td>Namur</td>` would otherwise read « ScoutsNamur ».
        $html = (string) preg_replace('~</(?:td|th|tr|li|dd|dt|blockquote|figcaption|caption)\s*>~i', '$0 ', $html);
        $text = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', HtmlTextExtractor::extract($html)));
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        // Room for the ellipsis; then back to the last whole word.
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > (int) ($max / 2)) {
            $cut = mb_substr($cut, 0, $space);
        }

        // By character, never rtrim()'s byte mask: « – » and « — » share
        // their bytes with « à », which rtrim() would cut in half.
        return (string) preg_replace('/[\s,;:.\-–—]+$/u', '', $cut) . '…';
    }
}
