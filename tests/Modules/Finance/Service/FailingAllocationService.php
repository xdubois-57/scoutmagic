<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Modules\Finance\Service\ReceivableAllocationService;

/**
 * @internal test double — the allocation pass after an import, failing the
 * way an unforeseen bug or an outage would (issue #1455).
 */
final class FailingAllocationService extends ReceivableAllocationService
{
    public function reconcileAccount(int $accountId): int
    {
        throw new \RuntimeException('reconcile pass broke on « Cotisation Dupont BE00000000000001 »');
    }
}
