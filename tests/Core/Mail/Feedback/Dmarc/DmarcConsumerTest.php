<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Feedback\Dmarc;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\Feedback\Dmarc\BoundedArchive;
use Core\Mail\Feedback\Dmarc\DmarcConsumer;
use Core\Mail\Feedback\Dmarc\DmarcReportParser;
use Core\Mail\Feedback\Dmarc\DmarcReportRepository;
use Core\Mail\MailIdentity;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\MessagePayload;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

#[Group('database')]
class DmarcConsumerTest extends TestCase
{
    private \PDO $pdo;
    private DmarcConsumer $consumer;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->consumer = $this->consumerSendingFrom('info@unite.be');
    }

    private function consumerSendingFrom(string $address): DmarcConsumer
    {
        return new DmarcConsumer(
            new DmarcReportParser(),
            new DmarcReportRepository($this->pdo),
            new BoundedArchive(),
            new MailIdentity($address),
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function scalar(string $sql): int
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }

    private function receive(string $xml, bool $senderVerified = false, string $from = 'noreply@google.com'): void
    {
        $this->consumer->analyzePayloads(
            $this->candidate($senderVerified, $from),
            [$this->payload($xml, 'application/xml')]
        );
    }

    /** One report of `$lines` distinct sending servers. */
    private static function xmlWithLines(string $reportId, int $lines): string
    {
        $records = '';
        for ($i = 0; $i < $lines; $i++) {
            $records .= '<record><row><source_ip>10.0.' . intdiv($i, 256) . '.' . ($i % 256)
                . '</source_ip><count>1</count></row></record>';
        }

        return (string) preg_replace('#<record>.*</record>#s', $records, self::xml($reportId));
    }

    /**
     * Anybody can post a report, about any domain (issue #1920): one that is
     * not about this site's is not recorded, and a stranger insisting does
     * not fill the journal either.
     */
    public function testAReportAboutAnotherDomainIsIgnoredAndJournaledOnceADay(): void
    {
        foreach (['r-1', 'r-2', 'r-3'] as $id) {
            $this->receive(str_replace('unite.be', 'autre-unite.be', self::xml($id)));
        }

        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM mail_dmarc_reports'));
        $this->assertSame(
            1,
            $this->scalar("SELECT COUNT(*) FROM event_log WHERE event_type = 'mail_dmarc_report_foreign'")
        );
    }

    /** `mail.unite.be` with no policy of its own is judged, and reported, under `unite.be`. */
    public function testAReportAboutTheParentOfTheSendingDomainIsKept(): void
    {
        $this->consumer = $this->consumerSendingFrom('info@mail.unite.be');

        $this->receive(self::xml());

        $this->assertSame(1, $this->scalar('SELECT COUNT(*) FROM mail_dmarc_reports'));
    }

    public function testASiteWithNoSendingAddressKeepsNothing(): void
    {
        $this->consumer = $this->consumerSendingFrom('');

        $this->receive(self::xml());

        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM mail_dmarc_reports'));
    }

    public function testOneReportWritesNoMoreThanItsCeiling(): void
    {
        $this->receive(self::xmlWithLines('r-1', DmarcReportParser::MAX_RECORDS + 50), true);

        $this->assertSame(
            DmarcReportParser::MAX_RECORDS,
            $this->scalar('SELECT COUNT(*) FROM mail_dmarc_sources')
        );
    }

    /**
     * A stranger's share is spent, and the providers' own is untouched:
     * otherwise filling the day would have the genuine reports refused.
     */
    public function testUnverifiedStrangersCannotUseUpTheShareOfTheReporters(): void
    {
        $this->receive(self::xmlWithLines('r-1', DmarcConsumer::DAILY_LINES_PER_SENDER));
        $this->receive(self::xml('r-2'));
        $this->receive(self::xml('r-3'));

        $this->assertSame(1, $this->scalar('SELECT COUNT(*) FROM mail_dmarc_reports'));
        $this->assertSame(
            1,
            $this->scalar("SELECT COUNT(*) FROM event_log WHERE event_type = 'mail_dmarc_report_over_quota'")
        );

        $this->receive(self::xml('r-4'), true);

        $this->assertSame(2, $this->scalar('SELECT COUNT(*) FROM mail_dmarc_reports'));
    }

    /**
     * **Nor can a verified one.** An ordinary authenticated mailbox is
     * verified too, and whoever owns a domain owns its subdomains.
     */
    public function testAnAuthenticatedStrangerOnlyUsesUpTheirOwnDomainsShare(): void
    {
        $this->receive(self::xmlWithLines('r-1', DmarcConsumer::DAILY_LINES_PER_SENDER), true, 'x@a.pirate.example');
        $this->receive(self::xml('r-2'), true, 'x@b.pirate.example');
        $this->assertSame(1, $this->scalar('SELECT COUNT(*) FROM mail_dmarc_reports'));

        $this->receive(self::xml('r-3'), true);

        $this->assertSame(2, $this->scalar('SELECT COUNT(*) FROM mail_dmarc_reports'));
    }

    public function testTheTableStaysBoundedHoweverManyDomainsWrite(): void
    {
        $full = intdiv(DmarcConsumer::DAILY_LINES_TOTAL, DmarcConsumer::DAILY_LINES_PER_SENDER);
        for ($i = 0; $i <= $full; $i++) {
            $this->receive(
                self::xmlWithLines("r-$i", DmarcConsumer::DAILY_LINES_PER_SENDER),
                true,
                "x@pirate-$i.example"
            );
        }

        $this->assertSame($full, $this->scalar('SELECT COUNT(*) FROM mail_dmarc_reports'));
    }

    public function testTheReportRemembersWhereItWasProvenToComeFrom(): void
    {
        $this->receive(self::xml('r-1'));
        $this->receive(self::xml('r-2'), true, 'noreply@mail.google.com');

        $reports = (new DmarcReportRepository($this->pdo))->reportsSince(new \DateTimeImmutable('2026-01-01'));

        $domains = array_column($reports, 'sender_domain');
        sort($domains);
        $this->assertSame(['', 'google.com'], $domains);
    }

    private static function xml(string $reportId = 'r-1'): string
    {
        return <<<XML
        <?xml version="1.0" encoding="UTF-8" ?>
        <feedback>
          <report_metadata><org_name>google.com</org_name><report_id>{$reportId}</report_id>
            <date_range><begin>1789344000</begin><end>1789430400</end></date_range></report_metadata>
          <policy_published><domain>unite.be</domain><p>none</p></policy_published>
          <record><row><source_ip>185.12.80.100</source_ip><count>42</count>
            <policy_evaluated><disposition>none</disposition><dkim>pass</dkim><spf>pass</spf></policy_evaluated>
          </row><identifiers><header_from>unite.be</header_from></identifiers></record>
        </feedback>
        XML;
    }

    private function candidate(
        bool $senderVerified = false,
        string $from = 'noreply-dmarc-support@google.com'
    ): CandidateMessage
    {
        return new CandidateMessage(
            mailboxId: 1,
            subject: 'Report domain: unite.be',
            fromEmail: $from,
            fromName: null,
            messageId: 'r@google.com',
            inReplyTo: null,
            references: [],
            toEmails: ['dmarc@unite.be'],
            sentAt: new \DateTimeImmutable('-1 hour'),
            bodyText: '',
            bodyHtml: '',
            senderVerified: $senderVerified
        );
    }

    private function payload(string $bytes, string $mime): MessagePayload
    {
        return new MessagePayload('report.xml.gz', $mime, $bytes);
    }

    /** The ordinary case, end to end: Google's gzipped report. */
    public function testAGzippedReportIsUnpackedParsedAndRecorded(): void
    {
        $this->consumer->analyzePayloads(
            $this->candidate(),
            [$this->payload((string) gzencode(self::xml()), 'application/gzip')]
        );

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM mail_dmarc_reports')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM mail_dmarc_sources')->fetchColumn());
        $this->assertSame(
            42,
            (int) $this->pdo->query('SELECT message_count FROM mail_dmarc_sources')->fetchColumn()
        );
    }

    /** Some reporters post the XML bare. */
    public function testAnUncompressedReportIsRecordedToo(): void
    {
        $this->consumer->analyzePayloads(
            $this->candidate(),
            [$this->payload(self::xml(), 'application/xml')]
        );

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM mail_dmarc_reports')->fetchColumn());
    }

    /**
     * **The same report read twice is routine**, not exceptional: the sync
     * runs its analysis pass before the Message-ID dedup, so a UIDVALIDITY
     * reset or a message sitting in two watched folders brings it back.
     */
    public function testTheSameReportReadTwiceIsRecordedOnce(): void
    {
        $payload = [$this->payload((string) gzencode(self::xml()), 'application/gzip')];

        $this->consumer->analyzePayloads($this->candidate(), $payload);
        $this->consumer->analyzePayloads($this->candidate(), $payload);

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM mail_dmarc_reports')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM mail_dmarc_sources')->fetchColumn());
    }

    /** Rubbish in the attachment records nothing, and throws nothing. */
    public function testAnUnreadablePayloadRecordsNothing(): void
    {
        $this->consumer->analyzePayloads(
            $this->candidate(),
            [$this->payload('not an archive at all', 'application/gzip')]
        );

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mail_dmarc_reports')->fetchColumn());
    }

    /**
     * **A decompression bomb records nothing and costs nothing**, which is
     * the whole point of reading a stranger's archive through
     * {@see BoundedArchive}.
     */
    public function testADecompressionBombRecordsNothing(): void
    {
        $bomb = (string) gzencode(str_repeat("\0", 40 * 1024 * 1024));

        $this->consumer->analyzePayloads($this->candidate(), [$this->payload($bomb, 'application/gzip')]);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mail_dmarc_reports')->fetchColumn());
    }

    /** It claims no business object — nobody's triage list grows a row. */
    public function testItClaimsNothing(): void
    {
        $result = $this->consumer->analyzePayloads(
            $this->candidate(),
            [$this->payload((string) gzencode(self::xml()), 'application/gzip')]
        );

        $this->assertTrue($result->isEmpty());
        $this->assertTrue($this->consumer->analyze($this->candidate())->isEmpty());
    }

    /**
     * **The ceiling it declares has to be one a real report fits under**,
     * and the types have to be the ones reporters actually send. A
     * consumer that asked for a type nobody posts would be wired,
     * registered, scoped — and silent for ever.
     */
    public function testItAsksForTheTypesReportersActuallySend(): void
    {
        $types = $this->consumer->payloadMimeTypes();

        $this->assertContains('application/gzip', $types, 'Google gzips.');
        $this->assertContains('application/zip', $types, 'several others zip.');
        $this->assertContains('application/xml', $types, 'and a few post it bare.');
        $this->assertGreaterThanOrEqual(1024 * 1024, $this->consumer->maxPayloadBytes());
    }

    public function testItShowsNoMessageToAnybody(): void
    {
        $this->assertSame(0, $this->consumer->triageAudienceCount());
        $this->assertFalse($this->consumer->canRead('anything', [], 'superadmin'));
    }
}
