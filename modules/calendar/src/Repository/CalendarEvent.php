<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Repository;

use Core\Geo\GeoPoint;

class CalendarEvent
{
    public function __construct(
        public readonly int $id,
        public readonly int $calendarId,
        public readonly string $title,
        public readonly string $startDate,
        public readonly ?string $endDate,
        public readonly ?string $startTime,
        public readonly ?string $endTime,
        public readonly ?string $location,
        public readonly ?string $description,
        public readonly int $sequence,
        public readonly bool $autoCreateRetro,
        public readonly ?int $createdBy,
        public readonly string $updatedAt,
        /** The location's point (#1894), or null: the text alone then. */
        public readonly ?GeoPoint $point = null,
        /** A human placed it: the geocoding task never moves it. */
        public readonly bool $pointIsManual = false,
        /** The `geocoding_revision` the task read, handed back with its answer (#1911). */
        public readonly int $geocodingRevision = 0
    ) {
    }

    public function isAllDay(): bool
    {
        return $this->startTime === null;
    }

    public function isMultiDay(): bool
    {
        return $this->endDate !== null && $this->endDate !== $this->startDate;
    }
}
