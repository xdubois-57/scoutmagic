<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

use Core\Security\HtmlAttributeBrackets;

/**
 * Removes the images an outgoing message would carry inside itself.
 *
 * **Gmail strips a `data:` image and shows a broken square; Outlook shows
 * a `cid:` image as an attachment nobody asked for.** Neither reaches the
 * reader as an image, and both make the message look like what filters
 * are trained to distrust: an image embedded in the body rather than
 * fetched from the sender's own site (issue #1765). Every image the site
 * puts in a message is therefore a hosted URL, and this is the net under
 * that rule — an edited template, a mail-merge body pasted from an
 * editor, or a future template written the old way loses the image
 * rather than the message.
 *
 * Only `<img>` tags are touched, and only those whose `src` starts with
 * `data:` or `cid:`. A link, a stylesheet or a hosted image is left as
 * it was.
 *
 * The guard is the last thing that reads a body before it leaves, after
 * every sanitizing pass, so it must not be able to make markup: a « <img »
 * written inside an attribute's value is escaped before the pattern runs
 * (issue #2041), or removing it would take the value's closing quote away
 * and turn the text that follows into a live form.
 */
final class InlineImageGuard
{
    /** One `<img …>` tag, quoted values allowed to contain `>`. */
    private const TAG = '~<img\\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~i';

    /** One attribute of that tag: name, then a value in any quoting. */
    private const ATTRIBUTE = '~([^\\s=/>"\']+)(?:\\s*=\\s*(?:"([^"]*)"|\'([^\']*)\'|([^\\s"\'>]+)))?~';

    /**
     * @return array{html: string, removed: int}
     */
    public static function strip(string $html): array
    {
        // The cheap exit looks for an image, not for « data: »: an
        // entity-encoded or control-split scheme (`&#100;ata:`,
        // `da&#9;ta:`) contains neither literal and is still an embed.
        if (stripos($html, '<img') === false) {
            return ['html' => $html, 'removed' => 0];
        }

        // Repeated until a pass removes nothing: preg_replace_callback()
        // never rescans its own output, so a tag nested inside another
        // (`<im<img src="data:a">g src="data:…">`) would otherwise splice
        // a second embed together out of the bytes around the first. Each
        // pass that removes something shortens the body, so this ends.
        $removed = 0;
        $original = $html;
        $html = HtmlAttributeBrackets::escape($html);
        do {
            $pass = 0;
            $result = preg_replace_callback(
                self::TAG,
                static function (array $tag) use (&$pass): string {
                    if (!self::embedsItsImage($tag[0])) {
                        return $tag[0];
                    }
                    $pass++;

                    return '';
                },
                $html
            );

            if ($result === null) {
                // A backtracking limit on a pathological body: keep what
                // the passes before it already cleaned. The render test
                // is what guarantees the site's own templates never reach
                // this.
                return ['html' => $html, 'removed' => $removed];
            }

            $html = $result;
            $removed += $pass;
        } while ($pass > 0);

        return ['html' => $removed > 0 ? $html : $original, 'removed' => $removed];
    }

    /**
     * Read the `src` attribute itself, not a pattern over the whole tag:
     * an `alt` that mentions `src=data:` must not cost a hosted image.
     */
    private static function embedsItsImage(string $tag): bool
    {
        if (preg_match_all(self::ATTRIBUTE, substr($tag, 4), $attributes, PREG_SET_ORDER) === false) {
            return false;
        }

        foreach ($attributes as $attribute) {
            if (strtolower($attribute[1]) !== 'src') {
                continue;
            }
            // Read the value as a mail client does: character references
            // decoded, then every C0 control and space dropped — a URL
            // parser strips them at the edges (form feed included, which
            // ltrim() keeps) and removes tab, CR and LF anywhere. Dropping
            // them everywhere is stricter and costs no hosted image.
            $value = html_entity_decode(
                ($attribute[2] ?? '') . ($attribute[3] ?? '') . ($attribute[4] ?? ''),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
            $value = (string) preg_replace('/[\x00-\x20]+/', '', $value);

            return preg_match('~^(?:data|cid):~i', $value) === 1;
        }

        return false;
    }
}
