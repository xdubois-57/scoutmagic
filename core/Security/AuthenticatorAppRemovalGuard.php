<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * Whether an account's holder may remove its authenticator app themselves
 * (issue #2261) — **the hook part C of the chantier fills**: while the
 * connexion renforcée is active, chosen or required by the role (decision
 * D8), the app cannot be removed, only replaced (« Changer de téléphone »).
 *
 * Lot B wires none, and the app can then always be removed. A guard
 * answers the sentence « Mon compte » shows instead of removing, or null
 * when the removal may go ahead. The staff's removal (D16) does not ask it:
 * that is how a lost phone is recovered.
 */
interface AuthenticatorAppRemovalGuard
{
    public function refusal(int $userAccountId): ?string;
}
