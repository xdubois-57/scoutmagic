<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/** The figures of « Les 7 derniers jours » (#2108). */
final class FirewallWeek
{
    /**
     * @param int $signedInSources how many of the sources also signed in to
     *   the site: people, most likely
     * @param int $foreign suspicious requests set aside, said to come from
     *   another site: in none of the other figures
     * @param array<string, int> $honeypotsConfirmed who confirmed them, as the
     *   page names it => how many; nobody with none
     */
    public function __construct(
        public readonly int $probes,
        public readonly int $parameters,
        public readonly int $bursts,
        public readonly int $sources,
        public readonly int $signedInSources,
        public readonly int $checksPassed,
        public readonly int $lifted,
        public readonly int $foreign,
        public readonly int $honeypots,
        public readonly array $honeypotsConfirmed
    ) {
    }
}
