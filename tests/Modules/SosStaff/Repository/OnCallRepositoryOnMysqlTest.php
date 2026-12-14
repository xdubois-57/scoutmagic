<?php

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Repository;

use Core\Database\AdvisoryLock;
use Modules\SosStaff\Repository\OnCallRepository;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #1520, on the production engine: a planning save compares the
 * month with the version its page was drawn from, then replaces it, under
 * one advisory lock — which SQLite does not exercise (AdvisoryLock always
 * succeeds there). A second session plays the save already under way.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class OnCallRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private ?\PDO $requester = null;
    private ?\PDO $holder = null;

    protected function setUp(): void
    {
        $this->requester = $this->productionEngine();
        $this->holder = self::productionEngineConnection(
            (string) $this->requester->query('SELECT DATABASE()')->fetchColumn()
        )->getPdo();
    }

    protected function tearDown(): void
    {
        if ($this->holder instanceof \PDO) {
            AdvisoryLock::release($this->holder, OnCallRepository::PLANNING_LOCK);
        }
        $this->holder = null;
        $this->requester = null;
    }

    public function testASaveWhileAnotherIsUnderWayWritesNothing(): void
    {
        $this->assertNotNull($this->holder);
        $this->assertNotNull($this->requester);
        $this->assertTrue(AdvisoryLock::acquire($this->holder, OnCallRepository::PLANNING_LOCK));
        $repository = new OnCallRepository($this->requester);
        $asked = false;

        $result = $repository->replaceRangeIf('2026-07-01', '2026-07-31', [], function () use (&$asked): bool {
            $asked = true;

            return true;
        });

        $this->assertNull($result);
        $this->assertFalse($asked, 'the month is not even read while another save holds it');

        AdvisoryLock::release($this->holder, OnCallRepository::PLANNING_LOCK);
        $this->assertSame([], $repository->replaceRangeIf('2026-07-01', '2026-07-31', [], static fn(): bool => true));
        // And the lock is free again once that save is done.
        $this->assertTrue(AdvisoryLock::acquire($this->holder, OnCallRepository::PLANNING_LOCK));
    }
}
