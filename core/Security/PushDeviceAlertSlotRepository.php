<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * The « nouvel appareil de notification » alert budget as a fixed number of
 * slots per account, each claimed by one statement (issue #1531,
 * schema/core.sql: push_device_alert_slots).
 *
 * Counting sent alerts and then sending is a read followed by a write, and
 * two registrations running side by side — the advisory lock of Core\
 * Notification\PushDeviceRegistration not obtained in time — could each
 * read the same count. A slot is taken instead: an INSERT the primary key
 * refuses to a second claimant, or an UPDATE of a slot whose last claim
 * has left the window, which the row lock gives to one claimant only (the
 * other re-reads the row once the first has written and no longer matches).
 * Each slot is claimed at most once per window, so no rolling window holds
 * more alerts than there are slots.
 *
 * Portable on purpose: no INSERT IGNORE (SQLite spells it otherwise) — the
 * refused INSERT is a caught integrity violation. `rowCount()` is read only
 * after an UPDATE whose matching row always changes (its claim moves
 * forward), where MySQL's « changed » and SQLite's « found » agree;
 * PushDeviceRegistrationOnMysqlTest holds it on the production engine.
 */
class PushDeviceAlertSlotRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Claims one of $slots slots for $userAccountId, free or last claimed
     * before $windowStart, at $now. Returns the slot number, or null when
     * every slot was claimed within the window.
     *
     * @param string $windowStart 'Y-m-d H:i:s'
     * @param string $now 'Y-m-d H:i:s'
     */
    public function claim(int $userAccountId, int $slots, string $windowStart, string $now): ?int
    {
        for ($slot = 1; $slot <= $slots; $slot++) {
            try {
                $this->pdo->prepare(
                    'INSERT INTO push_device_alert_slots (user_account_id, slot, claimed_at) VALUES (?, ?, ?)'
                )->execute([$userAccountId, $slot, $now]);

                return $slot;
            } catch (\PDOException $error) {
                if ((string) $error->getCode() !== '23000') {
                    throw $error;
                }
            }

            $stmt = $this->pdo->prepare(
                'UPDATE push_device_alert_slots SET claimed_at = ? '
                    . 'WHERE user_account_id = ? AND slot = ? AND claimed_at < ?'
            );
            $stmt->execute([$now, $userAccountId, $slot, $windowStart]);
            if ($stmt->rowCount() === 1) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Gives a claimed slot back — the alert it was claimed for did not reach
     * the holder, and must not spend the budget. Only the claim made at
     * $claimedAt is released, never a later one.
     */
    public function release(int $userAccountId, int $slot, string $claimedAt): void
    {
        $this->pdo->prepare(
            'DELETE FROM push_device_alert_slots WHERE user_account_id = ? AND slot = ? AND claimed_at = ?'
        )->execute([$userAccountId, $slot, $claimedAt]);
    }
}
