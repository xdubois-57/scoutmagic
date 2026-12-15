<?php

declare(strict_types=1);

namespace Tests\Core\Debug;

use PHPUnit\Framework\TestCase;

/**
 * What public/index.php journals about a measured request — read from the
 * raw file, like Tests\Modules\Finance\CampaignWorkbookBackfillWiringTest,
 * because no test boots the composition root.
 *
 * The two timeline lines once carried `$request->getPath()`, and a path
 * can be a capability (a personal calendar feed, a shared document, a
 * sign-in link) — readable by every admin in the journal and shipped in
 * the support package. They name the route pattern now
 * (Core\Debug\JournaledRequestPath); this keeps the concrete path from
 * coming back into either line, or into the checkpoint they both carry.
 */
final class RequestTimelineJournalWiringTest extends TestCase
{
    private string $indexPhp;

    protected function setUp(): void
    {
        $this->indexPhp = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');
    }

    /** @return array<string, array{0: string}> */
    public static function timelineEvents(): array
    {
        return ['the early hit' => ['debug_request_hit']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('timelineEvents')]
    public function testTheLineNeverCarriesTheRequestedPath(string $eventType): void
    {
        $call = $this->logCall($eventType);

        $this->assertStringNotContainsString('getPath()', $call, $eventType . ' must not journal the requested path');
        $this->assertStringNotContainsString("'path' =>", $call);
        $this->assertStringContainsString("'route' =>", $call);
    }

    public function testTheEndOfRequestLineNamesTheResolvedRoute(): void
    {
        $start = (int) strpos($this->indexPhp, 'RequestTimelineJournal::write(');
        $this->assertGreaterThan(0, $start, 'public/index.php no longer writes the end-of-request timeline');
        $preamble = substr($this->indexPhp, max(0, $start - 900), 900);
        $call = substr($this->indexPhp, $start, (int) strpos($this->indexPhp, "\n    );", $start) - $start);

        $this->assertStringContainsString('JournaledRequestPath::ofRoute(', $preamble);
        $this->assertStringContainsString('$frontController->getLastResolvedRoute()', $preamble);
        $this->assertStringContainsString('$timelineRoute', $call);
        $this->assertStringNotContainsString('getPath()', $call);

        // The line itself is written by RequestTimelineJournal (#1580):
        // it names the route, never the path.
        $writer = (string) file_get_contents(dirname(__DIR__, 3) . '/core/Debug/RequestTimelineJournal.php');
        $this->assertStringContainsString("'route' => \$route", $writer);
        $this->assertStringNotContainsString("'path' =>", $writer);
        $this->assertStringNotContainsString('getPath()', $writer);
    }

    public function testNoCheckpointCarriesThePath(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/RequestTimeline::mark\([^;]*getPath\(\)/s',
            $this->indexPhp,
            'a checkpoint is journaled with the timeline'
        );
    }

    public function testTheLinesWrittenBeforeAreScrubbedOnce(): void
    {
        $this->assertSame(1, substr_count($this->indexPhp, 'new \\Core\\Debug\\RequestTimelinePathScrub('));
    }

    /** The `$journalService->log(` call that writes $eventType, up to its closing `);`. */
    private function logCall(string $eventType): string
    {
        $at = strpos($this->indexPhp, "'" . $eventType . "',");
        $this->assertNotFalse($at, 'public/index.php no longer writes ' . $eventType);
        $end = strpos($this->indexPhp, "\n    );", $at);
        $this->assertNotFalse($end);

        return substr($this->indexPhp, $at, $end - $at);
    }
}
