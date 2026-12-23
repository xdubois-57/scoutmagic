<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Service;

use Core\Security\Role;
use Modules\Calendar\Api\EventSummary;
use Modules\Covoiturage\Repository\Carpool;
use Modules\Covoiturage\Repository\CarpoolRepository;
use Modules\Covoiturage\Repository\OfferRepository;
use Modules\Covoiturage\Service\CarpoolChangedException;
use Modules\Covoiturage\Service\CarpoolService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Covoiturage\CovoiturageTestHelper as H;
use Tests\Modules\Covoiturage\FakeCalendar;
use Tests\Modules\Covoiturage\FakeEventAudience;
use Tests\Modules\Covoiturage\LockHookedCarpoolRepository;
use Tests\UsesProductionEngine;

/**
 * Two saves of the organising form arriving together never overwrite one
 * another (#1905), with **two real connections** on the engine production
 * runs: SQLite, where the other tests run, has no row lock.
 */
#[Group('database')]
final class CarpoolServiceOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private int $carpoolId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->carpoolId = H::carpool($this->pdo);
    }

    /** The premise: the locking branch runs here. On SQLite nothing below would test anything. */
    public function testThisEngineTakesTheLockingBranch(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    /**
     * The second save passed its first look; before it takes the lock, the
     * first one commits. Read again under the lock, it is refused.
     */
    public function testTheSaveThatWaitedForTheLockIsRefused(): void
    {
        $hooked = new LockHookedCarpoolRepository($this->pdo);
        $other = $this->secondConnection();
        $opened = $this->carpool();
        $hooked->beforeLock = function () use ($other, $opened): void {
            $this->save($this->service(new CarpoolRepository($other), $other), $opened, 'Gare de Wavre');
        };

        try {
            $this->save($this->service($hooked, $this->pdo), $opened, 'Gare de Namur');
            $this->fail('The second save overwrote the first one.');
        } catch (CarpoolChangedException) {
        }

        $this->assertSame('Gare de Wavre', $this->carpool()->address);
        $this->assertFalse($this->pdo->inTransaction(), 'the refused save left its transaction open');
    }

    /**
     * The lock itself: while the first save holds the carpool's row, a second
     * one cannot get past it — it waits, and here (one second) gives up.
     */
    public function testASecondSaveCannotGetPastTheLockWhileTheFirstHoldsIt(): void
    {
        $hooked = new LockHookedCarpoolRepository($this->pdo);
        $other = $this->secondConnection();
        $opened = $this->carpool();
        $blocked = null;
        $hooked->afterLock = function () use ($other, $opened, &$blocked): void {
            try {
                $this->save($this->service(new CarpoolRepository($other), $other), $opened, 'Gare de Wavre');
            } catch (\PDOException $e) {
                $blocked = $e;
            }
        };

        $this->save($this->service($hooked, $this->pdo), $opened, 'Gare de Namur');

        $this->assertNotNull($blocked, 'the second save got past the lock the first one held');
        $this->assertStringContainsString('Lock wait timeout', $blocked->getMessage());
        $this->assertSame('Gare de Namur', $this->carpool()->address);
        $this->assertFalse($other->inTransaction(), 'the save that gave up left its transaction open');
    }

    private function carpool(): Carpool
    {
        $carpool = (new CarpoolRepository($this->pdo))->findById($this->carpoolId);
        $this->assertNotNull($carpool);

        return $carpool;
    }

    private function service(CarpoolRepository $carpools, \PDO $pdo): CarpoolService
    {
        return new CarpoolService(
            $carpools,
            new OfferRepository($pdo, H::encryption()),
            H::sections($pdo),
            H::members($pdo),
            new FakeCalendar([
                new EventSummary(502, 'Fête d’unité', 'Louveteaux', H::day(20), H::day(20), null, 'Basse-Wavre', 20, 'Louveteaux'),
            ]),
            FakeEventAudience::openAudience()
        );
    }

    private function save(CarpoolService $service, Carpool $opened, string $address): void
    {
        $service->update($opened, [
            'event_ids' => ['502'],
            'address' => $address,
            'outbound_date' => H::day(20),
            'return_date' => '',
            'confirm_free_trip' => '1',
            'version' => $opened->formVersion(),
        ], H::viewer(1, Role::ADMIN));
    }

    private function secondConnection(): \PDO
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');

        return $other;
    }
}
