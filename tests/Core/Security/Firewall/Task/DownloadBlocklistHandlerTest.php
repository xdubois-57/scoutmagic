<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall\Task;

use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\SecondOpinion\CredentialRepository;
use Core\Security\Firewall\SecondOpinion\CrowdSecAccess;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
use Core\Security\Firewall\Task\DownloadBlocklistHandler;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Security\Firewall\FirewallHarness;
use Tests\DatabaseTestHelper;

#[Group('database')]
final class DownloadBlocklistHandlerTest extends TestCase
{
    private FirewallHarness $site;

    protected function setUp(): void
    {
        $this->site = new FirewallHarness(DatabaseTestHelper::createTestDatabase());
    }

    public function testItDownloadsOnceAndComesBackTheNextNight(): void
    {
        $this->saveAccess();
        $this->site->http->answer(200, "192.0.2.1\n");
        $this->runTask();

        $this->assertCount(1, $this->site->http->requests);
        $this->assertTrue($this->site->blocklist()->contains('192.0.2.1', new \DateTimeImmutable()));
        $this->assertSame([], $this->site->events());
        $next = $this->nextRuns();
        $this->assertCount(1, $next);
        $this->assertGreaterThanOrEqual(time() + 86400, strtotime($next[0]), 'never before 24 hours');
    }

    public function testItSendsNothingWithoutAnAccessOrWithTheFirewallOff(): void
    {
        $this->runTask();
        $this->saveAccess();
        $this->site->firewallSettings->setMode(FirewallMode::Off);
        $this->site->pdo->exec('DELETE FROM scheduled_actions');
        $this->runTask();

        $this->assertSame([], $this->site->http->requests);
        $this->assertCount(1, $this->nextRuns());
        $this->assertSame([], $this->site->events());
    }

    public function testTooSoonIsOrdinaryWhileTheListIsRecent(): void
    {
        $this->saveAccess();
        $this->site->http->answer(429, '');
        $this->site->putOnTheList('192.0.2.1');
        $this->runTask();
        $this->assertSame([], $this->site->events());

        $this->site->advance('-4 days');
        $this->site->putOnTheList('192.0.2.1');
        $this->runTask();
        $this->assertSame(['waf_blocklist_failed'], array_column($this->site->events(), 'event_type'));
    }

    public function testAFailureIsSaidAndTheOldListKept(): void
    {
        $this->saveAccess();
        $this->site->putOnTheList('192.0.2.1');
        $this->site->http->timeOut();
        $this->runTask();

        $this->assertSame(['waf_blocklist_failed'], array_column($this->site->events(), 'event_type'));
        $this->assertTrue($this->site->blocklist()->contains('192.0.2.1', $this->site->now));
        $this->assertCount(1, $this->nextRuns());
    }

    /** @return iterable<string, array{string, string|null, string}> */
    public static function nights(): iterable
    {
        yield 'no list yet' => ['2027-01-10 14:00', null, '2027-01-11 03:20'];
        yield 'before three' => ['2027-01-10 01:00', null, '2027-01-10 03:20'];
        yield 'the night before, later' => ['2027-01-10 03:51', '2027-01-10 03:50', '2027-01-11 03:52'];
        yield 'downloaded by hand in the afternoon' => ['2027-01-10 14:00', '2027-01-10 14:00', '2027-01-12 03:20'];
        yield 'an old list' => ['2027-01-10 03:21', '2027-01-07 03:20', '2027-01-11 03:20'];
    }

    #[DataProvider('nights')]
    public function testTheNextRunIsANightAndADayAfterTheLastList(string $now, ?string $list, string $expected): void
    {
        $this->assertSame($expected, DownloadBlocklistHandler::nextRunAt(
            new \DateTimeImmutable($now),
            $list === null ? null : new \DateTimeImmutable($list),
            20
        )->format('Y-m-d H:i'));
    }

    private function saveAccess(): void
    {
        $access = CrowdSecAccess::of(
            'https://admin.api.crowdsec.net/v1/integrations/00000000-test/content',
            'visiteur',
            'mot-de-passe'
        );
        self::assertNotNull($access);
        (new CredentialRepository($this->site->pdo, $this->site->encryption))
            ->save(SecondOpinion::CROWDSEC, $access->toJson());
    }

    private function runTask(): void
    {
        (new DownloadBlocklistHandler($this->site->http))->handle([], new TaskContext(
            Connection::withPdo($this->site->pdo),
            $this->site->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->site->pdo)),
            $this->site->settings,
            new UserAccountRepository($this->site->pdo, $this->site->encryption),
            $this->site->storage
        ));
    }

    /** @return list<string> */
    private function nextRuns(): array
    {
        $stmt = $this->site->pdo->prepare('SELECT run_at FROM scheduled_actions WHERE task_key = ?');
        $stmt->execute([DownloadBlocklistHandler::TASK_KEY]);

        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }
}
