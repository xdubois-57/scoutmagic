<?php

declare(strict_types=1);

namespace Tests\Core\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if (!defined('NATIVE_ADVISORY_CHECK_TEST')) {
    define('NATIVE_ADVISORY_CHECK_TEST', true);
}
require_once dirname(__DIR__, 3) . '/scripts/check-native-advisories.php';

/**
 * The release check of the MuPDF engine inside MuPDF.js (issue #1955): « des
 * tests du contrôle de release avec des données d'avis simulées (version
 * affectée, corrigée, avis non applicable documenté, échec de consultation) ».
 *
 * A throwaway repository holds a WebAssembly stand-in naming the engine's
 * version and a register; the NVD and the Debian tracker are a map of URL to
 * body. Nothing here asks a real source anything.
 */
class NativeAdvisoryCheckTest extends TestCase
{
    private string $root;

    /** @var array<string, ?string> */
    private array $answers = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/scoutmagic-native-advisories-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/node_modules/mupdf/dist', 0700, true);
        mkdir($this->root . '/scripts', 0700, true);
        $this->engine('1.28.6');
        $this->installed('1.28.6', '1.28.6');
        $this->register([]);
        $this->nvd([$this->nvdCve('CVE-2020-0001', [['versionEndExcluding' => '1.20.0']])]);
        $this->debian(['CVE-2020-0001' => $this->debianCve('resolved', '1.20.0+ds1-1')]);
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/node_modules/mupdf/dist/mupdf-wasm.wasm');
        @unlink($this->root . '/node_modules/mupdf/package.json');
        @unlink($this->root . '/package-lock.json');
        @unlink($this->root . '/scripts/native-advisories.json');
        foreach (['/node_modules/mupdf/dist', '/node_modules/mupdf', '/node_modules', '/scripts', ''] as $dir) {
            @rmdir($this->root . $dir);
        }
    }

    public function testTheShippedRegisterIsValidAndEveryEntryReviewedOnARealVersion(): void
    {
        $register = \nativeAdvisoryRegister(dirname(__DIR__, 3) . '/' . \NATIVE_ADVISORY_REGISTER);

        foreach ($register as $id => $entry) {
            $this->assertGreaterThan(80, strlen($entry['reason']), $id . ' carries an analysis, not a word');
        }
    }

    public function testTheEngineVersionIsReadFromTheModuleNotFromTheNpmVersion(): void
    {
        $this->engine('1.27.3');

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_CLEAN, $result['exit'], $result['stderr']);
        $this->assertStringContainsString('moteur natif MuPDF 1.27.3', $result['stdout']);
    }

    /**
     * A local release can keep a node_modules/ installed from an older
     * lock, while build-artifact.sh ships the version the lock pins: the
     * verdict must be about that one.
     */
    public function testAnInstallationThatIsNotTheLocksPinIsNotVerified(): void
    {
        $this->installed('1.27.0', '1.28.6');

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_UNVERIFIED, $result['exit']);
        $this->assertStringContainsString('is not the version package-lock.json pins', $result['stderr']);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function unjudgeableTrackers(): iterable
    {
        yield 'an error instead of CVEs' => [['error' => 'unavailable']];
        yield 'CVEs whose releases say nothing' => [['CVE-2026-1234' => ['releases' => ['sid' => 'unavailable']]]];
        yield 'CVEs whose releases have no status' => [['CVE-2026-1234' => ['releases' => ['sid' => ['urgency' => 'low']]]]];
        yield 'one readable CVE beside one that is not' => [[
            'CVE-2020-0001' => ['releases' => ['sid' => ['status' => 'resolved', 'fixed_version' => '1.20.0+ds1-1']]],
            'CVE-2026-1234' => ['releases' => ['sid' => 'unavailable']],
        ]];
    }

    /**
     * @param array<string, mixed> $package
     */
    #[DataProvider('unjudgeableTrackers')]
    public function testADebianEntryWithNoCveToJudgeIsNotVerified(array $package): void
    {
        $this->answers[\NATIVE_ADVISORY_DEBIAN_URL] = (string) json_encode(['mupdf' => $package]);

        $this->assertSame(\NATIVE_ADVISORY_UNVERIFIED, $this->check()['exit']);
    }

    public function testANonApplicableAnalysisMadeOnAnotherEngineIsNamedForReview(): void
    {
        $this->debian(['CVE-2026-3000' => $this->debianCve('open', null)]);
        $this->register(['CVE-2026-3000' => [
            'verdict' => 'not-applicable',
            'reviewed' => '1.27.0',
            'reason' => 'The loader is reached only by an image opened as a document.',
        ]]);

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_CLEAN, $result['exit']);
        $this->assertStringContainsString('CVE-2026-3000 (non applicable, analysée sur 1.27.0 — à revoir)', $result['stdout']);
    }

    public function testACveWhoseNvdRangeIncludesTheEngineRefusesTheRelease(): void
    {
        $this->nvd([$this->nvdCve('CVE-2026-1000', [['versionStartIncluding' => '1.24.0', 'versionEndExcluding' => '1.28.7']])]);

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_FOUND, $result['exit']);
        $this->assertStringContainsString('CVE-2026-1000 — la NVD inclut cette version', $result['stderr']);
        $this->assertSame('', $result['stdout'], 'no report sentence for a refused check');
    }

    public function testACveFixedBeforeTheEngineVersionIsNoFinding(): void
    {
        $this->nvd([$this->nvdCve('CVE-2026-1000', [['versionEndExcluding' => '1.28.6']])]);
        $this->debian(['CVE-2026-1000' => $this->debianCve('resolved', '1.28.5+ds1-1')]);

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_CLEAN, $result['exit'], $result['stderr']);
        $this->assertStringContainsString('1 CVE examinées', $result['stdout']);
        $this->assertStringContainsString('aucune applicable', $result['stdout']);
    }

    /**
     * A Debian fix is usually a patch on an older upstream release: the
     * same upstream number without that patch is not fixed.
     */
    public function testADebianFixOnTheEngineVersionItselfIsNotTakenForAnUpstreamFix(): void
    {
        $this->nvd([$this->nvdCve('CVE-2020-0001', [['versionEndExcluding' => '1.20.0']])]);
        $this->debian([
            'CVE-2020-0001' => $this->debianCve('resolved', '1.20.0+ds1-1'),
            'CVE-2026-2000' => $this->debianCve('resolved', '1.28.6+ds1-2'),
        ]);

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_FOUND, $result['exit']);
        $this->assertStringContainsString('CVE-2026-2000 — corrigée chez Debian seulement à partir de 1.28.6+ds1-2', $result['stderr']);
    }

    public function testACveOpenAtDebianAndUnknownToTheNvdNeedsADecision(): void
    {
        $this->debian([
            'CVE-2020-0001' => $this->debianCve('resolved', '1.20.0+ds1-1'),
            'CVE-2026-3000' => $this->debianCve('open', null),
        ]);

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_FOUND, $result['exit']);
        $this->assertStringContainsString('CVE-2026-3000 — ouverte au suivi Debian', $result['stderr']);
    }

    public function testAnNvdRangeThatExcludesTheEngineSettlesACveDebianStillHasOpen(): void
    {
        $this->nvd([$this->nvdCve('CVE-2026-3000', [['versionEndIncluding' => '1.27.2']])]);
        $this->debian(['CVE-2026-3000' => $this->debianCve('open', null)]);

        $this->assertSame(\NATIVE_ADVISORY_CLEAN, $this->check()['exit']);
    }

    public function testADocumentedNonApplicableCveLetsTheReleaseOnAndIsNamedInTheReport(): void
    {
        $this->nvd([$this->nvdCve('CVE-2023-51104', [], '1.23.4')]);
        $this->debian(['CVE-2023-51104' => $this->debianCve('open', null)]);
        $this->register(['CVE-2023-51104' => [
            'verdict' => 'not-applicable',
            'reviewed' => '1.28.6',
            'reason' => 'The PNM loader is reached only by a PNM image opened as a document.',
        ]]);

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_CLEAN, $result['exit'], $result['stderr']);
        $this->assertStringContainsString(
            'écartées par le registre d\'applicabilité : CVE-2023-51104 (non applicable)',
            $result['stdout']
        );
    }

    public function testAFixedEntryHoldsOnlyFromTheReleaseThatCarriesTheFix(): void
    {
        $this->debian(['CVE-2026-3000' => $this->debianCve('open', null)]);
        $this->register(['CVE-2026-3000' => [
            'verdict' => 'fixed',
            'reviewed' => '1.28.6',
            'fixed_in' => '1.28.6',
            'reason' => 'Upstream commit in 1.28.6 bounds the read; Debian has not shipped it yet.',
        ]]);

        $this->assertSame(\NATIVE_ADVISORY_CLEAN, $this->check()['exit']);

        $this->engine('1.28.5');
        $this->assertSame(\NATIVE_ADVISORY_FOUND, $this->check()['exit'], 'an older engine is not covered by a later fix');
    }

    public function testACveListedByTheNvdForOtherVersionsOnlyNeedsNoDecision(): void
    {
        $this->nvd([$this->nvdCve('CVE-2018-0001', [], '1.13.0')]);
        $this->debian(['CVE-2018-0001' => $this->debianCve('resolved', '1.14.0+ds1-1')]);

        $this->assertSame(\NATIVE_ADVISORY_CLEAN, $this->check()['exit']);
    }

    public function testACveTheNvdListsForEveryVersionIsAFinding(): void
    {
        $this->nvd([$this->nvdCve('CVE-2026-4000', [], '*')]);

        $this->assertSame(\NATIVE_ADVISORY_FOUND, $this->check()['exit']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unanswered(): iterable
    {
        yield 'the NVD' => [\NATIVE_ADVISORY_NVD_URL . '0'];
        yield 'the Debian tracker' => [\NATIVE_ADVISORY_DEBIAN_URL];
    }

    #[DataProvider('unanswered')]
    public function testASourceThatDoesNotAnswerIsNotVerifiedNeverClean(string $url): void
    {
        $this->answers[$url] = null;

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_UNVERIFIED, $result['exit']);
        $this->assertSame('', $result['stdout']);
        $this->assertStringContainsString('NOT VERIFIED', $result['stderr']);
    }

    public function testAnAnswerThatIsNotTheSourcesDocumentIsNotVerified(): void
    {
        $this->answers[\NATIVE_ADVISORY_NVD_URL . '0'] = '<html>Service unavailable</html>';

        $this->assertSame(\NATIVE_ADVISORY_UNVERIFIED, $this->check()['exit']);
    }

    public function testAnNvdNamingNoMupdfCveAtAllIsNotTakenForACleanProduct(): void
    {
        $this->nvd([]);

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_UNVERIFIED, $result['exit']);
        $this->assertStringContainsString('names no CVE at all', $result['stderr']);
    }

    public function testADebianTrackerWithoutThePackageIsNotVerified(): void
    {
        $this->answers[\NATIVE_ADVISORY_DEBIAN_URL] = (string) json_encode(['other' => ['CVE-2020-1' => []]]);

        $this->assertSame(\NATIVE_ADVISORY_UNVERIFIED, $this->check()['exit']);
    }

    public function testEveryNvdPageIsRead(): void
    {
        $first = $this->nvdCve('CVE-2020-0001', [['versionEndExcluding' => '1.20.0']]);
        $second = $this->nvdCve('CVE-2026-5000', [['versionEndExcluding' => '1.29.0']]);
        $this->answers[\NATIVE_ADVISORY_NVD_URL . '0'] = (string) json_encode(['totalResults' => 2, 'vulnerabilities' => [$first]]);
        $this->answers[\NATIVE_ADVISORY_NVD_URL . '1'] = (string) json_encode(['totalResults' => 2, 'vulnerabilities' => [$second]]);

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_FOUND, $result['exit']);
        $this->assertStringContainsString('CVE-2026-5000', $result['stderr']);
    }

    public function testAnNvdThatStopsBeforeItsAnnouncedTotalIsNotVerified(): void
    {
        $first = $this->nvdCve('CVE-2020-0001', [['versionEndExcluding' => '1.20.0']]);
        $this->answers[\NATIVE_ADVISORY_NVD_URL . '0'] = (string) json_encode(['totalResults' => 2, 'vulnerabilities' => [$first]]);
        $this->answers[\NATIVE_ADVISORY_NVD_URL . '1'] = (string) json_encode(['totalResults' => 2, 'vulnerabilities' => []]);

        $this->assertSame(\NATIVE_ADVISORY_UNVERIFIED, $this->check()['exit']);
    }

    public function testAnUnreadableEngineVersionIsNotVerified(): void
    {
        file_put_contents($this->root . '/node_modules/mupdf/dist/mupdf-wasm.wasm', "\0asm no version here");

        $result = $this->check();

        $this->assertSame(\NATIVE_ADVISORY_UNVERIFIED, $result['exit']);
        $this->assertStringContainsString('npm ci', $result['stderr']);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function malformedEntries(): iterable
    {
        yield 'no reason' => [['verdict' => 'not-applicable', 'reviewed' => '1.28.6', 'reason' => ' ']];
        yield 'an unknown verdict' => [['verdict' => 'ignored', 'reviewed' => '1.28.6', 'reason' => 'Because.']];
        yield 'fixed without fixed_in' => [['verdict' => 'fixed', 'reviewed' => '1.28.6', 'reason' => 'Because.']];
        yield 'no version reviewed' => [['verdict' => 'not-applicable', 'reason' => 'Because.']];
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[DataProvider('malformedEntries')]
    public function testAMalformedRegisterEntryIsNotVerified(array $entry): void
    {
        $this->register(['CVE-2026-1' => $entry]);

        $this->assertSame(\NATIVE_ADVISORY_UNVERIFIED, $this->check()['exit']);
    }

    /**
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function check(): array
    {
        return \nativeAdvisoryCommand($this->root, fn (string $url): ?string => $this->answers[$url] ?? null);
    }

    private function engine(string $version): void
    {
        file_put_contents(
            $this->root . '/node_modules/mupdf/dist/mupdf-wasm.wasm',
            "\0asm\x01\0\0\0" . str_repeat("\0", 64) . '% Written by MuPDF ' . $version . "\0MuPDF " . $version . "\0"
        );
    }

    private function installed(string $installed, string $pinned): void
    {
        file_put_contents($this->root . '/node_modules/mupdf/package.json', (string) json_encode(['name' => 'mupdf', 'version' => $installed]));
        file_put_contents($this->root . '/package-lock.json', (string) json_encode([
            'packages' => ['node_modules/mupdf' => ['version' => $pinned]],
        ]));
    }

    /**
     * @param array<string, array<string, mixed>> $advisories
     */
    private function register(array $advisories): void
    {
        file_put_contents(
            $this->root . '/scripts/native-advisories.json',
            (string) json_encode(['advisories' => (object) $advisories])
        );
    }

    /**
     * @param list<array<string, mixed>> $cves
     */
    private function nvd(array $cves): void
    {
        $this->answers[\NATIVE_ADVISORY_NVD_URL . '0'] = (string) json_encode([
            'totalResults' => count($cves),
            'vulnerabilities' => $cves,
        ]);
    }

    /**
     * @param array<string, array<string, mixed>> $cves
     */
    private function debian(array $cves): void
    {
        $this->answers[\NATIVE_ADVISORY_DEBIAN_URL] = (string) json_encode([
            'mupdf' => $cves,
            'poppler' => ['CVE-2026-9999' => $this->debianCve('open', null)],
        ]);
    }

    /**
     * One NVD vulnerability: ranges on `*`, or one named version.
     *
     * @param list<array<string, string>> $ranges
     * @return array<string, mixed>
     */
    private function nvdCve(string $id, array $ranges, string $named = '*'): array
    {
        $matches = $ranges === []
            ? [['vulnerable' => true, 'criteria' => 'cpe:2.3:a:artifex:mupdf:' . $named . ':*:*:*:*:*:*:*']]
            : array_map(
                static fn (array $range): array => ['vulnerable' => true, 'criteria' => 'cpe:2.3:a:artifex:mupdf:*:*:*:*:*:*:*:*'] + $range,
                $ranges
            );

        return ['cve' => [
            'id' => $id,
            'descriptions' => [['lang' => 'en', 'value' => 'Simulated flaw ' . $id . '.']],
            'configurations' => [['nodes' => [['operator' => 'OR', 'cpeMatch' => $matches]]]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private function debianCve(string $status, ?string $fixed): array
    {
        $sid = ['status' => $status, 'urgency' => 'not yet assigned'];
        if ($fixed !== null) {
            $sid['fixed_version'] = $fixed;
        }

        return ['description' => 'Simulated Debian entry.', 'releases' => ['sid' => $sid]];
    }
}
