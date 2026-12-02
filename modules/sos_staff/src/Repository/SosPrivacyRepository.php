<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the SOS module holds on one person, for its RGPD provider: their
 * duties, and whether they are the number calls fall back on.
 */
class SosPrivacyRepository
{
    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $memberIds
     * @return list<array<string, mixed>>
     */
    public function assignmentsOf(array $memberIds): array
    {
        return $this->rows->fetchAll(
            'SELECT assignment_date, state FROM sos_oncall_assignments WHERE member_id IN ({in})
             ORDER BY assignment_date, id',
            $memberIds
        );
    }

    /** @param list<int> $memberIds */
    public function countAssignmentsOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM sos_oncall_assignments WHERE member_id IN ({in})', $memberIds);
    }

    /** @param list<int> $memberIds */
    public function deleteAssignmentsOf(array $memberIds): int
    {
        return $this->rows->execute('DELETE FROM sos_oncall_assignments WHERE member_id IN ({in})', $memberIds);
    }

    /** @param list<int> $memberIds */
    public function countDefaultNumberOf(array $memberIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM sos_settings WHERE default_number_member_id IN ({in})',
            $memberIds
        );
    }

    /** @param list<int> $memberIds */
    public function forgetDefaultNumberOf(array $memberIds): int
    {
        return $this->rows->execute(
            'UPDATE sos_settings SET default_number_member_id = NULL WHERE default_number_member_id IN ({in})',
            $memberIds
        );
    }
}
