<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * `login_request_throttle_notices`: when an address was last reported as
 * refused by the hourly limit of a sign-in e-mail (issue #1458). Keyed on
 * the blind index, never the address. Same clock convention as
 * MagicLinkRepository: every time is computed in PHP and bound, so both
 * engines agree.
 */
class LoginRequestThrottleRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Take the right to report this address's refusal for the next
     * $windowSeconds: true for exactly one caller per address, mechanism and
     * window, false for every other — including a concurrent one.
     *
     * A row older than the window is taken back by a conditional UPDATE (one
     * winner: a second UPDATE re-reads the row the first just stamped); an
     * address with no row gets one by INSERT, and the unique index makes the
     * loser of a race for it fail rather than report twice.
     */
    public function claimNotice(string $mechanism, string $emailBlindIndex, int $windowSeconds = 3600): bool
    {
        $now = new \DateTimeImmutable();
        $cutoff = $now->modify("-{$windowSeconds} seconds")->format('Y-m-d H:i:s');

        $renew = $this->pdo->prepare(
            'UPDATE login_request_throttle_notices SET noticed_at = ?
             WHERE mechanism = ? AND email_blind_index = ? AND noticed_at <= ?'
        );
        $renew->execute([$now->format('Y-m-d H:i:s'), $mechanism, $emailBlindIndex, $cutoff]);
        if ($renew->rowCount() > 0) {
            return true;
        }

        try {
            $this->pdo->prepare(
                'INSERT INTO login_request_throttle_notices (mechanism, email_blind_index, noticed_at)
                 VALUES (?, ?, ?)'
            )->execute([$mechanism, $emailBlindIndex, $now->format('Y-m-d H:i:s')]);
        } catch (\PDOException $e) {
            // 23000: the row exists, and is younger than the window — this
            // address was already reported in it.
            if ((string) $e->getCode() === '23000') {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Give back a notice just claimed whose line could not be written, so
     * the next refusal reports instead of the hour passing in silence.
     */
    public function release(string $mechanism, string $emailBlindIndex): void
    {
        $this->pdo->prepare(
            'DELETE FROM login_request_throttle_notices WHERE mechanism = ? AND email_blind_index = ?'
        )->execute([$mechanism, $emailBlindIndex]);
    }

    /**
     * Delete the notices whose window is over: they decide nothing any
     * more, and each is an address's blind index. Returns the number
     * deleted.
     */
    public function deleteOlderThan(int $windowSeconds = 3600): int
    {
        $cutoff = (new \DateTimeImmutable("-{$windowSeconds} seconds"))->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare('DELETE FROM login_request_throttle_notices WHERE noticed_at <= ?');
        $stmt->execute([$cutoff]);

        return $stmt->rowCount();
    }
}
