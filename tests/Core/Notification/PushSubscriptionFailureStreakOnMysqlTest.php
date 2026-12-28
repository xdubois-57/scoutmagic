<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Notification;

use Core\Notification\PushSubscriptionRepository;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The removal rule of issue #2187 on the engine production runs.
 * PushSubscriptionRepository::recordFailure() assigns the counter before the
 * date in one UPDATE: MySQL and MariaDB apply assignments left to right,
 * where the in-memory SQLite of the other tests reads the old values
 * whatever the order.
 */
#[Group('database')]
final class PushSubscriptionFailureStreakOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private PushSubscriptionRepository $repository;
    private int $userId;

    protected function setUp(): void
    {
        $pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new PushSubscriptionRepository($pdo, $encryption);
        $this->userId = (new UserAccountRepository($pdo, $encryption))->create('streak@test.com')->id;
    }

    public function testAStreakIsCountedFromOneAndRemovesTheDeviceAtBothThresholds(): void
    {
        $id = $this->repository->create($this->userId, 'https://93.184.216.34/streak', 'auth', 'p256dh');
        $start = new \DateTimeImmutable('2026-10-01 10:00:00');

        $this->assertFalse($this->repository->recordFailure($id, $start));
        $this->assertSame(1, $this->repository->findById($id)?->failureCount);
        for ($i = 2; $i < PushSubscriptionRepository::FAILURE_THRESHOLD; $i++) {
            $this->assertFalse($this->repository->recordFailure($id, $start));
        }
        $this->assertSame(9, $this->repository->findById($id)?->failureCount);

        $later = $start->modify('+' . PushSubscriptionRepository::FAILURE_SPAN_DAYS . ' days');
        $this->assertTrue($this->repository->recordFailure($id, $later));
        $this->assertNull($this->repository->findById($id));
    }

    public function testASuccessClearsTheStreak(): void
    {
        $id = $this->repository->create($this->userId, 'https://93.184.216.34/back', 'auth', 'p256dh');
        $this->repository->recordFailure($id, new \DateTimeImmutable('2026-10-01 10:00:00'));

        $this->repository->recordSuccess($id);

        $this->assertFalse($this->repository->recordFailure($id, new \DateTimeImmutable('2026-10-20 10:00:00')));
        $this->assertSame(1, $this->repository->findById($id)?->failureCount);
    }
}
