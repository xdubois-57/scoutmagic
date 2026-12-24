<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

class HtmlSanitizer
{
    /** @var array<string, array<string>> */
    private const ALLOWED = [
        'p' => [],
        'br' => [],
        'strong' => [],
        'b' => [],
        'em' => [],
        'i' => [],
        'u' => [],
        'a' => ['href', 'title', 'target', 'rel'],
        'ul' => [],
        'ol' => [],
        'li' => [],
        'h2' => [],
        'h3' => [],
        'h4' => [],
        'blockquote' => [],
        // The editor's "Insérer une image" button produced <img> that the
        // sanitizer silently stripped (no 'img' key). Allowed with a tight
        // attribute set; src is scheme-validated below so only http/https/
        // relative URLs survive (never javascript:/data:).
        'img' => ['src', 'alt', 'width', 'height'],
        // Tables (issue #1756): the RGPD policy the AI writes is asked for
        // its purposes and retention as tables, and the living notice
        // prints them as tables too. Without these keys every cell was
        // unwrapped into its text, and « Finalité », « Données » and
        // « Base légale » came out run together on one line. Structure
        // only — no `style`, no `class`, no `border`, no `background`
        // (a remote image in disguise): the page's stylesheet draws them.
        // The two spans and `scope` are checked by value below.
        'table' => [],
        'caption' => [],
        'thead' => [],
        'tbody' => [],
        'tfoot' => [],
        'tr' => [],
        'th' => ['scope', 'colspan', 'rowspan'],
        'td' => ['colspan', 'rowspan'],
    ];

    /** The values `scope` may take on a header cell. */
    private const HEADER_SCOPES = ['row', 'col', 'rowgroup', 'colgroup'];

    /**
     * The widest span a cell may claim. A real table spans a few columns; a
     * huge value is only a way to make a browser lay out thousands of empty
     * columns.
     */
    private const MAX_CELL_SPAN = 50;

    /** Tags whose content is removed entirely */
    private const STRIP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'textarea', 'select'];

    /**
     * URL schemes an href/src may carry. An allowlist, never a blocklist: a
     * blocklist of "dangerous" schemes (javascript:, data:, …) always misses
     * one — vbscript: survived the old check — so only the schemes a link or
     * image actually needs are accepted. A value with no scheme at all (a
     * relative URL, fragment or query) is always safe.
     */
    private const URL_SCHEME_ALLOWLIST = ['http', 'https', 'mailto', 'tel'];

    /**
     * The deepest nesting kept (issue #2065). An element below it is
     * unwrapped into its parent: its text stays, its tag goes. Far above
     * anything a list in a table in a quoted reply reaches, and what every
     * later reader of the result may safely recurse over.
     */
    private const MAX_DEPTH = 100;

    /**
     * The most tags, opening and closing, handed to the parser (issue
     * #2065). Its cost grows with the square of the nesting: above this,
     * the input is not parsed at all and comes out as escaped text.
     */
    private const MAX_PARSED_TAGS = 30_000;

    /**
     * The formatting elements the HTML5 parser opens again in every block
     * they were left open across. A few kilobytes of them become hundreds
     * of thousands of elements and exhaust the memory (issue #2065).
     */
    private const REOPENED_TAGS = 'a|b|big|code|em|font|i|nobr|s|small|strike|strong|tt|u';

    /**
     * Above either of these, the formatting tags are renamed before parsing,
     * so the parser reopens none; the walk gives them their names back, and
     * well-formed input comes out the same. The first bounds the elements
     * reopened (formatting tags × tags), the second their attributes (bytes
     * × tags): one link with a long address is copied into every block.
     */
    private const MAX_REOPENED_ELEMENTS = 100_000;
    private const MAX_REOPENED_BYTES = 200_000_000;

    /**
     * Starts the name a formatting tag wears through the parser. A random
     * part follows, drawn for each call: the author of the input cannot
     * write a tag or a text the sanitizer would take for its own.
     */
    private const RENAMED_PREFIX = 'sm-fmt-';

    /** Set only for the duration of sanitizeWithoutImages(). */
    private bool $dropImages = false;

    /**
     * The same pass with no image at all in the result.
     *
     * For HTML written by a stranger — an incoming email — where an image is
     * a read receipt rather than content (issue #1122, audit SEC-027). The
     * images are removed from the parsed tree, so no spelling of the tag can
     * survive: a regular expression run on the text beforehand could be
     * "repaired" by a nested tag (`<im<img x>g src=…>`) into the very tag it
     * was meant to remove. No attribute this class keeps can carry a remote
     * image otherwise: `style` and `background` are never allowed.
     */
    public function sanitizeWithoutImages(string $html): string
    {
        $this->dropImages = true;
        try {
            return $this->sanitize($html);
        } finally {
            $this->dropImages = false;
        }
    }

    /**
     * Whether this input holds too many tags to be parsed, and so comes out
     * of sanitize() as plain escaped text. A caller that owes its reader an
     * explanation asks here.
     */
    public function exceedsParsingBounds(string $html): bool
    {
        return (int) preg_match_all('~</?[a-z]~i', $html) > self::MAX_PARSED_TAGS;
    }

    /**
     * Sanitize HTML string. Removes all tags and attributes not in ALLOWED.
     */
    public function sanitize(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }
        if ($this->exceedsParsingBounds($html)) {
            return self::asEscapedText($html);
        }
        $prefix = self::RENAMED_PREFIX . bin2hex(random_bytes(8)) . '-';
        $html = self::withoutReopening($html, $prefix);

        // PHP's bundled HTML5 parser keeps recovery independent of system libxml.
        $doc = \Dom\HTMLDocument::createFromString(
            '<!doctype html><html><head></head><body>' . $html . '</body></html>',
            LIBXML_NOERROR,
            'UTF-8'
        );
        $body = $doc->body;
        if ($body === null) {
            return '';
        }

        $this->walkNode($body, $doc, $prefix);

        // Serialize children of the wrapper
        $output = '';
        foreach ($body->childNodes as $child) {
            $output .= $doc->saveHTML($child);
        }

        // `<` and `>` never stand in a value of the output (issue #2041): a
        // pattern run on it afterwards cannot take an attribute for a tag.
        // A tag renamed for the parser and quoted in a value or a text gets
        // its name back too.
        $output = str_replace(
            ['&lt;' . $prefix, '&lt;/' . $prefix],
            ['&lt;', '&lt;/'],
            HtmlAttributeBrackets::escape($output)
        );

        return trim(str_replace('&nbsp;', "\u{00A0}", $output));
    }

    /**
     * The same HTML with absolute addresses only — `http://`, `https://`,
     * `mailto:`, `tel:`. Any other link loses its address and keeps its
     * text; any other image goes. For a document already sanitized, on its
     * way to a PDF, in which values were substituted since, possibly inside
     * an `href` or a `src`. A relative address means nothing in a PDF, and
     * dompdf writes it as `file://` with the server's own path.
     * Returned byte for byte when no address is at fault.
     */
    public function withAbsoluteAddressesOnly(string $html): string
    {
        if (preg_match('/href|src/i', $html) !== 1) {
            return $html;
        }

        $doc = \Dom\HTMLDocument::createFromString(
            '<!doctype html><html><head></head><body>' . $html . '</body></html>',
            LIBXML_NOERROR,
            'UTF-8'
        );
        $changed = false;
        foreach ($doc->querySelectorAll('[href]') as $link) {
            if (!$this->isAbsoluteAddress((string) $link->getAttribute('href'))) {
                $link->removeAttribute('href');
                $changed = true;
            }
        }
        foreach ($doc->querySelectorAll('[src]') as $image) {
            if (!$this->isAbsoluteAddress((string) $image->getAttribute('src'))) {
                $image->parentNode?->removeChild($image);
                $changed = true;
            }
        }
        if (!$changed || $doc->body === null) {
            return $html;
        }

        $output = '';
        foreach ($doc->body->childNodes as $child) {
            $output .= $doc->saveHTML($child);
        }

        return HtmlAttributeBrackets::escape($output);
    }

    private function isAbsoluteAddress(string $value): bool
    {
        return $this->isSafeUrlValue($value)
            && preg_match('~^(?:https?://|mailto:|tel:)~i', $value) === 1;
    }

    /** The formatting tags renamed, when there are enough to matter. */
    private static function withoutReopening(string $html, string $prefix): string
    {
        // What ends a tag name for the parser, and nothing else: `\s` would
        // also take a vertical tab, which stays part of the name.
        $pattern = '~<(/?)(' . self::REOPENED_TAGS . ')(?=[\\t\\n\\f\\r />])~i';
        $formatting = (int) preg_match_all($pattern, $html);
        $tags = substr_count($html, '<');
        if (
            $formatting * $tags <= self::MAX_REOPENED_ELEMENTS
            && strlen($html) * $tags <= self::MAX_REOPENED_BYTES
        ) {
            return $html;
        }

        return (string) preg_replace($pattern, '<$1' . $prefix . '$2', $html);
    }

    /**
     * What is left of an input too large to parse: its text, escaped, on one
     * run. Nothing in it can become markup again.
     */
    private static function asEscapedText(string $html): string
    {
        // Comments, and scripts and styles with their content, in one pass
        // that reads whichever comes first: a `<script>` written in a comment
        // or in an attribute's value opens nothing. Other tags are stepped
        // over, quoted values included. Possessive: no backtracking.
        $html = preg_replace(
            '~<!---?>|<!--(?:[^-]++|-(?!->))*+(?:-->)?'
                . '|<(script|style)\b(?:[^<]++|<(?!/\1))*+'
                . '|</?[a-z](?:[^>"\'=]++|=\s*+(?:"[^"]*+"|\'[^\']*+\')?+|["\'])*+>?(*SKIP)(*FAIL)~i',
            ' ',
            $html
        ) ?? $html;
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s++/', ' ', $text));

        return $text === ''
            ? ''
            : '<p>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '</p>';
    }

    /**
     * Judge every node below $root, over an explicit stack and never by
     * recursion: nesting written by a stranger overflows the call stack,
     * which kills the process without an exception (issue #2065).
     */
    private function walkNode(\Dom\Node $root, \Dom\HTMLDocument $doc, string $prefix): void
    {
        /** @var list<array{\Dom\Node, int}> $pending */
        $pending = [];
        foreach ($root->childNodes as $child) {
            $pending[] = [$child, 1];
        }

        while ($pending !== []) {
            [$node, $depth] = array_pop($pending);
            $parent = $node->parentNode;
            if ($parent === null) {
                continue;
            }
            if (!($node instanceof \Dom\Element)) {
                // Keep only text nodes. Everything else here — comments,
                // processing instructions (otherwise re-serialized
                // verbatim) — has no place in sanitized rich text.
                if (!($node instanceof \Dom\Text)) {
                    $parent->removeChild($node);
                }
                continue;
            }

            $tagName = strtolower($node->tagName);
            if (str_starts_with($tagName, $prefix)) {
                $tagName = substr($tagName, strlen($prefix));
                $node = $this->renamed($node, $tagName, $doc);
            }

            // Strip with content entirely
            if (in_array($tagName, self::STRIP_WITH_CONTENT, true)) {
                $parent->removeChild($node);
                continue;
            }

            if (!array_key_exists($tagName, self::ALLOWED) || $depth > self::MAX_DEPTH) {
                // Replace the tag with its children (keep text content).
                // Moved, never cloned: a copy of each subtree at each level
                // costs the square of the nesting.
                foreach (self::childrenOf($node) as $child) {
                    $parent->insertBefore($child, $node);
                    $pending[] = [$child, $depth];
                }
                $parent->removeChild($node);
                continue;
            }

            $this->sanitizeAttributes($node, $tagName);
            foreach ($node->childNodes as $child) {
                $pending[] = [$child, $depth + 1];
            }
        }
    }

    /** The element under its own name again, with its content and the attributes kept for it. */
    private function renamed(\Dom\Element $element, string $tagName, \Dom\HTMLDocument $doc): \Dom\Element
    {
        $named = $doc->createElement($tagName);
        // Only those: the parser accepts attribute names setAttribute refuses.
        foreach (self::ALLOWED[$tagName] ?? [] as $name) {
            $value = $element->getAttribute($name);
            if ($value !== null) {
                $named->setAttribute($name, $value);
            }
        }
        foreach (self::childrenOf($element) as $child) {
            $named->appendChild($child);
        }
        $element->parentNode?->replaceChild($named, $element);

        return $named;
    }

    /** @return list<\Dom\Node> */
    private static function childrenOf(\Dom\Node $node): array
    {
        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }

        return $children;
    }

    private function sanitizeAttributes(\Dom\Element $element, string $tagName): void
    {
        $allowedAttrs = self::ALLOWED[$tagName] ?? [];

        // Collect attributes to remove
        $toRemove = [];
        foreach ($element->attributes as $attr) {
            /** @var \Dom\Attr $attr */
            $attrName = strtolower($attr->name);

            // Remove event handlers
            if (str_starts_with($attrName, 'on')) {
                $toRemove[] = $attr->name;
                continue;
            }

            if (!in_array($attrName, $allowedAttrs, true)) {
                $toRemove[] = $attr->name;
                continue;
            }

            // Scheme-check any URL-bearing attribute (a link's href, an
            // image's src) against the allowlist.
            if (($attrName === 'href' || $attrName === 'src') && !$this->isSafeUrlValue($attr->value)) {
                $toRemove[] = $attr->name;
                continue;
            }

            if (!$this->isSafeTableValue($attrName, $attr->value)) {
                $toRemove[] = $attr->name;
            }
        }

        foreach ($toRemove as $name) {
            $element->removeAttribute($name);
        }

        // An enumerated attribute matches its keywords case-insensitively:
        // « Col » is a valid scope, kept in the one spelling the editor
        // recognises, so it survives reopening too.
        $scope = $element->getAttribute('scope');
        if ($scope !== null) {
            $element->setAttribute('scope', strtolower(trim($scope)));
        }

        // An <img> that lost its src to the scheme check is an empty, broken
        // element — drop it rather than leave a bare <img> behind. In the
        // no-image mode every <img> goes, whatever its src.
        if ($tagName === 'img' && ($this->dropImages || !$element->hasAttribute('src'))) {
            $element->parentNode?->removeChild($element);
            return;
        }

        if ($tagName === 'a') {
            $this->isolateLink($element);
        }
    }

    /**
     * The only target a link may name is `_blank`, and `rel` is written
     * here, never kept from the author (issue #1937): a link with a named
     * target hands the page it opens the tab it came from, which that page
     * can then send to a false sign-in screen. A link that opens in the same
     * tab gives no such access and carries neither.
     */
    private function isolateLink(\Dom\Element $element): void
    {
        if (strtolower(trim((string) $element->getAttribute('target'))) !== '_blank') {
            $element->removeAttribute('target');
            $element->removeAttribute('rel');

            return;
        }

        $element->setAttribute('target', '_blank');
        $element->setAttribute('rel', 'noopener noreferrer');
    }

    /**
     * Whether a table cell's `colspan`, `rowspan` or `scope` holds a value
     * a table actually uses: a small positive number, or one of the four
     * scopes. True for any other attribute, which this does not judge.
     */
    private function isSafeTableValue(string $attrName, string $value): bool
    {
        return match ($attrName) {
            'colspan', 'rowspan' => preg_match('/^[1-9]\d?\z/', $value) === 1
                && (int) $value <= self::MAX_CELL_SPAN,
            'scope' => in_array(strtolower(trim($value)), self::HEADER_SCOPES, true),
            default => true,
        };
    }

    /**
     * Whether a URL-bearing attribute value is safe: no scheme (relative), or
     * a scheme in the allowlist. Tab/CR/LF are stripped first (browsers ignore
     * them inside a scheme, so "java\tscript:" would otherwise slip past).
     *
     * Any other control character refuses the value outright. A browser's URL
     * parser strips leading C0 controls before it reads a scheme, and the
     * serialiser below drops them from the output altogether — so a control
     * character in front of, or inside, a disallowed scheme hid it from the
     * check while the attribute that reached the page no longer had it. No
     * legitimate link contains one.
     */
    private function isSafeUrlValue(string $value): bool
    {
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            return false;
        }

        $normalized = strtolower(trim((string) preg_replace('/[\t\r\n]+/', '', $value)));
        if (preg_match('/^([a-z][a-z0-9+.-]*):/', $normalized, $m) !== 1) {
            return true;
        }

        return in_array($m[1], self::URL_SCHEME_ALLOWLIST, true);
    }
}
