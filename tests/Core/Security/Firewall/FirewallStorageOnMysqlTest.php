<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\FirewallRule;
use Core\Security\Firewall\FirewallSourceRepository;
use Core\Security\Firewall\FirewallTier;
use Core\Security\Firewall\SourceLedger;
use Core\Security\Firewall\UsedPuzzleRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * What the firewall's storage leaves to the engine (#2108): a counter and its
 * window reset by one UPDATE, whose assignments MySQL evaluates in order;
 * `rowCount()` deciding who wins; the unique keys; the upsert.
 */
#[Group('database')]
final class FirewallStorageOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const SOURCE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testTheEngineEvaluatesAssignmentsInOrder(): void
    {
        // The premise: on SQLite this answers 1, and the order would not matter.
        $pdo = $this->productionEngine();
        $pdo->exec("INSERT INTO firewall_daily_counts (count_date, counter, total) VALUES ('2027-01-01', 'x', 1)");
        $pdo->exec("UPDATE firewall_daily_counts SET total = 5, counter = CONCAT('n', total)");
        $this->assertSame('n5', $pdo->query('SELECT counter FROM firewall_daily_counts')->fetchColumn());
    }

    public function testTheScoreAddsUpWithinItsWindowAndStartsAgainAfter(): void
    {
        $sources = new FirewallSourceRepository($this->productionEngine());
        $start = new \DateTimeImmutable('2027-01-10 12:00:00');
        foreach ([[0, 5], [9, 10], [11, 5], [12, 10]] as [$minute, $expected]) {
            $now = $start->modify("+{$minute} minutes");
            $sources->addScore(self::SOURCE, 5, $now, $now->modify('-10 minutes'), $now->modify('+1 hour'));
            $this->assertSame($expected, $sources->find(self::SOURCE)?->score, "minute {$minute}");
        }
    }

    public function testTheTwoBurstsAreCountedApartInOneWindow(): void
    {
        $sources = new FirewallSourceRepository($this->productionEngine());
        $start = new \DateTimeImmutable('2027-01-10 12:00:00');
        foreach ([
            [0, FirewallRule::NotFoundBurst, 1, 0],
            [1, FirewallRule::CsrfBurst, 1, 1],
            [2, FirewallRule::NotFoundBurst, 2, 1],
            [11, FirewallRule::CsrfBurst, 0, 1],
            [12, FirewallRule::CsrfBurst, 0, 2],
        ] as [$minute, $rule, $notFound, $csrf]) {
            $now = $start->modify("+{$minute} minutes");
            $sources->addRefusal(self::SOURCE, $rule, $now, $now->modify('-10 minutes'), $now->modify('+1 hour'));
            $source = $sources->find(self::SOURCE);
            $this->assertSame([$notFound, $csrf], [$source?->notFoundCount, $source?->csrfCount], "minute {$minute}");
        }
    }

    public function testOneOffenceIsRecordedOnceHoweverManyRequestsSawIt(): void
    {
        $sources = new FirewallSourceRepository($this->productionEngine());
        $now = new \DateTimeImmutable('2027-01-10 12:00:00');
        $sources->addScore(self::SOURCE, 10, $now, $now->modify('-10 minutes'), $now->modify('+1 hour'));
        $seen = $sources->find(self::SOURCE);
        $this->assertNotNull($seen);
        $record = static fn($source, int $number, \DateTimeImmutable $at): bool => $sources->recordOffence(
            $source,
            $number,
            FirewallTier::forOffence($number),
            FirewallRule::ProbePath,
            '/.env',
            $at
        );

        $this->assertTrue($record($seen, 1, $now));
        $this->assertFalse($record($seen, 1, $now), 'the second request decided on the same state');
        $again = $sources->find(self::SOURCE);
        $this->assertNotNull($again);
        $this->assertTrue($record($again, 2, $now->modify('+1 hour')));
        $this->assertSame(FirewallTier::OneHour, $sources->find(self::SOURCE)?->tier);
    }

    /** The hourly purge between the look and the update: the detection is not lost. */
    public function testARowPurgedMeanwhileIsWrittenAgain(): void
    {
        $pdo = new CountingPdo($this->productionEngine());
        $purges = 0;
        $pdo->meanwhile = static function (string $sql, \PDO $inner) use (&$purges): void {
            if ($purges === 0 && str_starts_with($sql, 'UPDATE')) {
                $purges++;
                $inner->prepare('DELETE FROM firewall_sources')->execute();
            }
        };
        $sources = new FirewallSourceRepository($pdo);
        $now = new \DateTimeImmutable('2027-01-10 12:00:00');
        $sources->addScore(self::SOURCE, 5, $now, $now->modify('-10 minutes'), $now->modify('+1 day'));

        $this->assertSame(1, $purges);
        $this->assertSame(5, $sources->find(self::SOURCE)?->score);
    }

    /** Two answers see the threshold reached: one offence, and one burst in the figures. */
    public function testABurstSeenByTwoRequestsIsCountedOnce(): void
    {
        $inner = $this->productionEngine();
        $pdo = new CountingPdo($inner);
        $journal = new JournalService(new JournalRepository($inner));
        $ledger = static fn(\PDO $on): SourceLedger
            => new SourceLedger(new FirewallSourceRepository($on), new FirewallCounterRepository($on), $journal);
        $now = new \DateTimeImmutable('2027-01-10 12:00:00');
        for ($i = 1; $i < SourceLedger::CSRF_BURST; $i++) {
            $ledger($inner)->recordRefusal(self::SOURCE, FirewallRule::CsrfBurst, FirewallMode::Active, $now);
        }
        $pdo->meanwhile = static function (string $sql) use ($pdo, $ledger, $inner, $now): void {
            if (str_contains($sql, 'SET
                tier = ?')) {
                $pdo->meanwhile = null;
                $ledger($inner)->recordRefusal(self::SOURCE, FirewallRule::CsrfBurst, FirewallMode::Active, $now);
            }
        };
        $ledger($pdo)->recordRefusal(self::SOURCE, FirewallRule::CsrfBurst, FirewallMode::Active, $now);

        $this->assertNull($pdo->meanwhile);
        $this->assertSame(1, (new FirewallSourceRepository($inner))->find(self::SOURCE)?->offenceCount);
        $stmt = $inner->prepare('SELECT SUM(total) FROM firewall_daily_counts WHERE counter = ?');
        $stmt->execute([FirewallRule::CsrfBurst->counter()]);
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    public function testOneRequestAnHourMayWriteTheJournalLine(): void
    {
        $sources = new FirewallSourceRepository($this->productionEngine());
        $now = new \DateTimeImmutable('2027-01-10 12:00:00');
        $sources->addScore(self::SOURCE, 5, $now, $now->modify('-10 minutes'), $now->modify('+1 day'));
        $claim = static fn(\DateTimeImmutable $at): bool
            => $sources->claimJournalSlot(self::SOURCE, $at, $at->modify('-1 hour'));

        $this->assertTrue($claim($now));
        $this->assertFalse($claim($now));
        $this->assertFalse($claim($now->modify('+59 minutes')));
        $this->assertTrue($claim($now->modify('+60 minutes')));
    }

    public function testLiftingForgetsTheOffencesAndHappensOnce(): void
    {
        $sources = new FirewallSourceRepository($this->productionEngine());
        $now = new \DateTimeImmutable('2027-01-10 12:00:00');
        $sources->addScore(self::SOURCE, 10, $now, $now->modify('-10 minutes'), $now->modify('+1 hour'));
        $seen = $sources->find(self::SOURCE);
        $this->assertNotNull($seen);
        $sources->recordOffence($seen, 3, FirewallTier::OneDay, FirewallRule::ProbePath, null, $now);
        $this->assertSame(1, $sources->countHeldBack($now));
        $this->assertCount(1, $sources->findHeldBack($now, 10));
        $this->assertSame(0, $sources->countHeldBack($now->modify('+2 days')));
        $this->assertSame(1, $sources->countSeenSince($now->modify('-1 day')));

        $this->assertTrue($sources->lift(self::SOURCE));
        $this->assertFalse($sources->lift(self::SOURCE));
        $this->assertSame(0, $sources->find(self::SOURCE)?->offenceCount);
        $this->assertSame(0, $sources->countHeldBack($now));
    }

    public function testAPuzzleIsSpentOnceAndTheFiguresAddUp(): void
    {
        $pdo = $this->productionEngine();
        $used = new UsedPuzzleRepository($pdo);
        $now = new \DateTimeImmutable('2027-01-10 12:00:00');
        $this->assertTrue($used->spend(self::SOURCE, $now));
        $this->assertFalse($used->spend(self::SOURCE, $now));

        $counters = new FirewallCounterRepository($pdo);
        $counters->increment(FirewallCounterRepository::PROBES, $now->modify('-8 days'));
        $counters->increment(FirewallCounterRepository::PROBES, $now);
        $counters->increment(FirewallCounterRepository::PROBES, $now);
        $this->assertSame(['probes' => 2], $counters->totalsSince($now->modify('-6 days')));
    }
}
