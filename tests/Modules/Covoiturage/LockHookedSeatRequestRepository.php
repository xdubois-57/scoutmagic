<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage;

use Modules\Covoiturage\Repository\SeatRequestRepository;

/**
 * The seat-request repository, with a gesture of the test run just before a
 * request takes the car's lock — the instant at which, in production, a
 * second simultaneous request is waiting while the first one commits (issue
 * #1506).
 *
 * `$created` counts the rows THIS repository was asked to create, so a test
 * can say that the waiting request wrote nothing, whatever the rollback did
 * to the rows the competing request had written on the same connection.
 */
final class LockHookedSeatRequestRepository extends SeatRequestRepository
{
    public ?\Closure $beforeLock = null;
    public int $created = 0;

    public function lockOffer(int $offerId): void
    {
        if ($this->beforeLock !== null) {
            $hook = $this->beforeLock;
            $this->beforeLock = null;
            $hook();
        }
        parent::lockOffer($offerId);
    }

    public function create(mixed ...$arguments): int
    {
        $this->created++;

        return parent::create(...$arguments);
    }
}
