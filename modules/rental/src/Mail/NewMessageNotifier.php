<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

use Core\Journal\JournalService;
use Core\Notification\NotificationService;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Service\ManagerRecipientResolver;

/**
 * « Nouveau message du locataire » (#720): a message just filed under a
 * booking is announced to the people who run its asset.
 *
 * The same door as « Nouvelle demande de location »: the notification
 * system, and the asset's reachable managers — the Staff d'U when it has
 * none (`ManagerRecipientResolver`). So a manager who switched it off on
 * their account is not told, and nobody is told twice by the same
 * delivery.
 *
 * **The booking, never the sender or the subject.** A notification travels
 * as a push to a phone's lock screen; what the renter wrote stays behind
 * the booking's own permission check, one tap away.
 *
 * **It never throws.** It is called while a message is being filed, and
 * the filing — the association, the attachments becoming documents — must
 * not depend on whether anybody could be told. A failure is journaled
 * instead: the booking's reference and the kind of error, never its text,
 * which may quote an address.
 */
class NewMessageNotifier
{
    public const TYPE = 'rental.new_message';

    public function __construct(
        private NotificationService $notifications,
        private ManagerRecipientResolver $recipients,
        private RentalAssetRepository $assetRepository,
        private ?JournalService $journal = null
    ) {
    }

    /**
     * @param bool $senderVerified false when the receiving server did not
     *                             vouch for `From:` (issue #1121): the
     *                             notification then says the message
     *                             PRESENTS itself as the renter's
     */
    public function messageFiled(RentalBooking $booking, bool $senderVerified): void
    {
        $this->safely($booking, fn() => $this->announce(
            $booking,
            $senderVerified
                ? 'Nouveau message du locataire — '
                : 'Message non vérifié se présentant comme le locataire — ',
            'Un e-mail a été rattaché à la réservation ' . $booking->reference . '.'
                . ($senderVerified ? '' : ' Le serveur de réception n\'a pas confirmé son expéditeur : '
                    . 'vérifiez-le avant de vous y fier.')
        ));
    }

    /**
     * A message written on the tracking page (#1966). Announced once, here:
     * it never travels as an e-mail, so inbound mail never files it again.
     * Written behind the booking's own token, so it is the renter's — or
     * of whoever they gave their link to.
     */
    public function messageWritten(RentalBooking $booking): void
    {
        $this->safely($booking, fn() => $this->announce(
            $booking,
            'Nouveau message du locataire — ',
            'Un message a été écrit depuis la page de suivi de la réservation ' . $booking->reference . '.'
        ));
    }

    private function safely(RentalBooking $booking, \Closure $announce): void
    {
        try {
            $announce();
        } catch (\Throwable $e) {
            // Without the client: on the public page message's path the
            // client is the renter, whose address is never kept (#1966).
            $this->journal?->logWithoutClient(
                'rental',
                'rental_new_message_not_sent',
                'error',
                '« Nouveau message du locataire » non envoyé pour la réservation ' . $booking->reference
                    . ' (' . (new \ReflectionClass($e))->getShortName() . ').',
                ['booking_id' => $booking->id]
            );
        }
    }

    private function announce(RentalBooking $booking, string $titlePrefix, string $body): void
    {
        $asset = $this->assetRepository->findById($booking->assetId);
        if ($asset === null) {
            return;
        }

        $recipients = $this->recipients->recipientsFor($asset->id, 'new_message');
        if ($recipients === []) {
            return;
        }

        $this->notifications->dispatch(self::TYPE, $recipients, [
            'title' => $titlePrefix . $asset->name,
            'body' => $body,
            'url' => '/mes-locations/' . rawurlencode($asset->slug) . '/reservations/' . $booking->id . '/courrier',
        ]);
    }
}
