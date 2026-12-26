<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/**
 * What the application firewall does with a source it has spotted (#2108, D2).
 *
 * Observation is the default everywhere, an existing installation that
 * receives the update included: a firewall that starts blocking on its own
 * is one nobody has looked at yet.
 */
enum FirewallMode: string
{
    case Off = 'off';
    case Observe = 'observe';
    case Active = 'active';

    /** Anything unknown reads as Observation: it neither blocks nor stops counting. */
    public static function fromSetting(mixed $value): self
    {
        return self::tryFrom(is_string($value) ? $value : '') ?? self::Observe;
    }
}
