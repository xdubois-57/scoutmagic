<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Privacy;

use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacyRows;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Modules\Finance\Repository\FinancePrivacyRepository;

/**
 * What the finance module holds on a member, copied and erased
 * (docs/privacy/inventory.md, « finance », and section 5).
 *
 * - A **campaign line** is anonymised: `finance_campaign_rows.member_id`
 *   has no cascade and would stop the core from deleting the member, so it
 *   becomes NULL (the column is nullable for this alone), with the
 *   spreadsheet's columns and the treasurer's note. The amount and its
 *   receivable stay in the campaign's totals.
 * - A **receivable** is anonymised the same way: amounts, communication
 *   and allocations stay — an allocation is never deleted (#1442).
 * - **Bank movements and receipts** are accounting: kept until their
 *   fiscal year is purged, and not searchable by person, hence a count
 *   the preview cannot give.
 */
final class FinancePersonalDataProvider implements PersonalDataProvider
{
    private const CAMPAIGN_ROWS = 'campaign_rows';
    private const RECEIVABLES = 'receivables';
    private const ACCOUNTING = 'accounting_records';

    private FinancePrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new FinancePrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'finance';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $members = $subject->memberIds();

        return new PersonalDataExport([
            new PersonalDataBlock('Demandes de paiement d\'une campagne', array_map(static fn(array $row): array => [
                'Campagne' => $row['campaign'],
                'Année scoute' => $row['year'],
                'Montant demandé (€)' => self::euros($row['amount_cents']),
                'Colonnes du fichier de campagne' => self::columns($row['columns']),
                'Note du trésorier' => $row['has_note'] ? 'oui' : 'non',
            ], $this->repository->campaignRowsOf($members)), 'Le contenu de la note écrite par les trésoriers n\'est '
                . 'pas joint à cette copie : sa communication se décide lors de la demande d\'accès.'),
            new PersonalDataBlock('Sommes attendues', array_map(static fn(array $row): array => [
                'Libellé' => $row['label'],
                'Montant attendu (€)' => self::euros($row['amount_due_cents']),
                'Communication' => $row['communication'],
                'Demandé le' => $row['created_at'],
            ], $this->repository->receivablesOf($members))),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $members = $subject->memberIds();
        if ($members === []) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::CAMPAIGN_ROWS,
                'Lignes d\'une campagne de paiement : votre nom, les colonnes du fichier et la note du trésorier '
                    . '(le montant reste)',
                ErasureAction::Anonymise,
                $this->repository->countCampaignRowsOf($members)
            ),
            new ErasurePreviewLine(
                self::RECEIVABLES,
                'Sommes attendues : votre nom et le libellé (les montants et les paiements restent)',
                ErasureAction::Anonymise,
                $this->repository->countReceivablesOf($members)
            ),
            new ErasurePreviewLine(
                self::ACCOUNTING,
                'Mouvements bancaires et justificatifs qui pourraient vous nommer',
                ErasureAction::Keep,
                null,
                'Pièces comptables : conservées jusqu\'à la suppression de leur exercice, à la fin du délai de '
                    . 'conservation des comptes de l\'unité.'
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $members = $subject->memberIds();
        $anonymised = 0;
        if ($plan->covers(self::CAMPAIGN_ROWS)) {
            $anonymised += $this->repository->anonymiseCampaignRowsOf($members);
        }
        if ($plan->covers(self::RECEIVABLES)) {
            $anonymised += $this->repository->anonymiseReceivablesOf($members);
        }

        return new ErasureResult(0, $anonymised);
    }

    private static function euros(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '');
    }

    /** The spreadsheet's columns, as « en-tête : valeur » lines. */
    private static function columns(?string $json): ?string
    {
        if ($json === null || $json === PrivacyRows::UNREADABLE) {
            return $json;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return PrivacyRows::UNREADABLE;
        }
        $lines = [];
        foreach ($decoded as $header => $value) {
            $lines[] = $header . ' : ' . (is_scalar($value) ? (string) $value : '');
        }

        return implode("\n", $lines);
    }
}
