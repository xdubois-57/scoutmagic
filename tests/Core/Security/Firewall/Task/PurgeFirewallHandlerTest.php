<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallRule;
use Core\Security\Firewall\FirewallSourceRepository;
use Core\Security\Firewall\FirewallTier;
use Core\Security\Firewall\Task\PurgeFirewallHandler;
use Core\Security\Firewall\UsedPuzzleRepository;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

#[Group('database')]
final class PurgeFirewallHandlerTest extends TestCase
{
    public function testItDeletesWhatIsPastItsTermAndComesBackInAnHour(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $now = new \DateTimeImmutable();
        $sources = new FirewallSourceRepository($pdo);
        $used = new UsedPuzzleRepository($pdo);
        $counters = new FirewallCounterRepository($pdo);
        foreach (['old' => '-1 minute', 'live' => '+1 hour'] as $name => $term) {
            $sources->addScore($name, 5, $now, $now->modify('-10 minutes'), $now->modify($term));
            $used->spend($name, $now->modify($term));
        }
        $counters->increment('old', $now->modify('-63 days'));
        $counters->increment('live', $now->modify('-61 days'));

        self::purge($pdo, $encryption, $this->createStub(MailService::class));

        foreach ([
            'SELECT source_hash FROM firewall_sources',
            'SELECT challenge FROM firewall_used_puzzles',
            'SELECT counter FROM firewall_daily_counts',
        ] as $sql) {
            $this->assertSame(['live'], $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN), $sql);
        }
        $next = $pdo->query("SELECT run_at FROM scheduled_actions WHERE task_key = 'purge_firewall'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $next);
        $this->assertGreaterThan(time() + 3000, strtotime((string) $next[0]));
    }

    public function testAScoreIsForgottenAfterADayAndItsSourceKept(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $sources = new FirewallSourceRepository($pdo);
        $now = new \DateTimeImmutable();
        foreach (['old' => '-25 hours', 'live' => '-23 hours'] as $name => $age) {
            $at = $now->modify($age);
            $sources->remember($name, $now->modify('+5 days'));
            $sources->claimReputation($name, 'reportedip', $at, $at, $at, $at);
            $sources->storeReputation($name, 'reportedip', 80);
        }

        self::purge(
            $pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            $this->createStub(MailService::class)
        );

        $this->assertNotNull($sources->find('old'));
        $this->assertNull($sources->find('old')->reputationScore);
        $this->assertNull($sources->find('old')->reputationService);
        $this->assertSame(80, $sources->find('live')?->reputationScore);
    }

    public function testWhoConfirmedAnOffenceIsForgottenOnceTheSourceIsFree(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $sources = new FirewallSourceRepository($pdo);
        $now = new \DateTimeImmutable();
        foreach (['free' => '-25 hours', 'held' => '-23 hours'] as $name => $age) {
            $sources->remember($name, $now->modify('+5 days'));
            $seen = $sources->find($name);
            $this->assertNotNull($seen);
            $this->assertTrue($sources->recordOffence(
                $seen,
                1,
                FirewallTier::OneDay,
                FirewallRule::ProbePath,
                null,
                $now->modify($age),
                'reportedip'
            ));
        }

        self::purge(
            $pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            $this->createStub(MailService::class)
        );

        $this->assertSame(1, $sources->find('free')?->offenceCount);
        $this->assertNull($sources->find('free')->confirmedBy);
        $this->assertSame('reportedip', $sources->find('held')?->confirmedBy);
    }

    public function testItComesBackEvenAfterAFailure(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $pdo->exec('DROP TABLE firewall_used_puzzles');
        try {
            self::purge(
                $pdo,
                new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
                $this->createStub(MailService::class)
            );
            $this->fail('the scheduler must see the failure');
        } catch (\PDOException) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'purge_firewall'");
            $stmt->execute();
            $this->assertSame(1, (int) $stmt->fetchColumn());
        }
    }

    private static function purge(\PDO $pdo, EncryptionService $encryption, MailService $mail): void
    {
        (new PurgeFirewallHandler())->handle([], new TaskContext(
            Connection::withPdo($pdo),
            $encryption,
            $mail,
            new JournalService(new JournalRepository($pdo)),
            new SettingService(new SettingRepository($pdo)),
            new UserAccountRepository($pdo, $encryption),
            sys_get_temp_dir()
        ));
    }
}
