<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Api;

use Core\Mail\SenderAuthentication;

/**
 * A stored inbound message, as a consumer module sees it.
 *
 * A message is associated with zero, one or several business objects
 * (`$links`). `$consumerId`, `$businessReference` and `$linkOrigin`
 * describe the **association this instance was read through** — the
 * consumer asked for one of its own references and gets the message
 * presented from that angle. They are not a claim that the message belongs
 * to that object alone, and a consumer must not read them as one.
 *
 * `$bodyHtml` is already sanitised and stripped of remote images by the
 * time it gets here (§8.58): a consumer never has to remember to do it, and
 * the raw HTML is not kept anywhere it could be reached by forgetting.
 */
class InboundMessage
{
    /**
     * @param string[] $toEmails
     * @param InboundAttachment[] $attachments
     * @param MessageLink[] $links every association the message carries,
     *   this consumer's and everybody else's
     * @param OmittedAttachment[] $omittedAttachments what arrived and was
     *   not kept — deliberately NOT in `$attachments`, which only ever
     *   holds files a consumer can actually open
     */
    public function __construct(
        public readonly int $id,
        public readonly int $mailboxId,
        public readonly string $consumerId,
        public readonly string $businessReference,
        public readonly LinkOrigin $linkOrigin,
        public readonly string $subject,
        public readonly string $fromEmail,
        public readonly ?string $fromName,
        public readonly string $messageId,
        public readonly ?string $inReplyTo,
        public readonly \DateTimeImmutable $sentAt,
        public readonly string $bodyText,
        public readonly string $bodyHtml,
        /**
         * Every address the message named. Shown on a consumer's timeline
         * so a manager can see whether a reply also went to somebody else —
         * which is the difference between a private answer and a message
         * copied to the whole staff.
         */
        public readonly array $toEmails = [],
        public readonly array $attachments = [],
        public readonly array $links = [],
        public readonly array $omittedAttachments = [],
        /**
         * The raw header block, when a consumer asked for it to be kept
         * (Api\MessageRetentionPreference, roadmap IT-22) — null
         * otherwise, which is the ordinary case.
         *
         * Truncated on write with the cut declared inside the value, so a
         * reader can tell a short chain from a shortened one.
         */
        public readonly ?string $rawHeaders = null,
        /**
         * Sent to a list rather than written to this unit — a newsletter,
         * a notification (`Mime\BulkMailDetector`). A triage screen folds
         * these away behind their count (`Api\TriageScreen::of()`).
         */
        public readonly bool $isBulk = false,
        /** Received, or sent from the box (#720). */
        public readonly MessageDirection $direction = MessageDirection::RECEIVED,
        /**
         * Whether the receiving server vouched for {@see $fromEmail}
         * (issue #1121): computed once on arrival by inbound_mail from the
         * topmost `Authentication-Results`
         * (Core\Mail\MailAuthenticationResults::senderVerified()). `From:`
         * is declarative — anybody can write a renter's address there — so
         * a consumer that trusts the sender for anything (filing on it,
         * learning an address, telling a person « from X ») must treat a
         * false here as « se présente comme X ». Defaults to false: fail
         * closed. Always true for a message the box itself sent.
         */
        public readonly bool $senderVerified = false,
        /**
         * When the mail server received the message — its IMAP
         * `INTERNALDATE`, never later than the synchronisation that read
         * it (issue #1534) — as against `$sentAt`, which is the sender's
         * own `Date:` header and says whatever the sender wrote (#1526). A
         * consumer that asks « who was this sender ON THE DAY » asks it of
         * this date, or a back-dated message lands in a year of the
         * sender's choosing. A message stored before the column existed
         * carries the moment it was stored. Null where the message was not
         * read from storage (a test, a hand-built value): a caller then
         * uses its own « now ».
         */
        public readonly ?\DateTimeImmutable $receivedAt = null,
        /**
         * WHY the sender is or is not verified (issue #1964): what the
         * receiving server said, read once on arrival — no verdict at all,
         * a verdict that proves nothing, or an explicit failure. It only
         * labels the badge; whether to trust the sender is still
         * {@see $senderVerified} alone, and every state but `Verified` is
         * « not verified » for every decision. `Unknown` for a message
         * stored before the reading existed.
         */
        public readonly SenderAuthentication $senderAuthentication = SenderAuthentication::Unknown,
        /**
         * Set when the site did not read the message (issue #2102): its
         * bodies are empty and its attachments unknown, which is not the same
         * as a message that carried none.
         */
        public readonly ?UnreadReason $unreadReason = null,
        /** The size the mail server gave an unread message, when it gave one. */
        public readonly ?int $sizeBytes = null
    ) {
    }

    /**
     * « Expéditeur non vérifié » (issue #1121): a received message whose
     * `From:` nobody vouched for. The one predicate every consumer and
     * screen asks, so none re-derives it.
     */
    public function senderUnverified(): bool
    {
        return !$this->isSent() && !$this->senderVerified;
    }

    /**
     * What a screen says about an unverified sender (issue #1964): the
     * state's label — « Authentification non renseignée », « … non
     * concluante », « Échec d'authentification », or the generic « Expéditeur
     * non vérifié » for a message stored before the reading existed. Empty
     * for a verified sender and for a message the box sent. Wording only:
     * it never decides anything — {@see senderUnverified()} does.
     */
    public function senderAuthenticationLabel(): string
    {
        return $this->senderUnverified() ? $this->senderAuthentication->label() : '';
    }

    public function isSent(): bool
    {
        return $this->direction === MessageDirection::SENT;
    }

    /**
     * Whether the sender attached something ScoutMagic did not keep. What
     * a screen asks before deciding to explain itself.
     */
    public function hasOmittedAttachments(): bool
    {
        return $this->omittedAttachments !== [];
    }

    /**
     * The associations belonging to one consumer, whatever else the message
     * is associated with.
     *
     * @return MessageLink[]
     */
    public function linksFor(string $consumerId): array
    {
        return array_values(array_filter(
            $this->links,
            static fn(MessageLink $link) => $link->consumerId === $consumerId
        ));
    }

    public function displayFrom(): string
    {
        return $this->fromName !== null && $this->fromName !== ''
            ? $this->fromName . ' <' . $this->fromEmail . '>'
            : $this->fromEmail;
    }

    public function hasAttachments(): bool
    {
        return $this->attachments !== [];
    }
}
