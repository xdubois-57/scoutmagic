<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Service;

use Core\Database\AdvisoryLock;
use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;

/**
 * How many live travel lookups one account may ask for (issue #1536).
 *
 * A travel lookup takes the site-wide geocoding slot, then the routing
 * one. A newer request only displaces the same account's older one, so an
 * account looping over different addresses kept the slot busy: the
 * leaders' address lookups answered « indisponible » and the background
 * tasks lost their turn. {@see self::LIMIT} lookups per
 * {@see self::WINDOW_MINUTES} minutes and per account, counted **before**
 * either slot is asked for; past it the lookup is refused without touching
 * them, and the form falls back to its 30-minute rule.
 *
 * The count lives in `human_check_rate_limits` under a purpose of its own,
 * keyed on a blind index of the account — no migration, and the table's
 * daily purge keeps an hour, past this window. Counting and recording are
 * one reservation under a named lock per account, so a burst of parallel
 * requests cannot all read 49 and all go; a request that does not get the
 * lock is refused, which for a burst from one account is the truth.
 */
final class TravelLookupBudget
{
    public const LIMIT = 50;
    public const WINDOW_MINUTES = 10;

    private const PURPOSE = 'carpool_travel_lookup';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly HumanCheckRateLimitRepository $counts,
        private readonly EncryptionService $encryption
    ) {
    }

    /** True when $accountId may run one more lookup, which is now counted. */
    public function admit(int $accountId): bool
    {
        $key = $this->encryption->blindIndex((string) $accountId, self::PURPOSE);
        $lock = self::PURPOSE . ':' . substr($key, 0, 32);
        if (!AdvisoryLock::acquire($this->pdo, $lock)) {
            return false;
        }

        try {
            $since = (new \DateTimeImmutable('-' . self::WINDOW_MINUTES . ' minutes'))->format('Y-m-d H:i:s');
            if ($this->counts->countSince($key, self::PURPOSE, $since) >= self::LIMIT) {
                return false;
            }
            $this->counts->record($key, self::PURPOSE);

            return true;
        } finally {
            AdvisoryLock::release($this->pdo, $lock);
        }
    }
}
