<?php

declare(strict_types=1);

namespace Tests\Core\Creation;

use Core\Creation\CreationClaim;
use Core\Creation\CreationClaimRepository;
use Core\Creation\CreationGuard;
use Core\Database\AdvisoryLock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #2144 on the engine production runs: a double tap is two requests
 * in two processes, at the same moment.
 */
#[Group('database')]
final class CreationGuardOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const PROCESSES = 6;
    private const TOKEN = '3f0c1f9e-7f0a-4a56-9a3e-0b1c2d3e4f50';

    public function testSimultaneousSendsCreateOneObjectAndTheOneThatWaitedLeadsToIt(): void
    {
        $pdo = $this->productionEngine();
        // The first one in takes its time, so the others really do arrive
        // while it is still creating.
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            [, $host, $port, $database, $user, $password, $token] = $argv;
            $pdo = (new Core\Database\Connection($host, (int) $port, $database, $user, $password))->getPdo();
            $guard = new Core\Creation\CreationGuard(new Core\Creation\CreationClaimRepository($pdo));
            fwrite(STDOUT, "READY\n");
            fgets(STDIN);
            fwrite(STDOUT, $guard->once(
                'test.badge',
                'account:7',
                $token,
                function (Core\Creation\CreationClaim $claim) use ($pdo): string {
                    usleep(400000);
                    $pdo->exec("INSERT INTO badges (name) VALUES ('Double tap')");
                    $id = (int) $pdo->lastInsertId();
                    $claim->created($id);
                    return 'CREATED ' . $id;
                },
                fn (int $id): string => 'EXISTING ' . $id,
                fn (): string => 'RUNNING'
            ) . "\n");
            PHP;

        $answers = $this->sentTogether($pdo, $code);
        $id = (int) $pdo->query("SELECT MIN(id) FROM badges WHERE name = 'Double tap'")->fetchColumn();

        $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM badges WHERE name = 'Double tap'")->fetchColumn());
        $counts = array_count_values($answers);
        $seen = implode(' | ', $answers);
        $existing = $counts['EXISTING ' . $id] ?? 0;
        $this->assertSame(1, $counts['CREATED ' . $id] ?? 0, $seen);
        $this->assertGreaterThanOrEqual(1, $existing, $seen);
        // The others found somebody already waiting.
        $this->assertSame(self::PROCESSES - 1, $existing + ($counts['RUNNING'] ?? 0), $seen);
    }

    /**
     * One send per person waits, no more: the public form is open to
     * everybody, and each wait holds a PHP process.
     */
    public function testAThirdSendIsAnsweredAtOnceWhileTheSecondWaits(): void
    {
        $pdo = $this->productionEngine();
        $second = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        $third = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        $answer = 'not run';
        $seconds = 0.0;

        $this->send($pdo, function (CreationClaim $claim) use ($second, $third, &$answer, &$seconds): string {
            // What the second send holds for as long as it waits.
            $this->assertTrue(AdvisoryLock::acquire($second, 'creation-waiting:account:7'));
            $start = microtime(true);
            $answer = $this->send($third, static fn (): string => 'created twice', 10);
            $seconds = microtime(true) - $start;
            $claim->created(5);

            return 'created';
        });

        $this->assertSame('running', $answer);
        $this->assertLessThan(5.0, $seconds);
    }

    /** The one that waited gives its place back, whatever it was answered. */
    public function testAWaitThatRunsOutLeavesThePlaceFree(): void
    {
        $pdo = $this->productionEngine();
        $second = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        $third = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        $free = false;

        $this->send($pdo, function (CreationClaim $claim) use ($second, $third, &$free): string {
            $this->assertSame('running', $this->send($second, static fn (): string => 'created twice', 1));
            $free = AdvisoryLock::acquire($third, 'creation-waiting:account:7');

            return 'refused';
        });

        $this->assertTrue($free);
    }

    /** Past the wait, the second creates nothing either: it says the first is still running. */
    public function testASecondSendCreatesNothingWhileTheFirstOutlastsTheWait(): void
    {
        $pdo = $this->productionEngine();
        $other = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        $second = 'not run';

        $first = $this->send($pdo, function (CreationClaim $claim) use ($other, &$second): string {
            $second = $this->send($other, static fn (CreationClaim $claim): string => 'created twice', 0);
            $claim->created(5);

            return 'created';
        });

        $this->assertSame('created', $first);
        $this->assertSame('running', $second);
        $this->assertSame('existing 5', $this->send($other, static fn (): string => 'created twice', 0));
    }

    /** From another connection: GET_LOCK() is re-entrant within one. */
    public function testAFailureReleasesTheTokenForAnotherConnection(): void
    {
        $pdo = $this->productionEngine();
        $other = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();

        try {
            $this->send($pdo, static function (CreationClaim $claim): never {
                throw new \LogicException('halfway');
            });
            $this->fail('the failure must reach the caller');
        } catch (\LogicException) {
        }

        $this->assertSame('created', $this->send($other, static fn (): string => 'created', 0));
    }

    /** @param callable(CreationClaim): string $create */
    private function send(\PDO $pdo, callable $create, int $wait = 1): string
    {
        return (new CreationGuard(new CreationClaimRepository($pdo), $wait))->once(
            'test.thing',
            'account:7',
            self::TOKEN,
            $create,
            static fn (int $id): string => 'existing ' . $id,
            static fn (): string => 'running'
        );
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
                    $credentials['user'], $credentials['password'], self::TOKEN,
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
