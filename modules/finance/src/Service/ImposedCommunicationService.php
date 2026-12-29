<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Security\Role;
use Modules\Finance\Api\CarryingMovement;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Api\ImposedCommunication;
use Modules\Finance\Api\ImposedCommunicationInterface;
use Modules\Finance\Api\ImposedCommunicationRefused;
use Modules\Finance\Api\ImposedReceivable;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;

/**
 * {@see ImposedCommunicationInterface}. The attachments go through
 * ReceivableAllocationService::allocate(), the treasurers' own gesture: its
 * locks and refusals apply, and the limit of issue #2019 on what the
 * automatic pass attaches does not move.
 */
final class ImposedCommunicationService implements ImposedCommunicationInterface
{
    public function __construct(
        private ExpectedReceivableRepository $receivables,
        private TransactionRepository $transactions,
        private AccountRepository $accounts,
        private ReceivableAllocationService $allocations,
        private ExpectedReceivableService $creation,
        private FinanceJournal $journal = new FinanceJournal()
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

    public function raise(ImposedReceivable $receivable): array
    {
        return $this->receivables->withReceivablesLocked([], fn (): array => $this->raiseUnderTransaction($receivable));
    }

    /** @return array{0: string, 1: int} */
    private function raiseUnderTransaction(ImposedReceivable $wanted): array
    {
        $found = $this->check($wanted->communication, $wanted->accountId);
        if ($found->communication === null) {
            throw new ImposedCommunicationRefused('Cette communication structurée n\'est pas valide.');
        }
        $attachable = array_filter($found->movements, static fn (CarryingMovement $m): bool => $m->isAttachable());
        $offered = array_map(static fn (CarryingMovement $m): int => $m->transactionId, $attachable);
        // A communication taken meanwhile has no movement either: said as
        // such by the creation below, not as a list that changed.
        if ($found->isFree() && (
            !hash_equals($found->fingerprint(), $wanted->fingerprint)
            || array_diff($wanted->attach, $offered) !== []
        )) {
            throw self::changed();
        }

        // Without the automatic pass, which would attach a recent movement
        // that was not ticked: the choices are written first.
        $id = $this->creation->createUnreconciled(
            $wanted->sourceModule,
            $wanted->sourceReferenceId,
            $wanted->accountId,
            $wanted->amountCents,
            $found->communication,
            $wanted->label,
            $wanted->categoryId
        );

        $due = $wanted->amountCents;
        $left = count(array_intersect($offered, $wanted->attach));
        foreach ($attachable as $movement) {
            $ticked = in_array($movement->transactionId, $wanted->attach, true);
            $left -= $ticked ? 1 : 0;
            // One cent is kept for each ticked movement still to come: too
            // old to name the receivable by itself (issue #2019), a second
            // payment with no share at all would be in nobody's trop-perçu.
            $cents = $ticked ? min(max($due - $left, 0), $movement->availableCents) : 0;
            if ($ticked && $cents === 0) {
                // Nothing left to pay: a 0 would say that it pays nothing here.
                continue;
            }
            $this->attach($movement->transactionId, $id, $cents, $wanted->actorUserAccountId);
            $due -= $cents;
        }
        $this->creation->reconcile($id);

        return [$found->communication, $id];
    }

    private function attach(int $transactionId, int $receivableId, int $cents, ?int $actor): void
    {
        try {
            $this->allocations->allocate($transactionId, $receivableId, $cents, Role::SUPERADMIN, $actor);
        } catch (FinanceException $e) {
            // Moved between the check above and the movement's lock.
            throw self::changed($e);
        }
        $this->journal->allocationChanged(
            FinanceJournal::ACTION_ALLOCATE,
            $transactionId,
            $receivableId,
            $cents,
            $actor
        );
    }

    private static function changed(?\Throwable $previous = null): ImposedCommunicationRefused
    {
        return new ImposedCommunicationRefused(
            'Les mouvements bancaires qui portent cette communication ont changé depuis la vérification. '
            . 'Vérifiez la liste, puis enregistrez à nouveau.',
            0,
            $previous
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
