<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Member\Household\HouseholdService;
use Core\Member\MemberService;
use Core\Security\Role;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivable;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\ReceivableAllocation;
use Modules\Finance\Repository\ReceivableAllocationRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;

/**
 * What the automatic matching could not settle on its own — four
 * situations, four different gestures, and one screen.
 *
 * **À répartir** — one transfer covering several receivables of the same
 * household. This is the most frequent case by far: the site asks for one
 * transfer per receivable, and a share of families pays in one go anyway.
 * The site knows the household, its receivables and their total, so it
 * proposes the split and a human confirms.
 *
 * **Non imputés** — a credit carrying a valid structured communication
 * that names no receivable anywhere. Attach it to a receivable, or declare
 * it no payment for a receivable at all — persisted, so it does not come
 * back. A credit with no valid structured communication is an ordinary
 * movement and is not listed here at all (issue #837).
 *
 * **Trop-perçus** — centred on the RECEIVABLE, never on the transaction:
 * "60,00 € reçus pour 45,00 € dus", with the instalments underneath.
 * Two instalments of 30 € for a receivable of 45 € show an excess on
 * neither one taken alone.
 *
 * **Mauvais compte** — two symmetric signals, and **no allocation across
 * accounts**. The money has to physically arrive on the right account:
 * imputing at a distance would mark a receivable settled while the
 * account concerned received nothing, and that section's books would say
 * something untrue. So there is no gesture here at all — only the two
 * signals, which disappear when the transfer is made and both accounts
 * re-imported.
 *
 * The four are mutually exclusive: one situation, one tab, decided in a
 * fixed order (build()), and every row has a way out, so the screen's
 * resting state is empty.
 *
 * **A deliberate exception to the account partition** (§8.69) lives in
 * that last tab, and it is minimal: each side learns that a movement
 * exists elsewhere — its date, its amount, the account's name — and
 * nothing else. No label, no counterparty, no communication of the other
 * account's own receivables. Without it the treasurer still waiting would
 * chase a family that has already paid. Documented as an exception on
 * purpose, so that nobody closes it later believing they are plugging a
 * leak.
 */
class ReconciliationService
{
    public function __construct(
        private ExpectedReceivableRepository $receivables,
        private ReceivableAllocationRepository $allocations,
        private TransactionRepository $transactions,
        private AccountRepository $accountRepository,
        private AccountVisibility $accountVisibility,
        private ReceivableAllocationService $allocationService,
        private MemberService $members,
        private HouseholdService $households
    ) {
    }

    /**
     * How many situations on this account are waiting for a treasurer's
     * hand — the four tabs of the reconciliation screen, added up.
     *
     * Deliberately a call to build() rather than four cheaper COUNT
     * queries: a tile saying "3 à traiter" over a screen showing four
     * rows is worse than no tile, and two ways of counting the same
     * thing are two answers waiting to disagree. Everything build()
     * reads is per-account and already read by the reconciliation pass
     * it triggers, so this costs one pass, not a second data model.
     *
     * @return array<string, int> the same `counts` shape build() returns,
     *         so a caller can both total it and name what is in it
     * @throws FinanceException when the account is unknown or out of reach
     */
    public function pendingCounts(int $accountId, int $scoutYearId, Role $viewerRole): array
    {
        return $this->build($accountId, $scoutYearId, $viewerRole)['counts'];
    }

    /**
     * Everything the reconciliation screen shows for one account.
     *
     * @return array{
     *     account: Account,
     *     split: array<int, array<string, mixed>>,
     *     orphans: array<int, array<string, mixed>>,
     *     overpaid: array<int, array<string, mixed>>,
     *     cross_account: array{
     *         received_here: array<int, array<string, mixed>>,
     *         paid_elsewhere: array<int, array<string, mixed>>
     *     },
     *     counts: array<string, int>
     * }
     * @throws FinanceException when the account is unknown or out of reach
     */
    public function build(int $accountId, int $scoutYearId, Role $viewerRole): array
    {
        $account = $this->accountRepository->findById($accountId);
        if (!$this->accountVisibility->isVisibleTo($account, $viewerRole)) {
            throw new FinanceException("Ce compte n'existe pas ou ne vous est pas accessible.");
        }
        \assert($account !== null);

        // The allocations have to be up to date before anything here is
        // read, or the screen would offer to fix what the automatic pass
        // was about to settle by itself.
        $this->allocationService->reconcileAccount($account->id);

        $receivables = $this->receivables->findByAccountId($account->id);
        $settlements = $this->allocationService->settlementsFor($receivables);
        $movements = $this->transactions->findByAccountId($account->id);
        $credits = array_values(array_filter(
            $movements,
            static fn(Transaction $transaction): bool => $transaction->amount > 0
        ));
        $passedOn = $this->passedOn($movements);

        $allocationsByTransaction = $this->allocations->findByTransactionIds(
            array_map(static fn(Transaction $transaction): int => $transaction->id, $credits)
        );

        $byCommunication = [];
        foreach ($receivables as $receivable) {
            $byCommunication[self::digitsOnly($receivable->communication)] = $receivable;
        }

        // Departed members included: a sum owed outlives a departure.
        $identities = $this->members->findDirectoryEntriesForMembers(
            array_values(array_filter(array_map(
                static fn(ExpectedReceivable $receivable): ?int => $receivable->memberId,
                $receivables
            ))),
            $scoutYearId
        );
        $householdByMemberId = $this->householdIndex($scoutYearId);

        // Every receivable of every OTHER account, by communication: what
        // turns an unallocated credit here into « Mauvais compte ».
        $accountNames = [];
        $elsewhereByCommunication = [];
        foreach ($this->accountRepository->findAllOrdered() as $other) {
            $accountNames[$other->id] = $other->name;
            if ($other->id === $account->id) {
                continue;
            }
            foreach ($this->receivables->findByAccountId($other->id) as $receivable) {
                $elsewhereByCommunication[self::digitsOnly($receivable->communication)] = $other->id;
            }
        }

        // One credit, one tab at most, decided in a fixed order (issue
        // #837): a credit that already reached a receivable here is a
        // split or nothing; one naming another account's receivable is
        // « Mauvais compte »; one naming a receivable of this account
        // the automatic pass could not fill is that receivable's
        // trop-perçu; only a valid communication naming nothing at all is
        // « Non imputé ». A credit carrying no valid communication is an
        // ordinary movement and stays on « Mouvements ».
        $split = [];
        $splitReceivableIds = [];
        $orphans = [];
        $receivedHere = [];

        foreach ($credits as $credit) {
            $allocated = 0;
            $allocatedReceivableIds = [];
            foreach ($allocationsByTransaction[$credit->id] ?? [] as $allocation) {
                if ($allocation->amountCents > 0) {
                    $allocated += $allocation->amountCents;
                    $allocatedReceivableIds[] = $allocation->receivableId;
                }
            }

            $remainder = self::toCents($credit->amount) - $allocated;
            if ($remainder <= 0) {
                continue;
            }

            if ($allocatedReceivableIds !== []) {
                $proposal = $this->splitProposal(
                    $credit,
                    $remainder,
                    $allocatedReceivableIds,
                    $receivables,
                    $settlements,
                    $householdByMemberId,
                    $identities
                );
                if ($proposal !== null) {
                    $split[] = $proposal;
                    $splitReceivableIds[$proposal['named_receivable_id']] = true;
                }
                continue;
            }

            // A communication naming a known receivable counts whatever
            // its check digits (a receivable from before the invariant may
            // carry an invalid one); a communication naming nothing counts
            // only when it is a valid one — anything else is free text.
            $elsewhere = null;
            $namesOneHere = false;
            $carriesAValidOne = false;
            $namedHere = [];
            foreach ($this->communicationsOf($credit) as $communication) {
                $namesOneHere = $namesOneHere || isset($byCommunication[$communication]);
                if (isset($byCommunication[$communication])) {
                    $namedHere[] = $byCommunication[$communication];
                }
                $elsewhere ??= isset($elsewhereByCommunication[$communication]) ? $communication : null;
                $carriesAValidOne = $carriesAValidOne || StructuredCommunicationService::isValid($communication);
            }

            if ($elsewhere !== null && !$namesOneHere) {
                // Money already transferred on is on the wrong account no
                // longer: nothing left to ask, and nothing else to say.
                if (isset($passedOn[$credit->id])) {
                    continue;
                }
                $receivedHere[] = [
                    'transaction_id' => $credit->id,
                    'date' => $credit->transactionDate,
                    'amount_cents' => $remainder,
                    'target_account' => $accountNames[$elsewhereByCommunication[$elsewhere]] ?? '',
                    'communication' => self::format($elsewhere),
                ];
                continue;
            }

            // Dated too long before every receivable it names to settle any
            // of them on its own (issue #2019): a treasurer's decision, so
            // it waits here rather than nowhere.
            $tooOld = self::waitsOnAHand($credit, $namedHere, $allocationsByTransaction[$credit->id] ?? []);
            // Naming several receivables of this account and paying none,
            // it is nobody's trop-perçu (settlementsFor()) and nothing to
            // split: it waits here too (issue #2060). One that reached a
            // receivable has already left the loop above (issue #837).
            $namedIds = array_map(static fn(ExpectedReceivable $receivable): int => $receivable->id, $namedHere);
            $namesSeveral = count(array_unique($namedIds)) > 1;

            $namesNothing = $carriesAValidOne && !$namesOneHere;
            if ($credit->notAReceivableAt !== null || !($tooOld || $namesSeveral || $namesNothing)) {
                continue;
            }

            $reason = match (true) {
                $tooOld => 'Ce virement est daté de plus d\'un an scout avant la créance que sa communication '
                    . 'désigne : il n\'est pas rapproché tout seul. Rattachez-le si c\'est bien son paiement.',
                $namesSeveral => 'Ce virement porte les communications de plusieurs créances et n\'a été rapproché '
                    . 'd\'aucune. Rattachez-le à la bonne, ou indiquez qu\'il n\'en paie aucune.',
                default => 'La communication structurée de ce virement ne correspond à aucune créance.',
            };

            $orphans[] = $this->orphanRow($credit, $remainder, $reason);
        }

        $overpaid = [];
        foreach ($receivables as $receivable) {
            $settlement = $settlements[$receivable->id] ?? null;
            if ($settlement === null || $settlement->amountOverpaidCents <= 0) {
                continue;
            }
            // The surplus a split proposal is about to place elsewhere is
            // not a trop-perçu yet: confirming the split is the answer.
            if (isset($splitReceivableIds[$receivable->id])) {
                continue;
            }
            $overpaid[] = $this->overpaidRow(
                $receivable,
                $settlement,
                $identities,
                $householdByMemberId,
                $receivables,
                $settlements
            );
        }

        $crossAccount = [
            'received_here' => $receivedHere,
            'paid_elsewhere' => $this->paidElsewhere($account, $receivables, $settlements, $identities),
        ];

        return [
            'account' => $account,
            'split' => $split,
            'orphans' => $orphans,
            'overpaid' => $overpaid,
            'cross_account' => $crossAccount,
            'counts' => [
                'split' => count($split),
                'orphans' => count($orphans),
                'overpaid' => count($overpaid),
                'cross_account' => count($crossAccount['received_here']) + count($crossAccount['paid_elsewhere']),
            ],
        ];
    }

    /**
     * One credit of this account, shaped like a « Non imputés » row, for
     * a treasurer who came from « Mouvements » to attach it by hand. The
     * way back for a credit this screen leaves out on purpose — one with no
     * valid structured communication (issue #837) — which is still
     * somebody's payment the bank received without its code.
     *
     * Null when the movement is not a credit of this account, or has
     * nothing left to attach.
     *
     * @return ?array<string, mixed>
     * @throws FinanceException when the account is unknown or out of reach
     */
    public function attachableCredit(int $accountId, int $transactionId, Role $viewerRole): ?array
    {
        $account = $this->accountRepository->findById($accountId);
        if (!$this->accountVisibility->isVisibleTo($account, $viewerRole)) {
            throw new FinanceException("Ce compte n'existe pas ou ne vous est pas accessible.");
        }

        $credit = $this->transactions->findById($transactionId);
        if ($credit === null || $credit->accountId !== $accountId || $credit->amount <= 0) {
            return null;
        }

        $allocated = 0;
        foreach ($this->allocations->findByTransactionIds([$credit->id])[$credit->id] ?? [] as $allocation) {
            $allocated += max(0, $allocation->amountCents);
        }
        $remainder = self::toCents($credit->amount) - $allocated;
        if ($remainder <= 0) {
            return null;
        }

        return [
            'transaction_id' => $credit->id,
            'date' => $credit->transactionDate,
            'amount_cents' => $remainder,
            'counterparty' => $credit->counterpartyName,
            'label' => $credit->label,
            'reason' => 'Choisissez la créance que ce paiement règle.',
            'requested' => true,
        ];
    }

    /**
     * « Ce paiement ne correspond pas à une créance ScoutMagic » — the
     * second way out of « Non imputés », and a lasting one: the credit
     * stays a credit in « Mouvements », it just stops asking.
     *
     * @throws FinanceException when the movement is unknown, out of reach,
     *         or not a credit
     */
    public function declareNotAReceivable(int $transactionId, Role $viewerRole, ?int $actorUserAccountId): void
    {
        $transaction = $this->transactions->findById($transactionId);
        $account = $transaction !== null ? $this->accountRepository->findById($transaction->accountId) : null;
        if ($transaction === null || !$this->accountVisibility->isVisibleTo($account, $viewerRole)) {
            throw new FinanceException("Ce mouvement n'existe pas ou ne vous est pas accessible.");
        }
        if ($transaction->amount <= 0) {
            throw new FinanceException("Ce mouvement est un débit : il n'attend aucune créance.");
        }

        $this->transactions->markNotAReceivable($transaction->id, $actorUserAccountId);
    }

    // ── à répartir ──────────────────────────────────────────────────────

    /**
     * A transfer that named one receivable and carried more than it owed,
     * with other receivables of the same household still open. The
     * proposal fills them in the order the household lists them, never
     * beyond what each still needs, and never beyond what is left of the
     * transfer.
     *
     * Returns null when the leftover has nowhere sensible to go — that is
     * not a split, it is a trop-perçu, and it belongs in the other tab —
     * and when the treasurer has already chosen to refund it instead.
     *
     * @param int[] $allocatedReceivableIds
     * @param ExpectedReceivable[] $receivables
     * @param array<int, ReceivableSettlement> $settlements
     * @param array<int, string> $householdByMemberId
     * @param array<int, \Core\Member\MemberDirectoryEntry> $identities
     * @return ?array<string, mixed>
     */
    private function splitProposal(
        Transaction $credit,
        int $remainder,
        array $allocatedReceivableIds,
        array $receivables,
        array $settlements,
        array $householdByMemberId,
        array $identities
    ): ?array {
        $named = null;
        foreach ($receivables as $receivable) {
            if (in_array($receivable->id, $allocatedReceivableIds, true)) {
                $named = $receivable;
                break;
            }
        }
        if ($named === null || $named->memberId === null) {
            return null;
        }

        // « Rembourser plutôt » already answered: the surplus is owed back,
        // so it is a trop-perçu waiting for its debit, not a split to
        // propose again.
        $namedRefund = ($settlements[$named->id] ?? null)?->refundState;
        if (in_array($namedRefund, [ReceivableSettlement::REFUND_REQUESTED, ReceivableSettlement::REFUND_DONE], true)) {
            return null;
        }

        $household = $householdByMemberId[$named->memberId] ?? null;
        if ($household === null) {
            return null;
        }

        $left = $remainder;
        $lines = [];
        foreach ($receivables as $receivable) {
            if ($left <= 0) {
                break;
            }
            if ($receivable->id === $named->id || $receivable->memberId === null) {
                continue;
            }
            if (($householdByMemberId[$receivable->memberId] ?? null) !== $household) {
                continue;
            }

            $settlement = $settlements[$receivable->id] ?? null;
            if ($settlement === null || $settlement->isWaived()) {
                continue;
            }
            $missing = $settlement->amountRemainingCents();
            if ($missing <= 0) {
                continue;
            }

            $share = min($missing, $left);
            $left -= $share;
            $lines[] = [
                'receivable_id' => $receivable->id,
                'member_id' => $receivable->memberId,
                'name' => $this->displayName($receivable->memberId, $identities),
                'section' => $identities[$receivable->memberId]->sectionName ?? null,
                'amount_cents' => $share,
                'remaining_cents' => $missing,
            ];
        }

        if ($lines === []) {
            return null;
        }

        return [
            'transaction_id' => $credit->id,
            'date' => $credit->transactionDate,
            'amount_cents' => self::toCents($credit->amount),
            'remainder_cents' => $remainder,
            'counterparty' => $credit->counterpartyName,
            'label' => $credit->label,
            'named_receivable_id' => $named->id,
            'named_name' => $this->displayName($named->memberId, $identities),
            'named_amount_cents' => $named->amountDueCents,
            'lines' => $lines,
            'unassigned_cents' => $left,
        ];
    }

    // ── non imputés ─────────────────────────────────────────────────────

    /**
     * A credit carrying a valid structured communication that names no
     * receivable on any account. Two ways out, both a treasurer's: attach
     * it by hand, or declare it no payment for a receivable at all
     * (declareNotAReceivable()).
     *
     * @return array<string, mixed>
     */
    private function orphanRow(Transaction $credit, int $remainder, string $reason): array
    {
        return [
            'transaction_id' => $credit->id,
            'date' => $credit->transactionDate,
            'amount_cents' => $remainder,
            'counterparty' => $credit->counterpartyName,
            'label' => $credit->label,
            'reason' => $reason,
        ];
    }

    /**
     * Whether a credit names receivables of this account but is too old for
     * every one of them, and nobody has said anything about any yet.
     *
     * @param list<ExpectedReceivable> $namedHere
     * @param ReceivableAllocation[] $allocations
     */
    private static function waitsOnAHand(Transaction $credit, array $namedHere, array $allocations): bool
    {
        if ($namedHere === []) {
            return false;
        }

        $spokenAbout = array_map(
            static fn(ReceivableAllocation $allocation): int => $allocation->receivableId,
            $allocations
        );
        foreach ($namedHere as $receivable) {
            if (in_array($receivable->id, $spokenAbout, true)
                || !$receivable->findsTooOld($credit->transactionDate)
            ) {
                return false;
            }
        }

        return true;
    }

    // ── trop-perçus ─────────────────────────────────────────────────────

    /**
     * @param array<int, \Core\Member\MemberDirectoryEntry> $identities
     * @param array<int, string> $householdByMemberId
     * @param ExpectedReceivable[] $receivables
     * @param array<int, ReceivableSettlement> $settlements
     * @return array<string, mixed>
     */
    private function overpaidRow(
        ExpectedReceivable $receivable,
        ReceivableSettlement $settlement,
        array $identities,
        array $householdByMemberId,
        array $receivables,
        array $settlements
    ): array {
        // What arrived and went back on movements since purged (issue
        // #1442) heads the list as one line each: the purge deleted those
        // rows, and the instalments would no longer account for the
        // « reçus » printed above them.
        $instalments = [];
        $arrivedOnPurged = $receivable->purgedAllocatedCents + $receivable->purgedSurplusCents;
        if ($arrivedOnPurged > 0) {
            $instalments[] = ['transaction_id' => null, 'date' => null, 'amount_cents' => $arrivedOnPurged,
                'is_refund' => false, 'is_purged' => true];
        }
        if ($receivable->purgedRefundedCents > 0) {
            $instalments[] = ['transaction_id' => null, 'date' => null,
                'amount_cents' => $receivable->purgedRefundedCents, 'is_refund' => true, 'is_purged' => true];
        }
        foreach ($this->allocations->findByReceivableId($receivable->id) as $allocation) {
            if ($allocation->amountCents === 0) {
                continue;
            }
            $transaction = $this->transactions->findById($allocation->transactionId);
            if ($transaction === null) {
                continue;
            }
            $instalments[] = [
                'transaction_id' => $transaction->id,
                'date' => $transaction->transactionDate,
                'amount_cents' => self::toCents(abs($transaction->amount)),
                'is_refund' => $allocation->amountCents < 0,
                'is_purged' => false,
            ];
        }

        // "Impute it on another receivable of the household" is often the
        // right answer: a parent who rounds the amount up means to pay,
        // not to be sent 6,75 € back.
        $siblings = [];
        $household = $receivable->memberId !== null ? ($householdByMemberId[$receivable->memberId] ?? null) : null;
        if ($household !== null) {
            foreach ($receivables as $other) {
                if ($other->id === $receivable->id || $other->memberId === null) {
                    continue;
                }
                if (($householdByMemberId[$other->memberId] ?? null) !== $household) {
                    continue;
                }
                $otherSettlement = $settlements[$other->id] ?? null;
                if ($otherSettlement === null || $otherSettlement->amountRemainingCents() <= 0) {
                    continue;
                }
                $siblings[] = [
                    'receivable_id' => $other->id,
                    'name' => $this->displayName($other->memberId, $identities),
                    'remaining_cents' => $otherSettlement->amountRemainingCents(),
                ];
            }
        }

        return [
            'receivable_id' => $receivable->id,
            'member_id' => $receivable->memberId,
            'name' => $this->displayName($receivable->memberId, $identities),
            'section' => $receivable->memberId !== null
                ? ($identities[$receivable->memberId]->sectionName ?? null)
                : null,
            'amount_due' => $settlement->amountDueCents,
            'amount_received' => $settlement->amountDesignatedCents,
            'amount_overpaid' => $settlement->amountOverpaidCents,
            // Less what arrived on purged movements (issue #1442): still
            // refundable, never transferable — a transfer draws on movements.
            'amount_transferable' => $settlement->transferableSurplusCents(),
            'refund_state' => $settlement->refundState,
            'instalments' => $instalments,
            'siblings' => $siblings,
        ];
    }

    // ── mauvais compte ──────────────────────────────────────────────────

    /**
     * « Mauvais compte », the half this account cannot see from its own
     * credits: a receivable of THIS account that nobody paid here, whose
     * communication turns up on a credit of another account. The other
     * half, a credit here naming another account's receivable, is decided
     * with the rest of the credits in build().
     *
     * What crosses the boundary is deliberately the smallest thing that
     * makes each side act: a date, an amount, an account name. Never a
     * label, never a counterparty, never the other account's own
     * receivables.
     *
     * @param ExpectedReceivable[] $receivables
     * @param array<int, ReceivableSettlement> $settlements
     * @param array<int, \Core\Member\MemberDirectoryEntry> $identities
     * @return list<array<string, mixed>>
     */
    private function paidElsewhere(Account $account, array $receivables, array $settlements, array $identities): array
    {
        $paidElsewhere = [];
        $unpaidByCommunication = [];
        foreach ($receivables as $receivable) {
            $settlement = $settlements[$receivable->id] ?? null;
            if ($settlement === null || $settlement->status !== ReceivableSettlement::STATUS_UNPAID) {
                continue;
            }
            $unpaidByCommunication[self::digitsOnly($receivable->communication)] = $receivable;
        }

        if ($unpaidByCommunication !== []) {
            foreach ($this->accountRepository->findAllOrdered() as $other) {
                if ($other->id === $account->id) {
                    continue;
                }
                $movements = $this->transactions->findByAccountId($other->id);
                $passedOn = $this->passedOn($movements);
                foreach ($movements as $transaction) {
                    if ($transaction->amount <= 0 || isset($passedOn[$transaction->id])) {
                        continue;
                    }
                    foreach ($this->communicationsOf($transaction) as $communication) {
                        if (!isset($unpaidByCommunication[$communication])) {
                            continue;
                        }
                        $receivable = $unpaidByCommunication[$communication];
                        $paidElsewhere[] = [
                            'receivable_id' => $receivable->id,
                            'name' => $this->displayName($receivable->memberId, $identities),
                            'amount_cents' => self::toCents($transaction->amount),
                            'date' => $transaction->transactionDate,
                            'other_account' => $other->name,
                        ];
                        break;
                    }
                }
            }
        }

        return $paidElsewhere;
    }

    /**
     * The credits of one account whose money has since left it under the
     * same structured communication — the regularising transfer the screen
     * asks for, or a refund to the payer (issue #2185). A debit answers one
     * credit only: dated the same day or later, and covering its amount.
     *
     * @param Transaction[] $movements every movement of one account
     * @return array<int, true> by credit transaction id
     */
    private function passedOn(array $movements): array
    {
        $debitsByCommunication = [];
        $credits = [];
        foreach ($movements as $movement) {
            if ($movement->amount > 0) {
                $credits[] = $movement;
                continue;
            }
            foreach ($this->communicationsOf($movement) as $communication) {
                $debitsByCommunication[$communication][] = $movement;
            }
        }
        if ($debitsByCommunication === []) {
            return [];
        }

        // Oldest credit first, each taking the smallest debit that covers
        // it, so that a large debit stays free for a large credit.
        usort(
            $credits,
            static fn(Transaction $a, Transaction $b): int => [$a->transactionDate, $a->id]
                <=> [$b->transactionDate, $b->id]
        );

        $passedOn = [];
        $spent = [];
        foreach ($credits as $credit) {
            $answer = null;
            foreach ($this->communicationsOf($credit) as $communication) {
                foreach ($debitsByCommunication[$communication] ?? [] as $debit) {
                    if (
                        isset($spent[$debit->id])
                        || $debit->transactionDate < $credit->transactionDate
                        || -self::toCents($debit->amount) < self::toCents($credit->amount)
                    ) {
                        continue;
                    }
                    if ($answer === null || [-$debit->amount, $debit->transactionDate]
                        < [-$answer->amount, $answer->transactionDate]
                    ) {
                        $answer = $debit;
                    }
                }
            }
            if ($answer !== null) {
                $spent[$answer->id] = true;
                $passedOn[$credit->id] = true;
            }
        }

        return $passedOn;
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * members.id => the blind index of the household it belongs to. A
     * member at two addresses belongs to two households, and takes the
     * first — which household a payment "is" is not something the site
     * knows, and this only decides which siblings get proposed.
     *
     * @return array<int, string>
     */
    private function householdIndex(int $scoutYearId): array
    {
        $index = [];
        foreach ($this->households->householdsForYear($scoutYearId) as $blindIndex => $household) {
            foreach ($household->members as $member) {
                $index[$member->memberId] ??= $blindIndex;
            }
        }

        return $index;
    }

    /**
     * @param array<int, \Core\Member\MemberDirectoryEntry> $identities
     */
    private function displayName(?int $memberId, array $identities): string
    {
        if ($memberId === null) {
            return '—';
        }
        $entry = $identities[$memberId] ?? null;
        if ($entry === null) {
            return 'Membre #' . $memberId;
        }

        return trim($entry->lastName . ' ' . $entry->firstName);
    }

    /**
     * @return list<string>
     */
    private function communicationsOf(Transaction $transaction): array
    {
        return StructuredCommunicationService::extractFrom(
            $transaction->structuredCommunication,
            $transaction->label,
            $transaction->comment,
            $transaction->extraDetails
        );
    }

    private static function format(string $digits): string
    {
        return strlen($digits) === 12
            ? '+++' . substr($digits, 0, 3) . '/' . substr($digits, 3, 4) . '/' . substr($digits, 7, 5) . '+++'
            : $digits;
    }

    private static function digitsOnly(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    private static function toCents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
