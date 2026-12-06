<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Fees\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the fees module holds on one person, for its RGPD provider: the
 * federation invoice lines that bill them, and the households set aside
 * by the fee check at one of their addresses.
 *
 * A household is keyed by the core's normalised-address index, which the
 * core stores on `member_addresses` and this module never derives
 * (`Tests\Architecture\ModulesNeverMintAHouseholdKeyTest`): the person's
 * households are found through their own address rows, year by year.
 */
class FeesPrivacyRepository
{
    /** The households set aside at one of the person's addresses, in the same scout year. */
    private const HOUSEHOLD_IS_THEIRS = 'EXISTS (
            SELECT 1 FROM member_addresses a JOIN member_years my ON my.id = a.member_year_id
            WHERE my.member_id IN ({in}) AND my.scout_year_id = h.scout_year_id
              AND a.address_normalized_blind_index = h.address_blind_index
        )';

    /**
     * Somebody ELSE lived at that address in that year: the household is a
     * family's, not the person's alone (maintainer decision of 5 December
     * 2026) — never erased automatically, listed to be checked by hand.
     */
    private const HOUSEHOLD_IS_SHARED = 'EXISTS (
            SELECT 1 FROM member_addresses oa JOIN member_years omy ON omy.id = oa.member_year_id
            WHERE omy.member_id NOT IN ({in}) AND omy.scout_year_id = h.scout_year_id
              AND oa.address_normalized_blind_index = h.address_blind_index
        )';

    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $memberIds
     * @return list<array<string, mixed>>
     */
    public function invoiceLinesOf(array $memberIds): array
    {
        return $this->rows->fetchAll(
            'SELECT i.document_number, i.issue_date, l.descriptor, l.unit_price_cents
             FROM fees_invoice_people p
             JOIN fees_invoice_lines l ON l.id = p.invoice_line_id
             JOIN fees_invoices i ON i.id = l.invoice_id
             WHERE p.member_id IN ({in}) ORDER BY i.issue_date, i.id, l.line_order',
            $memberIds
        );
    }

    /** @param list<int> $memberIds */
    public function countInvoicePeopleOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM fees_invoice_people WHERE member_id IN ({in})', $memberIds);
    }

    /** @param list<int> $memberIds */
    public function unlinkInvoicePeopleOf(array $memberIds): int
    {
        return $this->rows->execute(
            'UPDATE fees_invoice_people SET member_id = NULL WHERE member_id IN ({in})',
            $memberIds
        );
    }

    /**
     * The households of these members set aside — never the reason: it is
     * free text a chief wrote about a family situation, and staff free text
     * about a person stays out of any copy, so it is not even read here.
     *
     * @param list<int> $memberIds
     * @return list<array{year: string, created_at: string}>
     */
    public function ignoredHouseholdsOf(array $memberIds): array
    {
        return array_map(static fn(array $row): array => [
            'year' => (string) $row['year_label'],
            'created_at' => (string) $row['created_at'],
        ], $this->rows->fetchAll(
            'SELECT y.label AS year_label, h.created_at
             FROM fees_ignored_households h JOIN scout_years y ON y.id = h.scout_year_id
             WHERE ' . self::HOUSEHOLD_IS_THEIRS . ' ORDER BY y.start_date, h.id',
            $memberIds
        ));
    }

    /**
     * The households at one of the person's addresses where nobody else lived.
     *
     * @param list<int> $memberIds
     */
    public function countIgnoredHouseholdsOf(array $memberIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM fees_ignored_households h WHERE ' . self::HOUSEHOLD_IS_THEIRS
                . ' AND NOT ' . self::HOUSEHOLD_IS_SHARED,
            $memberIds
        );
    }

    /**
     * The households at one of the person's addresses shared with another member.
     *
     * @param list<int> $memberIds
     */
    public function countSharedIgnoredHouseholdsOf(array $memberIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM fees_ignored_households h WHERE ' . self::HOUSEHOLD_IS_THEIRS
                . ' AND ' . self::HOUSEHOLD_IS_SHARED,
            $memberIds
        );
    }

    /** @param list<int> $memberIds */
    public function deleteIgnoredHouseholdsOf(array $memberIds): int
    {
        // Through the ids, so the delete is exactly the rows the preview
        // counted with the same condition.
        $ids = $this->rows->ids(
            'SELECT h.id FROM fees_ignored_households h WHERE ' . self::HOUSEHOLD_IS_THEIRS
                . ' AND NOT ' . self::HOUSEHOLD_IS_SHARED,
            $memberIds
        );

        return $this->rows->execute('DELETE FROM fees_ignored_households WHERE id IN ({in})', $ids);
    }
}
