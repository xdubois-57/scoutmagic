<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

/** How a download of the CrowdSec list went. Only Updated replaces the list in place. */
enum DownloadOutcome: string
{
    case Updated = 'updated';
    /** 429: the day's download is spent. The free account has one every 24 hours. */
    case AlreadyToday = 'already_today';
    case Refused = 'refused';
    /** Answered with no address: the integration follows no list. */
    case EmptyList = 'empty';
    case Unavailable = 'unavailable';
}
