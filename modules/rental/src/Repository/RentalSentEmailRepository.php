<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Repository;

use Core\Security\EncryptionService;
use Core\Service\DateInput;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Mail\WrittenBy;

/**
 * What the site sent the renter about each booking (#720,
 * `rental_booking_sent_emails`). Recipient, subject and both bodies are
 * encrypted, each under its own context; the tracking link reaches this
 * class already masked (`RentalBookingMailService::deliver()`).
 */
class RentalSentEmailRepository
{
    private const CTX_RECIPIENT = 'rental_booking_sent_emails.recipient';
    private const CTX_SUBJECT = 'rental_booking_sent_emails.subject';
    private const CTX_TEXT = 'rental_booking_sent_emails.body_text';
    private const CTX_HTML = 'rental_booking_sent_emails.body_html';
    private const CTX_WRITTEN = 'rental_booking_sent_emails.written_text';

    public function __construct(private \PDO $pdo, private EncryptionService $encryption)
    {
    }

    /**
     * @param list<int> $documentIds
     * @return int the new row's id
     */
    public function record(
        int $bookingId,
        string $kind,
        string $recipient,
        string $subject,
        string $bodyText,
        string $bodyHtml,
        array $documentIds,
        string $messageId,
        string $status,
        \DateTimeImmutable $sentAt,
        ?WrittenBy $writtenBy = null
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO rental_booking_sent_emails
                (booking_id, kind, recipient_encrypted, subject_encrypted, body_text_encrypted,
                 body_html_encrypted, document_ids, message_id, status, sent_at, recorded_at,
                 author_member_id, author_account_id, written_text_encrypted)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $bookingId,
            $kind,
            $this->encryption->encrypt($recipient, self::CTX_RECIPIENT),
            $this->encryption->encrypt($subject, self::CTX_SUBJECT),
            $this->encryption->encrypt($bodyText, self::CTX_TEXT),
            $this->encryption->encrypt($bodyHtml, self::CTX_HTML),
            implode(',', array_map('intval', $documentIds)),
            $messageId,
            $status,
            $sentAt->format('Y-m-d H:i:s'),
            $sentAt->format('Y-m-d H:i:s'),
            $writtenBy?->memberId,
            $writtenBy?->accountId,
            $writtenBy === null ? null : $this->encryption->encrypt($writtenBy->text, self::CTX_WRITTEN),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Runs `$work` holding the booking's row, as one transaction
     * (`BookingLock`): « Écrire au locataire » counts its hourly ceiling
     * and writes its row under it, so two managers at once cannot both
     * take the last place.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withBookingLocked(int $bookingId, callable $work): mixed
    {
        return BookingLock::run($this->pdo, $bookingId, $work);
    }

    /**
     * Every e-mail sent about this booking, oldest first.
     *
     * @return list<SentEmail>
     */
    public function findForBooking(int $bookingId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM rental_booking_sent_emails WHERE booking_id = ? ORDER BY sent_at ASC, id ASC'
        );
        $stmt->execute([$bookingId]);

        return array_map(fn(array $row): SentEmail => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Whether the acknowledgement of the request failed and no e-mail
     * carrying a tracking link has left since (issue #2076): neither the
     * acknowledgement resent with « Renvoyer », nor a new link. The renter
     * then holds no way back to their file, and the unit must send one.
     */
    public function acknowledgementUndelivered(int $bookingId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                SUM(CASE WHEN kind = ? AND status NOT IN (?, ?) THEN 1 ELSE 0 END),
                SUM(CASE WHEN kind IN (?, ?) AND status = ? THEN 1 ELSE 0 END)
             FROM rental_booking_sent_emails WHERE booking_id = ?'
        );
        $stmt->execute([
            SentEmail::KIND_ACKNOWLEDGEMENT,
            SentEmail::STATUS_SENT,
            // Still in the outgoing queue (issue #2188): not « n'a pas pu
            // partir » yet, and « Renvoyer » is not offered while it waits.
            SentEmail::STATUS_PENDING,
            SentEmail::KIND_ACKNOWLEDGEMENT,
            SentEmail::KIND_TRACKING_LINK,
            SentEmail::STATUS_SENT,
            $bookingId,
        ]);
        $row = $stmt->fetch(\PDO::FETCH_NUM);

        return $row !== false && (int) $row[0] > 0 && (int) $row[1] === 0;
    }

    /**
     * Whether an e-mail carrying the booking's tracking link has left for this
     * address. One sent to an address since corrected does not count.
     */
    public function trackingLinkSentTo(int $bookingId, string $recipient): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT recipient_encrypted FROM rental_booking_sent_emails
             WHERE booking_id = ? AND kind IN (?, ?) AND status = ?'
        );
        $stmt->execute([
            $bookingId,
            SentEmail::KIND_ACKNOWLEDGEMENT,
            SentEmail::KIND_TRACKING_LINK,
            SentEmail::STATUS_SENT,
        ]);

        $wanted = RentalBookingRepository::normalizeEmail($recipient);
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $encrypted) {
            $sentTo = $this->encryption->decrypt((string) $encrypted, self::CTX_RECIPIENT);
            if (RentalBookingRepository::normalizeEmail($sentTo) === $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many e-mails of this kind were logged for the booking since
     * `$since`, sent or not — the ceiling of « Écrire au locataire ».
     */
    public function countSince(int $bookingId, string $kind, \DateTimeImmutable $since): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM rental_booking_sent_emails WHERE booking_id = ? AND kind = ? AND sent_at > ?'
        );
        $stmt->execute([$bookingId, $kind, $since->format('Y-m-d H:i:s')]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * How many e-mails of this kind ENTERED the log since `$since`. Unlike
     * countSince(), « Renvoyer » does not move one into the present: it
     * writes `sent_at` again, never `recorded_at` (issue #2037).
     */
    public function countRecordedSince(int $bookingId, string $kind, \DateTimeImmutable $since): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM rental_booking_sent_emails WHERE booking_id = ? AND kind = ? AND recorded_at > ?'
        );
        $stmt->execute([$bookingId, $kind, $since->format('Y-m-d H:i:s')]);

        return (int) $stmt->fetchColumn();
    }

    public function findById(int $id): ?SentEmail
    {
        $stmt = $this->pdo->prepare('SELECT * FROM rental_booking_sent_emails WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    /**
     * Take a failed e-mail for a new attempt, atomically: true for the one
     * request that changed it from failed to sending, false for every
     * other. A claim older than `SentEmail::STALE_CLAIM_MINUTES` — a
     * request that died between claiming and recording — may be taken
     * again, so an e-mail is never stuck out of reach of « Renvoyer ».
     */
    public function claimForRetry(int $id, \DateTimeImmutable $now, ?string $messageId = null): bool
    {
        $stale = $now->modify('-' . SentEmail::STALE_CLAIM_MINUTES . ' minutes');
        // The new attempt's Message-ID is the row's from the claim on
        // (#2188): an older copy still in the outgoing queue no longer
        // names it, and cannot settle or double this one.
        $stmt = $this->pdo->prepare(
            'UPDATE rental_booking_sent_emails
                SET status = ?, sent_at = ?, message_id = COALESCE(?, message_id)
              WHERE id = ? AND (status = ? OR (status = ? AND sent_at < ?))'
        );
        $stmt->execute([
            SentEmail::STATUS_SENDING,
            $now->format('Y-m-d H:i:s'),
            $messageId,
            $id,
            SentEmail::STATUS_FAILED,
            SentEmail::STATUS_SENDING,
            $stale->format('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * A new attempt at an e-mail already in the log (« Renvoyer »): the
     * same row, so the page shows one e-mail that eventually went out, or
     * still did not — never a second entry per click. The text and the
     * documents stay as they were; who it went to, when, under which
     * Message-ID and how it ended are the new attempt's.
     */
    public function recordAttempt(
        int $id,
        string $recipient,
        string $messageId,
        string $status,
        \DateTimeImmutable $sentAt
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_booking_sent_emails
                SET recipient_encrypted = ?, message_id = ?, status = ?, sent_at = ?, undelivered_reason = NULL
              WHERE id = ?'
        );
        $stmt->execute([
            $this->encryption->encrypt($recipient, self::CTX_RECIPIENT),
            $messageId,
            $status,
            $sentAt->format('Y-m-d H:i:s'),
            $id,
        ]);
    }

    /**
     * Where an e-mail stands for the outgoing queue (issue #2188): its
     * status and its current attempt's Message-ID, or null when it — or
     * the booking it belongs to — no longer exists. Read before the queue
     * replays it, so a booking deleted meanwhile sends nothing. Joined
     * rather than trusting the cascade alone.
     *
     * @return array{status: string, message_id: string}|null
     */
    public function attemptIfBookingExists(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT e.status, e.message_id FROM rental_booking_sent_emails e
               JOIN rental_bookings b ON b.id = e.booking_id
              WHERE e.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false
            ? null
            : ['status' => (string) $row['status'], 'message_id' => (string) $row['message_id']];
    }

    /**
     * The queue is about to send this attempt again (issue #2188): a row
     * still `sending` — its outcome could not be written — or `failed` —
     * the superadmin relaunched it — becomes `pending`, which « Renvoyer »
     * refuses. True for the one call that claimed it; false when a resend
     * took the row first, or a newer attempt owns it.
     */
    public function claimForQueue(int $id, string $messageId): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_booking_sent_emails SET status = ?
              WHERE id = ? AND message_id = ? AND status IN (?, ?)'
        );
        $stmt->execute([
            SentEmail::STATUS_PENDING,
            $id,
            $messageId,
            SentEmail::STATUS_SENDING,
            SentEmail::STATUS_FAILED,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * This attempt has left (issue #2188): `sent`, dated when it really
     * did, reason cleared. True for the one call that settled it. `sending`
     * too, for an attempt whose « En attente » could not be written.
     */
    public function settlePendingAsSent(int $id, string $messageId, \DateTimeImmutable $sentAt): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_booking_sent_emails SET status = ?, sent_at = ?, undelivered_reason = NULL
              WHERE id = ? AND message_id = ? AND status IN (?, ?)'
        );
        $stmt->execute([
            SentEmail::STATUS_SENT,
            $sentAt->format('Y-m-d H:i:s'),
            $id,
            $messageId,
            SentEmail::STATUS_PENDING,
            SentEmail::STATUS_SENDING,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * The outgoing queue gave up on this attempt (issue #2188): `failed`,
     * with why. True for the one call that settled it — which is what lets
     * the managers be told once per abandoned attempt, however many times
     * the queue reports it.
     */
    public function settlePendingAsFailed(int $id, string $messageId, string $reason): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_booking_sent_emails SET status = ?, undelivered_reason = ?
              WHERE id = ? AND message_id = ? AND status IN (?, ?)'
        );
        $stmt->execute([
            SentEmail::STATUS_FAILED,
            $reason,
            $id,
            $messageId,
            SentEmail::STATUS_PENDING,
            SentEmail::STATUS_SENDING,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): SentEmail
    {
        $documentIds = (string) $row['document_ids'] === ''
            ? []
            : array_map('intval', explode(',', (string) $row['document_ids']));

        return new SentEmail(
            (int) $row['id'],
            (int) $row['booking_id'],
            (string) $row['kind'],
            $this->encryption->decrypt((string) $row['recipient_encrypted'], self::CTX_RECIPIENT),
            $this->encryption->decrypt((string) $row['subject_encrypted'], self::CTX_SUBJECT),
            $this->encryption->decrypt((string) $row['body_text_encrypted'], self::CTX_TEXT),
            $this->encryption->decrypt((string) $row['body_html_encrypted'], self::CTX_HTML),
            $documentIds,
            (string) $row['message_id'],
            (string) $row['status'],
            DateInput::requireFromStorage((string) $row['sent_at'], 'rental_booking_sent_emails.sent_at'),
            isset($row['author_member_id']) ? (int) $row['author_member_id'] : null,
            isset($row['author_account_id']) ? (int) $row['author_account_id'] : null,
            isset($row['written_text_encrypted'])
                ? $this->encryption->decrypt((string) $row['written_text_encrypted'], self::CTX_WRITTEN)
                : null,
            isset($row['undelivered_reason']) ? (string) $row['undelivered_reason'] : null
        );
    }
}
