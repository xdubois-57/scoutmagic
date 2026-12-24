<?php

declare(strict_types=1);

namespace Tests\Modules\SupportDashboard;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\DkimManager;
use Core\Mail\MailService;
use Core\Net\DnsRecordReader;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\SupportDashboard\Repository\SupportInstallationRepository;
use Modules\SupportDashboard\Repository\SupportTicketRepository;
use Modules\SupportDashboard\Service\StatisticsIntakeService;
use Modules\SupportDashboard\Service\TicketIntakeService;
use Modules\SupportDashboard\Task\SnapshotTicketDnsHandler;
use Modules\SupportDashboard\TicketCategory;
use PHPUnit\Framework\TestCase;
use Tests\Core\Net\ScriptedDnsReader;
use Tests\DatabaseTestHelper;

/**
 * The zone of the reporting installation, read when the ticket lands.
 *
 * **Why at that moment and not when somebody reads the ticket.** « Le site
 * ne répond plus », « les e-mails n'arrivent pas », « le certificat est
 * invalide » — the answer to each is often a DNS record, and often one the
 * reporter has corrected by the time a maintainer opens the ticket three
 * days later. A zone read at reading time answers a question nobody asked.
 *
 * **And it can never cost the ticket.** The row is committed and answered
 * for before any of this runs: a resolver that is down, an installation
 * with no URL, a database that went away — every one of them is a ticket
 * without a snapshot, which is what every ticket written before this
 * existed is.
 *
 * **Nor may it cost the REQUEST.** Since issue #198 the intake only
 * queues the read, and `SnapshotTicketDnsHandler` does it on the next
 * scheduler pass: an unreachable authoritative server
 * used to hold the intake worker on every ticket that installation sent.
 * Each test below therefore files the ticket, then runs the queued pass.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class TicketDnsSnapshotTest extends TestCase
{
    private const INSTALLATION_ID = '0a1b2c3d4e5f60718293a4b5c6d7e8f9';
    private const SECRET = 'f1e2d3c4b5a6978869504132231405f6f1e2d3c4b5a6978869504132231405f6';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private SupportTicketRepository $tickets;
    private SupportInstallationRepository $installations;

    protected function setUp(): void
    {
        SupportDashboardTestHelper::ensureAutoloadable();
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        SupportDashboardTestHelper::createTables($this->pdo);

        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->installations = new SupportInstallationRepository($this->pdo, $this->encryption);
        $this->tickets = new SupportTicketRepository($this->pdo, $this->encryption);
    }

    public function testATicketCarriesTheZoneAsItStoodWhenItArrived(): void
    {
        $this->registerInstallation('https://unite.example.be');

        $this->receive(new ScriptedDnsReader([
            DNS_A => [['type' => 'A', 'ip' => '192.0.2.10', 'ttl' => 300]],
            DNS_MX => [['type' => 'MX', 'pri' => 10, 'target' => 'mx.example.be', 'ttl' => 3600]],
        ]));

        $snapshot = $this->storedSnapshot();

        $this->assertSame('unite.example.be', $snapshot['host']);
        $this->assertSame(["300\t192.0.2.10"], $snapshot['records']['A']['values']);
        $this->assertSame(["3600\t10 mx.example.be"], $snapshot['records']['MX']['values']);
        $this->assertNotNull($this->column('dns_read_at'));
    }

    /**
     * A document about somebody else's installation, carrying its host and
     * every address that host resolves to — encrypted for exactly the
     * reason the statistics snapshot beside it is.
     */
    public function testTheSnapshotIsNotReadableFromTheColumn(): void
    {
        $this->registerInstallation('https://unite.example.be');
        $this->receive(new ScriptedDnsReader([DNS_A => [['type' => 'A', 'ip' => '192.0.2.10', 'ttl' => 300]]]));

        $stored = (string) $this->column('dns_snapshot_encrypted');

        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('192.0.2.10', $stored);
        $this->assertStringNotContainsString('unite.example.be', $stored);
    }

    /**
     * `dns_snapshot_encrypted` is a `BLOB`: 65 535 bytes, and encryption
     * adds to whatever goes in. A zone answering near the DNS RDATA limit
     * on TXT alone would either be refused by the database or truncated
     * into ciphertext that never decrypts again — and the ticket would
     * lose its evidence to a column width. So the snapshot is capped
     * BEFORE encryption, and what was dropped is named: a snapshot
     * missing its TXT records reads as a domain that has none, which is a
     * diagnosis rather than a gap.
     */
    public function testAZoneTooBigForTheColumnIsCappedAndSaysSo(): void
    {
        $this->registerInstallation('https://unite.example.be');

        // Twenty-five kept records of 4 KiB each, on two types: well past
        // the cap, and enough that dropping one type is not enough either.
        $fat = static fn(string $value): array => array_fill(
            0,
            DnsRecordReader::MAX_RECORDS_PER_TYPE,
            ['type' => 'TXT', 'txt' => str_repeat($value, 4096), 'ttl' => 300]
        );

        $this->receive(new ScriptedDnsReader([
            DNS_A => [['type' => 'A', 'ip' => '192.0.2.10', 'ttl' => 300]],
            DNS_TXT => $fat('t'),
            DNS_NS => $fat('n'),
        ]));

        $snapshot = $this->storedSnapshot();

        // What survived is the head of the reader's own order, so the
        // cheapest diagnosis is the one that is kept.
        $this->assertSame(["300\t192.0.2.10"], $snapshot['records']['A']['values']);
        $this->assertNotEmpty($snapshot['truncated'] ?? []);
        $this->assertContains('SOA', $snapshot['truncated']);
        $this->assertArrayNotHasKey('SOA', $snapshot['records']);

        // And the archive a human opens says it, rather than showing a
        // domain that looks like it has nothing.
        $this->assertStringContainsString(
            'Types retirés du relevé conservé',
            DnsRecordReader::asText($snapshot)
        );
    }

    /**
     * The ticket is the thing the person came to send. Everything after it
     * is bookkeeping, and bookkeeping does not get to refuse.
     */
    public function testAResolverThatIsDownStillLeavesATicket(): void
    {
        $this->registerInstallation('https://unite.example.be');

        $result = $this->receive(new ScriptedDnsReader([]), failing: true);

        $this->assertTrue($result);
        $this->assertSame(1, $this->countTickets());
        $this->assertNull($this->column('dns_snapshot_encrypted'));
        $this->assertContains('support_ticket_dns_failed', $this->journalTypes());
    }

    public function testAnInstallationWithNoUsableUrlIsSaidSoRatherThanGuessedAt(): void
    {
        // The row a first ticket provisions has no URL at all: it has
        // never sent a report. That is ordinary, and it is not a failure.
        $this->registerInstallation(null);

        $this->receive(new ScriptedDnsReader([DNS_A => [['type' => 'A', 'ip' => '192.0.2.10', 'ttl' => 60]]]));

        $this->assertSame(1, $this->countTickets());
        $this->assertNull($this->column('dns_snapshot_encrypted'));
        $this->assertContains('support_ticket_dns_skipped', $this->journalTypes());
    }

    public function testAnIpLiteralIsNotAZoneToRead(): void
    {
        $this->registerInstallation('https://192.0.2.10/');

        $this->receive(new ScriptedDnsReader([DNS_A => [['type' => 'A', 'ip' => '192.0.2.10', 'ttl' => 60]]]));

        $this->assertNull($this->column('dns_snapshot_encrypted'));
        $this->assertContains('support_ticket_dns_skipped', $this->journalTypes());
    }

    /**
     * The point of issue #198: the request that files the ticket does not
     * talk to a resolver at all.
     *
     * The zone's servers are the sender's to choose, so an installation whose `instance_url` names a
     * host with unresponsive authoritative servers held the intake worker
     * on every ticket it sent — past the eight-second budget, which bounds
     * the walk between types and nothing else. Answer first, read after.
     */
    public function testTheRequestFilesTheTicketAndOnlyQUEUESTheZoneRead(): void
    {
        $this->registerInstallation('https://unite.example.be');

        $this->assertTrue($this->file(withScheduler: true));

        // Answered, stored — and not a single record read yet.
        $this->assertSame(1, $this->countTickets());
        $this->assertNull($this->column('dns_snapshot_encrypted'));
        $this->assertNull($this->column('dns_read_at'));

        $this->assertSame(
            [['reference' => $this->storedReference()]],
            $this->queuedSnapshots(),
            'the read has to be waiting in the queue, named by the ticket it annotates'
        );

        // And the pass that follows fills it in.
        $this->runQueuedSnapshot(new ScriptedDnsReader([
            DNS_A => [['type' => 'A', 'ip' => '192.0.2.10', 'ttl' => 300]],
        ]));

        $this->assertSame(["300\t192.0.2.10"], $this->storedSnapshot()['records']['A']['values']);
    }

    /**
     * A pass that runs twice — retried after a crash, or queued twice by a
     * receiver having a strange day — must not re-read the zone.
     *
     * The whole value of the snapshot is that it is the zone AS THE TICKET
     * ARRIVED. A second reading overwriting the first would quietly turn
     * it into the zone as of whenever the scheduler last stumbled.
     */
    public function testASecondPassLeavesTheFirstReadingAlone(): void
    {
        $this->registerInstallation('https://unite.example.be');
        $this->file(withScheduler: true);

        $this->runQueuedSnapshot(new ScriptedDnsReader([
            DNS_A => [['type' => 'A', 'ip' => '192.0.2.10', 'ttl' => 300]],
        ]));

        $second = new ScriptedDnsReader([DNS_A => [['type' => 'A', 'ip' => '203.0.113.99', 'ttl' => 300]]]);
        $this->runQueuedSnapshot($second);

        $this->assertSame(["300\t192.0.2.10"], $this->storedSnapshot()['records']['A']['values']);
        $this->assertSame([], $second->asked(), 'a ticket that already has its zone must not be re-read');
    }

    /**
     * Issue #2040: a ticket needs no account and names the zone to read, so
     * the number read is limited for every sender together. The one over
     * the limit is left for a later pass, neither read nor lost.
     */
    public function testAReadingOverTheMinuteLimitWaitsForALaterPass(): void
    {
        $this->registerInstallation('https://unite.example.be');
        $dns = new ScriptedDnsReader([DNS_A => [['type' => 'A', 'ip' => '192.0.2.10', 'ttl' => 300]]]);
        $this->file(withScheduler: true);
        $this->ticketsReadAt('-10 seconds', SnapshotTicketDnsHandler::MAX_READS_PER_MINUTE);
        $reference = $this->storedReference();

        $this->runQueuedSnapshot($dns);

        $this->assertSame([], $dns->asked());
        $this->assertNull($this->column('dns_read_at'));
        $this->assertNull($this->column('dns_snapshot_encrypted'));
        $this->assertSame(
            [['reference' => $reference], ['reference' => $reference, 'host' => 'unite.example.be']],
            $this->queuedSnapshots()
        );
        $stmt = $this->pdo->query('SELECT run_at FROM scheduled_actions ORDER BY id DESC LIMIT 1');
        $this->assertNotFalse($stmt);
        $this->assertGreaterThan(
            (new \DateTimeImmutable('+4 minutes'))->format('Y-m-d H:i:s'),
            (string) $stmt->fetchColumn()
        );

        // The minute has passed: the same reading goes through.
        $this->pdo->exec("UPDATE support_tickets SET dns_read_at = '2026-01-01 00:00:00' WHERE dns_read_at IS NOT NULL");
        // On the zone the ticket came with, whatever was reported since.
        $this->pdo->exec("UPDATE support_installations SET instance_url = 'https://autre.example.be'");
        $this->runHandler(['reference' => $reference, 'host' => 'unite.example.be'], $dns);
        $this->assertSame(["300\t192.0.2.10"], $this->storedSnapshot()['records']['A']['values']);
        $this->assertSame('unite.example.be', $this->storedSnapshot()['host']);
    }

    /** What is limited is the time spent reading, stored or not. */
    public function testAReadingThatCouldNotBeStoredStillCounts(): void
    {
        $this->registerInstallation('https://unite.example.be');
        $this->receive(new ScriptedDnsReader([]), failing: true);

        $this->assertNull($this->column('dns_snapshot_encrypted'));
        $this->assertSame(1, $this->tickets->countDnsReadsSince(new \DateTimeImmutable('-1 minute')));
    }

    public function testTheHourHasItsOwnLimit(): void
    {
        $this->registerInstallation('https://unite.example.be');
        $this->ticketsReadAt('-30 minutes', SnapshotTicketDnsHandler::MAX_READS_PER_HOUR - 1);
        $dns = new ScriptedDnsReader([]);
        $this->file(withScheduler: true);
        $this->runQueuedSnapshot($dns);
        $this->assertNotSame([], $dns->asked(), 'the last reading of the hour is still made');

        // Thirty readings exactly: 29 of others, and the one just made.
        $late = new ScriptedDnsReader([]);
        $this->file(withScheduler: true);
        $this->runQueuedSnapshot($late);
        $this->assertSame([], $late->asked());
    }

    /** Given up after three hours, and the ticket says so and stays usable. */
    public function testAReadingThatWaitedTooLongIsGivenUpAndSaidSo(): void
    {
        // Even with room for it: three hours on, the zone may have changed.
        $this->registerInstallation('https://unite.example.be');
        $this->file(withScheduler: true);
        $this->pdo->prepare('UPDATE support_tickets SET created_at = ? WHERE dns_read_at IS NULL')
            ->execute([(new \DateTimeImmutable('-4 hours'))->format('Y-m-d H:i:s')]);
        $dns = new ScriptedDnsReader([]);

        $this->runQueuedSnapshot($dns);

        $this->assertSame([], $dns->asked());
        $this->assertCount(1, $this->queuedSnapshots(), 'nothing more is queued');
        $this->assertNull($this->column('dns_read_at'), 'a reading never made does not count as one');
        $snapshot = $this->storedSnapshot();
        $this->assertSame('unite.example.be', $snapshot['host']);
        $this->assertStringContainsString('DNS non lu', DnsRecordReader::asText($snapshot));
        $this->assertContains('support_ticket_dns_skipped', $this->journalTypes());

        // The same task reclaimed by a later pass leaves that answer alone.
        $this->pdo->prepare('UPDATE support_tickets SET created_at = ?')
            ->execute([(new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        $this->runQueuedSnapshot($dns);
        $this->assertSame([], $dns->asked());
        $this->assertSame($snapshot, $this->storedSnapshot());
    }

    /**
     * Wiring nothing leaves the intake exactly as it was — the §7.5 shape
     * of a degradation, and what every receiver looked like before this.
     */
    public function testWithoutASchedulerATicketIsStoredExactlyAsBefore(): void
    {
        $this->registerInstallation('https://unite.example.be');

        $this->receive(null);

        $this->assertSame(1, $this->countTickets());
        $this->assertNull($this->column('dns_snapshot_encrypted'));
        $this->assertNotContains('support_ticket_dns_skipped', $this->journalTypes());
        $this->assertNotContains('support_ticket_dns_failed', $this->journalTypes());
    }

    /**
     * A queue that cannot take the read: the ticket is filed and answered
     * all the same, and the journal says the zone read was never even
     * queued — naming the ticket and the exception's class, so an absent
     * snapshot does not pass for a domain with nothing in it.
     */
    public function testAQueueThatRefusesTheReadStillFilesTheTicketAndSaysSo(): void
    {
        $this->registerInstallation('https://unite.example.be');
        $this->pdo->exec('DROP TABLE scheduled_actions');

        $this->assertTrue($this->file(withScheduler: true));

        $this->assertSame(1, $this->countTickets());
        $this->assertNull($this->column('dns_snapshot_encrypted'));
        $stmt = $this->pdo->prepare('SELECT description, context FROM event_log WHERE event_type = ?');
        $stmt->execute(['support_ticket_dns_skipped']);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('Le relevé DNS de ce ticket n\'a pas pu être mis en file', $rows[0]['description']);
        $this->assertSame(
            [
                'installation_id' => self::INSTALLATION_ID,
                'ticket_reference' => $this->storedReference(),
                'exception' => \PDOException::class,
            ],
            json_decode((string) $rows[0]['context'], true)
        );
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /**
     * File a ticket, then run the zone read it queued — the two halves of
     * what used to be one call, in the order the receiver performs them.
     *
     * $dns null stands for a receiver with no scheduler wired: the ticket
     * is filed and nothing is queued (§7.5).
     */
    private function receive(?DnsRecordReader $dns, bool $failing = false): bool
    {
        $accepted = $this->file($dns !== null);

        if ($dns !== null) {
            $this->runQueuedSnapshot($dns, $failing);
        }

        return $accepted;
    }

    /** $count tickets of other installations whose zone was read at $when. */
    private function ticketsReadAt(string $when, int $count): void
    {
        $this->installations->register('other' . $count, 'hash', '{}', []);
        $id = $this->installations->findByInstallationId('other' . $count)['id'] ?? null;
        $this->assertNotNull($id);
        $category = TicketCategory::tryFromValue(TicketCategory::OTHER);
        $this->assertNotNull($category);
        for ($i = 0; $i < $count; $i++) {
            $reference = $this->tickets->create((int) $id, $category, 'x', 'a@example.be', null, null);
            $this->tickets->recordDnsSnapshot(
                $reference,
                DnsRecordReader::notRead('autre.example.be', new \DateTimeImmutable()),
                new \DateTimeImmutable($when)
            );
        }
    }

    /** The request half: store the ticket, queue the read, answer. */
    private function file(bool $withScheduler): bool
    {
        $service = new TicketIntakeService(
            $this->installations,
            $this->tickets,
            new JournalService(new JournalRepository($this->pdo)),
            SupportDashboardTestHelper::intakeGuard($this->pdo),
            null,
            $withScheduler ? new SchedulerService(new SchedulerRepository($this->pdo)) : null
        );

        return $service->receive(
            (string) json_encode([
                'installation_id' => self::INSTALLATION_ID,
                'category' => 'desk_import',
                'description' => 'Mon import Desk ne passe plus depuis hier.',
                'contact_email' => 'chef@unite.be',
            ]),
            'Bearer ' . self::SECRET,
            '203.0.113.1',
            true
        )->accepted;
    }

    /** @param array<string, mixed> $payload */
    private function runHandler(array $payload, DnsRecordReader $dns): void
    {
        (new SnapshotTicketDnsHandler($dns))->handle($payload, $this->taskContext());
    }

    /**
     * The scheduler half: run every queued snapshot the way a cron pass
     * would, with a reader that answers from a script.
     */
    private function runQueuedSnapshot(DnsRecordReader $dns, bool $failing = false): int
    {
        $handler = $failing ? new FailingSnapshotHandler($dns) : new SnapshotTicketDnsHandler($dns);
        $ran = 0;

        foreach ($this->queuedSnapshots() as $payload) {
            $handler->handle($payload, $this->taskContext());
            $ran++;
        }

        return $ran;
    }

    /**
     * What the intake put in the queue, decoded.
     *
     * @return array<int, array<string, mixed>>
     */
    private function queuedSnapshots(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT payload FROM scheduled_actions WHERE module_id = ? AND task_key = ? ORDER BY id ASC'
        );
        $stmt->execute(['support_dashboard', SnapshotTicketDnsHandler::TASK_KEY]);

        return array_map(
            static function (mixed $payload): array {
                $decoded = json_decode((string) $payload, true);

                return is_array($decoded) ? $decoded : [];
            },
            $stmt->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    private function taskContext(): TaskContext
    {
        $storagePath = sys_get_temp_dir() . '/ticket_dns_' . uniqid();
        @mkdir($storagePath . '/keys', 0o777, true);

        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);

        return new TaskContext(
            $connection,
            $this->encryption,
            new MailService(
                'local',
                'unite@exemple.be',
                'Unité',
                'EX',
                new DkimManager($storagePath . '/keys'),
                's1'
            ),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            $storagePath
        );
    }

    private function registerInstallation(?string $instanceUrl): void
    {
        $this->installations->register(
            self::INSTALLATION_ID,
            password_hash(self::SECRET, PASSWORD_DEFAULT),
            '{}',
            StatisticsIntakeService::denormalize(array_filter([
                'statistics_schema_version' => 1,
                'instance_url' => $instanceUrl,
            ], static fn(mixed $value): bool => $value !== null))
        );
    }

    private function storedReference(): string
    {
        $stmt = $this->pdo->prepare('SELECT reference FROM support_tickets ORDER BY id ASC LIMIT 1');
        $stmt->execute();

        return (string) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private function storedSnapshot(): array
    {
        $ticket = $this->tickets->find((int) $this->pdo->query('SELECT id FROM support_tickets ORDER BY id LIMIT 1')->fetchColumn());
        $snapshot = $ticket['dns_snapshot'] ?? null;
        $this->assertIsArray($snapshot, 'the ticket must carry the zone it arrived with');

        return $snapshot;
    }

    /**
     * One column of the single ticket these tests create.
     *
     * The statement is chosen from a fixed map rather than built from
     * `$name`: PDO cannot bind an identifier, so a column name reaching
     * SQL is always concatenation, and this repository's rule against it
     * does not carve out an exception for a caller that happens to pass a
     * literal today (AGENTS.md § Database).
     */
    private function column(string $name): mixed
    {
        $statements = [
            'dns_read_at' => 'SELECT dns_read_at FROM support_tickets ORDER BY id LIMIT 1',
            'dns_snapshot_encrypted' => 'SELECT dns_snapshot_encrypted FROM support_tickets ORDER BY id LIMIT 1',
        ];

        $statement = $statements[$name] ?? null;
        $this->assertNotNull($statement, 'unknown column ' . $name);

        $stmt = $this->pdo->prepare($statement);
        $stmt->execute();
        $value = $stmt->fetchColumn();

        return $value === false ? null : $value;
    }

    private function countTickets(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM support_tickets')->fetchColumn();
    }

    /**
     * @return string[]
     */
    private function journalTypes(): array
    {
        return array_map(
            'strval',
            $this->pdo->query(
                "SELECT event_type FROM event_log WHERE category = 'support_dashboard' ORDER BY id ASC"
            )->fetchAll(\PDO::FETCH_COLUMN)
        );
    }
}

/**
 * A ticket repository that files a ticket and then refuses to write
 * anything else — the database that goes away between the insert and the
 * update, which is the one class of failure the snapshot's catch is for.
 */
final class BrokenTicketRepository extends SupportTicketRepository
{
    public function recordDnsSnapshot(string $reference, array $snapshot, ?\DateTimeImmutable $readAt): void
    {
        throw new \RuntimeException('the database went away');
    }
}

/** The pass, against a database that went away between read and write. */
final class FailingSnapshotHandler extends SnapshotTicketDnsHandler
{
    protected function tickets(\PDO $pdo, TaskContext $context): SupportTicketRepository
    {
        return new BrokenTicketRepository($pdo, $context->encryption);
    }
}
