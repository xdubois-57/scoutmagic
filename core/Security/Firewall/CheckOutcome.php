<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

enum CheckOutcome
{
    case Passed;
    /** Refused without a consequence: the page is shown again with a new puzzle. */
    case TryAgain;
    case Failed;
}
