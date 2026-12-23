<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

use Modules\Rental\Booking\RentalBooking;

/**
 * How the renter's own words and identity are handled before anything of a
 * booking goes to a model (#1836, #2002): the purpose and the message of
 * the request with their addresses, phone numbers and known names masked.
 * **Never** the renter's name, e-mail address or phone number themselves:
 * those are fields of the booking, and `BookingFile` says only whether
 * they are filled in.
 */
final class RequestSummary
{
    /**
     * What the site knows of who the renter is, and so never sends.
     *
     * @return list<string>
     */
    public static function known(RentalBooking $booking): array
    {
        return array_values(array_filter(
            [$booking->renterName, (string) $booking->renterOrganisation],
            static fn(string $name): bool => trim($name) !== ''
        ));
    }

    /** $text masked, on one line, or « non précisé ». */
    public static function free(?string $text, RentalBooking $booking): string
    {
        $masked = PersonalDataMask::names(
            PersonalDataMask::mask((string) $text),
            self::known($booking)
        );
        $text = trim((string) preg_replace('/\s+/u', ' ', $masked));

        return $text !== '' ? $text : 'non précisé';
    }
}
