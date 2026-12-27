<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Repository;

use Core\Database\Connection;
use Modules\Attestations\Value\HeldFunction;

/**
 * The functions of a given scout year, read from core's member data.
 *
 * Apart from {@see MemberNameRepository::findSummaries()}, which names
 * people and therefore reads their most recent year: a certificate is about
 * the year of its batch, and the function held since says nothing of it.
 */
class MemberFunctionRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Every function each member held that year, in the order the whole site
     * reads them: the main one first, then as Desk listed them.
     *
     * @param list<int> $memberIds
     *
     * @return array<int, list<HeldFunction>> keyed by members.id; a member
     *                                        without a function is absent
     */
    public function findForYear(int $scoutYearId, array $memberIds): array
    {
        if ($memberIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($memberIds), '?'));
        $stmt = $this->connection->getPdo()->prepare(
            'SELECT my.member_id, mf.function_id, mf.is_main_function,
                    f.label, f.role, f.confirmed,
                    s.desk_code AS section_code, s.name AS section_name
             FROM member_years my
             JOIN member_functions mf ON mf.member_year_id = my.id
             JOIN functions f ON f.id = mf.function_id
             LEFT JOIN sections s ON s.id = mf.section_id
             WHERE my.scout_year_id = ? AND my.member_id IN (' . $placeholders . ')
             ORDER BY my.member_id ASC, mf.is_main_function DESC, mf.id ASC'
        );
        $stmt->execute([$scoutYearId, ...$memberIds]);

        $functions = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $code = $row['section_code'] !== null ? (string) $row['section_code'] : null;
            $name = trim((string) ($row['section_name'] ?? ''));
            $functions[(int) $row['member_id']][] = new HeldFunction(
                functionId: (int) $row['function_id'],
                label: (string) $row['label'],
                role: (string) $row['role'],
                roleConfirmed: (bool) $row['confirmed'],
                isMain: (bool) $row['is_main_function'],
                sectionCode: $code,
                sectionLabel: $name !== '' ? $name : $code
            );
        }

        return $functions;
    }

    /**
     * Which of these Desk codes are sections of this site.
     *
     * @param list<string> $codes
     *
     * @return array<string, true>
     */
    public function knownSectionCodes(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($codes), '?'));
        $stmt = $this->connection->getPdo()->prepare(
            'SELECT desk_code FROM sections WHERE desk_code IN (' . $placeholders . ')'
        );
        $stmt->execute($codes);

        return array_fill_keys(
            array_map(static fn(mixed $code): string => (string) $code, $stmt->fetchAll(\PDO::FETCH_COLUMN)),
            true
        );
    }
}
