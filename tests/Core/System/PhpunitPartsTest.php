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
        foreach (['tests/Core/', 'tests/Modules/', 'tests/Bootstrap/', 'tests/Security/', 'tests/Integration/', 'tests/Architecture/'] as $suite) {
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

    public function testTheMergedLogIsOneRunWithTheTotalsSummed(): void
    {
        $part = static fn (string $name, int $tests, int $assertions, int $failures): string => <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites>
              <testsuite name="{$name}" tests="{$tests}" assertions="{$assertions}" errors="0" failures="{$failures}" skipped="1" time="1.5">
                <testcase name="x" time="1.5"/>
              </testsuite>
            </testsuites>
            XML;

        $merged = phpunitPartsMergeJunit([$part('one', 10, 30, 0), $part('two', 5, 7, 1)]);

        $this->assertSame([15, 37, 1, 0], [$merged['tests'], $merged['assertions'], $merged['failures'], $merged['errors']]);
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
