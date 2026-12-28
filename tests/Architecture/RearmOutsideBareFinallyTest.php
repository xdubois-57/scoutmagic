<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A task handler never re-arms its chain from a bare `finally` (issue
 * #1601).
 *
 * The re-arm reads and writes `scheduled_actions` over the run's own
 * connection, so a run that failed because the database went away is a run
 * whose re-arm fails too. In PHP an exception thrown from a `finally`
 * REPLACES the one in flight: the scheduler then records the re-arm's error
 * (`scheduled_actions.last_error`, `scheduler_task_failed`) and the run's
 * real cause is gone. `Core\Scheduler\RecurringRun` is the shape that keeps
 * it — it re-arms after the run either way, journals a failed re-arm on its
 * own line and lets the run's exception propagate.
 *
 * What this refuses: inside a `finally` of a class implementing
 * `TaskHandlerInterface`, a call whose name starts with `rearm` or
 * `schedule` that no `try` nested in that `finally` encloses. A re-arm
 * guarded by its own `try/catch` there is the other correct shape
 * (`Modules\MassMail\Task\SendBatchHandler`).
 */
class RearmOutsideBareFinallyTest extends TestCase
{
    public function testNoTaskHandlerReArmsFromABareFinally(): void
    {
        $offenders = [];
        $root = dirname(__DIR__, 2);

        foreach (self::handlerFiles() as $file) {
            foreach (self::unguardedCallsInFinally((string) file_get_contents($file)) as $line => $name) {
                $offenders[] = substr($file, strlen($root) + 1) . ':' . $line . ' — ' . $name . '()';
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "These re-arm a chain from a bare `finally`: when the run AND the re-arm fail, the re-arm's\n"
            . "exception replaces the run's and the real cause is lost. Go through\n"
            . "Core\\Scheduler\\RecurringRun::run(), or wrap the call in its own try/catch:\n  "
            . implode("\n  ", $offenders)
        );
    }

    /**
     * The scan is only worth anything if it reads real files and really
     * sees the shape it refuses: a parser that found nothing would pass
     * silently for ever.
     */
    public function testTheScanFindsHandlersAndRecognisesTheShape(): void
    {
        $this->assertGreaterThanOrEqual(30, count(self::handlerFiles()));
        // A handler implementing an interface that extends TaskHandlerInterface
        // is scanned too: the gallery's abandon-aware handlers (#2148).
        $this->assertContains(
            dirname(__DIR__, 2) . '/modules/gallery/src/Task/ProcessPhotoHandler.php',
            self::handlerFiles()
        );

        $bare = '<?php try { run(); } finally { $s->rearmAfter("m", "k", "r", 60); }';
        $this->assertSame([1 => 'rearmAfter'], self::unguardedCallsInFinally($bare));

        $guarded = '<?php try { run(); } finally { try { $s->rearm("m"); } catch (\Throwable $e) { log($e); } }';
        $this->assertSame([], self::unguardedCallsInFinally($guarded));

        $helper = "<?php\ntry { run(); }\nfinally {\n\$this->scheduleNext(\$c);\n}";
        $this->assertSame([4 => 'scheduleNext'], self::unguardedCallsInFinally($helper));
    }

    /**
     * @return list<string>
     */
    private static function handlerFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $found = [];

        foreach (['core', 'modules'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (preg_match('/implements[^{]*\b(?:TaskHandlerInterface|AbandonAwareTaskHandler)\b/', $source) === 1) {
                    $found[] = $file->getPathname();
                }
            }
        }

        sort($found);

        return $found;
    }

    /**
     * Calls named `rearm*` or `schedule*` inside a `finally` and outside
     * any `try` opened within it.
     *
     * @return array<int, string> line => method name
     */
    private static function unguardedCallsInFinally(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $found = [];
        // One entry per open brace: 'finally', 'try' or 'other'.
        $stack = [];
        $previous = null;

        foreach ($tokens as $index => $token) {
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $kind = 'other';
                if (is_array($previous) && $previous[0] === T_FINALLY) {
                    $kind = 'finally';
                } elseif (is_array($previous) && $previous[0] === T_TRY) {
                    $kind = 'try';
                }
                $stack[] = $kind;
            } elseif ($token === '}') {
                array_pop($stack);
            } elseif (
                is_array($token)
                && $token[0] === T_STRING
                && preg_match('/^(rearm|schedule)/i', $token[1]) === 1
                && ($tokens[$index + 1] ?? null) === '('
                && is_array($previous)
                && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
                && self::inBareFinally($stack)
            ) {
                $found[$token[2]] = $token[1];
            }
            $previous = $token;
        }

        return $found;
    }

    /**
     * @param list<string> $stack
     */
    private static function inBareFinally(array $stack): bool
    {
        // Walk outwards from the innermost brace: a `try` met before the
        // `finally` guards the call; a `finally` met first does not.
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if ($stack[$i] === 'try') {
                return false;
            }
            if ($stack[$i] === 'finally') {
                return true;
            }
        }

        return false;
    }
}
