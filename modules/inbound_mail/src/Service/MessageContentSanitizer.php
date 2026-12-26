<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Service;

use Core\Security\HtmlSanitizer;

/**
 * Turning an email body into something safe to store and render (§8.58).
 *
 * **Applied once, on the way in.** The sanitised form is what gets stored;
 * the sender's original HTML is never written anywhere. Sanitising on
 * render instead would mean every future template, export and API response
 * has to remember to do it, and one of them eventually will not.
 *
 * Two rules beyond ordinary sanitising:
 *
 * - **No remote images, ever.** `HtmlSanitizer` allows `<img>` with an
 *   http(s) `src`, which is right for content the unit wrote about itself
 *   and wrong here: a 1×1 image in a stranger's email is a read receipt,
 *   and loading it tells the sender when a manager opened their message and
 *   from which network. Remote sources are removed rather than proxied —
 *   proxying still fetches them, just from the server — and removed from
 *   the parsed tree, never by a pattern on the text (issue #1122).
 * - **`cid:` images are removed too.** They point at parts of the message
 *   the browser cannot resolve, so they would render as broken images even
 *   if they were harmless.
 * - **A body left with no text at all becomes empty**, rather than markup
 *   that draws an empty box. A photo sent from a phone is one `<img>` and
 *   nothing else; once the image is gone there is nothing to show, and the
 *   screen has to be able to say so instead of rendering a blank card the
 *   reader cannot tell from a failure.
 * - **A body with more tags, attributes or errors than `HtmlSanitizer` parses keeps
 *   its text only**, and says so (issue #2065): parsing it could stop the
 *   whole collection pass.
 */
class MessageContentSanitizer
{
    /**
     * Ceilings applied before encryption, and the marker that says one was
     * hit (A6).
     *
     * A body is a `BLOB` on a row a paginated list reads. Several megabytes
     * of quoted history per message — which a long thread reaches without
     * anybody meaning to — makes every page of the general mailbox
     * expensive on the shared MariaDB a unit is hosted on. The HTML ceiling
     * is the larger of the two because markup costs more per word than the
     * words do.
     *
     * The truncation is MARKED rather than silent: a reader who sees the
     * end of a message missing has to be able to tell that ScoutMagic cut
     * it, not that the sender stopped writing.
     */
    public const MAX_TEXT_BYTES = 256 * 1024;
    public const MAX_HTML_BYTES = 512 * 1024;

    /**
     * What is read of a body too complex to parse (issue #2102): only its
     * text is kept, up to MAX_HTML_BYTES, and extracting it holds the body
     * several times over.
     */
    private const MAX_COMPLEX_HTML_BYTES = 1024 * 1024;

    public const TEXT_TRUNCATION_MARK = "\n\n[…] Message tronqué : seul son début a été conservé.";
    public const HTML_TRUNCATION_MARK =
        '<p><em>[…] Message tronqué : seul son début a été conservé.</em></p>';
    public const SIMPLIFIED_MARK =
        '<p><em>[…] Message trop complexe : sa mise en forme a été retirée.</em></p>';

    public function __construct(private HtmlSanitizer $htmlSanitizer)
    {
    }

    public function sanitizeHtml(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $isCut = false;
        if (strlen($html) > self::MAX_COMPLEX_HTML_BYTES && $this->keepsOnlyText($html)) {
            $html = mb_strcut($html, 0, self::MAX_COMPLEX_HTML_BYTES, 'UTF-8');
            $isCut = true;
        }

        // Images are removed from the PARSED tree, never from the text
        // beforehand: a regular expression run first could be "repaired" by
        // a nested tag, `<im<img x>g src=…>`, into the very tag it removed
        // (issue #1122). A `background` or `style` attribute — the other
        // ways mail clients set an image — never survives the sanitizer.
        $sanitized = $this->htmlSanitizer->sanitizeWithoutImages($html);

        // A photo sent from a phone is `<div><img src="cid:…"></div>` and
        // nothing else. Stripping the image leaves markup that renders as
        // an empty box — which reads on screen as « le message est vide et
        // ScoutMagic ne le dit pas », indistinguishable from a body that
        // failed to arrive. Returning nothing instead lets the screen say
        // out loud that the message carried no text, which is the true
        // answer and the one a reader can act on — unless the text may be
        // in the part that was cut.
        if (self::rendersNothing($sanitized)) {
            return $isCut ? self::HTML_TRUNCATION_MARK : '';
        }
        if ($this->keepsOnlyText($html)) {
            $sanitized = self::SIMPLIFIED_MARK . $sanitized;
        }

        return $this->truncateHtml($sanitized, $isCut);
    }

    /** Whether only the text of this body is kept, it being too complex to parse. */
    public function keepsOnlyText(string $html): bool
    {
        return $this->htmlSanitizer->exceedsParsingBounds($html);
    }

    /**
     * A body stored by an earlier version, cleaned again under today's rules
     * (issue #1122) — the same tree pass and the same « nothing to read »
     * answer as a new message, but no truncation: a stored body was cut
     * already, and cutting it again would append a second mark.
     */
    public function resanitizeStoredHtml(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $sanitized = $this->htmlSanitizer->sanitizeWithoutImages($html);

        if (self::rendersNothing($sanitized)) {
            return '';
        }

        return $this->keepsOnlyText($html) ? self::SIMPLIFIED_MARK . $sanitized : $sanitized;
    }

    /**
     * Whether this HTML would draw nothing a reader could read.
     *
     * Text only: the images are already gone by the time this is asked,
     * and a `<hr>` or an empty table between two removed images is not
     * content. `&nbsp;` counts as blank — it is what a mail client leaves
     * behind in the cell an image used to fill, and treating it as text
     * would put the empty box back.
     */
    private static function rendersNothing(string $html): bool
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // U+00A0 explicitly: trim() does not remove it, and it is exactly
        // what `&nbsp;` just became.
        return preg_replace('/[\s\x{00A0}]+/u', '', $text) === '';
    }

    /**
     * Cut AFTER sanitising, never before: cutting first can leave a half
     * written tag that the sanitizer then has to guess at, and the whole
     * point of sanitising is not to hand anybody a guess.
     *
     * The cut is re-sanitised, because slicing well-formed HTML at a byte
     * offset does not produce well-formed HTML — the sanitizer closes what
     * the cut left open.
     */
    private function truncateHtml(string $html, bool $isCut): string
    {
        if (strlen($html) <= self::MAX_HTML_BYTES) {
            return $isCut ? $html . self::HTML_TRUNCATION_MARK : $html;
        }

        $cut = mb_strcut($html, 0, self::MAX_HTML_BYTES, 'UTF-8');

        return $this->htmlSanitizer->sanitizeWithoutImages($cut) . self::HTML_TRUNCATION_MARK;
    }

    /**
     * The plain-text part, kept as text.
     *
     * Control characters are stripped — a body carrying a NUL or an ANSI
     * escape sequence is either broken or trying something with whatever
     * terminal eventually prints it — but nothing else is rewritten: this
     * is what a consumer scans for a reference, and normalising it would
     * mean a reference the sender typed no longer matching.
     */
    public function sanitizeText(string $text): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        if (!is_string($cleaned)) {
            // An invalid UTF-8 body makes the /u pattern fail outright.
            // Salvage what is valid rather than storing nothing.
            $cleaned = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        $cleaned = trim($cleaned);

        if (strlen($cleaned) <= self::MAX_TEXT_BYTES) {
            return $cleaned;
        }

        // mb_strcut rather than substr: cutting at a byte offset inside a
        // multi-byte character would store an invalid UTF-8 sequence, and
        // the column is read back by everything from a template to an
        // export.
        return mb_strcut($cleaned, 0, self::MAX_TEXT_BYTES, 'UTF-8') . self::TEXT_TRUNCATION_MARK;
    }
}
