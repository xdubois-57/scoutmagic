<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Database\ConstraintViolation;
use Core\Service\DateInput;

/**
 * `firewall_sources` (#2108). Every instant is computed in PHP and bound:
 * one clock on both sides of each comparison.
 */
class FirewallSourceRepository
{
    private const FORMAT = 'Y-m-d H:i:s';
    private const HASHES_PER_QUERY = 500;

    public function __construct(private \PDO $pdo)
    {
    }

    /** The one read an ordinary request costs: a lookup on the primary key. */
    public function find(string $sourceHash): ?FirewallSource
    {
        $stmt = $this->pdo->prepare('SELECT * FROM firewall_sources WHERE source_hash = ?');
        $stmt->execute([$sourceHash]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::hydrate($row);
    }

    /**
     * Adds to the score of the current window, or opens a new window when the
     * last one started before $windowStart.
     *
     * The counter is assigned before its window's start: MySQL evaluates the
     * assignments left to right on the values already changed.
     */
    public function addScore(
        string $sourceHash,
        int $points,
        \DateTimeImmutable $now,
        \DateTimeImmutable $windowStart,
        \DateTimeImmutable $expiresAt
    ): void {
        $this->updateRow(
            $sourceHash,
            $expiresAt,
            'UPDATE firewall_sources SET
                score = CASE WHEN score_since IS NULL OR score_since <= ? THEN ? ELSE score + ? END,
                score_since = CASE WHEN score_since IS NULL OR score_since <= ? THEN ? ELSE score_since END,
                last_hit_at = ?,
                expires_at = CASE WHEN expires_at < ? THEN ? ELSE expires_at END
             WHERE source_hash = ?',
            [
                $windowStart->format(self::FORMAT), $points, $points,
                $windowStart->format(self::FORMAT), $now->format(self::FORMAT),
                $now->format(self::FORMAT),
                $expiresAt->format(self::FORMAT), $expiresAt->format(self::FORMAT),
                $sourceHash,
            ]
        );
    }

    /** For « sources concernées » only: neither the score, the tier nor the expiry moves. */
    public function markSeen(string $sourceHash, \DateTimeImmutable $now): void
    {
        $this->pdo->prepare('UPDATE firewall_sources SET last_hit_at = ? WHERE source_hash = ?')
            ->execute([$now->format(self::FORMAT), $sourceHash]);
    }

    /** Counts one refused answer — a 404, or a CSRF refusal — in the current burst window. */
    public function addRefusal(
        string $sourceHash,
        FirewallRule $rule,
        \DateTimeImmutable $now,
        \DateTimeImmutable $windowStart,
        \DateTimeImmutable $expiresAt
    ): void {
        $start = $windowStart->format(self::FORMAT);
        $this->updateRow(
            $sourceHash,
            $expiresAt,
            'UPDATE firewall_sources SET
                not_found_count = CASE WHEN burst_since IS NULL OR burst_since <= ? THEN ? ELSE not_found_count + ? END,
                csrf_count = CASE WHEN burst_since IS NULL OR burst_since <= ? THEN ? ELSE csrf_count + ? END,
                burst_since = CASE WHEN burst_since IS NULL OR burst_since <= ? THEN ? ELSE burst_since END,
                expires_at = CASE WHEN expires_at < ? THEN ? ELSE expires_at END
             WHERE source_hash = ?',
            [
                $start, $notFound = $rule === FirewallRule::NotFoundBurst ? 1 : 0, $notFound,
                $start, $csrf = $rule === FirewallRule::CsrfBurst ? 1 : 0, $csrf,
                $start, $now->format(self::FORMAT),
                $expiresAt->format(self::FORMAT), $expiresAt->format(self::FORMAT),
                $sourceHash,
            ]
        );
    }

    /** A row to keep a second opinion on, for a source that has none yet. */
    public function remember(string $sourceHash, \DateTimeImmutable $expiresAt): void
    {
        $this->ensureRow($sourceHash, $expiresAt);
    }

    public function noteListed(string $sourceHash, bool $isListed): void
    {
        $this->pdo->prepare('UPDATE firewall_sources SET is_listed = ? WHERE source_hash = ?')
            ->execute([(int) $isListed, $sourceHash]);
    }

    /**
     * True for the one request that may ask $service about this source: no
     * score of that service since $freshSince, and no unanswered lookup since
     * $retrySince. The row then lives at least until $expiresAt, or the same
     * question would be asked again.
     */
    public function claimReputation(
        string $sourceHash,
        string $service,
        \DateTimeImmutable $now,
        \DateTimeImmutable $freshSince,
        \DateTimeImmutable $retrySince,
        \DateTimeImmutable $expiresAt
    ): bool {
        $stmt = $this->pdo->prepare(
            'UPDATE firewall_sources SET reputation_service = ?, reputation_score = NULL, reputation_at = ?,
                expires_at = CASE WHEN expires_at < ? THEN ? ELSE expires_at END
             WHERE source_hash = ? AND (reputation_at IS NULL OR reputation_service <> ? OR reputation_at <= ?
                OR (reputation_score IS NULL AND reputation_at <= ?))'
        );
        $stmt->execute([
            $service, $now->format(self::FORMAT),
            $expiresAt->format(self::FORMAT), $expiresAt->format(self::FORMAT),
            $sourceHash, $service, $freshSince->format(self::FORMAT), $retrySince->format(self::FORMAT),
        ]);

        return $stmt->rowCount() === 1;
    }

    public function storeReputation(string $sourceHash, string $service, int $score): void
    {
        $this->pdo->prepare(
            'UPDATE firewall_sources SET reputation_score = ? WHERE source_hash = ? AND reputation_service = ?'
        )->execute([$score, $sourceHash, $service]);
    }

    /** A score is kept a day, however long the source itself is. */
    public function forgetReputations(\DateTimeImmutable $before): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE firewall_sources SET reputation_service = NULL, reputation_score = NULL, reputation_at = NULL
             WHERE reputation_at <= ?'
        );
        $stmt->execute([$before->format(self::FORMAT)]);

        return $stmt->rowCount();
    }

    /** Who confirmed an offence is only of use while the source is held back. */
    public function forgetConfirmations(\DateTimeImmutable $now): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE firewall_sources SET confirmed_by = NULL
             WHERE confirmed_by IS NOT NULL AND (tier_until IS NULL OR tier_until <= ?)'
        );
        $stmt->execute([$now->format(self::FORMAT)]);

        return $stmt->rowCount();
    }

    /**
     * Moves the source to a tier, unless another request of the same burst
     * already did: the row must still carry the offence and the tier this one
     * was decided on. True for the one that wins.
     *
     * @param ?string $confirmedBy who confirmed it, kept while the source is held back
     */
    public function recordOffence(
        FirewallSource $seen,
        int $offenceNumber,
        FirewallTier $tier,
        FirewallRule $reason,
        ?string $reasonDetail,
        \DateTimeImmutable $now,
        ?string $confirmedBy = null
    ): bool {
        $previous = $seen->lastOffenceAt?->format(self::FORMAT);
        $stmt = $this->pdo->prepare(
            'UPDATE firewall_sources SET
                tier = ?, tier_until = ?, offence_count = ?, last_offence_at = ?, last_hit_at = ?,
                reason = ?, reason_detail = ?, confirmed_by = ?, expires_at = ?
             WHERE source_hash = ? AND offence_count = ? AND tier = ? AND '
                . ($previous === null ? 'last_offence_at IS NULL' : 'last_offence_at = ?')
        );
        $stmt->execute([
            $tier->value,
            $now->modify('+' . $tier->durationSeconds() . ' seconds')->format(self::FORMAT),
            $offenceNumber,
            $now->format(self::FORMAT),
            $now->format(self::FORMAT),
            $reason->value,
            $reasonDetail,
            $confirmedBy,
            $now->modify('+' . FirewallTier::OFFENCE_MEMORY_DAYS . ' days')->format(self::FORMAT),
            $seen->sourceHash,
            $seen->offenceCount,
            $seen->tier->value,
            ...($previous === null ? [] : [$previous]),
        ]);

        return $stmt->rowCount() === 1;
    }

    /** One journal line per source and per hour: true for the request that may write it. */
    public function claimJournalSlot(string $sourceHash, \DateTimeImmutable $now, \DateTimeImmutable $since): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE firewall_sources SET journaled_at = ?
             WHERE source_hash = ? AND (journaled_at IS NULL OR journaled_at <= ?)'
        );
        $stmt->execute([$now->format(self::FORMAT), $sourceHash, $since->format(self::FORMAT)]);

        return $stmt->rowCount() === 1;
    }

    /** The check was passed: the tier goes, the memory of the offence stays (D3). */
    public function clearCheck(string $sourceHash): void
    {
        $this->pdo->prepare(
            'UPDATE firewall_sources SET tier = 0, tier_until = NULL, score = 0, not_found_count = 0, csrf_count = 0
             WHERE source_hash = ? AND tier = ?'
        )->execute([$sourceHash, FirewallTier::Check->value]);
    }

    /**
     * The superadmin lifts it: the tier and the offences go. The hour of the
     * last journal line stays, so that lifting does not reopen the journal.
     */
    public function lift(string $sourceHash): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE firewall_sources SET tier = 0, tier_until = NULL, score = 0, not_found_count = 0, csrf_count = 0,
                offence_count = 0, last_offence_at = NULL, confirmed_by = NULL
             WHERE source_hash = ? AND tier <> 0'
        );
        $stmt->execute([$sourceHash]);

        return $stmt->rowCount() === 1;
    }

    /** What was only observed is not held against anybody (FirewallModeSwitch). The figures stay. */
    public function forgetOffences(): void
    {
        $this->pdo->prepare(
            'UPDATE firewall_sources SET tier = 0, tier_until = NULL, score = 0, not_found_count = 0, csrf_count = 0,
                offence_count = 0, last_offence_at = NULL, confirmed_by = NULL'
        )->execute();
    }

    /** @return list<FirewallSource> the sources held back now, the longest first */
    public function findHeldBack(\DateTimeImmutable $now, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM firewall_sources WHERE tier_until > ? AND tier <> 0
             ORDER BY tier DESC, tier_until DESC, source_hash LIMIT ?'
        );
        $stmt->bindValue(1, $now->format(self::FORMAT));
        $stmt->bindValue(2, max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();

        return array_map(self::hydrate(...), array_values($stmt->fetchAll(\PDO::FETCH_ASSOC)));
    }

    public function countHeldBack(\DateTimeImmutable $now): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM firewall_sources WHERE tier_until > ? AND tier <> 0');
        $stmt->execute([$now->format(self::FORMAT)]);

        return (int) $stmt->fetchColumn();
    }

    /** Sources that sent at least one suspicious request since $since. */
    public function countSeenSince(\DateTimeImmutable $since): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM firewall_sources WHERE last_hit_at >= ?');
        $stmt->execute([$since->format(self::FORMAT)]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * How many of these sources sent at least one suspicious request since $since.
     *
     * @param list<string> $sourceHashes
     */
    public function countSeenAmong(array $sourceHashes, \DateTimeImmutable $since): int
    {
        $count = 0;
        foreach (array_chunk($sourceHashes, self::HASHES_PER_QUERY) as $chunk) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM firewall_sources WHERE last_hit_at >= ? AND source_hash IN ('
                    . implode(', ', array_fill(0, count($chunk), '?')) . ')'
            );
            $stmt->execute([$since->format(self::FORMAT), ...$chunk]);
            $count += (int) $stmt->fetchColumn();
        }

        return $count;
    }

    public function deleteExpired(\DateTimeImmutable $now): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM firewall_sources WHERE expires_at <= ?');
        $stmt->execute([$now->format(self::FORMAT)]);

        return $stmt->rowCount();
    }

    /**
     * Every update that comes here changes its row, so none changed means the
     * hourly purge took it between the two statements: then once more.
     *
     * @param literal-string $sql
     * @param list<int|string> $parameters
     */
    private function updateRow(
        string $sourceHash,
        \DateTimeImmutable $expiresAt,
        string $sql,
        array $parameters
    ): void {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->ensureRow($sourceHash, $expiresAt);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($parameters);
            if ($stmt->rowCount() > 0) {
                return;
            }
        }
    }

    /** Two first requests at once: the second INSERT meets the key, and the row is there. */
    private function ensureRow(string $sourceHash, \DateTimeImmutable $expiresAt): void
    {
        $exists = $this->pdo->prepare('SELECT 1 FROM firewall_sources WHERE source_hash = ?');
        $exists->execute([$sourceHash]);
        if ($exists->fetchColumn() !== false) {
            return;
        }
        try {
            $this->pdo->prepare('INSERT INTO firewall_sources (source_hash, expires_at) VALUES (?, ?)')
                ->execute([$sourceHash, $expiresAt->format(self::FORMAT)]);
        } catch (\PDOException $e) {
            if (!ConstraintViolation::isDuplicateKey($e)) {
                throw $e;
            }
        }
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): FirewallSource
    {
        return new FirewallSource(
            (string) $row['source_hash'],
            (int) $row['score'],
            (int) $row['not_found_count'],
            (int) $row['csrf_count'],
            FirewallTier::tryFrom((int) $row['tier']) ?? FirewallTier::None,
            DateInput::fromStorage($row['tier_until']),
            (int) $row['offence_count'],
            DateInput::fromStorage($row['last_offence_at']),
            FirewallRule::tryFrom((string) $row['reason']),
            $row['reason_detail'] === null ? null : (string) $row['reason_detail'],
            $row['is_listed'] === null ? null : (bool) $row['is_listed'],
            $row['reputation_service'] === null ? null : (string) $row['reputation_service'],
            $row['reputation_score'] === null ? null : (int) $row['reputation_score'],
            DateInput::fromStorage($row['reputation_at']),
            $row['confirmed_by'] === null ? null : (string) $row['confirmed_by']
        );
    }
}
