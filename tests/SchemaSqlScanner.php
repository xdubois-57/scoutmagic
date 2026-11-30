<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests;

/**
 * Reads a schema file the way a SQL server does — comments and string
 * literals are not code — without being a SQL parser (issue #1517).
 *
 * `Core\Database\SqlParser` is deliberately tolerant: it feeds a migration
 * that must go on rather than stop an installation. That tolerance hid a
 * trailing comma in `modules/rental/schema.sql` that the `mysql` client
 * refuses with error 1064, so the checks on the schema files cannot go
 * through it. This reader does one thing — tell comments, literals and code
 * apart — which is all the checks need, and it keeps line numbers so a
 * finding can name the line.
 */
final class SchemaSqlScanner
{
    /**
     * The code of `$sql`: comments removed, string literals reduced to `''`,
     * line breaks kept.
     */
    public static function code(string $sql): string
    {
        return self::scan($sql, false);
    }

    /**
     * Line numbers (1-based) of every comma that is followed, ignoring
     * whitespace and comments, by a closing parenthesis — `, )`, which no
     * SQL grammar accepts. Commas and parentheses inside comments and string
     * literals do not count.
     *
     * @return list<int>
     */
    public static function trailingCommaLines(string $sql): array
    {
        $code = self::code($sql);
        $lines = [];
        if (preg_match_all('/,\s*\)/', $code, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        foreach ($matches[0] as [, $offset]) {
            $lines[] = substr_count($code, "\n", 0, (int) $offset) + 1;
        }

        return $lines;
    }

    /**
     * The statements of `$sql`, in order, as a server would receive them one
     * by one: comments removed, literals kept, empty statements dropped.
     *
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $statements = [];
        $current = '';
        $text = self::scan($sql, true);
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === "'") {
                $end = self::literalEnd($text, $i);
                $current .= substr($text, $i, $end - $i);
                $i = $end - 1;
                continue;
            }
            if ($char === ';') {
                if (trim($current) !== '') {
                    $statements[] = trim($current);
                }
                $current = '';
                continue;
            }
            $current .= $char;
        }
        if (trim($current) !== '') {
            $statements[] = trim($current);
        }

        return $statements;
    }

    private static function scan(string $sql, bool $keepLiterals): string
    {
        $out = '';
        $length = strlen($sql);
        $i = 0;
        while ($i < $length) {
            $char = $sql[$i];
            if ($char === '-' && substr($sql, $i, 2) === '--' && ($i + 2 >= $length || ctype_space($sql[$i + 2]))) {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($char === '#') {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($char === '/' && substr($sql, $i, 2) === '/*') {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $out .= str_repeat("\n", substr_count($sql, "\n", $i, $end - $i));
                $i = $end;
                continue;
            }
            if ($char === "'") {
                $end = self::literalEnd($sql, $i);
                $literal = substr($sql, $i, $end - $i);
                $out .= $keepLiterals ? $literal : "''" . str_repeat("\n", substr_count($literal, "\n"));
                $i = $end;
                continue;
            }
            $out .= $char;
            $i++;
        }

        return $out;
    }

    /** Offset just past the string literal that starts at `$start` (an apostrophe). */
    private static function literalEnd(string $text, int $start): int
    {
        $length = strlen($text);
        $i = $start + 1;
        while ($i < $length) {
            if ($text[$i] === '\\') {
                $i += 2;
                continue;
            }
            if ($text[$i] === "'") {
                if ($i + 1 < $length && $text[$i + 1] === "'") {
                    $i += 2;
                    continue;
                }

                return $i + 1;
            }
            $i++;
        }

        return $length;
    }
}
