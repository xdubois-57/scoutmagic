<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Service\DateInput;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\BalanceCheckpoint;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;

/**
 * Balance-at-date computation — starts from the closest known checkpoint
 * at or before the requested date (schema.sql's comment on
 * finance_balance_checkpoints explains why: summing every transaction
 * since account creation every time would get slower and slower as an
 * account ages) and adds every transaction strictly after that
 * checkpoint's date, up to and including the requested date. A
 * checkpoint's own balance is assumed to already reflect everything up
 * to and including its own checkpoint_date (typically the bank's own
 * reported closing balance for that day).
 *
 * Before the account's first checkpoint the balance is counted backwards
 * from it (issue #2113): that checkpoint minus the movements between. A
 * statement older than the one that carried the balance is imported after
 * it, and the days it covers are then as known as any other. Never further
 * back than the oldest movement: before it nothing is on record.
 */
class BalanceService
{
    /**
     * Movements are memoized per account for this instance's lifetime
     * (see $movementsSinceCache below) — a holder that WRITES to
     * finance_transactions between reads must call forgetAccount() after
     * the write, or the next read answers from before it.
     */
    public function __construct(
        private BalanceCheckpointRepository $checkpointRepository,
        private TransactionRepository $transactionRepository
    ) {
    }

    /**
     * The widest movement window already read per account, for the
     * lifetime of this instance. The dashboard asks three balance
     * questions per view (today's balance, the 18-month low, the
     * evolution chart) and each used to re-read the same rows; the first
     * wide read now serves the narrower ones. Movements never change
     * inside a request that only reads balances, so the memo cannot go
     * stale where it is used.
     *
     * @var array<int, array{from: string, movements: Transaction[]}>
     */
    private array $movementsSinceCache = [];

    /**
     * Drops the memoized movements for one account — for the rare holder
     * that deletes/creates movements between balance reads
     * (Task\PurgeOldMovementsHandler purging several fiscal years of one
     * account in a run).
     */
    public function forgetAccount(int $accountId): void
    {
        unset($this->movementsSinceCache[$accountId]);
    }

    /**
     * findByAccountAfterDate() through the per-account memo: a window the
     * cache already covers is answered by filtering (order preserved — the
     * repository sorts ascending); a wider one replaces the cache.
     *
     * @return Transaction[]
     */
    private function movementsAfter(int $accountId, string $afterDate): array
    {
        $cached = $this->movementsSinceCache[$accountId] ?? null;
        if ($cached !== null && $cached['from'] <= $afterDate) {
            return array_values(array_filter(
                $cached['movements'],
                static fn(Transaction $transaction): bool => $transaction->transactionDate > $afterDate
            ));
        }

        $movements = $this->transactionRepository->findByAccountAfterDate($accountId, $afterDate);
        $this->movementsSinceCache[$accountId] = ['from' => $afterDate, 'movements' => $movements];

        return $movements;
    }

    /**
     * Null when nothing on record says it: no checkpoint at all, or a date
     * before both the first checkpoint and the oldest movement.
     */
    public function getBalanceAt(Account $account, \DateTimeInterface $date): ?float
    {
        $balance = $this->getBalanceFromCheckpoint($account, $date);
        if ($balance !== null) {
            return $balance;
        }

        $dateStr = $date->format('Y-m-d');
        $first = $this->firstCheckpoint($this->checkpointRepository->findByAccountId($account->id));
        if ($first === null || !$this->hasMovementUpTo($account->id, $dateStr)) {
            return null;
        }

        $between = 0.0;
        foreach ($this->movementsAfter($account->id, $dateStr) as $transaction) {
            if ($transaction->transactionDate <= $first->checkpointDate) {
                $between += $transaction->amount;
            }
        }

        return round($first->balance - $between, 2);
    }

    /**
     * The balance at $date from a checkpoint at or before it, null when
     * there is none — the only answer Task\PurgeOldMovementsHandler may
     * write down as a checkpoint: one counted backwards from a typed balance
     * would freeze what a later correction of that balance should move.
     */
    public function getBalanceFromCheckpoint(Account $account, \DateTimeInterface $date): ?float
    {
        $dateStr = $date->format('Y-m-d');
        $checkpoint = $this->checkpointRepository->findClosestBefore($account->id, $dateStr);
        if ($checkpoint === null) {
            return null;
        }

        $balance = $checkpoint->balance;
        foreach ($this->movementsAfter($account->id, $checkpoint->checkpointDate) as $transaction) {
            if ($transaction->transactionDate > $dateStr) {
                continue;
            }
            $balance += $transaction->amount;
        }

        return $balance;
    }

    /**
     * The one that speaks for the earliest date: the latest written, as
     * findClosestBefore() answers.
     *
     * @param BalanceCheckpoint[] $checkpoints by date, then by id
     */
    private function firstCheckpoint(array $checkpoints): ?BalanceCheckpoint
    {
        $first = null;
        foreach ($checkpoints as $checkpoint) {
            if ($first !== null && $checkpoint->checkpointDate !== $first->checkpointDate) {
                break;
            }
            $first = $checkpoint;
        }

        return $first;
    }

    private function hasMovementUpTo(int $accountId, string $date): bool
    {
        $oldest = $this->transactionRepository->firstMovementDate($accountId);

        return $oldest !== null && $oldest <= $date;
    }

    /**
     * The balance at each of several dates, in one pass.
     *
     * getBalanceAt() answers one date and costs two queries plus a full
     * read of the account's history since its checkpoint. The dashboard's
     * evolution chart asks twelve times, which was twenty-four queries
     * and twelve reads of the same rows — the single slowest thing on
     * that page.
     *
     * **Same arithmetic, same answer, per date.** Each date still starts
     * from the checkpoint closest at or before IT, not from one shared
     * anchor: a checkpoint is an authoritative balance that re-anchors
     * the running total, so a mid-year one must keep correcting the
     * months after it exactly as it did before. All that changes is that
     * the checkpoints and the movements are each read once and the sums
     * come from a running total rather than from a fresh scan per date.
     *
     * @param \DateTimeInterface[] $dates
     * @return array<string, ?float> keyed by Y-m-d, null where
     *         getBalanceAt() answers null
     */
    public function getBalancesAt(Account $account, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $checkpoints = $this->checkpointRepository->findByAccountId($account->id);
        $wanted = [];
        foreach ($dates as $date) {
            $wanted[$date->format('Y-m-d')] = null;
        }

        $first = $this->firstCheckpoint($checkpoints);
        if ($first === null) {
            return $wanted;
        }

        // The dates counted backwards from the first checkpoint widen the
        // window read; those before the oldest movement stay null.
        $earliest = $first->checkpointDate;
        $oldestAsked = min(array_keys($wanted));
        $oldestMovement = $oldestAsked < $earliest
            ? $this->transactionRepository->firstMovementDate($account->id)
            : null;
        if ($oldestMovement !== null) {
            $earliest = min($earliest, max($oldestAsked, $oldestMovement));
        }

        // Cumulative movement total up to and including each date that
        // matters — the month ends asked for, and every checkpoint date,
        // since a balance is (checkpoint + everything strictly after it).
        $milestones = array_keys($wanted);
        foreach ($checkpoints as $checkpoint) {
            $milestones[] = $checkpoint->checkpointDate;
        }
        $milestones = array_values(array_unique($milestones));
        sort($milestones);

        $runningTotal = 0.0;
        $cumulativeUpTo = [];
        $movements = $this->movementsAfter($account->id, $earliest);
        $index = 0;
        $count = count($movements);
        foreach ($milestones as $milestone) {
            while ($index < $count && $movements[$index]->transactionDate <= $milestone) {
                $runningTotal += $movements[$index]->amount;
                $index++;
            }
            $cumulativeUpTo[$milestone] = $runningTotal;
        }

        foreach ($wanted as $date => $_) {
            $anchor = null;
            foreach ($checkpoints as $checkpoint) {
                if ($checkpoint->checkpointDate <= $date) {
                    $anchor = $checkpoint;
                    continue;
                }
                break;
            }
            if ($anchor === null) {
                if ($oldestMovement !== null && $oldestMovement <= $date) {
                    $between = $cumulativeUpTo[$first->checkpointDate] - $cumulativeUpTo[$date];
                    $wanted[$date] = round($first->balance - $between, 2);
                }
                continue;
            }

            // Movements strictly after the checkpoint, up to and
            // including the date — getBalanceAt()'s own window.
            $wanted[$date] = $anchor->balance
                + $cumulativeUpTo[$date]
                - $cumulativeUpTo[$anchor->checkpointDate];
        }

        return $wanted;
    }

    /**
     * Lowest balance reached at any point from $since to today — walks
     * forward from a starting balance, transaction by transaction,
     * tracking the running minimum (balance only ever changes at a
     * transaction's date, so checking after each one is enough to find
     * every local minimum), and starts again from each checkpoint it meets,
     * as every other figure here does. When the balance at $since is not
     * known, this falls back to the oldest day that is — covering as much
     * history as is actually on record rather than reporting the whole
     * thing unknown just because it doesn't reach all the way back to
     * $since. Null when no balance is known up to today.
     */
    public function getLowestBalanceSince(Account $account, \DateTimeInterface $since): ?float
    {
        $checkpoints = $this->checkpointRepository->findByAccountId($account->id);
        $first = $this->firstCheckpoint($checkpoints);
        if ($first === null) {
            return null;
        }

        $today = date('Y-m-d');
        $anchorDate = $since->format('Y-m-d');
        $balance = $this->getBalanceAt($account, $since);
        if ($balance === null) {
            $oldestMovement = $this->transactionRepository->firstMovementDate($account->id);
            $anchorDate = min($first->checkpointDate, $oldestMovement ?? $first->checkpointDate);
            if ($anchorDate > $today) {
                return null;
            }
            $balance = $this->getBalanceAt(
                $account,
                DateInput::requireFromStorage($anchorDate, 'first day on record')
            ) ?? $first->balance;
        }

        // One per date, the last written, as everywhere else. A file may be
        // dated ahead: what is after today is not a balance reached.
        $stated = [];
        foreach ($checkpoints as $checkpoint) {
            if ($checkpoint->checkpointDate > $anchorDate && $checkpoint->checkpointDate <= $today) {
                $stated[$checkpoint->checkpointDate] = $checkpoint->balance;
            }
        }

        // The checkpoint in force on a day already includes that day's own
        // movements, as everywhere else: they are not added to it, nor
        // walked from the balance it corrects.
        $lowest = $stated === [] ? $balance : min($balance, ...array_values($stated));
        $ahead = $stated;
        foreach ($this->movementsAfter($account->id, $anchorDate) as $transaction) {
            $day = $transaction->transactionDate;
            if ($day > $today || isset($stated[$day])) {
                continue;
            }
            foreach ($ahead as $date => $atThatDate) {
                if ($date > $day) {
                    break;
                }
                $balance = $atThatDate;
                unset($ahead[$date]);
            }
            $balance += $transaction->amount;
            $lowest = min($lowest, $balance);
        }

        return $lowest;
    }
}
