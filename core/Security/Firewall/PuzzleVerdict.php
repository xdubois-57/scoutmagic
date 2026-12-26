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
    /** Genuine and solved, but issued to another source: a phone that changed network. */
    case Elsewhere;
    /** Forged, or not solved. */
    case Invalid;
    /** Solved, and spent before: a page reloaded, a button pressed twice. */
    case Reused;
}
