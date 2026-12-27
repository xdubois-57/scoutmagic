<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

/** Why a service gave no answer. None of these ever holds anybody back. */
enum ReputationProblem: string
{
    case KeyRefused = 'key_refused';
    case RateLimited = 'rate_limited';
    case Unavailable = 'unavailable';

    /** How long the service is left alone when it does not say so itself. */
    public function pauseSeconds(): int
    {
        return match ($this) {
            self::KeyRefused, self::RateLimited => 3600,
            // Two seconds lost per suspicious request is what an outage costs otherwise.
            self::Unavailable => 300,
        };
    }
}
