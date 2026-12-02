<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Modules\Finance\Repository\ExpectedReceivable;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Service\OpenPaymentRequests;
use Modules\Finance\Service\ReceivableAllocationService;
use Modules\Finance\Service\ReceivableCampaigns;
use Modules\Finance\Service\ReceivableSettlement;
use PHPUnit\Framework\TestCase;

/**
 * What a change of an account's IBAN would re-route (issue #1544): the
 * payment requests that still ask for money — not waived, not in a closed
 * campaign, something left to pay. The same notion as the public QR code.
 */
final class OpenPaymentRequestsTest extends TestCase
{
    public function testOnlyTheRequestsStillAskingForMoneyAreCounted(): void
    {
        $unpaid = $this->receivable(1);
        $paid = $this->receivable(2);
        $waived = $this->receivable(3, waivedAt: '2026-10-01 10:00:00');
        $closed = $this->receivable(4);
        $partial = $this->receivable(5);

        $repository = $this->createStub(ExpectedReceivableRepository::class);
        $repository->method('findByAccountId')->willReturn([$unpaid, $paid, $waived, $closed, $partial]);

        $campaigns = $this->createMock(ReceivableCampaigns::class);
        $campaigns->expects($this->once())->method('withoutClosedCampaigns')
            ->with([$unpaid, $paid, $closed, $partial])
            ->willReturn([$unpaid, $paid, $partial]);

        $allocations = $this->createMock(ReceivableAllocationService::class);
        $allocations->expects($this->never())->method('refreshAndSettle');
        $allocations->method('settlementsFor')->willReturn([
            1 => $this->settlement(1, 0),
            2 => $this->settlement(2, 4000),
            5 => $this->settlement(5, 1500),
        ]);

        $this->assertSame(2, (new OpenPaymentRequests($repository, $allocations, $campaigns))->countOnAccount(9));
    }

    private function receivable(int $id, ?string $waivedAt = null): ExpectedReceivable
    {
        return new ExpectedReceivable(
            $id,
            'fees',
            $id,
            9,
            4000,
            '+++000/0000/0' . str_pad((string) $id, 4, '0', STR_PAD_LEFT) . '+++',
            null,
            '2026-09-01 10:00:00',
            waivedAt: $waivedAt
        );
    }

    private function settlement(int $id, int $allocatedCents): ReceivableSettlement
    {
        return new ReceivableSettlement(
            $id,
            4000,
            $allocatedCents,
            $allocatedCents,
            0,
            0,
            $allocatedCents >= 4000 ? ReceivableSettlement::STATUS_PAID : ReceivableSettlement::STATUS_UNPAID,
            ReceivableSettlement::REFUND_NONE
        );
    }
}
