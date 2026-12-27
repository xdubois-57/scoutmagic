<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\Firewall\FirewallAllowlist;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallOverview;
use Core\Security\Firewall\FirewallSettings;
use Core\Security\Firewall\FirewallSourceRepository;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
use Core\Security\Firewall\SourceLedger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Two superadmins changing « Jamais freinées » at once (#2108): on the engine,
 * because SQLite has neither the lock nor the snapshot this is about.
 */
#[Group('database')]
final class FirewallAllowlistOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $mine;
    private \PDO $theirs;

    protected function setUp(): void
    {
        $this->mine = $this->productionEngine();
        FirewallSettings::declare(new SettingService(new SettingRepository($this->mine)));
        $database = (string) $this->mine->query('SELECT DATABASE()')->fetchColumn();
        $this->theirs = self::productionEngineConnection($database)->getPdo();
        $this->theirs->exec('SET SESSION innodb_lock_wait_timeout = 1');
    }

    public function testNeitherChangeIsLostWhenBothStartedFromTheSameList(): void
    {
        $now = new \DateTimeImmutable();
        [$mySettings, $myList] = self::allowlist($this->mine);
        [$theirSettings, $theirList] = self::allowlist($this->theirs);
        $myList->add('192.0.2.1', '', $now);
        // Both have the list in memory, as after a page's boot.
        $mySettings->allowlist();
        $theirSettings->allowlist();

        $theirList->add('192.0.2.2', '', $now);
        $myList->add('192.0.2.3', '', $now);
        $this->assertTrue($theirList->remove('192.0.2.1'));

        $this->assertSame(['192.0.2.2', '192.0.2.3'], $this->stored());
    }

    public function testTheSecondWaitsForTheFirst(): void
    {
        $now = new \DateTimeImmutable();
        [$mySettings, $myList] = self::allowlist($this->mine);
        [, $theirList] = self::allowlist($this->theirs);

        $hasWaited = false;
        $mySettings->transactionally(function () use ($myList, $theirList, $now, &$hasWaited): void {
            $myList->add('192.0.2.1', '', $now);
            try {
                $theirList->add('192.0.2.2', '', $now);
            } catch (\PDOException) {
                $hasWaited = true;
            }
        });

        $this->assertTrue($hasWaited, 'the second change ran while the first was still being made');
        $theirList->add('192.0.2.2', '', $now);
        $this->assertSame(['192.0.2.1', '192.0.2.2'], $this->stored());
    }

    /** @return array{FirewallSettings, FirewallAllowlist} */
    private static function allowlist(\PDO $pdo): array
    {
        $settings = new FirewallSettings(new SettingService(new SettingRepository($pdo)));
        $sources = new FirewallSourceRepository($pdo);
        $counters = new FirewallCounterRepository($pdo);
        $journal = new JournalRepository($pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        return [$settings, new FirewallAllowlist(
            $settings,
            new FirewallOverview($settings, $sources, $counters, $journal, $encryption),
            new SourceLedger(
                $sources,
                $counters,
                new JournalService($journal),
                self::createStub(SecondOpinion::class)
            )
        )];
    }

    /** @return list<string> */
    private function stored(): array
    {
        $settings = new FirewallSettings(new SettingService(new SettingRepository($this->mine)));

        return array_map(static fn(array $entry): string => $entry['range']->toString(), $settings->allowlist());
    }
}
