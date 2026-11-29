<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Attestations\Repository;

use Core\Database\AdvisoryLock;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberDocumentRepository;
use Core\Scheduler\SchedulerService;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Service\AttestationsException;
use Modules\Attestations\Service\BatchPublicationService;
use Modules\Attestations\Value\DeliveryState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Attestations\AttestationsTestHelper;
use Tests\UsesProductionEngine;

/**
 * The two decisions of the resumable send (issue #1447) that the engine
 * takes rather than PHP, on the engine production runs.
 *
 * - `claimForDelivery()` decides on `rowCount()` after an `UPDATE`, which
 *   MySQL answers with the rows it CHANGED and SQLite with the rows it
 *   MATCHED. The statement changes what it matches, so both agree — and
 *   the premise is asserted here rather than assumed.
 * - `resumeDistribution()` decides under `GET_LOCK()`, which SQLite does
 *   not have: the suite's other tests never see a resume refused because
 *   another one holds the batch.
 */
#[Group('database')]
final class BatchLineRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private BatchLineRepository $lines;
    private BatchRepository $batches;
    private int $batchId;
    private int $lineId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $connection = Connection::withPdo($this->pdo);
        $this->lines = new BatchLineRepository($connection, AttestationsTestHelper::encryption());
        $this->batches = new BatchRepository($connection);

        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)"
        );
        $scoutYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D1')");
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min)
             VALUES ('a/b', 'x.pdf', 'application/pdf', 10, 'identified')"
        );
        $fileId = (int) $this->pdo->lastInsertId();

        $this->batchId = $this->batches->create(
            $scoutYearId,
            \Modules\Attestations\Value\AttestationCategory::Tax,
            'Attestation fiscale 2025',
            2,
            2,
            1,
            null
        );
        $this->lineId = $this->lines->create(
            $this->batchId,
            1,
            1,
            2,
            'NOM Prenom',
            $memberId,
            \Modules\Attestations\Value\MatchState::Matched,
            $fileId
        );
    }

    /** The premise the claim rests on: this engine reports changed rows. */
    public function testThisEngineReportsChangedRowsNotMatchedOnes(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));

        $stmt = $this->pdo->prepare('UPDATE attestation_batch_lines SET delivery_state = delivery_state WHERE id = ?');
        $stmt->execute([$this->lineId]);

        $this->assertSame(0, $stmt->rowCount(), 'a row matched but unchanged must count 0 on this engine');
    }

    public function testALineIsClaimedOnceAndThenReadsFailed(): void
    {
        $this->assertTrue($this->lines->claimForDelivery($this->lineId));
        $this->assertFalse($this->lines->claimForDelivery($this->lineId));

        $this->assertSame(0, $this->lines->countPendingDelivery($this->batchId));
        $this->assertSame(
            [DeliveryState::Failed->value => 1],
            $this->lines->countByDeliveryState($this->batchId)
        );
    }

    /**
     * A resume decided while another request holds the batch's lock — the
     * second tab, between its check and its insert — is refused, and
     * queues nothing.
     */
    public function testAResumeWhileAnotherOneHoldsTheBatchIsRefused(): void
    {
        $this->pdo->prepare(
            'UPDATE attestation_batches SET status = ?, published_at = NOW(), distribution_started_at = NOW() WHERE id = ?'
        )->execute(['published', $this->batchId]);

        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $lock = 'attestations_resume_distribution:' . $this->batchId;
        $this->assertTrue(AdvisoryLock::acquire($other, $lock));

        try {
            $this->service()->resumeDistribution($this->batchId, null);
            $this->fail('A resume must stand down while another one holds the batch.');
        } catch (AttestationsException $e) {
            $this->assertStringContainsString('déjà en train de reprendre', $e->getMessage());
        } finally {
            AdvisoryLock::release($other, $lock);
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn());

        // Released, the same resume goes through.
        $this->assertSame(1, $this->service()->resumeDistribution($this->batchId, null));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn());
    }

    private function service(): BatchPublicationService
    {
        $connection = Connection::withPdo($this->pdo);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $files = new \Core\File\FileRepository($this->pdo);
        $storage = new \Core\File\EncryptedFileStorageService(
            $files,
            AttestationsTestHelper::encryption(),
            sys_get_temp_dir()
        );

        return new BatchPublicationService(
            $connection,
            $this->batches,
            $this->lines,
            new \Modules\Attestations\Service\BatchVerificationService(
                $connection,
                $this->batches,
                $this->lines,
                $files,
                $storage,
                $journal
            ),
            new MemberDocumentRepository($this->pdo),
            SchedulerService::forPdo($this->pdo),
            $journal
        );
    }
}
