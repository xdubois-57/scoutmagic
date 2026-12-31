<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Modules\Finance\Api\CarryingMovement;
use Modules\Finance\Api\CommunicationStanding;
use Modules\Finance\Api\ImposedCommunication;
use PHPUnit\Framework\TestCase;

/** What the analysis of an imported campaign counts, and its writing attaches (issue #2273). */
final class CommunicationStandingTest extends TestCase
{
    public function testTheFirstDayOfTheCampaignPaysAndTheDayBeforeDoesNot(): void
    {
        $standing = new CommunicationStanding(new ImposedCommunication(
            ImposedCommunication::STATUS_FREE,
            '+++123/4567/89002+++',
            [
                $this->movement(1, '2026-08-31'),
                $this->movement(2, '2026-09-01 00:00:00'),
                $this->movement(3, '2026-10-02'),
                $this->movement(4, '2026-10-03', CarryingMovement::STATE_OTHER_ACCOUNT),
                $this->movement(5, '2026-08-30', CarryingMovement::STATE_DEBIT),
            ],
            false
        ));

        $this->assertSame([2, 3], $this->ids($standing->paying('2026-09-01')));
        $this->assertSame([1], $this->ids($standing->tooEarly('2026-09-01')));
        $this->assertTrue($standing->isValid());
        $this->assertFalse($standing->isTaken());
        $this->assertFalse($standing->isHistoryComplete());
    }

    public function testAnInvalidCommunicationAndATakenOneAreToldApart(): void
    {
        $invalid = new CommunicationStanding(new ImposedCommunication(ImposedCommunication::STATUS_INVALID));
        $taken = new CommunicationStanding(new ImposedCommunication(ImposedCommunication::STATUS_TAKEN));

        $this->assertFalse($invalid->isValid());
        $this->assertFalse($invalid->isTaken());
        $this->assertTrue($taken->isValid());
        $this->assertTrue($taken->isTaken());
        $this->assertTrue($taken->isHistoryComplete());
    }

    private function movement(
        int $id,
        string $date,
        string $state = CarryingMovement::STATE_ATTACHABLE
    ): CarryingMovement {
        return new CarryingMovement($id, $date, 4500, 'Unité', $state, 4500);
    }

    /**
     * @param list<CarryingMovement> $movements
     * @return list<int>
     */
    private function ids(array $movements): array
    {
        return array_map(static fn (CarryingMovement $m): int => $m->transactionId, $movements);
    }
}
