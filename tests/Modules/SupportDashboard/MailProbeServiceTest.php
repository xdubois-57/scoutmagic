<?php

declare(strict_types=1);

namespace Tests\Modules\SupportDashboard;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\InboundMailInterface;
use Modules\SupportDashboard\Mail\SupportMessageConsumer;
use Modules\SupportDashboard\Repository\SupportInstallationRepository;
use Modules\SupportDashboard\Repository\SupportMailProbeRepository;
use Modules\SupportDashboard\Repository\SupportReportRateLimitRepository;
use Modules\SupportDashboard\Service\MailProbeService;
use Modules\SupportDashboard\Service\StatisticsIntakeService;
use Modules\SupportDashboard\Service\SupportIntakeGuard;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The receiver side of the diagnostic mail probes (roadmap IT-27).
 *
 * Three properties are the whole of it: nobody who cannot prove they are
 * an installation gets this receiver's mailbox addresses; a key is only
 * claimable once and only while it is valid; and « jamais reçue » is a
 * recorded state rather than a silence.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MailProbeServiceTest extends TestCase
{
    private \PDO $pdo;
    private SupportInstallationRepository $installations;
    private SupportMailProbeRepository $probes;
    private const CLIENT_IP = '203.0.113.9';

    private string $secret = 'a-secret-nobody-else-holds';

    protected function setUp(): void
    {
        SupportDashboardTestHelper::ensureAutoloadable();
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        SupportDashboardTestHelper::createTables($this->pdo);

        $this->installations = new SupportInstallationRepository($this->pdo);
        $this->probes = new SupportMailProbeRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );

        $this->installations->register(
            'unite-de-test',
            password_hash($this->secret, PASSWORD_DEFAULT),
            '{}',
            []
        );
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function refusalProvider(): array
    {
        return [
            'no bearer at all' => ['unite-de-test', '', true],
            'a bearer that is not the secret' => ['unite-de-test', 'Bearer pas-le-bon', true],
            'an installation nobody registered' => ['inconnue', 'Bearer a-secret-nobody-else-holds', true],
            'no installation named' => ['', 'Bearer a-secret-nobody-else-holds', true],
            'the whole call in cleartext' => ['unite-de-test', 'Bearer a-secret-nobody-else-holds', false],
        ];
    }

    /**
     * The answer is a list of this receiver's own mailbox addresses. An
     * open route here would hand them to anybody who asked, and every
     * refusal has to look the same so a caller cannot learn which
     * installation ids exist by watching which one comes back.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusalProvider')]
    public function testNobodyGetsTheAddressesWithoutProvingWhoTheyAre(
        string $installationId,
        string $header,
        bool $secure
    ): void {
        $answer = $this->service(['support@scoutmagic.be'])
            ->issueFor($installationId, $header, $secure, $this->now(), self::CLIENT_IP);

        $this->assertSame(['status' => MailProbeService::STATUS_REJECTED], $answer);
        $this->assertSame(0, $this->probeCount());
    }

    public function testAnAuthenticatedCallerGetsAKeyAndOneRowPerMailbox(): void
    {
        $answer = $this->service(['support@scoutmagic.be', 'contact@scoutmagic.be'])
            ->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $this->assertSame(MailProbeService::STATUS_ISSUED, $answer['status']);
        $this->assertMatchesRegularExpression('/^SMP-[A-Z0-9]{10}$/', (string) $answer['correlation_key']);
        $this->assertSame(['support@scoutmagic.be', 'contact@scoutmagic.be'], $answer['addresses']);
        $this->assertSame(2, $this->probeCount());
    }

    /**
     * The reversal, pinned on the receiving side.
     *
     * This receiver held each installation to one run an hour, and the
     * cost of that was the case the probe exists for: a unit reports
     * « mes e-mails ne partent pas » and the probe that would answer them
     * is refused for being the second one that afternoon. A ticket now
     * always carries a probe, so a limit that silently drops the evidence
     * attached to a bug report buys one message and loses the diagnosis.
     *
     * The bearer identity is what remains as a guard, and it is the one
     * that matters: this route answers with this receiver's own mailbox
     * addresses, and a caller has to prove which installation it is
     * before it hears any of them.
     */
    public function testASecondRunMinutesLaterIsIssuedToo(): void
    {
        $service = $this->service(['support@scoutmagic.be']);
        $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $answer = $service->issueFor(
            'unite-de-test',
            'Bearer ' . $this->secret,
            true,
            $this->now()->modify('+2 minutes'),
            self::CLIENT_IP
        );

        $this->assertSame(MailProbeService::STATUS_ISSUED, $answer['status']);
        // A second key, and a second row: two runs, not one repeated.
        $this->assertSame(2, $this->probeCount());
    }

    /**
     * And an unauthenticated caller is still refused, whatever the
     * cadence: removing the hourly cap removed a limit, not the identity
     * check that stands between a stranger and this receiver's mailbox
     * addresses.
     */
    public function testTheIdentityCheckSurvivesTheRemovalOfTheCap(): void
    {
        $service = $this->service(['support@scoutmagic.be']);

        $answer = $service->issueFor('unite-de-test', 'Bearer mauvais-secret', true, $this->now(), self::CLIENT_IP);

        $this->assertSame(['status' => MailProbeService::STATUS_REJECTED], $answer);
        $this->assertSame(0, $this->probeCount());
    }

    /**
     * With `inbound_mail` absent — or configured with no mailbox — the
     * whole feature answers « aucune boîte », which is the truth and not
     * an error.
     */
    public function testAReceiverWithNoMailboxAnswersPlainlyAndWritesNothing(): void
    {
        $answer = $this->service([])
            ->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $this->assertSame(MailProbeService::STATUS_UNAVAILABLE, $answer['status']);
        $this->assertSame([], $answer['addresses']);
        $this->assertSame(0, $this->probeCount());
    }

    public function testWithoutInboundMailThereIsNothingToProbe(): void
    {
        $service = new MailProbeService(
            $this->probes,
            $this->installations,
            new JournalService(new JournalRepository($this->pdo)),
            null,
            SupportDashboardTestHelper::intakeGuard($this->pdo)
        );

        $this->assertSame([], $service->probeAddresses());
        $this->assertSame(
            MailProbeService::STATUS_UNAVAILABLE,
            $service->issueFor(
                'unite-de-test',
                'Bearer ' . $this->secret,
                true,
                $this->now(),
                self::CLIENT_IP
            )['status']
        );
    }

    /**
     * The one pitfall of the mechanism, from the receiving end: the key
     * is matched wherever it sits, because `Core\Mail\MailService`
     * prefixes every subject it sends.
     */
    public function testTheKeyIsFoundBehindTheSubjectPrefix(): void
    {
        $this->assertSame('SMP-ABCDEFGHJK', MailProbeService::keyIn('[Unité test] Sonde de diagnostic SMP-ABCDEFGHJK'));
        $this->assertSame('SMP-ABCDEFGHJK', MailProbeService::keyIn('Re: [Unité] Fwd: SMP-ABCDEFGHJK (auto)'));
        $this->assertNull(MailProbeService::keyIn('[Unité test] Une question de parent'));
        $this->assertNull(MailProbeService::keyIn('SMP-trop-court'));
    }

    public function testAnArrivingMessageIsAttachedToTheProbeItAnswers(): void
    {
        $service = $this->service(['support@scoutmagic.be']);
        $issued = $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);
        $key = (string) $issued['correlation_key'];

        $claimed = $service->claim(
            '[Unité test] Sonde de diagnostic ' . $key,
            "Received: from mx.example.be by mail.scoutmagic.be\r\n"
                . "Authentication-Results: mail.scoutmagic.be; spf=pass; dkim=pass; dmarc=fail\r\n",
            $this->now()->modify('+90 seconds'),
            $this->now()->modify('+90 seconds')
        );

        $this->assertTrue($claimed);

        $results = $service->resultsFor($this->installationRowId());
        $this->assertCount(1, $results);
        $this->assertNotNull($results[0]['received_at']);
        $this->assertSame(90, $results[0]['delay_seconds']);
        $this->assertSame('pass', $results[0]['authentication']['spf']);
        $this->assertSame('pass', $results[0]['authentication']['dkim']);
        $this->assertSame('fail', $results[0]['authentication']['dmarc']);
        $this->assertCount(1, $results[0]['authentication']['relays']);
    }

    public function testAProbeIsAttributedToTheAddressItWasSentTo(): void
    {
        // One key, two boxes, and only the second copy arrives. The first
        // pending row used to take it, so box A read « reçue » with box
        // B's headers while B stayed « jamais reçue » — the opposite of
        // the diagnosis.
        $service = $this->service(['a@scoutmagic.be', 'b@scoutmagic.be']);
        $issued = $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);
        $key = (string) $issued['correlation_key'];

        $claimed = $service->claim(
            '[Unité test] Sonde de diagnostic ' . $key,
            "Received: from mx.example.be by mail.scoutmagic.be\r\n",
            $this->now()->modify('+90 seconds'),
            $this->now()->modify('+90 seconds'),
            ['B@scoutmagic.be']
        );

        $this->assertTrue($claimed);

        $byAddress = [];
        foreach ($service->resultsFor($this->installationRowId()) as $result) {
            $byAddress[$result['mailbox_address']] = $result['received_at'];
        }
        $this->assertNotNull($byAddress['b@scoutmagic.be']);
        $this->assertNull($byAddress['a@scoutmagic.be']);
    }

    /**
     * A reading is not evidence. « SPF non renseigné » is a claim about
     * what a server wrote down, and the only way to tell a right reading
     * from a wrong one is to look at what was written — which is exactly
     * how « les trois absents » turned out to be an IMAP client that
     * passed no header block at all.
     */
    public function testTheHeaderBlockIsKeptBesideTheReadingItProduced(): void
    {
        $service = $this->service(['support@scoutmagic.be']);
        $issued = $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);
        $headers = "Received: from mx.example.be by mail.scoutmagic.be\r\n"
            . "Authentication-Results: mail.scoutmagic.be; spf=pass\r\n";

        $service->claim(
            '[Unité test] Sonde de diagnostic ' . (string) $issued['correlation_key'],
            $headers,
            $this->now(),
            $this->now()
        );

        $this->assertSame($headers, $service->resultsFor($this->installationRowId())[0]['raw_headers']);
    }

    /**
     * The block carries hosts and IP addresses, like the parsed chain it
     * is read from, and it is stored the same way.
     */
    public function testTheHeaderBlockNeverSitsInTheTableInCleartext(): void
    {
        $service = $this->service(['support@scoutmagic.be']);
        $issued = $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $service->claim(
            '[Unité test] Sonde de diagnostic ' . (string) $issued['correlation_key'],
            "Received: from mx.example.be [198.51.100.7]\r\n",
            $this->now(),
            $this->now()
        );

        $stored = (string) $this->pdo->query('SELECT raw_headers_encrypted FROM support_mail_probes')->fetchColumn();
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('198.51.100.7', $stored);
    }

    /**
     * A client that supplies none is a complete answer, and a different
     * one from « pas encore reçue » — the page has to be able to say so.
     */
    public function testAProbeReceivedWithNoHeadersAtAllKeepsNone(): void
    {
        $service = $this->service(['support@scoutmagic.be']);
        $issued = $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $service->claim(
            '[Unité test] Sonde de diagnostic ' . (string) $issued['correlation_key'],
            null,
            $this->now(),
            $this->now()
        );

        $result = $service->resultsFor($this->installationRowId())[0];
        $this->assertNotNull($result['received_at']);
        $this->assertNull($result['raw_headers']);
    }

    /**
     * A probe nobody ever answered stays a row saying so — which is the
     * whole reason a key is issued per address rather than counted.
     */
    public function testAProbeNobodyAnsweredStaysUnreceived(): void
    {
        $service = $this->service(['support@scoutmagic.be']);
        $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $results = $service->resultsFor($this->installationRowId());

        $this->assertCount(1, $results);
        $this->assertNull($results[0]['received_at']);
        $this->assertNull($results[0]['delay_seconds']);
        $this->assertNull($results[0]['authentication']);
    }

    /**
     * Past its expiry a key is a key this receiver has stopped waiting
     * for: a message carrying it is somebody else's mail now.
     */
    public function testAnExpiredKeyIsNoLongerClaimable(): void
    {
        $service = $this->service(['support@scoutmagic.be']);
        $issued = $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);
        $key = (string) $issued['correlation_key'];

        $tooLate = $this->now()->modify('+' . (MailProbeService::VALIDITY_HOURS + 1) . ' hours');

        $this->assertFalse($service->claim('[Unité] ' . $key, null, $tooLate, $tooLate));
        $this->assertNull($service->resultsFor($this->installationRowId())[0]['received_at']);

        // And the purge is what finally removes it.
        $this->assertSame(1, $this->probes->deleteExpired($tooLate));
        $this->assertSame(0, $this->probeCount());
    }

    public function testAKeyThisReceiverNeverIssuedIsNotClaimed(): void
    {
        $service = $this->service(['support@scoutmagic.be']);
        $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $this->assertFalse($service->claim('[Unité] SMP-ZZZZZZZZZZ', null, $this->now(), $this->now()));
    }

    /**
     * The consumer wants the headers — that is the diagnosis — and
     * refuses the body, which is nothing anybody needs to keep.
     */
    public function testTheConsumerWantsHeadersAndRefusesTheBody(): void
    {
        $consumer = new SupportMessageConsumer($this->service(['support@scoutmagic.be']));

        $this->assertTrue($consumer->wantsRawHeaders());
        $this->assertFalse($consumer->wantsBody());
        $this->assertFalse($consumer->canRead('SMP-ABCDEFGHJK', [], 'superadmin'));
    }

    /**
     * Issue #1479: the delay is read through the consumer, from a message
     * sent at T and picked up at T + 40 minutes — the greylist the probe
     * exists to reveal. Measured against the sender's `Date:` header it
     * came out at about a second, whatever the message went through.
     */
    public function testAMessageHeldFortyMinutesIsReportedAsFortyMinutes(): void
    {
        $service = $this->service(['support@scoutmagic.be']);
        $issued = $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);
        $sentAt = $this->now()->modify('+1 second');
        $pickedUpAt = $this->now()->modify('+40 minutes');

        $consumer = new SupportMessageConsumer($service, static fn (): \DateTimeImmutable => $pickedUpAt);
        $result = $consumer->analyze($this->candidate(
            '[Unité test] Sonde de diagnostic ' . (string) $issued['correlation_key'],
            $sentAt
        ));

        $this->assertFalse($result->isEmpty(), 'the probe was claimed');
        $probe = $service->resultsFor($this->installationRowId())[0];
        $this->assertSame(40 * 60, $probe['delay_seconds']);
        $this->assertSame($pickedUpAt->format('Y-m-d H:i:s'), $probe['received_at']);
    }

    public function testTheSendersDateDoesNotMoveTheRecordedDelay(): void
    {
        $service = $this->service(['support@scoutmagic.be']);
        $issued = $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);
        $pickedUpAt = $this->now()->modify('+5 minutes');
        $consumer = new SupportMessageConsumer($service, static fn (): \DateTimeImmutable => $pickedUpAt);

        // A sender whose clock is hours off, or who writes no sensible
        // date at all: the pickup instant is the only one that counts.
        $consumer->analyze($this->candidate(
            '[Unité test] Sonde de diagnostic ' . (string) $issued['correlation_key'],
            $this->now()->modify('-3 hours')
        ));

        $this->assertSame(300, $service->resultsFor($this->installationRowId())[0]['delay_seconds']);
    }

    private function candidate(string $subject, \DateTimeImmutable $sentAt): CandidateMessage
    {
        return new CandidateMessage(
            1,
            $subject,
            'sender@unite.be',
            null,
            '<probe@unite.be>',
            null,
            [],
            ['support@scoutmagic.be'],
            $sentAt,
            '',
            ''
        );
    }

    public function testTheJournalEntryCountsTheMailboxesAndNamesNoneOfThem(): void
    {
        $this->service(['support@scoutmagic.be', 'contact@scoutmagic.be'])
            ->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $row = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE event_type = 'support_mail_probe_issued'"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertStringContainsString('"mailboxes":2', (string) $row['context']);
        $this->assertStringNotContainsString('support@scoutmagic.be', (string) $row['context']);
    }

    /**
     * SECURITY.md §5: the address and the relay chain are written and
     * read only by the repository, so nothing readable sits in the table.
     */
    public function testTheAddressNeverSitsInTheTableInCleartext(): void
    {
        $this->service(['support@scoutmagic.be'])
            ->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $stored = (string) $this->pdo->query('SELECT mailbox_address_encrypted FROM support_mail_probes')->fetchColumn();

        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('support@scoutmagic.be', $stored);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-03-04 10:00:00');
    }

    private function probeCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM support_mail_probes')->fetchColumn();
    }

    private function installationRowId(): int
    {
        return (int) $this->pdo->query("SELECT id FROM support_installations WHERE installation_id = 'unite-de-test'")
            ->fetchColumn();
    }

    /**
     * @param list<string> $addresses
     */
    // ── Established installations only (issue #1113) ────────────────────

    /**
     * The ticket route registers an unknown id on its first call, so a
     * correct secret proves only that the caller chose it a moment ago.
     * Such an installation hears none of the addresses — with the same
     * refusal as a wrong secret, so it cannot tell the two apart.
     */
    public function testAnInstallationAFirstTicketRegisteredGetsNoAddresses(): void
    {
        $this->installations->register(
            'inscrite-par-ticket',
            password_hash($this->secret, PASSWORD_DEFAULT),
            '',
            [],
            false,
            false
        );

        $answer = $this->service(['support@scoutmagic.be'])
            ->issueFor('inscrite-par-ticket', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $this->assertSame(['status' => MailProbeService::STATUS_REJECTED], $answer);
        $this->assertSame(0, $this->probeCount());
    }

    /** Validated by a superadmin, the same installation is answered. */
    public function testOnceEstablishedTheSameInstallationIsAnswered(): void
    {
        $rowId = $this->installations->register(
            'inscrite-par-ticket',
            password_hash($this->secret, PASSWORD_DEFAULT),
            '',
            [],
            false,
            false
        );
        $this->assertTrue($this->installations->markEstablished($rowId));

        $answer = $this->service(['support@scoutmagic.be'])
            ->issueFor('inscrite-par-ticket', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $this->assertSame(MailProbeService::STATUS_ISSUED, $answer['status']);
    }

    /**
     * A usage report on the statistics route establishes it too — but a
     * report carried inside a ticket, the very call that created the row,
     * does not.
     */
    public function testAReportOnTheStatisticsRouteEstablishesItAndOneInsideATicketDoesNot(): void
    {
        $rowId = $this->installations->register(
            'inscrite-par-ticket',
            password_hash($this->secret, PASSWORD_DEFAULT),
            '',
            [],
            false,
            false
        );

        // What the ticket intake does with a report it carries.
        $this->installations->recordReport($rowId, '{}', []);
        $this->assertFalse((bool) ($this->installations->findById($rowId)['established'] ?? true));

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $statistics = new StatisticsIntakeService(
            $this->installations,
            new SupportReportRateLimitRepository($this->pdo),
            $encryption,
            new JournalService(new JournalRepository($this->pdo))
        );
        $result = $statistics->receive(
            (string) json_encode(['installation_id' => 'inscrite-par-ticket', 'statistics_schema_version' => 1]),
            'Bearer ' . $this->secret,
            self::CLIENT_IP,
            true
        );

        $this->assertTrue($result->accepted);
        $this->assertTrue((bool) ($this->installations->findById($rowId)['established'] ?? false));
    }

    /**
     * Counted with the ticket and archive routes, before any
     * password_verify(): an address that spent its window hears nothing.
     */
    public function testPastTheAddressLimitEvenAnEstablishedInstallationIsRefused(): void
    {
        $guard = SupportDashboardTestHelper::intakeGuard($this->pdo);
        for ($i = 0; $i < SupportIntakeGuard::REQUESTS_PER_ADDRESS; $i++) {
            $guard->admitRequest(self::CLIENT_IP);
        }

        $answer = $this->service(['support@scoutmagic.be'])
            ->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $this->assertSame(['status' => MailProbeService::STATUS_REJECTED], $answer);
    }

    /**
     * Built without the limits — as the inbound-mail consumer builds it,
     * to claim probes — the service issues nothing at all rather than
     * answer without them.
     */
    public function testWithoutTheLimitsNothingIsIssued(): void
    {
        $service = new MailProbeService(
            $this->probes,
            $this->installations,
            new JournalService(new JournalRepository($this->pdo)),
            new FixedMailboxes(['support@scoutmagic.be'])
        );

        $answer = $service->issueFor('unite-de-test', 'Bearer ' . $this->secret, true, $this->now(), self::CLIENT_IP);

        $this->assertSame(['status' => MailProbeService::STATUS_REJECTED], $answer);
    }

    private function service(array $addresses): MailProbeService
    {
        return new MailProbeService(
            $this->probes,
            $this->installations,
            new JournalService(new JournalRepository($this->pdo)),
            new FixedMailboxes($addresses),
            SupportDashboardTestHelper::intakeGuard($this->pdo)
        );
    }
}

/**
 * An `inbound_mail` that relays exactly the boxes the test named.
 */
final class FixedMailboxes implements InboundMailInterface
{
    use \Tests\Modules\InboundMail\InertInboundMail;

    /**
     * @param list<string> $addresses
     */
    public function __construct(private array $addresses)
    {
    }

    /**
     * @return list<string>
     */
    public function probeAddressesFor(string $consumerId): array
    {
        return $consumerId === SupportMessageConsumer::CONSUMER_ID ? $this->addresses : [];
    }
}
