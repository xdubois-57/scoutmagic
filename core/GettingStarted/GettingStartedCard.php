<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\GettingStarted;

/**
 * What the server knows about the « Bien démarrer dans votre unité » card
 * of one account (ARCHITECTURE.md §8.131, #1812): the half of each step
 * that depends on the account and the unit. The other half — is this the
 * installed application, can this browser create a key, may it still be
 * asked for notifications — is the device's, and
 * public/assets/js/getting-started.js removes the lines it cannot carry
 * out.
 *
 * Installing the application is not a field: it depends on the device
 * alone, so every card carries that line and the browser keeps or drops it.
 */
final class GettingStartedCard
{
    /**
     * @param list<array{member_year_id: int, first_name: string}> $familyMembers
     *        the members whose addresses this account manages, for
     *        « Ajouter une adresse e-mail familiale »; empty when that step
     *        does not apply or was settled
     */
    public function __construct(
        public readonly bool $passkey,
        public readonly bool $push,
        public readonly string $vapidPublicKey,
        public readonly ?string $calendarUrl,
        public readonly array $familyMembers,
    ) {
    }

    /**
     * Whether at least one line does not depend on the device. Without one,
     * the card ships hidden and the browser shows it only if one of its
     * device lines applies — so a phone that can do none of them never
     * flashes an empty card.
     */
    public function hasAccountSteps(): bool
    {
        return $this->calendarUrl !== null || $this->familyMembers !== [];
    }
}
