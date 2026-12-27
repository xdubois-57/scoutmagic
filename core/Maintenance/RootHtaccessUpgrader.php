<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

use Core\Storage\Location\WebServedArea;

/**
 * Brings the root `.htaccess` of a layout-B installation up to the rules
 * that refuse the project's own files (issue #1271) and PHP's error log,
 * the sensitive extensions, whatever their case (issue #2104).
 *
 * That file is written once, by `bootstrap.php`, and no update ever touched
 * it: a site installed before the rules existed would have kept serving
 * `VERSION` (a development build's is `dev-<commit>`, which /api/version
 * hides on purpose) and `composer.lock` to anybody, whatever it updated to.
 * The artifact cannot carry the file (the installer checks that it ships no
 * `.htaccess`, and many hosts need lines of their own in it), so the update
 * edits it in place instead of replacing it.
 *
 * **The edit is the smallest that gives the rules**: the one line that
 * names the refused directories is replaced by its current form followed by
 * the root-file rules, and nothing else in the file is read or changed — a
 * host's own `AddHandler` or `SetEnv` lines survive. A file where that line
 * is not found as written (an administrator's edit, a much older install) is
 * left exactly as it is and reported, never guessed at.
 *
 * The text below is what `bootstrap.php`'s `bootstrapHtaccessContent()`
 * writes for a new installation; `Tests\Bootstrap\HtaccessRootFilesTest`
 * fails when the two differ, by upgrading the previous file and comparing it
 * with a freshly written one.
 */
class RootHtaccessUpgrader
{
    /** The directory rule as every installation before issue #1271 has it. */
    public const PREVIOUS_DIRECTORY_RULE
        = 'RewriteRule ^(storage|core|modules|config|schema|vendor|tests|scripts)(/|$) - [F,L]';

    /** The directory rule, with `docs/` and `types/`. */
    public const DIRECTORY_RULE
        = 'RewriteRule ^(storage|core|modules|config|schema|vendor|tests|scripts|docs|types)(/|$) - [F,L]';

    /** What follows the directory rule: the project's own files in the root. */
    public const ROOT_FILE_RULES = <<<'HTACCESS'

# Deny the project's own files lying in the document root (VERSION,
# composer.lock, the documentation, the tooling configuration; issue #1271).
# Root level only, and gated on a real FILE: no route is ever caught, a
# directory is left to the rule above, and a robots.txt or a verification
# file put there keeps being served. An update applies it to a site that
# already has this file: Core\Maintenance\RootHtaccessUpgrader.
RewriteCond %{REQUEST_FILENAME} -f
RewriteRule ^(VERSION|LICENSE|NOTICE|composer\.(json|lock)|package(-lock)?\.json)$ - [F,L]
RewriteCond %{REQUEST_FILENAME} -f
RewriteRule ^(phpunit\.xml|phpstan[^/]*\.neon|tsconfig\.json|vitest\.config\.js)$ - [F,L]
RewriteCond %{REQUEST_FILENAME} -f
RewriteRule ^(sonar-project\.properties|js-typecheck-baseline\.json|[^/]+\.(md|dist))$ - [F,L]
HTACCESS;

    /** The refusal by file name as every installation before issue #2104 has it. */
    public const PREVIOUS_DENY_LINE = '<FilesMatch "\\.(key|enc|sql|log|sqlite)$">';

    /**
     * Its current form (issue #2104): PHP's `error_log`, more extensions,
     * whatever the case. Replaces the line above, comment included; the
     * `Require all denied` and `</FilesMatch>` after it are unchanged.
     */
    public const DENY_BLOCK = <<<'HTACCESS'
# Refuse what must never be downloaded, whatever its case (issue #2104):
# PHP's own error log under its usual relative name, and the files the site
# or its host may leave in a served directory — keys, encrypted secrets,
# database dumps, logs, databases, backups and editor swap files.
<FilesMatch "(?i)^(error_log|.+\.(key|enc|sql|log|sqlite3?|db|bak|swp))$">
HTACCESS;

    public const NOT_APPLICABLE = 'not_applicable';
    public const ABSENT = 'absent';
    public const CURRENT = 'current';
    public const UPGRADED = 'upgraded';
    public const UNRECOGNISED = 'unrecognised';
    public const UNWRITABLE = 'unwritable';

    /**
     * @param string $basePath the installation's root (`dirname()` of `storage/`)
     * @return string one of the constants above
     */
    public static function upgrade(string $basePath): string
    {
        $root = rtrim($basePath, '/');
        // Layout A has no root `.htaccess` of its own: only `public/` is in
        // the document root.
        if (!WebServedArea::isLayoutB($root)) {
            return self::NOT_APPLICABLE;
        }

        $path = $root . '/.htaccess';
        $current = is_file($path) ? @file_get_contents($path) : false;
        if (!is_string($current)) {
            return self::ABSENT;
        }

        // ACTIVE lines only, whole: a rule in a comment, or the same text
        // inside a longer line, refuses nothing and is neither found nor
        // replaced.
        $lines = explode("\n", $current);
        $active = [];
        foreach ($lines as $index => $line) {
            if (!str_starts_with(ltrim($line), '#')) {
                $active[$index] = trim($line);
            }
        }

        $rootFiles = self::rootFileEdit($lines, $active);
        $deny = self::denyEdit($active);
        if ($rootFiles === self::UNRECOGNISED || $deny === self::UNRECOGNISED) {
            return self::UNRECOGNISED;
        }
        if ($rootFiles === self::CURRENT && $deny === self::CURRENT) {
            return self::CURRENT;
        }

        foreach ([$rootFiles, $deny] as $edit) {
            if (is_array($edit) && $edit[0] >= 0) {
                $lines[$edit[0]] = $edit[1];
            }
        }
        if (is_array($deny) && $deny[0] < 0) {
            // Appended, before the final newline when there is one.
            $last = array_key_last($lines);
            $ending = $lines[$last] === '' ? [array_pop($lines)] : [];
            array_push($lines, '', ...explode("\n", $deny[1]), ...$ending);
        }

        return static::replace($path, implode("\n", $lines)) ? self::UPGRADED : self::UNWRITABLE;
    }

    /**
     * The root-file rules of issue #1271: CURRENT, UNRECOGNISED, or the
     * line to rewrite and what it becomes.
     *
     * @param list<string>       $lines
     * @param array<int, string> $active
     * @return string|array{0: int, 1: string}
     */
    private static function rootFileEdit(array $lines, array $active): string|array
    {
        $rootRules = self::rootRuleLines();
        $present = count(array_intersect($rootRules, $active));
        $directory = array_keys($active, self::DIRECTORY_RULE, true);
        $previous = array_keys($active, self::PREVIOUS_DIRECTORY_RULE, true);

        if ($directory !== [] && $present === count($rootRules)) {
            return self::CURRENT;
        }
        // Half of it done by hand, or a file edited into something else:
        // never guessed at.
        if ($present !== 0) {
            return self::UNRECOGNISED;
        }

        if (count($directory) === 1 && $previous === []) {
            return [$directory[0], $lines[$directory[0]] . "\n" . self::ROOT_FILE_RULES];
        }
        if (count($previous) === 1 && $directory === []) {
            return [$previous[0], self::DIRECTORY_RULE . "\n" . self::ROOT_FILE_RULES];
        }

        return self::UNRECOGNISED;
    }

    /**
     * The refusal by file name of issue #2104: CURRENT, or the line to
     * rewrite and what it becomes (index -1: a block to append). Never
     * UNRECOGNISED — appending refusals cannot break a host's own lines.
     *
     * @param array<int, string> $active
     * @return string|array{0: int, 1: string}
     */
    private static function denyEdit(array $active): string|array
    {
        $line = self::denyLine();
        $current = array_keys($active, $line, true);
        $previous = array_keys($active, self::PREVIOUS_DENY_LINE, true);

        if ($current !== []) {
            return self::CURRENT;
        }
        if (count($previous) === 1) {
            return [$previous[0], self::DENY_BLOCK];
        }

        // No rule of ours to replace — never written, edited by hand (an
        // extension added), or written twice: a whole block of refusals is
        // appended, index -1. A second `<FilesMatch>` refusing more is
        // harmless beside whatever the host kept; leaving the file without
        // the rules is not.
        return [-1, self::DENY_BLOCK . "\n    Require all denied\n</FilesMatch>"];
    }

    /** The `<FilesMatch …>` line of {@see DENY_BLOCK}. */
    private static function denyLine(): string
    {
        $lines = explode("\n", self::DENY_BLOCK);

        return trim($lines[count($lines) - 1]);
    }

    /** @return list<string> the `RewriteRule` lines of the root-file block */
    private static function rootRuleLines(): array
    {
        return array_values(array_filter(
            array_map('trim', explode("\n", self::ROOT_FILE_RULES)),
            static fn (string $line): bool => str_starts_with($line, 'RewriteRule ')
        ));
    }

    /**
     * Written beside the file and renamed over it, so a reader never sees half of it.
     * `protected` so a test can make the write fail: a suite run as root cannot.
     */
    protected static function replace(string $path, string $content): bool
    {
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(4));
        // The byte count, not `=== false`: a disk that fills up mid-write
        // returns a short count, and renaming that over the real file would
        // replace the site's rules with half of them.
        if (@file_put_contents($temporary, $content) !== strlen($content)) {
            @unlink($temporary);

            return false;
        }
        $mode = @fileperms($path);
        if ($mode !== false) {
            @chmod($temporary, $mode & 0777);
        }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }
}
