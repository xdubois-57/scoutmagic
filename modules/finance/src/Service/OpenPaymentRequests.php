<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Modules\Finance\Repository\ExpectedReceivable;
use Modules\Finance\Repository\ExpectedReceivableRepository;

/**
 * How many payment requests on an account still ask a family for money
 * (issue #1544): what a change of the account's IBAN would re-route,
 * since every QR code is drawn from the account as it is when displayed.
 *
 * The same notion of « still asking » as the public QR
 * (Controller\ReceivableQrController): not waived, not in a closed
 * campaign, and something left to pay. Read-only: settlementsFor(), never
 * refreshAndSettle(), because asking must not write.
 */
class OpenPaymentRequests
{
    public function __construct(
        private ExpectedReceivableRepository $receivables,
        private ReceivableAllocationService $allocations,
        private ReceivableCampaigns $campaigns
    ) {
    }

    public function countOnAccount(int $accountId): int
    {
        $asking = $this->campaigns->withoutClosedCampaigns(array_values(array_filter(
            $this->receivables->findByAccountId($accountId),
            static fn (ExpectedReceivable $receivable): bool => !$receivable->isWaived()
        )));

        $open = 0;
        foreach ($this->allocations->settlementsFor($asking) as $settlement) {
            if ($settlement->amountRemainingCents() > 0) {
                $open++;
            }
        }

        return $open;
    }
}
