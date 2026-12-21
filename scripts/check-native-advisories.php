<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

/**
 * The advisories against the C engine inside MuPDF.js (issue #1955).
 *
 *   php scripts/check-native-advisories.php [<repository root>]
 *
 * **Why npm audit is not enough.** MuPDF.js is a JavaScript layer over the
 * C library MuPDF compiled to WebAssembly. The CVEs are filed against that
 * library — « Artifex MuPDF 1.23.4 », a function of pixmap.c — and no npm
 * advisory database repeats them under the npm package. So this script
 * reads the engine's own version out of the WebAssembly module
 * (inventoryNativeEngineVersion(), shared with the release notes'
 * inventory) and asks two sources about it:
 *
 *  - **the NVD**, by the product's CPE (`cpe:2.3:a:artifex:mupdf`): the
 *    upstream view, with the version ranges each CVE affects. Its ranges
 *    are evaluated here against the engine's version — the NVD's own
 *    version filter returns every MuPDF CVE whatever the version asked;
 *  - **the Debian security tracker**, the complement the issue names: it
 *    lists CVEs the NVD has not yet attached to the CPE, and says which
 *    are still open. Its fixed versions are DEBIAN versions, often a patch
 *    on an older release (`1.28.2+ds1-3`), so a Debian fix says the
 *    upstream release AFTER that one carries it at best — never that
 *    the same upstream number does.
 *
 * **When a CVE needs a decision.** When the NVD's ranges include the
 * engine's version; or when Debian lists it open, or fixed only from the
 * engine's own upstream version on, and the NVD has no range that excludes
 * that version. A CVE the NVD lists for named versions only (`mupdf:1.23.4`,
 * no range), and that Debian has fixed in an earlier upstream release or
 * does not list, needs none. Everything else the two sources say is
 * printed, not judged.
 *
 * **The applicability register**, scripts/native-advisories.json, holds
 * the decisions: a CVE the engine as ScoutMagic builds and runs it is not
 * exposed to (`not-applicable`, with the reason), or one a later upstream
 * release fixed although the sources do not say so yet (`fixed`, with
 * `fixed_in`). An entry never says more than that: a `fixed` entry stops
 * counting the day the engine goes below `fixed_in`. A CVE that needs a
 * decision and has none in the register refuses the release — and the
 * weekly run of .github/workflows/external-sources-check.yml goes red —
 * until the engine is updated or someone writes the analysis down.
 *
 * **Fail closed.** A source that does not answer, answers something that
 * is not what it publishes, or names no MuPDF CVE at all, is a failure of
 * this check (exit 2), never a green line: « no advisory » is a statement
 * about what the sources said, so it is only made when both said it.
 *
 * Exit 0: no CVE needs a decision that the register does not hold.
 * Exit 1: at least one does — listed on stderr. Exit 2: the check could not
 * run (engine version unreadable, a source unreachable, the register
 * malformed). stdout's single line is the French sentence the release
 * notes' « Vérifications effectuées » carry. Tested by
 * tests/Core/System/NativeAdvisoryCheckTest.php, which defines
 * NATIVE_ADVISORY_CHECK_TEST and includes this file for its functions.
 */

if (!defined('DEPENDENCY_INVENTORY_LIBRARY')) {
    define('DEPENDENCY_INVENTORY_LIBRARY', true);
}
require_once __DIR__ . '/dependency-inventory.php';

/** The library whose engine is checked — its INVENTORY_FETCHED_LIBRARIES key. */
const NATIVE_ADVISORY_LIBRARY = 'mupdf';

/** Every CVE the NVD attaches to the product, from $startIndex on. */
const NATIVE_ADVISORY_NVD_URL = 'https://services.nvd.nist.gov/rest/json/cves/2.0'
    . '?virtualMatchString=cpe:2.3:a:artifex:mupdf&startIndex=';

/** The product part of a CPE the NVD attaches to a MuPDF CVE. */
const NATIVE_ADVISORY_CPE_PREFIX = 'cpe:2.3:a:artifex:mupdf:';

/** The whole tracker (about 100 MB); the source package is one key of it. */
const NATIVE_ADVISORY_DEBIAN_URL = 'https://security-tracker.debian.org/tracker/data/json';

/** The Debian source package. */
const NATIVE_ADVISORY_DEBIAN_PACKAGE = 'mupdf';

/** The register, relative to the repository root. */
const NATIVE_ADVISORY_REGISTER = 'scripts/native-advisories.json';

/** Per request; the Debian file is large. */
const NATIVE_ADVISORY_TIMEOUT = 120;

/** Exit codes. */
const NATIVE_ADVISORY_CLEAN = 0;
const NATIVE_ADVISORY_FOUND = 1;
const NATIVE_ADVISORY_UNVERIFIED = 2;

/**
 * The check could not establish its answer: never a green line.
 */
final class NativeAdvisoryUnverified extends RuntimeException
{
}

/**
 * What the NVD says about each CVE for one engine version.
 *
 *  - `affected`: a range or a named version that includes it;
 *  - `excluded`: at least one range, none including it;
 *  - `other-versions`: named versions only, none of them it.
 *
 * @param list<array<string, mixed>> $vulnerabilities the `vulnerabilities` of every page
 * @return array<string, array{status: string, summary: string}>
 */
function nativeAdvisoryNvdVerdicts(array $vulnerabilities, string $version): array
{
    $verdicts = [];
    foreach ($vulnerabilities as $vulnerability) {
        $cve = is_array($vulnerability['cve'] ?? null) ? $vulnerability['cve'] : [];
        $id = $cve['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new NativeAdvisoryUnverified('the NVD answered a CVE without an id');
        }

        $affected = false;
        $ranged = false;
        foreach (nativeAdvisoryCpeMatches($cve) as $match) {
            $hasRange = nativeAdvisoryHasRange($match);
            $ranged = $ranged || $hasRange;
            if (nativeAdvisoryMatchIncludes($match, $version)) {
                $affected = true;
            }
        }

        $verdicts[$id] = [
            'status' => $affected ? 'affected' : ($ranged ? 'excluded' : 'other-versions'),
            'summary' => nativeAdvisoryNvdSummary($cve),
        ];
    }

    return $verdicts;
}

/**
 * The vulnerable MuPDF matches of one CVE's configurations — every node,
 * whatever operator joins it to others: an AND with an operating system
 * still describes the library's own versions.
 *
 * @param array<string, mixed> $cve
 * @return list<array<string, mixed>>
 */
function nativeAdvisoryCpeMatches(array $cve): array
{
    $matches = [];
    foreach ((array) ($cve['configurations'] ?? []) as $configuration) {
        foreach ((array) ($configuration['nodes'] ?? []) as $node) {
            foreach ((array) ($node['cpeMatch'] ?? []) as $match) {
                if (is_array($match) && ($match['vulnerable'] ?? false) === true
                    && str_starts_with((string) ($match['criteria'] ?? ''), NATIVE_ADVISORY_CPE_PREFIX)) {
                    $matches[] = $match;
                }
            }
        }
    }

    return $matches;
}

/** @param array<string, mixed> $match */
function nativeAdvisoryHasRange(array $match): bool
{
    foreach (['versionStartIncluding', 'versionStartExcluding', 'versionEndIncluding', 'versionEndExcluding'] as $key) {
        if (isset($match[$key])) {
            return true;
        }
    }

    return false;
}

/**
 * Whether one CPE match includes $version: within its range when it has
 * one, else equal to the version it names — `*` and `-` naming every one.
 *
 * @param array<string, mixed> $match
 */
function nativeAdvisoryMatchIncludes(array $match, string $version): bool
{
    $named = explode(':', (string) $match['criteria'])[5] ?? '*';
    if (!nativeAdvisoryHasRange($match)) {
        return $named === '*' || $named === '-' || $named === $version;
    }
    if ($named !== '*' && $named !== '-') {
        return $named === $version;
    }

    $bounds = [
        'versionStartIncluding' => '>=',
        'versionStartExcluding' => '>',
        'versionEndIncluding' => '<=',
        'versionEndExcluding' => '<',
    ];
    foreach ($bounds as $key => $operator) {
        if (isset($match[$key]) && !version_compare($version, (string) $match[$key], $operator)) {
            return false;
        }
    }

    return true;
}

/** @param array<string, mixed> $cve */
function nativeAdvisoryNvdSummary(array $cve): string
{
    foreach ((array) ($cve['descriptions'] ?? []) as $description) {
        if (is_array($description) && ($description['lang'] ?? '') === 'en') {
            return (string) ($description['value'] ?? '');
        }
    }

    return '';
}

/**
 * What the Debian tracker says about each CVE of the source package, for
 * one upstream engine version.
 *
 *  - `not-affected`: Debian marks it so (fixed version `0`);
 *  - `fixed-before`: fixed in Debian at an upstream version below it;
 *  - `fixed-from`: fixed in Debian only at that upstream version or later;
 *  - `open`: unfixed in at least one Debian release.
 *
 * The newest release Debian tracks (unstable) is what counts when it is
 * listed: an older release still open only means nobody backported the fix.
 *
 * @param array<string, mixed> $package the tracker's entry for the source package
 * @return array<string, array{status: string, summary: string, fixed: ?string}>
 */
function nativeAdvisoryDebianVerdicts(array $package, string $version): array
{
    $verdicts = [];
    foreach ($package as $id => $entry) {
        if (!is_string($id) || !str_starts_with($id, 'CVE-') || !is_array($entry)) {
            continue;
        }
        $releases = nativeAdvisoryDebianRecords($entry);
        $considered = isset($releases['sid']) ? ['sid' => $releases['sid']] : $releases;

        $status = 'fixed-before';
        $fixed = null;
        foreach ($considered as $release) {
            if (!is_array($release)) {
                continue;
            }
            if (($release['status'] ?? '') !== 'resolved') {
                $status = 'open';
                break;
            }
            $fixedVersion = (string) ($release['fixed_version'] ?? '');
            if ($fixedVersion === '0') {
                $status = $status === 'fixed-before' ? 'not-affected' : $status;
                continue;
            }
            $upstream = nativeAdvisoryDebianUpstream($fixedVersion);
            $fixed = $fixedVersion;
            if ($upstream === null || version_compare($upstream, $version, '>=')) {
                $status = 'fixed-from';
            } elseif ($status === 'not-affected') {
                $status = 'fixed-before';
            }
        }
        if ($considered === []) {
            $status = 'open';
        }

        $verdicts[$id] = [
            'status' => $status,
            'summary' => (string) ($entry['description'] ?? ''),
            'fixed' => $fixed,
        ];
    }

    return $verdicts;
}

/**
 * The release records of one tracker entry that say something: an array
 * with a status. Anything else (`"sid": "unavailable"`) is not a record,
 * and a CVE left with none is judged open — never fixed by default.
 *
 * @param array<mixed> $entry
 * @return array<string, array<string, mixed>>
 */
function nativeAdvisoryDebianRecords(array $entry): array
{
    $records = [];
    foreach ((array) ($entry['releases'] ?? []) as $release => $record) {
        if (
            is_string($release) && is_array($record)
            && is_string($record['status'] ?? null) && $record['status'] !== ''
        ) {
            $records[$release] = $record;
        }
    }

    return $records;
}

/** The upstream part of a Debian version: `1:1.28.2+ds1-3` → `1.28.2`. */
function nativeAdvisoryDebianUpstream(string $debianVersion): ?string
{
    return preg_match('/^(?:\d+:)?(\d+(?:\.\d+)*)/', $debianVersion, $match) === 1 ? $match[1] : null;
}

/**
 * The CVEs that need a decision, with why — see the header.
 *
 * @param array<string, array{status: string, summary: string}> $nvd
 * @param array<string, array{status: string, summary: string, fixed: ?string}> $debian
 * @return array<string, array{reason: string, summary: string}>
 */
function nativeAdvisoryCandidates(array $nvd, array $debian): array
{
    $candidates = [];
    foreach (array_unique([...array_keys($nvd), ...array_keys($debian)]) as $id) {
        $upstream = $nvd[$id]['status'] ?? null;
        $tracker = $debian[$id]['status'] ?? null;
        $reason = null;
        if ($upstream === 'affected') {
            $reason = 'la NVD inclut cette version';
        } elseif ($upstream !== 'excluded' && $tracker === 'open') {
            $reason = 'ouverte au suivi Debian, sans plage NVD qui exclue cette version';
        } elseif ($upstream !== 'excluded' && $tracker === 'fixed-from') {
            $reason = 'corrigée chez Debian seulement à partir de ' . ($debian[$id]['fixed'] ?? '?')
                . ', sans plage NVD qui exclue cette version';
        }
        if ($reason !== null) {
            $candidates[$id] = [
                'reason' => $reason,
                'summary' => ($nvd[$id]['summary'] ?? '') !== ''
                    ? $nvd[$id]['summary']
                    : ($debian[$id]['summary'] ?? ''),
            ];
        }
    }
    ksort($candidates, SORT_NATURAL);

    return $candidates;
}

/**
 * The register, validated: each entry a verdict, the version reviewed and
 * the reason — and `fixed_in` for a `fixed` one.
 *
 * @return array<string, array{verdict: string, reviewed: string, reason: string, fixed_in?: string}>
 * @throws NativeAdvisoryUnverified when it is missing or malformed
 */
function nativeAdvisoryRegister(string $file): array
{
    $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($decoded) || !is_array($decoded['advisories'] ?? null)) {
        throw new NativeAdvisoryUnverified('the register ' . NATIVE_ADVISORY_REGISTER
            . ' is missing or has no `advisories` object');
    }

    $register = [];
    foreach ($decoded['advisories'] as $id => $entry) {
        $valid = is_string($id) && preg_match('/^CVE-\d{4}-\d+$/', $id) === 1 && is_array($entry)
            && in_array($entry['verdict'] ?? null, ['not-applicable', 'fixed'], true)
            && is_string($entry['reviewed'] ?? null) && preg_match('/^\d+\.\d+\.\d+$/', $entry['reviewed']) === 1
            && is_string($entry['reason'] ?? null) && trim($entry['reason']) !== ''
            && ($entry['verdict'] !== 'fixed'
                || (is_string($entry['fixed_in'] ?? null)
                    && preg_match('/^\d+\.\d+\.\d+$/', $entry['fixed_in']) === 1));
        if (!$valid) {
            throw new NativeAdvisoryUnverified('the register entry ' . (string) $id
                . ' needs a CVE id, a verdict (not-applicable or fixed), `reviewed` and `reason`'
                . ' — and `fixed_in` for fixed');
        }
        $register[$id] = $entry;
    }

    return $register;
}

/**
 * The candidates split by the register: those it settles for this version,
 * and those it does not — the findings.
 *
 * @param array<string, array{reason: string, summary: string}> $candidates
 * @param array<string, array{verdict: string, reviewed: string, reason: string, fixed_in?: string}> $register
 * @return array{settled: array<string, string>, findings: array<string, array{reason: string, summary: string}>}
 */
function nativeAdvisoryApplyRegister(array $candidates, array $register, string $version): array
{
    $settled = [];
    $findings = [];
    foreach ($candidates as $id => $candidate) {
        $entry = $register[$id] ?? null;
        if ($entry !== null && $entry['verdict'] === 'not-applicable') {
            // Settled, but said with the version it was analysed on: an
            // analysis made on another engine is named in the report, for
            // the maintainer to re-read, rather than silently carried over.
            $settled[$id] = $entry['reviewed'] === $version
                ? 'non applicable'
                : 'non applicable, analysée sur ' . $entry['reviewed'] . ' — à revoir';
        } elseif ($entry !== null && version_compare($version, (string) ($entry['fixed_in'] ?? ''), '>=')) {
            $settled[$id] = 'corrigée en ' . $entry['fixed_in'];
        } else {
            $findings[$id] = $candidate;
        }
    }

    return ['settled' => $settled, 'findings' => $findings];
}

/**
 * Every CVE page the NVD holds for the product.
 *
 * @param callable(string): ?string $fetch
 * @return list<array<string, mixed>>
 * @throws NativeAdvisoryUnverified
 */
function nativeAdvisoryNvdVulnerabilities(callable $fetch): array
{
    $vulnerabilities = [];
    $total = null;
    do {
        $body = $fetch(NATIVE_ADVISORY_NVD_URL . count($vulnerabilities));
        $page = $body === null ? null : json_decode($body, true);
        if (!is_array($page) || !is_int($page['totalResults'] ?? null) || !is_array($page['vulnerabilities'] ?? null)) {
            throw new NativeAdvisoryUnverified('the NVD did not answer (' . NATIVE_ADVISORY_NVD_URL . '…)');
        }
        $total ??= $page['totalResults'];
        if ($page['vulnerabilities'] === [] && count($vulnerabilities) < $total) {
            throw new NativeAdvisoryUnverified('the NVD announced ' . $total
                . ' CVEs and stopped at ' . count($vulnerabilities));
        }
        array_push($vulnerabilities, ...array_values($page['vulnerabilities']));
    } while (count($vulnerabilities) < $total);

    if ($vulnerabilities === []) {
        // MuPDF has had CVEs for fifteen years: none at all is an answer
        // that went wrong, not a clean product.
        throw new NativeAdvisoryUnverified('the NVD names no CVE at all for MuPDF — not trusted as a clean answer');
    }

    return $vulnerabilities;
}

/**
 * The tracker's entry for the source package.
 *
 * @param callable(string): ?string $fetch
 * @return array<string, mixed>
 * @throws NativeAdvisoryUnverified
 */
function nativeAdvisoryDebianPackage(callable $fetch): array
{
    $body = $fetch(NATIVE_ADVISORY_DEBIAN_URL);
    $tracker = $body === null ? null : json_decode($body, true);
    $package = is_array($tracker) ? ($tracker[NATIVE_ADVISORY_DEBIAN_PACKAGE] ?? null) : null;
    $usable = is_array($package) ? array_filter(
        $package,
        static fn (mixed $entry, mixed $id): bool => is_string($id) && str_starts_with($id, 'CVE-')
            && is_array($entry) && nativeAdvisoryDebianRecords($entry) !== [],
        ARRAY_FILTER_USE_BOTH
    ) : [];
    $cves = is_array($package) ? array_filter(
        $package,
        static fn (mixed $id): bool => is_string($id) && str_starts_with($id, 'CVE-'),
        ARRAY_FILTER_USE_KEY
    ) : [];
    if ($usable !== [] && count($usable) !== count($cves)) {
        // One CVE the tracker names but whose state it does not give is a
        // CVE this check would otherwise skip and call clean.
        throw new NativeAdvisoryUnverified('the Debian security tracker names '
            . implode(', ', array_keys(array_diff_key($cves, $usable))) . ' without a readable state');
    }
    if ($usable === []) {
        // An entry for the package with no CVE this script can judge
        // (`{"error": …}`) is no more an answer than none at all.
        throw new NativeAdvisoryUnverified('the Debian security tracker did not answer, or lists no CVE it tracks for '
            . NATIVE_ADVISORY_DEBIAN_PACKAGE . ' (' . NATIVE_ADVISORY_DEBIAN_URL . ')');
    }

    return $usable;
}

/**
 * The command itself, minus the process: what the console shows and the
 * exit code. nativeAdvisoryMain() is only the network and the streams.
 *
 * @param callable(string): ?string $fetch
 * @return array{exit: int, stdout: string, stderr: string}
 */
function nativeAdvisoryCommand(string $root, callable $fetch): array
{
    $library = INVENTORY_FETCHED_LIBRARIES[NATIVE_ADVISORY_LIBRARY];
    try {
        // Only the version the lock pins, as npm ci installed it: that is
        // the tarball build-artifact.sh downloads and ships, so a verdict
        // about another installation would be about another engine.
        $version = inventoryInstalledNativeEngine($root, $library);
        if ($version === null) {
            throw new NativeAdvisoryUnverified(
                'node_modules/' . $library['npm'] . ' is not the version package-lock.json pins,'
                . ' or names no engine version — run `npm ci` first'
            );
        }
        $register = nativeAdvisoryRegister($root . '/' . NATIVE_ADVISORY_REGISTER);
        $nvd = nativeAdvisoryNvdVerdicts(nativeAdvisoryNvdVulnerabilities($fetch), $version);
        $debian = nativeAdvisoryDebianVerdicts(nativeAdvisoryDebianPackage($fetch), $version);
    } catch (NativeAdvisoryUnverified $e) {
        return [
            'exit' => NATIVE_ADVISORY_UNVERIFIED,
            'stdout' => '',
            'stderr' => 'check-native-advisories: NOT VERIFIED — ' . $e->getMessage() . "\n",
        ];
    }

    $examined = count(array_unique([...array_keys($nvd), ...array_keys($debian)]));
    $result = nativeAdvisoryApplyRegister(nativeAdvisoryCandidates($nvd, $debian), $register, $version);

    if ($result['findings'] !== []) {
        $lines = ['check-native-advisories: MuPDF ' . $version . ' (the engine inside MuPDF.js) needs a decision on:'];
        foreach ($result['findings'] as $id => $finding) {
            $lines[] = '  ' . $id . ' — ' . $finding['reason'] . ' — ' . $finding['summary'];
        }
        $lines[] = 'Update MuPDF.js to a release that fixes them, or record the applicability analysis in '
            . NATIVE_ADVISORY_REGISTER . ' (SECURITY.md § MuPDF.js).';

        return ['exit' => NATIVE_ADVISORY_FOUND, 'stdout' => '', 'stderr' => implode("\n", $lines) . "\n"];
    }

    $settled = $result['settled'] === [] ? '' : ' ; écartées par le registre d\'applicabilité : '
        . implode(', ', array_map(
            static fn (string $id, string $why): string => $id . ' (' . $why . ')',
            array_keys($result['settled']),
            $result['settled']
        ));

    return [
        'exit' => NATIVE_ADVISORY_CLEAN,
        'stdout' => 'moteur natif MuPDF ' . $version . ' de MuPDF.js : ' . $examined
            . ' CVE examinées (NVD et suivi de sécurité Debian), aucune applicable' . $settled . ".\n",
        'stderr' => '',
    ];
}

/**
 * The body at a URL, or null. The NVD limits clients without a key to a
 * few requests a minute, so a refused request is tried once more.
 */
function nativeAdvisoryFetch(string $url): ?string
{
    $context = stream_context_create(['http' => [
        'timeout' => NATIVE_ADVISORY_TIMEOUT,
        'ignore_errors' => true,
        'header' => "User-Agent: ScoutMagic-release-gate\r\nAccept: application/json\r\n",
    ]]);
    for ($attempt = 0; $attempt < 2; $attempt++) {
        if ($attempt > 0) {
            sleep(10);
        }
        $http_response_header = [];
        $body = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match) === 1) {
                $status = (int) $match[1];
            }
        }
        if (is_string($body) && $body !== '' && $status >= 200 && $status < 300) {
            return $body;
        }
    }

    return null;
}

if (!defined('NATIVE_ADVISORY_CHECK_TEST')) {
    nativeAdvisoryMain($argv);
}

/**
 * @param list<string> $argv
 */
function nativeAdvisoryMain(array $argv): void
{
    if (PHP_SAPI !== 'cli') {
        fwrite(STDERR, "check-native-advisories.php is a CLI script.\n");
        exit(NATIVE_ADVISORY_UNVERIFIED);
    }
    // The Debian tracker decodes to about 650 MB.
    ini_set('memory_limit', '2G');

    $result = nativeAdvisoryCommand($argv[1] ?? dirname(__DIR__), 'nativeAdvisoryFetch');
    fwrite(STDOUT, $result['stdout']);
    fwrite(STDERR, $result['stderr']);
    exit($result['exit']);
}
