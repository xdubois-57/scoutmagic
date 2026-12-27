<?php

declare(strict_types=1);

namespace Tests\Core\System;

use PHPUnit\Framework\TestCase;

if (!defined('E2E_SUPPORT_TEST')) {
    define('E2E_SUPPORT_TEST', true);
}
require_once dirname(__DIR__, 3) . '/scripts/e2e-support.php';

/**
 * CI splits the browser suite over several jobs (issue #2096). Each folds
 * the coverage of its own requests into one fragment, and the report is made
 * from those — so folding by part and then together has to say exactly what
 * folding everything at once says, or the split changes the coverage.
 *
 * scripts/e2e-support.php declares no namespace (it is a CLI script the
 * shell harness runs directly), so its functions live in the global
 * namespace — hence the leading backslash, same as E2eActivationOrderTest.
 */
final class E2eCoverageFoldTest extends TestCase
{
    private const FILE_A = '/repo/core/A.php';
    private const FILE_B = '/repo/core/B.php';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/e2e-fold-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/one', 0700, true);
        mkdir($this->directory . '/two');
        mkdir($this->directory . '/parts');
    }

    protected function tearDown(): void
    {
        foreach (['one', 'two', 'parts'] as $name) {
            foreach (glob($this->directory . '/' . $name . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->directory . '/' . $name);
        }
        rmdir($this->directory);
    }

    /**
     * @param array<string, array<int, int>> $lines
     */
    private function fragment(string $directory, string $name, array $lines): void
    {
        file_put_contents($this->directory . '/' . $directory . '/' . $name . '.cov', serialize($lines));
    }

    private function fold(string $directory, string $output): bool
    {
        ob_start();
        try {
            return \e2eFoldCoverage($this->directory . '/' . $directory, $this->directory . '/' . $output);
        } finally {
            ob_end_clean();
        }
    }

    public function testALineThatRanInOneRequestRanWhateverTheOthersSay(): void
    {
        $this->fragment('one', '1', [self::FILE_A => [10 => 1, 11 => -1, 12 => -1]]);
        $this->fragment('one', '2', [self::FILE_A => [10 => -1, 11 => 1, 12 => -1], self::FILE_B => [3 => 1]]);

        $read = \e2eReadCoverageFragments($this->directory . '/one');

        $this->assertSame(2, $read['fragments']);
        $this->assertSame(
            [self::FILE_A => [10 => 1, 11 => 1, 12 => -1], self::FILE_B => [3 => 1]],
            $read['lines']
        );
    }

    public function testFoldingByPartThenTogetherSaysWhatFoldingAtOnceSays(): void
    {
        $first = [self::FILE_A => [10 => 1, 11 => -1, 12 => -1]];
        $second = [self::FILE_A => [10 => -1, 11 => -1, 12 => 1], self::FILE_B => [3 => -1]];
        $this->fragment('one', '1', $first);
        $this->fragment('two', '1', $second);

        $this->assertTrue($this->fold('one', 'parts/0.cov'));
        $this->assertTrue($this->fold('two', 'parts/1.cov'));
        $parts = \e2eReadCoverageFragments($this->directory . '/parts');

        $this->fragment('one', '2', $second);
        $this->assertSame(\e2eReadCoverageFragments($this->directory . '/one')['lines'], $parts['lines']);
    }

    public function testAnUnreadableFragmentIsLeftOutAndNotCounted(): void
    {
        $this->fragment('one', '1', [self::FILE_A => [10 => 1]]);
        file_put_contents($this->directory . '/one/2.cov', 'not a fragment');

        $this->assertSame(
            ['lines' => [self::FILE_A => [10 => 1]], 'fragments' => 1],
            \e2eReadCoverageFragments($this->directory . '/one')
        );
    }
}
