<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Security\Role;
use Core\Service\TextNormalizerService;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Api\ReceivableMovement;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivable;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\ReceivableAllocation;
use Modules\Finance\Repository\ReceivableAllocationRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;

/**
 * Who paid what, written down.
 *
 * Before this service a receivable's status was refabricated on every
 * display — the whole amount of every credit whose text carried its
 * communication, summed. Nothing was recorded, so nothing could be
 * corrected: a single transfer covering three siblings could not be
 * split, a credit no communication matched could not be attached, and a
 * treasurer who knew better than the machine had no way to say so.
 *
 * Three rules make the result trustworthy, and each one exists because
 * its absence produces a specific, quiet lie:
 *
 * 1. **Never allocate beyond what is still due.** A receivable already
 *    covered absorbs nothing more; one half paid absorbs exactly the
 *    balance. That single rule handles paying too much, paying in
 *    instalments that overshoot, and paying twice a month apart — not
 *    three cases, one. The surplus stays unallocated rather than being
 *    hidden inside a receivable that reads "paid" for more than it was
 *    ever worth. **One written exception**: a credit a person attaches
 *    from the module that raised the receivable (paymentFromCandidate())
 *    counts in full, even beyond what is due — the insurer paying a
 *    damage before the settlement that charges it. The automatic pass
 *    keeps the rule, and counts that row as already absorbed.
 * 2. **Re-importing a statement doubles nothing.** finance_transactions
 *    already refuses a line it has seen (its unique account +
 *    bank_reference index), so the second import inserts no movement to
 *    allocate; and the unique (transaction, receivable) pair makes this
 *    pass idempotent even when it runs twice over the same movements.
 * 3. **The automatic pass never touches a human's row.** Provenance is
 *    what guarantees it — the same mechanism, for the same reason, as
 *    finance_transactions.category_source. Removing an automatic
 *    allocation therefore writes a zero-amount MANUAL row rather than
 *    deleting: a deletion leaves no trace, and the next import would put
 *    the allocation straight back.
 *
 * An allocation never joins two accounts. Money paid onto the wrong
 * account is reported on both sides and transferred for real; imputing it
 * at a distance would mark a receivable settled while the account
 * concerned received nothing, and that section's books would say
 * something untrue.
 */
class ReceivableAllocationService
{
    /**
     * A gesture whose movement disappeared while it waited on its lock —
     * the monthly purge of a fiscal year out of retention (issue #1442).
     */
    /**
     * What a transfer may exceed what a receivable still expects by, for
     * someone who is not a treasurer: a few cents of rounding, a euro at
     * most (issue #1930); only the expected part is attached. Anything more
     * is a treasurer's or an administrator's decision (mayExceedWhatIsDue()).
     */
    public const MANUAL_PAYMENT_TOLERANCE_CENTS = 100;

    /** The shortest word of a typed name that counts towards a match: a letter or two names everybody. */
    public const NAME_MATCH_MIN_LENGTH = 3;

    private const MOVEMENT_GONE = "Ce mouvement n'existe plus : il a été supprimé entre-temps, par exemple par la "
        . 'purge automatique des mouvements anciens. Rien n\'a été imputé.';

    public function __construct(
        private ExpectedReceivableRepository $receivableRepository,
        private ReceivableAllocationRepository $allocationRepository,
        private TransactionRepository $transactionRepository,
        private AccountRepository $accountRepository,
        private AccountVisibility $accountVisibility
    ) {
    }

    // ── the automatic pass ──────────────────────────────────────────────

    /**
     * Matches every credit on an account against every receivable booked
     * against it, and writes what it finds.
     *
     * Called after a bank import, when a receivable is created (its
     * payment may have arrived before it did — a rental deposit routinely
     * does), when a receivable's amount changes, and nightly by
     * Task\ReconcileReceivablesHandler for anything the other three
     * missed.
     *
     * @return int allocations created or revised — 0 means "nothing had
     *             changed", which is the normal answer on a re-run
     */
    public function reconcileAccount(int $accountId): int
    {
        $receivables = $this->receivableRepository->findByAccountId($accountId);
        if ($receivables === []) {
            return 0;
        }

        return $this->reconcile($receivables, $this->transactionRepository->findByAccountId($accountId));
    }

    /**
     * The same pass narrowed to one receivable — what createReceivable()
     * calls, so a status is right the instant it is asked for rather than
     * at the next import.
     */
    public function reconcileReceivable(ExpectedReceivable $receivable): int
    {
        return $this->reconcile([$receivable], $this->transactionRepository->findByAccountId($receivable->accountId));
    }

    /**
     * The pass narrowed to a set of receivables, grouped by account so
     * each account's movements are read once.
     *
     * @param ExpectedReceivable[] $receivables
     */
    public function reconcileReceivables(array $receivables): int
    {
        $byAccount = [];
        foreach ($receivables as $receivable) {
            $byAccount[$receivable->accountId][] = $receivable;
        }

        $changed = 0;
        foreach ($byAccount as $accountId => $group) {
            $changed += $this->reconcile($group, $this->transactionRepository->findByAccountId($accountId));
        }

        return $changed;
    }

    /**
     * Bring the allocations up to date, then report where the receivables
     * stand — the shape every status read in the application goes through.
     *
     * Reconciling on a read looks like a write where none was asked for,
     * and it is deliberate. Before allocations existed, a status was
     * recomputed from scratch on *every* read: this pass costs the same
     * scan and, unlike that one, leaves something behind that a treasurer
     * can then correct. It writes only what changed, so the second read
     * writes nothing. Without it a status would be stale exactly when it
     * matters most — a receivable created after its payment arrived, an
     * import that failed halfway, an installation whose whole history
     * predates the allocation model.
     *
     * @param ExpectedReceivable[] $receivables
     * @return array<int, ReceivableSettlement>
     */
    public function refreshAndSettle(array $receivables): array
    {
        $receivables = $this->absorbFrozenSurplus($receivables);
        $this->reconcileReceivables($receivables);

        return $this->settlementsFor($receivables);
    }

    /**
     * @param ExpectedReceivable[] $receivables all on the same account
     * @param Transaction[] $transactions every movement on that account
     */
    private function reconcile(array $receivables, array $transactions): int
    {
        if ($receivables === []) {
            return 0;
        }
        $receivables = $this->absorbFrozenSurplus($receivables);

        /** @var array<string, ExpectedReceivable[]> $byCommunication */
        $byCommunication = [];
        foreach ($receivables as $receivable) {
            $digits = self::digitsOnly($receivable->communication);
            if (strlen($digits) !== 12) {
                // Nothing extract() can produce equals it, so it could
                // never be matched — see ExpectedReceivableService.
                continue;
            }
            $byCommunication[$digits][] = $receivable;
        }

        if ($byCommunication === []) {
            return 0;
        }

        // The running state the whole pass reads and writes: what each
        // receivable has already absorbed, and what each movement has
        // already given away. Seeded from the database, then kept up to
        // date in memory so two movements matching the same receivable
        // in one pass cannot both fill it.
        $allocatedByReceivable = [];
        $existingByPair = [];
        // One query for the whole set, not one per receivable: this pass
        // runs on every status read (refreshAndSettle), so an account
        // with 200 receivables was issuing 200 queries to build a map
        // that findByReceivableIds() already returns in one — the same
        // batched call settlementsFor() below has always used.
        $allocationsByReceivable = $this->allocationRepository->findByReceivableIds(
            array_map(static fn(ExpectedReceivable $receivable): int => $receivable->id, $receivables)
        );
        foreach ($receivables as $receivable) {
            // What purged movements settled counts as absorbed (issue
            // #1442): a receivable paid in full years ago must not take a
            // new credit carrying its communication as a second payment.
            $allocatedByReceivable[$receivable->id] = $receivable->purgedAllocatedCents;
            foreach ($allocationsByReceivable[$receivable->id] ?? [] as $allocation) {
                $existingByPair[$allocation->transactionId][$allocation->receivableId] = $allocation;
                if ($allocation->amountCents > 0) {
                    $allocatedByReceivable[$receivable->id] += $allocation->amountCents;
                }
            }
        }

        $transactionIds = array_map(static fn(Transaction $transaction): int => $transaction->id, $transactions);
        $usedByTransaction = array_fill_keys($transactionIds, 0);
        // What each debit already gives back, to any receivable — so a
        // refund never hands out more than the debit carries.
        $refundedByTransaction = array_fill_keys($transactionIds, 0);
        foreach ($this->allocationRepository->findByTransactionIds($transactionIds) as $transactionId => $allocations) {
            foreach ($allocations as $allocation) {
                if ($allocation->amountCents > 0) {
                    $usedByTransaction[$transactionId] += $allocation->amountCents;
                } elseif ($allocation->amountCents < 0) {
                    $refundedByTransaction[$transactionId] -= $allocation->amountCents;
                }
            }
        }

        $changed = 0;
        $touched = [];

        foreach ($transactions as $transaction) {
            if ($transaction->amount <= 0) {
                continue; // only money coming in can settle a receivable
            }

            foreach ($this->communicationsOf($transaction) as $communication) {
                foreach ($byCommunication[$communication] ?? [] as $receivable) {
                    $existing = $existingByPair[$transaction->id][$receivable->id] ?? null;

                    // A human has spoken about this exact pair — including
                    // by removing the allocation, which is why removal
                    // writes a zero-amount row instead of deleting.
                    if ($existing !== null && $existing->isManual()) {
                        continue;
                    }
                    // Nor does a movement dated long before the receivable
                    // settle it on its own (issue #2019): a treasurer may.
                    if ($existing === null && $receivable->findsTooOld($transaction->transactionDate)) {
                        continue;
                    }

                    $ownShare = $existing !== null ? max(0, $existing->amountCents) : 0;
                    $remainingDue = $receivable->amountDueCents - ($allocatedByReceivable[$receivable->id] - $ownShare);
                    $remainingOnTransaction = self::toCents(
                        $transaction->amount
                    ) - ($usedByTransaction[$transaction->id] - $ownShare);

                    $amount = max(0, min($remainingDue, $remainingOnTransaction));

                    // Nothing to write even on the snapshot: no lock taken,
                    // which is what keeps this pass cheap on a page read.
                    if (($existing === null && $amount === 0) || $existing?->amountCents === $amount) {
                        continue;
                    }

                    // The snapshot above was read without a lock; the
                    // write is decided again under the receivable's lock,
                    // then the movement's (issue #1118), so a person's
                    // allocation committed in between is counted and the
                    // two never give away more than the movement carries.
                    $written = $this->receivableRepository->withReceivableLocked(
                        $receivable->id,
                        fn (): ?array => $this->writeAutomaticPayment($receivable->id, $transaction)
                    );
                    if ($written === null) {
                        // A person may have spoken about the pair since the
                        // snapshot — a « pays nothing here » among others —
                        // and the refunds below must see it.
                        $pair = $this->allocationRepository->findPair(
                            $transaction->id,
                            $receivable->id,
                            $this->currentReads()
                        );
                        if ($pair === null) {
                            unset($existingByPair[$transaction->id][$receivable->id]);
                        } else {
                            $existingByPair[$transaction->id][$receivable->id] = $pair;
                        }
                        continue;
                    }

                    $changed++;
                    $touched[$transaction->id] = true;
                    $allocatedByReceivable[$receivable->id] = $written['allocatedOnReceivable'];
                    $usedByTransaction[$transaction->id] = $written['usedOnTransaction'];
                    $existingByPair[$transaction->id][$receivable->id] = $written['allocation'];
                }
            }
        }

        $refunds = $this->reconcileRefunds(
            $byCommunication,
            $this->receivableRepository->findCommunicationDigitsByAccountId($receivables[0]->accountId),
            $transactions,
            $existingByPair,
            $allocatedByReceivable,
            $usedByTransaction,
            $refundedByTransaction
        );
        foreach ($refunds as $transactionId => $count) {
            $changed += $count;
            $touched[$transactionId] = true;
        }

        $this->recategorize(array_keys($touched));

        return $changed;
    }

    /**
     * The second half of the automatic pass: a DEBIT whose text carries a
     * receivable's communication is the refund of that receivable's
     * surplus (chantier #927, §2.6) — the transfer a manager makes from
     * the bank, with the communication the payer used, to give back a
     * security deposit or an overpayment.
     *
     * **Never beyond the surplus.** What a debit gives back is capped at
     * what the receivable still owes back at that point — the money that
     * arrived designating it, less what it was worth, less what earlier
     * refunds already returned. The rest of the debit stays unreconciled:
     * a refund of 200 € against a surplus of 196 € is 196 € of refund and
     * 4 € of something a treasurer has to look at, never a receivable
     * reading "refunded" for more than it was owed. A debit that names a
     * receivable carrying no surplus at all writes nothing — that is
     * also why a debit never settles anything (rule 1 of this class).
     *
     * Runs after the credits so the surplus it reads is the one this very
     * pass just left. The unique pair makes a re-run (and a re-import)
     * write nothing, and a human's row on the pair is never touched, as
     * for the credits. One difference, deliberate: **an automatic refund
     * only ever grows** (a surplus that grows later, up to what the debit
     * carries), it is never reduced. A credit's allocation says how much
     * of it a receivable absorbs, which moves with the amount due; a
     * refund says the money went back to the payer, which a price
     * changing afterwards does not undo.
     *
     * **Each write is re-validated under the receivable's lock**
     * (ExpectedReceivableRepository::withReceivableLocked(), then the
     * debit's row, the same order as refundFromCandidate()). The figures
     * above come from a snapshot read without any lock — this pass runs
     * after an import and on ordinary page reads — so a refund a person
     * committed in between would otherwise go uncounted, and the two
     * together would give back more than the surplus. Under the lock, the
     * refunds already on the receivable and on the debit, and the amount
     * due, are read again from the database, and only what still fits is
     * written.
     *
     * @param array<string, ExpectedReceivable[]> $byCommunication
     * @param array<string, true> $accountCommunications the communications (digits) of the account's receivables
     * @param Transaction[] $transactions
     * @param array<int, array<int, ReceivableAllocation>> $existingByPair
     * @param array<int, int> $allocatedByReceivable
     * @param array<int, int> $usedByTransaction positive allocations per movement
     * @param array<int, int> $refundedByDebit what each debit already gives back, as a positive number
     * @return array<int, int> rows changed, per debit
     */
    private function reconcileRefunds(
        array $byCommunication,
        array $accountCommunications,
        array $transactions,
        array $existingByPair,
        array $allocatedByReceivable,
        array $usedByTransaction,
        array $refundedByDebit
    ): array {
        $debits = [];
        foreach ($transactions as $transaction) {
            if ($transaction->amount >= 0) {
                continue;
            }
            foreach ($this->communicationsOf($transaction) as $communication) {
                if (isset($byCommunication[$communication])) {
                    $debits[] = $transaction;
                    break;
                }
            }
        }
        if ($debits === []) {
            return [];
        }

        // What each receivable has received designating it — absorbed or
        // not — computed the way settlementsFor() computes it, from the
        // state this pass has just left in memory, and what was already
        // refunded on it, per debit, so a refund can be revised without
        // counting itself.
        $receivablesById = [];
        foreach ($byCommunication as $receivables) {
            foreach ($receivables as $receivable) {
                $receivablesById[$receivable->id] = $receivable;
            }
        }
        $designated = [];
        foreach ($receivablesById as $receivableId => $receivable) {
            $designated[$receivableId] = ($allocatedByReceivable[$receivableId] ?? 0)
                + $receivable->purgedSurplusCents;
        }
        $refunded = array_map(
            static fn(ExpectedReceivable $receivable): int => $receivable->purgedRefundedCents,
            $receivablesById
        );
        foreach ($transactions as $transaction) {
            foreach ($existingByPair[$transaction->id] ?? [] as $receivableId => $allocation) {
                if ($allocation->amountCents < 0 && isset($refunded[$receivableId])) {
                    $refunded[$receivableId] -= $allocation->amountCents;
                }
            }
            if ($transaction->amount <= 0) {
                continue;
            }
            // The rest of a credit naming SEVERAL receivables of the account
            // is nobody's surplus in particular, so it is nobody's: counting
            // it for each would let two refunds hand the same money back
            // twice. A treasurer decides whose it is. Only communications
            // that name a receivable count — any other digit run the bank
            // text carries is not a second claimant.
            $communications = $this->communicationsOf($transaction);
            $left = self::countNamed($communications, $accountCommunications) > 1
                ? 0
                : self::toCents($transaction->amount) - ($usedByTransaction[$transaction->id] ?? 0);
            foreach ($communications as $communication) {
                foreach ($byCommunication[$communication] ?? [] as $receivable) {
                    $pair = $existingByPair[$transaction->id][$receivable->id] ?? null;
                    // A person's « pays nothing here » rules the movement out;
                    // the pass's own share brought to 0 (a receivable lowered
                    // to 0) does not — what arrived is still the surplus.
                    if ($pair !== null && $pair->isManual() && $pair->amountCents <= 0) {
                        continue;
                    }
                    // Too old to name it (issue #2019): no surplus of its own.
                    if ($pair === null && $receivable->findsTooOld($transaction->transactionDate)) {
                        continue;
                    }
                    $designated[$receivable->id] += $left;
                }
            }
        }

        $changed = [];
        foreach ($debits as $debit) {
            foreach ($this->communicationsOf($debit) as $communication) {
                foreach ($byCommunication[$communication] ?? [] as $receivable) {
                    $existing = $existingByPair[$debit->id][$receivable->id] ?? null;
                    if ($existing !== null && $existing->isManual()) {
                        continue;
                    }
                    if ($existing === null && $receivable->findsTooOld($debit->transactionDate)) {
                        continue;
                    }

                    $ownShare = $existing !== null ? max(0, -$existing->amountCents) : 0;
                    $snapshot = self::refundToWrite(
                        $designated[$receivable->id],
                        $receivable->amountDueCents,
                        $refunded[$receivable->id],
                        self::toCents(-$debit->amount),
                        $refundedByDebit[$debit->id] ?? 0,
                        $ownShare
                    );
                    // Nothing to write even on the snapshot: no lock taken.
                    // A concurrent refund only ever lowers what fits.
                    if ($snapshot === $ownShare) {
                        continue;
                    }

                    $written = $this->receivableRepository->withReceivableLocked(
                        $receivable->id,
                        fn (): ?array => $this->writeAutomaticRefund(
                            $receivable->id,
                            $debit,
                            $designated[$receivable->id]
                        )
                    );
                    if ($written === null) {
                        continue;
                    }

                    $changed[$debit->id] = ($changed[$debit->id] ?? 0) + 1;
                    $refunded[$receivable->id] = $written['refundedOnReceivable'];
                    $refundedByDebit[$debit->id] = $written['refundedOnDebit'];
                    $existingByPair[$debit->id][$receivable->id] = $written['allocation'];
                }
            }
        }

        return $changed;
    }

    /**
     * One automatic refund, decided again from the database while the
     * caller holds the receivable's lock: the debit's row is taken next,
     * then the receivable, the pair and every refund on either side are
     * read as committed. Null when nothing (any more) fits, or when a
     * person has spoken about the pair in the meantime.
     *
     * @return array{allocation: ReceivableAllocation, refundedOnReceivable: int, refundedOnDebit: int}|null
     */
    private function writeAutomaticRefund(int $receivableId, Transaction $debit, int $designatedCents): ?array
    {
        if (!$this->transactionRepository->lockForUpdate($debit->id)) {
            return null; // purged while this pass waited on it
        }

        $receivable = $this->receivableRepository->findById($receivableId, $this->currentReads());
        if ($receivable === null) {
            return null;
        }

        $existing = null;
        $refundedOnDebit = 0;
        foreach ($this->allocationRepository->findByTransactionId($debit->id, $this->currentReads()) as $allocation) {
            if ($allocation->receivableId === $receivableId) {
                $existing = $allocation;
            }
            if ($allocation->amountCents < 0) {
                $refundedOnDebit -= $allocation->amountCents;
            }
        }
        if ($existing !== null && $existing->isManual()) {
            return null;
        }
        $refundedOnReceivable = $receivable->purgedRefundedCents;
        foreach ($this->allocationRepository->findByReceivableId($receivableId, $this->currentReads()) as $allocation) {
            if ($allocation->amountCents < 0) {
                $refundedOnReceivable -= $allocation->amountCents;
            }
        }

        $ownShare = $existing !== null ? max(0, -$existing->amountCents) : 0;
        $amount = self::refundToWrite(
            $designatedCents,
            $receivable->amountDueCents,
            $refundedOnReceivable,
            self::toCents(-$debit->amount),
            $refundedOnDebit,
            $ownShare
        );
        if ($amount === $ownShare) {
            return null;
        }

        if ($existing === null) {
            $allocationId = $this->allocationRepository->create(
                $debit->id,
                $receivableId,
                -$amount,
                ReceivableAllocation::SOURCE_AUTO,
                null
            );
        } else {
            $this->allocationRepository->update($existing->id, -$amount, ReceivableAllocation::SOURCE_AUTO, null);
            $allocationId = $existing->id;
        }

        return [
            'allocation' => new ReceivableAllocation(
                id: $allocationId,
                transactionId: $debit->id,
                receivableId: $receivableId,
                amountCents: -$amount,
                source: ReceivableAllocation::SOURCE_AUTO,
                createdBy: null,
                createdAt: date('Y-m-d H:i:s')
            ),
            'refundedOnReceivable' => $refundedOnReceivable + $amount - $ownShare,
            'refundedOnDebit' => $refundedOnDebit + $amount - $ownShare,
        ];
    }

    /**
     * One automatic payment, decided again from the database while the
     * caller holds the receivable's lock (issue #1118): the credit's row
     * is taken next, then the receivable, the pair and what either side
     * already carries are read as committed. Null when nothing changes, or
     * when a person has spoken about the pair in the meantime.
     *
     * @return array{allocation: ReceivableAllocation, allocatedOnReceivable: int, usedOnTransaction: int}|null
     */
    private function writeAutomaticPayment(int $receivableId, Transaction $credit): ?array
    {
        if (!$this->transactionRepository->lockForUpdate($credit->id)) {
            return null; // purged while this pass waited on it
        }

        $receivable = $this->receivableRepository->findById($receivableId, $this->currentReads());
        if ($receivable === null) {
            return null;
        }

        $existing = $this->allocationRepository->findPair($credit->id, $receivableId, $this->currentReads());
        if ($existing !== null && $existing->isManual()) {
            return null;
        }

        $ownShare = $existing !== null ? max(0, $existing->amountCents) : 0;
        $allocated = $this->allocatedCents($receivable, $this->currentReads());
        $used = $this->usedCents($credit->id, $this->currentReads());
        $leftOnReceivable = $receivable->amountDueCents - ($allocated - $ownShare);
        $leftOnCredit = self::toCents($credit->amount) - ($used - $ownShare);
        $amount = max(0, min($leftOnReceivable, $leftOnCredit));
        if (($existing === null && $amount === 0) || $existing?->amountCents === $amount) {
            return null;
        }

        if ($existing === null) {
            $allocationId = $this->allocationRepository->create(
                $credit->id,
                $receivableId,
                $amount,
                ReceivableAllocation::SOURCE_AUTO,
                null
            );
        } else {
            $this->allocationRepository->update($existing->id, $amount, ReceivableAllocation::SOURCE_AUTO, null);
            $allocationId = $existing->id;
        }

        return [
            'allocation' => new ReceivableAllocation(
                id: $allocationId,
                transactionId: $credit->id,
                receivableId: $receivableId,
                amountCents: $amount,
                source: ReceivableAllocation::SOURCE_AUTO,
                createdBy: null,
                createdAt: date('Y-m-d H:i:s')
            ),
            'allocatedOnReceivable' => $allocated - $ownShare + $amount,
            'usedOnTransaction' => $used - $ownShare + $amount,
        ];
    }

    /**
     * What one debit gives back to one receivable: the surplus (what
     * arrived, less what is due, less the OTHER refunds on it), within what
     * the debit still carries after its other refunds — and never below
     * what it already gave: the money left, and a surplus shrinking
     * afterwards does not bring it back onto the account.
     */
    private static function refundToWrite(
        int $designatedCents,
        int $dueCents,
        int $refundedOnReceivableCents,
        int $debitCents,
        int $refundedOnDebitCents,
        int $ownShareCents
    ): int {
        $surplus = $designatedCents - $dueCents - ($refundedOnReceivableCents - $ownShareCents);
        $leftOnDebit = $debitCents - ($refundedOnDebitCents - $ownShareCents);

        return max($ownShareCents, min($surplus, $leftOnDebit));
    }

    /**
     * How many of a movement's communications name a receivable of the
     * account — the claimants of what is left on it. Any other digit run
     * the bank text carries (a SEPA reference, a stray number, another
     * account's receivable) names nobody here.
     *
     * @param list<string> $communications
     * @param array<string, true> $accountCommunications
     */
    private static function countNamed(array $communications, array $accountCommunications): int
    {
        return count(array_filter(
            $communications,
            static fn (string $communication): bool => isset($accountCommunications[$communication])
        ));
    }

    /**
     * The category a movement takes from the receivables it pays (issue
     * #838) — the receivable's, ahead of any rule and of the AI, because
     * here the site KNOWS what the money is for.
     *
     * One receivable: its category. Several: the one receiving the largest
     * share of the movement. A tie keeps the movement's current category
     * when it is one of the tied ones, and otherwise takes the tied
     * receivable with the lowest id — stable, so a re-run changes nothing.
     * A refund is weighed by its size, like a payment.
     *
     * A movement that no longer pays any receivable naming a category
     * loses a category it had taken from one (it is uncategorised again,
     * and the rules and the AI may look at it); a treasurer's own choice
     * is never overwritten (TransactionRepository::setCategoryFromReceivable()).
     *
     * @param int[] $transactionIds the movements whose allocations changed
     */
    private function recategorize(array $transactionIds): void
    {
        if ($transactionIds === []) {
            return;
        }

        $allocationsByTransaction = $this->allocationRepository->findByTransactionIds($transactionIds);
        $receivableIds = [];
        foreach ($allocationsByTransaction as $allocations) {
            foreach ($allocations as $allocation) {
                $receivableIds[$allocation->receivableId] = true;
            }
        }
        $categoryByReceivable = [];
        foreach ($this->receivableRepository->findByIds(array_keys($receivableIds)) as $receivable) {
            $categoryByReceivable[$receivable->id] = $receivable->categoryId;
        }

        foreach ($this->transactionRepository->findByIds($transactionIds) as $transaction) {
            if ($transaction->categorySource === Transaction::CATEGORY_SOURCE_MANUAL) {
                continue;
            }

            $category = self::dominantCategory(
                $allocationsByTransaction[$transaction->id] ?? [],
                $categoryByReceivable,
                $transaction->categoryId
            );

            if ($category === null) {
                if ($transaction->categorySource === Transaction::CATEGORY_SOURCE_RECEIVABLE) {
                    $this->transactionRepository->setCategoryFromReceivable($transaction->id, null);
                }
                continue;
            }

            if ($transaction->categoryId !== $category
                || $transaction->categorySource !== Transaction::CATEGORY_SOURCE_RECEIVABLE
            ) {
                $this->transactionRepository->setCategoryFromReceivable($transaction->id, $category);
            }
        }
    }

    /**
     * @param ReceivableAllocation[] $allocations one movement's
     * @param array<int, ?int> $categoryByReceivable
     */
    private static function dominantCategory(array $allocations, array $categoryByReceivable, ?int $current): ?int
    {
        $best = 0;
        /** @var array<int, int> $tied receivable id => category id */
        $tied = [];
        foreach ($allocations as $allocation) {
            $category = $categoryByReceivable[$allocation->receivableId] ?? null;
            $weight = abs($allocation->amountCents);
            if ($category === null || $weight === 0) {
                continue;
            }
            if ($weight > $best) {
                $best = $weight;
                $tied = [$allocation->receivableId => $category];
            } elseif ($weight === $best) {
                $tied[$allocation->receivableId] = $category;
            }
        }

        if ($tied === []) {
            return null;
        }
        if ($current !== null && in_array($current, $tied, true)) {
            return $current;
        }
        ksort($tied);

        return reset($tied);
    }

    // ── what a human does ───────────────────────────────────────────────

    /**
     * Attaches (or corrects) an amount of one movement to one receivable,
     * on a treasurer's say-so.
     *
     * $amountCents of 0 is the removal: it records that this movement
     * pays nothing towards this receivable, which the automatic pass then
     * respects. Deleting the row instead would leave the next import free
     * to re-create the allocation the treasurer had just taken away.
     *
     * **Checked and written under the locks** (issue #1118): the
     * receivable's row, then the movement's — the order of
     * refundFromCandidate() and every other writer. What is left on
     * either side is read again under them, so two gestures on the same
     * movement (two treasurers, a double click, a page read running the
     * automatic pass) never give away more than it carries, nor fill one
     * receivable past what it is due.
     *
     * @throws FinanceException when either side is unknown or out of the
     *         caller's reach, when the two sit on different accounts, when
     *         the movement is a debit, or when the amount would take
     *         either side past what it has left.
     */
    public function allocate(
        int $transactionId,
        int $receivableId,
        int $amountCents,
        Role $viewerRole,
        ?int $actorUserAccountId
    ): void
    {
        $this->requirePair($transactionId, $receivableId, $viewerRole);

        $this->receivableRepository->withReceivableLocked(
            $receivableId,
            function () use ($transactionId, $receivableId, $amountCents, $actorUserAccountId): void {
                $this->allocateUnderLocks($transactionId, $receivableId, $amountCents, $actorUserAccountId);
            }
        );
    }

    /**
     * Spreads one movement over several receivables in a single gesture —
     * the household that pays for three children with one transfer.
     *
     * **All or nothing** (issue #1118): every line is written in one
     * transaction, holding every receivable in ascending id order and
     * then the movement — the order every other writer takes, so a split
     * and a single gesture never wait on each other in a circle. The first
     * line refused rolls the others back, and the message names it by its
     * communication: a partly-applied split would leave the treasurer
     * guessing which lines took.
     *
     * @param array<int, int> $amountCentsByReceivableId
     * @throws FinanceException
     */
    public function split(
        int $transactionId,
        array $amountCentsByReceivableId,
        Role $viewerRole,
        ?int $actorUserAccountId
    ): void
    {
        if ($amountCentsByReceivableId === []) {
            throw new FinanceException('Indiquez au moins une créance à couvrir.');
        }

        $receivables = [];
        foreach (array_keys($amountCentsByReceivableId) as $receivableId) {
            $receivableId = (int) $receivableId;
            [, $receivables[$receivableId]] = $this->requirePair($transactionId, $receivableId, $viewerRole);
        }

        $this->receivableRepository->withReceivablesLocked(
            array_keys($receivables),
            function () use ($transactionId, $amountCentsByReceivableId, $receivables, $actorUserAccountId): void {
                foreach ($amountCentsByReceivableId as $receivableId => $amountCents) {
                    try {
                        $this->allocateUnderLocks(
                            $transactionId,
                            (int) $receivableId,
                            (int) $amountCents,
                            $actorUserAccountId
                        );
                    } catch (FinanceException $e) {
                        $message = sprintf(
                            'Rien n\'a été réparti. Ligne « %s » : %s',
                            self::lineName($receivables[(int) $receivableId]),
                            $e->getMessage()
                        );
                        throw new FinanceException($message, 0, $e);
                    }
                }
            }
        );
    }

    /**
     * One manual allocation, decided from the database while the caller
     * holds the receivable's lock: the movement's row is taken next, then
     * both sides and what they already carry are read as committed.
     *
     * @throws FinanceException
     */
    private function allocateUnderLocks(
        int $transactionId,
        int $receivableId,
        int $amountCents,
        ?int $actorUserAccountId
    ): void {
        if (!$this->transactionRepository->lockForUpdate($transactionId)) {
            throw new FinanceException(self::MOVEMENT_GONE);
        }

        $receivable = $this->receivableRepository->findById($receivableId, $this->currentReads());
        $transaction = $this->transactionRepository->findById($transactionId);
        if ($receivable === null || $transaction === null) {
            throw new FinanceException("Ce mouvement ou cette créance n'existe plus.");
        }
        // requirePair()'s invariant, held here too: a surplus transfer
        // reaches this without it, and an allocation never joins two
        // accounts.
        if ($transaction->accountId !== $receivable->accountId) {
            throw new FinanceException(
                "Ce mouvement et cette créance ne sont pas sur le même compte. L'argent doit d'abord être "
                . 'viré sur le bon compte : rien ne s\'impute à distance.'
            );
        }

        if ($amountCents < 0) {
            throw new FinanceException('Une imputation ne peut pas être négative.');
        }
        if ($transaction->amount <= 0) {
            throw new FinanceException("Ce mouvement est un débit : il ne peut pas régler une créance.");
        }

        $current = $this->currentReads();
        $existing = $this->allocationRepository->findPair($transactionId, $receivableId, $current);
        $ownShare = $existing !== null ? max(0, $existing->amountCents) : 0;

        $remainingDue = $receivable->amountDueCents - ($this->allocatedCents($receivable, $current) - $ownShare);
        if ($amountCents > $remainingDue) {
            throw new FinanceException(sprintf(
                'Cette créance n\'attend plus que %s €. Une créance n\'absorbe jamais plus que ce qu\'elle doit : '
                . 'le surplus reste non imputé et apparaît en trop-perçu.',
                self::euros($remainingDue)
            ));
        }

        $remainingOnTransaction = self::toCents($transaction->amount)
            - ($this->usedCents($transactionId, $current) - $ownShare);
        if ($amountCents > $remainingOnTransaction) {
            throw new FinanceException(sprintf(
                'Il ne reste que %s € à répartir sur ce mouvement.',
                self::euros($remainingOnTransaction)
            ));
        }

        if ($existing !== null) {
            $this->allocationRepository->update(
                $existing->id,
                $amountCents,
                ReceivableAllocation::SOURCE_MANUAL,
                $actorUserAccountId,
                true
            );
        } else {
            $this->allocationRepository->create(
                $transactionId,
                $receivableId,
                $amountCents,
                ReceivableAllocation::SOURCE_MANUAL,
                $actorUserAccountId,
                true
            );
        }

        $this->recategorize([$transactionId]);
    }

    /**
     * How a line of « Répartir » is named in a refusal: its structured
     * communication. Never its label, which often carries a member's name
     * and has no place in an exception message.
     */
    private static function lineName(ExpectedReceivable $receivable): string
    {
        return $receivable->communication;
    }

    /**
     * Records a debit as paying back part of a receivable's surplus.
     *
     * This is what closes the overpayment cycle, and it closes on the
     * account statement: the state becomes "remboursé" because the money
     * left, never because somebody ticked a box.
     *
     * @throws FinanceException
     */
    public function allocateRefund(
        int $transactionId,
        int $receivableId,
        int $amountCents,
        Role $viewerRole,
        ?int $actorUserAccountId
    ): void
    {
        $this->requirePair($transactionId, $receivableId, $viewerRole);

        if ($amountCents <= 0) {
            throw new FinanceException('Le montant remboursé doit être positif.');
        }

        // Under the receivable's lock, then the debit's (issue #1118): two
        // refunds recorded at once must not each fit under a surplus they
        // then exceed together.
        $this->receivableRepository->withReceivableLocked(
            $receivableId,
            function () use ($transactionId, $receivableId, $amountCents, $actorUserAccountId): void {
                $this->refundUnderLocks($transactionId, $receivableId, $amountCents, $actorUserAccountId);
            }
        );
    }

    /**
     * allocateRefund()'s work, while the caller holds the receivable's
     * lock: the debit's is taken next, and both sides are read again.
     *
     * @throws FinanceException
     */
    private function refundUnderLocks(
        int $transactionId,
        int $receivableId,
        int $amountCents,
        ?int $actorUserAccountId
    ): void {
        if (!$this->transactionRepository->lockForUpdate($transactionId)) {
            throw new FinanceException(self::MOVEMENT_GONE);
        }
        $current = $this->currentReads();

        $receivable = $this->receivableRepository->findById($receivableId, $current);
        $transaction = $this->transactionRepository->findById($transactionId);
        if ($receivable === null || $transaction === null) {
            throw new FinanceException("Ce mouvement ou cette créance n'existe plus.");
        }
        if ($transaction->amount >= 0) {
            throw new FinanceException("Un remboursement est un débit : ce mouvement n'en est pas un.");
        }

        $existing = $this->allocationRepository->findPair($transactionId, $receivableId, $current);
        $ownShare = $existing !== null ? max(0, -$existing->amountCents) : 0;

        $givenBack = 0;
        foreach ($this->allocationRepository->findByTransactionId($transactionId, $current) as $allocation) {
            if ($allocation->amountCents < 0) {
                $givenBack -= $allocation->amountCents;
            }
        }
        if ($amountCents > self::toCents(abs($transaction->amount)) - ($givenBack - $ownShare)) {
            throw new FinanceException('Ce mouvement ne porte pas un montant aussi élevé.');
        }

        // The surplus as it stands, this pair's own refund put back: a
        // correction of an existing refund is measured against what it
        // replaces.
        $surplus = $this->settlementFor($receivable)->amountOverpaidCents + $ownShare;
        if ($amountCents > $surplus) {
            throw new FinanceException(sprintf(
                'Le trop-perçu de cette créance est de %s €.',
                self::euros($surplus)
            ));
        }

        if ($existing !== null) {
            $this->allocationRepository->update(
                $existing->id,
                -$amountCents,
                ReceivableAllocation::SOURCE_MANUAL,
                $actorUserAccountId
            );
        } else {
            $this->allocationRepository->create(
                $transactionId,
                $receivableId,
                -$amountCents,
                ReceivableAllocation::SOURCE_MANUAL,
                $actorUserAccountId
            );
        }

        // The money going back is booked where it came in.
        $this->recategorize([$transactionId]);
    }

    /**
     * The debits that could be the refund of this receivable's surplus:
     * on its own account, booked on or after $sinceDate, reconciled with
     * nothing, and no larger than what is still owed back. Empty when
     * nothing is owed back.
     *
     * Reconciles first, so a debit the communication already matched is
     * not offered again, and the surplus is the current one.
     *
     * Reached through Api\ExpectedReceivableInterface, by the module that
     * raised the receivable: there is no finance viewer to check an
     * account partition against, and the caller's own rules decided who
     * stands in front of the list — which is why a candidate carries so
     * little (Api\RefundCandidate).
     *
     * Without a treasurer's rights ($role), the surplus leaves out what
     * rests on attachments made by hand without them (refundableCents()).
     *
     * @return list<Transaction>
     */
    public function refundCandidatesFor(ExpectedReceivable $receivable, string $sinceDate, ?Role $role = null): array
    {
        [, $surplus] = $this->lockedSurplus($receivable, $role);
        if ($surplus <= 0) {
            return [];
        }

        $debits = $this->transactionRepository->findDebitsSince($receivable->accountId, $sinceDate);
        $allocations = $this->allocationRepository->findByTransactionIds(
            array_map(static fn(Transaction $debit): int => $debit->id, $debits)
        );

        $candidates = [];
        foreach ($debits as $debit) {
            if (self::toCents(-$debit->amount) <= $surplus
                && self::isUnreconciledFor($allocations[$debit->id] ?? [], $receivable->id)
            ) {
                $candidates[] = $debit;
            }
        }

        return $candidates;
    }

    /**
     * The part of the surplus that only a treasurer may give back (issue
     * #2018): zero for a treasurer, and zero when nothing rests on an
     * attachment made without their rights.
     */
    public function treasurerOnlyRefundCents(ExpectedReceivable $receivable, ?Role $role): int
    {
        [$overpaid, $refundable] = $this->lockedSurplus($receivable, $role);

        return $overpaid - $refundable;
    }

    /**
     * The surplus and the part of it the caller may give back, read under
     * the receivable's lock: a detachment or a purge committing between the
     * two reads would otherwise widen what a list shows.
     *
     * @return array{int, int}
     */
    private function lockedSurplus(ExpectedReceivable $receivable, ?Role $role): array
    {
        $treasurer = $this->mayExceedWhatIsDue($receivable, $role);

        return $this->receivableRepository->withReceivableLocked(
            $receivable->id,
            function () use ($receivable, $treasurer): array {
                // Loaded again: a purge may have frozen totals since the caller read it.
                $current = $this->receivableRepository->findById($receivable->id, $this->currentReads())
                    ?? $receivable;
                $settlement = $this->refreshAndSettle([$current])[$current->id];

                return [
                    $settlement->amountOverpaidCents,
                    $this->refundableCents($current, $settlement, $treasurer),
                ];
            }
        );
    }

    /**
     * What of a receivable's surplus the caller may give back. A treasurer:
     * all of it. Anybody else: the surplus there would be had nothing been
     * attached by hand without a treasurer's rights — otherwise attaching
     * an unrelated transfer and then lowering what is due would turn the
     * account's expenses into refund candidates (issue #2018). Read at the
     * refund, whatever made the amount due drop.
     */
    private function refundableCents(
        ExpectedReceivable $receivable,
        ReceivableSettlement $settlement,
        bool $treasurer
    ): int {
        if ($treasurer) {
            return $settlement->amountOverpaidCents;
        }

        return max(0, $settlement->amountOverpaidCents - $this->unvouchedCents($receivable));
    }

    /**
     * What rests on attachments made by hand without a treasurer's rights,
     * whatever the surplus reads today (issue #2018).
     */
    public function unvouchedCents(ExpectedReceivable $receivable): int
    {
        // Re-read: refreshAndSettle() may have moved the frozen split.
        $current = $this->receivableRepository->findById($receivable->id, $this->currentReads());
        $unvouched = $current !== null ? $current->purgedUnvouchedCents : 0;
        foreach ($this->allocationRepository->findByReceivableId($receivable->id, $this->currentReads()) as $row) {
            if ($row->isUnvouched()) {
                $unvouched += $row->amountCents;
            }
        }

        return $unvouched;
    }

    /**
     * Records a candidate debit as the refund of this receivable's
     * surplus — its whole amount, written as a person's decision so the
     * automatic pass never revises it.
     *
     * **Everything refundCandidatesFor() filtered on is checked again,
     * under a lock**: the receivable's row first, then the movement's, in
     * that order everywhere. The first stops two decisions on the same
     * receivable from each fitting under a surplus they then exceed
     * together; the second stops one debit from becoming the refund of two
     * receivables at once. The matching runs inside the lock before the
     * checks, so a debit the communication matched in the meantime is
     * seen as reconciled rather than claimed twice.
     *
     * @return int the cents refunded
     * @throws FinanceException
     */
    public function refundFromCandidate(
        ExpectedReceivable $receivable,
        int $transactionId,
        string $sinceDate,
        ?int $actorUserAccountId,
        ?Role $role = null
    ): int {
        $treasurer = $this->mayExceedWhatIsDue($receivable, $role);

        return $this->receivableRepository->withReceivableLocked(
            $receivable->id,
            function () use ($receivable, $transactionId, $sinceDate, $actorUserAccountId, $treasurer): int {
                if (!$this->transactionRepository->lockForUpdate($transactionId)) {
                    throw new FinanceException(self::MOVEMENT_GONE);
                }

                $current = $this->receivableRepository->findById($receivable->id, $this->currentReads());
                if ($current === null) {
                    throw new FinanceException("Cette créance n'existe pas.");
                }
                $settlement = $this->refreshAndSettle([$current])[$current->id];
                $surplus = $this->refundableCents($current, $settlement, $treasurer);

                $debit = $this->transactionRepository->findById($transactionId);
                if ($debit === null || $debit->accountId !== $current->accountId) {
                    throw new FinanceException("Ce débit n'est pas un mouvement du compte de cette créance.");
                }
                if ($debit->amount >= 0) {
                    throw new FinanceException("Un remboursement est un débit : ce mouvement n'en est pas un.");
                }
                if ($debit->transactionDate < $sinceDate) {
                    throw new FinanceException('Ce débit est antérieur à la date à partir de laquelle un '
                        . 'remboursement est cherché.');
                }
                $onDebit = $this->allocationRepository->findByTransactionId($debit->id, $this->currentReads());
                if (!self::isUnreconciledFor($onDebit, $current->id)) {
                    throw new FinanceException('Ce débit est déjà rapproché.');
                }
                $amountCents = self::toCents(-$debit->amount);
                if ($amountCents > $surplus) {
                    // A surplus wholly held back is a treasurer's, never « no surplus ».
                    $overpaid = $settlement->amountOverpaidCents;
                    if ($amountCents <= $overpaid || ($surplus === 0 && $overpaid > 0)) {
                        throw new FinanceException('Ce trop-perçu repose sur un virement rattaché à la main : '
                            . 'adressez-vous à un trésorier pour enregistrer son remboursement.');
                    }
                    throw new FinanceException($surplus > 0
                        ? sprintf(
                            'Ce débit (%s €) dépasse le trop-perçu de cette créance (%s €).',
                            self::euros($amountCents),
                            self::euros($surplus)
                        )
                        : 'Cette créance ne porte aucun trop-perçu à rembourser.');
                }

                $this->allocationRepository->create(
                    $debit->id,
                    $current->id,
                    -$amountCents,
                    ReceivableAllocation::SOURCE_MANUAL,
                    $actorUserAccountId,
                    $treasurer
                );
                $this->recategorize([$debit->id]);

                return $amountCents;
            }
        );
    }

    /**
     * Whether a debit is free to become this receivable's refund: nothing
     * allocated on it to any receivable, and no person having already
     * said, for this very pair, that it is no refund of this one.
     *
     * @param ReceivableAllocation[] $allocations the debit's
     */
    private static function isUnreconciledFor(array $allocations, int $receivableId): bool
    {
        foreach ($allocations as $allocation) {
            if ($allocation->amountCents !== 0) {
                return false;
            }
            if ($allocation->receivableId === $receivableId && $allocation->isManual()) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a receivable still expects, read against what the payer holds NET
     * of the refunds, exactly as getReceivableStanding() does: a refund given
     * and the amount raised again is money expected once more. Nothing for a
     * waived receivable.
     */
    private static function expectedCents(ReceivableSettlement $settlement): int
    {
        $netReceived = $settlement->amountDesignatedCents - $settlement->amountRefundedCents;

        return $settlement->isWaived() ? 0 : max(0, $settlement->amountDueCents - $netReceived);
    }

    /**
     * What somebody who is no treasurer may still attach by hand: never more
     * than the receivable expects, nor than what the payer was last told
     * they owe, less what they already paid (issue #2037).
     */
    private static function attachableCents(ReceivableSettlement $settlement, int $announcedCents): int
    {
        $netReceived = $settlement->amountDesignatedCents - $settlement->amountRefundedCents;

        return min(self::expectedCents($settlement), max(0, $announcedCents - $netReceived));
    }

    /**
     * Why a transfer of $amountCents may not be attached to this receivable
     * by the module that raised it, as the French sentence the person
     * reads — or null when it may (issue #1930): the receivable must still
     * expect money, and the transfer may not exceed what is expected by
     * more than MANUAL_PAYMENT_TOLERANCE_CENTS. A manager is not a
     * treasurer: a booking already paid in full is nobody's reason to read
     * the account's incoming transfers, and a transfer larger than what is
     * due is a decision for the Finances.
     *
     * **The receivable's amount alone bounds nothing** (issue #2037): the
     * manager who searches is also the one who sets it. $announcedCents is
     * what the payer was last told they owe; without it, nothing may be
     * searched or attached.
     */
    private static function owedRefusal(
        ReceivableSettlement $settlement,
        int $amountCents,
        ?int $announcedCents
    ): ?string {
        $expected = self::expectedCents($settlement);
        if ($expected <= 0) {
            return "Cette réservation n'attend plus d'argent : un virement ne peut plus lui être rapproché d'ici. "
                . 'Pour un virement qui doit tout de même lui être attribué, adressez-vous à un trésorier.';
        }
        if ($announcedCents === null) {
            return "Aucun contrat ni facture n'a encore été envoyé au locataire : un virement ne peut pas être "
                . "rapproché d'ici avant cet envoi. Pour le faire dès maintenant, adressez-vous à un trésorier.";
        }

        $remaining = self::attachableCents($settlement, $announcedCents);
        if ($remaining <= 0) {
            return 'Le montant du dernier document envoyé au locataire est déjà reçu : un virement ne peut plus '
                . "être rapproché d'ici. Envoyez d'abord le document qui réclame le reste, ou adressez-vous à un "
                . 'trésorier.';
        }
        if ($amountCents > $remaining + self::MANUAL_PAYMENT_TOLERANCE_CENTS) {
            if ($remaining < $expected) {
                return sprintf(
                    'Ce montant dépasse ce qui reste à recevoir selon le dernier document envoyé au locataire '
                    . '(%s €). Pour un virement plus élevé, adressez-vous à un trésorier.',
                    self::euros($remaining)
                );
            }

            return sprintf(
                'Ce montant dépasse ce que cette réservation attend encore (%s €). Pour un virement plus élevé, '
                . 'adressez-vous à un trésorier.',
                self::euros($remaining)
            );
        }

        return null;
    }

    /**
     * Whether the person behind a manual attachment is the explicit gesture
     * the issue #1930 keeps for what exceeds the amount due (the renter's
     * insurer paying a damage the settlement has not charged yet): a
     * treasurer or an administrator — someone who is no mere member and for
     * whom the receivable's account is visible in the Finances, section
     * partition included. A property manager is neither, by design.
     */
    private function mayExceedWhatIsDue(ExpectedReceivable $receivable, ?Role $role): bool
    {
        if ($role === null || !$role->hasAccess(Role::INTENDANT)) {
            return false;
        }

        return $this->accountVisibility->isVisibleTo(
            $this->accountRepository->findById($receivable->accountId),
            $role
        );
    }

    /**
     * Whether a counterparty's name concords with the one a person typed
     * (issue #1930, the maintainer's decision): the case, the accents and
     * the punctuation of both are ignored, and **every word of the typed
     * name of NAME_MATCH_MIN_LENGTH letters or more must be a whole word of
     * the counterparty's** — « dupont » finds « DUPONT MARIE », « marie
     * dupont » finds it too, « dup » finds nothing. Words shorter than that
     * are not looked for, and a name made of nothing else matches nobody:
     * a fragment of a letter or two would name half the account.
     */
    public static function counterpartyConcords(?string $counterpartyName, ?string $typedName): bool
    {
        $wanted = array_filter(
            explode(' ', TextNormalizerService::fold($typedName)),
            static fn(string $word): bool => mb_strlen($word) >= self::NAME_MATCH_MIN_LENGTH
        );
        if ($wanted === []) {
            return false;
        }

        $words = explode(' ', TextNormalizerService::fold($counterpartyName));
        foreach ($wanted as $word) {
            if (!in_array($word, $words, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The credits that could be a payment of this receivable made without
     * its communication (chantier #980, §2.6): on its own account, of
     * exactly $amountCents, booked on or after $sinceDate, reconciled with
     * nothing. Oldest first. **Refused outright when the receivable expects
     * nothing more, or less than the amount by more than
     * MANUAL_PAYMENT_TOLERANCE_CENTS** (issue #1930, owedRefusal()): the
     * amount a person types is what makes this a search, and a search on a
     * booking already paid is only a way to read the account. The same goes
     * for more than what is left of $announcedCents, the amount the payer was
     * last told, and for everything while it is null (issue #2037).
     *
     * The payer's name is not a filter any more: a credit whose
     * counterparty does not concord with the name typed stays in the list,
     * and the module that shows it decides what to say of it
     * (counterpartyConcords()).
     *
     * Left out, because each is somebody's already: a credit carrying the
     * communication of ANY receivable (the import matches it to that one,
     * or « Paiements à traiter » reports it on the wrong account), a credit
     * a treasurer declared no payment for any receivable, and one a person
     * said pays nothing towards this receivable. The name is compared in
     * PHP: it is encrypted at rest, and only the credits of that amount
     * are ever decrypted.
     *
     * Reached through Api\ExpectedReceivableInterface by the module that
     * raised the receivable, like refundCandidatesFor(): no finance viewer
     * to check, which is why the list is this narrow and a candidate
     * carries so little (Api\PaymentCandidate). The receivable is
     * reconciled first, so that what is still expected is the current
     * figure; the credits themselves are not: one the automatic pass could
     * match carries a communication, and is left out anyway.
     *
     * @return list<Transaction>
     * @throws FinanceException when $amountCents is not positive
     */
    public function paymentCandidatesFor(
        ExpectedReceivable $receivable,
        int $amountCents,
        string $sinceDate,
        ?Role $treasurerRole = null,
        ?int $announcedCents = null
    ): array {
        if ($amountCents <= 0) {
            throw new FinanceException('Indiquez le montant reçu : il doit être positif.');
        }

        // Reconciled first, like refundCandidatesFor(): what the communication
        // already matched counts, so what is still expected is the current one.
        $owedRefusal = $this->mayExceedWhatIsDue($receivable, $treasurerRole)
            ? null
            : self::owedRefusal(
                $this->refreshAndSettle([$receivable])[$receivable->id],
                $amountCents,
                $announcedCents
            );
        if ($owedRefusal !== null) {
            throw new FinanceException($owedRefusal);
        }

        $credits = $this->transactionRepository->findCreditsOfAmountSince(
            $receivable->accountId,
            $amountCents,
            $sinceDate
        );
        $allocations = $this->allocationRepository->findByTransactionIds(
            array_map(static fn(Transaction $credit): int => $credit->id, $credits)
        );

        $candidates = [];
        foreach ($credits as $credit) {
            if ($this->paymentRefusal($credit, $receivable, $amountCents, $sinceDate, $allocations[$credit->id] ?? [])
                === null
            ) {
                $candidates[] = $credit;
            }
        }

        return $candidates;
    }

    /**
     * Records a candidate credit as a payment of this receivable, as a
     * person's decision the automatic pass never revises.
     *
     * **Whole, even beyond what is still due, for a treasurer or an
     * administrator only** (maintainer's decision, chantier #980 §2.6, the
     * one exception to rule 1 of this class: the renter's insurer paying a
     * damage the final settlement has not charged yet). Anyone else (a
     * property manager, issue #1930) attaches **what the receivable still
     * expects and no more**, within what is left of $announcedCents (issue
     * #2037, attachableCents()): a credit a few cents above it
     * (MANUAL_PAYMENT_TOLERANCE_CENTS) is accepted but only the expected
     * part is written, the cents stay on the movement — so a manager never
     * records a surplus, and no later refund search is opened by it. The
     * automatic pass keeps rule 1 around the row: it counts as absorbed, so
     * an automatic share of the same receivable makes room and takes it back
     * when the amount due rises.
     *
     * **Everything paymentCandidatesFor() filtered on is checked again,
     * under a lock**: the receivable's row first, then the movement's, the
     * order refundFromCandidate() takes. The second stops one credit from
     * becoming the payment of two receivables at once.
     *
     * @return int the cents attached
     * @throws FinanceException
     */
    public function paymentFromCandidate(
        ExpectedReceivable $receivable,
        int $transactionId,
        int $amountCents,
        string $sinceDate,
        ?int $actorUserAccountId,
        ?Role $treasurerRole = null,
        ?int $announcedCents = null
    ): int {
        $mayExceed = $this->mayExceedWhatIsDue($receivable, $treasurerRole);

        return $this->receivableRepository->withReceivableLocked(
            $receivable->id,
            function () use (
                $receivable,
                $transactionId,
                $amountCents,
                $sinceDate,
                $actorUserAccountId,
                $mayExceed,
                $announcedCents
            ): int {
                if (!$this->transactionRepository->lockForUpdate($transactionId)) {
                    throw new FinanceException(self::MOVEMENT_GONE);
                }

                $current = $this->receivableRepository->findById($receivable->id, $this->currentReads());
                if ($current === null) {
                    throw new FinanceException("Cette créance n'existe pas.");
                }
                $credit = $this->transactionRepository->findById($transactionId);
                if ($credit === null) {
                    throw new FinanceException("Ce virement n'est pas un mouvement du compte de cette créance.");
                }
                // Settled first, so a credit the communication matched in the
                // meantime counts, and what is still expected is the current one.
                // A person who is no treasurer attaches what the receivable
                // expects and no more: the few cents within the tolerance stay
                // on the movement, so nothing is ever recorded as a surplus
                // that a later refund search could be opened by.
                $attached = $amountCents;
                if (!$mayExceed) {
                    $settlement = $this->refreshAndSettle([$current])[$current->id];
                    $owedRefusal = self::owedRefusal($settlement, $amountCents, $announcedCents);
                    if ($owedRefusal !== null) {
                        throw new FinanceException($owedRefusal);
                    }
                    $attached = min($amountCents, self::attachableCents($settlement, (int) $announcedCents));
                }
                $refusal = $this->paymentRefusal(
                    $credit,
                    $current,
                    $amountCents,
                    $sinceDate,
                    $this->allocationRepository->findByTransactionId($credit->id, $this->currentReads())
                );
                if ($refusal !== null) {
                    throw new FinanceException($refusal);
                }

                $this->allocationRepository->create(
                    $credit->id,
                    $current->id,
                    $attached,
                    ReceivableAllocation::SOURCE_MANUAL,
                    $actorUserAccountId,
                    $mayExceed
                );
                $this->recategorize([$credit->id]);
                // The automatic shares make room for it now rather than at
                // the next read (rule 1 counts this row as absorbed).
                $this->reconcileReceivable($current);

                return $attached;
            }
        );
    }

    /**
     * Takes back a credit a person attached to this receivable by mistake
     * — paymentFromCandidate()'s undo — under the same locks, in the same
     * order. Only a row ReceivableMovement::$detachable says so of
     * (isDetachable() and no receivable's communication on the credit).
     *
     * **The row is deleted, not turned into a zero-amount tombstone.** A
     * tombstone exists so the automatic pass does not put a removed
     * allocation straight back (rule 3); a credit carrying no receivable's
     * communication is one the pass can never match, so there is nothing
     * to guard against — and a tombstone would keep the credit off this
     * receivable's candidates for good, when the person may only have
     * picked the wrong one of two identical transfers. Deleted, the credit
     * is a candidate again, exactly as before it was attached.
     *
     * @return int the cents detached
     * @throws FinanceException
     */
    public function detachPayment(ExpectedReceivable $receivable, int $transactionId): int
    {
        return $this->receivableRepository->withReceivableLocked(
            $receivable->id,
            function () use ($receivable, $transactionId): int {
                if (!$this->transactionRepository->lockForUpdate($transactionId)) {
                    throw new FinanceException(self::MOVEMENT_GONE);
                }

                $current = $this->receivableRepository->findById($receivable->id, $this->currentReads());
                if ($current === null) {
                    throw new FinanceException("Cette créance n'existe pas.");
                }
                $credit = $this->transactionRepository->findById($transactionId);
                $pair = $this->allocationRepository->findPair($transactionId, $current->id, $this->currentReads());
                if ($credit === null || $pair === null || $credit->accountId !== $current->accountId
                    || !self::isDetachable($pair, $credit)
                ) {
                    throw new FinanceException("Ce virement n'est pas rapproché à la main de cette créance.");
                }
                if ($this->carriesAReceivableCommunication($credit)) {
                    throw new FinanceException(
                        'Ce virement porte la communication d\'une créance : il se rapproche tout seul et ne se '
                        . 'détache pas d\'ici.'
                    );
                }

                $this->allocationRepository->delete($pair->id);
                $this->recategorize([$credit->id]);
                $this->reconcileReceivable($current);

                return $pair->amountCents;
            }
        );
    }

    /**
     * Why a credit is not (any more) a candidate payment of this
     * receivable, as the French sentence the person reads — or null when
     * it is one. The single list of filters paymentCandidatesFor() applies
     * and paymentFromCandidate() applies again under its lock.
     *
     * @param ReceivableAllocation[] $allocations the credit's
     */
    private function paymentRefusal(
        Transaction $credit,
        ExpectedReceivable $receivable,
        int $amountCents,
        string $sinceDate,
        array $allocations
    ): ?string {
        if ($credit->accountId !== $receivable->accountId) {
            return "Ce virement n'est pas un mouvement du compte de cette créance.";
        }
        if ($credit->amount <= 0) {
            return "Ce mouvement est un débit : il ne peut pas régler une créance.";
        }
        if (self::toCents($credit->amount) !== $amountCents) {
            return sprintf("Ce virement n'est pas de %s €.", self::euros($amountCents));
        }
        if ($credit->transactionDate < $sinceDate) {
            return 'Ce virement est antérieur à la date à partir de laquelle un paiement est cherché.';
        }
        if ($credit->notAReceivableAt !== null) {
            return 'Un trésorier a indiqué que ce virement ne correspond à aucune créance.';
        }
        if (!self::isUnreconciledFor($allocations, $receivable->id)) {
            return 'Ce virement est déjà rapproché.';
        }
        if ($this->carriesAReceivableCommunication($credit)) {
            return "Ce virement porte la communication d'une créance : il se rapproche tout seul.";
        }

        return null;
    }

    /**
     * Whether an allocation is a person's attachment of a credit — the
     * kind detachPayment() takes back: manual, of a positive amount, on a
     * movement that came in. Whether the credit also carries no
     * receivable's communication is the other half, which needs a query.
     */
    private static function isDetachable(ReceivableAllocation $allocation, Transaction $transaction): bool
    {
        return $allocation->isManual() && $allocation->amountCents > 0 && $transaction->amount > 0;
    }

    /**
     * Whether a movement's text carries the communication of a receivable
     * — on any account, raised by any module. Such a credit is somebody's
     * payment the import recognises on its own (or reports on the wrong
     * account); it is never a candidate for a person to point at.
     */
    private function carriesAReceivableCommunication(Transaction $transaction): bool
    {
        foreach ($this->communicationsOf($transaction) as $communication) {
            if ($this->receivableRepository->findByCommunication($communication) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Moves a receivable's surplus onto another receivable of the same
     * household, in one gesture.
     *
     * This is often the right answer rather than a refund: a parent who
     * rounds 38,25 € up to 45 € means to pay, not to be sent 6,75 € back.
     *
     * The money never teleports. The surplus is, physically, the
     * unallocated remainder of the credits that named the first
     * receivable, so those credits are the ones allocated to the second —
     * oldest first, and never past what either side has left. Both
     * receivables must sit on the same account: transferUnderLocks()
     * refuses otherwise, and every step's allocateUnderLocks() checks the
     * movement's account against the receivable's.
     *
     * @throws FinanceException
     */
    public function transferOverpayment(
        int $fromReceivableId,
        int $toReceivableId,
        int $amountCents,
        Role $viewerRole,
        ?int $actorUserAccountId
    ): void {
        $from = $this->requireReceivable($fromReceivableId, $viewerRole);
        $to = $this->requireReceivable($toReceivableId, $viewerRole);

        if ($from->id === $to->id) {
            throw new FinanceException('Choisissez une autre créance que celle qui porte le trop-perçu.');
        }
        if ($amountCents <= 0) {
            throw new FinanceException('Le montant à imputer doit être positif.');
        }

        // Under both receivables' locks, in ascending id order, then each
        // movement's as it is drawn on (issue #1118): the surplus and what
        // the target still expects are read under them, and a refusal
        // half-way rolls back what was already moved.
        $this->receivableRepository->withReceivablesLocked(
            [$from->id, $to->id],
            function () use ($from, $to, $amountCents, $actorUserAccountId): void {
                $this->transferUnderLocks($from->id, $to->id, $amountCents, $actorUserAccountId);
            }
        );
    }

    /**
     * transferOverpayment()'s work, while the caller holds both
     * receivables' locks.
     *
     * @throws FinanceException
     */
    private function transferUnderLocks(int $fromId, int $toId, int $amountCents, ?int $actorUserAccountId): void
    {
        $from = $this->receivableRepository->findById($fromId, $this->currentReads());
        $to = $this->receivableRepository->findById($toId, $this->currentReads());
        if ($from === null || $to === null) {
            throw new FinanceException("Cette créance n'existe pas.");
        }
        if ($from->accountId !== $to->accountId) {
            throw new FinanceException(
                "Ces deux créances ne sont pas sur le même compte : un trop-perçu ne s'impute qu'à une créance "
                . 'du même compte.'
            );
        }

        $fromSettlement = $this->settlementFor($from);
        $surplus = $fromSettlement->amountOverpaidCents;
        if ($amountCents > $surplus) {
            throw new FinanceException(sprintf('Le trop-perçu de cette créance est de %s €.', self::euros($surplus)));
        }
        // What arrived on a purged movement lies on no movement any more,
        // and a transfer draws on the movements (issue #1442): refused up
        // front, with the reason, rather than half-way through the loop.
        $transferable = $fromSettlement->transferableSurplusCents();
        if ($amountCents > $transferable) {
            throw new FinanceException(sprintf(
                'Seuls %s € de ce trop-perçu peuvent être imputés sur une autre créance : le reste est arrivé sur '
                . 'des mouvements supprimés par la purge automatique. Il peut encore être remboursé.',
                self::euros($transferable)
            ));
        }

        $target = $this->settlementFor($to)->amountRemainingCents();
        if ($amountCents > $target) {
            throw new FinanceException(sprintf("Cette créance n'attend plus que %s €.", self::euros($target)));
        }

        $digits = self::digitsOnly($from->communication);
        $left = $amountCents;

        foreach ($this->transactionRepository->findByAccountId($from->accountId) as $transaction) {
            if ($left <= 0) {
                break;
            }
            if ($transaction->amount <= 0 || !in_array($digits, $this->communicationsOf($transaction), true)) {
                continue;
            }

            if (!$this->transactionRepository->lockForUpdate($transaction->id)) {
                continue; // purged meanwhile: nothing left on it to draw
            }
            // A movement too old to name the source carries none of its
            // surplus (issue #2019), so none is drawn from it.
            if ($from->findsTooOld($transaction->transactionDate)
                && $this->allocationRepository->findPair($transaction->id, $from->id, $this->currentReads()) === null
            ) {
                continue;
            }
            $available = $this->unallocatedCentsOf($transaction, $this->currentReads());
            if ($available <= 0) {
                continue;
            }

            $existing = $this->allocationRepository->findPair($transaction->id, $to->id, $this->currentReads());
            $share = min($available, $left);
            $this->allocateUnderLocks(
                $transaction->id,
                $to->id,
                ($existing !== null ? max(0, $existing->amountCents) : 0) + $share,
                $actorUserAccountId
            );
            $left -= $share;
        }

        if ($left > 0) {
            // Nothing was left lying on a movement that names this
            // receivable — the surplus the screen showed came from
            // somewhere this gesture cannot reach. Thrown inside the
            // transaction, so nothing of it stays.
            throw new FinanceException("Le trop-perçu n'a pas pu être imputé en entier : rapprochez le mouvement à la "
                . "main.");
        }
    }

    /**
     * Abandons a receivable: a dispense, a goodwill gesture, an invoicing
     * mistake. It stops being expected and **nothing enters the account**
     * — which is the whole reason this is not expressed as a payment.
     *
     * @throws FinanceException
     */
    /**
     * Where a receivable came from, once its own visibility is settled.
     *
     * Exposed so a caller can refuse a receivable that does not belong to
     * the thing its URL names, without ever learning of one it may not see:
     * the visibility predicate runs first, and an invisible receivable is
     * reported as absent here exactly as it is everywhere else. The caller
     * gets the source and decides — this service knows nothing of campaigns
     * and is not about to (issue #582).
     *
     * @return array{0: string, 1: int} the source module, then its reference
     * @throws FinanceException
     */
    public function sourceOfReceivable(int $receivableId, Role $viewerRole): array
    {
        $receivable = $this->requireReceivable($receivableId, $viewerRole);

        return [$receivable->sourceModule, $receivable->sourceReferenceId];
    }

    public function waive(int $receivableId, Role $viewerRole, ?int $actorUserAccountId): void
    {
        $receivable = $this->requireReceivable($receivableId, $viewerRole);

        $this->receivableRepository->setWaived($receivable->id, date('Y-m-d H:i:s'), $actorUserAccountId);
    }

    /**
     * @throws FinanceException
     */
    public function cancelWaiver(int $receivableId, Role $viewerRole): void
    {
        $receivable = $this->requireReceivable($receivableId, $viewerRole);

        $this->receivableRepository->setWaived($receivable->id, null, null);
    }

    /**
     * "This surplus is owed back." The one human decision in the
     * overpayment cycle — an unallocated remainder is neutral until
     * somebody says otherwise, because it may just as well be a payment
     * for something not invoiced yet.
     *
     * @throws FinanceException
     */
    public function requestRefund(int $receivableId, Role $viewerRole, ?int $actorUserAccountId): void
    {
        $receivable = $this->requireReceivable($receivableId, $viewerRole);

        if ($this->settlementFor($receivable)->amountOverpaidCents <= 0) {
            throw new FinanceException("Cette créance ne porte aucun trop-perçu à rembourser.");
        }

        $this->receivableRepository->setRefundRequested($receivable->id, date('Y-m-d H:i:s'), $actorUserAccountId);
    }

    /**
     * @throws FinanceException
     */
    public function cancelRefundRequest(int $receivableId, Role $viewerRole): void
    {
        $receivable = $this->requireReceivable($receivableId, $viewerRole);

        $this->receivableRepository->setRefundRequested($receivable->id, null, null);
    }

    /**
     * Keeps what a purge froze on each receivable (issue #1442) split the
     * way the automatic pass would split it if the movements were still
     * there: absorbed up to what is due, the rest a surplus. A receivable
     * whose amount is raised after its payment was purged absorbs the
     * frozen surplus — exactly as a live credit's remainder would be
     * absorbed — and one lowered again gives it back; what went back to
     * the payer (`purged_refunded_cents`) is never touched. The frozen
     * money is the oldest the receivable ever received, so it is absorbed
     * first; the pass then fills what is left from the live credits.
     *
     * Decided on the snapshot, written under the receivable's lock after
     * reading it again; a receivable already split right writes and locks
     * nothing, which keeps a page read cheap. Returns the receivables,
     * those rewritten read back.
     *
     * @param ExpectedReceivable[] $receivables
     * @return ExpectedReceivable[]
     */
    private function absorbFrozenSurplus(array $receivables): array
    {
        $frozen = array_filter(
            $receivables,
            static fn(ExpectedReceivable $receivable): bool
                => $receivable->purgedAllocatedCents + $receivable->purgedSurplusCents > 0
        );
        if ($frozen === []) {
            return $receivables;
        }
        // The people's rows, read for the whole set in one query: the
        // frozen money is absorbed around them (frozenSplit()).
        $allocationsByReceivable = $this->allocationRepository->findByReceivableIds(
            array_map(static fn(ExpectedReceivable $receivable): int => $receivable->id, array_values($frozen))
        );
        $toRewrite = array_filter(
            $frozen,
            static fn(ExpectedReceivable $receivable): bool => self::frozenSplit(
                $receivable,
                self::manualCents($allocationsByReceivable[$receivable->id] ?? [])
            ) !== $receivable->purgedAllocatedCents
        );
        // One lock at a time, in ascending id order like every other
        // gesture taking several (issue #1118).
        uasort($toRewrite, static fn(ExpectedReceivable $a, ExpectedReceivable $b): int => $a->id <=> $b->id);
        foreach ($toRewrite as $key => $receivable) {
            $current = $this->receivableRepository->withReceivableLocked(
                $receivable->id,
                function () use ($receivable): ?ExpectedReceivable {
                    $locked = $this->receivableRepository->findById($receivable->id, $this->currentReads());
                    if ($locked === null) {
                        return null;
                    }
                    $absorbed = self::frozenSplit($locked, self::manualCents(
                        $this->allocationRepository->findByReceivableId($locked->id, $this->currentReads())
                    ));
                    if ($absorbed !== $locked->purgedAllocatedCents) {
                        $this->receivableRepository->setPurgedSplit(
                            $locked->id,
                            $absorbed,
                            $locked->purgedAllocatedCents + $locked->purgedSurplusCents - $absorbed
                        );
                    }

                    return $this->receivableRepository->findById($receivable->id, $this->currentReads());
                }
            );
            if ($current !== null) {
                $receivables[$key] = $current;
            }
        }

        return $receivables;
    }

    /**
     * What of a receivable's frozen money it absorbs: what it absorbed, plus
     * the frozen surplus LESS the frozen refunds — money that went back to
     * the payer pays nothing — and less the part held by a person's own
     * attachment (`purged_held_surplus_cents`: the pass never revises a
     * person's row, so it was never going to absorb that remainder), up to
     * what is due LESS what a person's live rows already settle — rows the
     * pass never moves, so the frozen money fits around them, never past
     * them; the automatic rows fit around the frozen money in turn, since
     * reconcile() runs after and counts it as taken. Stable under its own rewrite: once absorbed, the surplus
     * left is the refunds plus the held part, so a second pass computes the
     * same split, and lowering the amount gives back exactly what raising
     * it absorbed.
     */
    private static function frozenSplit(ExpectedReceivable $receivable, int $liveManualCents): int
    {
        return min(
            $receivable->purgedAllocatedCents + max(
                0,
                $receivable->purgedSurplusCents - $receivable->purgedHeldSurplusCents - $receivable->purgedRefundedCents
            ),
            max(0, $receivable->amountDueCents - $liveManualCents)
        );
    }

    /**
     * What a person's live rows settle on a receivable: an attachment by
     * hand, a split, a surplus transferred in. The pass never revises
     * them, so the frozen money is absorbed around them; the automatic
     * rows are the pass's own, and it fits them around the frozen money
     * itself (reconcile() counts the frozen absorbed share as already
     * taken).
     *
     * @param ReceivableAllocation[] $allocations
     */
    private static function manualCents(array $allocations): int
    {
        $total = 0;
        foreach ($allocations as $allocation) {
            if ($allocation->isManual() && $allocation->amountCents > 0) {
                $total += $allocation->amountCents;
            }
        }

        return $total;
    }

    /**
     * What one account's movements of one fiscal year contribute to each
     * receivable, frozen by Task\PurgeOldMovementsHandler before it deletes
     * them (issue #1442): the settling share of their allocations, what
     * arrived on those credits naming the receivable that it did not
     * absorb, and the refunded share — the three quantities a settlement
     * is computed from. The surplus lives on the movement rather than in
     * an allocation, so it is measured here exactly as settlementsFor()
     * scans it: a credit naming several receivables of the account is
     * nobody's surplus, and a person's « pays nothing here » rules the
     * credit out for that receivable. Freezing the refunds without the
     * surplus they gave back would understate every surplus read
     * afterwards by exactly those refunds.
     *
     * Reads only; the caller writes, in the transaction that deletes.
     *
     * The surplus goes only to $lockedReceivableIds — the receivables the
     * purge holds. One created since names nobody the purge saw: when the
     * lock was taken, the credit's remainder named no receivable it could
     * be frozen on, so it counted for nobody, as it did then. Its
     * allocations, if any, are still returned, so the caller can see one
     * it must not lose.
     *
     * @param list<int> $lockedReceivableIds
     * `held` is the part of `surplus` lying on credits a person attached
     * to the receivable by hand, which the pass never absorbs.
     *
     * `unvouched` is the part of `allocated` attached by hand without a
     * treasurer's rights (issue #2018).
     *
     * @return array<int, array{allocated: int, surplus: int, refunded: int, held: int, unvouched: int}>
     */
    public function sharesToFreeze(int $accountId, string $periodEnd, array $lockedReceivableIds): array
    {
        $locked = array_flip($lockedReceivableIds);
        $shares = [];
        $sharesOnYear = $this->allocationRepository->sharesOnPurgeable($accountId, $periodEnd);
        foreach ($sharesOnYear as $receivableId => $share) {
            $shares[$receivableId] = [
                'allocated' => $share['allocated'],
                'surplus' => 0,
                'refunded' => $share['refunded'],
                'held' => 0,
                'unvouched' => $share['unvouched'],
            ];
        }

        $purged = array_flip($this->transactionRepository->findPurgeableIds($accountId, $periodEnd));
        $credits = array_values(array_filter(
            $this->transactionRepository->findByAccountId($accountId),
            static fn(Transaction $transaction): bool => isset($purged[$transaction->id]) && $transaction->amount > 0
        ));
        if ($credits === []) {
            return $shares;
        }

        /** @var array<string, list<int>> $receivablesByDigits */
        $receivablesByDigits = [];
        // The account's communications as the lock found them: a receivable
        // created since is not a second claimant on a credit either.
        $accountCommunications = [];
        $lockedById = [];
        foreach ($this->receivableRepository->findByAccountId($accountId) as $receivable) {
            if (isset($locked[$receivable->id])) {
                $lockedById[$receivable->id] = $receivable;
                $digits = self::digitsOnly($receivable->communication);
                $receivablesByDigits[$digits][] = $receivable->id;
                $accountCommunications[$digits] = true;
            }
        }
        $allocationsByTransaction = $this->allocationRepository->findByTransactionIds(
            array_map(static fn(Transaction $transaction): int => $transaction->id, $credits)
        );

        foreach ($credits as $credit) {
            $communications = $this->communicationsOf($credit);
            if (self::countNamed($communications, $accountCommunications) > 1) {
                continue;
            }
            $used = 0;
            $pairs = [];
            foreach ($allocationsByTransaction[$credit->id] ?? [] as $allocation) {
                $pairs[$allocation->receivableId] = $allocation;
                if ($allocation->amountCents > 0) {
                    $used += $allocation->amountCents;
                }
            }
            $left = self::toCents($credit->amount) - $used;
            if ($left === 0) {
                continue;
            }
            foreach (array_unique($communications) as $communication) {
                foreach ($receivablesByDigits[$communication] ?? [] as $receivableId) {
                    $pair = $pairs[$receivableId] ?? null;
                    if ($pair !== null && $pair->isManual() && $pair->amountCents <= 0) {
                        continue;
                    }
                    // Never frozen as surplus for a receivable it was too
                    // old to name (issue #2019): the absorption of frozen
                    // surplus would settle that receivable after all.
                    if ($pair === null && $lockedById[$receivableId]->findsTooOld($credit->transactionDate)) {
                        continue;
                    }
                    $shares[$receivableId] ??= [
                        'allocated' => 0, 'surplus' => 0, 'refunded' => 0, 'held' => 0, 'unvouched' => 0,
                    ];
                    $shares[$receivableId]['surplus'] += $left;
                    // A person attached part of this credit by hand: the
                    // live pass never revises their row, so it was never
                    // going to absorb the rest — it is surplus as the live
                    // reading shows it, but held out of any absorption.
                    if ($pair !== null && $pair->isManual()) {
                        $shares[$receivableId]['held'] += $left;
                    }
                }
            }
        }
        ksort($shares);

        return $shares;
    }

    // ── reading ─────────────────────────────────────────────────────────

    public function settlementFor(ExpectedReceivable $receivable): ReceivableSettlement
    {
        return $this->settlementsFor([$receivable])[$receivable->id];
    }

    /**
     * Settlements for many receivables at once, keyed by receivable id.
     *
     * Batched deliberately: a campaign screen holds a few hundred lines,
     * and asking one at a time re-read and re-decrypted every movement on
     * the account once per line — the same trap
     * ExpectedReceivableService::getReceivableStatuses() was written to
     * avoid.
     *
     * @param ExpectedReceivable[] $receivables
     * @return array<int, ReceivableSettlement>
     */
    /**
     * The settlements as the STORED allocations alone tell them — one
     * query, no account-history scan, no writes. Authoritative for what
     * the home payment band reads: amountAllocated, amountRemaining,
     * amountRefunded, and the status (waived/unpaid/partial/paid) —
     * statusFor() derives entirely from stored allocations.
     * amountDesignated is reported as the allocated floor (the
     * arrived-but-unabsorbed share needs the credit scan settlementsFor()
     * pays for), so overpaid/refundState may under-report; a surface that
     * shows those must use settlementsFor() or refreshAndSettle().
     *
     * @param ExpectedReceivable[] $receivables
     * @return array<int, ReceivableSettlement>
     */
    public function storedSettlementsFor(array $receivables): array
    {
        if ($receivables === []) {
            return [];
        }

        $allocationsByReceivable = $this->allocationRepository->findByReceivableIds(
            array_map(static fn(ExpectedReceivable $receivable): int => $receivable->id, $receivables)
        );

        $settlements = [];
        foreach ($receivables as $receivable) {
            // Frozen by the purge of the movements that carried them (issue
            // #1442), then what is still on file.
            $allocated = $receivable->purgedAllocatedCents;
            $refunded = $receivable->purgedRefundedCents;
            foreach ($allocationsByReceivable[$receivable->id] ?? [] as $allocation) {
                if ($allocation->amountCents > 0) {
                    $allocated += $allocation->amountCents;
                } elseif ($allocation->amountCents < 0) {
                    $refunded += -$allocation->amountCents;
                }
            }

            // The frozen surplus is exact, not a scan: what purged credits
            // naming it left unabsorbed — so the refunds frozen with it
            // are measured against the surplus they gave back.
            $designated = $allocated + $receivable->purgedSurplusCents;
            $grossOverpaid = self::grossOverpaid($receivable, $designated);

            $settlements[$receivable->id] = new ReceivableSettlement(
                receivableId: $receivable->id,
                amountDueCents: $receivable->amountDueCents,
                amountAllocatedCents: $allocated,
                amountDesignatedCents: $designated,
                amountRefundedCents: $refunded,
                amountOverpaidCents: max(0, $grossOverpaid - $refunded),
                status: $this->statusFor($receivable, $allocated),
                refundState: $this->refundStateFor($receivable, $grossOverpaid, $refunded),
                frozenSurplusCents: max(0, $receivable->purgedSurplusCents - $receivable->purgedRefundedCents)
            );
        }

        return $settlements;
    }

    /**
     * What this account is still waiting for, in cents: the remainder of
     * every unpaid or partly paid receivable booked against it — never
     * the amounts first asked, and nothing for a paid or waived one. The
     * dashboard's « Paiements encore attendus » (issue #838).
     *
     * Reads the allocations as they stand: the dashboard calls it right
     * after the reconciliation pass it already triggers.
     */
    public function amountStillExpectedCents(int $accountId): int
    {
        $total = 0;
        foreach ($this->settlementsFor($this->receivableRepository->findByAccountId($accountId)) as $settlement) {
            if (in_array(
                $settlement->status,
                [ReceivableSettlement::STATUS_UNPAID, ReceivableSettlement::STATUS_PARTIAL],
                true
            )) {
                $total += $settlement->amountRemainingCents();
            }
        }

        return $total;
    }

    /**
     * The full settlement picture — stored allocations PLUS the credit
     * scan that finds arrived-but-unabsorbed designated money, which
     * storedSettlementsFor() deliberately skips.
     *
     * @param ExpectedReceivable[] $receivables
     * @return array<int, ReceivableSettlement>
     */
    public function settlementsFor(array $receivables): array
    {
        if ($receivables === []) {
            return [];
        }

        $allocationsByReceivable = $this->allocationRepository->findByReceivableIds(
            array_map(static fn(ExpectedReceivable $receivable): int => $receivable->id, $receivables)
        );

        // Credits per account, loaded once, plus what each of them has
        // already given away — the basis for "what arrived designating
        // this receivable that it could not absorb".
        $transactionsByAccount = [];
        // Which digit runs name a receivable on each account: only those
        // make a movement "several receivables'" (countNamed()).
        $accountCommunications = [];
        foreach ($receivables as $receivable) {
            if (!isset($transactionsByAccount[$receivable->accountId])) {
                $transactionsByAccount[$receivable->accountId] =
                    $this->transactionRepository->findByAccountId($receivable->accountId);
                $accountCommunications[$receivable->accountId] =
                    $this->receivableRepository->findCommunicationDigitsByAccountId($receivable->accountId);
            }
        }

        $creditIds = [];
        $communicationsByTransaction = [];
        foreach ($transactionsByAccount as $transactions) {
            foreach ($transactions as $transaction) {
                if ($transaction->amount <= 0 || isset($communicationsByTransaction[$transaction->id])) {
                    continue;
                }
                $creditIds[] = $transaction->id;
                $communicationsByTransaction[$transaction->id] = $this->communicationsOf($transaction);
            }
        }

        $usedByTransaction = array_fill_keys($creditIds, 0);
        foreach ($this->allocationRepository->findByTransactionIds($creditIds) as $transactionId => $allocations) {
            foreach ($allocations as $allocation) {
                if ($allocation->amountCents > 0) {
                    $usedByTransaction[$transactionId] += $allocation->amountCents;
                }
            }
        }

        $settlements = [];
        foreach ($receivables as $receivable) {
            $allocations = $allocationsByReceivable[$receivable->id] ?? [];

            // Frozen by the purge of the movements that carried them (issue
            // #1442), then what is still on file.
            $allocated = $receivable->purgedAllocatedCents;
            $refunded = $receivable->purgedRefundedCents;
            /** @var array<int, ReceivableAllocation> $byTransaction */
            $byTransaction = [];
            foreach ($allocations as $allocation) {
                $byTransaction[$allocation->transactionId] = $allocation;
                if ($allocation->amountCents > 0) {
                    $allocated += $allocation->amountCents;
                } elseif ($allocation->amountCents < 0) {
                    $refunded += -$allocation->amountCents;
                }
            }

            // What purged credits naming it left unabsorbed (issue #1442):
            // the scan below can no longer see them, and the refunds
            // frozen with them were paid out of that surplus.
            $designated = $allocated + $receivable->purgedSurplusCents;
            $digits = self::digitsOnly($receivable->communication);
            foreach ($transactionsByAccount[$receivable->accountId] ?? [] as $transaction) {
                if ($transaction->amount <= 0) {
                    continue;
                }
                if (!in_array($digits, $communicationsByTransaction[$transaction->id] ?? [], true)) {
                    continue;
                }
                // A movement a treasurer has already spoken about — by
                // attaching a share of it, or by saying it pays nothing
                // here — has had its say. Only the part still lying
                // unattached on a movement that names this receivable
                // counts as arrived-and-unabsorbed. The pass's own share
                // brought to 0 is not a treasurer speaking: a receivable
                // lowered to 0 after a payment keeps it all as surplus.
                $pair = $byTransaction[$transaction->id] ?? null;
                if ($pair !== null && $pair->isManual() && $pair->amountCents <= 0) {
                    continue;
                }
                // Too old to name it (issue #2019): not arrived for it.
                if ($pair === null && $receivable->findsTooOld($transaction->transactionDate)) {
                    continue;
                }
                // The rest of a movement naming several receivables of its account is
                // nobody's in particular: it stays out of every surplus
                // (and so out of every automatic or proposed refund).
                if (self::countNamed(
                    $communicationsByTransaction[$transaction->id],
                    $accountCommunications[$receivable->accountId]
                ) > 1) {
                    continue;
                }
                $designated += self::toCents($transaction->amount) - ($usedByTransaction[$transaction->id] ?? 0);
            }

            $grossOverpaid = self::grossOverpaid($receivable, $designated);
            $overpaid = max(0, $grossOverpaid - $refunded);

            $settlements[$receivable->id] = new ReceivableSettlement(
                receivableId: $receivable->id,
                amountDueCents: $receivable->amountDueCents,
                amountAllocatedCents: $allocated,
                amountDesignatedCents: $designated,
                amountRefundedCents: $refunded,
                amountOverpaidCents: $overpaid,
                status: $this->statusFor($receivable, $allocated),
                refundState: $this->refundStateFor($receivable, $grossOverpaid, $refunded),
                frozenSurplusCents: max(0, $receivable->purgedSurplusCents - $receivable->purgedRefundedCents)
            );
        }

        return $settlements;
    }

    /**
     * The allocations against one receivable, newest last — the "detail
     * of the instalments" a trop-perçu has to show, and the audit trail
     * behind a status nobody typed.
     *
     * @return ReceivableAllocation[]
     */
    public function allocationsFor(int $receivableId): array
    {
        return $this->allocationRepository->findByReceivableId($receivableId);
    }

    /**
     * The movements that pay or refund one receivable, oldest first, each
     * with this receivable's share only — what the module that raised it
     * shows its payer (Api\ExpectedReceivableInterface::
     * getReceivableMovements()). A zero-amount allocation is a person
     * saying the movement pays nothing here, so it is not one of them.
     *
     * What movements since purged had absorbed and refunded (issue #1442)
     * comes first — the oldest money there is — as one entry each, flagged
     * `purged`: the purge deleted exactly the rows this list would show,
     * while amountAllocated and amountDesignated still count them, and a
     * consumer adding up the shares against what arrived (rental's
     * « Reçu au-delà du montant attendu ») must come to the same figures
     * as before the purge.
     *
     * Reads what is written and writes nothing.
     *
     * @return list<ReceivableMovement>
     */
    public function movementsFor(ExpectedReceivable $receivable): array
    {
        $allocations = array_filter(
            $this->allocationRepository->findByReceivableId($receivable->id),
            static fn(ReceivableAllocation $allocation): bool => $allocation->amountCents !== 0
        );
        $byTransaction = [];
        foreach ($allocations as $allocation) {
            $byTransaction[$allocation->transactionId] = $allocation;
        }

        $transactions = $this->transactionRepository->findByIds(array_keys($byTransaction));
        usort(
            $transactions,
            static fn(Transaction $a, Transaction $b): int
                => [$a->transactionDate, $a->id] <=> [$b->transactionDate, $b->id]
        );

        $movements = [];
        if ($receivable->purgedAllocatedCents > 0) {
            $movements[] = self::purgedEntry($receivable->purgedAllocatedCents);
        }
        if ($receivable->purgedRefundedCents > 0) {
            $movements[] = self::purgedEntry(-$receivable->purgedRefundedCents);
        }
        foreach ($transactions as $transaction) {
            // Never across two accounts (an allocation cannot be written
            // so), and checked rather than assumed: this list is handed to
            // another module.
            if ($transaction->accountId !== $receivable->accountId) {
                continue;
            }
            $allocation = $byTransaction[$transaction->id];
            $movements[] = new ReceivableMovement(
                date: $transaction->transactionDate,
                label: $transaction->label,
                counterpartyName: $transaction->counterpartyName,
                amountCents: $allocation->amountCents,
                automatic: !$allocation->isManual(),
                transactionId: $transaction->id,
                reconciledAt: $allocation->isManual() ? $allocation->createdAt : null,
                reconciledBy: $allocation->isManual() ? $allocation->createdBy : null,
                detachable: self::isDetachable($allocation, $transaction)
                    && !$this->carriesAReceivableCommunication($transaction)
            );
        }

        return $movements;
    }

    /** What purged movements paid (positive) or refunded (negative), as one entry. */
    private static function purgedEntry(int $amountCents): ReceivableMovement
    {
        return new ReceivableMovement(
            date: '',
            label: '',
            counterpartyName: null,
            amountCents: $amountCents,
            automatic: true,
            purged: true
        );
    }

    /**
     * What is left unattached on a movement. Neutral by nature: a
     * remainder is not a trop-perçu until a human says the money is owed
     * back — it may simply be a payment for something not invoiced yet.
     */
    public function unallocatedCentsOf(Transaction $transaction, bool $current = false): int
    {
        $used = 0;
        foreach ($this->allocationRepository->findByTransactionId($transaction->id, $current) as $allocation) {
            if ($allocation->amountCents > 0) {
                $used += $allocation->amountCents;
            }
        }

        return max(0, self::toCents($transaction->amount) - $used);
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * @return array{Transaction, ExpectedReceivable}
     * @throws FinanceException
     */
    private function requirePair(int $transactionId, int $receivableId, Role $viewerRole): array
    {
        $receivable = $this->requireReceivable($receivableId, $viewerRole);

        $transaction = $this->transactionRepository->findById($transactionId);
        if ($transaction === null) {
            throw new FinanceException("Ce mouvement n'existe pas.");
        }

        // The invariant, enforced rather than documented: an allocation
        // never joins two accounts. Without this check the "wrong
        // account" case could be closed by imputing at a distance, and
        // the receiving section's books would say it collected money it
        // never saw.
        if ($transaction->accountId !== $receivable->accountId) {
            throw new FinanceException(
                "Ce mouvement et cette créance ne sont pas sur le même compte. L'argent doit d'abord être "
                . 'viré sur le bon compte : rien ne s\'impute à distance.'
            );
        }

        return [$transaction, $receivable];
    }

    /**
     * @throws FinanceException
     */
    private function requireReceivable(int $receivableId, Role $viewerRole): ExpectedReceivable
    {
        $receivable = $this->receivableRepository->findById($receivableId);
        if ($receivable === null) {
            throw new FinanceException("Cette créance n'existe pas.");
        }

        // Same predicate as every other finance page (Service\
        // AccountVisibility): section treasurers are partitioned here as
        // everywhere else, or the partition leaks through this door.
        if (!$this->accountVisibility->isVisibleTo(
            $this->accountRepository->findById($receivable->accountId),
            $viewerRole
        )) {
            throw new FinanceException("Cette créance n'existe pas.");
        }

        return $receivable;
    }

    /**
     * Whether the reads taken under the locks must be locking reads
     * (issue #1118): only when the transaction they run in was opened by
     * somebody else, at REPEATABLE READ, whose snapshot a lock does not
     * refresh. The transactions the locks open themselves read what is
     * committed, and need no more.
     */
    private function currentReads(): bool
    {
        return !$this->receivableRepository->seesCommittedWrites();
    }

    /**
     * What the receivable has absorbed: its settling allocations, plus what
     * allocations purged with their movement had settled (issue #1442).
     */
    private function allocatedCents(ExpectedReceivable $receivable, bool $current = false): int
    {
        $total = $receivable->purgedAllocatedCents;
        foreach ($this->allocationRepository->findByReceivableId($receivable->id, $current) as $allocation) {
            if ($allocation->amountCents > 0) {
                $total += $allocation->amountCents;
            }
        }

        return $total;
    }

    private function usedCents(int $transactionId, bool $current = false): int
    {
        $total = 0;
        foreach ($this->allocationRepository->findByTransactionId($transactionId, $current) as $allocation) {
            if ($allocation->amountCents > 0) {
                $total += $allocation->amountCents;
            }
        }

        return $total;
    }

    /**
     * What arrived beyond what is due, before any refund — never less than
     * the frozen refunds still covered by frozen surplus (issue #1442). A
     * raised amount absorbs the frozen surplus only down to the frozen
     * refunds, so the refunds stay refunded against what is left of it
     * rather than against a surplus the raise made disappear. Before any
     * raise this changes nothing: a refund is capped at the surplus when
     * written, and a purge moves neither what arrived nor what is due.
     * Without a purge both frozen amounts are 0.
     */
    private static function grossOverpaid(ExpectedReceivable $receivable, int $designatedCents): int
    {
        return max(
            0,
            $designatedCents - $receivable->amountDueCents,
            min($receivable->purgedSurplusCents, $receivable->purgedRefundedCents)
        );
    }

    /**
     * @return ReceivableSettlement::STATUS_*
     */
    private function statusFor(ExpectedReceivable $receivable, int $allocatedCents): string
    {
        if ($receivable->isWaived()) {
            return ReceivableSettlement::STATUS_WAIVED;
        }
        // Nothing is expected any more — an order corrected down to zero
        // (issue #1525) keeps its receivable, so a transfer still on its
        // way is matched and reads as a trop-perçu. It owes nothing, and
        // reading « Non payé » would put it on every unpaid list.
        if ($receivable->amountDueCents <= 0) {
            return ReceivableSettlement::STATUS_PAID;
        }
        if ($allocatedCents <= 0) {
            return ReceivableSettlement::STATUS_UNPAID;
        }
        if ($allocatedCents >= $receivable->amountDueCents) {
            return ReceivableSettlement::STATUS_PAID;
        }

        return ReceivableSettlement::STATUS_PARTIAL;
    }

    /**
     * @return ReceivableSettlement::REFUND_*
     */
    private function refundStateFor(ExpectedReceivable $receivable, int $grossOverpaidCents, int $refundedCents): string
    {
        if ($grossOverpaidCents <= 0) {
            return ReceivableSettlement::REFUND_NONE;
        }
        if ($refundedCents >= $grossOverpaidCents) {
            return ReceivableSettlement::REFUND_DONE;
        }
        if ($receivable->isRefundRequested()) {
            return ReceivableSettlement::REFUND_REQUESTED;
        }

        return ReceivableSettlement::REFUND_OPEN;
    }

    /**
     * Every structured communication a movement's free text spells out,
     * across its three free-text fields — matched field by field, never
     * on a concatenation, so a communication cannot be assembled across a
     * boundary where it appears in neither. The structured communication a
     * format carries in a field of its own (CODA) is read first.
     *
     * @return list<string>
     */
    private function communicationsOf(Transaction $transaction): array
    {
        $found = [];
        $fields = [
            $transaction->structuredCommunication,
            $transaction->label,
            $transaction->comment,
            $transaction->extraDetails,
        ];
        foreach ($fields as $field) {
            if ($field === null) {
                continue;
            }
            foreach (StructuredCommunicationService::extract($field) as $communication) {
                if (!in_array($communication, $found, true)) {
                    $found[] = $communication;
                }
            }
        }

        return $found;
    }

    private static function digitsOnly(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    private static function toCents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    private static function euros(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ');
    }
}
