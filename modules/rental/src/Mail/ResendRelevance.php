<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;

/**
 * Is a failed e-mail still worth sending? (#1966, D12 b) — the one rule
 * the Messages page reads to show « Renvoyer » or the reason in its place,
 * and that `RentalManagementController::resendEmail()` and
 * `RentalBookingMailService::resend()` both apply before anything leaves.
 *
 * **Only an e-mail that asks the renter to act can become pointless**: sign
 * and send back the contract, send the copy still missing, send another one
 * after a refusal. Once the copy is in, or the booking is over, resending it
 * would ask for something already done or no longer possible. The decision
 * e-mail counts too, for the booking that ended after it: « Votre
 * réservation est confirmée » must not reach a renter whose booking was
 * cancelled since. Everything else — an acknowledgement, a document, the
 * practical information, a message somebody wrote — only informs, and
 * stays resendable, with its double-send protection.
 *
 * **Comparing with the e-mail's date is safe here** although a retry moves
 * that date (`RentalSentEmailRepository::recordAttempt()`): every retry goes
 * through this rule, so none happens once the copy came or the booking
 * ended, and the date cannot overtake the event that made it pointless.
 *
 * Kept apart from the other refusals of « Renvoyer » — a document since
 * replaced, a contract whose dates can no longer be held — which are about
 * the attachment, not about the e-mail, and live with the attachment.
 */
final class ResendRelevance
{
    /** The e-mails that ask the renter for their signed copy, one way or another. */
    private const ASKS_FOR_A_COPY = [
        'rental.contract',
        'rental.signed_copy_reminder',
        'rental.copy_refused',
    ];

    private const DECISION = 'rental.decision';

    /**
     * Why this e-mail is no longer to be resent, as the end of « plus à
     * renvoyer : … » — or null when it still is.
     */
    public static function refusal(SentEmail $sent, RentalBooking $booking): ?string
    {
        if (in_array($sent->kind, self::ASKS_FOR_A_COPY, true)) {
            return self::copyNoLongerAskedFor($sent, $booking);
        }

        if ($sent->kind === self::DECISION
            && $booking->status->isFinal()
            && $booking->finalAt !== null
            && $booking->finalAt > $sent->sentAt
        ) {
            return self::ended($booking->status);
        }

        return null;
    }

    /** What the server answers a « Renvoyer » the rule refuses. */
    public static function refusalMessage(string $reason): string
    {
        return 'Cet e-mail n\'est plus à renvoyer : ' . $reason . '.';
    }

    private static function copyNoLongerAskedFor(SentEmail $sent, RentalBooking $booking): ?string
    {
        if ($booking->status->isFinal()) {
            return self::ended($booking->status);
        }

        $copy = $booking->signedCopyReceivedAt;
        if ($copy === null) {
            return null;
        }

        return match ($sent->kind) {
            // A refused copy never counts, but the copy in may be the one
            // of the contract in force, older than the refusal of a
            // replacement's copy: only a copy that came after answers it.
            'rental.copy_refused' => $copy > $sent->sentAt
                ? 'une nouvelle copie est arrivée le ' . $copy->format('d/m/Y')
                : null,
            'rental.signed_copy_reminder' => 'la copie signée est arrivée le ' . $copy->format('d/m/Y'),
            // A replacement contract (#927) goes out while the copy of the
            // contract in force is long in: only a copy that came after the
            // e-mail answers it.
            default => $copy > $sent->sentAt ? 'la copie signée est arrivée le ' . $copy->format('d/m/Y') : null,
        };
    }

    private static function ended(BookingStatus $status): string
    {
        return match ($status) {
            BookingStatus::REFUSED => 'la demande a été refusée depuis',
            BookingStatus::CANCELLED => 'la réservation a été annulée depuis',
            BookingStatus::EXPIRED => 'la réservation a expiré depuis',
            default => 'la location est clôturée',
        };
    }
}
