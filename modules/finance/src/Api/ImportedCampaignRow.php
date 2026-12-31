<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * One member's line of an imported campaign (issue #2273): what they were
 * asked, under the communication they were given. Never what they paid —
 * the bank movements say it.
 */
final class ImportedCampaignRow
{
    /**
     * @param string $communication as it was given to the family, in any
     *        spelling
     * @param int $categoryId an active category: where the payments are booked
     * @param string $reconcileFrom `Y-m-d`; no movement dated before it
     *        pays this line. The former site gave the same communication
     *        every year, so an older movement paid another campaign.
     * @param bool $waived closed by hand and unpaid on the former site: the
     *        receivable is raised, then abandoned
     * @param ?string $note the treasurers' own, never shown to the family
     * @param array<string, string> $mergeFields column name => value
     * @param ?int $sourceLine the line of the former site's file
     */
    public function __construct(
        public readonly int $memberId,
        public readonly int $amountCents,
        public readonly string $communication,
        public readonly int $categoryId,
        public readonly string $reconcileFrom,
        public readonly bool $waived,
        public readonly ?string $note,
        public readonly array $mergeFields,
        public readonly ?int $sourceLine,
        public readonly ?int $actorUserAccountId
    ) {
    }
}
