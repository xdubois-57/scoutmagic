<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Service;

use Modules\InboundMail\Api\AnalysisResult;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\HandlesOutboundMail;
use Modules\InboundMail\Api\HoldsAttachmentFiles;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\MessagePayload;
use Modules\InboundMail\Api\MessageConsumerInterface;
use Modules\InboundMail\Api\PayloadConsumerInterface;

/**
 * Who gets asked what an incoming message means to them.
 *
 * Mutable and owned by this module — the ARCHITECTURE.md §7.6 pattern, the
 * same shape as `Calendar\Service\VirtualEventRegistry`. The composition
 * root builds it empty inside this module's block and each consumer
 * module's block appends to it, which is what lets `inbound_mail` be wired
 * before `rental` without either knowing about the other.
 *
 * **A consumer that throws is skipped, not fatal.** One module's claiming
 * logic failing must not stop a synchronisation and leave every other
 * consumer's mail unread behind a stuck cursor.
 */
class MessageConsumerRegistry
{
    /** @var MessageConsumerInterface[] */
    private array $consumers = [];

    /** @var array<string, \Closure(): MessageConsumerInterface> */
    private array $factories = [];

    /**
     * Every consumer at once, built the first time anything is asked
     * (`deferTo()`). Null once settled, or when nothing was deferred.
     *
     * @var (\Closure(): iterable<MessageConsumerInterface>)|null
     */
    private ?\Closure $deferred = null;

    /**
     * Where a swallowed failure goes.
     *
     * Null is the read path and the tests: a registry built to answer « may
     * this person open that attachment » has no business writing to the
     * journal. Every analysing path is wired with one.
     */
    private ?AnalysisJournal $analysisJournal = null;

    public function setAnalysisJournal(?AnalysisJournal $journal): void
    {
        $this->analysisJournal = $journal;
    }

    public function register(MessageConsumerInterface $consumer): void
    {
        $this->consumers[] = $consumer;
    }

    /**
     * Register a consumer that is only built if something actually asks for
     * it.
     *
     * The web path needs this. Answering "may this person download that
     * attachment?" means asking one consumer — the one the association
     * names — and building the whole three-module graph on every page view
     * to have it ready would undo exactly what the sync task's own lazy
     * factory was written to avoid. The download is rare; the page view is
     * not.
     *
     * @param \Closure(): MessageConsumerInterface $factory
     */
    public function registerFactory(string $consumerId, \Closure $factory): void
    {
        $this->factories[$consumerId] = $factory;
    }

    /**
     * Hand this registry its consumers later, all together, from a builder
     * that runs the first time one is looked up.
     *
     * The scheduled path needs this (issue #1475). Its `InboundMailService`
     * is a capability (`TaskContext::getOptional()`), and the consumers it
     * must reach are built from that very capability — the rental one
     * re-runs the rules through it after a decision. Building them while
     * the capability is still being built would ask for it again before it
     * exists; handing the service a registry that fills itself on first use
     * breaks that cycle the way `public/index.php` breaks it with
     * `registerFactory()`, without repeating the consumer list a second
     * time.
     *
     * @param \Closure(): iterable<MessageConsumerInterface> $consumers
     */
    public function deferTo(\Closure $consumers): void
    {
        $this->deferred = $consumers;
    }

    public function hasConsumers(): bool
    {
        return $this->consumers !== [] || $this->factories !== [] || $this->deferred !== null;
    }

    /**
     * Run the deferred builder, once it succeeds. Cleared BEFORE it runs,
     * so a builder that asks this registry something while it works sees
     * what is already registered rather than starting itself again.
     *
     * A builder that throws is put back, and nothing it yielded is kept:
     * the registry lives for a whole scheduler pass, and one transient
     * failure must not leave every later task in that pass reading « no
     * consumer » — the silent emptiness issue #1475 is about.
     */
    private function settleDeferred(): void
    {
        if ($this->deferred === null) {
            return;
        }

        $build = $this->deferred;
        $this->deferred = null;
        try {
            $built = [];
            foreach ($build() as $consumer) {
                $built[] = $consumer;
            }
        } catch (\Throwable $e) {
            $this->deferred = $build;
            throw $e;
        }
        foreach ($built as $consumer) {
            $this->consumers[] = $consumer;
        }
    }

    /**
     * One consumer by its id, built on the spot if it was registered as a
     * factory. Null when no module claims that id — most often because it
     * has been disabled since the association was made.
     */
    public function find(string $consumerId): ?MessageConsumerInterface
    {
        $this->settleDeferred();

        foreach ($this->consumers as $consumer) {
            if ($consumer->consumerId() === $consumerId) {
                return $consumer;
            }
        }

        if (!isset($this->factories[$consumerId])) {
            return null;
        }

        $consumer = ($this->factories[$consumerId])();
        // Built once per request: a second question about the same
        // consumer must not rebuild its dependency graph.
        $this->consumers[] = $consumer;
        unset($this->factories[$consumerId]);

        return $consumer;
    }

    /**
     * @return MessageConsumerInterface[]
     */
    public function all(): array
    {
        $this->settleDeferred();

        foreach (array_keys($this->factories) as $consumerId) {
            $this->find($consumerId);
        }

        return $this->consumers;
    }

    /**
     * Which of these files some consumer's records still use (issue #1912,
     * `Api\HoldsAttachmentFiles`). A consumer that throws lets the
     * exception through: the caller must not read it as « nobody uses it ».
     *
     * @param int[] $fileIds
     * @return int[]
     */
    public function heldFileIds(array $fileIds): array
    {
        $held = [];
        foreach ($this->all() as $consumer) {
            if ($consumer instanceof HoldsAttachmentFiles) {
                $held = array_merge($held, $consumer->heldFileIds($fileIds));
            }
        }

        return array_values(array_unique($held));
    }

    /**
     * What **every** consumer makes of this message.
     *
     * This replaced `firstClaim()`, which asked them in registration order
     * and stopped at the first that said yes. That made "one email is both
     * a booking's correspondence and an invoice" unrepresentable — the
     * second module was never even asked — and it made registration order
     * load-bearing in a way nobody could see from the modules themselves.
     *
     * **A consumer that throws is skipped, never fatal.** One module's
     * analysis failing must not stop a synchronisation and leave every
     * other consumer's mail unread behind a stuck cursor. It is no longer
     * skipped *silently*, though: the failure reaches the journal as an
     * `error`, naming the module and the box and nothing of the message
     * itself (§8.6). Swallowing it whole was how a module could decline to
     * read a unit's mail for weeks with nothing anywhere to say so.
     *
     * `$only` narrows the question to the consumers the mailbox's own
     * configuration allows to look at it (IT-05). Narrowing here rather
     * than letting every consumer answer and discarding what the box did
     * not authorise is the difference between a setting and a suggestion:
     * a consumer never sees a message it may not analyse, so it cannot act
     * on one by mistake.
     *
     * @param MessageConsumerInterface[]|null $only null means everybody
     * @return array<string, AnalysisResult> keyed by consumer id, empty
     *   results left out
     */
    public function analyzeAll(CandidateMessage $message, ?array $only = null): array
    {
        $results = [];

        foreach ($only ?? $this->all() as $consumer) {
            if ($message->isSent() && !$consumer instanceof HandlesOutboundMail) {
                continue;
            }

            try {
                $result = $consumer->analyze($message);
            } catch (\Throwable $e) {
                $this->analysisJournal?->failed(
                    $consumer->consumerId(),
                    $message->mailboxId,
                    AnalysisJournal::PASS_ARRIVAL,
                    $e
                );
                continue;
            }

            if (!$result->isEmpty()) {
                $results[$consumer->consumerId()] = $result;
            }
        }

        return $results;
    }

    /**
     * Whether any of these consumers would be handed a payload at all.
     *
     * **Asked BEFORE the payloads are built**, because building them is
     * not free: every attachment of every message is sniffed for its mime
     * type, on a site where the opt-in contract below may have no
     * implementer at all. The common installation — `inbound_mail` on,
     * DMARC off — then pays that on every message it syncs, for a list
     * this method is about to drop on the floor.
     *
     * @param ?list<MessageConsumerInterface> $only
     */
    public function wantsPayloads(?array $only = null): bool
    {
        foreach ($only ?? $this->all() as $consumer) {
            if ($consumer instanceof PayloadConsumerInterface) {
                return true;
            }
        }

        return false;
    }

    /**
     * The **payload** pass: the few consumers that asked for an
     * attachment's bytes by type get them, bounded by their own ceiling
     * (roadmap IT-06, {@see PayloadConsumerInterface}).
     *
     * Run alongside `analyzeAll()` rather than instead of it, and isolated
     * the same way: a consumer that throws loses its own answer, is
     * journalled against its own id, and costs nobody else their mail.
     *
     * A consumer is asked only when something actually matched — being
     * handed an empty list would make every message look like a feed, and
     * every consumer would have to check for that itself.
     *
     * @param list<MessagePayload>           $available every attachment of
     *                                                 this message, bytes
     *                                                 included, sniffed
     * @param MessageConsumerInterface[]|null $only     null means everybody
     *
     * @return array<string, AnalysisResult> keyed by consumer id
     */
    public function analyzeAllPayloads(CandidateMessage $message, array $available, ?array $only = null): array
    {
        if ($available === []) {
            return [];
        }

        $results = [];

        foreach ($only ?? $this->all() as $consumer) {
            if (!$consumer instanceof PayloadConsumerInterface) {
                continue;
            }

            $wanted = $this->payloadsFor($consumer, $available);
            if ($wanted === []) {
                continue;
            }

            try {
                $result = $consumer->analyzePayloads($message, $wanted);
            } catch (\Throwable $e) {
                $this->analysisJournal?->failed(
                    $consumer->consumerId(),
                    $message->mailboxId,
                    AnalysisJournal::PASS_ARRIVAL,
                    $e
                );
                continue;
            }

            if (!$result->isEmpty()) {
                $results[$consumer->consumerId()] = $result;
            }
        }

        return $results;
    }

    /**
     * What this one consumer declared it wants, and nothing else.
     *
     * **The ceiling refuses rather than truncates.** Half a machine report
     * is not a smaller machine report; handing one over would have the
     * consumer parse a fragment and record whatever it made of it.
     *
     * @param list<MessagePayload> $available
     *
     * @return list<MessagePayload>
     */
    private function payloadsFor(PayloadConsumerInterface $consumer, array $available): array
    {
        $types = $consumer->payloadMimeTypes();
        if ($types === []) {
            return [];
        }

        $ceiling = $consumer->maxPayloadBytes();
        $wanted = [];

        foreach ($available as $payload) {
            if (in_array($payload->mimeType, $types, true) && $payload->sizeBytes() <= $ceiling) {
                $wanted[] = $payload;
            }
        }

        return $wanted;
    }

    /**
     * The same question, on a message already written down, for the
     * deferred pass that may read an attachment's content.
     *
     * @param MessageConsumerInterface[]|null $only null means everybody
     * @return array<string, AnalysisResult> keyed by consumer id
     */
    public function analyzeAllStored(InboundMessage $message, ?array $only = null): array
    {
        $results = [];

        foreach ($only ?? $this->all() as $consumer) {
            if ($message->isSent() && !$consumer instanceof HandlesOutboundMail) {
                continue;
            }

            try {
                $result = $consumer->analyzeStored($message);
            } catch (\Throwable $e) {
                $this->analysisJournal?->failed(
                    $consumer->consumerId(),
                    $message->mailboxId,
                    AnalysisJournal::PASS_STORED,
                    $e
                );
                continue;
            }

            // A reading that FAILED is empty and still has to travel: it
            // is what tells the deferred pass to come back, and dropping
            // it here is what made #172 permanent — a booking contract
            // read on an OCR provider's bad minute, marked « aucune
            // période de séjour lisible » for ever. So does a count of
            // documents filed without a link: the pass's summary adds it up
            // (#1406). And so does « redemande-moi plus tard » (#1519).
            if (!$result->isEmpty() || $result->readingFailed || $result->filed > 0 || $result->retryAfter !== null) {
                $results[$consumer->consumerId()] = $result;
            }
        }

        return $results;
    }
}
