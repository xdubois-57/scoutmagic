<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

use Modules\Presences\Repository\FamilyNote;
use Modules\Presences\Value\PresenceStatus;

/**
 * The state an animé is counted in (#1713, D4): what the staff pointed
 * when they pointed anything; otherwise « Excusé » when the family
 * excused them; otherwise « Non renseigné ».
 *
 * The staff's pointing always wins and never erases the excuse: the sheet
 * still says the family had excused the child. One function, so the
 * sheet, its counters, the animé's page, the register and the export
 * cannot disagree about it.
 */
final class EffectivePresence
{
    public static function of(PresenceStatus $staffStatus, ?FamilyNote $note): PresenceStatus
    {
        if ($staffStatus !== PresenceStatus::UNSET) {
            return $staffStatus;
        }

        return $note !== null && $note->excused ? PresenceStatus::EXCUSED : PresenceStatus::UNSET;
    }

    /** Whether the family's excuse is what decides the state shown. */
    public static function isFamilyExcuse(PresenceStatus $staffStatus, ?FamilyNote $note): bool
    {
        return $staffStatus === PresenceStatus::UNSET && $note !== null && $note->excused;
    }
}
