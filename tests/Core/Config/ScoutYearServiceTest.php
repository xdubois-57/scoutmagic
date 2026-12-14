<?php

declare(strict_types=1);

namespace Tests\Core\Config;

use Core\Config\ScoutYearService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ScoutYearServiceTest extends TestCase
{
    private \PDO $pdo;
    private ScoutYearService $service;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->service = new ScoutYearService($this->pdo);
    }

    public function testGetCurrentYearCreatesYearIfNoneExists(): void
    {
        $year = $this->service->getCurrentYear();

        $this->assertNotEmpty($year['label']);
        $this->assertGreaterThan(0, $year['id']);

        // Verify it was persisted
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM scout_years');
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    /** The fixture's table is hand-built: this is schema/core.sql's key, added where a test is about it. */
    private function declareTheLabelKey(): void
    {
        $this->pdo->exec('CREATE UNIQUE INDEX uq_scout_years_label ON scout_years (label)');
    }

    /** The key that makes the race impossible to lose: the same label cannot be stored twice (#1509). */
    public function testTheSameLabelCannotBeStoredTwice(): void
    {
        $this->declareTheLabelKey();
        $this->service->ensureYear('2031-2032');

        $this->expectException(\PDOException::class);
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) "
            . "VALUES ('2031-2032', '2031-09-01', '2032-08-31', 1)"
        );
    }

    /**
     * Another request inserted the year between our SELECT and our INSERT:
     * the INSERT is refused, and the row that won is the answer.
     */
    public function testALostRaceReturnsTheRowThatWon(): void
    {
        $this->declareTheLabelKey();
        $winner = (new ScoutYearService($this->pdo))->ensureYear('2031-2032');

        $loser = new class ($this->pdo) extends ScoutYearService {
            private bool $firstLookup = true;

            protected function findYearId(string $label): ?int
            {
                if ($this->firstLookup) {
                    $this->firstLookup = false;

                    return null; // the SELECT that ran before the winner's INSERT
                }

                return parent::findYearId($label);
            }
        };

        $this->assertSame($winner, $loser->ensureYear('2031-2032'));
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM scout_years WHERE label = '2031-2032'")->fetchColumn()
        );
    }

    /**
     * The four fields this service returns are fixed at INSERT and never
     * updated, so repeats within one request are answered from memory —
     * proven by deleting the rows behind the service's back.
     */
    public function testGetCurrentYearAndFindByIdAreMemoized(): void
    {
        $year = $this->service->getCurrentYear();
        $this->assertNotNull($this->service->findById($year['id']));

        $this->pdo->exec('DELETE FROM scout_years');

        $this->assertSame($year, $this->service->getCurrentYear());
        $this->assertSame($year, $this->service->findById($year['id']));
        // …and no ghost row was recreated by the memoized getCurrentYear().
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM scout_years');
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testFindByIdMemoizesAMissWithoutHidingLaterYears(): void
    {
        $this->assertNull($this->service->findById(424242));

        $year = $this->service->getCurrentYear();
        $this->assertNotNull($this->service->findById($year['id']));
    }

    public function testLabelForDateSeptemberStartsNewYear(): void
    {
        $date = new \DateTimeImmutable('2025-09-15');
        $this->assertSame('2025-2026', ScoutYearService::labelForDate($date));
    }

    public function testLabelForDateAugustBelongsToPreviousYear(): void
    {
        $date = new \DateTimeImmutable('2026-08-15');
        $this->assertSame('2025-2026', ScoutYearService::labelForDate($date));
    }

    public function testLabelForDateJanuaryBelongsToPreviousYear(): void
    {
        $date = new \DateTimeImmutable('2026-01-10');
        $this->assertSame('2025-2026', ScoutYearService::labelForDate($date));
    }

    public function testLabelForDateDecemberBelongsToCurrentYear(): void
    {
        $date = new \DateTimeImmutable('2025-12-01');
        $this->assertSame('2025-2026', ScoutYearService::labelForDate($date));
    }

    public function testPreviousYearStartIsTheFirstOfSeptemberOfTheYearBefore(): void
    {
        $this->assertSame('2025-09-01', ScoutYearService::previousYearStart(new \DateTimeImmutable('2026-09-01')));
        $this->assertSame('2024-09-01', ScoutYearService::previousYearStart(new \DateTimeImmutable('2026-08-31')));
        $this->assertSame('2024-09-01', ScoutYearService::previousYearStart(new \DateTimeImmutable('2025-12-14')));
    }

    public function testNextLabelComputesFollowingYear(): void
    {
        $this->assertSame('2026-2027', ScoutYearService::nextLabel('2025-2026'));
        $this->assertSame('2001-2002', ScoutYearService::nextLabel('2000-2001'));
    }

    public function testEnsureYearIsIdempotent(): void
    {
        $id1 = $this->service->ensureYear('2024-2025');
        $id2 = $this->service->ensureYear('2024-2025');

        $this->assertSame($id1, $id2);

        $stmt = $this->pdo->query('SELECT COUNT(*) FROM scout_years');
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    public function testCurrentAndPreviousYearIdsReturnsBothWhenAPreviousYearExists(): void
    {
        $currentLabel = ScoutYearService::labelForDate(new \DateTimeImmutable());
        $previousId = $this->service->ensureYear(ScoutYearService::previousLabel($currentLabel));
        $current = $this->service->getCurrentYear();

        $this->assertSame([$current['id'], $previousId], $this->service->currentAndPreviousYearIds());
    }

    public function testCurrentAndPreviousYearIdsIsCurrentOnlyOnAFreshInstallation(): void
    {
        $current = $this->service->getCurrentYear();

        $this->assertSame([$current['id']], $this->service->currentAndPreviousYearIds());
    }

    public function testGetAllReturnsOrderedByStartDateAsc(): void
    {
        $this->service->ensureYear('2023-2024');
        $this->service->ensureYear('2025-2026');
        $this->service->ensureYear('2024-2025');

        $all = $this->service->getAll();

        $this->assertCount(3, $all);
        $this->assertSame('2023-2024', $all[0]['label']);
        $this->assertSame('2024-2025', $all[1]['label']);
        $this->assertSame('2025-2026', $all[2]['label']);
    }
}
