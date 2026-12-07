<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the finance module holds on one member, for its RGPD provider: the
 * payment-campaign lines that name them, and the receivables raised for
 * them (by a campaign or by another module).
 *
 * The bank movements and receipts are not here: they name a counterparty
 * in encrypted free text that no index can find by person — and they are
 * accounting, kept until their fiscal year is purged.
 */
class FinancePrivacyRepository
{
    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * The campaign lines of these members. Whether a treasurer's note
     * exists, never its text: it is what the treasurers tell each other
     * about the person, and staff free text about a person stays out of any
     * copy — the note is not even read here.
     *
     * @param list<int> $memberIds
     * @return list<array{campaign: string, year: string, amount_cents: int, columns: ?string, has_note: bool}>
     */
    public function campaignRowsOf(array $memberIds): array
    {
        return array_map(fn(array $row): array => [
            'campaign' => (string) $row['campaign'],
            'year' => (string) $row['year_label'],
            'amount_cents' => (int) $row['amount_cents'],
            'columns' => $row['merge_data'] === null
                ? null
                : $this->rows->decrypt($row['merge_data'], 'finance_campaign_rows.merge_data'),
            'has_note' => (bool) $row['has_note'],
        ], $this->rows->fetchAll(
            'SELECT c.label AS campaign, y.label AS year_label, r.amount_cents, r.merge_data,
                    r.note IS NOT NULL AS has_note
             FROM finance_campaign_rows r
             JOIN finance_campaigns c ON c.id = r.campaign_id
             JOIN scout_years y ON y.id = c.scout_year_id
             WHERE r.member_id IN ({in}) ORDER BY r.id',
            $memberIds
        ));
    }

    /** @param list<int> $memberIds */
    public function countCampaignRowsOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM finance_campaign_rows WHERE member_id IN ({in})', $memberIds);
    }

    /**
     * The line, its amount and its receivable stay; the person, the
     * spreadsheet's columns about them and the treasurer's note go.
     *
     * @param list<int> $memberIds
     */
    public function anonymiseCampaignRowsOf(array $memberIds): int
    {
        return $this->rows->execute(
            'UPDATE finance_campaign_rows SET member_id = NULL, merge_data = NULL, note = NULL
             WHERE member_id IN ({in})',
            $memberIds
        );
    }

    /**
     * @param list<int> $memberIds
     * @return list<array{label: ?string, amount_due_cents: int, communication: string, created_at: string}>
     */
    public function receivablesOf(array $memberIds): array
    {
        return array_map(fn(array $row): array => [
            'label' => $row['label_encrypted'] === null
                ? null
                : $this->rows->decrypt($row['label_encrypted'], 'finance_expected_receivables.label'),
            'amount_due_cents' => (int) $row['amount_due_cents'],
            'communication' => (string) $row['communication'],
            'created_at' => (string) $row['created_at'],
        ], $this->rows->fetchAll(
            'SELECT label_encrypted, amount_due_cents, communication, created_at
             FROM finance_expected_receivables WHERE member_id IN ({in}) ORDER BY id',
            $memberIds
        ));
    }

    /** @param list<int> $memberIds */
    public function countReceivablesOf(array $memberIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM finance_expected_receivables WHERE member_id IN ({in})',
            $memberIds
        );
    }

    /**
     * Amounts, communications and allocations stay — never delete an
     * allocation (#1442) — only the person and the label naming them go.
     *
     * @param list<int> $memberIds
     */
    public function anonymiseReceivablesOf(array $memberIds): int
    {
        return $this->rows->execute(
            'UPDATE finance_expected_receivables SET member_id = NULL, label_encrypted = NULL'
                . ' WHERE member_id IN ({in})',
            $memberIds
        );
    }
}
