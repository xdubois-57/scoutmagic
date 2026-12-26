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
use Core\Security\Firewall\FirewallSourceRepository;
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

        (new PurgeFirewallHandler())->handle([], new TaskContext(
            Connection::withPdo($pdo),
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($pdo)),
            new SettingService(new SettingRepository($pdo)),
            new UserAccountRepository($pdo, $encryption),
            sys_get_temp_dir()
        ));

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
}
