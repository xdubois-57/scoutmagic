<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Controller;

use Core\File\FileRepository;
use Core\Http\Request;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\InboundMail\Api\AttachmentFate;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\UnreadReason;
use Modules\InboundMail\Api\MessageCandidate;
use Modules\InboundMail\Controller\InboundMailboxController;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\GeneralMailboxService;
use Modules\InboundMail\Service\InboundMailService;
use Modules\InboundMail\Service\MessageConsumerRegistry;
use Modules\InboundMail\Service\StoredMessageRemover;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\FakeDirectoryConsumer;
use Tests\Modules\InboundMail\FakeFateConsumer;
use Tests\Modules\InboundMail\FakeMessageConsumer;
use Tests\Modules\InboundMail\InboundMailTestHelper;
use Tests\TestTwig;
use Twig\Environment;

/**
 * `/courrier`, the screen itself.
 *
 * `GeneralMailboxTest` pins the paging and the filters. This pins what the
 * screen adds on top of them: that a filter arriving from a query string
 * nobody controls cannot widen what is shown, that a gesture without a
 * valid token changes nothing, and that the journal records these gestures
 * by internal id alone — this is the archive of everything the unit was
 * ever sent, and a journal that quoted it would be a second copy without a
 * retention (§8.6, §8.58).
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class InboundMailboxControllerTest extends TestCase
{
    private \PDO $pdo;
    private InboundMessageRepository $messages;
    private GeneralMailboxService $mailbox;
    private InboundMailboxController $controller;
    private InboundMailboxRepository $mailboxes;
    private int $mailboxId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        InboundMailTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->messages = new InboundMessageRepository($this->pdo, $encryption);
        $mailboxes = $this->mailboxes = new InboundMailboxRepository($this->pdo, $encryption);
        $registry = new MessageConsumerRegistry();
        $registry->register(new FakeMessageConsumer('rental'));

        $this->mailbox = new GeneralMailboxService(
            $this->messages,
            $mailboxes,
            $registry,
            new StoredMessageRemover($this->messages)
        );

        $this->controller = new InboundMailboxController(
            $this->twig(),
            $this->mailbox,
            new InboundMailService($this->messages, $mailboxes, new FileRepository($this->pdo), $registry),
            $registry,
            new JournalService(new JournalRepository($this->pdo))
        );

        $this->mailboxId = $mailboxes->create(
            ProviderType::FAKE,
            'h',
            993,
            'ssl',
            'contact@unite.be',
            'secret',
            [],
            true
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(7, 'chef@unite.be', 'admin');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    // ── The list ────────────────────────────────────────────────────────

    public function testTheListShowsWhatNothingPointsAtByDefault(): void
    {
        $bare = $this->store('bare@x');
        $linked = $this->store('linked@x');
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $body = $this->controller->index($this->get('/courrier'), [])->getBody();

        $this->assertStringContainsString('/courrier/' . $bare, $body);
        $this->assertStringNotContainsString('/courrier/' . $linked, $body);
    }

    /**
     * The complaint this comes from: « tous les e-mails sont marqués comme
     * non rattachés alors que certains le sont déjà ».
     *
     * They were not mislabelled — the page OPENS on « Sans association »,
     * so everything it showed was genuinely unattached. What made that
     * unreadable was the page itself: an intro promising « tout le
     * courrier », no count anywhere, and a badge on every single row
     * saying « Aucune association ». Three things that, together, say
     * « voilà tout ton courrier, et rien n'est rattaché ».
     */
    public function testThePageSaysHowManyItsOwnFilterIsHiding(): void
    {
        $this->store('bare@x');
        $linked = $this->store('linked@x');
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $body = $this->controller->index($this->get('/courrier'), [])->getBody();

        $this->assertStringContainsString('sans rattachement', mb_strtolower(html_entity_decode($body)));
        $this->assertStringContainsString('masqué', html_entity_decode($body));
    }

    public function testEveryFilterChoiceCarriesItsOwnCount(): void
    {
        $this->store('bare@x');
        $linked = $this->store('linked@x');
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $body = html_entity_decode($this->controller->index($this->get('/courrier'), [])->getBody());

        $this->assertStringContainsString('Sans rattachement (1)', $body);
        $this->assertStringContainsString('Rattachés (1)', $body);
        $this->assertStringContainsString('Tous (2)', $body);
    }

    public function testTheCountsFollowTheMailboxTheReaderChose(): void
    {
        // A count that ignored the mailbox choice would announce two
        // hundred messages on a box holding three — a different lie from
        // the one it exists to end.
        $this->store('bare@x');
        $other = $this->mailboxes->create(
            ProviderType::IMAP,
            'imap.test',
            993,
            'ssl',
            'autre@unite.be',
            'secret',
            ['INBOX'],
            true
        );

        $body = html_entity_decode(
            $this->controller->index($this->get('/courrier?boite=' . $other), [])->getBody()
        );

        $this->assertStringContainsString('Tous (0)', $body);
    }

    public function testNoRowIsLabelledUnattachedOnAScreenThatShowsOnlyThose(): void
    {
        // A badge on every row says nothing about the message while
        // reading like a claim about the whole mailbox.
        $this->store('bare@x');

        $body = $this->controller->index($this->get('/courrier'), [])->getBody();

        $this->assertStringNotContainsString('Aucun rattachement', $body);
    }

    public function testTheBadgeComesBackWhereItMeansSomething(): void
    {
        $this->store('bare@x');
        $linked = $this->store('linked@x');
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $body = $this->controller->index($this->get('/courrier?association=all'), [])->getBody();

        $this->assertStringContainsString('Aucun rattachement', $body);
        $this->assertStringContainsString('LOC-1', $body);
    }

    public function testAnEmptyMailboxAndAnEmptyFilterDoNotReadTheSame(): void
    {
        $empty = $this->controller->index($this->get('/courrier'), [])->getBody();
        $this->assertStringContainsString('Aucun message reçu', html_entity_decode($empty));

        $linked = $this->store('linked@x');
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $filtered = html_entity_decode($this->controller->index($this->get('/courrier'), [])->getBody());
        $this->assertStringContainsString('Aucun message ne correspond à ce filtre', $filtered);
    }

    public function testAnAssociationFilterNobodyRecognisesFallsBackToTheNarrowestOne(): void
    {
        // The value arrives in a query string, so it is whatever the caller
        // typed. Falling back to 'none' keeps an unrecognised word from
        // widening the view rather than narrowing it.
        $linked = $this->store('linked@x');
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $body = $this->controller->index($this->get('/courrier?association=tout-montrer'), [])->getBody();

        $this->assertStringNotContainsString('/courrier/' . $linked, $body);
    }

    public function testBulkMailIsOutOfTheListUntilItIsAskedFor(): void
    {
        $bulk = $this->store('bulk@x', isBulk: true);

        $this->assertStringNotContainsString(
            '/courrier/' . $bulk,
            $this->controller->index($this->get('/courrier'), [])->getBody()
        );
        $this->assertStringContainsString(
            '/courrier/' . $bulk,
            $this->controller->index($this->get('/courrier?automatique=1'), [])->getBody()
        );
    }

    // ── One message ─────────────────────────────────────────────────────

    public function testAMessageThatDoesNotExistIsNotFound(): void
    {
        $this->assertSame(404, $this->controller->show($this->get('/courrier/9999'), ['id' => '9999'])->getStatusCode());
    }

    public function testTheMessagePageShowsItsPropositions(): void
    {
        $id = $this->store('m@x');
        $this->addCandidate($id);

        $body = $this->controller->show($this->get('/courrier/' . $id), ['id' => (string) $id])->getBody();

        $this->assertStringContainsString('La Grange', $body);
    }

    /**
     * The same page, rendered by a controller whose one consumer names its
     * references with $naming — the seam the badge reads through.
     */
    private function showWithConsumerNaming(int $messageId, \Closure $naming): string
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $mailboxes = $this->mailboxes = new InboundMailboxRepository($this->pdo, $encryption);
        $registry = new MessageConsumerRegistry();
        $registry->register(new FakeMessageConsumer('rental', null, null, true, false, false, $naming));

        $controller = new InboundMailboxController(
            $this->twig(),
            new GeneralMailboxService(
                $this->messages,
                $mailboxes,
                $registry,
                new StoredMessageRemover($this->messages)
            ),
            new InboundMailService($this->messages, $mailboxes, new FileRepository($this->pdo), $registry),
            $registry,
            new JournalService(new JournalRepository($this->pdo))
        );

        return $controller->show($this->get('/courrier/' . $messageId), ['id' => (string) $messageId])->getBody();
    }

    // ── Ce que le badge affiche ─────────────────────────────────────────

    /**
     * The screens fall back to the raw business reference, and for half
     * the consumers that is a slug: « account-unknown » on a green badge
     * teaches a Chef d'Unité nothing, in a language that is not theirs.
     * `inbound_mail` cannot do better on its own, so the consumer names
     * its own object (Api\MessageConsumerInterface::describeReference()).
     */
    public function testALinkShowsTheNameItsConsumerGivesItsReference(): void
    {
        $id = $this->store('m@x');
        $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::REFERENCE, 0, null);

        $body = $this->showWithConsumerNaming($id, static fn(string $r): string => 'compte inconnu');

        $this->assertStringContainsString('compte inconnu', $body);
        $this->assertStringNotContainsString('— LOC-1', $body);
    }

    public function testAReferenceItsConsumerCannotNameIsShownAsItStands(): void
    {
        // « LOC-D4E5F6 » is already the name a manager uses out loud;
        // null must not blank the badge.
        $id = $this->store('m@x');
        $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::REFERENCE, 0, null);

        $body = $this->controller->show($this->get('/courrier/' . $id), ['id' => (string) $id])->getBody();

        $this->assertStringContainsString('LOC-1', $body);
    }

    public function testAConsumerThatThrowsWhileNamingDoesNotTakeThePageDown(): void
    {
        $id = $this->store('m@x');
        $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::REFERENCE, 0, null);

        $body = $this->showWithConsumerNaming($id, static function (string $r): string {
            throw new \RuntimeException('boom');
        });

        $this->assertStringContainsString('LOC-1', $body);
    }

    // ── Gestures ────────────────────────────────────────────────────────

    public function testConfirmingAPropositionAssociatesTheMessage(): void
    {
        $id = $this->store('m@x');
        $this->addCandidate($id);
        $candidate = $this->mailbox->candidatesFor($id)[0];

        $response = $this->post('confirmCandidate', $id, ['candidate_id' => (string) $candidate->id]);

        $this->assertSame(302, $response->getStatusCode());
        $links = $this->messages->findLinksForMessage($id);
        $this->assertCount(1, $links);
        $this->assertSame('LOC-1', $links[0]->businessReference);
    }

    public function testConfirmingAPropositionThatIsGoneChangesNothing(): void
    {
        $id = $this->store('m@x');

        $response = $this->post('confirmCandidate', $id, ['candidate_id' => '4242']);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->messages->findLinksForMessage($id));
    }

    public function testDismissingAPropositionLeavesTheMessageUnassociated(): void
    {
        $id = $this->store('m@x');
        $this->addCandidate($id);
        $candidate = $this->mailbox->candidatesFor($id)[0];

        $this->post('dismissCandidate', $id, ['candidate_id' => (string) $candidate->id]);

        $this->assertSame([], $this->mailbox->candidatesFor($id));
        $this->assertSame([], $this->messages->findLinksForMessage($id));
    }

    public function testDetachingRemovesTheAssociationAndKeepsTheMessage(): void
    {
        // Detaching is almost always a correction, and destroying what is
        // being corrected makes re-filing it impossible (§8.58).
        $id = $this->store('m@x');
        $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $this->post('detach', $id, ['consumer_id' => 'rental', 'business_reference' => 'LOC-1']);

        $this->assertSame([], $this->messages->findLinksForMessage($id));
        $this->assertNotNull($this->mailbox->find($id), 'the message stays in the unit\'s mail');
    }

    public function testAGestureWithoutAValidTokenChangesNothing(): void
    {
        $id = $this->store('m@x');
        $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $request = new Request('POST', '/courrier/' . $id . '/detacher', [], [
            'consumer_id' => 'rental',
            'business_reference' => 'LOC-1',
            '_csrf_token' => 'pas-le-bon',
        ], [], []);
        $this->controller->detach($request, ['id' => (string) $id]);

        $this->assertCount(1, $this->messages->findLinksForMessage($id));
    }

    // ── « Supprimer ce message » (issue #1534) ──────────────────────────

    /**
     * The chief's own remedy against a flood: a message nothing points at
     * goes now, with its files, and the journal names it by id and its
     * author, never by sender or subject.
     */
    public function testTheChiefDeletesAMessageNothingPointsAtWithItsFiles(): void
    {
        $storage = sys_get_temp_dir() . '/inbound-delete-' . bin2hex(random_bytes(6));
        mkdir($storage, 0777, true);
        $files = new FileRepository($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $fileStorage = new \Core\File\EncryptedFileStorageService($files, $encryption, $storage);
        $registry = new MessageConsumerRegistry();
        $controller = new InboundMailboxController(
            $this->twig(),
            new GeneralMailboxService(
                $this->messages,
                $this->mailboxes,
                $registry,
                new StoredMessageRemover($this->messages, $fileStorage)
            ),
            new InboundMailService($this->messages, $this->mailboxes, $files, $registry),
            $registry,
            new JournalService(new JournalRepository($this->pdo))
        );
        $id = $this->store('inondation@x');
        $fileId = $fileStorage->store(
            '%PDF-1.4 inondation',
            'application/pdf',
            'f.pdf',
            'inbound_mail/attachments',
            'intendant',
            'inbound_mail'
        );
        $path = $storage . '/' . $files->findById($fileId)?->relativePath;
        $this->messages->addAttachment($id, $fileId, 'f.pdf', 'application/pdf', 19, 'h');
        $this->assertFileExists($path);

        $response = $this->post('delete', $id, [], $controller);

        $this->assertSame('/courrier', $response->getHeaders()['Location'] ?? null);
        $this->assertNull($this->mailbox->find($id));
        $this->assertNull($files->findById($fileId));
        $this->assertFileDoesNotExist($path);

        $entry = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'inbound_message_deleted'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($entry);
        $this->assertSame(7, (int) $entry['user_account_id']);
        $row = (string) json_encode($entry, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString((string) $id, $row);
        $this->assertStringNotContainsString('jeanne', $row);
        $this->assertStringNotContainsString('Sujet', $row);

        @rmdir($storage . '/inbound_mail/attachments');
        @rmdir($storage . '/inbound_mail');
        @rmdir($storage);
    }

    /**
     * A file the deleted message shares with a message still filed stays,
     * and its ownership moves to that message: the access check asks the
     * owner's associations, and a gone owner has none (issue #1534).
     */
    public function testASharedFileStaysAndPassesToTheMessageStillHoldingIt(): void
    {
        $storage = sys_get_temp_dir() . '/inbound-share-' . bin2hex(random_bytes(6));
        mkdir($storage, 0777, true);
        $files = new FileRepository($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $fileStorage = new \Core\File\EncryptedFileStorageService($files, $encryption, $storage);
        $registry = new MessageConsumerRegistry();
        $controller = new InboundMailboxController(
            $this->twig(),
            new GeneralMailboxService(
                $this->messages,
                $this->mailboxes,
                $registry,
                new StoredMessageRemover($this->messages, $fileStorage)
            ),
            new InboundMailService($this->messages, $this->mailboxes, $files, $registry),
            $registry,
            new JournalService(new JournalRepository($this->pdo))
        );
        $first = $this->store('premier@x');
        $kept = $this->store('classe@x');
        $this->messages->addLink($kept, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $fileId = $fileStorage->store(
            '%PDF-1.4 partagé',
            'application/pdf',
            'f.pdf',
            'inbound_mail/attachments',
            'intendant',
            'inbound_mail',
            null,
            null,
            'inbound_message',
            $first
        );
        $this->messages->addAttachment($first, $fileId, 'f.pdf', 'application/pdf', 16, 'h');
        $this->messages->addAttachment($kept, $fileId, 'f.pdf', 'application/pdf', 16, 'h');

        $this->post('delete', $first, [], $controller);

        $this->assertNull($this->mailbox->find($first));
        $file = $files->findById($fileId);
        $this->assertNotNull($file, 'the other message still carries it');
        $this->assertSame('inbound_message', $file->ownerType);
        $this->assertSame($kept, $file->ownerId);

        $fileStorage->delete($fileId);
        @rmdir($storage . '/inbound_mail/attachments');
        @rmdir($storage . '/inbound_mail');
        @rmdir($storage);
    }

    /**
     * A second press — a double click, or another chief first — finds the
     * message gone: it says so, and does not claim an association.
     */
    public function testDeletingAMessageAlreadyGoneSaysSo(): void
    {
        $id = $this->store('m@x');
        $this->post('delete', $id, []);
        \Core\Http\FlashMessage::get();

        $response = $this->post('delete', $id, []);

        $this->assertSame('/courrier', $response->getHeaders()['Location'] ?? null);
        $flash = json_encode(\Core\Http\FlashMessage::get(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('déjà été supprimé', (string) $flash);
        $this->assertStringNotContainsString('rattaché', (string) $flash);
    }

    /**
     * A message filed somewhere is detached first, on purpose, by somebody
     * who sees what it is filed under — and one a module still proposes
     * waits for that answer.
     */
    public function testAMessageThatSomethingPointsAtIsNotDeleted(): void
    {
        $linked = $this->store('linked@x');
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $proposed = $this->store('proposed@x');
        $this->addCandidate($proposed);

        $response = $this->post('delete', $linked, []);
        $this->post('delete', $proposed, []);

        $this->assertSame('/courrier/' . $linked, $response->getHeaders()['Location'] ?? null);
        $this->assertNotNull($this->mailbox->find($linked));
        $this->assertNotNull($this->mailbox->find($proposed));
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_message_deleted'")
                ->fetchColumn()
        );
    }

    public function testADeletionWithoutAValidTokenDeletesNothing(): void
    {
        $id = $this->store('m@x');

        $this->controller->delete(new Request('POST', '/courrier/' . $id . '/suppression', [], [
            '_csrf_token' => 'pas-le-bon',
        ], [], []), ['id' => (string) $id]);

        $this->assertNotNull($this->mailbox->find($id));
    }

    public function testTheDeleteButtonIsOfferedOnlyWhereNothingPointsAtTheMessage(): void
    {
        $bare = $this->store('bare@x');
        $linked = $this->store('linked@x');
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $proposed = $this->store('proposed@x');
        $this->addCandidate($proposed);

        $this->assertStringContainsString('/courrier/' . $bare . '/suppression', $this->show($bare));
        $this->assertStringNotContainsString('/suppression', $this->show($linked));
        $this->assertStringNotContainsString('/suppression', $this->show($proposed));
    }

    /** The page says when the message was sent AND when it was received. */
    public function testTheMessageShowsItsDeclaredSendingAndItsReception(): void
    {
        $id = $this->messages->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: 999,
            messageId: 'futur@x',
            inReplyTo: null,
            subject: 'Sujet',
            fromEmail: 'jeanne@example.be',
            fromName: 'Jeanne Martin',
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2090-01-01 09:30:00'),
            receivedAt: new \DateTimeImmutable('2027-07-12 09:31:00')
        );

        $body = html_entity_decode($this->show($id));

        $this->assertStringContainsString('envoyé le 01/01/2090', $body);
        $this->assertStringContainsString('reçu le 12/07/2027', $body);
    }

    /** A message the site did not read says so, on the list and on its page (#2102). */
    public function testAnUnreadMessageSaysSoAndWhy(): void
    {
        $id = $this->messages->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: 998,
            messageId: 'lourd@x',
            inReplyTo: null,
            subject: 'Les photos du camp',
            fromEmail: 'jeanne@example.be',
            fromName: 'Jeanne Martin',
            bodyText: '',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00'),
            unreadReason: UnreadReason::TOO_LARGE,
            sizeBytes: 12 * 1024 * 1024
        );

        $list = html_entity_decode($this->controller->index($this->get('/courrier'), [])->getBody());
        $page = html_entity_decode($this->show($id));

        foreach ([$list, $page] as $body) {
            $this->assertStringContainsString('Les photos du camp', $body);
            $this->assertStringContainsString('Non lu : trop volumineux', $body);
            $this->assertStringContainsString('12,0 Mo', str_replace("\u{a0}", ' ', $body));
        }
        $this->assertStringContainsString("restent dans la boîte d'origine", html_entity_decode($page, ENT_QUOTES));
        $this->assertStringNotContainsString('ne contient aucun texte', $page);
    }

    /**
     * « Courrier reçu » lists by reception: a message its sender dated
     * 2090 is not pinned to the top for ever.
     */
    public function testTheListIsOrderedByReceptionNotByTheSendersDate(): void
    {
        $future = $this->messages->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: 998,
            messageId: 'futur@x',
            inReplyTo: null,
            subject: 'Sujet',
            fromEmail: 'jeanne@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2090-01-01 09:30:00'),
            receivedAt: new \DateTimeImmutable('2027-07-10 09:30:00')
        );
        $recent = $this->messages->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: 997,
            messageId: 'recent@x',
            inReplyTo: null,
            subject: 'Sujet',
            fromEmail: 'jeanne@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00'),
            receivedAt: new \DateTimeImmutable('2027-07-12 09:31:00')
        );

        $ids = array_map(static fn($m): int => $m->id, $this->mailbox->page([], null)['messages']);

        $this->assertSame([$recent, $future], $ids);
    }

    // ── The journal ─────────────────────────────────────────────────────

    public function testTheJournalRecordsTheGestureByIdAndQuotesNothing(): void
    {
        // This screen is the archive of everything the unit was ever sent.
        // A journal that named a sender or a subject would be a second copy
        // of it, and one with no retention at all.
        $id = $this->store('m@x');
        $this->addCandidate($id);
        $candidate = $this->mailbox->candidatesFor($id)[0];

        $this->post('confirmCandidate', $id, ['candidate_id' => (string) $candidate->id]);

        $entry = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'inbound_candidate_confirmed'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($entry);
        $row = json_encode($entry, JSON_UNESCAPED_UNICODE);
        $this->assertIsString($row);

        $this->assertStringContainsString((string) $id, $row);
        $this->assertStringNotContainsString('jeanne@example.be', $row);
        $this->assertStringNotContainsString('Sujet', $row);
        $this->assertStringNotContainsString('La Grange', $row);
    }

    // ── Harness ─────────────────────────────────────────────────────────

    private function get(string $path): Request
    {
        $query = [];
        if (str_contains($path, '?')) {
            parse_str(explode('?', $path, 2)[1], $query);
        }

        return new Request('GET', explode('?', $path, 2)[0], $query, [], [], []);
    }

    /**
     * @param array<string, string> $body
     */
    // ── « Rattacher à… » (Api\ReferenceDirectory) ────────────────────────

    public function testTheChiefFilesAMessageUnderATargetTheModuleOffers(): void
    {
        $camps = new FakeDirectoryConsumer('camps', ['camp-1' => 'Ferme du Bois-Joli — juillet 2027']);
        $controller = $this->controllerWith($camps);
        $id = $this->store('m@x');

        $response = $this->post('attach', $id, [
            'consumer_id' => 'camps',
            'business_reference' => 'camp-1',
        ], $controller);

        $this->assertSame(302, $response->getStatusCode());
        $links = $this->messages->findLinksForMessage($id);
        $this->assertCount(1, $links);
        $this->assertSame('camp-1', $links[0]->businessReference);
        $this->assertSame(LinkOrigin::MANUAL, $links[0]->origin);
        $this->assertSame(7, $links[0]->createdByUserAccountId, 'a manual association names its author');
        $this->assertCount(1, $camps->linked, 'the module is told, so it can file the attachments');
    }

    public function testATargetTheModuleNeverOfferedIsRefused(): void
    {
        // A hand-crafted POST naming an object that does not exist must
        // not create an association — and this screen cannot know what a
        // reference looks like, so the module's own search is the check.
        $controller = $this->controllerWith(new FakeDirectoryConsumer('camps', ['camp-1' => 'Ferme']));
        $id = $this->store('m@x');

        $this->post('attach', $id, ['consumer_id' => 'camps', 'business_reference' => 'camp-99'], $controller);

        $this->assertSame([], $this->messages->findLinksForMessage($id));
    }

    public function testAModuleWithoutADirectoryCannotBeFiledUnderByHand(): void
    {
        // The default registry holds a consumer with no directory: the
        // gesture is not offered towards it, and a POST is refused.
        $id = $this->store('m@x');

        $this->post('attach', $id, ['consumer_id' => 'rental', 'business_reference' => 'LOC-1']);

        $this->assertSame([], $this->messages->findLinksForMessage($id));
        $this->assertStringNotContainsString('Rattacher à…', $this->show($id));
    }

    public function testTheMessagePageOffersTheGestureAndLinksEachObject(): void
    {
        $controller = $this->controllerWith(new FakeDirectoryConsumer('camps', ['camp-1' => 'Ferme du Bois-Joli']));
        $id = $this->store('m@x');
        $this->messages->addLink($id, 'camps', 'camp-1', LinkOrigin::REFERENCE);

        $html = $controller->show(new Request('GET', '/courrier/' . $id, [], [], [], []), ['id' => (string) $id])->getBody();

        $this->assertStringContainsString('Rattacher à…', $html);
        $this->assertStringContainsString('href="/objets/camp-1"', $html, 'the association leads to its object');
    }

    public function testTheTargetSearchAnswersFromTheModulesOwnDirectory(): void
    {
        $controller = $this->controllerWith(new FakeDirectoryConsumer('camps', ['camp-1' => 'Ferme du Bois-Joli']));

        $response = $controller->searchTargets(
            new Request('GET', '/courrier/cibles', ['module' => 'camps', 'q' => 'bois'], [], [], []),
            []
        );

        $payload = json_decode($response->getBody(), true);
        $this->assertTrue($payload['success']);
        $this->assertSame('camp-1', $payload['targets'][0]['reference']);
        $this->assertSame('Ferme du Bois-Joli', $payload['targets'][0]['label']);
    }

    public function testTheTargetSearchIsEmptyForAModuleWithoutADirectory(): void
    {
        $response = $this->controller->searchTargets(
            new Request('GET', '/courrier/cibles', ['module' => 'rental', 'q' => 'x'], [], [], []),
            []
        );

        $this->assertSame([], json_decode($response->getBody(), true)['targets']);
    }

    // ── A module whose directory fails ───────────────────────────────────

    /**
     * The module cannot search its own objects. The field must not take
     * the page down with it: the search answers, successfully, that it has
     * nothing to offer.
     */
    public function testATargetSearchWhoseModuleFailsAnswersWithNoTargets(): void
    {
        $controller = $this->controllerWith(new FakeDirectoryConsumer('camps', ['camp-1' => 'Ferme'], broken: true));

        $response = $controller->searchTargets(
            new Request('GET', '/courrier/cibles', ['module' => 'camps', 'q' => 'ferme'], [], [], []),
            []
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true, 'targets' => []], json_decode($response->getBody(), true));
    }

    /**
     * Filing under a target whose module cannot confirm it exists is
     * refused, and refused the way an unknown target is: the module's own
     * search IS the check, and an unanswered check is not a yes.
     */
    public function testFilingUnderATargetWhoseModuleCannotConfirmItIsRefused(): void
    {
        $camps = new FakeDirectoryConsumer('camps', ['camp-1' => 'Ferme'], broken: true);
        $controller = $this->controllerWith($camps);
        $id = $this->store('m@x');

        $response = $this->post('attach', $id, [
            'consumer_id' => 'camps',
            'business_reference' => 'camp-1',
        ], $controller);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/courrier/' . $id, $response->getHeaders()['Location'] ?? null);
        $this->assertSame(
            ['type' => 'error', 'message' => 'Choisissez une cible parmi celles proposées.'],
            \Core\Http\FlashMessage::get()
        );
        $this->assertSame([], $this->messages->findLinksForMessage($id));
        $this->assertSame([], $camps->linked, 'the module is told nothing');
    }

    /**
     * The message page lists an association whose module cannot say where
     * its object lives. The page still renders, names the reference, and
     * offers no link rather than a broken one.
     */
    public function testAnAssociationWhoseModuleCannotLinkItIsShownWithoutALink(): void
    {
        $controller = $this->controllerWith(new FakeDirectoryConsumer('camps', ['camp-1' => 'Ferme'], broken: true));
        $id = $this->store('m@x');
        $this->messages->addLink($id, 'camps', 'camp-1', LinkOrigin::REFERENCE);

        $response = $controller->show(new Request('GET', '/courrier/' . $id, [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('camp-1', $response->getBody());
        $this->assertStringNotContainsString('/objets/camp-1', $response->getBody());
    }

    // ── What became of each attachment (#1406) ─────────────────────────

    public function testALinkShowsWhatBecameOfEachAttachmentItCovers(): void
    {
        $consumer = new FakeFateConsumer('finance', [
            new AttachmentFate(1, AttachmentFate::CREATED, 'Reçu créé', '/finance/receipts?account_id=3', 'Louveteaux'),
            new AttachmentFate(2, AttachmentFate::DELETED, 'Reçu identique supprimé dans Finance — non recréé'),
        ]);
        $controller = $this->controllerWith($consumer);
        $id = $this->store('fates@x');
        $this->messages->addLink($id, 'finance', 'account-unknown', LinkOrigin::ATTACHMENT);

        $html = $controller->show(new Request('GET', '/courrier/' . $id, [], [], [], []), ['id' => (string) $id])->getBody();

        $this->assertStringContainsString('data-attachment-fate="created"', $html);
        $this->assertStringContainsString('Reçu créé', $html);
        $this->assertStringContainsString('href="/finance/receipts?account_id=3"', $html, 'the receipt is one click away');
        $this->assertStringContainsString('Louveteaux', $html);
        $this->assertStringContainsString('data-attachment-fate="deleted"', $html);
        $this->assertStringContainsString('Reçu identique supprimé dans Finance — non recréé', $html);
        $this->assertCount(1, $consumer->asked, 'asked once for the one link');
    }

    public function testAFateWithoutAUrlIsTheStateAlone(): void
    {
        $controller = $this->controllerWith(new FakeFateConsumer('finance', [
            new AttachmentFate(1, AttachmentFate::ALREADY_PRESENT, 'Reçu déjà présent dans Finance'),
        ]));
        $id = $this->store('nolink@x');
        $this->messages->addLink($id, 'finance', 'account-unknown', LinkOrigin::ATTACHMENT);

        $html = $controller->show(new Request('GET', '/courrier/' . $id, [], [], [], []), ['id' => (string) $id])->getBody();

        $this->assertStringContainsString('Reçu déjà présent dans Finance', $html);
        $this->assertStringNotContainsString('/finance/receipts', $html, 'no link where the viewer may not look');
    }

    public function testAConsumerThatCannotSayWhatBecameOfItsAttachmentsDoesNotTakeThePageDown(): void
    {
        $controller = $this->controllerWith(new FakeFateConsumer('finance', [], broken: true));
        $id = $this->store('broken@x');
        $this->messages->addLink($id, 'finance', 'account-unknown', LinkOrigin::ATTACHMENT);

        $response = $controller->show(new Request('GET', '/courrier/' . $id, [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('data-attachment-fate', $response->getBody());
    }

    public function testAConsumerThatDoesNotReportAddsNoLineUnderItsLink(): void
    {
        $controller = $this->controllerWith(new FakeMessageConsumer('camps'));
        $id = $this->store('silent@x');
        $this->messages->addLink($id, 'camps', 'camp-1', LinkOrigin::REFERENCE);

        $html = $controller->show(new Request('GET', '/courrier/' . $id, [], [], [], []), ['id' => (string) $id])->getBody();

        $this->assertStringNotContainsString('data-attachment-fate', $html);
    }

    // ── « Avec proposition à confirmer » ────────────────────────────────

    public function testTheProposedFilterShowsOnlyWhatAwaitsADecision(): void
    {
        $waiting = $this->store('a@x');
        $this->addCandidate($waiting);
        $quiet = $this->store('b@x');

        $html = $this->controller->index(
            new Request('GET', '/courrier', ['association' => 'proposed'], [], [], []),
            []
        )->getBody();

        $this->assertStringContainsString('Avec proposition à confirmer (1)', $html);
        $this->assertStringContainsString('href="/courrier/' . $waiting . '"', $html);
        $this->assertStringNotContainsString('href="/courrier/' . $quiet . '"', $html);
    }

    public function testTheListSaysHowManyPropositionsWaitWhateverTheFilter(): void
    {
        $waiting = $this->store('a@x');
        $this->addCandidate($waiting);

        $html = $this->controller->index(new Request('GET', '/courrier', [], [], [], []), [])->getBody();

        $this->assertMatchesRegularExpression('/1 message\s+attend votre décision/u', html_entity_decode($html));
        $this->assertStringContainsString('association=proposed', $html);
    }

    private function controllerWith(FakeMessageConsumer ...$consumers): InboundMailboxController
    {
        $registry = new MessageConsumerRegistry();
        foreach ($consumers as $consumer) {
            $registry->register($consumer);
        }

        return new InboundMailboxController(
            $this->twig(),
            new GeneralMailboxService(
                $this->messages,
                $this->mailboxes,
                $registry,
                new StoredMessageRemover($this->messages)
            ),
            new InboundMailService($this->messages, $this->mailboxes, new FileRepository($this->pdo), $registry),
            $registry,
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function show(int $messageId): string
    {
        return $this->controller
            ->show(new Request('GET', '/courrier/' . $messageId, [], [], [], []), ['id' => (string) $messageId])
            ->getBody();
    }

    private function post(
        string $action,
        int $messageId,
        array $body,
        ?InboundMailboxController $controller = null
    ): \Core\Http\Response {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $body['_csrf_token'] = $token;

        return ($controller ?? $this->controller)->{$action}(
            new Request('POST', '/courrier/' . $messageId, [], $body, [], []),
            ['id' => (string) $messageId]
        );
    }

    private function store(string $messageId, bool $isBulk = false): int
    {
        static $uid = 100;

        return $this->messages->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: ++$uid,
            messageId: $messageId,
            inReplyTo: null,
            subject: 'Sujet',
            fromEmail: 'jeanne@example.be',
            fromName: 'Jeanne Martin',
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00'),
            isBulk: $isBulk
        );
    }

    private function addCandidate(int $messageId): void
    {
        $this->messages->addCandidate($messageId, 'rental', new MessageCandidate(
            businessReference: 'LOC-1',
            label: 'La Grange — 12 au 15 septembre',
            evidenceType: 'sender_window',
            explanation: "L'expéditeur est le locataire, et le message est arrivé pendant son séjour."
        ));
    }

    private function twig(): Environment
    {
        $twig = TestTwig::create(['inbound_mail']);

        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'admin');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('csp_nonce', 'test-nonce');

        return $twig;
    }
}
