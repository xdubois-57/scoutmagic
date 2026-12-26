<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

/** What CrowdSec answered, not in place yet. */
final readonly class DownloadedList
{
    /** @param list<string> $records of Blocklist::record(); none unless the outcome is Updated */
    public function __construct(public DownloadOutcome $outcome, public array $records = [])
    {
    }
}
