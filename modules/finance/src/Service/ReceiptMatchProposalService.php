<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Journal\JournalService;
use Modules\Finance\Repository\Attachment;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\ReceiptMatchProposalRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;

/**
 * A treasurer answers the matches finance only proposed (#1526): a receipt
 * from mail nobody vouched for, and the bank movement its amount and date
 * — or the model — pointed at.
 *
 * **Confirming produces exactly what the automatic path would have.** A
 * receipt of the sorting pile is filed onto the movement's account first
 * (`ReceiptService::reassign()`), then associated
 * (`ReceiptService::associate()`, which still checks the two share an
 * account) — the order `ReceiptMatchingService` follows, for the same
 * reason. Only the journal differs: `receipt_match_confirmed`, by the
 * treasurer, where the machine writes `receipt_auto_matched`.
 *
 * **Refusing is remembered for that pair**: the matcher never proposes that
 * movement to that receipt again, and is free to find another.
 *
 * **Both ends are authorized**, as « Changer de compte » authorizes them:
 * the caller must reach the receipt where it is — its account, or the
 * sorting pile — and the movement's account. A proposal outside that is
 * not listed, and answering it is refused exactly like an unknown one.
 */
class ReceiptMatchProposalService
{
    public function __construct(
        private ReceiptMatchProposalRepository $proposals,
        private AttachmentRepository $attachments,
        private TransactionRepository $transactions,
        private ReceiptService $receiptService,
        private JournalService $journal
    ) {
    }

    /**
     * The live proposals this session may answer, oldest first.
     *
     * @param int[] $visibleAccountIds
     * @return list<array{id: int, method: string, receipt: Attachment, movement: Transaction}>
     */
    public function pendingFor(array $visibleAccountIds, bool $maySortThePile): array
    {
        $rows = $this->proposals->findLivePending($visibleAccountIds, $maySortThePile);
        if ($rows === []) {
            return [];
        }

        $receipts = [];
        foreach ($this->attachments->findByIds(array_column($rows, 'attachment_id')) as $receipt) {
            $receipts[$receipt->id] = $receipt;
        }
        $movements = [];
        foreach ($this->transactions->findByIds(array_column($rows, 'transaction_id')) as $movement) {
            $movements[$movement->id] = $movement;
        }

        $pending = [];
        foreach ($rows as $row) {
            $receipt = $receipts[$row['attachment_id']] ?? null;
            $movement = $movements[$row['transaction_id']] ?? null;
            if ($receipt === null || $movement === null
                || !self::mayAnswer($receipt, $movement, $visibleAccountIds, $maySortThePile)
            ) {
                continue;
            }
            $pending[] = [
                'id' => $row['id'],
                'method' => $row['method'],
                'receipt' => $receipt,
                'movement' => $movement,
            ];
        }

        return $pending;
    }

    /**
     * Which of these receipts have a proposal waiting.
     *
     * @param int[] $attachmentIds
     * @return array<int, true>
     */
    public function withLiveProposal(array $attachmentIds): array
    {
        return $this->proposals->livePendingAmong($attachmentIds);
    }

    /**
     * The treasurer says yes: the receipt is filed on the movement's account
     * if it had none, then associated with it. False when the proposal is
     * no longer live, is not this session's to answer, or could not be
     * carried out — the proposal then stays open.
     *
     * @param int[] $visibleAccountIds
     */
    public function confirm(int $proposalId, array $visibleAccountIds, bool $maySortThePile, ?int $userAccountId): bool
    {
        $found = $this->answerable($proposalId, $visibleAccountIds, $maySortThePile);
        if ($found === null) {
            return false;
        }
        [$receipt, $movement] = $found;

        // Taken first, so two treasurers answering at once cannot both act.
        if (!$this->proposals->decide($proposalId, ReceiptMatchProposalRepository::STATUS_CONFIRMED, $userAccountId)) {
            return false;
        }

        try {
            if ($receipt->accountId === null) {
                $this->receiptService->reassign($receipt->id, $movement->accountId);
            }
            $this->receiptService->associate($receipt->id, [$movement->id]);
        } catch (\Throwable $e) {
            $this->proposals->reopen($proposalId);
            // The class and not the message: a database error can quote the
            // values of its statement.
            $this->journal->log(
                'finance',
                'receipt_match_confirmation_failed',
                'warning',
                'Rapprochement proposé confirmé mais non appliqué : la proposition reste ouverte',
                [
                    'proposal_id' => $proposalId,
                    'attachment_id' => $receipt->id,
                    'transaction_id' => $movement->id,
                    'error' => $e::class,
                ],
                $userAccountId
            );

            return false;
        }

        $this->journal->log(
            'finance',
            'receipt_match_confirmed',
            'info',
            'Rapprochement proposé confirmé par un trésorier : reçu associé au mouvement',
            [
                'proposal_id' => $proposalId,
                'attachment_id' => $receipt->id,
                'transaction_id' => $movement->id,
                'account_id' => $movement->accountId,
                'refiled' => $receipt->accountId === null,
            ],
            $userAccountId
        );

        return true;
    }

    /**
     * The treasurer says no: nothing changes but the proposal, and that
     * movement is never proposed to that receipt again.
     *
     * @param int[] $visibleAccountIds
     */
    public function refuse(int $proposalId, array $visibleAccountIds, bool $maySortThePile, ?int $userAccountId): bool
    {
        $found = $this->answerable($proposalId, $visibleAccountIds, $maySortThePile);
        if ($found === null
            || !$this->proposals->decide($proposalId, ReceiptMatchProposalRepository::STATUS_REFUSED, $userAccountId)
        ) {
            return false;
        }
        [$receipt, $movement] = $found;

        $this->journal->log(
            'finance',
            'receipt_match_refused',
            'info',
            'Rapprochement proposé refusé par un trésorier',
            ['proposal_id' => $proposalId, 'attachment_id' => $receipt->id, 'transaction_id' => $movement->id],
            $userAccountId
        );

        return true;
    }

    /**
     * @param int[] $visibleAccountIds
     * @return array{0: Attachment, 1: Transaction}|null
     */
    private function answerable(int $proposalId, array $visibleAccountIds, bool $maySortThePile): ?array
    {
        $row = $this->proposals->findLive($proposalId);
        if ($row === null) {
            return null;
        }

        $receipt = $this->attachments->findById($row['attachment_id']);
        $movement = $this->transactions->findById($row['transaction_id']);
        if ($receipt === null || $movement === null
            || !self::mayAnswer($receipt, $movement, $visibleAccountIds, $maySortThePile)
        ) {
            return null;
        }

        return [$receipt, $movement];
    }

    /**
     * @param int[] $visibleAccountIds
     */
    private static function mayAnswer(
        Attachment $receipt,
        Transaction $movement,
        array $visibleAccountIds,
        bool $maySortThePile
    ): bool {
        $receiptReachable = $receipt->accountId === null
            ? $maySortThePile
            : in_array($receipt->accountId, $visibleAccountIds, true);

        return $receiptReachable && in_array($movement->accountId, $visibleAccountIds, true);
    }
}
