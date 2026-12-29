<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\View;

/**
 * Renders the narrow Markdown subset actually produced by the two sources
 * shown on Configuration > Maintenance: GitHub's own `--generate-notes`
 * output and the "Résumé/Nouveautés/Corrections de bugs/Compatibilité
 * ascendante/…/Vérifications effectuées" structure `scripts/release.sh`
 * always appends (AGENTS.md "Releases") — headings, bold, inline code,
 * bullet lists, horizontal rules, paragraphs, and `[text](url)` links —
 * plus, for the development channel, a plain commit message (which this
 * renders as ordinary paragraphs, since it carries no Markdown at all).
 * Not a general-purpose CommonMark implementation (ARCHITECTURE.md §1:
 * "only a small, explicitly justified set of external dependencies is
 * allowed" — a full parser isn't worth a new Composer dependency for
 * this one, well-defined need).
 *
 * Every line is HTML-escaped before any Markdown markup is reintroduced,
 * so the output is safe to print unescaped regardless of what the source
 * (a GitHub release body, ultimately admin/maintainer-authored, or a
 * commit message from anyone with push access) contains — and no inline
 * rule ever runs over the HTML another rule wrote (see inline()), so the
 * guarantee holds by construction rather than by the CSP.
 *
 * 'tables' (bool, default false): renders a GitHub-style pipe table (a
 * header row, then a delimiter row such as `|---|:--:|---:|` with as many
 * cells) as a <table> inside a horizontal-scrolling wrapper (issue #2158).
 * Cells take the inline rules, `\|` is a literal pipe, a short row is
 * padded and an extra cell is dropped, as GitHub does. Unlike GitHub, the
 * table ends at the first line without a pipe, so the sentence following
 * a table is never swallowed into it. Release notes turn it on
 * (RELEASE_NOTES_OPTIONS); off by default for the other callers.
 *
 * 'links' (bool, default true): off, `[text](url)` renders as « text (url) »
 * with nothing to click — for text a model wrote from strangers' words.
 *
 * The optional $options parameter first served the contextual help pages
 * (ARCHITECTURE.md §8.64), whose topics are longer documents than release
 * notes. Its defaults reproduce the historical behaviour EXACTLY, pinned by
 * tests/Core/View/MarkdownRendererOptionsTest.php; the release and commit
 * notes themselves opt into RELEASE_NOTES_OPTIONS (the 'tables' entry):
 *
 * - 'heading_base_level' (int, default 6): the <hN> a single-# heading
 *   maps to; each extra # goes one level deeper, capped at <h6>. The
 *   default 6 is the historical "all headings are <h6>" flattening; help
 *   pages pass 1 (their <h1> is the topic title, outside the Markdown, so a
 *   topic's own `##` sections render as the <h2> they read as).
 * - 'allow_asset_images' (bool, default false): renders ![alt](src) as an
 *   <img>, but ONLY for a src under /assets/ — never an external URL
 *   (the CSP would block it, and a remote image is a privacy leak) and
 *   never any other local path (nothing here may bypass /files/{id}'s
 *   FileAccessGuard). Off by default: release notes have no business
 *   embedding images.
 * - 'blockquotes' (bool, default false): renders consecutive `> ` lines
 *   as one <blockquote> — the help charter's single warning callout per
 *   topic (design.md §7.11). Off by default because a release note
 *   containing a literal `>` line has always rendered it as plain text,
 *   and the no-options output must stay byte-identical.
 * - 'ordered_lists' (bool, default false): renders consecutive `1. ` /
 *   `2. ` lines as an <ol> — help topics use numbered steps for
 *   procedures. Off by default for the same reason as blockquotes: a
 *   release note starting a line with "1. " has always rendered it as an
 *   ordinary paragraph.
 * - 'wrapped_list_items' (bool, default false): an INDENTED line
 *   following a list item continues that item, the way a paragraph's
 *   lines already join — help topics are hard-wrapped at ~72 columns, so
 *   without this every wrapped bullet or step fractures into
 *   list-paragraph-list. Off by default: a release note's indented line
 *   has always closed the list and started a paragraph, and the
 *   no-options output must stay byte-identical.
 */
final class MarkdownRenderer
{
    /**
     * The profile of every place showing release or commit notes on
     * Configuration > Maintenance, so they cannot render differently.
     */
    public const RELEASE_NOTES_OPTIONS = ['tables' => true];

    /**
     * The most table cells one document may render. A short row is padded to
     * the header's width, so a few kilobytes of a very wide header over many
     * short rows would otherwise expand into megabytes of markup. A table that
     * would pass the budget stays the text it was written as.
     */
    private const MAX_TABLE_CELLS = 5000;

    /**
     * @param array{
     *     heading_base_level?: int,
     *     allow_asset_images?: bool,
     *     blockquotes?: bool,
     *     ordered_lists?: bool,
     *     wrapped_list_items?: bool,
     *     tables?: bool,
     *     links?: bool
     * } $options
     */
    public static function toHtml(string $markdown, array $options = []): string
    {
        $headingBaseLevel = $options['heading_base_level'] ?? 6;
        $allowAssetImages = $options['allow_asset_images'] ?? false;
        $renderBlockquotes = $options['blockquotes'] ?? false;
        $renderOrderedLists = $options['ordered_lists'] ?? false;
        $joinWrappedListItems = $options['wrapped_list_items'] ?? false;
        $links = $options['links'] ?? true;
        $renderTables = $options['tables'] ?? false;
        $lines = preg_split('/\r\n|\r|\n/', trim($markdown)) ?: [];
        $html = '';
        $listOpen = false;
        /** @var string[] $paragraph */
        $paragraph = [];
        /** @var string[] $quote */
        $quote = [];

        $flushParagraph = static function () use (&$paragraph, &$html, $allowAssetImages, $links): void {
            if ($paragraph === []) {
                return;
            }
            $html .= '<p>' . self::inline(implode(' ', $paragraph), $allowAssetImages, $links) . '</p>';
            $paragraph = [];
        };
        $flushQuote = static function () use (&$quote, &$html, $allowAssetImages, $links): void {
            if ($quote === []) {
                return;
            }
            $html .= '<blockquote>' . self::inline(implode(' ', $quote), $allowAssetImages, $links) . '</blockquote>';
            $quote = [];
        };
        // The <li> under construction, for whichever list is open. Items
        // are buffered rather than emitted line-by-line so a wrapped item
        // ('wrapped_list_items') joins its lines BEFORE inline() runs —
        // bold spanning the wrap works exactly as it does in a paragraph.
        // With the option off the buffer holds one line and flushes at the
        // next structural event, producing byte-identical output to the
        // historical emit-immediately code.
        /** @var ?string[] $item */
        $item = null;
        $flushItem = static function () use (&$item, &$html, $allowAssetImages, $links): void {
            if ($item !== null) {
                $html .= '<li>' . self::inline(implode(' ', $item), $allowAssetImages, $links) . '</li>';
                $item = null;
            }
        };
        // Takes and returns the flag rather than capturing it by
        // reference: a by-ref bool captured before it is ever set to true
        // reads as permanently false to static analysis, which flagged the
        // `if` below as dead code. Passing it through keeps the same
        // behaviour and stays honest about the state being threaded.
        $closeList = static function (bool $listOpen) use (&$html): bool {
            if ($listOpen) {
                $html .= '</ul>';
            }

            return false;
        };
        // Same threaded-flag shape as $closeList above, for the same
        // static-analysis honesty reason.
        $closeOrderedList = static function (bool $orderedOpen) use (&$html): bool {
            if ($orderedOpen) {
                $html .= '</ol>';
            }

            return false;
        };
        $orderedOpen = false;

        // Lines before this index were already rendered as part of a table.
        $resumeAt = 0;
        // Table detection is off before this index: the lines of a refused
        // table are not scanned again, each as the header of a smaller one.
        $tablesFrom = 0;
        $cellsLeft = self::MAX_TABLE_CELLS;

        foreach ($lines as $index => $line) {
            if ($index < $resumeAt) {
                continue;
            }
            $trimmed = trim($line);

            // A blank line ends a paragraph or a quote but NOT a list —
            // historical behaviour ("- a\n\n- b" is one <ul>), kept
            // identical for <ol>.
            if ($trimmed === '') {
                $flushParagraph();
                $flushQuote();
                continue;
            }

            if ($renderBlockquotes && preg_match('/^>\s*(.*)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $flushItem();
                $listOpen = $closeList($listOpen);
                $orderedOpen = $closeOrderedList($orderedOpen);
                if ($m[1] !== '') {
                    $quote[] = $m[1];
                }
                continue;
            }

            if (preg_match('/^-{3,}$/', $trimmed) === 1) {
                $flushParagraph();
                $flushQuote();
                $flushItem();
                $listOpen = $closeList($listOpen);
                $orderedOpen = $closeOrderedList($orderedOpen);
                $html .= '<hr>';
                continue;
            }

            if ($renderOrderedLists && preg_match('/^\d+\.\s+(.+)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $flushQuote();
                $flushItem();
                $listOpen = $closeList($listOpen);
                if (!$orderedOpen) {
                    $html .= '<ol class="ps-3 mb-2">';
                    $orderedOpen = true;
                }
                $item = [$m[1]];
                continue;
            }

            if (preg_match('/^(#{1,6})\s+(.+)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $flushQuote();
                $flushItem();
                $listOpen = $closeList($listOpen);
                $orderedOpen = $closeOrderedList($orderedOpen);
                // With the default base level 6 every depth flattens to
                // <h6> — the historical behaviour, byte for byte. A lower
                // base (help pages use 1) maps # to <h{base}> and each
                // extra # one level deeper, never past <h6>.
                $level = min(6, $headingBaseLevel + strlen($m[1]) - 1);
                $html .= '<h' . $level . ' class="fw-semibold mt-2 mb-1">' . self::inline(
                    $m[2],
                    $allowAssetImages,
                    $links
                ) . '</h' . $level . '>';
                continue;
            }

            if (preg_match('/^[-*]\s+(.+)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $flushQuote();
                $flushItem();
                $orderedOpen = $closeOrderedList($orderedOpen);
                if (!$listOpen) {
                    $html .= '<ul class="ps-3 mb-2">';
                    $listOpen = true;
                }
                $item = [$m[1]];
                continue;
            }

            // A hard-wrapped list item's continuation: the source line is
            // indented and an item is under construction — join it, the
            // way a paragraph's lines already join.
            if ($joinWrappedListItems && $item !== null && ltrim($line) !== $line) {
                $item[] = $trimmed;
                continue;
            }

            $flushItem();
            $listOpen = $closeList($listOpen);
            $orderedOpen = $closeOrderedList($orderedOpen);
            $flushQuote();

            $table = $renderTables && $index >= $tablesFrom
                ? self::tableAt($lines, $index, $cellsLeft, $allowAssetImages, $links)
                : null;
            if ($table !== null && $table['html'] === null) {
                $tablesFrom = $table['next'];
            } elseif ($table !== null) {
                $flushParagraph();
                $html .= $table['html'];
                $resumeAt = $table['next'];
                $cellsLeft -= $table['cells'];
                continue;
            }

            $paragraph[] = $trimmed;
        }

        $flushParagraph();
        $flushQuote();
        $flushItem();
        $listOpen = $closeList($listOpen);
        $orderedOpen = $closeOrderedList($orderedOpen);

        return $html;
    }

    /**
     * The pipe table starting at $lines[$start], or null when those lines
     * are not one.
     *
     * @param list<string> $lines
     * @return array{html: ?string, next: int, cells: int}|null
     */
    private static function tableAt(
        array $lines,
        int $start,
        int $cellsLeft,
        bool $allowAssetImages,
        bool $links
    ): ?array {
        $header = trim($lines[$start]);
        $delimiter = trim($lines[$start + 1] ?? '');
        if (!str_contains($header, '|') || !str_contains($delimiter, '|')) {
            return null;
        }

        $headings = self::tableCells($header);
        $rules = self::tableCells($delimiter);
        if (count($headings) !== count($rules) || preg_grep('/^:?-+:?$/', $rules, PREG_GREP_INVERT) !== []) {
            return null;
        }

        $alignment = static fn (string $rule): string => match (true) {
            str_starts_with($rule, ':') && str_ends_with($rule, ':') => ' class="text-center"',
            str_ends_with($rule, ':') => ' class="text-end"',
            default => '',
        };
        $classes = array_map($alignment, $rules);

        $row = static function (array $cells, string $open, string $close) use (
            $classes,
            $allowAssetImages,
            $links
        ): string {
            $html = '';
            foreach ($classes as $column => $class) {
                $html .= '<' . $open . $class . '>'
                    . self::inline($cells[$column] ?? '', $allowAssetImages, $links)
                    . '</' . $close . '>';
            }

            return '<tr>' . $html . '</tr>';
        };

        $next = $start + 2;
        while (isset($lines[$next]) && str_contains($lines[$next], '|')) {
            $next++;
        }
        // One row per line, the delimiter's line excepted.
        $cells = count($headings) * ($next - $start - 1);
        if ($cells > $cellsLeft) {
            return ['html' => null, 'next' => $next, 'cells' => 0];
        }

        $body = '';
        for ($line = $start + 2; $line < $next; $line++) {
            $body .= $row(self::tableCells(trim($lines[$line])), 'td', 'td');
        }

        return [
            'html' => '<div class="table-responsive markdown-table"><table class="table table-sm mb-2">'
                . '<thead>' . $row($headings, 'th scope="col"', 'th') . '</thead>'
                . ($body === '' ? '' : '<tbody>' . $body . '</tbody>')
                . '</table></div>',
            'next' => $next,
            'cells' => $cells,
        ];
    }

    /**
     * A table row cut on its unescaped pipes; the outer ones are optional.
     *
     * @return list<string>
     */
    private static function tableCells(string $row): array
    {
        $row = (string) preg_replace('/^\||(?<!\\\\)\|$/', '', $row);
        $cells = preg_split('/(?<!\\\\)\|/', $row) ?: [];

        return array_map(static fn (string $cell): string => trim(str_replace('\\|', '|', $cell)), $cells);
    }

    /**
     * Bold/italic/inline-code/links/images within a single block of text
     * already split from structural Markdown (headings, list markers,
     * horizontal rules).
     *
     * The text is HTML-escaped first, so nothing the source contains can
     * reach the output as markup. The rules below then run one after the
     * other — image, link, bold, italic, code — and every tag a rule
     * produces is set aside and replaced in the text by a neutral marker
     * (NUL, a number, NUL) that no later rule's pattern can match into. The
     * real HTML is put back only once every rule has run. So no rule ever
     * applies to HTML a previous rule generated: an image's alt text that
     * spells a link stays text inside the alt attribute, and a `*` or a
     * backtick inside a URL never becomes a <strong> or a <code> inside an
     * href (issue #1540 — a link written in an image's alt text used to
     * close the alt attribute and add attributes of its own to the <img>).
     * NUL is removed from the source beforehand, so the source cannot spell
     * a marker; and a URL may not contain one, so an earlier rule's markup
     * can never land inside an attribute a later rule writes.
     *
     * What a rule may still match is the TEXT between markers, which is
     * what keeps the historical behaviour: an image inside a link's text,
     * bold inside a link's text or around a whole link, all render as they
     * always did.
     */
    private static function inline(string $text, bool $allowAssetImages = false, bool $links = true): string
    {
        $escaped = htmlspecialchars(str_replace("\0", '', $text), ENT_QUOTES, 'UTF-8');

        /** @var list<string> $markup */
        $markup = [];
        $hold = static function (string $html) use (&$markup): string {
            $markup[] = $html;

            return "\0" . (count($markup) - 1) . "\0";
        };

        // ![alt](/assets/…) — opt-in (help topics only), and only for a
        // path under /assets/: never an external URL (CSP + privacy —
        // design.md §7.11) and never any other local path, so nothing
        // rendered here can bypass /files/{id}'s FileAccessGuard. The alt
        // text is plain escaped text: the whole tag is held as one marker,
        // so no later rule can reach into its attributes.
        if ($allowAssetImages) {
            $escaped = (string) preg_replace_callback(
                '/!\[([^\]]*)\]\((\/assets\/[^\s)]+)\)/',
                static fn (array $m): string => $hold('<img src="'
                    . $m[2]
                    . '" alt="'
                    . $m[1]
                    . '" class="img-fluid rounded my-2">'),
                $escaped
            );
        }

        // [text](https://…) — http(s) only, so a stray "javascript:" or
        // similar in a commit message can never become a clickable link.
        // The URL may not contain a marker (\x00), so an image held above
        // can never end up inside the href; the link text may, which is
        // how an image inside a link keeps rendering.
        $escaped = (string) preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s)\x00]+)\)/i',
            // Without links (text a model wrote from strangers' words,
            // #1935) the label and the address stay apart, as plain text.
            static fn (array $m): string => $links
                ? $hold('<a href="' . $m[2] . '" target="_blank" rel="noopener">') . $m[1] . $hold('</a>')
                : $m[1] . ' (' . $hold($m[2]) . ')',
            $escaped
        );

        $escaped = (string) preg_replace_callback(
            '/\*\*(.+?)\*\*/',
            static fn (array $m): string => $hold('<strong>') . $m[1] . $hold('</strong>'),
            $escaped
        );
        $escaped = (string) preg_replace_callback(
            '/(?<!\*)\*([^*\s][^*]*?)\*(?!\*)/',
            static fn (array $m): string => $hold('<em>') . $m[1] . $hold('</em>'),
            $escaped
        );
        $escaped = (string) preg_replace_callback(
            '/`([^`]+)`/',
            static fn (array $m): string => $hold('<code>') . $m[1] . $hold('</code>'),
            $escaped
        );

        // One pass, left to right: what is put back is never scanned again.
        return (string) preg_replace_callback(
            '/\x00(\d+)\x00/',
            static fn (array $m): string => $markup[(int) $m[1]] ?? '',
            $escaped
        );
    }
}
