<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Maintenance\Health\Security\Advisory;
use Core\Maintenance\Health\Security\HostInventory;
use Core\Maintenance\Health\Security\HostSecuritySnapshot;
use Core\Maintenance\Health\Security\HostSecurityStore;
use Core\Maintenance\Health\Security\ReferenceSource;
use Core\Maintenance\Health\Security\ReleaseBranch;
use Core\Maintenance\Health\Security\RuntimeVersions;
use Core\Maintenance\Health\Security\WebRuntimeFacts;
use Core\Maintenance\Task\CheckHostSecurityHandler;
use Core\Notification\NotificationService;
use Core\Scheduler\CoreTaskHandlers;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\System\CronExecutionFacts;
use PHPUnit\Framework\TestCase;
use Tests\Core\Maintenance\Health\Security\FakeReferenceSource;
use Tests\DatabaseTestHelper;

/**
 * Lot 3 of issue #1358: the weekly chain — seeded once, run against the
 * stored measurements, re-armed whatever happens, never doubled.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class CheckHostSecurityHandlerTest extends TestCase
{
    private \PDO $pdo;
    private SettingService $settings;

    /** @var list<string> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        WebRuntimeFacts::register($this->settings);
        CronExecutionFacts::register($this->settings);
    }

    public function testTheHandlerIsRegisteredForBothEntryPoints(): void
    {
        $this->assertSame(
            CheckHostSecurityHandler::class,
            CoreTaskHandlers::all()[CheckHostSecurityHandler::TASK_KEY] ?? null
        );
    }

    /**
     * It reads what the web and the cron recorded — never its own
     * PHP_VERSION — stores the snapshot, notifies, and queues next week.
     */
    public function testARunEvaluatesTheRecordedMeasurementsNotifiesAndRearmsAWeekAhead(): void
    {
        $this->recordWeb('8.4.1');
        $this->recordCron('8.4.28');

        (new CheckHostSecurityHandler($this->source()))->handle([], $this->context());

        $snapshot = (new HostSecurityStore(new SettingService(new SettingRepository($this->pdo))))->latest();
        $this->assertNotNull($snapshot);
        $this->assertSame('8.4.1', $snapshot->find('php_web')?->version);
        $this->assertSame('8.4.28', $snapshot->find('php_cron')?->version);
        $this->assertSame('vulnerable', $snapshot->find('php_web')?->state);
        $this->assertSame('up_to_date', $snapshot->find('php_cron')?->state);
        $this->assertSame(['core.operational_alert'], $this->dispatched, 'one component in alert, one notification');

        $runAt = strtotime((string) ($this->pending()['run_at'] ?? ''));
        $this->assertGreaterThan(time() + 6 * 86400, $runAt);
        $this->assertLessThan(time() + 9 * 86400, $runAt);
    }

    /** What the NVD's rate limit left is asked for one minute later, not in a week. */
    public function testAnIncompleteRunComesBackInAMinute(): void
    {
        $this->recordWeb('8.4.1', 'OpenSSL 3.0.13', '8.5.0', 'OpenSSL/3.5.1');
        $this->recordCron('8.4.2', 'OpenSSL 3.0.14', '8.6.0', 'OpenSSL/3.5.2');

        (new CheckHostSecurityHandler($this->source()))->handle([], $this->context());

        $runAt = strtotime((string) ($this->pending()['run_at'] ?? ''));
        $this->assertLessThanOrEqual(time() + CheckHostSecurityHandler::CONTINUATION_SECONDS + 5, $runAt);
    }

    /** A failure the service does not absorb still leaves the chain alive. */
    public function testTheChainIsRearmedEvenWhenTheRunFails(): void
    {
        $this->recordWeb('8.4.1');
        $broken = new class implements ReferenceSource {
            public function phpBranches(): array
            {
                throw new \RuntimeException('boom');
            }

            public function endOfLifeBranches(string $product): array
            {
                throw new \RuntimeException('boom');
            }

            public function advisories(string $cpeName): array
            {
                throw new \RuntimeException('boom');
            }
        };

        try {
            (new CheckHostSecurityHandler($broken))->handle([], $this->context());
            $this->fail('the failure is not swallowed: the runner must still record it');
        } catch (\RuntimeException) {
        }

        $this->assertNotNull($this->pending(), 'the next occurrence is queued anyway');
    }

    /**
     * A run that fails before saving its snapshot never asks to come back
     * within the hour, even with a context unmeasured: the snapshot holds
     * when the gap was first seen, so hourly retries would restart the
     * 48-hour window forever. It falls back to the weekly occurrence.
     */
    public function testARunThatFailsBeforeSavingIsWeeklyEvenWithAGap(): void
    {
        $this->recordWeb('8.4.1');
        $broken = new class implements ReferenceSource {
            public function phpBranches(): array
            {
                throw new \RuntimeException('boom');
            }

            public function endOfLifeBranches(string $product): array
            {
                throw new \RuntimeException('boom');
            }

            public function advisories(string $cpeName): array
            {
                throw new \RuntimeException('boom');
            }
        };

        try {
            (new CheckHostSecurityHandler($broken))->handle([], $this->context());
            $this->fail('the failure is not swallowed');
        } catch (\RuntimeException) {
        }

        $runAt = strtotime((string) ($this->pending()['run_at'] ?? ''));
        $this->assertGreaterThan(time() + 6 * 86400, $runAt, 'weekly, not within the hour');
        $this->assertSame([], $this->earlyRerunLines());
    }

    public function testASecondRunDoesNotQueueASecondChain(): void
    {
        $this->recordWeb('8.4.28');
        $handler = new CheckHostSecurityHandler($this->source());

        $handler->handle([], $this->context());
        $handler->handle([], $this->context());

        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) FROM scheduled_actions WHERE task_key = ? AND status = 'pending'"
        );
        $statement->execute([CheckHostSecurityHandler::TASK_KEY]);
        $count = (int) $statement->fetchColumn();
        $this->assertSame(1, $count);
    }

    // ————— Issue #1632: an unmeasured line brings the check back early —————

    /**
     * Right after a deployment nothing has measured the cron yet: the
     * check says so and comes back within the hour, not in a week — and
     * journals why, once.
     */
    public function testAnUnmeasuredContextBringsTheCheckBackWithinTheHour(): void
    {
        $this->recordWeb('8.4.28');

        (new CheckHostSecurityHandler($this->source()))->handle([], $this->context());

        $pending = $this->pending();
        $runAt = strtotime((string) ($pending['run_at'] ?? ''));
        $this->assertLessThanOrEqual(time() + HostSecuritySnapshot::EARLY_RECHECK_SECONDS + 5, $runAt);
        $this->assertGreaterThan(time() + HostSecuritySnapshot::EARLY_RECHECK_SECONDS - 60, $runAt);
        $this->assertSame(['rerun' => 'unmeasured'], json_decode((string) ($pending['payload'] ?? ''), true));

        $snapshot = $this->snapshot();
        $this->assertSame(['cron'], array_keys($snapshot->measurementGaps));
        $this->assertSame('unverifiable', $snapshot->find('php_cron')?->state);

        $this->assertSame(
            ['Contrôle de sécurité de l\'hébergement relancé dans l\'heure : composant jamais mesuré (tâches planifiées)'],
            $this->earlyRerunLines()
        );
        $this->assertSame('info', $this->earlyRerunLevel());
    }

    /**
     * The first check that saw the gap is what the 48 hours count from:
     * a later run keeps that moment instead of starting it again.
     */
    public function testTheRetryWindowCountsFromTheFirstCheckThatSawTheGap(): void
    {
        $this->recordWeb('8.4.28');
        $since = time() - 3 * 3600;
        $this->storeGaps(['cron' => $since]);

        (new CheckHostSecurityHandler($this->source()))->handle(['rerun' => 'unmeasured'], $this->context());

        $this->assertSame(['cron' => $since], $this->snapshot()->measurementGaps);
    }

    /**
     * 48 hours after the first check that found no visit's measurement,
     * the rhythm is weekly again and PHP du site says why. No early-rerun
     * line is journaled: none was queued.
     */
    public function testPastFortyEightHoursTheCheckIsWeeklyAgainAndTheLineSaysWhy(): void
    {
        $this->recordCron('8.4.28');
        $this->storeGaps(['web' => time() - HostSecuritySnapshot::MEASUREMENT_RETRY_SECONDS - 60]);

        (new CheckHostSecurityHandler($this->source()))->handle(['rerun' => 'unmeasured'], $this->context());

        $runAt = strtotime((string) ($this->pending()['run_at'] ?? ''));
        $this->assertGreaterThan(time() + 6 * 86400, $runAt);
        $snapshot = $this->snapshot();
        $this->assertTrue($snapshot->measurementOverdue('web'));
        $this->assertContains('Aucune visite n\'a mesuré le PHP du site depuis 48 h.', $snapshot->find('php_web')?->notes ?? []);
        $this->assertSame([], $this->earlyRerunLines());
    }

    /** A measurement too old to be used follows the same rule as one never taken. */
    public function testATooOldMeasurementAlsoBringsTheCheckBackWithinTheHour(): void
    {
        $this->recordWeb('8.4.28');
        $this->recordCron('8.4.28', null, null, null, time() - HostInventory::CRON_MAX_AGE_SECONDS - 60);

        (new CheckHostSecurityHandler($this->source()))->handle([], $this->context());

        $runAt = strtotime((string) ($this->pending()['run_at'] ?? ''));
        $this->assertLessThanOrEqual(time() + HostSecuritySnapshot::EARLY_RECHECK_SECONDS + 5, $runAt);
        $this->assertSame(
            ['Contrôle de sécurité de l\'hébergement relancé dans l\'heure : mesure trop ancienne (tâches planifiées)'],
            $this->earlyRerunLines()
        );
    }

    /**
     * Once both sides have measured, the next check evaluates PHP of both,
     * forgets the gap, and is a week away again.
     */
    public function testOnceMeasuredTheNextCheckEvaluatesBothSidesAndIsWeekly(): void
    {
        $this->recordWeb('8.4.28');
        $handler = new CheckHostSecurityHandler($this->source());
        $handler->handle([], $this->context());

        $this->recordCron('8.4.28');
        $this->pdo->exec("UPDATE scheduled_actions SET status = 'processing' WHERE task_key = '" . CheckHostSecurityHandler::TASK_KEY . "'");
        $handler->handle(['rerun' => 'unmeasured'], $this->context());

        $snapshot = $this->snapshot();
        $this->assertSame([], $snapshot->measurementGaps);
        $this->assertSame('up_to_date', $snapshot->find('php_web')?->state);
        $this->assertSame('up_to_date', $snapshot->find('php_cron')?->state);
        $runAt = strtotime((string) ($this->pending()['run_at'] ?? ''));
        $this->assertGreaterThan(time() + 6 * 86400, $runAt);
    }

    /** Hourly re-runs never make a second chain. */
    public function testRepeatedEarlyRerunsKeepOneChain(): void
    {
        $handler = new CheckHostSecurityHandler($this->source());

        $handler->handle([], $this->context());
        $handler->handle(['rerun' => 'unmeasured'], $this->context());

        $this->assertSame(1, $this->pendingCount());
        $this->assertCount(1, $this->earlyRerunLines(), 'the second run queued nothing, so it journals nothing');
    }

    /** An early re-run that hits the NVD's limit carries on as an early re-run. */
    public function testTheContinuationOfAnEarlyRerunIsStillOne(): void
    {
        $this->recordWeb('8.4.1', 'OpenSSL 3.0.13', '8.5.0', 'OpenSSL/3.5.1');
        $this->recordCron('8.4.2', 'OpenSSL 3.0.14', '8.6.0', 'OpenSSL/3.5.2');

        (new CheckHostSecurityHandler($this->source()))->handle(['rerun' => 'unmeasured'], $this->context());

        $this->assertSame(['rerun' => 'unmeasured'], json_decode((string) ($this->pending()['payload'] ?? ''), true));
    }

    private function snapshot(): HostSecuritySnapshot
    {
        $snapshot = (new HostSecurityStore(new SettingService(new SettingRepository($this->pdo))))->latest();
        $this->assertNotNull($snapshot);

        return $snapshot;
    }

    /** @param array<string, int> $gaps */
    private function storeGaps(array $gaps): void
    {
        $store = new HostSecurityStore($this->settings);
        $store->register();
        $store->save(new HostSecuritySnapshot(time() - 3600, [], true, $gaps));
    }

    /** @return list<string> */
    private function earlyRerunLines(): array
    {
        $statement = $this->pdo->prepare("SELECT description FROM event_log WHERE category = 'core' AND event_type = ? ORDER BY id");
        $statement->execute([CheckHostSecurityHandler::JOURNAL_EARLY_RERUN]);

        return array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function earlyRerunLevel(): string
    {
        $statement = $this->pdo->prepare('SELECT level FROM event_log WHERE event_type = ?');
        $statement->execute([CheckHostSecurityHandler::JOURNAL_EARLY_RERUN]);

        return (string) $statement->fetchColumn();
    }

    private function pendingCount(): int
    {
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) FROM scheduled_actions WHERE task_key = ? AND status = 'pending'"
        );
        $statement->execute([CheckHostSecurityHandler::TASK_KEY]);

        return (int) $statement->fetchColumn();
    }

    private function source(): FakeReferenceSource
    {
        return new FakeReferenceSource(
            [new ReleaseBranch('8.4', '8.4.28', true), new ReleaseBranch('8.6', '8.6.0', true)],
            ['openssl' => [new ReleaseBranch('3.0', '3.0.18', true), new ReleaseBranch('3.5', '3.5.4', true)]],
            ['cpe:2.3:a:php:php:8.4.1:*:*:*:*:*:*:*' => [new Advisory('CVE-2026-0001', 9.8, '3.1', 'nvd@nist.gov', 'u')]]
        );
    }

    private function recordWeb(string $php, ?string $openssl = null, ?string $curl = null, ?string $curlSsl = null): void
    {
        $this->settings->setInternal(WebRuntimeFacts::SETTING, (string) json_encode(
            (new WebRuntimeFacts(time() - 60, 'fpm-fcgi', new RuntimeVersions($php, $openssl, $curl, $curlSsl)))->toArray()
        ));
    }

    private function recordCron(
        string $php,
        ?string $openssl = null,
        ?string $curl = null,
        ?string $curlSsl = null,
        ?int $at = null
    ): void {
        $facts = new CronExecutionFacts(
            $at ?? time() - 60, 'cli', true, true, 'exec', 'code 0', null, null, true, 'none',
            new RuntimeVersions($php, $openssl, $curl, $curlSsl)
        );
        $this->settings->setInternal(CronExecutionFacts::SETTING, (string) json_encode($facts->toArray()));
    }

    /** @return array<string, mixed>|null */
    private function pending(): ?array
    {
        return (new SchedulerRepository($this->pdo))->findByModuleAndKey(
            'core',
            CheckHostSecurityHandler::TASK_KEY,
            CheckHostSecurityHandler::REFERENCE
        );
    }

    private function context(): TaskContext
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('recipientsForType')->willReturn([['userAccountId' => 1, 'memberId' => null]]);
        $notifications->method('dispatch')->willReturnCallback(function (string $typeId): void {
            $this->dispatched[] = $typeId;
        });

        return new TaskContext(
            connection: $connection,
            encryption: $this->createStub(EncryptionService::class),
            mailService: $this->createStub(\Core\Mail\MailService::class),
            journal: new JournalService(new JournalRepository($this->pdo)),
            settings: new SettingService(new SettingRepository($this->pdo)),
            userAccounts: $this->createStub(\Core\Security\UserAccountRepository::class),
            storagePath: sys_get_temp_dir(),
            notifications: $notifications
        );
    }
}
