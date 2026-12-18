<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Core\Llm\LlmCallers;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1585: every class that asks an AI provider something is in the
 * register `Core\Llm\LlmCallers` — and SECURITY.md § 18 names it.
 *
 * What leaves for a provider is « a matter of record » (§ 18), and the list
 * in that section had drifted to two modules while nineteen classes called.
 * A caller found in the code and absent from the register fails here; so
 * does a register line whose class no longer calls, because a stale line
 * is how the next review trusts a promise nobody keeps.
 *
 * The scan reads tokens, not text: a `->complete(` in a comment is not a
 * call. A caller is a class of `core/` or of a module (not `llm_connector`,
 * which is the connector) that names `LlmConnectorInterface` and calls
 * `complete()` on something — the backup tasks' `->complete()` belong to
 * another API and never mention the interface.
 */
final class LlmCallersAreRegisteredTest extends TestCase
{
    public function testEveryClassThatCallsTheConnectorIsRegistered(): void
    {
        $found = $this->callersInTheCode();

        $this->assertGreaterThanOrEqual(
            15,
            count($found),
            'The scan found fewer callers than the code has — the scanner itself is broken.'
        );
        $this->assertSame(
            [],
            array_values(array_diff($found, LlmCallers::classes())),
            'Add the class to Core\Llm\LlmCallers (who triggers it, what leaves, what bounds it) '
            . 'and to SECURITY.md § 18 (#1585): what leaves for an AI provider is a matter of record.'
        );
    }

    public function testNoRegisteredClassHasStoppedCalling(): void
    {
        $this->assertSame(
            [],
            array_values(array_diff(LlmCallers::classes(), $this->callersInTheCode())),
            'These classes are registered but no longer call the connector: remove them from the register.'
        );
    }

    public function testEveryEntryIsComplete(): void
    {
        $seen = [];
        foreach (LlmCallers::all() as $entry) {
            $name = $entry['class'];
            $this->assertArrayNotHasKey($name, $seen, $name . ' is registered twice');
            $seen[$name] = true;
            $this->assertNotSame([], $entry['triggers'], $name . ' names no trigger');
            foreach ($entry['triggers'] as $trigger) {
                $this->assertContains($trigger, LlmCallers::TRIGGERS, $name . ': unknown trigger ' . $trigger);
            }
            $this->assertNotSame('', trim($entry['sends']), $name . ' says nothing of what it sends');
            $this->assertNotSame('', trim($entry['limit']), $name . ' says nothing of its limit');
            $this->assertSame(
                $entry['module'] === 'core',
                str_starts_with($name, 'Core\\'),
                $name . ' is filed under the wrong module'
            );
        }
    }

    public function testSecurityDocumentNamesEveryCaller(): void
    {
        $section = $this->sectionEighteen();
        $missing = [];
        foreach (LlmCallers::all() as $entry) {
            $short = substr((string) strrchr('\\' . $entry['class'], '\\'), 1);
            // The module and the class together: « ModerationService » is both
            // retro's and groups', and one row must not stand for the other.
            $row = '| `' . $entry['module'] . '` | `' . $short . '` |';
            if (!str_contains($section, $row)) {
                $missing[] = $entry['class'];
            }
        }

        $this->assertSame([], $missing, 'SECURITY.md § 18 must have one table row per registered caller, naming its module and its class.');
    }

    private function sectionEighteen(): string
    {
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/SECURITY.md');
        $start = (int) strpos($text, "\n## 18. ");
        $end = strpos($text, "\n## ", $start + 1);

        return substr($text, $start, $end === false ? null : $end - $start);
    }

    /** @return list<string> sorted fully qualified class names */
    private function callersInTheCode(): array
    {
        $root = dirname(__DIR__, 2);
        $classes = [];
        foreach (['core', 'modules'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $path = str_replace('\\', '/', $file->getPathname());
                if (str_contains($path, '/modules/llm_connector/') || str_contains($path, '/vendor/')) {
                    continue;
                }
                $class = $this->callerOf((string) file_get_contents($path));
                if ($class !== null) {
                    $classes[] = $class;
                }
            }
        }
        sort($classes);

        return $classes;
    }

    /** The class declared by a file that names the connector and calls `complete()`, or null. */
    private function callerOf(string $source): ?string
    {
        if (!str_contains($source, 'LlmConnectorInterface')) {
            return null;
        }
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn($token): bool => !is_array($token)
                || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)
        ));
        $namespace = '';
        $class = null;
        $calls = false;
        $named = false;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_NAMESPACE && is_array($tokens[$i + 1] ?? null)) {
                $namespace = $tokens[$i + 1][1];
            } elseif ($token[0] === T_CLASS && $class === null && is_array($tokens[$i + 1] ?? null)
                && ($tokens[$i - 1][0] ?? null) !== T_DOUBLE_COLON) {
                $class = $tokens[$i + 1][1];
            } elseif (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                && str_ends_with($token[1], 'LlmConnectorInterface')) {
                $named = true;
            } elseif ($token[0] === T_STRING && $token[1] === 'complete'
                && in_array($tokens[$i - 1][0] ?? null, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
                && ($tokens[$i + 1] ?? null) === '(') {
                $calls = true;
            }
        }

        return $calls && $named && $class !== null ? $namespace . '\\' . $class : null;
    }
}
