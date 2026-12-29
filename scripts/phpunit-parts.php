<?php

declare(strict_types=1);

/**
 * ScoutMagic — run the PHPUnit suite in parts, and put the parts back
 * together (issue #2224).
 *
 * CI splits PHPUnit over several jobs, as it already splits the browser
 * suite (scripts/e2e-merge-parts.sh): one database each, one runner each.
 * Usage:
 *
 *   split <part> <parts> <list-out>   Write the test files of part <part>
 *                                     of <parts> (1-based) to <list-out>,
 *                                     one per line, for PHPUnit's
 *                                     --test-files-file.
 *   merge <dir> <parts> <junit-out> [<clover-out>]
 *                                     Check that <dir> holds every part —
 *                                     <n>.files, <n>.xml and, when a Clover
 *                                     report is asked for, <n>.cov — and
 *                                     that together they ran each test file
 *                                     of the suite exactly once; then write
 *                                     one JUnit log, and one Clover report.
 *   timings <junit> [<out>]           Rewrite tests/phpunit-timings.json
 *                                     (or <out>) from a JUnit log (a run's
 *                                     phpunit-report.xml artifact).
 *
 * The list of test files is always PHPUnit's own (--list-test-files, read
 * from phpunit.xml): a suite added there is split with the others, and
 * there is no second list to keep in step with it.
 *
 * The timings only decide the balance, never what runs: a file they do
 * not know weighs the median, a file they name that is gone is ignored. A
 * stale file makes one part longer than the others, nothing worse.
 *
 * Nothing in merge is best-effort: a report made of some of the parts
 * reads exactly like a complete one, so a missing or repeated file fails.
 */

const PHPUNIT_PARTS_TIMINGS = 'tests/phpunit-timings.json';

// Defined by tests/Core/System/PhpunitPartsTest.php before it requires this
// file: the pure helpers below are tested, the dispatcher must not run.
if (!defined('PHPUNIT_PARTS_TEST')) {
    exit(phpunitPartsMain($argv));
}

/**
 * @param list<string> $argv
 */
function phpunitPartsMain(array $argv): int
{
    $root = dirname(__DIR__);
    chdir($root);

    switch ($argv[1] ?? '') {
        case 'split':
            $part = (int) ($argv[2] ?? 0);
            $parts = (int) ($argv[3] ?? 0);
            $out = (string) ($argv[4] ?? '');
            if ($parts < 1 || $part < 1 || $part > $parts || $out === '') {
                phpunitPartsError("Usage: phpunit-parts.php split <part> <parts> <list-out>\n");

                return 1;
            }
            $files = phpunitPartsSuiteFiles($root);
            $assigned = phpunitPartsSplit($files, phpunitPartsReadTimings($root), $parts)[$part - 1];
            if (!phpunitPartsWrite($out, implode("\n", $assigned) . "\n")) {
                return 1;
            }
            printf(
                "PHPUnit part %d/%d: %d of the suite's %d test files.\n",
                $part,
                $parts,
                count($assigned),
                count($files)
            );

            return 0;

        case 'merge':
            $dir = (string) ($argv[2] ?? '');
            $parts = (int) ($argv[3] ?? 0);
            $junit = (string) ($argv[4] ?? '');
            $clover = (string) ($argv[5] ?? '');
            if (!is_dir($dir) || $parts < 1 || $junit === '') {
                phpunitPartsError("Usage: phpunit-parts.php merge <dir> <parts> <junit-out> [<clover-out>]\n");

                return 1;
            }

            return phpunitPartsMerge($root, $dir, $parts, $junit, $clover);

        case 'timings':
            $junit = (string) ($argv[2] ?? '');
            $out = (string) ($argv[3] ?? PHPUNIT_PARTS_TIMINGS);
            if (!is_file($junit)) {
                phpunitPartsError("Usage: phpunit-parts.php timings <junit.xml> [<out>]\n");

                return 1;
            }
            $timings = phpunitPartsTimingsFromJunit((string) file_get_contents($junit), $root);
            $json = json_encode($timings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (!phpunitPartsWrite($out, $json . "\n")) {
                return 1;
            }
            printf("%d test files timed into %s.\n", count($timings), $out);

            return 0;

        default:
            phpunitPartsError("Usage: phpunit-parts.php split|merge|timings — see this file's header.\n");

            return 1;
    }
}

/**
 * A refusal, on the error stream — or, under the tests that define
 * PHPUNIT_PARTS_TEST, on the output they assert.
 */
function phpunitPartsError(string $message): void
{
    if (defined('PHPUNIT_PARTS_TEST')) {
        echo $message;

        return;
    }
    fwrite(STDERR, $message);
}

/**
 * Writes an output, or says it could not: a report the next step reads
 * must never be announced when it was not written.
 */
function phpunitPartsWrite(string $path, string $content): bool
{
    if (@file_put_contents($path, $content) === false) {
        phpunitPartsError("ERROR: could not write {$path}.\n");

        return false;
    }

    return true;
}

/**
 * The suite's test files as PHPUnit itself lists them from phpunit.xml,
 * relative to the repository, sorted.
 *
 * @return list<string>
 */
function phpunitPartsSuiteFiles(string $root): array
{
    exec(escapeshellarg(PHP_BINARY) . ' vendor/bin/phpunit --list-test-files 2>&1', $output, $status);
    if ($status !== 0) {
        throw new RuntimeException("phpunit --list-test-files failed:\n" . implode("\n", $output));
    }
    $files = phpunitPartsParseFileList($output, $root);
    if ($files === []) {
        throw new RuntimeException('phpunit --list-test-files listed no test file.');
    }

    return $files;
}

/**
 * @param list<string> $output the lines of `phpunit --list-test-files`
 * @return list<string>
 */
function phpunitPartsParseFileList(array $output, string $root): array
{
    $files = [];
    foreach ($output as $line) {
        if (preg_match('/^ - (.+\.php)$/', $line, $match) !== 1) {
            continue;
        }
        $files[] = phpunitPartsRelative($match[1], $root);
    }
    $files = array_values(array_unique($files));
    sort($files, SORT_STRING);

    return $files;
}

function phpunitPartsRelative(string $path, string $root): string
{
    $prefix = rtrim($root, '/') . '/';

    return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
}

/**
 * @return array<string, float>
 */
function phpunitPartsReadTimings(string $root): array
{
    $path = $root . '/' . PHPUNIT_PARTS_TIMINGS;
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $timings = [];
    foreach (is_array($decoded) ? $decoded : [] as $file => $seconds) {
        if (is_string($file) && (is_int($seconds) || is_float($seconds))) {
            $timings[$file] = (float) $seconds;
        }
    }

    return $timings;
}

/**
 * Longest first, each to the part with the least time so far; ties go to
 * the lower part, and files of equal weight are taken in path order, so
 * every job computes the same split from the same inputs.
 *
 * @param list<string> $files
 * @param array<string, float> $timings
 * @return list<list<string>> the files of each part, sorted
 */
function phpunitPartsSplit(array $files, array $timings, int $parts): array
{
    $known = array_values(array_intersect_key($timings, array_flip($files)));
    sort($known);
    $median = $known === [] ? 1.0 : $known[intdiv(count($known), 2)];

    $weighted = [];
    foreach ($files as $file) {
        $weighted[] = [$file, $timings[$file] ?? $median];
    }
    usort($weighted, static fn (array $a, array $b): int => [$b[1], $a[0]] <=> [$a[1], $b[0]]);

    $loads = array_fill(0, $parts, 0.0);
    $assigned = array_fill(0, $parts, []);
    foreach ($weighted as [$file, $seconds]) {
        $lightest = array_keys($loads, min($loads), true)[0];
        $assigned[$lightest][] = $file;
        $loads[$lightest] += $seconds;
    }
    foreach ($assigned as $index => $list) {
        sort($list, SORT_STRING);
        $assigned[$index] = $list;
    }

    return $assigned;
}

/**
 * Seconds per test file, summed over its test cases, rounded to the tenth.
 *
 * @return array<string, float>
 */
function phpunitPartsTimingsFromJunit(string $xml, string $root): array
{
    $document = new DOMDocument();
    if (!@$document->loadXML($xml)) {
        throw new RuntimeException('The JUnit log is not readable XML.');
    }
    $timings = [];
    foreach ($document->getElementsByTagName('testcase') as $case) {
        // A test inherited from a parent class or a trait names the
        // parent's file; the class's own suite names the file that ran.
        $suite = $case->parentNode;
        while ($suite instanceof DOMElement && !$suite->hasAttribute('file')) {
            $suite = $suite->parentNode;
        }
        $path = $suite instanceof DOMElement ? $suite->getAttribute('file') : $case->getAttribute('file');
        // A CI log names the runner's checkout: what follows its tests/
        // is the same path here.
        $file = phpunitPartsRelative($path, $root);
        $at = strpos($file, '/tests/');
        if ($at !== false && !str_starts_with($file, 'tests/')) {
            $file = substr($file, $at + 1);
        }
        if ($file === '') {
            continue;
        }
        $timings[$file] = ($timings[$file] ?? 0.0) + (float) $case->getAttribute('time');
    }
    ksort($timings, SORT_STRING);

    return array_map(static fn (float $seconds): float => round($seconds, 1), $timings);
}

/**
 * What is wrong with the parts' lists against the suite: a file no part
 * ran, a file two parts ran, a file the suite does not have.
 *
 * @param array<int, list<string>> $lists the files each part ran, by part
 * @param list<string> $suite
 * @return list<string> the problems, empty when the parts are the suite
 */
function phpunitPartsProblems(array $lists, array $suite): array
{
    $seen = [];
    $problems = [];
    foreach ($lists as $part => $files) {
        foreach ($files as $file) {
            if (isset($seen[$file])) {
                $problems[] = "{$file} ran in part {$seen[$file]} and again in part {$part}";
            }
            $seen[$file] ??= $part;
        }
    }
    foreach (array_diff($suite, array_keys($seen)) as $file) {
        $problems[] = "{$file} ran in no part";
    }
    foreach (array_diff(array_keys($seen), $suite) as $file) {
        $problems[] = "{$file} ran in a part but is not in the suite";
    }

    return $problems;
}

/**
 * One <testsuites> holding every part's suites, with the totals summed:
 * what SonarQube and the evidence pack read is one file, as before.
 *
 * @param list<string> $logs the parts' JUnit logs
 * @return array{xml: string, tests: int, assertions: int, failures: int, errors: int}
 */
function phpunitPartsMergeJunit(array $logs): array
{
    $merged = new DOMDocument('1.0', 'UTF-8');
    $merged->formatOutput = false;
    $root = $merged->createElement('testsuites');
    $merged->appendChild($root);
    $totals = ['tests' => 0, 'assertions' => 0, 'failures' => 0, 'errors' => 0, 'skipped' => 0];
    $time = 0.0;

    foreach ($logs as $log) {
        $document = new DOMDocument();
        if (!@$document->loadXML($log)) {
            throw new RuntimeException('A part left a JUnit log that is not readable XML.');
        }
        $suites = $document->documentElement;
        if ($suites === null || $suites->nodeName !== 'testsuites') {
            throw new RuntimeException('A part left a JUnit log without <testsuites>.');
        }
        foreach (iterator_to_array($suites->childNodes) as $child) {
            if (!$child instanceof DOMElement || $child->nodeName !== 'testsuite') {
                continue;
            }
            foreach (array_keys($totals) as $key) {
                $totals[$key] += (int) $child->getAttribute($key);
            }
            $time += (float) $child->getAttribute('time');
            $root->appendChild($merged->importNode($child, true));
        }
    }

    foreach ($totals as $key => $value) {
        $root->setAttribute($key, (string) $value);
    }
    $root->setAttribute('time', sprintf('%.6F', $time));

    return [
        'xml' => (string) $merged->saveXML(),
        'tests' => $totals['tests'],
        'assertions' => $totals['assertions'],
        'failures' => $totals['failures'],
        'errors' => $totals['errors'],
    ];
}

/**
 * Each part's log must hold a test of every file the part was given and
 * of no other: a list proves what was asked, only the log what ran. A log
 * copied over another part's, or a part that ran nothing, fails here.
 *
 * @param array<int, list<string>> $lists
 * @param list<string>             $logs  in the same order as $lists
 *
 * @return list<string>
 */
function phpunitPartsUnrun(array $lists, array $logs, string $root): array
{
    $problems = [];
    foreach (array_values($lists) as $index => $assigned) {
        $part = array_keys($lists)[$index];
        $ran = array_keys(phpunitPartsTimingsFromJunit($logs[$index] ?? '', $root));
        foreach (array_diff($assigned, $ran) as $file) {
            $problems[] = "{$file} was given to part {$part} and no test of it ran there";
        }
        foreach (array_diff($ran, $assigned) as $file) {
            $problems[] = "{$file} ran in part {$part} but was not given to it";
        }
    }

    return $problems;
}

/**
 * @param list<string>|null $suite the suite's test files; PHPUnit's own
 *                                 list when null, as in CI
 */
function phpunitPartsMerge(
    string $root,
    string $dir,
    int $parts,
    string $junitOut,
    string $cloverOut,
    ?array $suite = null
): int {
    $lists = [];
    $logs = [];
    $coverage = [];
    $missing = [];
    for ($part = 1; $part <= $parts; $part++) {
        foreach (['files', 'xml'] + ($cloverOut !== '' ? [2 => 'cov'] : []) as $extension) {
            if (!is_file("{$dir}/{$part}.{$extension}")) {
                $missing[] = "{$part}.{$extension}";
            }
        }
        if ($missing !== []) {
            continue;
        }
        $lists[$part] = array_values(array_filter(
            array_map('trim', file("{$dir}/{$part}.files") ?: []),
            static fn (string $line): bool => $line !== ''
        ));
        $logs[] = (string) file_get_contents("{$dir}/{$part}.xml");
        $coverage[] = "{$dir}/{$part}.cov";
    }
    if ($missing !== []) {
        phpunitPartsError('ERROR: parts missing from ' . $dir . ': ' . implode(', ', $missing) . "\n");

        return 1;
    }

    $problems = phpunitPartsProblems($lists, $suite ?? phpunitPartsSuiteFiles($root));
    if ($problems !== []) {
        phpunitPartsError("ERROR: the parts are not the suite:\n  " . implode("\n  ", $problems) . "\n");

        return 1;
    }

    $problems = phpunitPartsUnrun($lists, $logs, $root);
    if ($problems !== []) {
        phpunitPartsError("ERROR: the logs are not the parts:\n  " . implode("\n  ", $problems) . "\n");

        return 1;
    }

    $junit = phpunitPartsMergeJunit($logs);
    if (!phpunitPartsWrite($junitOut, $junit['xml'])) {
        return 1;
    }
    printf(
        "PHPUnit: %d parts, %d test files, %d tests and %d assertions in %s.\n",
        $parts,
        array_sum(array_map('count', $lists)),
        $junit['tests'],
        $junit['assertions'],
        $junitOut
    );
    if ($junit['tests'] === 0) {
        phpunitPartsError("ERROR: the parts ran no test.\n");

        return 1;
    }

    if ($cloverOut !== '') {
        require_once $root . '/vendor/autoload.php';
        SebastianBergmann\CodeCoverage\Report\Facade::fromSerializedData(
            (new SebastianBergmann\CodeCoverage\Serialization\Merger())->merge($coverage)
        )->renderClover($cloverOut);
        printf("PHPUnit coverage: %d parts merged into %s.\n", $parts, $cloverOut);
    }

    return 0;
}
