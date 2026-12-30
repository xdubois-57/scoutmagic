<?php

declare(strict_types=1);

namespace Tests\Modules\MassMail\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\DkimManager;
use Core\Mail\MailPurpose;
use Core\Mail\MailService;
use Core\Mail\MailTransportInterface;
use Core\Mail\Transport\BulkCadence;
use Core\Mail\Transport\DeferredMailAbandonment;
use Core\Mail\Transport\DeferredMailQueue;
use Core\Mail\Transport\DeferredMailRepository;
use Core\Mail\Transport\LaneChainRepository;
use Core\Mail\Transport\LaneExhaustedException;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Mail\Transport\MailProviderRepository;
use Core\Mail\Transport\ProviderConnections;
use Core\Mail\Transport\SendCounterRepository;
use Core\Mail\Transport\Task\DrainDeferredMailHandler;
use Core\Module\DeferredMailOutcomeListener;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskCapabilities;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Minishlink\WebPush\WebPush;
use Modules\MassMail\Api\MassMailException;
use Modules\MassMail\Repository\Delivery;
use Modules\MassMail\Repository\DeliveryRepository;
use Modules\MassMail\Repository\Email;
use Modules\MassMail\Repository\SuppressedAddressRepository;
use Modules\MassMail\Repository\TargetRepository;
use Modules\MassMail\Task\DeferredDeliveryListener;
use Modules\MassMail\Service\MassMailService;
use Modules\MassMail\Task\SendBatchHandler;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\MassMail\MassMailTestHelper;

/**
 * A mailing's message the provider could not take (issue #1454), from the
 * batch to the core's deferred queue and back to the recipient's line.
 *
 * **Through the real `MailService` and the real queue**, which is the whole
 * point: the batch's other tests use a `MailService` double with neither,
 * and that is how a message that only waited came to be recorded « Envoyé »
 * with nothing in the suite to say otherwise. The one thing stood in for is
 * the relay: a transport that answers like a lane with nothing left, or
 * delivers, as the test needs.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class DeferredDeliveryTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private DeliveryRepository $deliveries;
    private UserAccountRepository $accounts;
    private DeferredMailRepository $queued;
    private SettingService $settings;
    private string $tempDir;
    private int $emailId;
    private int $memberId;
    private int $scoutYearId;

    /** Whether the relay stand-in answers « lane exhausted » (true) or delivers. */
    private bool $laneExhausted = true;

    /** @var list<string> who the relay stand-in delivered to */
    private array $delivered = [];

    /** Run once, by the relay stand-in, while the batch is in the middle of its lot. */
    private ?\Closure $whileSending = null;

    /** What the relay stand-in, after its hook, refuses the message with — null: it accepts it. */
    private ?\Core\Mail\MailException $relayRefusal = null;

    /** The connection, able to run a hook right before a chosen query (issue #1647). */
    private PdoWithHook $hooked;

    protected function setUp(): void
    {
        $this->hooked = new PdoWithHook('sqlite::memory:');
        $this->pdo = DatabaseTestHelper::createTestDatabase($this->hooked);
        MassMailTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->deliveries = new DeliveryRepository($this->pdo, $this->encryption);
        $this->accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $this->queued = new DeferredMailRepository($this->pdo, $this->encryption);
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        foreach ([
            DeferredMailQueue::SETTING_LIFETIME_HOURS => DeferredMailQueue::DEFAULT_LIFETIME_HOURS,
            DeferredMailQueue::SETTING_ABANDONED_RETENTION_DAYS => DeferredMailQueue::DEFAULT_ABANDONED_RETENTION_DAYS,
        ] as $key => $default) {
            $this->settings->register($key, (string) $default, 'number', 'Test', 'Test', null, '^[1-9][0-9]*$');
        }
        $this->tempDir = sys_get_temp_dir() . '/deferred_delivery_test_' . uniqid();
        mkdir($this->tempDir, 0700, true);

        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)"
        );
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('LOU01', {$branchId}, 'Meute A')");
        $sectionId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO mass_mail_emails (subject, body_html, section_id, list_type, status)
             VALUES ('Sujet', '<p>Corps</p>', {$sectionId}, 'default_active_members', '" . Email::STATUS_SENDING . "')"
        );
        $this->emailId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_1')");
        $this->memberId = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        @rmdir($this->tempDir);
    }

    /**
     * **The ticket's first case.** The quota is spent: the message waits in
     * the core's queue, the recipient's line says « en attente chez le
     * fournisseur » rather than « Envoyé », nothing is journaled as sent,
     * nobody is notified, and the mailing does not reach « Envoyé ».
     */
    public function testADeferredMessageIsWaitingNotSentAndTheMailingIsNotFinished(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test', withAccount: true);

        (new SendBatchHandler())->handle([], $this->batchContext());

        $delivery = $this->deliveries->findById($deliveryId);
        $this->assertSame(Delivery::STATUS_DEFERRED, $delivery?->status);
        $this->assertNull($delivery->sentAt);
        $counts = $this->deliveries->countGroupedByStatus($this->emailId);
        $this->assertSame(0, $counts['sent'], 'a message only kept for later is not counted as sent');
        $this->assertSame(1, $counts['deferred']);
        $this->assertSame(Email::STATUS_SENDING, $this->emailStatus());

        $this->assertSame(0, $this->journalCount('delivery_sent'));
        $deferred = $this->journalContexts('delivery_deferred');
        $this->assertCount(1, $deferred);
        $this->assertSame(
            ['email_id' => $this->emailId, 'delivery_id' => $deliveryId, 'lane' => 'bulk'],
            $deferred[0]
        );
        $this->assertSame(0, $this->notificationCount(), 'nobody is told about an e-mail that is not in their mailbox');

        $waiting = $this->queued->due(10, '2099-01-01 00:00:00');
        $this->assertCount(1, $waiting);
        $this->assertSame(DeferredDeliveryListener::originFor($deliveryId), $waiting[0]->origin);
    }

    /**
     * **The rest of the lot waits for the lane** instead of following the
     * first message into the queue: one deferral, the others still pending,
     * the chain re-armed, and the suspension written once.
     */
    public function testTheLotStopsAtTheFirstDeferral(): void
    {
        $first = $this->messageTo('a@exemple.test');
        $second = $this->messageTo('b@exemple.test');

        (new SendBatchHandler())->handle([], $this->batchContext());

        $this->assertSame(Delivery::STATUS_DEFERRED, $this->deliveries->findById($first)?->status);
        $this->assertSame(Delivery::STATUS_PENDING, $this->deliveries->findById($second)?->status);
        $this->assertCount(1, $this->queued->due(10, '2099-01-01 00:00:00'));
        $this->assertSame(1, $this->journalCount('batch_suspended'));
        $this->assertSame([['lane_suspended' => true]], $this->queuedBatchPayloads());
    }

    /**
     * **A lane with no room left suspends the mailing before anything is
     * tried** — eight hundred messages on a quota of three hundred no longer
     * pour five hundred into the queue. The chain asks again at the lane's
     * cadence, and the suspension is journaled when it starts, not at every
     * link.
     */
    public function testALaneWithoutRoomSuspendsTheMailingBeforeSendingAnything(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test');
        $cadence = $this->spentCadence();

        (new SendBatchHandler())->handle([], $this->batchContext($cadence));

        $this->assertSame(Delivery::STATUS_PENDING, $this->deliveries->findById($deliveryId)?->status);
        $this->assertSame([], $this->queued->due(10, '2099-01-01 00:00:00'), 'nothing was handed to the chain');
        $this->assertSame(1, $this->journalCount('batch_suspended'));
        $this->assertSame([['lane_suspended' => true]], $this->queuedBatchPayloads());

        $this->pdo->exec("DELETE FROM scheduled_actions WHERE module_id = 'mass_mail'");
        (new SendBatchHandler())->handle(['lane_suspended' => true], $this->batchContext($cadence));

        $this->assertSame(1, $this->journalCount('batch_suspended'), 'written when it starts, not at every link');
        $this->assertSame([['lane_suspended' => true]], $this->queuedBatchPayloads(), 'and the chain still re-arms');
    }

    /**
     * **The ticket's second case, first half.** The drain sends the message
     * a day later: the recipient's line becomes « Envoyé », the line the
     * batch did not write is written now, the account is told now, and the
     * mailing reaches « Envoyé » with nothing left waiting.
     */
    public function testADeferredMessageTheDrainSendsBecomesSentAndCompletesTheMailing(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());

        $this->laneExhausted = false;
        $this->drainNow();

        $this->assertSame(['parent@exemple.test'], $this->delivered);
        $delivery = $this->deliveries->findById($deliveryId);
        $this->assertSame(Delivery::STATUS_SENT, $delivery?->status);
        $this->assertNotNull($delivery->sentAt);
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus());
        $this->assertSame(1, $this->journalCount('delivery_sent'));
        $this->assertSame(1, $this->notificationCount());
        $this->assertSame([], $this->queued->due(10, '2099-01-01 00:00:00'));
    }

    /**
     * **Second half.** The drain gives up: the recipient's line becomes an
     * error with a reason a chief can read, a `warning` names the message
     * and the reason — and no address anywhere — and the mailing is finished,
     * its count of sent messages honest.
     */
    public function testAnAbandonedDeferredMessageLandsOnTheRecipientsLineAsAnError(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());

        $this->pdo->exec("UPDATE mail_deferred_messages SET expires_at = '2000-01-01 00:00:00'");
        $this->drainNow();

        $this->assertSame([], $this->delivered, 'an expired message is never tried again');
        $delivery = $this->deliveries->findById($deliveryId);
        $this->assertSame(Delivery::STATUS_ERROR, $delivery?->status);
        $this->assertSame(DeferredMailAbandonment::Expired->label(), $delivery->errorMessage);
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus(), 'nothing of it is left waiting');
        $this->assertSame(0, $this->deliveries->countGroupedByStatus($this->emailId)['sent']);

        $abandoned = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE category = 'mass_mail' AND event_type = 'delivery_abandoned'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $abandoned);
        $this->assertSame('warning', $abandoned[0]['level']);
        $this->assertSame(
            [
                'email_id' => $this->emailId,
                'delivery_id' => $deliveryId,
                'reason' => DeferredMailAbandonment::Expired->label(),
            ],
            json_decode((string) $abandoned[0]['context'], true)
        );
        $this->assertSame(0, $this->journalCount('delivery_sent'));
        $this->assertSame(0, $this->notificationCount());

        $everything = implode(' ', $this->pdo->query('SELECT description || context FROM event_log')
            ->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertStringNotContainsString('parent@exemple.test', $everything);
    }

    /**
     * **Unsubscribed while the message waited** (review of #1561). The
     * core's replay knows the bounce state, not this module's group-mail
     * unsubscribe; asked before the replay, the module withdraws the
     * message: nothing reaches the relay, the line reads the batch's own
     * « désinscrite » reason, the batch's own journal line says so, and
     * the mailing is finished.
     */
    public function testAMessageWhoseRecipientUnsubscribedWhileItWaitedIsNeverSent(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());
        (new SuppressedAddressRepository($this->pdo))->suppress('parent@exemple.test');

        $this->laneExhausted = false;
        $this->drainNow();

        $this->assertSame([], $this->delivered, 'nothing in the transport');
        $delivery = $this->deliveries->findById($deliveryId);
        $this->assertSame(Delivery::STATUS_ERROR, $delivery?->status);
        $this->assertSame(MassMailService::REASON_UNSUBSCRIBED, $delivery->errorMessage);
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus());
        $this->assertSame(1, $this->journalCount('delivery_skipped_unsubscribed'));
        $this->assertSame(0, $this->journalCount('delivery_sent'));
        $this->assertSame(0, $this->notificationCount());
        $this->assertSame(
            ['abandoned'],
            $this->pdo->query('SELECT status FROM mail_deferred_messages')->fetchAll(\PDO::FETCH_COLUMN),
            'kept for the Relance screen, unsent'
        );
    }

    /**
     * A message the queue still holds but that is no longer the queue's —
     * put back in the batch meanwhile — is not replayed as a second copy.
     */
    public function testAMessageNoLongerDeferredHereIsNotReplayed(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test');
        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->pdo->exec("UPDATE mass_mail_deliveries SET status = 'pending' WHERE id = {$deliveryId}");

        $this->laneExhausted = false;
        $this->drainNow();

        $this->assertSame([], $this->delivered);
        $this->assertSame(Delivery::STATUS_PENDING, $this->deliveries->findById($deliveryId)?->status);
    }

    /**
     * **A lookup that fails after the message left costs nothing of what
     * follows** (review of #1561). The message is out and settled; its
     * targets can no longer be read here, yet the mailing reaches
     * « Envoyé » and the sent line is still written — the follow-up falls
     * back rather than giving up, so nothing is left for the drain to
     * report as lost.
     */
    public function testALookupThatFailsAfterTheMessageLeftStillRecordsIt(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->pdo->exec('DROP TABLE mass_mail_delivery_targets');

        $this->laneExhausted = false;
        $this->drainNow();

        $this->assertSame(['parent@exemple.test'], $this->delivered);
        $this->assertSame(Delivery::STATUS_SENT, $this->deliveries->findById($deliveryId)?->status);
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus());
        $this->assertSame(1, $this->journalCount('delivery_sent'));
        $this->assertSame([], $this->journalContexts('mail_deferred_outcome_unreported'));

        // **And the fallback says so** (#1563): the notification it costs is
        // never retried, so the line is the only trace there will be —
        // identifiers only, never the recipient.
        $this->assertSame(
            [['email_id' => $this->emailId, 'delivery_id' => $deliveryId, 'lookup' => 'targets']],
            $this->journalContexts('deferred_follow_up_lookup_failed')
        );
        $this->assertSame(0, $this->notificationCount(), 'no targets were read: nobody can be notified');
        $line = $this->pdo->query(
            "SELECT level, description FROM event_log WHERE event_type = 'deferred_follow_up_lookup_failed'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('warning', $line['level']);
        $this->assertStringNotContainsString('parent@exemple.test', (string) $line['description']);
    }

    /**
     * The same for the subject (#1563): a merge row that cannot be read
     * leaves the generic subject in the notification — and a line saying
     * that the lookup failed, which a row that was simply purged does not
     * (that one is the ordinary, documented case).
     */
    public function testASubjectThatCannotBeReadLeavesAWarningAndTheGenericSubject(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->makeItAMergeWhoseRowsCannotBeRead($deliveryId);

        $this->laneExhausted = false;
        $this->drainNow();

        $this->assertSame(Delivery::STATUS_SENT, $this->deliveries->findById($deliveryId)?->status);
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus());
        $this->assertSame(
            [['email_id' => $this->emailId, 'delivery_id' => $deliveryId, 'lookup' => 'subject']],
            $this->journalContexts('deferred_follow_up_lookup_failed')
        );
        $this->assertSame(1, $this->journalCount('delivery_sent'));
    }

    /** A purged row is not a failure: no line for the ordinary case. */
    public function testAMergeRowThatWasPurgedLeavesNoWarning(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->pdo->exec(
            "UPDATE mass_mail_emails SET list_type = 'mail_merge', subject = 'Bonjour {{prenom}}' WHERE id = {$this->emailId}"
        );

        $this->laneExhausted = false;
        $this->drainNow();

        $this->assertSame(Delivery::STATUS_SENT, $this->deliveries->findById($deliveryId)?->status);
        $this->assertSame(0, $this->journalCount('deferred_follow_up_lookup_failed'));
    }

    /**
     * **The warning never undoes the fallback it reports** (#1563): a
     * journal that refuses the new line still lets the receipt, the
     * `delivery_sent` line and the mailing's completion follow.
     */
    public function testAJournalThatRefusesTheWarningStillRecordsTheMessage(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->pdo->exec('DROP TABLE mass_mail_delivery_targets');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_lookup_warning BEFORE INSERT ON event_log "
            . "WHEN NEW.event_type = 'deferred_follow_up_lookup_failed' BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );

        $this->laneExhausted = false;
        $this->drainNow();

        $this->assertSame(Delivery::STATUS_SENT, $this->deliveries->findById($deliveryId)?->status);
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus());
        $this->assertSame(1, $this->journalCount('delivery_sent'));
        $this->assertSame(0, $this->journalCount('deferred_follow_up_lookup_failed'));
        $this->assertSame([], $this->journalContexts('mail_deferred_outcome_unreported'));
    }

    /**
     * **A follow-up that throws does not leave the mailing « Envoi en
     * cours »** (review of #1561): the abandoned message's own journal line
     * is refused, and the mailing still completes; the drain journals the
     * failure, naming the message by its origin.
     */
    public function testAFollowUpThatThrowsStillLetsTheMailingComplete(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test');
        (new SendBatchHandler())->handle([], $this->batchContext());
        $listener = new DeferredDeliveryListener();
        $this->pdo->exec(
            "CREATE TRIGGER refuse_abandoned BEFORE INSERT ON event_log WHEN NEW.event_type = 'delivery_abandoned' "
            . "BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );

        try {
            $listener->deferredMailAbandoned(
                DeferredDeliveryListener::originFor($deliveryId),
                \Core\Mail\Transport\DeferredMailAbandonment::Expired,
                $this->batchContext()
            );
            $this->fail('the follow-up failure must reach the drain');
        } catch (\PDOException) {
        }

        $this->assertSame(Delivery::STATUS_ERROR, $this->deliveries->findById($deliveryId)?->status);
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus());
    }

    /**
     * **The way out of an outcome lost on the way back** (review of #1561).
     * The drain settled the queue's row but could not tell this module, so
     * the line still reads « en attente » with nothing waiting for it. The
     * tracking page says so and offers « Renvoyer », which is accepted —
     * while one the queue really holds stays refused.
     */
    public function testADeferredMessageTheQueueNoLongerHoldsCanBeResent(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test');
        (new SendBatchHandler())->handle([], $this->batchContext());
        $service = SendBatchHandler::buildMassMailService($this->batchContext());
        $this->assertFalse($service->getTrackingData($this->emailId)['messages'][0]['outcome_lost']);

        $this->pdo->exec('DELETE FROM mail_deferred_messages');

        $this->assertTrue($service->getTrackingData($this->emailId)['messages'][0]['outcome_lost']);
        $service->resendDelivery($deliveryId, null);
        $this->assertSame(Delivery::STATUS_PENDING, $this->deliveries->findById($deliveryId)?->status);
        $this->assertSame(1, $this->journalCount('delivery_resent'));
    }

    /**
     * **A « Renvoyer » that crosses the drain's send** (#1561 review). The
     * drain has sent the message and settled its own row, and is about to
     * call back: in that window the tracking page reads the outcome as
     * lost and the resend is accepted. The call back then takes the row
     * back from 'pending' — the message has left — so the next batch has
     * nothing to send a second time, and what a sent message is owed is
     * written once.
     */
    public function testAResendThatCrossesTheDrainsSendDoesNotSendTheMessageTwice(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->laneExhausted = false;

        // The drain sent it and settled the queue's row…
        $this->pdo->exec('DELETE FROM mail_deferred_messages');
        // …and before it calls back, « Renvoyer ».
        SendBatchHandler::buildMassMailService($this->batchContext())->resendDelivery($deliveryId, null);
        $this->assertSame(Delivery::STATUS_PENDING, $this->deliveries->findById($deliveryId)?->status);

        (new DeferredDeliveryListener())->deferredMailSent(
            DeferredDeliveryListener::originFor($deliveryId),
            $this->batchContext()
        );
        (new SendBatchHandler())->handle([], $this->batchContext());

        $this->assertSame([], $this->delivered, 'the batch finds nothing left to send');
        $this->assertSame(Delivery::STATUS_SENT, $this->deliveries->findById($deliveryId)?->status);
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus());
        $this->assertSame(1, $this->journalCount('delivery_sent'));
        $this->assertSame(1, $this->notificationCount());
    }

    /**
     * **A lot that had already read the re-queued row** (issue #1565). The
     * first case of the ticket: a « Renvoyer » put the message back, the
     * batch read it in its lot, and the drain's call back settled it 'sent'
     * while the batch was still sending the messages ahead of it. The batch
     * asks again right before each message, finds it settled, and sends
     * nothing: one copy reached the relay (the first message's), what the
     * message is owed was written once, by the call back.
     */
    public function testALotThatReadTheRequeuedRowDoesNotSendItOnceTheCallBackSettledIt(): void
    {
        $resent = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->pdo->exec('DELETE FROM mail_deferred_messages');
        SendBatchHandler::buildMassMailService($this->batchContext())->resendDelivery($resent, null);
        $first = $this->messageTo('autre@exemple.test');
        // The lot reads the first message first and the re-queued one second.
        $this->pdo->exec("UPDATE mass_mail_deliveries SET created_at = '2030-01-01 00:00:00' WHERE id = {$resent}");

        $this->laneExhausted = false;
        $this->whileSending = function () use ($resent): void {
            (new DeferredDeliveryListener())->deferredMailSent(
                DeferredDeliveryListener::originFor($resent),
                $this->batchContext()
            );
        };
        (new SendBatchHandler())->handle([], $this->batchContext());

        $this->assertSame(['autre@exemple.test'], $this->delivered, 'the re-queued message is not sent again');
        $this->assertSame(Delivery::STATUS_SENT, $this->deliveries->findById($resent)?->status);
        $this->assertSame(Delivery::STATUS_SENT, $this->deliveries->findById($first)?->status);
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus());
        $this->assertSame(2, $this->journalCount('delivery_sent'), 'one line per message, none twice');
        $this->assertSame(1, $this->notificationCount(), 'the settled message notified its member once');
        $this->assertSame(
            [['email_id' => $this->emailId, 'delivery_id' => $resent]],
            $this->journalContexts('delivery_skipped_moved')
        );
    }

    /**
     * The second case: the batch read the row, and a second « Renvoyer »
     * moved it before the batch got there. The batch leaves it — the row
     * reads 'pending' for the next one, which sends it exactly once.
     */
    public function testALotLeavesAMessageThatAResendMovedAfterItWasRead(): void
    {
        $resent = $this->messageTo('parent@exemple.test');
        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->pdo->exec('DELETE FROM mail_deferred_messages');
        SendBatchHandler::buildMassMailService($this->batchContext())->resendDelivery($resent, null);
        $this->messageTo('autre@exemple.test');
        $this->pdo->exec("UPDATE mass_mail_deliveries SET created_at = '2030-01-01 00:00:00' WHERE id = {$resent}");

        $this->laneExhausted = false;
        $this->whileSending = function () use ($resent): void {
            $this->pdo->exec("UPDATE mass_mail_deliveries SET attempts = attempts + 1 WHERE id = {$resent}");
        };
        (new SendBatchHandler())->handle([], $this->batchContext());

        $this->assertSame(['autre@exemple.test'], $this->delivered);
        $this->assertSame(Delivery::STATUS_PENDING, $this->deliveries->findById($resent)?->status);

        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->assertSame(['autre@exemple.test', 'parent@exemple.test'], $this->delivered, 'once, by the next lot');
        $this->assertSame(Delivery::STATUS_SENT, $this->deliveries->findById($resent)?->status);
    }

    /**
     * The question comes before the failure writes too (review of #1646): a
     * message the call back settled 'sent' whose address is then found
     * unsubscribed keeps its 'sent', and no line says it was not sent.
     */
    public function testAMovedMessageIsNotTurnedIntoAnErrorByAnEarlyFailure(): void
    {
        $resent = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->pdo->exec('DELETE FROM mail_deferred_messages');
        SendBatchHandler::buildMassMailService($this->batchContext())->resendDelivery($resent, null);
        $this->messageTo('autre@exemple.test');
        $this->pdo->exec("UPDATE mass_mail_deliveries SET created_at = '2030-01-01 00:00:00' WHERE id = {$resent}");

        $this->laneExhausted = false;
        $this->whileSending = function () use ($resent): void {
            (new DeferredDeliveryListener())->deferredMailSent(
                DeferredDeliveryListener::originFor($resent),
                $this->batchContext()
            );
            (new SuppressedAddressRepository($this->pdo))->suppress('parent@exemple.test');
        };
        (new SendBatchHandler())->handle([], $this->batchContext());

        $delivery = $this->deliveries->findById($resent);
        $this->assertSame(Delivery::STATUS_SENT, $delivery?->status, 'what left stays sent');
        $this->assertNull($delivery->errorMessage);
        $this->assertSame(0, $this->journalCount('delivery_skipped_unsubscribed'));
        $this->assertSame(1, $this->journalCount('delivery_skipped_moved'));
    }

    /**
     * **Between the question and the failure write** (issue #1647). The
     * batch found the row still 'pending' and handed the message to the
     * relay; while the relay answered, the call back of the core's queue
     * settled the same row 'sent', and the relay then refused. The failure
     * write repeats the question in its WHERE: the row keeps its 'sent', no
     * line says the message failed, and the batch counts no failure.
     */
    public function testAMessageSettledSentWhileTheRelayRefusedStaysSent(): void
    {
        $id = $this->messageTo('parent@exemple.test', withAccount: true);

        $this->laneExhausted = false;
        $this->relayRefusal = new \Core\Mail\MailException('SMTP 451 temporary failure');
        $this->whileSending = function () use ($id): void {
            (new DeferredDeliveryListener())->deferredMailSent(
                DeferredDeliveryListener::originFor($id),
                $this->batchContext()
            );
        };
        (new SendBatchHandler())->handle([], $this->batchContext());

        $delivery = $this->deliveries->findById($id);
        $this->assertSame(Delivery::STATUS_SENT, $delivery?->status, 'what was settled sent stays sent');
        $this->assertNull($delivery->errorMessage);
        $this->assertSame(0, $this->journalCount('delivery_send_failed'));
        $this->assertSame(
            [['email_id' => $this->emailId, 'delivery_id' => $id]],
            $this->journalContexts('delivery_skipped_moved')
        );
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus());
    }

    /**
     * The address suspended by the relay (SuppressedRecipientException)
     * while the call back settled the row: the same answer as any refusal.
     */
    public function testAMessageSettledSentWhileTheRelaySuspendedTheAddressStaysSent(): void
    {
        $id = $this->messageTo('parent@exemple.test', withAccount: true);

        $this->laneExhausted = false;
        $this->relayRefusal = \Core\Mail\SuppressedRecipientException::blocked();
        $this->whileSending = function () use ($id): void {
            $this->deliveries->settleDeferredAsSent($id);
        };
        (new SendBatchHandler())->handle([], $this->batchContext());

        $this->assertSame(Delivery::STATUS_SENT, $this->deliveries->findById($id)?->status);
        $this->assertNull($this->deliveries->findById($id)?->errorMessage);
        $this->assertSame(1, $this->journalCount('delivery_skipped_moved'));
    }

    /**
     * Each failure noticed before the relay (issue #1647), with the row
     * settled 'sent' right after the batch's question — on the very next
     * read, its recipients' — and the reason for the failure arising at the
     * same moment. The failure write finds the row moved: it stays 'sent',
     * no line says it failed, and the moved message is journalled.
     *
     * @return iterable<string, array{\Closure(self, int): void, \Closure(self, int): void, string}>
     */
    public static function failuresBeforeTheRelay(): iterable
    {
        $nothing = static function (self $test, int $id): void {
        };
        yield 'email gone' => [
            $nothing,
            static function (self $test, int $id): void {
                $test->pdo->exec("DELETE FROM mass_mail_emails WHERE id = {$test->emailId}");
            },
            'delivery_not_sendable',
        ];
        yield 'email imported' => [
            $nothing,
            static function (self $test, int $id): void {
                $test->pdo->exec(
                    "UPDATE mass_mail_emails SET imported_at = '2026-01-01 00:00:00' WHERE id = {$test->emailId}"
                );
            },
            'delivery_not_sendable',
        ];
        yield 'address unsubscribed' => [
            $nothing,
            static function (self $test, int $id): void {
                (new SuppressedAddressRepository($test->pdo))->suppress('parent@exemple.test');
            },
            'delivery_skipped_unsubscribed',
        ];
        yield 'merge row purged' => [
            static function (self $test, int $id): void {
                $test->pdo->exec('PRAGMA foreign_keys = OFF');
                $test->pdo->exec(
                    "UPDATE mass_mail_emails SET list_type = 'mail_merge' WHERE id = {$test->emailId}"
                );
                $test->pdo->exec("UPDATE mass_mail_deliveries SET audience_row_id = 999999 WHERE id = {$id}");
            },
            $nothing,
            'delivery_not_sendable',
        ];
    }

    /**
     * @param \Closure(self, int): void $before
     * @param \Closure(self, int): void $meanwhile
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failuresBeforeTheRelay')]
    public function testAFailureNoticedBeforeTheRelayLeavesAMessageSettledSentMeanwhile(
        \Closure $before,
        \Closure $meanwhile,
        string $failureLine
    ): void {
        $id = $this->messageTo('parent@exemple.test');
        $before($this, $id);
        $this->laneExhausted = false;
        $this->hooked->beforeNextQueryContaining(
            'JOIN mass_mail_delivery_targets dt ON dt.target_id = t.id',
            function () use ($meanwhile, $id): void {
                $this->deliveries->settleDeferredAsSent($id);
                $meanwhile($this, $id);
            }
        );

        (new SendBatchHandler())->handle([], $this->batchContext());

        $this->assertFalse($this->hooked->hasPendingHook(), 'the hook ran, after the batch asked');
        $delivery = $this->deliveries->findById($id);
        $this->assertSame(Delivery::STATUS_SENT, $delivery?->status, 'what was settled sent stays sent');
        $this->assertNull($delivery->errorMessage);
        $this->assertSame([], $this->delivered, 'nothing went to the relay');
        $this->assertSame(0, $this->journalCount($failureLine));
        $this->assertSame(1, $this->journalCount('delivery_skipped_moved'));
    }

    /** What the question is made of: still 'pending', and still the attempt that was read. */
    public function testAMessageIsOnlyStillPendingWhileItIsTheRowThatWasRead(): void
    {
        $id = $this->messageTo('parent@exemple.test');
        $read = $this->deliveries->findOldestPending(1)[0];
        $this->assertSame($id, $read->id);
        $this->assertTrue($this->deliveries->isStillPending($read));

        $this->pdo->exec("UPDATE mass_mail_deliveries SET attempts = attempts + 1 WHERE id = {$id}");
        $this->assertFalse($this->deliveries->isStillPending($read), 'moved by another resend');

        $stale = $this->deliveries->findOldestPending(1)[0];
        $this->pdo->exec("UPDATE mass_mail_deliveries SET status = 'sent' WHERE id = {$id}");
        $this->assertFalse($this->deliveries->isStillPending($stale), 'settled');

        $this->pdo->exec("DELETE FROM mass_mail_deliveries WHERE id = {$id}");
        $this->assertFalse($this->deliveries->isStillPending($stale), 'gone');
    }

    /**
     * **An abandonment a resend reclaimed is not recorded** (#1561 review).
     * The resend lands between the listener's read and its write: the row
     * stays 'pending' for the batch — somebody asked for it to be sent —
     * no `delivery_abandoned` line describes an outcome the row does not
     * carry, and the mailing, which still has a message to send, does not
     * reach « Envoyé ».
     */
    public function testAnAbandonmentThatAResendReclaimedLeavesTheMessageToTheBatch(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test');
        (new SendBatchHandler())->handle([], $this->batchContext());
        // What « Renvoyer » writes, at the moment the abandonment is about
        // to: the abandonment's own write then matches nothing.
        $this->pdo->exec(
            "CREATE TRIGGER resend_crosses BEFORE UPDATE OF status ON mass_mail_deliveries
             WHEN NEW.status = 'error' AND OLD.status = 'deferred'
             BEGIN
                 UPDATE mass_mail_deliveries SET status = 'pending', attempts = attempts + 1 WHERE id = OLD.id;
                 SELECT RAISE(IGNORE);
             END"
        );

        (new DeferredDeliveryListener())->deferredMailAbandoned(
            DeferredDeliveryListener::originFor($deliveryId),
            DeferredMailAbandonment::Expired,
            $this->batchContext()
        );

        $delivery = $this->deliveries->findById($deliveryId);
        $this->assertSame(Delivery::STATUS_PENDING, $delivery?->status);
        $this->assertNull($delivery->errorMessage);
        $this->assertSame(0, $this->journalCount('delivery_abandoned'));
        $this->assertSame(Email::STATUS_SENDING, $this->emailStatus());
    }

    /**
     * The same for a send whose row the batch recorded meanwhile: the
     * batch wrote its own follow-up, so the call back writes none, and
     * the mailing still completes.
     */
    public function testASendWhoseRowMovedBeforeTheWriteWritesNoSecondFollowUp(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test', withAccount: true);
        (new SendBatchHandler())->handle([], $this->batchContext());
        $this->pdo->exec(
            "CREATE TRIGGER batch_recorded BEFORE UPDATE OF status ON mass_mail_deliveries
             WHEN NEW.status = 'sent' AND OLD.status = 'deferred'
             BEGIN
                 UPDATE mass_mail_deliveries SET status = 'sent', sent_at = CURRENT_TIMESTAMP WHERE id = OLD.id;
                 SELECT RAISE(IGNORE);
             END"
        );

        (new DeferredDeliveryListener())->deferredMailSent(
            DeferredDeliveryListener::originFor($deliveryId),
            $this->batchContext()
        );

        $this->assertSame(Delivery::STATUS_SENT, $this->deliveries->findById($deliveryId)?->status);
        $this->assertSame(0, $this->journalCount('delivery_sent'));
        $this->assertSame(0, $this->notificationCount());
        $this->assertSame(Email::STATUS_SENT, $this->emailStatus(), 'the completion check still ran');
    }

    /** « Renvoyer » would queue a second copy of a message the core still holds. */
    public function testADeferredMessageCannotBeResentByHand(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test');
        (new SendBatchHandler())->handle([], $this->batchContext());

        $this->expectException(MassMailException::class);
        SendBatchHandler::buildMassMailService($this->batchContext())->resendDelivery($deliveryId, null);
    }

    /** An origin another sender wrote, or none at all, touches no message here. */
    public function testTheListenerIgnoresOriginsItDidNotWrite(): void
    {
        $deliveryId = $this->messageTo('parent@exemple.test');
        $this->deliveries->recordDeferred($deliveryId);
        $listener = new DeferredDeliveryListener();

        $listener->deferredMailSent('registration.request:' . $deliveryId, $this->batchContext());
        $listener->deferredMailAbandoned('mass_mail.delivery:0', DeferredMailAbandonment::Expired, $this->batchContext());

        $this->assertSame(Delivery::STATUS_DEFERRED, $this->deliveries->findById($deliveryId)?->status);
        $this->assertSame($deliveryId, DeferredDeliveryListener::deliveryIdOf(DeferredDeliveryListener::originFor($deliveryId)));
        $this->assertNull(DeferredDeliveryListener::deliveryIdOf('mass_mail.delivery:12abc'));
    }

    // ── helpers ───────────────────────────────────────────────────────

    private function messageTo(string $address, bool $withAccount = false): int
    {
        $targets = new TargetRepository($this->pdo);
        $targetId = $targets->create($this->emailId, $this->memberId, $this->scoutYearId);
        $deliveryId = $this->deliveries->create($this->emailId, $address);
        $this->deliveries->linkTargets($deliveryId, [$targetId]);

        if ($withAccount) {
            $this->accounts->create($address);
            $this->pdo->prepare(
                'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                                           email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                $this->memberId,
                $this->scoutYearId,
                $this->encryption->encrypt('Jean', 'member_years.first_name'),
                $this->encryption->encrypt('Dupont', 'member_years.last_name'),
                $this->encryption->encrypt($address, 'member_years.email'),
                $this->encryption->blindIndex(strtolower($address), 'email'),
            ]);
        }

        return $deliveryId;
    }

    /** The real service, the real queue, and a relay stand-in. */
    private function mailService(): MailService
    {
        $test = $this;
        $transport = new class ($test) implements MailTransportInterface {
            public function __construct(private DeferredDeliveryTest $test)
            {
            }

            public function deliver(PHPMailer $mail, MailPurpose $purpose = MailPurpose::Ordinary): void
            {
                $this->test->relay($mail);
            }
        };

        return new MailService(
            mode: 'local',
            fromAddress: 'unite@test.be',
            fromName: 'Test Unité',
            shortName: 'TU',
            dkimManager: new DkimManager($this->tempDir),
            dkimSelector: 'mail',
            transport: $transport,
            journal: new JournalService(new JournalRepository($this->pdo)),
            deferred: new DeferredMailQueue($this->queued, $this->settings)
        );
    }

    /** @internal called by the relay stand-in */
    public function relay(PHPMailer $mail): void
    {
        if ($this->laneExhausted) {
            throw new LaneExhaustedException(MailLane::Bulk, 'quota journalier atteint');
        }

        foreach ($mail->getToAddresses() as $to) {
            $this->delivered[] = (string) $to[0];
        }

        $hook = $this->whileSending;
        $this->whileSending = null;
        if ($hook !== null) {
            $hook();
        }

        if ($this->relayRefusal !== null) {
            throw $this->relayRefusal;
        }
    }

    private function batchContext(?BulkCadence $cadence = null): TaskContext
    {
        return $this->context($cadence, null);
    }

    /**
     * The drain's context, wired the way public/scheduler-bootstrap.php
     * wires it: the module's listener under its live enabled state.
     */
    private function drainNow(): void
    {
        $modules = $this->createStub(\Core\Module\ModuleManager::class);
        $modules->method('getEnabledModuleIds')->willReturn(['mass_mail']);
        $capabilities = new TaskCapabilities($modules);
        $capabilities->registerPerModule(
            DeferredMailOutcomeListener::class,
            'mass_mail',
            static fn (): object => new DeferredDeliveryListener()
        );
        $this->pdo->exec("UPDATE mail_deferred_messages SET next_attempt_at = '2000-01-01 00:00:00'");

        (new DrainDeferredMailHandler($this->tempDir))->handle([], $this->context(null, $capabilities));
    }

    private function context(?BulkCadence $cadence, ?TaskCapabilities $capabilities): TaskContext
    {
        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->mailService(),
            new JournalService(new JournalRepository($this->pdo)),
            $this->settings,
            $this->accounts,
            sys_get_temp_dir(),
            $this->notificationService(),
            $capabilities,
            $cadence
        );
    }

    /** A mailing lane whose one provider has spent its daily quota. */
    private function spentCadence(): BulkCadence
    {
        $providers = new MailProviderRepository($this->pdo);
        $chains = new LaneChainRepository($this->pdo);
        $counters = new SendCounterRepository($this->pdo);
        $providerId = $providers->create('Relais de test', 1, 2, 5);
        $chains->append(MailLane::Bulk, $providerId, true);
        $counters->increment($providerId, MailLane::Bulk);

        return new BulkCadence(
            new MailProviderDirectory(
                $providers,
                new ProviderConnections([ProviderConnections::prefixFor($providerId) . '_host' => 'smtp.test']),
                $this->settings
            ),
            $chains,
            $counters
        );
    }

    private function notificationService(): NotificationService
    {
        $notifications = new NotificationService(
            new NotificationRepository($this->pdo, $this->encryption),
            new PushSubscriptionRepository($this->pdo, $this->encryption),
            new NotificationPreferenceRepository($this->pdo),
            $this->createStub(WebPush::class),
            $this->settings,
            new JournalService(new JournalRepository($this->pdo)),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->accounts
        );
        $notifications->registerModuleTypes('mass_mail', [[
            'id' => 'mass_mail.email_received', 'label' => 'Nouvel email reçu', 'description' => 'd',
            'group' => 'Emails groupés', 'role_min' => 'identified',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'off'],
        ]]);

        return $notifications;
    }

    private function emailStatus(): string
    {
        $statement = $this->pdo->prepare('SELECT status FROM mass_mail_emails WHERE id = ?');
        $statement->execute([$this->emailId]);

        return (string) $statement->fetchColumn();
    }

    private function journalCount(string $type): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $statement->execute([$type]);

        return (int) $statement->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private function journalContexts(string $type): array
    {
        $statement = $this->pdo->prepare('SELECT context FROM event_log WHERE event_type = ? ORDER BY id');
        $statement->execute([$type]);

        return array_map(
            static fn(mixed $json): array => (array) json_decode((string) $json, true),
            $statement->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /**
     * The mailing becomes a merge with a personalised subject whose message
     * points at an audience row, and the table that holds those rows is gone:
     * reading the subject throws, as opposed to finding the row purged.
     */
    private function makeItAMergeWhoseRowsCannotBeRead(int $deliveryId): void
    {
        $this->pdo->exec(
            "UPDATE mass_mail_emails SET list_type = 'mail_merge', subject = 'Bonjour {{prenom}}' WHERE id = {$this->emailId}"
        );
        $this->pdo->exec(
            "INSERT INTO mass_mail_audiences (source_filename, sheet_name, columns_json, row_count)
             VALUES ('liste.xlsx', 'Feuil1', '[]', 1)"
        );
        $audienceId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO mass_mail_audience_rows (audience_id, row_index, data_encrypted) VALUES ({$audienceId}, 1, 'x')"
        );
        $rowId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("UPDATE mass_mail_deliveries SET audience_row_id = {$rowId} WHERE id = {$deliveryId}");
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        $this->pdo->exec('DROP TABLE mass_mail_audience_rows');
    }

    private function notificationCount(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM notifications WHERE type_id = 'mass_mail.email_received'"
        )->fetchColumn();
    }

    /** @return list<array<string, mixed>> the payloads of the batch runs still queued */
    private function queuedBatchPayloads(): array
    {
        return array_map(
            static fn(mixed $json): array => (array) json_decode((string) $json, true),
            $this->pdo->query(
                "SELECT payload FROM scheduled_actions
                 WHERE module_id = 'mass_mail' AND task_key = 'send_batch' AND status = 'pending'"
            )->fetchAll(\PDO::FETCH_COLUMN)
        );
    }
}

/**
 * A connection that runs a hook once, right before it prepares the first
 * query containing a given fragment: a state change lands exactly between
 * two reads of the code under test.
 */
final class PdoWithHook extends \PDO
{
    private ?string $fragment = null;
    private ?\Closure $hook = null;

    public function beforeNextQueryContaining(string $fragment, \Closure $hook): void
    {
        $this->fragment = $fragment;
        $this->hook = $hook;
    }

    public function hasPendingHook(): bool
    {
        return $this->hook !== null;
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if ($this->hook !== null && $this->fragment !== null && str_contains($query, $this->fragment)) {
            $hook = $this->hook;
            $this->hook = null;
            $hook();
        }

        return parent::prepare($query, $options);
    }
}
