<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\MemberStats\Service;

use Core\Member\MemberYearService;
use Core\Member\SectionService;
use Core\Privacy\Statistics\ErasedMemberStatisticsRepository;
use Modules\MemberStats\Repository\MemberStatsRepository;

/**
 * Turns raw (decrypted) per-member rows into anonymous aggregate counts for the
 * statistics page.
 *
 * Branch and year-within-branch are derived exclusively via
 * Core\Member\MemberYearService::getEffectiveAge() — the single source of
 * truth for "which branch-year is this member in" — from each member's birth
 * year and their scout_year_offset. Only aggregate counts leave this service —
 * never individual member data.
 */
class MemberStatsService
{
    public function __construct(
        private MemberStatsRepository $repository,
        private SectionService $sectionService,
        private MemberYearService $memberYearService = new MemberYearService(),
        /**
         * What erased former members left in the counts (RGPD decision D3):
         * added to the live count of their years, or a past year would lose
         * a member each time one is erased. Null — a test that does not
         * look at it — adds nothing.
         */
        private ?ErasedMemberStatisticsRepository $erased = null
    ) {
    }

    /**
     * Build the aggregated statistics view model for a scout year.
     *
     * @param int $referenceYear Calendar year used to convert birth year → age
     *                           (typically the scout year's start year).
     * @return array{
     *     totals: array{total: int, male: int, female: int, other: int},
     *     max_count: int,
     *     erased_unplaced: int,
     *     branches: array<int, array{
     *         name: string, age_range: string, color: string,
     *         rows: array<
     *             int,
     *             array{year_label: string, birth_year: int, total: int, male: int, female: int, other: int}
     *         >
     *     }>
     * }
     */
    public function getStatistics(int $scoutYearId, int $referenceYear): array
    {
        // Initialise an empty count grid: branch key → year index (1-based) → bucket.
        $counts = [];
        foreach (MemberYearService::BRANCHES as $branch) {
            $years = $branch['age_max'] - $branch['age_min'] + 1;
            for ($y = 1; $y <= $years; $y++) {
                $counts[$branch['key']][$y] = ['total' => 0, 'male' => 0, 'female' => 0, 'other' => 0];
            }
        }

        // The live rows and what erased members left, read in one snapshot:
        // a purge erasing (and settling) between the two reads would make
        // the same children count twice.
        $read = fn(): array => [
            $this->repository->getMemberBranchData($scoutYearId),
            $this->erased?->settledCells($scoutYearId, ErasedMemberStatisticsRepository::MEASURE_PYRAMID) ?? [],
        ];
        [$rows, $erasedCells] = $this->erased !== null ? $this->erased->inOneSnapshot($read) : $read();
        foreach ($rows as $row) {
            $birthYear = MemberYearService::extractBirthYear($row['birth_date']);
            $effectiveAge = $this->memberYearService->getEffectiveAge(
                $birthYear,
                $row['scout_year_offset'],
                $referenceYear
            );

            if (!$effectiveAge->isInKnownBranch()) {
                continue; // no usable birth year, or effective age outside the four animés branches
            }

            $bucket = MemberYearService::genderBucket($row['gender']);

            $counts[$effectiveAge->branchKey][$effectiveAge->yearInBranch]['total']++;
            $counts[$effectiveAge->branchKey][$effectiveAge->yearInBranch][$bucket]++;
        }

        $unplaced = ['total' => 0, 'male' => 0, 'female' => 0, 'other' => 0];
        foreach ($erasedCells as $cell) {
            [$branchKey, $gender, $year] = $cell['dims'];
            $people = $cell['people'];
            $known = $gender !== null && isset($unplaced[$gender]) && $gender !== 'total';
            if ($branchKey !== null && $year !== null && $known && isset($counts[$branchKey][(int) $year])) {
                $counts[$branchKey][(int) $year]['total'] += $people;
                $counts[$branchKey][(int) $year][$gender] += $people;
                continue;
            }
            // Merged above the year in the branch (fewer than five people):
            // counted in the totals, never placed in a row it could betray.
            // A gender merged away too lands in « other », as an unreadable
            // one does on the live side (MemberYearService::genderBucket()):
            // male + female + other always make the total.
            $unplaced['total'] += $people;
            $unplaced[$known ? $gender : 'other'] += $people;
        }

        $viewModel = $this->buildViewModel($counts, $referenceYear);
        foreach ($unplaced as $bucket => $people) {
            $viewModel['totals'][$bucket] += $people;
        }

        return [...$viewModel, 'erased_unplaced' => $unplaced['total']];
    }

    /**
     * @param array<string, array<int, array{total: int, male: int, female: int, other: int}>> $counts
     * @return array{
     *     totals: array{total: int, male: int, female: int, other: int},
     *     max_count: int,
     *     branches: array<
     *         int,
     *         array{
     *             name: string,
     *             age_range: string,
     *             color: string,
     *             rows: array<
     *                 int,
     *                 array{year_label: string, birth_year: int, total: int, male: int, female: int, other: int}
     *             >
     *         }
     *     >
     * }
     */
    private function buildViewModel(array $counts, int $referenceYear): array
    {
        $totals = ['total' => 0, 'male' => 0, 'female' => 0, 'other' => 0];
        $maxCount = 0;
        $branches = [];
        $allSections = $this->sectionService->getAllWithBranches();

        foreach (MemberYearService::BRANCHES as $branchIndex => $branch) {
            $rows = [];
            $years = $branch['age_max'] - $branch['age_min'] + 1;
            for ($y = 1; $y <= $years; $y++) {
                $cell = $counts[$branch['key']][$y];
                $age = $branch['age_min'] + ($y - 1);

                $rows[] = [
                    'year_label' => $this->ordinalYearLabel($y),
                    'birth_year' => $referenceYear - $age,
                    'total' => $cell['total'],
                    'male' => $cell['male'],
                    'female' => $cell['female'],
                    'other' => $cell['other'],
                ];

                $totals['total'] += $cell['total'];
                $totals['male'] += $cell['male'];
                $totals['female'] += $cell['female'];
                $totals['other'] += $cell['other'];
                $maxCount = max($maxCount, $cell['total']);
            }

            $branches[] = [
                'name' => $branch['name'],
                'age_range' => $branch['age_min'] . '–' . $branch['age_max'],
                'color' => $this->resolveBranchColor($branchIndex, $allSections),
                'rows' => $rows,
            ];
        }

        return [
            'totals' => $totals,
            'max_count' => $maxCount,
            'branches' => $branches,
        ];
    }

    /**
     * The color of this branch's bar — the same one the section picker
     * shows for its representative section (Core\Member\SectionService::
     * colorForSection(), which itself falls back to
     * MemberYearService::colorForBranchSortOrder() when a section has no
     * explicit override), rather than a hardcoded default that would
     * silently ignore an admin's per-section color override
     * (Configuration > Correspondances Desk). A branch usually has exactly one
     * section; if it has several (e.g. two Louveteaux packs with
     * different colors), the first by desk_code wins — consistent,
     * deterministic, but arbitrary among them.
     *
     * @param array<int, array{id: int, desk_code: string, branch_sort_order: int, color: ?string}> $allSections
     */
    private function resolveBranchColor(int $branchIndex, array $allSections): string
    {
        $sortOrder = ($branchIndex + 1) * 10;
        $branchSections = array_values(array_filter(
            $allSections,
            fn(array $s) => $s['branch_sort_order'] === $sortOrder
        ));
        if ($branchSections === []) {
            return MemberYearService::colorForBranchSortOrder($sortOrder);
        }

        usort($branchSections, fn(array $a, array $b) => $a['desk_code'] <=> $b['desk_code']);

        return SectionService::colorForSection($branchSections[0]);
    }

    private function ordinalYearLabel(int $year): string
    {
        return $year === 1 ? '1ère année' : $year . 'e année';
    }
}
