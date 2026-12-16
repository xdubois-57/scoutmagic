<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Database;

/**
 * A text matched literally inside a `LIKE` pattern (SECURITY.md § 1).
 *
 * Binding a value keeps it out of the SQL, but not out of the pattern: a
 * `%` or `_` typed into a search box is still a wildcard once it reaches
 * `LIKE ?`. Searching for « _ » then returns every row, and on a large
 * table (the journal) costs a full scan for nothing (issue #1586).
 *
 * Every builder here escapes the text, and the clause it is used in must
 * name the same escape character — {@see self::ESCAPE}, appended right
 * after the placeholder:
 *
 *     'subject LIKE ?' . LikePattern::ESCAPE   with   LikePattern::contains($term)
 *
 * **`!`, not a backslash.** A backslash escape character has to be written
 * `ESCAPE '\\'` in the SQL text, and MySQL reads the backslash inside that
 * literal as escaping the closing quote: a syntax error on every real
 * installation, which SQLite does not reproduce.
 */
final class LikePattern
{
    public const ESCAPE_CHARACTER = '!';

    /** The clause that goes right after `LIKE ?`, with its leading space. */
    public const ESCAPE = " ESCAPE '" . self::ESCAPE_CHARACTER . "'";

    /** The text with `%`, `_` and the escape character itself neutralised. */
    public static function escape(string $text): string
    {
        return strtr($text, [
            self::ESCAPE_CHARACTER => self::ESCAPE_CHARACTER . self::ESCAPE_CHARACTER,
            '%' => self::ESCAPE_CHARACTER . '%',
            '_' => self::ESCAPE_CHARACTER . '_',
        ]);
    }

    /** `%text%`: the text anywhere in the value. */
    public static function contains(string $text): string
    {
        return '%' . self::escape($text) . '%';
    }

    /** `text%`: the value starts with the text. */
    public static function startsWith(string $text): string
    {
        return self::escape($text) . '%';
    }
}
