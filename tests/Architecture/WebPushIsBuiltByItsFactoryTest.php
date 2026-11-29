<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * The Web Push client is built in one place (issue #1490).
 *
 * It used to be built twice: `public/index.php` gave its HTTP client a
 * connect and a response delay, `public/cron.php` gave it none — and the
 * comment above the second said « same construction as public/index.php ».
 * The cron is the only path that actually sends, and the CLI has no maximum
 * execution time, so a push service that went silent after accepting the
 * connection would have held the pass, its lock and every task already
 * claimed. `Core\Notification\WebPushFactory` now carries the delays, and
 * this pins that nothing builds the library's `WebPush` any other way.
 *
 * Asserted on the tokens, since no test executes `public/cron.php`
 * (see CronPassSingleFlightTest). The detector returns what it found
 * rather than asserting, so it runs once on the code base (nothing found
 * outside the factory) and once on a sample written every way a
 * construction can be spelt (each found): a detector broken into finding
 * nothing fails the second run instead of passing the first.
 */
final class WebPushIsBuiltByItsFactoryTest extends TestCase
{
    private const FACTORY = 'core/Notification/WebPushFactory.php';

    private const SAMPLE = <<<'PHP'
        <?php
        use Minishlink\WebPush\WebPush as Pusher;
        use Other\Library\Client as Unrelated;
        $a = new WebPush(['VAPID' => []]);
        $b = new \Minishlink\WebPush\WebPush(['VAPID' => []]);
        $c = new Minishlink\WebPush\WebPush(['VAPID' => []]);
        $d = new WebPushFactory();
        $e = new \Core\Notification\WebPushFactory();
        $f = WebPushFactory::create('s', 'p', 'k');
        $h = new Pusher(['VAPID' => []]);
        $i = new Unrelated(['VAPID' => []]);
        // new WebPush(['VAPID' => []]) in a comment is not a construction
        $g = 'new WebPush(' . 'in a string';
        PHP;

    private const LIBRARY_CLASS = 'Minishlink\\WebPush\\WebPush';

    /**
     * How many times $source builds `WebPush` itself — whatever the way the
     * class is named (its short name, a qualified or fully qualified name, or
     * an alias given by `use … as …`), and not a class that merely starts
     * with its name or an alias of something else.
     */
    private static function constructionsOf(string $source): int
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($token): bool => !is_array($token)
                || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));

        // The names this file may call the library's class by: its own, and
        // every alias an import of it gives. A closure's `use ($x)` has no
        // name after it, so it never matches.
        $names = ['WebPush'];
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_USE || !isset($tokens[$i + 1], $tokens[$i + 2], $tokens[$i + 3])) {
                continue;
            }
            $imported = $tokens[$i + 1];
            if (!is_array($imported) || ltrim($imported[1], '\\') !== self::LIBRARY_CLASS) {
                continue;
            }
            if (is_array($tokens[$i + 2]) && $tokens[$i + 2][0] === T_AS && is_array($tokens[$i + 3])) {
                $names[] = $tokens[$i + 3][1];
            }
        }

        $found = 0;
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_NEW || !isset($tokens[$i + 1]) || !is_array($tokens[$i + 1])) {
                continue;
            }
            $segments = explode('\\', ltrim($tokens[$i + 1][1], '\\'));
            if (in_array(end($segments), $names, true)) {
                $found++;
            }
        }

        return $found;
    }

    /** @return list<string> every PHP file that could build it, as paths from the repository root */
    private static function sourceFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = glob($root . '/public/*.php') ?: [];
        foreach (['core', 'modules', 'scripts'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        $relative = array_map(
            static fn (string $path): string => ltrim(substr($path, strlen($root)), '/'),
            $files
        );
        sort($relative);

        return $relative;
    }

    public function testTheDetectorFindsEveryWayOfBuildingTheClient(): void
    {
        // Three spellings of the class, and the alias of an import of it —
        // not the factory, not a comment, not a string, not an alias of
        // some other class.
        $this->assertSame(4, self::constructionsOf(self::SAMPLE));
    }

    public function testNothingBuildsTheClientOutsideItsFactory(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];
        foreach (self::sourceFiles() as $path) {
            if ($path === self::FACTORY) {
                continue;
            }
            $source = file_get_contents($root . '/' . $path);
            if (is_string($source) && self::constructionsOf($source) > 0) {
                $offenders[] = $path;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'build the Web Push client with Core\Notification\WebPushFactory::create(), which bounds the '
            . 'outbound request — an unbounded client in the cron holds the pass and its lock'
        );
    }

    public function testTheFactoryIsTheOneThatBuildsIt(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . self::FACTORY);

        $this->assertIsString($source);
        $this->assertSame(1, self::constructionsOf($source));
    }

    /** @return array<string, array{string}> */
    public static function entryPoints(): array
    {
        return [
            'the web entry point' => ['public/index.php'],
            'the cron' => ['public/cron.php'],
        ];
    }

    /**
     * Not building it elsewhere is half the rule; the other half is that
     * both entry points use the factory rather than going without a push
     * client at all.
     *
     * @dataProvider entryPoints
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('entryPoints')]
    public function testEachEntryPointBuildsItThroughTheFactory(string $path): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);

        $this->assertIsString($source);
        $this->assertStringContainsString('WebPushFactory::fromSecrets(', $source);
    }
}
