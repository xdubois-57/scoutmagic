<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\VersionCommitThrottle;
use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The commits of `main` are public, so a site that says « yes » or « no »
 * to each tells which one it runs (issue #1919).
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class VersionCommitThrottleTest extends TestCase
{
    private \PDO $pdo;
    private VersionCommitThrottle $throttle;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->throttle = new VersionCommitThrottle(
            new HumanCheckRateLimitRepository($this->pdo),
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
    }

    private function exhaust(string $address): void
    {
        for ($i = 0; $i < VersionCommitThrottle::MAX_PER_HOUR; $i++) {
            $this->assertTrue($this->throttle->admit($address));
        }
    }

    private function rows(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM human_check_rate_limits')->fetchColumn();
    }

    public function testAnAddressGetsAFewAnswersAnHourAndAnotherIsNotConcerned(): void
    {
        $this->exhaust('192.0.2.1');

        $this->assertFalse($this->throttle->admit('192.0.2.1'));
        $this->assertTrue($this->throttle->admit('192.0.2.2'));
    }

    public function testARefusalWritesNoRow(): void
    {
        $this->exhaust('192.0.2.1');
        $this->throttle->admit('192.0.2.1');

        $this->assertSame(VersionCommitThrottle::MAX_PER_HOUR, $this->rows());
    }

    public function testAnIpv6SubscriberCountsAsOne(): void
    {
        $this->exhaust('2001:db8:1:2::1');

        $this->assertFalse($this->throttle->admit('2001:db8:1:2:ffff::9'));
        $this->assertTrue($this->throttle->admit('2001:db8:1:3::1'));
    }

    public function testTheHourPasses(): void
    {
        $this->exhaust('192.0.2.1');
        $this->pdo->prepare('UPDATE human_check_rate_limits SET created_at = ?')
            ->execute([(new \DateTimeImmutable('-61 minutes'))->format('Y-m-d H:i:s')]);

        $this->assertTrue($this->throttle->admit('192.0.2.1'));
    }

    public function testTheAddressIsNeverStoredInClear(): void
    {
        $this->throttle->admit('192.0.2.1');

        $hash = $this->pdo->query('SELECT ip_hash FROM human_check_rate_limits')->fetchColumn();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $hash);
    }

    public function testNoAddressIsNotASourceToLimit(): void
    {
        for ($i = 0; $i <= VersionCommitThrottle::MAX_PER_HOUR; $i++) {
            $this->assertTrue($this->throttle->admit(''));
        }
        $this->assertSame(0, $this->rows());
    }

    public function testACounterThatCannotBeReadAnswersNothing(): void
    {
        $this->pdo->exec('DROP TABLE human_check_rate_limits');
        $log = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');

        try {
            $this->assertFalse($this->throttle->admit('192.0.2.1'));
        } finally {
            ini_set('error_log', $log);
        }
    }

    /** The script says the limit in its own words, and asks far less often. */
    public function testTheReleaseScriptNamesTheSameCeiling(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/release.sh');

        $this->assertStringContainsString(
            'It answers ' . VersionCommitThrottle::MAX_PER_HOUR . ' such questions an hour per address',
            $script
        );
        $this->assertStringContainsString(VersionCommitThrottle::MAX_PER_HOUR . ' times an hour per address', $script);
    }
}
