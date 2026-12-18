<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

use Modules\Rental\Booking\RentalBooking;

/**
 * What is said about a request when the model is asked what it leaves out
 * (#1836): the asset, the dates, the announced number of people, the purpose,
 * the type of organisation and the renter's own message — the addresses and
 * phone numbers in the free text masked. **Never** the renter's name, e-mail
 * address or phone number: those are fields of the booking, and none of them
 * is read here.
 */
final class RequestSummary
{
    public static function of(RentalBooking $booking, string $assetName, ?string $categoryLabel): string
    {
        $lines = [
            'Bien : ' . $assetName,
            'Arrivée : ' . $booking->arrivalDate,
            'Départ : ' . $booking->departureDate,
            'Personnes annoncées : ' . (
                $booking->estimatedPersons !== null ? (string) $booking->estimatedPersons : 'non précisé'
            ),
            'Objet : ' . self::free($booking->purpose, $booking),
            'Type d\'organisation : ' . (
                $categoryLabel !== null && $categoryLabel !== '' ? $categoryLabel : 'non précisé'
            ),
            'Message du locataire : ' . self::free($booking->renterComment, $booking),
        ];

        return implode("\n", $lines);
    }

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

    private static function free(?string $text, RentalBooking $booking): string
    {
        $masked = PersonalDataMask::names(
            PersonalDataMask::mask((string) $text),
            self::known($booking)
        );
        $text = trim((string) preg_replace('/\s+/u', ' ', $masked));

        return $text !== '' ? $text : 'non précisé';
    }
}
