<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\BackupException;
use Core\Maintenance\Restore\RestoreInProgress;
use PHPUnit\Framework\TestCase;

/**
 * The record a restore keeps on the disk while it writes (issue #2139),
 * and the lock that tells a live restore from a dead one.
 */
class RestoreInProgressTest extends TestCase
{
    private string $storagePath = '';

    protected function setUp(): void
    {
        $this->storagePath = sys_get_temp_dir() . '/scoutmagic_in_progress_' . bin2hex(random_bytes(6));
        mkdir($this->storagePath, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/temp/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storagePath . '/temp');
        @rmdir($this->storagePath);
    }

    public function testTheRecordIsReadableOnlyByTheSiteAndHoldsNoPassword(): void
    {
        $record = $this->inProgress();
        $record->begin($this->copy());

        $this->assertSame(0o600, fileperms($this->storagePath . '/temp/restore_in_progress.json') & 0o777);
        $this->assertSame(
            ['phase', 'started_at', 'safety_backup_id', 'safety_db_dump', 'safety_zip', 'requested_by',
                'scheduled_action_id'],
            array_keys((array) $record->read())
        );
        $record->release();
    }

    public function testASecondRestoreCannotBeginWhileTheFirstHoldsTheLock(): void
    {
        $first = $this->inProgress();
        $first->begin($this->copy());

        try {
            $this->expectException(BackupException::class);
            $this->inProgress()->begin($this->copy());
        } finally {
            $first->release();
        }
    }

    public function testARecordWhoseLockIsHeldIsNotTakenOver(): void
    {
        $live = $this->inProgress();
        $live->begin($this->copy());

        $this->assertNull($this->inProgress()->takeOverIfAbandoned());
        $live->release();
    }

    public function testARecordWhoseLockIsFreeIsTakenOverWithItsLock(): void
    {
        $dead = $this->inProgress();
        $dead->begin($this->copy());
        $dead->remember(['state_hold' => '/tmp/hold']);
        $dead->release();

        $next = $this->inProgress();
        $taken = $next->takeOverIfAbandoned();

        $this->assertSame('/srv/site/storage/backups/copy.zip', $taken['safety_zip'] ?? null);
        $this->assertSame('/tmp/hold', $taken['state_hold'] ?? null);
        $this->assertNull($this->inProgress()->takeOverIfAbandoned(), 'the taker holds the lock');
        $next->release();
    }

    public function testAHandedOverRecordIsNotTakenOver(): void
    {
        $restore = $this->inProgress();
        $restore->begin($this->copy());
        $restore->handOver();

        $this->assertNull($this->inProgress()->takeOverIfAbandoned());
        $this->assertNull($this->inProgress()->failedRollback());
    }

    public function testAFailedRollbackIsKeptAndNeverTakenOverAgain(): void
    {
        $restore = $this->inProgress();
        $restore->begin($this->copy(), RestoreInProgress::PHASE_ROLLING_BACK);
        $restore->keepAfterFailedRollback();

        $this->assertNull($this->inProgress()->takeOverIfAbandoned());
        $this->assertSame(
            '/srv/site/storage/backups/copy.zip',
            $this->inProgress()->failedRollback()['safety_zip'] ?? null
        );
    }

    public function testFinishingLeavesNothing(): void
    {
        $restore = $this->inProgress();
        $restore->begin($this->copy());
        $restore->finish();

        $this->assertNull($this->inProgress()->read());
        $this->assertNull($this->inProgress()->takeOverIfAbandoned());
    }

    public function testARecoveredRecordIsNotTakenOverAndIsHandedToTheNextPassOnce(): void
    {
        $restore = $this->inProgress();
        $restore->begin($this->copy());
        $restore->enter(RestoreInProgress::PHASE_RECOVERED);
        $restore->release();

        $this->assertNull($this->inProgress()->takeOverIfAbandoned());
        $next = $this->inProgress();
        $this->assertSame(3, $next->takeRecovered()['requested_by'] ?? null);
        $this->assertNull($this->inProgress()->takeRecovered(), 'the taker holds the lock');
        $next->finish();
        $this->assertNull($this->inProgress()->read());
    }

    public function testAPhaseThatCannotBeWrittenNeverStopsTheCaller(): void
    {
        $restore = $this->inProgress();
        $restore->begin($this->copy());
        chmod($this->storagePath . '/temp', 0o500);

        try {
            $restore->enter(RestoreInProgress::PHASE_ROLLING_BACK);
        } finally {
            chmod($this->storagePath . '/temp', 0o700);
            $restore->release();
        }

        // Unless the process can write anyway (root): then it was written.
        $this->assertContains(
            $this->inProgress()->read()['phase'] ?? null,
            [RestoreInProgress::PHASE_REPLACING, RestoreInProgress::PHASE_ROLLING_BACK]
        );
    }

    public function testARecordThatCannotBeDeletedIsLeftFinishedNeverReplacing(): void
    {
        $restore = $this->inProgress();
        $restore->begin($this->copy());
        chmod($this->storagePath . '/temp', 0o500);

        try {
            $restore->finish();
        } finally {
            chmod($this->storagePath . '/temp', 0o700);
        }

        // Gone if the process can write anyway (root); finished otherwise.
        $record = $this->inProgress()->read();
        $this->assertContains($record['phase'] ?? null, [null, RestoreInProgress::PHASE_FINISHED]);
        $this->assertNull($this->inProgress()->takeOverIfAbandoned());
    }

    public function testANewRestoreMovesAFailedRollbackAsideNeverOverIt(): void
    {
        $failed = $this->inProgress();
        $failed->begin($this->copy());
        $failed->keepAfterFailedRollback();

        $next = $this->inProgress();
        $next->begin(['safety_db_dump' => '/srv/site/storage/backups/next.sql'] + $this->copy());
        $next->release();

        $aside = glob($this->storagePath . '/temp/restore_failed_*.json') ?: [];
        $this->assertCount(1, $aside);
        $kept = json_decode((string) file_get_contents($aside[0]), true);
        $this->assertSame(RestoreInProgress::PHASE_ROLLBACK_FAILED, $kept['phase'] ?? null);
        $this->assertSame('/srv/site/storage/backups/copy.sql', $kept['safety_db_dump'] ?? null);
        $this->assertSame(RestoreInProgress::PHASE_REPLACING, $this->inProgress()->read()['phase'] ?? null);
    }

    public function testARecoveredRestoreIsNeverLeftAbandoned(): void
    {
        $restore = $this->inProgress();
        $restore->begin($this->copy());
        $restore->release();
        $taker = $this->inProgress();
        $this->assertNotNull($taker->takeOverIfAbandoned());
        chmod($this->storagePath . '/temp', 0o500);

        try {
            $taker->markRecovered();
        } finally {
            chmod($this->storagePath . '/temp', 0o700);
            $taker->release();
        }

        // Rewritten in place where the directory refuses a new file.
        $this->assertSame(RestoreInProgress::PHASE_RECOVERED, $this->inProgress()->read()['phase'] ?? null);
        $this->assertNull($this->inProgress()->takeOverIfAbandoned());
    }

    private function inProgress(): RestoreInProgress
    {
        return new RestoreInProgress($this->storagePath);
    }

    /**
     * @return array{safety_backup_id: int, safety_db_dump: string, safety_zip: string,
     *     requested_by: ?int, scheduled_action_id: int}
     */
    private function copy(): array
    {
        return [
            'safety_backup_id' => 7,
            'safety_db_dump' => '/srv/site/storage/backups/copy.sql',
            'safety_zip' => '/srv/site/storage/backups/copy.zip',
            'requested_by' => 3,
            'scheduled_action_id' => 12,
        ];
    }
}
