<?php

declare(strict_types=1);

namespace Tests\Core\System;

use PHPUnit\Framework\TestCase;

/**
 * scripts/phpunit-parts.php (issue #2224): CI runs PHPUnit in parts, and
 * the one guarantee that makes a split worth having is that the parts are
 * the suite — every test file once, none twice, none forgotten.
 */
final class PhpunitPartsTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpunit-parts-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function writePart(int $part, string $file, int $tests): void
    {
        file_put_contents("{$this->dir}/{$part}.files", $file . "\n\n");
        file_put_contents("{$this->dir}/{$part}.xml", sprintf(
            '<?xml version="1.0"?><testsuites><testsuite name="p%d" tests="%d" assertions="%d" errors="0" '
            . 'failures="0" skipped="0" time="1"><testcase name="t" file="%s" time="1"/></testsuite></testsuites>',
            $part,
            $tests,
            $tests * 2,
            $file
        ));
    }

    public static function setUpBeforeClass(): void
    {
        if (!defined('PHPUNIT_PARTS_TEST')) {
            define('PHPUNIT_PARTS_TEST', true);
        }
        require_once dirname(__DIR__, 3) . '/scripts/phpunit-parts.php';
    }

    /** @return list<string> */
    private static function files(int $count): array
    {
        return array_map(static fn (int $i): string => sprintf('tests/Core/F%03dTest.php', $i), range(1, $count));
    }

    public function testEveryFileGoesToExactlyOnePart(): void
    {
        $files = self::files(101);
        $timings = [];
        foreach ($files as $index => $file) {
            $timings[$file] = (float) (($index * 37) % 23);
        }

        foreach ([1, 2, 4, 7] as $parts) {
            $split = phpunitPartsSplit($files, $timings, $parts);

            $this->assertCount($parts, $split);
            $all = array_merge(...$split);
            sort($all);
            $this->assertSame($files, $all, "{$parts} parts do not hold the suite exactly once");
            $this->assertSame([], phpunitPartsProblems(array_combine(range(1, $parts), $split), $files));
        }
    }

    public function testTheSplitIsTheSameWhereverItIsComputed(): void
    {
        $files = self::files(40);
        $timings = array_fill_keys($files, 3.0);

        $this->assertSame(
            phpunitPartsSplit($files, $timings, 4),
            phpunitPartsSplit(array_reverse($files), $timings, 4),
            'two jobs listing the files in another order would run another split'
        );
    }

    public function testThePartsAreBalancedByTimeNotByCount(): void
    {
        $files = self::files(9);
        $timings = array_fill_keys($files, 1.0);
        $timings[$files[0]] = 8.0;

        [$heavy, $light] = phpunitPartsSplit($files, $timings, 2);

        $this->assertSame([$files[0]], $heavy, 'the slow file is a part on its own');
        $this->assertCount(8, $light);
    }

    public function testAFileTheTimingsDoNotKnowWeighsTheMedian(): void
    {
        $files = ['tests/ATest.php', 'tests/BTest.php', 'tests/CTest.php', 'tests/UnknownTest.php'];
        $timings = [
            'tests/ATest.php' => 10.0,
            'tests/BTest.php' => 10.0,
            'tests/CTest.php' => 1.0,
            'tests/Gone/OldTest.php' => 500.0,
        ];

        // The median of the known files is 10: the unknown one is as heavy
        // as A and B, and the light C goes to the other part. Weighed at
        // nothing, it would have followed C instead.
        $this->assertSame(
            [['tests/ATest.php', 'tests/UnknownTest.php'], ['tests/BTest.php', 'tests/CTest.php']],
            phpunitPartsSplit($files, $timings, 2)
        );
    }

    public function testAMissingARepeatedAndAForeignFileAreAllReported(): void
    {
        $suite = self::files(3);

        $problems = phpunitPartsProblems([
            1 => [$suite[0], $suite[1]],
            2 => [$suite[1], 'tests/Elsewhere/OtherTest.php'],
        ], $suite);

        $this->assertSame([
            "{$suite[1]} ran in part 1 and again in part 2",
            "{$suite[2]} ran in no part",
            'tests/Elsewhere/OtherTest.php ran in a part but is not in the suite',
        ], $problems);
    }

    public function testTheFileListIsReadFromPhpunitsOwnOutput(): void
    {
        $output = [
            'PHPUnit 13.5.4 by Sebastian Bergmann and contributors.',
            '',
            'Available test files:',
            ' - /repo/tests/Modules/BTest.php',
            ' - /repo/tests/Core/ATest.php',
            ' - /repo/tests/Core/ATest.php',
        ];

        $this->assertSame(
            ['tests/Core/ATest.php', 'tests/Modules/BTest.php'],
            phpunitPartsParseFileList($output, '/repo')
        );
    }

    public function testTheSuiteListIsTheConfigurationsWholeList(): void
    {
        $files = phpunitPartsSuiteFiles(dirname(__DIR__, 3));

        $this->assertContains('tests/Core/System/PhpunitPartsTest.php', $files);
        $suites = ['Core', 'Modules', 'Bootstrap', 'Security', 'Integration', 'Architecture'];
        foreach (array_map(static fn (string $name): string => "tests/{$name}/", $suites) as $suite) {
            $this->assertNotEmpty(
                array_filter($files, static fn (string $file): bool => str_starts_with($file, $suite)),
                "no test file of {$suite} is split"
            );
        }
    }

    public function testTimingsAreReadFromACiLogWhateverItsCheckout(): void
    {
        $junit = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites>
              <testsuite name="all" tests="3">
                <testcase name="a" file="/home/runner/work/scoutmagic/scoutmagic/tests/Core/ATest.php" time="1.24"/>
                <testcase name="b" file="/home/runner/work/scoutmagic/scoutmagic/tests/Core/ATest.php" time="0.5"/>
                <testcase name="c" file="/elsewhere/tests/Modules/BTest.php" time="2"/>
              </testsuite>
            </testsuites>
            XML;

        $this->assertSame(
            ['tests/Core/ATest.php' => 1.7, 'tests/Modules/BTest.php' => 2.0],
            phpunitPartsTimingsFromJunit($junit, '/repo')
        );
    }

    public function testAnInheritedTestCountsForTheClassThatRanIt(): void
    {
        $junit = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites>
              <testsuite name="Tests\Core\AOnMysqlTest" file="/ci/tests/Core/AOnMysqlTest.php" tests="1">
                <testcase name="a" file="/ci/tests/Core/ATest.php" time="3"/>
              </testsuite>
            </testsuites>
            XML;

        $this->assertSame(['tests/Core/AOnMysqlTest.php' => 3.0], phpunitPartsTimingsFromJunit($junit, '/repo'));
    }

    public function testTheMergedLogIsOneRunWithTheTotalsSummed(): void
    {
        $part = static fn (string $name, int $tests, int $assertions, int $failures): string => <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites>
              <testsuite name="{$name}" tests="{$tests}" assertions="{$assertions}" errors="0"
                failures="{$failures}" skipped="1" time="1.5">
                <testcase name="x" time="1.5"/>
              </testsuite>
            </testsuites>
            XML;

        $merged = phpunitPartsMergeJunit([$part('one', 10, 30, 0), $part('two', 5, 7, 1)]);

        $this->assertSame(
            [15, 37, 1, 0],
            [$merged['tests'], $merged['assertions'], $merged['failures'], $merged['errors']]
        );
        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($merged['xml']));
        $root = $document->documentElement;
        $this->assertNotNull($root);
        $this->assertSame('testsuites', $root->nodeName);
        $this->assertSame('15', $root->getAttribute('tests'));
        $this->assertSame('2', $root->getAttribute('skipped'));
        $this->assertSame(2, $document->getElementsByTagName('testsuite')->length);
        $this->assertSame(2, $document->getElementsByTagName('testcase')->length);
    }

    public function testALogThatIsNotJunitIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        phpunitPartsMergeJunit(['<?xml version="1.0"?><report/>']);
    }

    public function testTheMergeWritesOneLogWhenThePartsAreTheSuite(): void
    {
        $this->writePart(1, 'tests/ATest.php', 3);
        $this->writePart(2, 'tests/BTest.php', 4);

        $this->expectOutputRegex('/2 parts, 2 test files, 7 tests and 14 assertions/');
        $status = phpunitPartsMerge(
            dirname(__DIR__, 3),
            $this->dir,
            2,
            $this->dir . '/merged.xml',
            '',
            ['tests/ATest.php', 'tests/BTest.php']
        );

        $this->assertSame(0, $status);
        $this->assertStringContainsString('tests="7"', (string) file_get_contents($this->dir . '/merged.xml'));
    }

    public function testTheMergeRefusesAMissingPartOrAFileNoPartRan(): void
    {
        $this->writePart(1, 'tests/ATest.php', 3);
        $suite = ['tests/ATest.php', 'tests/BTest.php'];
        $root = dirname(__DIR__, 3);

        $this->expectOutputRegex(
            '/parts missing from .*: 2\.files, 2\.xml\n'
            . '.*tests\/BTest\.php ran in no part\n'
            . '.*parts missing from .*: 1\.cov\n$/s'
        );
        $merged = $this->dir . '/merged.xml';
        $this->assertSame(1, phpunitPartsMerge($root, $this->dir, 2, $merged, '', $suite), 'part 2 is missing');
        $this->assertSame(1, phpunitPartsMerge($root, $this->dir, 1, $merged, '', $suite), 'BTest ran nowhere');
        $this->assertSame(
            1,
            phpunitPartsMerge($root, $this->dir, 1, $merged, $this->dir . '/clover.xml', ['tests/ATest.php']),
            'a coverage report is asked for and the part left none'
        );
        $this->assertFileDoesNotExist($this->dir . '/merged.xml');
    }

    public function testTheMergeRefusesALogThatIsNotWhatItsPartRan(): void
    {
        $this->writePart(1, 'tests/ATest.php', 3);
        $this->writePart(2, 'tests/BTest.php', 4);
        copy($this->dir . '/1.xml', $this->dir . '/2.xml');
        $suite = ['tests/ATest.php', 'tests/BTest.php'];
        $root = dirname(__DIR__, 3);

        $this->expectOutputString(
            "ERROR: the logs are not the parts:\n"
            . "  tests/BTest.php was given to part 2 and no test of it ran there\n"
            . "  tests/ATest.php ran in part 2 but was not given to it\n"
            . "ERROR: the logs are not the parts:\n"
            . "  tests/BTest.php was given to part 2 and no test of it ran there\n"
        );
        $this->assertSame(1, phpunitPartsMerge($root, $this->dir, 2, $this->dir . '/merged.xml', '', $suite));
        file_put_contents($this->dir . '/2.xml', '<?xml version="1.0"?><testsuites/>');
        $this->assertSame(1, phpunitPartsMerge($root, $this->dir, 2, $this->dir . '/merged.xml', '', $suite));
        $this->assertFileDoesNotExist($this->dir . '/merged.xml');
    }

    public function testAnOutputThatCannotBeWrittenIsAFailure(): void
    {
        $this->writePart(1, 'tests/ATest.php', 3);
        $nowhere = $this->dir . '/no-such-directory/out';
        $cwd = (string) getcwd();

        $this->expectOutputString(
            "ERROR: could not write {$nowhere}.xml.\nERROR: could not write {$nowhere}.files.\n"
        );
        $merge = phpunitPartsMerge(dirname(__DIR__, 3), $this->dir, 1, $nowhere . '.xml', '', ['tests/ATest.php']);
        try {
            $split = phpunitPartsMain(['phpunit-parts.php', 'split', '1', '1', $nowhere . '.files']);
        } finally {
            chdir($cwd);
        }

        $this->assertSame([1, 1], [$merge, $split]);
    }

    public function testTheMergeRefusesPartsThatRanNoTest(): void
    {
        $this->writePart(1, 'tests/ATest.php', 0);

        $this->expectOutputRegex('/0 tests and 0 assertions.*\nERROR: the parts ran no test\.\n$/s');
        $this->assertSame(
            1,
            phpunitPartsMerge(dirname(__DIR__, 3), $this->dir, 1, $this->dir . '/merged.xml', '', ['tests/ATest.php'])
        );
    }

    /**
     * @return array<string, array{0: list<string>, 1: string}>
     */
    public static function badCommands(): array
    {
        $none = 'split|merge|timings — see this file\'s header.';
        $split = 'split <part> <parts> <list-out>';
        $merge = 'merge <dir> <parts> <junit-out> [<clover-out>]';

        return [
            'no command' => [['phpunit-parts.php'], $none],
            'an unknown command' => [['phpunit-parts.php', 'shuffle'], $none],
            'a part past the last' => [['phpunit-parts.php', 'split', '5', '4', 'out.files'], $split],
            'no part at all' => [['phpunit-parts.php', 'split', '0', '4', 'out.files'], $split],
            'split without a list' => [['phpunit-parts.php', 'split', '1', '4'], $split],
            'merge without a directory' => [['phpunit-parts.php', 'merge', '/nowhere', '4', 'out.xml'], $merge],
            'merge without parts' => [['phpunit-parts.php', 'merge', '.', '0', 'out.xml'], $merge],
            'timings without a log' => [
                ['phpunit-parts.php', 'timings', '/nowhere.xml'],
                'timings <junit.xml> [<out>]',
            ],
        ];
    }

    /**
     * @param list<string> $argv
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badCommands')]
    public function testAWrongCommandLineIsRefused(array $argv, string $usage): void
    {
        $this->expectOutputString("Usage: phpunit-parts.php {$usage}\n");
        $cwd = (string) getcwd();
        try {
            $this->assertSame(1, phpunitPartsMain($argv));
        } finally {
            chdir($cwd);
        }
    }

    public function testTheCommandsSplitAndTimeTheSuite(): void
    {
        $cwd = (string) getcwd();
        $junit = $this->dir . '/report.xml';
        file_put_contents(
            $junit,
            '<?xml version="1.0"?><testsuites><testsuite name="s"><testcase name="t" '
            . 'file="/ci/checkout/tests/Core/ATest.php" time="2.25"/></testsuite></testsuites>'
        );

        $this->expectOutputRegex('/PHPUnit part 2\/2: \d+ of the suite\'s \d+ test files\.\n1 test files timed/');
        try {
            $this->assertSame(0, phpunitPartsMain(['phpunit-parts.php', 'split', '2', '2', $this->dir . '/2.files']));
            $timings = ['phpunit-parts.php', 'timings', $junit, $this->dir . '/timings.json'];
            $this->assertSame(0, phpunitPartsMain($timings));
        } finally {
            chdir($cwd);
        }

        $this->assertGreaterThan(100, count(file($this->dir . '/2.files') ?: []));
        $this->assertSame(
            ['tests/Core/ATest.php' => 2.3],
            json_decode((string) file_get_contents($this->dir . '/timings.json'), true)
        );
    }

    /**
     * The committed timings are what balances CI. A file that is not JSON
     * would fall back to one part holding everything heavy.
     */
    public function testTheCommittedTimingsAreReadable(): void
    {
        $timings = phpunitPartsReadTimings(dirname(__DIR__, 3));

        $this->assertGreaterThan(1000, count($timings));
        $this->assertArrayHasKey('tests/Core/Maintenance/Task/RestoreBackupRoundTripTest.php', $timings);
    }
}
