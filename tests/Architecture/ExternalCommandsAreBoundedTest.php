<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Issues #791 and #1584: no command of the application runs without a time
 * limit.
 *
 * The scheduler pass holds the « one pass at a time » lock for as long as the
 * slowest thing it runs. A command that never returns — ffmpeg on a file that
 * declares ten seconds and holds hours of frames — keeps every other task of
 * the unit waiting, and the cron reads as active throughout. So an external
 * command goes through `Core\System\ShellExecutor::run()`, which bounds it,
 * or through one of the two classes that bound it themselves with
 * `proc_open()` and their own deadline.
 *
 * Read from the tokens, so a mention in a comment is not a call; a method
 * that happens to be named `exec` (`PDO::exec()`, `InstrumentedPdo::exec()`)
 * is not one either. Developer tooling under `scripts/` is out of scope: it
 * runs on a developer's machine, never in a pass.
 */
final class ExternalCommandsAreBoundedTest extends TestCase
{
    private const EXECUTION_FUNCTIONS = ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec'];

    /** Where the application's code lives. */
    private const SCANNED = ['core', 'modules', 'public', 'bootstrap'];

    /** The classes that may name an execution function, and why. */
    private const ALLOWED = [
        // The one bounded executor.
        'core/System/ShellExecutor.php',
        // proc_open() with their own deadline and their own kill.
        'core/File/PdfTextExtractor.php',
        'core/Pdf/PdfCompressor.php',
    ];

    public function testNoCodeOutsideTheBoundedExecutorsRunsAnExternalCommand(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach ($this->phpFiles($root) as $relative) {
            if (in_array($relative, self::ALLOWED, true)) {
                continue;
            }
            foreach ($this->calls((string) file_get_contents($root . '/' . $relative)) as $call) {
                $found[] = $relative . ':' . $call;
            }
        }

        $this->assertSame(
            [],
            $found,
            'Run an external command through Core\System\ShellExecutor::run() so that it has a time limit '
            . '(issues #791 and #1584), or add the class to ALLOWED with the reason it bounds itself.'
        );
    }

    public function testTheGalleryVideoProcessingGoesThroughTheBoundedExecutor(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/modules/gallery/src/Service/VideoProcessingService.php');

        $this->assertStringContainsString('ShellExecutor::run(', $source);
        $this->assertSame([], $this->calls($source));
    }

    public function testTheAllowedClassesStillExist(): void
    {
        foreach (self::ALLOWED as $relative) {
            $this->assertFileExists(dirname(__DIR__, 2) . '/' . $relative);
        }
    }

    public function testTheScanSeesACallAndIgnoresAMethodAndAComment(): void
    {
        $code = '<?php // exec("a");' . "\n" . '$pdo->exec("b"); $x = shell_exec("c"); \\proc_open("d");'
            . "\n" . 'function exec() {} $y = `ls`; PDO::exec();';

        $this->assertSame(['1 shell_exec', '1 \\proc_open', '1 `'], array_map(
            static fn(string $call): string => preg_replace('/^\d+/', '1', $call),
            $this->calls($code)
        ));
    }

    /**
     * @return list<string> « line name » of every call to an execution function
     */
    private function calls(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn($token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $calls = [];
        $insideBackticks = false;
        foreach ($tokens as $index => $token) {
            // The shell-execution operator: one token opens it, the next closes it.
            if ($token === '`') {
                $insideBackticks = !$insideBackticks;
                if ($insideBackticks) {
                    $calls[] = '0 `';
                }
                continue;
            }
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            if (!in_array(strtolower(ltrim($token[1], '\\')), self::EXECUTION_FUNCTIONS, true)) {
                continue;
            }
            if (($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }
            $previous = $tokens[$index - 1] ?? null;
            if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }
            $calls[] = $token[2] . ' ' . $token[1];
        }

        return $calls;
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $root): array
    {
        $files = [];
        foreach (self::SCANNED as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
                $root . '/' . $directory,
                \FilesystemIterator::SKIP_DOTS
            ));
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($files);

        return $files;
    }
}
