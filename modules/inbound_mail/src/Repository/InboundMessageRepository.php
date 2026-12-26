<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Repository;

use Core\Database\TransactionScope;
use Core\Mail\RawHeaderBlock;
use Core\Mail\SenderAuthentication;
use Core\Security\EncryptionService;
use Core\Service\DateInput;
use Modules\InboundMail\Api\AttachmentOmission;
use Modules\InboundMail\Api\InboundAttachment;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MailboxPurpose;
use Modules\InboundMail\Api\MessageCandidate;
use Modules\InboundMail\Api\MessageDirection;
use Modules\InboundMail\Api\MessageLink;
use Modules\InboundMail\Api\OmittedAttachment;
use Modules\InboundMail\Api\UnreadReason;

/**
 * The stored messages, their associations and their attachments.
 *
 * **A message and the objects it belongs to are two different things.** The
 * message is a row of `inbound_messages`; each association it carries is a
 * row of `inbound_message_links`. That is what lets one email be a
 * booking's correspondence and an invoice at the same time, and what makes
 * "detach" mean "remove one association" rather than "destroy the message".
 *
 * **Every read offered to a consumer is scoped**, either to a business
 * reference of its own or to a mailbox and a Message-ID. There is
 * deliberately no `findAll()` and no free-text search on this path: an
 * unscoped query is how a manager's access to one booking turns into a
 * window onto the unit's whole mailbox (§7.11), and the way to stop that is
 * not to write the query.
 *
 * Personal data — the subject, the addresses, both bodies, the attachment
 * names — is encrypted at rest and only ever decrypted here. What is
 * indexed instead is a blind index, since an encrypted column cannot be
 * compared.
 */
class InboundMessageRepository
{
    /**
     * The floor a message earns when its last association is removed (A4).
     *
     * Retention is measured on `received_at`, so without this a message from
     * 2024 detached by mistake would be gone on the next nightly purge.
     * Thirty days is a window somebody can notice a mis-click in.
     */
    public const UNLINK_GRACE_DAYS = 30;

    /**
     * How long a message's pending attachments wait for a pass to read it
     * again before the deferred analysis gives them up (#1466 review): a
     * message deleted from the server by someone else after a pass died on
     * it is never read again, and would otherwise stay unlinked for good.
     * A day is far past any claim (10 min) and any ordinary gap between
     * passes, so a message a pass will still read is never taken from it.
     */
    public const ABANDONED_ATTACHMENTS_AFTER_SECONDS = 86400;

    /**
     * How much of a raw header block is kept. A message that crossed
     * several relays carries a long chain of `Received` lines, and there
     * is no useful ceiling on how long — one crossing a mailing list and
     * three forwarders can run to tens of kilobytes, per message, on a box
     * that keeps months of mail.
     *
     * 16 KiB holds the whole chain of anything ordinary. Past it the value
     * is cut and **says so inside itself**, the way the support package's
     * collectors declare their own truncation: a diagnosis read from a
     * silently shortened header block is a diagnosis of the wrong message.
     *
     * The rule itself now lives in `Core\Mail\RawHeaderBlock`, because a
     * second table keeps a header block too — the diagnostic probes of
     * `Modules\SupportDashboard` — and neither module may reach into the
     * other's repository for it. These two stay as aliases: they are what
     * this class's own tests and readers already look for.
     */
    public const MAX_RAW_HEADERS_BYTES = RawHeaderBlock::MAX_BYTES;

    /** The marker a truncated header block ends with. */
    public const RAW_HEADERS_TRUNCATION_MARKER = RawHeaderBlock::TRUNCATION_MARKER;

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * Write the message itself. It belongs to nobody yet — `addLink()` is
     * what associates it with something.
     *
     * `$rawHeaders` is written only when a consumer that claimed the
     * message asked for it (roadmap IT-22); null and empty both mean "keep
     * nothing", which is the ordinary case and leaves the column NULL.
     *
     * @param string[] $toEmails
     */
    public function create(
        int $mailboxId,
        string $folder,
        int $uidValidity,
        int $imapUid,
        string $messageId,
        ?string $inReplyTo,
        string $subject,
        string $fromEmail,
        ?string $fromName,
        string $bodyText,
        string $bodyHtml,
        \DateTimeImmutable $sentAt,
        array $toEmails = [],
        bool $isBulk = false,
        ?string $rawHeaders = null,
        MessageDirection $direction = MessageDirection::RECEIVED,
        bool $senderVerified = false,
        ?\DateTimeImmutable $receivedAt = null,
        bool $attachmentsPending = false,
        ?\DateTimeImmutable $claimedAt = null,
        ?SenderAuthentication $senderAuthentication = null,
        ?string $contentIdentity = null,
        ?UnreadReason $unreadReason = null,
        ?int $sizeBytes = null
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO inbound_messages
                (mailbox_id, folder, uid_validity, imap_uid,
                 message_id_blind_index, in_reply_to_blind_index, from_email_blind_index,
                 subject_encrypted, from_email_encrypted, from_name_encrypted, message_id_encrypted,
                 in_reply_to_encrypted, to_emails_encrypted, body_text_encrypted, body_html_encrypted,
                 raw_headers_encrypted, sent_at, received_at, is_bulk, direction, sender_verified,
                 sender_auth, attachments_pending, attachments_claimed_at, content_blind_index,
                 unread_reason, size_bytes, stored_analysis_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $mailboxId,
            $folder,
            $uidValidity,
            $imapUid,
            $this->messageIdIndex($messageId),
            $inReplyTo !== null ? $this->messageIdIndex($inReplyTo) : null,
            $this->encryption->blindIndex(EncryptionService::normalizeEmailForIndex($fromEmail), 'email'),
            $this->encryption->encrypt($subject, 'inbound_messages.subject'),
            $this->encryption->encrypt($fromEmail, 'inbound_messages.from_email'),
            $fromName !== null ? $this->encryption->encrypt($fromName, 'inbound_messages.from_name') : null,
            $this->encryption->encrypt($messageId, 'inbound_messages.message_id'),
            $inReplyTo !== null ? $this->encryption->encrypt($inReplyTo, 'inbound_messages.in_reply_to') : null,
            $toEmails !== []
                ? $this->encryption->encrypt(implode("\n", $toEmails), 'inbound_messages.to_emails')
                : null,
            $this->encryption->encrypt($bodyText, 'inbound_messages.body_text'),
            $this->encryption->encrypt($bodyHtml, 'inbound_messages.body_html'),
            $rawHeaders === null || $rawHeaders === ''
                ? null
                : $this->encryption->encrypt(RawHeaderBlock::bounded($rawHeaders), 'inbound_messages.raw_headers'),
            $sentAt->format('Y-m-d H:i:s'),
            // Never the sender's date (issue #1534): a caller that knows no
            // reception date gets this moment, as `created_at` would.
            ($receivedAt ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $isBulk ? 1 : 0,
            $direction->value,
            $senderVerified ? 1 : 0,
            self::senderAuthColumn($senderVerified, $senderAuthentication),
            $attachmentsPending ? 1 : 0,
            // Claimed by the pass creating it, which writes them next, at
            // the moment it creates it (`MailboxSyncService::claimTime()`).
            $attachmentsPending ? ($claimedAt ?? new \DateTimeImmutable())->format('Y-m-d H:i:s') : null,
            $contentIdentity === null ? null : $this->contentIndex($contentIdentity),
            $unreadReason?->value,
            $sizeBytes,
            // Nothing was read, so there is nothing to analyse later either.
            $unreadReason === null ? null : (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Whether this message's attachments are still to be written (issue
     * #1466) — see `attachments_pending` in schema.sql.
     */
    public function attachmentsPending(int $messageId): bool
    {
        $stmt = $this->pdo->prepare('SELECT attachments_pending FROM inbound_messages WHERE id = ?');
        $stmt->execute([$messageId]);

        return (int) $stmt->fetchColumn() === 1;
    }

    /** Every attachment of this message is now stored or recorded as omitted (issue #1466). */
    public function markAttachmentsStored(int $messageId): void
    {
        $this->pdo->prepare(
            'UPDATE inbound_messages SET attachments_pending = 0, attachments_claimed_at = NULL WHERE id = ?'
        )->execute([$messageId]);
    }

    /**
     * Take on finishing this message's attachments, unless another pass is
     * on it (issue #1466): true when the attachments are still pending and
     * their last claim is older than $staleBefore — a pass that died —
     * and this one now holds it. One statement, so of two passes asking at
     * once only one gets true. Each one taken counts as an attempt.
     */
    public function claimAttachmentResume(
        int $messageId,
        \DateTimeImmutable $now,
        \DateTimeImmutable $staleBefore
    ): bool {
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_messages
                SET attachments_claimed_at = ?, attachments_resume_attempts = attachments_resume_attempts + 1
              WHERE id = ? AND attachments_pending = 1
                AND (attachments_claimed_at IS NULL OR attachments_claimed_at < ?)'
        );
        $stmt->execute([$now->format('Y-m-d H:i:s'), $messageId, $staleBefore->format('Y-m-d H:i:s')]);

        return $stmt->rowCount() === 1;
    }

    /**
     * How many passes have taken over this message's pending attachments to
     * resume them (#1466 review): what bounds a message whose attachments
     * kill the process every time.
     */
    public function attachmentResumeAttempts(int $messageId): int
    {
        $stmt = $this->pdo->prepare('SELECT attachments_resume_attempts FROM inbound_messages WHERE id = ?');
        $stmt->execute([$messageId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Give up this message's pending attachments if no pass has claimed
     * them since $claimedBefore (#1466 review): true when this call cleared
     * the mark. One statement, so a pass that claims them meanwhile keeps
     * them.
     */
    public function abandonAttachments(int $messageId, \DateTimeImmutable $claimedBefore): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_messages SET attachments_pending = 0, attachments_claimed_at = NULL
              WHERE id = ? AND attachments_pending = 1
                AND (attachments_claimed_at IS NULL OR attachments_claimed_at < ?)'
        );
        $stmt->execute([$messageId, $claimedBefore->format('Y-m-d H:i:s')]);

        return $stmt->rowCount() === 1;
    }

    /**
     * The content hash of every attachment already recorded for this
     * message, stored or omitted, once per row — what a resumed pass must
     * not record a second time (issue #1466).
     *
     * @return list<string>
     */
    public function recordedAttachmentHashes(int $messageId): array
    {
        $stmt = $this->pdo->prepare('SELECT content_hash FROM inbound_message_attachments WHERE message_id = ?');
        $stmt->execute([$messageId]);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    // ── Associations ────────────────────────────────────────────────────

    /**
     * Associate a message with a business object, **idempotently**.
     *
     * Two people orienting the same message towards the same target produce
     * one association, not two, and neither of them sees an error: the
     * second is simply told nothing new happened. Towards two different
     * targets they produce two associations, which is a valid state rather
     * than a conflict.
     *
     * The SELECT-then-INSERT is deliberate rather than an
     * `INSERT ... ON DUPLICATE KEY`, which SQLite — the test database —
     * spells differently; the unique index is still what makes it correct
     * under a race, and that is what the catch below is for.
     *
     * @return bool whether an association was actually created
     */
    public function addLink(
        int $messageId,
        string $consumerId,
        string $businessReference,
        LinkOrigin $origin,
        int $attachmentId = 0,
        ?int $createdByUserAccountId = null
    ): bool {
        if ($this->hasLink($messageId, $consumerId, $businessReference, $attachmentId)) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO inbound_message_links
                (message_id, consumer_id, business_reference, attachment_id, link_origin, created_by_user_account_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        try {
            $stmt->execute([
                $messageId,
                $consumerId,
                $businessReference,
                $attachmentId,
                $origin->value,
                $createdByUserAccountId,
            ]);
        } catch (\PDOException $e) {
            // Only the unique index means « a concurrent insert of the same
            // association got there first ». Idempotent means idempotent:
            // that is the state the caller asked for, so it is not an
            // error. Any other refusal — a dropped connection, a full disk,
            // the database's own — wrote nothing, and « already there »
            // would leave the association missing without a word (#1303),
            // as `recordOutboundMessageId()` did before #1232.
            if (!self::isDuplicateKey($e)) {
                throw $e;
            }

            return false;
        }

        // An association settles this consumer's question about the
        // message, so its own propositions on it are set aside in the same
        // movement. Without this a proposition survived the very decision
        // it was asking for: the screen kept asking « est-ce LOC-42 ? »
        // about a message somebody had just filed under LOC-42 by hand,
        // and the standing proposition kept the message out of the
        // retention purge for ever.
        $this->dismissCandidatesSettledBy($messageId, $consumerId, $attachmentId, new \DateTimeImmutable());

        return true;
    }

    /**
     * Set aside every proposition of one consumer that a new association
     * has just answered.
     *
     * A whole-message association (attachment 0) answers all of that
     * consumer's propositions on the message — they were alternatives to
     * one question. An attachment-level one answers only the propositions
     * about that attachment.
     *
     * @return int how many propositions were set aside
     */
    public function dismissCandidatesSettledBy(
        int $messageId,
        string $consumerId,
        int $attachmentId,
        \DateTimeImmutable $now
    ): int {
        $sql = 'UPDATE inbound_message_candidates SET dismissed_at = ?
                 WHERE message_id = ? AND consumer_id = ? AND dismissed_at IS NULL';
        $params = [$now->format('Y-m-d H:i:s'), $messageId, $consumerId];

        if ($attachmentId !== 0) {
            $sql .= ' AND attachment_id = ?';
            $params[] = $attachmentId;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /**
     * The id of the newest message-level association with this object —
     * the position `InboundMailInterface::latestLinkPosition()` hands out.
     */
    public function latestLinkId(string $consumerId, string $businessReference): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT MAX(id) FROM inbound_message_links
              WHERE consumer_id = ? AND business_reference = ? AND attachment_id = 0'
        );
        $stmt->execute([$consumerId, $businessReference]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Message-level associations written after each position, by
     * reference. One query for a whole list of objects: the overview asks
     * for every booking it shows. Only received messages count: what the
     * unit itself sent is never news to anyone.
     *
     * @param array<string, int> $afterByReference
     * @return array<string, int>
     */
    public function countLinksAfter(string $consumerId, array $afterByReference): array
    {
        if ($afterByReference === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($afterByReference), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT l.business_reference, l.id FROM inbound_message_links l
               JOIN inbound_messages m ON m.id = l.message_id
              WHERE l.consumer_id = ? AND l.attachment_id = 0 AND m.direction = ?
                AND l.business_reference IN (' . $placeholders . ')'
        );
        $stmt->execute([
            $consumerId,
            MessageDirection::RECEIVED->value,
            ...array_map('strval', array_keys($afterByReference)),
        ]);

        $counts = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $reference = (string) $row['business_reference'];
            if ((int) $row['id'] > ($afterByReference[$reference] ?? PHP_INT_MAX)) {
                $counts[$reference] = ($counts[$reference] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Record that no automatic path may file this message under this
     * object again (`inbound_message_exclusions`, #720).
     *
     * Idempotent: a second detach of the same message from the same object
     * is the state the caller asked for, not an error.
     */
    public function excludeReference(
        int $messageId,
        string $consumerId,
        string $businessReference,
        ?int $userAccountId = null
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO inbound_message_exclusions
                (message_id, consumer_id, business_reference, excluded_by_user_account_id)
             VALUES (?, ?, ?, ?)'
        );

        try {
            $stmt->execute([$messageId, $consumerId, $businessReference, $userAccountId]);
        } catch (\PDOException $e) {
            // Narrowed to the unique index, as dismissMessageForConsumer()
            // is: a dropped connection wrote nothing, and saying otherwise
            // would let the next re-analysis file the message right back.
            if (!self::isDuplicateKey($e)) {
                throw $e;
            }
        }
    }

    /** Whether a consumer took this message off this object for good. */
    public function isExcluded(int $messageId, string $consumerId, string $businessReference): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM inbound_message_exclusions
              WHERE message_id = ? AND consumer_id = ? AND business_reference = ?
              LIMIT 1'
        );
        $stmt->execute([$messageId, $consumerId, $businessReference]);

        return $stmt->fetchColumn() !== false;
    }

    public function hasLink(
        int $messageId,
        string $consumerId,
        string $businessReference,
        int $attachmentId = 0
    ): bool {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM inbound_message_links
              WHERE message_id = ? AND consumer_id = ? AND business_reference = ? AND attachment_id = ?
              LIMIT 1'
        );
        $stmt->execute([$messageId, $consumerId, $businessReference, $attachmentId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Remove one consumer's association with one business object — every
     * attachment-level association included, since removing "this message
     * belongs to that booking" cannot sensibly leave "one of its files
     * belongs to that booking" behind.
     *
     * `$now` is what stamps `last_unlinked_at`, and is a parameter rather
     * than a `new DateTimeImmutable()` inside for the reason every other
     * timestamp in this repository is: an instant the caller controls is an
     * instant a test can control, and the thirty-day floor this stamp feeds
     * (A4) is otherwise only assertable by waiting a month.
     *
     * @return bool whether anything was removed
     */
    public function removeLink(
        int $messageId,
        string $consumerId,
        string $businessReference,
        ?\DateTimeImmutable $now = null
    ): bool {
        $stmt = $this->pdo->prepare(
            'DELETE FROM inbound_message_links
              WHERE message_id = ? AND consumer_id = ? AND business_reference = ?'
        );
        $stmt->execute([$messageId, $consumerId, $businessReference]);

        if ($stmt->rowCount() === 0) {
            return false;
        }

        // Stamped only when the LAST association goes. The retention floor
        // of A4 protects a message nobody points at any more; a message
        // that still belongs to somebody was never at risk, and stamping it
        // would push its eventual purge out for no reason.
        if ($this->countLinks($messageId) === 0) {
            $stamp = $this->pdo->prepare('UPDATE inbound_messages SET last_unlinked_at = ? WHERE id = ?');
            $stamp->execute([($now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'), $messageId]);
        }

        return true;
    }

    /**
     * Every association a message carries, whoever made it.
     *
     * Unscoped on purpose, and the one read that is: this is what
     * `Service\InboundMessageAccessRegistry` asks before letting anybody
     * download an attachment, and it needs the whole list to know which
     * consumers to put the question to. Nothing about the message itself
     * comes back with it.
     *
     * @return MessageLink[]
     */
    public function findLinksForMessage(int $messageId): array
    {
        return $this->findLinksFor([$messageId])[$messageId] ?? [];
    }

    /**
     * How many associations a message still carries — what tells a caller
     * whether removing one has left the message belonging to nobody.
     */
    public function countLinks(int $messageId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM inbound_message_links WHERE message_id = ?');
        $stmt->execute([$messageId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Move a consumer's association from one of its references to another.
     *
     * Idempotent in the same sense as `addLink()`: if the message is
     * already associated with the target, the source association is simply
     * removed rather than colliding with it.
     */
    public function moveToReference(
        int $messageId,
        string $consumerId,
        string $fromReference,
        string $toReference,
        ?int $userAccountId = null
    ): bool {
        if (!$this->hasLink($messageId, $consumerId, $fromReference)) {
            return false;
        }

        if ($this->hasLink($messageId, $consumerId, $toReference)) {
            $this->removeLink($messageId, $consumerId, $fromReference);

            return true;
        }

        // The origin becomes `manual` with the reference: a move is a
        // person deciding where the message belongs, and a booking page
        // that kept reading « adresse de l'expéditeur — rattachement
        // incertain » after a manager moved it there presented their
        // decision as the machine's guess (D20).
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_message_links
                SET business_reference = ?, link_origin = ?, created_by_user_account_id = ?
              WHERE message_id = ? AND consumer_id = ? AND business_reference = ?'
        );
        $stmt->execute([
            $toReference,
            LinkOrigin::MANUAL->value,
            $userAccountId,
            $messageId,
            $consumerId,
            $fromReference,
        ]);

        return $stmt->rowCount() > 0;
    }

    // ── Propositions ────────────────────────────────────────────────────

    /**
     * Record a proposition, unless the same one already exists **in any
     * state**.
     *
     * A proposition somebody set aside is never re-created, and that is the
     * whole subtlety here: `dismissed_at` is final (A3/D10). A consumer
     * re-emitting the same guess after a manual re-analysis must not undo a
     * human decision — so the existence check deliberately ignores whether
     * the row is dismissed.
     *
     * @return bool whether a proposition was actually created
     */
    public function addCandidate(
        int $messageId,
        string $consumerId,
        MessageCandidate $candidate
    ): bool {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM inbound_message_candidates
              WHERE message_id = ? AND consumer_id = ? AND business_reference = ? AND attachment_id = ?
              LIMIT 1'
        );
        $stmt->execute([$messageId, $consumerId, $candidate->businessReference, $candidate->attachmentId]);
        if ($stmt->fetchColumn() !== false) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO inbound_message_candidates
                (message_id, attachment_id, consumer_id, business_reference,
                 evidence_type, evidence_label_encrypted, evidence_explanation_encrypted)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        try {
            $stmt->execute([
                $messageId,
                $candidate->attachmentId,
                $consumerId,
                $candidate->businessReference,
                $candidate->evidenceType,
                $this->encryption->encrypt($candidate->label, 'inbound_message_candidates.evidence_label'),
                $this->encryption->encrypt(
                    $candidate->explanation,
                    'inbound_message_candidates.evidence_explanation'
                ),
            ]);
        } catch (\PDOException $e) {
            // Only the unique index means « the same proposition was
            // inserted concurrently »: that is the state the caller asked
            // for. Any other refusal wrote nothing and is not hidden (#1303).
            if (!self::isDuplicateKey($e)) {
                throw $e;
            }

            return false;
        }

        return true;
    }

    /**
     * Set a proposition aside, for good.
     */
    public function dismissCandidate(
        int $messageId,
        string $consumerId,
        string $businessReference,
        int $attachmentId,
        \DateTimeImmutable $now
    ): bool {
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_message_candidates SET dismissed_at = ?
              WHERE message_id = ? AND consumer_id = ? AND business_reference = ? AND attachment_id = ?
                AND dismissed_at IS NULL'
        );
        $stmt->execute([
            $now->format('Y-m-d H:i:s'),
            $messageId,
            $consumerId,
            $businessReference,
            $attachmentId,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * The propositions still standing on a message — the ones set aside are
     * not among them.
     *
     * @return MessageCandidate[]
     */
    public function findActiveCandidates(int $messageId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM inbound_message_candidates
              WHERE message_id = ? AND dismissed_at IS NULL
           ORDER BY id ASC'
        );
        $stmt->execute([$messageId]);

        return array_map(
            fn(array $row) => new MessageCandidate(
                businessReference: (string) $row['business_reference'],
                label: $this->encryption->decrypt(
                    (string) $row['evidence_label_encrypted'],
                    'inbound_message_candidates.evidence_label'
                ),
                evidenceType: (string) $row['evidence_type'],
                explanation: $this->encryption->decrypt(
                    (string) $row['evidence_explanation_encrypted'],
                    'inbound_message_candidates.evidence_explanation'
                ),
                attachmentId: (int) $row['attachment_id'],
                id: (int) $row['id'],
                consumerId: (string) $row['consumer_id']
            ),
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * Whether a message still carries a proposition nobody has set aside —
     * what keeps it out of the retention purge.
     */
    /**
     * How many messages still carry an unsettled proposition of this
     * consumer that its users may see — on its own reserved box only
     * (`ownBoxCandidate()`). Confirming and dismissing both settle one, and
     * so does an association on the same object
     * (`dismissCandidatesSettledBy()`).
     */
    public function countMessagesWithActiveCandidatesFor(string $consumerId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(DISTINCT c.message_id) FROM inbound_message_candidates c
              WHERE c.consumer_id = ? AND c.dismissed_at IS NULL
                AND ' . self::ownBoxCandidate()
        );
        $stmt->execute([$consumerId, MailboxPurpose::DEDICATED->value, $consumerId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Whether this message arrived on the box reserved to this consumer —
     * the only place its propositions are shown to the module's users, and
     * therefore the only place they are announced to them (rule A, §8.58).
     */
    public function isOnBoxReservedTo(int $messageId, string $consumerId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM inbound_messages pm
               JOIN inbound_mailboxes pb ON pb.id = pm.mailbox_id
              WHERE pm.id = ? AND pb.purpose = ? AND pb.dedicated_to = ?
              LIMIT 1'
        );
        $stmt->execute([$messageId, MailboxPurpose::DEDICATED->value, $consumerId]);

        return $stmt->fetchColumn() !== false;
    }

    public function hasActiveCandidates(int $messageId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM inbound_message_candidates
              WHERE message_id = ? AND dismissed_at IS NULL LIMIT 1'
        );
        $stmt->execute([$messageId]);

        return $stmt->fetchColumn() !== false;
    }

    // ── The deferred, content-level pass ────────────────────────────────

    /**
     * Message ids that have never been through the deferred pass, oldest
     * first, bounded.
     *
     * Bounded because `poor_mans_cron` runs inside a page view on shared
     * hosting: a pass that tried to extract the text of every PDF in a
     * five-year-old mailbox would be killed by `max_execution_time`, and
     * the task would come back to the same doomed batch on every tick.
     *
     * Never a message whose attachments a stopped pass has not finished
     * (issue #1466): it would be read, and linked, on part of them, and
     * the sync that finishes them is what associates it — unless no pass
     * has claimed them for `ABANDONED_ATTACHMENTS_AFTER_SECONDS`: then no
     * pass is coming, and the deferred pass gives them up and links it.
     *
     * @return int[]
     */
    public function findMessagesAwaitingStoredAnalysis(int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM inbound_messages
              WHERE stored_analysis_at IS NULL
                AND (attachments_pending = 0 OR attachments_claimed_at IS NULL OR attachments_claimed_at < ?)
                AND (stored_analysis_not_before IS NULL OR stored_analysis_not_before <= ?)
           ORDER BY id ASC
              LIMIT ' . max(1, $limit)
        );
        $stmt->execute([
            date('Y-m-d H:i:s', time() - self::ABANDONED_ATTACHMENTS_AFTER_SECONDS),
            date('Y-m-d H:i:s'),
        ]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * One message with everything on it, unscoped.
     *
     * **The one read that is not scoped to a consumer, and it is not
     * reachable from `Api\InboundMailInterface`.** It exists for the
     * deferred analysis pass, which has to hand a message to consumers that
     * are not associated with it yet — that being the whole point of asking
     * them. Adding it to the public interface would undo §7.11's rule that
     * a manager's access to one booking never becomes a window onto the
     * unit's mailbox, so it stays here, on the repository, where only this
     * module's own tasks reach it.
     */
    public function findAnyForAnalysis(int $messageId): ?InboundMessage
    {
        $stmt = $this->pdo->prepare('SELECT * FROM inbound_messages WHERE id = ?');
        $stmt->execute([$messageId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        $links = $this->findLinksFor([$messageId])[$messageId] ?? [];

        return $this->hydrate(
            $row,
            $this->findAttachmentsFor([$messageId])[$messageId] ?? [],
            $links,
            $links[0]->consumerId ?? '',
            $links[0]->businessReference ?? '',
            $this->findOmittedAttachmentsFor([$messageId])[$messageId] ?? []
        );
    }

    /**
     * The stored messages that belong to NOTHING, in the boxes given,
     * newest first.
     *
     * What « relancer l'analyse » works on. Unlinked is the whole filter,
     * and deliberately: a message already attached to a stay, a booking or
     * an invoice is a message somebody's reading already settled, and
     * offering it around again could only produce a second claim on
     * something that is not in doubt. What IS in doubt is the mail nobody
     * could attribute — which is exactly the list this screen shows.
     *
     * @param int[] $mailboxIds
     * @return InboundMessage[]
     */
    public function findUnlinkedForReanalysis(array $mailboxIds, int $limit): array
    {
        if ($mailboxIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($mailboxIds), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT m.* FROM inbound_messages m
              WHERE m.mailbox_id IN (' . $placeholders . ')
                AND m.unread_reason IS NULL
                AND NOT EXISTS (SELECT 1 FROM inbound_message_links l WHERE l.message_id = m.id)
           ORDER BY m.received_at DESC, m.id DESC
              LIMIT ' . max(1, $limit)
        );
        $stmt->execute(array_map('intval', array_values($mailboxIds)));

        return $this->hydrateAll($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Put messages back in front of the deferred, content-level pass.
     *
     * The narrow counterpart of `queueAllForStoredAnalysis()`: that one
     * offers the WHOLE box again and belongs to a superadmin, this one
     * takes the ids a caller already scoped and is what a chief's
     * « relancer l'analyse » reaches. Propositions somebody set aside stay
     * set aside either way — `addCandidate()` refuses to re-create them.
     *
     * @param int[] $messageIds
     */
    public function queueForStoredAnalysis(array $messageIds): void
    {
        if ($messageIds === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
        // The counter goes back to zero with the marker: a chief pressing
        // « relancer l'analyse » is asking a new question, and answering
        // it with a budget spent on an OCR provider's bad afternoon three
        // months ago would be the same silence in a different place
        // (#172).
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_messages
                SET stored_analysis_at = NULL, stored_analysis_attempts = 0,
                    stored_analysis_not_before = NULL, stored_analysis_deferrals = 0
              WHERE unread_reason IS NULL AND id IN (' . $placeholders . ')'
        );
        $stmt->execute(array_map('intval', array_values($messageIds)));
    }

    public function markStoredAnalysisDone(int $messageId, \DateTimeImmutable $now): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_messages
                SET stored_analysis_at = ?, stored_analysis_attempts = stored_analysis_attempts + 1
              WHERE id = ?'
        );
        $stmt->execute([$now->format('Y-m-d H:i:s'), $messageId]);
    }

    /**
     * Put one message back in the deferred pass's queue, at most
     * `$maxAttempts` times in its life.
     *
     * **The narrow exception to analysing once**, and it is narrow on
     * purpose. The rule exists so propositions do not appear and disappear
     * as modules change; this path is reached only when the reading itself
     * FAILED — an OCR provider that answered with an error, a scan that
     * could not be rasterised — so there is no proposition to flicker.
     * There is a message somebody sent, a contract nobody read, and until
     * #172 a permanent « aucune date lisible » on a document whose dates
     * were perfectly legible a minute later.
     *
     * The cap is the whole safety: a document that really is unreadable
     * fails identically every time, and a retry with nothing counting the
     * tries would read it hourly for as long as the mailbox exists. The
     * counter is never reset by this method — only the manual
     * « Réanalyser », where a human is asking a new question.
     *
     * @return bool whether the message was queued — false when its budget
     *              is spent, which is the caller's cue to say so
     */
    public function requeueStoredAnalysis(int $messageId, int $maxAttempts): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_messages
                SET stored_analysis_at = NULL
              WHERE id = ? AND stored_analysis_attempts < ?'
        );
        $stmt->execute([$messageId, $maxAttempts]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Put one message back in the deferred pass's queue, not before
     * $notBefore, at most `$maxDeferrals` times in its life (issue #1519).
     *
     * A consumer that answered « pas maintenant » — the camps' daily
     * ceiling on stays created from mail — read the message and declined
     * to act yet. That is no failed reading, so it gives back the attempt
     * the pass just counted and spends a budget of its own instead: a
     * ceiling that never lifts must not keep a message in the queue for
     * ever, and must not use up the retries an OCR outage is owed.
     *
     * @return bool whether the message was queued — false when its budget
     *              is spent, which is the caller's cue to say so
     */
    public function deferStoredAnalysis(int $messageId, \DateTimeImmutable $notBefore, int $maxDeferrals): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_messages
                SET stored_analysis_at = NULL,
                    stored_analysis_not_before = ?,
                    stored_analysis_deferrals = stored_analysis_deferrals + 1,
                    stored_analysis_attempts = CASE WHEN stored_analysis_attempts > 0
                                                    THEN stored_analysis_attempts - 1 ELSE 0 END
              WHERE id = ? AND stored_analysis_deferrals < ?'
        );
        $stmt->execute([
            $notBefore->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'),
            $messageId,
            $maxDeferrals,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Offer every stored message to the deferred pass again — the manual
     * « Réanalyser le courrier conservé ».
     *
     * The indispensable corollary of analysing only once (§8.58): without
     * it, enabling Finances on `tresorerie@` after three months of
     * collecting would produce exactly nothing. It only clears the marker;
     * propositions already set aside stay set aside, because `addCandidate()`
     * refuses to re-create them.
     *
     * @return int the number of messages queued for re-analysis
     */
    public function queueAllForStoredAnalysis(): int
    {
        $stmt = $this->pdo->query(
            'UPDATE inbound_messages SET stored_analysis_at = NULL, stored_analysis_attempts = 0,
                    stored_analysis_not_before = NULL, stored_analysis_deferrals = 0
              WHERE unread_reason IS NULL'
        );

        return $stmt === false ? 0 : $stmt->rowCount();
    }

    // ── Reads scoped to one consumer ────────────────────────────────────

    /**
     * @return InboundMessage[]
     */
    public function findForReference(string $consumerId, string $businessReference): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT m.* FROM inbound_messages m
               JOIN inbound_message_links l ON l.message_id = m.id
              WHERE l.consumer_id = ? AND l.business_reference = ?
           GROUP BY m.id
           ORDER BY m.received_at ASC, m.id ASC'
        );
        $stmt->execute([$consumerId, $businessReference]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn(array $row) => (int) $row['id'], $rows);
        $attachments = $this->findAttachmentsFor($ids);
        $links = $this->findLinksFor($ids);
        $omitted = $this->findOmittedAttachmentsFor($ids);

        return array_map(
            fn(array $row) => $this->hydrate(
                $row,
                $attachments[(int) $row['id']] ?? [],
                $links[(int) $row['id']] ?? [],
                $consumerId,
                $businessReference,
                $omitted[(int) $row['id']] ?? []
            ),
            $rows
        );
    }

    public function findOneForReference(string $consumerId, string $businessReference, int $messageId): ?InboundMessage
    {
        $stmt = $this->pdo->prepare(
            'SELECT m.* FROM inbound_messages m
               JOIN inbound_message_links l ON l.message_id = m.id
              WHERE m.id = ? AND l.consumer_id = ? AND l.business_reference = ?
              LIMIT 1'
        );
        $stmt->execute([$messageId, $consumerId, $businessReference]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        return $this->hydrate(
            $row,
            $this->findAttachmentsFor([$messageId])[$messageId] ?? [],
            $this->findLinksFor([$messageId])[$messageId] ?? [],
            $consumerId,
            $businessReference,
            $this->findOmittedAttachmentsFor([$messageId])[$messageId] ?? []
        );
    }

    /**
     * The message ids associated with one business object.
     *
     * @return int[]
     */
    public function findMessageIdsForReference(string $consumerId, string $businessReference): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT message_id FROM inbound_message_links
              WHERE consumer_id = ? AND business_reference = ?'
        );
        $stmt->execute([$consumerId, $businessReference]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The message this mailbox already holds under that Message-ID, if any.
     *
     * **Per mailbox, not per business object.** A message exists once in a
     * box however many objects it ends up associated with — which is what
     * makes a UIDVALIDITY reset a re-read rather than a duplication (§7.5),
     * and what stopped the same email being stored twice because two
     * modules recognised it.
     */
    public function findIdByMessageId(int $mailboxId, string $messageId): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM inbound_messages
              WHERE mailbox_id = ? AND message_id_blind_index = ?
              LIMIT 1'
        );
        $stmt->execute([$mailboxId, $this->messageIdIndex($messageId)]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * The business object a known message belongs to, looked up by one of
     * the Message-IDs a reply names. This is what makes a reply carrying no
     * reference land on the right object anyway (§7.6, level 2) — and it
     * lives here rather than in a consumer because the consumer has no way
     * to look inside this module's storage.
     *
     * @param string[] $messageIds most specific first
     * @return array{reference: string, consumer_id: string}|null
     */
    public function findReferenceByThread(int $mailboxId, string $consumerId, array $messageIds): ?array
    {
        foreach ($messageIds as $candidate) {
            if ($candidate === '') {
                continue;
            }

            $index = $this->messageIdIndex($candidate);

            $stmt = $this->pdo->prepare(
                'SELECT l.business_reference, l.consumer_id
                   FROM inbound_messages m
                   JOIN inbound_message_links l ON l.message_id = m.id
                  WHERE m.mailbox_id = ? AND l.consumer_id = ? AND m.message_id_blind_index = ?
                  LIMIT 1'
            );
            $stmt->execute([$mailboxId, $consumerId, $index]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (is_array($row)) {
                return [
                    'reference' => (string) $row['business_reference'],
                    'consumer_id' => (string) $row['consumer_id'],
                ];
            }

            // A message the SITE sent about the object: the ordinary
            // first reply — « Re: votre réservation » with the reference
            // gone from the subject — answers one of these, and knowing
            // only the inbound ids meant the thread rule recognised a
            // reply to a reply and never the reply itself.
            $stmt = $this->pdo->prepare(
                'SELECT business_reference, consumer_id FROM inbound_outbound_message_ids
                  WHERE consumer_id = ? AND message_id_blind_index = ?
                  LIMIT 1'
            );
            $stmt->execute([$consumerId, $index]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (is_array($row)) {
                return [
                    'reference' => (string) $row['business_reference'],
                    'consumer_id' => (string) $row['consumer_id'],
                ];
            }
        }

        return null;
    }

    /**
     * Remember a Message-ID the site sent about a business object, so the
     * reply to it threads onto that object. Idempotent per (consumer, id).
     */
    public function recordOutboundMessageId(string $consumerId, string $businessReference, string $messageId): void
    {
        if (trim($messageId, "<> \t") === '') {
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO inbound_outbound_message_ids (consumer_id, business_reference, message_id_blind_index)
             VALUES (?, ?, ?)'
        );

        try {
            $stmt->execute([$consumerId, $businessReference, $this->messageIdIndex($messageId)]);
        } catch (\PDOException $e) {
            // The unique index: the same id recorded twice is the state
            // the caller asked for. Nothing else is — any other refusal is a
            // write that did not happen, and swallowing it left a reply
            // threaded onto nothing, without a trace (#1232).
            if (!self::isDuplicateKey($e)) {
                throw $e;
            }
        }
    }

    /** Which way a stored message went: as sent from the box, or as received by it. */
    public function directionOf(int $messageId): ?MessageDirection
    {
        $stmt = $this->pdo->prepare('SELECT direction FROM inbound_messages WHERE id = ?');
        $stmt->execute([$messageId]);
        $direction = $stmt->fetchColumn();

        return $direction === false ? null : MessageDirection::tryFrom((string) $direction);
    }

    /**
     * A message stored from the box's « Envoyés » that the box turns out to
     * have received as well: kept once, as received (#720). No-op on a row
     * that already is.
     *
     * The verdict on its sender goes with it (issue #1121): the sent copy
     * was « verified » only because the box itself sent it, which says
     * nothing about the copy the box received.
     */
    public function markReceived(
        int $messageId,
        bool $senderVerified,
        ?SenderAuthentication $senderAuthentication = null
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_messages SET direction = ?, sender_verified = ?, sender_auth = ?'
            . ' WHERE id = ? AND direction = ?'
        );
        $stmt->execute([
            MessageDirection::RECEIVED->value,
            $senderVerified ? 1 : 0,
            self::senderAuthColumn($senderVerified, $senderAuthentication),
            $messageId,
            MessageDirection::SENT->value,
        ]);
    }

    public function isOutboundMessageId(string $consumerId, string $messageId): bool
    {
        if (trim($messageId, "<> \t") === '') {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM inbound_outbound_message_ids WHERE consumer_id = ? AND message_id_blind_index = ? LIMIT 1'
        );
        $stmt->execute([$consumerId, $this->messageIdIndex($messageId)]);

        return $stmt->fetchColumn() !== false;
    }

    // ── Deletion ────────────────────────────────────────────────────────

    /**
     * Destroy a message outright — its associations, its attachment rows,
     * then itself.
     *
     * Attachment rows go first, explicitly. The schema does declare
     * `ON DELETE CASCADE`, but relying on it for correctness would make
     * this method behave differently depending on the engine underneath —
     * and the caller reads `countAttachmentsForFile()` immediately
     * afterwards to decide whether a stored file is now unreferenced.
     * Deleting them here means that count is right on every engine, with
     * the cascade left as a backstop rather than as the mechanism.
     */
    public function deleteMessage(int $messageId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM inbound_messages WHERE id = ? LIMIT 1');
        $stmt->execute([$messageId]);
        if ($stmt->fetchColumn() === false) {
            return false;
        }

        // One decision, four statements: a failure part-way used to leave a
        // message without its attachments, or attachments without their
        // links (#1232). A caller already inside a transaction keeps it as
        // its own (TransactionScope).
        TransactionScope::run($this->pdo, function () use ($messageId): void {
            $stmt = $this->pdo->prepare('DELETE FROM inbound_message_links WHERE message_id = ?');
            $stmt->execute([$messageId]);

            $stmt = $this->pdo->prepare('DELETE FROM inbound_message_candidates WHERE message_id = ?');
            $stmt->execute([$messageId]);

            $stmt = $this->pdo->prepare('DELETE FROM inbound_message_attachments WHERE message_id = ?');
            $stmt->execute([$messageId]);

            $stmt = $this->pdo->prepare('DELETE FROM inbound_messages WHERE id = ?');
            $stmt->execute([$messageId]);
        });

        return true;
    }

    // ── Attachments ─────────────────────────────────────────────────────

    public function addAttachment(
        int $messageId,
        int $fileId,
        string $filename,
        string $mimeType,
        int $sizeBytes,
        string $contentHash,
        /**
         * When these bytes count toward the intake budget (issue #1534):
         * the synchronisation's clock for a file it wrote for a new
         * arrival, null for anything the budget does not charge.
         */
        ?\DateTimeImmutable $intakeChargedAt = null
    ): int {
        return $this->insertAttachment(
            $messageId,
            $fileId,
            $filename,
            $mimeType,
            $sizeBytes,
            $contentHash,
            null,
            $intakeChargedAt
        );
    }

    /**
     * Record an attachment that arrived but was **not kept**.
     *
     * The row exists precisely because the file does not. Without it the
     * screen shows one attachment fewer than the sender sent, and nobody
     * can tell whether ScoutMagic dropped it or the sender never attached
     * it — so it says instead: the message arrived, this file was not kept,
     * it is still in the original mailbox.
     *
     * @param string $reason one of AttachmentOmission's values
     */
    public function addOmittedAttachment(
        int $messageId,
        string $filename,
        string $mimeType,
        int $sizeBytes,
        string $contentHash,
        string $reason
    ): int {
        return $this->insertAttachment($messageId, null, $filename, $mimeType, $sizeBytes, $contentHash, $reason);
    }

    private function insertAttachment(
        int $messageId,
        ?int $fileId,
        string $filename,
        string $mimeType,
        int $sizeBytes,
        string $contentHash,
        ?string $omissionReason,
        ?\DateTimeImmutable $intakeChargedAt = null
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO inbound_message_attachments
                (message_id, file_id, filename_encrypted, mime_type, size_bytes, content_hash, omission_reason,
                 intake_charged_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $messageId,
            $fileId,
            $this->encryption->encrypt($filename, 'inbound_message_attachments.filename'),
            $mimeType,
            $sizeBytes,
            $contentHash,
            $omissionReason,
            $intakeChargedAt?->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * The file already stored for these exact bytes **in this mailbox**, if
     * any — the same signature logo on ten messages is one file (§7.8).
     *
     * Per mailbox rather than per business object: now that the business
     * reference is no longer what a message is stored under, it is not what
     * a file can be deduplicated within either. The mailbox is the real
     * boundary — bytes never travel between two of the unit's boxes on
     * their own.
     */
    public function findFileIdByHash(int $mailboxId, string $contentHash): ?int
    {
        return $this->findStoredAttachmentByHash($mailboxId, $contentHash)['file_id'] ?? null;
    }

    /**
     * The stored representation can differ from the received bytes (a
     * normalized JPEG, for example). Reused references carry its MIME and
     * size, while the lookup key remains the hash of the received bytes.
     *
     * @return array{file_id: int, mime_type: string, size_bytes: int}|null
     */
    public function findStoredAttachmentByHash(int $mailboxId, string $contentHash): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.file_id, a.mime_type, a.size_bytes
               FROM inbound_message_attachments a
               JOIN inbound_messages m ON a.message_id = m.id
              WHERE m.mailbox_id = ? AND a.content_hash = ? AND a.file_id IS NOT NULL
              LIMIT 1'
        );
        $stmt->execute([$mailboxId, $contentHash]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'file_id' => (int) $row['file_id'],
            'mime_type' => (string) $row['mime_type'],
            'size_bytes' => (int) $row['size_bytes'],
        ];
    }

    /**
     * The file ids a message's attachments point at, so a caller deleting
     * the message can clean up the files nothing else references.
     *
     * @return int[]
     */
    public function findFileIdsForMessage(int $messageId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT file_id FROM inbound_message_attachments WHERE message_id = ? AND file_id IS NOT NULL'
        );
        $stmt->execute([$messageId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @return int[]
     */
    public function findFileIdsForReference(string $consumerId, string $businessReference): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT a.file_id
               FROM inbound_message_attachments a
               JOIN inbound_message_links l ON l.message_id = a.message_id
              WHERE l.consumer_id = ? AND l.business_reference = ? AND a.file_id IS NOT NULL'
        );
        $stmt->execute([$consumerId, $businessReference]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * A message that still holds this file, other than the one named.
     *
     * Deduplication means several messages can share one stored file while
     * `files.owner_id` names only one of them. When that one is destroyed,
     * the survivors need the ownership handed over — otherwise the file
     * keeps pointing at a message that no longer exists, and
     * `Service\InboundMessageAccessRegistry` finds no associations to ask
     * about, silently locking out the very people who may read it.
     *
     * @return int|null the message id, or null when nothing holds it any more
     */
    public function findMessageHoldingFile(int $fileId): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT message_id FROM inbound_message_attachments
              WHERE file_id = ? ORDER BY id ASC LIMIT 1'
        );
        $stmt->execute([$fileId]);
        $messageId = $stmt->fetchColumn();

        return $messageId === false ? null : (int) $messageId;
    }

    /**
     * The stored HTML bodies after a given id, decrypted, for a pass that
     * re-cleans what was written before a sanitizing rule changed (issue
     * #1122). A row whose ciphertext cannot be read comes back with a null
     * body, so the pass still moves past it instead of stopping there.
     *
     * @return list<array{id: int, body_html: ?string}>
     */
    public function findHtmlBodiesAfter(int $afterId, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, body_html_encrypted FROM inbound_messages
              WHERE id > ? ORDER BY id ASC
              LIMIT ' . max(1, $limit)
        );
        $stmt->execute([$afterId]);

        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            try {
                $body = $this->encryption->decrypt((string) $row['body_html_encrypted'], 'inbound_messages.body_html');
            } catch (\Core\Security\DecryptionException) {
                $body = null;
            }
            $rows[] = ['id' => (int) $row['id'], 'body_html' => $body];
        }

        return $rows;
    }

    public function updateBodyHtml(int $id, string $bodyHtml): void
    {
        $this->pdo->prepare('UPDATE inbound_messages SET body_html_encrypted = ? WHERE id = ?')
            ->execute([$this->encryption->encrypt($bodyHtml, 'inbound_messages.body_html'), $id]);
    }

    /**
     * Every (file, message) pair an attachment row records, oldest first —
     * what the one-time reprise of `files.owner_type`/`owner_id` walks.
     *
     * @return array<int, array{file_id: int, message_id: int}>
     */
    public function findAttachmentFileOwners(): array
    {
        $stmt = $this->pdo->query(
            'SELECT file_id, message_id FROM inbound_message_attachments
              WHERE file_id IS NOT NULL ORDER BY id ASC'
        );

        if ($stmt === false) {
            return [];
        }

        return array_map(
            static fn(array $row) => [
                'file_id' => (int) $row['file_id'],
                'message_id' => (int) $row['message_id'],
            ],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * A file a consumer re-classified stops being the message's file.
     *
     * The attachment row stays — the message did carry that file and a
     * reader must still be told so — but it stops naming it, and it says
     * why (`AttachmentOmission::RECLASSIFIED`). That is what keeps the
     * retention purge honest: it deletes the stored files its own
     * attachment rows still point at, so a file that has become a document
     * of a booking or a stay is no longer among them and outlives the
     * message by exactly as long as that document does.
     *
     * Doing it the other way round — leaving the row pointing at the file
     * and teaching the purge about every module's document tables — would
     * put knowledge of the consumers back inside this module, which is the
     * one thing §8.58 does not allow.
     *
     * @return int the number of attachment rows released
     */
    public function releaseAttachmentFile(int $messageId, int $fileId): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE inbound_message_attachments
                SET file_id = NULL, omission_reason = ?
              WHERE message_id = ? AND file_id = ?'
        );
        $stmt->execute([AttachmentOmission::RECLASSIFIED->value, $messageId, $fileId]);

        return $stmt->rowCount();
    }

    /**
     * How many stored attachments still point at a file — what tells a
     * caller whether deleting a message may also delete the file, or
     * whether another message deduplicated onto it.
     */
    public function countAttachmentsForFile(int $fileId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM inbound_message_attachments WHERE file_id = ?');
        $stmt->execute([$fileId]);

        return (int) $stmt->fetchColumn();
    }

    // ── The business triage list (§8.58, IT-07) ─────────────────────────

    /**
     * The mail one consumer's own users may sort: what it associated or
     * merely proposed on a reference they can reach, plus — on a mailbox
     * that consumer reads in full — everything else in that box.
     *
     * **Propositions are included, and that is the point.** A proposition
     * exists to be confirmed or dismissed by somebody who knows; a list
     * showing only what the module was already sure about would hide
     * exactly the messages that need a human.
     *
     * **The reference list comes from the caller**, because only the
     * consumer knows which of its own objects this requester may manage —
     * `inbound_mail` has no idea what a booking is (§8.58). An empty list
     * with no full-read mailbox therefore returns nothing, which is the
     * right answer for a manager who manages nothing.
     *
     * @param string[] $ownReferences the references the requester may reach
     * @param int[] $fullReadMailboxIds boxes this consumer reads entirely
     * @return InboundMessage[] newest first, bounded
     */
    public function findForTriage(
        string $consumerId,
        array $ownReferences,
        array $fullReadMailboxIds,
        int $limit,
        bool $dismissed = false
    ): array {
        $scope = $this->triageScope($consumerId, $ownReferences, $fullReadMailboxIds);
        if ($scope === null) {
            return [];
        }

        [$where, $params] = $scope;
        // Set aside is a filter, not a deletion: the same list, asked the
        // other way round, is how a chief puts one back (#174).
        $params[] = $consumerId;

        $stmt = $this->pdo->prepare(
            'SELECT m.* FROM inbound_messages m
              WHERE (' . $where . ')
                AND ' . ($dismissed ? '' : 'NOT ') . 'EXISTS (
                        SELECT 1 FROM inbound_message_dismissals d
                         WHERE d.message_id = m.id AND d.consumer_id = ?
                    )
           ORDER BY m.received_at DESC, m.id DESC
              LIMIT ' . max(1, $limit)
        );
        $stmt->execute($params);

        return $this->hydrateAll($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * « This proposition (`c`) is about a message of the box reserved to
     * its consumer » — the one place a module's users are shown a
     * proposition (D3, D4). On the general box the Staff d'U settles it in
     * « Courrier reçu »; once confirmed it is a link, and visible.
     *
     * Binds two parameters, in this order: `MailboxPurpose::DEDICATED` and
     * the consumer id.
     */
    private static function ownBoxCandidate(): string
    {
        return 'EXISTS (SELECT 1 FROM inbound_messages pm
                          JOIN inbound_mailboxes pb ON pb.id = pm.mailbox_id
                         WHERE pm.id = c.message_id AND pb.purpose = ? AND pb.dedicated_to = ?)';
    }

    /**
     * The predicate « ce message est dans la liste de tri de ce consommateur »,
     * as SQL and its parameters, or null when the answer is « aucun ».
     *
     * Extracted because three callers ask the same question and a second
     * copy of it would be a second answer waiting to disagree: the list
     * itself, the set-aside list, and the check that a message a chief is
     * setting aside is one they could see in the first place.
     *
     * @param string[] $ownReferences
     * @param int[] $fullReadMailboxIds
     * @return array{0: string, 1: list<string|int>}|null
     */
    private function triageScope(string $consumerId, array $ownReferences, array $fullReadMailboxIds): ?array
    {
        $clauses = [];
        $params = [];

        if ($ownReferences !== []) {
            $placeholders = implode(',', array_fill(0, count($ownReferences), '?'));

            $clauses[] = "EXISTS (SELECT 1 FROM inbound_message_links l
                                   WHERE l.message_id = m.id AND l.consumer_id = ?
                                     AND l.business_reference IN ({$placeholders}))";
            $params[] = $consumerId;
            foreach ($ownReferences as $reference) {
                $params[] = $reference;
            }

            // A proposition shows only on the module's own reserved box:
            // on the general box it stays with the Staff d'U (D3).
            $clauses[] = "EXISTS (SELECT 1 FROM inbound_message_candidates c
                                   WHERE c.message_id = m.id AND c.consumer_id = ?
                                     AND c.dismissed_at IS NULL
                                     AND c.business_reference IN ({$placeholders})
                                     AND " . self::ownBoxCandidate() . ')';
            $params[] = $consumerId;
            foreach ($ownReferences as $reference) {
                $params[] = $reference;
            }
            $params[] = MailboxPurpose::DEDICATED->value;
            $params[] = $consumerId;
        }

        if ($fullReadMailboxIds !== []) {
            $placeholders = implode(',', array_fill(0, count($fullReadMailboxIds), '?'));
            $clauses[] = "m.mailbox_id IN ({$placeholders})";
            foreach ($fullReadMailboxIds as $mailboxId) {
                $params[] = (int) $mailboxId;
            }
        }

        return $clauses === [] ? null : [implode(' OR ', $clauses), $params];
    }

    /**
     * Set one message aside for ONE consumer — « ce courrier ne concerne
     * pas les camps » (#174).
     *
     * Scoped by the same predicate the list is: a message this requester
     * could not see is not one they may hide, or a screen could be talked
     * into tidying somebody else's mailbox.
     *
     * **It protects nothing** (A3). No retention query reads this table,
     * so a set-aside message is removed on exactly the day it would have
     * been removed anyway — « écarter » must not quietly mean
     * « conserver ».
     *
     * Idempotent: pressing the button twice is one row and no error.
     *
     * @param string[] $ownReferences
     * @param int[] $fullReadMailboxIds
     */
    public function dismissMessageForConsumer(
        string $consumerId,
        array $ownReferences,
        array $fullReadMailboxIds,
        int $messageId,
        ?int $userAccountId = null
    ): bool {
        if (!$this->isInTriageScope($consumerId, $ownReferences, $fullReadMailboxIds, $messageId)) {
            return false;
        }

        // A message this consumer already filed under one of its own
        // objects is not one to hide: it leaves the list by being
        // detached, and the screen only offers the button on an
        // unattached row. Enforced HERE and not in the template, because a
        // rule only a view knows is a rule a POST does not have to obey.
        if ($this->hasLinkForConsumer($messageId, $consumerId)) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO inbound_message_dismissals (message_id, consumer_id, dismissed_by_user_account_id)
             VALUES (?, ?, ?)'
        );

        try {
            $stmt->execute([$messageId, $consumerId, $userAccountId]);
        } catch (\PDOException $e) {
            // The unique index caught the same decision made twice — two
            // chiefs on the same list, or a double click. That is the
            // state the caller asked for, so it is not an error. Spelled
            // as a catch rather than an `ON DUPLICATE KEY`, which SQLite —
            // the test database — spells differently (see addLink()).
            //
            // Narrowed to the integrity violation on purpose: a connection
            // that dropped or a lock that timed out wrote no row, and
            // answering « c'est fait » to those would put « Courrier
            // écarté » on the screen of a chief whose message is still
            // there. That is the same class of silence this whole change
            // is about.
            if (self::isDuplicateKey($e)) {
                return true;
            }

            throw $e;
        }

        return true;
    }

    /** SQLSTATE 23000: the row is already there, on MySQL and on SQLite alike. */
    private static function isDuplicateKey(\PDOException $e): bool
    {
        return $e->getCode() === '23000';
    }

    /** Whether this consumer has filed this message under one of its own objects. */
    private function hasLinkForConsumer(int $messageId, string $consumerId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM inbound_message_links WHERE message_id = ? AND consumer_id = ? LIMIT 1'
        );
        $stmt->execute([$messageId, $consumerId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Put one back in the list. The undo half, and the reason a dismissal
     * is a row rather than a deletion.
     *
     * **Scoped exactly as setting aside is**, and the asymmetry was a real
     * hole: deleting by (message, consumer) alone let any chief of any
     * unit-adjacent scope name an id and change what somebody else's
     * triage list shows. An id in a URL is not an authorization
     * (SECURITY.md §3), and « ça ne fait que ré-afficher » is exactly the
     * reasoning that makes an IDOR ship.
     *
     * @param string[] $ownReferences
     * @param int[] $fullReadMailboxIds
     */
    public function restoreMessageForConsumer(
        string $consumerId,
        array $ownReferences,
        array $fullReadMailboxIds,
        int $messageId
    ): bool {
        if (!$this->isInTriageScope($consumerId, $ownReferences, $fullReadMailboxIds, $messageId)) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'DELETE FROM inbound_message_dismissals WHERE message_id = ? AND consumer_id = ?'
        );
        $stmt->execute([$messageId, $consumerId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Whether this message is in this consumer's triage list for these
     * references — what a person may file (`InboundMailService::attach()`,
     * #1519), the same predicate as the list itself.
     *
     * @param string[] $ownReferences
     * @param int[] $fullReadMailboxIds
     */
    public function isInTriageScopeFor(
        string $consumerId,
        array $ownReferences,
        array $fullReadMailboxIds,
        int $messageId
    ): bool {
        return $this->isInTriageScope($consumerId, $ownReferences, $fullReadMailboxIds, $messageId);
    }

    /**
     * @param string[] $ownReferences
     * @param int[] $fullReadMailboxIds
     */
    private function isInTriageScope(
        string $consumerId,
        array $ownReferences,
        array $fullReadMailboxIds,
        int $messageId
    ): bool {
        $scope = $this->triageScope($consumerId, $ownReferences, $fullReadMailboxIds);
        if ($scope === null) {
            return false;
        }

        [$where, $params] = $scope;
        $params[] = $messageId;

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM inbound_messages m WHERE (' . $where . ') AND m.id = ? LIMIT 1'
        );
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * How many messages this consumer has set aside — what lets a screen
     * offer the « écartés » filter only when there is something in it.
     *
     * @param string[] $ownReferences
     * @param int[] $fullReadMailboxIds
     */
    public function countDismissedForConsumer(
        string $consumerId,
        array $ownReferences,
        array $fullReadMailboxIds
    ): int {
        $scope = $this->triageScope($consumerId, $ownReferences, $fullReadMailboxIds);
        if ($scope === null) {
            return 0;
        }

        [$where, $params] = $scope;
        $params[] = $consumerId;

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM inbound_messages m
              WHERE (' . $where . ')
                AND EXISTS (
                        SELECT 1 FROM inbound_message_dismissals d
                         WHERE d.message_id = m.id AND d.consumer_id = ?
                    )'
        );
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * One consumer's still-standing propositions on a set of messages, so a
     * triage screen can render them without querying inside its own loop.
     *
     * Scoped to the consumer: another module's propositions on the same
     * message are not this screen's business, and showing them would leak
     * one module's guesses into another's audience. And scoped to the
     * consumer's own reserved box: a proposition about a message of the
     * general box is the Staff d'U's to settle in « Courrier reçu », never
     * shown to the module (D3).
     *
     * @param int[] $messageIds
     * @return array<int, MessageCandidate[]>
     */
    public function findCandidatesForConsumer(array $messageIds, string $consumerId): array
    {
        if ($messageIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT c.* FROM inbound_message_candidates c
              WHERE c.message_id IN ({$placeholders}) AND c.consumer_id = ? AND c.dismissed_at IS NULL
                AND " . self::ownBoxCandidate() . '
           ORDER BY c.id ASC'
        );
        $stmt->execute([...$messageIds, $consumerId, MailboxPurpose::DEDICATED->value, $consumerId]);

        $byMessage = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $byMessage[(int) $row['message_id']][] = new MessageCandidate(
                businessReference: (string) $row['business_reference'],
                label: $this->encryption->decrypt(
                    (string) $row['evidence_label_encrypted'],
                    'inbound_message_candidates.evidence_label'
                ),
                evidenceType: (string) $row['evidence_type'],
                explanation: $this->encryption->decrypt(
                    (string) $row['evidence_explanation_encrypted'],
                    'inbound_message_candidates.evidence_explanation'
                ),
                attachmentId: (int) $row['attachment_id'],
                id: (int) $row['id'],
                consumerId: (string) $row['consumer_id']
            );
        }

        return $byMessage;
    }

    // ── The general mailbox (§8.58, IT-06) ──────────────────────────────

    /**
     * One page of the unit's whole mail, newest first.
     *
     * **Cursor pagination, never OFFSET** (A13). This table grows without
     * bound; `LIMIT 40 OFFSET 8000` makes MariaDB walk eight thousand rows
     * to throw them away, and the page a chef d'unité opens least often is
     * the one that gets slowest. The cursor is the pair `(received_at, id)`
     * rather than `received_at` alone, because two messages can share a second
     * — a mailing list delivering a batch does it routinely — and a cursor
     * on the timestamp alone would skip every message after the first of
     * that second, permanently and invisibly.
     *
     * **There is no full-text search here, deliberately** (D16). Searching
     * an encrypted column means either decrypting the whole table on every
     * keystroke or keeping a plaintext index of everything anybody ever
     * wrote to the unit. The filters below are all metadata, which is what
     * the blind indexes and the plain columns already allow.
     *
     * @param array{mailbox_id?: int|null, association?: string, include_bulk?: bool} $filters
     * @param array{received_at: string, id: int}|null $after the last row of the previous page
     * @return InboundMessage[]
     */
    public function findPage(array $filters, ?array $after, int $limit): array
    {
        [$where, $params] = $this->pageConditions($filters, $after);

        $stmt = $this->pdo->prepare(
            'SELECT m.* FROM inbound_messages m
              WHERE ' . implode(' AND ', $where) . '
           ORDER BY m.received_at DESC, m.id DESC
              LIMIT ' . max(1, $limit)
        );
        $stmt->execute($params);

        return $this->hydrateAll($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * How many messages that same filter matches, ignoring the cursor.
     *
     * What tells « voilà tout mon courrier » from « le filtre en cache deux
     * cents ». The page opens on « Sans association », and without a number
     * beside each choice there is nothing on screen to say so — a reader
     * concludes, reasonably, that every message they have is unattached.
     *
     * @param array{mailbox_id?: ?int, association?: string, include_bulk?: bool} $filters
     */
    public function countPage(array $filters): int
    {
        [$where, $params] = $this->pageConditions($filters, null);

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM inbound_messages m WHERE ' . implode(' AND ', $where)
        );
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * The one place the listing's WHERE is built, so the count and the page
     * can never disagree about what the filter means.
     *
     * @param array{mailbox_id?: ?int, association?: string, include_bulk?: bool} $filters
     * @param array{received_at: string, id: int}|null $after
     * @return array{0: string[], 1: array<int, mixed>}
     */
    private function pageConditions(array $filters, ?array $after): array
    {
        $where = ['1 = 1'];
        $params = [];

        if (($filters['mailbox_id'] ?? null) !== null) {
            $where[] = 'm.mailbox_id = ?';
            $params[] = (int) $filters['mailbox_id'];
        }

        $association = (string) ($filters['association'] ?? 'all');
        if ($association === 'none') {
            // « Sans association » means nothing points at it AND nothing
            // has been proposed about it — a message with a proposition
            // waiting is not unattended, it is waiting for somebody.
            $where[] = 'NOT EXISTS (SELECT 1 FROM inbound_message_links l WHERE l.message_id = m.id)';
            $where[] = 'NOT EXISTS (SELECT 1 FROM inbound_message_candidates c
                                     WHERE c.message_id = m.id AND c.dismissed_at IS NULL)';
        } elseif ($association === 'some') {
            $where[] = 'EXISTS (SELECT 1 FROM inbound_message_links l WHERE l.message_id = m.id)';
        } elseif ($association === 'proposed') {
            // « Avec proposition » is the pile somebody is being asked
            // about: a standing proposition, whatever else the message
            // carries. Without this filter the chief had to open each
            // message to find out whether a module was waiting on them.
            $where[] = 'EXISTS (SELECT 1 FROM inbound_message_candidates c
                                 WHERE c.message_id = m.id AND c.dismissed_at IS NULL)';
        }

        if (($filters['include_bulk'] ?? false) !== true) {
            $where[] = 'm.is_bulk = 0';
        }

        if ($after !== null) {
            // Strictly "older than the last row shown", by the same pair the
            // ORDER BY uses, or the page boundary repeats or skips a row.
            $where[] = '(m.received_at < ? OR (m.received_at = ? AND m.id < ?))';
            $params[] = $after['received_at'];
            $params[] = $after['received_at'];
            $params[] = $after['id'];
        }

        return [$where, $params];
    }

    /**
     * How many messages the box holds that nobody has looked at yet — the
     * figure the attention page shows.
     *
     * A count, never a listing: an attention point says how many and where
     * to go, never who wrote or what about (§8.6).
     */
    public function countUnassociated(bool $includeBulk = false): int
    {
        $sql = 'SELECT COUNT(*) FROM inbound_messages m
                 WHERE NOT EXISTS (SELECT 1 FROM inbound_message_links l WHERE l.message_id = m.id)
                   AND NOT EXISTS (SELECT 1 FROM inbound_message_candidates c
                                    WHERE c.message_id = m.id AND c.dismissed_at IS NULL)';
        if (!$includeBulk) {
            $sql .= ' AND m.is_bulk = 0';
        }

        $stmt = $this->pdo->query($sql);

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    /**
     * How many messages wait for the Staff d'U to confirm a proposition:
     * a proposition standing that no module's users are shown — one about a
     * message of the general box (rule A, §8.58) — whatever links the
     * message already carries: Camps confirmed does not settle a Rental
     * proposition still pending. Without this count they would sit in
     * « Courrier reçu » unnoticed: `countUnassociated()` leaves out what
     * carries a proposition, and the modules' own counts leave out the
     * general box. Every message counted here is listed by the page's
     * « Avec proposition » filter, which takes a standing proposition
     * whatever else the message carries.
     */
    public function countAwaitingStaffConfirmation(bool $includeBulk = false): int
    {
        $sql = 'SELECT COUNT(*) FROM inbound_messages m
                 WHERE EXISTS (SELECT 1 FROM inbound_message_candidates c
                                WHERE c.message_id = m.id AND c.dismissed_at IS NULL
                                  AND NOT EXISTS (SELECT 1 FROM inbound_mailboxes pb
                                                   WHERE pb.id = m.mailbox_id AND pb.purpose = ?
                                                     AND pb.dedicated_to = c.consumer_id))';
        if (!$includeBulk) {
            $sql .= ' AND m.is_bulk = 0';
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([MailboxPurpose::DEDICATED->value]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Hydrate a set of rows read without a business reference — the
     * general mailbox's shape, where a message is not being looked at
     * through any one association.
     *
     * `consumerId` and `businessReference` on the result are the FIRST
     * association the message carries, or empty strings when it carries
     * none. They mean « l'angle par lequel on regarde », and here there is
     * no angle; `$links` is the honest answer and is always complete.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return InboundMessage[]
     */
    private function hydrateAll(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn(array $row) => (int) $row['id'], $rows);
        $attachments = $this->findAttachmentsFor($ids);
        $links = $this->findLinksFor($ids);
        $omitted = $this->findOmittedAttachmentsFor($ids);

        return array_map(
            function (array $row) use ($attachments, $links, $omitted) {
                $id = (int) $row['id'];
                $own = $links[$id] ?? [];

                return $this->hydrate(
                    $row,
                    $attachments[$id] ?? [],
                    $own,
                    $own[0]->consumerId ?? '',
                    $own[0]->businessReference ?? '',
                    $omitted[$id] ?? []
                );
            },
            $rows
        );
    }

    /** How many messages the general list is hiding as automatic mail. */
    public function countBulk(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM inbound_messages WHERE is_bulk = 1');

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    /**
     * One message, whatever it is associated with — the general mailbox's
     * own read.
     *
     * Deliberately NOT on `Api\InboundMailInterface`: that contract is
     * scoped to one consumer and one business reference on every call, and
     * an unscoped read reachable from another module is exactly how a
     * manager's access to one booking becomes a window onto the unit's
     * whole mailbox (§7.11). This one stays here, behind a route the Chef
     * d'Unité alone can reach.
     */
    public function findAnyById(int $messageId): ?InboundMessage
    {
        return $this->findAnyForAnalysis($messageId);
    }

    // ── Retention and quota ─────────────────────────────────────────────

    /**
     * True, on the `m` row, for a received message whose sender nobody
     * vouched for (issue #1912).
     *
     * A row with no `sender_auth` predates the reading (#1964) and may well
     * never have been checked at all: it is not judged unverified. Deleting
     * on a missing reading would empty an archive on the first night.
     */
    private const UNVERIFIED_SQL = "(m.direction <> 'sent' AND m.sender_verified = 0 AND m.sender_auth IS NOT NULL)";

    /**
     * What still protects the `m` row from both purges (issue #1912): an
     * association a person made, or one the site's own signed reply address
     * made; for a verified sender, any association.
     *
     * For an unverified sender nothing automatic protects. Anybody can make
     * a module file their mail, and a flood so « filed » was never purged:
     * each full quota then took the unit's own unfiled mail instead.
     *
     * **A proposition is not an association, and protects nothing** (issue
     * #2040), whoever sent the message. « Verified » only says that the
     * receiving server vouches for the domain, which a free mailbox gets
     * too: a receipt quoting the unit's IBAN was enough to be proposed, and
     * so kept for ever. Confirming a proposition makes an association, in
     * the name of whoever confirmed it, and that one protects.
     */
    private const UNPROTECTED_SQL = "NOT EXISTS (
                    SELECT 1 FROM inbound_message_links l
                     WHERE l.message_id = m.id
                       AND (" . self::DECIDED_LINK_SQL . ' OR NOT ' . self::UNVERIFIED_SQL . ')
                )';

    /** True, on the `l` row, for an association a person or a signed reply address made. */
    private const DECIDED_LINK_SQL = "(l.created_by_user_account_id IS NOT NULL
                            OR l.link_origin IN ('manual', 'reply_address'))";

    /**
     * The messages nothing protects (`UNPROTECTED_SQL`), old enough to go.
     *
     * **Two clocks, and the later one wins** (A4):
     *
     * - `received_at + retention` — the retention is measured on when the
     *   mail server received the message, never on when its last
     *   association was removed. A message from 2024 that somebody detaches
     *   today does not thereby earn a fresh 90 days. And never on the
     *   sender's `Date:` (issue #1534): a message dated 2090 by its sender
     *   used to be kept for ever, one dated 2001 purged the night it
     *   arrived.
     * - `last_unlinked_at + 30 days` — but it does earn a floor. Detaching
     *   a three-year-old message by mistake must not make it disappear on
     *   the next nightly purge, with no window to notice.
     *
     * A row whose `received_at` is still NULL — stored before the column
     * existed, and not yet reached by `backfillReceivedAt()` — matches
     * nothing here: it waits for its date rather than being judged without
     * one.
     *
     * No proposition protects anything, standing or set aside (A3, issue
     * #2040): only an association does. `inbound_message_dismissals` — a chief
     * setting the whole MESSAGE aside (#174) — is absent from this query
     * for exactly the same reason, and its absence is deliberate rather
     * than an omission: a chief tidying their list must not be silently
     * extending the retention of mail nobody wants.
     *
     * @return int[] oldest first, bounded
     */
    public function findPurgeableMessageIds(
        \DateTimeImmutable $now,
        int $retentionDays,
        int $limit,
        int $offset = 0
    ): array {
        $receivedBefore = $now->modify('-' . max(0, $retentionDays) . ' days')->format('Y-m-d H:i:s');
        $unlinkedBefore = $now->modify('-' . self::UNLINK_GRACE_DAYS . ' days')->format('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'SELECT m.id
               FROM inbound_messages m
              WHERE m.received_at < ?
                AND (m.last_unlinked_at IS NULL OR m.last_unlinked_at < ?)
                AND ' . self::UNPROTECTED_SQL . '
           ORDER BY m.received_at ASC, m.id ASC
              LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset)
        );
        $stmt->execute([$receivedBefore, $unlinkedBefore]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * What the quota's emergency purge may remove, in the order it removes
     * it (D5, issue #1534): messages nothing protects (`UNPROTECTED_SQL`),
     * each with the bytes deleting it would actually free.
     *
     * Deliberately NOT the same query as the retention purge: this one
     * ignores both clocks, because the disk is full now. But it no longer
     * goes by age alone, which is what let a sender empty the unit's mail —
     * twenty messages dated 2090 sorted last, so every refusal took the
     * unit's own oldest messages instead. The order is:
     *
     * 1. **Messages received before $recentSince first.** Mail of the last
     *    few days has not been read yet; it goes only once nothing older is
     *    left. With the intake budget (`MailboxSyncService`) a flood cannot
     *    fill the quota in a day, so by the time it is full the flood is no
     *    longer « recent » either.
     * 2. **The heaviest first.** A purge exists to free bytes: one message
     *    carrying 15 Mo is one message lost, where fifty light ones would
     *    free less. Whoever filled the disk is, by construction, whoever
     *    sent the most bytes.
     * 3. Then the oldest, then the lowest id, so the order is total.
     *
     * **Only messages whose deletion frees something.** A message without
     * a kept attachment, or whose files another message also holds
     * (deduplication), frees nothing on the disk the quota measures:
     * deleting it would lose mail for no gain.
     *
     * @return list<array{id: int, freed_bytes: int}>
     */
    public function findEmergencyPurgeCandidates(
        \DateTimeImmutable $recentSince,
        int $limit,
        int $offset = 0
    ): array {
        $stmt = $this->pdo->prepare(
            'SELECT m.id, SUM(a.size_bytes) AS freed_bytes,
                    CASE WHEN m.received_at >= ? THEN 1 ELSE 0 END AS is_recent
               FROM inbound_messages m
               JOIN (SELECT DISTINCT message_id, file_id, size_bytes
                       FROM inbound_message_attachments
                      WHERE file_id IS NOT NULL) a ON a.message_id = m.id
              WHERE ' . self::UNPROTECTED_SQL . '
                AND NOT EXISTS (
                        SELECT 1 FROM inbound_message_attachments o
                         WHERE o.file_id = a.file_id AND o.message_id <> m.id
                    )
           GROUP BY m.id, m.received_at
             HAVING SUM(a.size_bytes) > 0
           ORDER BY is_recent ASC, freed_bytes DESC, m.received_at ASC, m.id ASC
              LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset)
        );
        $stmt->execute([$recentSince->format('Y-m-d H:i:s')]);

        return array_map(
            static fn(array $row): array => ['id' => (int) $row['id'], 'freed_bytes' => (int) $row['freed_bytes']],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * Bytes charged to the intake budget since $since by one box, or by one
     * sender in that box (issue #1534) — what the budget compares against
     * before a write.
     *
     * Counted on `inbound_message_attachments.intake_charged_at`, the
     * moment the synchronisation wrote the file, and only for rows it
     * charged: a copy deduplicated onto a file already held, mail the box
     * sent and a first read's history never are. Not on the message's
     * reception date: a pass running a day behind writes a flood whose
     * reception dates are all older than the window, and would never see
     * it. The sender is matched on the blind index of its `From:`, an
     * address the sender changes at will — which is why the box has a
     * budget of its own as well.
     */
    public function intakeBytesChargedSince(
        int $mailboxId,
        \DateTimeImmutable $since,
        ?string $fromEmail = null
    ): int {
        $sql = 'SELECT COALESCE(SUM(a.size_bytes), 0)
                  FROM inbound_message_attachments a
                  JOIN inbound_messages m ON m.id = a.message_id
                 WHERE m.mailbox_id = ?
                   AND a.intake_charged_at >= ?';
        $params = [$mailboxId, $since->format('Y-m-d H:i:s')];
        if ($fromEmail !== null) {
            $sql .= ' AND m.from_email_blind_index = ?';
            $params[] = $this->encryption->blindIndex(EncryptionService::normalizeEmailForIndex($fromEmail), 'email');
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Give every message stored before `received_at` existed the only
     * reception date this site recorded for it: `created_at`, the moment
     * it was stored (issue #1534).
     *
     * Idempotent, and cheap once done — the index on `received_at` finds
     * the NULLs without reading the table. Run once by the reprise in
     * `public/index.php`, and again by the nightly purge before it reads,
     * so a purge reached before any page load still judges every row.
     *
     * @return int the number of rows dated
     */
    public function backfillReceivedAt(): int
    {
        $stmt = $this->pdo->prepare('UPDATE inbound_messages SET received_at = created_at WHERE received_at IS NULL');
        $stmt->execute();

        return $stmt->rowCount();
    }

    /**
     * Delete a message only if nothing points at it, the check and the
     * delete in one transaction (issue #1534, « Supprimer ce message »).
     *
     * The message row is locked first (`FOR UPDATE`; nothing on SQLite,
     * which has one writer anyway). An association or a proposition written
     * meanwhile takes the same row through its foreign key, so it either
     * committed before the lock — and the check, read after it, sees it
     * and refuses — or waits for the delete and finds no message. A link
     * filed a moment earlier is never deleted along with the message.
     */
    public function deleteMessageIfUnclaimed(int $messageId): bool
    {
        $forUpdate = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';

        return TransactionScope::run($this->pdo, function () use ($messageId, $forUpdate): bool {
            $lock = $this->pdo->prepare('SELECT id FROM inbound_messages WHERE id = ?' . $forUpdate);
            $lock->execute([$messageId]);
            if ($lock->fetchColumn() === false) {
                return false;
            }

            // Locking reads, not the snapshot: a caller already inside a
            // transaction may hold one older than a link committed since.
            $links = $this->pdo->prepare(
                'SELECT COUNT(*) FROM inbound_message_links WHERE message_id = ?' . $forUpdate
            );
            $links->execute([$messageId]);
            $candidates = $this->pdo->prepare(
                'SELECT COUNT(*) FROM inbound_message_candidates
                  WHERE message_id = ? AND dismissed_at IS NULL' . $forUpdate
            );
            $candidates->execute([$messageId]);
            if ((int) $links->fetchColumn() > 0 || (int) $candidates->fetchColumn() > 0) {
                return false;
            }

            return $this->deleteMessage($messageId);
        });
    }

    /**
     * Delete a message only if nothing protects it (`UNPROTECTED_SQL`)
     * when the delete runs — what both purges use.
     *
     * They pick their messages first and delete them one by one after, and
     * a proposition confirmed in between has already been answered « message
     * rattaché ». The lock and the locking read are those of
     * `deleteMessageIfUnclaimed()`, for the same reasons; the rule differs,
     * because a standing proposition does not stop a purge (issue #2040).
     */
    public function deleteMessageIfUnprotected(int $messageId): bool
    {
        $forUpdate = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';

        return TransactionScope::run($this->pdo, function () use ($messageId, $forUpdate): bool {
            $lock = $this->pdo->prepare(
                'SELECT CASE WHEN ' . self::UNVERIFIED_SQL . ' THEN 1 ELSE 0 END
                   FROM inbound_messages m WHERE m.id = ?' . $forUpdate
            );
            $lock->execute([$messageId]);
            $unverified = $lock->fetchColumn();
            if ($unverified === false) {
                return false;
            }

            $links = $this->pdo->prepare(
                'SELECT COUNT(*) FROM inbound_message_links l WHERE l.message_id = ?'
                . ((int) $unverified === 1 ? ' AND ' . self::DECIDED_LINK_SQL : '') . $forUpdate
            );
            $links->execute([$messageId]);

            return (int) $links->fetchColumn() === 0 && $this->deleteMessage($messageId);
        });
    }

    /**
     * The modules that hold an association with this message.
     *
     * @return string[]
     */
    public function findLinkConsumerIds(int $messageId): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT consumer_id FROM inbound_message_links WHERE message_id = ?');
        $stmt->execute([$messageId]);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Whether a message is one nothing points at: no association, and no
     * proposition still standing — the only ones a chef d'unité may delete
     * by hand (issue #1534). Stricter than what the purges may take
     * (`UNPROTECTED_SQL`): a person deleting one message is not a flood.
     */
    public function isUnclaimed(int $messageId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM inbound_messages m
              WHERE m.id = ?
                AND NOT EXISTS (SELECT 1 FROM inbound_message_links l WHERE l.message_id = m.id)
                AND NOT EXISTS (
                        SELECT 1 FROM inbound_message_candidates c
                         WHERE c.message_id = m.id AND c.dismissed_at IS NULL
                    )'
        );
        $stmt->execute([$messageId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * How many bytes this module's attachments occupy.
     *
     * Summed over the ROWS that actually kept a file. Counting the omitted
     * ones would make a box that is refusing writes look ever fuller, and
     * the quota would never let go.
     *
     * DISTINCT on the file id: deduplication means several attachment rows
     * legitimately share one stored file, and counting it once per row
     * would inflate the figure until the quota fired on space nobody uses.
     */
    /**
     * How many messages each mailbox holds — the figure the configuration
     * screen shows next to each box.
     *
     * A count per box, never a listing: this repository deliberately offers
     * no unscoped read of message content (§7.11), and a superadmin screen
     * about hosts and ports is not where that would start.
     *
     * @return array<int, int> keyed by mailbox id
     */
    public function countByMailbox(): array
    {
        $stmt = $this->pdo->query(
            'SELECT mailbox_id, COUNT(*) AS total FROM inbound_messages GROUP BY mailbox_id'
        );

        if ($stmt === false) {
            return [];
        }

        $counts = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['mailbox_id']] = (int) $row['total'];
        }

        return $counts;
    }

    public function totalStoredBytes(): int
    {
        $stmt = $this->pdo->query(
            'SELECT COALESCE(SUM(size_bytes), 0) FROM (
                 SELECT DISTINCT file_id, size_bytes
                   FROM inbound_message_attachments
                  WHERE file_id IS NOT NULL
             ) AS kept'
        );

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    // ── One-time reprise ────────────────────────────────────────────────

    /**
     * Drop the associations that pointed at a **reserved reference**
     * rather than at a real business object.
     *
     * Camps had one: `unsorted`, a bucket masquerading as a stay. Removing
     * the rows is the whole migration — the messages themselves stay
     * exactly where they are, become "nothing points at this", and fall
     * under the module's own retention, which is what they should have
     * been under all along. Nothing is deleted here.
     *
     * Idempotent: a second run finds no rows and reports 0.
     *
     * @return int the number of associations removed
     */
    public function dropReservedReference(string $consumerId, string $reference): int
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM inbound_message_links WHERE consumer_id = ? AND business_reference = ?'
        );
        $stmt->execute([$consumerId, $reference]);

        return $stmt->rowCount();
    }

    /**
     * Turn every message's legacy `consumer_id`/`business_reference`/
     * `link_origin` triplet into a row of `inbound_message_links`.
     *
     * Runs once per installation, guarded by a setting in the composition
     * root — the `member_section_periods_backfilled` shape. Idempotent
     * regardless: `addLink()` refuses to create an association that already
     * exists, so a second run writes nothing and reports 0.
     *
     * Returns -1 when the legacy columns are already gone, which is both a
     * fresh installation and an installation that has passed the release
     * dropping them. Neither is an error and neither has anything to do.
     */
    public function backfillLinks(): int
    {
        try {
            $stmt = $this->pdo->query(
                'SELECT id, consumer_id, business_reference, link_origin FROM inbound_messages
                  WHERE consumer_id IS NOT NULL AND consumer_id <> \'\''
            );
        } catch (\PDOException) {
            return -1;
        }

        if ($stmt === false) {
            return -1;
        }

        $created = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $origin = LinkOrigin::tryFrom((string) $row['link_origin']);
            if ($origin === null) {
                // An origin this build no longer knows. The association is
                // real and must survive; only the label for how it was
                // decided is lost, and 'sender' is the honest floor —
                // never presented as certain.
                $origin = LinkOrigin::SENDER;
            }

            if ($this->addLink(
                (int) $row['id'],
                (string) $row['consumer_id'],
                (string) $row['business_reference'],
                $origin
            )) {
                $created++;
            }
        }

        return $created;
    }

    // ── Hydration ───────────────────────────────────────────────────────

    /**
     * @param int[] $messageIds
     * @return array<int, InboundAttachment[]>
     */
    private function findAttachmentsFor(array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM inbound_message_attachments WHERE message_id IN ({$placeholders}) ORDER BY id ASC"
        );
        $stmt->execute($messageIds);

        $byMessage = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            // An omitted attachment has no file to point at, so it is not
            // an InboundAttachment at all — see findOmittedAttachmentsFor().
            if ($row['file_id'] === null || $row['omission_reason'] !== null) {
                continue;
            }

            $byMessage[(int) $row['message_id']][] = new InboundAttachment(
                id: (int) $row['id'],
                messageId: (int) $row['message_id'],
                fileId: (int) $row['file_id'],
                filename: $this->encryption->decrypt(
                    (string) $row['filename_encrypted'],
                    'inbound_message_attachments.filename'
                ),
                mimeType: (string) $row['mime_type'],
                sizeBytes: (int) $row['size_bytes'],
                contentHash: (string) $row['content_hash']
            );
        }

        return $byMessage;
    }

    /**
     * @param int[] $messageIds
     * @return array<int, OmittedAttachment[]>
     */
    private function findOmittedAttachmentsFor(array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM inbound_message_attachments
              WHERE message_id IN ({$placeholders}) AND omission_reason IS NOT NULL
           ORDER BY id ASC"
        );
        $stmt->execute($messageIds);

        $byMessage = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $reason = AttachmentOmission::tryFrom((string) $row['omission_reason']);
            if ($reason === null) {
                // A reason this build no longer knows. The honest fallback
                // is the one that says least: something went wrong at
                // write time.
                $reason = AttachmentOmission::STORAGE_ERROR;
            }

            $byMessage[(int) $row['message_id']][] = new OmittedAttachment(
                id: (int) $row['id'],
                messageId: (int) $row['message_id'],
                filename: $this->encryption->decrypt(
                    (string) $row['filename_encrypted'],
                    'inbound_message_attachments.filename'
                ),
                mimeType: (string) $row['mime_type'],
                sizeBytes: (int) $row['size_bytes'],
                reason: $reason
            );
        }

        return $byMessage;
    }

    /**
     * @param int[] $messageIds
     * @return array<int, MessageLink[]>
     */
    private function findLinksFor(array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM inbound_message_links WHERE message_id IN ({$placeholders}) ORDER BY id ASC"
        );
        $stmt->execute($messageIds);

        $byMessage = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $byMessage[(int) $row['message_id']][] = new MessageLink(
                consumerId: (string) $row['consumer_id'],
                businessReference: (string) $row['business_reference'],
                origin: LinkOrigin::tryFrom((string) $row['link_origin']) ?? LinkOrigin::SENDER,
                attachmentId: (int) $row['attachment_id'],
                createdByUserAccountId: $row['created_by_user_account_id'] !== null
                    ? (int) $row['created_by_user_account_id']
                    : null,
                createdAt: DateInput::fromStorage((string) $row['created_at'])
            );
        }

        return $byMessage;
    }

    /**
     * A Message-ID is not personal data the way an address is, but it can
     * carry one — plenty of servers build it from the sender's local part —
     * so it is indexed through the same keyed blind index as everything
     * else rather than a bare hash.
     */
    /**
     * The `sender_auth` value to write. The flag decides trust, so a
     * verified message is always written 'verified' and a reading that
     * claims it for an unverified one is dropped (stored as unknown, NULL);
     * no reading at all is NULL.
     */
    private static function senderAuthColumn(bool $senderVerified, ?SenderAuthentication $reading): ?string
    {
        if ($senderVerified) {
            return SenderAuthentication::Verified->value;
        }

        return $reading === null || $reading === SenderAuthentication::Verified
            || $reading === SenderAuthentication::Unknown
            ? null
            : $reading->value;
    }

    /**
     * Whether the stored message said what $contentIdentity says (issue
     * #1912) — null when it was stored before the fingerprint existed, or
     * no longer exists.
     */
    public function matchesContent(int $messageId, string $contentIdentity): ?bool
    {
        $stmt = $this->pdo->prepare('SELECT content_blind_index FROM inbound_messages WHERE id = ?');
        $stmt->execute([$messageId]);
        $stored = $stmt->fetchColumn();

        if (!is_string($stored) || $stored === '') {
            return null;
        }

        return hash_equals($stored, $this->contentIndex($contentIdentity));
    }

    private function contentIndex(string $contentIdentity): string
    {
        return $this->encryption->blindIndex($contentIdentity, 'inbound_message_content');
    }

    private function messageIdIndex(string $messageId): string
    {
        return $this->encryption->blindIndex(strtolower(trim($messageId, "<> \t")), 'inbound_message_id');
    }

    /**
     * @param array<string, mixed> $row
     * @param InboundAttachment[] $attachments
     * @param MessageLink[] $links
     * @param OmittedAttachment[] $omittedAttachments
     */
    private function hydrate(
        array $row,
        array $attachments,
        array $links,
        string $consumerId,
        string $businessReference,
        array $omittedAttachments = []
    ): InboundMessage {
        $toEmails = [];
        if ($row['to_emails_encrypted'] !== null) {
            $toEmails = array_values(array_filter(
                explode(
                    "\n",
                    $this->encryption->decrypt((string) $row['to_emails_encrypted'], 'inbound_messages.to_emails')
                ),
                static fn(string $email) => $email !== ''
            ));
        }

        return new InboundMessage(
            id: (int) $row['id'],
            mailboxId: (int) $row['mailbox_id'],
            consumerId: $consumerId,
            businessReference: $businessReference,
            linkOrigin: $this->scopedOrigin($links, $consumerId, $businessReference),
            subject: $this->encryption->decrypt((string) $row['subject_encrypted'], 'inbound_messages.subject'),
            fromEmail: $this->encryption->decrypt((string) $row['from_email_encrypted'], 'inbound_messages.from_email'),
            fromName: $row['from_name_encrypted'] !== null
                ? $this->encryption->decrypt((string) $row['from_name_encrypted'], 'inbound_messages.from_name')
                : null,
            messageId: $this->encryption->decrypt((string) $row['message_id_encrypted'], 'inbound_messages.message_id'),
            inReplyTo: $row['in_reply_to_encrypted'] !== null
                ? $this->encryption->decrypt((string) $row['in_reply_to_encrypted'], 'inbound_messages.in_reply_to')
                : null,
            sentAt: DateInput::requireFromStorage((string) $row['sent_at'], 'sent_at'),
            bodyText: $this->encryption->decrypt((string) $row['body_text_encrypted'], 'inbound_messages.body_text'),
            bodyHtml: $this->encryption->decrypt((string) $row['body_html_encrypted'], 'inbound_messages.body_html'),
            toEmails: $toEmails,
            attachments: $attachments,
            links: $links,
            omittedAttachments: $omittedAttachments,
            rawHeaders: ($row['raw_headers_encrypted'] ?? null) !== null
                ? $this->encryption->decrypt((string) $row['raw_headers_encrypted'], 'inbound_messages.raw_headers')
                : null,
            isBulk: (bool) ($row['is_bulk'] ?? false),
            direction: MessageDirection::tryFrom((string) ($row['direction'] ?? '')) ?? MessageDirection::RECEIVED,
            senderVerified: (bool) ($row['sender_verified'] ?? false),
            senderAuthentication: SenderAuthentication::fromStorage(
                (bool) ($row['sender_verified'] ?? false),
                isset($row['sender_auth']) ? (string) $row['sender_auth'] : null
            ),
            // The server's reception date (issue #1534); `created_at` for a
            // row the reprise has not dated yet, which is what it will get.
            receivedAt: isset($row['received_at'])
                ? DateInput::fromStorage((string) $row['received_at'])
                : (isset($row['created_at']) ? DateInput::fromStorage((string) $row['created_at']) : null),
            unreadReason: UnreadReason::tryFrom((string) ($row['unread_reason'] ?? '')),
            sizeBytes: isset($row['size_bytes']) ? (int) $row['size_bytes'] : null
        );
    }

    /**
     * How the association this read was scoped to was decided. A message
     * carrying several says nothing about the others here — that is what
     * `$links` is for.
     *
     * @param MessageLink[] $links
     */
    private function scopedOrigin(array $links, string $consumerId, string $businessReference): LinkOrigin
    {
        foreach ($links as $link) {
            if ($link->consumerId === $consumerId && $link->businessReference === $businessReference) {
                return $link->origin;
            }
        }

        return LinkOrigin::SENDER;
    }
}
