<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Security;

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
        $credentials = self::productionEngineCredentials();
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

        $counts = array_count_values($answers);
        $this->assertSame(5, $counts['COMPARED'] ?? 0, 'the first tier is five attempts, sent together or not');
        $this->assertSame(self::PROCESSES - 5, $counts['REFUSED'] ?? 0);
        $this->assertSame(5, (int) $pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
    }
}
