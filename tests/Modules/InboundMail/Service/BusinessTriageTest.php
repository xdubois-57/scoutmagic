<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Service;

use Core\File\FileRepository;
use Core\Security\EncryptionService;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MailboxPurpose;
use Modules\InboundMail\Api\MessageCandidate;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\GeneralMailboxService;
use Modules\InboundMail\Service\StoredMessageRemover;
use Modules\InboundMail\Service\InboundMailService;
use Modules\InboundMail\Service\MessageConsumerRegistry;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\FakeMessageConsumer;
use Tests\Modules\InboundMail\InboundMailTestHelper;

/**
 * The business triage list: what a consumer's own users may sort.
 *
 * The one method on `Api\InboundMailInterface` that returns messages the
 * caller did not name a reference for — so what this file pins is that it
 * is still not a general read. Everything it adds comes from the mailbox
 * configuration — the box reserved to the consumer, read in full — and a
 * consumer cannot widen its own scope by calling it.
 *
 * **Rule A** (§8.58): on the general box a module's users see what is
 * attached to something they manage, never a proposition; the Staff d'U
 * settles those in « Courrier reçu ». On the module's reserved box they see
 * everything, propositions included.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class BusinessTriageTest extends TestCase
{
    private \PDO $pdo;
    private InboundMessageRepository $messages;
    private InboundMailboxRepository $mailboxes;
    private InboundMailService $service;
    private MessageConsumerRegistry $registry;
    private int $sharedBox;
    /** Reserved to camps. */
    private int $dedicatedBox;
    /** Reserved to rental. */
    private int $rentalBox;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        InboundMailTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->messages = new InboundMessageRepository($this->pdo, $encryption);
        $this->mailboxes = new InboundMailboxRepository($this->pdo, $encryption);

        $registry = new MessageConsumerRegistry();
        $registry->register(new FakeMessageConsumer('rental'));
        $registry->register(new FakeMessageConsumer('camps'));
        $this->registry = $registry;

        $this->service = new InboundMailService(
            $this->messages,
            $this->mailboxes,
            new FileRepository($this->pdo),
            $registry
        );

        $this->sharedBox = $this->createMailbox('unite@unite.be');
        $this->dedicatedBox = $this->createMailbox('camps@unite.be');
        $this->mailboxes->setPurpose($this->dedicatedBox, MailboxPurpose::DEDICATED, 'camps');
        $this->rentalBox = $this->createMailbox('locations@unite.be');
        $this->mailboxes->setPurpose($this->rentalBox, MailboxPurpose::DEDICATED, 'rental');
    }

    // ── What the list contains ──────────────────────────────────────────

    public function testTheListCarriesWhatThisConsumerAttachedToAReferenceTheUserManages(): void
    {
        $mine = $this->store('mine@x', $this->sharedBox);
        $someoneElses = $this->store('theirs@x', $this->sharedBox);
        $this->messages->addLink($mine, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $this->messages->addLink($someoneElses, 'rental', 'LOC-9', LinkOrigin::REFERENCE);

        $this->assertSame(
            [$mine],
            $this->ids($this->service->findForTriage('rental', ['LOC-1']))
        );
    }

    public function testTheListCarriesPropositionsOnTheModulesOwnBox(): void
    {
        // A proposition exists to be confirmed or dismissed by somebody who
        // knows. On the module's own box, that is its users (D4).
        $proposed = $this->store('proposed@x', $this->rentalBox);
        $this->addCandidate($proposed, 'rental', 'LOC-1');

        $this->assertSame(
            [$proposed],
            $this->ids($this->service->findForTriage('rental', ['LOC-1'], 50, false, true))
        );
        $shown = $this->service->findCandidatesFor('rental', [$proposed]);
        $this->assertSame('LOC-1', $shown[$proposed][0]->businessReference);
        $this->assertSame(1, $this->service->countCandidatesFor('rental'));
    }

    /**
     * Rule A (D3). A message of the general box that rental merely
     * PROPOSED for a booking is not shown to rental's users at all: not in
     * the triage list, not among the propositions a row renders, not in
     * the attention counter. It waits in « Courrier reçu » for the Staff
     * d'U.
     */
    public function testAPropositionOnTheGeneralBoxIsNeverShownToTheModule(): void
    {
        $proposed = $this->store('proposed@x', $this->sharedBox);
        $this->addCandidate($proposed, 'rental', 'LOC-1');

        $this->assertSame([], $this->service->findForTriage('rental', ['LOC-1']));
        $this->assertSame([], $this->service->triageRows('rental', ['LOC-1']));
        $this->assertSame([], $this->service->findCandidatesFor('rental', [$proposed]));
        $this->assertSame(0, $this->service->countCandidatesFor('rental'));
        $this->assertFalse(
            $this->service->confirmCandidate('rental', ['LOC-1'], $proposed, $this->candidateId($proposed)),
            'a proposition the module is not shown is not one it can answer'
        );
        $this->assertCount(1, $this->messages->findActiveCandidates($proposed), 'it is still standing');
    }

    /**
     * And once the Staff d'U confirms it, it is an association like any
     * other: the message is on the booking, where rental's users see it.
     */
    public function testOnceConfirmedTheGeneralBoxMessageIsTheModules(): void
    {
        $proposed = $this->store('proposed@x', $this->sharedBox);
        $this->addCandidate($proposed, 'rental', 'LOC-1');

        $staff = new GeneralMailboxService(
            $this->messages,
            $this->mailboxes,
            $this->registry,
            new StoredMessageRemover($this->messages)
        );
        $this->assertTrue($staff->confirmCandidate($proposed, $this->candidateId($proposed), 7));

        $this->assertSame([$proposed], $this->ids($this->service->findForTriage('rental', ['LOC-1'])));
        $this->assertCount(1, $this->service->findForReference('rental', 'LOC-1'));
        $this->assertSame(0, $this->service->countCandidatesFor('rental'));
    }

    public function testAPropositionSomebodySetAsideLeavesTheList(): void
    {
        $proposed = $this->store('proposed@x', $this->rentalBox);
        $this->addCandidate($proposed, 'rental', 'LOC-1');

        $this->assertTrue($this->service->dismissCandidate('rental', ['LOC-1'], $proposed, $this->candidateId($proposed)));

        $this->assertSame([], $this->service->findForTriage('rental', ['LOC-1'], 50, false, true));
    }

    public function testAnotherModulesBusinessIsNeverInThisModulesList(): void
    {
        $theirs = $this->store('theirs@x', $this->sharedBox);
        $this->messages->addLink($theirs, 'camps', 'camp-1', LinkOrigin::REFERENCE);
        $this->addCandidate($theirs, 'camps', 'camp-2');

        $this->assertSame([], $this->service->findForTriage('rental', ['camp-1', 'camp-2']));
    }

    public function testAManagerWhoManagesNothingSeesNothing(): void
    {
        $linked = $this->store('linked@x', $this->sharedBox);
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $this->assertSame([], $this->service->findForTriage('rental', []));
    }

    // ── What the configuration adds, and only the configuration ─────────

    public function testADedicatedBoxContributesEverythingItHolds(): void
    {
        $unattached = $this->store('anything@x', $this->dedicatedBox);

        $this->assertSame([$unattached], $this->ids($this->service->findForTriage('camps', [])));
    }

    /**
     * A consumer whose users are narrower than the module asks for its own
     * references only, and the narrowing happens in the query, BEFORE the
     * limit: a box's most recent messages are not a sample of anybody's.
     */
    public function testOwnReferencesOnlyLeavesTheBoxReadInFullOutBeforeTheLimit(): void
    {
        $mine = $this->store('mine@x', $this->rentalBox);
        $this->messages->addLink($mine, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        for ($i = 0; $i < 3; $i++) {
            $this->store('newer' . $i . '@x', $this->rentalBox);
        }

        $this->assertNotContains($mine, $this->ids($this->service->findForTriage('rental', ['LOC-1'], 3)));
        $this->assertSame([$mine], $this->ids($this->service->findForTriage('rental', ['LOC-1'], 3, false, true)));
        $this->assertSame(
            [$mine],
            array_map(
                static fn(array $row): int => $row['message']->id,
                $this->service->triageRows('rental', ['LOC-1'], 3, false, true)
            )
        );
    }

    public function testTheGeneralBoxContributesNothingOnItsOwn(): void
    {
        // Every module analyses it, and none reads it: « analyser » is not
        // « lire ».
        $this->store('anything@x', $this->sharedBox);

        $this->assertSame([], $this->service->findForTriage('rental', []));
        $this->assertSame([], $this->service->findForTriage('camps', []));
    }

    public function testAConsumerCannotWidenItsOwnScopeByAskingForOtherPeoplesReferences(): void
    {
        // The references it passes are the ones it may reach. Naming
        // somebody else's does not conjure a message it was never shown —
        // but naming another CONSUMER's reference must not either.
        $theirs = $this->store('theirs@x', $this->sharedBox);
        $this->messages->addLink($theirs, 'camps', 'camp-1', LinkOrigin::REFERENCE);

        $this->assertSame([], $this->service->findForTriage('rental', ['camp-1']));
    }

    // ── Confirming and dismissing, scoped ───────────────────────────────

    public function testConfirmingAPropositionRecordsAManualAssociation(): void
    {
        $id = $this->store('m@x', $this->rentalBox);
        $this->addCandidate($id, 'rental', 'LOC-1');

        $this->assertTrue($this->service->confirmCandidate('rental', ['LOC-1'], $id, $this->candidateId($id), 7));

        $links = $this->messages->findLinksForMessage($id);
        $this->assertCount(1, $links);
        $this->assertSame(LinkOrigin::MANUAL, $links[0]->origin);
        $this->assertSame('LOC-1', $links[0]->businessReference);
        $this->assertSame([], $this->messages->findActiveCandidates($id), 'and it stops being asked');
    }

    public function testAPropositionTargetingSomethingTheUserCannotReachIsRefused(): void
    {
        // The screen offering the button is a convenience; this is the
        // guard. Otherwise a forged candidate id would file a message under
        // an object its user has no business touching.
        $id = $this->store('m@x', $this->rentalBox);
        $this->addCandidate($id, 'rental', 'LOC-9');

        $this->assertFalse($this->service->confirmCandidate('rental', ['LOC-1'], $id, $this->candidateId($id)));
        $this->assertSame([], $this->messages->findLinksForMessage($id));
    }

    public function testAnotherConsumersPropositionIsNeverConfirmedFromHere(): void
    {
        $id = $this->store('m@x', $this->sharedBox);
        $this->addCandidate($id, 'camps', 'camp-1');

        $this->assertFalse($this->service->confirmCandidate('rental', ['camp-1'], $id, $this->candidateId($id)));
        $this->assertSame([], $this->messages->findLinksForMessage($id));
    }

    // ── Setting a message aside, per consumer (#174) ────────────────────

    /**
     * The reported need: a dedicated camps box collects newsletters,
     * delivery receipts and out-of-office replies alongside the booking
     * contracts, and the only way to stop seeing one was to wait ninety
     * days for the retention — « ils sont là et je les ignore mais ils
     * prennent beaucoup de place ».
     */
    public function testASetAsideMessageLeavesTheList(): void
    {
        $noise = $this->store('newsletter@x', $this->dedicatedBox);
        $contract = $this->store('contrat@x', $this->dedicatedBox);

        $this->assertTrue($this->service->dismissMessage('camps', [], $noise, 7));

        $this->assertSame([$contract], $this->ids($this->service->findForTriage('camps', [])));
    }

    /**
     * And it is not gone: the whole reason the dismissal is a row rather
     * than a deletion is that a chief who wrote off the wrong message can
     * find it and put it back.
     */
    public function testWhatWasSetAsideIsListedAndCanComeBack(): void
    {
        $noise = $this->store('newsletter@x', $this->dedicatedBox);
        $this->service->dismissMessage('camps', [], $noise);

        $this->assertSame([$noise], $this->ids($this->service->findForTriage('camps', [], 50, true)));
        $this->assertSame(1, $this->service->countDismissedMessages('camps', []));

        $this->assertTrue($this->service->restoreMessage('camps', [], $noise));

        $this->assertSame([$noise], $this->ids($this->service->findForTriage('camps', [])));
        $this->assertSame([], $this->service->findForTriage('camps', [], 50, true));
    }

    /**
     * One module's tidying decides nothing for another.
     *
     * A message a chief writes off for camps may be the receipt finance is
     * waiting for, and the unit's general mail screen shows it either way.
     */
    public function testSettingAsideIsPerConsumer(): void
    {
        // A message on the camps box that rental filed under a booking:
        // on both lists, and camps has not filed it.
        $id = $this->store('both@x', $this->dedicatedBox);
        $this->messages->addLink($id, 'rental', 'LOC-1', LinkOrigin::REFERENCE);

        $this->service->dismissMessage('camps', [], $id);

        $this->assertSame([], $this->service->findForTriage('camps', []));
        $this->assertSame(
            [$id],
            $this->ids($this->service->findForTriage('rental', ['LOC-1'])),
            'camps setting a message aside must not hide it from rental'
        );
    }

    /**
     * The same guard every other method here carries: a screen must not be
     * talkable into tidying a mailbox its user cannot see.
     */
    public function testAMessageOutsideTheRequestersListCannotBeSetAside(): void
    {
        $theirs = $this->store('theirs@x', $this->sharedBox);
        $this->messages->addLink($theirs, 'rental', 'LOC-9', LinkOrigin::REFERENCE);

        $this->assertFalse($this->service->dismissMessage('rental', ['LOC-1'], $theirs));
        $this->assertSame(
            [],
            $this->service->findForTriage('rental', ['LOC-1'], 50, true),
            'nothing was written for a message this requester never saw'
        );
    }

    public function testSettingAsideTwiceIsSettingAsideOnce(): void
    {
        $id = $this->store('twice@x', $this->dedicatedBox);

        $this->assertTrue($this->service->dismissMessage('camps', [], $id, 7));
        $this->assertTrue($this->service->dismissMessage('camps', [], $id, 8), 'a double click is not an error');

        $this->assertCount(1, $this->service->findForTriage('camps', [], 50, true));
    }

    /**
     * Restoring is scoped exactly as setting aside is.
     *
     * The asymmetry was real and it was an IDOR: deleting by (message,
     * consumer) alone let anybody who could reach the route name an id and
     * change what another scope's triage list shows. « Ça ne fait que
     * ré-afficher » is precisely the reasoning that ships one — an id in a
     * URL is not an authorization (SECURITY.md §3).
     */
    public function testAMessageOutsideTheRequestersListCannotBeRestored(): void
    {
        $theirs = $this->store('theirs@x', $this->dedicatedBox);
        $this->service->dismissMessage('camps', [], $theirs);

        // A requester of the same consumer who reaches neither the box nor
        // any reference this message carries: rental, here, standing in
        // for a scope that simply is not this one.
        $this->assertFalse(
            $this->service->restoreMessage('rental', [], $theirs),
            'an id in a URL is not an authorization'
        );
        $this->assertCount(
            1,
            $this->service->findForTriage('camps', [], 50, true),
            'and nothing was actually put back'
        );
    }

    /**
     * A message already filed under one of this consumer's own objects is
     * not one to hide: it leaves the list by being detached, and the
     * screen only offers the button on an unattached row.
     *
     * Enforced in the service and not in the template, because a rule only
     * a view knows is a rule a POST does not have to obey.
     */
    public function testAMessageThisConsumerAlreadyFiledCannotBeSetAside(): void
    {
        $id = $this->store('filed@x', $this->sharedBox);
        $this->messages->addLink($id, 'camps', 'camp-1', LinkOrigin::REFERENCE);

        $this->assertFalse($this->service->dismissMessage('camps', ['camp-1'], $id));
        $this->assertSame(
            [$id],
            $this->ids($this->service->findForTriage('camps', ['camp-1'])),
            'it is still on the list, where detaching is what removes it'
        );
    }

    /**
     * A database that did not write the row must not answer « c'est fait ».
     *
     * Setting aside swallows the unique-index violation on purpose — two
     * chiefs on the same list, a double click — and swallowing everything
     * would put « Courrier écarté » on the screen of somebody whose
     * message is still there. That is the same silence this whole change
     * set exists to remove, one layer down.
     */
    public function testADatabaseFailureIsNotReportedAsASuccessfulDismissal(): void
    {
        $id = $this->store('noise@x', $this->dedicatedBox);
        $this->pdo->exec('DROP TABLE inbound_message_dismissals');

        $this->expectException(\PDOException::class);
        $this->service->dismissMessage('camps', [], $id);
    }

    /**
     * **Écarter must not quietly mean conserver** (A3).
     *
     * Dismissing a proposition protects nothing, and neither does this: if
     * a dismissal row kept a message alive, a chief tidying their list
     * would be extending the retention of mail nobody wants, without ever
     * being told. What proves it here is that the query the purge asks —
     * « ce message n'est rattaché à rien et ne porte plus de proposition »
     * — still answers yes.
     */
    public function testSettingAsideProtectsNothing(): void
    {
        $id = $this->store('noise@x', $this->dedicatedBox);
        $this->service->dismissMessage('camps', [], $id);

        $this->assertContains(
            $id,
            $this->messages->findPurgeableMessageIds(new \DateTimeImmutable('2028-07-12 09:30:00'), 90, 50),
            'a set-aside message must still be reachable by the retention'
        );
    }

    // ── attach() ────────────────────────────────────────────────────────

    public function testAttachingIsManualAndIdempotent(): void
    {
        $id = $this->store('m@x', $this->sharedBox);

        $this->assertTrue($this->service->attachFromUnitMailbox('rental', 'LOC-1', $id, 7));
        $this->assertFalse($this->service->attachFromUnitMailbox('rental', 'LOC-1', $id, 7), 'twice is once');

        $links = $this->messages->findLinksForMessage($id);
        $this->assertCount(1, $links);
        $this->assertSame(LinkOrigin::MANUAL, $links[0]->origin);
    }

    public function testAttachingSomewhereElseDoesNotRemoveWhatIsAlreadyThere(): void
    {
        // « rattacher ici » is not « retirer de là » — a message can
        // legitimately be a booking's correspondence and an invoice.
        $id = $this->store('m@x', $this->sharedBox);
        $this->messages->addLink($id, 'camps', 'camp-1', LinkOrigin::REFERENCE);

        $this->assertTrue($this->service->attachFromUnitMailbox('rental', 'LOC-1', $id));

        $this->assertCount(2, $this->messages->findLinksForMessage($id));
    }

    // ── attach() from a module: only what its list shows (#1519) ────────

    /** @return array<int, array{type: string, level: string, context: array<string, mixed>}> */
    private function journalLines(): array
    {
        return array_map(
            static fn(array $row): array => [
                'type' => (string) $row['event_type'],
                'level' => (string) $row['level'],
                'context' => (array) json_decode((string) $row['context'], true),
            ],
            $this->pdo
                ->query("SELECT event_type, level, context FROM event_log WHERE category = 'inbound_mail' ORDER BY id")
                ->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    private function journalledService(): InboundMailService
    {
        return new InboundMailService(
            $this->messages,
            $this->mailboxes,
            new FileRepository($this->pdo),
            $this->registry,
            null,
            null,
            null,
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );
    }

    /**
     * A message of the unit's general box, of a box reserved to another
     * module, or a number that does not exist: refused alike, nothing
     * written — a chief walking the ids reads nothing.
     */
    public function testAModuleCannotFileAMessageItsListDoesNotShow(): void
    {
        $general = $this->store('general@x', $this->sharedBox);
        $rentals = $this->store('rental@x', $this->rentalBox);
        $service = $this->journalledService();

        foreach ([$general, $rentals, 999999] as $id) {
            $this->assertFalse($service->attach('camps', ['camp-1', 'camp-2'], 'camp-1', $id, 7), (string) $id);
        }

        $this->assertSame([], $this->messages->findLinksForMessage($general));
        $this->assertSame([], $this->messages->findLinksForMessage($rentals));
        $this->assertSame([], $this->journalLines());
    }

    public function testAModuleFilesWhatItsOwnBoxHoldsAndMovesWhatItAlreadyFiled(): void
    {
        $own = $this->store('own@x', $this->dedicatedBox);
        $filed = $this->store('filed@x', $this->sharedBox);
        $this->messages->addLink($filed, 'camps', 'camp-1', LinkOrigin::MANUAL);
        $service = $this->journalledService();

        $this->assertTrue($service->attach('camps', ['camp-1', 'camp-2'], 'camp-2', $own, 7));
        // Already on one of this chief's stays: in the list, so it may go
        // under another one too.
        $this->assertTrue($service->attach('camps', ['camp-1', 'camp-2'], 'camp-2', $filed, 7));

        $this->assertSame(
            [
                ['type' => 'inbound_link_added', 'level' => 'info', 'context' => [
                    'message_id' => $own, 'consumer_id' => 'camps', 'business_reference' => 'camp-2',
                    'user_account_id' => 7,
                ]],
                ['type' => 'inbound_link_added', 'level' => 'security', 'context' => [
                    'message_id' => $filed, 'consumer_id' => 'camps', 'business_reference' => 'camp-2',
                    'user_account_id' => 7,
                ]],
            ],
            $this->journalLines()
        );
    }

    /** The target itself must be one the requester reaches. */
    public function testATargetOutsideTheRequestersReferencesIsRefused(): void
    {
        $own = $this->store('own@x', $this->dedicatedBox);

        $this->assertFalse($this->service->attach('camps', ['camp-1'], 'camp-9', $own, 7));
        $this->assertSame([], $this->messages->findLinksForMessage($own));
    }

    public function testEveryManualAssociationAndRemovalIsJournalled(): void
    {
        $id = $this->store('m@x', $this->sharedBox);
        $service = $this->journalledService();

        $this->assertTrue($service->attachFromUnitMailbox('rental', 'LOC-1', $id, 3));
        $this->assertTrue($service->detach('rental', 'LOC-1', $id, userAccountId: 3));

        $lines = $this->journalLines();
        $this->assertSame(['inbound_link_added', 'inbound_link_removed'], array_column($lines, 'type'));
        $this->assertSame(['security', 'security'], array_column($lines, 'level'), 'a general box message');
        $this->assertSame(3, $lines[1]['context']['user_account_id']);
        $this->assertSame('LOC-1', $lines[1]['context']['business_reference']);
    }

    /**
     * The journal is a record, never a step (#1625 review): a journal that
     * cannot write — here its table is gone — leaves the association saved,
     * its consumer told and the call successful, and a detach still
     * releases the files it was asked to keep.
     */
    public function testAJournalThatCannotWriteNeverUndoesTheFiling(): void
    {
        $id = $this->store('m@x', $this->dedicatedBox);
        $camps = new FakeMessageConsumer('camps');
        $registry = new MessageConsumerRegistry();
        $registry->register($camps);
        $service = new InboundMailService(
            $this->messages,
            $this->mailboxes,
            new FileRepository($this->pdo),
            $registry,
            null,
            null,
            null,
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );
        $this->pdo->exec('DROP TABLE event_log');

        $this->assertTrue($service->attach('camps', ['camp-1'], 'camp-1', $id, 7));
        $this->assertCount(1, $this->messages->findLinksForMessage($id));
        $this->assertCount(1, $camps->linked, 'the consumer was told of the association');
        $this->assertTrue($service->detach('camps', 'camp-1', $id, userAccountId: 7));
        $this->assertSame([], $this->messages->findLinksForMessage($id));
        $this->assertCount(1, $camps->unlinked, 'and of its removal');
    }

    public function testConfirmingAPropositionAndMovingAreJournalledToo(): void
    {
        $proposed = $this->store('proposed@x', $this->dedicatedBox);
        $this->addCandidate($proposed, 'camps', 'camp-1');
        $service = $this->journalledService();

        $this->assertTrue($service->confirmCandidate('camps', ['camp-1'], $proposed, $this->candidateId($proposed), 4));
        $this->assertTrue($service->move('camps', 'camp-1', 'camp-2', $proposed, 4));

        $this->assertSame(
            [['inbound_link_added', 'camp-1'], ['inbound_link_removed', 'camp-1'], ['inbound_link_added', 'camp-2']],
            array_map(
                static fn(array $line): array => [$line['type'], $line['context']['business_reference']],
                $this->journalLines()
            )
        );
    }

    /**
     * `security` unless the box is the one reserved to this very consumer
     * (#1625 review): the Staff d'U filing the rentals' mail under a stay
     * hands the animateurs mail they do not read in full.
     */
    public function testAMessageOfAnotherModulesBoxIsJournalledAtSecurity(): void
    {
        $rentals = $this->store('rental@x', $this->rentalBox);
        $service = $this->journalledService();

        $this->assertTrue($service->attachFromUnitMailbox('camps', 'camp-1', $rentals, 2));
        $this->assertTrue($service->attachFromUnitMailbox('rental', 'LOC-1', $rentals, 2));

        $this->assertSame(['security', 'info'], array_column($this->journalLines(), 'level'));
    }

    /**
     * A box whose credentials no longer decrypt: the filing is saved,
     * reported saved, and journalled at `security` (#1625 review).
     */
    public function testAnUnreadableMailboxStillFilesAndJournalsAtSecurity(): void
    {
        $id = $this->store('m@x', $this->dedicatedBox);
        $this->pdo->exec(
            "UPDATE inbound_mailboxes SET username_encrypted = 'not-a-ciphertext' WHERE id = " . $this->dedicatedBox
        );

        $this->assertTrue($this->journalledService()->attach('camps', ['camp-1'], 'camp-1', $id, 7));

        $this->assertCount(1, $this->messages->findLinksForMessage($id));
        $this->assertSame(['security'], array_column($this->journalLines(), 'level'));
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /**
     * @param InboundMessage[] $messages
     * @return int[]
     */
    // ── One module's propositions, and nobody else's ────────────────────

    public function testAScreenSeesItsOwnModulesPropositionsAndNotAnothersOnTheSameMessage(): void
    {
        // The isolation this method exists for. One message can carry a
        // proposition from two modules at once; showing camps' guess on the
        // rental triage screen would leak one module's reasoning into
        // another's audience, and that audience is a different set of
        // people.
        $id = $this->store('deux@x', $this->rentalBox);
        $this->addCandidate($id, 'rental', 'LOC-1');
        $this->addCandidate($id, 'camps', 'camp-1');

        $mine = $this->service->findCandidatesFor('rental', [$id]);

        $this->assertCount(1, $mine[$id]);
        $this->assertSame('LOC-1', $mine[$id][0]->businessReference);
    }

    public function testThePropositionsComeBackGroupedByMessage(): void
    {
        // Grouped here so a triage screen can render a whole page without
        // querying inside its own loop.
        $first = $this->store('un@x', $this->rentalBox);
        $second = $this->store('deux@x', $this->rentalBox);
        $this->addCandidate($first, 'rental', 'LOC-1');
        $this->addCandidate($second, 'rental', 'LOC-2');

        $found = $this->service->findCandidatesFor('rental', [$first, $second]);

        $this->assertSame('LOC-1', $found[$first][0]->businessReference);
        $this->assertSame('LOC-2', $found[$second][0]->businessReference);
    }

    public function testAPropositionSomebodySetAsideIsNotOfferedAgain(): void
    {
        // `dismissed_at` is final (A3 / D10): a proposition that reappeared
        // after somebody rejected it would make the screen argue with its
        // own user.
        $id = $this->store('ecarte@x', $this->rentalBox);
        $this->addCandidate($id, 'rental', 'LOC-1');
        $this->service->dismissCandidate('rental', ['LOC-1'], $id, $this->candidateId($id));

        $this->assertSame([], $this->service->findCandidatesFor('rental', [$id]));
    }

    public function testAskingAboutNoMessageAtAllAsksTheDatabaseNothing(): void
    {
        // An empty page is a real case — the screen renders it — and an
        // `IN ()` would be a syntax error rather than an empty answer.
        $this->assertSame([], $this->service->findCandidatesFor('rental', []));
    }

    private function ids(array $messages): array
    {
        return array_map(static fn(InboundMessage $message) => $message->id, $messages);
    }

    private function candidateId(int $messageId): int
    {
        return $this->messages->findActiveCandidates($messageId)[0]->id;
    }

    private function addCandidate(int $messageId, string $consumerId, string $reference): void
    {
        $this->messages->addCandidate($messageId, $consumerId, new MessageCandidate(
            businessReference: $reference,
            label: 'Quelque chose de reconnaissable',
            evidenceType: 'sender_window',
            explanation: "L'expéditeur correspond, et la période aussi."
        ));
    }

    private function store(string $messageId, int $mailboxId): int
    {
        static $uid = 100;

        return $this->messages->create(
            mailboxId: $mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: ++$uid,
            messageId: $messageId,
            inReplyTo: null,
            subject: 'Sujet',
            fromEmail: 'jeanne@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00')
        );
    }

    private function createMailbox(string $address): int
    {
        return $this->mailboxes->create(ProviderType::FAKE, 'h', 993, 'ssl', $address, 's', [], true);
    }
}
