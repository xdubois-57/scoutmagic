<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Booking;

use Modules\Rental\Booking\AttentionReason;
use Modules\Rental\Booking\BookingAttention;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\BookingJourney;
use Modules\Rental\Booking\BookingMilestone;
use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Booking\StepActor;
use Modules\Rental\Reminder\ReminderKind;
use Modules\Rental\Reminder\ReminderPlanner;
use Modules\Rental\Reminder\ReminderSchedule;
use PHPUnit\Framework\TestCase;

/**
 * « À traiter », for the whole module (§22.5).
 *
 * The defect this closes: the list was a filter on the STATUS alone, so a
 * confirmed booking carrying a change request the renter sent yesterday
 * appeared on no list at all — and that is exactly a thing to deal with.
 */
class BookingAttentionTest extends TestCase
{
    private function booking(BookingStatus $status, int $id = 1): RentalBooking
    {
        return new RentalBooking(
            id: $id,
            assetId: 7,
            reference: 'LOC-2027-000' . $id,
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

    // ── What the status alone used to decide ────────────────────────────

    public function testAStatusThatAsksForADecisionPutsABookingOnTheList(): void
    {
        $attention = BookingAttention::of($this->booking(BookingStatus::RECEIVED));

        $this->assertNotNull($attention);
        $this->assertSame([AttentionReason::STATUS], $attention->reasons);
    }

    public function testAConfirmedBookingWithNothingPendingIsNotOnTheList(): void
    {
        $this->assertNull(BookingAttention::of($this->booking(BookingStatus::CONFIRMED)));
    }

    // ── The two cases the status could not see ──────────────────────────

    // ── What must NOT come back ─────────────────────────────────────────

    /**
     * A final booking is nobody's work any more.
     */
    public function testAFinalBookingStaysOffTheList(): void
    {
        foreach ([BookingStatus::REFUSED, BookingStatus::CANCELLED, BookingStatus::CLOSED] as $status) {
            $this->assertNull(
                BookingAttention::of($this->booking($status)),
                $status->value . ' is over.'
            );
        }
    }

    /**
     * A receivable Finance has not confirmed puts even a final booking on
     * the list, beside whatever else applies (#1966, D12 a).
     */
    public function testAPendingReceivableIsWorkOnAnyBooking(): void
    {
        $cancelled = BookingAttention::of($this->booking(BookingStatus::CANCELLED), pendingReceivableCents: 0);
        $this->assertNotNull($cancelled);
        $this->assertSame([AttentionReason::RECEIVABLE_PENDING], $cancelled->reasons);
        $this->assertSame(['À faire : créance à ramener à 0,00 € dans les Finances'], $cancelled->lines());

        $received = BookingAttention::of($this->booking(BookingStatus::RECEIVED), pendingReceivableCents: 30000);
        $this->assertNotNull($received);
        $this->assertSame([AttentionReason::STATUS, AttentionReason::RECEIVABLE_PENDING], $received->reasons);
        $this->assertSame('À faire : créance à ramener à 300,00 € dans les Finances', $received->lines()[1]);

        $listed = BookingAttention::from(
            [$this->booking(BookingStatus::CLOSED, 7)],
            [7 => ['next' => null, 'deadline' => null, 'pending_receivable' => 0]]
        );
        $this->assertCount(1, $listed);
    }

    // ── The list, and the figure above it ───────────────────────────────

    public function testTheListKeepsTheOrderItWasGivenAndDropsWhatIsNotWaiting(): void
    {
        $bookings = [
            $this->booking(BookingStatus::RECEIVED, 1),
            $this->booking(BookingStatus::CONFIRMED, 2),
            $this->booking(BookingStatus::CONFIRMED, 3),
        ];

        $attention = BookingAttention::from($bookings, [
            3 => [
                'next' => $this->nextOf($bookings[2], [BookingMilestones::CONTRACT_SENT => false]),
                'deadline' => null,
            ],
        ]);

        $this->assertSame([1, 3], array_map(static fn($one) => $one->booking->id, $attention));
    }

    /**
     * The figure and the list are computed from one source on purpose: a
     * tile saying « 2 » over a list of five is the failure this exists to
     * avoid.
     */
    public function testTheCountIsTheLengthOfTheSameList(): void
    {
        $bookings = [
            $this->booking(BookingStatus::RECEIVED, 1),
            $this->booking(BookingStatus::CONFIRMED, 2),
        ];
        $steps = [2 => [
            'next' => $this->nextOf($bookings[1], [BookingMilestones::CONTRACT_SENT => false]),
            'deadline' => null,
        ]];

        $this->assertSame(
            count(BookingAttention::from($bookings, $steps)),
            BookingAttention::countIn($bookings, $steps)
        );
        $this->assertSame(2, BookingAttention::countIn($bookings, $steps));
    }

    public function testEveryReasonSaysSomethingAManagerCanRead(): void
    {
        foreach (AttentionReason::cases() as $reason) {
            $this->assertNotSame('', trim($reason->label()));
        }
    }

    // ── The step put forward (#708, IT-12) ─────────────────────────────

    /**
     * The step a confirmed booking's page puts forward, from the real
     * derivation: `BookingMilestones` + `BookingJourney::next()`.
     *
     * @param array<string, bool> $extras
     */
    private function nextOf(RentalBooking $booking, array $extras): ?BookingMilestone
    {
        return BookingJourney::of(
            BookingMilestones::for($booking, new \DateTimeImmutable('2027-06-01 10:00:00'), $extras),
            $booking->status
        )->next();
    }

    /** @return array<string, mixed> */
    private static function payment(string $depositDue): array
    {
        return ['enabled' => true, 'deposit_due_date' => $depositDue, 'security_deposit' => []];
    }

    public function testAConfirmedBookingWithAUnitStepIsOnTheListAndSaysWhich(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);
        $next = $this->nextOf($booking, [BookingMilestones::CONTRACT_SENT => false]);

        $attention = BookingAttention::of($booking, $next);

        $this->assertNotNull($attention);
        $this->assertSame([AttentionReason::UNIT_STEP], $attention->reasons);
        $this->assertSame(['À faire : envoyer le contrat'], $attention->lines());
    }

    public function testARenterStepWithinItsDelayKeepsTheBookingOff(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);
        $next = $this->nextOf($booking, [BookingMilestones::DEPOSIT_RECEIVED => false]);
        $this->assertSame(BookingMilestones::DEPOSIT_RECEIVED, $next?->key);
        $deadline = ReminderPlanner::renterDeadline($next->key, $booking, self::payment('2027-06-01'), ReminderSchedule::shipped());

        $this->assertNull(BookingAttention::of($booking, $next, $deadline, new \DateTimeImmutable('2027-06-01')));
    }

    public function testALateRenterIsOnTheListWithTheDateExpected(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);
        $next = $this->nextOf($booking, [BookingMilestones::DEPOSIT_RECEIVED => false]);
        $deadline = ReminderPlanner::renterDeadline((string) $next?->key, $booking, self::payment('2027-06-01'), ReminderSchedule::shipped());

        // The deposit reminder goes out the day after the due date (0 days by default).
        $attention = BookingAttention::of($booking, $next, $deadline, new \DateTimeImmutable('2027-06-02'));

        $this->assertSame([AttentionReason::RENTER_LATE], $attention?->reasons);
        $this->assertSame(['En retard : acompte attendu depuis le 01/06/2027'], $attention?->lines());
    }

    /**
     * A booking a past proposal left « Proposition envoyée » waits on
     * nobody but the unit now (#927, chantier §2.2): the renter answers
     * nothing from their page, so its next step is the unit's.
     */
    public function testABookingLeftProposedIsTheUnitsWork(): void
    {
        $booking = $this->booking(BookingStatus::PROPOSED);
        $next = $this->nextOf($booking, [BookingMilestones::CONTRACT_SENT => false]);
        $this->assertSame(StepActor::UNIT, $next?->actor);

        $this->assertSame([AttentionReason::UNIT_STEP], BookingAttention::of($booking, $next)?->reasons);
    }

    /** « Caution » is feminine: the line agrees with it. */
    public function testALateSecurityDepositAgreesWithItsNoun(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);
        $next = new BookingMilestone(
            BookingMilestones::SECURITY_DEPOSIT_RECEIVED,
            'Caution reçue',
            false,
            actor: StepActor::RENTER
        );
        $deadline = new \Modules\Rental\Reminder\RenterDeadline(
            new \DateTimeImmutable('2027-06-01'),
            new \DateTimeImmutable('2027-06-02')
        );

        $attention = BookingAttention::of($booking, $next, $deadline, new \DateTimeImmutable('2027-06-03'));

        $this->assertSame(['En retard : caution attendue depuis le 01/06/2027'], $attention?->lines());
    }

    /** Muting a reminder must not make a booking vanish from the list. */
    public function testTheDelayCountsEvenWithTheReminderSwitchedOff(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);
        $next = $this->nextOf($booking, [BookingMilestones::DEPOSIT_RECEIVED => false]);
        $muted = ReminderSchedule::of([], [ReminderKind::DEPOSIT_MISSING->value => ['days' => null, 'active' => false]]);
        $this->assertFalse($muted->isActive(ReminderKind::DEPOSIT_MISSING));

        $deadline = ReminderPlanner::renterDeadline((string) $next?->key, $booking, self::payment('2027-06-01'), $muted);

        $this->assertNotNull(BookingAttention::of($booking, $next, $deadline, new \DateTimeImmutable('2027-06-10')));
    }

    public function testARenterStepWithNoDeadlineNeverPutsTheBookingThereAlone(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);
        $next = $this->nextOf($booking, [BookingMilestones::DEPOSIT_RECEIVED => false]);
        // Payments not tracked: no due date, no deadline.
        $deadline = ReminderPlanner::renterDeadline((string) $next?->key, $booking, ['enabled' => false], ReminderSchedule::shipped());

        $this->assertNull($deadline);
        $this->assertNull(BookingAttention::of($booking, $next, $deadline, new \DateTimeImmutable('2027-12-31')));
    }

    public function testAFinalBookingIsNeverOnTheListWhateverItsStep(): void
    {
        $booking = $this->booking(BookingStatus::CLOSED);
        $next = $this->nextOf($booking, [BookingMilestones::SECURITY_DEPOSIT_RETURNED => false]);

        $this->assertNull(BookingAttention::of($booking, $next));
    }

    /** Every step has its side, explicitly — no default. */
    public function testEveryStepSaysWhoHasToAct(): void
    {
        $booking = $this->booking(BookingStatus::CONFIRMED);
        $extras = array_fill_keys([
            BookingMilestones::CONTRACT_GENERATED, BookingMilestones::CONTRACT_SENT,
            BookingMilestones::SIGNED_COPY_RECEIVED, BookingMilestones::CONTRACT_COUNTERSIGNED,
            BookingMilestones::DEPOSIT_RECEIVED,
            BookingMilestones::BALANCE_RECEIVED, BookingMilestones::SECURITY_DEPOSIT_RECEIVED,
            BookingMilestones::ARRIVAL_INVENTORY, BookingMilestones::DEPARTURE_INVENTORY,
            BookingMilestones::FINAL_SETTLEMENT, BookingMilestones::SECURITY_DEPOSIT_RETURNED,
        ], false);

        foreach (BookingMilestones::for($booking, new \DateTimeImmutable('2027-06-01'), $extras) as $milestone) {
            $this->assertArrayHasKey($milestone->key, BookingMilestones::ACTORS, $milestone->key);
            $this->assertSame(BookingMilestones::ACTORS[$milestone->key], $milestone->actor, $milestone->key);
        }
        $this->assertSame(StepActor::UNIT, BookingMilestones::ACTORS[BookingMilestones::CONTRACT_GENERATED]);
        $this->assertSame(StepActor::UNIT, BookingMilestones::ACTORS[BookingMilestones::CONTRACT_SENT]);
        $this->assertSame(StepActor::RENTER, BookingMilestones::ACTORS[BookingMilestones::SIGNED_COPY_RECEIVED]);
        $this->assertSame(StepActor::UNIT, BookingMilestones::ACTORS[BookingMilestones::CONTRACT_COUNTERSIGNED]);
    }

    /**
     * Once the contract is out, the signed copy waits on the renter (#708,
     * IT-13, IT-16): the booking is on the list only once it is late, by
     * the contract reminder's own delay.
     */
    public function testAContractSentIsOnTheListOnlyOnceTheRenterIsLate(): void
    {
        $booking = $this->booking(BookingStatus::CONTRACT_SENT);
        $next = $this->nextOf($booking, [
            BookingMilestones::CONTRACT_GENERATED => true,
            BookingMilestones::CONTRACT_SENT => true,
            BookingMilestones::SIGNED_COPY_RECEIVED => false,
        ]);
        $this->assertSame(BookingMilestones::SIGNED_COPY_RECEIVED, $next?->key);
        $deadline = ReminderPlanner::renterDeadline($next->key, $booking, [], ReminderSchedule::shipped());

        // Stay on 17 July; the contract is chased 14 days before.
        $this->assertNull(BookingAttention::of($booking, $next, $deadline, new \DateTimeImmutable('2027-07-02')));
        $this->assertSame(
            [AttentionReason::RENTER_LATE],
            BookingAttention::of($booking, $next, $deadline, new \DateTimeImmutable('2027-07-03'))?->reasons
        );
    }

    // ── A modification in progress (#927, lot D) ────────────────────────

    private static function project(
        \Modules\Rental\Booking\ModificationStatus $status
    ): \Modules\Rental\Booking\BookingModification
    {
        return new \Modules\Rental\Booking\BookingModification(
            3,
            1,
            $status,
            '2027-07-24',
            '2027-07-27',
            1,
            30,
            null,
            48000,
            null,
            null,
            '2027-07-17',
            '2027-07-20',
            1,
            30,
            36000,
            $status === \Modules\Rental\Booking\ModificationStatus::SENT ? 12 : null,
            null,
            new \DateTimeImmutable('2027-03-03 09:00:00')
        );
    }

    /**
     * A project never sent waits on the unit: the booking is on the list
     * with the project's own next step, though its status asks nothing.
     */
    public function testAProjectInPreparationPutsTheBookingOnTheList(): void
    {
        $progress = \Modules\Rental\Booking\ModificationProgress::of(
            self::project(\Modules\Rental\Booking\ModificationStatus::DRAFT),
            []
        );
        $this->assertNotNull($progress);

        $attention = BookingAttention::of($this->booking(BookingStatus::CONFIRMED), null, null, null, $progress);

        $this->assertNotNull($attention);
        $this->assertSame([AttentionReason::UNIT_STEP], $attention->reasons);
        $this->assertSame(
            ['À faire : générer puis envoyer le contrat de remplacement'],
            $attention->lines()
        );
    }

    /** The project's replacement contract, sent or with its e-mail failed. */
    private static function replacementContract(?\DateTimeImmutable $sentAt): \Modules\Rental\Document\RentalDocument
    {
        return new \Modules\Rental\Document\RentalDocument(
            12,
            1,
            1,
            \Modules\Rental\Document\DocumentType::CONTRACT,
            2,
            true,
            null,
            null,
            $sentAt,
            null,
            new \DateTimeImmutable('2027-03-04 08:00:00'),
            modificationId: 3,
            inActiveModification: true
        );
    }

    /** Sent and waiting for the renter's copy: nothing for the unit to do. */
    public function testAProjectWaitingOnTheRenterLeavesTheBookingOff(): void
    {
        $progress = \Modules\Rental\Booking\ModificationProgress::of(
            self::project(\Modules\Rental\Booking\ModificationStatus::SENT),
            [self::replacementContract(new \DateTimeImmutable('2027-03-04 09:00:00'))]
        );
        $this->assertNotNull($progress);
        $this->assertFalse($progress->stage->waitsOnTheUnit());

        $this->assertNull(BookingAttention::of($this->booking(BookingStatus::CONFIRMED), null, null, null, $progress));
    }

    // ── Unread renter messages (#1966, D7) ──────────────────────────────

    /** A cancelled or closed stay can still write: its messages count too. */
    public function testUnreadMessagesPutEvenAFinalBookingOnTheList(): void
    {
        foreach ([BookingStatus::CANCELLED, BookingStatus::CLOSED, BookingStatus::CONFIRMED] as $status) {
            $attention = BookingAttention::of($this->booking($status), null, null, null, null, 2);

            $this->assertNotNull($attention, $status->value);
            $this->assertSame([AttentionReason::UNREAD_MESSAGES], $attention->reasons);
            $this->assertSame(['2 nouveaux messages du locataire'], $attention->lines());
        }
    }

    public function testOneUnreadMessageIsSaidInTheSingularBesideTheOtherReasons(): void
    {
        $attention = BookingAttention::of($this->booking(BookingStatus::RECEIVED), null, null, null, null, 1);

        $this->assertNotNull($attention);
        $this->assertSame([AttentionReason::STATUS, AttentionReason::UNREAD_MESSAGES], $attention->reasons);
        $this->assertSame('1 nouveau message du locataire', $attention->lines()[1]);
    }

    public function testUnreadMessagesStandBesideAProjectInPreparation(): void
    {
        $progress = \Modules\Rental\Booking\ModificationProgress::of(
            self::project(\Modules\Rental\Booking\ModificationStatus::DRAFT),
            []
        );
        $this->assertNotNull($progress);

        $attention = BookingAttention::of($this->booking(BookingStatus::CONFIRMED), null, null, null, $progress, 3);

        $this->assertSame(
            [AttentionReason::UNIT_STEP, AttentionReason::UNREAD_MESSAGES],
            $attention?->reasons
        );
    }

    public function testNoUnreadMessageAddsNothing(): void
    {
        $this->assertNull(BookingAttention::of($this->booking(BookingStatus::CANCELLED), null, null, null, null, 0));
    }

    public function testTheListReadsTheUnreadCountOfEachBooking(): void
    {
        $quiet = $this->booking(BookingStatus::CLOSED, 1);
        $writing = $this->booking(BookingStatus::CLOSED, 2);

        $list = BookingAttention::from([$quiet, $writing], [2 => ['next' => null, 'deadline' => null, 'unread' => 1]]);

        $this->assertSame([2], array_map(static fn(BookingAttention $a): int => $a->booking->id, $list));
    }

    /**
     * Its replacement contract never reached the renter (#1966, N10): the
     * unit's move, so « À traiter » shows it until it is sent again.
     */
    public function testAReplacementContractNotReceivedPutsTheBookingOnTheList(): void
    {
        $progress = \Modules\Rental\Booking\ModificationProgress::of(
            self::project(\Modules\Rental\Booking\ModificationStatus::SENT),
            [self::replacementContract(null)]
        );
        $this->assertNotNull($progress);
        $this->assertSame(\Modules\Rental\Booking\ModificationStage::NOT_RECEIVED, $progress->stage);

        $attention = BookingAttention::of($this->booking(BookingStatus::CONFIRMED), null, null, null, $progress);

        $this->assertNotNull($attention);
        $this->assertSame(
            ["À faire : renvoyer le contrat de remplacement, dont l'e-mail n'est pas parti"],
            $attention->lines()
        );
    }
}
