<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\BackupRepository;
use Core\Maintenance\Restore\RestoreStateSnapshot;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The two ways today's state can fail to be kept across a restore, on a
 * real (SQLite) database: it cannot be read when it is held aside, or it
 * cannot be written back when it is put back.
 *
 * The round trip itself is `Tests\Core\Maintenance\Task\RestoreBackupRoundTripTest`.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class RestoreStateSnapshotTest extends TestCase
{
    private \PDO $pdo;
    private string $storagePath;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->storagePath = sys_get_temp_dir() . '/restore_state_snapshot_' . uniqid();
        mkdir($this->storagePath, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/temp/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storagePath . '/temp');
        @rmdir($this->storagePath);
    }

    /**
     * A journal that cannot be read means today's list cannot be kept, and
     * a restore that could not keep it must not go ahead: the refusal is a
     * sentence for the operator, and no half-written state file is left.
     */
    public function testAStateThatCannotBeReadIsRefusedAndLeavesNoFileBehind(): void
    {
        (new BackupRepository($this->pdo))->create('database', null);
        $this->pdo->exec('DROP TABLE event_log');

        try {
            RestoreStateSnapshot::holdAside($this->pdo, $this->storagePath);
            $this->fail('A state that could not be read was held aside.');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                'L\'état du site n\'a pas pu être mis de côté avant la restauration.',
                $e->getMessage()
            );
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }

        $this->assertSame([], glob($this->storagePath . '/temp/restore_state_*') ?: []);
    }

    /**
     * The RGPD erasure list (D7) and the files still to delete cross a
     * restore like the journal: a restored database that predates an
     * erasure gets today's list back, so the purge erases that person again.
     */
    public function testTheErasureListAndThePendingFilesAreKeptAcrossARestore(): void
    {
        $this->pdo->exec(
            "INSERT INTO privacy_erasures (subject_kind, subject_id, subject_created_at, origin, erased_at)
             VALUES ('member', 12, '2020-01-01 00:00:00', 'retention', '2034-09-02 03:00:00'),
                    ('user_account', 4, '2019-01-01 00:00:00', 'request', '2034-09-03 10:00:00')"
        );
        $this->pdo->exec(
            "INSERT INTO privacy_pending_file_deletions (relative_path, attempts, noted_at, last_attempt_at)
             VALUES ('members/stuck.jpg', 2, '2034-09-02 03:00:00', '2034-09-03 03:00:00')"
        );
        $path = RestoreStateSnapshot::holdAside($this->pdo, $this->storagePath);
        // The restored database: older, it knows of one erasure only.
        $this->pdo->exec("DELETE FROM privacy_erasures WHERE subject_kind = 'user_account'");
        $this->pdo->exec('DELETE FROM privacy_pending_file_deletions');

        $kept = RestoreStateSnapshot::putBack($this->pdo, $path, 0, false);

        $this->assertSame(2, $kept['erasures']);
        $this->assertSame(
            [['member', 12], ['user_account', 4]],
            array_map(
                static fn(array $row): array => [(string) $row['subject_kind'], (int) $row['subject_id']],
                $this->pdo->query('SELECT subject_kind, subject_id FROM privacy_erasures ORDER BY subject_kind')
                    ->fetchAll(\PDO::FETCH_ASSOC)
            ),
            'Today\'s list, each erasure once.'
        );
        $this->assertSame(
            'members/stuck.jpg',
            $this->pdo->query('SELECT relative_path FROM privacy_pending_file_deletions')->fetchColumn()
        );
    }

    /**
     * PR #1694 review: two subjects of the same kind and id erased in the
     * same second, whose records were created apart, are two erasures —
     * keeping one would leave the other unreplayed when it comes back.
     */
    public function testTwoErasuresDifferingOnlyByTheirCreationStampAreBothKept(): void
    {
        $this->pdo->exec(
            "INSERT INTO privacy_erasures (subject_kind, subject_id, subject_created_at, origin, erased_at)
             VALUES ('member', 12, '2020-01-01 00:00:00', 'retention', '2034-09-02 03:00:00'),
                    ('member', 12, '2031-05-05 00:00:00', 'retention', '2034-09-02 03:00:00')"
        );
        $path = RestoreStateSnapshot::holdAside($this->pdo, $this->storagePath);
        $this->pdo->exec("DELETE FROM privacy_erasures WHERE subject_created_at = '2031-05-05 00:00:00'");

        RestoreStateSnapshot::putBack($this->pdo, $path, 0, false);

        $this->assertSame(
            ['2020-01-01 00:00:00', '2031-05-05 00:00:00'],
            $this->pdo->query('SELECT subject_created_at FROM privacy_erasures ORDER BY subject_created_at')
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /**
     * Issue #2201: a payment communication given since the restored date was
     * promised to somebody. Another installation's archive is no exception.
     */
    public function testAModulesTableIsKeptOnTopOfWhatTheArchiveBrings(): void
    {
        $this->pdo->exec('CREATE TABLE demo_promises (code TEXT PRIMARY KEY, given_at TEXT)');
        $this->pdo->exec("INSERT INTO demo_promises VALUES ('a', '2034-01-01'), ('b', '2034-09-02')");
        $path = RestoreStateSnapshot::holdAside($this->pdo, $this->storagePath, ['demo_promises', 'demo_absent']);
        $this->pdo->exec('DELETE FROM demo_promises');
        $this->pdo->exec("INSERT INTO demo_promises VALUES ('a', '2033-12-31'), ('z', '2020-01-01')");

        $kept = RestoreStateSnapshot::putBack($this->pdo, $path, 0, false, false);

        $this->assertSame(1, $kept['module_rows']);
        $this->assertSame(
            ['a' => '2033-12-31', 'b' => '2034-09-02', 'z' => '2020-01-01'],
            $this->pdo->query('SELECT code, given_at FROM demo_promises ORDER BY code')->fetchAll(\PDO::FETCH_KEY_PAIR)
        );
    }

    public function testAModulesTableTheRestoredVersionLacksIsLeftOut(): void
    {
        $this->pdo->exec('CREATE TABLE demo_promises (code TEXT PRIMARY KEY)');
        $this->pdo->exec("INSERT INTO demo_promises VALUES ('a')");
        $path = RestoreStateSnapshot::holdAside($this->pdo, $this->storagePath, ['demo_promises']);
        $this->pdo->exec('DROP TABLE demo_promises');

        $this->assertSame(0, RestoreStateSnapshot::putBack($this->pdo, $path, 0, false)['module_rows']);
    }

    /** Only « no such table » means nothing to keep: a table that is there and cannot be read stops the restore. */
    public function testAModulesTableThatCannotBeReadStopsTheRestore(): void
    {
        $this->pdo->exec('CREATE VIEW demo_promises AS SELECT no_such_column FROM event_log');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('L\'état du site n\'a pas pu être mis de côté');

        RestoreStateSnapshot::holdAside($this->pdo, $this->storagePath, ['demo_promises']);
    }

    /** A held file is read back from the disk: a name in it is not trusted for having been written here. */
    public function testATableNameThatIsNotAnIdentifierIsIgnored(): void
    {
        $path = RestoreStateSnapshot::holdAside($this->pdo, $this->storagePath, ['demo` WHERE 1; --']);

        $this->assertSame(0, RestoreStateSnapshot::putBack($this->pdo, $path, 0, false)['module_rows']);
    }

    public function testTheTablesToKeepAreTheOnesTheModulesDeclare(): void
    {
        $this->assertContains(
            'finance_issued_communications',
            RestoreStateSnapshot::moduleTables(dirname(__DIR__, 3))
        );
        $this->assertSame([], RestoreStateSnapshot::moduleTables($this->storagePath));
    }

    /** A manifest refused for its routes still says what it promised; one that is not JSON holds nobody back. */
    public function testAManifestRefusedForSomethingElseStillKeepsItsTables(): void
    {
        $manifests = ['demo' => '{"id":"demo","routes":null,"restore_keeps":["demo_promises"]}', 'broken' => '{"id":'];
        $log = ini_set('error_log', $this->storagePath . '/temp-error.log');
        try {
            foreach ($manifests as $id => $json) {
                mkdir($this->storagePath . '/modules/' . $id, 0755, true);
                file_put_contents($this->storagePath . '/modules/' . $id . '/module.json', $json);
            }

            $this->assertSame(['demo_promises'], RestoreStateSnapshot::moduleTables($this->storagePath));
            $this->assertStringContainsString(
                'modules/broken/module.json',
                (string) file_get_contents($this->storagePath . '/temp-error.log')
            );
        } finally {
            ini_set('error_log', (string) $log);
            @unlink($this->storagePath . '/temp-error.log');
            foreach (array_keys($manifests) as $id) {
                @unlink($this->storagePath . '/modules/' . $id . '/module.json');
                @rmdir($this->storagePath . '/modules/' . $id);
            }
            @rmdir($this->storagePath . '/modules');
        }
    }

    /**
     * PR #1694 review: an archive of ANOTHER installation brings other
     * people under the same ids and other files under the same kind of
     * paths. Today's erasure list and pending deletions are not applied to
     * it; the archive's own list stays.
     */
    public function testAnotherInstallationsDataDoesNotReceiveTodaysErasuresNorPendingDeletions(): void
    {
        $this->pdo->exec(
            "INSERT INTO privacy_erasures (subject_kind, subject_id, subject_created_at, origin, erased_at)
             VALUES ('member', 12, '2020-01-01 00:00:00', 'retention', '2034-09-02 03:00:00')"
        );
        $this->pdo->exec(
            "INSERT INTO privacy_pending_file_deletions (relative_path, attempts, noted_at, last_attempt_at)
             VALUES ('members/stuck.jpg', 2, '2034-09-02 03:00:00', '2034-09-03 03:00:00')"
        );
        $path = RestoreStateSnapshot::holdAside($this->pdo, $this->storagePath);
        // The other installation's database, with its own erasure.
        $this->pdo->exec('DELETE FROM privacy_erasures');
        $this->pdo->exec('DELETE FROM privacy_pending_file_deletions');
        $this->pdo->exec(
            "INSERT INTO privacy_erasures (subject_kind, subject_id, subject_created_at, origin, erased_at)
             VALUES ('member', 40, '2021-01-01 00:00:00', 'request', '2033-01-01 10:00:00')"
        );

        $kept = RestoreStateSnapshot::putBack($this->pdo, $path, 0, false, false);

        $this->assertSame(1, $kept['erasures_not_carried']);
        $this->assertSame(1, $kept['pending_files_not_carried']);
        $this->assertSame(
            [40],
            array_map('intval', $this->pdo->query('SELECT subject_id FROM privacy_erasures')->fetchAll(\PDO::FETCH_COLUMN)),
            'The archive\'s own list, and only it.'
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_pending_file_deletions')->fetchColumn());
    }

    /**
     * The put-back is one transaction: a row the database refuses (here a
     * trigger, as a failing write would) undoes the deletions already made,
     * so the restored list is still whole for the rollback that follows.
     */
    public function testAPutBackThatFailsUndoesWhatItHadAlreadyDeleted(): void
    {
        $backups = new BackupRepository($this->pdo);
        $backups->create('database', null);
        $path = RestoreStateSnapshot::holdAside($this->pdo, $this->storagePath);
        // The restored database: one backup of its own, which put-back
        // deletes before inserting today's.
        $this->pdo->exec('DELETE FROM backups');
        $restoredId = $backups->create('full_config', null);
        $this->pdo->exec(
            "CREATE TRIGGER refuse_backup_rows BEFORE INSERT ON backups
             BEGIN SELECT RAISE(ABORT, 'backup row refused'); END"
        );

        try {
            RestoreStateSnapshot::putBack($this->pdo, $path, 0, false);
            $this->fail('A put-back the database refused was reported as done.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('backup row refused', $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(
            [$restoredId],
            array_map('intval', $this->pdo->query('SELECT id FROM backups')->fetchAll(\PDO::FETCH_COLUMN))
        );
    }
}
