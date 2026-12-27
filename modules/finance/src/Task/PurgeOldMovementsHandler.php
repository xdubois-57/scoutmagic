<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Task;

use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Service\DateInput;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\BalanceCheckpoint;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\FiscalYear;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\ReceivableAllocationRepository;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AccountVisibility;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Service\MovementRetention;
use Modules\Finance\Service\ReceivableAllocationService;
use Modules\Finance\Service\TreasurerScope;

/**
 * Runs monthly (module spec "itération 5"): purges one complete fiscal
 * year at a time — the oldest one whose end_date is already past the
 * finance_retention_years cutoff AND that still has movements (issue
 * #1442: a scout year is never deleted, so "the oldest one" alone stood
 * still on the same emptied year for ever) — rather than a day-by-day
 * cutoff, per account. What one year's purge takes is
 * TransactionRepository::PURGEABLE: the movements dated on or before its
 * end and attached to it or to an earlier year. A movement attached to it
 * but dated later waits for the year of its date (issue #2122) — the
 * consolidated balance below stops at the year's end and would not count
 * it. For each account with such movements:
 *
 * 1. Computes the balance as of the fiscal year's end date (before
 *    deleting anything) — this becomes a single consolidated checkpoint
 *    that preserves balance continuity after the purge.
 * 2. Freezes, on each receivable those movements paid, overpaid or
 *    refunded, what they contributed to its settlement (issue #1442) — `fk_fra_transaction`
 *    cascades, and a receivable is financial history that stays
 *    (ARCHITECTURE.md §8.82): without this, a fee paid five years ago
 *    read « impayée » again the night its payment was purged. Then
 *    deletes the finance_transaction_attachments joins, and the
 *    finance_transactions themselves.
 * 3. Deletes every balance checkpoint at or before the fiscal year's end
 *    date (now redundant) and inserts the consolidated one.
 * 4. Any attachment left with zero remaining movement associations
 *    (active or archived) is physically deleted — rows and file on disk —
 *    the only place in the module where a receipt is ever truly removed
 *    rather than archived. The receipt row and its `files` row go in one
 *    transaction (`fk_fatt_file` forbids deleting the file first), and the
 *    blob only after it commits: a failure leaves the receipt whole, still
 *    downloadable, journaled as a warning, and stamped
 *    `finance_attachments.purge_failed_at` (#1875). Every run starts by trying
 *    those marked receipts again — whether or not a fiscal year is purged
 *    that month — unless a movement holds one again, which clears the marker.
 *    A receipt without the marker that nobody linked is never touched.
 */
class PurgeOldMovementsHandler implements TaskHandlerInterface
{
    public const SETTING_KEY = MovementRetention::SETTING_KEY;
    private const REFERENCE = 'monthly';
    public const DEFAULT_RETENTION_YEARS = MovementRetention::DEFAULT_YEARS;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        // A run that throws still puts the next one on the clock (#1445).
        RecurringRun::run(
            $context,
            'finance',
            'purge_old_movements',
            fn() => $this->purge($context),
            fn() => $this->scheduleNextRun($context)
        );
    }

    private function purge(TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();

        $fiscalYearRepository = new FiscalYearRepository($pdo, new \Core\Config\ScoutYearService($pdo));
        $accountRepository = new AccountRepository($pdo, $context->encryption);
        $transactionRepository = new TransactionRepository($pdo, $context->encryption);
        $transactionAttachmentRepository = new TransactionAttachmentRepository($pdo);
        $attachmentRepository = new AttachmentRepository($pdo, $context->encryption);
        $checkpointRepository = new BalanceCheckpointRepository($pdo);
        $balanceService = new BalanceService($checkpointRepository, $transactionRepository);
        $fileRepository = new FileRepository($pdo);
        $fileStorage = new EncryptedFileStorageService(
            $fileRepository,
            $context->encryption,
            $context->storagePath
        );

        $receivableRepository = new ExpectedReceivableRepository($pdo, $context->encryption);
        $allocationRepository = new ReceivableAllocationRepository($pdo);
        $allocationService = new ReceivableAllocationService(
            $receivableRepository,
            $allocationRepository,
            $transactionRepository,
            $accountRepository,
            new AccountVisibility(TreasurerScope::systemCaller())
        );

        $retentionYears = $this->retentionYears($context);
        $cutoffDate = MovementRetention::cutoffDate($retentionYears, new \DateTimeImmutable());

        // Before this month's purge, so a receipt that fails now waits for
        // the next run instead of failing twice in this one.
        $this->retryMarkedReceipts(
            $pdo,
            $transactionAttachmentRepository,
            $attachmentRepository,
            $fileRepository,
            $fileStorage,
            $context
        );

        $fiscalYear = $fiscalYearRepository->findOldestWithPurgeableMovements($cutoffDate);
        if ($fiscalYear !== null) {
            foreach ($accountRepository->findAllOrdered() as $account) {
                $this->purgeAccountFiscalYear(
                    $account,
                    $fiscalYear,
                    $retentionYears,
                    $pdo,
                    $transactionRepository,
                    $transactionAttachmentRepository,
                    $attachmentRepository,
                    $checkpointRepository,
                    $balanceService,
                    $receivableRepository,
                    $allocationRepository,
                    $allocationService,
                    $fileRepository,
                    $fileStorage,
                    $context
                );
            }
        }
    }

    /**
     * The retention in whole years, never below one (issue #1442).
     *
     * The setting is a free field on the installations that registered it
     * before it became a number, and `(int)` reads an empty field, « 0 »
     * or a word as 0 years — a cutoff of today, which purges every fiscal
     * year already closed, one a month, the receipts with them. Whatever
     * is not a whole number of at least one year is discarded for the
     * default, and the journal says so: the purge that follows deletes
     * what five years allows, and somebody should fix the field. One year
     * is read as the minimum of two (MovementRetention::MIN_YEARS).
     */
    private function retentionYears(TaskContext $context): int
    {
        $years = MovementRetention::configuredYears($context->settings->get(self::SETTING_KEY, 'finance'));
        if ($years !== null) {
            return $years;
        }

        $context->journal->log(
            'finance',
            'movements_purge_setting_invalid',
            'warning',
            'Purge automatique des mouvements : la durée de conservation réglée n\'est pas un nombre entier '
            . 'd\'années supérieur ou égal à 1. La purge applique ' . self::DEFAULT_RETENTION_YEARS
            . ' ans. Corrigez le réglage « Durée de conservation » du module Finances.',
            ['fallback_years' => self::DEFAULT_RETENTION_YEARS],
            null
        );

        return self::DEFAULT_RETENTION_YEARS;
    }

    private function purgeAccountFiscalYear(
        Account $account,
        FiscalYear $fiscalYear,
        int $retentionYears,
        \PDO $pdo,
        TransactionRepository $transactionRepository,
        TransactionAttachmentRepository $transactionAttachmentRepository,
        AttachmentRepository $attachmentRepository,
        BalanceCheckpointRepository $checkpointRepository,
        BalanceService $balanceService,
        ExpectedReceivableRepository $receivableRepository,
        ReceivableAllocationRepository $allocationRepository,
        ReceivableAllocationService $allocationService,
        FileRepository $fileRepository,
        EncryptedFileStorageService $fileStorage,
        TaskContext $context
    ): void {
        $transactionIds = $transactionRepository->findPurgeableIds($account->id, $fiscalYear->endDate);
        if ($transactionIds === []) {
            return;
        }

        // Every receivable of the account, then every movement the
        // purge takes, each locked in ascending id order before anything
        // is read (issue #1442, review of #1592). Without the receivables,
        // a person detaching a payment between the read of the shares and
        // their freeze would see it frozen as settled, then its movement
        // deleted. Without the movements, a receivable created after the
        // first lock could be handed an old movement of the year (every
        // allocation gesture locks its movement before writing) and lose
        // that allocation to the delete, unfrozen; with them, the gesture
        // waits for the purge to commit, finds the movement gone and
        // writes nothing. Receivables, then movements, is the order every
        // allocation path takes (ARCHITECTURE.md §8.81), so the purge
        // cannot wait on a gesture in a circle. The lock opens the
        // transaction itself, at READ COMMITTED, so every read under it
        // sees what the lock's previous holder committed.
        //
        // Nothing is written to a receivable outside the set locked first.
        // One created since may be held by its own gesture, waiting on a
        // movement held here: writing it would close the circle. So a
        // credit's remainder is frozen only on the receivables the lock
        // found — when it was taken, the credit named no other, and its
        // remainder counted for nobody else. And should such a receivable
        // already hold an allocation on a movement of the year (written
        // between the two locks), the account is left for next month
        // rather than that payment lost: nothing has been written yet.
        /** @var array{postponed: bool, attachments: array<int, true>, transactions: int, receivables: int} $purged */
        $purged = $receivableRepository->withAccountReceivablesLocked(
            $account->id,
            function (array $lockedReceivableIds) use (
                $account,
                $fiscalYear,
                $transactionRepository,
                $transactionAttachmentRepository,
                $checkpointRepository,
                $balanceService,
                $receivableRepository,
                $allocationRepository,
                $allocationService
            ): array {
                $transactionRepository->lockPurgeable($account->id, $fiscalYear->endDate);
                // Read again under the locks: what is purged is what is held.
                $transactionIds = $transactionRepository->findPurgeableIds($account->id, $fiscalYear->endDate);

                // Computed before any deletion — the ledger's own opinion of
                // the balance at the fiscal year's end, seeding continuity.
                $consolidatedBalance = $balanceService->getBalanceFromCheckpoint(
                    $account,
                    DateInput::requireFromStorage($fiscalYear->endDate, 'finance_fiscal_years.end_date')
                );

                // Before the movements go, and their allocations with them
                // (`fk_fra_transaction` cascades; the delete below says it
                // anyway): these shares are all that will be left of who
                // paid what. Same transaction as the delete, so a purge
                // rolled back freezes nothing — the allocations are still
                // there to say it.
                $shares = $allocationService->sharesToFreeze($account->id, $fiscalYear->endDate, $lockedReceivableIds);
                if (array_diff_key($shares, array_flip($lockedReceivableIds)) !== []) {
                    return ['postponed' => true, 'attachments' => [], 'transactions' => 0, 'receivables' => 0];
                }
                foreach ($shares as $receivableId => $share) {
                    $receivableRepository->addPurgedAllocations(
                        $receivableId,
                        $share['allocated'],
                        $share['surplus'],
                        $share['refunded'],
                        $share['held'],
                        $share['unvouched']
                    );
                }
                $allocationRepository->deletePurgeable($account->id, $fiscalYear->endDate);

                $affectedAttachmentIds = [];
                foreach ($transactionIds as $transactionId) {
                    foreach (
                        $transactionAttachmentRepository->findAttachmentIdsForTransaction($transactionId)
                        as $attachmentId
                    ) {
                        $affectedAttachmentIds[$attachmentId] = true;
                    }
                    $transactionAttachmentRepository->deleteAllForTransaction($transactionId);
                }

                $deleted = $transactionRepository->deletePurgeable($account->id, $fiscalYear->endDate);

                $checkpointRepository->deleteBeforeOrAt($account->id, $fiscalYear->endDate);
                if ($consolidatedBalance !== null) {
                    $checkpointRepository->create(
                        $account->id,
                        $fiscalYear->endDate,
                        $consolidatedBalance,
                        BalanceCheckpoint::SOURCE_MANUAL
                    );
                }

                return [
                    'postponed' => false,
                    'attachments' => $affectedAttachmentIds,
                    'transactions' => $deleted,
                    'receivables' => count($shares),
                ];
            }
        );
        if ($purged['postponed']) {
            $context->journal->log(
                'finance',
                'movements_purge_postponed',
                'warning',
                "Purge automatique : exercice « {$fiscalYear->label} », compte « {$account->name} » reporté au mois "
                . 'prochain — une créance créée pendant la purge venait de recevoir un de ses mouvements. Rien n\'a '
                . 'été supprimé.',
                ['fiscal_year_id' => $fiscalYear->id, 'account_id' => $account->id],
                null
            );

            return;
        }
        $affectedAttachmentIds = $purged['attachments'];
        $deletedTransactions = $purged['transactions'];
        $settledReceivables = $purged['receivables'];

        // The service memoizes an account's movements; the rows above are
        // gone, and the next fiscal year of this same account computes its
        // own consolidated balance from a fresh read.
        $balanceService->forgetAccount($account->id);

        $deletedAttachments = 0;
        foreach (array_keys($affectedAttachmentIds) as $attachmentId) {
            if ($transactionAttachmentRepository->findTransactionIdsForAttachment($attachmentId) !== []) {
                continue;
            }

            if (
                $this->deleteOrphanedReceipt(
                    $attachmentId,
                    $pdo,
                    $attachmentRepository,
                    $fileRepository,
                    $fileStorage,
                    $context
                )
            ) {
                $deletedAttachments++;
            }
        }

        $context->journal->log(
            'finance',
            'movements_purged',
            'info',
            "Purge automatique : exercice « {$fiscalYear->label} », compte « {$account->name} » — "
            . "{$deletedTransactions} mouvement(s) et {$deletedAttachments} reçu(s) orphelin(s) supprimé(s), "
            . "règlement figé sur {$settledReceivables} créance(s) (conservation : {$retentionYears} an(s))",
            [
                'fiscal_year_id' => $fiscalYear->id,
                'account_id' => $account->id,
                'transactions' => $deletedTransactions,
                'receivables_settled' => $settledReceivables,
                'retention_years' => $retentionYears,
                'deleted_attachments' => $deletedAttachments,
                'date_range' => [$fiscalYear->startDate, $fiscalYear->endDate],
            ],
            null
        );
    }

    /**
     * Tries again the receipts a previous purge failed to delete (#1875).
     *
     * Only the receipts carrying `purge_failed_at` are looked at: a receipt
     * with no movement and no marker is one nobody linked yet, and stays. A
     * marked receipt a movement holds again is no orphan — it is left alone
     * and its marker is cleared. A deletion that fails again keeps the marker
     * and is journaled as `receipt_purge_failed` once more.
     */
    private function retryMarkedReceipts(
        \PDO $pdo,
        TransactionAttachmentRepository $transactionAttachmentRepository,
        AttachmentRepository $attachmentRepository,
        FileRepository $fileRepository,
        EncryptedFileStorageService $fileStorage,
        TaskContext $context
    ): void {
        $deleted = 0;
        $stillFailing = 0;
        foreach ($attachmentRepository->findIdsMarkedPurgeFailed() as $attachmentId) {
            if ($transactionAttachmentRepository->findTransactionIdsForAttachment($attachmentId) !== []) {
                $attachmentRepository->clearPurgeFailed($attachmentId);
                continue;
            }

            if (
                $this->deleteOrphanedReceipt(
                    $attachmentId,
                    $pdo,
                    $attachmentRepository,
                    $fileRepository,
                    $fileStorage,
                    $context
                )
            ) {
                $deleted++;
            } else {
                $stillFailing++;
            }
        }

        if ($deleted + $stillFailing === 0) {
            return;
        }

        $context->journal->log(
            'finance',
            'receipt_purge_retried',
            $stillFailing === 0 ? 'info' : 'warning',
            "Purge automatique : reprise des reçus orphelins restés en échec — {$deleted} supprimé(s), "
            . "{$stillFailing} toujours en échec.",
            ['deleted_attachments' => $deleted, 'still_failing' => $stillFailing],
            null
        );
    }

    /**
     * Physically deletes one receipt no movement holds: its row, its `files`
     * record, then its blob. True when it is gone; false when it was already
     * gone or when the deletion failed — then the receipt is whole, stamped
     * `purge_failed_at`, and journaled.
     */
    private function deleteOrphanedReceipt(
        int $attachmentId,
        \PDO $pdo,
        AttachmentRepository $attachmentRepository,
        FileRepository $fileRepository,
        EncryptedFileStorageService $fileStorage,
        TaskContext $context
    ): bool {
        $attachment = $attachmentRepository->findById($attachmentId);
        if ($attachment === null) {
            return false;
        }

        $file = $fileRepository->findById($attachment->fileId);

        // Rows first, in one transaction: the receipt row points at the
        // file, so the file row cannot go before it. The blob is
        // unlinked LAST inside that transaction, once every statement
        // that can fail (a foreign key, say) has succeeded and only the
        // commit is left: a file the disk will not release rolls the
        // whole receipt back — the receipt and its file are kept, as an
        // unattached receipt the treasurer still sees, and the journal
        // says so (issue #1705) — instead of leaving bytes whose record
        // is already gone, which nothing would ever find again. The
        // receipt is then stamped (issue #1875): a receipt with no movement
        // left is also what an unattached receipt nobody linked looks like,
        // so the stamp is what lets a later run tell them apart and try
        // again. Never the other way round: a real file is not removed for
        // a database change that could still fail (the row delete is
        // refused by a foreign key when another table holds the file — the
        // case this order exists for). What is left is the commit itself
        // failing after the unlink: the one window this order cannot close,
        // accepted because a commit of statements that all succeeded fails
        // only when the connection is lost.
        $pdo->beginTransaction();
        try {
            $attachmentRepository->delete($attachmentId);
            $fileRepository->delete($attachment->fileId);
            if ($file !== null) {
                $fileStorage->deleteBlob($file);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // After the rollback: the stamp must outlive it.
            $attachmentRepository->markPurgeFailed($attachmentId);
            $context->journal->log(
                'finance',
                'receipt_purge_failed',
                'warning',
                'Suppression du reçu orphelin échouée : le reçu et son fichier sont conservés.',
                ['attachment_id' => $attachmentId, 'error' => $e::class],
                null
            );

            return false;
        }

        return true;
    }

    private function scheduleNextRun(TaskContext $context): void
    {
        $schedulerRepository = new SchedulerRepository($context->connection->getPdo());
        $schedulerService = new SchedulerService($schedulerRepository);

        $existing = $schedulerService->find('finance', 'purge_old_movements', self::REFERENCE);
        if ($existing !== null && $existing['status'] === 'pending' && strtotime($existing['run_at']) > time()) {
            return;
        }

        $nextRun = new \DateTimeImmutable('+1 month');
        $schedulerService->rearm('finance', 'purge_old_movements', self::REFERENCE, $nextRun);
    }
}
