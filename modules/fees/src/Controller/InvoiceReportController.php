<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Fees\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Security\AuthSession;
use Core\Security\Role;
use Modules\Fees\Repository\InvoiceRepository;
use Modules\Fees\Service\InvoiceVerificationService;
use Modules\Fees\Value\NominativeDiscrepancy;
use Modules\Fees\Value\ReconstitutedLine;
use Modules\Fees\Value\StoredInvoice;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Twig\Environment;

/**
 * One invoice, checked against the roster the federation billed.
 *
 * Two tabs, and they answer two different questions: **how many** (the
 * reconstituted lines) and **who** (the nominative discrepancies). Running
 * them together is what produced, in the version this replaced, a screen
 * that said a section was one over and left a treasurer to work out which
 * of thirty children it was.
 *
 * Conforming lines are collapsed by default and counted, because a report
 * whose first screenful is forty rows of "conforme" hides the two that are
 * not.
 */
class InvoiceReportController extends AbstractController
{
    private const VIEWS = [
        'lignes' => 'Lignes reconstituées',
        'nominatif' => 'Écarts nominatifs',
    ];

    /**
     * The French word for each kind. The ORDER is
     * `NominativeDiscrepancy::ORDER`'s and lives there, so the export
     * cannot end up sorted differently from the screen; this map only
     * names them.
     */
    private const KIND_LABELS = [
        NominativeDiscrepancy::BILLED_BUT_LEAVING => 'Facturé mais parti',
        NominativeDiscrepancy::NOT_ON_INVOICE => 'Membre absent de la facture',
        NominativeDiscrepancy::DIFFERENT_SECTION => 'Section différente',
        NominativeDiscrepancy::DIFFERENT_CATEGORY => 'Catégorie différente',
        NominativeDiscrepancy::BREVET_REDUCTION_MISSING => 'Réduction breveté non appliquée',
    ];

    public function __construct(
        protected Environment $twig,
        private InvoiceRepository $invoices,
        private InvoiceVerificationService $verification,
        private ScoutYearResolver $scoutYearResolver,
        private JournalService $journal
    ) {
    }

    /**
     * GET /admin/fees/factures/{id}
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $invoice = $this->invoiceOr404($params);
        if (!$invoice instanceof StoredInvoice) {
            return $invoice;
        }

        $view = (string) $request->getQuery('vue', 'lignes');
        if (!array_key_exists($view, self::VIEWS)) {
            $view = 'lignes';
        }

        $report = $this->verification->report($invoice, includeNames: $view === 'nominatif');
        $lines = $report->lines;
        $discrepancies = $report->nominativeDiscrepancies;

        return $this->render('@fees/invoice_report.html.twig', [
            'invoice' => $invoice,
            'view' => $view,
            'views' => self::VIEWS,
            'report' => $report,
            'view_counts' => [
                'lignes' => count(array_filter($lines, static fn(ReconstitutedLine $l): bool => !$l->allChecksMatch())),
                'nominatif' => count($discrepancies),
            ],
            'lines' => $lines,
            'conforming_count' => count(array_filter(
                $lines,
                static fn(ReconstitutedLine $l): bool => $l->allChecksMatch()
            )),
            'discrepancies' => $discrepancies,
            'kind_labels' => self::KIND_LABELS,
            'unmatched_people' => $report->unmatchedPeopleCount,
            'has_unnamed_lines' => $report->hasUnnamedLines,
            'snapshot_gap_days' => $this->verification->snapshotDateGapInDays($invoice),
            'breadcrumb_current' => 'Facture ' . $invoice->documentNumber,
        ]);
    }

    /**
     * GET /admin/fees/factures/{id}/export
     *
     * @param array<string, string> $params
     */
    public function export(Request $request, array $params): Response
    {
        $invoice = $this->invoiceOr404($params);
        if (!$invoice instanceof StoredInvoice) {
            return $invoice;
        }

        $xlsx = $this->buildXlsx($invoice);

        $this->journal->log(
            'fees',
            'fees_invoice_report_exported',
            'info',
            'Export du rapport de vérification d\'une facture',
            ['invoice_id' => $invoice->id, 'scout_year_id' => $invoice->scoutYearId],
            AuthSession::getUserAccountId()
        );

        return \Core\Http\SpreadsheetResponse::download($xlsx, 'verification-facture.xlsx');
    }

    /**
     * Two detail sheets and an explicit verification-limits sheet, so a treasurer
     * reading the export recognises the screen they came from rather than
     * having to map one onto the other.
     */
    private function buildXlsx(StoredInvoice $invoice): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $report = $this->verification->report($invoice);
        $spreadsheet = new Spreadsheet();

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Lignes reconstituées');
        $this->writeRow($sheet, 1, [
            'Référence', 'Description', 'Section', 'P.U. (€)',
            'Quantité facturée', 'Quantité attendue', 'Écart', 'Écart (€)', 'Verdict',
            'P.U. attendu (€)', 'Écart de P.U. (€)', 'Limite du contrôle de quantité', 'Limite du contrôle de prix',
        ]);

        $rowNum = 2;
        foreach ($report->lines as $line) {
            $this->writeRow($sheet, $rowNum, [
                $line->reference,
                $line->descriptor,
                $line->sectionLabel ?? '',
                self::euros($line->unitPriceCents),
                (string) $line->billedQuantity,
                $line->expectedQuantity === null ? '' : (string) $line->expectedQuantity,
                $line->difference() === null ? '' : self::signed($line->difference()),
                $line->differenceCents() === null ? '' : self::euros($line->differenceCents()),
                $line->verdictLabel(),
                $line->expectedUnitPriceCents === null ? '' : self::euros($line->expectedUnitPriceCents),
                $line->unitPriceDifferenceCents() === null ? '' : self::euros($line->unitPriceDifferenceCents()),
                $line->quantityLimitLabel() ?? '',
                $line->priceLimitLabel() ?? '',
            ]);
            $rowNum++;
        }

        $nominative = $spreadsheet->createSheet();
        $nominative->setTitle('Écarts nominatifs');
        $this->writeRow($nominative, 1, [
            'Type d\'écart', 'Membre', 'Section facturée', 'Section dans Desk',
            'Catégorie facturée', 'Catégorie dans Desk', 'Incidence (€)',
        ]);

        $rowNum = 2;
        foreach ($report->nominativeDiscrepancies as $item) {
            $this->writeRow($nominative, $rowNum, [
                ($item->isInformation() ? 'Information — ' : '') . (self::KIND_LABELS[$item->kind] ?? $item->kind),
                trim($item->firstName . ' ' . $item->lastName),
                $item->billedSectionLabel ?? '',
                $item->rosterSectionLabel ?? '',
                $item->billedCategoryLabel ?? '',
                $item->rosterCategoryLabel ?? '',
                $item->costsNothingByNature()
                    ? 'Sans incidence'
                    : ($item->costCents === null ? '' : self::euros($item->costCents)),
            ]);
            $rowNum++;
        }

        $summary = $spreadsheet->createSheet();
        $summary->setTitle('Limites de vérification');
        $this->writeRow($summary, 1, ['État', $report->statusLabel()]);
        $this->writeRow($summary, 2, ['Lignes en écart', (string) $report->lineDiscrepancyCount()]);
        $this->writeRow($summary, 3, ['Constats nominatifs', (string) $report->nominativeDiscrepancyCount()]);
        $this->writeRow($summary, 4, ['Personnes non reconnues', (string) $report->unmatchedPeopleCount]);
        foreach ($report->limits as $index => $limit) {
            $this->writeRow($summary, $index + 5, ['Limite', $limit]);
        }
        $this->writeRow($summary, count($report->limits) + 5, [
            'Incidences', 'Les écarts de quantité, de prix et nominatifs ne doivent pas être additionnés entre eux.',
        ]);

        $spreadsheet->setActiveSheetIndex(0);
        return $spreadsheet;
    }

    /**
     * Every cell written explicitly as a string, including the numbers.
     *
     * A reference, a Desk section name or a member's name starting with
     * `=` must not become a live formula in the treasurer's spreadsheet
     * (SECURITY.md §23) — and a per-column exception is how one of them
     * eventually slips through, so there is none.
     *
     * @param string[] $values
     */
    private function writeRow(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $rowNum, array $values): void
    {
        foreach ($values as $index => $value) {
            $sheet->setCellValueExplicit([$index + 1, $rowNum], $value, DataType::TYPE_STRING);
        }
    }

    private static function euros(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ');
    }

    private static function signed(int $value): string
    {
        return $value > 0 ? '+' . $value : (string) $value;
    }

    /**
     * @param array<string, string> $params
     * @return StoredInvoice|Response the invoice, or the 404 to return instead
     */
    private function invoiceOr404(array $params): StoredInvoice|Response
    {
        $invoice = $this->invoices->findById((int) ($params['id'] ?? 0));
        // An invoice of another scout year is the same answer as one that
        // does not exist: the year a session is on is the year it reads.
        if ($invoice === null || $invoice->scoutYearId !== $this->effectiveYear()->id) {
            return $this->render('errors/404.html.twig')->setStatusCode(404);
        }

        return $invoice;
    }

    private function effectiveYear(): \Core\ScoutYear\EffectiveScoutYear
    {
        $role = Role::fromString(AuthSession::getRole());

        return $this->scoutYearResolver->getEffectiveYear(ScoutYearSession::getPreviewId(), $role);
    }
}
