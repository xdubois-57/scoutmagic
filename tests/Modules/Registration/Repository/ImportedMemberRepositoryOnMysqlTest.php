<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Registration\Repository;

use Core\Security\EncryptionService;
use Modules\Registration\Repository\ImportedMemberRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Registration\RegistrationTestHelper;
use Tests\UsesProductionEngine;

/**
 * `ImportedMemberRepository::existedBefore()` (issue #1518) on the engine
 * production runs. Its answer is the engine's twice over: a DATETIME
 * column compared with a bound string, to the second, and a scalar
 * subquery inside an EXISTS — the two shapes SQLite accepts and answers
 * as plain text, where MySQL and MariaDB compare typed values.
 */
#[Group('database')]
class ImportedMemberRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private ImportedMemberRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new ImportedMemberRepository($this->pdo, $this->encryption);
    }

    public function testTheCreationDateIsComparedToTheSecond(): void
    {
        $yearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $filedAt = new \DateTimeImmutable('2026-03-15 10:00:00');
        $before = RegistrationTestHelper::insertMember($this->pdo, 'B', new \DateTimeImmutable('2026-03-15 09:59:59'));
        $same = RegistrationTestHelper::insertMember($this->pdo, 'S', new \DateTimeImmutable('2026-03-15 10:00:00'));
        $after = RegistrationTestHelper::insertMember($this->pdo, 'A', new \DateTimeImmutable('2026-03-15 10:00:01'));

        // The premise: the column holds the instant written, not a default.
        $stmt = $this->pdo->prepare('SELECT created_at FROM members WHERE id = ?');
        $stmt->execute([$same]);
        $this->assertSame('2026-03-15 10:00:00', (string) $stmt->fetchColumn());

        $this->assertTrue($this->repository->existedBefore($before, $yearId, $filedAt));
        // A member created in the filing second itself counts as before
        // (#1575 review): the link it would open is the one #1518 closes.
        $this->assertTrue($this->repository->existedBefore($same, $yearId, $filedAt));
        $this->assertFalse($this->repository->existedBefore($after, $yearId, $filedAt));
    }

    public function testARowOfAnEarlierYearCountsAndOneOfTheSameOrALaterYearDoesNot(): void
    {
        $earlier = RegistrationTestHelper::insertScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $requestYear = RegistrationTestHelper::insertScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $later = RegistrationTestHelper::insertScoutYear($this->pdo, '2027-2028', '2027-09-01', '2028-08-31');
        $filedAt = new \DateTimeImmutable('2026-03-15 10:00:00');

        $returning = RegistrationTestHelper::insertMember($this->pdo, 'R', new \DateTimeImmutable('2026-06-01'));
        RegistrationTestHelper::insertMemberYearRow(
            $this->pdo,
            $this->encryption,
            $returning,
            $earlier,
            'R',
            'R',
            null,
            active: false
        );
        $new = RegistrationTestHelper::insertMember($this->pdo, 'N', new \DateTimeImmutable('2026-06-01'));
        RegistrationTestHelper::insertMemberYearRow($this->pdo, $this->encryption, $new, $requestYear, 'N', 'N', null);
        RegistrationTestHelper::insertMemberYearRow($this->pdo, $this->encryption, $new, $later, 'N', 'N', null);

        $this->assertTrue($this->repository->existedBefore($returning, $requestYear, $filedAt));
        $this->assertFalse($this->repository->existedBefore($new, $requestYear, $filedAt));
        $this->assertFalse($this->repository->existedBefore($new, $earlier, $filedAt));
    }
}
