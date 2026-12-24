<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use Core\Security\PasskeyVerifyThrottle;
use Core\Security\RateLimitAddress;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #2043, on the engine production runs and in separate processes:
 * wrong passwords sent at the same moment used to be compared before any of
 * them was counted, so a burst got far past the first tier.
 */
#[Group('database')]
final class LoginAttemptBurstOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const PROCESSES = 16;

    public function testABurstOfWrongPasswordsStopsAtTheFirstTier(): void
    {
        $pdo = $this->productionEngine();
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            [, $host, $port, $database, $user, $password] = $argv;
            $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
            $connection = new Core\Database\Connection($host, (int) $port, $database, $user, $password);
            $encryption = new Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
            $method = new Core\Security\PasswordAuthMethod(
                new Core\Security\UserAccountRepository($connection->getPdo(), $encryption),
                $encryption,
                new Core\Security\LoginThrottler($connection, $encryption)
            );
            fwrite(STDOUT, "READY\n");
            fgets(STDIN);
            $result = $method->attempt(['email' => 'cible@example.be', 'password' => 'wrong']);
            fwrite(STDOUT, $result['locked_seconds'] > 0 ? "REFUSED\n" : "COMPARED\n");
            PHP;

        $counts = array_count_values($this->sentTogether($pdo, $code));
        $this->assertSame(5, $counts['COMPARED'] ?? 0, 'the first tier is five attempts, sent together or not');
        $this->assertSame(self::PROCESSES - 5, $counts['REFUSED'] ?? 0);
        $this->assertSame(5, (int) $pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
    }

    /** Issue #2043: one place left under the ceiling is one place, however many ask for it at once. */
    public function testABurstOfPasskeyOptionsStopsAtTheCeiling(): void
    {
        $pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $attempts = new HumanCheckRateLimitRepository($pdo);
        $source = $encryption->blindIndex(RateLimitAddress::key('203.0.113.7'), 'human_check_ip');
        for ($i = 1; $i < PasskeyVerifyThrottle::MAX_OPTIONS_PER_IP_PER_HOUR; $i++) {
            $attempts->record($source, PasskeyVerifyThrottle::OPTIONS_FORM_KEY);
        }
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            [, $host, $port, $database, $user, $password] = $argv;
            $pdo = (new Core\Database\Connection($host, (int) $port, $database, $user, $password))->getPdo();
            $throttle = new Core\Security\PasskeyVerifyThrottle(
                new Core\Security\HumanCheck\HumanCheckRateLimitRepository($pdo),
                new Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
                new Core\Security\LoginRequestThrottleJournal(new Core\Security\LoginRequestThrottleRepository($pdo))
            );
            fwrite(STDOUT, "READY\n");
            fgets(STDIN);
            fwrite(STDOUT, $throttle->admitOptions('203.0.113.7') ? "ADMITTED\n" : "REFUSED\n");
            PHP;

        $counts = array_count_values($this->sentTogether($pdo, $code));

        $this->assertSame(['ADMITTED' => 1, 'REFUSED' => self::PROCESSES - 1], [
            'ADMITTED' => $counts['ADMITTED'] ?? 0,
            'REFUSED' => $counts['REFUSED'] ?? 0,
        ]);
    }

    /** The forms a signed-in account sends are counted the same way. */
    public function testABurstOfOneAccountsFormsStopsAtTheCeiling(): void
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            [, $host, $port, $database, $user, $password] = $argv;
            $pdo = (new Core\Database\Connection($host, (int) $port, $database, $user, $password))->getPdo();
            $check = new Core\Security\HumanCheck\HumanCheckService(
                new Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
                new Core\Security\HumanCheck\HumanCheckRateLimitRepository($pdo),
                new Core\Config\SettingService(new Core\Config\SettingRepository($pdo)),
                new Core\Journal\JournalService(new Core\Journal\JournalRepository($pdo))
            );
            fwrite(STDOUT, "READY\n");
            fgets(STDIN);
            $result = $check->verify('form', true, [], null, sessionAccountId: 7, accountMaxPerHour: 3);
            fwrite(STDOUT, $result->accepted ? "ADMITTED\n" : "REFUSED\n");
            PHP;

        $counts = array_count_values($this->sentTogether($this->productionEngine(), $code));

        $this->assertSame(['ADMITTED' => 3, 'REFUSED' => self::PROCESSES - 3], [
            'ADMITTED' => $counts['ADMITTED'] ?? 0,
            'REFUSED' => $counts['REFUSED'] ?? 0,
        ]);
    }

    /** And those of an anonymous visitor, per source. */
    public function testABurstOfAVisitorsFormsStopsAtTheCeiling(): void
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            [, $host, $port, $database, $user, $password] = $argv;
            $pdo = (new Core\Database\Connection($host, (int) $port, $database, $user, $password))->getPdo();
            $check = new Core\Security\HumanCheck\HumanCheckService(
                new Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
                new Core\Security\HumanCheck\HumanCheckRateLimitRepository($pdo),
                new Core\Config\SettingService(new Core\Config\SettingRepository($pdo)),
                new Core\Journal\JournalService(new Core\Journal\JournalRepository($pdo))
            );
            $challenge = $check->generateChallenge('form');
            sleep(4);
            fwrite(STDOUT, "READY\n");
            fgets(STDIN);
            $data = ['human_check_token' => $challenge->tokenValue];
            $result = $check->verify('form', false, $data, '203.0.113.7', rateLimitMaxAttempts: 3);
            fwrite(STDOUT, $result->accepted ? "ADMITTED\n" : "REFUSED\n");
            PHP;

        $counts = array_count_values($this->sentTogether($this->productionEngine(), $code));

        $this->assertSame(['ADMITTED' => 3, 'REFUSED' => self::PROCESSES - 3], [
            'ADMITTED' => $counts['ADMITTED'] ?? 0,
            'REFUSED' => $counts['REFUSED'] ?? 0,
        ]);
    }

    /** @return list<string> what each process answered, all released at once */
    private function sentTogether(\PDO $pdo, string $code): array
    {
        $credentials = self::productionEngineCredentials();
        $running = [];
        for ($i = 0; $i < self::PROCESSES; $i++) {
            $process = proc_open(
                [
                    PHP_BINARY, '-r', $code, '--',
                    $credentials['host'], (string) $credentials['port'],
                    (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
                    $credentials['user'], $credentials['password'],
                ],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3)
            );
            $this->assertIsResource($process);
            $running[] = ['process' => $process, 'pipes' => $pipes];
        }
        foreach ($running as $one) {
            $this->assertSame("READY\n", fgets($one['pipes'][1]));
        }
        foreach ($running as $one) {
            fwrite($one['pipes'][0], "GO\n");
        }

        $answers = [];
        foreach ($running as $one) {
            $answers[] = trim((string) stream_get_contents($one['pipes'][1]));
            proc_close($one['process']);
        }

        return $answers;
    }
}
