<?php

declare(strict_types=1);

namespace Tests\Bootstrap;

use Core\Maintenance\RootHtaccessUpgrader;
use Core\Storage\Location\WebServedArea;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if (!defined('BOOTSTRAP_TEST')) {
    define('BOOTSTRAP_TEST', true);
}
require_once dirname(__DIR__, 2) . '/bootstrap/bootstrap.php';

/**
 * What layout B's root `.htaccess` refuses of the project's own files, and
 * why a list of refusals needs a test that notices a new entry (issue #1271).
 *
 * Layout B puts the whole tree in the document root, and the rule « a real
 * file is served as-is » hands every file the `.htaccess` does not name to
 * anybody. VERSION (a development build's is `dev-<commit>`, which
 * /api/version hides on purpose) and composer.lock (the exact version of
 * every library) were served; so were the Markdown documentation and the
 * tooling configuration.
 *
 * Apache is not run here: the rules are read out of the generated file and
 * applied to paths with the same patterns, which is the whole of what they
 * do — an anchored pattern, refused or not.
 */
class HtaccessRootFilesTest extends TestCase
{
    /**
     * Top-level entries of the repository that the `.htaccess` deliberately
     * lets through or that never reach a site, and why. Anything else
     * tracked at the root must be refused by a rule.
     */
    private const NOT_REFUSED_ON_PURPOSE = [
        'public' => 'the web root of the application: assets and the front controller',
        'bootstrap' => 'the installer, excluded from the artifact (scripts/build-artifact.sh)',
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/htaccess_root_files_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/public', 0755, true);
        file_put_contents($this->root . '/index.php', "<?php // stub\n");
        file_put_contents($this->root . '/public/index.php', "<?php // front controller\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/.htaccess');
        @unlink($this->root . '/index.php');
        @unlink($this->root . '/public/index.php');
        @rmdir($this->root . '/public');
        @rmdir($this->root);
    }

    /** @return list<string> the alternations of the rules that refuse root-level files */
    private static function rootFileAlternations(): array
    {
        preg_match_all(
            '#^RewriteCond %\{REQUEST_FILENAME\} -f\nRewriteRule \^\(([^\n]+)\)\$ - \[F,L\]$#m',
            \bootstrapHtaccessContent(),
            $matches
        );

        return $matches[1];
    }

    /** @return string the alternation of the directory rule */
    private static function directoryAlternation(): string
    {
        preg_match('#^RewriteRule \^\(([a-z|]+)\)\(/\|\$\) - \[F,L\]$#m', \bootstrapHtaccessContent(), $match);

        return $match[1] ?? '';
    }

    /**
     * What the generated file does with a request for a path that exists on
     * the disk: refused by the directory rule, by a root-file rule, or by the
     * dotfile rule (which leaves a top-level `.well-known` alone).
     */
    private static function refusedByTheHtaccess(string $path): bool
    {
        if (preg_match('#^(' . self::directoryAlternation() . ')(/|$)#', $path) === 1) {
            return true;
        }
        if (!str_starts_with($path, '.well-known/') && preg_match('#(^|/)\.#', $path) === 1) {
            return true;
        }
        foreach (self::rootFileAlternations() as $alternation) {
            if (preg_match('#^(' . $alternation . ')$#', $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array{string}> */
    public static function projectFilesInTheRoot(): array
    {
        return [
            'VERSION' => ['VERSION'],
            'composer.json' => ['composer.json'],
            'composer.lock' => ['composer.lock'],
            'package.json' => ['package.json'],
            'package-lock.json' => ['package-lock.json'],
            'README.md' => ['README.md'],
            'SECURITY.md' => ['SECURITY.md'],
            'ARCHITECTURE.md' => ['ARCHITECTURE.md'],
            'LICENSE' => ['LICENSE'],
            'NOTICE' => ['NOTICE'],
            'phpunit.xml' => ['phpunit.xml'],
            'phpunit.xml.dist' => ['phpunit.xml.dist'],
            'phpstan.neon' => ['phpstan.neon'],
            'phpstan-baseline.neon' => ['phpstan-baseline.neon'],
            'tsconfig.json' => ['tsconfig.json'],
            'vitest.config.js' => ['vitest.config.js'],
            'sonar-project.properties' => ['sonar-project.properties'],
            'js-typecheck-baseline.json' => ['js-typecheck-baseline.json'],
            'the documentation directory' => ['docs/help/index.md'],
            'the type declarations directory' => ['types/global.d.ts'],
        ];
    }

    #[DataProvider('projectFilesInTheRoot')]
    public function testTheProjectsOwnFilesInTheRootAreRefused(string $path): void
    {
        $this->assertTrue(self::refusedByTheHtaccess($path), $path . ' is served to anybody');
    }

    /** @return array<string, array{string}> */
    public static function whatIsStillServed(): array
    {
        return [
            'the front controller stub' => ['index.php'],
            'the installer' => ['bootstrap.php'],
            'the installer token' => ['token.php'],
            'the acceptance gate canary' => ['control-0123456789ab.txt'],
            'a robots.txt put there by the unit' => ['robots.txt'],
            'a domain verification file' => ['google1234567890abcdef.html'],
            'a favicon' => ['favicon.ico'],
            'a static asset after the first rewrite hop' => ['public/assets/css/app.css'],
            'the service worker after the first rewrite hop' => ['public/sw.js'],
            'a top-level .well-known' => ['.well-known/carddav'],
            // Root level only: a Markdown file deeper down is not the project's own.
            'a Markdown file under the web root' => ['public/assets/notes.md'],
            'a VERSION deeper down' => ['public/VERSION'],
        ];
    }

    #[DataProvider('whatIsStillServed')]
    public function testWhatTheSiteAndTheHostNeedIsStillServed(string $path): void
    {
        $this->assertFalse(self::refusedByTheHtaccess($path), $path . ' is refused');
    }

    /**
     * The storage check (#1129) asks where a DIRECTORY may be, and the
     * root-file rules are gated on a real FILE: a directory named like a
     * refused file — `archive.md` — and what is under it are served, so
     * WebServedArea must say so, and must agree with the directory and
     * dotfile rules on every other path.
     */
    public function testTheStorageAreaCheckAgreesWithTheHtaccessOnDirectories(): void
    {
        $area = WebServedArea::of($this->root);
        $directories = [
            'storage/photos', 'core/Foo', 'docs', 'docs/help', 'types', 'types/global', 'photos', 'public/photos',
            '.hidden', '.well-known/photos', 'archive.md', 'archive.md/2026', 'VERSION', 'composer.lock',
        ];

        foreach ($directories as $directory) {
            $this->assertSame(
                !self::refusedAsADirectory($directory),
                $area->serves($this->root . '/' . $directory),
                'WebServedArea and the .htaccess disagree on the directory ' . $directory
            );
        }
        $this->assertTrue($area->serves($this->root . '/archive.md'), 'a directory is not a refused FILE');
        $this->assertTrue($area->serves($this->root . '/archive.md/report.pdf'));
    }

    /** What the generated file does with a request under a DIRECTORY: only the directory and dotfile rules. */
    private static function refusedAsADirectory(string $path): bool
    {
        if (preg_match('#^(' . self::directoryAlternation() . ')(/|$)#', $path) === 1) {
            return true;
        }

        return !str_starts_with($path, '.well-known/') && preg_match('#(^|/)\.#', $path) === 1;
    }

    /**
     * An installation made before the rules existed keeps the file it was
     * given (the installer writes it once). Upgrading that file must give
     * exactly what a new installation gets, nothing more and nothing less:
     * the previous content is rebuilt from the current one by undoing the
     * change, then upgraded, then compared.
     */
    public function testUpgradingThePreviousFileGivesWhatANewInstallationGets(): void
    {
        $current = \bootstrapHtaccessContent();
        $this->assertStringContainsString(RootHtaccessUpgrader::ROOT_FILE_RULES, $current);
        $previous = str_replace(
            [
                RootHtaccessUpgrader::DIRECTORY_RULE . "\n" . RootHtaccessUpgrader::ROOT_FILE_RULES,
                RootHtaccessUpgrader::DENY_BLOCK,
            ],
            [RootHtaccessUpgrader::PREVIOUS_DIRECTORY_RULE, RootHtaccessUpgrader::PREVIOUS_DENY_LINE],
            $current
        );
        $this->assertNotSame($current, $previous);
        file_put_contents($this->root . '/.htaccess', $previous);

        $this->assertSame(RootHtaccessUpgrader::UPGRADED, RootHtaccessUpgrader::upgrade($this->root));

        $this->assertSame($current, (string) file_get_contents($this->root . '/.htaccess'));
    }

    /**
     * The point of the whole thing: a list of refusals fails silently the
     * day somebody adds a file to the root. Every tracked top-level entry
     * is refused by a rule, or named above with the reason it is not.
     */
    public function testEveryTrackedTopLevelEntryIsRefusedOrAcceptedOnPurpose(): void
    {
        $listing = @shell_exec('git -C ' . escapeshellarg(dirname(__DIR__, 2)) . ' ls-files -z 2>/dev/null');
        if (!is_string($listing) || $listing === '') {
            $this->markTestSkipped('git is not available here.');
        }

        $entries = [];
        foreach (explode("\0", $listing) as $file) {
            if ($file !== '') {
                $entries[explode('/', $file)[0]] = true;
            }
        }

        $unclassified = [];
        foreach (array_keys($entries) as $entry) {
            if (!self::refusedByTheHtaccess($entry) && !isset(self::NOT_REFUSED_ON_PURPOSE[$entry])) {
                $unclassified[] = $entry;
            }
        }

        $this->assertSame(
            [],
            $unclassified,
            'New entry at the root of the repository: layout B would serve it to anybody. Refuse it in '
            . 'bootstrap.php (bootstrapHtaccessContent()) and WebServedArea, or list it in '
            . 'NOT_REFUSED_ON_PURPOSE with the reason.'
        );
    }
}
