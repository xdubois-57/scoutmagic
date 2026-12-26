<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/** What became of a proof of work handed back. */
enum PuzzleVerdict
{
    case Valid;
    /** Genuine and solved, but too late: a tab left open, not a robot. */
    case Expired;
    /** Forged, issued to another source, or not solved. */
    case Invalid;
    /** Solved, and spent before. */
    case Reused;
}
