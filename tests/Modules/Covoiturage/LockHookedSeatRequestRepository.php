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
 * `$afterLock` is the other half: the first request holds the lock and has
 * not committed, which is the only moment at which a second request can be
 * made to wait — and so the only one that tests the lock itself, rather than
 * the reading made once it is held.
 *
 * `$created` counts the rows THIS repository was asked to create, so a test
 * can say that the waiting request wrote nothing, whatever the rollback did
 * to the rows the competing request had written on the same connection.
 */
final class LockHookedSeatRequestRepository extends SeatRequestRepository
{
    public ?\Closure $beforeLock = null;
    /** Run once the car's row is held and before the transaction ends: a second request now has to wait. */
    public ?\Closure $afterLock = null;
    public int $created = 0;

    public function lockOffer(int $offerId): void
    {
        if ($this->beforeLock !== null) {
            $hook = $this->beforeLock;
            $this->beforeLock = null;
            $hook();
        }
        parent::lockOffer($offerId);
        if ($this->afterLock !== null) {
            $hook = $this->afterLock;
            $this->afterLock = null;
            $hook();
        }
    }

    public function create(mixed ...$arguments): int
    {
        $this->created++;

        return parent::create(...$arguments);
    }
}
