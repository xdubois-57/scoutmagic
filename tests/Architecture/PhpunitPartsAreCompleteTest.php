<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * PHPUnit runs in parts in CI (issue #2224), and the number of parts is
 * written in several places of checks.yml: each matrix, each `split`, each
 * `merge`, each job name. Change one and not the others and every job is
 * green while part of the suite never ran — or, if the merge counts fewer
 * parts than ran, the report checks the wrong thing. scripts/phpunit-parts.php
 * fails a merge that is not the whole suite; this keeps the places that
 * feed it saying the same number.
 */
final class PhpunitPartsAreCompleteTest extends TestCase
{
    private const WORKFLOW = '.github/workflows/checks.yml';

    private static function job(string $id): string
    {
        $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/' . self::WORKFLOW);
        $start = strpos($workflow, "\n  {$id}:\n");
        self::assertNotFalse($start, self::WORKFLOW . " has no job {$id}");
        $next = preg_match('/\n  [a-z0-9-]+:\n/', $workflow, $match, PREG_OFFSET_CAPTURE, $start + 1);

        return $next === 1 ? substr($workflow, $start, $match[0][1] - $start) : substr($workflow, $start);
    }

    /** @return list<int> */
    private static function parts(string $job): array
    {
        $matched = preg_match('/\n        part: \[([0-9, ]+)\]\n/', $job, $match);
        self::assertSame(1, $matched, 'no list of parts in the matrix');

        return array_map('intval', explode(',', $match[1]));
    }

    /**
     * @return array<string, array{run: string, report: string, prefix: string}>
     */
    public static function suites(): array
    {
        return [
            'MySQL 8, with coverage' => ['run' => 'test', 'report' => 'test-report', 'prefix' => 'phpunit-part'],
            'MariaDB 10.11' => [
                'run' => 'database-mariadb',
                'report' => 'database-mariadb-report',
                'prefix' => 'mariadb-part',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('suites')]
    public function testEveryPartRunsAndTheReportCountsThemAll(string $run, string $report, string $prefix): void
    {
        $runJob = self::job($run);
        $reportJob = self::job($report);
        $parts = self::parts($runJob);
        $count = count($parts);

        $this->assertGreaterThan(1, $count);
        $this->assertSame(range(1, $count), $parts, "{$run} does not run the parts 1 to {$count} once each");
        $this->assertStringContainsString("{$run} (\${{ matrix.", $runJob);
        $this->assertStringContainsString(
            "\${{ matrix.part }}/{$count})",
            $runJob,
            "the name of {$run} says another number of parts"
        );
        $this->assertStringContainsString(
            "php scripts/phpunit-parts.php split \"\${PART}\" {$count} \"{$prefix}/\${PART}.files\"",
            $runJob,
            "{$run} splits the suite into another number of parts"
        );
        $this->assertStringContainsString("--test-files-file \"{$prefix}/\${PART}.files\"", $runJob);
        $this->assertStringContainsString("--log-junit \"{$prefix}/\${PART}.xml\"", $runJob);
        $this->assertStringContainsString('if-no-files-found: error', $runJob);
        $this->assertStringContainsString('fail-fast: false', $runJob, 'a red part would cancel the others');

        $this->assertStringContainsString("needs: [{$run}]", $reportJob);
        $this->assertMatchesRegularExpression(
            "/php scripts\\/phpunit-parts\\.php merge [a-z-]+ {$count} /",
            $reportJob,
            "{$report} merges another number of parts than {$run} runs"
        );
    }

    public function testTheCoverageSonarQubeReadsIsTheMergeOfEveryPart(): void
    {
        $this->assertStringContainsString('--coverage-php "phpunit-part/${PART}.cov"', self::job('test'));
        $this->assertStringContainsString(
            'php scripts/phpunit-parts.php merge phpunit-parts 4 phpunit-report.xml coverage.xml',
            self::job('test-report')
        );
        $this->assertStringContainsString('name: phpunit-reports', self::job('test-report'));
        $this->assertStringContainsString('needs: [test-report, javascript-tests, e2e-report]', self::job('sonarqube'));
    }

    public function testBothEnginesRunOnBothRunnerImagesInEveryPart(): void
    {
        $this->assertStringContainsString('os: [ubuntu-24.04, ubuntu-26.04]', self::job('database-mariadb'));
        $this->assertStringContainsString('os: [ubuntu-24.04, ubuntu-26.04]', self::job('database-mariadb-report'));
        $report = self::job('database-mariadb-report');
        $this->assertStringContainsString('pattern: mariadb-part-${{ matrix.os }}-*', $report);
        $this->assertStringContainsString(
            'name: mariadb-part-${{ matrix.os }}-${{ matrix.part }}',
            self::job('database-mariadb')
        );
    }

    /**
     * One pass, in parallel, and still red on an error (issue #2224): the
     * check it replaced started one PHP per file twice over.
     */
    public function testThePhpSyntaxCheckIsOneParallelPassThatFails(): void
    {
        $static = self::job('php-static');

        $this->assertStringContainsString("xargs -0 -n 64 -P \"\$(nproc)\" php -l", $static);
        $this->assertStringContainsString('exit 1', $static);
        $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/' . self::WORKFLOW);
        $this->assertStringNotContainsString('-exec php -l', $workflow);
        $this->assertStringContainsString('vendor/bin/phpstan analyse --memory-limit=1G', $static);
        $this->assertStringNotContainsString('phpstan', self::job('test'), 'PHPStan is back on the longest path');
    }
}
