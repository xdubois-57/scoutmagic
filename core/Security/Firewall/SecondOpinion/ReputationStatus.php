<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

/** What the Pare-feu page shows of the reputation service. Never the key. */
final readonly class ReputationStatus
{
    /**
     * @param ReputationService|null $service the one chosen, with or without a key
     * @param ReputationProblem|null $problem why the service is left alone now
     */
    public function __construct(
        public ?ReputationService $service,
        public bool $hasKey,
        public int $lookupsToday,
        public int $threshold,
        public ?ReputationProblem $problem
    ) {
    }
}
