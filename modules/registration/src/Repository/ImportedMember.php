<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Repository;

/**
 * One member as Desk names them on one scout year: what a request is
 * compared with on the staff side (issue #2029). Personal data in clear —
 * for the request's own admin pages, never for a public page or a journal.
 */
final class ImportedMember
{
    public function __construct(
        public readonly int $memberId,
        public readonly int $memberYearId,
        public readonly string $lastName,
        public readonly string $firstName,
        /** ISO "YYYY-MM-DD", null when Desk has none. */
        public readonly ?string $birthDate
    ) {
    }
}
