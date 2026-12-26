<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/**
 * Changes the firewall's mode (#2108). Going Active starts everybody from the
 * first tier: outside Active nobody is ever shown the check page, so a source
 * climbs without having had a chance to pass it, and would be suspended for a
 * week the minute the mode changes.
 */
final class FirewallModeSwitch
{
    public function __construct(private FirewallSettings $settings, private FirewallSourceRepository $sources)
    {
    }

    public function to(FirewallMode $mode): void
    {
        $starts = $mode === FirewallMode::Active && $this->settings->mode() !== FirewallMode::Active;
        if ($starts) {
            $this->sources->forgetOffences();
        }
        $this->settings->setMode($mode);
        if ($starts) {
            // Again, for what a request still observing wrote in between.
            $this->sources->forgetOffences();
        }
    }
}
