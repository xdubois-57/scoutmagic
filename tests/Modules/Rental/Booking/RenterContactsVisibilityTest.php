<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Booking;

use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1538: the renter contacts and the emergency number are a
 * confirmed booking's — anyone who fills in the public form gets a
 * tracking page, so before confirmation they would be a manager's personal
 * details handed to an unknown visitor. A closed stay keeps them for a
 * while after the departure, for the deposit and the balance.
 */
final class RenterContactsVisibilityTest extends TestCase
{
    private function booking(BookingStatus $status): RentalBooking
    {
        return new RentalBooking(
            id: 1,
            assetId: 7,
            reference: 'LOC-2027-0001',
            arrivalDate: '2027-07-17',
            departureDate: '2027-07-20',
            units: 1,
            estimatedPersons: 30,
            renterCategoryId: null,
            renterName: 'Marie Dupont',
            renterEmail: 'marie@example.org',
            renterPhone: '0470 12 34 56',
            renterOrganisation: null,
            purpose: 'Week-end de section',
            renterComment: null,
            status: $status,
            receivedAt: new \DateTimeImmutable('2027-01-04 10:00:00'),
            finalAt: null,
            holdUntil: null,
            holdOrigin: null,
            estimatedPrice: null,
            estimatedTotalCents: null,
            agreedPrice: null,
            agreedTotalCents: null,
            conditionsVersion: null,
            conditionsHash: null,
            conditionsAcceptedAt: null,
            privacyVersion: null,
            privacyHash: null,
            privacyAcknowledgedAt: null
        );
    }

    /** @return array<string, array{BookingStatus}> */
    public static function notYetCommitted(): array
    {
        $statuses = [];
        foreach (BookingStatus::cases() as $status) {
            if ($status !== BookingStatus::CONFIRMED && $status !== BookingStatus::CLOSED) {
                $statuses[$status->value] = [$status];
            }
        }

        return $statuses;
    }

    #[DataProvider('notYetCommitted')]
    public function testARequestOrADeadBookingShowsNoContact(BookingStatus $status): void
    {
        $this->assertFalse(
            $this->booking($status)->showsRenterContacts(new \DateTimeImmutable('2027-07-18 12:00:00'))
        );
    }

    public function testAConfirmedBookingShowsThemWhateverTheDate(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);

        $this->assertTrue($booking->showsRenterContacts(new \DateTimeImmutable('2027-01-05')));
        $this->assertTrue($booking->showsRenterContacts(new \DateTimeImmutable('2028-01-05')));
    }

    public function testAClosedStayShowsThemUntilThirtyDaysAfterTheDeparture(): void
    {
        $booking = $this->booking(BookingStatus::CLOSED);

        $this->assertSame(30, RentalBooking::CONTACTS_AFTER_DEPARTURE_DAYS);
        $this->assertTrue($booking->showsRenterContacts(new \DateTimeImmutable('2027-07-21 09:00:00')));
        $this->assertTrue($booking->showsRenterContacts(new \DateTimeImmutable('2027-08-19 23:59:00')));
        $this->assertFalse($booking->showsRenterContacts(new \DateTimeImmutable('2027-08-20 00:00:00')));
    }
}
