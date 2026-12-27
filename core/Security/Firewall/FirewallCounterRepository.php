<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Database\ConstraintViolation;

/**
 * `firewall_daily_counts`: how many requests each detector recognised on a
 * day, and how many were set aside. A date, a name and a number — no source, nothing personal.
 */
class FirewallCounterRepository
{
    public const PROBES = 'probes';
    public const PARAMETERS = 'parameters';
    public const BURSTS = 'bursts';
    public const HONEYPOTS = 'honeypots';
    public const CHECKS_PASSED = 'checks_passed';
    public const CHECKS_FAILED = 'checks_failed';
    public const LIFTED = 'lifted';
    /** Suspicious, but asked for by another site's page: held against nobody. */
    public const FOREIGN = 'foreign';

    /** The filled honeypots a second opinion confirmed; $by is SecondOpinion::CROWDSEC or a service's id. */
    public static function honeypotsConfirmedBy(string $by): string
    {
        return 'honeypots_' . $by;
    }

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

    /**
     * Adds one unless the day already has $ceiling: false then. The ceiling is
     * in the UPDATE, so requests arriving together never go past it.
     */
    public function incrementBelow(string $counter, \DateTimeImmutable $day, int $ceiling): bool
    {
        $date = $day->format('Y-m-d');
        try {
            $this->pdo->prepare('INSERT INTO firewall_daily_counts (count_date, counter, total) VALUES (?, ?, 0)')
                ->execute([$date, $counter]);
        } catch (\PDOException $e) {
            if (!ConstraintViolation::isDuplicateKey($e)) {
                throw $e;
            }
        }
        $stmt = $this->pdo->prepare(
            'UPDATE firewall_daily_counts SET total = total + 1 WHERE count_date = ? AND counter = ? AND total < ?'
        );
        $stmt->bindValue(1, $date);
        $stmt->bindValue(2, $counter);
        $stmt->bindValue(3, $ceiling, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    public function totalOn(string $counter, \DateTimeImmutable $day): int
    {
        $stmt = $this->pdo->prepare('SELECT total FROM firewall_daily_counts WHERE count_date = ? AND counter = ?');
        $stmt->execute([$day->format('Y-m-d'), $counter]);

        return (int) $stmt->fetchColumn();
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

    /** @return array<string, array<string, int>> date (Y-m-d) => counter => total, from $firstDay on */
    public function dailySince(\DateTimeImmutable $firstDay): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT count_date, counter, total FROM firewall_daily_counts WHERE count_date >= ?'
        );
        $stmt->execute([$firstDay->format('Y-m-d')]);
        $days = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $days[(string) $row['count_date']][(string) $row['counter']] = (int) $row['total'];
        }

        return $days;
    }

    public function deleteBefore(\DateTimeImmutable $day): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM firewall_daily_counts WHERE count_date < ?');
        $stmt->execute([$day->format('Y-m-d')]);

        return $stmt->rowCount();
    }
}
