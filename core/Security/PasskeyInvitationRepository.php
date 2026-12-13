<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Config\AppClock;
use Core\Service\DateInput;

/**
 * Whether this account answered « Plus tard » to the « Connexion
 * simplifiée » proposal of the installed application's welcome dialog
 * (ARCHITECTURE.md §8.111, #1810): `user_accounts.
 * passkey_invitation_dismissed_at`.
 *
 * The mirror of Core\Notification\PushInvitationRepository, and for the
 * same reason the state lives on the account and never on the device: two
 * accounts using the same installed application in turn must not inherit
 * each other's answer, and nothing about a display preference is worth a
 * device-side identity or a cookie. **Only the refusal is written here.**
 * Registering a key writes a `webauthn_credentials` row, which is what
 * stops the proposal — the dialog only offers the account's first key.
 *
 * No journaling: this is a display preference, not an action on the
 * unit's data. Adding the key itself is journaled and alerted
 * (`AccountSecurityChange::PasskeyAdded`) where it always was.
 */
class PasskeyInvitationRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * When this account said « Plus tard », or null when it never did —
     * which is also the answer for an account row that no longer exists.
     */
    public function dismissedAt(int $accountId): ?\DateTimeImmutable
    {
        $stmt = $this->pdo->prepare('SELECT passkey_invitation_dismissed_at FROM user_accounts WHERE id = ?');
        $stmt->execute([$accountId]);
        $value = $stmt->fetchColumn();

        // Same reading as PushInvitationRepository::dismissedAt(): an empty
        // or malformed column reads as "never answered", not as now.
        return DateInput::fromStorage(is_string($value) ? $value : null, AppClock::zone());
    }

    /**
     * Records « Plus tard » — after which the proposal is never made to
     * this account again on any device; « Mon compte » stays the way in.
     */
    public function dismiss(int $accountId): void
    {
        $stmt = $this->pdo->prepare('UPDATE user_accounts SET passkey_invitation_dismissed_at = ? WHERE id = ?');
        $stmt->execute([AppClock::now()->format('Y-m-d H:i:s'), $accountId]);
    }
}
