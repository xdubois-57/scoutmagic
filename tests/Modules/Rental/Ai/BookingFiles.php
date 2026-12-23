<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Ai;

use Modules\Rental\Ai\BookingFile;
use Modules\Rental\Ai\FactState;
use Modules\Rental\Booking\BookingMilestone;
use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;

/**
 * Fictitious bookings for the « Ce qui manque » tests (#2002), the case the
 * maintainer reported first: everything on file, the contract signed and
 * countersigned, the deposit awaited.
 */
final class BookingFiles
{
    public const NAME = 'Jeanne Martin';
    public const EMAIL = 'jeanne@example.be';
    public const PHONE = '+32 495 11 22 33';
    public const ORGANISATION = 'Les Scouts de Nulle Part';

    /** @param array<string, mixed> $overrides named arguments of `RentalBooking` */
    public static function booking(array $overrides = []): RentalBooking
    {
        $arguments = $overrides + [
            'id' => 7,
            'assetId' => 1,
            'reference' => 'LOC-K7Q2M4',
            'arrivalDate' => '2027-07-01',
            'departureDate' => '2027-07-04',
            'units' => 1,
            'estimatedPersons' => 20,
            'renterCategoryId' => 3,
            'renterName' => self::NAME,
            'renterEmail' => self::EMAIL,
            'renterPhone' => self::PHONE,
            'renterOrganisation' => self::ORGANISATION,
            'purpose' => 'Week-end de groupe',
            'renterComment' => null,
            'status' => BookingStatus::RECEIVED,
            'receivedAt' => new \DateTimeImmutable('2027-01-10 10:00:00'),
            'finalAt' => null,
            'holdUntil' => null,
            'holdOrigin' => null,
            'estimatedPrice' => null,
            'estimatedTotalCents' => null,
            'agreedPrice' => null,
            'agreedTotalCents' => null,
            'conditionsVersion' => 'v1',
            'conditionsHash' => str_repeat('0', 64),
            'conditionsAcceptedAt' => new \DateTimeImmutable('2027-01-10 10:00:00'),
            'privacyVersion' => null,
            'privacyHash' => null,
            'privacyAcknowledgedAt' => null,
            'signedCopyReceivedAt' => new \DateTimeImmutable('2027-01-20 09:00:00'),
        ];

        return new RentalBooking(...$arguments);
    }

    /**
     * The booking's steps by the site's own rules: the contract generated,
     * sent, signed and countersigned, the deposit, the balance and the
     * security deposit still to come.
     *
     * @return list<BookingMilestone>
     */
    public static function countersignedAwaitingTheDeposit(RentalBooking $booking): array
    {
        return BookingMilestones::for($booking, new \DateTimeImmutable('2027-01-25 12:00:00'), [
            BookingMilestones::CONTRACT_GENERATED => true,
            BookingMilestones::CONTRACT_SENT => true,
            BookingMilestones::SIGNED_COPY_RECEIVED => true,
            BookingMilestones::CONTRACT_COUNTERSIGNED => true,
            BookingMilestones::DEPOSIT_RECEIVED => false,
            BookingMilestones::BALANCE_RECEIVED => false,
            BookingMilestones::SECURITY_DEPOSIT_RECEIVED => false,
        ]);
    }

    /** The case reported in #2002, as the model now reads it. */
    public static function reportedCase(?RentalBooking $booking = null): BookingFile
    {
        $booking ??= self::booking();

        return BookingFile::of(
            $booking,
            'Local Saint-Georges',
            '16:00',
            '11:00',
            'Mouvement de jeunesse',
            true,
            FactState::PRESENT,
            self::countersignedAwaitingTheDeposit($booking)
        );
    }
}
