<?php

declare(strict_types=1);

namespace Tests\Core\Journal;

use Core\Journal\JournalRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\UsesProductionEngine;

/**
 * Most of this runs on the SQLite helper. The two tests about what the
 * declared schema refuses — a foreign key, an ENUM — run on the real engine
 * instead, against `event_log` as the migration builds it
 * (`Tests\UsesProductionEngine`): SQLite's copy enforces neither.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class JournalRepositoryTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private JournalRepository $repo;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->repo = new JournalRepository($this->pdo);
    }

    public function testInsertCreatesEntry(): void
    {
        $this->repo->insert('core', 'test_event', 'info', 'Test description', null, null);

        $stmt = $this->pdo->query('SELECT COUNT(*) FROM event_log');
        $this->assertNotFalse($stmt);
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    public function testInsertWithContext(): void
    {
        $context = json_encode(['key' => 'value']);
        $this->repo->insert('core', 'test_event', 'security', 'With context', $context, 1);

        $stmt = $this->pdo->query('SELECT * FROM event_log LIMIT 1');
        $this->assertNotFalse($stmt);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('security', $row['level']);
        $this->assertSame('{"key":"value"}', $row['context']);
    }

    /**
     * The latest entry of one event type — what the « Dernière bascule »
     * line of the Année scoute page reads — newest by date, the id
     * breaking a tie within the same second, other types ignored.
     */
    /**
     * Keyset pages of the entries of some event types, oldest first; any
     * other type or category is left out.
     */
    public function testFindEntriesOfTypesAfterPagesByIdOverTheGivenTypesOnly(): void
    {
        $this->repo->insert('core', 'debug_request_hit', 'info', 'A', '{"a":1}', null);
        $this->repo->insert('core', 'login_success', 'info', 'B', null, null);
        $this->repo->insert('core', 'debug_request_timeline', 'info', 'C', null, null);
        $this->repo->insert('other', 'debug_request_timeline', 'info', 'D', null, null);
        $this->repo->insert('core', 'debug_request_timeline', 'info', 'E', null, null);
        $types = ['debug_request_timeline', 'debug_request_hit'];

        $first = $this->repo->findEntriesOfTypesAfter('core', $types, 0, 2);
        $this->assertSame(['A', 'C'], array_column($first, 'description'));
        $this->assertSame('{"a":1}', $first[0]['context']);
        $this->assertNull($first[1]['context']);

        $second = $this->repo->findEntriesOfTypesAfter('core', $types, $first[1]['id'], 2);
        $this->assertSame(['E'], array_column($second, 'description'));
        $this->assertSame([], $this->repo->findEntriesOfTypesAfter('core', [], 0, 2));
    }

    public function testRedactEntryRewritesWhatTheEntrySaysAndNothingElse(): void
    {
        $this->repo->insert('core', 'debug_request_hit', 'security', 'Avant', '{"path":"/x/y"}', null, '192.0.2.1');
        $before = $this->pdo->query('SELECT * FROM event_log')->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($before);

        $this->repo->redactEntry((int) $before['id'], 'Après', '{"route":"/x/…"}');

        $after = $this->pdo->query('SELECT * FROM event_log')->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($after);
        $this->assertSame('Après', $after['description']);
        $this->assertSame('{"route":"/x/…"}', $after['context']);
        unset($before['description'], $before['context'], $after['description'], $after['context']);
        $this->assertSame($before, $after);
    }

    public function testFindLatestEventReturnsTheNewestOfThatTypeOnly(): void
    {
        $this->assertNull($this->repo->findLatestEvent('core', 'scout_year_public_activated'));

        $stmt = $this->pdo->prepare(
            "INSERT INTO event_log (logged_at, category, event_type, level, description) VALUES (?, ?, ?, 'security', ?)"
        );
        $stmt->execute(['2025-08-20 10:00:00', 'core', 'scout_year_public_activated', 'first']);
        $stmt->execute(['2026-08-20 10:00:00', 'core', 'scout_year_public_activated', 'second']);
        $stmt->execute(['2026-08-20 10:00:00', 'core', 'scout_year_public_activated', 'third, same second']);
        $stmt->execute(['2026-09-01 10:00:00', 'core', 'scout_year_staff_activated', 'other type']);
        $stmt->execute(['2026-09-01 10:00:00', 'rental', 'scout_year_public_activated', 'other category']);

        $row = $this->repo->findLatestEvent('core', 'scout_year_public_activated');

        $this->assertSame('third, same second', $row['description'] ?? null);
    }

    public function testFindAddressesGivesEachOnceForTheTypesAndThePeriodAsked(): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO event_log (logged_at, ip_address, category, event_type, level, description)
             VALUES (?, ?, ?, ?, 'security', '')"
        );
        foreach (
            [
                ['2026-08-20 10:00:00', '203.0.113.9', 'core', 'waf_probe'],
                ['2026-08-21 10:00:00', '203.0.113.9', 'core', 'waf_burst'],
                ['2026-08-21 10:00:00', '2001:db8::7', 'core', 'waf_burst'],
                ['2026-08-21 10:00:00', null, 'core', 'waf_burst'],
                ['2026-08-19 23:59:59', '198.51.100.1', 'core', 'waf_probe'],
                ['2026-08-21 10:00:00', '198.51.100.2', 'core', 'login_success'],
                ['2026-08-21 10:00:00', '198.51.100.3', 'rental', 'waf_probe'],
            ] as $row
        ) {
            $stmt->execute($row);
        }

        $this->assertSame(
            ['2001:db8::7', '203.0.113.9'],
            $this->repo->findAddresses('core', ['waf_probe', 'waf_burst'], '2026-08-20 00:00:00')
        );
        $this->assertSame([], $this->repo->findAddresses('core', [], '2026-08-20 00:00:00'));
    }

    public function testDeleteOlderThan(): void
    {
        // Seeded from PHP, not SQLite's datetime('now'): deleteOlderThan()
        // computes its cutoff on the application clock (Core\Config\AppClock)
        // and SQLite's own clock is UTC whatever that is.
        $stmt = $this->pdo->prepare(
            "INSERT INTO event_log (logged_at, category, event_type, level, description)
             VALUES (?, 'core', 'old', 'info', 'Old entry')"
        );
        $stmt->execute([(new \DateTimeImmutable('-100 days'))->format('Y-m-d H:i:s')]);

        // Insert recent entry
        $this->repo->insert('core', 'recent', 'info', 'Recent entry', null, null);

        $deleted = $this->repo->deleteOlderThan(90);
        $this->assertSame(1, $deleted);

        $stmt = $this->pdo->query('SELECT COUNT(*) FROM event_log');
        $this->assertNotFalse($stmt);
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    /**
     * Regression: a session can outlive the account it points to — e.g. a
     * database wipe-and-reinstall (SetupController::backupAndEmptyDatabase())
     * leaves old browser sessions holding a user_account_id that no longer
     * exists once the schema is recreated. This fataled every single page
     * with an uncaught FK-violation PDOException, since journal logging
     * runs on essentially every request. Needs a real MySQL connection —
     * the SQLite helper used by every other test in this file doesn't
     * enforce foreign keys, so it can't reproduce SQLSTATE 23000 at all.
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testInsertSurvivesAForeignKeyViolationOnAStaleUserAccountId(): void
    {
        $pdo = $this->productionEngine();

        $repo = new JournalRepository($pdo);
        $repo->insert('core', 'stale_session_test', 'info', 'Description', null, 999999);

        $row = $pdo->query('SELECT * FROM event_log ORDER BY id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertNull($row['user_account_id']);
        $this->assertSame('stale_session_test', $row['event_type']);
    }

    /**
     * `event_log.level` is an ENUM, so an unlisted value is not "stored
     * oddly" — MySQL refuses the row outright in strict mode. The level
     * Core\Http\ErrorHandler writes for an uncaught throwable therefore
     * has to be checked against the REAL declared schema, not against the
     * SQLite helper every other test in this file uses (its `level` is a
     * TEXT column that would accept anything, including a typo).
     *
     * The filter is asserted in the same test on purpose: the journal
     * page's new « Erreur » choice is worth nothing if the rows it selects
     * are not exactly the rows written at that level.
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testTheDeclaredSchemaStoresAndFiltersTheErrorLevel(): void
    {
        $pdo = $this->productionEngine();

        $repo = new JournalRepository($pdo);
        $repo->insert('core', 'uncaught_error', 'error', 'Erreur non interceptée : RuntimeException', null, null);
        $repo->insert('core', 'login_success', 'info', 'Connexion réussie', null, null);

        $row = $pdo->query("SELECT * FROM event_log WHERE event_type = 'uncaught_error'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame('error', $row['level']);

        $errors = $repo->search(null, 'error');
        $this->assertCount(1, $errors);
        $this->assertSame('uncaught_error', $errors[0]['event_type']);
        $this->assertSame(1, $repo->count(null, 'error'));

        // And the level filter still excludes it from the other levels.
        $this->assertSame(1, $repo->count(null, 'info'));
        $this->assertSame(0, $repo->count(null, 'security'));
    }

    /**
     * `logged_at` has one-second precision, and a scheduler pass writes
     * several lines inside one second: without `id` as a second key the
     * engine may order them differently from one page to the next, so a
     * line could show on two pages and another on none (issue #1450).
     */
    public function testSearchBreaksATieOnTheDateByIdNewestFirst(): void
    {
        foreach (['first', 'second', 'third'] as $type) {
            $this->repo->insert('core', $type, 'info', 'Tie ' . $type, null, null);
        }
        $this->pdo->exec("UPDATE event_log SET logged_at = '2026-11-27 03:00:00'");

        $this->assertSame(['third', 'second', 'first'], array_column($this->repo->search(), 'event_type'));
        $this->assertSame(['second'], array_column($this->repo->search(limit: 1, offset: 1), 'event_type'));
    }

    /** The « Type » filter of /admin/journal: one key, and the list it is chosen from. */
    public function testFiltersOnTheEventTypeAndListsTheDistinctTypes(): void
    {
        $this->repo->insert('core', 'auto_backup_failed', 'error', 'Échec de la sauvegarde automatique', null, null);
        $this->repo->insert('core', 'scheduler_task_done', 'info', 'Tâche planifiée terminée', null, null);
        $this->repo->insert('core', 'scheduler_task_done', 'info', 'Tâche planifiée terminée', null, null);

        $this->assertSame(['auto_backup_failed', 'scheduler_task_done'], $this->repo->getDistinctEventTypes());

        $rows = $this->repo->search(eventType: 'auto_backup_failed');
        $this->assertCount(1, $rows);
        $this->assertSame('auto_backup_failed', $rows[0]['event_type']);
        $this->assertSame(2, $this->repo->count(eventType: 'scheduler_task_done'));
        $this->assertSame(3, $this->repo->count());
    }

    /** Issue #2145: the firewall page links to all its detections at once. */
    public function testATrailingStarFiltersOnAFamilyOfEventTypes(): void
    {
        $this->repo->insert('core', 'waf_probe', 'security', 'a', null, null);
        $this->repo->insert('core', 'waf_honeypot', 'security', 'b', null, null);
        $this->repo->insert('core', 'firewall_mode_changed', 'security', 'c', null, null);
        // The underscore is a letter here, not a wildcard.
        $this->repo->insert('core', 'wafer_ordered', 'security', 'd', null, null);

        $types = array_column($this->repo->search(eventType: 'waf_*'), 'event_type');
        sort($types);

        $this->assertSame(['waf_honeypot', 'waf_probe'], $types);
        $this->assertSame(2, $this->repo->count(eventType: 'waf_*'));
    }

    /**
     * Issue #1531: one account's occurrences of one event since a moment,
     * optionally at one level — the counter behind the bounded
     * « nouvel appareil de notification » alerts.
     */
    public function testCountAccountEventsSinceCountsOneAccountOneEventFromAMoment(): void
    {
        $this->pdo->exec(
            "INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES ('a', 'ia'), ('b', 'ib')"
        );
        $ids = array_map('intval', $this->pdo->query('SELECT id FROM user_accounts ORDER BY id')
            ->fetchAll(\PDO::FETCH_COLUMN));
        [$mine, $theirs] = $ids;
        $this->repo->insert('core', 'push_subscription_created', 'security', 'x', null, $mine);
        $this->repo->insert('core', 'push_subscription_created', 'security', 'x', null, $mine);
        $this->repo->insert('core', 'push_subscription_created', 'info', 'x', null, $mine);
        $this->repo->insert('core', 'push_subscription_created', 'security', 'x', null, $theirs);
        $this->repo->insert('core', 'other_event', 'security', 'x', null, $mine);
        $this->pdo->prepare(
            'UPDATE event_log SET logged_at = ? WHERE id = (SELECT MIN(id) FROM (SELECT id FROM event_log) t)'
        )->execute([(new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s')]);
        $since = (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s');

        $type = 'push_subscription_created';
        $this->assertSame(1, $this->repo->countAccountEventsSince('core', $type, $mine, $since, 'security'));
        $this->assertSame(2, $this->repo->countAccountEventsSince('core', $type, $mine, $since));
        $this->assertSame(1, $this->repo->countAccountEventsSince('core', $type, $theirs, $since));
    }
}
