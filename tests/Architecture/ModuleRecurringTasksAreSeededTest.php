<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A module task that re-arms itself must also be armed once, by a
 * composition root — not by a page somebody may never open (issue #1445).
 *
 * The module-side sibling of `CoreRecurringTasksAreSeededTest`. A recurring
 * chain has two halves: the handler re-arms its successor after every run
 * (`rearm()`/`rearmAfter()`), and a composition root arms the FIRST
 * occurrence (`seed()`/`seedAfter()`), on every request and every cron
 * pass, idempotently. Finance's nightly receivable reconciliation, its
 * monthly movement purge and its daily campaign-file purge (an RGPD
 * promise) had the first half only: they were armed by
 * `Controller\ConfigController::index()`, a `superadmin` page, so a unit
 * whose superadmin never opened « Configuration > Finances » ran none of
 * them, and nothing said so.
 *
 * The rule: every task a module declares in its `module.json`
 * `scheduled_tasks` whose handler re-arms itself is seeded by
 * `public/index.php`, `public/cron.php` or `public/scheduler-bootstrap.php`,
 * in one of the three shapes those files use:
 *
 * - `$schedulerService->seed('module', KEY, …)` / `seedAfter(…)`, KEY a
 *   literal or a `Class::CONSTANT`;
 * - the same with KEY a variable bound by the `foreach ([ … ] as …)` that
 *   encloses the call — every key the list names counts;
 * - `\Modules\…\Handler::bootstrap(…)` / `::ensureScheduled(…)` on the
 *   handler itself (that its body seeds through `seed()` is
 *   `ChainSeedingInvariantTest`'s business).
 *
 * **What it cannot see.** Whether the seed sits inside the module's
 * enabled block is not read: that is behaviour, pinned for Finance by
 * `Tests\Core\Scheduler\SchedulerBootstrapTest`. A key held in a variable
 * that no enclosing `foreach` binds is not recognised either —
 * `testEveryModuleSeedKeyIsReadable()` fails the day one is written, rather
 * than letting the scan quietly miss it.
 */
final class ModuleRecurringTasksAreSeededTest extends TestCase
{
    private const COMPOSITION_ROOTS = [
        'public/index.php',
        'public/cron.php',
        'public/scheduler-bootstrap.php',
    ];

    private const SEEDING_METHODS = ['seed', 'seedAfter'];

    private const SEEDER_SIGNATURES = ['bootstrap', 'ensureScheduled'];

    /**
     * Static helpers a handler re-arms itself THROUGH, as `Class::method` =>
     * the fixed reference they re-arm under (issue #1649). The four lifecycle
     * handlers of the Groups module never call `rearm()` themselves — they
     * call `GroupsTaskFactory::rescheduleDaily()` — so the scan above saw no
     * chain and let all four go unseeded. `testEveryReArmingHelperReArmsUnderAFixedReference()`
     * keeps this list honest: a helper that stops re-arming fails there.
     */
    private const REARMING_HELPERS = [
        'GroupsTaskFactory::rescheduleDaily' => 'daily',
    ];

    /**
     * Recurring module tasks NOT seeded by a composition root, as
     * `module_id::task_key` => why. Adding a line here is deciding that a
     * chain may never start; the reason has to say who starts it instead.
     *
     * Empty, and meant to stay so: the entries this list ever held were
     * defects found by this test, not designs. `groups::purge_rate_limits`,
     * the last of them, is seeded since issue #1595 (the news digest,
     * before it, by issue #1594).
     *
     * @var array<string, string>
     */
    private const UNSEEDED_ALLOWLIST = [];

    public function testEveryRecurringModuleTaskIsSeededByACompositionRoot(): void
    {
        $seeded = self::seededModuleKeys();
        $bootstrapped = self::bootstrappedHandlers();

        $unseeded = [];
        foreach (self::recurringModuleTasks() as $id => $class) {
            if (isset($seeded[$id]) || isset($bootstrapped[$class]) || isset(self::UNSEEDED_ALLOWLIST[$id])) {
                continue;
            }
            $unseeded[] = $id . ' (' . $class . ')';
        }

        $this->assertSame(
            [],
            $unseeded,
            "These module tasks re-arm themselves after every run, but no composition root ever arms\n"
            . "the first one, so they only run if something else happens to start them (a page being\n"
            . "opened, an action being taken). Seed them from the module's enabled block in\n"
            . "public/scheduler-bootstrap.php (or public/index.php) with seed()/seedAfter() or the\n"
            . "handler's bootstrap():\n  " . implode("\n  ", $unseeded)
        );
    }

    /** An allowlist entry that no longer names a recurring, unseeded task is dead weight. */
    public function testTheAllowlistNamesOnlyRecurringUnseededTasks(): void
    {
        $recurring = self::recurringModuleTasks();
        $seeded = self::seededModuleKeys();
        $bootstrapped = self::bootstrappedHandlers();

        $stale = [];
        foreach (array_keys(self::UNSEEDED_ALLOWLIST) as $id) {
            if (!isset($recurring[$id]) || isset($seeded[$id]) || isset($bootstrapped[$recurring[$id]])) {
                $stale[] = $id;
            }
        }

        $this->assertSame([], $stale, 'Remove these from UNSEEDED_ALLOWLIST.');
    }

    /**
     * The scan is only worth anything if it reads what is really there: a
     * pattern that stopped matching would find no seed, and a test that
     * finds no recurring task would pass for ever.
     */
    public function testTheScanFindsEveryShape(): void
    {
        $recurring = self::recurringModuleTasks();
        $seeded = self::seededModuleKeys();
        $bootstrapped = self::bootstrappedHandlers();

        $this->assertGreaterThanOrEqual(30, count($recurring), 'recurring module tasks found');
        $this->assertArrayHasKey('finance::reconcile_receivables', $recurring, 'a literal rearm is read');
        $this->assertArrayHasKey('registration::open_registration', $seeded, 'a literal key is read');
        $this->assertArrayHasKey(
            'official_documents::' . \Modules\OfficialDocuments\Task\PurgeHealthSheetsHandler::TASK_KEY,
            $seeded,
            'a Class::TASK_KEY key is resolved'
        );
        $this->assertArrayHasKey(
            'support_dashboard::' . \Modules\SupportDashboard\Task\PurgeTicketsHandler::TASK_KEY,
            $seeded,
            'a key bound by an enclosing foreach is resolved'
        );
        $this->assertArrayHasKey(
            \Modules\Rental\Task\SendRentalRemindersHandler::class,
            $bootstrapped,
            'a Handler::bootstrap() call is read'
        );
    }

    /**
     * The helper list is only worth anything while each helper really
     * re-arms its successor under a fixed reference: otherwise a task that
     * calls it would be taken for a recurring chain it is not (or, worse,
     * the day the helper changes, stop being seen as one).
     */
    public function testEveryReArmingHelperReArmsUnderAFixedReference(): void
    {
        foreach (array_keys(self::REARMING_HELPERS) as $helper) {
            [$class, $method] = explode('::', $helper);
            $matches = glob(self::root() . '/modules/*/src/**/' . $class . '.php') ?: [];
            $this->assertNotSame([], $matches, "{$class} was not found under modules/");

            $source = (string) file_get_contents($matches[0]);
            $this->assertTrue(
                self::rearmsUnderAFixedReference(self::methodSource($source, $method)),
                "{$helper}() no longer re-arms under a fixed reference: remove it from REARMING_HELPERS."
            );
        }
    }

    /** The four Groups lifecycle chains are recognised as recurring through their helper. */
    public function testTheGroupsLifecycleChainsAreSeenAsRecurring(): void
    {
        $recurring = self::recurringModuleTasks();

        foreach (['ensure_section_groups', 'close_inactive_groups', 'purge_posts', 'purge_closed_groups'] as $key) {
            $this->assertArrayHasKey('groups::' . $key, $recurring, $key . ' re-arms through a helper');
        }
    }

    /** A seed whose key this scan cannot read would slip past the rule above. */
    public function testEveryModuleSeedKeyIsReadable(): void
    {
        $unreadable = [];
        foreach (self::moduleSeeds() as $seed) {
            if ($seed['keys'] === []) {
                $unreadable[] = $seed['file'] . ':' . $seed['line'];
            }
        }

        $this->assertSame(
            [],
            $unreadable,
            'Write the task key as a literal, a Class::CONSTANT, or a variable bound by an enclosing foreach list.'
        );
    }

    // ── The two halves ──────────────────────────────────────────────────

    /**
     * @return array<string, class-string> `module_id::task_key` => handler, for the handlers that re-arm themselves
     */
    private static function recurringModuleTasks(): array
    {
        $recurring = [];
        $manifests = glob(self::root() . '/modules/*/module.json') ?: [];
        foreach ($manifests as $manifestPath) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true);
            if (!is_array($manifest)) {
                continue;
            }
            $moduleId = is_string($manifest['id'] ?? null) ? $manifest['id'] : basename(dirname($manifestPath));
            $tasks = is_array($manifest['scheduled_tasks'] ?? null) ? $manifest['scheduled_tasks'] : [];
            foreach ($tasks as $task) {
                if (!is_array($task) || !is_string($task['key'] ?? null) || !is_string($task['handler'] ?? null)) {
                    continue;
                }
                $class = ltrim($task['handler'], '\\');
                if (!class_exists($class)) {
                    self::fail("module.json of {$moduleId} declares a handler that does not exist: {$class}");
                }
                $file = (new \ReflectionClass($class))->getFileName();
                $source = $file !== false ? (string) file_get_contents($file) : '';
                if (self::rearmsUnderAFixedReference($source) || self::callsAReArmingHelper($source)) {
                    $recurring[$moduleId . '::' . $task['key']] = $class;
                }
            }
        }

        return $recurring;
    }

    /**
     * @return array<string, true> `module_id::task_key`
     */
    private static function seededModuleKeys(): array
    {
        $keys = [];
        foreach (self::moduleSeeds() as $seed) {
            foreach ($seed['keys'] as $key) {
                $keys[$seed['module'] . '::' . $key] = true;
            }
        }

        return $keys;
    }

    /**
     * Every `seed('module', KEY, …)` / `seedAfter('module', KEY, …)` in the
     * composition roots whose module is not `core`, with the keys KEY can
     * take.
     *
     * @return list<array{file: string, line: int, module: string, keys: list<string>}>
     */
    private static function moduleSeeds(): array
    {
        $seeds = [];
        foreach (self::compositionRootTokens() as $relative => $tokens) {
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                if (!self::isMethodCall($tokens, $i, self::SEEDING_METHODS)) {
                    continue;
                }
                $name = (int) self::nextMeaningful($tokens, $i + 1);
                $open = (int) self::nextMeaningful($tokens, $name + 1);
                $arguments = self::arguments($tokens, $open);
                if (count($arguments) < 2) {
                    continue;
                }
                $module = self::scalar($tokens, $arguments[0]);
                if ($module === null || $module === 'core') {
                    continue;
                }

                $seeds[] = [
                    'file' => $relative,
                    'line' => (int) $tokens[$name][2],
                    'module' => $module,
                    'keys' => self::possibleValues($tokens, $arguments[1], $i),
                ];
            }
        }

        return $seeds;
    }

    /**
     * Every class a composition root calls `::bootstrap(` or
     * `::ensureScheduled(` on, by its fully qualified name.
     *
     * @return array<class-string, true>
     */
    private static function bootstrappedHandlers(): array
    {
        $found = [];
        foreach (self::compositionRootTokens() as $tokens) {
            foreach ($tokens as $i => $token) {
                if (!is_array($token) || $token[0] !== T_DOUBLE_COLON) {
                    continue;
                }
                $class = self::previousMeaningful($tokens, $i - 1);
                $method = self::nextMeaningful($tokens, $i + 1);
                if ($class === null || $method === null || !is_array($tokens[$class]) || !is_array($tokens[$method])) {
                    continue;
                }
                if ($tokens[$class][0] !== T_NAME_FULLY_QUALIFIED) {
                    continue;
                }
                if ($tokens[$method][0] !== T_STRING || !in_array($tokens[$method][1], self::SEEDER_SIGNATURES, true)) {
                    continue;
                }
                $found[ltrim($tokens[$class][1], '\\')] = true;
            }
        }

        return $found;
    }

    // ── Reading an argument ─────────────────────────────────────────────

    /**
     * The values an argument can take: itself when it is a literal or a
     * `Class::CONSTANT`; when it is a variable, every literal and constant
     * in the list of the nearest enclosing `foreach` that binds it.
     *
     * @param list<array{int, string, int}|string> $tokens
     * @param list<int> $argument token indexes
     * @return list<string>
     */
    private static function possibleValues(array $tokens, array $argument, int $callIndex): array
    {
        $value = self::scalar($tokens, $argument);
        if ($value !== null) {
            return [$value];
        }
        if (count($argument) !== 1 || !is_array($tokens[$argument[0]]) || $tokens[$argument[0]][0] !== T_VARIABLE) {
            return [];
        }

        $variable = $tokens[$argument[0]][1];
        for ($i = $callIndex; $i >= 0; $i--) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FOREACH) {
                continue;
            }
            $open = self::nextMeaningful($tokens, $i + 1);
            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }
            $close = self::matching($tokens, $open);
            if ($close === null || $close > $callIndex) {
                continue;
            }

            $as = null;
            $bindsIt = false;
            for ($j = $open + 1; $j < $close; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_AS) {
                    $as = $j;
                } elseif ($as !== null && is_array($tokens[$j]) && $tokens[$j][0] === T_VARIABLE && $tokens[$j][1] === $variable) {
                    $bindsIt = true;
                }
            }
            if ($as === null || !$bindsIt) {
                continue;
            }

            $values = [];
            for ($j = $open + 1; $j < $as; $j++) {
                $single = self::scalar($tokens, self::expressionAt($tokens, $j));
                if ($single !== null) {
                    $values[] = $single;
                }
            }

            return $values;
        }

        return [];
    }

    /**
     * The tokens of `Class::CONSTANT` or of a lone literal starting at $j.
     *
     * @param list<array{int, string, int}|string> $tokens
     * @return list<int>
     */
    private static function expressionAt(array $tokens, int $j): array
    {
        if (!is_array($tokens[$j])) {
            return [];
        }
        if ($tokens[$j][0] === T_CONSTANT_ENCAPSED_STRING) {
            return [$j];
        }
        if (in_array($tokens[$j][0], [T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_STRING], true)) {
            $colon = self::nextMeaningful($tokens, $j + 1);
            $constant = $colon !== null ? self::nextMeaningful($tokens, $colon + 1) : null;
            if ($colon !== null && $constant !== null && is_array($tokens[$colon]) && $tokens[$colon][0] === T_DOUBLE_COLON) {
                return [$j, $colon, $constant];
            }
        }

        return [];
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     * @param list<int> $argument
     */
    private static function scalar(array $tokens, array $argument): ?string
    {
        if (count($argument) === 1) {
            return self::literal($tokens, $argument);
        }
        if (count($argument) !== 3) {
            return null;
        }
        [$class, $colon, $constant] = $argument;
        if (
            !is_array($tokens[$class]) || !is_array($tokens[$colon]) || !is_array($tokens[$constant])
            || $tokens[$colon][0] !== T_DOUBLE_COLON || $tokens[$constant][0] !== T_STRING
            || !in_array($tokens[$class][0], [T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_STRING], true)
        ) {
            return null;
        }
        $name = ltrim($tokens[$class][1], '\\') . '::' . $tokens[$constant][1];
        if (!defined($name)) {
            return null;
        }
        $value = constant($name);

        return is_string($value) ? $value : null;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     * @param list<int> $argument
     */
    private static function literal(array $tokens, array $argument): ?string
    {
        if (count($argument) !== 1 || !is_array($tokens[$argument[0]])) {
            return null;
        }
        $token = $tokens[$argument[0]];
        if ($token[0] !== T_CONSTANT_ENCAPSED_STRING || preg_match("/^'([a-z0-9_]+)'$/", $token[1], $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    // ── The token reader ────────────────────────────────────────────────

    /**
     * @return array<string, list<array{int, string, int}|string>> relative path => tokens
     */
    private static function compositionRootTokens(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = [];
        foreach (self::COMPOSITION_ROOTS as $relative) {
            $path = self::root() . '/' . $relative;
            if (is_file($path)) {
                $cache[$relative] = token_get_all((string) file_get_contents($path));
            }
        }

        return $cache;
    }

    /**
     * Whether $source calls `rearm()`/`rearmAfter()` with a FIXED reference
     * — a literal or a `Class::CONSTANT` third argument — which is the
     * signature of a recurring chain (`RecurringTasksRearmTest`). A
     * follow-up re-armed under a reference computed at run time (a batch's
     * next slice, keyed by its batch id) exists only while its own work
     * does, and is started by whoever created that work.
     */
    private static function rearmsUnderAFixedReference(string $source): bool
    {
        $tokens = token_get_all($source);
        foreach (array_keys($tokens) as $i) {
            if (!self::isMethodCall($tokens, $i, ['rearm', 'rearmAfter'])) {
                continue;
            }
            $name = (int) self::nextMeaningful($tokens, $i + 1);
            $arguments = self::arguments($tokens, (int) self::nextMeaningful($tokens, $name + 1));
            if (count($arguments) < 3) {
                continue;
            }
            $reference = $arguments[2];
            if (self::literal($tokens, $reference) !== null || self::isConstantFetch($tokens, $reference)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the handler calls one of REARMING_HELPERS as `Class::method(`.
     */
    private static function callsAReArmingHelper(string $source): bool
    {
        $tokens = token_get_all($source);
        foreach (array_keys($tokens) as $i) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_DOUBLE_COLON) {
                continue;
            }
            $class = self::previousMeaningful($tokens, $i - 1);
            $method = self::nextMeaningful($tokens, $i + 1);
            if ($class === null || $method === null || !is_array($tokens[$class]) || !is_array($tokens[$method])) {
                continue;
            }
            $name = basename(str_replace('\\', '/', $tokens[$class][1])) . '::' . $tokens[$method][1];
            if (isset(self::REARMING_HELPERS[$name])) {
                return true;
            }
        }

        return false;
    }

    /** The source of one method, braces included, or the whole source when it is not found. */
    private static function methodSource(string $source, string $method): string
    {
        if (preg_match('/function\s+' . preg_quote($method, '/') . '\s*\(/', $source, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return $source;
        }
        $start = (int) $m[0][1];
        $open = strpos($source, '{', $start);
        if ($open === false) {
            return $source;
        }
        $depth = 0;
        for ($i = $open, $n = strlen($source); $i < $n; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}' && --$depth === 0) {
                return '<?php ' . substr($source, $start, $i - $start + 1);
            }
        }

        return $source;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     * @param list<int> $argument
     */
    private static function isConstantFetch(array $tokens, array $argument): bool
    {
        return count($argument) === 3
            && is_array($tokens[$argument[1]]) && $tokens[$argument[1]][0] === T_DOUBLE_COLON
            && is_array($tokens[$argument[2]]) && $tokens[$argument[2]][0] === T_STRING;
    }

    /**
     * Whether the token at $i is `->` or `?->` followed by one of $methods and `(`.
     *
     * @param list<array{int, string, int}|string> $tokens
     * @param list<string> $methods
     */
    private static function isMethodCall(array $tokens, int $i, array $methods): bool
    {
        $token = $tokens[$i];
        if (!is_array($token) || ($token[0] !== T_OBJECT_OPERATOR && $token[0] !== T_NULLSAFE_OBJECT_OPERATOR)) {
            return false;
        }
        $name = self::nextMeaningful($tokens, $i + 1);
        if ($name === null || !is_array($tokens[$name]) || $tokens[$name][0] !== T_STRING) {
            return false;
        }
        if (!in_array($tokens[$name][1], $methods, true)) {
            return false;
        }
        $paren = self::nextMeaningful($tokens, $name + 1);

        return $paren !== null && $tokens[$paren] === '(';
    }

    /**
     * The meaningful token indexes of each top-level argument of the call
     * whose opening parenthesis is at $open.
     *
     * @param list<array{int, string, int}|string> $tokens
     * @return list<list<int>>
     */
    private static function arguments(array $tokens, int $open): array
    {
        $arguments = [];
        $current = [];
        $depth = 0;
        $count = count($tokens);
        for ($i = $open + 1; $i < $count; $i++) {
            $text = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if (in_array($text, ['(', '[', '{'], true) || (is_array($tokens[$i]) && $tokens[$i][0] === T_CURLY_OPEN)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($text === ',' && $depth === 0) {
                $arguments[] = $current;
                $current = [];
                continue;
            }
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $current[] = $i;
        }
        if ($current !== []) {
            $arguments[] = $current;
        }

        return $arguments;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function matching(array $tokens, int $open): ?int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $open; $i < $count; $i++) {
            if ($tokens[$i] === '(') {
                $depth++;
            } elseif ($tokens[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function nextMeaningful(array $tokens, int $from): ?int
    {
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function previousMeaningful(array $tokens, int $from): ?int
    {
        for ($i = $from; $i >= 0; $i--) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
