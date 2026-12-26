<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Security\RateLimitAddress;

/** One line of « Sources freinées en ce moment », worded (#2108). */
final class HeldBackSource
{
    /**
     * @param ?string $address as RateLimitAddress::key() writes it, null once
     *   the journal line that held it is gone
     * @param int $series the number of the series of probes, 0 when it says nothing
     * @param bool $isDetailPath whether the detail is an address, shown as code
     * @param bool $hasSignedIn whether somebody signed in from it this week:
     *   a person, most likely
     */
    private function __construct(
        public readonly string $sourceHash,
        public readonly ?string $address,
        public readonly string $reason,
        public readonly int $series,
        public readonly ?string $detail,
        public readonly bool $isDetailPath,
        public readonly string $tierLabel,
        public readonly \DateTimeImmutable $until,
        public readonly bool $hasSignedIn
    ) {
    }

    /** @param ?string $address the address the journal holds for this source */
    public static function from(
        FirewallSource $source,
        \DateTimeImmutable $until,
        ?string $address,
        bool $hasSignedIn
    ): self {
        $rule = $source->reason;
        $isProbe = $rule === FirewallRule::ProbePath;
        [$reason, $detail] = match (true) {
            // A rule an earlier version knew and this one does not.
            $rule === null => ['Raison inconnue', null],
            $isProbe => ['Sondes', $source->reasonDetail],
            $rule->counter() === FirewallCounterRepository::PARAMETERS => ["Paramètre d'attaque", $rule->label()],
            default => [ucfirst($rule->label()), null],
        };

        return new self(
            $source->sourceHash,
            $address === null ? null : RateLimitAddress::key($address),
            $reason,
            $isProbe && $source->offenceCount > 1 ? $source->offenceCount : 0,
            $detail,
            $isProbe,
            $source->tier->label(),
            $until,
            $hasSignedIn
        );
    }
}
