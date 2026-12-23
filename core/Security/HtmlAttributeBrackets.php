<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * Writes « < » and « > » inside attribute values as `&lt;` and `&gt;`
 * (issue #2041).
 *
 * PHP's HTML serialiser leaves them as they are, which HTML allows: a clean
 * document may hold `<a title="<img" href="…">`. Every later step that reads
 * the *string* with a pattern — removing an image, repairing a keyword —
 * then takes the value for a tag, cuts through its closing quote, and turns
 * the next value into live markup. Escaped, a « < » in the string is a tag
 * and nothing else, and a browser reads exactly the same value.
 */
final class HtmlAttributeBrackets
{
    /** One tag with at least one quoted value; its text around the values holds no bracket. */
    private const TAG = '~<[a-z][^"\'<>]*+(?:(?:"[^"]*+"|\'[^\']*+\')[^"\'<>]*+)++>~i';

    private const VALUE = '~"[^"]*+"|\'[^\']*+\'~';

    private function __construct()
    {
    }

    public static function escape(string $html): string
    {
        return self::replace(self::TAG, $html, static fn(string $tag): string => self::replace(
            self::VALUE,
            $tag,
            static fn(string $value): string => strtr($value, ['<' => '&lt;', '>' => '&gt;'])
        ));
    }

    /** @param \Closure(string): string $with */
    private static function replace(string $pattern, string $subject, \Closure $with): string
    {
        $result = preg_replace_callback($pattern, static fn(array $m): string => $with($m[0]), $subject);
        if ($result === null) {
            // Possessive throughout, so nothing should reach a limit; if
            // something does, no text goes on half escaped.
            throw new \RuntimeException('HTML attribute values could not be escaped: ' . preg_last_error_msg());
        }

        return $result;
    }
}
