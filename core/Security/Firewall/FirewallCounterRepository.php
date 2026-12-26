<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/**
 * `firewall_daily_counts`: how many requests each detector recognised on a
 * day, and how many were set aside. A date, a name and a number — no source, nothing personal.
 */
class FirewallCounterRepository
{
    public const PROBES = 'probes';
    public const PARAMETERS = 'parameters';
    public const BURSTS = 'bursts';
    public const CHECKS_PASSED = 'checks_passed';
    public const CHECKS_FAILED = 'checks_failed';
    public const LIFTED = 'lifted';
    /** Suspicious, but asked for by another site's page: held against nobody. */
    public const FOREIGN = 'foreign';

    public function __construct(private \PDO $pdo)
    {
    }

    public function increment(string $counter, \DateTimeImmutable $day): void
    {
        // The portable pairing of Core\Mail\Transport\SendCounterRepository.
        $sql = 'INSERT INTO firewall_daily_counts (count_date, counter, total) VALUES (?, ?, 1)'
            . ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? ' ON CONFLICT(count_date, counter) DO UPDATE SET total = total + 1'
                : ' ON DUPLICATE KEY UPDATE total = total + 1');
        $this->pdo->prepare($sql)->execute([$day->format('Y-m-d'), $counter]);
    }

    /** @return array<string, int> counter => total from $firstDay on, a counter never touched absent */
    public function totalsSince(\DateTimeImmutable $firstDay): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT counter, SUM(total) AS total FROM firewall_daily_counts WHERE count_date >= ? GROUP BY counter'
        );
        $stmt->execute([$firstDay->format('Y-m-d')]);

        return array_map(intval(...), $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function deleteBefore(\DateTimeImmutable $day): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM firewall_daily_counts WHERE count_date < ?');
        $stmt->execute([$day->format('Y-m-d')]);

        return $stmt->rowCount();
    }
}
