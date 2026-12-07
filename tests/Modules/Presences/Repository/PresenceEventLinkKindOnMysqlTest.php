<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Repository;

use Core\Database\MigrationRunner;
use Core\Database\SchemaComparator;
use Core\Database\SchemaFiles;
use Core\Database\SchemaIntrospector;
use Core\Database\SqlParser;
use Modules\Presences\Repository\PresenceEventLinkRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * `presences_event_links` gained a `kind` (issue #1713, D13), and its
 * UNIQUE index on the event alone became one on (event, kind) — on the
 * engine production runs, through the real migration, over a table an
 * installed site already has rows in.
 *
 * The index is the trap: indexes are matched by name only and never
 * dropped by the diff, so without `modules/presences/drops.sql` the old
 * one would stay on every installed site and refuse an evening's second
 * code — while a fresh install, and every SQLite test, would be fine.
 */
#[Group('database')]
final class PresenceEventLinkKindOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
    }

    public function testAnInstalledTableIsMigratedWithItsRowsKeptAsSheetLinks(): void
    {
        $this->rebuildAsBeforeTheKind();
        $this->pdo->exec(
            "INSERT INTO presences_event_links (calendar_event_id, short_code, created_at)
             VALUES (10, 'K7m2Qa', '2026-01-10 18:00:00'), (11, 'Z3p9Wb', '2026-01-17 18:00:00')"
        );

        $result = $this->migrate();

        self::assertSame([], $result->warnings);
        self::assertContains(
            'ALTER TABLE `presences_event_links` DROP INDEX `idx_presences_link_event`',
            $result->executedStatements
        );
        // assertEquals: whether an INT comes back as int or string is the driver's choice.
        self::assertEquals(
            [[10, 'K7m2Qa', 'sheet'], [11, 'Z3p9Wb', 'sheet']],
            $this->pdo->query(
                'SELECT calendar_event_id, short_code, kind FROM presences_event_links ORDER BY calendar_event_id'
            )->fetchAll(\PDO::FETCH_NUM)
        );
        $indexes = $this->indexes();
        self::assertArrayNotHasKey('idx_presences_link_event', $indexes);
        self::assertSame(['calendar_event_id', 'kind'], $indexes['idx_presences_link_event_kind'] ?? null);

        // What the old index refused: the same evening's families' code.
        $links = new PresenceEventLinkRepository($this->pdo);
        $links->rememberCode(10, 'Fam123', PresenceEventLinkRepository::KIND_FAMILY);
        self::assertSame('K7m2Qa', $links->findCode(10, PresenceEventLinkRepository::KIND_SHEET));
        self::assertSame('Fam123', $links->findCode(10, PresenceEventLinkRepository::KIND_FAMILY));

        // Migrated once: a second pass has nothing left to do.
        $second = $this->migrate();
        self::assertSame([], $second->warnings);
        self::assertSame([], $second->executedStatements);
    }

    /**
     * The UNIQUE on (event, kind) still settles the race of two agendas:
     * the loser takes the winner's code, of its own kind.
     */
    public function testTheRaceIsSettledPerKind(): void
    {
        $links = new PresenceEventLinkRepository($this->pdo);

        self::assertSame('K7m2Qa', $links->rememberCode(10, 'K7m2Qa', PresenceEventLinkRepository::KIND_SHEET));
        self::assertSame('Fam123', $links->rememberCode(10, 'Fam123', PresenceEventLinkRepository::KIND_FAMILY));
        self::assertSame('K7m2Qa', $links->rememberCode(10, 'Lost01', PresenceEventLinkRepository::KIND_SHEET));
        self::assertSame('Fam123', $links->rememberCode(10, 'Lost02', PresenceEventLinkRepository::KIND_FAMILY));
    }

    public function testCodesAreReadForSeveralEventsOfOneKindAtOnce(): void
    {
        $links = new PresenceEventLinkRepository($this->pdo);
        $links->rememberCode(10, 'Fam010', PresenceEventLinkRepository::KIND_FAMILY);
        $links->rememberCode(11, 'Fam011', PresenceEventLinkRepository::KIND_FAMILY);
        $links->rememberCode(11, 'She011', PresenceEventLinkRepository::KIND_SHEET);
        $links->rememberCode(12, 'Fam012', PresenceEventLinkRepository::KIND_FAMILY);

        self::assertSame(
            [10 => 'Fam010', 11 => 'Fam011'],
            $links->findCodes([10, 11, 13], PresenceEventLinkRepository::KIND_FAMILY)
        );
        self::assertSame([11 => 'She011'], $links->findCodes([10, 11], PresenceEventLinkRepository::KIND_SHEET));
        self::assertSame([], $links->findCodes([], PresenceEventLinkRepository::KIND_SHEET));
    }

    /** The table as the release before #1713 created it. */
    private function rebuildAsBeforeTheKind(): void
    {
        $this->pdo->exec('DROP TABLE presences_event_links');
        $this->pdo->exec(
            'CREATE TABLE presences_event_links (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                calendar_event_id INT UNSIGNED NOT NULL,
                short_code VARCHAR(16) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE INDEX idx_presences_link_event (calendar_event_id),
                UNIQUE INDEX idx_presences_link_code (short_code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    private function migrate(): \Core\Database\MigrationResult
    {
        $connection = $this->productionEngineSchemaConnection();

        return (new MigrationRunner(
            $connection,
            new SchemaIntrospector($connection->getPdo()),
            new SchemaComparator(),
            new SqlParser()
        ))->migrate([dirname(__DIR__, 4) . '/modules/presences/schema.sql']);
    }

    /**
     * @return array<string, list<string>>
     */
    private function indexes(): array
    {
        $stmt = $this->pdo->query(
            "SELECT index_name, column_name FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = 'presences_event_links'
              ORDER BY index_name, seq_in_index"
        );
        $indexes = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$name, $column]) {
            $indexes[(string) $name][] = (string) $column;
        }

        return $indexes;
    }
}
