<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\LlmConnector\Repository;

use Modules\LlmConnector\Repository\CallBudgetRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The reservation against the engine an installation runs (#1835).
 *
 * `reserve()` decides on `rowCount()` after an UPDATE, which MySQL and
 * MariaDB report as rows CHANGED and SQLite as rows MATCHED; the statement
 * always changes the row it matches, so both agree — but that is a premise,
 * asserted below rather than assumed. `countCategory()` writes the upsert's
 * second spelling, which the in-memory suite never runs. The tables are the
 * ones the migration builds from modules/llm_connector/schema.sql.
 */
#[Group('database')]
final class CallBudgetRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private CallBudgetRepository $budget;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->budget = new CallBudgetRepository($this->pdo);
    }

    public function testThisConnectionIsTheProductionEngine(): void
    {
        $this->assertSame('mysql', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    public function testAnUpdateThatIncrementsReportsOneChangedRow(): void
    {
        $this->pdo->exec("INSERT INTO llm_call_days (usage_day, calls_used) VALUES ('2026-09-19', 5)");

        $statement = $this->pdo->prepare(
            'UPDATE llm_call_days SET calls_used = calls_used + 1 WHERE usage_day = ? AND calls_used < ?'
        );
        $statement->execute(['2026-09-19', 10]);
        $this->assertSame(1, $statement->rowCount());

        $statement->execute(['2026-09-19', 6]);
        $this->assertSame(0, $statement->rowCount(), 'at the cap, nothing matches');
    }

    public function testTheNthCallIsAllowedAndTheNextOneRefused(): void
    {
        $outcomes = [];
        for ($call = 1; $call <= 4; $call++) {
            $outcomes[] = $this->budget->reserve('2026-09-19', 3);
        }

        $this->assertSame(
            [
                CallBudgetRepository::FIRST_OF_THE_DAY,
                CallBudgetRepository::RESERVED,
                CallBudgetRepository::RESERVED,
                CallBudgetRepository::REFUSED,
            ],
            $outcomes
        );
        $this->assertSame(3, $this->budget->used('2026-09-19'));
    }

    public function testASecondProcessCreatingTheRowFirstIsHandledAsAnAlreadyExistingDay(): void
    {
        // The state the loser of the first-call race finds: its UPDATE
        // matched nothing, then its INSERT meets the other process's row.
        $this->pdo->exec("INSERT INTO llm_call_days (usage_day, calls_used) VALUES ('2026-09-19', 0)");

        $this->assertSame(CallBudgetRepository::RESERVED, $this->budget->reserve('2026-09-19', 2));
        $this->assertSame(1, $this->budget->used('2026-09-19'));
    }

    public function testCategoriesFoldThroughTheMysqlUpsert(): void
    {
        $this->budget->countCategory('2026-09-19', 'cheap');
        $this->budget->countCategory('2026-09-19', 'cheap');
        $this->budget->countCategory('2026-09-19', 'probe');

        $this->assertSame(['cheap' => 2, 'probe' => 1], $this->budget->categoriesFor('2026-09-19'));
    }

    public function testTheCapNoticeIsClaimedByOneCallerOnly(): void
    {
        $this->budget->reserve('2026-09-19', 1);

        $this->assertTrue($this->budget->claimCapNotice('2026-09-19', '2026-09-19 10:00:00'));
        $this->assertFalse($this->budget->claimCapNotice('2026-09-19', '2026-09-19 10:00:01'));
    }
}
