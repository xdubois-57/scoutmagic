<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Database\Connection;
use Core\Database\DeploymentMigration;
use Core\Database\ScoutYearLabelDuplicates;
use Core\Journal\JournalService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * An installation that already holds the same scout year twice (#1509) gets
 * it cleared before the unique key on `scout_years.label` is added — and
 * keeps what carries data.
 *
 * Built on a small hand-written schema rather than the whole of
 * schema/core.sql: what is measured is the migration's behaviour over the
 * duplicate, and a scratch table that references the year stands in for the
 * two hundred real ones.
 */
#[Group('database')]
final class ScoutYearLabelDuplicatesTest extends TestCase
{
    use UsesProductionEngine;

    private Connection $connection;
    private \PDO $pdo;
    private string $baseDir = '';

    protected function setUp(): void
    {
        $this->connection = self::productionEngineConnection();
        $this->pdo = $this->connection->getPdo();
        $this->dropAllTables();

        $this->pdo->exec(
            'CREATE TABLE scout_years (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                label VARCHAR(20) NOT NULL,
                start_date DATE NOT NULL,
                end_date DATE NOT NULL,
                is_current BOOLEAN NOT NULL DEFAULT FALSE,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB'
        );
        // One reference by a declared key (cascading, like two real ones),
        // one by name only, as a module's table may.
        $this->pdo->exec(
            'CREATE TABLE year_probe_keyed (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                year_ref INT UNSIGNED NOT NULL,
                CONSTRAINT fk_probe_year FOREIGN KEY (year_ref) REFERENCES scout_years(id) ON DELETE CASCADE
            ) ENGINE=InnoDB'
        );
        $this->pdo->exec(
            'CREATE TABLE year_probe_named '
            . '(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, scout_year_id INT UNSIGNED NOT NULL)'
        );

        $this->baseDir = sys_get_temp_dir() . '/scout_year_dupes_' . uniqid();
        mkdir($this->baseDir . '/schema', 0777, true);
        file_put_contents(
            $this->baseDir . '/schema/core.sql',
            "CREATE TABLE scout_years (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    label VARCHAR(20) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    is_current BOOLEAN NOT NULL DEFAULT FALSE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX uq_scout_years_label (label)
) ENGINE=InnoDB;\n"
        );
    }

    protected function tearDown(): void
    {
        $this->dropAllTables();
        if ($this->baseDir !== '') {
            @unlink($this->baseDir . '/schema/core.sql');
            @rmdir($this->baseDir . '/schema');
            @rmdir($this->baseDir);
        }
    }

    private function dropAllTables(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            $this->pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function addYear(string $label = '2026-2027'): int
    {
        $this->pdo->prepare(
            'INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 1)'
        )->execute([$label, '2026-09-01', '2027-08-31']);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<int> */
    private function ids(string $label = '2026-2027'): array
    {
        $stmt = $this->pdo->prepare('SELECT id FROM scout_years WHERE label = ? ORDER BY id');
        $stmt->execute([$label]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testTwoEmptyDuplicatesLeaveTheOldestAndSayWhatWasRemoved(): void
    {
        $first = $this->addYear();
        $second = $this->addYear();
        $other = $this->addYear('2025-2026');

        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->once())->method('log')->with(
            'core',
            'scout_year_duplicate_merged',
            'warning',
            $this->anything(),
            ['kept_id' => $first, 'removed_id' => $second]
        );

        $this->assertSame([], ScoutYearLabelDuplicates::resolve($this->pdo, $journal));
        $this->assertSame([$first], $this->ids());
        $this->assertSame([$other], $this->ids('2025-2026'), 'a year that is not duplicated is left alone');
    }

    public function testTheDuplicateThatCarriesDataIsTheOneKeptWhateverItsId(): void
    {
        $empty = $this->addYear();
        $used = $this->addYear();
        $this->pdo->exec('INSERT INTO year_probe_keyed (year_ref) VALUES (' . $used . ')');

        $this->assertSame([], ScoutYearLabelDuplicates::resolve($this->pdo));

        $this->assertSame([$used], $this->ids());
        $this->assertNotContains($empty, $this->ids());
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM year_probe_keyed')->fetchColumn(),
            'the cascading key must not have taken the data with it'
        );
    }

    public function testAColumnNamedScoutYearIdCountsEvenWithoutAForeignKey(): void
    {
        $empty = $this->addYear();
        $used = $this->addYear();
        $this->pdo->exec('INSERT INTO year_probe_named (scout_year_id) VALUES (' . $used . ')');

        ScoutYearLabelDuplicates::resolve($this->pdo);

        $this->assertSame([$used], $this->ids());
        $this->assertNotContains($empty, $this->ids());
    }

    public function testTwoDuplicatesThatBothCarryDataAreLeftForTheUnitToMerge(): void
    {
        $first = $this->addYear();
        $second = $this->addYear();
        $this->pdo->exec('INSERT INTO year_probe_keyed (year_ref) VALUES (' . $first . ')');
        $this->pdo->exec('INSERT INTO year_probe_named (scout_year_id) VALUES (' . $second . ')');

        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->once())->method('log')->with(
            'core',
            'scout_year_duplicate_unmerged',
            'warning',
            $this->anything(),
            ['label' => '2026-2027', 'year_ids' => $first . ',' . $second]
        );

        $warnings = ScoutYearLabelDuplicates::resolve($this->pdo, $journal);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('2026-2027', $warnings[0]);
        $this->assertSame([$first, $second], $this->ids(), 'nothing is deleted when both hold data');
    }

    /** A journal that throws must not abort the migration after a duplicate is already gone. */
    public function testAFailingJournalNeverBlocksTheCleanUp(): void
    {
        $first = $this->addYear();
        $this->addYear();

        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willThrowException(new \RuntimeException('event_log is missing'));

        $this->assertSame([], ScoutYearLabelDuplicates::resolve($this->pdo, $journal));
        $this->assertSame([$first], $this->ids());
    }

    /** The year a unit switched the site to is a VALUE in `settings`: no key, no column name to find it by. */
    public function testASettingPointingAtTheRemovedYearFollowsTheKeptOne(): void
    {
        $this->pdo->exec(
            'CREATE TABLE settings (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, module_id VARCHAR(50), '
            . 'setting_key VARCHAR(100) NOT NULL, setting_value TEXT)'
        );
        $kept = $this->addYear();
        $removed = $this->addYear();
        $other = $this->addYear('2025-2026');
        $insert = $this->pdo->prepare('INSERT INTO settings (module_id, setting_key, setting_value) VALUES (?, ?, ?)');
        $insert->execute([null, 'current_scout_year_id', (string) $removed]);
        $insert->execute([null, 'staff_scout_year_id', (string) $removed]);
        $insert->execute([null, 'staff_scout_year_id_unrelated', (string) $removed]);
        $insert->execute(['rental', 'current_scout_year_id', (string) $removed]);
        $insert->execute([null, 'some_other_setting', (string) $other]);

        $this->assertSame([], ScoutYearLabelDuplicates::resolve($this->pdo));

        $this->assertSame([$kept], $this->ids());
        $values = $this->pdo->query(
            'SELECT CONCAT(IFNULL(module_id, "-"), ":", setting_key), setting_value FROM settings ORDER BY id'
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame((string) $kept, $values['-:current_scout_year_id']);
        $this->assertSame((string) $kept, $values['-:staff_scout_year_id']);
        $this->assertSame((string) $removed, $values['-:staff_scout_year_id_unrelated'], 'only the two year settings');
        $this->assertSame((string) $removed, $values['rental:current_scout_year_id'], 'only the core settings');
        $this->assertSame((string) $other, $values['-:some_other_setting']);
    }

    public function testNoDuplicateMeansNoWork(): void
    {
        $this->addYear();
        $this->addYear('2025-2026');

        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->never())->method('log');

        $this->assertSame([], ScoutYearLabelDuplicates::resolve($this->pdo, $journal));
    }

    /** The whole path: a database with a duplicate, migrated to the schema that forbids one. */
    public function testTheMigrationClearsAnExistingDuplicateThenAddsTheKey(): void
    {
        $first = $this->addYear();
        $this->addYear();

        $result = DeploymentMigration::run($this->connection, $this->baseDir);

        $this->assertTrue($result->converged, implode("\n", $result->warnings));
        $this->assertSame([$first], $this->ids());
        $this->expectException(\PDOException::class);
        $this->addYear();
    }

    /** The cron path used to build its runner without a journal, so nothing was ever recorded there. */
    public function testTheCronPassJournalsTheDuplicateItRemoves(): void
    {
        $first = $this->addYear();
        $second = $this->addYear();

        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->once())->method('log')->with(
            'core',
            'scout_year_duplicate_merged',
            'warning',
            $this->anything(),
            ['kept_id' => $first, 'removed_id' => $second]
        );

        DeploymentMigration::run($this->connection, $this->baseDir, journal: $journal);
    }

    public function testTheMigrationReportsDuplicatesItCannotClearInsteadOfFailingSilently(): void
    {
        $first = $this->addYear();
        $second = $this->addYear();
        $this->pdo->exec('INSERT INTO year_probe_keyed (year_ref) VALUES (' . $first . ')');
        $this->pdo->exec('INSERT INTO year_probe_named (scout_year_id) VALUES (' . $second . ')');

        $result = DeploymentMigration::run($this->connection, $this->baseDir);

        $this->assertFalse($result->converged);
        $this->assertSame([$first, $second], $this->ids());
        $this->assertNotEmpty(array_filter(
            $result->warnings,
            static fn (string $w): bool => str_contains($w, 'à fusionner à la main')
        ));
    }

    public function testAMigratedDatabaseIsNotScannedAgain(): void
    {
        $this->addYear();
        DeploymentMigration::run($this->connection, $this->baseDir);

        // The key is there: a second pass finds nothing pending at all.
        $result = DeploymentMigration::run($this->connection, $this->baseDir);

        $this->assertTrue($result->converged);
        $this->assertSame([], $result->executedStatements);
    }
}
