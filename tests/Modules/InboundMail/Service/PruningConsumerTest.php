<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Service;

use Modules\InboundMail\Api\MailboxPurpose;
use Modules\InboundMail\Api\AnalysisResult;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\PruningConsumerInterface;
use Modules\InboundMail\Client\FakeMailboxClient;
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
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\InboundMail\Client\PruningFakeMailboxClient;
use Tests\Modules\InboundMail\FakeMessageConsumer;
use Tests\Modules\InboundMail\InboundMailTestHelper;
use Tests\DatabaseTestHelper;

/**
 * Removing a message from a remote mailbox — the one write this module
 * can make, and the two locks that hold it (roadmap IT-07).
 *
 * **The interesting cases are the refusals.** Deleting somebody's mail is
 * the gravest thing this module could be asked to do, so most of this
 * file is about the paths that must remove nothing: an ordinary consumer,
 * an ordinary client, a consumer that says no.
 *
 * @group database
 */
#[Group('database')]
class PruningConsumerTest extends TestCase
{
    private \PDO $pdo;
    private MessageConsumerRegistry $registry;
    private int $mailboxId;
    private string $storagePath = '';

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        InboundMailTestHelper::createTables($this->pdo);
        $this->registry = new MessageConsumerRegistry();
        $this->storagePath = sys_get_temp_dir() . '/scoutmagic-prune-' . bin2hex(random_bytes(6));
        mkdir($this->storagePath . '/inbound', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/inbound/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->storagePath . '/inbound')) {
            rmdir($this->storagePath . '/inbound');
        }
        if (is_dir($this->storagePath)) {
            rmdir($this->storagePath);
        }
    }

    /**
     * A consumer that declares the pruning contract and answers as told.
     */
    private function pruningConsumer(bool $answer, bool $fails = false): object
    {
        return new class ($answer, $fails) extends FakeMessageConsumer implements PruningConsumerInterface {
            public int $asked = 0;

            public function __construct(private bool $answer, private bool $fails)
            {
                parent::__construct(
                    id: 'core_mail_seed',
                    onAnalyze: static fn(CandidateMessage $m): AnalysisResult => AnalysisResult::nothing()
                );
            }

            public function shouldPruneAfterAnalysis(CandidateMessage $message): bool
            {
                $this->asked++;
                if ($this->fails) {
                    throw new \RuntimeException('the seed module could not decide');
                }

                return $this->answer;
            }
        };
    }

    /**
     * @param (\Closure(int, InboundMessageRepository): void)|null $before run once the box exists, before
     *   the pass
     */
    private function syncWith(
        FakeMailboxClient $client,
        string $reservedTo = 'core_mail_seed',
        ?\Closure $before = null
    ): void {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $mailboxRepository = new InboundMailboxRepository($this->pdo, $encryption);
        $messageRepository = new InboundMessageRepository($this->pdo, $encryption);

        $this->mailboxId = $mailboxRepository->create(
            ProviderType::FAKE,
            'imap.test',
            993,
            'ssl',
            'temoin@unite.be',
            'un-mot-de-passe',
            ['INBOX'],
            true
        );
        // A seed box: reserved to the seed consumer, the only kind of box it
        // reads (Api\MailboxPurpose::RESERVED_ONLY_CONSUMERS).
        $mailboxRepository->setPurpose($this->mailboxId, MailboxPurpose::DEDICATED, $reservedTo);
        if ($before !== null) {
            $before($this->mailboxId, $messageRepository);
        }

        $client->addRawMessage('INBOX', 7, InboundMailTestHelper::rawMessage([
            'From' => 'expediteur@exemple.be',
            'Message-ID' => '<copie@unite.be>',
            'Subject' => 'Le camp de cet été',
        ], 'Bonjour'));

        $factory = new MailboxClientFactory();
        $factory->register(ProviderType::FAKE, $client);

        (new MailboxSyncService(
            $mailboxRepository,
            $messageRepository,
            $this->registry,
            new MessageContentSanitizer(new HtmlSanitizer()),
            new AttachmentPolicy(),
            new MailboxErrorFormatter(),
            $factory,
            new AnalysisResultApplier($messageRepository),
            \Tests\Support\EncryptingUploads::handler(new FileRepository($this->pdo), $this->storagePath)
        ))->syncAll(new \DateTimeImmutable('2026-09-20 10:00:00'));
    }

    /**
     * **Both locks open**: the consumer declared the contract and said
     * yes, and the client can delete. This is the one path that removes
     * anything.
     */
    public function testAMessageIsRemovedWhenBothHalvesAgree(): void
    {
        $this->registry->register($this->pruningConsumer(true));
        $client = new PruningFakeMailboxClient();

        $this->syncWith($client);

        $this->assertSame([['folder' => 'INBOX', 'uid' => 7]], $client->deleted);
    }

    /** The consumer says no: nothing goes. */
    public function testNothingIsRemovedWhenTheConsumerSaysNo(): void
    {
        $consumer = $this->pruningConsumer(false);
        $this->registry->register($consumer);
        $client = new PruningFakeMailboxClient();

        $this->syncWith($client);

        $this->assertSame(1, $consumer->asked, 'It must still be asked.');
        $this->assertSame([], $client->deleted);
    }

    /**
     * **An ordinary consumer is never even asked**, and this is the lock
     * that matters most: every consumer on this site but one is ordinary,
     * and none of them can remove anything however they behave.
     */
    public function testAnOrdinaryConsumerCannotRemoveAnything(): void
    {
        $analysed = 0;
        $this->registry->register(new FakeMessageConsumer(
            id: 'rental',
            onAnalyze: static function (CandidateMessage $m) use (&$analysed): AnalysisResult {
                $analysed++;

                return AnalysisResult::nothing();
            }
        ));
        $client = new PruningFakeMailboxClient();

        // Rental's own box, so rental is the one asked — and, not being a
        // pruning consumer, it removes nothing.
        $this->syncWith($client, 'rental');

        $this->assertSame(1, $analysed, 'the box was read and its message analysed');
        $this->assertSame([], $client->deleted);
    }

    /**
     * **And a client that cannot write is the other half.** Most clients
     * cannot, on purpose — the reading contract has no vocabulary for it
     * — so a consumer asking to prune against one removes nothing and
     * raises nothing.
     */
    public function testAConsumerAskingAnOrdinaryClientRemovesNothing(): void
    {
        $consumer = $this->pruningConsumer(true);
        $this->registry->register($consumer);

        // The plain fake: reading contract only.
        $this->syncWith(new FakeMailboxClient());

        // Not even asked: there is nothing that could act on the answer.
        $this->assertSame(0, $consumer->asked);
        $this->assertSame(1, $this->countMessages(), 'And the message was still stored and analysed.');
    }

    private function countMessages(): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM inbound_messages');
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * **A pruned message is never written down either**, and this is the
     * half of the promise that was missing.
     *
     * `store()` keeps the body unless a CLAIMANT asks otherwise, and
     * `anyWants()` answers its default — `true` — on an empty claimant
     * list. A seed consumer claims nothing on purpose, so the full
     * mailing was written to `inbound_messages` on every seed copy and
     * sat there until the ordinary retention purge, long after the remote
     * copy had been deleted. The privacy notice this iteration wrote
     * promises the opposite in as many words: « ne conservant ensuite que
     * ce constat — un nom de fournisseur, un dossier, une date ».
     *
     * It is also the only coherent reading of the prune: the message is
     * gone from the mailbox, so a stored row points at nothing and could
     * never be re-read.
     */
    public function testAPrunedMessageIsNotStoredLocallyEither(): void
    {
        $this->registry->register($this->pruningConsumer(true));

        $this->syncWith(new PruningFakeMailboxClient());

        $this->assertSame(
            0,
            $this->countMessages(),
            'the copy was removed from the mailbox and kept in the database — the worst of both.'
        );
    }

    /**
     * Stored by an earlier pass that died before its attachments, and
     * pruned when read again (#1466 review): it is not stored again, so the
     * resumption never reaches it — but its pending mark must not outlive
     * the pass, or it stays out of the deferred analysis for good.
     */
    public function testAPrunedMessageLeftPendingByADeadPassIsReleased(): void
    {
        $this->registry->register($this->pruningConsumer(true));
        $pending = 0;

        $this->syncWith(
            new PruningFakeMailboxClient(),
            before: function (int $mailboxId, InboundMessageRepository $messages) use (&$pending): void {
                $pending = $messages->create(
                    mailboxId: $mailboxId,
                    folder: 'INBOX',
                    uidValidity: 0,
                    imapUid: 7,
                    messageId: 'copie@unite.be',
                    inReplyTo: null,
                    subject: 'Le camp de cet été',
                    fromEmail: 'expediteur@exemple.be',
                    fromName: null,
                    bodyText: 'Bonjour',
                    bodyHtml: '',
                    sentAt: new \DateTimeImmutable('2026-09-19 10:00:00'),
                    attachmentsPending: true,
                    claimedAt: new \DateTimeImmutable('2026-09-19 10:00:00')
                );
            }
        );

        $this->assertFalse((new InboundMessageRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        ))->attachmentsPending($pending));
    }

    /**
     * The same message while another pass still holds its claim (#1466
     * review): it is not deleted, since once gone from the server it could
     * never be read again to take the claim — its mark would stay up for
     * good. It is left on the server, pending, for a later pass.
     */
    public function testAPendingMessageAnotherPassIsWritingIsNotPruned(): void
    {
        $this->registry->register($this->pruningConsumer(true));
        $client = new PruningFakeMailboxClient();
        $pending = 0;

        $this->syncWith(
            $client,
            before: function (int $mailboxId, InboundMessageRepository $messages) use (&$pending): void {
                $pending = $messages->create(
                    mailboxId: $mailboxId,
                    folder: 'INBOX',
                    uidValidity: 0,
                    imapUid: 7,
                    messageId: 'copie@unite.be',
                    inReplyTo: null,
                    subject: 'Le camp de cet été',
                    fromEmail: 'expediteur@exemple.be',
                    fromName: null,
                    bodyText: 'Bonjour',
                    bodyHtml: '',
                    sentAt: new \DateTimeImmutable('2026-09-20 09:59:00'),
                    attachmentsPending: true,
                    claimedAt: new \DateTimeImmutable('2026-09-20 09:59:00')
                );
            }
        );

        $this->assertSame([], $client->deleted);
        $this->assertTrue((new InboundMessageRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        ))->attachmentsPending($pending));
    }

    /** A message nobody pruned is stored exactly as it always was. */
    public function testAMessageThatWasNotPrunedIsStillStored(): void
    {
        $this->registry->register($this->pruningConsumer(false));

        $this->syncWith(new PruningFakeMailboxClient());

        $this->assertSame(1, $this->countMessages());
    }

    /**
     * **A delete the server refused does not count as pruned.** The
     * caller skips storing on a yes, so answering yes for a delete that
     * did not happen would lose the message from both places at once.
     */
    public function testAMessageWhoseDeletionFailedIsStillStored(): void
    {
        $this->registry->register($this->pruningConsumer(true));
        $client = new PruningFakeMailboxClient();
        $client->refuseDeletion = true;

        $this->syncWith($client);

        $this->assertSame(
            1,
            $this->countMessages(),
            'the message is still in the mailbox, so it is still the sync\'s to record.'
        );
    }

    /**
     * **A consumer that fails while deciding removes nothing**, and the
     * sync keeps the message. Housekeeping never costs the unit its mail:
     * a failure here reads as « not pruned », which is the direction that
     * loses nothing — the copy stays in the box and is written down.
     */
    public function testAConsumerThatFailsWhileDecidingRemovesNothingAndTheMessageIsStored(): void
    {
        $consumer = $this->pruningConsumer(true, fails: true);
        $this->registry->register($consumer);
        $client = new PruningFakeMailboxClient();

        $this->syncWith($client);

        $this->assertSame(1, $consumer->asked);
        $this->assertSame([], $client->deleted);
        $this->assertSame(1, $this->countMessages());
        $state = $this->pdo->query('SELECT sync_state, last_error FROM inbound_mailboxes')->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($state);
        $this->assertNull($state['last_error'], 'and the box is not reported as failing');
    }
}
