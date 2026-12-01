<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Database;

/**
 * Cuts a mysqldump-style `.sql` text into statements as it is fed, a piece
 * at a time (issue #1581).
 *
 * `DatabaseRestorer::splitStatements()` used to need the whole dump in a
 * string, and the restore read the whole file to give it one: a database
 * larger than `memory_limit` could not be restored at all, whatever the
 * way the archive's member had been extracted. This scanner keeps what a
 * statement needs — whether it is inside a quoted string or a comment, the
 * statement being built — and nothing of the statements already handed
 * over, so the memory a restore needs is that of its longest statement.
 *
 * The rules are the ones `DatabaseRestorer::splitStatements()` always had:
 * `;` ends a statement outside quoted strings and comments; backslash
 * escapes and doubled quotes are both honoured; `--`, `#` and block
 * comments are tracked so that a quote inside one cannot desynchronise the
 * scan. **A piece may end between the two characters of `--`, of the
 * opening of a block comment, of a closing block comment or of a doubled
 * quote**, so the last character of a piece is held back until the next one
 * arrives (or the end of the input is declared), and the result does not
 * depend on where the input was cut.
 */
final class SqlStatementScanner
{
    private string $mode = 'none'; // none|single|double|line_comment|block_comment
    private bool $escaped = false;
    private string $buffer = '';
    private string $held = '';

    /**
     * The statements this piece completes, in order, trimmed and
     * non-empty.
     *
     * @param bool $final true for the last piece (an empty one is fine):
     *        the statement still being built, if any, is then returned too
     * @return list<string>
     */
    public function feed(string $piece, bool $final = false): array
    {
        $text = $this->held . $piece;
        $this->held = '';
        $length = strlen($text);
        $limit = $final ? $length : $length - 1;
        $statements = [];

        for ($i = 0; $i < $limit; $i++) {
            $char = $text[$i];
            $next = $i + 1 < $length ? $text[$i + 1] : '';

            if ($this->mode === 'line_comment') {
                $this->buffer .= $char;
                if ($char === "\n") {
                    $this->mode = 'none';
                }
                continue;
            }

            if ($this->mode === 'block_comment') {
                $this->buffer .= $char;
                if ($char === '*' && $next === '/') {
                    $this->buffer .= $next;
                    $i++;
                    $this->mode = 'none';
                }
                continue;
            }

            if ($this->escaped) {
                $this->buffer .= $char;
                $this->escaped = false;
                continue;
            }

            if ($this->mode === 'single' || $this->mode === 'double') {
                $quoteChar = $this->mode === 'single' ? '\'' : '"';
                if ($char === '\\') {
                    $this->buffer .= $char;
                    $this->escaped = true;
                    continue;
                }
                if ($char === $quoteChar) {
                    if ($next === $quoteChar) {
                        // Doubled quote: a literal quote, not the closing one.
                        $this->buffer .= $char . $next;
                        $i++;
                        continue;
                    }
                    $this->mode = 'none';
                }
                $this->buffer .= $char;
                continue;
            }

            if ($char === '\'') {
                $this->mode = 'single';
                $this->buffer .= $char;
                continue;
            }
            if ($char === '"') {
                $this->mode = 'double';
                $this->buffer .= $char;
                continue;
            }
            if (($char === '-' && $next === '-') || $char === '#') {
                $this->mode = 'line_comment';
                $this->buffer .= $char;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $this->mode = 'block_comment';
                $this->buffer .= $char;
                continue;
            }
            if ($char === ';') {
                $this->buffer .= $char;
                $statement = trim($this->buffer);
                $this->buffer = '';
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                continue;
            }

            $this->buffer .= $char;
        }

        // What the loop did not reach — the last character, or none when a
        // two-character token consumed it — waits for the next piece.
        $this->held = $i < $length ? substr($text, $i) : '';

        if ($final) {
            $trailing = trim($this->buffer);
            $this->buffer = '';
            if ($trailing !== '') {
                $statements[] = $trailing;
            }
        }

        return $statements;
    }
}
