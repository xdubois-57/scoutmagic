<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Database\CoreSettingKeys;
use Core\Journal\JournalService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * What the migration does to the core rows of `settings` that predate
 * `core_setting_key` (issue #1808): the duplicates go, the first row stays,
 * and every row is given its key.
 */
#[Group('database')]
final class CoreSettingKeysTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(
            'CREATE TABLE settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                module_id TEXT,
                setting_key TEXT NOT NULL,
                core_setting_key TEXT,
                setting_value TEXT
            )'
        );
        $this->pdo->exec('CREATE UNIQUE INDEX uq_settings_core_key ON settings (core_setting_key)');
    }

    public function testDuplicatesGoTheFirstRowStaysAndEveryCoreRowIsGivenItsKey(): void
    {
        $this->seed(null, 'privacy_policy_draft', 'first');
        $this->seed(null, 'site_name', 'Unité');
        $this->seed(null, 'privacy_policy_draft', 'second');
        $this->seed('fees', 'privacy_policy_draft', 'module');
        $this->seed(null, 'privacy_policy_draft', 'third');

        $this->assertSame([], CoreSettingKeys::settle($this->pdo));

        $this->assertSame(
            [
                [1, null, 'privacy_policy_draft', 'privacy_policy_draft', 'first'],
                [2, null, 'site_name', 'site_name', 'Unité'],
                [4, 'fees', 'privacy_policy_draft', null, 'module'],
            ],
            array_map(
                static fn (array $row): array => [(int) $row[0], $row[1], $row[2], $row[3], $row[4]],
                $this->pdo->query(
                    'SELECT id, module_id, setting_key, core_setting_key, setting_value FROM settings ORDER BY id'
                )->fetchAll(\PDO::FETCH_NUM)
            )
        );
    }

    public function testEachRemovedKeyIsJournalledByNameAndNeverByValue(): void
    {
        $this->seed(null, 'privacy_policy_draft', 'a secret draft');
        $this->seed(null, 'privacy_policy_draft', 'a secret draft');
        $this->seed(null, 'privacy_policy_draft', 'a secret draft');

        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->once())->method('log')->with(
            'core',
            'core_setting_duplicate_removed',
            'warning',
            $this->logicalNot($this->stringContains('secret')),
            ['setting_key' => 'privacy_policy_draft', 'removed' => 2]
        );

        CoreSettingKeys::settle($this->pdo, $journal);
    }

    /**
     * The column and its unique index are two statements, checkpointed apart:
     * in the window between them two registrations can both write the same
     * key, already filled. Nothing lacks its key then, and the duplicates must
     * still go or the index is refused for ever.
     */
    public function testDuplicatesThatAlreadyHaveTheirKeyAreRemovedToo(): void
    {
        $this->pdo->exec('DROP INDEX uq_settings_core_key');
        $this->pdo->exec(
            "INSERT INTO settings (module_id, setting_key, core_setting_key, setting_value)
             VALUES (NULL, 'k', 'k', 'first'), (NULL, 'k', 'k', 'second'), ('fees', 'k', NULL, 'module')"
        );

        $this->assertSame([], CoreSettingKeys::settle($this->pdo));

        $this->assertSame(
            [['first'], ['module']],
            $this->pdo->query('SELECT setting_value FROM settings ORDER BY id')->fetchAll(\PDO::FETCH_NUM)
        );
        // The index the migration adds next is no longer refused.
        $this->pdo->exec('CREATE UNIQUE INDEX uq_settings_core_key ON settings (core_setting_key)');
        $this->addToAssertionCount(1);
    }

    public function testAJournalThatThrowsNeverStopsTheCleanUp(): void
    {
        $this->seed(null, 'k', 'a');
        $this->seed(null, 'k', 'a');
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willThrowException(new \RuntimeException('event_log is missing'));

        $this->assertSame([], CoreSettingKeys::settle($this->pdo, $journal));

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
    }

    public function testASettledDatabaseIsLeftAloneAndTheJournalSilent(): void
    {
        $this->pdo->exec(
            "INSERT INTO settings (module_id, setting_key, core_setting_key, setting_value)
             VALUES (NULL, 'k', 'k', 'v'), ('fees', 'k', NULL, 'm')"
        );
        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->never())->method('log');

        $this->assertSame([], CoreSettingKeys::settle($this->pdo, $journal));

        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
    }

    /**
     * A refusal is reported, never swallowed: MigrationRunner counts it as a
     * failed step, so the pass stays open and the rows are settled by a later
     * one instead of the schema hash being cached over them.
     */
    public function testAFillThatIsRefusedIsReportedSoThatThePassTriesAgain(): void
    {
        $this->seed(null, 'k', 'a');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_fill BEFORE UPDATE ON settings
             BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );

        $this->assertSame([CoreSettingKeys::UNSETTLED], CoreSettingKeys::settle($this->pdo));

        $this->pdo->exec('DROP TRIGGER refuse_fill');
        $this->assertSame([], CoreSettingKeys::settle($this->pdo));
        $this->assertSame('k', $this->pdo->query('SELECT core_setting_key FROM settings')->fetchColumn());
    }

    /** A refused clean-up is a failed step too, never an exception out of the migration. */
    public function testACleanUpThatIsRefusedIsReportedToo(): void
    {
        $this->pdo->exec('DROP INDEX uq_settings_core_key');
        $this->seed(null, 'k', 'a');
        $this->seed(null, 'k', 'b');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_delete BEFORE DELETE ON settings
             BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );

        $this->assertSame([CoreSettingKeys::UNSETTLED], CoreSettingKeys::settle($this->pdo));
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
    }

    public function testATableWithoutTheColumnIsNothingToSettle(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY, module_id TEXT, setting_key TEXT)');
        $pdo->exec("INSERT INTO settings (module_id, setting_key) VALUES (NULL, 'k'), (NULL, 'k')");

        $this->assertSame([], CoreSettingKeys::settle($pdo));
        $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
    }

    public function testNoSettingsTableIsNothingToSettle(): void
    {
        $this->assertSame([], CoreSettingKeys::settle(new \PDO('sqlite::memory:')));
    }

    private function seed(?string $moduleId, string $key, string $value): void
    {
        $this->pdo->prepare('INSERT INTO settings (module_id, setting_key, setting_value) VALUES (?, ?, ?)')
            ->execute([$moduleId, $key, $value]);
    }
}
