<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/** A payment campaign a former site was still running (issue #2273). */
final class ImportedCampaign
{
    /**
     * @param string $label 150 characters at most
     * @param int $scoutYearId an existing `scout_years.id`
     * @param list<string> $mergeColumns the names of the other columns of
     *        the former site's file, offered to the reminder draft
     */
    public function __construct(
        public readonly string $label,
        public readonly int $scoutYearId,
        public readonly int $accountId,
        public readonly array $mergeColumns,
        public readonly ?int $actorUserAccountId
    ) {
    }
}
