<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage;

use Modules\Covoiturage\Repository\CarpoolRepository;

/**
 * The carpool repository, with a gesture of the test run just before a save
 * takes the carpool's lock, or once it holds it and has not committed — the
 * two instants at which a second simultaneous save matters (#1905).
 */
final class LockHookedCarpoolRepository extends CarpoolRepository
{
    public ?\Closure $beforeLock = null;
    public ?\Closure $afterLock = null;

    public function lockCarpool(int $id): void
    {
        if ($this->beforeLock !== null) {
            $hook = $this->beforeLock;
            $this->beforeLock = null;
            $hook();
        }
        parent::lockCarpool($id);
        if ($this->afterLock !== null) {
            $hook = $this->afterLock;
            $this->afterLock = null;
            $hook();
        }
    }
}
