<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\MemberStats\Service;

use Core\Database\Connection;
use Core\Member\MemberYearService;
use Core\Member\SectionService;
use Core\Privacy\Statistics\ErasedMemberStatisticsRepository;
use Modules\MemberStats\Repository\MemberStatsRepository;
use Modules\MemberStats\Service\MemberStatsService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The statistics page adds what erased former members left (RGPD decision
 * D3, IT-04, Core\Privacy\Statistics\ErasedMemberStatisticsRepository) to
 * its live count, on the production engine — so a past year does not lose
 * a member each time one is erased, and never counts one twice.
 */
#[Group('database')]
final class ErasedMembersInStatisticsOnMysqlTest extends ModulePrivacyTestCase
{
    private int $sectionId;

    private int $animeFunction;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sectionId = $this->section('Louveteaux');
        $this->pdo->prepare('INSERT INTO functions (desk_code, label, role) VALUES (?, ?, ?)')
            ->execute(['ANIME', 'ANIME', 'identified']);
        $this->animeFunction = (int) $this->pdo->lastInsertId();
    }

    public function testErasedAnimesAreAddedBackToThePyramidOfTheirYear(): void
    {
        $statistics = new ErasedMemberStatisticsRepository($this->pdo, $this->encryption);
        // Six girls born in 2017: 9 years old in 2026-2027, second year of Louveteaux.
        for ($i = 1; $i <= 6; $i++) {
            $statistics->record([$this->placed("DESK-{$i}", 'F', '2017-03-04')]);
        }
        $this->eraseEveryLiveYear();
        $statistics->settle();

        $stats = $this->service($this->pdo)->getStatistics($this->yearId, 2026);

        $this->assertSame(6, $stats['totals']['total']);
        $this->assertSame(6, $stats['totals']['female']);
        $this->assertSame(0, $stats['erased_unplaced']);
        $this->assertSame(6, $stats['branches'][1]['rows'][1]['female'], 'Louveteaux, 2e année.');
    }

    public function testAMergedCellIsCountedInTheTotalsWithoutAPlace(): void
    {
        $statistics = new ErasedMemberStatisticsRepository($this->pdo, $this->encryption);
        // Two girls and three boys of 3rd year: no year-and-gender cell
        // reaches five, so they are kept at the branch only.
        foreach (['F', 'F', 'M', 'M', 'M'] as $i => $gender) {
            $statistics->record([$this->placed('DESK-X' . $i, $gender, '2016-03-04')]);
        }
        $this->eraseEveryLiveYear();
        $statistics->settle();

        $stats = $this->service($this->pdo)->getStatistics($this->yearId, 2026);

        $this->assertSame(5, $stats['totals']['total']);
        $this->assertSame(5, $stats['erased_unplaced']);
        $this->assertSame(0, $stats['branches'][1]['rows'][2]['total'], 'Nobody is placed in a row they could be found in.');
        // PR #1694 review: a gender merged away lands in « other », as an
        // unreadable one does on the live side — the totals still add up.
        $totals = $stats['totals'];
        $this->assertSame($totals['total'], $totals['male'] + $totals['female'] + $totals['other']);
        $this->assertSame(['male' => 0, 'female' => 0, 'other' => 5], array_intersect_key($totals, ['male' => 0, 'female' => 0, 'other' => 0]));
        foreach ($stats['branches'] as $branch) {
            foreach ($branch['rows'] as $row) {
                $this->assertSame($row['total'], $row['male'] + $row['female'] + $row['other']);
            }
        }
    }

    /**
     * PR #1694 review: a purge that erases and settles six children between
     * the page's two reads must not make them count twice — once alive,
     * once erased. Both reads come from one snapshot.
     */
    public function testAnErasureBetweenTheTwoReadsDoesNotCountAChildTwice(): void
    {
        $statistics = new ErasedMemberStatisticsRepository($this->pdo, $this->encryption);
        for ($i = 1; $i <= 6; $i++) {
            $statistics->record([$this->placed("DESK-{$i}", 'F', '2017-03-04')]);
        }
        $probed = false;
        $page = $this->connectionThatInterleaves(function () use ($statistics, &$probed): void {
            if (!$probed) {
                $probed = true;
                // The purge, on another connection: committed at once.
                $this->eraseEveryLiveYear();
                $statistics->settle();
            }
        });

        $stats = $this->service($page)->getStatistics($this->yearId, 2026);

        $this->assertTrue($probed, 'The purge ran between the live read and the erased one.');
        $this->assertSame(6, $stats['totals']['total'], 'Six children, counted once.');
        $this->assertSame(1, $this->countWhere('privacy_statistics', "measure = 'pyramid' AND settled = 1 AND people = 6"));
    }

    private function service(\PDO $pdo): MemberStatsService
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
            new MemberStatsRepository(Connection::withPdo($pdo), $this->encryption),
            $sections,
            new MemberYearService(),
            new ErasedMemberStatisticsRepository($pdo, $this->encryption)
        );
    }

    /** What an erasure does to the rows the statistics page reads. */
    private function eraseEveryLiveYear(): void
    {
        $this->pdo->exec('DELETE FROM member_functions');
        $this->pdo->exec('DELETE FROM member_years');
    }

    /**
     * A connection that runs $probe when the page prepares its read of the
     * settled cells: after the live rows were read, before the erased ones.
     */
    private function connectionThatInterleaves(\Closure $probe): \PDO
    {
        $credentials = self::productionEngineCredentials();
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();

        return new class (
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $credentials['host'], $credentials['port'], $database),
            $credentials['user'],
            $credentials['password'],
            $probe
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
                if (str_contains($query, 'AND settled = 1')) {
                    ($this->probe)();
                }

                return parent::prepare($query, $options);
            }
        };
    }

    private function placed(string $deskId, string $gender, string $birthDate): int
    {
        $memberId = $this->member($deskId);
        $this->pdo->prepare('UPDATE member_years SET gender_encrypted = ?, birth_date_encrypted = ? WHERE member_id = ?')->execute([
            $this->encryption->encrypt($gender, 'member_years.gender'),
            $this->encryption->encrypt($birthDate, 'member_years.birth_date'),
            $memberId,
        ]);
        $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)')
            ->execute([$this->memberYear($memberId), $this->animeFunction, $this->sectionId]);

        return $memberId;
    }
}
