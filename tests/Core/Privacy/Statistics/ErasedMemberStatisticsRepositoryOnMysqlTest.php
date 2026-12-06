<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Statistics;

use Core\Privacy\Statistics\ErasedMemberStatisticsRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * What erased members leave in the statistics (RGPD decision D3, IT-04),
 * on the production engine: counted before the erasure, folded at the end
 * of the pass, and never a cell under five people. How the statistics page
 * adds them back to its live count is the module's own test
 * (Tests\Modules\MemberStats\Service\ErasedMembersInStatisticsOnMysqlTest).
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
    }

    /** D3: « ce total-là n'est gardé que s'il atteint 5 » — under five, nothing is stored, not even aside. */
    public function testAYearUnderFiveIsDiscardedNotKeptAside(): void
    {
        $statistics = new ErasedMemberStatisticsRepository($this->pdo, $this->encryption);
        $statistics->record([$this->placed('DESK-1', 'F', '2017-03-04', $this->animeFunction)]);

        $statistics->settle();

        $this->assertSame(0, $this->countWhere('privacy_statistics', '1 = 1'), 'One person\'s count is not stored at all.');
    }

    /**
     * PR #1694 review: an animateur erased alone, then thirty animés of the
     * same year in a later pass. The first count must not come back as a
     * one-person cell beside « anime = 30 ».
     */
    public function testALonePersonErasedFirstIsNeverPublishedBesideTheGroupErasedLater(): void
    {
        $statistics = new ErasedMemberStatisticsRepository($this->pdo, $this->encryption);
        $statistics->record([$this->placed('DESK-C', 'M', '1999-01-01', $this->chiefFunction)]);
        $statistics->settle();

        for ($i = 1; $i <= 30; $i++) {
            $statistics->record([$this->placed("DESK-{$i}", 'F', '2017-03-04', $this->animeFunction)]);
        }
        $statistics->settle();

        $this->assertSame(
            [['dims' => ['anime', (string) $this->sectionId], 'people' => 30]],
            $statistics->settledCells($this->yearId, ErasedMemberStatisticsRepository::MEASURE_HEADCOUNT)
        );
        $this->assertSame(
            0,
            $this->countWhere('privacy_statistics', 'people < 5'),
            'No stored row, settled or not, describes fewer than five people.'
        );
    }

    /**
     * PR #1694 review: an erasure that commits a raw cell while a pass is
     * settling the same year must not lose it. The settlement replaces the
     * rows it read, by id; the late cell stays raw for the next one.
     */
    public function testACellCommittedWhileSettlingIsKeptForTheNextSettlement(): void
    {
        $first = new ErasedMemberStatisticsRepository($this->pdo, $this->encryption);
        for ($i = 1; $i <= 5; $i++) {
            $first->record([$this->placed("DESK-{$i}", 'F', '2017-03-04', $this->animeFunction)]);
        }
        $late = $this->placed('DESK-LATE', 'F', '2017-03-04', $this->animeFunction);
        $credentials = self::productionEngineCredentials();
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $probed = false;
        $settling = new class (
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $credentials['host'], $credentials['port'], $database),
            $credentials['user'],
            $credentials['password'],
            function () use ($first, $late, &$probed): void {
                if (!$probed) {
                    $probed = true;
                    // Another erasure, on the test's own connection: committed at once.
                    $first->record([$late]);
                }
            }
        ) extends \PDO {
            public function __construct(string $dsn, string $user, string $password, private \Closure $probe)
            {
                parent::__construct($dsn, $user, $password, [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            }

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                // After the pair was read, before its rows are replaced.
                if (str_starts_with($query, 'DELETE FROM privacy_statistics')) {
                    ($this->probe)();
                }

                return parent::prepare($query, $options);
            }
        };

        (new ErasedMemberStatisticsRepository($settling, $this->encryption))->settle();

        $this->assertTrue($probed, 'The probe ran between the read and the replacement.');
        $this->assertSame(
            1,
            $this->countWhere('privacy_statistics', "measure = 'headcount' AND settled = 0"),
            'The late cell is still there, raw.'
        );
        $first->settle();
        $this->assertSame(
            [['dims' => ['anime', (string) $this->sectionId], 'people' => 6]],
            $first->settledCells($this->yearId, ErasedMemberStatisticsRepository::MEASURE_HEADCOUNT),
            'All six are counted.'
        );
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
