<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

/** What the Pare-feu page shows of the CrowdSec list. */
final readonly class BlocklistStatus
{
    /**
     * @param \DateTimeImmutable|null $updatedAt when the list in place was downloaded, null when there is none
     * @param int $entries addresses and blocks received
     * @param DownloadOutcome|null $lastOutcome of the last attempt, which may be later than the list in place
     */
    public function __construct(
        public bool $isConfigured,
        public ?\DateTimeImmutable $updatedAt,
        public int $entries,
        public ?DownloadOutcome $lastOutcome,
        public ?\DateTimeImmutable $lastAttemptAt
    ) {
    }
}
