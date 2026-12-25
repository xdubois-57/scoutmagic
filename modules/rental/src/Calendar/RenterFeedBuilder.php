<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Calendar;

use Modules\Calendar\Api\VirtualEvent;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Repository\RentalAsset;

/**
 * The renter's own ICS feed — one booking, served by capability token
 * (§6.32).
 *
 * **Nothing is stored and `FileAccessGuard` is not involved**: this is not
 * a file, it is a document generated on request from the booking. The
 * token in the URL is the same tracking capability that opens their page,
 * verified the same way, and it grants exactly this one booking.
 *
 * Content is deliberately minimal: dates, the asset, the contacts they are
 * allowed to have and the emergency number — both only for a confirmed
 * booking ({@see RentalBooking::showsRenterContacts()}, #1538) — and a link
 * back to their page.
 * Never a price, never an internal comment, never another booking.
 *
 * **A cancelled booking produces a cancelled event, not an error** — a
 * renter who subscribed and then cancelled must have the entry disappear
 * from their phone, which only happens if the feed keeps saying it is off.
 *
 * Produces the same `VirtualEvent` shape the calendar provider does, so
 * both paths render through one ICS generator rather than two that drift.
 */
class RenterFeedBuilder
{
    public function __construct(private string $baseUrl = '', private string $unitShortName = '')
    {
    }

    /**
     * @param array<int, array{manager: mixed, display_name: string, email: ?string, phone: ?string}> $renterContacts
     */
    public function build(
        RentalBooking $booking,
        RentalAsset $asset,
        string $trackingToken,
        array $renterContacts = [],
        bool $showsEmergencyPhone = false
    ): VirtualEvent {
        return new VirtualEvent(
            // This feed's own UID, not the one the unit's calendars give
            // the booking: renters are already subscribed under it, and
            // another would replace the entry they hold (issue #1988).
            uid: self::uid($booking->id),
            // No calendar to belong to — this feed IS the calendar. Zero
            // rather than a made-up id, so nothing can mistake it for a
            // real one.
            calendarId: 0,
            title: $this->title($asset),
            startDate: $booking->arrivalDate,
            endDate: $booking->departureDate,
            startTime: self::timeOrNull($asset->arrivalTime),
            endTime: self::timeOrNull($asset->departureTime),
            location: $asset->name,
            description: $this->description($booking, $asset, $renterContacts, $showsEmergencyPhone),
            url: $this->trackingUrl($booking, $trackingToken),
            isCancelled: !$booking->status->occupiesTheAsset(),
            sequence: $booking->status->isFinal() ? 1 : 0,
            updatedAt: null,
            // A request that has been received, is being examined, or has
            // a proposal out is not a booking yet. Published as CONFIRMED
            // it reads, in the renter's own calendar, exactly like the
            // week they have been promised — and a refusal a fortnight
            // later leaves them having planned around it.
            isTentative: !$booking->status->firmlyOccupiesTheAsset()
        );
    }

    public static function uid(int $bookingId): string
    {
        return 'rental-booking-' . $bookingId . '-cal0@scoutmagic';
    }

    public function calendarName(RentalBooking $booking): string
    {
        return 'Location ' . $booking->reference;
    }

    /**
     * The renter's own calendar holds more than this unit: the entry says
     * whose hall it is and that it is a rental (issue #1943). No short name,
     * no prefix — never empty brackets.
     */
    private function title(RentalAsset $asset): string
    {
        $shortName = trim($this->unitShortName);

        return ($shortName === '' ? '' : '[' . $shortName . '] ') . 'Location de ' . $asset->name;
    }

    /**
     * @param array<int, array{manager: mixed, display_name: string, email: ?string, phone: ?string}> $renterContacts
     */
    private function description(
        RentalBooking $booking,
        RentalAsset $asset,
        array $renterContacts,
        bool $showsEmergencyPhone
    ): string {
        $lines = [$booking->reference, $booking->status->label()];

        foreach ($renterContacts as $contact) {
            $line = 'Contact : ' . $contact['display_name'];
            if (($contact['phone'] ?? null) !== null) {
                $line .= ' — ' . $contact['phone'];
            }
            if (($contact['email'] ?? null) !== null) {
                $line .= ' — ' . $contact['email'];
            }
            $lines[] = $line;
        }

        // Shown here and on their own page, nowhere else (§6.6), and only
        // once the booking is confirmed (#1538) — the caller decides.
        if ($showsEmergencyPhone && $asset->emergencyPhone !== null && $asset->emergencyPhone !== '') {
            $lines[] = 'Urgence : ' . $asset->emergencyPhone;
        }

        return implode("\n", $lines);
    }

    private function trackingUrl(RentalBooking $booking, string $trackingToken): ?string
    {
        $base = rtrim($this->baseUrl, '/');

        return $base === ''
            ? null
            : $base . '/locations/suivi/' . $booking->id . '/' . $trackingToken;
    }

    private static function timeOrNull(?string $time): ?string
    {
        return $time !== null && trim($time) !== '' ? $time : null;
    }
}
