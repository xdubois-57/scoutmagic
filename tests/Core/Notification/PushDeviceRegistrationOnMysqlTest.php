<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Notification;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Notification\PushDeviceRegistration;
use Core\Security\AccountSecurityAlertService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\TestTwig;
use Tests\UsesProductionEngine;

/**
 * Issue #1531, on the engine production runs, in two processes: a
 * registration takes the account's advisory lock (`GET_LOCK()`, which
 * SQLite does not have) before it reads the alert budget, so a decision
 * always sees every decision taken before it. A second process holds the
 * lock as a concurrent registration would.
 *
 * Each case starts with one alert already sent in the window, which tells
 * the two paths apart: serialised, the budget (3) allows another; without
 * the lock, only an account never alerted in the window is alerted.
 */
#[Group('database')]
final class PushDeviceRegistrationOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    /** @var list<string> */
    private array $alerted = [];

    public function testARegistrationWaitsForTheAccountsLockAndThenDecidesOnTheFullCount(): void
    {
        $pdo = $this->productionEngine();
        [$registration, $accountId] = $this->registration($pdo);
        $other = $this->processHoldingTheLock($pdo, $accountId, 1);

        $started = microtime(true);
        try {
            $this->assertTrue($registration->register($accountId, 'https://push.example/a', 'k', 'p', null));
        } finally {
            stream_get_contents($other['out']);
            proc_close($other['process']);
        }

        $this->assertGreaterThan(0.5, microtime(true) - $started, 'it waited for the other registration');
        $this->assertSame(['holder@example.com'], $this->alerted, 'serialised: within the budget of three');
    }

    public function testARegistrationThatCannotGetTheLockStillRegistersAndAlertsOnlyAnAccountNeverAlerted(): void
    {
        $pdo = $this->productionEngine();
        [$registration, $accountId] = $this->registration($pdo);
        $other = $this->processHoldingTheLock($pdo, $accountId, intdiv(PushDeviceRegistration::LOCK_WAIT_MS, 1000) + 2);

        try {
            $this->assertTrue($registration->register($accountId, 'https://push.example/b', 'k', 'p', null));
        } finally {
            proc_terminate($other['process']);
            proc_close($other['process']);
        }

        $this->assertSame([], $this->alerted, 'unserialised, with one alert already sent: withheld');
        $context = $pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'push_device_alert_suppressed'"
        )->fetchColumn();
        $this->assertSame(false, json_decode((string) $context, true)['serialised']);
        $this->assertSame(
            1,
            (int) $pdo->query('SELECT COUNT(*) FROM push_subscriptions WHERE user_account_id = ' . $accountId)
                ->fetchColumn(),
            'the device is registered all the same'
        );
    }

    /**
     * The premises the slot claim rests on, on this engine: a second INSERT
     * of a slot is refused with SQLSTATE 23000, and an UPDATE whose
     * matching row always changes reports one row — and none once the
     * row no longer matches.
     */
    public function testTheSlotClaimPremisesHoldOnTheProductionEngine(): void
    {
        $pdo = $this->productionEngine();
        $pdo->exec('DELETE FROM security_alert_slots WHERE user_account_id = 999999');
        $insert = $pdo->prepare(
            'INSERT INTO security_alert_slots (user_account_id, kind, slot, claimed_at) VALUES (?, ?, ?, ?)'
        );
        $insert->execute([999999, 'premise', 1, '2026-01-01 00:00:00']);
        try {
            $insert->execute([999999, 'premise', 1, '2026-01-01 00:00:00']);
            $this->fail('a second claim of the same slot must be refused');
        } catch (\PDOException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
        $update = $pdo->prepare(
            'UPDATE security_alert_slots SET claimed_at = ? '
                . 'WHERE user_account_id = ? AND kind = ? AND slot = ? AND claimed_at < ?'
        );
        $update->execute(['2026-01-03 00:00:00', 999999, 'premise', 1, '2026-01-02 00:00:00']);
        $this->assertSame(1, $update->rowCount());
        $update->execute(['2026-01-03 00:00:01', 999999, 'premise', 1, '2026-01-02 00:00:00']);
        $this->assertSame(0, $update->rowCount(), 'claimed within the window: not claimable again');

        $slots = new \Core\Security\SecurityAlertSlotRepository($pdo);
        $this->assertSame(2, $slots->claim(999999, 'premise', 3, '2026-01-02 00:00:00', '2026-01-03 00:00:02'));
        $this->assertSame(3, $slots->claim(999999, 'premise', 3, '2026-01-02 00:00:00', '2026-01-03 00:00:02'));
        $this->assertNull($slots->claim(999999, 'premise', 3, '2026-01-02 00:00:00', '2026-01-03 00:00:02'));
        $slots->release(999999, 'premise', 3, '2026-01-03 00:00:02');
        $this->assertSame(3, $slots->claim(999999, 'premise', 3, '2026-01-02 00:00:00', '2026-01-03 00:00:03'));
        $this->assertSame(1, $slots->claim(999999, 'another kind', 3, '2026-01-02 00:00:00', '2026-01-03 00:00:03'));
    }

    /**
     * The hole the slots close: five registrations of one account at once,
     * none able to get the account's lock (another process holds it past
     * the wait), and no alert yet in the window. Each used to read « none
     * sent » before any wrote its own: five alerts. Now each claims a slot
     * — exactly three are sent, the first claimant among them, and all
     * five devices are registered.
     */
    public function testFiveRegistrationsWithoutTheLockSendExactlyTheBudget(): void
    {
        $pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accountId = (new UserAccountRepository($pdo, $encryption))
            ->create('burst-' . bin2hex(random_bytes(4)) . '@example.com')->id;
        $holdFor = intdiv(PushDeviceRegistration::LOCK_WAIT_MS, 1000) + 3;
        $holder = $this->processHoldingTheLock($pdo, $accountId, $holdFor);

        $workers = [];
        $reports = [];
        try {
            for ($i = 0; $i < 5; $i++) {
                $workers[] = $this->worker($pdo, $accountId, 'https://push.example/burst-' . $i);
            }
            foreach ($workers as $worker) {
                $reports[] = $this->finish($worker);
            }
        } finally {
            // The holder reports the instant it stops holding, then lets go.
            $releasedAt = $this->releaseInstant(stream_get_contents($holder['out']));
            proc_close($holder['process']);
        }

        // The premise the counts rest on: every one of the five gave up
        // waiting and ran its claim while the other process still held the
        // lock — not a late starter that got the free lock afterwards.
        foreach ($reports as $index => $report) {
            $this->assertTrue(
                $this->ranUnlockedWhileHeld($report, $releasedAt),
                "worker {$index} did not race unlocked while the lock was held: " . json_encode($report)
                    . ' released at ' . $releasedAt
            );
        }

        $count = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
        $this->assertSame(
            5,
            $count('SELECT COUNT(*) FROM push_subscriptions WHERE user_account_id = ' . $accountId)
        );
        $this->assertSame(3, $count(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'push_device_alert_sent' AND user_account_id = "
                . $accountId
        ), 'exactly the budget, not one per racing registration');
        $this->assertSame(3, $count('SELECT COUNT(*) FROM notifications WHERE user_account_id = ' . $accountId));
        $this->assertSame(2, $count(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'push_device_alert_suppressed' AND user_account_id = "
                . $accountId
        ));

        // And the premise check discriminates: a worker started once the lock
        // is free gets it, and is told apart from the five.
        $late = $this->finish($this->worker($pdo, $accountId, 'https://push.example/late'));
        $this->assertFalse($this->ranUnlockedWhileHeld($late, $releasedAt), json_encode($late));
        $this->assertTrue($late['serialised']);
        $this->assertGreaterThan($releasedAt, $late['finished_at']);
    }

    /**
     * Whether a worker's registration ran without the lock (it timed out
     * waiting) and was over before the holder let the lock go — so its slot
     * claim raced the others while the lock was held.
     *
     * @param array{serialised: bool, finished_at: float} $report
     */
    private function ranUnlockedWhileHeld(array $report, float $releasedAt): bool
    {
        return !$report['serialised'] && $report['finished_at'] < $releasedAt;
    }

    /**
     * @param array{process: resource, out: resource, err: resource} $worker
     * @return array{serialised: bool, finished_at: float}
     */
    private function finish(array $worker): array
    {
        $output = stream_get_contents($worker['out']) . stream_get_contents($worker['err']);
        proc_close($worker['process']);
        if (preg_match('/^REGISTERED serialised=([01]) finished_at=([0-9.]+)$/m', $output, $m) !== 1) {
            $this->fail('the worker did not report its registration: ' . $output);
        }

        return ['serialised' => $m[1] === '1', 'finished_at' => (float) $m[2]];
    }

    private function releaseInstant(string|false $output): float
    {
        if (!is_string($output) || preg_match('/^RELEASING at=([0-9.]+)$/m', $output, $m) !== 1) {
            $this->fail('the holder did not report when it let go: ' . var_export($output, true));
        }

        return (float) $m[1];
    }

    /**
     * One registration in its own process, started at once; it reports
     * REGISTERED when done, with whether it held the account's lock and the
     * instant it finished. The holder is reached in-app (the e-mail
     * transport is a bare object whose send() fails, which the alert
     * survives), so a delivered alert is a notification row.
     *
     * @return array{process: resource, out: resource, err: resource}
     */
    private function worker(\PDO $pdo, int $accountId, string $endpoint): array
    {
        $credentials = self::productionEngineCredentials();
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            [, $host, $port, $database, $user, $password, $accountId, $endpoint] = $argv;
            $pdo = (new Core\Database\Connection($host, (int) $port, $database, $user, $password))->getPdo();
            $encryption = new Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
            $journal = new Core\Journal\JournalService(new Core\Journal\JournalRepository($pdo));
            $notifications = Tests\Core\Notification\NotificationServiceFactory::overTestDatabase($pdo, $encryption);
            $mail = (new ReflectionClass(Core\Mail\MailService::class))->newInstanceWithoutConstructor();
            $alerts = new Core\Security\AccountSecurityAlertService(
                new Core\Security\UserAccountRepository($pdo, $encryption),
                $mail,
                Tests\Core\Mail\Template\EmailTemplateRendererFactory::overTestDatabase($pdo, Tests\TestTwig::create()),
                'Unité Test',
                'https://unite.example',
                $journal,
                $notifications
            );
            $alerts->setPushDeviceAlertSlots(new Core\Security\SecurityAlertSlotRepository($pdo));
            $registration = new Core\Notification\PushDeviceRegistration($notifications, $journal, $pdo, $alerts);
            $registration->register((int) $accountId, $endpoint, 'k', 'p', null);
            fwrite(STDOUT, sprintf(
                "REGISTERED serialised=%d finished_at=%.6F\n",
                $registration->lastRegistrationWasSerialised() ? 1 : 0,
                microtime(true)
            ));
            PHP;

        $process = proc_open(
            [
                PHP_BINARY, '-r', $code, '--',
                $credentials['host'], (string) $credentials['port'],
                (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
                $credentials['user'], $credentials['password'], (string) $accountId, $endpoint,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3)
        );
        $this->assertIsResource($process);

        return ['process' => $process, 'out' => $pipes[1], 'err' => $pipes[2]];
    }

    /**
     * @return array{PushDeviceRegistration, int}
     */
    private function registration(\PDO $pdo): array
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $users = new UserAccountRepository($pdo, $encryption);
        $accountId = $users->create('holder-' . bin2hex(random_bytes(4)) . '@example.com')->id;
        $journal = new JournalService(new JournalRepository($pdo));
        $journal->log('core', 'push_device_alert_sent', 'info', 'déjà envoyée', [], $accountId);

        $this->alerted = [];
        $mail = $this->createStub(MailService::class);
        $mail->method('send')->willReturnCallback(function (): void {
            $this->alerted[] = 'holder@example.com';
        });
        $notifications = NotificationServiceFactory::overTestDatabase($pdo, $encryption);

        return [
            new PushDeviceRegistration(
                $notifications,
                $journal,
                $pdo,
                new AccountSecurityAlertService(
                    $users,
                    $mail,
                    EmailTemplateRendererFactory::overTestDatabase($pdo, TestTwig::create()),
                    'Unité Test',
                    'https://unite.example',
                    $journal
                )
            ),
            $accountId,
        ];
    }

    /**
     * A second PHP process holding the account's registration lock for
     * $seconds, then releasing it. Returned once it holds the lock.
     *
     * @return array{process: resource, out: resource}
     */
    private function processHoldingTheLock(\PDO $pdo, int $accountId, int $seconds): array
    {
        $credentials = self::productionEngineCredentials();
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            [, $host, $port, $database, $user, $password, $accountId, $seconds] = $argv;
            $pdo = (new Core\Database\Connection($host, (int) $port, $database, $user, $password))->getPdo();
            $name = 'push_device_registration:' . $accountId;
            if (!Core\Database\AdvisoryLock::acquire($pdo, $name)) {
                fwrite(STDOUT, "BUSY\n");
                exit(1);
            }
            fwrite(STDOUT, "LOCKED\n");
            fflush(STDOUT);
            sleep((int) $seconds);
            fwrite(STDOUT, sprintf("RELEASING at=%.6F\n", microtime(true)));
            fflush(STDOUT);
            Core\Database\AdvisoryLock::release($pdo, $name);
            fwrite(STDOUT, "RELEASED\n");
            PHP;

        $process = proc_open(
            [
                PHP_BINARY, '-r', $code, '--',
                $credentials['host'], (string) $credentials['port'],
                (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
                $credentials['user'], $credentials['password'], (string) $accountId, (string) $seconds,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3)
        );
        $this->assertIsResource($process);

        $line = fgets($pipes[1]);
        if ($line !== "LOCKED\n") {
            $this->fail('the second process did not take the lock: ' . $line . stream_get_contents($pipes[2]));
        }

        return ['process' => $process, 'out' => $pipes[1]];
    }
}
