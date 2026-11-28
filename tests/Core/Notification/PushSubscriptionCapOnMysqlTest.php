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
 * The per-account device ceiling of issue #1529, on the engine production
 * runs. PushSubscriptionRepository::deleteAllButNewest() reads the
 * threshold with a LIMIT … OFFSET and relies on AUTO_INCREMENT handing out
 * ids in insertion order — both the engine's to decide, neither visible on
 * the in-memory SQLite of NotificationServiceTest.
 */
#[Group('database')]
final class PushSubscriptionCapOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private PushSubscriptionRepository $repository;
    private int $userId;

    protected function setUp(): void
    {
        $pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new PushSubscriptionRepository($pdo, $encryption);
        $this->userId = (new UserAccountRepository($pdo, $encryption))->create('cap@test.com')->id;
    }

    public function testTheNewestDevicesAreKeptAndTheOldestRemoved(): void
    {
        $ids = $this->register(12);
        $this->assertSame($ids, array_values(array_unique($ids)));
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids, 'Premise: the engine hands out ids in insertion order.');

        $removed = $this->repository->deleteAllButNewest($this->userId, 10);

        $this->assertSame(2, $removed);
        $this->assertSame(array_slice($ids, 2), $this->keptIds());
    }

    /**
     * Two registrations arriving together each insert, then trim. The
     * trim that runs last has seen both inserts and must leave the
     * ceiling; the other, whichever it is, must not remove anything more.
     * Both inserts first, then both trims, is the interleaving where the
     * second trim has nothing left to do.
     */
    public function testTwoInsertsThenTwoTrimsEndAtTheCeilingWithTheNewestDevices(): void
    {
        $ids = $this->register(12);

        $this->assertSame(2, $this->repository->deleteAllButNewest($this->userId, 10));
        $this->assertSame(0, $this->repository->deleteAllButNewest($this->userId, 10));

        $this->assertSame(array_slice($ids, 2), $this->keptIds());
    }

    public function testAnAccountUnderTheCeilingKeepsEveryDevice(): void
    {
        $ids = $this->register(3);

        $this->assertSame(0, $this->repository->deleteAllButNewest($this->userId, 10));
        $this->assertSame($ids, $this->keptIds());
    }

    /**
     * @return list<int>
     */
    private function register(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->repository->create($this->userId, 'https://93.184.216.34/d' . $i, 'auth', 'p256dh');
        }

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function keptIds(): array
    {
        $ids = array_map(
            static fn ($subscription): int => $subscription->id,
            $this->repository->findByUserAccountId($this->userId)
        );
        sort($ids);

        return array_values($ids);
    }
}
