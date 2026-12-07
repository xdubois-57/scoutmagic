<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member\Repository;

use Core\Database\Connection;

/**
 * The `sections` table, and who belongs to a section.
 *
 * Fifteen prepared statements used to live in `Core\Member\SectionService`,
 * which is a Service and therefore, by `ARCHITECTURE.md` §13, not allowed a
 * `Connection` at all. Nothing was exploitable — everything was prepared,
 * no parameter concatenated — and that is what let it stand: the bill for a
 * layering violation is paid later, by whoever looks for this code where
 * the architecture says it lives.
 *
 * **What did NOT move, and why it matters here**: the role filters. « Who
 * is staff of this section » and « who is an animé of it » are the same
 * query with opposite role lists, and they are written out as two literal
 * statements rather than one with a filter built from a string. An
 * `intendant` function was once missing from the animé exclusion, and a
 * member tagged Intendant was counted as a child on the Départs page; a
 * filter assembled from a variable is how that returns without anybody
 * reading it.
 */
final class SectionRepository
{
    /**
     * The two single-row reads share their SELECT and NOTHING else.
     *
     * A first version passed the `WHERE` clause in as a parameter and
     * interpolated it. Both callers hand it a literal, so nothing was
     * reachable — and `SqlInjectionAuditTest` reported it anyway, which is
     * the right verdict: a clause assembled from an argument is the shape
     * that becomes exploitable the day somebody passes a variable, and
     * « the callers are careful » is not a property the next edit
     * preserves. It is also exactly the argument this class makes about the
     * role filters below, which is where it should have been applied first.
     *
     * So the two clauses are written out, and only the column list is
     * shared — a constant cannot be built from anything.
     */
    private const ONE_SECTION =
        'SELECT s.id, s.desk_code, s.name, s.email, s.age_branch_id, s.color,
                ab.label AS branch_name, ab.sort_order AS branch_sort_order
           FROM sections s
           JOIN age_branches ab ON s.age_branch_id = ab.id';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<array{
     *     id: int, desk_code: string, name: ?string, email: ?string,
     *     age_branch_id: int, branch_name: string, branch_sort_order: int,
     *     is_visible: bool, is_active: bool, color: ?string
     * }>
     */
    public function allWithBranches(bool $includeHidden): array
    {
        $sql = 'SELECT s.id, s.desk_code, s.name, s.email, s.age_branch_id, s.is_visible, s.is_active, s.color,
                       ab.label AS branch_name, ab.sort_order AS branch_sort_order
                FROM sections s
                JOIN age_branches ab ON s.age_branch_id = ab.id
                WHERE s.is_active = 1' . (!$includeHidden ? ' AND s.is_visible = 1' : '');
        $sql .= ' ORDER BY ab.sort_order, s.desk_code';

        $stmt = $this->connection->getPdo()->query($sql);
        if ($stmt === false) {
            return [];
        }

        $sections = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $sections[] = [
                ...$this->section($row),
                'is_visible' => (bool) $row['is_visible'],
                'is_active' => (bool) $row['is_active'],
            ];
        }

        return $sections;
    }

    /**
     * Batch lookup by id, WITHOUT the is_active/is_visible filtering
     * allWithBranches() applies: a caller resolving a historical section
     * reference must still resolve it once that section has gone inactive
     * or been hidden (§8.8 — a section with no members is deactivated,
     * never deleted).
     *
     * @param  int[] $sectionIds
     * @return array<int, array{
     *     id: int, desk_code: string, name: ?string, email: ?string,
     *     age_branch_id: int, branch_name: string, branch_sort_order: int, color: ?string
     * }> keyed by id
     */
    public function findByIds(array $sectionIds): array
    {
        $sectionIds = array_values(array_unique(array_map('intval', $sectionIds)));
        if ($sectionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($sectionIds), '?'));
        $stmt = $this->connection->getPdo()->prepare(
            "SELECT s.id, s.desk_code, s.name, s.email, s.age_branch_id, s.color,
                    ab.label AS branch_name, ab.sort_order AS branch_sort_order
             FROM sections s
             JOIN age_branches ab ON s.age_branch_id = ab.id
             WHERE s.id IN ($placeholders)"
        );
        $stmt->execute($sectionIds);

        $result = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['id']] = $this->section($row);
        }

        return $result;
    }

    /**
     * @return array{
     *     id: int, desk_code: string, name: ?string, email: ?string,
     *     age_branch_id: int, branch_name: string, branch_sort_order: int, color: ?string
     * }|null
     */
    public function findById(int $sectionId): ?array
    {
        $stmt = $this->connection->getPdo()->prepare(self::ONE_SECTION . ' WHERE s.id = ?');
        $stmt->execute([$sectionId]);

        return $this->firstSection($stmt);
    }

    /**
     * Resolve a section from its Desk code — the only identifier
     * `MemberFunctionInfo` carries, so this is the entry point for a caller
     * that has nothing but a profile's function list to start from.
     *
     * @return array{
     *     id: int, desk_code: string, name: ?string, email: ?string,
     *     age_branch_id: int, branch_name: string, branch_sort_order: int, color: ?string
     * }|null
     */
    public function findByDeskCode(string $deskCode): ?array
    {
        $stmt = $this->connection->getPdo()->prepare(self::ONE_SECTION . ' WHERE s.desk_code = ?');
        $stmt->execute([$deskCode]);

        return $this->firstSection($stmt);
    }

    public function hasFunctionInSection(int $memberYearId, string $sectionDeskCode): bool
    {
        $stmt = $this->connection->getPdo()->prepare(
            'SELECT 1 FROM member_functions mf
             JOIN sections s ON mf.section_id = s.id
             WHERE mf.member_year_id = ? AND s.desk_code = ?
             LIMIT 1'
        );
        $stmt->execute([$memberYearId, $sectionDeskCode]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The member_year ids of one section's staff, or of its animés.
     *
     * @return list<int>
     */
    public function memberYearIdsInSection(int $sectionId, int $scoutYearId, bool $staff): array
    {
        $stmt = $this->connection->getPdo()->prepare(
            $staff
                ? 'SELECT DISTINCT mf.member_year_id
                     FROM member_functions mf
                     JOIN member_years my ON mf.member_year_id = my.id
                     JOIN functions f ON mf.function_id = f.id
                    WHERE mf.section_id = ? AND my.scout_year_id = ? AND my.is_active = 1
                      AND f.role IN (\'chief\', \'admin\')'
                : 'SELECT DISTINCT mf.member_year_id
                     FROM member_functions mf
                     JOIN member_years my ON mf.member_year_id = my.id
                     JOIN functions f ON mf.function_id = f.id
                    WHERE mf.section_id = ? AND my.scout_year_id = ? AND my.is_active = 1
                      AND f.role NOT IN (\'chief\', \'admin\', \'intendant\')'
        );
        $stmt->execute([$sectionId, $scoutYearId]);

        return array_map(fn(array $row) => (int) $row['member_year_id'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The same question for many sections at once, keeping which section
     * each answer came from.
     *
     * @param  list<int> $sectionIds
     * @return list<array{section_id: int, member_year_id: int}>
     */
    public function memberYearIdsInSections(array $sectionIds, int $scoutYearId, bool $staff): array
    {
        if ($sectionIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($sectionIds), '?'));
        $sql = $staff
            ? "SELECT DISTINCT mf.section_id, mf.member_year_id
                 FROM member_functions mf
                 JOIN member_years my ON mf.member_year_id = my.id
                 JOIN functions f ON mf.function_id = f.id
                WHERE mf.section_id IN ({$placeholders}) AND my.scout_year_id = ? AND my.is_active = 1
                  AND f.role IN ('chief', 'admin')"
            : "SELECT DISTINCT mf.section_id, mf.member_year_id
                 FROM member_functions mf
                 JOIN member_years my ON mf.member_year_id = my.id
                 JOIN functions f ON mf.function_id = f.id
                WHERE mf.section_id IN ({$placeholders}) AND my.scout_year_id = ? AND my.is_active = 1
                  AND f.role NOT IN ('chief', 'admin', 'intendant')";

        $stmt = $this->connection->getPdo()->prepare($sql);
        $stmt->execute([...$sectionIds, $scoutYearId]);

        return array_map(
            static fn(array $row): array => [
                'section_id' => (int) $row['section_id'],
                'member_year_id' => (int) $row['member_year_id'],
            ],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * Every visible section with at least one active member in
     * $scoutYearId, with its distinct animateurs (chief/admin) and animés
     * (any role but chief/admin/intendant) of that year, in the unit's own
     * order (branch, then Desk code).
     *
     * Read from that year's member_functions, never from `sections.is_active`,
     * which only says what the LATEST import contained.
     *
     * @return list<array{id: int, desk_code: string, name: ?string, branch_sort_order: int, chiefs: int, animes: int}>
     */
    public function headcountsForYear(int $scoutYearId): array
    {
        $stmt = $this->connection->getPdo()->prepare(
            "SELECT s.id, s.desk_code, s.name, ab.sort_order AS branch_sort_order,
                    COUNT(DISTINCT CASE WHEN f.role IN ('chief', 'admin') THEN my.id END) AS chiefs,
                    COUNT(DISTINCT CASE WHEN f.role NOT IN ('chief', 'admin', 'intendant') THEN my.id END) AS animes
             FROM sections s
             JOIN age_branches ab ON ab.id = s.age_branch_id
             JOIN member_functions mf ON mf.section_id = s.id
             JOIN member_years my ON my.id = mf.member_year_id
             JOIN functions f ON f.id = mf.function_id
             WHERE s.is_visible = 1 AND my.scout_year_id = ? AND my.is_active = 1
             GROUP BY s.id, s.desk_code, s.name, ab.sort_order
             ORDER BY ab.sort_order, s.desk_code"
        );
        $stmt->execute([$scoutYearId]);

        return array_map(
            static fn(array $row): array => [
                'id' => (int) $row['id'],
                'desk_code' => (string) $row['desk_code'],
                'name' => $row['name'] !== null ? (string) $row['name'] : null,
                'branch_sort_order' => (int) $row['branch_sort_order'],
                'chiefs' => (int) $row['chiefs'],
                'animes' => (int) $row['animes'],
            ],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * The sections one member year ANIMATES — chief or admin on a real
     * section. An `intendant` function does not animate: the role exists to
     * reach the finances without being a chief, and carries no section
     * staff.
     *
     * @return list<int>
     */
    public function sectionIdsAnimatedBy(int $memberYearId): array
    {
        $stmt = $this->connection->getPdo()->prepare(
            'SELECT DISTINCT mf.section_id
             FROM member_functions mf
             JOIN functions f ON mf.function_id = f.id
             WHERE mf.member_year_id = ?
               AND mf.section_id IS NOT NULL
               AND f.role IN (\'chief\', \'admin\')'
        );
        $stmt->execute([$memberYearId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * A section's animés in the PERSISTENT identity — `members.id` rather
     * than `member_years.id`, because `presences_records` is keyed on one
     * that must survive the September that saw it written (§4).
     *
     * @return list<int>
     */
    public function memberIdsOfAnimes(int $sectionId, int $scoutYearId): array
    {
        $stmt = $this->connection->getPdo()->prepare(
            'SELECT DISTINCT my.member_id
             FROM member_functions mf
             JOIN member_years my ON mf.member_year_id = my.id
             JOIN functions f ON mf.function_id = f.id
             WHERE mf.section_id = ? AND my.scout_year_id = ? AND my.is_active = 1
               AND f.role NOT IN (\'chief\', \'admin\', \'intendant\')'
        );
        $stmt->execute([$sectionId, $scoutYearId]);

        return array_map(fn(array $row) => (int) $row['member_id'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * memberIdsOfAnimes() asked from the people's side, for several of
     * them at once: the sections each of these members is an animé of in
     * one scout year, by the same definition (an active member year, a
     * function on a section, none of the staff roles), and only among the
     * active sections, as allWithBranches() lists them. One query for the
     * whole set, so a caller does not pay one query per section.
     *
     * @param list<int> $memberIds
     * @return array<int, list<int>> section ids, keyed by member id; a
     *         member who animates nothing is absent
     */
    public function animeSectionIdsOfMembers(array $memberIds, int $scoutYearId): array
    {
        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        if ($memberIds === []) {
            return [];
        }

        $stmt = $this->connection->getPdo()->prepare(
            'SELECT DISTINCT my.member_id, mf.section_id
             FROM member_functions mf
             JOIN member_years my ON mf.member_year_id = my.id
             JOIN functions f ON mf.function_id = f.id
             JOIN sections s ON s.id = mf.section_id
             WHERE my.member_id IN (' . implode(',', array_fill(0, count($memberIds), '?')) . ')
               AND s.is_active = 1
               AND my.scout_year_id = ? AND my.is_active = 1
               AND f.role NOT IN (\'chief\', \'admin\', \'intendant\')
             ORDER BY mf.section_id'
        );
        $stmt->execute([...$memberIds, $scoutYearId]);

        $sections = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $sections[(int) $row['member_id']][] = (int) $row['section_id'];
        }

        return $sections;
    }

    public function updateInfo(int $sectionId, ?string $name, ?string $email): void
    {
        $stmt = $this->connection->getPdo()->prepare('UPDATE sections SET name = ?, email = ? WHERE id = ?');
        $stmt->execute([$name, $email, $sectionId]);
    }

    public function updateVisibility(int $sectionId, bool $visible): void
    {
        $stmt = $this->connection->getPdo()->prepare('UPDATE sections SET is_visible = ? WHERE id = ?');
        $stmt->execute([$visible ? 1 : 0, $sectionId]);
    }

    public function updateColor(int $sectionId, ?string $color): void
    {
        $stmt = $this->connection->getPdo()->prepare('UPDATE sections SET color = ? WHERE id = ?');
        $stmt->execute([$color, $sectionId]);
    }

    /**
     * @return array{
     *     id: int, desk_code: string, name: ?string, email: ?string,
     *     age_branch_id: int, branch_name: string, branch_sort_order: int, color: ?string
     * }|null
     */
    private function firstSection(\PDOStatement $stmt): ?array
    {
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $this->section($row);
    }

    /**
     * One row's shape, written once.
     *
     * Four reads returned this same ten-line mapping, copied four times —
     * which is how `email` came to be absent from one of them for a while.
     *
     * @param  array<string, mixed> $row
     * @return array{
     *     id: int, desk_code: string, name: ?string, email: ?string,
     *     age_branch_id: int, branch_name: string, branch_sort_order: int, color: ?string
     * }
     */
    private function section(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'desk_code' => (string) $row['desk_code'],
            'name' => $row['name'] !== null ? (string) $row['name'] : null,
            'email' => $row['email'] !== null ? (string) $row['email'] : null,
            'age_branch_id' => (int) $row['age_branch_id'],
            'branch_name' => (string) $row['branch_name'],
            'branch_sort_order' => (int) $row['branch_sort_order'],
            'color' => $row['color'] !== null ? (string) $row['color'] : null,
        ];
    }
}
