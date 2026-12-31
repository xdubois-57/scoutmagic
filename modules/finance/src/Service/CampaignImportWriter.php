<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Database\TransactionScope;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Core\Service\DateInput;
use Modules\Finance\Api\CampaignImportInterface;
use Modules\Finance\Api\CarryingMovement;
use Modules\Finance\Api\CommunicationStanding;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Api\ImportedCampaign;
use Modules\Finance\Api\ImportedCampaignRow;
use Modules\Finance\Api\ImposedCommunicationInterface;
use Modules\Finance\Api\ImposedReceivable;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\Campaign;
use Modules\Finance\Repository\CampaignRepository;
use Modules\Finance\Repository\CampaignRowRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\MemberLookupRepository;

/**
 * The finance side of « Campagnes de paiement » (data migration, issue
 * #2273): see Api\CampaignImportInterface. What it writes is what
 * CampaignService::createFromFile() writes, except the communication,
 * imposed instead of made up, and the workbook, which does not exist.
 */
final class CampaignImportWriter extends ImportTargets implements CampaignImportInterface
{
    public function __construct(
        private \PDO $pdo,
        private CampaignRepository $campaigns,
        private CampaignRowRepository $rows,
        private MemberLookupRepository $members,
        private ExpectedReceivableRepository $receivables,
        private ImposedCommunicationInterface $imposed,
        private ReceivableAllocationService $allocations,
        private FinanceJournal $gestures,
        AccountRepository $accounts,
        CategoryRepository $categories,
        EncryptionService $encryption,
        ?JournalService $journal = null
    ) {
        parent::__construct($accounts, $categories, $encryption, $journal);
    }

    public function communicationStanding(string $communication, int $accountId): CommunicationStanding
    {
        return new CommunicationStanding($this->imposed->check($communication, $accountId));
    }

    public function accountIdOf(int $campaignId): ?int
    {
        return $this->campaigns->findById($campaignId)?->accountId;
    }

    public function createCampaign(ImportedCampaign $campaign): int
    {
        $label = trim($campaign->label);
        if ($label === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            throw new FinanceException('Le nom de la campagne est vide ou trop long.');
        }
        if ($this->accounts->findById($campaign->accountId) === null) {
            throw new FinanceException("Ce compte n'existe pas.");
        }

        $id = $this->campaigns->create(
            $label,
            $campaign->scoutYearId,
            $campaign->accountId,
            null,
            '',
            $campaign->mergeColumns,
            $campaign->actorUserAccountId
        );
        $this->journal?->log(
            'finance',
            'campaign_imported',
            'info',
            "Campagne de paiement reprise de l'ancien site",
            [
                'campaign_id' => $id,
                'account_id' => $campaign->accountId,
                'scout_year_id' => $campaign->scoutYearId,
                'origin' => 'data_migration',
            ],
            $campaign->actorUserAccountId
        );

        return $id;
    }

    public function addRow(int $campaignId, ImportedCampaignRow $row): int
    {
        $campaign = $this->campaigns->findById($campaignId);
        if ($campaign === null) {
            throw new FinanceException("Cette campagne n'existe pas.");
        }
        if ($row->amountCents <= 0 || $row->amountCents > self::MAX_AMOUNT_CENTS) {
            throw new FinanceException('Le montant de cette ligne est nul, négatif ou au-delà du plafond.');
        }
        if (!DateInput::isIso($row->reconcileFrom)) {
            throw new FinanceException('La date de début de cette campagne est illisible.');
        }
        // The person a merged record was merged into, as for a workbook.
        $memberId = $this->members->resolveIds([$row->memberId])[$row->memberId]
            ?? throw new FinanceException("Ce membre n'existe pas.");

        return TransactionScope::run($this->pdo, fn (): int => $this->writeRow($campaign, $row, $memberId));
    }

    private function writeRow(Campaign $campaign, ImportedCampaignRow $row, int $memberId): int
    {
        // The purge of a past season finds a campaign without a workbook by
        // its columns (Task\PurgeCampaignFilesHandler): a field no column
        // announces would be kept for ever.
        $unannounced = array_diff(array_map('strval', array_keys($row->mergeFields)), $campaign->mergeColumns);
        if ($unannounced !== []) {
            $columns = [...$campaign->mergeColumns, ...array_values($unannounced)];
            if (strlen((string) json_encode($columns, JSON_UNESCAPED_UNICODE)) > self::MAX_MERGE_BYTES) {
                throw new FinanceException('Les lignes de cette campagne ont trop de colonnes différentes.');
            }
            $this->campaigns->setMergeColumns($campaign->id, $columns);
        }

        $rowId = $this->rows->create(
            $campaign->id,
            $memberId,
            $row->amountCents,
            $row->sourceLine ?? 0,
            $row->mergeFields
        );
        if ($row->note !== null) {
            $this->rows->setNote($rowId, $row->note, $row->actorUserAccountId);
        }

        $receivableId = $this->raise($campaign, $row, $rowId);
        // An imposed receivable names nobody, and the family's own page
        // finds a campaign's payments by the member they name.
        $this->receivables->setMember($receivableId, $memberId);
        if ($row->waived) {
            $this->allocations->waive($receivableId, Role::SUPERADMIN, $row->actorUserAccountId);
            $this->gestures->allocationChanged(
                FinanceJournal::ACTION_WAIVE,
                null,
                $receivableId,
                null,
                $row->actorUserAccountId
            );
        }

        return $rowId;
    }

    private function raise(Campaign $campaign, ImportedCampaignRow $row, int $rowId): int
    {
        // Read now, never at the analysis: raise() refuses a list that moved.
        $found = $this->imposed->check($row->communication, $campaign->accountId);
        [, $receivableId] = $this->imposed->raise(new ImposedReceivable(
            sourceModule: CampaignService::SOURCE_MODULE,
            sourceReferenceId: $rowId,
            accountId: $campaign->accountId,
            amountCents: $row->amountCents,
            communication: $row->communication,
            // No label, as in CampaignService: the member names the payer.
            label: null,
            categoryId: $row->categoryId,
            attach: array_map(
                static fn (CarryingMovement $m): int => $m->transactionId,
                (new CommunicationStanding($found))->paying($row->reconcileFrom)
            ),
            fingerprint: $found->fingerprint(),
            actorUserAccountId: $row->actorUserAccountId
        ));

        return $receivableId;
    }
}
