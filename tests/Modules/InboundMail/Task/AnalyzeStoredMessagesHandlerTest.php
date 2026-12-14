<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Task;

use Core\Database\Connection;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\InboundMail\Api\AnalysisResult;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MailboxPurpose;
use Modules\InboundMail\Api\MessageLink;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\MessageConsumerRegistry;
use Modules\InboundMail\Task\AnalyzeStoredMessagesHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\FakeMessageConsumer;
use Tests\Modules\InboundMail\InboundMailTestHelper;

/**
 * The deferred pass, as the scheduler actually runs it.
 *
 * `ConsumerLifecycleTest` proves what the repository offers the pass and
 * what the applier does with an answer. This proves the handler itself:
 * that it asks, that it marks, and — the part nothing else covers — that
 * it puts itself back on the schedule whatever happened.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class AnalyzeStoredMessagesHandlerTest extends TestCase
{
    private \PDO $pdo;
    private InboundMessageRepository $messages;
    private EncryptionService $encryption;
    private int $mailboxId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        InboundMailTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->messages = new InboundMessageRepository($this->pdo, $this->encryption);
        $mailboxes = new InboundMailboxRepository($this->pdo, $this->encryption);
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
        // The unit's general mail: every consumer these tests register is
        // asked about it (§8.58).
    }

    public function testAConsumerTheBoxIsNotReservedToIsNeverHandedTheStoredMessage(): void
    {
        // The narrowing held on arrival and not here: every registered
        // consumer got the stored content of every message, on a box the
        // operator had reserved to another module.
        (new InboundMailboxRepository($this->pdo, $this->encryption))
            ->setPurpose($this->mailboxId, MailboxPurpose::DEDICATED, 'rental');
        $messageId = $this->storeMessage('scoped@mail');
        $asked = false;
        $consumer = new FakeMessageConsumer(
            'finance',
            null,
            function () use (&$asked): AnalysisResult {
                $asked = true;

                return new AnalysisResult([new MessageLink('finance', 'account-1', LinkOrigin::AI)]);
            }
        );

        $this->runPass($consumer);

        $this->assertFalse($asked, 'a consumer the box is not reserved to must not see its mail');
        $this->assertSame([], $this->messages->findLinksForMessage($messageId));
        $this->assertSame(
            [],
            $this->messages->findMessagesAwaitingStoredAnalysis(10),
            'the message is still marked as having been through the pass'
        );
    }

    public function testTheDeferredPassAppliesWhatAConsumerFindsInTheStoredMessage(): void
    {
        $messageId = $this->storeMessage('deferred@mail');
        $consumer = new FakeMessageConsumer(
            'rental',
            null,
            fn(): AnalysisResult => new AnalysisResult(
                [new MessageLink('rental', 'LOC-K7Q2M4', LinkOrigin::AI)]
            )
        );

        $this->runPass($consumer);

        $links = $this->messages->findLinksForMessage($messageId);
        $this->assertCount(1, $links);
        $this->assertSame('LOC-K7Q2M4', $links[0]->businessReference);
    }

    /**
     * The half this pass was missing.
     *
     * `apply()` writes the rows and reports which associations are new;
     * somebody then has to tell the consumer, and only the ARRIVAL pass
     * did. So a stay created automatically from a booking e-mail got the
     * association and NOT the contract that arrived with it: `onLinked()`
     * — the one place a consumer turns a message's attachments into
     * documents of its own — was never reached on the only path that
     * creates such a stay.
     */
    public function testAConsumerIsToldAboutTheAssociationTheDeferredPassCreated(): void
    {
        $messageId = $this->storeMessage('filed@mail');
        $consumer = new FakeMessageConsumer(
            'camps',
            null,
            fn(): AnalysisResult => new AnalysisResult(
                [new MessageLink('camps', 'camp-51', LinkOrigin::SENDER)]
            )
        );

        $this->runPass($consumer);

        $this->assertCount(1, $consumer->linked);
        $this->assertSame($messageId, $consumer->linked[0][0]->id);
        $this->assertSame('camp-51', $consumer->linked[0][1]->businessReference);
    }

    public function testTheConsumerIsToldOnlyAboutAssociationsThatAreActuallyNew(): void
    {
        // `onLinked()` fires once per association, ever: a re-analysis must
        // not make a module file the same attachment a second time.
        $this->storeMessage('twice@mail');
        $consumer = new FakeMessageConsumer(
            'camps',
            null,
            fn(): AnalysisResult => new AnalysisResult(
                [new MessageLink('camps', 'camp-51', LinkOrigin::SENDER)]
            )
        );

        $this->runPass($consumer);
        $this->messages->queueAllForStoredAnalysis();
        $this->runPass($consumer);

        $this->assertCount(1, $consumer->linked);
    }

    // ── The reading that never happened (#172) ──────────────────────────

    /**
     * The exception to « once per message, and only once ».
     *
     * A booking contract arrived as a scan, the OCR service answered with
     * an error on that one minute, and the message was marked read for
     * ever with `reason: no_dates` — on a document whose dates the very
     * same reading found the moment a chief pressed « Créer un camp depuis
     * ce message ». Nothing in the application ever looked again.
     *
     * The consumer says the READING failed, not that it found nothing, and
     * that is the only answer that undoes the marker.
     */
    public function testAMessageWhoseReadingFailedComesBack(): void
    {
        $messageId = $this->storeMessage('outage@mail');

        $this->runPass(new FakeMessageConsumer('camps', null, fn(): AnalysisResult => AnalysisResult::readingFailed()));

        $this->assertSame(
            [$messageId],
            $this->messages->findMessagesAwaitingStoredAnalysis(10),
            'a message nobody managed to read must be offered to the pass again'
        );
    }

    /**
     * And every other empty answer stays final, which is the rule this is
     * an exception to: propositions appearing and disappearing as modules
     * change, with nobody able to say why, is worse than none.
     */
    public function testAMessageNobodyRecognisedStaysRead(): void
    {
        $this->storeMessage('quiet@mail');

        $this->runPass(new FakeMessageConsumer('camps', null, fn(): AnalysisResult => AnalysisResult::nothing()));

        $this->assertSame([], $this->messages->findMessagesAwaitingStoredAnalysis(10));
    }

    /**
     * The bound, and the reason the counter exists rather than a flag.
     *
     * A document that really cannot be read fails identically every hour,
     * and every attempt is a paid call to a provider. After
     * MAX_ANALYSIS_ATTEMPTS the message stays read and the journal carries
     * the one line that tells a chief what to press.
     */
    public function testTheRetryIsSpentAndSaysSo(): void
    {
        $this->storeMessage('hopeless@mail');
        $consumer = new FakeMessageConsumer('camps', null, fn(): AnalysisResult => AnalysisResult::readingFailed());

        for ($pass = 0; $pass < AnalyzeStoredMessagesHandler::MAX_ANALYSIS_ATTEMPTS; $pass++) {
            $this->runPass($consumer);
        }

        $this->assertSame(
            [],
            $this->messages->findMessagesAwaitingStoredAnalysis(10),
            'the budget is spent — an unreadable document must stop costing calls'
        );

        $entry = $this->journalEntry('inbound_stored_analysis_given_up');
        $context = json_decode((string) $entry['context'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(AnalyzeStoredMessagesHandler::MAX_ANALYSIS_ATTEMPTS, $context['attempts']);
    }

    /**
     * A chief pressing « relancer l'analyse » is asking a new question.
     *
     * Answering it with a budget spent on a provider's bad afternoon three
     * months ago would be the same silence in a different place.
     */
    public function testTheManualReanalysisGivesTheMessageAFreshBudget(): void
    {
        $messageId = $this->storeMessage('again@mail');
        $consumer = new FakeMessageConsumer('camps', null, fn(): AnalysisResult => AnalysisResult::readingFailed());

        for ($pass = 0; $pass < AnalyzeStoredMessagesHandler::MAX_ANALYSIS_ATTEMPTS; $pass++) {
            $this->runPass($consumer);
        }
        $this->assertSame([], $this->messages->findMessagesAwaitingStoredAnalysis(10));

        $this->messages->queueForStoredAnalysis([$messageId]);
        $this->runPass($consumer);

        $this->assertSame(
            [$messageId],
            $this->messages->findMessagesAwaitingStoredAnalysis(10),
            'the counter goes back to zero with the marker'
        );
    }

    // ── « Pas maintenant » (issue #1519) ────────────────────────────────

    /**
     * A consumer that declines to act yet — the camps' daily ceiling — gets
     * the message back, and not before the time it named.
     */
    public function testAMessageAskedAboutLaterComesBackAtThatTimeAndNotBefore(): void
    {
        $messageId = $this->storeMessage('later@mail');
        $later = new FakeMessageConsumer(
            'camps',
            null,
            fn(): AnalysisResult => AnalysisResult::retryAfter(new \DateTimeImmutable('+2 hours'))
        );

        $this->runPass($later);

        $this->assertSame([], $this->messages->findMessagesAwaitingStoredAnalysis(10), 'not before the time named');
        $this->pdo->exec(
            "UPDATE inbound_messages SET stored_analysis_not_before = '2000-01-01 00:00:00' WHERE id = " . $messageId
        );
        $this->assertSame([$messageId], $this->messages->findMessagesAwaitingStoredAnalysis(10), 'and then again');
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT stored_analysis_attempts FROM inbound_messages WHERE id = ' . $messageId)
                ->fetchColumn(),
            'a deferral spends none of the retries an OCR outage is owed'
        );
    }

    /** A ceiling that never lifts does not keep a message in the queue for ever. */
    public function testTheDeferralsAreBoundedAndSaySo(): void
    {
        $messageId = $this->storeMessage('never@mail');
        $later = new FakeMessageConsumer(
            'camps',
            null,
            fn(): AnalysisResult => AnalysisResult::retryAfter(new \DateTimeImmutable('-1 minute'))
        );

        for ($pass = 0; $pass <= AnalyzeStoredMessagesHandler::MAX_DEFERRALS; $pass++) {
            $this->runPass($later);
        }

        $this->assertSame([], $this->messages->findMessagesAwaitingStoredAnalysis(10));
        $context = json_decode(
            (string) $this->journalEntry('inbound_stored_analysis_deferral_given_up')['context'],
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $this->assertSame(AnalyzeStoredMessagesHandler::MAX_DEFERRALS, $context['deferrals']);

        $this->messages->queueForStoredAnalysis([$messageId]);
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT stored_analysis_deferrals FROM inbound_messages WHERE id = ' . $messageId)
                ->fetchColumn(),
            '« Relancer l\'analyse » gives a fresh budget'
        );
    }

    public function testAConsumerThatThrowsWhileFilingIsSaidSoRatherThanSwallowed(): void
    {
        // The stay exists and its contract was not filed. Nothing else in
        // the application will ever complain about that, which is exactly
        // why it belongs in the journal.
        $this->storeMessage('boom@mail');
        $consumer = new FakeMessageConsumer(
            'camps',
            null,
            fn(): AnalysisResult => new AnalysisResult(
                [new MessageLink('camps', 'camp-51', LinkOrigin::SENDER)]
            ),
            throwsOnLinked: true
        );

        $this->runPass($consumer);

        $entry = $this->journalEntry('inbound_analysis_failed');
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame('camps', $context['consumer']);
        $this->assertSame('classement', $context['pass']);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Finance files a receipt on the general address in « Compte inconnu »
     * and links nothing. The run's summary has to say it filed one — it
     * read « 0 rattachement, 0 proposition » over it (#1406) — and the
     * answer has to survive the registry, which keeps only non-empty ones.
     */
    public function testTheSummaryCountsWhatAConsumerFiledWithoutLinkingTheMessage(): void
    {
        $messageId = $this->storeMessage('filed-elsewhere@mail');
        $consumer = new FakeMessageConsumer(
            'finance',
            null,
            fn(): AnalysisResult => AnalysisResult::filedElsewhere(2)
        );

        $this->runPass($consumer);

        $entry = $this->journalEntry('inbound_stored_analysis_done');
        $this->assertStringContainsString('2 reçu(s) à trier', $entry['description']);
        $this->assertSame([], $this->messages->findLinksForMessage($messageId), 'and nothing was linked');
    }

    private function journalEntry(string $type): array
    {
        foreach ((new JournalRepository($this->pdo))->search() as $entry) {
            if ($entry['event_type'] === $type) {
                return $entry;
            }
        }

        $this->fail('no journal entry of type ' . $type);
    }

    public function testAMessageIsPutThroughTheDeferredPassOnlyOnce(): void
    {
        // `stored_analysis_at` is the marker, and nothing re-analyses on its
        // own: propositions appearing and disappearing with nobody able to
        // say why is worse than none at all.
        $this->storeMessage('once@mail');
        $seen = 0;
        $consumer = new FakeMessageConsumer(
            'rental',
            null,
            function () use (&$seen): AnalysisResult {
                $seen++;

                return AnalysisResult::nothing();
            }
        );

        $this->runPass($consumer);
        $this->runPass($consumer);

        $this->assertSame(1, $seen);
    }

    public function testTheTaskPutsItselfBackOnTheScheduleEvenWithNoConsumerAtAll(): void
    {
        // Unconditional, and the reason is subtle: the runner marks this
        // task done only after handle() returns, so a guard would find it
        // still pending, skip, and end the chain after one run.
        $this->runPass(null);

        $this->assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM scheduled_actions
                  WHERE task_key = '" . AnalyzeStoredMessagesHandler::TASK_KEY . "'"
            )->fetchColumn()
        );
    }

    public function testAMessageWhoseAnalysisThrowsDoesNotBlockTheQueueBehindIt(): void
    {
        // Marked before the work, not after — the same reason the sync
        // cursor advances past a message it could not use.
        $this->storeMessage('boom@mail');
        $this->runPass(new FakeMessageConsumer(
            'rental',
            null,
            function (): AnalysisResult {
                throw new \RuntimeException('analysis failed');
            }
        ));

        $this->assertSame(
            0,
            count($this->messages->findMessagesAwaitingStoredAnalysis(10)),
            'a message that threw is not offered again at the head of the queue'
        );
    }

    /**
     * Pending attachments no pass came back for (#1466 review): a pass died
     * on the message, then someone deleted it from the server, so no pass
     * reads it again. Past a day without a claim the deferred pass gives
     * them up, says so, and links the message — while one claimed within
     * the day is left to the pass that will finish it.
     */
    public function testPendingAttachmentsNoPassCameBackForAreGivenUpAndTheMessageLinked(): void
    {
        $abandoned = $this->storeMessage('abandonne@mail', claimedAt: new \DateTimeImmutable('-2 days'));
        $waiting = $this->storeMessage('en-attente@mail', claimedAt: new \DateTimeImmutable('-1 hour'));
        $consumer = new FakeMessageConsumer(
            'rental',
            null,
            fn(): AnalysisResult => new AnalysisResult(
                [new MessageLink('rental', 'LOC-K7Q2M4', LinkOrigin::AI)]
            )
        );

        $this->runPass($consumer);

        $this->assertFalse($this->messages->attachmentsPending($abandoned));
        $this->assertCount(1, $this->messages->findLinksForMessage($abandoned));
        $this->assertSame(
            ['message_id' => $abandoned],
            json_decode((string) $this->pdo->query(
                "SELECT context FROM event_log WHERE event_type = 'inbound_attachments_abandoned'"
            )->fetchColumn(), true)
        );

        $this->assertTrue($this->messages->attachmentsPending($waiting));
        $this->assertSame([], $this->messages->findLinksForMessage($waiting));
        $this->assertNull(
            $this->pdo->query('SELECT stored_analysis_at FROM inbound_messages WHERE id = ' . $waiting)->fetchColumn(),
            'not even taken by the pass: it still has its deferred analysis to come'
        );
    }

    /**
     * The same message claimed by a sync pass between this pass's query and
     * its turn (#1466 review): the attachments stay that pass's, and the
     * message is not marked as read — the sync links it, but only this pass
     * reads its content, so it must still come back here once finished.
     */
    public function testAMessageAPassClaimedMeanwhileIsLeftForALaterDeferredPass(): void
    {
        $claimed = $this->storeMessage('reprise@mail', claimedAt: new \DateTimeImmutable('-2 days'));
        // The concurrent claim: the release finds nothing left to clear.
        $this->pdo->exec(
            'CREATE TRIGGER concurrent_claim BEFORE UPDATE OF attachments_pending ON inbound_messages
             BEGIN SELECT RAISE(IGNORE); END'
        );
        $asked = false;
        $consumer = new FakeMessageConsumer('rental', null, function () use (&$asked): AnalysisResult {
            $asked = true;

            return new AnalysisResult([]);
        });

        $this->runPass($consumer);

        $this->assertFalse($asked, 'its attachments are not finished');
        $this->assertNull(
            $this->pdo->query('SELECT stored_analysis_at FROM inbound_messages WHERE id = ' . $claimed)->fetchColumn(),
            'still owed its deferred analysis once the sync finishes it'
        );
    }

    private function runPass(?FakeMessageConsumer $consumer): void
    {
        $registry = new MessageConsumerRegistry();
        if ($consumer !== null) {
            $registry->register($consumer);
        }

        (new AnalyzeStoredMessagesHandler(
            $registry,
            new \Modules\InboundMail\Service\AnalysisJournal(
                new JournalService(new JournalRepository($this->pdo))
            )
        ))->handle([], new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir()
        ));
    }

    private function storeMessage(string $messageId, ?\DateTimeImmutable $claimedAt = null): int
    {
        static $uid = 200;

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
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00'),
            attachmentsPending: $claimedAt !== null,
            claimedAt: $claimedAt
        );
    }
}
