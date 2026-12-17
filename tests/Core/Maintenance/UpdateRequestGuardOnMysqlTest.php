<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Database\AdvisoryLock;
use Core\Maintenance\UpdateHistoryRepository;
use Core\Maintenance\UpdateRequestGuard;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The install-request lock on the engine production runs (issue #1869).
 * SQLite has no named locks, so only here can a second session be shown to
 * wait, and to stand down, while another one is checking and creating.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class UpdateRequestGuardOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private ?\PDO $other = null;
    private UpdateRequestGuard $guard;
    private UpdateHistoryRepository $history;

    protected function setUp(): void
    {
        $pdo = $this->productionEngine();
        $this->history = new UpdateHistoryRepository($pdo);
        $this->guard = new UpdateRequestGuard($this->history, new SchedulerService(new SchedulerRepository($pdo)));
        // A second SESSION on the same database — another request. A named
        // lock is re-entrant within one session, so the shared connection
        // would hold it twice and prove nothing.
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->other = self::productionEngineConnection($database)->getPdo();
    }

    protected function tearDown(): void
    {
        // Null when setUp() skipped before the second session was opened.
        if ($this->other !== null) {
            AdvisoryLock::release($this->other, UpdateRequestGuard::LOCK_NAME);
        }
    }

    private function other(): \PDO
    {
        $this->assertNotNull($this->other);

        return $this->other;
    }

    public function testARequestStandsDownWhileAnotherHoldsTheLock(): void
    {
        $this->assertTrue(AdvisoryLock::acquire($this->other(), UpdateRequestGuard::LOCK_NAME));

        $ran = false;
        $started = microtime(true);
        $result = $this->guard->serialized(function () use (&$ran): bool {
            $ran = true;

            return true;
        });

        $this->assertNull($result);
        $this->assertFalse($ran, 'nothing is created while another request is checking');
        $this->assertGreaterThanOrEqual(4.0, microtime(true) - $started, 'it waited for the holder first');
    }

    public function testTheLockIsReleasedForTheNextRequest(): void
    {
        $heldDuringWork = null;
        $result = $this->guard->serialized(function () use (&$heldDuringWork): int {
            // Held while the work runs: another session cannot have it.
            $heldDuringWork = !AdvisoryLock::acquire($this->other(), UpdateRequestGuard::LOCK_NAME);

            return $this->history->create('8.0.0', '9.0.0', false, null);
        });

        $this->assertIsInt($result, 'the work ran');
        $this->assertTrue($heldDuringWork, 'the lock was held while the work ran');
        $this->assertTrue(AdvisoryLock::acquire($this->other(), UpdateRequestGuard::LOCK_NAME));
    }

    public function testTheLockIsReleasedEvenWhenTheWorkThrows(): void
    {
        try {
            $this->guard->serialized(static function (): never {
                throw new \RuntimeException('boom');
            });
            $this->fail('the exception is not swallowed');
        } catch (\RuntimeException) {
        }

        $this->assertTrue(AdvisoryLock::acquire($this->other(), UpdateRequestGuard::LOCK_NAME));
    }
}
