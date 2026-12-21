<?php

declare(strict_types=1);

namespace Tests\Core\System;

use PHPUnit\Framework\TestCase;

if (!defined('DEPENDENCY_INVENTORY_TEST')) {
    define('DEPENDENCY_INVENTORY_TEST', true);
}
require_once dirname(__DIR__, 3) . '/scripts/dependency-inventory.php';

/**
 * scripts/dependency-inventory.php writes the "Dépendances livrées" section
 * scripts/release.sh appends to every release note. It declares no
 * namespace (a CLI script), so the functions under test live in the global
 * namespace — hence the leading backslashes, as in E2eActivationOrderTest.
 *
 * Two kinds of failure are pinned here, and both are silent in the script's
 * own output: a surface that quietly drops out of the inventory (a vendored
 * library nobody declared, a package the lock does not record), and a
 * licence that gets listed with a reassuring verdict nobody wrote. The
 * inventory's whole value is that a reader can trust it, so what it does
 * NOT know has to show.
 */
class DependencyInventoryTest extends TestCase
{
    private static function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testComposerPackagesAreReadFromTheLockWithTheirLicence(): void
    {
        $lock = [
            'packages' => [
                ['name' => 'zeta/lib', 'version' => 'v2.0.0', 'license' => ['MIT']],
                ['name' => 'alpha/lib', 'version' => '1.2.3', 'license' => ['LGPL-2.1', 'MIT']],
                ['name' => 'no/licence', 'version' => '0.1.0'],
                ['name' => 'malformed'],
            ],
        ];

        $rows = \inventoryComposerPackages($lock, 'packages');

        $this->assertSame(['alpha/lib', 'no/licence', 'zeta/lib'], array_keys($rows), 'sorted by name, malformed entry dropped');
        $this->assertSame('1.2.3', $rows['alpha/lib']['version']);
        $this->assertSame('LGPL-2.1 / MIT', $rows['alpha/lib']['licence']);
        $this->assertSame('**non déclarée**', $rows['no/licence']['licence']);
        $this->assertSame([], \inventoryComposerPackages($lock, 'packages-dev'));
    }

    public function testNpmPackagesAreOnlyTheOnesTheManifestAsksFor(): void
    {
        $manifest = ['devDependencies' => ['vitest' => '^3.2.0', 'ghost' => '^1.0.0']];
        $lock = ['packages' => [
            'node_modules/vitest' => ['version' => '3.2.7', 'license' => 'MIT'],
            'node_modules/transitive' => ['version' => '9.9.9', 'license' => 'MIT'],
        ]];

        $rows = \inventoryNpmPackages($manifest, $lock);

        $this->assertSame(['ghost', 'vitest'], array_keys($rows), 'the transitive tree is not listed');
        $this->assertSame('3.2.7', $rows['vitest']['version']);
        $this->assertSame('MIT', $rows['vitest']['licence']);
        // A declared package the lock does not record is a finding, not a gap.
        $this->assertSame('**absente du lock**', $rows['ghost']['version']);
        $this->assertSame('**non déclarée**', $rows['ghost']['licence']);
    }

    /**
     * The real vendored directory: every library under public/assets/vendor/
     * must be declared in the map, with a banner the pattern actually reads.
     * This is the test that fails on the commit that vendors a new library
     * without declaring it — the same rule AGENTS.md § CSS / frontend sets
     * for the freshness gate, applied to the inventory.
     */
    public function testEveryVendoredLibraryInTheRepositoryIsDeclaredAndReadable(): void
    {
        $rows = \inventoryVendoredLibraries(
            self::repoRoot() . '/public/assets/vendor',
            \inventoryReadJson(self::repoRoot() . '/package.json'),
            \inventoryReadJson(self::repoRoot() . '/package-lock.json'),
        );

        $this->assertNotSame([], $rows);
        foreach (\INVENTORY_FETCHED_LIBRARIES as $library) {
            $this->assertArrayHasKey(
                $library['name'],
                $rows,
                'a downloaded library is listed even where this tree never fetched it'
            );
        }
        foreach ($rows as $name => $row) {
            $this->assertMatchesRegularExpression(
                '/^\d+\.\d+\.\d+$/',
                $row['version'],
                "{$name}: version not read from its banner — declare it in INVENTORY_VENDORED_LIBRARIES, or the pattern no longer matches"
            );
            $this->assertStringNotContainsString('à déclarer', $row['licence'], "{$name} has no licence declared");
        }
    }

    public function testADownloadedLibraryIsListedFromTheLockNotFromItsDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/inventory-' . bin2hex(random_bytes(4));
        // A copy fetched at another version must not be what the notes say
        // shipped: the artifact is built from the pin.
        mkdir($dir . '/mupdf', 0o777, true);
        file_put_contents($dir . '/mupdf/package.json', '{"name":"mupdf","version":"0.0.1"}');
        $manifest = ['dependencies' => ['mupdf' => '1.2.3'], 'devDependencies' => ['vitest' => '^5.0.0']];
        $lock = ['packages' => [
            'node_modules/mupdf' => ['version' => '1.2.3', 'license' => 'AGPL-3.0-or-later'],
            'node_modules/vitest' => ['version' => '5.0.3', 'license' => 'MIT'],
        ]];

        try {
            $rows = \inventoryVendoredLibraries($dir, $manifest, $lock);
            $unlocked = \inventoryVendoredLibraries($dir, $manifest, ['packages' => []]);
        } finally {
            unlink($dir . '/mupdf/package.json');
            rmdir($dir . '/mupdf');
            rmdir($dir);
        }

        $this->assertSame(['MuPDF.js' => ['version' => '1.2.3', 'licence' => 'AGPL-3.0-or-later']], $rows);
        $this->assertSame('**absente du lock**', $unlocked['MuPDF.js']['version']);
        $this->assertSame(
            ['vitest'],
            array_keys(\inventoryNpmPackages($manifest, $lock)),
            'listed once, with the vendored libraries — it reaches a browser, it is not tooling'
        );
    }

    /**
     * Each downloaded library is wired end to end, and the same way: the
     * manifest asks for exactly the locked version, the lock resolves it to
     * the npm registry's own tarball under the licence this file declares,
     * scripts/fetch-vendored-assets.sh downloads it into the directory this
     * map names, git ignores that directory, and the release's freshness
     * gate checks it. Any one missing is how a library ends up shipped by
     * one channel and not the other, or never checked again.
     */
    /**
     * Issue #1955: the advisories that matter for MuPDF.js are filed against
     * the C engine it compiles, so the notes name that engine's version —
     * read from the module, which is what the release check asks about —
     * and the file it is read from is one the build actually ships.
     */
    public function testADownloadedLibraryWithACompiledEngineNamesTheEngineVersion(): void
    {
        $root = sys_get_temp_dir() . '/scoutmagic-native-note-' . bin2hex(random_bytes(6));
        mkdir($root . '/node_modules/mupdf/dist', 0700, true);
        $wasm = $root . '/node_modules/mupdf/dist/mupdf-wasm.wasm';
        file_put_contents($wasm, "\0asm\x01\0\0\0% Written by MuPDF 1.28.6\0");
        file_put_contents($root . '/node_modules/mupdf/package.json', '{"version":"1.28.6"}');
        file_put_contents($root . '/package-lock.json', '{"packages":{"node_modules/mupdf":{"version":"1.28.6"}}}');
        $declared = ['dependencies' => ['mupdf' => '1.28.6']];
        try {
            $note = \inventoryNativeEnginesNote($root, $declared);
            file_put_contents($root . '/package-lock.json', '{"packages":{"node_modules/mupdf":{"version":"1.29.0"}}}');
            $stale = \inventoryNativeEnginesNote($root, $declared);
            unlink($wasm);
            $missing = \inventoryNativeEngineVersion($wasm);
            $undeclared = \inventoryNativeEnginesNote($root, []);
        } finally {
            @unlink($wasm);
            @unlink($root . '/node_modules/mupdf/package.json');
            @unlink($root . '/package-lock.json');
            foreach (['/node_modules/mupdf/dist', '/node_modules/mupdf', '/node_modules', ''] as $dir) {
                @rmdir($root . $dir);
            }
        }

        $this->assertStringContainsString('MuPDF.js embarque le moteur C **MuPDF 1.28.6**', $note);
        $this->assertStringContainsString('scripts/check-native-advisories.php', $note);
        $this->assertNull($missing);
        $this->assertStringContainsString('version illisible', $stale, 'an installation from another lock is not named as the shipped engine');
        $this->assertSame('', $undeclared, 'a library package.json does not declare ships no engine');

        $fetch = (string) file_get_contents(self::repoRoot() . '/scripts/fetch-vendored-assets.sh');
        foreach (\INVENTORY_FETCHED_LIBRARIES as $library) {
            if (isset($library['native'])) {
                $this->assertStringContainsString($library['native'], $fetch, 'the engine read is one the build ships');
            }
        }
    }

    public function testEveryDownloadedLibraryIsPinnedFetchedIgnoredAndCheckedAtRelease(): void
    {
        $root = self::repoRoot();
        $manifest = \inventoryReadJson($root . '/package.json');
        $lock = \inventoryReadJson($root . '/package-lock.json');
        $fetch = (string) file_get_contents($root . '/scripts/fetch-vendored-assets.sh');
        $release = (string) file_get_contents($root . '/scripts/release.sh');
        $gitignore = (string) file_get_contents($root . '/.gitignore');

        $this->assertNotSame([], \INVENTORY_FETCHED_LIBRARIES);
        foreach (\INVENTORY_FETCHED_LIBRARIES as $directory => $library) {
            $npm = $library['npm'];
            $locked = $lock['packages']['node_modules/' . $npm] ?? null;
            $this->assertIsArray($locked, "{$npm}: not in package-lock.json");
            $this->assertSame(
                $locked['version'],
                $manifest['dependencies'][$npm] ?? null,
                "{$npm}: package.json must ask for exactly the locked version"
            );
            $this->assertSame(
                'https://registry.npmjs.org/' . $npm . '/-/' . basename($npm) . '-' . $locked['version'] . '.tgz',
                $locked['resolved'] ?? null,
                "{$npm}: the lock must resolve to the npm registry's own tarball"
            );
            $this->assertMatchesRegularExpression(
                '/^sha512-[A-Za-z0-9+\/]+=*$/',
                (string) ($locked['integrity'] ?? '')
            );
            $this->assertSame(
                $library['licence'],
                $locked['license'] ?? null,
                "{$npm}: licence differs from the one the lock records"
            );
            $this->assertStringContainsString(
                '"' . $npm . '|' . $directory . '|',
                $fetch,
                "{$npm}: scripts/fetch-vendored-assets.sh does not download it into {$directory}/"
            );
            $this->assertStringContainsString(
                "\npublic/assets/vendor/{$directory}/\n",
                $gitignore,
                "{$directory}/ is downloaded and must never be committed"
            );
            $this->assertStringContainsString(
                'check_fetched_asset_freshness "' . $library['name'] . '" "' . $npm . '"',
                $release,
                "{$library['name']}: not checked by scripts/release.sh's dependency freshness gate"
            );
        }
    }

    /**
     * The other direction, for both kinds: every library the freshness gate
     * or the download script names is one this inventory declares, and
     * every committed one the inventory declares is checked by the gate on
     * the file it reads. Together with the « à déclarer » row for an unknown
     * directory, nothing distributed can be undeclared, unchecked, or
     * checked under a name the notes do not use.
     */
    public function testTheFreshnessGateTheDownloadAndTheInventoryNameTheSameLibraries(): void
    {
        $root = self::repoRoot();
        $release = (string) file_get_contents($root . '/scripts/release.sh');
        $fetch = (string) file_get_contents($root . '/scripts/fetch-vendored-assets.sh');

        $gateBody = substr($release, (int) strpos($release, "\ncheck_dependency_freshness_gate() {"));
        $committedPattern = '/^\s*check_vendored_asset_freshness "([^"]+)" "public\/assets\/vendor\/([^"]+)"/m';
        preg_match_all($committedPattern, $gateBody, $committed, PREG_SET_ORDER);
        preg_match_all('/^\s*check_fetched_asset_freshness "([^"]+)" "([^"]+)"/m', $gateBody, $fetched, PREG_SET_ORDER);
        preg_match_all('/^\s*"([^|"]+)\|([^|"]+)\|[^"]*"$/m', $fetch, $downloads, PREG_SET_ORDER);

        $declaredCommitted = [];
        foreach (\INVENTORY_VENDORED_LIBRARIES as $library) {
            $declaredCommitted[] = $library['name'] . ' @ ' . $library['file'];
        }
        $declaredFetched = [];
        $declaredDownloads = [];
        foreach (\INVENTORY_FETCHED_LIBRARIES as $directory => $library) {
            $declaredFetched[] = $library['name'] . ' @ ' . $library['npm'];
            $declaredDownloads[] = $library['npm'] . ' -> ' . $directory;
        }

        $this->assertSame(
            $declaredCommitted,
            array_map(static fn (array $m): string => $m[1] . ' @ ' . $m[2], $committed),
            'every committed vendored library, and only those, is checked by the gate on the file the inventory reads'
        );
        $this->assertSame(
            $declaredFetched,
            array_map(static fn (array $m): string => $m[1] . ' @ ' . $m[2], $fetched),
            'every downloaded library, and only those, is checked by the gate against its npm package'
        );
        $this->assertSame(
            $declaredDownloads,
            array_map(static fn (array $m): string => $m[1] . ' -> ' . $m[2], $downloads),
            'scripts/fetch-vendored-assets.sh downloads exactly the libraries this inventory declares as downloaded'
        );
        $this->assertSame(
            [],
            array_intersect_key(\INVENTORY_FETCHED_LIBRARIES, \INVENTORY_VENDORED_LIBRARIES),
            'a library is committed or downloaded, never both'
        );
    }

    public function testAnUndeclaredVendoredDirectoryIsReportedNotOmitted(): void
    {
        $dir = sys_get_temp_dir() . '/inventory-' . bin2hex(random_bytes(4));
        mkdir($dir . '/mystery-lib', 0o777, true);
        mkdir($dir . '/leaflet', 0o777, true);
        file_put_contents($dir . '/leaflet/leaflet.js', "/* @preserve\n * Leaflet 1.9.4, a JS library\n */\n!function(){}");

        try {
            $rows = \inventoryVendoredLibraries($dir);
        } finally {
            unlink($dir . '/leaflet/leaflet.js');
            rmdir($dir . '/leaflet');
            rmdir($dir . '/mystery-lib');
            rmdir($dir);
        }

        $this->assertSame('1.9.4', $rows['Leaflet']['version']);
        $this->assertSame('BSD-2-Clause', $rows['Leaflet']['licence']);
        $this->assertArrayHasKey('mystery-lib', $rows);
        $this->assertStringContainsString('à déclarer', $rows['mystery-lib']['version']);
    }

    public function testABannerWithoutAVersionIsSaidSoRatherThanGuessed(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'banner');
        file_put_contents($file, "/*! Chart.js, no version here */");
        try {
            $this->assertSame(
                '**version illisible dans la bannière**',
                \inventoryBannerVersion($file, '/Chart\.js v([0-9]+\.[0-9]+\.[0-9]+)/')
            );
        } finally {
            unlink($file);
        }
        $this->assertStringContainsString('introuvable', \inventoryBannerVersion('/nonexistent/chart.js', '/x/'));
    }

    /**
     * The compatibility table must never reassure about a licence nobody
     * has classified. Every licence in the real lock files has to be in the
     * map — adding a dependency under a new licence is a decision to write
     * down (CLAUDE.md-style: MIT/BSD/ISC/Apache-2.0 are routine, anything
     * else is raised), and this is where it gets noticed.
     */
    public function testEveryLicenceActuallyShippedHasAWrittenVerdict(): void
    {
        $output = \inventoryRender(self::repoRoot());

        $this->assertStringNotContainsString('À examiner', $output, 'a licence in composer.lock, package-lock.json or a vendored banner has no entry in INVENTORY_LICENCE_COMPATIBILITY');
        $this->assertStringNotContainsString('non déclarée', $output, 'a shipped package declares no licence');
        $this->assertStringNotContainsString('à déclarer', $output);
    }

    public function testAnUnknownLicenceIsFlaggedInTheCompatibilityTable(): void
    {
        $table = \inventoryCompatibilityTable([
            'a/b' => ['version' => '1', 'licence' => 'MIT'],
            'c/d' => ['version' => '1', 'licence' => 'MIT / WTFPL'],
            'e/f' => ['version' => '1', 'licence' => '**non déclarée**'],
        ]);

        $this->assertStringContainsString('| MIT | 2 | Licence permissive : compatible. |', $table);
        $this->assertStringContainsString('| WTFPL | 1 | **À examiner**', $table);
        $this->assertStringContainsString('| **non déclarée** | 1 | **À examiner** — aucune licence déclarée. |', $table);
    }

    /**
     * npm records an SPDX *expression*, not always a bare identifier. Both
     * operators appear in the wild and they mean opposite things, so a
     * lookup that treated the whole string as one identifier would report
     * "à examiner" about two licences the map knows — a false alarm that
     * fails this file's own "every shipped licence has a verdict" test on
     * a dependency raising no question at all.
     */
    public function testAnSpdxChoiceTakesAnOperandAndSaysWhichOne(): void
    {
        $verdict = \inventoryLicenceVerdict('MIT OR Apache-2.0');

        $this->assertStringContainsString('Au choix', $verdict);
        $this->assertStringContainsString('**MIT**', $verdict, 'the operand taken is named, because taking one is a decision');
        $this->assertStringNotContainsString('À examiner', $verdict);

        // One acceptable operand is enough — that is what OR means.
        $this->assertStringContainsString('**MIT**', \inventoryLicenceVerdict('MIT OR NoSuchLicence-1.0'));
        $this->assertStringContainsString('**MIT**', \inventoryLicenceVerdict('NoSuchLicence-1.0 OR MIT'));
        // None acceptable is still unknown.
        $this->assertStringContainsString('À examiner', \inventoryLicenceVerdict('NoSuchLicence-1.0 OR OtherUnknown-2.0'));
    }

    public function testAnSpdxConjunctionNeedsEveryOperandClassified(): void
    {
        $both = \inventoryLicenceVerdict('(MIT AND ISC)');

        $this->assertStringContainsString('Toutes les conditions', $both);
        $this->assertStringContainsString('**MIT**', $both);
        $this->assertStringContainsString('**ISC**', $both);
        $this->assertStringNotContainsString('À examiner', $both, 'parentheses are stripped, both operands are known');

        // One unknown operand makes the whole obligation unknown: AND
        // imposes every one of them at once.
        $this->assertStringContainsString('À examiner', \inventoryLicenceVerdict('MIT AND NoSuchLicence-1.0'));
    }

    /**
     * A mixed expression is left to a human on purpose. Working out how
     * `(MIT OR GPL-3.0-only) AND ISC` sits against the AGPL is the kind of
     * judgement this file exists to surface, not to make.
     */
    public function testAMixedSpdxExpressionIsRaisedRatherThanGuessedAt(): void
    {
        $verdict = \inventoryLicenceVerdict('(MIT OR GPL-3.0-only) AND ISC');

        $this->assertStringContainsString('À examiner', $verdict);
        $this->assertStringContainsString('composée', $verdict);
    }

    /**
     * The document itself, against the real repository: French headings,
     * every surface present, counts in the headings so a reader sees at a
     * glance that nothing is empty.
     */
    public function testTheRenderedInventoryCoversEverySurface(): void
    {
        $output = \inventoryRender(self::repoRoot());

        $this->assertStringStartsWith('## Dépendances livrées', $output);
        $this->assertMatchesRegularExpression('/### PHP — production \(\d+\)/', $output);
        $this->assertMatchesRegularExpression('/### PHP — développement \(\d+\)/', $output);
        $this->assertMatchesRegularExpression('/### JavaScript — développement \(\d+\)/', $output);
        $this->assertMatchesRegularExpression('/### Bibliothèques front-end vendorisées \(\d+\)/', $output);
        $this->assertStringContainsString('### Compatibilité avec la licence du projet', $output);
        $this->assertStringContainsString('AGPL-3.0-or-later', $output);
        // The tools whose verdict a release rests on, by name.
        $this->assertStringContainsString('| `phpunit/phpunit` |', $output);
        $this->assertStringContainsString('| `phpstan/phpstan` |', $output);
        $this->assertStringContainsString('| `vitest` |', $output);
        $this->assertStringContainsString('| `@playwright/test` |', $output);
        $this->assertStringContainsString('| `Bootstrap` |', $output);
    }

    public function testAMissingLockFileRefusesRatherThanPrintingAPartialInventory(): void
    {
        $this->expectException(\RuntimeException::class);
        \inventoryRender(sys_get_temp_dir() . '/no-such-repository-' . bin2hex(random_bytes(4)));
    }

    /**
     * A lock file that exists and is corrupt is the worse case of the
     * two: a partial inventory looks complete, and the release note it
     * lands in is read as a statement of what shipped.
     */
    public function testACorruptLockFileRefusesRatherThanReadingAsEmpty(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lock');
        file_put_contents($file, '{"packages": [truncated');

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('is not valid JSON');
            \inventoryReadJson($file);
        } finally {
            unlink($file);
        }
    }

    /**
     * `packages-dev` is absent from a lock file with no dev dependencies,
     * and could be malformed in one somebody edited. Neither is a reason
     * to stop — the section is simply empty — but neither may be read as
     * a list of packages either.
     */
    public function testAnAbsentOrMalformedComposerSectionIsEmptyRatherThanFatal(): void
    {
        $this->assertSame([], \inventoryComposerPackages([], 'packages-dev'));
        $this->assertSame([], \inventoryComposerPackages(['packages' => 'not-a-list'], 'packages'));
    }

    /**
     * An empty table says so in words. A release note carrying a heading
     * with nothing under it reads as a section somebody forgot to fill.
     */
    public function testAnEmptyTableSaysSoRatherThanRenderingAHeaderWithNoRows(): void
    {
        $now = new \DateTimeImmutable('2026-11-15T12:00:00+00:00');
        $this->assertSame("_Aucune._\n", \inventoryTable([], '_Aucune._', null, $now));
        $this->assertStringContainsString(
            '| `a/b` | 1.0.0 | MIT | non vérifiée |  |',
            \inventoryTable(['a/b' => ['version' => '1.0.0', 'licence' => 'MIT']], '_Aucune._', null, $now)
        );
    }

    /**
     * The freshness gate in scripts/release.sh reads the same banners with
     * its own copies of these patterns. They have to agree, or a banner
     * that changes shape breaks one and not the other — and the one that
     * keeps working is the one nobody re-reads.
     */
    public function testTheBannerPatternsMatchTheFreshnessGates(): void
    {
        $release = (string) file_get_contents(self::repoRoot() . '/scripts/release.sh');

        foreach (INVENTORY_VENDORED_LIBRARIES as $library) {
            // The bash regex is the PHP one without delimiters and capture
            // group: 'Bootstrap v[0-9]+\.[0-9]+\.[0-9]+'.
            $bash = str_replace(['([0-9]+\.[0-9]+\.[0-9]+)'], ['[0-9]+\.[0-9]+\.[0-9]+'], trim($library['pattern'], '/'));
            $this->assertStringContainsString(
                "'" . $bash . "'",
                $release,
                "{$library['name']}: the inventory reads a banner scripts/release.sh's freshness gate does not"
            );
            $this->assertStringContainsString(
                '"' . $library['upstream'] . '"',
                $release,
                "{$library['name']}: upstream repository differs from the freshness gate's"
            );
        }
    }

    /**
     * A package silent for more than a year carries a sentence saying whether
     * that matters; one with nothing written is flagged « à examiner » rather
     * than left blank, so a new dependency going quiet is a decision.
     */
    public function testAStalePackageIsAssessedAndAnUnassessedOneIsFlagged(): void
    {
        $now = new \DateTimeImmutable('2026-11-15T12:00:00+00:00');
        $rows = [
            'psr/log' => ['version' => '3.0.2', 'licence' => 'MIT'],
            'acme/new' => ['version' => '1.0.0', 'licence' => 'MIT'],
            'acme/fresh' => ['version' => '2.0.0', 'licence' => 'MIT'],
            'acme/silent' => ['version' => '3.0.0', 'licence' => 'MIT'],
        ];
        $released = [
            'psr/log' => new \DateTimeImmutable('2024-09-11T00:00:00+00:00'),
            'acme/new' => new \DateTimeImmutable('2023-01-01T00:00:00+00:00'),
            'acme/fresh' => new \DateTimeImmutable('2026-11-01T00:00:00+00:00'),
            'acme/silent' => null,
        ];

        $table = \inventoryTable($rows, '_Aucune._', $released, $now);

        $this->assertStringContainsString(
            '| `psr/log` | 3.0.2 | MIT | 2024-09-11 (⚠️ 795 j) | ' . \INVENTORY_STALE_ASSESSMENT['psr/log'] . ' |',
            $table
        );
        $this->assertStringContainsString(
            '| `acme/new` | 1.0.0 | MIT | 2023-01-01 (⚠️ 1414 j) | ' . \INVENTORY_STALE_UNASSESSED . ' |',
            $table
        );
        $this->assertStringContainsString('| `acme/fresh` | 2.0.0 | MIT | 2026-11-01 (14 j) |  |', $table);
        $this->assertStringContainsString('| `acme/silent` | 3.0.0 | MIT | **non datée** |  |', $table);
    }

    /** Run on its own, the inventory says the dates were not checked rather than omit the column. */
    public function testWithoutDatesTheInventoryHasTheColumnAndSaysNothingWasChecked(): void
    {
        $output = \inventoryRender(self::repoRoot());

        $this->assertStringContainsString('Dernière publication', $output);
        $this->assertStringContainsString("n'ont pas été vérifiées", $output);
        $this->assertStringContainsString('| non vérifiée |', $output);
    }

    /** Every vendored library names the npm package that dates it. */
    public function testEveryVendoredLibraryNamesItsNpmPackage(): void
    {
        foreach (\INVENTORY_VENDORED_LIBRARIES as $directory => $library) {
            $this->assertNotSame('', $library['npm'], $directory . ': no npm package to date it by');
        }
    }
}
