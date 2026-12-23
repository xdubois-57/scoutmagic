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
     * Sanitize HTML string. Removes all tags and attributes not in ALLOWED.
     */
    public function sanitize(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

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

        $this->walkNode($body, $doc);

        // Serialize children of the wrapper
        $output = '';
        foreach ($body->childNodes as $child) {
            $output .= $doc->saveHTML($child);
        }

        // `<` and `>` never stand in a value of the output (issue #2041): a
        // pattern run on it afterwards cannot take an attribute for a tag.
        return trim(str_replace('&nbsp;', "\u{00A0}", HtmlAttributeBrackets::escape($output)));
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

    private function walkNode(\Dom\Node $node, \Dom\HTMLDocument $doc): void
    {
        // Process children in reverse (removal-safe)
        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof \Dom\Element) {
                $tagName = strtolower($child->tagName);

                // Strip with content entirely
                if (in_array($tagName, self::STRIP_WITH_CONTENT, true)) {
                    $node->removeChild($child);
                    continue;
                }

                if (!array_key_exists($tagName, self::ALLOWED)) {
                    // Replace the tag with its children (keep text content)
                    $this->replaceWithChildren($child, $node, $doc);
                    continue;
                }

                // Sanitize attributes
                $this->sanitizeAttributes($child, $tagName);

                // Recurse into allowed tags
                $this->walkNode($child, $doc);
            } elseif (!($child instanceof \Dom\Text)) {
                // Keep only text nodes. Everything else here — comments,
                // processing instructions (otherwise re-serialized verbatim),
                // CDATA sections — has no place in sanitized rich text and is
                // removed.
                $node->removeChild($child);
            }
        }
    }

    private function replaceWithChildren(\Dom\Element $element, \Dom\Node $parent, \Dom\HTMLDocument $doc): void
    {
        $insertedNodes = [];
        // Clone children first to avoid iterator invalidation
        $children = [];
        foreach ($element->childNodes as $child) {
            $children[] = $child;
        }
        foreach ($children as $child) {
            // Keep only elements (sanitized below) and text nodes, the
            // same rule walkNode() applies: a comment or processing
            // instruction directly inside an unwrapped
            // element is dropped here, or it would be hoisted into the
            // parent without ever being looked at (issue #1540, point 5).
            if (!($child instanceof \Dom\Element) && !($child instanceof \Dom\Text)) {
                continue;
            }
            $cloned = $child->cloneNode(true);
            $parent->insertBefore($cloned, $element);
            $insertedNodes[] = $cloned;
        }

        $parent->removeChild($element);

        // Walk newly inserted nodes to sanitize them
        foreach ($insertedNodes as $inserted) {
            if ($inserted instanceof \Dom\Element) {
                $tagName = strtolower($inserted->tagName);

                if (in_array($tagName, self::STRIP_WITH_CONTENT, true)) {
                    $parent->removeChild($inserted);
                    continue;
                }

                if (!array_key_exists($tagName, self::ALLOWED)) {
                    $this->replaceWithChildren($inserted, $parent, $doc);
                    continue;
                }

                $this->sanitizeAttributes($inserted, $tagName);
                $this->walkNode($inserted, $doc);
            }
        }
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
