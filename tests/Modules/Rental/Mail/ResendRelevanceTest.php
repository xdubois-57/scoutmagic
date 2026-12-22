<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Mail;

use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Mail\ResendRelevance;
use Modules\Rental\Mail\SentEmail;
use PHPUnit\Framework\TestCase;

/**
 * « Encore à renvoyer ? » (#1966, D12 b): an e-mail that asks the renter
 * for what is done or no longer possible is not resent; one that only
 * informs always is.
 */
final class ResendRelevanceTest extends TestCase
{
    private const FAILED_AT = '2026-12-12 10:00:00';

    /** The mockup's own case: a new copy came after the refusal that never left. */
    public function testARefusalIsNoLongerResentOnceANewCopyCame(): void
    {
        $reason = ResendRelevance::refusal(
            $this->failed('rental.copy_refused'),
            $this->booking(BookingStatus::CONTRACT_SENT, copy: '2026-12-16 09:00:00')
        );

        $this->assertSame('une nouvelle copie est arrivée le 16/12/2026', $reason);
        $this->assertSame(
            'Cet e-mail n\'est plus à renvoyer : une nouvelle copie est arrivée le 16/12/2026.',
            ResendRelevance::refusalMessage((string) $reason)
        );
    }

    public function testARefusalStaysToResendWhileNoCopyCame(): void
    {
        $this->assertNull(ResendRelevance::refusal(
            $this->failed('rental.copy_refused'),
            $this->booking(BookingStatus::CONTRACT_SENT)
        ));
    }

    /**
     * A replacement's copy refused (#927): the copy on the booking is the
     * one of the contract in force, older than the refusal, and answers
     * nothing — the refusal stays to resend.
     */
    public function testAnOlderCopyDoesNotAnswerARefusal(): void
    {
        $this->assertNull(ResendRelevance::refusal(
            $this->failed('rental.copy_refused'),
            $this->booking(BookingStatus::CONFIRMED, copy: '2026-11-30 09:00:00')
        ));
    }

    public function testTheReminderOfTheCopyIsPointlessOnceTheCopyIsIn(): void
    {
        $this->assertSame('la copie signée est arrivée le 16/12/2026', ResendRelevance::refusal(
            $this->failed('rental.signed_copy_reminder'),
            $this->booking(BookingStatus::CONTRACT_SENT, copy: '2026-12-16 09:00:00')
        ));
    }

    /**
     * A replacement contract (#927) goes out long after the copy of the
     * contract in force came: that older copy does not answer it.
     */
    public function testAContractIsPointlessOnlyForACopyThatCameAfterIt(): void
    {
        $contract = $this->failed('rental.contract');

        $this->assertNull(ResendRelevance::refusal(
            $contract,
            $this->booking(BookingStatus::CONFIRMED, copy: '2026-11-30 09:00:00')
        ));
        $this->assertSame('la copie signée est arrivée le 16/12/2026', ResendRelevance::refusal(
            $contract,
            $this->booking(BookingStatus::CONTRACT_SENT, copy: '2026-12-16 09:00:00')
        ));
    }

    /**
     * @return array<string, array{BookingStatus, string}>
     */
    public static function endedBookings(): array
    {
        return [
            'refused' => [BookingStatus::REFUSED, 'la demande a été refusée depuis'],
            'cancelled' => [BookingStatus::CANCELLED, 'la réservation a été annulée depuis'],
            'expired' => [BookingStatus::EXPIRED, 'la réservation a expiré depuis'],
            'closed' => [BookingStatus::CLOSED, 'la location est clôturée'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('endedBookings')]
    public function testNothingIsAskedOfTheRenterOfABookingThatEnded(BookingStatus $status, string $reason): void
    {
        $booking = $this->booking($status, finalAt: '2026-12-14 10:00:00');

        foreach (['rental.contract', 'rental.signed_copy_reminder', 'rental.copy_refused'] as $kind) {
            $this->assertSame($reason, ResendRelevance::refusal($this->failed($kind), $booking), $kind);
        }
    }

    /** « Votre réservation est confirmée » never reaches a renter whose booking was cancelled since. */
    public function testADecisionOvertakenByTheEndOfTheBookingIsNotResent(): void
    {
        $decision = $this->failed('rental.decision');

        $this->assertSame('la réservation a été annulée depuis', ResendRelevance::refusal(
            $decision,
            $this->booking(BookingStatus::CANCELLED, finalAt: '2026-12-14 10:00:00')
        ));
        // The cancellation's own e-mail: written after the booking ended.
        $this->assertNull(ResendRelevance::refusal(
            $decision,
            $this->booking(BookingStatus::CANCELLED, finalAt: '2026-12-12 09:59:00')
        ));
        $this->assertNull(ResendRelevance::refusal($decision, $this->booking(BookingStatus::CONFIRMED)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function informativeKinds(): array
    {
        return [
            'acknowledgement' => ['rental.acknowledgement'],
            'document' => ['rental.document'],
            'practical information' => ['rental.practical_info'],
            'signed contract' => ['rental.signed_contract'],
            'modification abandoned' => ['rental.modification_cancelled'],
            'tracking link' => ['rental.tracking_link'],
            'written message' => [SentEmail::KIND_WRITTEN],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('informativeKinds')]
    public function testAnEmailThatOnlyInformsStaysToResendWhateverHappened(string $kind): void
    {
        $this->assertNull(ResendRelevance::refusal(
            $this->failed($kind),
            $this->booking(BookingStatus::CANCELLED, finalAt: '2026-12-14 10:00:00', copy: '2026-12-13 10:00:00')
        ));
    }

    private function failed(string $kind): SentEmail
    {
        return new SentEmail(
            1,
            42,
            $kind,
            'camille@example.test',
            'Objet',
            'Texte',
            '<p>Texte</p>',
            [],
            '<m@site>',
            SentEmail::STATUS_FAILED,
            new \DateTimeImmutable(self::FAILED_AT)
        );
    }

    private function booking(BookingStatus $status, ?string $finalAt = null, ?string $copy = null): RentalBooking
    {
        return new RentalBooking(
            id: 42,
            assetId: 7,
            reference: 'LOC-K7Q2M4',
            arrivalDate: '2027-03-12',
            departureDate: '2027-03-14',
            units: 1,
            estimatedPersons: 14,
            renterCategoryId: null,
            renterName: 'Camille Renard',
            renterEmail: 'camille@example.test',
            renterPhone: null,
            renterOrganisation: null,
            purpose: null,
            renterComment: null,
            status: $status,
            receivedAt: new \DateTimeImmutable('2026-11-28 10:00:00'),
            finalAt: $finalAt === null ? null : new \DateTimeImmutable($finalAt),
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
            privacyAcknowledgedAt: null,
            signedCopyReceivedAt: $copy === null ? null : new \DateTimeImmutable($copy)
        );
    }
}
