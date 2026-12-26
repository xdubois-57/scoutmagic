<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/**
 * One row of `firewall_sources`: what the firewall knows of one source — an
 * IPv4 address or an IPv6 /64, held as a blind index only.
 */
final class FirewallSource
{
    public function __construct(
        public readonly string $sourceHash,
        public readonly int $score,
        public readonly int $notFoundCount,
        public readonly int $csrfCount,
        public readonly FirewallTier $tier,
        public readonly ?\DateTimeImmutable $tierUntil,
        public readonly int $offenceCount,
        public readonly ?\DateTimeImmutable $lastOffenceAt,
        public readonly ?FirewallRule $reason,
        public readonly ?string $reasonDetail,
        /** On the CrowdSec list when last looked up; null when it never was. */
        public readonly ?bool $isListed = null,
        /** The service asked, the score it gave — null when it gave none — and when. */
        public readonly ?string $reputationService = null,
        public readonly ?int $reputationScore = null,
        public readonly ?\DateTimeImmutable $reputationAt = null,
        /** Who confirmed the last offence, SecondOpinion::CROWDSEC or a service; null when nobody did. */
        public readonly ?string $confirmedBy = null
    ) {
    }

    /** The tier that holds NOW: one whose term has passed is over, purged or not. */
    public function activeTier(\DateTimeImmutable $now): FirewallTier
    {
        return $this->tierUntil !== null && $this->tierUntil > $now ? $this->tier : FirewallTier::None;
    }

    /** Offences that still count, FirewallTier::OFFENCE_MEMORY_DAYS after the last one. */
    public function offencesInMemory(\DateTimeImmutable $now): int
    {
        $horizon = $now->modify('-' . FirewallTier::OFFENCE_MEMORY_DAYS . ' days');

        return $this->lastOffenceAt !== null && $this->lastOffenceAt > $horizon ? $this->offenceCount : 0;
    }
}
