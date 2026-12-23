<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

/**
 * How a field of the booking stands, as the model is told it (#2002) — a
 * state, never the value: « renseigné » says the site knows the renter's
 * phone number without saying it.
 *
 * **Unknown is not absent.** A fact the site could not read (a module that
 * is off, a source it was not given) is said to be unknown, and nothing is
 * ever asked about it: concluding that something is missing because nobody
 * looked is the bug this ticket fixes.
 */
enum FactState: string
{
    case PRESENT = 'present';
    case ABSENT = 'absent';
    case NOT_APPLICABLE = 'not_applicable';
    case UNKNOWN = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::PRESENT => 'renseigné',
            self::ABSENT => 'non renseigné',
            self::NOT_APPLICABLE => 'sans objet',
            self::UNKNOWN => 'inconnu',
        };
    }
}
