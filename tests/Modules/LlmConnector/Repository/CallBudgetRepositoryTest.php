<?php

declare(strict_types=1);

namespace Tests\Modules\LlmConnector\Repository;

use Modules\LlmConnector\Repository\CallBudgetRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The daily call counter (#1835) on the in-memory test database. What only a
 * real engine can answer — rows changed versus rows matched, the upsert's
 * second spelling — is held by CallBudgetRepositoryOnMysqlTest.
 */
#[Group('database')]
final class CallBudgetRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private CallBudgetRepository $budget;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->pdo->exec('CREATE TABLE llm_call_days (
            usage_day TEXT NOT NULL PRIMARY KEY,
            calls_used INTEGER NOT NULL DEFAULT 0,
            cap_notified_at TEXT NULL
        )');
        $this->pdo->exec('CREATE TABLE llm_call_categories (
            usage_day TEXT NOT NULL,
            category TEXT NOT NULL,
            calls INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (usage_day, category)
        )');
        $this->budget = new CallBudgetRepository($this->pdo);
    }

    public function testTheFirstCallOfADayCreatesItsRow(): void
    {
        $this->assertSame(CallBudgetRepository::FIRST_OF_THE_DAY, $this->budget->reserve('2026-09-19', 3));
        $this->assertSame(1, $this->budget->used('2026-09-19'));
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

    public function testARefusedCallIsNotCounted(): void
    {
        $this->budget->reserve('2026-09-19', 1);
        $this->budget->reserve('2026-09-19', 1);
        $this->budget->reserve('2026-09-19', 1);

        $this->assertSame(1, $this->budget->used('2026-09-19'));
    }

    public function testRaisingTheCapAllowsTheNextCallAtOnce(): void
    {
        $this->budget->reserve('2026-09-19', 1);
        $this->assertSame(CallBudgetRepository::REFUSED, $this->budget->reserve('2026-09-19', 1));

        $this->assertSame(CallBudgetRepository::RESERVED, $this->budget->reserve('2026-09-19', 2));
        $this->assertSame(2, $this->budget->used('2026-09-19'));
    }

    public function testLoweringTheCapBelowWhatWasConsumedRefusesWithoutTouchingTheCounter(): void
    {
        $this->budget->reserve('2026-09-19', 10);
        $this->budget->reserve('2026-09-19', 10);
        $this->budget->reserve('2026-09-19', 10);

        $this->assertSame(CallBudgetRepository::REFUSED, $this->budget->reserve('2026-09-19', 2));
        $this->assertSame(3, $this->budget->used('2026-09-19'), 'what was authorised stays counted');
    }

    public function testANewDayStartsAtZero(): void
    {
        $this->budget->reserve('2026-09-19', 1);
        $this->assertSame(CallBudgetRepository::REFUSED, $this->budget->reserve('2026-09-19', 1));

        $this->assertSame(CallBudgetRepository::FIRST_OF_THE_DAY, $this->budget->reserve('2026-09-20', 1));
        $this->assertSame(0, $this->budget->used('2026-09-21'));
    }

    public function testTheCapNoticeIsClaimedOnceADay(): void
    {
        $this->budget->reserve('2026-09-19', 1);

        $this->assertTrue($this->budget->claimCapNotice('2026-09-19', '2026-09-19 10:00:00'));
        $this->assertFalse($this->budget->claimCapNotice('2026-09-19', '2026-09-19 10:00:01'));

        $this->budget->reserve('2026-09-20', 1);
        $this->assertTrue($this->budget->claimCapNotice('2026-09-20', '2026-09-20 08:00:00'));
    }

    public function testCategoriesAreFoldedPerDayAndDoNotChangeTheTotal(): void
    {
        $this->budget->reserve('2026-09-19', 10);
        $this->budget->countCategory('2026-09-19', 'cheap');
        $this->budget->countCategory('2026-09-19', 'cheap');
        $this->budget->countCategory('2026-09-19', 'ocr');

        $this->assertSame(['cheap' => 2, 'ocr' => 1], $this->budget->categoriesFor('2026-09-19'));
        $this->assertSame(1, $this->budget->used('2026-09-19'));
    }

    public function testPurgeDropsOnlyWhatIsOlderThanTheWindow(): void
    {
        foreach (['2026-07-01', '2026-09-19'] as $day) {
            $this->budget->reserve($day, 5);
            $this->budget->countCategory($day, 'cheap');
        }

        $this->assertSame(2, $this->budget->purgeBefore('2026-08-01'));
        $this->assertSame(0, $this->budget->used('2026-07-01'));
        $this->assertSame(1, $this->budget->used('2026-09-19'));
        $this->assertSame([], $this->budget->categoriesFor('2026-07-01'));
    }
}
