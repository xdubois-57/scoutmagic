<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Core\Journal\JournalService;
use Modules\InboundMail\Api\InboundMessage;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Mail\BookingMailTimeline;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\Rental\Mail\MessageSource;
use Modules\Rental\Mail\NewMessageNotifier;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Mail\RentalMessageConsumer;
use Modules\Rental\Mail\ThreadSources;
use Modules\Rental\Mail\WrittenBy;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalMessageVisibilityRepository;
use Modules\Rental\Repository\RentalRenterMessageRepository;
use Modules\Rental\Repository\RentalSentEmailRepository;
use Modules\Rental\Repository\RentalUnreadMessageRepository;

/**
 * A booking's message thread (#1966, lot C): what the renter writes on
 * their tracking page, what a manager writes them (« Écrire au
 * locataire »), and the unit-wide « lu » state of what came from the
 * renter (D7).
 *
 * **Read by the unit, not by a person.** A message one manager opened is
 * read for all of them: the question is whether the unit answered, and a
 * colleague who already did should not leave it counting on everybody
 * else's screen. « Marquer comme non lu » puts it back for all.
 *
 * Only unread markers are stored — a row per message nobody opened yet —
 * so the mail filed before this existed counts as read, rather than every
 * booking lighting up the day it is deployed.
 *
 * **Ceilings** (SECURITY.md checklist, Q5): the page form is reached with
 * a capability link, the « Écrire » form by any manager of the asset, and
 * each one ends in a notification or an e-mail. Both are bounded per
 * booking and per hour, counted in their own tables so that the bound
 * holds across sessions and addresses — and counted and reserved under the
 * booking's row lock (`BookingLock`), so that it holds across concurrent
 * requests too.
 */
class RentalThreadService
{
    public const MAX_RENTER_MESSAGE_LENGTH = 2000;
    public const MAX_RENTER_MESSAGES_PER_HOUR = 10;
    public const MAX_WRITTEN_LENGTH = 10000;
    public const MAX_WRITTEN_PER_HOUR = 20;

    public function __construct(
        private RentalRenterMessageRepository $renterMessages,
        private RentalUnreadMessageRepository $unread,
        private RentalMessageVisibilityRepository $visibility,
        private RentalSentEmailRepository $sentEmails,
        private RentalBookingRepository $bookingRepository,
        private RentalBookingMailService $mailService,
        private JournalService $journal,
        private ?RentalCommunicationService $communication = null,
        private ?NewMessageNotifier $notifier = null
    ) {
    }

    /**
     * A message the renter wrote on their tracking page. Allowed whatever
     * the booking's status — a cancelled or closed stay still has things
     * to say — for as long as their link works.
     *
     * @throws RentalException empty, too long, or too many in the hour
     */
    public function postRenterMessage(RentalBooking $booking, string $text, \DateTimeImmutable $now): void
    {
        $body = self::cleaned($text);
        if ($body === '') {
            throw new RentalException('Écrivez votre message avant de l\'envoyer.');
        }
        if (mb_strlen($body) > self::MAX_RENTER_MESSAGE_LENGTH) {
            throw new RentalException(
                'Votre message dépasse ' . self::MAX_RENTER_MESSAGE_LENGTH . ' caractères : raccourcissez-le.'
            );
        }
        // Counted and written under the booking's lock, the message and its
        // « non lu » marker in one transaction: two requests at once cannot
        // both take the last place of the hour, and a message is never kept
        // without the marker that makes the unit see it — nor the other way
        // round. Every repository here shares the one connection.
        $this->bookingRepository->withBookingLocked($booking->id, function () use ($booking, $body, $now): void {
            $lastHour = $this->renterMessages->countSince($booking->id, $now->modify('-1 hour'));
            if ($lastHour >= self::MAX_RENTER_MESSAGES_PER_HOUR) {
                throw new RentalException(
                    'Vous avez envoyé beaucoup de messages en peu de temps : réessayez dans une heure.'
                );
            }

            $id = $this->renterMessages->create($booking->id, $body, $now);
            $this->unread->markUnread($booking->id, MessageSource::PAGE, $id, $now);
        });

        // Told once it is committed: a notification about a message the
        // rollback took back would point at nothing.
        $this->notifier?->messageWritten($booking);

        // The reference, never the words — nor the address of whoever wrote
        // them: no IP is kept for a page message (#1966, lot C).
        try {
            $this->journal->logWithoutClient(
                'rental',
                'rental_renter_message_received',
                'info',
                'Message du locataire reçu sur la page de suivi de ' . $booking->reference,
                ['booking_id' => $booking->id]
            );
        } catch (\Throwable) {
            // The message is kept: a failure here would have the renter
            // write it a second time (#2003).
        }
    }

    /**
     * « Écrire au locataire »: an e-mail of the module, with the booking's
     * signed reply address, kept in its sent-mail log with who wrote it.
     * No attachments: a document goes through « Documents ».
     *
     * @throws RentalException no address, empty, too long, or too many
     * @throws \Throwable the mail failure, once recorded as « Non envoyé »
     */
    public function writeToRenter(
        RentalBooking $booking,
        RentalAsset $asset,
        WrittenBy $writtenBy,
        string $authorName,
        \DateTimeImmutable $now
    ): void {
        try {
            $text = $this->writableText($booking, $writtenBy->text, $now);
            $trackingToken = $this->bookingRepository->trackingTokenOf($booking->id);
        } catch (RentalException $e) {
            throw $e;
        } catch (\Throwable) {
            // Said as what it is: any other exception from here means a
            // message kept whose e-mail failed (#2003).
            throw new RentalException(RentalBookingMailService::WRITTEN_NOT_KEPT);
        }

        $this->mailService->sendWrittenMessage(
            $booking,
            $asset,
            new WrittenBy($text, $writtenBy->memberId, $writtenBy->accountId),
            $authorName,
            $trackingToken,
            // Checked again where the place is taken: under the booking's
            // lock, just before the message's row is written — the check in
            // writableText() only spares a refused message its rendering.
            fn() => $this->requireWrittenRoom($booking, $now)
        );
    }

    /** @throws RentalException no address, empty, too long, or too many */
    private function writableText(RentalBooking $booking, string $typed, \DateTimeImmutable $now): string
    {
        if (trim($booking->renterEmail) === '') {
            throw new RentalException(
                'Cette réservation n\'a pas d\'adresse e-mail pour le locataire : contactez-le par un autre moyen.'
            );
        }
        $text = self::cleaned($typed);
        if ($text === '') {
            throw new RentalException('Écrivez le message avant de l\'envoyer.');
        }
        if (mb_strlen($text) > self::MAX_WRITTEN_LENGTH) {
            throw new RentalException(
                'Le message dépasse ' . self::MAX_WRITTEN_LENGTH . ' caractères : raccourcissez-le.'
            );
        }
        $this->requireWrittenRoom($booking, $now);

        return $text;
    }

    /** @throws RentalException the hour's ceiling of « Écrire au locataire » is reached */
    private function requireWrittenRoom(RentalBooking $booking, \DateTimeImmutable $now): void
    {
        $lastHour = $this->sentEmails->countSince($booking->id, SentEmail::KIND_WRITTEN, $now->modify('-1 hour'));
        if ($lastHour >= self::MAX_WRITTEN_PER_HOUR) {
            throw new RentalException(
                'Beaucoup de messages ont déjà été écrits à ce locataire cette heure-ci : réessayez plus tard.'
            );
        }
    }

    /**
     * The managers' view: everything, oldest first — a conversation (D9).
     *
     * @param array<int, string> $documentNames
     * @param (\Closure(list<SentEmail>): array<int, string>)|null $authorNames
     *     who wrote each « Écrire au locataire » e-mail, by sent e-mail id
     * @param list<string>|null $unreadKeys what to show as new, when the
     *     caller has just marked everything read (markAllRead()'s answer);
     *     null reads the current state
     * @return list<array<string, mixed>>
     */
    public function managerThread(
        RentalBooking $booking,
        array $documentNames = [],
        ?\Closure $authorNames = null,
        ?array $unreadKeys = null
    ): array
    {
        return BookingMailTimeline::forManager($this->sources($booking, $documentNames, $authorNames, $unreadKeys));
    }

    /**
     * The renter's view (D10), oldest first.
     *
     * @param (\Closure(list<SentEmail>): array<int, string>)|null $authorNames
     * @return list<array<string, mixed>>
     */
    public function renterThread(RentalBooking $booking, ?\Closure $authorNames = null): array
    {
        return BookingMailTimeline::forRenter($this->sources($booking, [], $authorNames));
    }

    /**
     * Unread renter messages per booking, for the lists; a booking with
     * none is absent.
     *
     * @param RentalBooking[] $bookings
     * @return array<int, int>
     */
    public function unreadCounts(array $bookings): array
    {
        return $this->unread->countsFor(array_map(static fn(RentalBooking $b): int => $b->id, $bookings));
    }

    public function unreadCount(RentalBooking $booking): int
    {
        return $this->unreadCounts([$booking])[$booking->id] ?? 0;
    }

    /**
     * How many of the renter's messages wait for the unit, and since when
     * the latest one does — the dashboard's banner (D7).
     *
     * @return array{count: int, latest: ?\DateTimeImmutable}
     */
    public function unreadSummary(RentalBooking $booking): array
    {
        return $this->unread->summaryFor($booking->id);
    }

    /**
     * Opening the booking's messages reads them, for the whole unit.
     *
     * @return list<string> `source:id` of what was unread until now, so the
     *     page that opened them can still say which ones are new
     */
    public function markAllRead(RentalBooking $booking): array
    {
        $wasUnread = $this->unread->unreadKeys($booking->id);
        $this->unread->markAllRead($booking->id);

        return $wasUnread;
    }

    /**
     * The page that just showed these messages read them, for the whole
     * unit — and only them: one filed while the page was being put together
     * stays unread, so the banner and the tab still announce it.
     *
     * @param list<string> $keys `source:id` of the unread entries shown
     */
    public function markShownRead(RentalBooking $booking, array $keys): void
    {
        foreach ($keys as $key) {
            [$source, $id] = array_pad(explode(':', $key, 2), 2, '');
            $messageSource = MessageSource::tryFrom($source);
            if ($messageSource !== null && ctype_digit($id)) {
                $this->unread->markRead($booking->id, $messageSource, (int) $id);
            }
        }
    }

    /** @throws RentalException not a message from the renter of this booking */
    public function markRead(RentalBooking $booking, MessageSource $source, int $messageId): void
    {
        $this->requireRenterSide($booking, $source, $messageId);
        $this->unread->markRead($booking->id, $source, $messageId);
    }

    /** @throws RentalException not a message from the renter of this booking */
    public function markUnread(
        RentalBooking $booking,
        MessageSource $source,
        int $messageId,
        \DateTimeImmutable $now
    ): void
    {
        $this->requireRenterSide($booking, $source, $messageId);
        $this->unread->markUnread($booking->id, $source, $messageId, $now);
    }

    /**
     * « Afficher au locataire » / « Masquer au locataire » (#1998): a
     * manager's decision about one message of this booking's thread, for the
     * whole team, until one of them changes it. It moves nothing else — no
     * e-mail, no notification, no « lu » state — and opens no file: the
     * renter's page has no attachment to show, whatever is decided here.
     *
     * Checked and written under the booking's lock, so that two managers
     * deciding at once leave one decision, the later.
     *
     * @throws RentalException not a message of this booking's thread
     */
    public function decideVisibility(
        RentalBooking $booking,
        MessageSource $source,
        int $messageId,
        bool $visible,
        \DateTimeImmutable $now,
        ?int $actorUserAccountId = null
    ): void {
        $this->bookingRepository->withBookingLocked(
            $booking->id,
            function () use ($booking, $source, $messageId, $visible, $now): void {
                $filed = $this->requireInThread($booking, $source, $messageId);
                $this->visibility->decide(
                    $booking->id,
                    $source,
                    $messageId,
                    $visible,
                    $now,
                    $filed === null ? null : self::filedAt($booking, $filed)
                );
            }
        );

        // Which message and what was decided, never a word of it.
        $this->journal->log(
            'rental',
            'rental_message_visibility_decided',
            'info',
            'Message ' . ($visible ? 'affiché au' : 'masqué au') . ' locataire sur la page de suivi de '
                . $booking->reference,
            [
                'booking_id' => $booking->id,
                'source' => $source->value,
                'message_id' => $messageId,
                'visible' => $visible,
            ],
            $actorUserAccountId
        );
    }

    /**
     * @return ?InboundMessage the filed message, for a received one
     * @throws RentalException
     */
    private function requireInThread(RentalBooking $booking, MessageSource $source, int $messageId): ?InboundMessage
    {
        $filed = $source === MessageSource::INBOUND
            ? $this->communication?->filedMessage($booking, $messageId)
            : null;
        $belongs = match ($source) {
            MessageSource::PAGE => $this->renterMessages->belongsTo($booking->id, $messageId),
            MessageSource::INBOUND => $filed !== null,
            MessageSource::SENT => $this->sentEmails->findById($messageId)?->bookingId === $booking->id,
        };
        if (!$belongs) {
            throw new RentalException('Ce message n\'appartient pas à cette réservation.');
        }

        return $filed;
    }

    /** When this message was filed under this booking: which filing a decision is about. */
    private static function filedAt(RentalBooking $booking, InboundMessage $message): ?\DateTimeImmutable
    {
        foreach ($message->linksFor(RentalMessageConsumer::CONSUMER_ID) as $link) {
            if ($link->isWholeMessage() && $link->businessReference === $booking->reference) {
                return $link->createdAt;
            }
        }

        return null;
    }

    /**
     * A « lu » state is kept only for what reached the unit about this
     * booking: a page message of its own, or a received e-mail filed under
     * it — never an id taken from the form on another booking's word.
     */
    private function requireRenterSide(RentalBooking $booking, MessageSource $source, int $messageId): void
    {
        $belongs = match ($source) {
            MessageSource::PAGE => $this->renterMessages->belongsTo($booking->id, $messageId),
            MessageSource::INBOUND => ($message = $this->communication?->filedMessage($booking, $messageId)) !== null
                && !$message->isSent(),
            MessageSource::SENT => false,
        };
        if (!$belongs) {
            throw new RentalException('Ce message n\'appartient pas à cette réservation.');
        }
    }

    /**
     * @param array<int, string> $documentNames
     * @param (\Closure(list<SentEmail>): array<int, string>)|null $authorNames
     * @param list<string>|null $unreadKeys
     */
    private function sources(
        RentalBooking $booking,
        array $documentNames,
        ?\Closure $authorNames,
        ?array $unreadKeys = null
    ): ThreadSources {
        $sent = $this->sentEmails->findForBooking($booking->id);
        $written = array_values(array_filter($sent, static fn(SentEmail $e): bool => $e->isWritten()));
        $received = $this->communication?->timeline($booking) ?? [];
        $filings = [];
        foreach ($received as $message) {
            $filings[$message->id] = self::filedAt($booking, $message);
        }

        return new ThreadSources(
            $received,
            $sent,
            $documentNames,
            $this->renterMessages->findForBooking($booking->id),
            $this->renterAddresses($booking),
            $unreadKeys ?? $this->unread->unreadKeys($booking->id),
            $authorNames !== null && $written !== [] ? $authorNames($written) : [],
            // The same for both views (#1998), so that « Non visible par le
            // locataire » says what the renter's page really does.
            $this->renterAddresses($booking, $received),
            $this->visibility->decisionsFor($booking->id, $filings),
            $booking->showsRenterContacts(new \DateTimeImmutable())
        );
    }

    /**
     * The renter's addresses. Those their own page trusts ($received given):
     * not one the AI taught (#1966): its choice of booking was nobody's
     * decision, and a sender it filed here wrongly would show the renter
     * their mail and the unit's replies to them. A typed address, or one
     * learned from a message a person attached, still counts.
     *
     * @param list<\Modules\InboundMail\Api\InboundMessage>|null $received
     * @return list<string>
     */
    private function renterAddresses(RentalBooking $booking, ?array $received = null): array
    {
        $decidedByAPerson = [];
        foreach ($received ?? [] as $message) {
            if ($message->linkOrigin !== LinkOrigin::AI) {
                $decidedByAPerson[$message->id] = true;
            }
        }

        $addresses = [$booking->renterEmail];
        foreach ($this->bookingRepository->otherRenterEmails($booking->id) as $other) {
            if ($received === null || !$other->wasLearned() || isset($decidedByAPerson[$other->learnedFromMessageId])) {
                $addresses[] = $other->email;
            }
        }

        return $addresses;
    }

    /**
     * Plain text, as typed: line breaks kept and made uniform, control
     * characters dropped, surrounding blanks trimmed. Escaped where it is
     * printed — on a page and in an e-mail alike — never here.
     */
    private static function cleaned(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[^\P{C}\n\t]/u', '', $text);

        return trim($text);
    }
}
