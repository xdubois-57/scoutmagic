<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Bootstrap;

use Core\Maintenance\RootHtaccessUpgrader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if (!defined('BOOTSTRAP_TEST')) {
    define('BOOTSTRAP_TEST', true);
}
require_once dirname(__DIR__, 2) . '/bootstrap/bootstrap.php';

/**
 * What both `.htaccess` files refuse by file name, and the dotfiles the
 * public-directory one now refuses too (issue #2104).
 *
 * Apache is not run here, as in {@see HtaccessRootFilesTest}: the pattern
 * is read out of each file and applied with PCRE, which is what Apache's
 * `<FilesMatch>` does with the file's base name.
 */
class HtaccessDenyRulesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/htaccess_deny_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/public', 0755, true);
        file_put_contents($this->root . '/index.php', "<?php // stub\n");
        file_put_contents($this->root . '/public/index.php', "<?php // front controller\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return array<string, array{string}> */
    public static function files(): array
    {
        return [
            'layout B root .htaccess' => [\bootstrapHtaccessContent()],
            'public/.htaccess' => [(string) file_get_contents(dirname(__DIR__, 2) . '/public/.htaccess')],
        ];
    }

    /** @return array<string, array{string}> */
    public static function refusedNames(): array
    {
        return [
            'PHP error log, cPanel name' => ['error_log'],
            'PHP error log, other case' => ['ERROR_LOG'],
            'a log' => ['debug.log'],
            'a log, other case' => ['Debug.LOG'],
            'a database dump' => ['dump.sql'],
            'the master key' => ['master.key'],
            'an extension-only name (review of PR #2132)' => ['.key'],
            'an extension-only log' => ['.LOG'],
            'encrypted secrets' => ['secrets.enc'],
            'a SQLite database' => ['site.sqlite'],
            'a SQLite 3 database' => ['site.sqlite3'],
            'a database file' => ['data.db'],
            'a backup' => ['config.php.bak'],
            'an editor swap file' => ['.index.php.swp'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function servedNames(): array
    {
        return [
            'a stylesheet' => ['app.css'],
            'a script' => ['app.js'],
            'the front controller' => ['index.php'],
            'a name ending like a log' => ['catalog'],
            'a name containing error_log' => ['error_log.css'],
        ];
    }

    #[DataProvider('files')]
    public function testEachFileHasTheSameRefusalByName(string $content): void
    {
        $this->assertStringContainsString(RootHtaccessUpgrader::DENY_BLOCK . "\n    Require all denied", $content);
        $this->assertStringNotContainsString(RootHtaccessUpgrader::PREVIOUS_DENY_LINE, $content);
    }

    #[DataProvider('refusedNames')]
    public function testTheseNamesAreRefused(string $name): void
    {
        $this->assertMatchesRegularExpression(self::pattern(), $name);
    }

    #[DataProvider('servedNames')]
    public function testTheseNamesAreStillServed(string $name): void
    {
        $this->assertDoesNotMatchRegularExpression(self::pattern(), $name);
    }

    /**
     * The public-directory layout had no dotfile rule at all: `.env`,
     * `.git/config` or `.user.ini` left in public/ were served. It now has
     * the root file's, word for word, `/.well-known/` exception included.
     */
    public function testThePublicDirectoryRefusesDotfilesLikeTheRoot(): void
    {
        $rule = "RewriteCond %{REQUEST_URI} !^/\\.well-known/\nRewriteRule (^|/)\\. - [F,L]";
        $this->assertStringContainsString($rule, \bootstrapHtaccessContent());
        $public = (string) file_get_contents(dirname(__DIR__, 2) . '/public/.htaccess');
        $this->assertStringContainsString($rule, $public);
        $this->assertLessThan(
            strpos($public, 'RewriteRule ^ index.php'),
            strpos($public, $rule),
            'before the front controller takes what does not exist'
        );
    }

    /**
     * An installation updated for issue #1271 but not #2104: only the
     * refusal by name is brought up to date, and the host's own lines stay.
     */
    public function testUpgradingOnlyTheRefusalByName(): void
    {
        $current = \bootstrapHtaccessContent();
        $previous = str_replace(RootHtaccessUpgrader::DENY_BLOCK, RootHtaccessUpgrader::PREVIOUS_DENY_LINE, $current);
        $this->assertNotSame($current, $previous);
        file_put_contents($this->root . '/.htaccess', "AddHandler application/x-httpd-php84 .php\n" . $previous);

        $this->assertSame(RootHtaccessUpgrader::UPGRADED, RootHtaccessUpgrader::upgrade($this->root));

        $this->assertSame(
            "AddHandler application/x-httpd-php84 .php\n" . $current,
            (string) file_get_contents($this->root . '/.htaccess')
        );
        $this->assertSame(RootHtaccessUpgrader::CURRENT, RootHtaccessUpgrader::upgrade($this->root));
    }

    /**
     * A refusal by name edited by hand is kept as it is, and the full block
     * is appended beside it: a second refusal is harmless, a file left
     * without the rules is not.
     */
    public function testAnEditedRefusalByNameIsKeptAndTheRulesAreAppended(): void
    {
        $edited = str_replace(
            RootHtaccessUpgrader::DENY_BLOCK,
            '<FilesMatch "\.(key|enc|sql|log|sqlite|zip)$">',
            \bootstrapHtaccessContent()
        );
        file_put_contents($this->root . '/.htaccess', $edited);

        $this->assertSame(RootHtaccessUpgrader::UPGRADED, RootHtaccessUpgrader::upgrade($this->root));
        $after = (string) file_get_contents($this->root . '/.htaccess');
        $this->assertStringStartsWith(rtrim($edited, "\n") . "\n\n", $after);
        $this->assertStringContainsString('<FilesMatch "\.(key|enc|sql|log|sqlite|zip)$">', $after);
        $this->assertStringEndsWith(
            RootHtaccessUpgrader::DENY_BLOCK . "\n    Require all denied\n</FilesMatch>\n",
            $after
        );
        $this->assertSame(RootHtaccessUpgrader::CURRENT, RootHtaccessUpgrader::upgrade($this->root));
    }

    /**
     * ErrorHandler keeps a locked log only under a name these rules refuse,
     * so its copy of the pattern must not drift from theirs.
     */
    public function testTheErrorHandlerReadsTheSamePattern(): void
    {
        preg_match('/<FilesMatch "([^"]+)">/', RootHtaccessUpgrader::DENY_BLOCK, $m);
        $this->assertSame($m[1] ?? null, \Core\Http\ErrorHandler::REFUSED_FILE_NAMES);
    }

    /** The `<FilesMatch>` pattern, as PCRE, out of the upgrader's block. */
    private static function pattern(): string
    {
        if (preg_match('/<FilesMatch "([^"]+)">/', RootHtaccessUpgrader::DENY_BLOCK, $m) !== 1) {
            self::fail('no FilesMatch line');
        }

        return '#' . str_replace('#', '\#', $m[1]) . '#';
    }
}
