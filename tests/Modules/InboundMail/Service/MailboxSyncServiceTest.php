<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Service;

use Modules\InboundMail\Mailbox\FolderCursor;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Image\PhotoNormalizer;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\SenderAuthentication;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use Modules\InboundMail\Api\AnalysisResult;
use Modules\InboundMail\Api\AttachmentOmission;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\MessageCandidate;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\MessageConsumerInterface;
use Modules\InboundMail\Api\MessageDirection;
use Modules\InboundMail\Api\UnreadReason;
use Modules\InboundMail\Client\FakeMailboxClient;
use Modules\InboundMail\Client\FetchedMessage;
use Modules\InboundMail\Mime\MimeMessageParser;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\AnalysisResultApplier;
use Modules\InboundMail\Service\AttachmentPolicy;
use Modules\InboundMail\Service\MailboxClientFactory;
use Modules\InboundMail\Service\MailboxErrorFormatter;
use Modules\InboundMail\Service\MailboxSyncService;
use Modules\InboundMail\Service\MessageConsumerRegistry;
use Modules\InboundMail\Service\MessageContentSanitizer;
use Modules\InboundMail\Service\StorageQuotaService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\FakeMessageConsumer;
use Tests\Modules\InboundMail\InboundMailTestHelper;

/**
 * The whole synchronisation path, end to end, with no network (§7.5, §7.6).
 *
 * `FakeMailboxClient` is fed real raw RFC 5322 messages and runs them
 * through the same parser the IMAP path uses, so these tests exercise
 * production code rather than a second implementation written for tests.
 *
 * Every message is kept once within its mailbox, including one nobody
 * claims. A refused attachment must not cost the message around it, and
 * sanitizing a photo must preserve deduplication on the received bytes.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MailboxSyncServiceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private InboundMailboxRepository $mailboxRepository;
    private InboundMessageRepository $messageRepository;
    private MessageConsumerRegistry $registry;
    private FakeMailboxClient $client;
    private MailboxSyncService $service;
    private int $mailboxId;
    private string $storagePath;

    protected function setUp(): void
    {
        $this->pdo = $this->database();
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            InboundMailTestHelper::createTables($this->pdo);
        }
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->mailboxRepository = new InboundMailboxRepository($this->pdo, $this->encryption);
        $this->messageRepository = new InboundMessageRepository($this->pdo, $this->encryption);
        $this->registry = new MessageConsumerRegistry();
        $this->client = new FakeMailboxClient();

        $this->storagePath = sys_get_temp_dir() . '/inbound-mail-test-' . bin2hex(random_bytes(6));
        mkdir($this->storagePath, 0777, true);

        $this->service = $this->createSyncService();

        $this->mailboxId = $this->mailboxRepository->create(
            ProviderType::FAKE,
            'imap.test',
            993,
            'ssl',
            'locations@unite.be',
            'un-mot-de-passe',
            ['INBOX'],
            true
        );
    }

    private function createSyncService(
        ?PhotoNormalizer $normalizer = null,
        ?JournalService $journal = null,
        ?UploadHandler $uploadHandler = null,
        ?int $maxMessageMb = null,
        int $passBudgetSeconds = MailboxSyncService::PASS_BUDGET_SECONDS,
        int $imageBudgetSeconds = MailboxSyncService::IMAGE_BUDGET_SECONDS
    ): MailboxSyncService {
        $factory = new MailboxClientFactory();
        $factory->register(ProviderType::FAKE, $this->client);

        return new MailboxSyncService(
            $this->mailboxRepository,
            $this->messageRepository,
            $this->registry,
            new MessageContentSanitizer(new HtmlSanitizer()),
            new AttachmentPolicy(),
            new MailboxErrorFormatter(),
            $factory,
            new AnalysisResultApplier($this->messageRepository),
            $uploadHandler ?? \Tests\Support\EncryptingUploads::handler(new FileRepository($this->pdo), $this->storagePath),
            photoNormalizer: $normalizer,
            journal: $journal,
            maxMessageMb: $maxMessageMb,
            passBudgetSeconds: $passBudgetSeconds,
            imageBudgetSeconds: $imageBudgetSeconds
        );
    }

    protected function database(): \PDO
    {
        return DatabaseTestHelper::createTestDatabase();
    }

    protected function tearDown(): void
    {
        // A trigger outlives the rows: on the production engine the class
        // keeps its database between tests, emptied but not rebuilt.
        $this->pdo->exec('DROP TRIGGER IF EXISTS refuse_attachment_delete');

        if (is_dir($this->storagePath)) {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storagePath, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($entries as $entry) {
                $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
            @rmdir($this->storagePath);
        }
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function addMessage(
        int $uid,
        string $subject = 'Demande de location',
        string $from = 'jeanne@example.be',
        string $messageId = 'msg-1@example.be',
        string $folder = 'INBOX',
        string $body = 'Bonjour, est-ce libre ?',
        array $extraHeaders = []
    ): void {
        $this->client->addRawMessage($folder, $uid, InboundMailTestHelper::rawMessage([
            'From' => 'Jeanne Martin <' . $from . '>',
            'To' => 'locations@unite.be',
            'Subject' => $subject,
            'Message-ID' => '<' . $messageId . '>',
            'Date' => 'Mon, 12 Jul 2027 09:30:00 +0200',
            'Content-Type' => 'text/plain; charset=UTF-8',
        ] + $extraHeaders, $body));
    }

    /**
     * A consumer that answers whatever the closure says, and records every
     * candidate it was offered.
     *
     * @param \Closure(CandidateMessage): AnalysisResult $decide
     */
    private function consumer(
        \Closure $decide,
        string $id = 'rental'
    ): FakeMessageConsumer {
        return new FakeMessageConsumer(id: $id, onAnalyze: $decide);
    }

    private function claimEverything(string $reference = 'LOC-K7Q2M4'): FakeMessageConsumer
    {
        return $this->consumer(
            static fn(CandidateMessage $m): AnalysisResult => AnalysisResult::linkedTo(
                'rental',
                $reference,
                LinkOrigin::REFERENCE
            )
        );
    }

    private function sync(): \Modules\InboundMail\Service\SyncOutcome
    {
        $mailbox = $this->mailboxRepository->findById($this->mailboxId);
        $this->assertNotNull($mailbox);

        return $this->service->syncMailbox($mailbox, new \DateTimeImmutable('2027-07-12 10:00:00'));
    }

    /**
     * Issue #2065: a body nested past what the parser is given must not stop
     * the pass — it is stored once, as text, and the journal says so.
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testADeeplyNestedMessageIsStoredAsTextAndTheOthersFollow(): void
    {
        $this->registry->register($this->claimEverything());
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $this->addMessage(10, messageId: 'avant@example.be');
        $this->client->addRawMessage('INBOX', 11, InboundMailTestHelper::rawMessage([
            'From' => 'Jeanne Martin <jeanne@example.be>',
            'To' => 'locations@unite.be',
            'Subject' => 'Demande de location',
            'Message-ID' => '<profond@example.be>',
            'Date' => 'Mon, 12 Jul 2027 09:30:00 +0200',
            'Content-Type' => 'text/html; charset=UTF-8',
        ], '<html><body>' . wordwrap(str_repeat('<b> ', 40_000), 70) . 'fond</body></html>'));
        $this->addMessage(12, messageId: 'apres@example.be');

        $this->assertFalse($this->sync()->isFailure());
        $this->assertFalse($this->sync()->isFailure());

        $this->assertSame(3, $this->countMessages());
        $this->assertSame([10, 11, 12], $this->client->fetchedUids['INBOX'], 'each read once');
        $stored = $this->messageRepository->findAnyForAnalysis((int) $this->pdo->query(
            'SELECT id FROM inbound_messages WHERE imap_uid = 11'
        )->fetchColumn());
        $this->assertNotNull($stored);
        $this->assertStringStartsWith(MessageContentSanitizer::SIMPLIFIED_MARK, $stored->bodyHtml);
        $this->assertStringContainsString('fond', $stored->bodyHtml);
        $rows = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE event_type = 'inbound_message_html_simplified'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame(11, json_decode((string) $rows[0]['context'], true)['uid']);
        $this->assertStringNotContainsString('jeanne', $rows[0]['description'] . $rows[0]['context']);
    }

    /** The notice is plain markup anyone can write: the journal asks what arrived, not what reads. */
    public function testASenderQuotingTheSimplifiedNoticeIsNotJournalled(): void
    {
        $this->registry->register($this->claimEverything());
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $this->client->addRawMessage('INBOX', 10, InboundMailTestHelper::rawMessage([
            'From' => 'Jeanne Martin <jeanne@example.be>',
            'To' => 'locations@unite.be',
            'Subject' => 'Demande de location',
            'Message-ID' => '<cite@example.be>',
            'Date' => 'Mon, 12 Jul 2027 09:30:00 +0200',
            'Content-Type' => 'text/html; charset=UTF-8',
        ], MessageContentSanitizer::SIMPLIFIED_MARK . '<p>Bonjour</p>'));

        $this->assertFalse($this->sync()->isFailure());

        $this->assertSame(1, $this->countMessages());
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_message_html_simplified'"
        )->fetchColumn());
    }

    private function countMessages(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM inbound_messages')->fetchColumn();
    }

    /**
     * Issue #1964: the reading is decided once, on arrival, from the header
     * block, and stored beside the flag — « non renseignée », « non
     * concluante » and « échec » do not collapse into one « non vérifié », and
     * none of them is ever trusted.
     */
    public function testTheReasonASenderIsNotVerifiedIsStoredWithTheMessage(): void
    {
        $this->registry->register($this->claimEverything());
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $cases = [
            'verifie@example.be' => ['dmarc=pass header.from=example.be', true, SenderAuthentication::Verified],
            'rien@example.be' => ['auth=pass smtp.auth=sonde@example.be', false, SenderAuthentication::Unreported],
            'neutre@example.be' => [
                'spf=neutral smtp.mailfrom=x@example.be',
                false,
                SenderAuthentication::Inconclusive,
            ],
            'echec@example.be' => ['dmarc=fail header.from=example.be', false, SenderAuthentication::Failed],
        ];
        $uid = 10;
        foreach ($cases as $messageId => [$result]) {
            $this->addMessage($uid++, messageId: $messageId, extraHeaders: [
                'Authentication-Results' => 'mx.unite.be; ' . $result,
            ]);
        }

        $this->sync();

        foreach ($cases as $messageId => [, $verified, $reading]) {
            $id = (int) $this->messageRepository->findIdByMessageId($this->mailboxId, $messageId);
            $message = $this->messageRepository->findAnyForAnalysis($id);
            $this->assertNotNull($message, $messageId);
            $this->assertSame($verified, $message->senderVerified, $messageId);
            $this->assertSame($reading, $message->senderAuthentication, $messageId);
            $this->assertSame(!$verified, $message->senderUnverified(), $messageId);
        }
    }

    /** A message stored before the reading existed: no cause is deduced from the old flag. */
    public function testAMessageStoredBeforeTheReadingExistedIsUnknownAndNeverAFailure(): void
    {
        $this->registry->register($this->claimEverything());
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $this->addMessage(10, messageId: 'ancien@example.be');
        $this->sync();
        $id = (int) $this->messageRepository->findIdByMessageId($this->mailboxId, 'ancien@example.be');
        $this->pdo->exec('UPDATE inbound_messages SET sender_auth = NULL, sender_verified = 0');

        $message = $this->messageRepository->findAnyForAnalysis($id);

        $this->assertNotNull($message);
        $this->assertSame(SenderAuthentication::Unknown, $message->senderAuthentication);
        $this->assertTrue($message->senderUnverified());
        $this->assertSame('Expéditeur non vérifié', $message->senderAuthenticationLabel());
    }

    public function testScheduledFailuresJournalOnlyTransitionsAndRecovery(): void
    {
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        foreach (['UNAVAILABLE', 'UNAVAILABLE', 'AUTHENTICATIONFAILED'] as $code) {
            $this->client->failNextConnect(\Modules\InboundMail\Client\MailboxConnectionException::at('connect',
                new \Webklex\PHPIMAP\Exceptions\ImapServerErrorException('NO [' . $code . '] Retry')));
            $this->sync();
        }
        self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_mailbox_sync_failed'")->fetchColumn());
        $this->sync();
        $this->sync();
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_mailbox_sync_recovered'")->fetchColumn());
        $mailbox = $this->mailboxRepository->findById($this->mailboxId);
        self::assertNotNull($mailbox);
        self::assertNull($mailbox->failingSince);
        self::assertNull($mailbox->lastFailureSignature);
    }

    public function testEachManualFailureKeepsItsActorAndRedactedDiagnosticInTheRealJournal(): void
    {
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $actor = (new \Core\Security\UserAccountRepository($this->pdo, $this->encryption))->create('operator@example.test');
        for ($i = 0; $i < 2; $i++) {
            $this->client->failNextConnect(\Modules\InboundMail\Client\MailboxConnectionException::at('connect',
                new \Webklex\PHPIMAP\Exceptions\ImapServerErrorException(
                    'NO [AUTHENTICATIONFAILED] LOGIN locations@unite.be un-mot-de-passe private-body'
                )));
            $mailbox = $this->mailboxRepository->findById($this->mailboxId);
            self::assertNotNull($mailbox);
            $this->service->syncMailbox($mailbox, new \DateTimeImmutable(), MailboxSyncService::ORIGIN_MANUAL, $actor->id);
        }
        $events = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'inbound_mailbox_sync_failed'")->fetchAll();
        self::assertCount(2, $events);
        foreach ($events as $event) {
            self::assertSame($actor->id, (int) $event['user_account_id']);
            $context = json_decode($event['context'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('manual', $context['origin']);
            self::assertSame('connect', $context['step']);
            self::assertSame($this->mailboxId, $context['mailbox_id']);
            self::assertSame('locations@unite.be', $context['mailbox_address']);
            self::assertStringNotContainsString('un-mot-de-passe', $event['context']);
            self::assertStringNotContainsString('private-body', $event['context']);
        }
    }

    public function testAWriteFailureInTheJournalDoesNotMaskTheMailboxFailure(): void
    {
        $journal = $this->createMock(JournalService::class);
        $journal->expects(self::once())->method('log')->willThrowException(new \RuntimeException('Journal unavailable'));
        $this->service = $this->createSyncService(journal: $journal);
        $this->client->failNextConnect(new \RuntimeException('Connection refused'));
        self::assertTrue($this->sync()->isFailure());
    }

    public function testScheduledDiagnosticsRetryAfterARejectedJournalWrite(): void
    {
        $storedJournal = new JournalService(new JournalRepository($this->pdo));
        $writes = 0;
        $journal = $this->createMock(JournalService::class);
        $journal->expects(self::exactly(4))->method('log')->willReturnCallback(
            static function (...$arguments) use (&$writes, $storedJournal): void {
                $writes++;
                if (in_array($writes, [1, 3], true)) {
                    throw new \RuntimeException('Journal temporarily unavailable');
                }
                $storedJournal->log(...$arguments);
            }
        );
        $this->service = $this->createSyncService(journal: $journal);
        $firstSignature = null;
        $nextSignature = null;

        foreach (['UNAVAILABLE', 'UNAVAILABLE', 'UNAVAILABLE',
            'AUTHENTICATIONFAILED', 'AUTHENTICATIONFAILED', 'AUTHENTICATIONFAILED'] as $index => $code) {
            $this->client->failNextConnect(\Modules\InboundMail\Client\MailboxConnectionException::at('connect',
                new \Webklex\PHPIMAP\Exceptions\ImapServerErrorException('NO [' . $code . '] Retry')));
            self::assertTrue($this->sync()->isFailure());
            $signature = $this->mailboxRepository->findById($this->mailboxId)?->lastFailureSignature;
            if ($index === 0) {
                self::assertNull($signature, 'A rejected diagnostic must remain pending.');
            } elseif ($index === 1) {
                self::assertNotNull($signature);
                $firstSignature = $signature;
            } elseif ($index < 4) {
                self::assertSame($firstSignature, $signature, 'A changed failure is acknowledged only after journal acceptance.');
            } elseif ($index === 4) {
                self::assertNotNull($signature);
                self::assertNotSame($firstSignature, $signature);
                $nextSignature = $signature;
            } else {
                self::assertSame($nextSignature, $signature);
            }
            $expectedEvents = [0, 1, 1, 1, 2, 2][$index];
            self::assertSame($expectedEvents,
                (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_mailbox_sync_failed'")->fetchColumn());
        }
    }

    // ── What a consumer learns about the attachments while deciding ─────

    public function testAConsumerSeesTheAttachmentsMetadataButNeverItsBytes(): void
    {
        // The contract has always said a candidate carries attachment
        // metadata. Until `Api\CandidateAttachment` existed it did not, and
        // a consumer whose signal is « il y a une pièce jointe » had no way
        // to ask.
        $seen = null;
        $this->registry->register($this->consumer(
            static function (CandidateMessage $message) use (&$seen): AnalysisResult {
                $seen = $message->attachments;

                return AnalysisResult::nothing();
            }
        ));
        $this->addMessageWithPdf(10);

        $this->sync();

        $this->assertNotNull($seen);
        $this->assertCount(1, $seen);
        $this->assertSame('contrat.pdf', $seen[0]->filename);
        // The SNIFFED type, never what the email announced.
        $this->assertSame('application/pdf', $seen[0]->mimeType);
        $this->assertGreaterThan(0, $seen[0]->sizeBytes);
        $this->assertFalse(property_exists($seen[0], 'bytes'), 'a candidate never carries content');
    }

    public function testASignatureLogoIsNotOfferedAsAnAttachment(): void
    {
        // Otherwise a consumer whose signal is « il y a une pièce jointe »
        // fires on every message from every organisation with an email
        // footer.
        $seen = null;
        $this->registry->register($this->consumer(
            static function (CandidateMessage $message) use (&$seen): AnalysisResult {
                $seen = $message->attachments;

                return AnalysisResult::nothing();
            }
        ));
        $this->addMessageWithSignatureLogo(10);

        $this->sync();

        $this->assertSame([], $seen);
    }

    // ── Nothing unclaimed is ever stored (§7.6) ──────────────────────────

    public function testAMessageNobodyRecognisesIsStoredAnyway(): void
    {
        // The reversal. This module used to discard what no consumer
        // claimed, reasoning that an archive nobody can consult is the
        // worst position under the RGPD. Right about the archive, wrong
        // about the conclusion: the answer is a screen, a retention and
        // somebody responsible — not throwing the unit's mail away.
        $this->registry->register($this->consumer(static fn(): AnalysisResult => AnalysisResult::nothing()));
        $this->addMessage(10);

        $outcome = $this->sync();

        $this->assertSame(1, $this->countMessages());
        $this->assertSame(1, $outcome->messagesSeen);
        $this->assertSame(1, $outcome->messagesStored);

        // Stored and belonging to nobody — which is exactly what the
        // retention purge is for, and what /courrier exists to show.
        $messageId = $this->messageRepository->findIdByMessageId($this->mailboxId, 'msg-1@example.be');
        $this->assertNotNull($messageId);
        $this->assertSame(0, $this->messageRepository->countLinks($messageId));
        $this->assertFalse($this->messageRepository->hasActiveCandidates($messageId));
    }

    public function testTheCursorStillMovesPastAMessageNobodyClaimed(): void
    {
        // Otherwise one unrecognised newsletter at the top of the box is
        // fetched, parsed and discarded on every run, forever, and nothing
        // behind it is ever read.
        $this->registry->register($this->consumer(static fn(): AnalysisResult => AnalysisResult::nothing()));
        $this->addMessage(10);

        $this->sync();

        $cursor = $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX');
        $this->assertSame(10, $cursor->lastUid);
    }

    /**
     * #228, at the seam. One message whose subject announces a charset
     * `mbstring` does not know used to take a ValueError out of the
     * parser, past the fetch loop and past this service's own clause —
     * losing the batch, leaving the cursor where it was, and re-fetching
     * the same message on every later pass. A mailbox anybody can write
     * to, stopped for good, by one subject.
     */
    public function testOnePoisonedMessageCostsThatMessageAndNothingElse(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessage(10, messageId: 'sain-1@example.be');
        $this->addMessage(11, subject: '=?BOGUS-CS?B?QUJD?=', messageId: 'poison@example.be');
        $this->addMessage(12, messageId: 'sain-2@example.be');

        $outcome = $this->sync();

        $this->assertTrue($outcome->connected);
        $this->assertNull($outcome->reason);
        $this->assertSame(
            12,
            $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->lastUid,
            'the cursor stayed behind the poisoned message',
        );
    }

    /**
     * A message the client cannot read at all, at the top of the folder
     * with nothing after it to carry the cursor past: the cursor moves past
     * it all the same. It is
     * not among the messages the client hands back, and a cursor moved only
     * past those would fetch it again on every pass — a batch of them would
     * stop the box for good.
     */
    public function testAPoisonedMessageAtTheTopOfTheFolderIsNotFetchedAgain(): void
    {
        $this->client = new FakeMailboxClient(new class extends MimeMessageParser {
            public function parse(string $raw, int $uid, string $folder): FetchedMessage
            {
                if ($uid === 11) {
                    throw new \RuntimeException('illisible');
                }

                return parent::parse($raw, $uid, $folder);
            }
        });
        $this->service = $this->createSyncService();
        $this->registry->register($this->claimEverything());
        $this->addMessage(10, messageId: 'sain-1@example.be');
        $this->addMessage(11, messageId: 'illisible@example.be');

        $this->sync();

        $this->assertSame(11, $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->lastUid);

        $this->client->calls = [];
        $this->sync();

        $this->assertContains('uidsSince:INBOX:11', $this->client->calls, 'the next pass starts above it');
        $this->assertSame(1, $this->countMessages());
    }

    /**
     * A body over 64 KB — an ordinary newsletter, a long quoted thread — is
     * stored and read back whole (#1433). The columns were plain BLOBs: on
     * the production engine, in strict mode, the INSERT was refused, and
     * that one message stopped its box for good. Run on both engines; only
     * the production one can fail it.
     */
    public function testABodyOverSixtyFourKilobytesIsStoredWhole(): void
    {
        $paragraph = str_repeat('Une longue lettre d\'information, citée et recitée. ', 40) . "\n\n";
        $text = str_repeat($paragraph, (int) ceil(70000 / strlen($paragraph)));
        $this->client->addRawMessage('INBOX', 10, InboundMailTestHelper::rawMessage([
            'From' => 'Lettre <lettre@example.be>',
            'To' => 'locations@unite.be',
            'Subject' => 'Lettre de novembre',
            'Message-ID' => '<longue@example.be>',
            'Date' => 'Mon, 12 Jul 2027 09:30:00 +0200',
            'Content-Type' => 'text/plain; charset=UTF-8',
        ], $text));
        $this->addMessage(11, messageId: 'apres@example.be');

        $outcome = $this->sync();

        $this->assertFalse($outcome->isFailure(), (string) $outcome->reason);
        $this->assertSame(2, $this->countMessages(), 'the long message and the one after it');
        $id = $this->messageRepository->findIdByMessageId($this->mailboxId, 'longue@example.be');
        $this->assertNotNull($id);
        $stored = $this->messageRepository->findAnyForAnalysis($id);
        $this->assertNotNull($stored);
        $this->assertGreaterThan(65535, strlen($stored->bodyText));
        $this->assertSame(11, $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->lastUid);
    }

    /**
     * A message the site cannot write down costs that message, never the
     * rest of the folder (#1433): the next one is stored, the cursor moves
     * past both, and the failure is journalled without the subject, the
     * sender or the exception's text.
     */
    public function testAMessageThatCannotBeStoredDoesNotStopTheFolder(): void
    {
        $this->messageRepository = new class ($this->pdo, $this->encryption) extends InboundMessageRepository {
            public function create(
                int $mailboxId,
                string $folder,
                int $uidValidity,
                int $imapUid,
                string $messageId,
                ?string $inReplyTo,
                string $subject,
                string $fromEmail,
                ?string $fromName,
                string $bodyText,
                string $bodyHtml,
                \DateTimeImmutable $sentAt,
                array $toEmails = [],
                bool $isBulk = false,
                ?string $rawHeaders = null,
                MessageDirection $direction = MessageDirection::RECEIVED,
                bool $senderVerified = false,
                ?\DateTimeImmutable $receivedAt = null,
                bool $attachmentsPending = false,
                ?\DateTimeImmutable $claimedAt = null,
                ?\Core\Mail\SenderAuthentication $senderAuthentication = null,
                ?string $contentIdentity = null,
                ?\Modules\InboundMail\Api\UnreadReason $unreadReason = null,
                ?int $sizeBytes = null
            ): int {
                if ($messageId === 'refuse@example.be') {
                    throw new \PDOException(
                        'SQLSTATE[22001]: Data too long for column body_html_encrypted, from Jeanne'
                    );
                }

                return parent::create(
                    $mailboxId, $folder, $uidValidity, $imapUid, $messageId, $inReplyTo, $subject, $fromEmail,
                    $fromName, $bodyText, $bodyHtml, $sentAt, $toEmails, $isBulk, $rawHeaders, $direction,
                    $senderVerified, $receivedAt, $attachmentsPending, $claimedAt, $senderAuthentication,
                    $contentIdentity, $unreadReason, $sizeBytes
                );
            }
        };
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $this->addMessage(10, subject: 'Un secret', messageId: 'refuse@example.be');
        $this->addMessage(11, messageId: 'apres@example.be');

        $outcome = $this->sync();

        $this->assertFalse($outcome->isFailure(), 'the box is not failed for one message');
        $this->assertSame(1, $this->countMessages());
        $this->assertNotNull($this->messageRepository->findIdByMessageId($this->mailboxId, 'apres@example.be'));
        $this->assertSame(11, $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->lastUid);

        $row = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'inbound_message_store_failed'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'the failure is journalled');
        $this->assertSame('warning', $row['level']);
        // Compared without regard to key order: MySQL 8 stores a JSON
        // column with its keys reordered.
        $context = (array) json_decode((string) $row['context'], true);
        $expected = [
            'mailbox_id' => $this->mailboxId, 'folder' => 'INBOX', 'uid' => 10, 'error_class' => \PDOException::class,
        ];
        ksort($context);
        ksort($expected);
        $this->assertSame($expected, $context);
        $journalled = $row['description'] . $row['context'];
        foreach (['Un secret', 'jeanne', 'Jeanne', 'Data too long'] as $leak) {
            $this->assertStringNotContainsString($leak, $journalled);
        }

        // The next pass starts above both: nothing is read again.
        $this->client->calls = [];
        $this->sync();
        $this->assertContains('uidsSince:INBOX:11', $this->client->calls);
    }

    /** The line a message the site did not read leaves in the box (#2102). */
    private function assertUnreadLine(int $uid, UnreadReason $reason, ?string $subject, ?int $size): void
    {
        $this->assertSame(2, $this->countMessages(), 'one line for each message, read or not');
        $id = $this->pdo->query('SELECT id FROM inbound_messages WHERE imap_uid = ' . $uid)->fetchColumn();
        $message = $this->messageRepository->findAnyForAnalysis((int) $id);
        $this->assertNotNull($message);
        $this->assertSame($reason, $message->unreadReason);
        $this->assertSame('', $message->bodyText . $message->bodyHtml);
        if ($subject !== null) {
            $this->assertSame($subject, $message->subject);
        }
        if ($size !== null) {
            $this->assertSame($size, $message->sizeBytes);
        }
        $this->assertStringStartsWith('<unread-message.', $message->messageId, 'never the key its sender wrote');
        $this->assertNotContains((int) $id, $this->messageRepository->findMessagesAwaitingStoredAnalysis(50));
        $this->messageRepository->queueAllForStoredAnalysis();
        $this->messageRepository->queueForStoredAnalysis([(int) $id]);
        $this->assertNotContains((int) $id, $this->messageRepository->findMessagesAwaitingStoredAnalysis(50));
        $this->assertNotContains((int) $id, array_map(
            static fn(InboundMessage $unlinked): int => $unlinked->id,
            $this->messageRepository->findUnlinkedForReanalysis([$this->mailboxId], 50)
        ));
    }

    /**
     * A pass out of time leaves the rest to the next one (#2102): one
     * message at least is read, and the cursor says where to go on.
     */
    public function testAPassOutOfTimeReadsOneMessageAndSaysSo(): void
    {
        $this->service = $this->createSyncService(passBudgetSeconds: 0);
        $this->addMessage(10, messageId: 'premier@example.be');
        $this->addMessage(11, messageId: 'second@example.be');
        $this->mailboxRepository->saveCursor(new FolderCursor($this->mailboxId, 'INBOX', 1, 9));

        $report = $this->service->syncAll(new \DateTimeImmutable());

        $this->assertTrue($report->stoppedOnBudget);
        $this->assertSame([10], $this->client->fetchedUids['INBOX']);
        $this->assertSame(10, $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->lastUid);

        $this->service->syncAll(new \DateTimeImmutable());
        $this->assertSame([10, 11], $this->client->fetchedUids['INBOX']);
    }

    /** The box a pass had no time for comes first in the next one (#2102). */
    public function testTheBoxLeftOutOfAPassIsTheFirstOfTheNext(): void
    {
        $second = $this->mailboxRepository->create(
            ProviderType::FAKE, 'imap.test', 993, 'ssl', 'seconde@example.be', 'secret', ['INBOX'], true
        );
        $this->service = $this->createSyncService(passBudgetSeconds: 0);
        $this->addMessage(10, messageId: 'premier@example.be');

        $first = $this->service->syncAll(new \DateTimeImmutable('2027-01-01 10:00:00'));
        $next = $this->service->syncAll(new \DateTimeImmutable('2027-01-01 10:15:00'));

        $this->assertSame([$this->mailboxId], array_keys($first->all()));
        $this->assertSame([$second], array_keys($next->all()));
        $this->assertTrue($first->stoppedOnBudget);
    }

    /** A folder that takes a whole pass leaves the next one to the others (#2102). */
    public function testTheFolderLeftOutOfAPassIsTheFirstOfTheNext(): void
    {
        $box = $this->mailboxRepository->create(
            ProviderType::FAKE, 'imap.test', 993, 'ssl', 'seconde@example.be', 'secret', ['INBOX', 'Locations'], true
        );
        $this->pdo->exec('UPDATE inbound_mailboxes SET is_enabled = 0 WHERE id = ' . $this->mailboxId);
        foreach (['INBOX', 'Locations'] as $folder) {
            foreach ([10, 11, 12] as $uid) {
                $this->client->addRawMessage($folder, $uid, InboundMailTestHelper::rawMessage([
                    'From' => 'Jeanne <jeanne@example.be>',
                    'Subject' => 'Demande',
                    'Message-ID' => '<' . $folder . $uid . '@example.be>',
                    'Date' => 'Mon, 12 Jul 2027 09:30:00 +0200',
                ], 'Bonjour'));
            }
            $this->mailboxRepository->saveCursor(new FolderCursor($box, $folder, 1, 9));
        }
        $this->pdo->exec("UPDATE inbound_mailbox_cursors SET updated_at = '2027-01-01 10:00:00'");
        $this->service = $this->createSyncService(passBudgetSeconds: 0);

        $read = [];
        for ($pass = 0; $pass < 3; $pass++) {
            $this->client->fetchedUids = [];
            $this->assertTrue($this->service->syncAll(new \DateTimeImmutable())->stoppedOnBudget);
            $read[] = $this->client->fetchedUids;
            // The clock counts in seconds, and these passes take none.
            $this->pdo->exec('UPDATE inbound_mailbox_cursors SET updated_at = '
                . "CASE folder WHEN '" . array_key_first($this->client->fetchedUids) . "' THEN '2027-01-01 10:0"
                . ($pass + 1) . ":00' ELSE updated_at END");
        }

        $this->assertSame([['INBOX' => [10]], ['Locations' => [10]], ['INBOX' => [11]]], $read);
    }

    /**
     * Two messages that begin alike, their header cut to a bound, are two
     * lines; one read twice is still one (#2102).
     */
    public function testUnreadMessagesWithTheSameHeaderAreToldApart(): void
    {
        $this->service = $this->createSyncService(maxMessageMb: 1);
        $this->addMessage(10, messageId: 'jumeau@example.be');
        $this->addMessage(11, messageId: 'jumeau@example.be');
        $this->client->reportSize('INBOX', 10, 2 * 1024 * 1024);
        $this->client->reportSize('INBOX', 11, 3 * 1024 * 1024);

        $outcome = $this->sync();

        $this->assertSame([0, 0, 2], [
            $outcome->messagesSeen, $outcome->messagesStored, $outcome->messagesUnread,
        ]);
        $this->assertSame(2, $this->countMessages());

        $this->mailboxRepository->saveCursor(new FolderCursor($this->mailboxId, 'INBOX', 1, 9));
        $this->assertSame(0, $this->sync()->messagesUnread);
        $this->assertSame(2, $this->countMessages());
    }

    /** Images past the time one message may take are noted, not converted (#2102). */
    public function testImagesPastTheirTimeAreRecordedAsNotKept(): void
    {
        $this->service = $this->createSyncService(imageBudgetSeconds: 0);
        $this->addMessageWithAttachment(10, 'photos@example.be', self::photoBytes(), 'photo.png');

        $this->sync();

        $this->assertSame(
            [AttachmentOmission::TOO_MANY_IMAGES->value],
            $this->pdo->query('SELECT omission_reason FROM inbound_message_attachments')->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /** Large enough not to be taken for a signature. */
    private static function photoBytes(): string
    {
        $image = imagecreatetruecolor(400, 300);
        for ($i = 0; $i < 4_000; $i++) {
            imagesetpixel($image, random_int(0, 399), random_int(0, 299), random_int(0, 0xffffff));
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    // ── a bounded read (#1542) ────────────────────────────────────────

    /**
     * A message above the ceiling is never fetched: it stays on the server,
     * the cursor moves past it, and the journal names it by box, folder,
     * UID and size — never by what its sender wrote.
     */
    public function testAMessageAboveTheCeilingIsLeftOnTheServerAndJournalled(): void
    {
        $this->service = $this->createSyncService(
            journal: new JournalService(new JournalRepository($this->pdo)),
            maxMessageMb: 1
        );
        $this->addMessage(10, subject: 'Un énorme secret', messageId: 'gros@example.be');
        $this->addMessage(11, messageId: 'apres@example.be');
        $this->client->reportSize('INBOX', 10, 2 * 1024 * 1024);

        $outcome = $this->sync();

        $this->assertFalse($outcome->isFailure());
        $this->assertSame([11], $this->client->fetchedUids['INBOX'], 'the large one was never fetched');
        $this->assertUnreadLine(10, UnreadReason::TOO_LARGE, 'Un énorme secret', 2 * 1024 * 1024);
        $this->assertSame(11, $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->lastUid);

        $row = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'inbound_message_too_large'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('warning', $row['level']);
        $context = (array) json_decode((string) $row['context'], true);
        ksort($context);
        $this->assertSame(
            ['folder' => 'INBOX', 'mailbox_id' => $this->mailboxId, 'size_bytes' => 2 * 1024 * 1024, 'uid' => 10],
            $context
        );
        $this->assertStringContainsString('1 Mo', (string) $row['description']);
        foreach (['énorme', 'jeanne', 'gros@'] as $leak) {
            $this->assertStringNotContainsString($leak, $row['description'] . $row['context']);
        }
    }

    /**
     * A message whose size the server does not report could be any size:
     * it is not fetched either, and the journal says why (#1542).
     */
    public function testAMessageOfUnknownSizeIsLeftOnTheServerAndJournalled(): void
    {
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $this->addMessage(10, messageId: 'inconnu@example.be');
        $this->addMessage(11, messageId: 'apres@example.be');
        $this->client->withholdSize('INBOX', 10);

        $outcome = $this->sync();

        $this->assertFalse($outcome->isFailure());
        $this->assertSame([11], $this->client->fetchedUids['INBOX'], 'the unknown one was never fetched');
        $this->assertUnreadLine(10, UnreadReason::SIZE_UNKNOWN, null, null);
        $this->assertSame(11, $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->lastUid);

        $row = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'inbound_message_size_unknown'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('warning', $row['level']);
        $context = (array) json_decode((string) $row['context'], true);
        ksort($context);
        $this->assertSame(['folder' => 'INBOX', 'mailbox_id' => $this->mailboxId, 'uid' => 10], $context);
    }

    /**
     * Each message is fetched alone, the mark that says which one the pass
     * is on saved before it, and the cursor saved after it: a pass the host
     * kills loses that message, not the batch.
     */
    public function testTheCursorIsMarkedBeforeEachMessageAndSavedAfterIt(): void
    {
        $this->addMessage(10, messageId: 'premier@example.be');
        $this->addMessage(11, messageId: 'second@example.be');
        $this->mailboxRepository->saveCursor(new FolderCursor($this->mailboxId, 'INBOX', 1, 9));
        $seen = [];
        $this->client->onFetch(function (string $folder, int $uid) use (&$seen): void {
            $cursor = $this->mailboxRepository->findCursor($this->mailboxId, $folder);
            $seen[$uid] = [$cursor->lastUid, $cursor->readAttemptUid, $cursor->readAttempts];
        });

        $this->sync();

        $this->assertSame([10 => [9, 10, 1], 11 => [10, 11, 1]], $seen);
        $after = $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX');
        $this->assertSame([11, 0, 0], [$after->lastUid, $after->readAttemptUid, $after->readAttempts]);
        $this->assertSame(['fetchUids:INBOX:1', 'fetchUids:INBOX:1'], array_values(array_filter(
            $this->client->calls,
            static fn(string $call): bool => str_starts_with($call, 'fetchUids:')
        )));
    }

    /**
     * What a pass the host killed leaves behind: the mark on the message
     * it was reading. Two deaths, and the third pass still tries it; three,
     * and the next steps over it — journalled — instead of dying again
     * with the whole folder held behind it.
     */
    public function testAMessageThreePassesDiedOnIsSteppedOver(): void
    {
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $this->addMessage(10, subject: 'Le message qui tue', messageId: 'tueur@example.be');
        $this->addMessage(11, messageId: 'apres@example.be');

        $this->mailboxRepository->saveCursor(new FolderCursor($this->mailboxId, 'INBOX', 1, 9, [], 10, 2));
        $this->sync();
        $this->assertSame([10, 11], $this->client->fetchedUids['INBOX'], 'two deaths: tried again');

        $this->pdo->exec('DELETE FROM inbound_messages');
        $this->client->fetchedUids = [];
        $this->mailboxRepository->saveCursor(new FolderCursor($this->mailboxId, 'INBOX', 1, 9, [], 10, 3));
        $this->sync();

        $this->assertSame([11], $this->client->fetchedUids['INBOX'], 'three deaths: stepped over');
        $this->assertUnreadLine(10, UnreadReason::INTERRUPTED, 'Le message qui tue', null);
        $cursor = $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX');
        $this->assertSame([11, 0, 0], [$cursor->lastUid, $cursor->readAttemptUid, $cursor->readAttempts]);
        $row = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE event_type = 'inbound_message_skipped_after_failures'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $context = (array) json_decode((string) $row['context'], true);
        ksort($context);
        $this->assertSame(
            ['attempts' => 3, 'folder' => 'INBOX', 'mailbox_id' => $this->mailboxId, 'uid' => 10],
            $context
        );
        $this->assertStringNotContainsString('tue', $row['description'] . $row['context']);
    }

    /**
     * A failure the pass sees — the server dropping the connection while
     * the message is fetched — is reported as such and is not a death:
     * the mark is taken back, and the message is never skipped for it.
     */
    public function testAFailureThePassCatchesIsNotCountedAsADeath(): void
    {
        $this->addMessage(10, messageId: 'premier@example.be');
        $this->mailboxRepository->saveCursor(new FolderCursor($this->mailboxId, 'INBOX', 1, 9, [], 10, 2));
        $this->client->onFetch(static function (): void {
            throw new \RuntimeException('connection reset');
        });

        $this->assertTrue($this->sync()->isFailure());

        $cursor = $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX');
        $this->assertSame([9, 10, 2], [$cursor->lastUid, $cursor->readAttemptUid, $cursor->readAttempts]);
    }

    /**
     * A pass that died on a message of a first read's list starts with that
     * list next time: read after the new arrivals, it would have its mark
     * replaced by theirs on every pass and never be recognised.
     */
    public function testAPassThatDiedOnTheFirstReadListStartsWithIt(): void
    {
        $this->addMessage(3, messageId: 'ancien-3@example.be');
        $this->addMessage(4, messageId: 'ancien-4@example.be');
        $this->addMessage(10, messageId: 'nouveau@example.be');
        $this->mailboxRepository->saveCursor(new FolderCursor($this->mailboxId, 'INBOX', 1, 9, [3, 4], 3, 1));

        $this->sync();

        $this->assertSame([3, 4, 10], $this->client->fetchedUids['INBOX']);
        $this->assertFalse($this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->hasPending());
    }

    /**
     * A database server that fails is not a message to skip (#1433): busy,
     * gone, full or read-only, it fails the same for every message, so the
     * folder stops as before, the cursor unsaved, and the message is read
     * again on the next pass — never journalled as lost.
     *
     * @param array{0: string, 1: int, 2: string} $errorInfo
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('serverFailures')]
    public function testAServerFailureStopsTheFolderSoTheMessageIsReadAgain(array $errorInfo): void
    {
        $this->messageRepository = new class ($this->pdo, $this->encryption) extends InboundMessageRepository {
            public bool $busy = true;
            /** @var array{0: string, 1: int, 2: string} */
            public array $errorInfo = ['40001', 1213, 'Deadlock found'];

            public function create(
                int $mailboxId,
                string $folder,
                int $uidValidity,
                int $imapUid,
                string $messageId,
                ?string $inReplyTo,
                string $subject,
                string $fromEmail,
                ?string $fromName,
                string $bodyText,
                string $bodyHtml,
                \DateTimeImmutable $sentAt,
                array $toEmails = [],
                bool $isBulk = false,
                ?string $rawHeaders = null,
                MessageDirection $direction = MessageDirection::RECEIVED,
                bool $senderVerified = false,
                ?\DateTimeImmutable $receivedAt = null,
                bool $attachmentsPending = false,
                ?\DateTimeImmutable $claimedAt = null,
                ?\Core\Mail\SenderAuthentication $senderAuthentication = null,
                ?string $contentIdentity = null,
                ?\Modules\InboundMail\Api\UnreadReason $unreadReason = null,
                ?int $sizeBytes = null
            ): int {
                if ($this->busy) {
                    $e = new \PDOException('SQLSTATE[' . $this->errorInfo[0] . ']: ' . $this->errorInfo[2]);
                    $e->errorInfo = $this->errorInfo;
                    throw $e;
                }

                return parent::create(
                    $mailboxId, $folder, $uidValidity, $imapUid, $messageId, $inReplyTo, $subject, $fromEmail,
                    $fromName, $bodyText, $bodyHtml, $sentAt, $toEmails, $isBulk, $rawHeaders, $direction,
                    $senderVerified, $receivedAt, $attachmentsPending, $claimedAt, $senderAuthentication,
                    $contentIdentity, $unreadReason, $sizeBytes
                );
            }
        };
        $repository = $this->messageRepository;
        $repository->errorInfo = $errorInfo;
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $this->addMessage(10, messageId: 'occupe@example.be');

        $this->assertTrue($this->sync()->isFailure(), 'the pass fails, as before');
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_message_store_failed'"
        )->fetchColumn());

        $repository->busy = false;
        $this->assertFalse($this->sync()->isFailure());
        $this->assertNotNull($repository->findIdByMessageId($this->mailboxId, 'occupe@example.be'), 'read again');
    }

    /**
     * @return array<string, array{array{0: string, 1: int, 2: string}}>
     */
    public static function serverFailures(): array
    {
        return [
            'deadlock' => [['40001', 1213, 'Deadlock found when trying to get lock']],
            'lock wait' => [['HY000', 1205, 'Lock wait timeout exceeded']],
            'server gone' => [['HY000', 2006, 'MySQL server has gone away']],
            'disk full' => [['HY000', 1021, 'Disk full; waiting for someone to free some space']],
            'table full' => [['HY000', 1114, 'The table is full']],
            'read-only' => [['HY000', 1290, 'The MariaDB server is running with the --read-only option']],
        ];
    }

    public function testABoxNoModuleSortsIsStillReadAndStillKept(): void
    {
        // This used to skip the connection entirely, on the reasoning that
        // every message would be read and dropped anyway. Now that
        // everything read is stored, a box no module sorts is exactly the
        // case the general mailbox exists for — and the configuration
        // screen says so: « Aucun module — le courrier est conservé mais
        // rien ne le classe ».
        $this->addMessage(10);

        $outcome = $this->sync();

        $this->assertSame(1, $this->countMessages());
        $this->assertTrue($outcome->connected);
    }

    public function testAClaimedMessageIsStoredWithItsOrigin(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessage(10);

        $this->sync();

        $messages = $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4');
        $this->assertCount(1, $messages);
        $this->assertSame('Demande de location', $messages[0]->subject);
        $this->assertSame('jeanne@example.be', $messages[0]->fromEmail);
        $this->assertSame('Jeanne Martin', $messages[0]->fromName);
        $this->assertSame(LinkOrigin::REFERENCE, $messages[0]->linkOrigin);
    }

    public function testTheConsumerSeesASanitisedBodyBeforeItDecides(): void
    {
        // Looking for a reference in a body must not be where raw
        // attacker-supplied HTML is first handled (§8.58).
        $consumer = $this->consumer(static fn(): AnalysisResult => AnalysisResult::nothing());
        $this->registry->register($consumer);

        $this->client->addRawMessage('INBOX', 10, InboundMailTestHelper::rawMessage([
            'From' => 'jeanne@example.be',
            'Message-ID' => '<a@b>',
            'Content-Type' => 'text/html; charset=UTF-8',
        ], '<p>Bonjour</p><script>alert(1)</script>'));

        $this->sync();

        $this->assertCount(1, $consumer->offered);
        $this->assertStringNotContainsString('<script', $consumer->offered[0]->bodyHtml);
    }

    /**
     * **A consumer is told which folder the message landed in** (roadmap
     * IT-07).
     *
     * It was read from the server, carried on `FetchedMessage` and written
     * to the row all along — it just stopped at the candidate boundary. It
     * matters because for a seed mailbox the folder name IS the
     * measurement: « reçus » or « indésirables » is the whole question
     * such a box exists to answer, and no other field on the candidate
     * carries it.
     */
    public function testAConsumerIsToldWhichFolderTheMessageLandedIn(): void
    {
        $this->mailboxRepository->update(
            $this->mailboxId,
            'imap.test',
            993,
            'ssl',
            'temoin@unite.be',
            ['INBOX', 'Junk'],
            true
        );

        $consumer = $this->consumer(static fn(): AnalysisResult => AnalysisResult::nothing());
        $this->registry->register($consumer);
        $this->addMessage(11, messageId: 'boite@exemple.be', folder: 'Junk');

        $this->sync();

        $this->assertCount(1, $consumer->offered);
        $this->assertSame('Junk', $consumer->offered[0]->folder);
    }

    // ── Deduplication and UIDVALIDITY (§7.5) ─────────────────────────────

    public function testTheSameMessageIsNotStoredTwiceAcrossTwoRuns(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessage(10);

        $this->sync();
        // The cursor alone would already prevent this; the point is that
        // the message-level guard holds independently of it.
        $this->mailboxRepository->saveCursor(
            $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->forUidValidity(999)
        );
        $this->sync();

        $this->assertSame(1, $this->countMessages());
    }

    public function testARenumberedFolderIsRereadWithoutDuplicating(): void
    {
        // A restore or a migration changes UIDVALIDITY. A cursor that
        // remembered only "last UID 10" would skip everything below the new
        // 10 and lose weeks of mail; re-reading is safe because
        // deduplication is on Message-ID.
        $this->registry->register($this->claimEverything());
        $this->addMessage(10, messageId: 'msg-1@example.be');
        $this->sync();

        $this->client->setUidValidity('INBOX', 77);
        $this->addMessage(3, messageId: 'msg-2@example.be');

        $outcome = $this->sync();

        $this->assertSame(2, $this->countMessages(), 'The message below the old cursor must be picked up.');
        $this->assertSame(2, $outcome->messagesSeen);
        $this->assertSame(1, $outcome->messagesStored, 'The one already held must not be stored again.');
    }

    public function testTheCursorRecordsTheNewUidValidityAfterAReset(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessage(10);
        $this->sync();

        $this->client->setUidValidity('INBOX', 77);
        $this->sync();

        $cursor = $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX');
        $this->assertSame(77, $cursor->uidValidity);
    }

    public function testAMessageRecognisedTwiceGainsASecondAssociationRatherThanASecondCopy(): void
    {
        // Deduplication is per MAILBOX now: one message is one stored
        // message, however many objects end up associated with it. Both
        // bookings still find it from their own side — which is what the
        // second copy used to buy, at the price of storing the body twice.
        $readings = 0;
        $this->registry->register($this->consumer(
            static function (CandidateMessage $m) use (&$readings): AnalysisResult {
                return AnalysisResult::linkedTo(
                    'rental',
                    ++$readings === 1 ? 'LOC-A' : 'LOC-B',
                    LinkOrigin::REFERENCE
                );
            }
        ));

        $this->addMessage(10, messageId: 'shared@example.be');
        $this->sync();
        $this->addMessage(11, messageId: 'shared@example.be');
        $this->sync();

        $fromA = $this->messageRepository->findForReference('rental', 'LOC-A');
        $fromB = $this->messageRepository->findForReference('rental', 'LOC-B');

        $this->assertCount(1, $fromA);
        $this->assertCount(1, $fromB);
        $this->assertSame($fromA[0]->id, $fromB[0]->id, 'One message, two associations.');
        $this->assertSame(1, $this->countMessages());
    }

    /**
     * Issue #1912: the sender writes the Message-ID. A stranger repeating
     * one already stored files their own message apart — the stored one
     * gains no association from it.
     */
    public function testAnotherMessageUnderAStoredMessageIdNeverTouchesItsAssociations(): void
    {
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $this->registry->register($this->consumer(
            static fn(CandidateMessage $m): AnalysisResult => $m->fromEmail === 'manager@example.be'
                ? AnalysisResult::linkedTo('rental', 'LOC-B', LinkOrigin::REFERENCE)
                : AnalysisResult::nothing()
        ));

        $this->addMessage(10, subject: 'Dossier confidentiel', from: 'federation@example.org');
        $this->sync();
        $this->addMessage(11, subject: 'LOC-B', from: 'manager@example.be', body: 'Ma réservation.');
        $this->sync();

        $this->assertSame(2, $this->countMessages());
        $filed = $this->messageRepository->findForReference('rental', 'LOC-B');
        $this->assertCount(1, $filed);
        $this->assertSame('manager@example.be', $filed[0]->fromEmail);
        $journal = $this->pdo->query(
            "SELECT description FROM event_log WHERE event_type = 'inbound_message_id_reused'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $journal);
        $this->assertStringNotContainsString('manager@example.be', (string) $journal[0]);

        // The same second message read again stays the one row it has.
        $this->client->setUidValidity('INBOX', 77);
        $this->sync();
        $this->assertSame(2, $this->countMessages());
    }

    /** Same sender and subject, other words: still another message (#1912). */
    public function testTheSameSendersOtherWordsUnderAStoredMessageIdAreKeptApart(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessage(10);
        $this->sync();
        $this->addMessage(11, body: 'Un tout autre texte.');
        $this->sync();

        $this->assertSame(2, $this->countMessages());
    }

    /**
     * A row stored before the content fingerprint and holding no body
     * proves nothing: the message read is kept apart, never merged (#1912).
     */
    public function testARowWithNeitherFingerprintNorBodyIsNeverMergedInto(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessage(10, body: '');
        $this->sync();
        $this->pdo->exec('UPDATE inbound_messages SET content_blind_index = NULL');

        $this->addMessage(11, body: '');
        $this->sync();

        $this->assertSame(2, $this->countMessages());
    }

    /** A row stored before the fingerprint is still compared on what it kept. */
    public function testARowWithoutAFingerprintIsComparedOnItsSenderSubjectAndBody(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessage(10);
        $this->sync();
        $this->pdo->exec('UPDATE inbound_messages SET content_blind_index = NULL');

        $this->addMessage(11);
        $this->sync();

        $this->assertSame(1, $this->countMessages());
    }

    public function testTwoConsumersRecognisingOneMessageBothGetIt(): void
    {
        // The whole point of dropping first-claim-wins: under the old rule
        // the second consumer was never even asked.
        $this->registry->register($this->consumer(
            static fn(CandidateMessage $m): AnalysisResult
                => AnalysisResult::linkedTo('rental', 'LOC-A', LinkOrigin::REFERENCE),
            'rental'
        ));
        $this->registry->register($this->consumer(
            static fn(CandidateMessage $m): AnalysisResult
                => AnalysisResult::linkedTo('finance', 'ACC-7', LinkOrigin::SENDER),
            'finance'
        ));

        $this->addMessage(10, messageId: 'shared@example.be');
        $this->sync();

        $this->assertCount(1, $this->messageRepository->findForReference('rental', 'LOC-A'));
        $this->assertCount(1, $this->messageRepository->findForReference('finance', 'ACC-7'));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM inbound_messages')->fetchColumn());
    }

    public function testAConsumerThatThrowsDoesNotCostTheOthersTheirMail(): void
    {
        $this->registry->register(new FakeMessageConsumer(
            id: 'broken',
            onAnalyze: static function (CandidateMessage $m): AnalysisResult {
                throw new \RuntimeException('bug');
            }
        ));
        $this->registry->register($this->claimEverything());

        $this->addMessage(10, messageId: 'msg@example.be');
        $this->sync();

        $this->assertCount(1, $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4'));
    }

    public function testAPropositionIsRecordedWithoutCreatingAnAssociation(): void
    {
        $this->registry->register($this->consumer(
            static fn(CandidateMessage $m): AnalysisResult => AnalysisResult::proposing(
                new MessageCandidate(
                    'LOC-W9Y8X7',
                    'Location du 12 juillet',
                    'sender_window',
                    'L\'expéditeur est le locataire, et le message est arrivé pendant la fenêtre.'
                )
            )
        ));

        $this->addMessage(10, messageId: 'msg@example.be');
        $this->sync();

        // Stored, because somebody made something of it — but nobody
        // asserted it belongs anywhere.
        $messageId = $this->messageRepository->findIdByMessageId($this->mailboxId, 'msg@example.be');
        $this->assertNotNull($messageId);
        $this->assertSame(0, $this->messageRepository->countLinks($messageId));
        $this->assertTrue($this->messageRepository->hasActiveCandidates($messageId));
        $this->assertSame([], $this->messageRepository->findForReference('rental', 'LOC-W9Y8X7'));
    }

    public function testAPropositionSomebodySetAsideIsNotReemittedOnTheNextRun(): void
    {
        $this->registry->register($this->consumer(
            static fn(CandidateMessage $m): AnalysisResult => AnalysisResult::proposing(
                new MessageCandidate('LOC-1', 'Une location', 'sender_window', 'Parce que.')
            )
        ));

        $this->addMessage(10, messageId: 'msg@example.be');
        $this->sync();

        $messageId = $this->messageRepository->findIdByMessageId($this->mailboxId, 'msg@example.be');
        $this->assertNotNull($messageId);
        $this->messageRepository->dismissCandidate($messageId, 'rental', 'LOC-1', 0, new \DateTimeImmutable());

        // A re-read after a renumbering offers the same message again, and
        // the consumer proposes the same thing again. Setting it aside was
        // a human decision; a technical job must not undo it (A3/D10).
        $this->mailboxRepository->saveCursor(
            $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->forUidValidity(99)
        );
        $this->sync();

        $this->assertFalse($this->messageRepository->hasActiveCandidates($messageId));
    }

    // ── Batching and folders ────────────────────────────────────────────

    public function testOneRunIsBoundedAndTheNextPicksUpWhereItStopped(): void
    {
        $this->registry->register($this->claimEverything());
        for ($uid = 1; $uid <= MailboxSyncService::BATCH_SIZE + 10; $uid++) {
            $this->addMessage($uid, messageId: 'msg-' . $uid . '@example.be');
        }

        $first = $this->sync();
        $this->assertSame(MailboxSyncService::BATCH_SIZE, $first->messagesSeen);

        $second = $this->sync();
        $this->assertSame(10, $second->messagesSeen);
        $this->assertSame(MailboxSyncService::BATCH_SIZE + 10, $this->countMessages());
    }

    public function testEveryWatchedFolderIsPolled(): void
    {
        $this->mailboxRepository->update(
            $this->mailboxId,
            'imap.test',
            993,
            'ssl',
            'locations@unite.be',
            ['INBOX', 'INBOX/Locations'],
            true
        );

        $this->registry->register($this->claimEverything());
        $this->addMessage(1, messageId: 'a@example.be', folder: 'INBOX');
        $this->addMessage(1, messageId: 'b@example.be', folder: 'INBOX/Locations');

        $this->sync();

        $this->assertSame(2, $this->countMessages());
    }

    public function testAFolderIsExaminedBeforeItIsRead(): void
    {
        // EXAMINE is the read-only open. Reading a folder without first
        // asking for its UIDVALIDITY would make the cursor meaningless.
        $this->registry->register($this->claimEverything());
        $this->addMessage(10);

        $this->sync();

        // A folder never read is a first read (D11): the selection, then
        // the retained messages by name — both after the EXAMINE.
        $examineIndex = array_search('folderState:INBOX', $this->client->calls, true);
        $selectIndex = array_search('firstReadSelection:INBOX:2026-07-12:5000', $this->client->calls, true);
        $fetchIndex = array_search('fetchUids:INBOX:1', $this->client->calls, true);
        $this->assertIsInt($examineIndex);
        $this->assertIsInt($selectIndex);
        $this->assertIsInt($fetchIndex);
        $this->assertLessThan($selectIndex, $examineIndex);
        $this->assertLessThan($fetchIndex, $selectIndex);
    }

    public function testTheConnectionIsAlwaysClosed(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessage(10);

        $this->sync();

        $this->assertFalse($this->client->isConnected());
        $this->assertContains('disconnect', $this->client->calls);
    }

    // ── Failures (ARCHITECTURE.md §8.58) ────────────────────────────────

    public function testATlsFailureIsRecordedInPlainLanguageAndNeverSwallowed(): void
    {
        $this->registry->register($this->claimEverything());
        $this->client->failNextConnect(new \RuntimeException('SSL certificate verify failed'));

        $outcome = $this->sync();

        $this->assertTrue($outcome->isFailure());
        $mailbox = $this->mailboxRepository->findById($this->mailboxId);
        $this->assertNotNull($mailbox);
        $this->assertSame(\Modules\InboundMail\Mailbox\SyncState::ERROR, $mailbox->syncState);
        $this->assertNotNull($mailbox->lastError);
        $this->assertStringContainsString('certificat', $mailbox->lastError);
    }

    public function testARecordedFailureNeverCarriesTheCredential(): void
    {
        $this->registry->register($this->claimEverything());
        $this->client->failNextConnect(
            new \RuntimeException('LOGIN failed for locations@unite.be with password un-mot-de-passe')
        );

        $this->sync();

        $mailbox = $this->mailboxRepository->findById($this->mailboxId);
        $this->assertNotNull($mailbox);
        $this->assertNotNull($mailbox->lastError);
        $this->assertStringNotContainsString('un-mot-de-passe', $mailbox->lastError);
    }

    public function testASuccessfulRunClearsAPreviousError(): void
    {
        $this->registry->register($this->claimEverything());
        $this->client->failNextConnect(new \RuntimeException('timeout'));
        $this->sync();

        $this->addMessage(10);
        $this->sync();

        $mailbox = $this->mailboxRepository->findById($this->mailboxId);
        $this->assertNotNull($mailbox);
        $this->assertSame(\Modules\InboundMail\Mailbox\SyncState::OK, $mailbox->syncState);
        $this->assertNull($mailbox->lastError);
        $this->assertNotNull($mailbox->lastSyncedAt);
    }

    public function testAConsumerThatThrowsDoesNotStopTheRun(): void
    {
        $this->registry->register($this->consumer(static function (): ?MessageClaim {
            throw new \RuntimeException('bug dans le module consommateur');
        }));
        $this->registry->register($this->claimEverything());
        $this->addMessage(10);

        $outcome = $this->sync();

        $this->assertFalse($outcome->isFailure());
        $this->assertSame(1, $this->countMessages());
    }

    public function testADisabledMailboxIsNeverPolled(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessage(10);
        $this->mailboxRepository->setEnabled($this->mailboxId, false);

        $report = $this->service->syncAll(new \DateTimeImmutable('2027-07-12 10:00:00'));

        $this->assertSame([], $report->all());
        $this->assertSame(0, $this->countMessages());
    }

    public function testOneFailingMailboxDoesNotCostTheOthersTheirMail(): void
    {
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $this->registry->register($this->claimEverything());

        $second = $this->mailboxRepository->create(
            ProviderType::FAKE,
            'imap.test',
            993,
            'ssl',
            'secretariat@unite.be',
            'mdp',
            ['INBOX'],
            true
        );

        $this->addMessage(10);
        $this->client->failNextConnect(new \RuntimeException('timeout'));

        $report = $this->service->syncAll(new \DateTimeImmutable('2027-07-12 10:00:00'));

        $this->assertNotNull($report->forMailbox($this->mailboxId));
        $this->assertNotNull($report->forMailbox($second));
        $this->assertSame(1, $report->failureCount());
        $this->assertSame(1, $report->totalStored(), 'The healthy box must still have collected.');
        $events = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'inbound_mailbox_sync_failed'")->fetchAll();
        self::assertCount(1, $events);
        self::assertSame($this->mailboxId, json_decode($events[0]['context'], true, 512, JSON_THROW_ON_ERROR)['mailbox_id']);
    }

    // ── Attachments (§7.8) ──────────────────────────────────────────────

    private function addMessageWithPdf(int $uid): void
    {
        $this->addMessageWithAttachment($uid, 'pdf@b', self::pdfBytes(), 'contrat.pdf');
    }

    /**
     * A message whose only "attachment" is the sender's signature image:
     * inline, and referenced by the HTML through its Content-ID.
     */
    private function addMessageWithSignatureLogo(int $uid): void
    {
        $this->client->addRawMessage('INBOX', $uid, implode("\r\n", [
            'From: Jeanne Martin <jeanne@example.be>',
            'Subject: Bonjour',
            'Message-ID: <logo@b>',
            'Date: Mon, 12 Jul 2027 09:30:00 +0200',
            'Content-Type: multipart/related; boundary="frontier"',
            '',
            '--frontier',
            'Content-Type: text/html',
            '',
            '<p>Bonjour<img src="cid:logo123"></p>',
            '--frontier',
            'Content-Type: image/png',
            'Content-ID: <logo123>',
            'Content-Disposition: inline; filename="logo.png"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode(self::tinyPngBytes()),
            '--frontier--',
        ]));
    }

    /** A 1×1 PNG — a decoration by pixel count, whatever it weighs. */
    private static function tinyPngBytes(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            true
        );
    }

    private function addMessageWithAttachment(
        int $uid,
        string $messageId,
        string $bytes,
        string $filename,
        ?\DateTimeImmutable $receivedAt = null
    ): void {
        $this->client->addRawMessage('INBOX', $uid, implode("\r\n", [
            'From: Jeanne Martin <jeanne@example.be>',
            'Subject: Document',
            'Message-ID: <' . $messageId . '>',
            'Date: Mon, 12 Jul 2027 09:30:00 +0200',
            'Content-Type: multipart/mixed; boundary="frontier"',
            '',
            '--frontier',
            'Content-Type: text/plain',
            '',
            'Voici le document.',
            '--frontier',
            'Content-Type: application/octet-stream',
            'Content-Disposition: attachment; filename="' . $filename . '"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode($bytes),
            '--frontier--',
        ]), $receivedAt);
    }

    private static function pdfBytes(): string
    {
        return "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
    }

    /**
     * A pass stopped between a message and its attachments (issue #1466):
     * the database went away on the second file, so the folder stopped
     * with its cursor unsaved. The next pass finds the message by its
     * Message-ID, sees its attachments unfinished, and writes the one that
     * is missing — not the one already there a second time.
     */
    public function testAPassStoppedBetweenAMessageAndItsAttachmentsIsFinishedByTheNext(): void
    {
        $journal = new JournalService(new JournalRepository($this->pdo));
        $consumer = $this->claimEverything();
        $this->registry->register($consumer);
        $this->addMessageWithAttachments(10, 'coupe@example.be', 2);
        $this->service = $this->createSyncService(
            journal: $journal,
            uploadHandler: $this->uploadHandlerFailingOnCall(2, self::serverGoneAway())
        );

        $this->assertTrue($this->sync()->isFailure(), 'a database gone away stops the folder');
        $id = (int) $this->messageRepository->findIdByMessageId($this->mailboxId, 'coupe@example.be');
        $this->assertTrue($this->messageRepository->attachmentsPending($id));
        $this->assertSame(1, $this->attachmentRows($id));
        $this->assertSame(0, $this->messageRepository->countLinks($id), 'no association before its attachments');
        $this->assertSame([], $consumer->linked);
        $this->assertSame([], $this->messageRepository->findMessagesAwaitingStoredAnalysis(10), 'not analysed half-written');

        $this->abandonAttachmentClaims();
        $this->service = $this->createSyncService(journal: $journal);
        $this->sync();

        $this->assertFalse($this->messageRepository->attachmentsPending($id));
        $this->assertSame(1, $this->countMessages());
        $this->assertSame(2, $this->attachmentRows($id));
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
        $this->assertSame(1, $this->messageRepository->countLinks($id));
        $this->assertCount(1, $consumer->linked, 'the consumer files the message once, with every attachment');
        $this->assertCount(2, $consumer->linked[0][0]->attachments);
        $this->assertSame([$id], $this->messageRepository->findMessagesAwaitingStoredAnalysis(10));
        $this->assertJournalContexts(
            [['message_id' => $id, 'mailbox_id' => $this->mailboxId, 'stored' => 1, 'omitted' => 0]],
            'inbound_attachments_resumed'
        );
    }

    /**
     * A message whose attachments stop every pass that resumes them (#1466
     * review) — a process killed on them each time, or a server that fails
     * on them each time. Every resume takes the claim afresh, so it never
     * grows old enough for anything else to give up; resumed forever, it
     * would hold its folder behind it. After `MAX_ATTACHMENT_RESUMES` the
     * pass gives them up, says so, links the message and reads on.
     */
    public function testAMessageWhoseAttachmentsStopEveryResumeIsGivenUpAndTheFolderReadOn(): void
    {
        $journal = new JournalService(new JournalRepository($this->pdo));
        $consumer = $this->claimEverything();
        $this->registry->register($consumer);
        $this->addMessageWithAttachments(10, 'poison@example.be', 2);
        $this->addMessage(11, messageId: 'derriere@example.be');
        // A box already read up to UID 5: both arrive as new mail, in order.
        $this->mailboxRepository->saveCursor(new \Modules\InboundMail\Mailbox\FolderCursor(
            $this->mailboxId,
            'INBOX',
            $this->client->folderState('INBOX')->uidValidity,
            5
        ));
        $this->service = $this->createSyncService(
            journal: $journal,
            uploadHandler: $this->uploadHandlerFailingOnCall(2, self::serverGoneAway())
        );
        $this->sync();
        $id = (int) $this->messageRepository->findIdByMessageId($this->mailboxId, 'poison@example.be');

        for ($pass = 1; $pass <= MailboxSyncService::MAX_ATTACHMENT_RESUMES; $pass++) {
            $this->abandonAttachmentClaims();
            $this->service = $this->createSyncService(
                journal: $journal,
                uploadHandler: $this->uploadHandlerFailingOnCall(1, self::serverGoneAway())
            );
            $this->assertTrue($this->sync()->isFailure(), 'resume ' . $pass . ' stops the folder');
            $this->assertTrue($this->messageRepository->attachmentsPending($id));
        }
        $this->assertNull($this->messageRepository->findIdByMessageId($this->mailboxId, 'derriere@example.be'));

        $this->abandonAttachmentClaims();
        $this->service = $this->createSyncService(
            journal: $journal,
            uploadHandler: $this->uploadHandlerFailingOnCall(1, self::serverGoneAway())
        );
        $this->assertFalse($this->sync()->isFailure(), 'no write is tried any more');

        $this->assertFalse($this->messageRepository->attachmentsPending($id));
        $this->assertSame(1, $this->attachmentRows($id));
        $this->assertSame(1, $this->messageRepository->countLinks($id));
        $this->assertCount(2, $consumer->linked, 'called back for it, then for the one behind it');
        $this->assertNotNull(
            $this->messageRepository->findIdByMessageId($this->mailboxId, 'derriere@example.be'),
            'the folder reads on past it'
        );
        $this->assertJournalContexts(
            [['message_id' => $id, 'mailbox_id' => $this->mailboxId, 'attempts' => MailboxSyncService::MAX_ATTACHMENT_RESUMES]],
            'inbound_attachments_abandoned'
        );
    }

    /** A message whose attachments were all written is complete, and a re-read resumes nothing. */
    public function testAMessageWhoseAttachmentsAreAllWrittenIsNotResumed(): void
    {
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->registry->register($this->claimEverything());
        $this->service = $this->createSyncService(journal: $journal);
        $this->addMessageWithAttachment(10, 'entier@example.be', self::pdfBytes(), 'contrat.pdf');
        $this->sync();
        $id = (int) $this->messageRepository->findIdByMessageId($this->mailboxId, 'entier@example.be');

        $this->addMessageWithAttachment(11, 'entier@example.be', self::pdfBytes(), 'contrat.pdf');
        $this->sync();

        $this->assertFalse($this->messageRepository->attachmentsPending($id));
        $this->assertSame(1, $this->attachmentRows($id));
        $this->assertSame([], $this->journalContexts('inbound_attachments_resumed'));
    }

    /**
     * Any failure writing an attachment is an omission the message shows
     * (issue #1466) — here the `files` row the database refuses — with a
     * journal line that names no file, and no bytes left in storage/.
     */
    public function testAnAttachmentThatCannotBeWrittenIsRecordedAsOmittedAndLeavesNoFile(): void
    {
        $files = new class ($this->pdo) extends FileRepository {
            public function create(
                string $relativePath,
                string $originalName,
                string $mimeType,
                int $sizeBytes,
                string $roleMin,
                ?string $moduleId,
                ?int $createdBy,
                bool $encrypted = false,
                ?int $ownerMemberId = null,
                ?string $ownerType = null,
                ?int $ownerId = null
            ): int {
                $e = new \PDOException('SQLSTATE[22001]: Data too long for column original_name of facture.pdf');
                $e->errorInfo = ['22001', 1406, 'Data too long for column original_name'];
                throw $e;
            }
        };
        $this->registry->register($this->claimEverything());
        $this->service = $this->createSyncService(
            journal: new JournalService(new JournalRepository($this->pdo)),
            uploadHandler: \Tests\Support\EncryptingUploads::handler($files, $this->storagePath)
        );
        $this->addMessageWithAttachment(10, 'refus@example.be', self::pdfBytes(), 'facture.pdf');

        $this->assertFalse($this->sync()->isFailure());

        $id = (int) $this->messageRepository->findIdByMessageId($this->mailboxId, 'refus@example.be');
        $this->assertSame(
            [AttachmentOmission::STORAGE_ERROR->value],
            $this->pdo->query("SELECT omission_reason FROM inbound_message_attachments WHERE message_id = {$id}")
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
        $this->assertFalse($this->messageRepository->attachmentsPending($id));
        $this->assertSame([], $this->storedFiles());
        $this->assertJournalContexts(
            [['message_id' => $id, 'mailbox_id' => $this->mailboxId, 'error_class' => \PDOException::class]],
            'inbound_attachment_store_failed'
        );
        $this->assertStringNotContainsString('facture', (string) $this->pdo->query(
            "SELECT description FROM event_log WHERE event_type = 'inbound_attachment_store_failed'"
        )->fetchColumn());
    }

    /**
     * A name of 300 characters is stored, cut to what `files.original_name`
     * holds (issue #1466). The class runs again on MariaDB/MySQL
     * (`MailboxSyncServiceOnMysqlTest`), whose VARCHAR(255) refused it.
     */
    public function testAnAttachmentWithAVeryLongNameIsStoredUnderABoundedName(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'long@example.be', self::pdfBytes(), str_repeat('a', 296) . '.pdf');

        $this->sync();

        $name = (string) $this->pdo->query('SELECT original_name FROM files')->fetchColumn();
        $this->assertSame(UploadHandler::MAX_ORIGINAL_NAME, strlen($name));
        $this->assertStringEndsWith('.pdf', $name);
        $id = (int) $this->messageRepository->findIdByMessageId($this->mailboxId, 'long@example.be');
        $this->assertSame(
            [null],
            $this->pdo->query("SELECT omission_reason FROM inbound_message_attachments WHERE message_id = {$id}")
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /**
     * Messages without a Message-ID (issue #1466): all used to be stored
     * under the same empty one, so the box's unique key kept the first and
     * refused every later one. Each is kept now, and the same one read
     * again is still found rather than stored twice.
     */
    public function testMessagesWithoutAMessageIdAreEachKeptAndFoundAgain(): void
    {
        $this->registry->register($this->claimEverything());
        foreach ([10 => 'Premier', 11 => 'Second', 12 => 'Premier'] as $uid => $subject) {
            $this->client->addRawMessage('INBOX', $uid, InboundMailTestHelper::rawMessage([
                'From' => 'Jeanne Martin <jeanne@example.be>',
                'Subject' => $subject,
                'Date' => 'Mon, 12 Jul 2027 09:30:00 +0200',
                'Content-Type' => 'text/plain; charset=UTF-8',
            ], 'Sans identifiant.'));
        }

        $this->assertFalse($this->sync()->isFailure());

        $this->assertSame(2, $this->countMessages(), 'two messages, the first one read twice');
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_message_store_failed'"
        )->fetchColumn());
        $this->assertSame(12, $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->lastUid);
    }

    /**
     * A message with neither a Message-ID nor a Date: its key must not move
     * with the moment it is read, or a stopped pass is never finished and
     * every re-read stores it again (#1466 review).
     */
    public function testAMessageWithoutMessageIdOrDateIsFinishedByTheNextPass(): void
    {
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachments(10, null, 2, dated: false);
        $this->service = $this->createSyncService(
            journal: $journal,
            uploadHandler: $this->uploadHandlerFailingOnCall(2, self::serverGoneAway())
        );
        $this->assertTrue($this->sync()->isFailure());
        $id = (int) $this->pdo->query('SELECT id FROM inbound_messages')->fetchColumn();
        $this->assertTrue($this->messageRepository->attachmentsPending($id));

        usleep(1_100_000); // a missing Date: reads as "now", to the second
        $this->abandonAttachmentClaims();
        $this->service = $this->createSyncService(journal: $journal);
        $this->sync();

        $this->assertSame(1, $this->countMessages());
        $this->assertFalse($this->messageRepository->attachmentsPending($id));
        $this->assertSame(2, $this->attachmentRows($id));
    }

    /**
     * The scheduled relève and « Relever le courrier maintenant » reading the
     * same box at once (#1466 review): while one pass holds a fresh claim on
     * a message's attachments, the other writes none of them and stops the
     * folder short of it, without failing the box; once the claim is
     * abandoned, a pass finishes it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('readPaths')]
    public function testAPassLeavesAMessageWhoseAttachmentsAnotherPassIsWriting(bool $firstRead): void
    {
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachments(10, 'en-cours@example.be', 2);
        $this->addMessage(11, messageId: 'suivant@example.be');
        if (!$firstRead) {
            // A box already read up to UID 5: both arrive as new mail.
            $this->mailboxRepository->saveCursor(new \Modules\InboundMail\Mailbox\FolderCursor(
                $this->mailboxId,
                'INBOX',
                $this->client->folderState('INBOX')->uidValidity,
                5
            ));
        }
        $this->service = $this->createSyncService(
            journal: $journal,
            uploadHandler: $this->uploadHandlerFailingOnCall(2, self::serverGoneAway())
        );
        $this->sync();
        $id = (int) $this->messageRepository->findIdByMessageId($this->mailboxId, 'en-cours@example.be');

        // The claim of the pass that created it is still fresh: a live pass.
        $this->service = $this->createSyncService(journal: $journal);
        $this->assertFalse($this->sync()->isFailure(), 'two passes meeting is not a failure');

        $this->assertSame(1, $this->attachmentRows($id), 'nothing written over the other pass');
        $this->assertTrue($this->messageRepository->attachmentsPending($id));
        $cursor = $this->mailboxRepository->findCursor($this->mailboxId, 'INBOX');
        if ($firstRead) {
            $this->assertSame([10, 11], $cursor->nextPending(10), 'both stay on the first read\'s list');
        } else {
            $this->assertSame(5, $cursor->lastUid, 'the cursor stays short of it');
        }
        $this->assertNull($this->messageRepository->findIdByMessageId($this->mailboxId, 'suivant@example.be'));
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_message_store_failed'"
        )->fetchColumn());

        $this->abandonAttachmentClaims();
        $this->sync();

        $this->assertSame(2, $this->attachmentRows($id));
        $this->assertFalse($this->messageRepository->attachmentsPending($id));
        $this->assertNotNull($this->messageRepository->findIdByMessageId($this->mailboxId, 'suivant@example.be'));
        $this->assertFalse($this->mailboxRepository->findCursor($this->mailboxId, 'INBOX')->hasPending());
    }

    /**
     * A claim is dated when it is taken, not when the pass started (#1466
     * review): one taken late in a long pass, stamped with the pass's start,
     * would be born already old and a concurrent pass could take it over
     * while it is still being written.
     */
    public function testAnAttachmentClaimIsDatedWhenItIsTaken(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachments(10, 'premier@example.be', 1);
        $this->addMessageWithAttachments(11, 'second@example.be', 2);
        $this->service = $this->createSyncService(
            uploadHandler: $this->uploadHandlerFailingOnCall(2, self::serverGoneAway(), slowOn: 1)
        );
        $this->sync();

        // The first message's file is slow; the second's first attachment
        // is the same file, kept once, and its second one fails: the message
        // left pending was created a second into the pass.
        $claims = $this->pdo->query(
            'SELECT attachments_claimed_at FROM inbound_messages WHERE attachments_pending = 1'
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $claims);
        $claimedAt = (string) $claims[0];
        $this->assertGreaterThan(
            '2027-07-12 10:00:00',
            $claimedAt,
            'the pass\'s clock moved on by the second the first message took'
        );
    }

    /** @return array<string, array{bool}> */
    public static function readPaths(): array
    {
        return ['new mail above the cursor' => [false], 'a first read\'s retained messages' => [true]];
    }

    /**
     * Something that is not a failing database server, thrown while the
     * attachments are written (#1466 review): the message is skipped for
     * good, so it must not stay pending — unlinked and out of the deferred
     * analysis. Its associations are made and called back, and the failure
     * is journalled as any other.
     */
    public function testAFailureWhileWritingAttachmentsLeavesTheMessageLinkedAndComplete(): void
    {
        $this->messageRepository = new class ($this->pdo, $this->encryption) extends InboundMessageRepository {
            public function addAttachment(
                int $messageId,
                int $fileId,
                string $filename,
                string $mimeType,
                int $sizeBytes,
                string $contentHash,
                ?\DateTimeImmutable $intakeChargedAt = null
            ): int {
                throw new \RuntimeException('bug');
            }
        };
        $consumer = $this->claimEverything();
        $this->registry->register($consumer);
        $this->service = $this->createSyncService(journal: new JournalService(new JournalRepository($this->pdo)));
        $this->addMessageWithAttachments(10, 'panne@example.be', 2);

        $this->assertFalse($this->sync()->isFailure());

        $id = (int) $this->messageRepository->findIdByMessageId($this->mailboxId, 'panne@example.be');
        $this->assertFalse($this->messageRepository->attachmentsPending($id));
        $this->assertSame(1, $this->messageRepository->countLinks($id));
        $this->assertCount(1, $consumer->linked);
        $this->assertSame([$id], $this->messageRepository->findMessagesAwaitingStoredAnalysis(10));
        $this->assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_message_store_failed'"
        )->fetchColumn());
    }

    /** Every claim on attachments made older than any pass can live: the pass that made it died. */
    private function abandonAttachmentClaims(): void
    {
        $this->pdo->exec(
            "UPDATE inbound_messages SET attachments_claimed_at = '2027-07-12 09:00:00'"
            . ' WHERE attachments_claimed_at IS NOT NULL'
        );
    }

    /**
     * An UploadHandler that throws $failure on its $call-th file, and stores
     * every other — its $slowOn-th one a little over a second late.
     */
    private function uploadHandlerFailingOnCall(int $call, \Throwable $failure, int $slowOn = 0): UploadHandler
    {
        return new class (new FileRepository($this->pdo), $this->storagePath, $call, $failure, $slowOn) extends UploadHandler {
            private int $calls = 0;

            public function __construct(
                FileRepository $files,
                string $storagePath,
                private readonly int $failOn,
                private readonly \Throwable $failure,
                private readonly int $slowOn
            ) {
                parent::__construct(
                    $files,
                    $storagePath,
                    null,
                    new \Core\File\EncryptedFileStorageService(
                        $files,
                        \Tests\Support\EncryptingUploads::encryption(),
                        $storagePath
                    )
                );
            }

            public function handle(
                array $uploadedFile,
                string $subDirectory,
                array $allowedMimes,
                int $maxSizeBytes,
                string $roleMin,
                ?string $moduleId = null,
                ?int $createdBy = null,
                ?string $ownerType = null,
                ?int $ownerId = null,
                bool $reencodeImages = true,
                bool $encryptAtRest = false
            ): int {
                if (++$this->calls === $this->failOn) {
                    throw $this->failure;
                }
                if ($this->calls === $this->slowOn) {
                    usleep(1_100_000);
                }

                return parent::handle(
                    $uploadedFile, $subDirectory, $allowedMimes, $maxSizeBytes, $roleMin,
                    $moduleId, $createdBy, $ownerType, $ownerId, $reencodeImages, $encryptAtRest
                );
            }
        };
    }

    /**
     * The bytes a stored attachment holds — decrypted: every attachment is
     * encrypted at rest (issue #1733), and none is ever on disk in clear.
     */
    private function storedBytes(\Core\File\FileRecord $file): string
    {
        $this->assertTrue($file->encrypted);

        return (new \Core\File\EncryptedFileStorageService(
            new FileRepository($this->pdo),
            \Tests\Support\EncryptingUploads::encryption(),
            $this->storagePath
        ))->retrieve($file->id);
    }

    private static function serverGoneAway(): \PDOException
    {
        $e = new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        $e->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

        return $e;
    }

    private function attachmentRows(int $messageId): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM inbound_message_attachments WHERE message_id = {$messageId}"
        )->fetchColumn();
    }

    /**
     * The contexts journalled under $type, each with its keys sorted: MySQL
     * stores a JSON column with its object keys reordered, so the order they
     * were written in is not what comes back.
     *
     * @return list<array<string, mixed>>
     */
    private function journalContexts(string $type): array
    {
        $stmt = $this->pdo->prepare('SELECT context FROM event_log WHERE event_type = ? ORDER BY id');
        $stmt->execute([$type]);

        return array_map(
            static function (string $json): array {
                $context = (array) json_decode($json, true);
                ksort($context);

                return $context;
            },
            $stmt->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /**
     * $expected against the contexts journalled under $type, whatever the
     * order of their keys and with their types compared strictly.
     *
     * @param list<array<string, mixed>> $expected
     */
    private function assertJournalContexts(array $expected, string $type): void
    {
        $this->assertSame(
            array_map(static function (array $context): array {
                ksort($context);

                return $context;
            }, $expected),
            $this->journalContexts($type)
        );
    }

    /** @return list<string> every file left under storage/ */
    private function storedFiles(): array
    {
        if (!is_dir($this->storagePath)) {
            return [];
        }
        $found = [];
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storagePath, \FilesystemIterator::SKIP_DOTS)
        ) as $entry) {
            $found[] = $entry->getPathname();
        }

        return $found;
    }

    public function testAnAcceptedAttachmentBecomesAStoredFile(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'a@b', self::pdfBytes(), 'contrat.pdf');

        $this->sync();

        $messages = $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4');
        $this->assertTrue($messages[0]->hasAttachments());
        $this->assertSame('contrat.pdf', $messages[0]->attachments[0]->filename);
        $this->assertSame('application/pdf', $messages[0]->attachments[0]->mimeType);
    }

    public function testTheStoredFileIsNotNamedAfterWhatTheSenderCalledIt(): void
    {
        // The name is a label; the file on disk gets a generated one, which
        // is what stops a crafted filename from deciding anything.
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'a@b', self::pdfBytes(), '../../evil.pdf');

        $this->sync();

        $path = (string) $this->pdo->query('SELECT relative_path FROM files LIMIT 1')->fetchColumn();
        $this->assertStringStartsWith('inbound_mail/attachments/', $path);
        $this->assertStringNotContainsString('..', $path);
        $this->assertStringNotContainsString('evil', $path);
    }

    public function testAStoredAttachmentIsNeverPublic(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'a@b', self::pdfBytes(), 'contrat.pdf');

        $this->sync();

        $roleMin = (string) $this->pdo->query('SELECT role_min FROM files LIMIT 1')->fetchColumn();
        $this->assertSame('intendant', $roleMin);
    }

    public function testARefusedAttachmentDoesNotCostTheMessageAroundIt(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'a@b', "PK\x03\x04" . str_repeat("\x00", 60), 'archive.zip');

        $this->sync();

        $messages = $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4');
        $this->assertCount(1, $messages, 'The message itself must still be stored.');
        $this->assertFalse($messages[0]->hasAttachments(), 'Nothing openable was kept.');
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());

        // But the reader is TOLD, rather than shown one attachment fewer
        // than the sender sent and left to wonder who dropped it.
        $this->assertTrue($messages[0]->hasOmittedAttachments());
        $omitted = $messages[0]->omittedAttachments[0];
        $this->assertSame('archive.zip', $omitted->filename);
        $this->assertSame(AttachmentOmission::MIME_REJECTED, $omitted->reason);
        $this->assertStringContainsString('boîte d\'origine', $omitted->explanation());
    }

    public function testTheSameFileArrivingTwiceIsStoredOnce(): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'a@b', self::pdfBytes(), 'contrat.pdf');
        $this->addMessageWithAttachment(11, 'c@d', self::pdfBytes(), 'contrat.pdf');

        $this->sync();

        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM inbound_message_attachments')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
    }

    public function testAnIncomingJpegLosesGpsAndIsStoredUpright(): void
    {
        $source = $this->jpegWithGps();
        $this->assertArrayHasKey('GPSLatitude', $this->exifOf($source));
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'gps@b', $source, 'photo.jpeg');

        $this->sync();

        $photo = $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4')[0]->attachments[0];
        $file = (new FileRepository($this->pdo))->findById($photo->fileId);
        $this->assertNotNull($file);
        $bytes = $this->storedBytes($file);
        $this->assertSame('image/jpeg', $file->mimeType);
        $this->assertStringNotContainsString('Exif', $bytes);
        $this->assertArrayNotHasKey('GPSLatitude', $this->exifOf($bytes));
        $this->assertSame([300, 400], array_slice(getimagesizefromstring($bytes), 0, 2));
        $this->assertSame('intendant', $file->roleMin);
        $this->assertSame('inbound_message', $file->ownerType);
    }

    public function testHeicIsConvertedAndKeepsItsOriginalHashAcrossTwoMessages(): void
    {
        $source = $this->heicBytes();
        $decoded = $this->jpegWithGps();
        $this->service = $this->createSyncService(new PhotoNormalizer(function (string $bytes) use ($source, $decoded): string {
            $this->assertSame($source, $bytes);
            return $decoded;
        }));
        $consumer = $this->claimEverything();
        $this->registry->register($consumer);
        $this->addMessageWithAttachment(10, 'heic-a@b', $source, 'IMG_0001.HEIC');
        $this->addMessageWithAttachment(11, 'heic-b@b', $source, 'IMG_0001.HEIC');

        $this->sync();

        $messages = $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4');
        $this->assertCount(2, $messages);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
        $first = $messages[0]->attachments[0];
        foreach ($messages as $message) {
            $this->assertSame($first->fileId, $message->attachments[0]->fileId);
            $this->assertSame('image/jpeg', $message->attachments[0]->mimeType);
            $this->assertSame('IMG_0001.jpg', $message->attachments[0]->filename);
        }
        $file = (new FileRepository($this->pdo))->findById($first->fileId);
        $this->assertNotNull($file);
        $this->assertSame('image/jpeg', $file->mimeType);
        $this->assertStringEndsWith('.jpg.enc', $file->relativePath);
        $this->assertTrue($file->encrypted, 'an attachment is encrypted at rest (issue #1733)');
        $bytes = $this->storedBytes($file);
        $this->assertStringNotContainsString('PRIVATE-GPS-METADATA', $bytes);
        $this->assertArrayNotHasKey('GPSLatitude', $this->exifOf($bytes));
        $hashes = $this->pdo->query('SELECT content_hash FROM inbound_message_attachments')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([hash('sha256', $source), hash('sha256', $source)], $hashes);
        $this->assertSame('image/jpeg', $consumer->linked[0][0]->attachments[0]->mimeType);
    }

    public function testHeicWithoutADecoderIsOmittedAndTheMessageSurvives(): void
    {
        $this->service = $this->createSyncService(new PhotoNormalizer(null));
        $this->assertImageIsOmitted($this->heicBytes(), 'photo.heic');
    }

    /** #2017: PostScript dressed as HEIC, through the server's own converter. */
    public function testAPostScriptFileThatPassesForHeicIsOmittedAndTheMessageSurvives(): void
    {
        if (!PhotoNormalizer::serverReadsHeic()) {
            $this->markTestSkipped('This server\'s ImageMagick does not read HEIC.');
        }

        $this->service = $this->createSyncService(PhotoNormalizer::forThisServer());
        $this->assertImageIsOmitted(
            "%!\x00\x18ftypheic\x00\x00\x00\x00mif1heic\n"
            . "newpath 10 10 moveto 100 10 lineto 100 100 lineto closepath fill showpage\n",
            'photo.heic'
        );
    }

    public function testNormalizedPhotoBytesAndQuotaMatchTheOneStoredFile(): void
    {
        $image = imagecreatetruecolor(400, 300);
        for ($x = 0; $x < 400; $x += 4) {
            imagefilledrectangle($image, $x, 0, $x + 3, 299, ($x % 256) << 16 | (($x * 7) % 256) << 8 | 90);
        }
        ob_start();
        imagepng($image);
        $source = (string) ob_get_clean();
        imagedestroy($image);
        $prepared = (new PhotoNormalizer())->normalize($source);
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'quota-a@b', $source, 'photo.png');
        $this->addMessageWithAttachment(11, 'quota-b@b', $source, 'photo.png');

        $this->sync();

        $messages = $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4');
        $file = (new FileRepository($this->pdo))->findById($messages[0]->attachments[0]->fileId);
        if ($file === null) {
            throw new \RuntimeException('The synchronized photo has no stored file.');
        }
        $stored = $this->storedBytes($file);
        $quota = new \Modules\InboundMail\Service\StorageQuotaService(
            $this->messageRepository,
            new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo))
        );
        $remaining = $quota->quotaBytes() - strlen($stored);
        $hashes = $this->pdo->query('SELECT content_hash FROM inbound_message_attachments')->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertSame(
            [
                hash('sha256', $prepared), strlen($prepared), [strlen($prepared), strlen($prepared)],
                strlen($prepared), 1, [hash('sha256', $source), hash('sha256', $source)], true, false,
            ],
            [
                hash('sha256', $stored), $file->sizeBytes,
                array_map(static fn(InboundMessage $message): int => $message->attachments[0]->sizeBytes, $messages),
                $this->messageRepository->totalStoredBytes(),
                (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn(), $hashes,
                $quota->accepts($remaining), $quota->accepts($remaining + 1),
            ]
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('otherImageFormats')]
    public function testOtherImageFormatsAreStoredAndAnnouncedAsJpeg(string $format, string $filename): void
    {
        $image = imagecreatetruecolor(400, 300);
        ob_start();
        if ($format === 'png') {
            imagepng($image);
        } else {
            imagewebp($image, null, 85);
        }
        $bytes = (string) ob_get_clean();
        imagedestroy($image);
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'image@b', $bytes, $filename);

        $this->sync();

        $attachment = $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4')[0]->attachments[0];
        $this->assertSame('image/jpeg', $attachment->mimeType);
        $this->assertSame('photo.jpg', $attachment->filename);
        $file = (new FileRepository($this->pdo))->findById($attachment->fileId);
        $this->assertNotNull($file);
        $this->assertSame('image/jpeg', $file->mimeType);
        $stored = $this->storedBytes($file);
        $this->assertSame('image/jpeg', (new \finfo(FILEINFO_MIME_TYPE))->buffer($stored));
    }

    public static function otherImageFormats(): iterable
    {
        yield 'PNG' => ['png', 'photo.PNG'];
        yield 'WebP' => ['webp', 'photo.webp'];
    }

    public function testAnUnreadableJpegIsOmittedInsteadOfRetainingItsMetadata(): void
    {
        $source = substr($this->jpegWithGps(), 0, 300);
        $this->assertSame('image/jpeg', (new \finfo(FILEINFO_MIME_TYPE))->buffer($source));
        $this->assertImageIsOmitted($source, 'abimee.jpg');
    }

    private function assertImageIsOmitted(string $bytes, string $filename): void
    {
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'omitted@b', $bytes, $filename);

        $this->sync();

        $messages = $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4');
        $this->assertCount(1, $messages);
        $this->assertFalse($messages[0]->hasAttachments());
        $this->assertCount(1, $messages[0]->omittedAttachments);
        $omitted = $messages[0]->omittedAttachments[0];
        $this->assertSame($filename, $omitted->filename);
        $this->assertSame(AttachmentOmission::IMAGE_UNREADABLE, $omitted->reason);
        $this->assertStringContainsString('boîte d\'origine', $omitted->explanation());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
    }

    private function heicBytes(): string
    {
        return pack('N', 24) . 'ftypheic' . pack('N', 0) . 'mif1heic' . str_repeat("\x00", 64) . 'PRIVATE-GPS-METADATA';
    }

    /** A real little-endian EXIF segment with orientation and GPS latitude. */
    private function jpegWithGps(): string
    {
        $image = imagecreatetruecolor(400, 300);
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);
        $make = "ScoutCam\x00";
        $makeOffset = 8 + 2 + 3 * 12 + 4;
        $gpsOffset = $makeOffset + strlen($make) + (strlen($make) % 2);
        $latitudeOffset = $gpsOffset + 2 + 2 * 12 + 4;
        $tiff = 'II' . pack('v', 0x002A) . pack('V', 8)
            . pack('v', 3)
            . pack('vvVV', 0x010F, 2, strlen($make), $makeOffset)
            . pack('vvV', 0x0112, 3, 1) . pack('vv', 6, 0)
            . pack('vvVV', 0x8825, 4, 1, $gpsOffset)
            . pack('V', 0) . $make . str_repeat("\x00", strlen($make) % 2)
            . pack('v', 2)
            . pack('vvV', 0x0001, 2, 2) . "N\x00\x00\x00"
            . pack('vvVV', 0x0002, 5, 3, $latitudeOffset)
            . pack('V', 0) . pack('VVVVVV', 50, 1, 50, 1, 0, 1);
        $payload = "Exif\x00\x00" . $tiff;
        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    /** @return array<string, mixed> */
    private function exifOf(string $bytes): array
    {
        $stream = fopen('php://memory', 'r+b');
        $this->assertNotFalse($stream);
        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $exif = @exif_read_data($stream);
            return is_array($exif) ? $exif : [];
        } finally {
            fclose($stream);
        }
    }

    // ── When storing an attachment cannot happen ───────────────────────

    /**
     * The disk is full when an attachment arrives: `UploadHandler` refuses
     * the write before a byte lands. A refused file is a dropped file,
     * never a failed synchronisation — the message is stored, the reader
     * is told why the file is missing, and the box is not reported as
     * failing.
     */
    public function testAnAttachmentTheDiskHasNoRoomForIsRecordedAsAStorageFailure(): void
    {
        // `DiskBudget` charges a declared quota for the whole installation
        // around `storage/`, so it gets an installation of its own rather
        // than the system temp directory.
        $storage = $this->storagePath . '/installation/storage';
        mkdir($storage, 0777, true);
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $settings->register(\Core\Storage\DiskBudget::QUOTA_SETTING, '', 'text', 'Quota', 'Quota');
        $settings->set(\Core\Storage\DiskBudget::QUOTA_SETTING, '1 Mo');
        $this->service = $this->syncServiceWith(\Tests\Support\EncryptingUploads::handler(
            new FileRepository($this->pdo),
            $storage,
            new \Core\Storage\DiskBudget($storage, $settings)
        ));
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'disque@b', self::pdfBytes(), 'contrat.pdf');

        $outcome = $this->sync();

        $this->assertFalse($outcome->isFailure());
        $this->assertSame(1, $outcome->messagesStored);
        $messages = $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4');
        $this->assertCount(1, $messages, 'the message itself is kept');
        $this->assertFalse($messages[0]->hasAttachments());
        $omitted = $messages[0]->omittedAttachments[0];
        $this->assertSame('contrat.pdf', $omitted->filename);
        $this->assertSame(AttachmentOmission::STORAGE_ERROR, $omitted->reason);
        $this->assertSame(
            "Échec de l'enregistrement. Le message est bien arrivé ; le fichier n'a pas été conservé "
                . "et reste disponible dans la boîte d'origine.",
            $omitted->explanation()
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
        $this->assertNull($this->mailboxRepository->findById($this->mailboxId)?->lastError);
    }

    /**
     * The module's ceiling is reached and the emergency purge that follows
     * cannot delete what it chose: the database refuses. The refusal of the
     * new file still stands, and the synchronisation still completes —
     * a purge or an alert failing must not cost the unit the rest of its
     * mail.
     */
    public function testAnEmergencyPurgeTheDatabaseRefusesDoesNotCostTheSynchronisation(): void
    {
        // An older message nobody claims, holding 2 MiB against a 1 MiB
        // ceiling: the first candidate for the emergency purge.
        $old = $this->messageRepository->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: 1,
            messageId: 'vieux@b',
            inReplyTo: null,
            subject: 'Ancien',
            fromEmail: 'paul@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2027-01-04 09:00:00')
        );
        $this->messageRepository->addAttachment(
            $old,
            4242,
            'ancien.pdf',
            'application/pdf',
            2 * 1024 * 1024,
            str_repeat('a', 64)
        );
        $this->refuseDeletingAttachments();

        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $settings->register(
            \Modules\InboundMail\Service\StorageQuotaService::SETTING_QUOTA_MB,
            '500',
            'number',
            'Quota',
            'Quota',
            'inbound_mail'
        );
        $settings->set(\Modules\InboundMail\Service\StorageQuotaService::SETTING_QUOTA_MB, '1', 'inbound_mail');
        $this->service = $this->syncServiceWith(
            \Tests\Support\EncryptingUploads::handler(new FileRepository($this->pdo), $this->storagePath),
            new \Modules\InboundMail\Service\StorageQuotaService($this->messageRepository, $settings)
        );
        $this->registry->register($this->claimEverything());
        $this->addMessageWithAttachment(10, 'nouveau@b', self::pdfBytes(), 'contrat.pdf');

        $outcome = $this->sync();

        $this->assertFalse($outcome->isFailure());
        $this->assertSame(1, $outcome->messagesStored);
        $this->assertNull($this->mailboxRepository->findById($this->mailboxId)?->lastError);
        $messages = $this->messageRepository->findForReference('rental', 'LOC-K7Q2M4');
        $this->assertCount(1, $messages);
        $this->assertSame(AttachmentOmission::QUOTA_EXCEEDED, $messages[0]->omittedAttachments[0]->reason);
        $this->assertNotNull($this->messageRepository->findAnyForAnalysis($old), 'the purge freed nothing');
        $this->assertSame(2 * 1024 * 1024, $this->messageRepository->totalStoredBytes());
    }

    // ── Issue #1534: the reception date, one purge per pass, the budget ─

    /**
     * The server's `INTERNALDATE` is the reception date; the `Date:` the
     * sender wrote is only shown.
     */
    public function testTheReceptionDateIsTheServersAndNotTheSenders(): void
    {
        $this->addDatedMessage(10, 'Sat, 1 Jan 2090 00:00:00 +0000', new \DateTimeImmutable('2027-07-11 08:00:00'));

        $this->sync();

        $message = $this->onlyMessage();
        $this->assertSame('2027-07-11 08:00:00', $message->receivedAt?->format('Y-m-d H:i:s'));
        $this->assertSame('2090', $message->sentAt->format('Y'));
    }

    /** A server clock ahead of ours does not buy a message years of retention. */
    public function testAReceptionDateAfterThePassIsTheTimeOfThePass(): void
    {
        $this->addDatedMessage(10, 'Mon, 12 Jul 2027 09:30:00 +0200', new \DateTimeImmutable('2031-01-01 00:00:00'));

        $this->sync();

        $this->assertSame('2027-07-12 10:00:00', $this->onlyMessage()->receivedAt?->format('Y-m-d H:i:s'));
    }

    public function testWithoutAReceptionDateThePassStampsItsOwnClock(): void
    {
        $this->addDatedMessage(10, 'Sat, 1 Jan 2001 00:00:00 +0000', null);
        $seen = null;
        $this->registry->register($this->consumer(static function (CandidateMessage $m) use (&$seen): AnalysisResult {
            $seen = $m->receivedAt;

            return AnalysisResult::nothing();
        }));

        $this->sync();

        $this->assertSame('2027-07-12 10:00:00', $this->onlyMessage()->receivedAt?->format('Y-m-d H:i:s'));
        $this->assertSame('2027-07-12 10:00:00', $seen?->format('Y-m-d H:i:s'), 'the consumers are told it too');
    }

    /**
     * The audit's amplification: one purge per refused attachment let a
     * single message carrying twenty small files delete a thousand. Ten
     * refusals, in one message, make one purge.
     */
    public function testTenAttachmentsRefusedForTheQuotaMakeOnePurge(): void
    {
        $quota = $this->countingQuota(['inbound_mail_storage_quota_mb' => '1']);
        $this->preloadStoredBytes('paul@example.be', 2 * 1024 * 1024, '2027-07-01 09:00:00');
        $this->service = $this->syncServiceWith($this->uploads(), $quota);
        $this->addMessageWithAttachments(10, 'dix@b', 10);

        $this->sync();

        $omitted = $this->onlyMessage('dix@b')->omittedAttachments;
        $this->assertCount(10, $omitted);
        $this->assertSame([AttachmentOmission::QUOTA_EXCEEDED], array_values(array_unique(
            array_map(static fn($o) => $o->reason, $omitted),
            SORT_REGULAR
        )));
        $this->assertSame(1, $quota->purges);
    }

    /** And a whole pass over every box, still one. */
    public function testAPassOverEveryBoxMakesOnePurge(): void
    {
        $quota = $this->countingQuota(['inbound_mail_storage_quota_mb' => '1']);
        $this->preloadStoredBytes('paul@example.be', 2 * 1024 * 1024, '2027-07-01 09:00:00');
        $this->service = $this->syncServiceWith($this->uploads(), $quota);
        $this->mailboxRepository->create(
            ProviderType::FAKE,
            'imap.test',
            993,
            'ssl',
            'tresorerie@unite.be',
            'un-mot-de-passe',
            ['INBOX'],
            true
        );
        $this->addMessageWithAttachments(10, 'trois@b', 3);

        $this->service->syncAll(new \DateTimeImmutable('2027-07-12 10:00:00'));

        $this->assertSame(1, $quota->purges);
    }

    public function testAPassThatRefusedNothingPurgesNothing(): void
    {
        $quota = $this->countingQuota([]);
        $this->service = $this->syncServiceWith($this->uploads(), $quota);
        $this->addMessageWithPdf(10);

        $this->sync();

        $this->assertSame(0, $quota->purges);
    }

    /**
     * A sender past its day's budget has its attachments omitted — the
     * message is kept and readable — and no existing message is deleted
     * to make room for it, even with the quota itself full.
     */
    public function testASenderPastItsBudgetDeletesNothingAndIsJournalledWithoutItsAddress(): void
    {
        $quota = $this->countingQuota([
            'inbound_mail_sender_daily_mb' => '1',
            'inbound_mail_storage_quota_mb' => '1',
        ]);
        $old = $this->preloadStoredBytes('jeanne@example.be', 1024 * 1024, '2027-07-12 08:00:00');
        $this->service = $this->syncServiceWith(
            \Tests\Support\EncryptingUploads::handler(new FileRepository($this->pdo), $this->storagePath),
            $quota,
            new JournalService(new JournalRepository($this->pdo))
        );
        $this->sync();
        $this->addMessageWithPdf(10);

        $this->sync();

        $message = $this->onlyMessage('pdf@b');
        $this->assertSame(AttachmentOmission::INTAKE_BUDGET, $message->omittedAttachments[0]->reason);
        $this->assertSame([], $message->attachments);
        $this->assertSame(0, $quota->purges);
        $this->assertNotNull($this->messageRepository->findAnyForAnalysis($old));

        $entry = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'inbound_intake_budget_exceeded'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($entry);
        $this->assertSame('warning', $entry['level']);
        $this->assertStringNotContainsString('jeanne', (string) $entry['context']);
    }

    /** Another sender, the same day, is not held to the first one's budget. */
    public function testAnotherSenderStaysWithinItsOwnBudget(): void
    {
        $quota = $this->countingQuota(['inbound_mail_sender_daily_mb' => '1']);
        $this->preloadStoredBytes('paul@example.be', 1024 * 1024, '2027-07-12 08:00:00');
        $this->service = $this->syncServiceWith($this->uploads(), $quota);
        $this->sync();
        $this->addMessageWithPdf(10);

        $this->sync();

        $this->assertCount(1, $this->onlyMessage('pdf@b')->attachments);
    }

    /**
     * A pass running a day behind reads the flood with an old reception
     * date: it is held to the budget all the same. Only what the box held
     * before its first read is exempt.
     */
    public function testANewArrivalReadADayLateIsStillHeldToTheBudget(): void
    {
        $quota = $this->countingQuota(['inbound_mail_sender_daily_mb' => '1']);
        $this->preloadStoredBytes('jeanne@example.be', 1024 * 1024, '2027-07-12 08:00:00');
        $this->service = $this->syncServiceWith($this->uploads(), $quota);
        $this->sync();
        $this->addMessageWithAttachment(
            10,
            'tard@b',
            self::pdfBytes(),
            'contrat.pdf',
            new \DateTimeImmutable('2027-07-10 09:00:00')
        );

        $this->sync();

        $message = $this->onlyMessage('tard@b');
        $this->assertSame('2027-07-10 09:00:00', $message->receivedAt?->format('Y-m-d H:i:s'));
        $this->assertSame(AttachmentOmission::INTAKE_BUDGET, $message->omittedAttachments[0]->reason);
    }

    /**
     * The reviewer's case: a pass two days behind, nothing charged yet, one
     * sender's attachments read one after the other. Each is charged as it
     * is written, so the ones past the budget are omitted.
     */
    public function testLateArrivalsFromOneSenderAreChargedAsTheyAreWritten(): void
    {
        $quota = $this->countingQuota(['inbound_mail_sender_daily_mb' => '1']);
        $this->service = $this->syncServiceWith($this->uploads(), $quota);
        $this->sync();
        foreach ([10, 11, 12] as $uid) {
            $this->addMessageWithAttachment(
                $uid,
                'tard-' . $uid . '@b',
                // Distinct bytes, or the copies would deduplicate for free.
                self::pdfBytes() . str_repeat('%', 450 * 1024) . $uid,
                'scan.pdf',
                new \DateTimeImmutable('2027-07-10 09:00:00')
            );
        }

        $this->sync();

        $kept = array_map(
            fn(int $uid): int => count($this->onlyMessage('tard-' . $uid . '@b')->attachments),
            [10, 11, 12]
        );
        $this->assertSame([1, 1, 0], $kept);
        $this->assertSame(
            AttachmentOmission::INTAKE_BUDGET,
            $this->onlyMessage('tard-12@b')->omittedAttachments[0]->reason
        );
    }

    /**
     * What the box already held when it was first read is its history: no
     * sender can add to it, and today's traffic does not hold it back.
     */
    public function testAFirstReadsHistoryIsNotHeldToTheBudget(): void
    {
        $quota = $this->countingQuota(['inbound_mail_sender_daily_mb' => '1']);
        $this->preloadStoredBytes('jeanne@example.be', 1024 * 1024, '2027-07-12 08:00:00');
        $this->service = $this->syncServiceWith($this->uploads(), $quota);
        $this->addMessageWithPdf(10);

        $this->sync();

        $this->assertCount(1, $this->onlyMessage('pdf@b')->attachments);
        $this->assertSame(
            1024 * 1024,
            $this->messageRepository->intakeBytesChargedSince(
                $this->mailboxId,
                new \DateTimeImmutable('2027-07-11 10:00:00')
            ),
            'the history is not charged either: only the preloaded megabyte counts'
        );
    }

    private function addDatedMessage(int $uid, string $date, ?\DateTimeImmutable $receivedAt): void
    {
        $this->client->addRawMessage('INBOX', $uid, InboundMailTestHelper::rawMessage([
            'From' => 'Jeanne Martin <jeanne@example.be>',
            'To' => 'locations@unite.be',
            'Subject' => 'Daté',
            'Message-ID' => '<date-' . $uid . '@example.be>',
            'Date' => $date,
            'Content-Type' => 'text/plain; charset=UTF-8',
        ], 'Bonjour'), $receivedAt);
    }

    private function addMessageWithAttachments(int $uid, ?string $messageId, int $count, bool $dated = true): void
    {
        $lines = array_merge(
            ['From: Jeanne Martin <jeanne@example.be>', 'Subject: Documents'],
            $messageId === null ? [] : ['Message-ID: <' . $messageId . '>'],
            $dated ? ['Date: Mon, 12 Jul 2027 09:30:00 +0200'] : []
        );
        array_push(
            $lines,
            'Content-Type: multipart/mixed; boundary="frontier"',
            '',
            '--frontier',
            'Content-Type: text/plain',
            '',
            'Voici les documents.'
        );
        for ($i = 1; $i <= $count; $i++) {
            array_push(
                $lines,
                '--frontier',
                'Content-Type: application/pdf',
                'Content-Disposition: attachment; filename="document-' . $i . '.pdf"',
                'Content-Transfer-Encoding: base64',
                '',
                base64_encode(self::pdfBytes() . '%' . $i . "\n")
            );
        }
        $lines[] = '--frontier--';
        $this->client->addRawMessage('INBOX', $uid, implode("\r\n", $lines));
    }

    /** A message already stored, from $from, holding $bytes of kept file. */
    private function preloadStoredBytes(string $from, int $bytes, string $receivedAt): int
    {
        static $uid = 5000;
        $id = $this->messageRepository->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: ++$uid,
            messageId: 'stock-' . $uid . '@example.be',
            inReplyTo: null,
            subject: 'Déjà là',
            fromEmail: $from,
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable($receivedAt),
            receivedAt: new \DateTimeImmutable($receivedAt)
        );
        $this->messageRepository->addAttachment(
            $id,
            9000 + $uid,
            'stock.pdf',
            'application/pdf',
            $bytes,
            str_repeat('s', 60) . $uid,
            // Charged when it was written, as a new arrival of that time.
            new \DateTimeImmutable($receivedAt)
        );

        return $id;
    }

    /**
     * A quota service that counts its emergency purges.
     *
     * @param array<string, string> $values setting key => value
     */
    private function countingQuota(array $values): \Modules\InboundMail\Service\StorageQuotaService
    {
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        foreach ($values as $key => $value) {
            $settings->register($key, '0', 'number', 'Réglage', 'Réglage', 'inbound_mail');
            $settings->set($key, $value, 'inbound_mail');
        }

        return new class ($this->messageRepository, $settings) extends StorageQuotaService {
            public int $purges = 0;

            public function handleOverQuota(\Closure $deleteMessage, \DateTimeImmutable $now): int
            {
                $this->purges++;

                return parent::handleOverQuota($deleteMessage, $now);
            }
        };
    }

    private function uploads(): UploadHandler
    {
        return \Tests\Support\EncryptingUploads::handler(new FileRepository($this->pdo), $this->storagePath);
    }

    private function onlyMessage(?string $messageId = null): InboundMessage
    {
        $id = $messageId === null
            ? (int) $this->pdo->query('SELECT MAX(id) FROM inbound_messages')->fetchColumn()
            : $this->messageRepository->findIdByMessageId($this->mailboxId, $messageId);
        $message = $id === null ? null : $this->messageRepository->findAnyForAnalysis($id);
        $this->assertNotNull($message);

        return $message;
    }

    private function syncServiceWith(
        UploadHandler $uploads,
        ?\Modules\InboundMail\Service\StorageQuotaService $quota = null,
        ?JournalService $journal = null
    ): MailboxSyncService {
        $factory = new MailboxClientFactory();
        $factory->register(ProviderType::FAKE, $this->client);

        return new MailboxSyncService(
            $this->mailboxRepository,
            $this->messageRepository,
            $this->registry,
            new MessageContentSanitizer(new HtmlSanitizer()),
            new AttachmentPolicy(),
            new MailboxErrorFormatter(),
            $factory,
            new AnalysisResultApplier($this->messageRepository),
            $uploads,
            $quota,
            journal: $journal
        );
    }

    /** The database refuses to delete any attachment row, whichever engine runs. */
    private function refuseDeletingAttachments(): void
    {
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->pdo->exec(
                "CREATE TRIGGER refuse_attachment_delete BEFORE DELETE ON inbound_message_attachments
                 BEGIN SELECT RAISE(ABORT, 'disque plein'); END"
            );

            return;
        }

        $this->pdo->exec(
            "CREATE TRIGGER refuse_attachment_delete BEFORE DELETE ON inbound_message_attachments
             FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'disque plein'"
        );
    }
}
