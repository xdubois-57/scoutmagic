<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use Core\Security\LoginRequestThrottleJournal;
use Core\Security\LoginRequestThrottleRepository;
use Core\Security\PasskeyVerifyThrottle;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The hourly ceiling on the passkey verification route (issue #1610): what
 * it counts, per whom, and the one journal line it writes.
 */
#[Group('database')]
class PasskeyVerifyThrottleTest extends TestCase
{
    private const SOURCE = '203.0.113.7';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private PasskeyVerifyThrottle $throttle;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->throttle = $this->throttle(new JournalService(new JournalRepository($this->pdo)));
    }

    public function testASourceIsAdmittedUpToTheCeilingAndRefusedPastIt(): void
    {
        for ($attempt = 1; $attempt <= PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR; $attempt++) {
            $this->assertTrue($this->throttle->admit(self::SOURCE), "request {$attempt} is within the ceiling");
        }

        $this->assertFalse($this->throttle->admit(self::SOURCE), 'the first one past it');
        $this->assertFalse($this->throttle->admit(self::SOURCE), 'and every one after');
    }

    public function testAnotherSourceIsNotHeldToIt(): void
    {
        $this->exhaust(self::SOURCE);

        $this->assertTrue($this->throttle->admit('198.51.100.9'));
    }

    /** An IPv6 subscriber has a whole /64 to rotate through: it is one source (issue #1128). */
    public function testAnIpv6NetworkIsOneSource(): void
    {
        $this->exhaust('2001:db8:1:2::1');

        $this->assertFalse($this->throttle->admit('2001:db8:1:2:ffff:ffff:ffff:fffe'));
        $this->assertTrue($this->throttle->admit('2001:db8:1:3::1'), 'the next /64 is another client');
    }

    public function testRowsOlderThanTheHourCountForNothing(): void
    {
        $hash = $this->encryption->blindIndex(self::SOURCE, 'human_check_ip');
        $old = $this->pdo->prepare(
            'INSERT INTO human_check_rate_limits (ip_hash, form_key, created_at) VALUES (?, ?, ?)'
        );
        $twoHoursAgo = (new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s');
        for ($i = 0; $i < PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR; $i++) {
            $old->execute([$hash, PasskeyVerifyThrottle::FORM_KEY, $twoHoursAgo]);
        }

        $this->assertTrue($this->throttle->admit(self::SOURCE));
    }

    /** Its counters are its own: a magic-link form filled in by the same source does not spend them. */
    public function testOtherFormsOfTheSameSourceDoNotCount(): void
    {
        $repository = new HumanCheckRateLimitRepository($this->pdo);
        $hash = $this->encryption->blindIndex(self::SOURCE, 'human_check_ip');
        for ($i = 0; $i < PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR; $i++) {
            $repository->record($hash, 'magic_link_request');
        }

        $this->assertTrue($this->throttle->admit(self::SOURCE));
    }

    public function testNoAddressIsNotASourceToLimit(): void
    {
        for ($i = 0; $i < PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR + 5; $i++) {
            $this->assertTrue($this->throttle->admit(null));
            $this->assertTrue($this->throttle->admit('  '));
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM human_check_rate_limits')->fetchColumn());
    }

    /** The address is never stored: the counters and the notice hold its hash. */
    public function testNoAddressIsKept(): void
    {
        $this->exhaust(self::SOURCE);
        $this->throttle->admit(self::SOURCE);

        $stored = (string) $this->pdo->query(
            "SELECT GROUP_CONCAT(ip_hash) FROM human_check_rate_limits WHERE form_key = '"
            . PasskeyVerifyThrottle::FORM_KEY . "'"
        )->fetchColumn();
        $notices = (string) $this->pdo->query(
            'SELECT GROUP_CONCAT(email_blind_index) FROM login_request_throttle_notices'
        )->fetchColumn();

        $this->assertStringNotContainsString(self::SOURCE, $stored);
        $this->assertStringNotContainsString(self::SOURCE, $notices);
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM login_request_throttle_notices')->fetchColumn()
        );
    }

    /** One line for the hour however many requests were turned away, and nothing that names the source. */
    public function testTheRefusalIsJournaledOncePerSourceAndHour(): void
    {
        $this->exhaust(self::SOURCE);
        for ($i = 0; $i < 25; $i++) {
            $this->assertFalse($this->throttle->admit(self::SOURCE));
        }

        $lines = $this->pdo->query(
            "SELECT category, level, description, context FROM event_log WHERE event_type = 'login_request_throttled'"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(1, $lines);
        $this->assertSame('security', $lines[0]['level']);
        $this->assertSame(['mechanism' => 'passkey'], json_decode((string) $lines[0]['context'], true));
        $this->assertStringContainsString('passkey', $lines[0]['description']);
        $this->assertStringNotContainsString(self::SOURCE, $lines[0]['description'] . $lines[0]['context']);
    }

    public function testEachSourceIsReportedOnItsOwn(): void
    {
        $this->exhaust(self::SOURCE);
        $this->exhaust('198.51.100.9');
        $this->throttle->admit(self::SOURCE);
        $this->throttle->admit('198.51.100.9');

        $this->assertSame(2, $this->journalCount('login_request_throttled'));
    }

    public function testARefusalIsStillARefusalWhenThereIsNoJournal(): void
    {
        $throttle = $this->throttle(null);
        $this->exhaust(self::SOURCE, $throttle);

        $this->assertFalse($throttle->admit(self::SOURCE));
        $this->assertSame(0, $this->journalCount('login_request_throttled'));
    }

    /** The line is lost, and the log says so: the exception's class, never its message (SECURITY.md §2). */
    public function testARefusalIsStillARefusalWhenTheJournalRefusesItsLine(): void
    {
        $this->exhaust(self::SOURCE);
        $this->pdo->exec('DROP TABLE event_log');
        $logFile = tempnam(sys_get_temp_dir(), 'passkey_throttle_log_');
        $previous = ini_set('error_log', (string) $logFile);

        try {
            $this->assertFalse($this->throttle->admit(self::SOURCE));
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $logged = (string) file_get_contents((string) $logFile);
        unlink((string) $logFile);
        $this->assertStringContainsString('PasskeyVerifyThrottle could not journal a refusal (PDOException)', $logged);
        $this->assertStringNotContainsString('event_log', $logged, 'the message can name a table, an address, a query');
    }

    private function exhaust(string $source, ?PasskeyVerifyThrottle $throttle = null): void
    {
        $throttle ??= $this->throttle;
        for ($attempt = 0; $attempt < PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR; $attempt++) {
            $throttle->admit($source);
        }
    }

    private function throttle(?JournalService $journal): PasskeyVerifyThrottle
    {
        return new PasskeyVerifyThrottle(
            new HumanCheckRateLimitRepository($this->pdo),
            $this->encryption,
            new LoginRequestThrottleJournal(new LoginRequestThrottleRepository($this->pdo)),
            $journal
        );
    }

    private function journalCount(string $type): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $statement->execute([$type]);

        return (int) $statement->fetchColumn();
    }

    /** Issue #2043: the options request writes a session file, so it has a ceiling, and its own counter. */
    public function testTheOptionsRequestHasACeilingOfItsOwn(): void
    {
        for ($i = 1; $i <= PasskeyVerifyThrottle::MAX_OPTIONS_PER_IP_PER_HOUR; $i++) {
            $this->assertTrue($this->throttle->admitOptions(self::SOURCE), "request {$i} is within the ceiling");
        }

        $this->assertFalse($this->throttle->admitOptions(self::SOURCE));
        $this->assertTrue($this->throttle->admitOptions('198.51.100.9'), 'another source is not held to it');
        $this->assertTrue($this->throttle->admit(self::SOURCE), 'and the sign-in itself still goes through');
    }

    /** Options cost nothing to ask for: past their ceiling they must not hide a flood of verifications. */
    public function testEachCeilingHasItsOwnLine(): void
    {
        for ($i = 0; $i <= PasskeyVerifyThrottle::MAX_OPTIONS_PER_IP_PER_HOUR; $i++) {
            $this->throttle->admitOptions(self::SOURCE);
        }
        $this->exhaust(self::SOURCE);
        $this->throttle->admit(self::SOURCE);

        $contexts = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'login_request_throttled' ORDER BY id"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(
            ['passkey_options', 'passkey'],
            array_map(static fn(string $context): string => json_decode($context, true)['mechanism'], $contexts)
        );
    }
}
