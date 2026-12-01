<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Service;

use Core\File\FileRepository;
use Core\Security\EncryptionService;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\InboundMailService;
use Modules\InboundMail\Api\MailboxPurpose;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\InboundMailTestHelper;

/**
 * The boundaries of the inter-module API (§7.11).
 *
 * The point of this file is the thing that is NOT tested here because it
 * does not exist: there is no way to ask this service for "all messages",
 * for a mailbox's contents, or for anything not scoped to one consumer and
 * one business reference. A manager who may open a booking must not thereby
 * gain a window onto the unit's mailbox, and the enforcement is that the
 * query was never written.
 *
 * What IS tested is that the scoping actually holds when a caller supplies
 * the wrong half of a pair — a real message id with somebody else's
 * reference, or another module's consumer id.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class InboundMailServiceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private InboundMessageRepository $messageRepository;
    private InboundMailboxRepository $mailboxRepository;
    private InboundMailService $service;
    private int $mailboxId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        InboundMailTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->messageRepository = new InboundMessageRepository($this->pdo, $this->encryption);
        $this->mailboxRepository = new InboundMailboxRepository($this->pdo, $this->encryption);
        $this->service = new InboundMailService(
            $this->messageRepository,
            $this->mailboxRepository,
            new FileRepository($this->pdo),
            null,
            null,
            null,
            // Row AND bytes when a retention window takes an attachment
            // away (#242) — the repository's own delete() removes the row
            // alone, which is what left the files behind.
            new \Core\File\EncryptedFileStorageService(
                new FileRepository($this->pdo),
                new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
                sys_get_temp_dir()
            )
        );

        $this->mailboxId = $this->mailboxRepository->create(
            ProviderType::IMAP,
            'imap.test',
            993,
            'ssl',
            'locations@unite.be',
            'secret',
            ['INBOX'],
            true
        );
    }

    /**
     * Whether a message was sent to a list is stored at the relève, and the
     * triage screens fold such messages away. It has to survive the read
     * back: while `InboundMessage` carried no such property, every screen
     * counted a newsletter as a person's message.
     */
    public function testAMessageSentToAListIsReadBackAsOne(): void
    {
        $bulk = $this->messageRepository->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: 11,
            messageId: 'lettre@example.be',
            inReplyTo: null,
            subject: 'Lettre d\'information',
            fromEmail: 'news@example.be',
            fromName: null,
            bodyText: 'Nouvelles',
            bodyHtml: '<p>Nouvelles</p>',
            sentAt: new \DateTimeImmutable('2027-07-12 10:00:00'),
            isBulk: true
        );
        $this->messageRepository->addLink($bulk, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);
        $person = $this->storeMessage();

        $this->assertTrue($this->service->findOneForReference('rental', 'LOC-K7Q2M4', $bulk)?->isBulk);
        $this->assertFalse($this->service->findOneForReference('rental', 'LOC-K7Q2M4', $person)?->isBulk);
    }

    /**
     * A module's own boxes (issue #462): the enabled ones the operator
     * declared dedicated to it, with the address they receive on — never a
     * shared box, never another module's, never a disabled one.
     */
    public function testAConsumerIsToldWhichEnabledBoxesAreItsOwn(): void
    {
        $this->mailboxRepository->setPurpose($this->mailboxId, MailboxPurpose::DEDICATED, 'rental');
        $camps = $this->mailboxRepository->create(ProviderType::IMAP, 'imap.test', 993, 'ssl', 'camps@unite.be', 'secret', ['INBOX'], true);
        $this->mailboxRepository->setPurpose($camps, MailboxPurpose::DEDICATED, 'camps');
        $disabled = $this->mailboxRepository->create(ProviderType::IMAP, 'imap.test', 993, 'ssl', 'ancienne@unite.be', 'secret', ['INBOX'], false);
        $this->mailboxRepository->setPurpose($disabled, MailboxPurpose::DEDICATED, 'finance');
        $this->mailboxRepository->create(ProviderType::IMAP, 'imap.test', 993, 'ssl', 'unite@unite.be', 'secret', ['INBOX'], true);

        $boxes = $this->service->dedicatedMailboxesFor('rental');

        $this->assertCount(1, $boxes);
        $this->assertSame($this->mailboxId, $boxes[0]->id);
        $this->assertSame('locations@unite.be', $boxes[0]->address);
        $this->assertSame([], $this->service->dedicatedMailboxesFor('finance'));
    }

    /**
     * A box logged into with a bare IMAP login has no address to give: the
     * box is still the module's own, but nothing may be written to it.
     */
    public function testABoxWhoseLoginIsNotAnAddressGivesNone(): void
    {
        $login = $this->mailboxRepository->create(
            ProviderType::IMAP,
            'imap.test',
            993,
            'ssl',
            'chalet',
            'secret',
            ['INBOX'],
            true
        );
        $this->mailboxRepository->setPurpose($login, MailboxPurpose::DEDICATED, 'camps');

        $boxes = $this->service->dedicatedMailboxesFor('camps');

        $this->assertCount(1, $boxes);
        $this->assertSame('chalet', $boxes[0]->name, 'the login is the only name the box has (D7)');
        $this->assertNull($boxes[0]->address);
    }

    private function storeMessage(
        string $reference = 'LOC-K7Q2M4',
        string $consumerId = 'rental',
        string $messageId = 'msg-1@example.be',
        string $subject = 'Demande'
    ): int {
        $id = $this->messageRepository->findIdByMessageId($this->mailboxId, $messageId)
            ?? $this->messageRepository->create(
                mailboxId: $this->mailboxId,
                folder: 'INBOX',
                uidValidity: 1,
                imapUid: 10,
                messageId: $messageId,
                inReplyTo: null,
                subject: $subject,
                fromEmail: 'jeanne@example.be',
                fromName: 'Jeanne Martin',
                bodyText: 'Bonjour',
                bodyHtml: '<p>Bonjour</p>',
                sentAt: new \DateTimeImmutable('2027-07-12 09:30:00')
            );

        $this->messageRepository->addLink($id, $consumerId, $reference, LinkOrigin::REFERENCE);

        return $id;
    }

    private function storeFile(): int
    {
        return (new FileRepository($this->pdo))->create(
            'inbound_mail/attachments/' . bin2hex(random_bytes(8)) . '.pdf',
            'contrat.pdf',
            'application/pdf',
            1024,
            'intendant',
            'inbound_mail',
            null
        );
    }

    // ── Scoping ─────────────────────────────────────────────────────────

    public function testAMessageIsReachableFromItsOwnReference(): void
    {
        $this->storeMessage();

        $messages = $this->service->findForReference('rental', 'LOC-K7Q2M4');

        $this->assertCount(1, $messages);
        $this->assertSame('Demande', $messages[0]->subject);
    }

    public function testAnotherReferenceSeesNothing(): void
    {
        $this->storeMessage(reference: 'LOC-K7Q2M4');

        $this->assertSame([], $this->service->findForReference('rental', 'LOC-W9Y8X7'));
    }

    public function testAnotherConsumerSeesNothingEvenKnowingTheReference(): void
    {
        // Knowing a reference must not be enough: `finance` asking for
        // `rental`'s mail gets nothing, not the mail.
        $this->storeMessage(consumerId: 'rental');

        $this->assertSame([], $this->service->findForReference('finance', 'LOC-K7Q2M4'));
    }

    public function testAMessageIdAloneIsNeverEnoughToReadAMessage(): void
    {
        $id = $this->storeMessage(reference: 'LOC-K7Q2M4');

        $this->assertNotNull($this->service->findOneForReference('rental', 'LOC-K7Q2M4', $id));
        $this->assertNull($this->service->findOneForReference('rental', 'LOC-W9Y8X7', $id));
        $this->assertNull($this->service->findOneForReference('finance', 'LOC-K7Q2M4', $id));
    }

    /**
     * Oldest RECEIVED first (#1534): the sender's `Date:` says the
     * opposite here, and is not what orders a thread.
     */
    public function testMessagesComeBackOldestFirst(): void
    {
        $second = $this->messageRepository->create(
            $this->mailboxId, 'INBOX', 1, 11,
            'b@x', null, 'Deuxième', 'jeanne@example.be', null, 'B', '<p>B</p>',
            new \DateTimeImmutable('2027-07-10 09:00:00'),
            receivedAt: new \DateTimeImmutable('2027-07-14 09:00:00')
        );
        $first = $this->messageRepository->create(
            $this->mailboxId, 'INBOX', 1, 10,
            'a@x', null, 'Premier', 'jeanne@example.be', null, 'A', '<p>A</p>',
            new \DateTimeImmutable('2090-07-12 09:00:00'),
            receivedAt: new \DateTimeImmutable('2027-07-12 09:00:00')
        );
        $this->messageRepository->addLink($second, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);
        $this->messageRepository->addLink($first, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);

        $subjects = array_map(
            static fn($message) => $message->subject,
            $this->service->findForReference('rental', 'LOC-K7Q2M4')
        );

        $this->assertSame(['Premier', 'Deuxième'], $subjects);
    }

    // ── Detaching (§7.6, §7.7) ──────────────────────────────────────────

    public function testDetachingLeavesTheMessageInTheUnitsGeneralMail(): void
    {
        // There IS an unattached state to fall into now, and it is not an
        // invisible archive: a chef d'unité sees it, and the retention
        // removes it if nobody re-orients it.
        $id = $this->storeMessage();

        $this->assertTrue($this->service->detach('rental', 'LOC-K7Q2M4', $id));
        $this->assertSame([], $this->service->findForReference('rental', 'LOC-K7Q2M4'));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM inbound_messages')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM inbound_message_links')->fetchColumn());
    }

    public function testDetachingWithTheWrongReferenceChangesNothing(): void
    {
        $id = $this->storeMessage();

        $this->assertFalse($this->service->detach('rental', 'LOC-W9Y8X7', $id));
        $this->assertCount(1, $this->service->findForReference('rental', 'LOC-K7Q2M4'));
    }

    public function testDetachingKeepsTheAttachmentFileWithTheMessage(): void
    {
        // The file belongs to the message, not to the association. Deleting
        // it here would leave the message re-orientable but stripped of the
        // very document that says what it is about.
        $id = $this->storeMessage();
        $fileId = $this->storeFile();
        $this->messageRepository->addAttachment($id, $fileId, 'contrat.pdf', 'application/pdf', 1024, str_repeat('a', 64));

        $this->service->detach('rental', 'LOC-K7Q2M4', $id);

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
        $this->assertSame([$fileId], $this->messageRepository->findFileIdsForMessage($id));
    }

    public function testPurgingAReferenceStillRemovesTheAttachmentFileNothingElseUses(): void
    {
        $id = $this->storeMessage();
        $fileId = $this->storeFile();
        $this->messageRepository->addAttachment($id, $fileId, 'contrat.pdf', 'application/pdf', 1024, str_repeat('a', 64));

        $this->service->purgeReference('rental', 'LOC-K7Q2M4');

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
    }

    public function testPurgingAReferenceKeepsAFileAnotherMessageDeduplicatedOnto(): void
    {
        // The same PDF arriving on two messages is one stored file (§7.8).
        // Deleting it with the first message would break the second.
        $first = $this->storeMessage(messageId: 'a@x');
        $second = $this->storeMessage(messageId: 'b@x');
        $fileId = $this->storeFile();
        $hash = str_repeat('a', 64);
        $this->messageRepository->addAttachment($first, $fileId, 'contrat.pdf', 'application/pdf', 1024, $hash);
        $this->messageRepository->addAttachment($second, $fileId, 'contrat.pdf', 'application/pdf', 1024, $hash);
        $this->messageRepository->addLink($second, 'rental', 'LOC-K7Q2M5', \Modules\InboundMail\Api\LinkOrigin::REFERENCE);

        $this->service->purgeReference('rental', 'LOC-K7Q2M4');

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
    }

    // ── Moving (§7.7) ───────────────────────────────────────────────────

    public function testMovingChangesTheReference(): void
    {
        $id = $this->storeMessage(reference: 'LOC-K7Q2M4');

        $this->assertTrue($this->service->move('rental', 'LOC-K7Q2M4', 'LOC-K7Q2M5', $id));
        $this->assertSame([], $this->service->findForReference('rental', 'LOC-K7Q2M4'));
        $this->assertCount(1, $this->service->findForReference('rental', 'LOC-K7Q2M5'));
    }

    public function testAMovedMessageIsAHumanDecisionAndSaysByWhom(): void
    {
        // D20: the booking a manager moved a message onto must not go on
        // reading « adresse de l'expéditeur — rattachement incertain »
        // about a decision that manager just made.
        $id = $this->storeMessage(reference: 'LOC-K7Q2M4');
        $this->pdo->exec("UPDATE inbound_message_links SET link_origin = 'sender'");

        $this->assertTrue($this->service->move('rental', 'LOC-K7Q2M4', 'LOC-K7Q2M5', $id, 7));

        $links = $this->messageRepository->findLinksForMessage($id);
        $this->assertCount(1, $links);
        $this->assertSame(LinkOrigin::MANUAL, $links[0]->origin);
        $this->assertSame(7, $links[0]->createdByUserAccountId);
    }

    public function testMovingRequiresTheMessageToBeWhereTheCallerSaysItIs(): void
    {
        $id = $this->storeMessage(reference: 'LOC-K7Q2M4');

        $this->assertFalse($this->service->move('rental', 'LOC-W9Y8X7', 'LOC-K7Q2M5', $id));
        $this->assertCount(1, $this->service->findForReference('rental', 'LOC-K7Q2M4'));
    }

    public function testAnotherConsumerCannotMoveAMessageItDoesNotOwn(): void
    {
        $id = $this->storeMessage(consumerId: 'rental');

        $this->assertFalse($this->service->move('finance', 'LOC-K7Q2M4', 'FAC-2027-0001', $id));
    }

    public function testMovingToTheSameReferenceIsRefusedRatherThanBeingANoOpWrite(): void
    {
        $id = $this->storeMessage();

        $this->assertFalse($this->service->move('rental', 'LOC-K7Q2M4', 'LOC-K7Q2M4', $id));
    }

    // ── Retention (§7.10) ───────────────────────────────────────────────

    public function testPurgingARemovesEverythingHeldForAnObject(): void
    {
        $this->storeMessage(messageId: 'a@x');
        $this->storeMessage(messageId: 'b@x');
        $this->storeMessage(reference: 'LOC-W9Y8X7', messageId: 'c@x');

        $this->assertSame(2, $this->service->purgeReference('rental', 'LOC-K7Q2M4'));
        $this->assertSame([], $this->service->findForReference('rental', 'LOC-K7Q2M4'));
        $this->assertCount(1, $this->service->findForReference('rental', 'LOC-W9Y8X7'));
    }

    public function testPurgingRemovesTheAttachmentFilesToo(): void
    {
        $id = $this->storeMessage();
        $fileId = $this->storeFile();
        $this->messageRepository->addAttachment($id, $fileId, 'contrat.pdf', 'application/pdf', 1024, str_repeat('a', 64));

        $this->service->purgeReference('rental', 'LOC-K7Q2M4');

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
    }

    // ── Availability ────────────────────────────────────────────────────

    public function testACollectingInstallSaysSo(): void
    {
        $this->assertTrue($this->service->isCollecting());
    }

    public function testAnInstallWithEveryBoxDisabledIsNotCollecting(): void
    {
        // A consumer uses this to decide whether to show a communications
        // tab that would otherwise always be empty.
        $this->mailboxRepository->setEnabled($this->mailboxId, false);

        $this->assertFalse($this->service->isCollecting());
    }

    // ── Encryption at rest (SECURITY.md §5) ─────────────────────────────

    public function testTheSubjectAndSenderAreNotReadableInTheDatabase(): void
    {
        $this->storeMessage(subject: 'Demande de Jeanne Martin');

        $row = $this->pdo->query('SELECT * FROM inbound_messages LIMIT 1')->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertStringNotContainsString('Jeanne', (string) $row['subject_encrypted']);
        $this->assertStringNotContainsString('jeanne@example.be', (string) $row['from_email_encrypted']);
        $this->assertStringNotContainsString('Bonjour', (string) $row['body_text_encrypted']);
    }

    public function testTheMailboxPasswordIsNotReadableInTheDatabase(): void
    {
        $row = $this->pdo->query('SELECT * FROM inbound_mailboxes LIMIT 1')->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertStringNotContainsString('secret', (string) $row['password_encrypted']);
        $this->assertStringNotContainsString('locations@unite.be', (string) $row['username_encrypted']);
    }

    public function testAMailboxObjectCarriesNoPasswordAtAll(): void
    {
        // Not "is empty" — the property does not exist, so it cannot reach
        // a template, a listing or a rendered stack trace (§7.4).
        $mailbox = $this->mailboxRepository->findById($this->mailboxId);
        $this->assertNotNull($mailbox);

        $this->assertFalse(property_exists($mailbox, 'password'));
        $this->assertNotContains('password', array_keys(get_object_vars($mailbox)));
    }
}
