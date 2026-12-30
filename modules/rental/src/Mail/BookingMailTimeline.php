<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

use Core\Template\HtmlTextExtractor;
use Modules\InboundMail\Api\InboundMessage;

/**
 * A booking's thread (#720, #1966): the one assembler of everything said
 * between the unit and the renter, and its two views.
 *
 * - **The managers'** (`forManager()`, and `of()` for callers that only
 *   have the mail): every entry, received and sent mixed, each marked
 *   with whether the renter sees it (« Non visible par le locataire ») and
 *   whether it is still unread. One shape for every entry, whatever its
 *   origin, so that each one opens the same way.
 * - **The renter's** (`forRenter()`, decision D10): only what the unit
 *   wrote to them — the module's e-mails that went out, the messages of
 *   « Écrire au locataire », a message of the unit's box addressed to one
 *   of their addresses — and what they wrote, on their page or by an
 *   e-mail filed under the booking. Never a message of the unit's box to
 *   anybody else, never a stranger's message, never an internal note
 *   (comments are not even a source here). No headers, no addresses, no
 *   attachments.
 *
 * **One decision of what the renter sees** (#1998), read by both views: the
 * rule above, unless a manager decided otherwise about that one message
 * (`ThreadSources::$visibilityDecisions`). Showing a message never says it
 * is the renter's: `shared` and `side` keep telling whose words they are.
 *
 * Pure: everything comes in through `ThreadSources`.
 */
final class BookingMailTimeline
{
    /**
     * A one-line excerpt's worth: the whole message opens in a dialog,
     * as on the inbound mail screens.
     */
    public const EXCERPT_LENGTH = 160;

    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_PAGE = 'page';
    /** Written from the unit's own mailbox, read in its « Envoyés ». */
    public const CHANNEL_BOX = 'box';

    /** Somebody else's e-mail. */
    public const SHARED_FROM_ANOTHER = 'from_another';
    /** The renter's address, on a message nothing vouches for. */
    public const SHARED_UNVERIFIED = 'unverified';
    /** The unit's box, writing to somebody else. */
    public const SHARED_TO_ANOTHER = 'to_another';

    public const NO_SUBJECT = 'Sans objet';

    /**
     * The managers' view of the mail alone, oldest first.
     *
     * @param InboundMessage[] $received
     * @param SentEmail[] $sent
     * @param array<int, string> $documentNames
     * @return list<array<string, mixed>>
     */
    public static function of(array $received, array $sent = [], array $documentNames = []): array
    {
        return self::forManager(new ThreadSources($received, $sent, $documentNames));
    }

    /**
     * Every entry, oldest first, as a conversation reads (#1966, D9) — the
     * page opens at the bottom, on what came in last. Keys: key, direction
     * (received|sent), channel, at, excerpt, has_body, text, parts (the text
     * as a bubble shows it, `MessageText`), automatic, from_renter,
     * visible_to_renter, visible_by_rule (what it would be with no manager's
     * decision), unread, author_name, message, sent, renter_message,
     * attachment_names.
     *
     * @return list<array<string, mixed>>
     */
    public static function forManager(ThreadSources $sources): array
    {
        $entries = [];
        foreach ($sources->received as $message) {
            $entries[] = self::received($message, $sources);
        }
        foreach ($sources->sent as $email) {
            $entries[] = self::sent($email, $sources);
        }
        foreach ($sources->renterMessages as $renterMessage) {
            $entries[] = self::written($renterMessage, $sources);
        }

        usort($entries, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);

        return $entries;
    }

    /**
     * What the renter's page shows (D10), oldest first, as a conversation
     * reads. Built from the same sources and the same visibility decision as
     * the managers' « Non visible par le locataire ». A hidden entry is not
     * in the list at all, so nothing downstream can leak it.
     *
     * Each text comes with `parts` (`MessageText`): what a renter's e-mail
     * reply quotes of the earlier exchange folded, as the managers read it.
     *
     * - `side`: whose words — `renter`, `unit`, or `other` for somebody
     *   else's, on the page only because a manager put it there.
     * - `shared`: why such an entry is not simply one of the exchange's
     *   (`SHARED_*`), null for all that are.
     * - `subject`: an e-mail's; null for what was typed on the site.
     * - `undelivered`: an automatic e-mail that never left.
     * - `withheld`: its text is not shown here (any more).
     *
     * Keys: side, channel, at, automatic, subject, text, parts, author_name,
     * shared, undelivered, withheld.
     *
     * @return list<array<string, mixed>>
     */
    public static function forRenter(ThreadSources $sources): array
    {
        $entries = [];
        foreach ($sources->received as $message) {
            if (self::receivedVisible($message, $sources)) {
                $entries[] = self::receivedForRenter($message, $sources);
            }
        }
        foreach ($sources->sent as $email) {
            if (self::sentVisible($email, $sources)) {
                $entries[] = self::sentForRenter($email, $sources);
            }
        }
        foreach ($sources->renterMessages as $message) {
            if (self::writtenVisible($message, $sources)) {
                $entries[] = self::renterEntry('renter', self::CHANNEL_PAGE, $message->createdAt, $message->body);
            }
        }

        usort($entries, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);

        return $entries;
    }

    /**
     * A message of the unit's box is signed by the unit alone: its From name
     * is whatever the member's mail client put there — a surname, an address
     * — never the display name the renter's page promises (PRIVACY.md). And
     * a message only a manager's decision puts on the page is never signed
     * « Vous », nor with its sender's name: the page says what it is.
     *
     * @return array<string, mixed>
     */
    private static function receivedForRenter(InboundMessage $message, ThreadSources $sources): array
    {
        $byRule = self::receivedVisibleByRule($message, $sources);

        return self::renterEntry(
            match (true) {
                $message->isSent() => 'unit',
                $byRule => 'renter',
                default => 'other',
            },
            self::CHANNEL_EMAIL,
            $message->sentAt,
            self::plainBodyOf($message),
            [
                'subject' => self::subjectOf($message->subject),
                'shared' => match (true) {
                    $byRule => null,
                    $message->isSent() => self::SHARED_TO_ANOTHER,
                    $sources->isPageAddress($message->fromEmail) => self::SHARED_UNVERIFIED,
                    default => self::SHARED_FROM_ANOTHER,
                },
            ]
        );
    }

    /**
     * The unit's contacts leave the renter's page a while after the stay
     * (#1538); the e-mail that carried them must not keep them there, not
     * even by a manager's decision.
     *
     * @return array<string, mixed>
     */
    private static function sentForRenter(SentEmail $email, ThreadSources $sources): array
    {
        if ($email->isWritten()) {
            return self::renterEntry('unit', self::CHANNEL_EMAIL, $email->sentAt, (string) $email->writtenText, [
                'author_name' => $sources->authorNames[$email->id] ?? null,
            ]);
        }
        $withheld = $email->kind === SentEmail::KIND_PRACTICAL_INFO && !$sources->contactsShown;

        return self::renterEntry(
            'unit',
            self::CHANNEL_EMAIL,
            $email->sentAt,
            $withheld ? '' : $email->displayText(),
            [
                'automatic' => true,
                'subject' => self::subjectOf($email->subject),
                'undelivered' => $email->failed() || $email->beingResent() || $email->isPending(),
                'withheld' => $withheld,
            ]
        );
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function renterEntry(
        string $side,
        string $channel,
        \DateTimeImmutable $at,
        string $text,
        array $fields = []
    ): array {
        return $fields + [
            'side' => $side,
            'channel' => $channel,
            'at' => $at,
            'automatic' => false,
            'subject' => null,
            'text' => $text,
            'author_name' => null,
            'shared' => null,
            'undelivered' => false,
            'withheld' => false,
            'parts' => MessageText::of($text),
        ];
    }

    private static function subjectOf(string $subject): string
    {
        return trim($subject) !== '' ? $subject : self::NO_SUBJECT;
    }

    /**
     * A received message's words as plain text: its text part, or — for a
     * message sent as HTML alone — the text of its HTML, read node by node
     * (`HtmlTextExtractor`, never `strip_tags()` on a stranger's markup) and
     * printed escaped like any other text. Without it, an HTML-only reply
     * showed as an empty bubble on the renter's page and an empty excerpt
     * on the managers'.
     */
    private static function plainBodyOf(InboundMessage $message): string
    {
        if ($message->unreadReason !== null) {
            return $message->unreadReason->label();
        }
        if (trim($message->bodyText) !== '' || trim($message->bodyHtml) === '') {
            return $message->bodyText;
        }

        $text = str_replace("\u{a0}", ' ', HtmlTextExtractor::extract($message->bodyHtml));
        $text = (string) preg_replace('/[ \t]+\n/u', "\n", $text);
        $text = (string) preg_replace('/\n[ \t]+/u', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/u', "\n\n", $text));
    }

    /**
     * What the renter wrote, and nobody else: a stranger quoting the
     * reference, or a sender the receiving server did not vouch for, never
     * speaks as the renter on their own page. A message of the unit's own
     * box counts when one of its recipients is one of their addresses; to
     * anybody else — the caretaker, a colleague — it stays the managers'.
     */
    private static function receivedVisibleByRule(InboundMessage $message, ThreadSources $sources): bool
    {
        if (!$message->isSent()) {
            return $sources->isPageAddress($message->fromEmail) && !$message->senderUnverified();
        }
        foreach ($message->toEmails as $address) {
            if ($sources->isPageAddress($address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A message somebody wrote is on the renter's page even when its
     * e-mail failed — the page is the other way it reaches them. An
     * automatic e-mail that never left told them nothing.
     */
    private static function sentVisibleByRule(SentEmail $email): bool
    {
        return $email->isWritten() || (!$email->failed() && !$email->beingResent() && !$email->isPending());
    }

    private static function receivedVisible(InboundMessage $message, ThreadSources $sources): bool
    {
        return $sources->visibilityDecisions[MessageSource::INBOUND->key($message->id)]
            ?? self::receivedVisibleByRule($message, $sources);
    }

    private static function sentVisible(SentEmail $email, ThreadSources $sources): bool
    {
        return $sources->visibilityDecisions[MessageSource::SENT->key($email->id)] ?? self::sentVisibleByRule($email);
    }

    private static function writtenVisible(RenterMessage $message, ThreadSources $sources): bool
    {
        return $sources->visibilityDecisions[MessageSource::PAGE->key($message->id)] ?? true;
    }

    /** @return array<string, mixed> */
    private static function received(InboundMessage $message, ThreadSources $sources): array
    {
        $key = MessageSource::INBOUND->key($message->id);
        $sentByUnit = $message->isSent();
        $fromRenter = !$sentByUnit && $sources->isRenterAddress($message->fromEmail);

        return self::entry([
            'key' => $key,
            // Read in the box: received, or sent from its « Envoyés » by
            // somebody of the unit — not by the site, whose own e-mails
            // come from its log and are never filed twice
            // (`RentalMessageConsumer::analyzeSent()`).
            'direction' => $sentByUnit ? 'sent' : 'received',
            'channel' => $sentByUnit ? self::CHANNEL_BOX : self::CHANNEL_EMAIL,
            'at' => $message->sentAt,
            'text' => self::plainBodyOf($message),
            'html_only' => trim($message->bodyHtml) !== '',
            'from_renter' => $fromRenter,
            'visible_to_renter' => self::receivedVisible($message, $sources),
            'visible_by_rule' => self::receivedVisibleByRule($message, $sources),
            'unread' => in_array($key, $sources->unreadKeys, true),
            'author_name' => $sentByUnit ? $message->fromName : null,
            'message' => $message,
        ]);
    }

    /** @return array<string, mixed> */
    private static function sent(SentEmail $email, ThreadSources $sources): array
    {
        $written = $email->isWritten();

        return self::entry([
            'key' => MessageSource::SENT->key($email->id),
            'direction' => 'sent',
            'channel' => self::CHANNEL_EMAIL,
            'at' => $email->sentAt,
            'text' => $written ? (string) $email->writtenText : $email->displayText(),
            'automatic' => !$written,
            'visible_to_renter' => self::sentVisible($email, $sources),
            'visible_by_rule' => self::sentVisibleByRule($email),
            'author_name' => $written ? ($sources->authorNames[$email->id] ?? null) : null,
            'sent' => $email,
            // A document deleted since keeps a line, so the entry still
            // says something was attached.
            'attachment_names' => array_map(
                static fn(int $id): string => $sources->documentNames[$id] ?? 'Document supprimé depuis',
                $email->documentIds
            ),
        ]);
    }

    /** @return array<string, mixed> */
    private static function written(RenterMessage $message, ThreadSources $sources): array
    {
        $key = MessageSource::PAGE->key($message->id);

        return self::entry([
            'key' => $key,
            'direction' => 'received',
            'channel' => self::CHANNEL_PAGE,
            'at' => $message->createdAt,
            'text' => $message->body,
            'from_renter' => true,
            'visible_to_renter' => self::writtenVisible($message, $sources),
            'visible_by_rule' => true,
            'unread' => in_array($key, $sources->unreadKeys, true),
            'renter_message' => $message,
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function entry(array $fields): array
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', (string) ($fields['text'] ?? '')));
        $htmlOnly = ($fields['html_only'] ?? false) === true;
        unset($fields['html_only']);

        return $fields + [
            'excerpt' => mb_substr($flat, 0, self::EXCERPT_LENGTH),
            'parts' => MessageText::of((string) ($fields['text'] ?? '')),
            'has_body' => $flat !== '' || $htmlOnly,
            'automatic' => false,
            'from_renter' => false,
            'visible_to_renter' => false,
            'visible_by_rule' => false,
            'unread' => false,
            'author_name' => null,
            'message' => null,
            'sent' => null,
            'renter_message' => null,
            'attachment_names' => [],
        ];
    }
}
