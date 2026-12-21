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

    /**
     * The managers' view of the mail alone, most recent first.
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
     * Every entry, most recent first: the page is opened to see what came
     * in last. Keys: key, direction (received|sent), channel, at, excerpt,
     * has_body, text, automatic, from_renter, visible_to_renter, unread,
     * author_name, message, sent, renter_message, attachment_names.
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

        usort($entries, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);

        return $entries;
    }

    /**
     * What the renter's page shows (D10), oldest first, as a conversation
     * reads. Built from the same sources and the same visibility rules as
     * the managers' « Non visible par le locataire ».
     *
     * Each text comes with `parts` (`MessageText`): what a renter's e-mail
     * reply quotes of the earlier exchange folded, as the managers read it.
     *
     * @return list<array{
     *     side: string, channel: string, at: \DateTimeImmutable, automatic: bool,
     *     subject: ?string, text: string, author_name: ?string,
     *     parts: array{shown: string, more: string, quote_intro: string, quoted: string}
     * }>
     */
    public static function forRenter(ThreadSources $sources): array
    {
        $entries = [];
        foreach ($sources->received as $message) {
            if (self::receivedVisible($message, $sources)) {
                $sentByUnit = $message->isSent();
                $entries[] = self::renterEntry(
                    $sentByUnit ? 'unit' : 'renter',
                    self::CHANNEL_EMAIL,
                    $message->sentAt,
                    self::plainBodyOf($message),
                    $sentByUnit ? self::nameOnly($message->fromName) : null
                );
            }
        }
        foreach ($sources->sent as $email) {
            if (!self::sentVisible($email)) {
                continue;
            }
            $entries[] = $email->isWritten()
                ? self::renterEntry('unit', self::CHANNEL_EMAIL, $email->sentAt, (string) $email->writtenText,
                    $sources->authorNames[$email->id] ?? null)
                // An automatic e-mail is one line: what it was about.
                : self::renterEntry('unit', self::CHANNEL_EMAIL, $email->sentAt, '', null, $email->subject);
        }
        foreach ($sources->renterMessages as $message) {
            $entries[] = self::renterEntry('renter', self::CHANNEL_PAGE, $message->createdAt, $message->body, null);
        }

        usort($entries, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);

        return $entries;
    }

    /**
     * @return array{
     *     side: string, channel: string, at: \DateTimeImmutable, automatic: bool,
     *     subject: ?string, text: string, author_name: ?string,
     *     parts: array{shown: string, more: string, quote_intro: string, quoted: string}
     * }
     */
    private static function renterEntry(
        string $side,
        string $channel,
        \DateTimeImmutable $at,
        string $text,
        ?string $authorName,
        ?string $automaticSubject = null
    ): array {
        return [
            'side' => $side,
            'channel' => $channel,
            'at' => $at,
            'automatic' => $automaticSubject !== null,
            'subject' => $automaticSubject,
            'text' => $text,
            'author_name' => $authorName,
            'parts' => MessageText::of($text),
        ];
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
        if (trim($message->bodyText) !== '' || trim($message->bodyHtml) === '') {
            return $message->bodyText;
        }

        $text = str_replace("\u{a0}", ' ', HtmlTextExtractor::extract($message->bodyHtml));
        $text = (string) preg_replace('/[ \t]+\n/u', "\n", $text);
        $text = (string) preg_replace('/\n[ \t]+/u', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/u', "\n\n", $text));
    }

    /**
     * The name a message of the unit's box was signed with, for the renter's
     * page — never an address: some mail clients put the address where the
     * name goes, and a member's address is not the page's to show.
     */
    private static function nameOnly(?string $fromName): ?string
    {
        $name = trim((string) $fromName);

        return $name === '' || str_contains($name, '@') ? null : $name;
    }

    /**
     * What the renter wrote, and nobody else: a stranger quoting the
     * reference, or a sender the receiving server did not vouch for, never
     * speaks as the renter on their own page. A message of the unit's own
     * box counts when one of its recipients is one of their addresses; to
     * anybody else — the caretaker, a colleague — it stays the managers'.
     */
    private static function receivedVisible(InboundMessage $message, ThreadSources $sources): bool
    {
        if (!$message->isSent()) {
            return $sources->isRenterAddress($message->fromEmail) && !$message->senderUnverified();
        }
        foreach ($message->toEmails as $address) {
            if ($sources->isRenterAddress($address)) {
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
    private static function sentVisible(SentEmail $email): bool
    {
        return $email->isWritten() || (!$email->failed() && !$email->beingResent());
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
            'key' => 'sent:' . $email->id,
            'direction' => 'sent',
            'channel' => self::CHANNEL_EMAIL,
            'at' => $email->sentAt,
            'text' => $written ? (string) $email->writtenText : $email->displayText(),
            'automatic' => !$written,
            'visible_to_renter' => self::sentVisible($email),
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
            'visible_to_renter' => true,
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
            'has_body' => $flat !== '' || $htmlOnly,
            'automatic' => false,
            'from_renter' => false,
            'visible_to_renter' => false,
            'unread' => false,
            'author_name' => null,
            'message' => null,
            'sent' => null,
            'renter_message' => null,
            'attachment_names' => [],
        ];
    }
}
