<?php

declare(strict_types=1);

namespace Tests\Core\Mail\Feedback;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Mail\Feedback\Dmarc\ObservedSenders;
use Core\Mail\SendTracking;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\Feedback\ReturnPathConsumer;
use Core\Mail\Feedback\ReturnPathVerifier;
use Core\Mail\Feedback\ReturnProbeRepository;
use Core\Mail\Feedback\ReturnState;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Security\EncryptionService;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\InboundMailInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The round trip (roadmap IT-03): the site writes to its own return
 * address and waits to see the message land in a box it reads.
 *
 * Every state the roadmap names is exercised here — réussi, échoué,
 * jamais lancé, adresse modifiée, module désactivé — because each of them
 * is a sentence a volunteer reads and acts on, and a wrong one sends them
 * to the wrong half of the problem.
 */
#[Group('database')]
class ReturnPathVerifierTest extends TestCase
{
    private \PDO $pdo;
    private ReturnProbeRepository $probes;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->probes = new ReturnProbeRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
    }

    // ── the three states ──────────────────────────────────────────────

    /**
     * A probe goes out through a queue-less clone: a diagnostic that the
     * deferral queue silently accepts has told nobody anything, and would
     * read « jamais arrivé » hours later about a transport problem.
     */
    public function testAProbeIsNeverHandedToTheDeferralQueue(): void
    {
        $mail = $this->createStub(MailService::class);
        $withoutQueue = $this->createStub(MailService::class);
        $sent = [];
        $withoutQueue->method('send')->willReturnCallback(
            static function (string $to) use (&$sent): void {
                $sent[] = $to;
            }
        );
        $mail->method('withoutDeferral')->willReturn($withoutQueue);
        // The queue-carrying instance must never be the one asked.
        $mail->method('send')->willThrowException(new \LogicException('the queued instance was used'));

        $this->verifierWith($this->collectingGateway(), $mail)->launch(['info@unite.be']);

        $this->assertSame(['info@unite.be'], $sent);
    }

    public function testAnAddressNobodyHasEverCheckedReadsJamaisVerifie(): void
    {
        $verifier = $this->verifierWith($this->collectingGateway());

        $this->assertSame(ReturnState::NEVER_VERIFIED, $verifier->stateFor('info@unite.be')['state']);
    }

    public function testARoundTripThatComesBackReadsVerifiedWithItsBoxAndItsDate(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));

        $verifier->launch(['info@unite.be']);
        $this->assertCount(1, $sent);

        // The message lands in box 7 and the sync offers it around.
        $consumer = new ReturnPathConsumer($verifier);
        $consumer->analyze($this->candidate($sent[0]['subject'], 7));

        $state = $verifier->stateFor('info@unite.be');
        $this->assertSame(ReturnState::VERIFIED, $state['state']);
        $this->assertSame('Boîte de l’unité', $state['mailbox']);
        $this->assertNotNull($state['received_at']);
    }

    public function testARoundTripNobodyEverSeesComesBackReadsJamaisArriveOnceTheDelayHasRunOut(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));

        $launchedAt = new \DateTimeImmutable('2026-09-01 08:00:00');
        $verifier->launch(['info@unite.be'], $launchedAt);

        // Still inside the window: the site is entitled to wait, and
        // calling it broken here would train everybody to ignore the
        // answer.
        $this->assertSame(
            ReturnState::WAITING,
            $verifier->stateFor('info@unite.be', $launchedAt->modify('+1 hour'))['state']
        );

        $this->assertSame(
            ReturnState::NEVER_ARRIVED,
            $verifier->stateFor('info@unite.be', $launchedAt->modify('+7 hours'))['state']
        );
    }

    // ── the reset ─────────────────────────────────────────────────────

    public function testChangingTheAddressPutsTheStateBackToJamaisVerifie(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));

        $verifier->launch(['info@unite.be']);
        (new ReturnPathConsumer($verifier))->analyze($this->candidate($sent[0]['subject'], 7));
        $this->assertSame(ReturnState::VERIFIED, $verifier->stateFor('info@unite.be')['state']);

        // The operator types a new address. Nothing was reset by hand —
        // the state is looked up BY the address, so a new one simply has
        // no answer yet.
        $this->assertSame(ReturnState::NEVER_VERIFIED, $verifier->stateFor('secretariat@unite.be')['state']);
    }

    public function testAnAddressNoLongerInUseStopsBeingKeptAtAll(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));
        $verifier->launch(['info@unite.be']);
        $this->assertNotNull($this->probes->findByAddress('info@unite.be'));

        $verifier->forgetAllExcept(['secretariat@unite.be']);

        $this->assertNull($this->probes->findByAddress('info@unite.be'));
    }

    public function testTheAddressesStillInUseSurviveTheCleanup(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));
        $verifier->launch(['info@unite.be', 'secretariat@unite.be']);

        $verifier->forgetAllExcept(['info@unite.be']);

        $this->assertNotNull($this->probes->findByAddress('info@unite.be'));
        $this->assertNull($this->probes->findByAddress('secretariat@unite.be'));
    }

    // ── without the module ────────────────────────────────────────────

    public function testWithoutTheInboundMailModuleTheCheckAnnouncesItselfImpossibleRatherThanFailing(): void
    {
        $verifier = $this->verifierWith(null);

        $this->assertFalse($verifier->isPossible());
        $this->assertFalse($verifier->isCollectingWithoutScope());
        $this->assertSame(ReturnState::IMPOSSIBLE, $verifier->stateFor('info@unite.be')['state']);

        $result = $verifier->launch(['info@unite.be']);
        $this->assertTrue($result['impossible']);
        $this->assertSame(0, $result['sent']);
        // And nothing was written: a probe nobody sent is not a probe.
        $this->assertNull($this->probes->findByAddress('info@unite.be'));
    }

    public function testAnEnabledBoxOpenToNobodyIsNotAWorkingRoundTrip(): void
    {
        $verifier = $this->verifierWith($this->collectingGatewayWithNoScope());

        $this->assertFalse($verifier->isPossible());
        // Not the same sentence on screen: this one somebody can fix, and
        // the screen has to say so rather than blaming the module.
        $this->assertTrue($verifier->isCollectingWithoutScope());
        $this->assertSame(ReturnState::IMPOSSIBLE, $verifier->stateFor('info@unite.be')['state']);
    }

    public function testNoProbeIsEverSentIntoABoxThatWouldNotOfferItBack(): void
    {
        $sent = [];
        $verifier = $this->verifierWith(
            $this->collectingGatewayWithNoScope(),
            $this->mailServiceRecording($sent)
        );

        $result = $verifier->launch(['info@unite.be']);

        $this->assertTrue($result['impossible']);
        $this->assertSame([], $sent, 'A probe nobody can claim would read « jamais arrivé » six hours later.');
    }

    public function testTheCountTheScreenShowsIsTheBoxesOpenToThisCheckAndNotEveryEnabledBox(): void
    {
        // Two enabled boxes, one open to this consumer: « 1 », never « 2 ».
        $this->assertSame(1, $this->verifierWith($this->collectingGateway())->scopedMailboxCount());
        $this->assertSame(0, $this->verifierWith($this->collectingGatewayWithNoScope())->scopedMailboxCount());
        $this->assertSame(0, $this->verifierWith(null)->scopedMailboxCount());
    }

    /**
     * **A module that cannot say which boxes are open is « impossible »,
     * never an error page and never a probe sent blind.** The question
     * reads the module's own tables, and the outbound-mail screens are the
     * ones somebody opens when things are already failing. The failure is
     * the module's, so the gateway is the double here.
     */
    public function testAModuleThatCannotNameItsBoxesMakesTheCheckImpossibleAndSendsNothing(): void
    {
        $gateway = $this->createStub(InboundMailInterface::class);
        $gateway->method('isCollecting')->willReturn(true);
        $gateway->method('probeAddressesFor')->willThrowException(new \PDOException('SQLSTATE[HY000]: gone away'));
        $sent = [];
        $verifier = $this->verifierWith($gateway, $this->mailServiceRecording($sent));

        $this->assertSame(0, $verifier->scopedMailboxCount());
        $this->assertFalse($verifier->isPossible());
        $this->assertFalse(ReturnPathVerifier::possibleWith($gateway), 'The support collector reads the same.');
        $this->assertSame(ReturnState::IMPOSSIBLE, $verifier->stateFor('info@unite.be')['state']);

        $result = $verifier->launch(['info@unite.be']);
        $this->assertTrue($result['impossible']);
        $this->assertSame([], $sent, 'No probe goes out into boxes nobody could name.');
        $this->assertNull($this->probes->findByAddress('info@unite.be'));
    }

    /**
     * **A failure is not a missing configuration (#1210).** The module that
     * cannot say which boxes are open has FAILED; « collecting, but no box
     * open to this check » is a configuration act somebody can take. Both
     * read as zero boxes, and the screen chose the second sentence — which
     * invited the operator to open a box for a problem that was an outage.
     */
    public function testAModuleThatCannotNameItsBoxesIsAFailureAndNotAnInvitationToOpenOne(): void
    {
        $gateway = $this->createStub(InboundMailInterface::class);
        $gateway->method('isCollecting')->willReturn(true);
        $gateway->method('probeAddressesFor')->willThrowException(new \PDOException('SQLSTATE[HY000]: gone away'));
        $verifier = $this->verifierWith($gateway);

        $this->assertTrue($verifier->isScopeUnreadable());
        $this->assertFalse(
            $verifier->isCollectingWithoutScope(),
            'a list that could not be read is not a list with nothing in it'
        );
        $this->assertFalse($verifier->isPossible(), 'and still nothing is sent blind');
    }

    /** The failure is said once, where an administrator reads it — never with the module's own words. */
    public function testAnUnreadableScopeIsJournaledWithoutTheModulesMessage(): void
    {
        $gateway = $this->createStub(InboundMailInterface::class);
        $gateway->method('isCollecting')->willReturn(true);
        $gateway->method('probeAddressesFor')->willThrowException(new \PDOException('SQLSTATE[HY000]: boite@unite.be'));

        $this->verifierWith($gateway)->isScopeUnreadable();

        $entries = $this->pdo->query(
            "SELECT category, level, context FROM event_log WHERE event_type = 'return_path_scope_unreadable'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $entries);
        $this->assertSame('core', $entries[0]['category']);
        $this->assertSame('warning', $entries[0]['level']);
        $this->assertSame(['cause' => \PDOException::class], json_decode((string) $entries[0]['context'], true));
        $this->assertStringNotContainsString('boite@unite.be', serialize($entries));
    }

    /**
     * The journal is in the same database that may be failing: when it cannot
     * be written either, the failure still reads as an unreadable scope, and
     * the class of the cause goes to the PHP error log instead, never the
     * module's own words.
     */
    public function testAnUnreadableScopeWhoseJournalCannotBeWrittenStillReadsUnreadable(): void
    {
        $gateway = $this->createStub(InboundMailInterface::class);
        $gateway->method('isCollecting')->willReturn(true);
        $gateway->method('probeAddressesFor')->willThrowException(new \PDOException('SQLSTATE[HY000]: boite@unite.be'));
        $this->pdo->exec('DROP TABLE event_log');
        $log = tempnam(sys_get_temp_dir(), 'return-path-log');
        $previous = ini_set('error_log', (string) $log);

        try {
            $this->assertTrue($this->verifierWith($gateway)->isScopeUnreadable());
            $written = (string) file_get_contents((string) $log);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink((string) $log);
        }

        $this->assertStringContainsString(
            'ScoutMagic: the mailboxes open to the return-path check could not be read: PDOException',
            $written
        );
        $this->assertStringNotContainsString('boite@unite.be', $written);
    }

    /**
     * What stays what it was: no module, a module that is not collecting
     * (nobody asked it anything) and a module that answers « no box » are
     * none of them a failure.
     */
    public function testOnlyAModuleThatFailsWhileCollectingIsAnUnreadableScope(): void
    {
        $this->assertFalse($this->verifierWith(null)->isScopeUnreadable());
        $this->assertFalse($this->verifierWith($this->collectingGateway())->isScopeUnreadable());
        $this->assertFalse($this->verifierWith($this->collectingGatewayWithNoScope())->isScopeUnreadable());
        $this->assertTrue($this->verifierWith($this->collectingGatewayWithNoScope())->isCollectingWithoutScope());

        $idle = $this->createStub(InboundMailInterface::class);
        $idle->method('isCollecting')->willReturn(false);
        $idle->method('probeAddressesFor')->willThrowException(new \RuntimeException('not asked'));
        $this->assertFalse($this->verifierWith($idle)->isScopeUnreadable());
    }

    // ── a send that never leaves ──────────────────────────────────────

    /**
     * A relay hiccup must not erase what was already known.
     *
     * The row is one per address, so issuing a new probe deletes the
     * previous one — and issuing BEFORE the send meant a transient
     * failure put a « vérifié » address back to « jamais vérifié », with
     * nothing able to restore it. The last answer stands until a new one
     * has actually left.
     */
    public function testAFailedSendLeavesAnEarlierSuccessfulVerificationStanding(): void
    {
        $sent = [];
        $working = $this->mailServiceRecording($sent);
        $verifier = $this->verifierWith($this->collectingGateway(), $working);

        $verifier->launch(['info@unite.be']);
        (new ReturnPathConsumer($verifier))->analyze($this->candidate($sent[0]['subject'], 7));
        $this->assertSame(ReturnState::VERIFIED, $verifier->stateFor('info@unite.be')['state']);

        // The operator presses the button again; this time the relay
        // refuses.
        $refusing = $this->createStub(MailService::class);
        $refusing->method('withoutDeferral')->willReturnSelf();
        $refusing->method('send')->willThrowException(new MailException('relay refused'));

        $result = $this->verifierWith($this->collectingGateway(), $refusing)->launch(['info@unite.be']);

        $this->assertSame(1, $result['failed']);
        $this->assertSame(
            ReturnState::VERIFIED,
            $verifier->stateFor('info@unite.be')['state'],
            'A send that never left must not destroy the last answer.'
        );
    }

    public function testASendThatFailsLeavesNoProbeBehindToReadAsJamaisArrive(): void
    {
        $mail = $this->createStub(MailService::class);
        $mail->method('withoutDeferral')->willReturnSelf();
        $mail->method('send')->willThrowException(new MailException('relay refused'));

        $verifier = $this->verifierWith($this->collectingGateway(), $mail);
        $result = $verifier->launch(['info@unite.be']);

        $this->assertSame(0, $result['sent']);
        $this->assertSame(1, $result['failed']);
        // The distinction that matters: « le message n'est pas parti » is
        // a transport problem, « jamais arrivé » is a return-path one,
        // and they send the operator to opposite pages.
        $this->assertSame(ReturnState::NEVER_VERIFIED, $verifier->stateFor('info@unite.be')['state']);
    }

    // ── what the consumer does and does not claim ─────────────────────

    public function testOrdinaryMailInTheBoxIsLeftAlone(): void
    {
        $verifier = $this->verifierWith($this->collectingGateway());
        $consumer = new ReturnPathConsumer($verifier);

        $result = $consumer->analyze($this->candidate('Re: votre réservation', 7));

        $this->assertSame([], $result->links);
        $this->assertSame([], $result->candidates);
    }

    public function testAMessageCarryingAKeyIsRecordedAndStillClaimedByNobody(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));
        $verifier->launch(['info@unite.be']);

        $result = (new ReturnPathConsumer($verifier))->analyze($this->candidate($sent[0]['subject'], 7));

        // Recorded…
        $this->assertSame(ReturnState::VERIFIED, $verifier->stateFor('info@unite.be')['state']);
        // …and associated with nothing, so no triage list gains a row for
        // a message the site sent to itself.
        $this->assertSame([], $result->links);
        $this->assertSame([], $result->candidates);
    }

    public function testAnExpiredKeyIsNotClaimedWhenItFinallyTurnsUp(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));
        $launchedAt = new \DateTimeImmutable('2026-09-01 08:00:00');
        $verifier->launch(['info@unite.be'], $launchedAt);

        $claimed = $verifier->claim(
            $sent[0]['subject'],
            'info@unite.be',
            ['info@unite.be'],
            7,
            $launchedAt->modify('+3 days'),
            $launchedAt->modify('+3 days')
        );

        $this->assertNull($claimed);
        $this->assertSame(
            ReturnState::NEVER_ARRIVED,
            $verifier->stateFor('info@unite.be', $launchedAt->modify('+3 days'))['state']
        );
    }

    // ── a report ABOUT the probe is not the probe ─────────────────────

    /**
     * The failure this whole round trip exists to detect, and it was
     * being announced as a success.
     *
     * When the reply address does not exist, the receiving server sends a
     * non-delivery notification back to the ENVELOPE sender — which on
     * this site is always the expedition address, and therefore very
     * often a watched box. That notification quotes the original subject,
     * key and all, so recognising the key alone marked the undeliverable
     * address « vérifié ».
     */
    public function testANonDeliveryNotificationAboutTheProbeNeverCountsAsItsReturn(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));
        $verifier->launch(['info@unite.be', 'secretariat@unite.be']);

        $probeToTheReplyAddress = $sent[1];
        $this->assertSame('secretariat@unite.be', $probeToTheReplyAddress['to']);

        // The NDR: addressed to the expedition address, quoting the
        // subject of the message it could not deliver.
        (new ReturnPathConsumer($verifier))->analyze($this->candidate(
            'Undeliverable: ' . $probeToTheReplyAddress['subject'],
            7,
            'MAILER-DAEMON@relais.example',
            ['info@unite.be']
        ));

        $this->assertSame(
            ReturnState::WAITING,
            $verifier->stateFor('secretariat@unite.be')['state'],
            'An address that bounced must never read as verified.'
        );
    }

    /**
     * The second guard, for the relay that does put the failed recipient
     * in its notification's own `To:` — enough to defeat the first check
     * on its own.
     */
    public function testAMessageFromAMailSystemIsRefusedEvenWhenAddressedRight(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));
        $verifier->launch(['info@unite.be']);

        foreach (['MAILER-DAEMON@relais.example', 'Postmaster@unite.be'] as $system) {
            (new ReturnPathConsumer($verifier))->analyze($this->candidate(
                'Undeliverable: ' . $sent[0]['subject'],
                7,
                $system,
                ['info@unite.be']
            ));

            $this->assertSame(
                ReturnState::WAITING,
                $verifier->stateFor('info@unite.be')['state'],
                $system . ' is a mail system talking to itself, not the message coming back.'
            );
        }
    }

    /**
     * And the guard is not so tight that a real return misses: aliasing
     * rewrites the envelope recipient, never the `To:` header, so a probe
     * delivered into a box called something else still names the address
     * it was sent to — which is the very case this round trip exists for.
     */
    public function testAProbeDeliveredThroughAnAliasStillCounts(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));
        $verifier->launch(['info@unite.be']);

        // Landed in box 7, whose own address is boite@unite.be.
        (new ReturnPathConsumer($verifier))->analyze($this->candidate(
            $sent[0]['subject'],
            7,
            'info@unite.be',
            ['info@unite.be']
        ));

        $this->assertSame(ReturnState::VERIFIED, $verifier->stateFor('info@unite.be')['state']);
    }

    public function testTheKeyTravelsInTheSubjectAndIsRecognisedThroughASubjectPrefix(): void
    {
        $key = 'RET-ABCDEFGHJK';
        $this->assertSame($key, ReturnPathVerifier::keyIn('[25SV] ' . ReturnPathVerifier::subjectFor($key)));
        $this->assertSame($key, ReturnPathVerifier::keyIn('Re: ' . ReturnPathVerifier::subjectFor($key) . ' (fwd)'));
        $this->assertNull(ReturnPathVerifier::keyIn('Re: votre réservation'));
    }

    public function testOneAddressAskedTwiceProducesOneMessage(): void
    {
        $sent = [];
        $verifier = $this->verifierWith($this->collectingGateway(), $this->mailServiceRecording($sent));

        // What the page passes when the reply address falls back to the
        // From address — the ordinary configuration.
        $verifier->launch(['info@unite.be', 'info@unite.be']);

        $this->assertCount(1, $sent);
    }

    /**
     * `address_blind_index` is `UNIQUE`, and `issue()` is a DELETE
     * followed by an INSERT: two runs for the same address that
     * interleave read DELETE, DELETE, INSERT, INSERT, and the second
     * insert hits the key. Nothing stops the button being pressed twice —
     * `public/index.php` releases the session write lock before dispatch
     * precisely so two requests from one browser do not queue.
     *
     * The race itself is not reproducible in a single-threaded test, so
     * what is pinned is the property that closes it: the pair is one
     * transaction, which is what makes the second request's DELETE wait
     * on the first request's row instead of stepping over it.
     */
    public function testIssuingAProbeIsOneTransactionAndNotTwoStatements(): void
    {
        $watcher = new TransactionWatchingPdo('sqlite::memory:');
        DatabaseTestHelper::createTestDatabase($watcher);
        $probes = new ReturnProbeRepository(
            $watcher,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );

        $probes->issue(
            'info@unite.be',
            'RET-ABCDEFGHJK',
            new \DateTimeImmutable('2026-09-01 08:00:00'),
            new \DateTimeImmutable('2026-09-01 14:00:00')
        );

        $this->assertSame(1, $watcher->began, 'The delete and the insert must be wrapped.');
        $this->assertSame(1, $watcher->committed);
    }

    /**
     * And a caller that already opened a transaction keeps ownership of
     * it — committing somebody else's transaction early is a subtler bug
     * than the one the wrapping exists to prevent
     * ({@see \Core\Config\SettingRepository::transactionally()}).
     */
    public function testIssuingInsideACallersTransactionDoesNotCommitIt(): void
    {
        $this->pdo->beginTransaction();
        $this->probes->issue(
            'info@unite.be',
            'RET-ABCDEFGHJK',
            new \DateTimeImmutable('2026-09-01 08:00:00'),
            new \DateTimeImmutable('2026-09-01 14:00:00')
        );

        $this->assertTrue($this->pdo->inTransaction(), 'The caller still owns its transaction.');

        $this->pdo->rollBack();
        $this->assertNull($this->probes->findByAddress('info@unite.be'), 'And can still undo the write.');
    }

    /**
     * **A new probe that cannot be written leaves the previous one in
     * force.** The DELETE has already run when the INSERT is refused; the
     * rollback is what keeps the earlier run, and with it the answer the
     * screen shows. The refusal itself reaches the caller.
     */
    public function testAProbeThatCannotBeWrittenLeavesThePreviousOneStanding(): void
    {
        $this->probes->issue(
            'info@unite.be',
            'RET-ABCDEFGHJK',
            new \DateTimeImmutable('2026-09-01 08:00:00'),
            new \DateTimeImmutable('2026-09-01 14:00:00')
        );
        $this->pdo->exec(
            'CREATE TRIGGER refuse_probe_writes BEFORE INSERT ON mail_return_probes
             BEGIN SELECT RAISE(FAIL, \'sondes indisponibles\'); END'
        );

        try {
            $this->probes->issue(
                'info@unite.be',
                'RET-MNPQRSTUVW',
                new \DateTimeImmutable('2026-09-02 08:00:00'),
                new \DateTimeImmutable('2026-09-02 14:00:00')
            );
            $this->fail('A refused write must reach the caller.');
        } catch (\PDOException $refused) {
            $this->assertStringContainsString('sondes indisponibles', $refused->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction(), 'The transaction it opened is closed.');
        $this->assertSame(
            'RET-ABCDEFGHJK',
            $this->probes->findByAddress('info@unite.be')?->correlationKey,
            'The DELETE was rolled back with the refused INSERT.'
        );
    }

    // ── the address it came from (issue #2016) ────────────────────────

    /** The check knows which relay took it, so its return says where that relay sends from. */
    public function testAReturnedCheckSaysWhereItsRelaySendsFrom(): void
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register(ObservedSenders::SETTING_KEY, '', 'text', 'Vues', '', null, null, null, false, 58);
        $settings->register('mail_from_address', 'info@unite.be', 'email', 'Expédition', '');
        $relayFor = static fn(string $address): ?int => ObservedSenders::remembered($settings)->relayFor($address);
        $subject = '';
        $mail = $this->createStub(MailService::class);
        $mail->method('withoutDeferral')->willReturnSelf();
        $mail->method('send')->willReturnCallback(static function (mixed ...$arguments) use (&$subject): void {
            $subject = $arguments[1];
            foreach ($arguments as $argument) {
                if ($argument instanceof SendTracking) {
                    $argument->markAcceptedBy(0);
                }
            }
        });
        $verifier = $this->verifierWith($this->collectingGateway(), $mail);
        $consumer = new ReturnPathConsumer($verifier, $settings);
        $headers = "Return-Path: <info@unite.be>\r\nReceived-SPF: pass client-ip=%s;\r\n";

        $verifier->launch(['info@unite.be']);
        $consumer->analyze($this->candidate('RET-INCONNUEXX', 7, rawHeaders: sprintf($headers, '198.51.100.6')));
        $this->assertNull($relayFor('198.51.100.6'), 'A message nobody issued places nobody.');

        $consumer->analyze($this->candidate($subject, 7, rawHeaders: sprintf($headers, '198.51.100.7')));
        $this->assertSame(0, $relayFor('198.51.100.7'));
        $this->assertNull($verifier->relayOf('RET-INCONNUEXX'));
    }

    // ── helpers ───────────────────────────────────────────────────────

    private function verifierWith(?InboundMailInterface $gateway, ?MailService $mail = null): ReturnPathVerifier
    {
        return new ReturnPathVerifier(
            $this->probes,
            $mail ?? $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $gateway
        );
    }

    /**
     * A box that is enabled AND open to this consumer — the only shape
     * the real service produces when a round trip can work.
     *
     * `probeAddressesFor()` is stubbed alongside the summaries because
     * the two answer different questions, and the earlier double answered
     * only one of them: it returned « collecting, no summaries », which
     * `Modules\InboundMail\Service\InboundMailService` can never return
     * (`isCollecting()` counts the very boxes the summaries list). A
     * double that cannot exist in production is a double that hides the
     * bug it was written to cover.
     */
    private function collectingGateway(): InboundMailInterface
    {
        $gateway = $this->createStub(InboundMailInterface::class);
        $gateway->method('isCollecting')->willReturn(true);
        $gateway->method('listMailboxSummaries')->willReturn([
            7 => ['name' => 'Boîte de l’unité', 'state' => 'ok', 'is_enabled' => true],
            9 => ['name' => 'Ancienne boîte', 'state' => 'ok', 'is_enabled' => false],
        ]);
        $gateway->method('probeAddressesFor')->willReturn(['boite@unite.be']);

        return $gateway;
    }

    /**
     * The box exists, is enabled, is being collected — and is open to
     * nobody. A scope is `inert` until a superadmin opens a box to a
     * consumer, so this is the ordinary state of a fresh installation.
     *
     * Left unchecked, the site sent a probe into a box that never offers
     * it to this consumer, and reported « jamais arrivé » six hours
     * later: the exact false alarm the round trip exists to avoid, raised
     * by the round trip itself.
     */
    private function collectingGatewayWithNoScope(): InboundMailInterface
    {
        $gateway = $this->createStub(InboundMailInterface::class);
        $gateway->method('isCollecting')->willReturn(true);
        $gateway->method('listMailboxSummaries')->willReturn([
            7 => ['name' => 'Boîte de l’unité', 'state' => 'ok', 'is_enabled' => true],
        ]);
        $gateway->method('probeAddressesFor')->willReturn([]);

        return $gateway;
    }

    /**
     * @param list<array{to: string, subject: string}> $sent
     */
    private function mailServiceRecording(array &$sent): MailService
    {
        $mail = $this->createStub(MailService::class);
        // `willReturnSelf()` and not the auto-generated return stub: a
        // double's `withoutDeferral()` otherwise hands back a FRESH
        // double whose `send()` records nothing, and every assertion
        // below would quietly pass on zero messages. The real clone
        // semantics are asserted in Tests\Core\Mail\
        // MailServiceDeferralTest, against the real class.
        $mail->method('withoutDeferral')->willReturnSelf();
        $mail->method('send')->willReturnCallback(
            static function (string $to, string $subject) use (&$sent): void {
                $sent[] = ['to' => $to, 'subject' => $subject];
            }
        );

        return $mail;
    }

    /**
     * @param list<string> $toEmails
     */
    private function candidate(
        string $subject,
        int $mailboxId,
        string $fromEmail = 'info@unite.be',
        array $toEmails = ['info@unite.be'],
        ?string $rawHeaders = null
    ): CandidateMessage {
        return new CandidateMessage(
            mailboxId: $mailboxId,
            subject: $subject,
            fromEmail: $fromEmail,
            fromName: null,
            messageId: '<abc@unite.be>',
            inReplyTo: null,
            references: [],
            toEmails: $toEmails,
            sentAt: new \DateTimeImmutable('2026-09-01 08:05:00'),
            bodyText: 'peu importe',
            bodyHtml: '<p>peu importe</p>',
            rawHeaders: $rawHeaders
        );
    }
}

/**
 * A PDO that counts the transactions opened through it — the only way to
 * assert that two statements were wrapped rather than merely that both
 * landed, which they do either way on a single-threaded run.
 */
final class TransactionWatchingPdo extends \PDO
{
    public int $began = 0;
    public int $committed = 0;

    public function beginTransaction(): bool
    {
        $this->began++;

        return parent::beginTransaction();
    }

    public function commit(): bool
    {
        $this->committed++;

        return parent::commit();
    }
}
