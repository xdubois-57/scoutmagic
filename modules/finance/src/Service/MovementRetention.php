<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

/**
 * How long movements are kept, read the same way by the monthly purge
 * (Task\PurgeOldMovementsHandler) and by the bank import, which refuses a
 * line the purge would delete (issue #2019).
 */
final class MovementRetention
{
    public const SETTING_KEY = 'finance_retention_years';
    public const DEFAULT_YEARS = 5;

    /**
     * With one year, the oldest year still kept is the one the age rule of a
     * receivable tolerates: a line of the previous scout year could settle a
     * new receivable and be purged right after (issue #2019).
     */
    public const MIN_YEARS = 2;

    /**
     * The configured retention in whole years, or null when the setting is
     * not a whole number of at least one year: `(int)` would read an empty
     * field, « 0 » or a word as 0 years, a cutoff of today. An absent
     * setting is the default, and a value below the minimum — saved before
     * there was one — reads as the minimum.
     */
    public static function configuredYears(mixed $configured): ?int
    {
        if ($configured === null) {
            return self::DEFAULT_YEARS;
        }

        $value = trim((string) $configured);

        return preg_match('/^\d+$/', $value) === 1 && (int) $value >= 1
            ? max(self::MIN_YEARS, (int) $value)
            : null;
    }

    /**
     * A scout year whose end date is before this one is out of retention.
     */
    public static function cutoffDate(int $years, \DateTimeImmutable $now): string
    {
        return $now->modify("-{$years} years")->format('Y-m-d');
    }
}
