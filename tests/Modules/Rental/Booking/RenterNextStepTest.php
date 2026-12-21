<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Booking;

use Modules\Rental\Booking\BookingJourney;
use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Booking\RenterNextStep;
use Modules\Rental\Payment\SecurityDepositStatus;
use PHPUnit\Framework\TestCase;

/**
 * « Et maintenant ? » for the renter (#708, IT-15): one sentence per step
 * and per status, in their words, with the date when there is one.
 */
final class RenterNextStepTest extends TestCase
{
    private function booking(
        BookingStatus $status = BookingStatus::RECEIVED,
        ?string $holdUntil = null,
        ?string $signedCopyReceivedAt = null
    ): RentalBooking {
        return new RentalBooking(
            id: 1,
            assetId: 7,
            reference: 'LOC-A2B3C4',
            arrivalDate: '2027-07-17',
            departureDate: '2027-07-20',
            units: 1,
            estimatedPersons: 30,
            renterCategoryId: null,
            renterName: 'Marie Dupont',
            renterEmail: 'marie@example.org',
            renterPhone: null,
            renterOrganisation: null,
            purpose: null,
            renterComment: null,
            status: $status,
            receivedAt: new \DateTimeImmutable('2027-01-04 10:00:00'),
            finalAt: null,
            holdUntil: $holdUntil === null ? null : new \DateTimeImmutable($holdUntil),
            holdOrigin: $holdUntil === null ? null : HoldOrigin::MANAGER,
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
            signedCopyReceivedAt: $signedCopyReceivedAt === null ? null : new \DateTimeImmutable($signedCopyReceivedAt)
        );
    }

    /**
     * @param array<string, bool> $extras
     * @param list<string> $manual
     */
    private function journey(RentalBooking $booking, array $extras = [], array $manual = []): BookingJourney
    {
        return BookingJourney::of(
            BookingMilestones::for($booking, $this->now(), $extras, [], [], $manual),
            $booking->status
        );
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2027-01-10 12:00:00');
    }

    /** Every step the checklist knows has its sentence — no step falls through. */
    public function testEveryStepHasASentenceInTheRentersWords(): void
    {
        foreach (array_keys(BookingMilestones::ACTORS) as $key) {
            $booking = $this->booking(BookingStatus::CONFIRMED);
            $sentence = RenterNextStep::forStep($key, $booking, $this->now())->sentence;

            $this->assertNotSame('', $sentence, $key);
            $this->assertMatchesRegularExpression('/^(À vous|Rien à faire)/u', $sentence, $key);
            $this->assertDoesNotMatchRegularExpression('/jalon|statut|milestone|_/iu', $sentence, $key);
        }
    }

    /** Every status, too — the ones a step speaks for and the final ones. */
    public function testEveryStatusEndsInASentence(): void
    {
        foreach (BookingStatus::cases() as $status) {
            $booking = $this->booking($status);
            $sentence = RenterNextStep::of($booking, $this->journey($booking), $this->now())->sentence;

            $this->assertMatchesRegularExpression('/^(À vous|Rien à faire)/u', $sentence, $status->value);
        }
    }

    public function testANewRequestHasNothingToDoAndSaysWhatComesNext(): void
    {
        $booking = $this->booking(BookingStatus::RECEIVED, '2027-02-01');

        $step = RenterNextStep::of(
            $booking,
            $this->journey($booking, [BookingMilestones::CONTRACT_GENERATED => false]),
            $this->now()
        );

        $this->assertSame(
            "Rien à faire de votre côté pour l'instant : nous étudions votre demande et vous enverrons le contrat."
            . " Les dates vous sont réservées jusqu'au 01/02/2027.",
            $step->sentence
        );
        $this->assertFalse($step->onTrackingPage);
    }

    public function testTheSignedCopyIsTheRentersOnTheirTrackingPageWithTheDate(): void
    {
        $booking = $this->booking(BookingStatus::CONTRACT_SENT, '2027-02-15');

        $step = RenterNextStep::of($booking, $this->journey($booking, [
            BookingMilestones::CONTRACT_GENERATED => true,
            BookingMilestones::CONTRACT_SENT => true,
            BookingMilestones::SIGNED_COPY_RECEIVED => false,
        ]), $this->now());

        $this->assertSame(
            'À vous : signez le contrat et déposez votre copie signée sur votre page de suivi.'
            . " Les dates vous sont réservées jusqu'au 15/02/2027.",
            $step->sentence
        );
        $this->assertTrue($step->onTrackingPage);
    }

    /** The contract's own e-mail names the hold it is about to set. */
    public function testTheContractsEmailNamesTheHoldItSets(): void
    {
        $step = RenterNextStep::signContract($this->booking(), $this->now(), new \DateTimeImmutable('2027-03-01'));

        $this->assertStringEndsWith("jusqu'au 01/03/2027.", $step->sentence);
    }

    /**
     * A hold that has run out is not promised any more: the manager's
     * « Cycle de vie » says the dates are free, and the renter must not be
     * told they are reserved until a day already past (IT-01).
     */
    public function testALapsedHoldIsNoLongerPromised(): void
    {
        $lapsed = $this->booking(BookingStatus::RECEIVED, '2027-01-08');
        $step = RenterNextStep::of(
            $lapsed,
            $this->journey($lapsed, [BookingMilestones::CONTRACT_GENERATED => false]),
            $this->now()
        );
        $this->assertSame(
            "Rien à faire de votre côté pour l'instant : nous étudions votre demande et vous enverrons le contrat.",
            $step->sentence
        );

        $question = $this->booking(BookingStatus::INFO_REQUESTED, '2027-01-08');
        $this->assertStringNotContainsString(
            'réservées',
            RenterNextStep::of($question, $this->journey($question), $this->now())->sentence
        );
        $this->assertStringNotContainsString(
            'réservées',
            RenterNextStep::signContract($this->booking(BookingStatus::CONTRACT_SENT, '2027-01-08'), $this->now())
                ->sentence
        );
    }

    /**
     * Every step that can come while the dates are still held says so:
     * the tracking page has no other line for the hold once a sentence
     * stands there — the countersignature and the deposit used to drop it.
     */
    public function testEveryStepSaysAHoldStillRunning(): void
    {
        $booking = $this->booking(BookingStatus::CONTRACT_SENT, '2027-02-15');

        foreach (array_keys(BookingMilestones::ACTORS) as $key) {
            $sentence = RenterNextStep::forStep($key, $booking, $this->now())->sentence;

            $this->assertSame(
                1,
                substr_count($sentence, "Les dates vous sont réservées jusqu'au 15/02/2027."),
                $key
            );
        }

        $confirmed = $this->booking(BookingStatus::CONFIRMED, '2027-02-15');
        $this->assertStringNotContainsString(
            'réservées',
            RenterNextStep::forStep(BookingMilestones::DEPOSIT_RECEIVED, $confirmed, $this->now())->sentence
        );
    }

    public function testAPaymentSaysItsDueDateAndItsCommunication(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);

        $step = RenterNextStep::forStep(BookingMilestones::DEPOSIT_RECEIVED, $booking, $this->now(), [
            'deposit_due_date' => '2027-03-10',
            'communication' => '+++123/4567/89012+++',
        ]);

        $this->assertSame(
            "À vous : pour votre réservation LOC-A2B3C4, versez l'acompte en indiquant la communication +++123/4567/89012+++ avant le 10/03/2027.",
            $step->sentence
        );
    }

    public function testTheSecurityDepositIsAskedWithTheBookingsOneCommunication(): void
    {
        // One receivable, one communication (issue #927): the security
        // deposit has none of its own, and the sentence must not lose it.
        $booking = $this->booking(BookingStatus::CONFIRMED);

        $step = RenterNextStep::forStep(BookingMilestones::SECURITY_DEPOSIT_RECEIVED, $booking, $this->now(), [
            'communication' => '+++123/4567/89012+++',
            'security_deposit' => ['amount_cents' => 15000, 'due_date' => '2027-03-10'],
        ]);

        $this->assertSame(
            'À vous : pour votre réservation LOC-A2B3C4, versez la caution en indiquant la communication +++123/4567/89012+++ avant le 10/03/2027.',
            $step->sentence
        );
    }

    /**
     * A replacement contract out for signature comes first (#927, chantier
     * §2.4): the renter signs the new contract, whatever the booking's own
     * next step says.
     */
    public function testAReplacementContractToSignIsTheRenters(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);

        $step = RenterNextStep::of($booking, $this->replacementJourney($booking, $this->now()), $this->now());

        $this->assertSame(
            'À vous : signez le nouveau contrat et déposez votre copie signée sur votre page de suivi.',
            $step->sentence
        );
        $this->assertTrue($step->onTrackingPage);
    }

    /**
     * Its e-mail failed (#1966, C5): the renter holds no new contract, so
     * they are not told to sign one — the page's contract box says the same
     * (`RentalSignedContractService::REPLACEMENT_NOT_RECEIVED`). A project
     * frozen without any contract reads the same way.
     */
    public function testAReplacementContractThatNeverReachedTheRenterIsNotTheirsToSign(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);

        foreach ([$this->replacementJourney($booking, null), $this->replacementJourney($booking, null, false)] as $journey) {
            $step = RenterNextStep::of($booking, $journey, $this->now());

            $this->assertSame(
                "Rien à faire de votre côté pour l'instant : un nouveau contrat va vous être envoyé.",
                $step->sentence
            );
            $this->assertFalse($step->onTrackingPage);
        }
    }

    /** A sent modification project, with its replacement contract sent at `$sentAt` (null: its e-mail failed). */
    private function replacementJourney(
        RentalBooking $booking,
        ?\DateTimeImmutable $sentAt,
        bool $withContract = true
    ): BookingJourney {
        $modification = new \Modules\Rental\Booking\BookingModification(
            7, $booking->id, \Modules\Rental\Booking\ModificationStatus::SENT,
            '2027-07-01', '2027-07-05', 1, 20, null, 48000, null, null,
            '2027-07-01', '2027-07-04', 1, 20, 36000, 9, null, $this->now()
        );
        $contract = new \Modules\Rental\Document\RentalDocument(
            9, $booking->id, 1, \Modules\Rental\Document\DocumentType::CONTRACT, 2, true, null, null,
            $sentAt, null, $this->now(), modificationId: 7, inActiveModification: true
        );

        return BookingJourney::of(
            BookingMilestones::for($booking, $this->now(), [], [], [], []),
            $booking->status,
            \Modules\Rental\Booking\ModificationProgress::of($modification, $withContract ? [$contract] : [])
        );
    }

    /**
     * A signed copy received holds the dates firmly (#1966, C4): they no
     * longer lapse, so no deadline is announced — whatever `hold_until`
     * still says, and before the expiry task has run.
     */
    public function testAFirmHoldAnnouncesNoDeadline(): void
    {
        $booking = $this->booking(BookingStatus::CONTRACT_SENT, '2027-02-15', '2027-01-09 10:00:00');
        $journey = $this->journey($booking, [
            BookingMilestones::CONTRACT_GENERATED => true,
            BookingMilestones::CONTRACT_SENT => true,
            BookingMilestones::SIGNED_COPY_RECEIVED => true,
            BookingMilestones::CONTRACT_COUNTERSIGNED => false,
        ]);

        $step = RenterNextStep::of($booking, $journey, $this->now());

        $this->assertSame("Rien à faire de votre côté pour l'instant : nous vérifions votre copie signée.", $step->sentence);
        foreach (array_keys(BookingMilestones::ACTORS) as $key) {
            $this->assertStringNotContainsString(
                'réservées',
                RenterNextStep::forStep($key, $booking, $this->now())->sentence,
                $key
            );
        }
        $this->assertNull($booking->heldUntil($this->now()));
    }

    /** The one source of « jusqu'au … » (#1966, C4): a running hold, and nothing else. */
    public function testHeldUntilIsTheRunningProvisionalHoldOnly(): void
    {
        $this->assertEquals(
            new \DateTimeImmutable('2027-02-15'),
            $this->booking(BookingStatus::CONTRACT_SENT, '2027-02-15')->heldUntil($this->now())
        );
        // Lapsed, the task not run yet; firm by status; final; none at all.
        $this->assertNull($this->booking(BookingStatus::CONTRACT_SENT, '2027-01-08')->heldUntil($this->now()));
        $this->assertNull($this->booking(BookingStatus::CONFIRMED, '2027-02-15')->heldUntil($this->now()));
        $this->assertNull($this->booking(BookingStatus::CANCELLED, '2027-02-15')->heldUntil($this->now()));
        $this->assertNull($this->booking(BookingStatus::RECEIVED)->heldUntil($this->now()));
    }

    public function testAnOldQuestionOrProposalReadsLikeARequestWaitingOnTheUnit(): void
    {
        // « Demander une précision » is gone (#1966, D2): a row still
        // « Informations demandées » asks the renter nothing.
        $info = $this->booking(BookingStatus::INFO_REQUESTED);
        // A past proposal is answered from nowhere any more (#927, chantier
        // §2.2): it reads like a request waiting on the unit.
        $proposed = $this->booking(BookingStatus::PROPOSED);

        $this->assertStringStartsWith(
            'Rien à faire de votre côté',
            RenterNextStep::of($info, $this->journey($info), $this->now())->sentence
        );
        $this->assertStringStartsWith(
            'Rien à faire de votre côté',
            RenterNextStep::of($proposed, $this->journey($proposed), $this->now())->sentence
        );
    }

    /** A step ticked by hand is done (IT-14): the sentence moves on. */
    public function testAStepTickedByHandIsSkipped(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);
        $extras = [
            BookingMilestones::CONTRACT_GENERATED => true,
            BookingMilestones::CONTRACT_SENT => true,
            BookingMilestones::SIGNED_COPY_RECEIVED => true,
            BookingMilestones::CONTRACT_COUNTERSIGNED => true,
            BookingMilestones::ARRIVAL_INVENTORY => true,
            BookingMilestones::DEPARTURE_INVENTORY => false,
        ];

        $journey = $this->journey($booking, $extras, [BookingMilestones::ARRIVAL_INVENTORY]);
        $step = RenterNextStep::of($booking, $journey, $this->now());

        $this->assertStringContainsString("l'état des lieux de sortie", $step->sentence);
    }

    /**
     * A damage still assessed holds the settlement and the deposit (#980,
     * chantier §2.7): the renter reads the fixed sentence, and nothing of
     * the damage itself.
     */
    public function testADamageUnderAssessmentIsTheOneSentenceTheRenterReads(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);
        $extras = [
            BookingMilestones::CONTRACT_GENERATED => true,
            BookingMilestones::CONTRACT_SENT => true,
            BookingMilestones::SIGNED_COPY_RECEIVED => true,
            BookingMilestones::CONTRACT_COUNTERSIGNED => true,
            BookingMilestones::ARRIVAL_INVENTORY => true,
            BookingMilestones::DEPARTURE_INVENTORY => true,
            BookingMilestones::FINAL_SETTLEMENT => false,
            BookingMilestones::SECURITY_DEPOSIT_RETURNED => false,
        ];
        $held = [BookingMilestones::FINAL_SETTLEMENT, BookingMilestones::SECURITY_DEPOSIT_RETURNED];

        $journey = BookingJourney::of(
            BookingMilestones::for($booking, $this->now(), $extras, [], [], [], $held),
            $booking->status
        );

        $depositHeld = ['security_deposit' => ['status' => SecurityDepositStatus::RECEIVED]];
        $this->assertSame(
            RenterNextStep::DAMAGE_UNDER_ASSESSMENT,
            RenterNextStep::of($booking, $journey, $this->now(), $depositHeld)->sentence
        );
        $this->assertStringContainsString(
            "un dégât est en cours d'évaluation ; la caution reste retenue jusqu'à son règlement",
            RenterNextStep::DAMAGE_UNDER_ASSESSMENT
        );
        // No deposit held — none asked, or asked and never received: the
        // sentence never says one stays held.
        foreach ([[], ['security_deposit' => ['status' => SecurityDepositStatus::NONE]],
            ['security_deposit' => ['status' => SecurityDepositStatus::TO_RECEIVE]]] as $payment) {
            $sentence = RenterNextStep::of($booking, $journey, $this->now(), $payment)->sentence;
            $this->assertSame(RenterNextStep::DAMAGE_UNDER_ASSESSMENT_NO_DEPOSIT, $sentence);
            $this->assertStringNotContainsString('caution', $sentence);
        }
        // Without it, the settlement step speaks as before.
        $this->assertStringContainsString(
            'décompte final',
            RenterNextStep::of($booking, $this->journey($booking, $extras), $this->now())->sentence
        );
    }

    public function testAnInvoiceCallsForItsPayment(): void
    {
        $this->assertStringStartsWith('À vous : réglez la facture', RenterNextStep::payInvoice()->sentence);
    }

    /**
     * D6 of #1966: on the renter's side a message never changes the next
     * step, and « Où en est votre demande » never speaks of messages —
     * whatever the status, whatever the step, a copy, a replacement or a
     * damage. A conversation is not a task the renter is set.
     */
    public function testTheNextStepNeverMentionsMessages(): void
    {
        $sentences = [
            RenterNextStep::DAMAGE_UNDER_ASSESSMENT,
            RenterNextStep::DAMAGE_UNDER_ASSESSMENT_NO_DEPOSIT,
            RenterNextStep::payInvoice()->sentence,
        ];
        foreach (BookingStatus::cases() as $status) {
            $booking = $this->booking($status, '2027-02-15');
            $sentences[] = RenterNextStep::of($booking, $this->journey($booking), $this->now())->sentence;
            foreach (array_keys(BookingMilestones::ACTORS) as $key) {
                $sentences[] = RenterNextStep::forStep($key, $booking, $this->now())->sentence;
            }
        }
        $confirmed = $this->booking(BookingStatus::CONFIRMED);
        foreach ([$this->now(), null] as $sentAt) {
            $sentences[] = RenterNextStep::of($confirmed, $this->replacementJourney($confirmed, $sentAt), $this->now())
                ->sentence;
        }

        foreach (array_unique($sentences) as $sentence) {
            $this->assertDoesNotMatchRegularExpression('/message|échange|écrivez|répond|question/iu', $sentence);
        }
    }
}
