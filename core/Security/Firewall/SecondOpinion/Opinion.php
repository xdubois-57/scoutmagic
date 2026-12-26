<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Security\Firewall\FirewallTier;

/** What the second opinion says of a source: the tier it goes straight to, or None. */
final readonly class Opinion
{
    /** @param string|null $by who confirms it: SecondOpinion::CROWDSEC, or the id of a ReputationService */
    public function __construct(
        public FirewallTier $tier = FirewallTier::None,
        public ?string $by = null,
        public ?int $score = null
    ) {
    }

    public function confirms(): bool
    {
        return $this->tier !== FirewallTier::None;
    }
}
