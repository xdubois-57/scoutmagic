<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

use Modules\Calendar\Api\SectionEvent;

/**
 * One meeting of one child, resolved for one account: the pair every
 * family-side read and write is about, and the only shape
 * FamilyAbsenceService hands out once it has checked the right to it.
 */
final class FamilyMeeting
{
    public function __construct(
        public readonly FamilyChild $child,
        public readonly SectionEvent $event,
        public readonly MeetingWindow $window
    ) {
    }
}
