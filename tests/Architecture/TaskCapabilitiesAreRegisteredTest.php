<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Every interface a task handler asks `TaskContext::getOptional()` for is
 * registered by the scheduler's composition root (issue #1476).
 *
 * **The failure is the quiet one.** `getOptional()` answers null for an
 * interface nobody registered, exactly as it does for a module that is
 * switched off, and a handler is written to degrade on null. So a handler
 * asking for a capability the root never registered is not an error
 * anywhere: it simply runs without the feature, on every installation,
 * for ever. That is what happened to the calendar attachment of the
 * catch-up tickets — the page built the ICS builder, the task asked for
 * it, nothing registered it, and each ticket the task sent went out
 * without the file the page's tickets carry. No test failed because each
 * one wires, by hand, what it tests.
 *
 * So the request sites are read, and each interface found must appear in
 * a `$capabilities->register(...)` of `public/scheduler-bootstrap.php`
 * — or in {@see self::NOT_REGISTERED}, with the reason it is not.
 */
final class TaskCapabilitiesAreRegisteredTest extends TestCase
{
    private const BOOTSTRAP = 'public/scheduler-bootstrap.php';

    /**
     * Interfaces a handler asks for and the root deliberately does not
     * register, each with why. Empty today: a new entry is a decision to
     * ship a handler whose feature can never run, and belongs in a review.
     *
     * @var array<class-string, string>
     */
    private const NOT_REGISTERED = [];

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * The interfaces requested through `$context->getOptional(X::class)`,
     * each with the files asking. Short names are resolved through the
     * file's `use` statements and namespace.
     *
     * @return array<string, list<string>>
     */
    private static function requested(string $source, string $file): array
    {
        $namespace = preg_match('/^namespace\s+([^;]+);/m', $source, $m) === 1 ? $m[1] : '';
        $imports = [];
        if (preg_match_all('/^use\s+([^;{]+?)(?:\s+as\s+(\w+))?;/m', $source, $uses, PREG_SET_ORDER) > 0) {
            foreach ($uses as $use) {
                $name = ltrim($use[1], '\\');
                $parts = explode('\\', $name);
                $imports[$use[2] ?? end($parts)] = $name;
            }
        }

        $found = [];
        // getForErasure() answers for a disabled module too, but it is just as
        // null for an interface nobody registered (#1682). getOptionalFor()
        // asks one module's answer to a per-module hook (#2188): null when no
        // module registered one, the same silence.
        preg_match_all(
            '/\$context->(?:getOptional|getOptionalFor|getForErasure)\(\s*([\\\\\w]+)::class/',
            $source,
            $calls
        );
        foreach ($calls[1] as $reference) {
            $found[self::qualify($reference, $namespace, $imports)][] = $file;
        }

        return $found;
    }

    /**
     * @param array<string, string> $imports
     */
    private static function qualify(string $reference, string $namespace, array $imports): string
    {
        if (str_starts_with($reference, '\\')) {
            return ltrim($reference, '\\');
        }
        $head = explode('\\', $reference, 2);
        if (isset($imports[$head[0]])) {
            return $imports[$head[0]] . (isset($head[1]) ? '\\' . $head[1] : '');
        }

        return ($namespace !== '' ? $namespace . '\\' : '') . $reference;
    }

    /**
     * @return list<string>
     */
    private static function registered(string $bootstrap): array
    {
        // registerPerModule() too (#2188): one module's answer to a hook
        // several modules implement. The module a request names is read from
        // the item at run time, so only "somebody registers it" is checkable.
        preg_match_all(
            '/\$capabilities->(?:register|registerPerModule)\(\s*\\\\([\\\\\w]+)::class/',
            $bootstrap,
            $matches
        );

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return array<string, list<string>>
     */
    private static function allRequests(): array
    {
        $found = [];
        foreach (['core', 'modules'] as $top) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::root() . '/' . $top, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (
                    !str_contains($source, 'getOptional(')
                    && !str_contains($source, 'getOptionalFor(')
                    && !str_contains($source, 'getForErasure(')
                ) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen(self::root()) + 1);
                foreach (self::requested($source, $relative) as $interface => $files) {
                    $found[$interface] = array_merge($found[$interface] ?? [], $files);
                }
            }
        }

        return $found;
    }

    public function testEveryInterfaceATaskAsksForIsRegisteredByTheSchedulerRoot(): void
    {
        $registered = self::registered((string) file_get_contents(self::root() . '/' . self::BOOTSTRAP));
        $requests = self::allRequests();

        $this->assertNotSame([], $requests, 'No getOptional() request found: the scan is blind.');

        foreach ($requests as $interface => $files) {
            if (isset(self::NOT_REGISTERED[$interface])) {
                continue;
            }
            $this->assertContains(
                $interface,
                $registered,
                $interface . ' is asked for by ' . implode(', ', array_unique($files)) . ' through '
                    . 'TaskContext::getOptional() but ' . self::BOOTSTRAP . ' never registers it: '
                    . 'the handler would run without it on every installation, in silence.'
            );
        }
    }

    public function testNothingIsListedAsUnregisteredThatIsRegisteredOrNeverAsked(): void
    {
        $registered = self::registered((string) file_get_contents(self::root() . '/' . self::BOOTSTRAP));
        $requests = self::allRequests();

        $this->assertIsArray(self::NOT_REGISTERED);
        foreach (array_keys(self::NOT_REGISTERED) as $interface) {
            $this->assertArrayHasKey($interface, $requests, $interface . ' is no longer asked for: drop its entry.');
            $this->assertNotContains($interface, $registered, $interface . ' is registered now: drop its entry.');
        }
    }

    /**
     * The scan would have caught the bug: the calendar's ICS builder, asked
     * for by the catch-up handler, is found as a request, and removing its
     * registration from today's root is named as missing.
     */
    public function testTheScanFindsTheRequestThatWasLeftUnregistered(): void
    {
        $requests = self::allRequests();
        $this->assertArrayHasKey('Modules\\Calendar\\Api\\IcsFeedBuilderInterface', $requests);

        $bootstrap = (string) file_get_contents(self::root() . '/' . self::BOOTSTRAP);
        $without = preg_replace(
            '/\$capabilities->register\(\s*\\\\Modules\\\\Calendar\\\\Api\\\\IcsFeedBuilderInterface::class/',
            '$capabilities->forget(',
            $bootstrap,
            -1,
            $count
        );

        $this->assertSame(1, $count, 'the registration is no longer where this test expects it');
        $this->assertNotContains(
            'Modules\\Calendar\\Api\\IcsFeedBuilderInterface',
            self::registered((string) $without)
        );
    }

    /**
     * A per-module hook is seen on both sides (#2188): the drain's
     * `getOptionalFor()` is a request, and dropping the mailing's
     * `registerPerModule()` from the root would be named as missing.
     */
    public function testAPerModuleHookIsScannedOnBothSides(): void
    {
        $requests = self::allRequests();
        $this->assertArrayHasKey('Core\\Module\\DeferredMailOutcomeListener', $requests);
        $this->assertContains(
            'core/Mail/Transport/Task/DrainDeferredMailHandler.php',
            $requests['Core\\Module\\DeferredMailOutcomeListener']
        );

        $bootstrap = (string) file_get_contents(self::root() . '/' . self::BOOTSTRAP);
        $this->assertContains('Core\\Module\\DeferredMailOutcomeListener', self::registered($bootstrap));
        $without = preg_replace(
            '/\$capabilities->registerPerModule\(\s*\\\\Core\\\\Module\\\\DeferredMailOutcomeListener::class/',
            '$capabilities->forget(',
            $bootstrap,
            -1,
            $count
        );
        $this->assertGreaterThanOrEqual(1, $count, 'the registration is no longer where this test expects it');
        $this->assertNotContains('Core\\Module\\DeferredMailOutcomeListener', self::registered((string) $without));
    }

    public function testShortNamesAreResolvedThroughTheUseStatements(): void
    {
        $source = "<?php\nnamespace Modules\\Foo\\Task;\nuse Modules\\Bar\\Api\\BarInterface;\n"
            . "\$a = \$context->getOptional(BarInterface::class);\n"
            . "\$b = \$context->getOptional(\\Modules\\Baz\\Api\\BazInterface::class);\n"
            . "\$c = \$context->getOptional(LocalInterface::class);\n"
            . "\$d = \$context->getForErasure(\\Modules\\Qux\\Api\\QuxInterface::class);\n";

        $this->assertSame(
            [
                'Modules\\Bar\\Api\\BarInterface' => ['x.php'],
                'Modules\\Baz\\Api\\BazInterface' => ['x.php'],
                'Modules\\Foo\\Task\\LocalInterface' => ['x.php'],
                'Modules\\Qux\\Api\\QuxInterface' => ['x.php'],
            ],
            self::requested($source, 'x.php')
        );
    }
}
