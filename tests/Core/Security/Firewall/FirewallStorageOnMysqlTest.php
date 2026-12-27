<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\FirewallRule;
use Core\Security\Firewall\FirewallSourceRepository;
use Core\Security\Firewall\FirewallTier;
use Core\Security\Firewall\SecondOpinion\CredentialRepository;
use Core\Security\Firewall\SecondOpinion\Opinion;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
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

    public function testOneRequestAsksAboutASourceUntilItsDayHasPassed(): void
    {
        $sources = new FirewallSourceRepository($this->productionEngine());
        $start = new \DateTimeImmutable('2027-01-10 12:00:00');
        $sources->remember(self::SOURCE, $start->modify('+1 hour'));
        $claim = static function (string $after, string $service = 'reportedip') use ($sources, $start): bool {
            $now = $start->modify($after);

            return $sources->claimReputation(
                self::SOURCE,
                $service,
                $now,
                $now->modify('-24 hours'),
                $now->modify('-10 minutes'),
                $now->modify('+24 hours')
            );
        };

        $this->assertTrue($claim('+0 seconds'));
        $this->assertFalse($claim('+0 seconds'), 'a second request at the same instant');
        $this->assertFalse($claim('+9 minutes'), 'no answer yet');
        $this->assertTrue($claim('+10 minutes'), 'an unanswered one is tried again');
        $sources->storeReputation(self::SOURCE, 'reportedip', 0);
        $this->assertFalse($claim('+24 hours'));
        $this->assertTrue($claim('+24 hours', 'abuseipdb'), 'another service knows nothing of it');
        $sources->storeReputation(self::SOURCE, 'reportedip', 90);
        $this->assertNull($sources->find(self::SOURCE)?->reputationScore, 'an answer that came too late');
        $sources->storeReputation(self::SOURCE, 'abuseipdb', 90);
        $this->assertTrue($claim('+48 hours', 'abuseipdb'));
        $this->assertSame(0, $sources->deleteExpired($start->modify('+71 hours')), 'kept as long as its score');
    }

    public function testWhoConfirmedAnOffenceIsKeptWhileItHoldsAndNoLonger(): void
    {
        $sources = new FirewallSourceRepository($this->productionEngine());
        $now = new \DateTimeImmutable('2027-01-10 12:00:00');
        $sources->remember(self::SOURCE, $now->modify('+1 hour'));
        $seen = $sources->find(self::SOURCE);
        $this->assertNotNull($seen);
        $offend = static fn(): bool => $sources->recordOffence(
            $seen,
            1,
            FirewallTier::OneDay,
            FirewallRule::ProbePath,
            null,
            $now,
            'reportedip'
        );

        $this->assertTrue($offend());
        $this->assertFalse($offend(), 'the offence it was decided on has changed');
        $this->assertSame(0, $sources->forgetConfirmations($now->modify('+23 hours')));
        $this->assertSame('reportedip', $sources->find(self::SOURCE)?->confirmedBy);
        $this->assertSame(1, $sources->forgetConfirmations($now->modify('+24 hours')));
        $this->assertNull($sources->find(self::SOURCE)?->confirmedBy);
    }

    public function testTheDailyQuotaIsNeverPassed(): void
    {
        $counters = new FirewallCounterRepository($this->productionEngine());
        $day = new \DateTimeImmutable('2027-01-10');
        $asked = array_map(static fn(): bool => $counters->incrementBelow('x', $day, 2), range(1, 4));

        $this->assertSame([true, true, false, false], $asked);
        $this->assertSame(2, $counters->totalOn('x', $day));
        $this->assertTrue($counters->incrementBelow('x', $day->modify('+1 day'), 2));
        $this->assertSame(0, $counters->totalOn('y', $day));
    }

    public function testACredentialIsReplacedAndStoredEncrypted(): void
    {
        $pdo = $this->productionEngine();
        $credentials = new CredentialRepository(
            $pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $credentials->save('reportedip', 'premiere-clef');
        $credentials->save('reportedip', 'seconde-clef');

        $this->assertSame('seconde-clef', $credentials->read('reportedip'));
        $this->assertNull($credentials->read('abuseipdb'));
        $stored = $pdo->query('SELECT secret_encrypted FROM firewall_credentials')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $stored);
        $this->assertStringNotContainsString('clef', $stored[0]);
        $credentials->delete('reportedip');
        $this->assertFalse($credentials->has('reportedip'));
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
        $secondOpinion = $this->createStub(SecondOpinion::class);
        $secondOpinion->method('about')->willReturn(new Opinion());
        $ledger = static fn(\PDO $on): SourceLedger => new SourceLedger(
            new FirewallSourceRepository($on),
            new FirewallCounterRepository($on),
            $journal,
            $secondOpinion
        );
        $now = new \DateTimeImmutable('2027-01-10 12:00:00');
        for ($i = 1; $i < SourceLedger::CSRF_BURST; $i++) {
            $ledger($inner)->recordRefusal(
                self::SOURCE,
                FirewallRule::CsrfBurst,
                FirewallMode::Active,
                $now,
                '203.0.113.9'
            );
        }
        $pdo->meanwhile = static function (string $sql) use ($pdo, $ledger, $inner, $now): void {
            if (str_contains($sql, 'SET
                tier = ?')) {
                $pdo->meanwhile = null;
                $ledger($inner)->recordRefusal(
                    self::SOURCE,
                    FirewallRule::CsrfBurst,
                    FirewallMode::Active,
                    $now,
                    '203.0.113.9'
                );
            }
        };
        $ledger($pdo)->recordRefusal(
            self::SOURCE,
            FirewallRule::CsrfBurst,
            FirewallMode::Active,
            $now,
            '203.0.113.9'
        );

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
