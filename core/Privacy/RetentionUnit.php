<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * The unit a retention duration is counted in, and how it is written.
 */
enum RetentionUnit: string
{
    case Minutes = 'minutes';
    case Hours = 'hours';
    case Days = 'days';
    case Months = 'months';
    case Years = 'years';

    /** Scout years, the unit the import and campaign purges count in. */
    case ScoutYears = 'scout_years';

    /** « 5 ans », « 1 an », « 18 mois », « 2 années scoutes ». */
    public function format(int $amount): string
    {
        $plural = $amount > 1;

        return $amount . ' ' . match ($this) {
            self::Minutes => $plural ? 'minutes' : 'minute',
            self::Hours => $plural ? 'heures' : 'heure',
            self::Days => $plural ? 'jours' : 'jour',
            self::Months => 'mois',
            self::Years => $plural ? 'ans' : 'an',
            self::ScoutYears => $plural ? 'années scoutes' : 'année scoute',
        };
    }
}
