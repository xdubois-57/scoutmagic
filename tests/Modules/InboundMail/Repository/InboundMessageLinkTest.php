<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Repository;

use Core\File\FileRepository;
use Core\Mail\SenderAuthentication;
use Core\Security\EncryptionService;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageCandidate;
use Modules\InboundMail\Api\MessageDirection;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\InboundMailService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\InboundMailTestHelper;

/**
 * A message is an entity of its own, associable with zero, one or several
 * business objects.
 *
 * This is the file that pins what the split of `consumer_id` /
 * `business_reference` / `link_origin` out of `inbound_messages` bought:
 * two modules can recognise the same email without it being stored twice,
 * one of them letting go does not destroy the other's copy, and the message
 * only goes when nobody points at it any more.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class InboundMessageLinkTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private InboundMessageRepository $messages;
    private InboundMailService $service;
    private int $mailboxId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        InboundMailTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->messages = new InboundMessageRepository($this->pdo, $this->encryption);
        $mailboxes = new InboundMailboxRepository($this->pdo, $this->encryption);
        $this->service = new InboundMailService(
            $this->messages,
            $mailboxes,
            new FileRepository($this->pdo),
            null,
            null,
            null,
            // Row AND bytes (#242).
            new \Core\File\EncryptedFileStorageService(
                new FileRepository($this->pdo),
                new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
                sys_get_temp_dir()
            )
        );

        $this->mailboxId = $mailboxes->create(
            ProviderType::IMAP,
            'imap.test',
            993,
            'ssl',
            'contact@unite.be',
            'secret',
            ['INBOX'],
            true
        );
    }

    // ── One message, several owners ─────────────────────────────────────

    public function testOneMessageCarriesTwoConsumersAssociationsAtOnce(): void
    {
        $id = $this->storeMessage('facture-1@example.be');

        $this->assertTrue($this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE));
        $this->assertTrue($this->messages->addLink($id, 'finance', 'ACC-2027-0007', LinkOrigin::SENDER));

        $this->assertSame(2, $this->messages->countLinks($id));
    }

    public function testOneConsumersReadNeverReturnsAnothersAssociation(): void
    {
        $id = $this->storeMessage('facture-1@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);
        $this->messages->addLink($id, 'finance', 'ACC-2027-0007', LinkOrigin::SENDER);

        $this->assertCount(1, $this->service->findForReference('rental', 'LOC-K7Q2M4'));

        // The reference is real, the message is real — they belong to
        // somebody else. Knowing one half of another module's pair must
        // never be enough.
        $this->assertSame([], $this->service->findForReference('rental', 'ACC-2027-0007'));
        $this->assertNull($this->service->findOneForReference('rental', 'ACC-2027-0007', $id));
    }

    public function testAMessageReadThroughOneAssociationStillListsTheOthers(): void
    {
        $id = $this->storeMessage('facture-1@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);
        $this->messages->addLink($id, 'finance', 'ACC-2027-0007', LinkOrigin::SENDER);

        $message = $this->service->findOneForReference('rental', 'LOC-K7Q2M4', $id);

        $this->assertNotNull($message);
        // The scoped view says which association this read was made
        // through; $links says what else is true of the message.
        $this->assertSame('rental', $message->consumerId);
        $this->assertSame('LOC-K7Q2M4', $message->businessReference);
        $this->assertCount(2, $message->links);
        $this->assertCount(1, $message->linksFor('finance'));
    }

    // ── Idempotence (A2, D19) ───────────────────────────────────────────

    public function testAssociatingTwiceTowardsTheSameTargetProducesOneAssociation(): void
    {
        $id = $this->storeMessage('facture-1@example.be');

        $this->assertTrue($this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE));
        // Two people orienting the same message towards the same booking.
        // One association, and no error presented to the second.
        $this->assertFalse($this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::MANUAL));

        $this->assertSame(1, $this->messages->countLinks($id));
    }

    public function testAnAttachmentLevelAssociationDoesNotCollideWithTheWholeMessageOne(): void
    {
        $id = $this->storeMessage('facture-1@example.be');

        $this->assertTrue($this->messages->addLink($id, 'finance', 'ACC-1', LinkOrigin::SENDER));
        $this->assertTrue($this->messages->addLink($id, 'finance', 'ACC-1', LinkOrigin::SENDER, 77));

        $this->assertSame(2, $this->messages->countLinks($id));
    }

    // ── Detaching (§7.6, §7.7) ──────────────────────────────────────────

    public function testDetachingOneAssociationLeavesAMessageAnotherModuleStillRecognises(): void
    {
        $id = $this->storeMessage('facture-1@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);
        $this->messages->addLink($id, 'finance', 'ACC-2027-0007', LinkOrigin::SENDER);

        $this->assertTrue($this->service->detach('rental', 'LOC-K7Q2M4', $id));

        $this->assertSame([], $this->service->findForReference('rental', 'LOC-K7Q2M4'));
        $this->assertCount(1, $this->service->findForReference('finance', 'ACC-2027-0007'));
        $this->assertSame(1, $this->countRows('inbound_messages'));
    }

    public function testDetachingTheLastAssociationKeepsTheMessageAndItsFiles(): void
    {
        // The behaviour this replaces destroyed the message here, which
        // meant a manager correcting a mis-filing destroyed the very thing
        // they were about to re-file. It now falls back into the unit's
        // general mail and waits for the retention.
        $id = $this->storeMessage('facture-1@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);
        $this->messages->addLink($id, 'finance', 'ACC-2027-0007', LinkOrigin::SENDER);

        $fileId = $this->storeFile();
        $this->messages->addAttachment($id, $fileId, 'contrat.pdf', 'application/pdf', 1024, 'hash-a');

        $this->assertTrue($this->service->detach('rental', 'LOC-K7Q2M4', $id));
        $this->assertTrue($this->service->detach('finance', 'ACC-2027-0007', $id));

        $this->assertSame(1, $this->countRows('inbound_messages'));
        $this->assertSame(0, $this->countRows('inbound_message_links'));
        $this->assertSame(1, $this->countRows('inbound_message_attachments'));
        $this->assertNotNull((new FileRepository($this->pdo))->findById($fileId));
    }

    public function testDetachingStampsTheGraceClockSoAnOldMessageIsNotPurgedTonight(): void
    {
        $id = $this->storeMessage('facture-1@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);

        $this->assertTrue($this->service->detach('rental', 'LOC-K7Q2M4', $id));

        $stamp = $this->pdo->query('SELECT last_unlinked_at FROM inbound_messages')->fetchColumn();
        $this->assertNotNull($stamp);
        $this->assertNotSame('', (string) $stamp);
    }

    public function testAReclassifiedAttachmentIsReleasedFromTheMessageRatherThanLeftPointingAtIt(): void
    {
        // Without the release, the retention purge would delete the file
        // ninety days later — taking a booking's signed contract with the
        // email it happened to arrive in.
        $id = $this->storeMessage('facture-1@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);

        $kept = $this->storeFile();
        $dropped = $this->storeFile();
        $this->messages->addAttachment($id, $kept, 'contrat.pdf', 'application/pdf', 1024, 'hash-kept');
        $this->messages->addAttachment($id, $dropped, 'photo.jpg', 'image/jpeg', 2048, 'hash-dropped');

        $this->assertTrue($this->service->detach('rental', 'LOC-K7Q2M4', $id, [$kept]));

        $this->assertSame([$dropped], $this->messages->findFileIdsForMessage($id));
        $this->assertSame(0, $this->messages->countAttachmentsForFile($kept));

        $message = $this->messages->findAnyForAnalysis($id);
        $this->assertNotNull($message);
        $this->assertCount(1, $message->attachments);
        $this->assertCount(1, $message->omittedAttachments);
        $this->assertSame(
            \Modules\InboundMail\Api\AttachmentOmission::RECLASSIFIED,
            $message->omittedAttachments[0]->reason
        );
    }

    public function testDetachingRefusesAReferenceTheMessageWasNeverAssociatedWith(): void
    {
        $id = $this->storeMessage('facture-1@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);

        $this->assertFalse($this->service->detach('rental', 'LOC-X9X9X9', $id));
        $this->assertFalse($this->service->detach('finance', 'LOC-K7Q2M4', $id));
        $this->assertSame(1, $this->countRows('inbound_messages'));
    }

    // ── Attachment deduplication, now per mailbox (A5) ──────────────────

    public function testTheSameBytesOnTwoMessagesOfOneBoxAreOneStoredFile(): void
    {
        $first = $this->storeMessage('a@example.be');
        $second = $this->storeMessage('b@example.be');
        // Two different business objects — which used to be what scoped the
        // deduplication, and is exactly why it had to stop being that.
        $this->messages->addLink($first, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);
        $this->messages->addLink($second, 'camps', 'camp-3', LinkOrigin::SENDER);

        $fileId = $this->storeFile();
        $this->messages->addAttachment($first, $fileId, 'logo.png', 'image/png', 512, 'shared-hash');

        $this->assertSame(
            $fileId,
            $this->messages->findFileIdByHash($this->mailboxId, 'shared-hash')
        );
        $this->assertNull($this->messages->findFileIdByHash($this->mailboxId, 'other-hash'));
    }

    public function testDeduplicationDoesNotReachIntoAnotherMailbox(): void
    {
        $other = (new InboundMailboxRepository($this->pdo, $this->encryption))->create(
            ProviderType::IMAP,
            'imap.test',
            993,
            'ssl',
            'tresorerie@unite.be',
            'secret',
            ['INBOX'],
            true
        );

        $id = $this->storeMessage('a@example.be');
        $this->messages->addAttachment($id, $this->storeFile(), 'logo.png', 'image/png', 512, 'shared-hash');

        $this->assertNull($this->messages->findFileIdByHash($other, 'shared-hash'));
    }

    // ── Deduplication of the message itself, now per mailbox ────────────

    public function testAMessageIsFoundInItsBoxWhateverItIsAssociatedWith(): void
    {
        $id = $this->storeMessage('a@example.be');
        $this->messages->addLink($id, 'camps', 'unsorted', LinkOrigin::SENDER);

        // A manual filing moved it. A re-read after a UIDVALIDITY reset
        // must still recognise it rather than storing a second copy.
        $this->messages->moveToReference($id, 'camps', 'unsorted', 'camp-3');

        $this->assertSame($id, $this->messages->findIdByMessageId($this->mailboxId, 'a@example.be'));
    }

    public function testMovingOntoAnAssociationThatAlreadyExistsMergesRatherThanDuplicates(): void
    {
        $id = $this->storeMessage('a@example.be');
        $this->messages->addLink($id, 'camps', 'unsorted', LinkOrigin::SENDER);
        $this->messages->addLink($id, 'camps', 'camp-3', LinkOrigin::THREAD);

        $this->assertTrue($this->messages->moveToReference($id, 'camps', 'unsorted', 'camp-3'));

        $this->assertSame(1, $this->messages->countLinks($id));
        $this->assertTrue($this->messages->hasLink($id, 'camps', 'camp-3'));
    }

    // ── The one-time reprise ────────────────────────────────────────────

    public function testTheBackfillTurnsEveryLegacyTripletIntoAnAssociation(): void
    {
        $first = $this->storeMessage('a@example.be');
        $second = $this->storeMessage('b@example.be');
        $this->writeLegacyColumns($first, 'rental', 'LOC-K7Q2M4', 'reference');
        $this->writeLegacyColumns($second, 'camps', 'camp-3', 'sender');

        $this->assertSame(2, $this->messages->backfillLinks());

        $this->assertCount(1, $this->service->findForReference('rental', 'LOC-K7Q2M4'));
        $this->assertCount(1, $this->service->findForReference('camps', 'camp-3'));
    }

    public function testTheBackfillIsIdempotent(): void
    {
        $id = $this->storeMessage('a@example.be');
        $this->writeLegacyColumns($id, 'rental', 'LOC-K7Q2M4', 'reference');

        $this->assertSame(1, $this->messages->backfillLinks());
        // Second run: nothing new, and above all nothing duplicated.
        $this->assertSame(0, $this->messages->backfillLinks());

        $this->assertSame(1, $this->messages->countLinks($id));
    }

    public function testTheBackfillKeepsAnAssociationWhoseOriginThisBuildNoLongerKnows(): void
    {
        $id = $this->storeMessage('a@example.be');
        $this->writeLegacyColumns($id, 'rental', 'LOC-K7Q2M4', 'telepathy');

        $this->assertSame(1, $this->messages->backfillLinks());

        $message = $this->service->findOneForReference('rental', 'LOC-K7Q2M4', $id);
        $this->assertNotNull($message);
        // The association survives; only the label for how it was decided
        // is lost, and it falls back to an origin never presented as
        // certain rather than to one that is.
        $this->assertFalse($message->linkOrigin->isCertain());
    }

    public function testTheBackfillLeavesAnAlreadyMigratedInstallationAlone(): void
    {
        $id = $this->storeMessage('a@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::MANUAL);

        // No legacy values anywhere: nothing to carry over.
        $this->assertSame(0, $this->messages->backfillLinks());
        $this->assertSame(1, $this->messages->countLinks($id));
    }

    /**
     * The release that drops the legacy triplet (`drops.sql` holds it back
     * for now) still runs the reprise: the composition root calls it on
     * boot. On a schema without the columns it answers -1 — "nothing to
     * carry over" — rather than a database error on every page.
     */
    public function testTheBackfillOnASchemaWithoutTheLegacyColumnsHasNothingToDo(): void
    {
        $id = $this->storeMessage('a@example.be');
        $this->pdo->exec('ALTER TABLE inbound_messages DROP COLUMN consumer_id');

        $this->assertSame(-1, $this->messages->backfillLinks());
        $this->assertSame(0, $this->messages->countLinks($id), 'and nothing was invented in its place');
    }

    // ── The Message-IDs the site sent ────────────────────────────────────

    /**
     * The same id recorded twice — a retried send, or two call sites for one
     * mail — is refused by the unique index, and that refusal is the state
     * the caller asked for: no error reaches the send that just went out,
     * and a reply to that mail still lands on the object it was first
     * recorded for rather than on the second one.
     */
    public function testRecordingTheSameSentMessageIdTwiceKeepsTheFirstObjectAndRaisesNothing(): void
    {
        $this->messages->recordOutboundMessageId('rental', 'LOC-1', '<envoi-1@unite.be>');
        $this->messages->recordOutboundMessageId('rental', 'LOC-2', '<envoi-1@unite.be>');

        $this->assertSame(1, $this->countRows('inbound_outbound_message_ids'));
        $found = $this->messages->findReferenceByThread($this->mailboxId, 'rental', ['envoi-1@unite.be']);
        $this->assertSame(['reference' => 'LOC-1', 'consumer_id' => 'rental'], $found);
    }

    /**
     * Four DELETEs, one decision. Without a transaction a failure part-way
     * left a message without its attachments, or attachments without their
     * links, and the caller — which reads the attachment count straight
     * after to decide what to do with the stored files — was told nothing
     * until it threw. Here the last statement is refused: nothing before it
     * may have gone.
     */
    public function testAFailedMessageDeletionLeavesTheMessageWholeNotHalfDeleted(): void
    {
        $id = $this->storeMessage('facture-1@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);
        $this->messages->addCandidate($id, 'finance', $this->candidate('ACC-1'));
        $this->messages->addAttachment($id, $this->storeFile(), 'contrat.pdf', 'application/pdf', 1024, 'hash-a');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_message_delete BEFORE DELETE ON inbound_messages
             BEGIN SELECT RAISE(ABORT, 'suppression refusée'); END"
        );

        try {
            $this->messages->deleteMessage($id);
            $this->fail('the refused delete must reach the caller');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('suppression refusée', $e->getMessage());
        }

        $this->assertSame(1, $this->countRows('inbound_messages'));
        $this->assertSame(1, $this->countRows('inbound_message_links'), 'the links were not left deleted');
        $this->assertSame(1, $this->countRows('inbound_message_candidates'));
        $this->assertSame(1, $this->countRows('inbound_message_attachments'));
    }

    public function testADeletionInsideTheCallersOwnTransactionLeavesItsCommitToTheCaller(): void
    {
        $id = $this->storeMessage('facture-1@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);

        $this->pdo->beginTransaction();
        $this->assertTrue($this->messages->deleteMessage($id));
        $this->assertTrue($this->pdo->inTransaction(), 'a caller\'s transaction stays its own');
        $this->pdo->rollBack();

        $this->assertSame(1, $this->countRows('inbound_messages'), 'rolled back with the caller');
    }

    /**
     * Only the unique index means « the same id was already recorded »; a
     * write that failed for any other reason (a dropped connection, a full
     * disk, a trigger's refusal) was swallowed as one, and the reply to that
     * mail was then threaded onto nothing without a trace (#1232). The
     * failure is made by a statement whose execute() throws, because a
     * trigger's refusal is raised when the statement is PREPARED on SQLite,
     * outside the try, and so cannot play a failed write.
     */
    public function testARefusedWriteOfASentMessageIdIsNotTakenForADuplicate(): void
    {
        $this->makeEveryWriteFailWith(new \PDOException('SQLSTATE[HY000]: General error: server has gone away'));

        try {
            $this->messages->recordOutboundMessageId('rental', 'LOC-1', '<envoi-9@unite.be>');
            $this->fail('a write that failed must not look like a duplicate');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('server has gone away', $e->getMessage());
        } finally {
            $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }
    }

    /**
     * The same narrowing as `recordOutboundMessageId()` (#1232), for the two
     * methods that still swallowed any `PDOException` of their INSERT as
     * « the unique index caught a concurrent insert » (#1303): a dropped
     * connection, a full disk or the database's refusal wrote nothing, and
     * answering « already there » left the association or the proposition
     * missing without a word.
     */
    public function testARefusedWriteOfALinkIsNotTakenForADuplicate(): void
    {
        $id = $this->storeMessageWithHtml('<p>Bonjour</p>');
        $this->makeEveryInsertFailWith(new \PDOException('SQLSTATE[HY000]: General error: server has gone away'));

        try {
            $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::MANUAL);
            $this->fail('a write that failed must not look like an association that already exists');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('server has gone away', $e->getMessage());
        } finally {
            $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }

        $this->assertFalse($this->messages->hasLink($id, 'rental', 'LOC-1', 0));
    }

    public function testARefusedWriteOfACandidateIsNotTakenForADuplicate(): void
    {
        $id = $this->storeMessageWithHtml('<p>Bonjour</p>');
        $this->makeEveryInsertFailWith(new \PDOException('SQLSTATE[HY000]: General error: server has gone away'));

        try {
            $this->messages->addCandidate($id, 'finance', $this->candidate('account-3'));
            $this->fail('a write that failed must not look like a proposition that already exists');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('server has gone away', $e->getMessage());
        } finally {
            $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }

        $this->assertSame([], $this->messages->findActiveCandidates($id));
    }

    /**
     * What the catch is for stays true: a concurrent insert of the very same
     * association or proposition, caught by the unique index, is the state
     * the caller asked for — answered « nothing created », not an error.
     */
    public function testAUniqueIndexRefusalOfALinkStillMeansItIsAlreadyThere(): void
    {
        $id = $this->storeMessageWithHtml('<p>Bonjour</p>');
        $this->makeEveryInsertFailWith(self::duplicateKeyFailure());

        try {
            $created = $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::MANUAL);
        } finally {
            $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }

        $this->assertFalse($created);
    }

    public function testAUniqueIndexRefusalOfACandidateStillMeansItIsAlreadyThere(): void
    {
        $id = $this->storeMessageWithHtml('<p>Bonjour</p>');
        $this->makeEveryInsertFailWith(self::duplicateKeyFailure());

        try {
            $created = $this->messages->addCandidate($id, 'finance', $this->candidate('account-3'));
        } finally {
            $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }

        $this->assertFalse($created);
    }

    // ── The reprise of the stored HTML bodies (issue #1122) ─────────────

    public function testTheHtmlReprisePullsARemoteImageAnEarlierRegexLetThrough(): void
    {
        // What the regular expression used to store from
        // `<im<img x>g src=…>`: a real tag, written as it is here.
        $tainted = $this->storeMessageWithHtml('<p>Bonjour</p><img src="https://traceur.exemple/p.gif">');
        $clean = $this->storeMessageWithHtml('<p>Bonjour</p>');
        $sanitizer = new \Modules\InboundMail\Service\MessageContentSanitizer(new \Core\Security\HtmlSanitizer());

        $step = $this->service->resanitizeStoredHtmlBodies($sanitizer, 0, 50);

        $this->assertSame(['last_id' => $clean, 'done' => true, 'rewritten' => 1, 'failed' => 0], $step);
        $this->assertSame('<p>Bonjour</p>', $this->storedHtml($tainted));
        $this->assertSame('<p>Bonjour</p>', $this->storedHtml($clean));
    }

    /** Issue #2065: a body the reprise can only keep as text says so, in itself and in the journal. */
    public function testTheHtmlRepriseSaysSoWhenItKeepsOnlyTheText(): void
    {
        $id = $this->storeMessageWithHtml(str_repeat('<p>mot</p>', 30_001));
        $sanitizer = new \Modules\InboundMail\Service\MessageContentSanitizer(new \Core\Security\HtmlSanitizer());
        $service = new InboundMailService(
            $this->messages,
            new InboundMailboxRepository($this->pdo, $this->encryption),
            journal: new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );

        $this->assertSame(1, $service->resanitizeStoredHtmlBodies($sanitizer, 0, 50)['rewritten']);
        $this->assertSame(0, $service->resanitizeStoredHtmlBodies($sanitizer, 0, 50)['rewritten']);

        $this->assertStringStartsWith($sanitizer::SIMPLIFIED_MARK, (string) $this->storedHtml($id));
        $rows = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'inbound_message_html_simplified'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([['message_id' => $id]], array_map(static fn($c) => json_decode((string) $c, true), $rows));
    }

    public function testTheHtmlRepriseResumesWhereItStopped(): void
    {
        $first = $this->storeMessageWithHtml('<p>Un</p><img src="https://traceur.exemple/1.gif">');
        $second = $this->storeMessageWithHtml('<p>Deux</p><img src="https://traceur.exemple/2.gif">');
        $sanitizer = new \Modules\InboundMail\Service\MessageContentSanitizer(new \Core\Security\HtmlSanitizer());

        $step = $this->service->resanitizeStoredHtmlBodies($sanitizer, 0, 1);
        $this->assertSame(['last_id' => $first, 'done' => false, 'rewritten' => 1, 'failed' => 0], $step);
        $this->assertStringContainsString('traceur.exemple', (string) $this->storedHtml($second));

        $step = $this->service->resanitizeStoredHtmlBodies($sanitizer, $step['last_id'], 1);
        $this->assertSame(['last_id' => $second, 'done' => false, 'rewritten' => 1, 'failed' => 0], $step);
        $this->assertSame('<p>Deux</p>', $this->storedHtml($second));

        // The batch after the last message is empty, which is what says done.
        $step = $this->service->resanitizeStoredHtmlBodies($sanitizer, $step['last_id'], 1);
        $this->assertSame(['last_id' => $second, 'done' => true, 'rewritten' => 0, 'failed' => 0], $step);
    }

    public function testTheHtmlRepriseSkipsARowItCannotWriteAndMovesPastIt(): void
    {
        $broken = $this->storeMessageWithHtml('<p>Un</p><img src="https://traceur.exemple/1.gif">');
        $next = $this->storeMessageWithHtml('<p>Deux</p><img src="https://traceur.exemple/2.gif">');
        $sanitizer = new \Modules\InboundMail\Service\MessageContentSanitizer(new \Core\Security\HtmlSanitizer());

        // The first row's write fails; the second must still be cleaned,
        // and the cursor must end past both — never stuck on the first.
        $messages = new class ($this->pdo, $this->encryption, $broken) extends InboundMessageRepository {
            public function __construct(\PDO $pdo, EncryptionService $encryption, private int $brokenId)
            {
                parent::__construct($pdo, $encryption);
            }

            public function updateBodyHtml(int $id, string $bodyHtml): void
            {
                if ($id === $this->brokenId) {
                    throw new \PDOException('disk full');
                }
                parent::updateBodyHtml($id, $bodyHtml);
            }
        };
        $service = new InboundMailService($messages, new InboundMailboxRepository($this->pdo, $this->encryption));

        $step = $service->resanitizeStoredHtmlBodies($sanitizer, 0, 50);

        $this->assertSame(['last_id' => $next, 'done' => true, 'rewritten' => 1, 'failed' => 1], $step);
        $this->assertSame('<p>Deux</p>', $this->storedHtml($next));
    }

    /**
     * A body whose ciphertext no longer opens — a key rotated without its
     * data, a row restored from another installation — is counted as
     * failed and stepped over. The pass must not stop on it (every later
     * page view would meet it again), and must not overwrite it either:
     * the bytes may still open with the key that wrote them.
     */
    public function testTheHtmlRepriseStepsOverABodyItCannotDecryptAndLeavesItAsItWas(): void
    {
        $unreadable = $this->storeMessageWithHtml('<p>Un</p>');
        $next = $this->storeMessageWithHtml('<p>Deux</p><img src="https://traceur.exemple/2.gif">');
        $this->pdo->prepare('UPDATE inbound_messages SET body_html_encrypted = ? WHERE id = ?')
            ->execute(['pas-un-chiffre', $unreadable]);
        $sanitizer = new \Modules\InboundMail\Service\MessageContentSanitizer(new \Core\Security\HtmlSanitizer());

        $step = $this->service->resanitizeStoredHtmlBodies($sanitizer, 0, 50);

        $this->assertSame(['last_id' => $next, 'done' => true, 'rewritten' => 1, 'failed' => 1], $step);
        $this->assertNull($this->storedHtml($unreadable));
        $this->assertSame('<p>Deux</p>', $this->storedHtml($next));
        $stored = $this->pdo->prepare('SELECT body_html_encrypted FROM inbound_messages WHERE id = ?');
        $stored->execute([$unreadable]);
        $this->assertSame('pas-un-chiffre', $stored->fetchColumn(), 'the unreadable bytes are kept as they were');
    }

    public function testTheHtmlRepriseEmptiesABodyThatWasOnlyAnImageAndNeverCutsTwice(): void
    {
        // What a client leaves in the cell an image filled: a paragraph with
        // a non-breaking space, which draws nothing once the image is gone.
        $onlyImage = $this->storeMessageWithHtml('<p><img src="https://traceur.exemple/p.gif">&nbsp;</p>');
        // Over the 512 KiB ceiling: a new message this size would be cut.
        $long = str_repeat('<p>' . str_repeat('x', 1000) . '</p>', 540)
            . \Modules\InboundMail\Service\MessageContentSanitizer::HTML_TRUNCATION_MARK;
        $truncated = $this->storeMessageWithHtml($long);
        $sanitizer = new \Modules\InboundMail\Service\MessageContentSanitizer(new \Core\Security\HtmlSanitizer());

        $this->service->resanitizeStoredHtmlBodies($sanitizer, 0, 50);

        $this->assertSame('', $this->storedHtml($onlyImage));
        // Already cut once, over the ceiling: kept whole, with one mark.
        $this->assertSame($long, $this->storedHtml($truncated));
    }

    // ── The reprise of the attachments' ownership ───────────────────────

    public function testTheOwnerBackfillGivesEveryOrphanedAttachmentItsMessage(): void
    {
        $id = $this->storeMessage('a@example.be');
        $files = new FileRepository($this->pdo);
        $fileId = $this->storeFile();
        $this->messages->addAttachment($id, $fileId, 'contrat.pdf', 'application/pdf', 1024, 'hash-a');

        // Written before the ownership existed: gated by its role_min
        // floor alone, which is to say readable by any intendant.
        $this->assertNull($files->findById($fileId)?->ownerType);

        $this->assertSame(1, $this->service->backfillAttachmentOwners());

        $file = $files->findById($fileId);
        $this->assertNotNull($file);
        $this->assertSame('inbound_message', $file->ownerType);
        $this->assertSame($id, $file->ownerId);
    }

    public function testTheOwnerBackfillIsIdempotent(): void
    {
        $id = $this->storeMessage('a@example.be');
        $this->messages->addAttachment($id, $this->storeFile(), 'contrat.pdf', 'application/pdf', 1024, 'hash-a');

        $this->assertSame(1, $this->service->backfillAttachmentOwners());
        $this->assertSame(0, $this->service->backfillAttachmentOwners());
    }

    public function testASharedFileKeepsAnOwnerThatStillHoldsItAfterTheFirstOneGoes(): void
    {
        // Deduplication: two messages, one stored file, and `files.owner_id`
        // naming only one of them. Destroying that one must hand the
        // ownership over — otherwise the file points at a message that no
        // longer exists, the access registry finds no associations to ask
        // about, and the people who may read it are locked out. The
        // destruction is now purgeReference()'s, since detaching no longer
        // destroys anything.
        $first = $this->storeMessage('a@example.be');
        $second = $this->storeMessage('b@example.be');
        $this->messages->addLink($first, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $this->messages->addLink($second, 'rental', 'LOC-2', LinkOrigin::REFERENCE);

        $files = new FileRepository($this->pdo);
        $fileId = $this->storeFile();
        $files->updateOwner($fileId, 'inbound_message', $first);
        $this->messages->addAttachment($first, $fileId, 'logo.png', 'image/png', 512, 'shared');
        $this->messages->addAttachment($second, $fileId, 'logo.png', 'image/png', 512, 'shared');

        $this->assertSame(1, $this->service->purgeReference('rental', 'LOC-1'));

        $file = $files->findById($fileId);
        $this->assertNotNull($file, 'The second message still holds these bytes.');
        $this->assertSame($second, $file->ownerId);
    }

    public function testPurgingABusinessObjectStillDestroysItsMailAndItsFiles(): void
    {
        // The one path that still erases: it is a consumer's own RGPD
        // deletion of the object, where the promise to the person concerned
        // is that the mail attached to their file goes with the file.
        $id = $this->storeMessage('facture-1@example.be');
        $this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::REFERENCE);

        $fileId = $this->storeFile();
        $this->messages->addAttachment($id, $fileId, 'contrat.pdf', 'application/pdf', 1024, 'hash-a');

        $this->assertSame(1, $this->service->purgeReference('rental', 'LOC-K7Q2M4'));

        $this->assertSame(0, $this->countRows('inbound_messages'));
        $this->assertSame(0, $this->countRows('inbound_message_attachments'));
        $this->assertNull((new FileRepository($this->pdo))->findById($fileId));
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    // ── An association answers the propositions it was asked about ─────

    public function testAWholeMessageAssociationSetsAsideEveryPropositionOfThatConsumer(): void
    {
        // The propositions were alternatives to one question — « which of
        // these two bookings? » — and a person answering it by filing the
        // message under LOC-42 has answered it. A proposition that survived
        // its own answer kept asking on the next page load, and kept the
        // message out of the retention purge for ever.
        $id = $this->storeMessage('settled@mail');
        $this->messages->addCandidate($id, 'rental', $this->candidate('LOC-K7Q2M4'));
        $this->messages->addCandidate($id, 'rental', $this->candidate('LOC-K7Q2M5'));
        $this->messages->addCandidate($id, 'finance', $this->candidate('account-3'));

        $this->assertTrue($this->messages->addLink($id, 'rental', 'LOC-K7Q2M4', LinkOrigin::MANUAL));

        $standing = $this->messages->findActiveCandidates($id);
        $this->assertCount(1, $standing);
        $this->assertSame('finance', $standing[0]->consumerId, 'another module\'s question is still open');
    }

    public function testAnAttachmentLevelAssociationSetsAsideOnlyThePropositionsAboutThatAttachment(): void
    {
        $id = $this->storeMessage('partial@mail');
        $this->messages->addCandidate($id, 'finance', $this->candidate('account-3', 7));
        $this->messages->addCandidate($id, 'finance', $this->candidate('account-3', 8));

        $this->messages->addLink($id, 'finance', 'account-3', LinkOrigin::MANUAL, 7);

        $standing = $this->messages->findActiveCandidates($id);
        $this->assertCount(1, $standing);
        $this->assertSame(8, $standing[0]->attachmentId);
    }

    /** Every statement prepared from now on throws this when executed. */
    private function makeEveryWriteFailWith(\PDOException $failure): void
    {
        $statement = new class extends \PDOStatement {
            public static ?\PDOException $failure = null;

            public function execute(?array $params = null): bool
            {
                throw self::$failure ?? new \LogicException('no failure was set');
            }
        };
        $statement::$failure = $failure;
        $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [$statement::class]);
    }

    /**
     * Every INSERT prepared from now on throws this when executed, the other
     * statements run as usual. Not `makeEveryWriteFailWith()`: `addLink()` and
     * `addCandidate()` read first (« is it already there? »), and a statement
     * that fails everywhere would fail that read, outside the `try` under
     * test, and prove nothing about the INSERT.
     */
    private function makeEveryInsertFailWith(\PDOException $failure): void
    {
        $statement = new class extends \PDOStatement {
            public static ?\PDOException $failure = null;

            public function execute(?array $params = null): bool
            {
                if (str_starts_with(ltrim($this->queryString), 'INSERT')) {
                    throw self::$failure ?? new \LogicException('no failure was set');
                }

                return parent::execute($params);
            }
        };
        $statement::$failure = $failure;
        $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [$statement::class]);
    }

    /** What the driver raises for a unique index: SQLSTATE 23000, as a string code. */
    private static function duplicateKeyFailure(): \PDOException
    {
        $failure = new \PDOException('SQLSTATE[23000]: Integrity constraint violation: UNIQUE constraint failed');
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($failure, '23000');

        return $failure;
    }

    private function candidate(string $reference, int $attachmentId = 0): MessageCandidate
    {
        return new MessageCandidate($reference, 'Cible', 'sender_window', 'Explication', $attachmentId);
    }

    /**
     * A stored message says when it was RECEIVED (#1526), apart from the
     * `Date:` header its sender wrote: a consumer asking « who was this
     * sender on the day » asks it of the reception — the server's, since
     * #1534.
     */
    public function testAStoredMessageCarriesItsReceptionApartFromItsDateHeader(): void
    {
        $id = $this->storeMessage('antidate@example.be');
        $this->pdo->prepare("UPDATE inbound_messages SET received_at = '2027-10-03 08:15:00' WHERE id = ?")
            ->execute([$id]);

        $message = $this->messages->findAnyForAnalysis($id);

        $this->assertNotNull($message);
        $this->assertSame('2027-07-12 09:30:00', $message->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame('2027-10-03 08:15:00', $message->receivedAt?->format('Y-m-d H:i:s'));
    }

    /**
     * A row stored before `received_at` existed reads its storing time
     * until the reprise dates it with that same time (#1534) — never the
     * sender's `Date:`.
     */
    public function testARowStoredBeforeTheReceptionDateReadsAndIsBackfilledWithItsStoringTime(): void
    {
        $id = $this->storeMessage('ancien@example.be');
        $this->pdo->prepare(
            "UPDATE inbound_messages SET received_at = NULL, created_at = '2027-10-03 08:15:00' WHERE id = ?"
        )->execute([$id]);

        $this->assertSame(
            '2027-10-03 08:15:00',
            $this->messages->findAnyForAnalysis($id)?->receivedAt?->format('Y-m-d H:i:s')
        );

        $this->assertSame(1, $this->messages->backfillReceivedAt());
        $this->assertSame(0, $this->messages->backfillReceivedAt(), 'A second run finds nothing left to date.');
        $stmt = $this->pdo->prepare('SELECT received_at FROM inbound_messages WHERE id = ?');
        $stmt->execute([$id]);
        $this->assertSame('2027-10-03 08:15:00', $stmt->fetchColumn());
    }

    /**
     * Issue #1964: a sent copy that turns out to have been received as well
     * takes the reading of the copy the box received — « verified » was only
     * the box vouching for itself.
     */
    public function testAReceivedCopyTakesItsOwnReadingNotTheSentOnes(): void
    {
        $id = $this->messages->create(
            mailboxId: $this->mailboxId,
            folder: 'Sent',
            uidValidity: 1,
            imapUid: 700,
            messageId: 'aller-retour@example.be',
            inReplyTo: null,
            subject: 'Facture',
            fromEmail: 'jeanne@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '<p>Bonjour</p>',
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00'),
            direction: MessageDirection::SENT,
            senderVerified: true,
            senderAuthentication: SenderAuthentication::Verified
        );

        $this->messages->markReceived($id, false, SenderAuthentication::Failed);

        $message = $this->messages->findAnyForAnalysis($id);
        $this->assertNotNull($message);
        $this->assertSame(SenderAuthentication::Failed, $message->senderAuthentication);
        $this->assertTrue($message->senderUnverified());
    }

    /** The flag decides trust: a reading cannot be written against it, either way. */
    public function testTheStoredReadingNeverContradictsTheFlag(): void
    {
        $create = fn(int $uid, bool $verified, ?SenderAuthentication $reading): int => $this->messages->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: $uid,
            messageId: 'coherence-' . $uid . '@example.be',
            inReplyTo: null,
            subject: 'Facture',
            fromEmail: 'jeanne@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '<p>Bonjour</p>',
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00'),
            senderVerified: $verified,
            senderAuthentication: $reading
        );
        $verifiedButFailed = $create(710, true, SenderAuthentication::Failed);
        $unverifiedButVerified = $create(711, false, SenderAuthentication::Verified);
        $unverifiedNoReading = $create(712, false, null);

        $this->assertSame(
            SenderAuthentication::Verified,
            $this->messages->findAnyForAnalysis($verifiedButFailed)?->senderAuthentication
        );
        $this->assertSame(
            SenderAuthentication::Unknown,
            $this->messages->findAnyForAnalysis($unverifiedButVerified)?->senderAuthentication
        );
        $this->assertTrue($this->messages->findAnyForAnalysis($unverifiedButVerified)?->senderUnverified());
        $this->assertSame(
            SenderAuthentication::Unknown,
            $this->messages->findAnyForAnalysis($unverifiedNoReading)?->senderAuthentication
        );
    }

    private function storeMessageWithHtml(string $html): int
    {
        static $uid = 900;

        return $this->messages->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: ++$uid,
            messageId: 'html-' . $uid . '@example.be',
            inReplyTo: null,
            subject: 'Facture',
            fromEmail: 'jeanne@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: $html,
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00')
        );
    }

    private function storedHtml(int $id): ?string
    {
        return $this->messages->findHtmlBodiesAfter($id - 1, 1)[0]['body_html'] ?? null;
    }

    private function storeMessage(string $messageId): int
    {
        static $uid = 100;

        return $this->messages->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: ++$uid,
            messageId: $messageId,
            inReplyTo: null,
            subject: 'Facture',
            fromEmail: 'jeanne@example.be',
            fromName: 'Jeanne Martin',
            bodyText: 'Bonjour',
            bodyHtml: '<p>Bonjour</p>',
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00')
        );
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

    /**
     * Put an installation back into the shape it had before
     * inbound_message_links existed: the association lived in the message's
     * own columns.
     */
    private function writeLegacyColumns(int $messageId, string $consumerId, string $reference, string $origin): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_messages SET consumer_id = ?, business_reference = ?, link_origin = ? WHERE id = ?'
        );
        $stmt->execute([$consumerId, $reference, $origin, $messageId]);
    }

    private function countRows(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }
}
