<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Statistics;

use Core\Member\MemberYearService;
use Core\Security\DecryptionException;
use Core\Security\EncryptionService;

/**
 * What an erased member leaves in the statistics (decision D3,
 * docs/privacy/inventory.md): counts in `privacy_statistics`, never a row
 * per person. Three independent measures per scout year:
 *
 * - **headcount** — one count per ACTIVE `member_years` row: role
 *   ({@see ROLE_ANIMATEUR}, {@see ROLE_ANIME}, {@see ROLE_OTHER}), then the
 *   section the role was read from;
 * - **pyramid** — one count per active row of an animé, placed exactly as
 *   the member statistics page places a live one
 *   (Modules\MemberStats\Repository\MemberStatsRepository): branch key,
 *   gender bucket, year in the branch;
 * - **tenure** — one count per PERSON, in the scout year of their last
 *   row: how many scout years they had in the unit (a band), then their
 *   role that year.
 *
 * {@see record()} runs inside the erasure's transaction, before a row is
 * deleted — the data it needs is about to disappear — and writes raw cells
 * (`settled` = 0). {@see settle()} folds them, at the end of a pass, with
 * {@see AggregateSettler}; only settled cells are ever read
 * ({@see settledCells()}). A rollback takes the raw cells with it.
 *
 * A Repository: it is the one class here that reads `member_years`'
 * encrypted gender and birth date (SECURITY.md §5, « only Repositories
 * call EncryptionService »).
 */
class ErasedMemberStatisticsRepository
{
    public const MEASURE_HEADCOUNT = 'headcount';
    public const MEASURE_PYRAMID = 'pyramid';
    public const MEASURE_TENURE = 'tenure';

    /** measure => its number of dimensions */
    public const MEASURES = [
        self::MEASURE_HEADCOUNT => 2,
        self::MEASURE_PYRAMID => 3,
        self::MEASURE_TENURE => 2,
    ];

    public const ROLE_ANIMATEUR = 'animateur';
    public const ROLE_ANIME = 'anime';
    public const ROLE_OTHER = 'autre';

    /** The roles a section's headcount reads (Core\Member\Repository\SectionRepository::headcountsForYear()). */
    private const ANIMATEUR_ROLES = ['chief', 'admin'];
    private const NOT_ANIME_ROLES = ['chief', 'admin', 'intendant'];

    /** The roles that make a member staff on the statistics page — superadmin included, as there. */
    private const STAFF_ROLES = ['intendant', 'chief', 'admin', 'superadmin'];

    public function __construct(
        private readonly \PDO $pdo,
        private readonly EncryptionService $encryption,
        private readonly MemberYearService $memberYears = new MemberYearService()
    ) {
    }

    /**
     * Counts $memberIds into raw cells, before they are erased.
     *
     * @param list<int> $memberIds one person: their record and the records
     *        merged into it
     * @return int the raw cells written
     */
    public function record(array $memberIds): int
    {
        if ($memberIds === []) {
            return 0;
        }
        $cells = self::cells($this->yearsOf($memberIds), $this->memberYears);
        $insert = $this->pdo->prepare(
            'INSERT INTO privacy_statistics (scout_year_id, measure, dim1, dim2, dim3, people, settled)
             VALUES (?, ?, ?, ?, ?, ?, 0)'
        );
        foreach ($cells as $cell) {
            $insert->execute([
                $cell['scout_year_id'],
                $cell['measure'],
                $cell['dims'][0] ?? null,
                $cell['dims'][1] ?? null,
                $cell['dims'][2] ?? null,
                1,
            ]);
        }

        return count($cells);
    }

    /**
     * Folds every scout year and measure that has raw cells, in one
     * transaction: under {@see AggregateSettler::THRESHOLD} people a cell
     * goes up a level, and a year whose total stays under it keeps nothing
     * — its count is discarded, not kept aside (decision D3).
     *
     * Only the rows it read are replaced: a raw cell that a concurrent
     * erasure commits after the read stays raw, and the next settlement
     * counts it.
     *
     * @return int how many (year, measure) pairs were settled
     */
    public function settle(): int
    {
        $pairs = $this->pdo->query(
            'SELECT DISTINCT scout_year_id, measure FROM privacy_statistics'
                . ' WHERE settled = 0 ORDER BY scout_year_id, measure'
        );
        $pairs = $pairs !== false ? $pairs->fetchAll(\PDO::FETCH_ASSOC) : [];
        if ($pairs === []) {
            return 0;
        }

        $read = $this->pdo->prepare(
            'SELECT id, dim1, dim2, dim3, people FROM privacy_statistics WHERE scout_year_id = ? AND measure = ?'
        );
        $insert = $this->pdo->prepare(
            'INSERT INTO privacy_statistics (scout_year_id, measure, dim1, dim2, dim3, people, settled)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        );

        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            foreach ($pairs as $pair) {
                $yearId = (int) $pair['scout_year_id'];
                $measure = (string) $pair['measure'];
                $depth = self::MEASURES[$measure] ?? null;
                if ($depth === null) {
                    continue;
                }
                $read->execute([$yearId, $measure]);
                $rows = [];
                $ids = [];
                foreach ($read->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $ids[] = (int) $row['id'];
                    $rows[] = [
                        'dims' => [self::dim($row['dim1']), self::dim($row['dim2']), self::dim($row['dim3'])],
                        'people' => (int) $row['people'],
                    ];
                }
                if ($ids === []) {
                    continue;
                }
                // The rows read, by id — never every row of the pair: a raw
                // cell an erasure commits meanwhile was not read, and must
                // stay for the next settlement rather than vanish uncounted.
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $this->pdo->prepare("DELETE FROM privacy_statistics WHERE id IN ({$placeholders})")->execute($ids);
                // Under five for the whole year, the settler keeps nothing,
                // and nothing is stored: decision D3, « ce total-là n'est
                // gardé que s'il atteint 5 ». A bare total kept aside would
                // come back later as a cell of its own beside the detailed
                // ones — one person, recognisable without subtracting.
                foreach (AggregateSettler::settle($rows, $depth) as $cell) {
                    $insert->execute([
                        $yearId,
                        $measure,
                        $cell['dims'][0] ?? null,
                        $cell['dims'][1] ?? null,
                        $cell['dims'][2] ?? null,
                        $cell['people'],
                    ]);
                }
            }
            if ($ownTransaction) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return count($pairs);
    }

    /**
     * Runs $read in one consistent snapshot of the database: a page that
     * reads the live rows of a year and then {@see settledCells()} must not
     * see an erasure committed between the two — the people would be
     * counted once alive and once erased. One REPEATABLE READ transaction,
     * which writes nothing; inside a caller's transaction, that one holds.
     *
     * @template T
     * @param \Closure(): T $read
     * @return T
     */
    public function inOneSnapshot(\Closure $read): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $read();
        }
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
            // The next transaction only: the server's default may be READ
            // COMMITTED, under which every statement sees a new snapshot.
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $this->pdo->beginTransaction();
        try {
            $result = $read();
        } finally {
            // Nothing was written: ending it either way is the same.
            $this->pdo->rollBack();
        }

        return $result;
    }

    /**
     * The settled cells of one measure of one scout year: what a statistics
     * page adds to its live count. A NULL dimension is « merged at that
     * level »: the page shows it without that detail.
     *
     * @return list<array{dims: list<?string>, people: int}>
     */
    public function settledCells(int $scoutYearId, string $measure): array
    {
        $statement = $this->pdo->prepare(
            'SELECT dim1, dim2, dim3, people FROM privacy_statistics
             WHERE scout_year_id = ? AND measure = ? AND settled = 1
             ORDER BY id'
        );
        $statement->execute([$scoutYearId, $measure]);
        $depth = self::MEASURES[$measure] ?? 3;
        $cells = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $dims = [self::dim($row['dim1']), self::dim($row['dim2']), self::dim($row['dim3'])];
            $cells[] = ['dims' => array_slice($dims, 0, $depth), 'people' => (int) $row['people']];
        }

        return $cells;
    }

    /**
     * The cells one person contributes, from their rows. Pure, so the
     * placement rules are tested without a database.
     *
     * @param list<array{
     *     scout_year_id: int,
     *     year_label: string,
     *     is_active: bool,
     *     gender: ?string,
     *     birth_date: ?string,
     *     scout_year_offset: int,
     *     functions: list<array{role: string, section_id: ?int, branch_sort_order: ?int}>
     * }> $years the person's member years, oldest first; functions
     *        principal first, as the statistics page orders them
     * @return list<array{scout_year_id: int, measure: string, dims: list<?string>}>
     */
    public static function cells(array $years, MemberYearService $memberYears = new MemberYearService()): array
    {
        $cells = [];
        foreach ($years as $year) {
            if (!$year['is_active']) {
                continue;
            }
            [$role, $sectionId] = self::roleOf($year['functions']);
            $cells[] = [
                'scout_year_id' => $year['scout_year_id'],
                'measure' => self::MEASURE_HEADCOUNT,
                'dims' => [$role, $sectionId !== null ? (string) $sectionId : null],
            ];

            if (!self::isPlacedInABranch($year['functions'])) {
                continue;
            }
            $age = $memberYears->getEffectiveAge(
                MemberYearService::extractBirthYear($year['birth_date']),
                $year['scout_year_offset'],
                MemberYearService::referenceYearFromScoutYearLabel($year['year_label'])
            );
            if (!$age->isInKnownBranch()) {
                continue;
            }
            $cells[] = [
                'scout_year_id' => $year['scout_year_id'],
                'measure' => self::MEASURE_PYRAMID,
                'dims' => [
                    (string) $age->branchKey,
                    MemberYearService::genderBucket($year['gender']),
                    (string) $age->yearInBranch,
                ],
            ];
        }

        if ($years !== []) {
            $distinct = count(array_unique(array_column($years, 'scout_year_id')));
            $last = $years[count($years) - 1];
            [$role] = self::roleOf($last['functions']);
            $cells[] = [
                'scout_year_id' => $last['scout_year_id'],
                'measure' => self::MEASURE_TENURE,
                'dims' => [self::tenureBand($distinct), $role],
            ];
        }

        return $cells;
    }

    public static function tenureBand(int $years): string
    {
        return match (true) {
            $years <= 1 => '1',
            $years <= 3 => '2-3',
            $years <= 6 => '4-6',
            default => '7+',
        };
    }

    /**
     * The role of one member year, and the section it was read from: an
     * animateur when any function is chief or admin, else an animé when any
     * is something else than an intendant, else « autre ».
     *
     * @param list<array{role: string, section_id: ?int, branch_sort_order: ?int}> $functions
     * @return array{0: string, 1: ?int}
     */
    private static function roleOf(array $functions): array
    {
        foreach ($functions as $function) {
            if (in_array($function['role'], self::ANIMATEUR_ROLES, true)) {
                return [self::ROLE_ANIMATEUR, $function['section_id']];
            }
        }
        foreach ($functions as $function) {
            if (!in_array($function['role'], self::NOT_ANIME_ROLES, true)) {
                return [self::ROLE_ANIME, $function['section_id']];
            }
        }

        return [self::ROLE_OTHER, $functions[0]['section_id'] ?? null];
    }

    /**
     * The statistics page's rule: not staff by the principal function, and
     * one non-staff function that has a branch.
     *
     * @param list<array{role: string, section_id: ?int, branch_sort_order: ?int}> $functions
     */
    private static function isPlacedInABranch(array $functions): bool
    {
        if ($functions === [] || in_array($functions[0]['role'], self::STAFF_ROLES, true)) {
            return false;
        }
        foreach ($functions as $function) {
            if (!in_array($function['role'], self::STAFF_ROLES, true) && $function['branch_sort_order'] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<int> $memberIds
     * @return list<array{
     *     scout_year_id: int,
     *     year_label: string,
     *     is_active: bool,
     *     gender: ?string,
     *     birth_date: ?string,
     *     scout_year_offset: int,
     *     functions: list<array{role: string, section_id: ?int, branch_sort_order: ?int}>
     * }>
     */
    private function yearsOf(array $memberIds): array
    {
        $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
        $statement = $this->pdo->prepare(
            "SELECT my.id, my.scout_year_id, sy.label, my.is_active, my.gender_encrypted, my.birth_date_encrypted,
                    my.scout_year_offset
             FROM member_years my
             JOIN scout_years sy ON sy.id = my.scout_year_id
             WHERE my.member_id IN ({$placeholders})
             ORDER BY sy.start_date, my.id"
        );
        $statement->execute($memberIds);
        $years = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $years[(int) $row['id']] = [
                'scout_year_id' => (int) $row['scout_year_id'],
                'year_label' => (string) $row['label'],
                'is_active' => (bool) $row['is_active'],
                'gender' => $this->decrypt($row['gender_encrypted'], 'member_years.gender'),
                'birth_date' => $this->decrypt($row['birth_date_encrypted'], 'member_years.birth_date'),
                'scout_year_offset' => (int) $row['scout_year_offset'],
                'functions' => [],
            ];
        }
        if ($years === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($years), '?'));
        $functions = $this->pdo->prepare(
            "SELECT mf.member_year_id, f.role, mf.section_id, ab.sort_order AS branch_sort_order
             FROM member_functions mf
             JOIN functions f ON f.id = mf.function_id
             LEFT JOIN sections s ON s.id = mf.section_id
             LEFT JOIN age_branches ab ON ab.id = COALESCE(mf.age_branch_id, s.age_branch_id)
             WHERE mf.member_year_id IN ({$placeholders})
             ORDER BY mf.member_year_id, mf.is_main_function DESC, mf.id"
        );
        $functions->execute(array_keys($years));
        foreach ($functions->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $years[(int) $row['member_year_id']]['functions'][] = [
                'role' => (string) $row['role'],
                'section_id' => $row['section_id'] !== null ? (int) $row['section_id'] : null,
                'branch_sort_order' => $row['branch_sort_order'] !== null ? (int) $row['branch_sort_order'] : null,
            ];
        }

        return array_values($years);
    }

    /**
     * A value that cannot be read counts as unknown: the gender falls in
     * « other », the birth year places nobody — the count stays right.
     */
    private function decrypt(mixed $value, string $context): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return $this->encryption->decrypt($value, $context);
        } catch (DecryptionException) {
            return null;
        }
    }

    private static function dim(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
