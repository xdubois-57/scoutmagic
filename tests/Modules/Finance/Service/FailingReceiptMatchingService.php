<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Modules\Finance\Service\ReceiptMatchingService;

/**
 * @internal test double — receipt matching after an import, failing.
 */
final class FailingReceiptMatchingService extends ReceiptMatchingService
{
    public function matchPendingReceiptsForAccount(int $accountId): int
    {
        throw new \LogicException('receipt matching broke');
    }
}
