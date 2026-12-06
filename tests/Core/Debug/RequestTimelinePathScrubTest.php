<?php

declare(strict_types=1);

namespace Tests\Core\Debug;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Debug\RequestTimelinePathScrub;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\UsesProductionEngine;

/**
 * The one-time removal of the concrete paths that request timelines wrote
 * into the journal before they named the route pattern instead. A path can
 * be a capability (a personal calendar feed, a shared document), so what
 * must hold is that no line of those two event types keeps one — in its
 * description, its context or a checkpoint — while every other line, and
 * every other field of those lines, is left exactly as it was.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RequestTimelinePathScrubTest extends TestCase
{
    use UsesProductionEngine;

    private const SECRET = 'Zx81secretTokenValue0000';

    private \PDO $pdo;
    private SettingService $settings;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settings = new SettingService(new SettingRepository($this->pdo));
    }

    public function testATimelineLineLosesItsPathEverywhereAndKeepsEverythingElse(): void
    {
        $id = $this->insertOldTimeline($this->pdo, '/calendar/feed/personal/' . self::SECRET . '.ics');

        $this->assertSame(1, $this->scrub($this->pdo)->ensure());

        $row = $this->row($this->pdo, $id);
        $this->assertStringNotContainsString(self::SECRET, $row['description'] . $row['context']);
        $this->assertSame('Chronologie détaillée de requête (fenêtre de mesure) : GET /calendar/…', $row['description']);
        // assertEquals: MySQL 8 reorders the keys of a JSON object.
        $this->assertEquals([
            'method' => 'GET',
            'route' => '/calendar/…',
            'role' => 'public',
            'timeline' => [
                ['label' => 'request_parsed', 't_ms' => 1.5, 'mem_mb' => 2.0, 'sql' => 0, 'sql_ms' => 0],
                ['label' => 'controller_dispatch_done', 't_ms' => 40.5, 'mem_mb' => 4.0, 'sql' => 3, 'sql_ms' => 1.5],
            ],
        ], json_decode($row['context'], true));
        $this->assertSame('debug_request_timeline', $row['event_type']);
        $this->assertSame('2026-11-30 10:00:00', $row['logged_at']);
    }

    public function testTheEarlyDebugHitLineIsScrubbedToo(): void
    {
        $id = $this->insert($this->pdo, 'debug_request_hit', 'Requête en cours (?debug=1) : GET /document/' . self::SECRET, [
            'method' => 'GET',
            'path' => '/document/' . self::SECRET,
            'timeline_so_far' => [['label' => 'request_parsed', 't_ms' => 1.0, 'path' => '/document/' . self::SECRET]],
        ]);

        $this->scrub($this->pdo)->ensure();

        $row = $this->row($this->pdo, $id);
        $this->assertStringNotContainsString(self::SECRET, $row['description'] . $row['context']);
        $this->assertSame('Requête en cours (?debug=1) : GET /document/…', $row['description']);
        $this->assertEquals([
            'method' => 'GET',
            'route' => '/document/…',
            'timeline_so_far' => [['label' => 'request_parsed', 't_ms' => 1.0]],
        ], json_decode($row['context'], true));
    }

    /**
     * A line written since the fix already names its route pattern, and
     * any other event type is none of this pass's business.
     */
    public function testLinesWithoutAPathAndOtherEventsAreLeftAlone(): void
    {
        $recent = $this->insert(
            $this->pdo,
            'debug_request_timeline',
            'Chronologie détaillée de requête (?debug=1) : GET /members/{id}',
            ['method' => 'GET', 'route' => '/members/{id}', 'timeline' => [['label' => 'request_parsed', 't_ms' => 1.0]]]
        );
        $other = $this->insert($this->pdo, 'login_success', 'Connexion : GET /document/' . self::SECRET, [
            'path' => '/document/' . self::SECRET,
        ]);
        $before = [$this->row($this->pdo, $recent), $this->row($this->pdo, $other)];

        $this->assertSame(0, $this->scrub($this->pdo)->ensure());

        $this->assertSame($before, [$this->row($this->pdo, $recent), $this->row($this->pdo, $other)]);
    }

    public function testItRunsOnceJournalsACountAndThenCostsNothing(): void
    {
        $this->insertOldTimeline($this->pdo, '/locations/suivi/12/' . self::SECRET);

        $this->assertSame(1, $this->scrub($this->pdo)->ensure());
        $this->assertSame('1', (string) $this->settings->get(RequestTimelinePathScrub::DONE_FLAG));
        $logged = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'request_timeline_paths_scrubbed'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['{"count":1}'], $logged);

        // Once the flag is up nothing is read any more.
        $this->insertOldTimeline($this->pdo, '/locations/suivi/12/' . self::SECRET);
        $this->assertSame(0, $this->scrub($this->pdo)->ensure());
    }

    /** More lines than one batch: every one of them is reached. */
    public function testEveryLineIsReachedBeyondOneBatch(): void
    {
        for ($i = 0; $i < 450; $i++) {
            $this->insertOldTimeline($this->pdo, '/document/' . self::SECRET . $i);
        }

        $this->assertSame(450, $this->scrub($this->pdo)->ensure());
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE description LIKE '%" . self::SECRET . "%' OR context LIKE '%"
                . self::SECRET . "%'"
        )->fetchColumn());
    }

    /**
     * `event_log.context` is a JSON column on the engines production runs,
     * which re-serialise what they store: the rewrite must still decode,
     * and leave no path behind, there.
     */
    public function testOnTheProductionEngine(): void
    {
        $pdo = $this->productionEngine();
        $settings = new SettingService(new SettingRepository($pdo));
        $id = $this->insertOldTimeline($pdo, '/calendar/feed/personal/' . self::SECRET . '.ics');

        $scrub = new RequestTimelinePathScrub(new JournalRepository($pdo), $settings);
        $this->assertSame(1, $scrub->ensure());

        $row = $this->row($pdo, $id);
        $this->assertStringNotContainsString(self::SECRET, $row['description'] . $row['context']);
        $decoded = json_decode($row['context'], true);
        $this->assertIsArray($decoded);
        $this->assertSame('/calendar/…', $decoded['route']);
        $this->assertArrayNotHasKey('path', $decoded);
        $this->assertSame('1', (string) $settings->get(RequestTimelinePathScrub::DONE_FLAG));
    }

    public function testScrubIsIdempotent(): void
    {
        $once = RequestTimelinePathScrub::scrub(
            'Chronologie détaillée de requête (?debug=1) : POST /auth/magic/' . self::SECRET,
            (string) json_encode(['method' => 'POST', 'path' => '/auth/magic/' . self::SECRET])
        );
        $this->assertNotNull($once);
        $this->assertSame('Chronologie détaillée de requête (?debug=1) : POST /auth/…', $once['description']);
        $this->assertNull(RequestTimelinePathScrub::scrub($once['description'], $once['context']));
    }

    public function testADescriptionWithoutAReadableContextIsStillCut(): void
    {
        $scrubbed = RequestTimelinePathScrub::scrub('Requête en cours (?debug=1) : GET /document/' . self::SECRET, null);

        $this->assertSame(
            ['description' => 'Requête en cours (?debug=1) : GET /document/…', 'context' => null],
            $scrubbed
        );
    }

    private function scrub(\PDO $pdo): RequestTimelinePathScrub
    {
        $repository = new JournalRepository($pdo);

        return new RequestTimelinePathScrub($repository, $this->settings, new JournalService($repository));
    }

    /** A line exactly as public/index.php wrote it before the fix. */
    private function insertOldTimeline(\PDO $pdo, string $path): int
    {
        return $this->insert($pdo, 'debug_request_timeline', 'Chronologie détaillée de requête (fenêtre de mesure) : GET ' . $path, [
            'method' => 'GET',
            'path' => $path,
            'role' => 'public',
            'timeline' => [
                ['label' => 'request_parsed', 't_ms' => 1.5, 'mem_mb' => 2.0, 'sql' => 0, 'sql_ms' => 0, 'path' => $path],
                ['label' => 'controller_dispatch_done', 't_ms' => 40.5, 'mem_mb' => 4.0, 'sql' => 3, 'sql_ms' => 1.5],
            ],
        ]);
    }

    /** @param array<string, mixed> $context */
    private function insert(\PDO $pdo, string $type, string $description, array $context): int
    {
        $pdo->prepare(
            'INSERT INTO event_log (logged_at, category, event_type, level, description, context) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute(['2026-11-30 10:00:00', 'core', $type, 'info', $description, json_encode($context)]);

        return (int) $pdo->lastInsertId();
    }

    /** @return array<string, string> */
    private function row(\PDO $pdo, int $id): array
    {
        $stmt = $pdo->prepare('SELECT logged_at, event_type, description, context FROM event_log WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return array_map('strval', $row);
    }
}
