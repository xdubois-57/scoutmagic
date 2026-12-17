<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Config;

use Core\Config\SettingRepository;
use Core\Database\MigrationResult;
use Core\Database\MigrationRunner;
use Core\Database\SchemaComparator;
use Core\Database\SchemaIntrospector;
use Core\Database\SqlParser;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * A core setting is held single by the engine production runs (issue #1808),
 * and an installed site that already holds one twice is settled by the real
 * migration.
 *
 * SQLite cannot show the defect: it is the unique index over a NULL that the
 * engine decides, and both engines say NULL is different from every NULL.
 */
#[Group('database')]
final class CoreSettingUniquenessOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private bool $rebuilt = false;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->rebuilt = false;
    }

    /**
     * `productionEngine()` empties the tables between tests, it does not
     * restore a schema: a test that rebuilt `settings` as the earlier release
     * had it leaves the next one without the unique key, whatever order the
     * suite runs in — and whether or not the test passed.
     */
    protected function tearDown(): void
    {
        if ($this->rebuilt) {
            $this->migrate();
        }
    }

    /** The premise: the composite index lets two core rows of one key in. */
    public function testThePremiseOfTheEngineHolds(): void
    {
        $insert = $this->pdo->prepare(
            "INSERT INTO settings (module_id, setting_key, label, description) VALUES (NULL, 'k', 'L', 'D')"
        );
        $insert->execute();
        $insert->execute();

        $this->assertSame(2, $this->rows('k'), 'a NULL module_id is never equal to another in a unique index');
    }

    public function testASecondFirstRegistrationOfACoreKeyIsRefusedByTheDatabase(): void
    {
        $repository = new SettingRepository($this->pdo);
        $repository->insert(null, 'privacy_policy_draft', '', 'text', 'L', 'D', null, null, false, 0);

        try {
            $repository->insert(null, 'privacy_policy_draft', '', 'text', 'L', 'D', null, null, false, 0);
            $this->fail('The second row of a core key must be refused.');
        } catch (\PDOException $e) {
            $this->assertSame('23000', $e->errorInfo[0] ?? '');
        }
        $this->assertSame(1, $this->rows('privacy_policy_draft'));

        // The same key under a module is another setting.
        $repository->insert('fees', 'privacy_policy_draft', '', 'text', 'L', 'D', null, null, false, 0);
        $repository->insert('camps', 'privacy_policy_draft', '', 'text', 'L', 'D', null, null, false, 0);
        $this->assertSame(1, $this->rows('privacy_policy_draft'));
    }

    public function testAnInstalledSiteHoldingACoreKeyTwiceIsSettledByTheMigration(): void
    {
        $this->rebuildAsBeforeTheKey();
        // Written by the repository, as cron does on the first tick after an
        // update, before it migrates: the column is not there yet, and the
        // insert must not stop on it.
        $repository = new SettingRepository($this->pdo);
        $repository->insert(null, 'privacy_policy_draft', 'first', 'text', 'L', 'D', null, null, false, 0);
        $repository->insert(null, 'site_name', 'Unité', 'text', 'L', 'D', null, null, false, 0);
        $repository->insert(null, 'privacy_policy_draft', 'first', 'text', 'L', 'D', null, null, false, 0);
        $repository->insert('fees', 'privacy_policy_draft', 'module', 'text', 'L', 'D', null, null, false, 0);

        $result = $this->migrate();

        $this->assertSame([], $result->warnings);
        $this->assertSame(
            [
                ['privacy_policy_draft', 'privacy_policy_draft', 'first'],
                ['site_name', 'site_name', 'Unité'],
                ['privacy_policy_draft', null, 'module'],
            ],
            $this->pdo->query(
                "SELECT setting_key, core_setting_key, setting_value FROM settings
                 WHERE setting_key IN ('privacy_policy_draft', 'site_name') ORDER BY id"
            )->fetchAll(\PDO::FETCH_NUM)
        );
        $this->assertSame(['core_setting_key'], $this->indexColumns('uq_settings_core_key'));

        // What the duplicates broke: a swap from what was read succeeds, again and again.
        $this->assertTrue($repository->replaceIfUnchanged(null, 'privacy_policy_draft', 'first', 'second'));
        $this->assertTrue($repository->replaceIfUnchanged(null, 'privacy_policy_draft', 'second', 'third'));

        // Settled once: a second pass has nothing left to do.
        $second = $this->migrate();
        $this->assertSame([], $second->warnings);
        $this->assertSame([], $second->executedStatements);
    }

    /**
     * The swap over rows the migration has not settled yet — what an
     * installed site runs between the code and its migration on a host that
     * deploys them apart — still answers truthfully on the real engine.
     */
    public function testACompareAndSwapOverUnsettledDuplicatesIsTrueOnTheEngine(): void
    {
        $this->rebuildAsBeforeTheKey();
        $this->pdo->exec(
            "INSERT INTO settings (module_id, setting_key, setting_value, label, description) VALUES
             (NULL, 'k', 'a', 'L', 'D'), (NULL, 'k', 'a', 'L', 'D')"
        );
        // The column exists (the swap reads by id, not by it), unfilled.
        $this->pdo->exec('ALTER TABLE settings ADD COLUMN core_setting_key VARCHAR(100) NULL');

        $this->assertTrue((new SettingRepository($this->pdo))->replaceIfUnchanged(null, 'k', 'a', 'b'));
    }

    private function rows(string $key): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM settings WHERE module_id IS NULL AND setting_key = ?');
        $stmt->execute([$key]);

        return (int) $stmt->fetchColumn();
    }

    /** `settings` as the release before the key had it: no column, no unique index on it. */
    private function rebuildAsBeforeTheKey(): void
    {
        $this->rebuilt = true;
        $this->pdo->exec('DROP TABLE settings');
        $this->pdo->exec(
            'CREATE TABLE settings (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                module_id VARCHAR(50),
                setting_key VARCHAR(100) NOT NULL,
                setting_value TEXT,
                default_value TEXT,
                setting_type VARCHAR(20) NOT NULL DEFAULT \'text\',
                label VARCHAR(200) NOT NULL,
                description TEXT NOT NULL,
                validation_regex VARCHAR(255),
                select_options JSON,
                editable BOOLEAN NOT NULL DEFAULT TRUE,
                sort_order INT NOT NULL DEFAULT 0,
                UNIQUE INDEX idx_module_key (module_id, setting_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    private function migrate(): MigrationResult
    {
        $connection = $this->productionEngineSchemaConnection();

        return (new MigrationRunner(
            $connection,
            new SchemaIntrospector($connection->getPdo()),
            new SchemaComparator(),
            new SqlParser()
        ))->migrate([dirname(__DIR__, 3) . '/schema/core.sql']);
    }

    /**
     * @return list<string>
     */
    private function indexColumns(string $index): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT column_name FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = 'settings' AND index_name = ?
              ORDER BY seq_in_index"
        );
        $stmt->execute([$index]);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }
}
