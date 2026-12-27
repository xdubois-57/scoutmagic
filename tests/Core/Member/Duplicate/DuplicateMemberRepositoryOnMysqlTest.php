<?php

declare(strict_types=1);

namespace Tests\Core\Member\Duplicate;

use Core\Database\AdvisoryLock;
use Core\Member\Duplicate\DuplicateMemberDetector;
use Core\Member\Duplicate\DuplicateMemberRepository;
use Core\Security\EncryptionService;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #2128, on the production engine: the lock of the full search, which
 * SQLite does not have, and the query that orders every identity.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class DuplicateMemberRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const LOCK = 'member_duplicate_search';

    public function testASearchAnotherRequestIsRunningIsNotRunAgain(): void
    {
        $pdo = $this->productionEngine();
        $repository = new DuplicateMemberRepository($pdo, $this->encryption());
        $detector = new DuplicateMemberDetector($repository);
        $other = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();

        // The premise: this engine does refuse a lock somebody else holds.
        $this->assertTrue(AdvisoryLock::acquire($other, self::LOCK));
        try {
            $this->assertFalse(AdvisoryLock::acquire($pdo, self::LOCK));
            $this->assertNull($detector->detectAll());
        } finally {
            AdvisoryLock::release($other, self::LOCK);
        }

        $this->assertSame(0, $detector->detectAll());
        // And the search let its own lock go.
        $this->assertTrue(AdvisoryLock::acquire($other, self::LOCK));
        AdvisoryLock::release($other, self::LOCK);
    }

    public function testTheFicheWhoseHistoryStartsFirstIsKept(): void
    {
        $pdo = $this->productionEngine();
        $encryption = $this->encryption();
        $repository = new DuplicateMemberRepository($pdo, $encryption);

        $year = $pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)');
        $year->execute(['2025-2026', '2025-09-01', '2026-08-31']);
        $older = (int) $pdo->lastInsertId();
        $year->execute(['2026-2027', '2026-09-01', '2027-08-31']);
        $newer = (int) $pdo->lastInsertId();

        // Created in the order of a migration: the later season first.
        $recent = $this->member($pdo, $encryption, 'DUP-2', $newer);
        $first = $this->member($pdo, $encryption, 'DUP-1', $older);

        $this->assertSame(1, (new DuplicateMemberDetector($repository))->detectAll());
        $pending = $repository->findPending();
        $this->assertSame($first, $pending[0]['kept_member_id']);
        $this->assertSame($recent, $pending[0]['duplicate_member_id']);
    }

    private function encryption(): EncryptionService
    {
        return new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    private function member(\PDO $pdo, EncryptionService $encryption, string $deskId, int $scoutYearId): int
    {
        $pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);
        $memberId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                 birth_date_encrypted)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $scoutYearId,
            $encryption->encrypt('Pierre', 'member_years.first_name'),
            $encryption->encrypt('Grosjean', 'member_years.last_name'),
            $encryption->encrypt('2010-04-12', 'member_years.birth_date'),
        ]);

        return $memberId;
    }
}
