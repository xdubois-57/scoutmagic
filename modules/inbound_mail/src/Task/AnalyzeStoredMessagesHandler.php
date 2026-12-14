<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Task;

use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\AnalysisJournal;
use Modules\InboundMail\Service\AnalysisResultApplier;
use Modules\InboundMail\Service\LinkedMessageNotifier;
use Modules\InboundMail\Service\MessageConsumerRegistry;

/**
 * The second, content-level analysis pass — after the message is on disk,
 * and never inside the synchronisation loop.
 *
 * **Why it is a separate task at all.** Reading a PDF's text to find an
 * amount is expensive and unbounded; doing it while a mailbox is being
 * polled would blow through `max_execution_time` on shared hosting, and a
 * synchronisation that dies leaves the cursor unmoved — so the same doomed
 * run would repeat on every tick, and the box would never get past it. The
 * arrival pass therefore sees attachment **metadata** only, and everything
 * that needs the bytes happens here.
 *
 * **Once per message, and only once.** `stored_analysis_at` is the marker.
 * Nothing re-analyses a stored message on its own, ever: propositions
 * appearing and disappearing as modules are updated, with nobody able to
 * say why, is worse than none. The manual « Réanalyser le courrier
 * conservé » clears the marker for a whole mailbox when a superadmin
 * deliberately asks — and even then, a proposition somebody set aside stays
 * set aside.
 *
 * **Except when the reading itself failed** — `AnalysisResult::readingFailed()`.
 * That is not a proposition changing its mind: it is a consumer saying the
 * question was never actually put, because the OCR provider answered with
 * an error or the scan could not be rasterised. #172 was that gap: one bad
 * minute at a provider, and a booking contract whose dates were perfectly
 * legible was marked « aucune période de séjour lisible » for ever, while
 * the same reading found them the moment a chief pressed « Créer un camp
 * depuis ce message ». Bounded by {@see self::MAX_ANALYSIS_ATTEMPTS},
 * because a document that really cannot be read fails identically every
 * hour and each try is a paid call.
 *
 * Bounded per run for the same reason the sync is: `poor_mans_cron` runs
 * inside a page view, and the task simply comes back for the rest.
 */
class AnalyzeStoredMessagesHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'analyze_stored_messages';
    public const REFERENCE = 'inbound-mail-stored-analysis';

    /**
     * How many messages one run puts through the deferred pass.
     *
     * Deliberately smaller than the synchronisation's batch: a message here
     * may cost a PDF text extraction, where one there costs a MIME parse.
     */
    public const BATCH_SIZE = 10;

    /** Hourly. The pass is not urgent — nothing waits on it interactively. */
    public const INTERVAL_SECONDS = 3600;

    /**
     * How many times one message may go through this pass in its life.
     *
     * The pass reads each message once and only once — see the class
     * docblock, that rule is deliberate — with ONE exception: a consumer
     * that answers `readingFailed` says its reading never happened, not
     * that it found nothing. #172 is what the absence of that exception
     * cost: an OCR provider answered with an error on the one minute a
     * booking contract was read, the message was filed « aucune période de
     * séjour lisible », and the identical reading found the dates the
     * moment a chief pressed the button by hand.
     *
     * Three, not « until it works »: a document that is genuinely
     * unreadable fails the same way every hour, and each attempt is a
     * paid call to a provider. Three hourly tries cover a restart and a
     * rate-limit window; past that a human is the right answer, and the
     * journal says so.
     */
    public const MAX_ANALYSIS_ATTEMPTS = 3;

    /**
     * How many times one message may be asked again later — « pas
     * maintenant », `AnalysisResult::retryAfter()` (issue #1519). A week of
     * daily ceilings: past that, the ceiling is not the reason, and a
     * person decides from the triage.
     */
    public const MAX_DEFERRALS = 7;

    public function __construct(
        private ?MessageConsumerRegistry $consumerRegistry = null,
        /**
         * What this pass leaves in the journal. Null in the tests that
         * only care about which messages get marked.
         */
        private ?AnalysisJournal $analysisJournal = null
    ) {
        $this->consumerRegistry?->setAnalysisJournal($analysisJournal);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();

        if ($this->consumerRegistry !== null && $this->consumerRegistry->hasConsumers()) {
            $this->analyzeBatch(
                new InboundMessageRepository($pdo, $context->encryption),
                new InboundMailboxRepository($pdo, $context->encryption)
            );
        }

        // Unconditionally, and NOT through bootstrap(): SchedulerRunner
        // marks a task done only after handle() returns, so this very task
        // is still `pending` right now and a guard would find it, skip, and
        // end the chain after a single run.
        (new SchedulerService(new SchedulerRepository($pdo)))
            ->rearmAfter('inbound_mail', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }

    private function analyzeBatch(InboundMessageRepository $messages, InboundMailboxRepository $mailboxes): void
    {
        $applier = new AnalysisResultApplier($messages);
        // The same narrowing the arrival pass applies (D2): a box reserved
        // to one module is offered to that module alone. Resolved once per
        // box, not once per message.
        $registry = $this->consumerRegistry ?? new MessageConsumerRegistry();
        $allowedByMailbox = [];
        // The half this pass was missing. `apply()` writes the rows and
        // reports which associations are new; somebody then has to tell
        // the consumer, and only the arrival pass did. So a stay created
        // automatically from a booking e-mail got the association and NOT
        // the contract that arrived with it — `onLinked()`, the one place
        // that files a message's attachments as documents, was never
        // reached on the only path that creates such a stay.
        $notifier = new LinkedMessageNotifier(
            $messages,
            $this->consumerRegistry ?? new MessageConsumerRegistry(),
            $this->analysisJournal
        );
        $now = new \DateTimeImmutable();
        $examined = 0;
        $linked = 0;
        $proposed = 0;
        $requeued = 0;
        $filed = 0;

        foreach ($messages->findMessagesAwaitingStoredAnalysis(self::BATCH_SIZE) as $messageId) {
            // Pending attachments no pass has come back for in a day (#1466
            // review): the message was deleted from the server after a pass
            // died on it, so none ever will. They are given up, and the
            // message is analysed and linked on what it has. A pass that
            // claimed them in the meantime keeps them — and the message is
            // left unmarked, so this pass reads it once that one is done:
            // the sync links it, but only this pass reads its content.
            if ($messages->attachmentsPending($messageId)) {
                if (!$messages->abandonAttachments(
                    $messageId,
                    $now->modify('-' . InboundMessageRepository::ABANDONED_ATTACHMENTS_AFTER_SECONDS . ' seconds')
                )) {
                    continue;
                }
                $this->analysisJournal?->attachmentsAbandoned($messageId);
            }

            // Marked before the work, not after. A message whose analysis
            // throws must not be retried forever at the head of the queue,
            // blocking everything behind it — the same reason the sync
            // cursor advances past a message it could not use.
            $messages->markStoredAnalysisDone($messageId, $now);

            $stored = $messages->findAnyForAnalysis($messageId);
            if ($stored === null) {
                continue;
            }

            $examined++;
            if (!array_key_exists($stored->mailboxId, $allowedByMailbox)) {
                $mailbox = $mailboxes->findById($stored->mailboxId);
                // A box deleted since the message arrived is open to nobody.
                $allowedByMailbox[$stored->mailboxId] = $mailbox === null
                    ? []
                    : $mailbox->analysingConsumersAmong($registry->all());
            }

            $results = $this->consumerRegistry?->analyzeAllStored($stored, $allowedByMailbox[$stored->mailboxId]) ?? [];
            $applied = $applier->applyAndReport($messageId, $results);
            $notifier->notify($messageId, $applied->links, $applied->candidates);

            foreach ($results as $result) {
                $linked += count($result->links);
                $proposed += count($result->candidates);
                $filed += $result->filed;
            }

            // The one thing that undoes the marker set above, and only
            // when a consumer said its reading FAILED — nothing that found
            // an answer, and nothing that found none. The repository
            // enforces the budget; a false answer means it is spent, which
            // is the last moment anybody can be told (#172).
            $retryAfter = self::latestRetryAfter($results);
            if ($retryAfter !== null && !self::anyReadingFailed($results)) {
                if ($messages->deferStoredAnalysis($messageId, $retryAfter, self::MAX_DEFERRALS)) {
                    $requeued++;
                } else {
                    $this->analysisJournal?->deferralGivenUp($messageId, self::MAX_DEFERRALS);
                }
            } elseif (self::anyReadingFailed($results)) {
                if ($messages->requeueStoredAnalysis($messageId, self::MAX_ANALYSIS_ATTEMPTS)) {
                    $requeued++;
                } else {
                    $this->analysisJournal?->readingGivenUp($messageId, self::MAX_ANALYSIS_ATTEMPTS);
                }
            }
        }

        // A summary rather than a line per message: the arrival pass
        // already wrote one for each of these, and this pass exists to say
        // whether the *content* reading added anything.
        $this->analysisJournal?->storedPassDone($examined, $linked, $proposed, $requeued, $filed);
    }

    /**
     * The latest time a consumer asked to be asked again, or null.
     *
     * @param array<string, \Modules\InboundMail\Api\AnalysisResult> $results
     */
    private static function latestRetryAfter(array $results): ?\DateTimeImmutable
    {
        $latest = null;
        foreach ($results as $result) {
            if ($result->retryAfter !== null && ($latest === null || $result->retryAfter > $latest)) {
                $latest = $result->retryAfter;
            }
        }

        return $latest;
    }

    /**
     * Whether any consumer said it could not read the message.
     *
     * @param array<string, \Modules\InboundMail\Api\AnalysisResult> $results
     */
    private static function anyReadingFailed(array $results): bool
    {
        foreach ($results as $result) {
            if ($result->readingFailed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Seed the self-rescheduling chain. Without the first nudge nothing
     * ever runs.
     */
    /**
     * Called from the shared scheduler bootstrap, so on every request:
     * seed() and not rearmAfter(), whose guard cannot see a chain whose
     * only row is `processing` — see SchedulerService::seed().
     */
    public static function bootstrap(SchedulerService $scheduler): void
    {
        $scheduler->seedAfter('inbound_mail', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }
}
