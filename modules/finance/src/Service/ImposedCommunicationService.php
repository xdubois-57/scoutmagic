<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Modules\Finance\Api\CarryingMovement;
use Modules\Finance\Api\ImposedCommunication;
use Modules\Finance\Api\ImposedCommunicationInterface;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;

/** {@see ImposedCommunicationInterface}. Reads only. */
final class ImposedCommunicationService implements ImposedCommunicationInterface
{
    public function __construct(
        private ExpectedReceivableRepository $receivables,
        private TransactionRepository $transactions,
        private AccountRepository $accounts,
        private ReceivableAllocationService $allocations
    ) {
    }

    public function check(string $typed, int $accountId): ImposedCommunication
    {
        if (!StructuredCommunicationService::isValid($typed)) {
            return new ImposedCommunication(ImposedCommunication::STATUS_INVALID);
        }

        $communication = StructuredCommunicationService::canonical($typed);
        if ($this->receivables->communicationExists($communication)) {
            return new ImposedCommunication(ImposedCommunication::STATUS_TAKEN, $communication);
        }

        // Asked before the movements: one indexed between the two reads is
        // then in the list, and never missing from one said to be complete.
        $complete = !$this->transactions->hasUnindexedCommunications();

        return new ImposedCommunication(
            ImposedCommunication::STATUS_FREE,
            $communication,
            array_map(
                fn (Transaction $movement): CarryingMovement => $this->describe($movement, $accountId),
                $this->transactions->findCarrying($communication)
            ),
            $complete
        );
    }

    private function describe(Transaction $movement, int $accountId): CarryingMovement
    {
        $available = $this->allocations->unallocatedCentsOf($movement);
        $state = match (true) {
            $movement->amount <= 0 => CarryingMovement::STATE_DEBIT,
            $movement->accountId !== $accountId => CarryingMovement::STATE_OTHER_ACCOUNT,
            $movement->notAReceivableAt !== null => CarryingMovement::STATE_NOT_A_PAYMENT,
            $available === 0 => CarryingMovement::STATE_FULLY_ALLOCATED,
            default => CarryingMovement::STATE_ATTACHABLE,
        };

        return new CarryingMovement(
            transactionId: $movement->id,
            date: $movement->transactionDate,
            amountCents: (int) round($movement->amount * 100),
            accountName: $this->accounts->findById($movement->accountId)->name ?? '',
            state: $state,
            availableCents: $state === CarryingMovement::STATE_ATTACHABLE ? $available : 0
        );
    }
}
