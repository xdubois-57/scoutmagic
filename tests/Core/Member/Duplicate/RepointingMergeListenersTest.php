<?php

declare(strict_types=1);

namespace Tests\Core\Member\Duplicate;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\Duplicate\MergeRowRepository;
use Core\Member\Duplicate\RepointingMergeListener;
use Modules\Attestations\Service\AttestationMergeListener;
use Modules\Camps\Service\CampMergeListener;
use Modules\Fees\Service\FeesMergeListener;
use Modules\Finance\Service\FinanceMergeListener;
use Modules\Rental\Service\RentalMergeListener;
use Modules\SosStaff\Service\SosMergeListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Issue #1462: every RepointingMergeListener, merged then read again. Each
 * listener's own tables are built from its constants — the columns under
 * test, nothing else; the SQL itself is MergeRowRepository's, proven on the
 * production engine by MergeRowRepositoryOnMysqlTest.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class RepointingMergeListenersTest extends TestCase
{
    private const KEPT = 10;
    private const DUPLICATE = 20;

    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
    }

    /** @param class-string<RepointingMergeListener> $class */
    private function listener(string $class): RepointingMergeListener
    {
        $reflection = new \ReflectionClass($class);
        $columns = [];
        foreach ($reflection->getConstant('UNIQUE') as $table => [$column, $scope, $winner]) {
            $winnerColumn = $winner === 'kept' ? [] : [$winner];
            $columns[$table] = array_merge($columns[$table] ?? [], [$column], $scope, $winnerColumn);
        }
        foreach ($reflection->getConstant('PLAIN') as $table => $plainColumns) {
            $columns[$table] = array_merge($columns[$table] ?? [], $plainColumns);
        }
        foreach ($columns as $table => $names) {
            $this->pdo->exec(
                "CREATE TABLE {$table} (id INTEGER PRIMARY KEY, "
                . implode(', ', array_map(static fn(string $c): string => "{$c} INTEGER NULL", array_unique($names)))
                . ')'
            );
        }

        return new $class(new MergeRowRepository($this->pdo), new JournalService(new JournalRepository($this->pdo)));
    }

    private function rowsOf(string $table, string $column, int $member): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?");
        $stmt->execute([$member]);

        return (int) $stmt->fetchColumn();
    }

    /** @return array<string, array{class-string<RepointingMergeListener>}> */
    public static function listeners(): array
    {
        return [
            'sos_staff' => [SosMergeListener::class],
            'rental' => [RentalMergeListener::class],
            'camps' => [CampMergeListener::class],
            'attestations' => [AttestationMergeListener::class],
            'fees' => [FeesMergeListener::class],
            'finance' => [FinanceMergeListener::class],
        ];
    }

    /**
     * A row under the absorbed identity in every member column the listener
     * names: each is announced by the preview it declares, and each is
     * under the kept identity afterwards.
     *
     * @param class-string<RepointingMergeListener> $class
     */
    #[DataProvider('listeners')]
    public function testEveryMemberColumnFollowsTheMerge(string $class): void
    {
        $listener = $this->listener($class);
        $reflection = new \ReflectionClass($class);
        $pairs = [];
        foreach ($reflection->getConstant('PLAIN') as $table => $plainColumns) {
            foreach ($plainColumns as $column) {
                $pairs[] = [$table, $column];
            }
        }
        foreach ($reflection->getConstant('UNIQUE') as $table => [$column]) {
            $pairs[] = [$table, $column];
        }
        foreach ($pairs as [$table, $column]) {
            $this->pdo->prepare("INSERT INTO {$table} ({$column}) VALUES (?)")->execute([self::DUPLICATE]);
        }

        foreach ($listener->mergePreview(self::DUPLICATE) as $label => $count) {
            $this->assertGreaterThan(0, $count, "the preview « {$label} » announces nothing");
        }
        $listener->onMembersMerged(self::KEPT, self::DUPLICATE);

        foreach ($pairs as [$table, $column]) {
            $this->assertSame(0, $this->rowsOf($table, $column, self::DUPLICATE), "{$table}.{$column} stayed behind");
            $this->assertGreaterThan(0, $this->rowsOf($table, $column, self::KEPT), "{$table}.{$column} was lost");
        }
    }

    /**
     * SOS: a day planned under both identities keeps the kept one's, and
     * the deleted duty is journalled — ids and counts only.
     */
    public function testADayPlannedTwiceKeepsTheKeptIdentitysAndIsJournalled(): void
    {
        $listener = $this->listener(SosMergeListener::class);
        $insert = $this->pdo->prepare('INSERT INTO sos_oncall_assignments (member_id, assignment_date) VALUES (?, ?)');
        $insert->execute([self::KEPT, 20261201]);
        $insert->execute([self::DUPLICATE, 20261201]);
        $insert->execute([self::DUPLICATE, 20261202]);

        $listener->onMembersMerged(self::KEPT, self::DUPLICATE);

        $this->assertSame(2, $this->rowsOf('sos_oncall_assignments', 'member_id', self::KEPT));
        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'member_merge_collisions' AND category = 'sos_staff'"
        )->fetchColumn(), true);
        $this->assertSame(
            [
                'kept_member_id' => self::KEPT,
                'merged_member_id' => self::DUPLICATE,
                'collisions' => ['sos_oncall_assignments' => 1],
            ],
            $context
        );
    }

    /** Rental: an asset managed under both identities keeps the active assignment. */
    public function testAnAssetManagedTwiceKeepsTheActiveAssignment(): void
    {
        $listener = $this->listener(RentalMergeListener::class);
        $insert = $this->pdo->prepare(
            'INSERT INTO rental_asset_managers (asset_id, member_id, is_active) VALUES (?, ?, ?)'
        );
        $insert->execute([1, self::KEPT, 0]);
        $insert->execute([1, self::DUPLICATE, 1]);

        $listener->onMembersMerged(self::KEPT, self::DUPLICATE);

        $this->assertSame(1, (int) $this->pdo->query(
            'SELECT is_active FROM rental_asset_managers WHERE asset_id = 1 AND member_id = ' . self::KEPT
        )->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM rental_asset_managers')->fetchColumn());
    }
}
