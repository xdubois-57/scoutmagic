<?php

declare(strict_types=1);

namespace Tests\Core\Scheduler;

use Modules\InboundMail\Service\InboundMailService;
use Modules\Rental\Service\RentalBookingMailService;
use PHPUnit\Framework\TestCase;

/**
 * The page and the scheduled path give a service the same dependencies
 * (issue #1475).
 *
 * `SchedulerBootstrapTest` pins that both entry points delegate the
 * scheduler's wiring to `public/scheduler-bootstrap.php`. That ends the
 * drift between the two ENTRY POINTS, and says nothing about the drift
 * between the scheduled path and the PAGE: a capability built with an
 * argument fewer than `public/index.php` gives the same class, or a handler
 * that assembles its own services (`SendRentalRemindersHandler`) and leaves
 * one out. Both happened at once — the reminders lost their signed reply
 * address, the re-run after a decision found no consumer — and every test
 * stayed green, because each one wires what it tests by hand.
 *
 * So this compares the constructions themselves, argument by argument,
 * read from the tokens and mapped onto the constructor's parameters by
 * reflection (positional or named alike): every dependency the page
 * supplies, the scheduled path must supply too — not omitted, not `null`.
 * A dependency that resolves to null at run time with its module disabled
 * (`$context->getOptional(...)`) counts as supplied: that is the page's
 * degradation too. The scheduled path may give MORE than the page (the
 * capability journals what a consumer throws during a re-run; the page's
 * service has no such path).
 */
final class ScheduledServiceParityTest extends TestCase
{
    private const PAGE = 'public/index.php';

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function scheduledConstructions(): array
    {
        return [
            'the renter mail the reminder task sends' => [
                RentalBookingMailService::class,
                'modules/rental/src/Task/SendRentalRemindersHandler.php',
            ],
            'the scheduler\'s inbound-mail capability' => [
                InboundMailService::class,
                'public/scheduler-bootstrap.php',
            ],
        ];
    }

    /**
     * @param class-string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('scheduledConstructions')]
    public function testTheScheduledPathGivesEveryDependencyThePageGives(string $class, string $scheduledFile): void
    {
        $page = self::suppliedByEveryConstruction(self::source(self::PAGE), $class);
        $scheduled = self::suppliedByEveryConstruction(self::source($scheduledFile), $class);

        $this->assertNotSame([], $page, self::PAGE . " must build {$class}.");
        $this->assertNotSame([], $scheduled, "{$scheduledFile} must build {$class}.");

        foreach ($scheduled as $i => $supplied) {
            $this->assertSame(
                [],
                self::missing($page, $supplied),
                "Construction #{$i} of {$class} in {$scheduledFile} lacks what " . self::PAGE . ' gives it.'
            );
        }
    }

    // ── The comparison would catch it ───────────────────────────────────

    /**
     * The two shapes the bug took, put back into today's sources: the
     * named argument left out of the handler, and the registry passed as
     * `null` to the capability. Each must be named as missing.
     *
     * @return array<string, array{class-string, string, string, string, string}>
     */
    public static function regressions(): array
    {
        return [
            'the handler leaves the inbound mail out' => [
                RentalBookingMailService::class,
                'modules/rental/src/Task/SendRentalRemindersHandler.php',
                'inboundMail: $context->getOptional(\\Modules\\InboundMail\\Api\\InboundMailInterface::class),',
                '',
                'inboundMail',
            ],
            'the capability gets no consumer registry' => [
                InboundMailService::class,
                'public/scheduler-bootstrap.php',
                "new \\Core\\File\\FileRepository(\$pdo),\n                \$consumers,",
                "new \\Core\\File\\FileRepository(\$pdo),\n                null,",
                'consumerRegistry',
            ],
        ];
    }

    /**
     * @param class-string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('regressions')]
    public function testALeftOutDependencyIsCaught(
        string $class,
        string $scheduledFile,
        string $fixed,
        string $broken,
        string $parameter
    ): void {
        $source = self::source($scheduledFile);
        $this->assertSame(1, substr_count($source, $fixed), 'the fixed line is still where this test expects it');

        $page = self::suppliedByEveryConstruction(self::source(self::PAGE), $class);
        $regressed = self::suppliedByEveryConstruction(str_replace($fixed, $broken, $source), $class);

        $this->assertCount(1, $regressed);
        $this->assertSame([$parameter], self::missing($page, $regressed[0]));
    }

    public function testANamedAndAPositionalArgumentAreTheSameDependency(): void
    {
        // The handler names its trailing arguments, the page passes them
        // in order: both must map to the parameter, or the comparison
        // would see a difference where there is none.
        $positional = self::suppliedByEveryConstruction(
            '<?php new \\' . RentalBookingMailService::class . '($a, $b, $c, $d, $e);',
            RentalBookingMailService::class
        );
        $named = self::suppliedByEveryConstruction(
            '<?php new \\' . RentalBookingMailService::class . '($a, $b, $c, $d, inboundMail: $e /* , x */);',
            RentalBookingMailService::class
        );

        $this->assertSame($positional, $named);
        $this->assertContains('inboundMail', $named[0]);
    }

    // ── Reading the constructions ───────────────────────────────────────

    private static function source(string $file): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        self::assertNotFalse($contents);

        return $contents;
    }

    /**
     * @param list<list<string>> $page
     * @param list<string> $supplied
     * @return list<string>
     */
    private static function missing(array $page, array $supplied): array
    {
        $wanted = $page === [] ? [] : array_values(array_unique(array_merge(...$page)));

        return array_values(array_diff($wanted, $supplied));
    }

    /**
     * For each `new $class(…)` in the source, the constructor parameters it
     * gives a value other than a literal `null`.
     *
     * @param class-string $class
     * @return list<list<string>>
     */
    private static function suppliedByEveryConstruction(string $source, string $class): array
    {
        $parameters = array_map(
            static fn(\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod($class, '__construct'))->getParameters()
        );
        // Comments and whitespace carry no argument, and a comma inside
        // a comment is not a separator.
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn($t): bool => !is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)
        ));
        $count = count($tokens);
        $constructions = [];

        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_NEW) {
                continue;
            }
            $j = $i + 1;
            $name = '';
            while ($j < $count && $tokens[$j] !== '(') {
                $name .= is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                $j++;
            }
            if (ltrim($name, '\\') !== $class) {
                continue;
            }

            $constructions[] = self::suppliedBy(self::arguments($tokens, $j), $parameters);
        }

        return $constructions;
    }

    /**
     * The top-level arguments of the call whose `(` is at $open, each as
     * its tokens' text.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<list<string>>
     */
    private static function arguments(array $tokens, int $open): array
    {
        $arguments = [];
        $current = [];
        $depth = 0;
        $count = count($tokens);

        for ($k = $open; $k < $count; $k++) {
            $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            if (in_array($text, ['(', '[', '{'], true) || (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                if ($depth++ === 0) {
                    continue;
                }
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if (--$depth === 0) {
                    if ($current !== []) {
                        $arguments[] = $current;
                    }

                    return $arguments;
                }
            } elseif ($text === ',' && $depth === 1) {
                $arguments[] = $current;
                $current = [];
                continue;
            }
            $current[] = $text;
        }

        self::fail('An unterminated construction.');
    }

    /**
     * @param list<list<string>> $arguments
     * @param list<string> $parameters
     * @return list<string>
     */
    private static function suppliedBy(array $arguments, array $parameters): array
    {
        $supplied = [];
        foreach ($arguments as $position => $argument) {
            $parameter = $parameters[$position] ?? null;
            if (count($argument) > 2 && $argument[1] === ':' && in_array($argument[0], $parameters, true)) {
                $parameter = $argument[0];
                $argument = array_slice($argument, 2);
            }
            self::assertNotNull($parameter, 'An argument beyond the constructor\'s parameters.');

            if (strtolower(implode('', $argument)) !== 'null') {
                $supplied[] = $parameter;
            }
        }
        sort($supplied);

        return $supplied;
    }
}
