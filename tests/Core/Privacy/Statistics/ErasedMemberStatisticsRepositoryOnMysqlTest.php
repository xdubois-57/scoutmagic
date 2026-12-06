<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Statistics;

use Core\Database\Connection;
use Core\Member\MemberYearService;
use Core\Member\SectionService;
use Core\Privacy\Statistics\ErasedMemberStatisticsRepository;
use Modules\MemberStats\Repository\MemberStatsRepository;
use Modules\MemberStats\Service\MemberStatsService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * What erased members leave in the statistics (RGPD decision D3, IT-04),
 * on the production engine: counted before the erasure, folded at the end
 * of the pass, and added back to the live count of the statistics page —
 * so a past year does not lose a member each time one is erased.
 */
#[Group('database')]
final class ErasedMemberStatisticsRepositoryOnMysqlTest extends ModulePrivacyTestCase
{
    private int $sectionId;

    private int $animeFunction;

    private int $chiefFunction;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sectionId = $this->section('Louveteaux');
        $this->animeFunction = $this->function('ANIME', 'identified');
        $this->chiefFunction = $this->function('CHEF', 'chief');
    }

    public function testErasedAnimesAreAddedBackToThePyramidOfTheirYear(): void
    {
        $statistics = new ErasedMemberStatisticsRepository($this->pdo, $this->encryption);
        // Six girls born in 2017: 9 years old in 2026-2027, second year of Louveteaux.
        $ids = [];
        for ($i = 1; $i <= 6; $i++) {
            $ids[] = $this->placed("DESK-{$i}", 'F', '2017-03-04', $this->animeFunction);
        }
        $chief = $this->placed('DESK-C', 'M', '1999-01-01', $this->chiefFunction);
        foreach ([...$ids, $chief] as $memberId) {
            $statistics->record([$memberId]);
        }
        $this->pdo->exec('DELETE FROM member_functions');
        $this->pdo->exec('DELETE FROM member_years');

        $statistics->settle();

        $this->assertSame(
            [['dims' => ['louveteau', 'female', '2'], 'people' => 6]],
            $statistics->settledCells($this->yearId, ErasedMemberStatisticsRepository::MEASURE_PYRAMID)
        );
        // Six animés and one animateur: the animateur alone would be
        // recognisable, so he is merged — and the animés with him.
        $this->assertSame(
            [['dims' => [null, null], 'people' => 7]],
            $statistics->settledCells($this->yearId, ErasedMemberStatisticsRepository::MEASURE_HEADCOUNT)
        );
        // All seven had one year: the band is kept, the roles are not.
        $this->assertSame(
            [['dims' => ['1', null], 'people' => 7]],
            $statistics->settledCells($this->yearId, ErasedMemberStatisticsRepository::MEASURE_TENURE)
        );

        $stats = $this->statsService($statistics)->getStatistics($this->yearId, 2026);
        $this->assertSame(6, $stats['totals']['total']);
        $this->assertSame(6, $stats['totals']['female']);
        $this->assertSame(0, $stats['erased_unplaced']);
        $this->assertSame(6, $stats['branches'][1]['rows'][1]['female'], 'Louveteaux, 2e année.');
    }

    public function testAYearUnderFiveKeepsNothingAndAMergedCellIsCountedWithoutAPlace(): void
    {
        $statistics = new ErasedMemberStatisticsRepository($this->pdo, $this->encryption);
        $statistics->record([$this->placed('DESK-1', 'F', '2017-03-04', $this->animeFunction)]);
        $statistics->settle();
        $this->assertSame([], $statistics->settledCells($this->yearId, ErasedMemberStatisticsRepository::MEASURE_PYRAMID));
        $this->assertSame(
            1,
            $this->countWhere('privacy_statistics', "measure = 'pyramid' AND settled = 0 AND dim1 IS NULL AND people = 1"),
            'The year\'s bare total waits, unread, with no detail.'
        );

        foreach (['F', 'F', 'M', 'M', 'M'] as $i => $gender) {
            $statistics->record([$this->placed('DESK-X' . $i, $gender, '2016-03-04', $this->animeFunction)]);
        }
        $statistics->settle();

        // The first girl's detail is gone; 2 girls and 3 boys of 3rd year:
        // no cell reaches five, so they go up to the branch.
        $this->assertSame(
            [['dims' => [null, null, null], 'people' => 1], ['dims' => ['louveteau', null, null], 'people' => 5]],
            $statistics->settledCells($this->yearId, ErasedMemberStatisticsRepository::MEASURE_PYRAMID)
        );
        $this->pdo->exec('DELETE FROM member_functions');
        $this->pdo->exec('DELETE FROM member_years');
        $stats = $this->statsService($statistics)->getStatistics($this->yearId, 2026);
        $this->assertSame(6, $stats['totals']['total']);
        $this->assertSame(6, $stats['erased_unplaced']);
        $this->assertSame(0, $stats['branches'][1]['rows'][1]['total'], 'Nobody is placed in a row they could be found in.');
    }

    public function testTheCellsOfOnePersonFollowTheStatisticsPagesRules(): void
    {
        $cells = ErasedMemberStatisticsRepository::cells([
            [
                'scout_year_id' => 1, 'year_label' => '2024-2025', 'is_active' => true, 'gender' => 'M',
                'birth_date' => '2015-01-01', 'scout_year_offset' => 0,
                'functions' => [['role' => 'identified', 'section_id' => 4, 'branch_sort_order' => 20]],
            ],
            [
                'scout_year_id' => 2, 'year_label' => '2025-2026', 'is_active' => true, 'gender' => 'M',
                'birth_date' => '2015-01-01', 'scout_year_offset' => 0,
                'functions' => [
                    ['role' => 'chief', 'section_id' => 7, 'branch_sort_order' => 20],
                    ['role' => 'identified', 'section_id' => 4, 'branch_sort_order' => 20],
                ],
            ],
            [
                'scout_year_id' => 3, 'year_label' => '2026-2027', 'is_active' => false, 'gender' => 'M',
                'birth_date' => '2015-01-01', 'scout_year_offset' => 0, 'functions' => [],
            ],
        ]);

        $this->assertSame([
            ['scout_year_id' => 1, 'measure' => 'headcount', 'dims' => ['anime', '4']],
            ['scout_year_id' => 1, 'measure' => 'pyramid', 'dims' => ['louveteau', 'male', '2']],
            // Staff by the principal function: an animateur, out of the pyramid.
            ['scout_year_id' => 2, 'measure' => 'headcount', 'dims' => ['animateur', '7']],
            // An inactive year counts in the tenure, not in the headcount.
            ['scout_year_id' => 3, 'measure' => 'tenure', 'dims' => ['2-3', 'autre']],
        ], $cells);
        $this->assertSame('7+', ErasedMemberStatisticsRepository::tenureBand(9));
        $this->assertSame('1', ErasedMemberStatisticsRepository::tenureBand(1));
    }

    private function statsService(ErasedMemberStatisticsRepository $statistics): MemberStatsService
    {
        $sections = new class () extends SectionService {
            public function __construct()
            {
            }

            public function getAllWithBranches(bool $includeHidden = false): array
            {
                return [];
            }
        };

        return new MemberStatsService(
            new MemberStatsRepository(Connection::withPdo($this->pdo), $this->encryption),
            $sections,
            new MemberYearService(),
            $statistics
        );
    }

    private function function(string $code, string $role): int
    {
        $this->pdo->prepare('INSERT INTO functions (desk_code, label, role) VALUES (?, ?, ?)')->execute([$code, $code, $role]);

        return (int) $this->pdo->lastInsertId();
    }

    private function placed(string $deskId, string $gender, string $birthDate, int $functionId): int
    {
        $memberId = $this->member($deskId);
        $this->pdo->prepare('UPDATE member_years SET gender_encrypted = ?, birth_date_encrypted = ? WHERE member_id = ?')->execute([
            $this->encryption->encrypt($gender, 'member_years.gender'),
            $this->encryption->encrypt($birthDate, 'member_years.birth_date'),
            $memberId,
        ]);
        $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)')
            ->execute([$this->memberYear($memberId), $functionId, $this->sectionId]);

        return $memberId;
    }
}
