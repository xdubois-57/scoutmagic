<?php

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Database\Connection;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

class ConnectionTest extends TestCase
{
    use UsesProductionEngine;

    public function testConstructorStoresParameters(): void
    {
        $connection = new Connection('localhost', 3306, 'test_db', 'user', 'pass');

        // Verify via reflection that parameters are stored
        $reflection = new \ReflectionClass($connection);

        $hostProp = $reflection->getProperty('host');
        $this->assertSame('localhost', $hostProp->getValue($connection));

        $portProp = $reflection->getProperty('port');
        $this->assertSame(3306, $portProp->getValue($connection));

        $dbNameProp = $reflection->getProperty('dbName');
        $this->assertSame('test_db', $dbNameProp->getValue($connection));
    }

    /**
     * The contract changed with the exception-message audit: this used to
     * return the PDOException's own message, and Core\Http\Controller\
     * SetupController displayed it in two JSON responses and a flash — so
     * the DSN, the driver's English and the account name it tried all
     * reached the setup page. It now returns a short FRENCH sentence, and
     * the raw driver text goes to the PHP error log.
     */
    public function testTestConnectionReturnsAFrenchReasonAndNeverTheDriverMessage(): void
    {
        $connection = new Connection('invalid.invalid.host', 9999, 'nonexistent', 'nobody', 'wrong');

        $result = $connection->testConnection();

        $this->assertIsString($result);
        $this->assertNotEmpty($result);
        // Nothing a MySQL driver says about the attempt may appear.
        $this->assertStringNotContainsString('SQLSTATE', $result);
        $this->assertStringNotContainsString('mysql:', $result);
        $this->assertStringNotContainsString('invalid.invalid.host', $result);
        $this->assertStringNotContainsString('nonexistent', $result);
        $this->assertStringNotContainsString('nobody', $result);
        // …and it is a sentence, in French, that names what to check.
        $this->assertStringEndsWith('.', $result);
        $this->assertMatchesRegularExpression('/vérifiez|refusé|n\'existe pas/u', $result);
    }

    /**
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testTestConnectionReturnsTrueWithValidCredentials(): void
    {
        $connection = $this->unopenedConnectionFromEnvironment();
        $result = $connection->testConnection();

        $this->assertTrue($result);
    }

    /**
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testGetPdoReturnsConfiguredInstance(): void
    {
        $pdo = self::productionEngineConnection()->getPdo();

        $this->assertInstanceOf(\PDO::class, $pdo);
        $this->assertSame(\PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(\PDO::ATTR_ERRMODE));
        $this->assertSame(\PDO::FETCH_ASSOC, $pdo->getAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE));
        $this->assertFalse($pdo->getAttribute(\PDO::ATTR_EMULATE_PREPARES));
    }

    /**
     * The invariant the whole application's clock rests on: what the
     * database calls "now" and what PHP calls "now" must be the same
     * instant AND the same wall clock, because half this codebase writes a
     * timestamp from PHP and the other half lets `DEFAULT CURRENT_TIMESTAMP`
     * do it, and every rate limiter, retention cutoff and scheduler query
     * then compares the two. Without the `SET time_zone` in getPdo() a
     * PHP-side window computed in Europe/Brussels sits one or two hours
     * ahead of every row MySQL wrote, and the limiters stop firing at all.
     *
     * Asserted as a wall-clock string rather than by reading back
     * `@@session.time_zone`, because the offset is what actually matters:
     * a server whose SYSTEM zone already happened to match would pass a
     * variable check while proving nothing.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testTheSessionTimeZoneAgreesWithPhpsOwnClock(): void
    {
        $pdo = self::productionEngineConnection()->getPdo();

        $statement = $pdo->query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i') AS db_now");
        $this->assertNotFalse($statement);
        $dbNow = (string) $statement->fetchColumn();

        // A minute of tolerance for the clock ticking over between the two
        // reads — anything larger is the timezone bug this guards against.
        $phpNow = new \DateTimeImmutable('now');
        $delta = abs($phpNow->getTimestamp() - (new \DateTimeImmutable($dbNow))->getTimestamp());

        $this->assertLessThanOrEqual(
            60,
            $delta,
            "MySQL says {$dbNow}, PHP says {$phpNow->format('Y-m-d H:i')} — the session time zone was not aligned."
        );
    }

    /**
     * The numeric form is not cosmetic: `SET time_zone = 'Europe/Brussels'`
     * needs the server's `mysql.time_zone*` tables, which shared hosting
     * routinely does not load, and fails the connection outright when they
     * are missing. Whatever getPdo() sets has to be an offset.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testTheSessionTimeZoneIsSetAsANumericOffsetNotAZoneName(): void
    {
        $pdo = self::productionEngineConnection()->getPdo();

        $statement = $pdo->query('SELECT @@session.time_zone');
        $this->assertNotFalse($statement);

        $this->assertMatchesRegularExpression('/^[+-]\d{2}:\d{2}$/', (string) $statement->fetchColumn());
    }

    /** Neither the connection nor a dump may open a DSN holding a second host. */
    public function testAHostOrANameThatCarriesDsnOptionsIsRefusedEverywhere(): void
    {
        foreach ([['h;host=ailleurs.invalid', 'd'], ['h', 'd;host=ailleurs.invalid']] as [$host, $dbName]) {
            $connection = new Connection($host, 3306, $dbName, 'user', 'secret');

            foreach ([$connection->getPdo(...), $connection->dumpCredentials(...)] as $open) {
                try {
                    $open();
                    $this->fail('the DSN options went through');
                } catch (\PDOException $e) {
                    $this->assertStringContainsString('a DSN cannot carry', $e->getMessage());
                }
            }
        }
    }

    /**
     * A Connection built by hand from the `TEST_DB_*` values and NOT yet
     * connected — for the one test whose subject is `testConnection()`
     * itself, which the fixture's already-open connection would not
     * exercise. The values come from `productionEngineCredentials()`;
     * whether a refused server skips or fails is decided first by
     * `productionEngineConnection()`, the fixture's own rule.
     */
    private function unopenedConnectionFromEnvironment(): Connection
    {
        self::productionEngineConnection();
        $credentials = self::productionEngineCredentials();

        return new Connection(
            $credentials['host'],
            $credentials['port'],
            $credentials['dbName'],
            $credentials['user'],
            $credentials['password']
        );
    }

}
