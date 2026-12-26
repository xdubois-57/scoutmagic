<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Http\Request;

/**
 * High-confidence attack parameters (#2108, second detector).
 *
 * Read in the address, the query and the form body — never in a JSON body or
 * a file. Each signature is something no page of this site ever sends, and
 * even so ONE of them triggers nothing: it only adds to a score
 * (SourceLedger).
 *
 * **Not a protection.** A site is protected by prepared statements, Twig's
 * escaping, HtmlSanitizer and the role guard. This recognises noise.
 *
 * Fields where a person writes freely, or types a secret, are not read at
 * all in a form body (isExcluded()): a password may contain `' OR 1=1`, an
 * article may contain HTML, a renter may write « union » and « select ».
 */
final class AttackSignatures
{
    /**
     * Fragments of a form field's name — anywhere in `a[b][c]` — that make
     * it a field a person writes in. Fragments rather than exact names, so a
     * field added tomorrow as `internal_message` is covered;
     * Tests\Core\Security\Firewall\AttackSignaturesTest reads every textarea,
     * password and e-mail field of the templates against this list.
     */
    private const EXCLUDED_FRAGMENTS = [
        // Secrets.
        'password', 'passphrase', 'secret', 'token',
        // E-mail addresses.
        'email', 'mail', 'recipient', 'contact',
        // Free and rich text, everything HtmlSanitizer treats included.
        'body', 'message', 'content', 'description', 'comment', 'remark', 'note', 'reason', 'text', 'html',
        'motivation', 'answer', 'response', 'question', 'field', 'subject', 'title',
    ];

    /** Whole names, too short to be fragments. */
    private const EXCLUDED_NAMES = ['to', 'cc', 'bcc'];

    /**
     * What is read of one value, and how many values of one request — a long
     * one counts for one more per kilobyte: the guard stays cheap.
     */
    private const MAX_VALUE_BYTES = 8192;
    private const MAX_VALUES = 300;

    /**
     * No expression may take a time that grows faster than the value: a
     * repetition that could restart at every character is bounded or
     * possessive. The engine's JIT hides the cost and is not everywhere.
     */
    private const COMMON = [
        // Climbing out of a directory towards a system file, or the file itself.
        'path_traversal' => '#(?:\.\.[/\\\\]){2,}|\.\.[/\\\\][^\s]{0,120}(?:etc/|win\.ini|boot\.ini)'
            . '|(?:^|[=:/])/?(?:etc/(?:passwd|shadow)|proc/self/)#i',
        'stream_wrapper' => '#\b(?:php|phar|expect|zip|glob|compress\.(?:zlib|bzip2))://'
            . '|\bdata:text/[a-z]+;base64,#i',
        'jndi_lookup' => '#\$\{\s*(?:jndi|\$\{[^}]{0,60}\}?|lower|upper|env)\s*:#i',
        'null_byte' => '#\x00#',
        'sql_union' => '#\bunion(?:\s|\+|/\*[^*]{0,60}\*/)++(?:all(?:\s|\+|/\*[^*]{0,60}\*/)++)?select\b#i',
        // Error-based and time-based probes: a function nobody names, WITH the
        // arguments that make it one. `sleep` or `benchmark` alone is a word.
        'sql_function' => '#\b(?:extractvalue|updatexml)\s*\(\s*[\w.@\'"]+\s*,|\bbenchmark\s*\(\s*\d+\s*,'
            . '|\b(?:pg_)?sleep\s*\(\s*\d+\s*\)|\bconcat(?:_ws)?\s*\(\s*0x[0-9a-f]{2}|\bwaitfor\s+delay\s+[\'"]#i',
        // `{{7*7}}`: arithmetic to see whether a template engine answers. The
        // placeholders of this site's own texts, `{{ prenom }}`, hold a name.
        'template_expression' => '#(?:\{\{|\$\{|<%=)\s*[\d.]+\s*[*+-]\s*[\d.]+\s*(?:\}\}|\}|%>)#',
    ];

    /** Only where nobody writes: in an address. */
    private const QUERY_ONLY = [
        'script_tag' => '#<\s*script\b#i',
    ];

    /** @return list<FirewallRule> each rule at most once */
    public static function match(Request $request): array
    {
        $found = [];
        $budget = self::MAX_VALUES;

        self::examine(rawurldecode($request->getPath()), self::COMMON + self::QUERY_ONLY, $found);
        self::walk($request->getQueryAll(), self::COMMON + self::QUERY_ONLY, false, $found, $budget);
        self::walk($request->getBodyAll(), self::COMMON, true, $found, $budget);

        return array_map(FirewallRule::from(...), array_keys($found));
    }

    public static function isExcluded(string $fieldName): bool
    {
        $name = strtolower($fieldName);
        if (in_array($name, self::EXCLUDED_NAMES, true)) {
            return true;
        }
        foreach (self::EXCLUDED_FRAGMENTS as $fragment) {
            if (str_contains($name, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<string, string> $patterns
     * @param array<string, true> $found
     */
    private static function walk(array $values, array $patterns, bool $isBody, array &$found, int &$budget): void
    {
        foreach ($values as $name => $value) {
            if (--$budget < 0) {
                return;
            }
            if ($isBody && self::isExcluded((string) $name)) {
                continue;
            }
            if (is_array($value)) {
                self::walk($value, $patterns, $isBody, $found, $budget);
            } elseif (is_string($value) && $value !== '') {
                $budget -= intdiv(min(strlen($value), self::MAX_VALUE_BYTES), 1024);
                self::examine($value, $patterns, $found);
            }
        }
    }

    /**
     * @param array<string, string> $patterns
     * @param array<string, true> $found
     */
    private static function examine(string $value, array $patterns, array &$found): void
    {
        $value = substr($value, 0, self::MAX_VALUE_BYTES);
        // PHP decoded the value once; a scanner often encodes it twice.
        $twice = str_contains($value, '%') ? rawurldecode($value) : $value;
        foreach ($patterns as $rule => $pattern) {
            if (isset($found[$rule])) {
                continue;
            }
            if (preg_match($pattern, $value) === 1 || ($twice !== $value && preg_match($pattern, $twice) === 1)) {
                $found[$rule] = true;
            }
        }
    }
}
