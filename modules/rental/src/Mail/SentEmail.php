<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

use Modules\Rental\Booking\TrackingPage;

/**
 * One e-mail the site sent the renter about a booking, as the « Messages »
 * page shows it (#720, `rental_booking_sent_emails`): decrypted, with the
 * tracking link still masked.
 */
final class SentEmail
{
    public const STATUS_SENT = 'sent';

    /** The kind of an e-mail a person wrote from « Écrire au locataire » (#1966, D3). */
    public const KIND_WRITTEN = 'rental.message';

    /** The acknowledgement of a request: the renter's first tracking link (issue #2076). */
    public const KIND_ACKNOWLEDGEMENT = 'rental.acknowledgement';

    /** « Régénérer le lien de suivi »: the e-mail that carries the new link. */
    public const KIND_TRACKING_LINK = 'rental.tracking_link';

    /** The reminder before arrival: the one e-mail that carries the unit's contacts. */
    public const KIND_PRACTICAL_INFO = 'rental.practical_info';

    public const STATUS_FAILED = 'failed';

    /**
     * A failed e-mail one « Renvoyer » has claimed and is sending now
     * (`RentalSentEmailRepository::claimForRetry()`). Only ever for the
     * length of a request; a claim older than this is a request that died
     * before recording, and counts as failed again.
     */
    public const STATUS_SENDING = 'sending';
    public const STALE_CLAIM_MINUTES = 15;

    /**
     * Where the tracking link stood in the stored text: a credential is
     * never kept, and « Renvoyer » puts the booking's current link back.
     * Chosen to appear in no e-mail anybody writes.
     */
    public const MASKED_LINK = '[[lien-de-suivi]]';

    /** What the page shows in its place. */
    public const MASKED_LINK_LABEL = '[lien de suivi masqué]';

    /**
     * @param list<int> $documentIds
     */
    public function __construct(
        public readonly int $id,
        public readonly int $bookingId,
        public readonly string $kind,
        public readonly string $recipient,
        public readonly string $subject,
        public readonly string $bodyText,
        public readonly string $bodyHtml,
        public readonly array $documentIds,
        public readonly string $messageId,
        public readonly string $status,
        public readonly \DateTimeImmutable $sentAt,
        /**
         * « Écrire au locataire » (#1966, D3): the member who wrote it —
         * or the account, when no member did (a superadmin, #1418) — and
         * the words they wrote, without the e-mail around them. Null for
         * every e-mail the site writes itself.
         */
        public readonly ?int $authorMemberId = null,
        public readonly ?int $authorAccountId = null,
        public readonly ?string $writtenText = null
    ) {
    }

    /** Somebody of the unit wrote it (« Écrire au locataire »), rather than the site. */
    public function isWritten(): bool
    {
        return $this->kind === self::KIND_WRITTEN;
    }

    /**
     * Did not go out — including a « Renvoyer » that claimed it and never
     * came back to say how it ended.
     */
    public function failed(?\DateTimeImmutable $now = null): bool
    {
        if ($this->status === self::STATUS_FAILED) {
            return true;
        }

        return $this->status === self::STATUS_SENDING
            && $this->sentAt < ($now ?? new \DateTimeImmutable())->modify('-' . self::STALE_CLAIM_MINUTES . ' minutes');
    }

    /** Being sent again right now, by another request. */
    public function beingResent(?\DateTimeImmutable $now = null): bool
    {
        return $this->status === self::STATUS_SENDING && !$this->failed($now);
    }

    public function carriesTheTrackingLink(): bool
    {
        return str_contains($this->bodyText, self::MASKED_LINK) || str_contains($this->bodyHtml, self::MASKED_LINK);
    }

    /** The text as the page shows it: the link said to be masked. */
    public function displayText(): string
    {
        // The page the link opens goes with it (#2003): « [lien masqué]/messages »
        // would read as an address.
        return str_replace(
            [self::MASKED_LINK . TrackingPage::MESSAGES->pathSuffix(), self::MASKED_LINK],
            self::MASKED_LINK_LABEL,
            $this->bodyText
        );
    }
}
