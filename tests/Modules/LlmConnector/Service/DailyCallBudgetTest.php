<?php

declare(strict_types=1);

namespace Tests\Modules\LlmConnector\Service;

use Core\Config\SettingService;
use Core\Journal\JournalService;
use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Repository\CallBudgetRepository;
use Modules\LlmConnector\Service\DailyCallBudget;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The installation's daily AI call budget (#1835): who is refused, when, and
 * what the refusal does and does not leave behind.
 */
#[Group('database')]
final class DailyCallBudgetTest extends TestCase
{
    private \PDO $pdo;
    private CallBudgetRepository $repository;
    /** @var string the stored cap, as the settings table would answer it */
    private string $storedCap = '3';
    private \DateTimeImmutable $now;
    /** @var list<array{string, array<string, mixed>}> */
    private array $journaled = [];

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
        $this->repository = new CallBudgetRepository($this->pdo);
        $this->now = new \DateTimeImmutable('2026-09-19 14:00:00', new \DateTimeZone('Europe/Brussels'));
        $this->journaled = [];
    }

    private function budget(?CallBudgetRepository $repository = null): DailyCallBudget
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(fn () => $this->storedCap);
        $settings->method('setInternal')->willReturnCallback(function (string $key, string $value): void {
            $this->storedCap = $value;
        });

        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willReturnCallback(function (string $c, string $type, string $l, string $d, array $context = []): void {
            $this->journaled[] = [$type, $context];
        });

        return new DailyCallBudget($repository ?? $this->repository, $settings, $journal, fn () => $this->now);
    }

    private function refusalCode(DailyCallBudget $budget, string $category = 'other'): ?int
    {
        try {
            $budget->reserve($category);
        } catch (LlmException $e) {
            return $e->getCode();
        }

        return null;
    }

    public function testTheNthCallIsAllowedAndTheNextOneIsRefusedWithATypedError(): void
    {
        $budget = $this->budget();

        $this->assertNull($this->refusalCode($budget));
        $this->assertNull($this->refusalCode($budget));
        $this->assertNull($this->refusalCode($budget));
        $this->assertSame(LlmException::DAILY_BUDGET_REACHED, $this->refusalCode($budget));
        $this->assertNotSame(LlmException::RATE_LIMITED, LlmException::DAILY_BUDGET_REACHED);
    }

    public function testTheRefusalNamesWhenTheBudgetComesBack(): void
    {
        $budget = $this->budget();
        for ($call = 0; $call < 3; $call++) {
            $budget->reserve();
        }

        try {
            $budget->reserve();
            $this->fail('The fourth call should be refused.');
        } catch (LlmException $e) {
            $this->assertTrue($e->isLocalBudgetRefusal());
            $this->assertSame('2026-09-20 00:00:00', $e->availableAgainAt?->format('Y-m-d H:i:s'));
            $this->assertStringContainsString('plafond journalier', $e->getMessage());
        }
    }

    public function testTheCapNoticeIsJournaledOncePerDayHoweverManyCallsAreRefused(): void
    {
        $budget = $this->budget();
        for ($call = 0; $call < 3; $call++) {
            $budget->reserve();
        }
        for ($call = 0; $call < 5; $call++) {
            $this->refusalCode($budget);
        }

        $this->assertCount(1, $this->journaled);
        $this->assertSame('llm_daily_budget_reached', $this->journaled[0][0]);
        $this->assertSame(['cap' => 3, 'day' => '2026-09-19'], $this->journaled[0][1]);
    }

    public function testTheNextDayStartsAtZeroAndGetsItsOwnNotice(): void
    {
        $budget = $this->budget();
        for ($call = 0; $call < 4; $call++) {
            $this->refusalCode($budget);
        }

        $this->now = $this->now->modify('+1 day');
        $this->assertNull($this->refusalCode($budget), 'a new calendar day is a new counter');
        $this->assertSame(1, $budget->snapshot()['used']);

        $this->refusalCode($budget);
        $this->refusalCode($budget);
        $this->refusalCode($budget);
        $this->assertCount(2, $this->journaled, 'one notice for each day that reached the cap');
    }

    public function testMidnightOfTheUnitsClockIsTheBoundaryNotUtc(): void
    {
        $budget = $this->budget();
        $this->storedCap = '1';

        $this->now = new \DateTimeImmutable('2026-09-19 23:59:59', new \DateTimeZone('Europe/Brussels'));
        $this->assertNull($this->refusalCode($budget));
        $this->assertSame(LlmException::DAILY_BUDGET_REACHED, $this->refusalCode($budget));

        $this->now = new \DateTimeImmutable('2026-09-20 00:00:00', new \DateTimeZone('Europe/Brussels'));
        $this->assertNull($this->refusalCode($budget));
    }

    public function testTheDayChangeDuringTheSummerTimeShiftsKeepsOneCounterPerCalendarDay(): void
    {
        $zone = new \DateTimeZone('Europe/Brussels');
        $budget = $this->budget();
        $this->storedCap = '2';

        // 2026-03-29 has 23 hours, 2026-10-25 has 25: neither changes what « a day » is.
        foreach (['2026-03-29 00:30:00', '2026-03-29 23:30:00'] as $moment) {
            $this->now = new \DateTimeImmutable($moment, $zone);
            $this->assertNull($this->refusalCode($budget), $moment);
        }
        $this->assertSame(2, $this->repository->used('2026-03-29'));
        foreach (['2026-10-25 01:30:00', '2026-10-25 23:30:00'] as $moment) {
            $this->now = new \DateTimeImmutable($moment, $zone);
            $this->assertNull($this->refusalCode($budget), $moment);
        }
        $this->assertSame(2, $this->repository->used('2026-10-25'));

        $this->now = new \DateTimeImmutable('2026-10-25 02:30:00', $zone);
        $this->assertSame(LlmException::DAILY_BUDGET_REACHED, $this->refusalCode($budget));
        $this->assertSame('2026-10-26 00:00:00', $budget->snapshot()['resets_at']->format('Y-m-d H:i:s'));
    }

    public function testRaisingTheCapTakesEffectAtOnceAndLoweringItKeepsWhatWasConsumed(): void
    {
        $budget = $this->budget();
        for ($call = 0; $call < 3; $call++) {
            $budget->reserve();
        }
        $this->assertSame(LlmException::DAILY_BUDGET_REACHED, $this->refusalCode($budget));

        $this->assertNull($budget->saveCap('10'));
        $this->assertNull($this->refusalCode($budget));
        $this->assertSame(4, $budget->snapshot()['used']);

        $this->assertNull($budget->saveCap('2'));
        $this->assertSame(LlmException::DAILY_BUDGET_REACHED, $this->refusalCode($budget));
        $this->assertSame(4, $budget->snapshot()['used'], 'lowering never rewrites what was authorised');
        $this->assertTrue($budget->snapshot()['exhausted']);
    }

    public function testTheStateLiftsWhenTheCapIsRaisedAboveTheCounter(): void
    {
        $budget = $this->budget();
        for ($call = 0; $call < 3; $call++) {
            $budget->reserve();
        }
        $this->assertTrue($budget->isExhausted());

        $budget->saveCap('50');

        $this->assertFalse($budget->isExhausted());
        $this->assertSame(47, $budget->snapshot()['remaining']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCaps(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-5'],
            'decimal' => ['10.5'],
            'blank' => ['   '],
            'empty' => [''],
            'word' => ['illimité'],
            'exponent' => ['1e3'],
            'too long' => ['1234567890'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCaps')]
    public function testACapThatIsNotAStrictlyPositiveIntegerIsRefusedAndNothingIsStored(string $value): void
    {
        $budget = $this->budget();

        $this->assertNotNull($budget->saveCap($value));
        $this->assertSame('3', $this->storedCap);
    }

    public function testThereIsNoUnlimitedValueAnUnusableStoredCapFallsBackToTheDefault(): void
    {
        foreach (['', '0', '-1', 'abc', '1.5', '99999999999'] as $stored) {
            $this->storedCap = $stored;
            $this->assertSame(DailyCallBudget::DEFAULT_CAP, $this->budget()->cap(), $stored);
        }
    }

    public function testACustomCapIsKeptAsIs(): void
    {
        $this->storedCap = '200';

        $this->assertSame(200, $this->budget()->cap());
    }

    public function testACounterThatCannotBeUsedRefusesTheCallRatherThanSendItUncounted(): void
    {
        $this->pdo->exec('DROP TABLE llm_call_days');

        $budget = $this->budget();

        $this->assertSame(LlmException::BUDGET_UNAVAILABLE, $this->refusalCode($budget));
        $this->assertTrue((new \ReflectionClass(LlmException::class))->hasMethod('budgetUnavailable'));
        $this->assertFalse($budget->snapshot()['available']);
        $this->assertFalse($budget->snapshot()['exhausted'], 'an unreadable counter is not « plafond atteint »');
    }

    public function testCategoriesSplitTheStatisticsButNeverTheCap(): void
    {
        $budget = $this->budget();
        $this->storedCap = '10';

        $budget->reserve('cheap');
        $budget->reserve('capable');
        $budget->reserve('probe');
        $budget->reserve('selection');
        $budget->reserve('not a category');
        $budget->reserve();

        $snapshot = $budget->snapshot();
        $this->assertSame(6, $snapshot['used'], 'the total is one figure, uncategorised calls included');
        $this->assertEqualsCanonicalizing(
            ['cheap' => 1, 'capable' => 1, 'probe' => 1, 'selection' => 1, 'other' => 2],
            $snapshot['categories']
        );
    }

    public function testOldDaysArePurgedWhenANewDayStarts(): void
    {
        $this->repository->reserve('2026-01-01', 5);
        $this->repository->countCategory('2026-01-01', 'cheap');

        $this->budget()->reserve();

        $this->assertSame(0, $this->repository->used('2026-01-01'));
        $this->assertSame([], $this->repository->categoriesFor('2026-01-01'));
        $this->assertSame(1, $this->repository->used('2026-09-19'));
    }

    public function testNothingPersonalReachesTheCounterOrTheJournalEntry(): void
    {
        $budget = $this->budget();
        $this->storedCap = '1';
        $budget->reserve('cheap');
        $this->refusalCode($budget);

        $columns = array_merge(
            array_column($this->pdo->query('PRAGMA table_info(llm_call_days)')->fetchAll(\PDO::FETCH_ASSOC), 'name'),
            array_column($this->pdo->query('PRAGMA table_info(llm_call_categories)')->fetchAll(\PDO::FETCH_ASSOC), 'name')
        );
        $this->assertSame(['usage_day', 'calls_used', 'cap_notified_at', 'usage_day', 'category', 'calls'], $columns);
        $this->assertSame(['cap', 'day'], array_keys($this->journaled[0][1]));
    }
}
