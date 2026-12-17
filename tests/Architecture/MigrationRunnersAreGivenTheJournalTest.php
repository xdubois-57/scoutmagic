<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Every `new MigrationRunner(` in the application hands it the journal.
 *
 * Without one, a guarded drop the migration meets (`DROP EMPTY COLUMN`,
 * #1736) leaves no `schema_drop_deferred` or `schema_drop_executed` line —
 * and the schema hash is cached once the migration converges, so no later
 * pass can write what the first one skipped (#1862). The update and the
 * restore had no journal for exactly that reason, and so did the
 * configuration save, which nothing noticed: a call site that forgets the
 * argument compiles, passes every functional test and works.
 *
 * The one exception is the first-time install, whose `event_log` table is
 * created by the very migration being run.
 */
class MigrationRunnersAreGivenTheJournalTest extends TestCase
{
    /**
     * The one call that cannot have a journal, recognised by its own
     * arguments rather than by its file: SetupController builds another
     * runner, on an installed site, and that one must have it.
     */
    private const FRESH_INSTALL_MARKER = 'self::MIGRATION_SLICE_SECONDS';

    public function testNoCallSiteBuildsARunnerWithoutTheJournal(): void
    {
        $root = dirname(__DIR__, 2);
        $found = 0;
        $missing = [];

        foreach (['core', 'public'] as $directory) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($root) + 1);
                foreach ($this->constructorCalls((string) file_get_contents($file->getPathname())) as $call) {
                    $found++;
                    $isFreshInstall = $relative === 'core/Http/Controller/SetupController.php'
                        && str_contains($call, self::FRESH_INSTALL_MARKER);
                    if (!$isFreshInstall && stripos($call, 'journal') === false) {
                        $missing[] = $relative;
                    }
                }
            }
        }

        $this->assertGreaterThan(5, $found, 'The scan found almost no call site: its premise moved, check it.');
        $this->assertSame(
            [],
            $missing,
            'A MigrationRunner built without the journal cannot record a guarded drop; pass `journal:`.'
        );
    }

    /**
     * The argument text of every `new MigrationRunner(...)` in a source.
     *
     * @return list<string>
     */
    private function constructorCalls(string $source): array
    {
        $calls = [];
        $offset = 0;
        while (($start = strpos($source, 'new MigrationRunner(', $offset)) !== false) {
            $open = $start + strlen('new MigrationRunner(');
            $depth = 1;
            $i = $open;
            for ($length = strlen($source); $i < $length && $depth > 0; $i++) {
                $depth += match ($source[$i]) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };
            }
            $calls[] = substr($source, $open, $i - $open);
            $offset = $i;
        }

        return $calls;
    }
}
