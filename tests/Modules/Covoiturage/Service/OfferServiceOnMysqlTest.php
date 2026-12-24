<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Service;

use Modules\Covoiturage\Repository\CarpoolRepository;
use Modules\Covoiturage\Repository\OfferRepository;
use Modules\Covoiturage\Repository\SeatRequestRepository;
use Modules\Covoiturage\Service\CarpoolException;
use Modules\Covoiturage\Service\OfferService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Core\Member\MemberProfile;
use Tests\Modules\Covoiturage\CovoiturageTestHelper as H;
use Tests\Modules\Covoiturage\LockHookedSeatRequestRepository;
use Tests\UsesProductionEngine;

/**
 * A family never holds two requests in one car, even when its two
 * simultaneous submissions are served at once (#1506), with **two real
 * connections** on the engine production runs.
 *
 * The duplicate check read the car's requests before the transaction and
 * before the car's row was locked, so both of two simultaneous requests
 * found none and each created its own. The unit test of the same name
 * replays the order on SQLite, which has no row lock and serialises
 * writes; this one runs it where the lock is real.
 */
#[Group('database')]
final class OfferServiceOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private int $driver;
    private int $family;
    private int $offerId;
    private int $carpoolId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->driver = $this->account('conducteur');
        $this->family = $this->account('famille');
        $this->carpoolId = H::carpool($this->pdo);
        $this->offerId = H::offer($this->pdo, $this->carpoolId, $this->driver);
    }

    /** The premise: the locking branch runs here. On SQLite nothing below would test anything. */
    public function testThisEngineTakesTheLockingBranch(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    /**
     * The second request has made its first look and found nothing; before
     * it takes the lock, the first one creates its request and commits (on
     * another connection). The second must read it under the lock and stand
     * down: one request in the car, not two.
     */
    public function testTheRequestThatWaitedForTheLockStandsDownAndOnlyOneRequestExists(): void
    {
        $hooked = new LockHookedSeatRequestRepository($this->pdo, H::encryption());
        $mine = new OfferService(new OfferRepository($this->pdo, H::encryption()), $hooked, $this->pdo);
        $other = $this->secondConnection();
        $theirs = new OfferService(
            new OfferRepository($other, H::encryption()),
            new SeatRequestRepository($other, H::encryption()),
            $other
        );
        [$carpool, $offer] = $this->carpoolAndOffer();

        $hooked->beforeLock = function () use ($theirs, $carpool, $offer): void {
            $theirs->request($carpool, $offer, $this->input(), H::viewer($this->family), self::family(), 'Famille Leroy');
        };

        try {
            $mine->request($carpool, $offer, $this->input(), H::viewer($this->family), self::family(), 'Famille Leroy');
            $this->fail('The second request was created next to the first one.');
        } catch (CarpoolException $e) {
            $this->assertSame('Vous avez déjà une demande dans cette voiture.', $e->getMessage());
        }

        $this->assertSame(0, $hooked->created);
        $this->assertSame(1, $this->requestCount(), 'two requests of one family in one car');
        $this->assertFalse($this->pdo->inTransaction(), 'the refused request left its transaction open');
    }

    /**
     * The lock itself, not only the reading made once it is held. While the
     * first request holds the car's row and has not committed, a second one
     * on another connection cannot get past `lockOffer()`: it waits, and
     * here (one second of lock wait) gives up. Without `FOR UPDATE` it would
     * carry on, read nothing and create its own request — the test above
     * would not notice, since it runs the competitor to its commit first.
     */
    public function testASecondRequestCannotGetPastTheLockWhileTheFirstHoldsIt(): void
    {
        $hooked = new LockHookedSeatRequestRepository($this->pdo, H::encryption());
        $mine = new OfferService(new OfferRepository($this->pdo, H::encryption()), $hooked, $this->pdo);
        $other = $this->secondConnection();
        $theirs = new OfferService(
            new OfferRepository($other, H::encryption()),
            new SeatRequestRepository($other, H::encryption()),
            $other
        );
        [$carpool, $offer] = $this->carpoolAndOffer();

        $blocked = null;
        $hooked->afterLock = function () use ($theirs, $carpool, $offer, &$blocked): void {
            try {
                $theirs->request($carpool, $offer, $this->input(), H::viewer($this->family), self::family(), 'Famille Leroy');
            } catch (\PDOException $e) {
                $blocked = $e;
            }
        };

        $mine->request($carpool, $offer, $this->input(), H::viewer($this->family), self::family(), 'Famille Leroy');

        $this->assertNotNull($blocked, 'the second request got past the lock the first one held');
        $this->assertStringContainsString('Lock wait timeout', $blocked->getMessage());
        $this->assertSame(1, $this->requestCount());
        $this->assertFalse($other->inTransaction(), 'the request that gave up left its transaction open');
    }

    /**
     * The cap on an account's cars (issue #2042) is a count then an insert:
     * while one submission is between the two, another on a second
     * connection cannot count. Without the lock both would read « two cars »
     * and each add a third.
     */
    public function testASecondProposalCannotCountWhileTheFirstHoldsTheCarpool(): void
    {
        // One car already, from setUp(): one short of the cap after this.
        for ($i = 1; $i < OfferService::MAX_CARS_PER_DIRECTION - 1; $i++) {
            H::offer($this->pdo, $this->carpoolId, $this->driver);
        }
        $hooked = new class ($this->pdo, H::encryption()) extends OfferRepository {
            public ?\Closure $afterCount = null;

            public function countForDriverLocking(int $carpoolId, string $direction, int $accountId): int
            {
                $count = parent::countForDriverLocking($carpoolId, $direction, $accountId);
                if ($this->afterCount !== null) {
                    ($this->afterCount)();
                }

                return $count;
            }
        };
        $mine = new OfferService($hooked, new SeatRequestRepository($this->pdo, H::encryption()), $this->pdo);
        $other = $this->secondConnection();
        $theirs = new OfferService(
            new OfferRepository($other, H::encryption()),
            new SeatRequestRepository($other, H::encryption()),
            $other
        );
        [$carpool] = $this->carpoolAndOffer();

        $blocked = null;
        $hooked->afterCount = function () use ($theirs, $carpool, &$blocked): void {
            try {
                $theirs->propose($carpool, $this->offerInput(), H::viewer($this->driver));
            } catch (\PDOException $e) {
                $blocked = $e;
            }
        };

        $mine->propose($carpool, $this->offerInput(), H::viewer($this->driver));

        $this->assertNotNull($blocked, 'the second proposal counted while the first held the carpool');
        $this->assertStringContainsString('Lock wait timeout', $blocked->getMessage());
        $this->assertFalse($other->inTransaction(), 'the proposal that gave up left its transaction open');

        // Served after the first one, it reads its car and is refused.
        try {
            $theirs->propose($carpool, $this->offerInput(), H::viewer($this->driver));
            $this->fail('One car too many was accepted.');
        } catch (CarpoolException $e) {
            $this->assertStringContainsString('Vous proposez déjà', $e->getMessage());
        }
        $this->assertSame(
            OfferService::MAX_CARS_PER_DIRECTION,
            (int) $this->pdo->query('SELECT COUNT(*) FROM carpool_offers')->fetchColumn()
        );
    }

    /** One request alone is created, as before. */
    public function testALoneRequestIsCreated(): void
    {
        $service = new OfferService(
            new OfferRepository($this->pdo, H::encryption()),
            new SeatRequestRepository($this->pdo, H::encryption()),
            $this->pdo
        );
        [$carpool, $offer] = $this->carpoolAndOffer();

        $service->request($carpool, $offer, $this->input(), H::viewer($this->family), self::family(), 'Famille Leroy');

        $this->assertSame(1, $this->requestCount());
    }

    /** @return array{0: \Modules\Covoiturage\Repository\Carpool, 1: \Modules\Covoiturage\Repository\Offer} */
    private function carpoolAndOffer(): array
    {
        $carpool = (new CarpoolRepository($this->pdo))->findById($this->carpoolId);
        $offer = (new OfferRepository($this->pdo, H::encryption()))->findById($this->offerId);
        $this->assertNotNull($carpool);
        $this->assertNotNull($offer);

        return [$carpool, $offer];
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        return ['passengers' => ['11'], 'phone' => '0495 88 77 66'];
    }

    /** @return array<string, string> */
    private function offerInput(): array
    {
        return [
            'direction' => 'outbound',
            'departure_time' => '08:30',
            'endpoint' => 'Parking des locaux',
            'seats' => '4',
            'driver_name' => 'Camille Leroy',
            'phone' => '0495 88 77 66',
            'note' => '',
        ];
    }

    /** @return list<MemberProfile> */
    private static function family(): array
    {
        return [new MemberProfile(
            11, 11, 'D11', 'Tom', 'Leroy', null, null, null, null,
            null, null, null, null, null, false, false, [], [], '2026-2027'
        )];
    }

    private function requestCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM carpool_requests')->fetchColumn();
    }

    private function account(string $name): int
    {
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc-' . $name, 'idx-' . $name]);

        return (int) $this->pdo->lastInsertId();
    }

    private function secondConnection(): \PDO
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');

        return $other;
    }
}
