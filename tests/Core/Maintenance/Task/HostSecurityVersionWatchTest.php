<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Maintenance\Health\Security\ComponentFamily;
use Core\Maintenance\Health\Security\HostSecurityEvaluator;
use Core\Maintenance\Health\Security\HostSecuritySnapshot;
use Core\Maintenance\Health\Security\HostSecurityStore;
use Core\Maintenance\Health\Security\ObservedComponent;
use Core\Maintenance\Health\Security\RuntimeVersions;
use Core\Maintenance\Health\Security\WebRuntimeFacts;
use Core\Maintenance\Task\CheckHostSecurityHandler;
use Core\Maintenance\Task\HostSecurityVersionWatch;
use Core\Scheduler\SchedulerService;
use Core\System\CronExecutionFacts;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Issue #1632, decision 2: a measured version that changed since the last
 * check brings that check forward to within the hour — from the cron, on
 * the one chain there is.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class HostSecurityVersionWatchTest extends TestCase
{
    private \PDO $pdo;
    private SettingService $settings;
    private JournalService $journal;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        WebRuntimeFacts::register($this->settings);
        CronExecutionFacts::register($this->settings);
        (new HostSecurityStore($this->settings))->register();
        $this->journal = new JournalService(new JournalRepository($this->pdo));
    }

    /**
     * The host updated the site's PHP: the weekly row is brought forward,
     * still one row, and the journal says what changed.
     */
    public function testAChangedVersionBringsTheQueuedCheckForwardOnTheSameChain(): void
    {
        $this->storeSnapshot('8.5.12', '8.5.12');
        $this->queueWeekly();
        $this->recordWeb('8.5.13');
        $this->recordCron('8.5.12');

        $reason = HostSecurityVersionWatch::afterCronProbe($this->pdo, $this->journal, time());

        $this->assertSame('version changée : PHP du site 8.5.12 → 8.5.13', $reason);
        $rows = $this->liveRows();
        $this->assertCount(1, $rows, 'one chain, brought forward — never a second one');
        $this->assertLessThanOrEqual(time() + HostSecuritySnapshot::EARLY_RECHECK_SECONDS + 5, strtotime($rows[0]['run_at']));
        $this->assertSame(
            ['info' => 'Contrôle de sécurité de l\'hébergement relancé dans l\'heure : version changée : PHP du site 8.5.12 → 8.5.13'],
            $this->journalLines()
        );
    }

    /** The next pass finds the check already due within the hour: nothing moves, nothing is journaled again. */
    public function testOneChangeIsAnnouncedOnce(): void
    {
        $this->storeSnapshot('8.5.12', '8.5.12');
        $this->queueWeekly();
        $this->recordWeb('8.5.13');
        $this->recordCron('8.5.12');

        HostSecurityVersionWatch::afterCronProbe($this->pdo, $this->journal, time());
        $this->assertNull(HostSecurityVersionWatch::afterCronProbe($this->pdo, $this->journal, time()));

        $this->assertCount(1, $this->liveRows());
        $this->assertCount(1, $this->journalLines());
    }

    public function testNothingChangedLeavesTheWeeklyCheckWhereItIs(): void
    {
        $this->storeSnapshot('8.5.12', '8.5.12');
        $weekly = $this->queueWeekly();
        $this->recordWeb('8.5.12');
        $this->recordCron('8.5.12');

        $this->assertNull(HostSecurityVersionWatch::afterCronProbe($this->pdo, $this->journal, time()));

        $this->assertSame($weekly->format('Y-m-d H:i:s'), $this->liveRows()[0]['run_at']);
        $this->assertSame([], $this->journalLines());
    }

    /**
     * The deployment case: the last check ran before the cron measured
     * anything. Its first measurement is a change.
     */
    public function testAFirstMeasurementAfterTheCheckCountsAsAChange(): void
    {
        $this->storeSnapshot('8.5.13', null);
        $this->queueWeekly();
        $this->recordWeb('8.5.13');
        $this->recordCron('8.5.12');

        $this->assertSame(
            'composant nouvellement mesuré : PHP des tâches planifiées 8.5.12',
            HostSecurityVersionWatch::afterCronProbe($this->pdo, $this->journal, time())
        );
    }

    /** A check running right now re-arms itself: no row is queued beside it. */
    public function testARunningCheckIsLeftAlone(): void
    {
        $this->storeSnapshot('8.5.12', '8.5.12');
        $this->queueWeekly();
        $this->pdo->exec("UPDATE scheduled_actions SET status = 'processing'");
        $this->recordWeb('8.5.13');
        $this->recordCron('8.5.12');

        $this->assertNull(HostSecurityVersionWatch::afterCronProbe($this->pdo, $this->journal, time()));

        $this->assertCount(1, $this->liveRows());
        $this->assertSame('processing', $this->liveRows()[0]['status']);
    }

    /** A chain that died is queued again, once. */
    public function testADeadChainIsSeeded(): void
    {
        $this->storeSnapshot('8.5.12', '8.5.12');
        $this->recordWeb('8.5.13');
        $this->recordCron('8.5.12');

        $this->assertNotNull(HostSecurityVersionWatch::afterCronProbe($this->pdo, $this->journal, time()));

        $this->assertCount(1, $this->liveRows());
    }

    /** Before the first check, the seed is what arms the chain: the watch does nothing. */
    public function testWithoutASnapshotNothingIsCompared(): void
    {
        $this->recordWeb('8.5.13');

        $this->assertNull(HostSecurityVersionWatch::afterCronProbe($this->pdo, $this->journal, time()));
        $this->assertSame([], $this->liveRows());
    }

    /**
     * The database server counts too, and a component that went
     * unmeasured since is not a change — the check's retry rule has it.
     */
    public function testTheDatabaseServerCountsAndAMeasurementLostIsNoChange(): void
    {
        $snapshot = new HostSecuritySnapshot(time() - 60, (new HostSecurityEvaluator())->evaluate([
            new ObservedComponent('php_web', ComponentFamily::PHP, ObservedComponent::PRESENT, '8.5.12', time() - 60),
            new ObservedComponent('database', ComponentFamily::MARIADB, ObservedComponent::PRESENT, '10.11.6-MariaDB', time() - 60),
        ], [], []), true);

        $this->assertSame(
            ['version changée : Serveur de base de données 10.11.6-MariaDB → 10.11.14-MariaDB'],
            HostSecurityVersionWatch::changes($snapshot, [
                new ObservedComponent('php_web', ComponentFamily::PHP, ObservedComponent::UNKNOWN, null, null),
                new ObservedComponent('database', ComponentFamily::MARIADB, ObservedComponent::PRESENT, '10.11.14-MariaDB', time()),
            ])
        );
    }

    /** The scheduler primitive itself: forward only, never later, never a second row. */
    public function testExpediteNeverPostponesNorDuplicates(): void
    {
        $scheduler = SchedulerService::forPdo($this->pdo);
        $scheduler->seedAfter('core', 'probe', 'weekly', 600);

        $this->assertFalse($scheduler->expedite('core', 'probe', 'weekly', 3600), 'already sooner: left alone');
        $statement = $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'probe'");
        $this->assertNotFalse($statement);
        $this->assertSame(1, (int) $statement->fetchColumn());
    }

    private function storeSnapshot(string $webPhp, ?string $cronPhp): void
    {
        $now = time() - 3600;
        $components = [
            new ObservedComponent('php_web', ComponentFamily::PHP, ObservedComponent::PRESENT, $webPhp, $now),
            $cronPhp !== null
                ? new ObservedComponent('php_cron', ComponentFamily::PHP, ObservedComponent::PRESENT, $cronPhp, $now)
                : new ObservedComponent('php_cron', ComponentFamily::PHP, ObservedComponent::UNKNOWN, null, null),
        ];
        (new HostSecurityStore($this->settings))->save(
            new HostSecuritySnapshot($now, (new HostSecurityEvaluator())->evaluate($components, [], []), true)
        );
    }

    private function queueWeekly(): \DateTimeImmutable
    {
        $at = (new \DateTimeImmutable('+6 days'))->setTime(3, 17);
        SchedulerService::forPdo($this->pdo)->seed('core', CheckHostSecurityHandler::TASK_KEY, CheckHostSecurityHandler::REFERENCE, $at);

        return $at;
    }

    private function recordWeb(string $php): void
    {
        $this->settings->setInternal(WebRuntimeFacts::SETTING, (string) json_encode(
            (new WebRuntimeFacts(time() - 60, 'fpm-fcgi', new RuntimeVersions($php, null, null, null)))->toArray()
        ));
    }

    private function recordCron(string $php): void
    {
        $facts = new CronExecutionFacts(
            time() - 30, 'cli', true, true, 'exec', 'code 0', null, null, true, 'none',
            new RuntimeVersions($php, null, null, null)
        );
        $this->settings->setInternal(CronExecutionFacts::SETTING, (string) json_encode($facts->toArray()));
    }

    /** @return list<array<string, mixed>> */
    private function liveRows(): array
    {
        $statement = $this->pdo->prepare(
            "SELECT * FROM scheduled_actions WHERE task_key = ? AND status IN ('pending', 'processing')"
        );
        $statement->execute([CheckHostSecurityHandler::TASK_KEY]);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string, string> level => description, the last one per level */
    private function journalLines(): array
    {
        $statement = $this->pdo->prepare('SELECT level, description FROM event_log WHERE category = ? AND event_type = ?');
        $statement->execute(['core', CheckHostSecurityHandler::JOURNAL_EARLY_RERUN]);
        $lines = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $lines[(string) $row['level']] = (string) $row['description'];
        }

        return $lines;
    }
}
