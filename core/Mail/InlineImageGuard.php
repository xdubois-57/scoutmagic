<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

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
        if (stripos($html, 'data:') === false && stripos($html, 'cid:') === false) {
            return ['html' => $html, 'removed' => 0];
        }

        $removed = 0;
        $result = preg_replace_callback(
            self::TAG,
            static function (array $tag) use (&$removed): string {
                if (!self::embedsItsImage($tag[0])) {
                    return $tag[0];
                }
                $removed++;

                return '';
            },
            $html
        );

        if ($result === null) {
            // A backtracking limit on a pathological body: keep the
            // message, drop nothing. The render test is what guarantees
            // the site's own templates never reach this.
            return ['html' => $html, 'removed' => 0];
        }

        return ['html' => $result, 'removed' => $removed];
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
            $value = ltrim(($attribute[2] ?? '') . ($attribute[3] ?? '') . ($attribute[4] ?? ''));

            return preg_match('~^(?:data|cid):~i', $value) === 1;
        }

        return false;
    }
}
