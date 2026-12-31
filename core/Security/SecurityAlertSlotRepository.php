<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * A security-alert budget as a fixed number of slots per account and kind
 * of alert, each claimed by one statement (issue #1531, schema/core.sql:
 * security_alert_slots). Three kinds today: KIND_PUSH_DEVICE, the
 * « nouvel appareil de notification » alerts of an account,
 * KIND_SUPER_ADMIN_REACTIVATED, the alerts every super admin receives when
 * one account is reactivated, and KIND_STRONG_AUTH_SWITCH, the alerts of
 * the connexion renforcée's switch.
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
class SecurityAlertSlotRepository
{
    public const KIND_PUSH_DEVICE = 'push_device_added';
    public const KIND_SUPER_ADMIN_REACTIVATED = 'super_admin_reactivated';
    /** The connexion renforcée's switch, on and off together (issue #2261). */
    public const KIND_STRONG_AUTH_SWITCH = 'strong_auth_switch';

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Claims one of $slots slots of $kind for $userAccountId, free or last
     * claimed before $windowStart, at $now. Returns the slot number, or null when
     * every slot was claimed within the window.
     *
     * @param string $windowStart 'Y-m-d H:i:s'
     * @param string $now 'Y-m-d H:i:s'
     */
    public function claim(int $userAccountId, string $kind, int $slots, string $windowStart, string $now): ?int
    {
        for ($slot = 1; $slot <= $slots; $slot++) {
            try {
                $this->pdo->prepare(
                    'INSERT INTO security_alert_slots (user_account_id, kind, slot, claimed_at) VALUES (?, ?, ?, ?)'
                )->execute([$userAccountId, $kind, $slot, $now]);

                return $slot;
            } catch (\PDOException $error) {
                if ((string) $error->getCode() !== '23000') {
                    throw $error;
                }
            }

            $stmt = $this->pdo->prepare(
                'UPDATE security_alert_slots SET claimed_at = ? '
                    . 'WHERE user_account_id = ? AND kind = ? AND slot = ? AND claimed_at < ?'
            );
            $stmt->execute([$now, $userAccountId, $kind, $slot, $windowStart]);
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
    public function release(int $userAccountId, string $kind, int $slot, string $claimedAt): void
    {
        $this->pdo->prepare(
            'DELETE FROM security_alert_slots WHERE user_account_id = ? AND kind = ? AND slot = ? AND claimed_at = ?'
        )->execute([$userAccountId, $kind, $slot, $claimedAt]);
    }
}
