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
