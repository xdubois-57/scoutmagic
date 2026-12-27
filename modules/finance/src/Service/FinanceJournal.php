<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Journal\JournalService;

/**
 * The journal lines of a bank statement import and of the hand-made
 * changes to who paid what (issue #1455), declared in one place.
 *
 * **Why it exists.** A parent says « j'ai payé le 3, l'inscription reste en
 * attente », and support has to know whether a statement covering the 3rd
 * was imported, by whom, with how many new lines, whether accounts of the
 * file were set aside, and who attached, split or detached a payment since.
 * None of it was written anywhere: these lines are the answer.
 *
 * **What they may say** (ARCHITECTURE.md §8.6): internal ids, counts, amounts
 * in cents and closed reason codes. Never an IBAN, a file name, a structured
 * communication, a movement's label or anybody's name, and never a refusal's
 * own sentence — it may name an account. Every line carries the acting
 * account as its user id.
 *
 * **A trace, never a gate** — the pattern of Mail\MailReceiptTrace. Every
 * line is written after what it describes has committed, so a journal that
 * cannot be written must not turn a statement that imported, or a payment
 * that was attached, into an error page: the failure goes to the PHP error
 * log and the gesture stands.
 *
 * The event types are spelled as literals in each `log()` call rather than
 * through the constants below: `Tests\Architecture\JournalLevelsTest` reads
 * the level of every journal call whose category and type are both string
 * literals, and a constant in second place would hide these from it.
 */
class FinanceJournal
{
    public const STATEMENT_IMPORTED = 'statement_imported';
    public const STATEMENT_IMPORT_REFUSED = 'statement_import_refused';
    public const STATEMENT_IMPORT_FOLLOWUP_FAILED = 'statement_import_followup_failed';
    public const ALLOCATION_CHANGED = 'allocation_changed';
    public const CAMPAIGN_FAMILIES_NOTIFIED = 'campaign_families_notified';

    /** The `action` codes of {@see ALLOCATION_CHANGED}. */
    public const ACTION_ALLOCATE = 'allocate';
    public const ACTION_SPLIT = 'split';
    public const ACTION_DETACH = 'detach';
    public const ACTION_WAIVE = 'waive';
    public const ACTION_REFUND = 'refund';
    public const ACTION_TRANSFER = 'transfer';
    public const ACTION_NOT_A_RECEIVABLE = 'not_a_receivable';

    private const ACTION_SENTENCES = [
        self::ACTION_ALLOCATE => 'paiement rattaché à une créance',
        self::ACTION_SPLIT => 'virement réparti entre des créances',
        self::ACTION_DETACH => 'paiement détaché d\'une créance',
        self::ACTION_WAIVE => 'créance abandonnée',
        self::ACTION_REFUND => 'trop-perçu marqué à rembourser',
        self::ACTION_TRANSFER => 'trop-perçu imputé sur une autre créance',
        self::ACTION_NOT_A_RECEIVABLE => 'paiement déclaré sans créance',
    ];

    public function __construct(private ?JournalService $journal = null)
    {
    }

    /**
     * One uploaded file, written. $importId is the upload id the file's
     * bookkeeping rows share (`finance_statement_imports.upload_id`), null
     * when every account of the file was set aside and nothing was written.
     *
     * The set-aside accounts are counted per reason code, every code
     * present: their IBANs are exactly what this line may not carry. The
     * lines left out are counted per account id (issue #2073), only the
     * accounts that have some: no date, amount or status of the bank's.
     */
    public function statementImported(?string $importId, ImportResult $result, ?int $actorUserAccountId): void
    {
        $skipped = array_fill_keys(SkippedAccount::REASONS, 0);
        foreach ($result->skipped as $account) {
            $skipped[$account->reason] = ($skipped[$account->reason] ?? 0) + 1;
        }

        $withoutReference = [];
        $refusedStatus = [];
        $redated = [];
        $redatedLines = [];
        $labelsRepaired = [];
        $labelsToCheck = [];
        $openingsAdjusted = [];
        $balanceGaps = [];
        foreach ($result->accounts as $outcome) {
            // Ids and dates only: a journal line carries no bank data.
            foreach ($outcome->redatedLines as ['id' => $id, 'from' => $from, 'to' => $to]) {
                $redatedLines[] = ['transaction_id' => $id, 'from' => $from, 'to' => $to];
            }
            $withoutReference[$outcome->account->id] = count($outcome->linesWithoutReference());
            $refusedStatus[$outcome->account->id] =
                count($outcome->unimported) - $withoutReference[$outcome->account->id];
            $redated[$outcome->account->id] = $outcome->linesRedated;
            // Counts only: the labels are bank data (issue #2159).
            $labelsRepaired[$outcome->account->id] = $outcome->labelsRepaired;
            $labelsToCheck[$outcome->account->id] = $outcome->labelsToCheck;
            if ($outcome->balanceDiscrepancy !== null) {
                $balanceGaps[$outcome->account->id] = (int) round($outcome->balanceDiscrepancy * 100);
            }
            if ($outcome->typedAdjustments !== []) {
                $openingsAdjusted[] = $outcome->account->id;
            }
        }
        $withoutReference = array_filter($withoutReference);
        $redated = array_filter($redated);
        $labelsRepaired = array_filter($labelsRepaired);
        $labelsToCheck = array_filter($labelsToCheck);
        $refusedStatus = array_filter($refusedStatus);

        $this->write(
            self::STATEMENT_IMPORTED,
            fn (JournalService $journal) => $journal->log(
                'finance',
                'statement_imported',
                'info',
                sprintf(
                    'Extrait bancaire importé : %d compte(s) alimenté(s), %d ligne(s) nouvelle(s), '
                    . '%d déjà présente(s), %d compte(s) écarté(s), %d ligne(s) ignorée(s) sans référence, '
                    . '%d au statut autre que « Accepté », %d ligne(s) déjà présente(s) dont la date a changé, '
                    . '%d libellé(s) arrondi(s) réparé(s), %d à vérifier',
                    count($result->accounts),
                    $result->linesNew(),
                    $result->linesDuplicate(),
                    count($result->skipped),
                    array_sum($withoutReference),
                    array_sum($refusedStatus),
                    array_sum($redated),
                    array_sum($labelsRepaired),
                    array_sum($labelsToCheck)
                ),
                [
                    'import_id' => $importId,
                    'account_ids' => array_map(
                        static fn (AccountImportOutcome $outcome): int => $outcome->account->id,
                        $result->accounts
                    ),
                    'new_lines' => $result->linesNew(),
                    'duplicate_lines' => $result->linesDuplicate(),
                    'skipped_accounts' => $skipped,
                    'lines_without_reference' => $withoutReference,
                    'lines_refused_status' => $refusedStatus,
                    'lines_redated' => $redated,
                    'redated_lines' => $redatedLines,
                    'labels_repaired' => $labelsRepaired,
                    'labels_to_check' => $labelsToCheck,
                    'opening_balance_adjusted' => $openingsAdjusted,
                    // Cents between the balance given and the one calculated.
                    'balance_gap_cents' => $balanceGaps,
                ],
                $actorUserAccountId
            )
        );
    }

    /**
     * A file refused before anything was written. $reason is one of
     * {@see StatementImportRefused}'s codes — the refusal's sentence stays
     * on the screen, it may name an account.
     */
    public function statementImportRefused(string $reason, ?int $actorUserAccountId): void
    {
        $this->write(
            self::STATEMENT_IMPORT_REFUSED,
            fn (JournalService $journal) => $journal->log(
                'finance',
                'statement_import_refused',
                'warning',
                'Import d\'extrait bancaire refusé (motif : ' . $reason . ')',
                ['reason' => $reason],
                $actorUserAccountId
            )
        );
    }

    /**
     * A step that runs after the import committed failed — the statement
     * is in, what that step should have done is not. The exception's class
     * only: its message may quote a movement.
     */
    public function statementImportFollowupFailed(
        ?string $importId,
        int $accountId,
        string $step,
        \Throwable $error,
        ?int $actorUserAccountId
    ): void {
        $this->write(
            self::STATEMENT_IMPORT_FOLLOWUP_FAILED,
            fn (JournalService $journal) => $journal->log(
                'finance',
                'statement_import_followup_failed',
                'error',
                'Extrait bancaire importé, mais une étape qui suit l\'import a échoué (' . $step . ')',
                [
                    'import_id' => $importId,
                    'account_id' => $accountId,
                    'step' => $step,
                    'error_class' => $error::class,
                ],
                $actorUserAccountId
            )
        );
    }

    /**
     * A hand-made change to an allocation, once it has committed.
     * $transactionId is null for a gesture on a receivable alone (a waiver,
     * a refund request, a surplus moved), $receivableId for a gesture on a
     * movement alone (« ne correspond pas à une créance »), $amountCents for
     * a gesture that moves no stated amount.
     *
     * @param array<string, int> $extra further ids, e.g. the target of a transfer
     */
    public function allocationChanged(
        string $action,
        ?int $transactionId,
        ?int $receivableId,
        ?int $amountCents,
        ?int $actorUserAccountId,
        array $extra = []
    ): void {
        $this->write(
            self::ALLOCATION_CHANGED,
            fn (JournalService $journal) => $journal->log(
                'finance',
                'allocation_changed',
                'info',
                'Imputation modifiée : ' . (self::ACTION_SENTENCES[$action] ?? $action),
                [
                    'action' => $action,
                    'transaction_id' => $transactionId,
                    'receivable_id' => $receivableId,
                    'amount_cents' => $amountCents,
                ] + $extra,
                $actorUserAccountId
            )
        );
    }

    /**
     * « Notifier les familles », done: the campaign and how many accounts
     * heard about it. The per-send `notification_sent` line core writes
     * carries no campaign; this one ties it to it.
     */
    public function campaignFamiliesNotified(int $campaignId, int $accounts, ?int $actorUserAccountId): void
    {
        $this->write(
            self::CAMPAIGN_FAMILIES_NOTIFIED,
            fn (JournalService $journal) => $journal->log(
                'finance',
                'campaign_families_notified',
                'info',
                sprintf('Familles notifiées pour la campagne #%d : %d compte(s)', $campaignId, $accounts),
                ['campaign_id' => $campaignId, 'accounts' => $accounts],
                $actorUserAccountId
            )
        );
    }

    /**
     * @param \Closure(JournalService): void $line
     */
    private function write(string $type, \Closure $line): void
    {
        if ($this->journal === null) {
            return;
        }

        try {
            $line($this->journal);
        } catch (\Throwable $e) {
            // The gesture this line describes has committed; losing its
            // trace is the lesser harm. The type and the exception class
            // only — nothing of the context reaches the PHP log either.
            error_log(sprintf('ScoutMagic finance: could not journal %s (%s)', $type, $e::class));
        }
    }
}
