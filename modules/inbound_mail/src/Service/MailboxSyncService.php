<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Service;

use Core\File\EncryptedFileStorageService;
use Core\Mail\MailAuthenticationResults;
use Core\Mail\SenderAuthentication;
use Core\File\UploadException;
use Core\File\UploadHandler;
use Core\Journal\JournalService;
use Core\Image\PhotoNormalizationException;
use Core\Image\PhotoNormalizer;
use Modules\InboundMail\Api\AttachmentOmission;
use Modules\InboundMail\Api\CandidateAttachment;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\HandlesOutboundMail;
use Modules\InboundMail\Api\MessageDirection;
use Modules\InboundMail\Api\MessageConsumerInterface;
use Modules\InboundMail\Api\MessagePayload;
use Modules\InboundMail\Api\PruningConsumerInterface;
use Modules\InboundMail\Api\MessageLink;
use Modules\InboundMail\Api\MessageRetentionPreference;
use Modules\InboundMail\Api\UnreadReason;
use Modules\InboundMail\Client\FetchedAttachment;
use Modules\InboundMail\Client\FetchedMessage;
use Modules\InboundMail\Client\MessageShapeGuard;
use Modules\InboundMail\Client\IncomingMailboxClientInterface;
use Modules\InboundMail\Client\MailboxConnectionException;
use Modules\InboundMail\Client\PruningMailboxClientInterface;
use Modules\InboundMail\Client\RemoteFolder;
use Modules\InboundMail\Mailbox\FolderCursor;
use Modules\InboundMail\Mailbox\Mailbox;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;

/**
 * Reading every enabled mailbox and keeping everything it reads.
 *
 * **This module used to discard what no consumer recognised**, on the
 * reasoning that an archive nobody can consult is the worst possible
 * position under the RGPD. That reasoning was right about the archive and
 * wrong about the conclusion: the answer to "nobody can consult it" is a
 * screen, a retention and somebody responsible — not throwing the unit's
 * mail away. All three now exist (§8.58), so everything read is written.
 *
 * What that bought: a message nobody recognised is no longer lost, the Chef
 * d'Unité can orient it by hand, and a module enabled next month can be
 * asked to look again at what is still there.
 *
 * What it costs, and what pays for it: every message in a watched box is
 * now personal data at rest. It is encrypted like everything else, it is
 * purged after `inbound_mail_unlinked_retention_days` when nothing points
 * at it, and the RGPD page says so.
 *
 * **The cursor still advances past everything.** Otherwise the same message
 * is fetched and parsed on every run forever, and a mailbox with one
 * awkward message at the top never gets past it. That is also why a
 * UIDVALIDITY change is safe to handle by reading the folder again — as a
 * first read, limited to its recent mail (D11): the message-level
 * deduplication is on Message-ID **within the mailbox**, so a re-read
 * recognises what it already has whatever the message has since been
 * associated with.
 *
 * A stored message and the business objects it belongs to are two separate
 * writes: `create()` puts the message down, `addLink()` associates it. A
 * message already in the box therefore never gets written twice — at most
 * it gains an association it did not have.
 */
class MailboxSyncService
{
    /**
     * How many messages one run pulls from one folder.
     *
     * Bounded because a first sync against a five-year-old mailbox would
     * otherwise try to pull five years inside one request that a shared
     * host's max_execution_time kills halfway — leaving the cursor
     * unmoved and the identical doomed attempt repeating on every tick.
     * The task simply comes back for the rest.
     */
    public const BATCH_SIZE = 50;

    /**
     * How long a claim on a message's attachments holds (issue #1466): a
     * pass that has held one longer is taken for dead and its message
     * resumed. The manual refresh's own lock lasts as long, for the same
     * reason — `max_execution_time` kills a pass long before.
     */
    public const ATTACHMENT_CLAIM_TTL_SECONDS = ManualRefreshService::LOCK_TTL_SECONDS;

    /**
     * How many passes may take over a message's pending attachments before
     * they are given up (#1466 review). A message whose attachments kill
     * the process every time — out of memory, out of time — would otherwise
     * be resumed forever, its folder held behind it; past this the message
     * is linked on what it has and the folder moves on, as before #1466.
     * A few, not one: a failing database server stops the folder too, and
     * an attachment it interrupted deserves another try.
     */
    public const MAX_ATTACHMENT_RESUMES = 5;

    /** MySQL/MariaDB error codes that are the server's, not one message's (isTransientDatabaseFailure()). */
    private const SERVER_FAILURE_CODES = [1021, 1030, 1114, 1142, 1205, 1290, 2002, 2006, 2013];
    public const ORIGIN_MANUAL = 'manual';
    public const ORIGIN_SCHEDULED = 'scheduled';

    /**
     * How far back the first read of a folder goes, in months (D11): by the
     * server's reception date, never by UID.
     */
    public const FIRST_READ_MONTHS = 12;

    /**
     * The most messages the first read of a folder retains (D11): the most
     * recent by reception date, within `FIRST_READ_MONTHS`.
     */
    public const FIRST_READ_LIMIT = 5000;

    /**
     * The largest message a pass fetches, in megabytes, when the setting
     * says nothing usable (#1542). Above it a message stays on the server,
     * named in the journal: one message, whoever sent it, must not be able
     * to exhaust the host's memory on every pass.
     */
    public const DEFAULT_MAX_MESSAGE_MB = 8;

    /**
     * How long a pass goes on starting messages, in seconds (issue #2102).
     * The scheduler runs one pass at a time, and everything the unit is
     * waiting for waits behind it. What is left is read by the next pass,
     * each message having moved the cursor.
     */
    public const PASS_BUDGET_SECONDS = 10;

    /**
     * How many images of one message are converted, and for how long: each
     * is re-encoded, and a file of two kilobytes can hold fifty megapixels
     * (issue #2102). The rest is noted as not kept. With the pass's own
     * budget and one conversion's deadline, a pass stays around thirty
     * seconds.
     */
    public const MAX_CONVERTED_IMAGES = 20;
    public const IMAGE_BUDGET_SECONDS = 10;

    /** A write was refused for the quota during this pass (issue #1534). */
    private bool $overQuota = false;

    /** Inside `syncAll()`: the purge waits for the last box. */
    private bool $inPass = false;

    /**
     * When the running pass started, by `hrtime()`: an attachment claim is
     * stamped with the pass's clock moved on by the time since, never with
     * the pass's start (#1466 review) — a claim taken late in a long pass
     * would otherwise be born already old, and a concurrent pass take it
     * over while it is still being written.
     */
    private ?int $passStartedNs = null;

    /** The running pass left messages or boxes for the next one (issue #2102). */
    private bool $stoppedOnBudget = false;

    private int $readInPass = 0;

    /** @var array<int, int> attachments omitted for the intake budget, per box, this pass */
    private array $intakeBudgetRefusals = [];

    public function __construct(
        private InboundMailboxRepository $mailboxRepository,
        private InboundMessageRepository $messageRepository,
        private MessageConsumerRegistry $consumerRegistry,
        private MessageContentSanitizer $sanitizer,
        private AttachmentPolicy $attachmentPolicy,
        private MailboxErrorFormatter $errorFormatter,
        private MailboxClientFactory $clientFactory,
        private AnalysisResultApplier $applier,
        private ?UploadHandler $uploadHandler = null,
        private ?StorageQuotaService $quotaService = null,
        /**
         * Only used by the emergency purge, to remove the files of the
         * messages it frees. Null simply means the rows go and the bytes
         * are left — recoverable and invisible, which is the safe
         * direction.
         *
         * The STORAGE service, not the repository: the repository's
         * delete() removes the `files` row and nothing else, so a purge
         * wired with it freed no space at all — every blob it was called
         * to reclaim stayed on the disk it was called to relieve.
         */
        private ?EncryptedFileStorageService $fileStorage = null,
        /**
         * What the pipeline leaves in the event journal (`AnalysisJournal`).
         * Null writes nothing, which is what a test that only cares about
         * storage wants.
         */
        private ?AnalysisJournal $analysisJournal = null,
        /**
         * Recognises the signed reply addresses this site minted, so a
         * bare « Répondre » names its object before any consumer reads a
         * word (§8.58). Null: no address is ever recognised.
         */
        private ?ReplyAddressService $replyAddresses = null,
        /** Null builds the normalizer supported by this server on first use. */
        private ?PhotoNormalizer $photoNormalizer = null,
        private ?JournalService $journal = null,
        /**
         * The largest message a pass fetches, in megabytes
         * (`inbound_mail_max_message_mb`, #1542). Null is the default.
         */
        private ?int $maxMessageMb = null,
        /** Shorter only in tests. */
        private int $passBudgetSeconds = self::PASS_BUDGET_SECONDS,
        private int $imageBudgetSeconds = self::IMAGE_BUDGET_SECONDS
    ) {
        $this->consumerRegistry->setAnalysisJournal($analysisJournal);
    }

    /**
     * Poll every enabled mailbox.
     *
     * @return SyncReport one entry per mailbox, whatever happened to it
     */
    public function syncAll(
        \DateTimeImmutable $now,
        string $origin = self::ORIGIN_SCHEDULED,
        ?int $userId = null
    ): SyncReport {
        $report = new SyncReport();
        $this->passStartedNs = hrtime(true);
        $this->stoppedOnBudget = false;
        $this->readInPass = 0;

        // One emergency purge for the whole pass, whatever number of boxes
        // and refusals it held (issue #1534).
        $this->inPass = true;
        try {
            foreach ($this->leastRecentlyPolledFirst() as $index => $mailbox) {
                // The first box is always polled, so a pass always gets
                // somewhere; the others wait for the next one.
                if ($index > 0 && $this->outOfTime()) {
                    $this->stoppedOnBudget = true;
                    break;
                }
                $report->add($mailbox->id, $this->syncMailbox($mailbox, $now, $origin, $userId));
            }
        } finally {
            $this->inPass = false;
            $this->handleOverQuota($now);
        }
        $report->stoppedOnBudget = $this->stoppedOnBudget;

        return $report;
    }

    /**
     * The boxes this pass owes the most, a box that failed counting as
     * polled: a pass out of time leaves the others, and must not leave the
     * same ones each time.
     *
     * @return list<Mailbox>
     */
    private function leastRecentlyPolledFirst(): array
    {
        $mailboxes = array_values($this->mailboxRepository->findEnabled());
        $polled = static fn(Mailbox $box): array => [max($box->lastSyncedAt, $box->lastErrorAt), $box->id];
        usort($mailboxes, static fn(Mailbox $a, Mailbox $b): int => $polled($a) <=> $polled($b));

        return $mailboxes;
    }

    /**
     * The folders of one box in the order that lets each have its turn, one
     * never read coming first: a folder that takes a whole pass must not
     * take the next one too.
     *
     * @template T of array{0: string, 1: MessageConsumerInterface[], 2: MessageDirection}
     * @param list<T> $reads
     * @return list<T>
     */
    private function leastRecentlyReadFirst(int $mailboxId, array $reads): array
    {
        $readAt = $this->mailboxRepository->folderReadTimes($mailboxId);
        usort($reads, static fn(array $a, array $b): int => ($readAt[$a[0]] ?? '') <=> ($readAt[$b[0]] ?? ''));

        return $reads;
    }

    /** Whether the running pass has had its time (issue #2102). */
    private function outOfTime(): bool
    {
        return $this->passStartedNs !== null
            && hrtime(true) - $this->passStartedNs >= $this->passBudgetSeconds * 1_000_000_000;
    }

    /**
     * Poll one mailbox, recording success or failure on it either way.
     *
     * A failure here is never silent: it lands on the mailbox row, where
     * the configuration page shows it (§7.4). A box that quietly stopped
     * collecting is worse than one that says it is broken.
     */
    public function syncMailbox(
        Mailbox $mailbox,
        \DateTimeImmutable $now,
        string $origin = self::ORIGIN_SCHEDULED,
        ?int $userId = null
    ): SyncOutcome {
        if (!$this->inPass) {
            $this->passStartedNs = hrtime(true);
            $this->readInPass = 0;
        }
        try {
            return $this->readMailbox($mailbox, $now, $origin, $userId);
        } finally {
            $this->journalIntakeBudget($mailbox, $userId);
            if (!$this->inPass) {
                $this->handleOverQuota($now);
            }
        }
    }

    private function readMailbox(
        Mailbox $mailbox,
        \DateTimeImmutable $now,
        string $origin,
        ?int $userId
    ): SyncOutcome
    {
        // No guard on "is any consumer registered". There used to be one,
        // on the reasoning that every message would be read and dropped
        // anyway; since everything read is stored, a box no module sorts is
        // still worth polling, and the configuration screen says so in as
        // many words — « le courrier est conservé mais rien ne le classe ».
        $credentials = $this->mailboxRepository->findCredentials($mailbox->id);
        if ($credentials === null) {
            return SyncOutcome::skipped('Identifiants introuvables.');
        }

        // Resolved once per box rather than per message: the answer cannot
        // change mid-synchronisation. A general box is offered to every
        // active consumer, a reserved one to its module alone (D2).
        $consumers = $mailbox->analysingConsumersAmong($this->consumerRegistry->all());

        if ($consumers === []) {
            // Said once per box per pass, and only when it is true. A box
            // no active module reads still collects —
            // but « rien ne le classe » is the answer to « pourquoi mon
            // courrier ne produit rien », and until now it was nowhere.
            $this->analysisJournal?->noConsumerAllowed($mailbox->id);
        }

        $client = $this->clientFactory->forMailbox($mailbox);
        $stored = 0;
        $seen = 0;
        $unread = 0;

        try {
            $client->connect($mailbox, $credentials);

            $reads = array_map(
                static fn(string $folder): array => [$folder, $consumers, MessageDirection::RECEIVED],
                array_values($mailbox->watchedFolders())
            );

            // **The box's sent mail, for the consumers that asked for it**
            // (#720) — and only for them. A box offered to none of them
            // never has its « Envoyés » listed, let alone read: Camps and
            // Finance see exactly what they always saw.
            $outbound = self::outboundConsumers($consumers);
            $listingFailure = null;
            try {
                $sentFolder = $outbound === [] ? null : $this->sentFolderOf($mailbox, $client);
                if ($sentFolder !== null) {
                    $reads[] = [$sentFolder, $outbound, MessageDirection::SENT];
                }
            } catch (\Throwable $e) {
                // Said once the watched folders are read.
                $listingFailure = $e;
            }

            foreach ($this->leastRecentlyReadFirst($mailbox->id, $reads) as $index => [$folder, $readers, $direction]) {
                // Left untouched, so that it comes first next time.
                if ($index > 0 && $this->outOfTime()) {
                    $this->stoppedOnBudget = true;
                    break;
                }
                $tally = $this->readFolder($mailbox, $client, $folder, $readers, $direction, $now);
                $seen += $tally['seen'];
                $stored += $tally['stored'];
                $unread += $tally['unread'];
            }
            if ($listingFailure !== null) {
                throw $listingFailure;
            }
        } catch (\Throwable $e) {
            // \Throwable, not the two exception classes this used to name:
            // a mailbox anybody can write to must not be stoppable by a
            // message. A `ValueError` from an unknown charset extends
            // \Error, so it went straight past a `MailboxConnectionException
            // | \RuntimeException` clause, out of the runner, and the
            // cursor stayed where it was — every later pass re-downloading
            // the same message for ever. Both halves are fixed at their own
            // level (Mime\MimeMessageParser::toUtf8(),
            // Client\ImapMailboxClient::fetchUids()); this is the net
            // under them, and it records the failure rather than losing it.
            $reason = $this->errorFormatter->format($e);
            $diagnostic = MailboxFailureDiagnostic::from($e, $credentials);
            $signature = $diagnostic->signature();
            $this->mailboxRepository->recordFailure($mailbox->id, $reason, $now);
            if ($origin === self::ORIGIN_MANUAL || $mailbox->failingSince === null
                || $mailbox->lastFailureSignature !== $signature) {
                $this->logSyncEvent(
                    $mailbox,
                    'inbound_mailbox_sync_failed',
                    'error',
                    'Échec de la relève de la boîte n° ' . $mailbox->id . '.',
                    ['origin' => $origin, 'step' => $diagnostic->step] + $diagnostic->details,
                    $userId,
                    $signature
                );
            }
            $client->disconnect();
            // The step and the classes, for the support: what the sentence
            // on the page cannot say without quoting the server (#1325).
            error_log(sprintf(
                'ScoutMagic: inbound mailbox #%d sync failed: %s',
                $mailbox->id,
                $this->errorFormatter->diagnostic($e)
            ));

            return SyncOutcome::failed($reason);
        }

        $client->disconnect();
        $this->mailboxRepository->recordSuccess($mailbox->id, $now);
        if ($mailbox->failingSince !== null) {
            $this->logSyncEvent(
                $mailbox,
                'inbound_mailbox_sync_recovered',
                'info',
                'La relève de la boîte n° ' . $mailbox->id . ' est rétablie.',
                ['origin' => $origin],
                $userId
            );
        }

        return SyncOutcome::succeeded($seen, $stored, $unread);
    }

    /** @param array<string, mixed> $context */
    private function logSyncEvent(
        Mailbox $mailbox,
        string $type,
        string $level,
        string $description,
        array $context,
        ?int $userId,
        ?string $failureSignature = null
    ): void
    {
        if ($this->journal === null) {
            return;
        }
        try {
            $this->journal->log(
                'inbound_mail',
                $type,
                $level,
                $description,
                ['mailbox_id' => $mailbox->id, 'mailbox_address' => $mailbox->username] + $context,
                $userId
            );
            if ($failureSignature !== null) {
                $this->mailboxRepository->acknowledgeFailure($mailbox->id, $failureSignature);
            }
        } catch (\Throwable $error) {
            // Never let a broken journal hide the original failure or print its payload.
            error_log('ScoutMagic: mailbox sync journal failed (' . $error::class . ').');
        }
    }

    /**
     * Read one folder from its cursor, and move the cursor past everything
     * read.
     *
     * **A folder read for the first time is not read from UID 0** (D11):
     * see `firstRead()`. What that leaves on the cursor — the retained
     * messages, named — is read here a batch at a time, after whatever
     * arrived above the cursor since, and within the same `BATCH_SIZE` per
     * pass: a first read of 5 000 messages spans a hundred passes, each as
     * bounded as any other.
     *
     * **One message at a time, and the cursor saved after each** (#1542).
     * A batch used to be fetched whole and the cursor saved at its end, so
     * a pass the host killed halfway — out of memory on one large message,
     * out of time — lost the whole batch and met the same message first
     * thing on the next pass, for ever. Now each message is weighed before
     * it is fetched (`readMessage()`), and a pass that dies has lost only
     * the message it died on.
     *
     * @param MessageConsumerInterface[] $consumers
     * @return array{seen: int, stored: int, unread: int, read: int, stopped: bool} the messages counted
     */
    private function readFolder(
        Mailbox $mailbox,
        IncomingMailboxClientInterface $client,
        string $folder,
        array $consumers,
        MessageDirection $direction,
        \DateTimeImmutable $now
    ): array {
        $folderState = $client->folderState($folder);
        $cursor = $this->mailboxRepository->findCursor($mailbox->id, $folder);
        if ($cursor->wasReset($folderState->uidValidity) || $cursor->isUnread()) {
            $cursor = $this->firstRead($mailbox, $client, $folder, $now);
        }

        $tally = ['seen' => 0, 'stored' => 0, 'unread' => 0, 'read' => 0, 'stopped' => false];
        $pass = new FolderPass($mailbox, $client, $folder, $consumers, $direction, $now);

        // New arrivals first, so a long first read never holds this week's
        // mail back — unless the last pass died on a retained message:
        // that one goes first, or new mail would replace its mark on every
        // pass and it would never be recognised as the message that kills
        // the pass (#1542).
        if (in_array($cursor->readAttemptUid, $cursor->pendingUids, true)) {
            $cursor = $this->readPending($pass, $cursor, $tally);
            $cursor = $this->readNewArrivals($pass, $cursor, $folderState->highestUid, $tally);
        } else {
            $cursor = $this->readNewArrivals($pass, $cursor, $folderState->highestUid, $tally);
            $cursor = $this->readPending($pass, $cursor, $tally);
        }

        $this->mailboxRepository->saveCursor($cursor);

        return $tally;
    }

    /**
     * What arrived above the cursor, oldest first, the cursor moving past
     * each — claimed or not, read or omitted, see the class docblock.
     * Skipped while a first read is pending and nothing is above the
     * cursor: a `*` range on an empty tail hands back the last message,
     * for nothing.
     *
     * @param array{seen: int, stored: int, unread: int, read: int, stopped: bool} $tally
     */
    private function readNewArrivals(
        FolderPass $pass,
        FolderCursor $cursor,
        int $highestUid,
        array &$tally
    ): FolderCursor {
        if ($tally['stopped'] || ($cursor->hasPending() && $highestUid <= $cursor->lastUid)) {
            return $cursor;
        }
        $budget = self::BATCH_SIZE - $tally['read'];
        if ($budget <= 0) {
            return $cursor;
        }

        $uids = $pass->client->uidsSince($pass->folder, $cursor->lastUid, $budget);
        $sizes = $uids === [] ? [] : $pass->client->messageSizes($pass->folder, $uids);
        foreach ($uids as $uid) {
            if (!$this->readMessage($pass, $cursor, $uid, $sizes[$uid] ?? null, false, $tally)) {
                break;
            }
            $cursor = $cursor->advancedTo($uid);
            $this->mailboxRepository->saveCursor($cursor);
        }

        return $cursor;
    }

    /**
     * The retained messages of a first read, by name, with what is left of
     * this pass's budget. Every UID asked for leaves the list, handed back
     * or not, so none is read twice and none blocks the rest. They are all
     * at or below the cursor: it does not move.
     *
     * @param array{seen: int, stored: int, unread: int, read: int, stopped: bool} $tally
     */
    private function readPending(FolderPass $pass, FolderCursor $cursor, array &$tally): FolderCursor
    {
        if ($tally['stopped']) {
            return $cursor;
        }
        $batch = $cursor->nextPending(self::BATCH_SIZE - $tally['read']);
        if ($batch === []) {
            return $cursor;
        }

        $sizes = $pass->client->messageSizes($pass->folder, $batch);
        foreach ($batch as $uid) {
            if (!$this->readMessage($pass, $cursor, $uid, $sizes[$uid] ?? null, true, $tally)) {
                break;
            }
            $cursor = $cursor->withoutPending([$uid]);
            $this->mailboxRepository->saveCursor($cursor);
        }

        return $cursor;
    }

    /**
     * Read and store one message, or step over it (#1542).
     *
     * Stepped over, with a journal line naming the box, the folder and the
     * UID — never its sender or subject (§8.6):
     *
     * - a message larger than the site's ceiling
     *   (`inbound_mail_max_message_mb`), by the size the server reports,
     *   before a byte of it is fetched — or whose size the server did not
     *   report, the ceiling then being unprovable;
     * - a message three passes in a row died reading
     *   (`FolderCursor::MAX_READ_ATTEMPTS`). The mark that counts them is
     *   saved before the fetch; whatever this method catches puts the
     *   cursor back as it was, so only a death — which no `catch` sees —
     *   leaves it behind.
     *
     * @param array{seen: int, stored: int, unread: int, read: int, stopped: bool} $tally
     * @return bool false when the folder stops here for this pass, the
     *         cursor short of $uid
     */
    private function readMessage(
        FolderPass $pass,
        FolderCursor $cursor,
        int $uid,
        ?int $size,
        bool $firstReadHistory,
        array &$tally
    ): bool {
        // One message at least per pass, so a slow server still advances.
        if ($this->readInPass > 0 && $this->outOfTime()) {
            $this->stoppedOnBudget = true;
            $tally['stopped'] = true;

            return false;
        }
        $tally['read']++;
        $this->readInPass++;
        $mailboxId = $pass->mailbox->id;

        if ($cursor->keepsDyingOn($uid)) {
            $this->journalMessageWarning(
                'inbound_message_skipped_after_failures',
                'Un message de la boîte n° ' . $mailboxId . ' a interrompu la relève '
                    . FolderCursor::MAX_READ_ATTEMPTS . ' fois de suite ; il est ignoré et la relève continue.',
                [
                    'mailbox_id' => $mailboxId,
                    'folder' => $pass->folder,
                    'uid' => $uid,
                    'attempts' => $cursor->readAttempts,
                ]
            );
            $tally['unread'] += (int) $this->keepUnread($pass, $uid, $size, UnreadReason::INTERRUPTED);

            return true;
        }

        if ($size === null) {
            // RFC 3501 makes every server answer RFC822.SIZE; one that does
            // not for this UID leaves the ceiling unprovable, and a body of
            // unknown size is never fetched (#1542).
            $this->journalMessageWarning(
                'inbound_message_size_unknown',
                'Le serveur n\'a pas donné la taille d\'un message de la boîte n° ' . $mailboxId
                    . ' ; il n\'est pas relevé et reste sur le serveur.',
                ['mailbox_id' => $mailboxId, 'folder' => $pass->folder, 'uid' => $uid]
            );
            $tally['unread'] += (int) $this->keepUnread($pass, $uid, null, UnreadReason::SIZE_UNKNOWN);

            return true;
        }

        $ceiling = $this->maxMessageBytes();
        // Whatever the setting says, not more than this process can parse
        // (issue #2102): past that the message would end the pass.
        $readable = MessageShapeGuard::largestReadableBytes();
        if ($size > min($ceiling, $readable)) {
            $this->journalMessageWarning(
                'inbound_message_too_large',
                $size > $ceiling
                    ? 'Un message de la boîte n° ' . $mailboxId . ' dépasse la taille maximale relevée ('
                        . self::megabytes($ceiling) . ' Mo) ; il n\'est pas relevé et reste sur le serveur.'
                    : 'Un message de la boîte n° ' . $mailboxId . ' est trop volumineux pour la mémoire de ce '
                        . 'serveur ; il n\'est pas relevé et reste sur le serveur.',
                ['mailbox_id' => $mailboxId, 'folder' => $pass->folder, 'uid' => $uid, 'size_bytes' => $size]
            );
            $tally['unread'] += (int) $this->keepUnread($pass, $uid, $size, UnreadReason::TOO_LARGE);

            return true;
        }

        $this->mailboxRepository->saveCursor($cursor->attempting($uid));
        try {
            foreach ($pass->client->fetchUids($pass->folder, [$uid]) as $message) {
                $tally['seen']++;
                if ($message->unreadReason !== null) {
                    $this->journalMessageWarning(
                        'inbound_message_too_complex',
                        'Un message de la boîte n° ' . $mailboxId . ' est trop complexe pour être lu sans risque ; '
                            . 'il n\'est pas relevé et reste sur le serveur.',
                        ['mailbox_id' => $mailboxId, 'folder' => $pass->folder, 'uid' => $uid, 'size_bytes' => $size]
                    );
                    $tally['unread'] += (int) $this->storeUnread($pass, $message, $size);
                    continue;
                }
                if ($this->storeAlone(
                    $pass->mailbox,
                    $pass->folder,
                    $message,
                    $pass->consumers,
                    $pass->client,
                    $pass->direction,
                    $pass->now,
                    $firstReadHistory
                )) {
                    $tally['stored']++;
                }
            }
        } catch (AttachmentsBeingWrittenElsewhere) {
            // Another pass is on this message (issue #1466): the cursor
            // stays short of it and the next pass reads it again, finished
            // or abandoned by then.
            $this->restoreCursor($cursor);
            $tally['stopped'] = true;

            return false;
        } catch (\Throwable $e) {
            // A failure this pass saw is not a death: it is reported as
            // the failure it is, and must not count towards skipping the
            // message for good.
            $this->restoreCursor($cursor);

            throw $e;
        }

        return true;
    }

    /**
     * A line in the box for a message this pass steps over (issue #2102).
     * Its header is read again on its own, bounded; when even that fails,
     * the journal line written before is what remains.
     *
     * @return bool whether the box shows a line it did not have
     */
    private function keepUnread(FolderPass $pass, int $uid, ?int $size, UnreadReason $reason): bool
    {
        if ($pass->direction !== MessageDirection::RECEIVED) {
            return false;
        }
        try {
            $message = $pass->client->fetchUnread($pass->folder, $uid, $reason);
        } catch (\Throwable $e) {
            error_log('ScoutMagic: inbound unread message header failed (' . $e::class . ').');

            return false;
        }

        return $message !== null && $this->storeUnread($pass, $message, $size);
    }

    /**
     * Sender, subject, date and size, and why the rest is not there. No
     * module is asked about it, and it is never kept under the Message-ID
     * its sender wrote: that would let it stand in the way of the message
     * that really carries it. Never stops the pass.
     *
     * The key holds the size and the reception date with the header block:
     * that block is cut to a bound, and two messages may share its start.
     *
     * @return bool whether a line was written
     */
    private function storeUnread(FolderPass $pass, FetchedMessage $message, ?int $size): bool
    {
        // Sent mail is stored only when a module files it (#720).
        if ($pass->direction !== MessageDirection::RECEIVED) {
            return false;
        }
        $identity = implode("\0", [$message->rawHeaders, (string) $size, $message->receivedAt?->format('U') ?? '']);
        $key = '<unread-message.' . hash('sha256', $identity) . '@scoutmagic.invalid>';
        try {
            if ($this->messageRepository->findIdByMessageId($pass->mailbox->id, $key) !== null) {
                return false;
            }
            $authentication = MailAuthenticationResults::senderAuthentication(
                $message->rawHeaders,
                $message->fromEmail
            );
            $this->messageRepository->create(
                mailboxId: $pass->mailbox->id,
                folder: $message->folder,
                uidValidity: 0,
                imapUid: $message->uid,
                messageId: $key,
                inReplyTo: null,
                subject: $message->subject,
                fromEmail: $message->fromEmail,
                fromName: $message->fromName,
                bodyText: '',
                bodyHtml: '',
                sentAt: $message->sentAt,
                senderVerified: $authentication === SenderAuthentication::Verified,
                receivedAt: self::receivedAt($message, $pass->now),
                senderAuthentication: $authentication,
                unreadReason: $message->unreadReason,
                sizeBytes: $size
            );

            return true;
        } catch (\Throwable $e) {
            if (self::isTransientDatabaseFailure($e)) {
                throw $e;
            }
            error_log('ScoutMagic: inbound unread message not kept (' . $e::class . ').');

            return false;
        }
    }

    /** Put back the cursor as it was before a read that failed, if the database lets us. */
    private function restoreCursor(FolderCursor $cursor): void
    {
        try {
            $this->mailboxRepository->saveCursor($cursor);
        } catch (\Throwable) {
            // The database is what failed: the mark stays, and counts one
            // pass too many at worst.
        }
    }

    /**
     * A warning about one message.
     *
     * @param array<string, int|string> $context the box, the folder, the UID — nothing the sender wrote
     */
    private function journalMessageWarning(string $event, string $message, array $context): void
    {
        try {
            $this->journal?->log('inbound_mail', $event, 'warning', $message, $context);
        } catch (\Throwable $journalError) {
            error_log('ScoutMagic: inbound message skip journal failed (' . $journalError::class . ').');
        }
    }

    /** The largest message a pass fetches, in bytes (#1542). */
    private function maxMessageBytes(): int
    {
        return ($this->maxMessageMb ?? self::DEFAULT_MAX_MESSAGE_MB) * 1024 * 1024;
    }

    private static function megabytes(int $bytes): int
    {
        return intdiv($bytes, 1024 * 1024);
    }

    /**
     * `store()`, for one message, never for the rest of the folder (#1433).
     *
     * A message the site cannot write down — a body the database refuses,
     * anything a module or the disk throws on its way in — used to leave
     * `readFolder()` before the cursor was saved: the next pass read the
     * same message, failed the same way, and nothing after it in the
     * folder was ever read again. Anybody can send the box such a message.
     * So the failure is journalled with what identifies the message on the
     * server — never its subject, its sender or the exception's text,
     * which may quote either (§8.6) — and the folder goes on: the cursor
     * moves past it like past any other.
     *
     * @param MessageConsumerInterface[] $consumers
     */
    private function storeAlone(
        Mailbox $mailbox,
        string $folder,
        FetchedMessage $message,
        array $consumers,
        IncomingMailboxClientInterface $client,
        MessageDirection $direction,
        \DateTimeImmutable $now,
        bool $firstReadHistory = false
    ): bool {
        try {
            return $this->store($mailbox, $message, $consumers, $client, $direction, $now, $firstReadHistory);
        } catch (AttachmentsBeingWrittenElsewhere $e) {
            throw $e;
        } catch (\Throwable $e) {
            // A database that is only busy or briefly gone fails the same
            // way for every message, and succeeds on the next pass: that
            // one stops the folder as before, the cursor unsaved, so the
            // message is read again rather than skipped for good.
            if (self::isTransientDatabaseFailure($e)) {
                throw $e;
            }
            try {
                $this->journal?->log(
                    'inbound_mail',
                    'inbound_message_store_failed',
                    'warning',
                    'Un message de la boîte n° ' . $mailbox->id
                        . ' n\'a pas pu être enregistré ou traité entièrement ; la relève continue.',
                    [
                        'mailbox_id' => $mailbox->id,
                        'folder' => $folder,
                        'uid' => $message->uid,
                        'error_class' => $e::class,
                    ]
                );
            } catch (\Throwable $journalError) {
                error_log('ScoutMagic: inbound message store journal failed (' . $journalError::class . ').');
            }

            return false;
        }
    }

    /**
     * Whether `$e` — or what it wraps — is the database server failing
     * rather than refusing this message: busy (a deadlock, SQLSTATE 40001;
     * a lock wait, 1205), unreachable (class 08, 2002, 2006, 2013), or
     * unable to write anything at all (a full disk, 1021; a storage engine
     * error, 1030; a full table, 1114; a privilege refused, 1142; a
     * read-only server, 1290). Such a failure is the server's, the same for
     * every message, and gone once it recovers or the operator frees space:
     * skipping past it would lose the mail it touched for good.
     */
    private static function isTransientDatabaseFailure(\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (!$cause instanceof \PDOException) {
                continue;
            }
            $sqlState = (string) ($cause->errorInfo[0] ?? $cause->getCode());
            $driverCode = (int) ($cause->errorInfo[1] ?? 0);
            if ($sqlState === '40001' || str_starts_with($sqlState, '08')
                || in_array($driverCode, self::SERVER_FAILURE_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first read of a folder — no cursor yet, a folder ticked later,
     * the sent folder read for the first time, or a UIDVALIDITY that
     * changed (D11).
     *
     * Only the last `FIRST_READ_MONTHS` months, and at most the
     * `FIRST_READ_LIMIT` most recent of those by the server's reception
     * date. A five-year-old box used to be read whole — tens of thousands of
     * messages fetched, parsed and stored for a unit that wanted this
     * year's bookings.
     *
     * The cursor starts at the folder's highest UID as the selection saw it,
     * carrying the retained UIDs as a list. Saved at once, before a message
     * is read: a pass that fails halfway resumes the same list rather than
     * choosing again, and nothing set aside is ever reached later, since it
     * is below a cursor that only moves up.
     */
    private function firstRead(
        Mailbox $mailbox,
        IncomingMailboxClientInterface $client,
        string $folder,
        \DateTimeImmutable $now
    ): FolderCursor {
        $selection = $client->firstReadSelection(
            $folder,
            $now->modify('-' . self::FIRST_READ_MONTHS . ' months'),
            self::FIRST_READ_LIMIT
        );

        // The UIDVALIDITY the selection's own EXAMINE saw: its UIDs belong
        // to that generation, whatever the folder state read a moment before.
        $cursor = new FolderCursor(
            $mailbox->id,
            $folder,
            $selection->uidValidity,
            $selection->highestUid,
            $selection->uids
        );
        $this->mailboxRepository->saveCursor($cursor);

        if ($selection->leftAside > 0) {
            $this->analysisJournal?->firstReadLimited(
                $mailbox->id,
                $folder,
                count($selection->uids),
                $selection->leftAside
            );
        }

        return $cursor;
    }

    /**
     * @param MessageConsumerInterface[] $consumers
     * @return MessageConsumerInterface[]
     */
    private static function outboundConsumers(array $consumers): array
    {
        return array_values(array_filter(
            $consumers,
            static fn(MessageConsumerInterface $consumer): bool => $consumer instanceof HandlesOutboundMail
        ));
    }

    /**
     * The folder to read as this box's sent mail: the one the operator
     * named, otherwise the one the server marks `\Sent` (RFC 6154). The
     * listing is asked for only when the operator named none — it is one
     * LIST, read-only like the rest (§7.5).
     */
    private function sentFolderOf(Mailbox $mailbox, IncomingMailboxClientInterface $client): ?string
    {
        return $mailbox->sentFolderAmong(
            $mailbox->sentFolder === null ? RemoteFolder::sentAmong($client->listFolders()) : null
        );
    }

    /**
     * Store the message, and offer it to the consumers this box lets look
     * at it.
     *
     * @param \Modules\InboundMail\Api\MessageConsumerInterface[] $consumers
     *   the ones this box is offered to (`Mailbox::isAnalysedBy()`)
     * @return bool whether anything was written
     */
    private function store(
        Mailbox $mailbox,
        FetchedMessage $message,
        array $consumers,
        IncomingMailboxClientInterface $client,
        MessageDirection $direction,
        \DateTimeImmutable $now,
        bool $firstReadHistory = false
    ): bool {
        $isSent = $direction === MessageDirection::SENT;
        $receivedAt = self::receivedAt($message, $now);
        // Decided here, once, from the header block the message arrived
        // with (issue #1121): that block is usually not kept, so nothing
        // downstream could decide it again. A message read in « Envoyés »
        // was sent by the box itself, and there is nobody to doubt.
        // The reading beside it says WHY (issue #1964) and decides nothing:
        // it is Verified exactly when senderVerified() is true.
        $senderAuthentication = $isSent
            ? SenderAuthentication::Verified
            : MailAuthenticationResults::senderAuthentication($message->rawHeaders, $message->fromEmail);
        $senderVerified = $senderAuthentication === SenderAuthentication::Verified;
        // Once per message: it is parsed each time (issue #2102).
        $sanitizedHtml = $this->sanitizer->sanitizeHtml($message->bodyHtml);
        $candidate = new CandidateMessage(
            mailboxId: $mailbox->id,
            subject: $message->subject,
            fromEmail: $message->fromEmail,
            fromName: $message->fromName,
            messageId: $message->messageId,
            inReplyTo: $message->inReplyTo,
            references: $message->references,
            toEmails: $message->toEmails,
            sentAt: $message->sentAt,
            // Sanitised before a consumer ever reads it: looking for a
            // reference in a body must not be where raw attacker HTML is
            // first handled (§8.58).
            bodyText: $this->sanitizer->sanitizeText($message->bodyText),
            bodyHtml: $sanitizedHtml,
            attachments: $this->candidateAttachments($message, $sanitizedHtml),
            rawHeaders: $message->rawHeaders,
            // What the operator said the box is for. A consumer
            // may read a signal more strongly on a box the unit declared
            // to be its own than on the unit's public address — and only
            // this says which it is.
            mailboxDedicatedTo: $mailbox->isDedicated() ? $mailbox->dedicatedTo : null,
            addressedTo: $this->replyAddresses?->resolve($message->toEmails),
            // Where it landed. Already read from the server and already
            // written to the row below; it simply never crossed to the
            // consumers, and for a seed mailbox that folder name IS the
            // measurement (roadmap IT-07).
            folder: $message->folder,
            direction: $direction,
            senderVerified: $senderVerified,
            receivedAt: $receivedAt
        );

        // EVERY consumer is asked, and every answer is applied. Under the
        // old first-claim-wins rule the second module to recognise a
        // message was never even asked, so an email that is both a
        // booking's correspondence and an invoice could only ever be one
        // of the two.
        //
        // And the message is stored WHATEVER they answer — including
        // nothing at all. That is the reversal this module went through:
        // see the class docblock.
        // …and only the consumers this box is offered to. Narrowing the
        // question rather than filtering the answers is the difference
        // between a setting and a suggestion: a module never sees a
        // message it may not analyse, so it cannot act on one by accident.
        $results = $this->consumerRegistry->analyzeAll($candidate, $consumers);

        // **And the payload pass, for the machine feeds** (roadmap IT-06).
        // A consumer that declared mime types it wants the BYTES of gets
        // them here — bounded by its own ceiling, never stored, and never
        // run through `AttachmentPolicy`'s document allowlist, which
        // answers a different question. See `Api\PayloadConsumerInterface`.
        //
        // Merged after the arrival answers rather than before: a consumer
        // reading a machine report claims no business object and answers
        // `nothing()` from `analyze()`, so in practice the two never
        // collide. Were one ever to answer from both, the payload pass is
        // the later and better informed of the two.
        $results = array_merge(
            $results,
            // The guard is on the OUTSIDE so `payloadsOf()` is not even
            // called when nothing has declared the payload contract: it
            // sniffs a mime type per attachment, and on the ordinary
            // installation — inbound mail on, no payload consumer — that
            // is work done on every synced message for a list nobody
            // takes.
            // Never for sent mail: the machine feeds are reports a
            // provider sends TO the unit.
            !$isSent && $this->consumerRegistry->wantsPayloads($consumers)
                ? $this->consumerRegistry->analyzeAllPayloads(
                    $candidate,
                    $this->payloadsOf($message, $sanitizedHtml),
                    $consumers
                )
                : []
        );

        // The message may already be in this box — after a UIDVALIDITY
        // reset made the folder be re-read, or because it arrived in two
        // watched folders. The message is written once; only the
        // associations may be new, and applying them is idempotent.
        $storageMessageId = self::storageMessageId($message);
        $existingId = $this->messageRepository->findIdByMessageId($mailbox->id, $storageMessageId);

        // A Message-ID is written by the sender, so it names no message on
        // its own (issue #1912): applied to the row it collided with, a
        // stranger's analysis filed somebody else's mail on their own
        // booking. A different message is kept apart, never merged.
        $contentIdentity = self::contentIdentity($message);
        $reusesMessageId = $existingId !== null
            && !$this->isSameMessage($existingId, $contentIdentity, $candidate);
        if ($reusesMessageId) {
            $storageMessageId = self::contentMessageId($message);
            $existingId = $this->messageRepository->findIdByMessageId($mailbox->id, $storageMessageId);
        }

        // A message whose attachments a stopped pass never finished (issue
        // #1466). Taken on only if no live pass is on it: the scheduled
        // relève and « Relever le courrier maintenant » can read the same
        // box at once, and the second must not write the first one's files
        // again. A claim that does not go through is that other pass at
        // work — or one that finished an instant ago, which the next pass
        // finds complete — and the message is left to be read again.
        //
        // Before the prune, not after (#1466 review): a message deleted from
        // the server while another pass held its claim could never be read
        // again to take it, and its mark would stay up for good.
        $resuming = $existingId !== null && $this->messageRepository->attachmentsPending($existingId);

        // A sent copy nobody files, of a message the box also received and
        // left pending (#1466 review): those attachments are the received
        // copy's, which the inbox read finishes. This copy neither claims
        // nor gives them up — it is not stored, as any unfiled sent copy.
        if ($resuming && $isSent && !self::filesSomething($results)
            && $this->messageRepository->directionOf($existingId) !== MessageDirection::SENT
        ) {
            return false;
        }

        $resumesSpent = $resuming
            && $this->messageRepository->attachmentResumeAttempts($existingId) >= self::MAX_ATTACHMENT_RESUMES;
        if ($resumesSpent) {
            $this->abandonAttachmentsAfterResumes($existingId, $mailbox->id, $now);
        } elseif ($resuming && !$this->claimAttachments($existingId, $now)) {
            throw new AttachmentsBeingWrittenElsewhere();
        }

        // **The second lock on deletion** (roadmap IT-07), and it is held
        // here rather than in the client because this is the only place
        // that knows WHO claimed the message.
        //
        // Both halves must be present: the consumer has to have declared
        // `Api\PruningConsumerInterface` and said yes about this very
        // message, and the client has to implement
        // `Client\PruningMailboxClientInterface`. Neither alone removes
        // anything, which is what keeps the reading contract's promise —
        // « no vocabulary for touching somebody's mail » — true for every
        // consumer but the one that asked.
        //
        // **And what bounds it is the box's purpose**, not a claim. A
        // consumer is only ever offered messages from the boxes it
        // analyses, so « what may I delete » has the same answer as « what
        // may I read ». Requiring a CLAIM instead would
        // have made this inert: a seed consumer claims nothing on purpose,
        // since a claim means an association and an association would keep
        // a full copy of every mailing, one per seed box.
        //
        // After the analysis and never before: a message dropped before
        // its verdict was written is a measurement lost with no way to
        // take it again.
        // **A pruned message is never written down either**, and that is
        // not an optimisation.
        //
        // `store()` keeps the body unless a CLAIMANT asks otherwise
        // (`anyWants($claimants, …, default: true)` answers the default on
        // an empty list), and a seed consumer claims nothing on purpose —
        // so the full mailing, attachments included, would land in
        // `inbound_messages` on every seed copy and sit there until the
        // ordinary retention purge, long after the remote copy was
        // deleted. That flatly contradicts what the privacy notice this
        // iteration wrote promises: « ne conservant ensuite que ce
        // constat — un nom de fournisseur, un dossier, une date ».
        //
        // Returning here is also the only coherent reading of the prune:
        // the message is gone from the mailbox, so a stored row would
        // point at nothing, could never be re-read, and would only ever
        // be a copy of a mailing the unit already has.
        if (!$isSent && $this->pruneIfAsked($client, $message, $candidate, $consumers)) {
            $this->releaseStrandedAttachments($resuming ? $existingId : null);

            return false;
        }

        // **Sent mail is stored only when a consumer files it** (#720) —
        // the reverse of received mail, kept whatever the analysis said.
        // The unit's sent mail is the unit's business; only what concerns
        // one of a module's objects has any reason to be on this site.
        if ($isSent && !self::filesSomething($results)) {
            $this->releaseStrandedAttachments($resuming ? $existingId : null);

            return false;
        }

        // The attachments not yet recorded are written now, whichever copy
        // of it is being read again.
        if ($resuming) {
            if (!$resumesSpent) {
                $this->resumeAttachments(
                    $message,
                    $existingId,
                    $mailbox->id,
                    $candidate->bodyHtml,
                    !$isSent && !$firstReadHistory,
                    $now,
                    $results
                );
            }

            // Its associations are written only once its attachments are
            // (below), so the stopped pass left none: they are made now and
            // each consumer's `onLinked()` files the attachments it reads.
            // The received copy goes on to the re-read path, which does that;
            // a sent copy, which stops there, does it here.
            if ($isSent) {
                $this->notifyApplied($existingId, $this->applier->applyAndReport($existingId, $results));

                return false;
            }
        }

        // A message the unit sent to its own box is in both folders under
        // one Message-ID. It is kept once, as the box received it: the
        // received copy is the one every consumer was asked about, and a
        // second reading from the other side would only re-file it.
        if ($existingId !== null && $isSent) {
            return false;
        }

        if ($existingId !== null) {
            // The other order of the same case: the sent copy was filed
            // first (the inbox read later, or past its cursor). The one row
            // becomes what the box received, as if read in this order.
            $this->messageRepository->markReceived($existingId, $senderVerified, $senderAuthentication);
            $this->notifyApplied($existingId, $this->applier->applyAndReport($existingId, $results));

            // Nothing was *stored*: the message was already here, and its
            // attachments with it. Nothing is journalled either — this is a
            // re-read of a message whose analysis was already recorded, and
            // a UIDVALIDITY reset would otherwise re-log a whole folder.
            return false;
        }

        // What the consumers that CLAIMED this message want kept of it
        // (roadmap IT-22). Nobody claimed it, or nobody expressed a
        // preference: exactly the behaviour that has always been —  body
        // stored, headers not.
        $claimants = array_values(array_filter(
            $consumers,
            static fn(MessageConsumerInterface $consumer): bool
                => isset($results[$consumer->consumerId()])
        ));
        $keepBody = self::anyWants($claimants, static fn(MessageRetentionPreference $p): bool => $p->wantsBody(), true);
        $keepHeaders = self::anyWants(
            $claimants,
            static fn(MessageRetentionPreference $p): bool => $p->wantsRawHeaders(),
            false
        );

        $storedId = $this->messageRepository->create(
            mailboxId: $mailbox->id,
            folder: $message->folder,
            uidValidity: 0,
            imapUid: $message->uid,
            messageId: $storageMessageId,
            inReplyTo: $message->inReplyTo,
            subject: $message->subject,
            fromEmail: $message->fromEmail,
            fromName: $message->fromName,
            // Empty strings rather than nulls: the columns are NOT NULL,
            // and loosening a constraint for every message to record one
            // consumer's frugality would be the wrong trade.
            bodyText: $keepBody ? $candidate->bodyText : '',
            bodyHtml: $keepBody ? $candidate->bodyHtml : '',
            sentAt: $message->sentAt,
            receivedAt: $receivedAt,
            toEmails: $message->toEmails,
            isBulk: $message->isBulk,
            rawHeaders: $keepHeaders ? $message->rawHeaders : null,
            direction: $direction,
            senderVerified: $senderVerified,
            // Until every attachment is recorded (issue #1466): a pass
            // stopped before that leaves the flag up for the next one.
            attachmentsPending: $this->writesAttachmentsOf($message),
            claimedAt: $this->claimTime($now),
            senderAuthentication: $senderAuthentication,
            contentIdentity: $contentIdentity
        );

        // Asked of what arrived: a sender can write the notice themselves.
        if ($keepBody && $candidate->bodyHtml !== '' && $this->sanitizer->keepsOnlyText($message->bodyHtml)) {
            $this->journalMessageWarning(
                'inbound_message_html_simplified',
                'Un message de la boîte n° ' . $mailbox->id
                    . ' était trop complexe pour être mis en forme ; seul son texte a été conservé.',
                [
                    'mailbox_id' => $mailbox->id,
                    'folder' => $message->folder,
                    'uid' => $message->uid,
                    'message_id' => $storedId,
                ]
            );
        }

        if ($reusesMessageId) {
            $this->journalMessageWarning(
                'inbound_message_id_reused',
                'Un message a repris l\'identifiant d\'un autre message de la boîte n° ' . $mailbox->id
                    . ' : conservé à part.',
                ['mailbox_id' => $mailbox->id, 'message_id' => $storedId]
            );
        }

        // One line per message, whatever came of it — « personne ne l'a
        // reconnu » included, which is the answer a unit most often needs
        // and the one that was hardest to get. Never the subject, never the
        // sender: an internal id and what each module answered (§8.6).
        try {
            $this->analysisJournal?->analysed(
                $storedId,
                $mailbox->id,
                array_map(
                    static fn(MessageConsumerInterface $consumer): string => $consumer->consumerId(),
                    $consumers
                ),
                $results,
                AnalysisJournal::PASS_ARRIVAL
            );
        } catch (\Throwable) {
            // A journal that fails must not fail the message: from here on
            // a failure would leave it without its associations (#1466).
        }

        // Attachments before the associations and their callbacks,
        // deliberately: a consumer's `onLinked()` is where it turns them
        // into documents of its own, and it reads them off the stored
        // message. And a pass stopped before the last attachment must leave
        // no association behind (issue #1466): `applyAndReport()` reports
        // only the links it creates, so links already there would never be
        // called back once the resumed attachments are in.
        try {
            $this->storeAttachments(
                $message,
                $storedId,
                $mailbox->id,
                $candidate->bodyHtml,
                // Mail the box sent is the unit's own, and a first read's
                // retained messages are its history (issue #1534): neither
                // is held to the intake budget.
                !$isSent && !$firstReadHistory,
                $now
            );
        } catch (\Throwable $e) {
            $this->settleAfterAttachmentFailure($e, $storedId, $results);
        }
        if ($this->writesAttachmentsOf($message)) {
            $this->messageRepository->markAttachmentsStored($storedId);
        }

        $this->notifyApplied($storedId, $this->applier->applyAndReport($storedId, $results));

        return true;
    }

    /**
     * When the message reached the mail server (issue #1534) — the date
     * retention, the quota and the listing go by, where `sentAt` is only
     * what the sender wrote.
     *
     * The server's `INTERNALDATE` when it gave one, so a first read of a
     * box holding two years of mail keeps each message's real age, the way
     * the window of that first read already does. Never later than this
     * pass: a server clock ahead of ours, or a message the box's owner
     * APPENDed with a date of their choosing, must not buy a message years
     * of retention either. No date from the server: this pass's own clock.
     */
    private static function receivedAt(FetchedMessage $message, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $received = $message->receivedAt;

        return $received === null || $received > $now ? $now : $received;
    }

    /**
     * Whether any consumer associated the message with one of its objects.
     *
     * @param array<string, \Modules\InboundMail\Api\AnalysisResult> $results
     */
    private static function filesSomething(array $results): bool
    {
        foreach ($results as $result) {
            if ($result->links !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any of these consumers wants $want kept, each one that
     * declares nothing answering $default.
     *
     * **The wider answer wins**, deliberately, and per consumer rather
     * than per set: one module's frugality must not delete what another
     * needs off the same message, and a module that never declared
     * anything must keep behaving as it always did even when it shares a
     * message with one that did. A message nobody claimed takes the
     * default outright.
     *
     * @param MessageConsumerInterface[] $consumers
     * @param callable(MessageRetentionPreference): bool $want
     */
    private static function anyWants(array $consumers, callable $want, bool $default): bool
    {
        if ($consumers === []) {
            return $default;
        }

        foreach ($consumers as $consumer) {
            $answer = $consumer instanceof MessageRetentionPreference ? $want($consumer) : $default;
            if ($answer) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tell each consumer about the associations and propositions that were
     * actually created.
     */
    private function notifyApplied(int $messageId, AppliedAnalysis $applied): void
    {
        // One owner for the callback, shared with the deferred pass — see
        // Service\LinkedMessageNotifier, which exists because only this
        // pass was doing it.
        (new LinkedMessageNotifier(
            $this->messageRepository,
            $this->consumerRegistry,
            $this->analysisJournal
        ))->notify($messageId, $applied->links, $applied->candidates);
    }

    /**
     * A message this pass does not store, but an earlier one did and left
     * with attachments pending (issue #1466): its verdict changed in
     * between — pruned now, or a sent copy nobody files any more. The
     * resumption is never reached for it, so without this its mark would
     * stay up for good and keep it out of the deferred analysis. The
     * attachments not written are given up, as for a failure; `store()`
     * already holds the claim on it.
     */
    private function releaseStrandedAttachments(?int $claimedId): void
    {
        if ($claimedId !== null) {
            $this->messageRepository->markAttachmentsStored($claimedId);
        }
    }

    /**
     * Gives up the attachments of a message that has been resumed as often
     * as it may (#1466 review), unless a live pass is still on its last try.
     */
    private function abandonAttachmentsAfterResumes(int $messageId, int $mailboxId, \DateTimeImmutable $now): void
    {
        $staleBefore = $this->claimTime($now)->modify('-' . self::ATTACHMENT_CLAIM_TTL_SECONDS . ' seconds');
        if (!$this->messageRepository->abandonAttachments($messageId, $staleBefore)) {
            throw new AttachmentsBeingWrittenElsewhere();
        }
        try {
            $this->journal?->log(
                'inbound_mail',
                'inbound_attachments_abandoned',
                'warning',
                'Pièces jointes du message n° ' . $messageId . ' abandonnées après '
                    . self::MAX_ATTACHMENT_RESUMES . ' relèves interrompues sur elles.',
                ['message_id' => $messageId, 'mailbox_id' => $mailboxId, 'attempts' => self::MAX_ATTACHMENT_RESUMES]
            );
        } catch (\Throwable) {
            // A journal that fails must not fail the synchronisation.
        }
    }

    /** Takes the claim on a message's pending attachments, unless a live pass holds it. */
    private function claimAttachments(int $messageId, \DateTimeImmutable $now): bool
    {
        $at = $this->claimTime($now);

        return $this->messageRepository->claimAttachmentResume(
            $messageId,
            $at,
            $at->modify('-' . self::ATTACHMENT_CLAIM_TTL_SECONDS . ' seconds')
        );
    }

    /**
     * The pass's clock moved on by the time it has run: a claim is dated
     * when it is taken, not when the pass started (#1466 review).
     */
    private function claimTime(\DateTimeImmutable $now): \DateTimeImmutable
    {
        if ($this->passStartedNs === null) {
            return $now;
        }
        $elapsed = intdiv(hrtime(true) - $this->passStartedNs, 1_000_000_000);

        return $elapsed > 0 ? $now->modify('+' . $elapsed . ' seconds') : $now;
    }

    /**
     * Something failed while this message's attachments were written, and
     * it is not a failing database server (issue #1466). `storeAlone()`
     * will journal it and skip the message for good — the cursor moves on,
     * so no pass resumes it. Left as it is, it would stay pending, without
     * its associations and out of the deferred analysis: lost in its own
     * way. So the attachments not written are given up, its associations
     * made and called back, and the failure goes on to be journalled. A
     * failing database server stops the folder instead, the message read
     * again and resumed.
     *
     * @param array<string, \Modules\InboundMail\Api\AnalysisResult> $results
     */
    private function settleAfterAttachmentFailure(\Throwable $e, int $messageId, array $results): never
    {
        if (self::isTransientDatabaseFailure($e)) {
            throw $e;
        }

        try {
            $this->messageRepository->markAttachmentsStored($messageId);
            $this->notifyApplied($messageId, $this->applier->applyAndReport($messageId, $results));
        } catch (\Throwable $settling) {
            error_log('ScoutMagic: inbound message settling failed (' . $settling::class . ').');
        }

        throw $e;
    }

    /**
     * Whether `store()` writes this message's attachments at all — the
     * condition the pending flag is raised and cleared under (issue #1466).
     */
    private function writesAttachmentsOf(FetchedMessage $message): bool
    {
        return $this->uploadHandler !== null && $message->attachments !== [];
    }

    /**
     * The key a message is stored and found again under: its Message-ID,
     * or, for a message that carries none, one derived from what it is.
     *
     * Every message without a Message-ID used to be stored under the same
     * empty one (issue #1466). The box's unique key on it then kept the
     * first such message and refused every later one — each journalled as
     * `inbound_message_store_failed` and skipped — and a pass stopped
     * between such a message and its attachments could never find it
     * again to finish them. Derived from the sender, the subject and the
     * content — never from the folder, the UID or the header block, whose
     * `Received:` lines differ between the copy in the inbox and the one in
     * « Envoyés », and never from the date either: a missing or unreadable
     * `Date:` is read as the moment of reading, so it would give the same
     * message a new key on every pass. The same message read again, after a
     * stopped pass, a UIDVALIDITY reset or from another folder, has the same
     * key. `.invalid` (RFC 2606) can name no real host.
     */
    private static function storageMessageId(FetchedMessage $message): string
    {
        return $message->messageId !== '' ? $message->messageId : self::contentMessageId($message);
    }

    /**
     * The key of what a message is, for one that carries no Message-ID, or
     * one that repeats the Message-ID of another (issue #1912).
     */
    private static function contentMessageId(FetchedMessage $message): string
    {
        $attachmentHashes = array_map(
            static fn(FetchedAttachment $attachment): string => $attachment->contentHash(),
            $message->attachments
        );

        // Unchanged for a message without a Message-ID: the rows already
        // stored under this key must be found again.
        $content = ($message->messageId === '' ? '' : $message->messageId . "\0") . implode("\0", [
            $message->fromEmail,
            $message->subject,
            hash('sha256', $message->bodyText),
            hash('sha256', $message->bodyHtml),
            implode(',', $attachmentHashes),
        ]);

        $prefix = $message->messageId === '' ? 'no-message-id.' : 'reused-message-id.';

        return '<' . $prefix . hash('sha256', $content) . '@scoutmagic.invalid>';
    }

    /**
     * What a message says, as it arrived: sender, subject, both bodies and
     * attachments, spacing ignored — the copy in « Envoyés » and the one
     * received do not always break their lines alike. Stored as a keyed
     * fingerprint (`InboundMessageRepository::matchesContent()`). Never its
     * `Date:`, which proves nothing.
     */
    private static function contentIdentity(FetchedMessage $message): string
    {
        $attachmentHashes = array_map(
            static fn(FetchedAttachment $attachment): string => $attachment->contentHash(),
            $message->attachments
        );
        $parts = [
            mb_strtolower($message->fromEmail),
            self::spaced($message->subject),
            self::spaced($message->bodyText),
            self::spaced($message->bodyHtml),
            implode(',', $attachmentHashes),
        ];

        return implode("\0", $parts);
    }

    private static function spaced(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * Whether the message being read is the one already stored under its
     * Message-ID (issue #1912). A row stored before the fingerprint existed
     * is compared on its sender, subject and body; one that kept no body
     * proves nothing, so the message read is taken as another one — kept
     * twice at worst, never merged.
     */
    private function isSameMessage(int $existingId, string $contentIdentity, CandidateMessage $candidate): bool
    {
        $matches = $this->messageRepository->matchesContent($existingId, $contentIdentity);
        if ($matches !== null) {
            return $matches;
        }

        $stored = $this->messageRepository->findAnyForAnalysis($existingId);

        return $stored !== null
            && ($stored->bodyText !== '' || $stored->bodyHtml !== '')
            && mb_strtolower($stored->fromEmail) === mb_strtolower($candidate->fromEmail)
            && self::spaced($stored->subject) === self::spaced($candidate->subject)
            && self::spaced($stored->bodyText) === self::spaced($candidate->bodyText)
            && self::spaced($stored->bodyHtml) === self::spaced($candidate->bodyHtml);
    }

    /**
     * The attachments a stopped pass left unwritten (issue #1466), then the
     * flag down, and one journal line saying what the resumption did. Never
     * a file name or a subject (§8.6).
     *
     * @param array<string, \Modules\InboundMail\Api\AnalysisResult> $results what the consumers
     *   answered, applied if the resumption itself fails
     */
    private function resumeAttachments(
        FetchedMessage $message,
        int $messageId,
        int $mailboxId,
        string $sanitizedHtml,
        bool $heldToIntakeBudget,
        \DateTimeImmutable $now,
        array $results
    ): void {
        try {
            $counts = $this->storeAttachments(
                $message,
                $messageId,
                $mailboxId,
                $sanitizedHtml,
                $heldToIntakeBudget,
                $now,
                $this->messageRepository->recordedAttachmentHashes($messageId)
            );
        } catch (\Throwable $e) {
            $this->settleAfterAttachmentFailure($e, $messageId, $results);
        }
        $this->messageRepository->markAttachmentsStored($messageId);

        try {
            $this->journal?->log(
                'inbound_mail',
                'inbound_attachments_resumed',
                'warning',
                'Pièces jointes du message n° ' . $messageId . ' reprises après une relève interrompue : '
                    . $counts['stored'] . ' enregistrée(s), ' . $counts['omitted'] . ' non conservée(s).',
                [
                    'message_id' => $messageId,
                    'mailbox_id' => $mailboxId,
                    'stored' => $counts['stored'],
                    'omitted' => $counts['omitted'],
                ]
            );
        } catch (\Throwable) {
            // A journal that fails must not fail the synchronisation.
        }
    }

    /**
     * @param list<string> $alreadyRecorded content hashes already recorded
     *   for this message, once per row — skipped, one occurrence each, by
     *   a pass resuming what a stopped one began (issue #1466)
     * @return array{stored: int, omitted: int} what this call recorded
     */
    private function storeAttachments(
        FetchedMessage $message,
        int $messageId,
        int $mailboxId,
        string $sanitizedHtml,
        bool $heldToIntakeBudget,
        \DateTimeImmutable $now,
        array $alreadyRecorded = []
    ): array {
        $counts = ['stored' => 0, 'omitted' => 0];
        $converted = 0;
        $imagesUntil = null;
        if ($this->uploadHandler === null || $message->attachments === []) {
            return $counts;
        }
        $remaining = array_count_values($alreadyRecorded);

        foreach ($message->attachments as $attachment) {
            // A signature logo or a spacer: dropped, and never mentioned.
            // Recording « logo.png n'a pas été conservé » on every message
            // from every organisation with an email footer would bury the
            // one omission that matters under a hundred that never did.
            if ($this->attachmentPolicy->isDecoration($attachment, $sanitizedHtml)) {
                continue;
            }

            $hash = $attachment->contentHash();
            if (($remaining[$hash] ?? 0) > 0) {
                $remaining[$hash]--;
                continue;
            }
            $mimeType = (string) $this->attachmentPolicy->detectMimeType($attachment->bytes);

            $omission = $this->attachmentPolicy->omissionFor($attachment);
            if ($omission !== null) {
                $counts['omitted']++;
                $this->recordOmission($messageId, $attachment, $mimeType, $hash, $omission);
                continue;
            }

            // The same bytes already stored in this box: record the second
            // reference to the one file rather than writing it twice
            // (§7.8). Per mailbox, since the business reference is no
            // longer what a message is stored under. Costs no disk, so it
            // is checked BEFORE the quota.
            $existing = $this->messageRepository->findStoredAttachmentByHash($mailboxId, $hash);
            if ($existing !== null) {
                $this->messageRepository->addAttachment(
                    $messageId,
                    $existing['file_id'],
                    self::storedFilename($attachment->filename, $existing['mime_type']),
                    $existing['mime_type'],
                    $existing['size_bytes'],
                    $hash
                );
                $counts['stored']++;
                continue;
            }

            if (str_starts_with($mimeType, 'image/')) {
                $imagesUntil ??= hrtime(true) + $this->imageBudgetSeconds * 1_000_000_000;
                if ($converted++ >= self::MAX_CONVERTED_IMAGES || hrtime(true) >= $imagesUntil) {
                    $counts['omitted']++;
                    $this->recordOmission(
                        $messageId,
                        $attachment,
                        $mimeType,
                        $hash,
                        AttachmentOmission::TOO_MANY_IMAGES
                    );
                    continue;
                }
            }

            try {
                $prepared = $this->prepareAttachment($attachment, $mimeType);
            } catch (PhotoNormalizationException) {
                $counts['omitted']++;
                $this->recordOmission($messageId, $attachment, $mimeType, $hash, AttachmentOmission::IMAGE_UNREADABLE);
                continue;
            }

            // The intake budget first (issue #1534): a sender, or a flood
            // spread over many senders, past the day's bytes has its
            // attachments omitted — and never reaches the quota below,
            // whose purge would delete the unit's existing mail to make
            // room for it. Every new arrival is held to it, however old
            // its reception date: a pass running behind must not let a
            // flood through because it reads it a day late.
            if ($heldToIntakeBudget && $this->quotaService !== null && !$this->quotaService->withinIntakeBudget(
                $mailboxId,
                $message->fromEmail,
                strlen($prepared['bytes']),
                $now
            )) {
                $counts['omitted']++;
                $this->recordOmission($messageId, $attachment, $mimeType, $hash, AttachmentOmission::INTAKE_BUDGET);
                $this->intakeBudgetRefusals[$mailboxId] = ($this->intakeBudgetRefusals[$mailboxId] ?? 0) + 1;
                continue;
            }

            // The ceiling, checked before the write rather than after
            // (D5). The message stays whole; only these bytes are refused.
            // The purge it calls for runs once, at the end of the pass
            // (issue #1534): once per refusal, one message carrying twenty
            // files used to purge a thousand.
            if ($this->quotaService !== null && !$this->quotaService->accepts(strlen($prepared['bytes']))) {
                $counts['omitted']++;
                $this->recordOmission(
                    $messageId,
                    $attachment,
                    $mimeType,
                    $hash,
                    AttachmentOmission::QUOTA_EXCEEDED
                );
                $this->overQuota = true;
                continue;
            }

            $fileId = $this->writeAttachment($prepared['bytes'], $prepared['filename'], $messageId, $mailboxId);
            if ($fileId === null) {
                $counts['omitted']++;
                $this->recordOmission($messageId, $attachment, $mimeType, $hash, AttachmentOmission::STORAGE_ERROR);
                continue;
            }

            $this->messageRepository->addAttachment(
                $messageId,
                $fileId,
                $prepared['filename'],
                $prepared['mime_type'],
                strlen($prepared['bytes']),
                $hash,
                // Charged to the intake budget at this pass's clock, for a
                // new arrival only (issue #1534).
                $heldToIntakeBudget ? $now : null
            );
            $counts['stored']++;
        }

        return $counts;
    }

    /**
     * @return array{bytes: string, filename: string, mime_type: string}
     * @throws PhotoNormalizationException
     */
    private function prepareAttachment(FetchedAttachment $attachment, string $mimeType): array
    {
        $bytes = $attachment->bytes;
        $filename = $attachment->filename;
        if (str_starts_with($mimeType, 'image/')) {
            $normalizer = $this->photoNormalizer ??= PhotoNormalizer::forThisServer();
            $bytes = $normalizer->normalize($bytes);
            $mimeType = 'image/jpeg';
            $filename = self::storedFilename($filename, $mimeType);
        }

        return ['bytes' => $bytes, 'filename' => $filename, 'mime_type' => $mimeType];
    }

    private static function storedFilename(string $filename, string $mimeType): string
    {
        if ($mimeType !== 'image/jpeg') {
            return $filename;
        }

        $stem = pathinfo(str_replace('\\', '/', $filename), PATHINFO_FILENAME);
        return ($stem !== '' ? $stem : 'photo') . '.jpg';
    }

    /**
     * The attachment metadata a consumer decides on — names, sniffed
     * types, sizes, and no bytes (`Api\CandidateAttachment`).
     *
     * Decorations are left out: a signature logo is not an attachment,
     * and a consumer whose signal is « il y a une pièce jointe » would
     * otherwise fire on every message from every organisation with an
     * email footer. What is NOT left out is a file that will be refused —
     * too large, wrong type — because the consumer is deciding about the
     * message, and « on m'a envoyé une facture de 40 Mo » is still a
     * message about an invoice.
     *
     * @return CandidateAttachment[]
     */
    private function candidateAttachments(FetchedMessage $message, string $sanitizedHtml): array
    {
        $attachments = [];
        foreach ($message->attachments as $attachment) {
            if ($this->attachmentPolicy->isDecoration($attachment, $sanitizedHtml)) {
                continue;
            }

            $attachments[] = new CandidateAttachment(
                $attachment->filename,
                (string) $this->attachmentPolicy->detectMimeType($attachment->bytes),
                $attachment->sizeBytes()
            );
        }

        return $attachments;
    }

    /**
     * Remove the message from the box, if a consumer that claimed it asked
     * for that and the client can do it (roadmap IT-07).
     *
     * **A consumer may only ever be asked about a box it analyses.**
     * That is the containment, and it is the purpose rule doing it
     * rather than a second rule: this method is reached with the
     * consumers of THIS mailbox, so « what may I delete » has the same
     * answer as « what may I read ». A seed box is a box like any other,
     * and a consumer that answers no — which is every consumer but one —
     * leaves a human reply landing in one exactly where it is.
     *
     * A client that cannot prune is not an error. Most cannot, on purpose:
     * `FakeMailboxClient` does not, and neither will any future client
     * that has no business writing. Silence here is the feature.
     *
     * @param list<MessageConsumerInterface> $consumers
     *
     * @return bool whether the message was removed, so the caller knows
     *              not to write down a message that no longer exists
     */
    private function pruneIfAsked(
        IncomingMailboxClientInterface $client,
        FetchedMessage $message,
        CandidateMessage $candidate,
        array $consumers
    ): bool {
        if (!$client instanceof PruningMailboxClientInterface) {
            return false;
        }

        foreach ($consumers as $consumer) {
            if (!$consumer instanceof PruningConsumerInterface) {
                continue;
            }

            try {
                if (!$consumer->shouldPruneAfterAnalysis($candidate)) {
                    continue;
                }

                // **Only a delete that actually succeeded says so.** The
                // caller skips storing on a true, so answering yes for a
                // delete the server refused would lose the message from
                // both places at once.
                $removed = $client->deleteMessage($message->folder, $message->uid);
            } catch (\Throwable) {
                // Housekeeping never costs the sync its mail.
                $removed = false;
            }

            // One consumer's yes is enough, and asking the rest about a
            // message that is gone would be asking about nothing.
            return $removed;
        }

        return false;
    }

    /**
     * Every attachment of this message as a payload — bytes included, type
     * sniffed from those bytes (roadmap IT-06).
     *
     * **Built once for all consumers and filtered per consumer inside the
     * registry.** The bytes are already in memory, held by the fetched
     * message: this copies none of them and keeps none afterwards.
     *
     * Decorations are left out for the same reason they are left out of
     * the candidate attachments — a signature logo is something the
     * sender's mail client added, not something anybody attached.
     *
     * @return list<MessagePayload>
     */
    private function payloadsOf(FetchedMessage $message, string $sanitizedHtml): array
    {
        if ($message->attachments === []) {
            return [];
        }

        $payloads = [];
        foreach ($message->attachments as $attachment) {
            if ($this->attachmentPolicy->isDecoration($attachment, $sanitizedHtml)) {
                continue;
            }

            $payloads[] = new MessagePayload(
                $attachment->filename,
                (string) $this->attachmentPolicy->detectMimeType($attachment->bytes),
                $attachment->bytes
            );
        }

        return $payloads;
    }

    private function recordOmission(
        int $messageId,
        FetchedAttachment $attachment,
        string $mimeType,
        string $hash,
        AttachmentOmission $reason
    ): void {
        $this->messageRepository->addOmittedAttachment(
            $messageId,
            $attachment->filename,
            $mimeType,
            $attachment->sizeBytes(),
            $hash,
            $reason->value
        );
    }

    /**
     * Free what can be freed, and tell the superadmin — once a day at most.
     *
     * Once per pass, and only after a pass that refused a write for the
     * quota (issue #1534): `syncAll()` calls it after every box, a
     * `syncMailbox()` called on its own after its box.
     *
     * Deliberately unable to fail the synchronisation: the message and its
     * omission row are already written, and a purge or a notification
     * throwing must not cost the unit the rest of its mail.
     */
    private function handleOverQuota(\DateTimeImmutable $now): void
    {
        if (!$this->overQuota) {
            return;
        }
        $this->overQuota = false;

        try {
            $guard = new PurgeGuard($this->messageRepository, $this->consumerRegistry);
            $this->quotaService?->handleOverQuota(
                function (int $messageId) use ($guard): bool {
                    return $guard->mayPurge($messageId, $this->messageRepository->findFileIdsForMessage($messageId))
                        && (new StoredMessageRemover($this->messageRepository, $this->fileStorage))
                            ->removeUnprotected($messageId);
                },
                $now
            );
        } catch (\Throwable) {
            // See the docblock.
        }
    }

    /**
     * One journal line per box and per pass whose senders ran past the
     * intake budget (issue #1534) — a count, never a sender: the omitted
     * attachments themselves say which messages they were.
     */
    private function journalIntakeBudget(Mailbox $mailbox, ?int $userId): void
    {
        $refused = $this->intakeBudgetRefusals[$mailbox->id] ?? 0;
        unset($this->intakeBudgetRefusals[$mailbox->id]);
        if ($refused === 0) {
            return;
        }

        try {
            $this->journal?->log(
                'inbound_mail',
                'inbound_intake_budget_exceeded',
                'warning',
                'Volume quotidien de pièces jointes atteint sur la boîte n° ' . $mailbox->id
                    . ' : ' . $refused . ' pièce(s) jointe(s) non conservée(s).',
                ['mailbox_id' => $mailbox->id, 'omitted' => $refused],
                $userId
            );
        } catch (\Throwable) {
            // A journal that fails must not fail the synchronisation.
        }
    }

    /** Never the file's name nor the exception's text, which may quote it (§8.6). */
    private function journalAttachmentStoreFailed(int $messageId, int $mailboxId, \Throwable $e): void
    {
        try {
            $this->journal?->log(
                'inbound_mail',
                'inbound_attachment_store_failed',
                'warning',
                'Une pièce jointe du message n° ' . $messageId . ' n\'a pas pu être enregistrée ; '
                    . 'elle est notée comme non conservée.',
                ['message_id' => $messageId, 'mailbox_id' => $mailboxId, 'error_class' => $e::class]
            );
        } catch (\Throwable) {
            // A journal that fails must not fail the synchronisation.
        }
    }

    /**
     * Through `UploadHandler` rather than writing the file here.
     *
     * It is not an upload, but everything that makes an upload safe applies
     * verbatim: the type is sniffed from the bytes, the stored name is
     * generated rather than taken from the sender, EXIF is stripped from
     * images — an attachment photographed inside somebody's home carries
     * GPS coordinates — the file lands outside `public/`, and the row it
     * creates is what `FileAccessGuard` later checks. Reimplementing that
     * here would mean maintaining a second copy of it (§8.58).
     *
     * **The file is owned by the message**, which is what actually
     * partitions it. `role_min = 'intendant'` is a floor, not a lock: on
     * its own it let any intendant read any attachment of any watched box
     * by walking `/files/{id}`. The `inbound_message` ownership sends
     * `FileAccessGuard` to `Service\InboundMessageAccessRegistry`, which
     * asks the consumers actually associated with the message.
     */
    private function writeAttachment(string $bytes, string $filename, int $messageId, int $mailboxId): ?int
    {
        $temporary = tempnam(sys_get_temp_dir(), 'inbound-mail-');
        if ($temporary === false) {
            return null;
        }

        try {
            if (file_put_contents($temporary, $bytes) === false) {
                return null;
            }

            return $this->uploadHandler?->handle(
                [
                    'tmp_name' => $temporary,
                    'name' => $filename,
                    'size' => strlen($bytes),
                    'error' => UPLOAD_ERR_OK,
                ],
                'inbound_mail/attachments',
                $this->attachmentPolicy->allowedMimeTypes(),
                $this->attachmentPolicy->maxSizeBytes(),
                // Never public, and never the renter's: an attachment is
                // internal until a consumer decides otherwise (§7.8).
                'intendant',
                'inbound_mail',
                // No author: a synchronisation is nobody's session.
                null,
                InboundMessageAccessRegistry::OWNER_TYPE,
                $messageId,
                // prepareAttachment() already produced fresh image pixels;
                // keep exactly the bytes charged against the quota.
                reencodeImages: false,
                // A received mail's attachment can be anybody's document
                // (issue #1733).
                encryptAtRest: true
            );
        } catch (UploadException) {
            // A rejected attachment is a dropped attachment, never a failed
            // synchronisation: the message itself is already stored, and
            // one unusable file must not cost the unit the mail around it.
            return null;
        } catch (\Throwable $e) {
            // Anything else on the way to storage/ or to the `files` row —
            // a row the database refuses, a disk that fails half-way (issue
            // #1466) — is the same dropped attachment, recorded by the
            // caller as STORAGE_ERROR; UploadHandler has already removed
            // the bytes it moved. Only a database that is down or busy for
            // every message stops the folder, so the pass that reads the
            // message again finishes it.
            if (self::isTransientDatabaseFailure($e)) {
                throw $e;
            }
            $this->journalAttachmentStoreFailed($messageId, $mailboxId, $e);

            return null;
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
