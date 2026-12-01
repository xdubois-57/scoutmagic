<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Api;

/**
 * A message as a consumer sees it **while deciding whether to keep it** —
 * before anything is written.
 *
 * Deliberately not `InboundMessage`: that one has a database id and a
 * business reference, and a candidate has neither yet. Building one would
 * mean writing the message down to ask whether it should be written down.
 *
 * The bodies here are already sanitised, since a consumer looking for a
 * reference in the text must not be the place where raw attacker-supplied
 * HTML is first handled.
 */
class CandidateMessage
{
    /**
     * @param string[] $references the RFC 5322 References chain, oldest first
     * @param string[] $toEmails every recipient the message names, so a
     *   consumer can recognise a plus-address or a per-object alias of its
     *   own without this module knowing anything about it
     * @param CandidateAttachment[] $attachments metadata only — see that
     *   class for why there are no bytes here
     */
    public function __construct(
        /**
         * Which configured mailbox this arrived in. A consumer that is only
         * meant to listen to one of the unit's boxes needs it to say so —
         * without it, configuring `rental` to watch `locations@` would not
         * stop it claiming a reply that landed in `tresorerie@`.
         */
        public readonly int $mailboxId,
        public readonly string $subject,
        public readonly string $fromEmail,
        public readonly ?string $fromName,
        public readonly string $messageId,
        public readonly ?string $inReplyTo,
        public readonly array $references,
        public readonly array $toEmails,
        public readonly \DateTimeImmutable $sentAt,
        public readonly string $bodyText,
        public readonly string $bodyHtml,
        /**
         * What the message carried, as names, types and sizes. The
         * interface has always said a candidate carries attachment
         * metadata; until this existed it did not, and a consumer whose
         * signal is « il y a une pièce jointe » had no way to ask.
         */
        public readonly array $attachments = [],
        /**
         * The raw header block, for the consumers whose whole signal is
         * in it (roadmap IT-22/IT-27: an authentication verdict, a relay
         * chain).
         *
         * Carried on every candidate, like the bodies above: what a
         * consumer may *analyse* is the message, and what is *kept* is
         * the separate question `Api\MessageRetentionPreference` answers.
         * Null when the client could not supply it.
         */
        public readonly ?string $rawHeaders = null,
        /**
         * The consumer id this box was declared **dedicated** to, or null
         * for a shared one — `Api\MailboxPurpose`, as the configuration
         * screen recorded it.
         *
         * One value rather than a per-consumer flag, because ONE candidate
         * is built and offered to every consumer in turn: each compares it
         * with its own id.
         *
         * What it is for: a signal that means nothing on a shared box can
         * mean something on a dedicated one. « Ce message porte une pièce
         * jointe » is a parent's holiday photo in the unit's public
         * mailbox and an expense receipt in the box the unit created for
         * its treasury — and only the box's purpose, as the operator
         * declared it, tells the two apart.
         *
         * Last and defaulted so a test building a candidate says nothing
         * about mailbox purpose unless it means to; null reads as "shared",
         * which is the answer that grants a consumer nothing extra.
         */
        public readonly ?string $mailboxDedicatedTo = null,
        /**
         * The object one of the recipients names, when that recipient is
         * a signed reply address this site minted (§8.58) — the gateway
         * verified the signature; the consumer still checks the object
         * exists. Null on every ordinary message.
         */
        public readonly ?AddressedReference $addressedTo = null,
        /**
         * **Where in the mailbox this landed** — « INBOX », « Junk »,
         * whatever the provider calls it (roadmap IT-07).
         *
         * The folder was already read from the server, already carried by
         * `Client\FetchedMessage` and already written to the message row;
         * it simply stopped at this boundary, so a consumer could not see
         * it. Adding it here is therefore a datum the relay already had,
         * not a new thing to go and fetch — which is what the roadmap
         * predicted when it said to check « si l'information n'est pas
         * conservée aujourd'hui, c'est une donnée à ajouter au message
         * relevé, pas une architecture à changer ».
         *
         * **For a seed mailbox this is the measurement itself.** The whole
         * question a seed box answers — did this provider file the unit's
         * mail under « reçus » or under « indésirables » — is the name of
         * the folder the copy arrived in, and nothing else on this object
         * carries it.
         *
         * Last and defaulted, like the two above, so no existing caller
         * has to say anything about it. Null means « the relay did not
         * say », never « INBOX »: guessing would turn an unknown into a
         * clean bill of health, which is the one answer a deliverability
         * measurement must never invent.
         */
        public readonly ?string $folder = null,
        /**
         * Received, or sent from the box (#720): read in its « Envoyés »
         * folder. Only a consumer implementing `HandlesOutboundMail` is
         * ever handed a sent one — for it, the person the message concerns
         * is among the recipients, not the sender.
         */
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
         * When the mail server received the message (issue #1534): its
         * IMAP `INTERNALDATE`, never later than the synchronisation that
         * read it. `$sentAt` is the sender's own `Date:` header and says
         * whatever the sender wrote; a decision that must not be steered
         * by the sender — a date window, « the staff of that year », a
         * delay — asks it of this date instead. Null where the candidate
         * was not built by the synchronisation or from storage (a test):
         * a consumer then uses its own « now ».
         */
        public readonly ?\DateTimeImmutable $receivedAt = null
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

    public function isSent(): bool
    {
        return $this->direction === MessageDirection::SENT;
    }

    /**
     * The reference this message was addressed to, if the signed reply
     * address is this consumer's.
     */
    public function addressedReferenceFor(string $consumerId): ?string
    {
        return $this->addressedTo !== null && $this->addressedTo->consumerId === $consumerId
            ? $this->addressedTo->businessReference
            : null;
    }

    /**
     * Whether the unit declared this box to be this consumer's own.
     *
     * Asked rather than compared inline, so a consumer cannot accidentally
     * test another module's id — which would be a module claiming a box
     * that was reserved to somebody else.
     */
    public function mailboxIsDedicatedTo(string $consumerId): bool
    {
        return $this->mailboxDedicatedTo !== null && $this->mailboxDedicatedTo === $consumerId;
    }

    /**
     * Whether the message carried a file of one of these real types.
     *
     * A helper rather than a loop in every consumer, because the loop is
     * where somebody eventually compares against the *declared* type
     * instead of the sniffed one.
     *
     * @param string[] $mimeTypes
     */
    public function hasAttachmentOfType(array $mimeTypes): bool
    {
        foreach ($this->attachments as $attachment) {
            if (in_array($attachment->mimeType, $mimeTypes, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The message ids this one answers, most specific first: In-Reply-To
     * names the direct parent, References the whole chain. A consumer that
     * knows one of them knows the thread.
     *
     * @return string[]
     */
    public function threadMessageIds(): array
    {
        $ids = $this->inReplyTo !== null && $this->inReplyTo !== '' ? [$this->inReplyTo] : [];

        foreach (array_reverse($this->references) as $reference) {
            if ($reference !== '' && !in_array($reference, $ids, true)) {
                $ids[] = $reference;
            }
        }

        return $ids;
    }
}
