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

    /**
     * The mode, what the change forgets and what $alongside writes — the
     * journal line — are one transaction: all of it stays, or none.
     *
     * @param ?\Closure(): void $alongside
     */
    public function to(FirewallMode $mode, ?\Closure $alongside = null): void
    {
        $starts = $mode === FirewallMode::Active && $this->settings->mode() !== FirewallMode::Active;
        $this->settings->transactionally(function () use ($mode, $starts, $alongside): void {
            $this->settings->setMode($mode);
            if ($starts) {
                $this->sources->forgetOffences();
            }
            if ($alongside !== null) {
                $alongside();
            }
        });
        if ($starts) {
            // Again, and only once committed: until then other requests still
            // observe, and one that waited for the rows above writes after us.
            $this->sources->forgetOffences();
        }
    }
}
