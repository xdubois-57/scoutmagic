<?php

declare(strict_types=1);

namespace Tests\Core\Scheduler;

use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * SchedulerRepository::advancePending() against the engine an installation
 * runs (issue #1632). It answers from rowCount() after an UPDATE, which
 * counts rows CHANGED on MySQL/MariaDB and rows MATCHED on SQLite: a row
 * already due at that very instant would be « moved » on one engine and
 * not on the other. SchedulerService::expedite() announces an early check
 * in the journal on that answer, so it must mean « a queued row was
 * brought forward » on the engine production runs.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class AdvancePendingOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const TASK = 'check_host_security';
    private const REFERENCE = 'host';

    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
    }

    public function testAQueuedRowDueLaterIsBroughtForward(): void
    {
        $id = $this->queue('pending', '+7 days', self::REFERENCE);
        $target = $this->at('+1 hour');

        $this->assertSame(1, $this->repository()->advancePending('core', self::TASK, self::REFERENCE, $target));
        $this->assertSame($target, $this->runAt($id));
    }

    public function testARowAlreadyDueAtThatInstantIsNotCountedAsMoved(): void
    {
        $target = $this->at('+1 hour');
        $id = $this->queue('pending', '+1 hour', self::REFERENCE);

        $this->assertSame(0, $this->repository()->advancePending('core', self::TASK, self::REFERENCE, $target));
        $this->assertSame($target, $this->runAt($id));
    }

    public function testARowDueSoonerIsNeverPostponed(): void
    {
        $id = $this->queue('pending', '+10 minutes', self::REFERENCE);
        $before = $this->runAt($id);

        $this->assertSame(0, $this->repository()->advancePending('core', self::TASK, self::REFERENCE, $this->at('+1 hour')));
        $this->assertSame($before, $this->runAt($id));
    }

    public function testARunningRowIsNeverTouched(): void
    {
        $id = $this->queue('processing', '+7 days', self::REFERENCE);
        $before = $this->runAt($id);

        $this->assertSame(0, $this->repository()->advancePending('core', self::TASK, self::REFERENCE, $this->at('+1 hour')));
        $this->assertSame($before, $this->runAt($id));
    }

    public function testAnotherChainIsNeverTouched(): void
    {
        $id = $this->queue('pending', '+7 days', 'other');
        $before = $this->runAt($id);

        $this->assertSame(0, $this->repository()->advancePending('core', self::TASK, self::REFERENCE, $this->at('+1 hour')));
        $this->assertSame($before, $this->runAt($id));
    }

    /** expedite() says « moved » exactly when a row was brought forward, and never adds one. */
    public function testExpediteAnswersFromTheRowsItMoved(): void
    {
        $this->queue('pending', '+7 days', self::REFERENCE);
        $service = new SchedulerService($this->repository());

        $this->assertTrue($service->expedite('core', self::TASK, self::REFERENCE, 3600));
        $this->assertFalse($service->expedite('core', self::TASK, self::REFERENCE, 3600), 'already due within the hour');
        $this->assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM scheduled_actions WHERE task_key = '" . self::TASK . "' AND status IN ('pending', 'processing')"
        )->fetchColumn());
    }

    private function repository(): SchedulerRepository
    {
        return new SchedulerRepository($this->pdo);
    }

    private function at(string $relative): string
    {
        return (new \DateTimeImmutable($relative))->format('Y-m-d H:i:s');
    }

    private function queue(string $status, string $relative, string $reference): int
    {
        $this->pdo->prepare(
            "INSERT INTO scheduled_actions (module_id, task_key, reference, run_at, status, created_at)
             VALUES ('core', ?, ?, ?, ?, NOW())"
        )->execute([self::TASK, $reference, $this->at($relative), $status]);

        return (int) $this->pdo->lastInsertId();
    }

    private function runAt(int $id): string
    {
        $stmt = $this->pdo->prepare('SELECT run_at FROM scheduled_actions WHERE id = ?');
        $stmt->execute([$id]);

        return (string) $stmt->fetchColumn();
    }
}
