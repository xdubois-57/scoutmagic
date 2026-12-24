<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

use Core\Config\ScoutYearService;
use Core\Service\DateInput;

final class ExpectedReceivable
{
    public function __construct(
        public readonly int $id,
        public readonly string $sourceModule,
        public readonly int $sourceReferenceId,
        public readonly int $accountId,
        public readonly int $amountDueCents,
        public readonly string $communication,
        public readonly ?string $label,
        public readonly string $createdAt,
        /**
         * Who owes this, when the debtor is a member of the unit — always
         * set by a payment campaign, never by `rental`, which invoices
         * outside renters. `members.id`, the persistent identity: a
         * receivable outlives the scout year that saw it born.
         */
        public readonly ?int $memberId = null,
        public readonly ?string $waivedAt = null,
        public readonly ?int $waivedBy = null,
        public readonly ?string $refundRequestedAt = null,
        public readonly ?int $refundRequestedBy = null,
        /**
         * Where its payments are booked (issue #838) — null only on a
         * receivable raised before categories were mandatory.
         */
        public readonly ?int $categoryId = null,
        /**
         * What movements since purged contributed (issue #1442), frozen by
         * Task\PurgeOldMovementsHandler before deleting them: the share
         * their allocations settled, what arrived on them naming this
         * receivable that it did not absorb, and what they refunded.
         * Every settlement counts them with what is still on file.
         */
        public readonly int $purgedAllocatedCents = 0,
        public readonly int $purgedRefundedCents = 0,
        public readonly int $purgedSurplusCents = 0,
        /**
         * The part of the frozen surplus that lay on credits a person had
         * attached to this receivable by hand — never absorbed by the
         * automatic pass, so never absorbed after the purge either.
         */
        public readonly int $purgedHeldSurplusCents = 0,
        public readonly int $purgedUnvouchedCents = 0
    ) {
    }

    /**
     * Whether a movement of that date is too old to designate this
     * receivable on its own (issue #2019): dated before the scout year
     * preceding the one that saw the receivable born. A payment made some
     * weeks or months early stays well inside; a statement line dated years
     * back settles nothing until a treasurer attaches it by hand.
     */
    public function isTooRecentFor(string $movementDate): bool
    {
        return $movementDate < ScoutYearService::previousYearStart(
            DateInput::requireFromStorage($this->createdAt, 'receivable creation date')
        );
    }

    /**
     * A dispense, a goodwill gesture, an invoicing mistake: the
     * receivable is settled and nothing entered the account. Kept
     * strictly apart from being paid — confounding the two would inflate
     * every incoming total a treasurer reads.
     */
    public function isWaived(): bool
    {
        return $this->waivedAt !== null;
    }

    /** Somebody has decided the surplus on this receivable is owed back. */
    public function isRefundRequested(): bool
    {
        return $this->refundRequestedAt !== null;
    }
}
