<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\File\EncryptedFileStorageService;
use Core\Journal\JournalService;
use Core\Security\Role;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\File\FinanceAccountOwnershipChecker;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\Campaign;
use Modules\Finance\Repository\CampaignRepository;
use Modules\Finance\Repository\CampaignRow;
use Modules\Finance\Repository\CampaignRowRepository;

/**
 * Creating a payment campaign, and the four gestures that follow it:
 * closing it, marking the families notified, writing the treasurers'
 * note on one line, and forgetting the source spreadsheet once its
 * retention has run out.
 *
 * A campaign invoices an amount to each member of a list and follows the
 * payments. **One receivable per member** — a family of three receives
 * three requests, each with its own structured communication. The
 * household decides the tariff; it never decides the receivable, which
 * is what makes a transfer identifiable when it lands. The federation's
 * own invoice is nominative for the same reason.
 *
 * Each row is the `source_reference_id` of the receivable it produces,
 * under `source_module = 'finance'` — never a `'manual'` catch-all,
 * which would make the receivable's origin unreadable the moment there
 * were two kinds of them.
 *
 * Nothing here is a draft: the receivables exist from the import
 * onwards, so there is nothing a draft could usefully hold back. Two
 * states, open and closed, and closing freezes the campaign without
 * hiding it: the three gestures that ask a family for money — the
 * reminder draft, the notification, the sheet of labels — are refused
 * ({@see requireOpenCampaign()}), and its unpaid receivables leave the
 * family surfaces (Service\ReceivableCampaigns). Reopening undoes both,
 * because neither wrote anything but the status.
 */
class CampaignService
{
    public const SOURCE_MODULE = 'finance';
    /** The width of `finance_campaigns.label`. */
    public const MAX_LABEL_LENGTH = 150;

    /** The gestures a closed campaign refuses — the `action` its journal line names. */
    public const ACTION_REMINDER = 'reminder';
    public const ACTION_NOTIFY = 'notify';
    public const ACTION_LABELS = 'labels';

    /**
     * What the treasurer reads when a closed campaign refuses a gesture:
     * what is refused, why, and the way back.
     */
    private const REFUSED_WHEN_CLOSED = [
        self::ACTION_REMINDER => 'Cette campagne est clôturée : elle ne prépare plus de brouillon de rappel. '
            . 'Rouvrez-la pour en préparer un.',
        self::ACTION_NOTIFY => 'Cette campagne est clôturée : elle ne notifie plus les familles. '
            . 'Rouvrez-la pour les notifier.',
        self::ACTION_LABELS => "Cette campagne est clôturée : elle ne produit plus d'étiquettes. "
            . 'Rouvrez-la pour les imprimer.',
    ];

    private const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    private const STORAGE_SUBDIRECTORY = 'finance/campaigns';

    public function __construct(
        private \PDO $pdo,
        private CampaignRepository $campaigns,
        private CampaignRowRepository $rows,
        private CampaignImportService $importService,
        private ExpectedReceivableInterface $receivables,
        private StructuredCommunicationService $communications,
        private AccountRepository $accountRepository,
        private AccountVisibility $accountVisibility,
        private EncryptedFileStorageService $fileStorage,
        private JournalService $journal
    ) {
    }

    /**
     * Reads the file, and only if every one of its lines resolves does it
     * create anything.
     *
     * The whole thing runs in one database transaction: a campaign whose
     * rows landed but whose receivables did not would look complete and
     * collect nothing, and nobody would find out until somebody wondered
     * why a family was never asked. The uploaded file is stored first,
     * outside the transaction, and deleted again if the transaction
     * fails — a filesystem cannot roll back, so the order is: write the
     * bytes, write the rows, and undo the bytes by hand on the way out.
     *
     * @throws CampaignImportException when the file is refused — nothing
     *         at all is created in that case
     * @throws FinanceException when the label, the account, the category
     *         or the season is not usable
     */
    public function createFromFile(
        string $label,
        int $scoutYearId,
        int $accountId,
        int $categoryId,
        string $filePath,
        string $originalFilename,
        Role $viewerRole,
        ?int $actorUserAccountId,
        ?\Closure $onCreated = null
    ): int {
        $label = trim($label);
        if ($label === '') {
            throw new FinanceException('Donnez un nom à la campagne.');
        }
        if (mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            throw new FinanceException('Le nom de la campagne est trop long (150 caractères au maximum).');
        }

        $account = $this->accountRepository->findById($accountId);
        if ($account === null || !$this->accountVisibility->isVisibleTo($account, $viewerRole)) {
            throw new FinanceException("Ce compte n'existe pas ou ne vous est pas accessible.");
        }

        // Read and validate BEFORE storing anything: a refused file must
        // leave no trace at all, not even an orphan blob on disk.
        try {
            $import = $this->importService->read($filePath);
        } catch (CampaignImportException $e) {
            $this->journalRefusal($e, $accountId, $scoutYearId, $actorUserAccountId);
            throw $e;
        }

        $contents = @file_get_contents($filePath);
        if ($contents === false) {
            throw new FinanceException("Le fichier chargé n'a pas pu être relu.");
        }

        // The workbook is the unit's list of the people concerned, often
        // with their parents' addresses and telephones: it is served under
        // the account's own rule, like a receipt (issue #1111) — the
        // account's floor, and File\FinanceAccountOwnershipChecker for
        // visibility and the treasurer rule. A flat `intendant` used to
        // hand it to every intendant, account visible or not.
        $fileId = $this->fileStorage->store(
            $contents,
            self::XLSX_MIME,
            $originalFilename,
            self::STORAGE_SUBDIRECTORY,
            $account->roleMinView,
            'finance',
            $actorUserAccountId,
            null,
            FinanceAccountOwnershipChecker::OWNER_TYPE,
            $account->id
        );

        $this->pdo->beginTransaction();
        try {
            $campaignId = $this->campaigns->create(
                $label,
                $scoutYearId,
                $accountId,
                $fileId,
                $originalFilename,
                $import->mergeColumns,
                $actorUserAccountId
            );

            foreach ($import->rows as $row) {
                $rowId = $this->rows->create(
                    $campaignId,
                    $row['member_id'],
                    $row['amount_cents'],
                    $row['line'],
                    $row['merge_data']
                );

                $this->communications->issue(
                    fn (string $communication): int => $this->receivables->createReceivable(
                        self::SOURCE_MODULE,
                        $rowId,
                        $accountId,
                        $row['amount_cents'],
                        $communication,
                        // No label: the payer is named by member_id, and a
                        // decrypted name repeated here would be one more copy
                        // of the same personal data for no reader.
                        null,
                        // Where these payments are booked (issue #838): the
                        // category picked with the account, for every line.
                        $categoryId,
                        $row['member_id']
                    )
                );
            }

            // In the transaction: a campaign and the token that made it
            // are kept together or not at all (Core\Creation, #2144).
            if ($onCreated !== null) {
                $onCreated($campaignId);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            // tryDelete(): a file that cannot be removed must not replace the
            // failure being reported (issue #1705) — its record is kept.
            $this->fileStorage->tryDelete($fileId);
            throw $e;
        }

        $this->journal->log(
            'finance',
            'campaign_created',
            'info',
            'Campagne de paiement créée',
            [
                'campaign_id' => $campaignId,
                'account_id' => $accountId,
                'scout_year_id' => $scoutYearId,
                'rows' => $import->count(),
                // Always 0, and said rather than left out: a file is
                // accepted whole or refused whole, so a campaign that
                // exists was refused nothing (campaign_import_refused
                // carries the other case).
                'rows_refused' => 0,
                'total_cents' => $import->totalCents(),
            ],
            $actorUserAccountId
        );

        return $campaignId;
    }

    /**
     * A file refused on its lines leaves a journal line of its own — how
     * many lines it held and how many were refused, never what they said:
     * a refused line carries a name and an amount, and neither belongs in
     * the journal. A refusal about the file as a whole (no amount column,
     * not a workbook) has no lines to count, and is only shown on screen.
     */
    private function journalRefusal(
        CampaignImportException $refusal,
        int $accountId,
        int $scoutYearId,
        ?int $actorUserAccountId
    ): void {
        if ($refusal->lines === []) {
            return;
        }

        $this->journal->log(
            'finance',
            'campaign_import_refused',
            'warning',
            'Fichier de campagne de paiement refusé',
            [
                'account_id' => $accountId,
                'scout_year_id' => $scoutYearId,
                'rows' => $refusal->rowsRead,
                'rows_refused' => count(array_unique(array_column($refusal->lines, 'line'))),
            ],
            $actorUserAccountId
        );
    }

    /**
     * @throws FinanceException
     */
    public function close(int $campaignId, Role $viewerRole, ?int $actorUserAccountId): void
    {
        $campaign = $this->requireCampaign($campaignId, $viewerRole);

        $this->campaigns->setStatus($campaign->id, Campaign::STATUS_CLOSED, date('Y-m-d H:i:s'));
        $this->journal->log(
            'finance',
            'campaign_closed',
            'info',
            'Campagne de paiement clôturée',
            ['campaign_id' => $campaign->id],
            $actorUserAccountId
        );
    }

    /**
     * @throws FinanceException
     */
    public function reopen(int $campaignId, Role $viewerRole, ?int $actorUserAccountId): void
    {
        $campaign = $this->requireCampaign($campaignId, $viewerRole);

        $this->campaigns->setStatus($campaign->id, Campaign::STATUS_OPEN, null);
        $this->journal->log(
            'finance',
            'campaign_reopened',
            'info',
            'Campagne de paiement rouverte',
            ['campaign_id' => $campaign->id],
            $actorUserAccountId
        );
    }

    /**
     * The treasurers' own note on one receivable, **never visible to the
     * family**. A blank note clears it.
     *
     * The journal records the row's id and nothing else: a note is free
     * text about a person, and the whole point of a journal is that it
     * can be read by somebody who has no business reading that.
     *
     * @throws FinanceException
     */
    public function setNote(int $rowId, ?string $note, Role $viewerRole, ?int $actorUserAccountId): void
    {
        $row = $this->rows->findById($rowId);
        if ($row === null) {
            throw new FinanceException("Cette créance n'existe pas.");
        }
        $this->requireCampaign($row->campaignId, $viewerRole);

        $this->rows->setNote($row->id, $note, $actorUserAccountId);
    }

    /**
     * Refuses a receivable that came from somewhere other than this campaign.
     *
     * **The route carried both ids and compared neither** (issue #582).
     * `POST /finance/campaigns/{id}/receivables/{receivableId}/waive` resolved
     * the campaign, then waived the receivable, and nothing tied the two: a
     * receivable of campaign B was waivable through campaign A's route as soon
     * as the caller could see B's account — which two campaigns booked against
     * the unit's account share. The controller's own comment claimed the
     * opposite from the start, which is how it lasted.
     *
     * **It was never an escalation**, and that is why it needed a test rather
     * than an alarm: `Service\ReceivableAllocationService` applies the same
     * `AccountVisibility` predicate as every other finance screen, so this
     * route reached nothing the reconciliation page would have refused. What
     * broke was the route's own promise — the journal recorded a waiver « in »
     * a campaign the receivable does not belong to, and the redirect sent the
     * treasurer to a screen where the effect is invisible.
     *
     * **The sentence is the issue's own, and deliberately NOT « Cette créance
     * n'existe pas. »** — the sentence {@see requireCampaign()} and
     * `ReceivableAllocationService`'s own guard use for a subject the caller
     * may not see, this module's standing posture against enumeration. That
     * posture does not reach this case, for a reason that follows from the
     * order the controller calls these in: the receivable's visibility is
     * settled BEFORE this method runs, so reaching this refusal at all proves
     * the caller may see the receivable — it is on their reconciliation page.
     * Denying the existence of something they are looking at conceals nothing
     * and states something false, which is the very defect that opened this
     * issue. Nor can the order leak: the strictly narrower check answers
     * first, so a caller who may NOT see the receivable is told « n'existe
     * pas » whether or not the campaign mismatches too. That ordering carries
     * the argument, so a test pins it rather than a comment asserting it
     * (`CampaignControllerTest::testAReceivableOutOfReachAndOfAnotherCampaignIsRefusedForBeingOutOfReach`).
     *
     * The campaign is resolved FROM the row, the direction {@see setNote()}
     * already uses and the one an id pairing cannot fool.
     *
     * @throws FinanceException
     */
    public function requireReceivableSourceOfCampaign(
        int $campaignId,
        string $sourceModule,
        int $sourceReferenceId
    ): void {
        // A receivable booked by another module has no campaign row at all,
        // and its reference id would otherwise be read against the wrong table.
        if ($sourceModule !== self::SOURCE_MODULE) {
            throw new FinanceException("Cette créance n'appartient pas à cette campagne.");
        }

        $row = $this->rows->findById($sourceReferenceId);
        if ($row === null || $row->campaignId !== $campaignId) {
            throw new FinanceException("Cette créance n'appartient pas à cette campagne.");
        }
    }

    /**
     * @throws FinanceException
     */
    public function requireCampaign(int $campaignId, Role $viewerRole): Campaign
    {
        $campaign = $this->campaigns->findById($campaignId);
        if ($campaign === null) {
            throw new FinanceException("Cette campagne n'existe pas.");
        }

        // Same predicate as every other finance page: a campaign booked
        // against a section's account belongs to that section's
        // treasurer, here as anywhere else.
        if (!$this->accountVisibility->isVisibleTo(
            $this->accountRepository->findById($campaign->accountId),
            $viewerRole
        )) {
            throw new FinanceException("Cette campagne n'existe pas.");
        }

        return $campaign;
    }

    /**
     * The campaign, provided it still asks families for money — what the
     * reminder draft, the notification and the sheet of labels go through.
     *
     * **Closing has to mean what its dialog says** (issue #1436): « les
     * rappels s'arrêtent ». It used to change the status and nothing else,
     * so every one of those gestures stayed one click away on a campaign the
     * treasurer believed frozen. Hiding the buttons is the screen's half;
     * this is the half a stale page, a second tab or a hand-made POST meets.
     *
     * A refusal is journalled (`campaign_action_refused_closed`, info) with
     * the action and the acting account: it is not an error, but a gesture
     * somebody tried on a campaign they may not know was closed, which is
     * worth being able to find when « le rappel ne part pas » is reported.
     *
     * No lock: the status is read, then the gesture runs. A close landing
     * between the two lets one last draft or sheet through — money is never
     * moved by any of them, and the treasurer who pressed the button is the
     * one holding the result.
     *
     * @param self::ACTION_* $action
     * @throws FinanceException when the campaign is unknown, out of reach
     *         or closed
     */
    public function requireOpenCampaign(
        int $campaignId,
        Role $viewerRole,
        string $action,
        ?int $actorUserAccountId
    ): Campaign {
        $campaign = $this->requireCampaign($campaignId, $viewerRole);
        if ($campaign->isOpen()) {
            return $campaign;
        }

        $this->journal->log(
            'finance',
            'campaign_action_refused_closed',
            'info',
            'Geste refusé sur une campagne clôturée',
            ['campaign_id' => $campaign->id, 'action' => $action],
            $actorUserAccountId
        );

        throw new FinanceException(self::REFUSED_WHEN_CLOSED[$action]);
    }

    /**
     * Records that the treasurer has told the families. Not the creation
     * of the campaign: the reminder leaves by hand from the mass-mail
     * draft, so a notification sent at import time would announce a
     * message nobody has written yet.
     *
     * Refused on a closed campaign ({@see requireOpenCampaign()}): the mark
     * is what the notification hangs on, so refusing it here refuses both.
     *
     * @throws FinanceException
     */
    public function markNotified(int $campaignId, Role $viewerRole, ?int $actorUserAccountId): Campaign
    {
        $campaign = $this->requireOpenCampaign($campaignId, $viewerRole, self::ACTION_NOTIFY, $actorUserAccountId);

        $this->campaigns->markNotified($campaign->id, date('Y-m-d H:i:s'), $actorUserAccountId);

        $refreshed = $this->campaigns->findById($campaign->id);
        \assert($refreshed !== null);

        return $refreshed;
    }

    /**
     * Deletes a campaign's source spreadsheet and the columns copied out
     * of it, once its scout year has fallen out of the retention window.
     *
     * The campaign, its rows, its amounts and its receivables all stay:
     * they are the financial history, and nothing about them was ever
     * temporary. What goes is the personal data the file carried and the
     * copy of it kept for the merge variables — keeping the copy would
     * make the deletion of the file decorative.
     */
    public function forgetSourceFile(Campaign $campaign): void
    {
        if ($campaign->sourceFileId !== null) {
            $this->fileStorage->delete($campaign->sourceFileId);
        }

        $this->rows->forgetMergeDataForCampaign($campaign->id);
        $this->campaigns->forgetSourceFile($campaign->id);
    }

    /**
     * @return CampaignRow[]
     */
    public function rowsOf(int $campaignId): array
    {
        return $this->rows->findByCampaignId($campaignId);
    }
}
