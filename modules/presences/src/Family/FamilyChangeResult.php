<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

use Modules\Presences\Repository\FamilyNote;

/**
 * The outcome of one family write: accepted (and whether it changed
 * anything), refused by a rule of D5, or not found — the last covering
 * every reason the account may not touch that child or that meeting,
 * deliberately not told apart (a caller able to tell them apart could map
 * out which ids exist).
 *
 * $note is the state as stored AFTER the attempt, refused or not, so the
 * page can always put itself back in line with the server (D11).
 */
final class FamilyChangeResult
{
    public const ACCEPTED = 'accepted';
    public const TOO_LATE_TO_EXCUSE = 'too_late_to_excuse';
    public const STARTED = 'started';
    public const OVER = 'over';
    public const NOT_FOUND = 'not_found';
    public const TOO_MANY_CHANGES = 'too_many_changes';

    public function __construct(
        public readonly string $outcome,
        public readonly ?FamilyMeeting $meeting = null,
        public readonly ?FamilyNote $note = null,
        public readonly bool $changed = false,
        /**
         * The change was late (D14) and the section's staff was told — the
         * page says so (« Changement tardif : … »), so the family knows the
         * staff will see it before the meeting rather than on the sheet.
         */
        public readonly bool $staffNotified = false
    ) {
    }

    public function accepted(): bool
    {
        return $this->outcome === self::ACCEPTED;
    }
}
