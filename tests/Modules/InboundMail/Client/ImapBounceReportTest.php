<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Client;

use Core\Mail\Feedback\Bounce\BounceConsumer;
use Core\Mail\Feedback\Bounce\BounceService;
use Core\Mail\Feedback\Bounce\BounceStateRepository;
use Core\Mail\Feedback\Bounce\SendMarker;
use Core\Mail\Probe\MailProbeRepository;
use Core\Security\EncryptionService;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Client\FetchedMessage;
use Modules\InboundMail\Client\ImapMailboxClient;
use Modules\InboundMail\Mailbox\Mailbox;
use Modules\InboundMail\Mailbox\MailboxCredentials;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Mailbox\SyncState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * A bounce read by the real IMAP client, through to the consumer (#2141):
 * the library files the report and the returned headers as attachments, and
 * the consumer reads the text. A test through `FakeMailboxClient` cannot see
 * that.
 *
 * @group database
 */
#[Group('database')]
class ImapBounceReportTest extends TestCase
{
    private BounceStateRepository $states;
    private BounceConsumer $consumer;
    private string $marker;

    protected function setUp(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->states = new BounceStateRepository($pdo, $encryption);
        $this->consumer = new BounceConsumer(
            new BounceService($this->states),
            new MailProbeRepository($pdo, $encryption)
        );
        $this->marker = SendMarker::mint($encryption, 'parent@exemple.be', new \DateTimeImmutable('-1 hour'));
        DatabaseTestHelper::markAddressOnFile($pdo, 'parent@exemple.be');
        $this->states->recordSend('parent@exemple.be', new \DateTimeImmutable('-1 hour'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function returnedForms(): array
    {
        return [
            'whole message returned' => ['message/rfc822'],
            'headers only' => ['text/rfc822-headers'],
        ];
    }

    #[DataProvider('returnedForms')]
    public function testTheReportAndTheReturnedHeadersReachTheConsumer(string $returnedType): void
    {
        $fetched = $this->fetch($this->report($returnedType));

        $this->assertStringContainsString('Final-Recipient: rfc822; parent@exemple.be', $fetched->bodyText);
        $this->assertStringContainsString('X-ScoutMagic-Send: ' . $this->marker, $fetched->bodyText);
        $this->assertStringNotContainsString('Le contenu rendu', $fetched->bodyText);

        $this->consumer->analyze(new CandidateMessage(
            mailboxId: 1,
            subject: $fetched->subject,
            fromEmail: $fetched->fromEmail,
            fromName: null,
            messageId: $fetched->messageId,
            inReplyTo: null,
            references: [],
            toEmails: $fetched->toEmails,
            sentAt: $fetched->sentAt,
            bodyText: $fetched->bodyText,
            bodyHtml: ''
        ));

        $this->assertSame(1, $this->states->find('parent@exemple.be')?->failures);
    }

    public function testAForwardedMessageKeepsItsAttachmentOutOfTheText(): void
    {
        $fetched = $this->fetch(str_replace(
            'multipart/report; report-type=delivery-status',
            'multipart/mixed',
            $this->report('message/rfc822')
        ));

        $this->assertStringNotContainsString('X-ScoutMagic-Send', $fetched->bodyText);
    }

    private function report(string $returnedType): string
    {
        return "From: MAILER-DAEMON@exemple.be\r\n"
            . "To: info@unite.be\r\n"
            . "Subject: Undelivered Mail Returned to Sender\r\n"
            . "Message-ID: <bounce-1@exemple.be>\r\n"
            . "Content-Type: multipart/report; report-type=delivery-status;\r\n boundary=\"XYZ\"\r\n"
            . "\r\n"
            . "--XYZ\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nDelivery failed.\r\n\r\n"
            . "--XYZ\r\nContent-Type: message/delivery-status\r\n\r\n"
            . "Reporting-MTA: dns; mail.exemple.be\r\n\r\n"
            . "Final-Recipient: rfc822; parent@exemple.be\r\nAction: failed\r\nStatus: 5.1.1\r\n\r\n"
            . "--XYZ\r\nContent-Type: {$returnedType}\r\n\r\n"
            . "From: info@unite.be\r\nTo: parent@exemple.be\r\nSubject: Samedi\r\n"
            . "X-ScoutMagic-Send: {$this->marker}\r\n\r\n"
            . ($returnedType === 'message/rfc822' ? "Le contenu rendu\r\n" : '')
            . "--XYZ--\r\n";
    }

    private function fetch(string $raw): FetchedMessage
    {
        $server = new ScriptedImapServer();
        $server->folders = ['INBOX' => [1 => $raw]];
        $client = new ImapMailboxClient(new ScriptedImapManager($server));
        $client->connect(
            new Mailbox(1, ProviderType::IMAP, 'imap.example.be', 993, 'ssl', 'info@unite.be', ['INBOX'], true, SyncState::OK),
            new MailboxCredentials('info@unite.be', 'secret')
        );

        return $client->fetchUids('INBOX', [1])[0];
    }
}
