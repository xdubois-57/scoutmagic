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
 * that refuse the project's own files (issue #1271).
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
        if (str_contains($current, self::DIRECTORY_RULE)) {
            return self::CURRENT;
        }
        if (substr_count($current, self::PREVIOUS_DIRECTORY_RULE) !== 1) {
            return self::UNRECOGNISED;
        }

        $upgraded = str_replace(
            self::PREVIOUS_DIRECTORY_RULE,
            self::DIRECTORY_RULE . "\n" . self::ROOT_FILE_RULES,
            $current
        );

        return static::replace($path, $upgraded) ? self::UPGRADED : self::UNWRITABLE;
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
