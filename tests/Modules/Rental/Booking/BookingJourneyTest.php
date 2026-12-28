<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Booking;

use Modules\Rental\Booking\BookingBox;
use Modules\Rental\Booking\BookingJourney;
use Modules\Rental\Booking\BookingMilestone;
use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Booking\BookingPhase;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\BookingTransition;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Booking\MilestoneAction;
use Modules\Rental\Booking\MilestoneKind;
use Modules\Rental\Booking\RentalBooking;
use PHPUnit\Framework\TestCase;

/**
 * The journey a booking's page reads as (§6.15, IT-05).
 *
 * The thing worth testing here is not the grouping — that is a table — but
 * the two questions the page puts to it and the one invariant that keeps
 * the table honest:
 *
 * - **Every milestone lands in a named stretch.** `BookingPhase::of()`
 *   answers null for a key nobody has shelved, and a null is how a
 *   checklist line quietly ends up at the bottom of the page in the wrong
 *   phase. The test below walks the keys `BookingMilestones::for()` really
 *   produces, so a sixteenth milestone added without a phase fails here
 *   rather than on somebody's screen.
 * - **« L'action suivante » is the first applicable unticked line**, and
 *   the stretch holding it is the one that unfolds.
 * - **A decision offered at the top is not also offered below.** Two
 *   « Confirmée » buttons on one page is a page where pressing either is a
 *   guess.
 */
class BookingJourneyTest extends TestCase
{
    private function booking(
        BookingStatus $status = BookingStatus::RECEIVED,
        ?\DateTimeImmutable $holdUntil = null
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
            renterPhone: '0470 12 34 56',
            renterOrganisation: null,
            purpose: 'Week-end de section',
            renterComment: null,
            status: $status,
            receivedAt: new \DateTimeImmutable('2027-01-04 10:00:00'),
            finalAt: null,
            holdUntil: $holdUntil,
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
            privacyAcknowledgedAt: null
        );
    }

    /**
     * @param array<string, bool> $extras
     * @return list<BookingMilestone>
     */
    private function milestones(
        BookingStatus $status = BookingStatus::RECEIVED,
        array $extras = [],
        ?\DateTimeImmutable $holdUntil = null
    ): array {
        return BookingMilestones::for(
            $this->booking($status, $holdUntil),
            new \DateTimeImmutable('2027-01-10 12:00:00'),
            $extras
        );
    }

    /**
     * @param array<string, bool> $extras
     */
    private function journey(
        BookingStatus $status = BookingStatus::RECEIVED,
        array $extras = [],
        ?\DateTimeImmutable $holdUntil = null
    ): BookingJourney {
        return BookingJourney::of($this->milestones($status, $extras, $holdUntil), $status);
    }

    // ── The invariant that keeps the table honest ───────────────────────

    /**
     * Every key the checklist can produce has a stretch. Run over a booking
     * whose every optional line is present, so the walk covers the whole
     * list and not the subset one state happens to reach.
     */
    public function testEveryMilestoneTheChecklistProducesHasAPhase(): void
    {
        $extras = [];
        foreach ([
            BookingMilestones::CONTRACT_GENERATED,
            BookingMilestones::CONTRACT_SENT,
            BookingMilestones::SIGNED_COPY_RECEIVED,
            BookingMilestones::CONTRACT_COUNTERSIGNED,
            BookingMilestones::DEPOSIT_RECEIVED,
            BookingMilestones::BALANCE_RECEIVED,
            BookingMilestones::SECURITY_DEPOSIT_RECEIVED,
            BookingMilestones::ARRIVAL_INVENTORY,
           
            BookingMilestones::DEPARTURE_INVENTORY,
            BookingMilestones::FINAL_SETTLEMENT,
            BookingMilestones::SECURITY_DEPOSIT_RETURNED,
        ] as $key) {
            $extras[$key] = false;
        }

        $milestones = $this->milestones(
            BookingStatus::CONFIRMED,
            $extras,
            new \DateTimeImmutable('2027-02-01 18:00:00')
        );

        foreach ($milestones as $milestone) {
            $this->assertNotNull(
                BookingPhase::of($milestone->key),
                "milestone '{$milestone->key}' belongs to no phase — add it to BookingPhase::of()"
            );
        }
    }

    public function testEveryMilestoneRendersInExactlyOnePhase(): void
    {
        $milestones = $this->milestones();
        $journey = BookingJourney::of($milestones, BookingStatus::RECEIVED);

        $rendered = [];
        foreach ($journey->phases() as $phase) {
            foreach ($phase->milestones as $milestone) {
                $rendered[] = $milestone->key;
            }
        }

        $this->assertSame(
            count($milestones),
            count($rendered),
            'a milestone is missing from the journey, or shown twice'
        );
        $this->assertSame(count($rendered), count(array_unique($rendered)));
    }

    public function testThePhasesComeInTheOrderThePageReadsThem(): void
    {
        $journey = $this->journey();

        $this->assertSame(
            ['La demande', "L'accord", 'Avant le séjour', 'Le séjour', 'Après le séjour'],
            array_map(static fn($p): string => $p->label(), $journey->phases())
        );
    }

    // ── « L'action suivante » ───────────────────────────────────────────

    /**
     * The unit's answer to a request is its contract (#708, IT-13): the
     * next step of a received request is « Contrat généré », the first
     * line of L'accord (IT-16), and there is no « Décision prise sur la
     * demande » line any more.
     */
    public function testAReceivedRequestAsksForTheContractFirst(): void
    {
        $journey = $this->journey(BookingStatus::RECEIVED, [
            BookingMilestones::CONTRACT_GENERATED => false,
            BookingMilestones::CONTRACT_SENT => false,
        ]);

        $this->assertSame(BookingMilestones::CONTRACT_GENERATED, $journey->next()?->key);
        $this->assertSame('Le contrat reste à générer.', $journey->headline());
        $this->assertSame(MilestoneAction::GENERATE_CONTRACT, $journey->primaryAction()?->command);

        // Generated, it is sending that answers — after reading the PDF.
        $generated = $this->journey(BookingStatus::RECEIVED, [
            BookingMilestones::CONTRACT_GENERATED => true,
            BookingMilestones::CONTRACT_SENT => false,
        ]);
        $this->assertSame(BookingMilestones::CONTRACT_SENT, $generated->next()?->key);
        $this->assertSame(MilestoneAction::SEND_CONTRACT, $generated->primaryAction()?->command);
        $this->assertNotContains('decision', array_map(
            static fn(BookingMilestone $m): string => $m->key,
            $this->milestones(BookingStatus::RECEIVED)
        ));
    }

    /** An asset with no contract moves on to the next applicable line. */
    public function testWithNoContractTheNextStepIsTheFollowingLine(): void
    {
        $this->assertSame(
            BookingMilestones::DEPOSIT_RECEIVED,
            $this->journey(BookingStatus::RECEIVED, [BookingMilestones::DEPOSIT_RECEIVED => false])->next()?->key
        );
        $this->assertSame('confirmed', $this->journey(BookingStatus::RECEIVED)->next()?->key);
    }

    /**
     * « Réservation confirmée » closes L'accord, the unit's, and offers its
     * button only once every applicable line before it is done (#708, IT-13).
     */
    public function testConfirmingIsTheLastLineOfTheAgreementAndWaitsForIt(): void
    {
        $agreement = array_values(array_filter(
            $this->milestones(BookingStatus::CONTRACT_SENT, [
                BookingMilestones::CONTRACT_GENERATED => true,
                BookingMilestones::CONTRACT_SENT => true,
                BookingMilestones::SIGNED_COPY_RECEIVED => false,
                BookingMilestones::CONTRACT_COUNTERSIGNED => false,
                BookingMilestones::DEPOSIT_RECEIVED => false,
            ]),
            static fn(BookingMilestone $m): bool => BookingPhase::of($m->key) === BookingPhase::AGREEMENT
        ));
        $confirmed = $agreement[count($agreement) - 1];

        $this->assertSame('confirmed', $confirmed->key);
        $this->assertNull($confirmed->action);
        $this->assertStringContainsString(
            '« Contrat signé reçu », « Contrat contresigné », « Acompte reçu »',
            (string) $confirmed->explanation
        );

        $ready = array_values(array_filter(
            $this->milestones(BookingStatus::CONTRACT_SENT, [
                BookingMilestones::CONTRACT_GENERATED => true,
                BookingMilestones::CONTRACT_SENT => true,
                BookingMilestones::SIGNED_COPY_RECEIVED => true,
                BookingMilestones::CONTRACT_COUNTERSIGNED => true,
                BookingMilestones::DEPOSIT_RECEIVED => true,
            ]),
            static fn(BookingMilestone $m): bool => $m->key === 'confirmed'
        ))[0];
        $this->assertSame(BookingStatus::CONFIRMED, $ready->action?->transition);
    }

    /** Confirming is never among the other decisions any more. */
    public function testConfirmingIsNotAmongTheOtherDecisions(): void
    {
        foreach ([BookingStatus::RECEIVED, BookingStatus::INFO_REQUESTED, BookingStatus::PROPOSED, BookingStatus::CONTRACT_SENT] as $status) {
            foreach ($this->journey($status, [BookingMilestones::CONTRACT_SENT => false])->otherDecisions() as $decision) {
                $this->assertNotSame(BookingStatus::CONFIRMED, $decision->transition, $status->value);
            }
        }
    }

    /**
     * A booking a past proposal left « Proposition envoyée » waits on the
     * renter for nothing any more (#927, chantier §2.2): its heading is its
     * next step's.
     */
    public function testABookingLeftProposedReadsItsNextStep(): void
    {
        $journey = $this->journey(BookingStatus::PROPOSED, [BookingMilestones::CONTRACT_SENT => false]);

        $this->assertSame(BookingMilestones::CONTRACT_SENT, $journey->next()?->key);
        $this->assertSame('Le contrat reste à envoyer.', $journey->headline());
    }

    /** « Demander une précision » is gone (#1966, D2): an old row reads its next step. */
    public function testABookingLeftInformationRequestedReadsItsNextStep(): void
    {
        $journey = $this->journey(BookingStatus::INFO_REQUESTED, [BookingMilestones::CONTRACT_SENT => false]);

        $this->assertSame('Le contrat reste à envoyer.', $journey->headline());
    }

    public function testOnceDecidedTheNextThingIsTheFirstUntickedLineAfterIt(): void
    {
        $journey = $this->journey(
            BookingStatus::CONFIRMED,
            [BookingMilestones::CONTRACT_SENT => false]
        );

        $this->assertSame(BookingMilestones::CONTRACT_SENT, $journey->next()?->key);
        // Its action is the step's own command, carried out right there.
        $this->assertSame(MilestoneAction::SEND_CONTRACT, $journey->primaryAction()?->command);
    }

    /**
     * A milestone belonging to something this installation cannot do is
     * skipped rather than proposed: an unreachable box is exactly what
     * `isApplicable` exists to say, and « L'action suivante » must not send
     * somebody to a caution no asset here charges.
     */
    public function testAnInapplicableLineIsNeverTheNextThingToDo(): void
    {
        // A key absent from $extras is emitted inapplicable and incomplete
        // (`BookingMilestones::extra()` keys applicability on
        // array_key_exists), so the three contract and deposit lines here
        // come BEFORE the balance and are exactly the shape that must be
        // stepped over.
        $milestones = $this->milestones(
            BookingStatus::CONFIRMED,
            [BookingMilestones::BALANCE_RECEIVED => false]
        );

        $skipped = array_values(array_filter(
            $milestones,
            static fn(BookingMilestone $m): bool => in_array($m->key, [
                BookingMilestones::CONTRACT_GENERATED,
                BookingMilestones::CONTRACT_SENT,
                BookingMilestones::SIGNED_COPY_RECEIVED,
                BookingMilestones::CONTRACT_COUNTERSIGNED,
                BookingMilestones::DEPOSIT_RECEIVED,
            ], true)
        ));
        $this->assertCount(5, $skipped, 'The lines to be stepped over must be on the list at all.');
        foreach ($skipped as $milestone) {
            $this->assertFalse($milestone->isApplicable, $milestone->key);
            $this->assertFalse($milestone->isDone, $milestone->key);
        }

        // Incomplete and earlier, yet none of them is proposed: the balance
        // is, because it is the first incomplete line this installation can
        // actually do something about.
        $this->assertSame(BookingMilestones::BALANCE_RECEIVED, BookingJourney::of($milestones, BookingStatus::CONFIRMED)->next()?->key);
    }

    /**
     * **A dead file has no next action, whatever its modules still supply.**
     *
     * « L'action suivante » is the first applicable line that is not done,
     * and nothing downstream of the decision will ever happen on a request
     * that was refused, cancelled or left to expire. Without that, the card
     * asked the manager to send a contract on a booking they had refused —
     * and the template's « Cette réservation est dans un état définitif »
     * branch, which only fires when there is no next action, was
     * unreachable in exactly those cases.
     *
     * An expired booking is the sharpest of the three: a lapsed hold is
     * *why* it expired, so the hold line is applicable-and-not-done and
     * wins `next()` before the decision is even reached — the page asked
     * for the dates to be blocked again.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('abandonedStatuses')]
    public function testAnAbandonedRequestHasNoNextAction(BookingStatus $status): void
    {
        $journey = $this->journey(
            $status,
            [
                BookingMilestones::CONTRACT_SENT => false,
                BookingMilestones::DEPOSIT_RECEIVED => false,
                BookingMilestones::BALANCE_RECEIVED => false,
            ],
            new \DateTimeImmutable('2027-01-05 18:00:00')
        );

        $this->assertNull($journey->next(), $status->value);
    }

    /**
     * @return array<string, array{BookingStatus}>
     */
    public static function abandonedStatuses(): array
    {
        return [
            'refusée' => [BookingStatus::REFUSED],
            'annulée' => [BookingStatus::CANCELLED],
            'expirée' => [BookingStatus::EXPIRED],
        ];
    }

    /**
     * **Clôturée n'est pas abandonnée**, and this is the distinction the
     * fix above turns on. A stay that happened may still owe a balance or
     * hold a security deposit — two of §6.29's reminders exist to chase
     * exactly that — so a closed booking keeps its next action while a
     * refused one has none.
     */
    public function testAClosedBookingStillChasesWhatIsOutstanding(): void
    {
        $journey = $this->journey(
            BookingStatus::CLOSED,
            [BookingMilestones::BALANCE_RECEIVED => false]
        );

        $this->assertSame(BookingMilestones::BALANCE_RECEIVED, $journey->next()?->key);
    }

    public function testAClosedBookingHasNothingLeftToDo(): void
    {
        $journey = $this->journey(BookingStatus::CLOSED);

        $this->assertNull($journey->next());
        $this->assertTrue($journey->isComplete());
    }

    // ── Which stretch unfolds ───────────────────────────────────────────

    public function testTheStretchHoldingTheNextThingIsTheCurrentOne(): void
    {
        $journey = $this->journey(BookingStatus::RECEIVED, [BookingMilestones::CONTRACT_SENT => false]);

        $current = array_values(array_filter(
            $journey->phases(),
            static fn($p): bool => $p->isCurrent
        ));

        $this->assertCount(1, $current);
        // The contract is the answer, and it opens the agreement.
        $this->assertSame("L'accord", $current[0]->label());
    }

    /**
     * With nothing left, the last stretch that had anything applicable in
     * it unfolds — that is where the file ended. Unfolding none would leave
     * the reader of a finished booking five closed lines and no way to tell
     * which was last.
     */
    public function testAFinishedBookingUnfoldsTheStretchItEndedIn(): void
    {
        $journey = $this->journey(BookingStatus::CLOSED);

        $current = array_values(array_filter(
            $journey->phases(),
            static fn($p): bool => $p->isCurrent
        ));

        $this->assertCount(1, $current);
        $this->assertSame('Après le séjour', $current[0]->label());
    }

    // ── What a folded stretch says ──────────────────────────────────────

    public function testAFoldedStretchCountsItsApplicableLinesOnly(): void
    {
        $journey = $this->journey(
            BookingStatus::RECEIVED,
            [BookingMilestones::CONTRACT_SENT => true, BookingMilestones::DEPOSIT_RECEIVED => false]
        );

        $agreement = $this->phase($journey, BookingPhase::AGREEMENT);

        // Contract sent (done), deposit (not), confirmed (applicable, not
        // done) — the other contract lines are absent from the extras map
        // and therefore not applicable at all.
        $this->assertSame('1 sur 3', $agreement->summary());
        $this->assertFalse($agreement->isDone());
    }

    public function testAStretchWithNothingApplicableSaysSoRatherThanZero(): void
    {
        $journey = $this->journey(BookingStatus::RECEIVED);

        $this->assertSame('Sans objet', $this->phase($journey, BookingPhase::STAY)->summary());
    }

    public function testAFinishedStretchSaysFait(): void
    {
        $journey = $this->journey(BookingStatus::CLOSED);

        $this->assertSame('Fait', $this->phase($journey, BookingPhase::REQUEST)->summary());
        $this->assertTrue($this->phase($journey, BookingPhase::REQUEST)->isDone());
    }

    public function testEveryBoxAnchorIsDistinct(): void
    {
        $anchors = array_map(static fn(BookingBox $b): string => $b->anchor(), BookingBox::cases());

        $this->assertSame($anchors, array_values(array_unique($anchors)));
    }

    // ── Stretches the booking has not reached (issue #462, D5) ──────────

    /**
     * Before a booking is confirmed, every stretch after the current one is
     * future — visible, inert: `BookingStatus` is a real machine, and a
     * contract cannot be sent before anybody decided.
     */
    public function testTheStretchesAfterTheCurrentOneAreInert(): void
    {
        $journey = $this->journey(BookingStatus::RECEIVED, [BookingMilestones::CONTRACT_SENT => false]);

        $this->assertSame(
            ['request' => false, 'agreement' => false, 'before_stay' => true, 'stay' => true, 'after_stay' => true],
            array_combine(
                array_map(static fn($p): string => $p->key(), $journey->phases()),
                array_map(static fn($p): bool => $p->isFuture, $journey->phases())
            )
        );

    }

    /**
     * **Once confirmed, nothing is locked.** The stretches still read in
     * order, but a stay that happened while the signed contract was still
     * in the post must not leave its walk-through impossible to record.
     */
    public function testAConfirmedBookingLocksNoStretch(): void
    {
        foreach ([BookingStatus::CONFIRMED, BookingStatus::CLOSED] as $status) {
            $journey = $this->journey($status, [BookingMilestones::SIGNED_COPY_RECEIVED => false]);

            $this->assertSame(BookingMilestones::SIGNED_COPY_RECEIVED, $journey->next()?->key, $status->value);
            foreach ($journey->phases() as $phase) {
                $this->assertFalse($phase->isFuture, "{$status->value}: {$phase->key()} is locked");
            }
        }
    }

    // ── The heading (issue #462, D3, D7) ────────────────────────────────

    /**
     * One sentence per status, naming what holds the booking up — never
     * the stretch it sits in. A heading that read the same for two
     * statuses would be one that says nothing about either.
     *
     * @return array<string, array{BookingStatus, string}>
     */
    public static function headlines(): array
    {
        return [
            'reçue' => [BookingStatus::RECEIVED, 'La demande attend votre réponse : la réservation peut être confirmée.'],
            'contrat envoyé' => [BookingStatus::CONTRACT_SENT, 'Tout est prêt : la réservation peut être confirmée.'],
            'confirmée' => [BookingStatus::CONFIRMED, 'Tout est réglé : la location peut être clôturée.'],
            'refusée' => [BookingStatus::REFUSED, 'Cette demande a été refusée : elle ne peut plus changer.'],
            'annulée' => [BookingStatus::CANCELLED, 'Cette réservation a été annulée : elle ne peut plus changer.'],
            'expirée' => [BookingStatus::EXPIRED, "Cette demande a expiré : l'option est échue sans confirmation."],
            'clôturée' => [BookingStatus::CLOSED, 'Cette location est clôturée : il ne reste rien à faire.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('headlines')]
    public function testTheHeadingNamesWhatHoldsTheBookingUp(BookingStatus $status, string $expected): void
    {
        $this->assertSame($expected, $this->journey($status)->headline());
    }

    public function testEveryStatusHasAHeadlineOfItsOwn(): void
    {
        $statuses = array_map(static fn(array $case): BookingStatus => $case[0], self::headlines());
        // « Proposition envoyée » is offered no more (#927, chantier §2.2):
        // a row left in it reads its next step, like a request
        // (testABookingLeftProposedReadsItsNextStep). Nor is « Informations
        // demandées » (#1966, D2): an old row reads its next step too.
        $retired = [BookingStatus::PROPOSED, BookingStatus::INFO_REQUESTED];
        $this->assertEqualsCanonicalizing(
            array_values(array_filter(BookingStatus::cases(), static fn($s): bool => !in_array($s, $retired, true))),
            array_values($statuses),
            'a status has no heading test'
        );

        $sentences = array_map(static fn(array $case): string => $case[1], self::headlines());
        $this->assertSame(array_values($sentences), array_values(array_unique($sentences)));
    }

    /**
     * A payment holding the booking up is named with what is owed and when:
     * « En attente du solde », not « Avant le séjour ».
     */
    public function testAWaitingLineCarriesItsDerivedSentence(): void
    {
        $milestones = BookingMilestones::for(
            $this->booking(BookingStatus::CONFIRMED),
            new \DateTimeImmutable('2027-01-10 12:00:00'),
            [BookingMilestones::BALANCE_RECEIVED => false],
            [BookingMilestones::BALANCE_RECEIVED => '350,00 € attendus — échéance dépassée de 4 jours']
        );

        $this->assertSame(
            'En attente du solde : 350,00 € attendus — échéance dépassée de 4 jours.',
            BookingJourney::of($milestones, BookingStatus::CONFIRMED)->headline()
        );
    }

    /**
     * **The action put forward is never a retreat** (D7), whatever the
     * status: refusing or cancelling is a real answer, offered among the
     * others, never the one that moves the file on.
     *
     * @return array<string, array{BookingStatus}>
     */
    public static function everyStatus(): array
    {
        $cases = [];
        foreach (BookingStatus::cases() as $status) {
            $cases[$status->value] = [$status];
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('everyStatus')]
    public function testTheProposedActionIsNeverARefusalNorACancellation(BookingStatus $status): void
    {
        foreach ([[], [BookingMilestones::BALANCE_RECEIVED => false], [BookingMilestones::CONTRACT_SENT => false]] as $extras) {
            $journey = $this->journey($status, $extras);

            $this->assertFalse($journey->primaryAction()?->isRetreat() ?? false, $status->value);
            foreach ($journey->phases() as $phase) {
                foreach ($phase->milestones as $milestone) {
                    $this->assertFalse($milestone->action?->isRetreat() ?? false, $milestone->key);
                }
            }
        }
    }

    /**
     * Every decision the table still allows is offered exactly once: the
     * proposed one, or among the others — never both, never neither.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('everyStatus')]
    public function testEveryAllowedDecisionIsOfferedExactlyOnce(BookingStatus $status): void
    {
        $journey = $this->journey($status);

        $offered = array_map(static fn($a) => $a->transition, $journey->otherDecisions());
        if ($journey->primaryAction()?->transition !== null) {
            $offered[] = $journey->primaryAction()->transition;
        }

        $this->assertEqualsCanonicalizing(BookingTransition::allowedFrom($status), $offered);
    }

    public function testAnUndecidedRequestPutsTheConfirmationForward(): void
    {
        $journey = $this->journey(BookingStatus::RECEIVED);

        $this->assertSame(BookingStatus::CONFIRMED, $journey->primaryAction()?->transition);
        $this->assertSame('Confirmer la réservation', $journey->primaryAction()?->label);
        $this->assertContains(BookingStatus::REFUSED, array_map(static fn($a) => $a->transition, $journey->otherDecisions()));
    }

    public function testAConfirmedBookingWithNothingLeftPutsTheClosureForward(): void
    {
        $journey = $this->journey(BookingStatus::CONFIRMED);

        $this->assertSame('closed', $journey->next()?->key);
        $this->assertSame(BookingStatus::CLOSED, $journey->primaryAction()?->transition);
        $this->assertSame(
            [BookingStatus::CANCELLED],
            array_map(static fn($a) => $a->transition, $journey->otherDecisions())
        );
    }

    /**
     * While the renter is the one expected — a payment, a signed copy —
     * nothing is put forward (#708, IT-19): the heading says what is
     * awaited, and ticking it by hand stays in the step.
     */
    public function testNothingIsPutForwardWhileTheRenterIsExpected(): void
    {
        $payment = $this->journey(BookingStatus::CONFIRMED, [BookingMilestones::BALANCE_RECEIVED => false]);
        $copy = $this->journey(BookingStatus::CONTRACT_SENT, [
            BookingMilestones::CONTRACT_GENERATED => true,
            BookingMilestones::CONTRACT_SENT => true,
            BookingMilestones::SIGNED_COPY_RECEIVED => false,
        ], new \DateTimeImmutable('2027-02-15'));

        $this->assertNull($payment->primaryAction());
        $this->assertNull($copy->primaryAction());
        $this->assertStringStartsWith('En attente du solde', $payment->headline());
    }

    /** The heading of a copy to sign says until when the dates are held. */
    public function testTheSignedCopyHeadingSaysTheHold(): void
    {
        $booking = $this->booking(BookingStatus::CONTRACT_SENT, new \DateTimeImmutable('2027-02-15'));
        $journey = BookingJourney::of(
            BookingMilestones::for($booking, new \DateTimeImmutable('2027-01-10'), [
                BookingMilestones::CONTRACT_GENERATED => true,
                BookingMilestones::CONTRACT_SENT => true,
                BookingMilestones::SIGNED_COPY_RECEIVED => false,
            ]),
            $booking->status,
            null,
            $booking->holdUntil
        );

        $this->assertSame(
            "Le contrat attend la signature du locataire : les dates sont bloquées jusqu'au 15/02/2027.",
            $journey->headline()
        );
    }

    /**
     * A modification in progress comes before everything else (#927,
     * chantier §2.4): its stage is the heading, two lines say that nothing
     * on the page changes before the countersignature and how the
     * booking's own dates are held, and the one action leads to the
     * modification — or, with a copy to check, to Documents.
     */
    public function testAModificationInProgressComesFirst(): void
    {
        $milestones = $this->milestones(BookingStatus::CONTRACT_SENT, [
            BookingMilestones::CONTRACT_GENERATED => true,
            BookingMilestones::CONTRACT_SENT => true,
            BookingMilestones::SIGNED_COPY_RECEIVED => false,
        ]);
        $draft = BookingJourney::of(
            $milestones,
            BookingStatus::CONTRACT_SENT,
            $this->modification(\Modules\Rental\Booking\ModificationStatus::DRAFT),
            new \DateTimeImmutable('2027-03-18 12:00:00')
        );

        $this->assertSame('Modification en cours : envoyer le contrat de remplacement', $draft->headline());
        $this->assertStringContainsString('restent ceux qui s\'appliquent', (string) $draft->modificationLine());
        $this->assertSame(
            "Dates bloquées jusqu'au 18/03/2027 ; sans copie signée, elles se libèrent à cette date.",
            $draft->datesLine()
        );
        $this->assertSame('Ouvrir la modification', $draft->primaryAction()?->label);
        $this->assertSame(\Modules\Rental\Booking\BookingPage::CHANGES, $draft->primaryAction()?->page);
        $this->assertSame('/7', $draft->primaryAction()?->pathSuffix);
        $this->assertNull($draft->lateLine());

        $received = BookingJourney::of(
            $milestones,
            BookingStatus::CONFIRMED,
            $this->modification(\Modules\Rental\Booking\ModificationStatus::SENT, copyPending: true)
        );
        $this->assertSame('Modification en cours : vérifier la copie signée et contresigner', $received->headline());
        $this->assertSame('Vérifier et contresigner', $received->primaryAction()?->label);
        $this->assertSame(\Modules\Rental\Booking\BookingPage::DOCUMENTS, $received->primaryAction()?->page);
        $this->assertSame('Dates bloquées fermement : la réservation est confirmée.', $received->datesLine());

        $firm = BookingJourney::of(
            $milestones,
            BookingStatus::CONTRACT_SENT,
            $this->modification(\Modules\Rental\Booking\ModificationStatus::SENT),
            null,
            null,
            null,
            new \DateTimeImmutable('2027-03-03 09:00:00')
        );
        $this->assertSame('Modification en cours : copie signée du nouveau contrat attendue', $firm->headline());
        $this->assertSame('Dates bloquées fermement : copie signée reçue le 03/03/2027.', $firm->datesLine());
    }

    private function modification(
        \Modules\Rental\Booking\ModificationStatus $status,
        bool $copyPending = false,
        bool $contractReceived = true
    ): \Modules\Rental\Booking\ModificationProgress {
        $modification = new \Modules\Rental\Booking\BookingModification(
            7,
            1,
            $status,
            '2027-03-12',
            '2027-03-15',
            1,
            32,
            null,
            66800,
            null,
            null,
            '2027-03-12',
            '2027-03-14',
            1,
            25,
            54000,
            null,
            null,
            new \DateTimeImmutable('2027-03-03 09:00:00')
        );
        $copy = new \Modules\Rental\Document\RentalDocument(
            9,
            1,
            1,
            \Modules\Rental\Document\DocumentType::SIGNED_COPY,
            1,
            false,
            null,
            null,
            null,
            null,
            new \DateTimeImmutable('2027-03-06 09:00:00'),
            modificationId: 7,
            inActiveModification: true
        );

        // Its replacement contract, once the project is frozen: sent, or
        // generated with an e-mail that failed (#1966, C5).
        $contract = new \Modules\Rental\Document\RentalDocument(
            8,
            1,
            1,
            \Modules\Rental\Document\DocumentType::CONTRACT,
            2,
            true,
            null,
            null,
            $contractReceived ? new \DateTimeImmutable('2027-03-04 09:00:00') : null,
            null,
            new \DateTimeImmutable('2027-03-04 08:00:00'),
            modificationId: 7,
            inActiveModification: true
        );
        $documents = $status === \Modules\Rental\Booking\ModificationStatus::SENT ? [$contract] : [];
        if ($copyPending) {
            $documents[] = $copy;
        }

        $progress = \Modules\Rental\Booking\ModificationProgress::of($modification, $documents);
        $this->assertNotNull($progress);

        return $progress;
    }

    /**
     * A replacement contract whose e-mail failed (#1966, C5, N10): the
     * headline says to send it again, not that a copy is awaited — the same
     * thing Documents says — and the action opens the modification.
     */
    public function testAReplacementContractNotReceivedIsTheUnitsToSendAgain(): void
    {
        $journey = BookingJourney::of(
            $this->milestones(BookingStatus::CONFIRMED, []),
            BookingStatus::CONFIRMED,
            $this->modification(\Modules\Rental\Booking\ModificationStatus::SENT, contractReceived: false)
        );

        $this->assertSame(
            "Modification en cours : le contrat de remplacement n'est pas parvenu au locataire, renvoyez-le",
            $journey->headline()
        );
        $this->assertSame('Ouvrir la modification', $journey->primaryAction()?->label);
    }

    public function testALateRenterAndALapsedHoldEachAddALine(): void
    {
        $late = BookingJourney::of(
            $this->milestones(BookingStatus::CONFIRMED, [BookingMilestones::DEPOSIT_RECEIVED => false]),
            BookingStatus::CONFIRMED,
            null,
            null,
            new \DateTimeImmutable('2027-10-03')
        );
        $lapsed = BookingJourney::of(
            $this->milestones(BookingStatus::RECEIVED),
            BookingStatus::RECEIVED,
            null,
            null,
            null,
            new \DateTimeImmutable('2027-02-01')
        );

        $this->assertSame('En retard : acompte attendu depuis le 03/10/2027.', $late->lateLine());
        $this->assertNull($late->holdLine());
        $this->assertSame(
            'Les dates ne sont plus bloquées depuis le 01/02/2027 : une autre demande peut les prendre.',
            $lapsed->holdLine()
        );
    }

    /**
     * Every step the checklist knows has its own heading — none falls
     * through, and no two read alike. The request and the dates it holds
     * are the one deliberate pair: both wait on the same answer.
     */
    public function testEveryStepHasAHeadingOfItsOwn(): void
    {
        $sentences = [];
        foreach (array_keys(BookingMilestones::ACTORS) as $key) {
            $sentences[$key] = BookingJourney::stepSentence(new BookingMilestone($key, $key, false));
        }

        $this->assertSame($sentences['request_received'], $sentences['hold']);
        unset($sentences['hold']);
        $this->assertSame(array_values($sentences), array_values(array_unique($sentences)));
    }

    /** The first step still to do, read off the list, is what the journey calls next. */
    public function testTheFirstOutstandingStepIsTheJourneysNext(): void
    {
        $milestones = [
            new BookingMilestone('request_received', 'Demande reçue', true),
            // A state is never next, nor a step that does not apply.
            new BookingMilestone('hold', 'Dates bloquées', false, isState: true),
            new BookingMilestone('deposit', 'Acompte', false, isApplicable: false),
            new BookingMilestone('decision', 'Décision', false),
            new BookingMilestone('contract_sent', 'Contrat envoyé', false),
        ];

        $this->assertSame('decision', BookingJourney::firstOutstanding($milestones)?->key);
        $this->assertSame(
            BookingJourney::firstOutstanding($milestones),
            BookingJourney::of($milestones, BookingStatus::RECEIVED)->next()
        );
        $this->assertNull(BookingJourney::firstOutstanding([
            new BookingMilestone('request_received', 'Demande reçue', true),
        ]));
    }

    public function testAFinalBookingOffersNothingToPress(): void
    {
        foreach ([BookingStatus::REFUSED, BookingStatus::CANCELLED, BookingStatus::EXPIRED] as $status) {
            $journey = $this->journey($status);

            $this->assertNull($journey->primaryAction(), $status->value);
            $this->assertSame([], $journey->otherDecisions(), $status->value);

            // Not even a modification that outlived the booking's end.
            $lingering = BookingJourney::of(
                $this->milestones($status, [], null),
                $status,
                $this->modification(\Modules\Rental\Booking\ModificationStatus::DRAFT)
            );
            $this->assertNull($lingering->primaryAction(), $status->value);
            $this->assertNull($lingering->modification(), $status->value);
        }
    }

    // ── The nature of each step (issue #462, D6) ────────────────────────

    public function testEachStepSaysHowItGetsTicked(): void
    {
        $extras = array_fill_keys([
            BookingMilestones::CONTRACT_GENERATED, BookingMilestones::CONTRACT_SENT,
            BookingMilestones::SIGNED_COPY_RECEIVED, BookingMilestones::CONTRACT_COUNTERSIGNED,
            BookingMilestones::DEPOSIT_RECEIVED, BookingMilestones::BALANCE_RECEIVED,
            BookingMilestones::ARRIVAL_INVENTORY,
            BookingMilestones::DEPARTURE_INVENTORY, BookingMilestones::FINAL_SETTLEMENT,
            BookingMilestones::SECURITY_DEPOSIT_RECEIVED, BookingMilestones::SECURITY_DEPOSIT_RETURNED,
        ], false);
        $kinds = [];
        foreach ($this->milestones(BookingStatus::CONFIRMED, $extras) as $milestone) {
            $kinds[$milestone->key] = $milestone->kind;
        }

        $this->assertSame(MilestoneKind::DERIVED, $kinds['request_received']);
        $this->assertSame(MilestoneKind::HERE, $kinds[BookingMilestones::CONTRACT_GENERATED]);
        $this->assertSame(MilestoneKind::HERE, $kinds[BookingMilestones::CONTRACT_SENT]);
        $this->assertSame(MilestoneKind::RENTER, $kinds[BookingMilestones::SIGNED_COPY_RECEIVED]);
        $this->assertSame(MilestoneKind::HERE, $kinds[BookingMilestones::CONTRACT_COUNTERSIGNED]);
        $this->assertSame(MilestoneKind::DERIVED, $kinds[BookingMilestones::DEPOSIT_RECEIVED]);
        $this->assertSame(MilestoneKind::DERIVED, $kinds[BookingMilestones::BALANCE_RECEIVED]);
        // The « État des lieux » page validates it (#708, IT-17): it is done there.
        $this->assertSame(MilestoneKind::HERE, $kinds[BookingMilestones::ARRIVAL_INVENTORY]);
        $this->assertSame(MilestoneKind::HERE, $kinds['closed']);
    }

    /**
     * **The inventories are signed, never ticked** (#989, lot G, Q4): an
     * asset with nothing to walk has its step lead straight to the
     * minimal signing screen, one that keeps an inventory to « État des
     * lieux »; neither disc ticks, and a signed one never reopens.
     */
    public function testTheInventoriesLeadToTheirSigningAndAreNeverTicked(): void
    {
        $extras = [
            BookingMilestones::ARRIVAL_INVENTORY => false,
            BookingMilestones::DEPARTURE_INVENTORY => false,
            BookingMilestones::DEPOSIT_RECEIVED => false,
        ];
        $byKey = [];
        foreach (BookingMilestones::for(
            $this->booking(BookingStatus::CONFIRMED),
            new \DateTimeImmutable('2027-01-10 12:00:00'),
            $extras,
            [],
            [BookingMilestones::ARRIVAL_INVENTORY, BookingMilestones::DEPARTURE_INVENTORY]
        ) as $milestone) {
            $byKey[$milestone->key] = $milestone;
        }

        $arrival = $byKey[BookingMilestones::ARRIVAL_INVENTORY];
        $this->assertSame(MilestoneKind::HERE, $arrival->kind);
        $this->assertFalse($arrival->canBeCompletedByHand());
        $this->assertSame(\Modules\Rental\Booking\BookingPage::INVENTORY, $arrival->action?->page);
        $this->assertSame('/signer?phase=arrival', $arrival->action->pathSuffix);
        $this->assertSame("Signer l'état des lieux d'entrée", $arrival->action->label);
        // The departure waits for the arrival: no way in that would only
        // bounce back to « État des lieux », and the line says why.
        $departure = $byKey[BookingMilestones::DEPARTURE_INVENTORY];
        $this->assertFalse($departure->canBeCompletedByHand());
        $this->assertNull($departure->action);
        $this->assertSame("L'état des lieux de sortie se signe une fois celui d'entrée signé.", $departure->explanation);
        // Any other step still to do is ticked by hand as before (IT-14).
        $this->assertTrue($byKey[BookingMilestones::DEPOSIT_RECEIVED]->canBeCompletedByHand());

        // An asset that keeps an inventory: the step leads to its page.
        $kept = BookingMilestones::for(
            $this->booking(BookingStatus::CONFIRMED),
            new \DateTimeImmutable('2027-01-10 12:00:00'),
            $extras
        );
        foreach ($kept as $milestone) {
            if (in_array($milestone->key, BookingMilestones::INVENTORIES, true)) {
                $this->assertSame(\Modules\Rental\Booking\BookingBox::INVENTORY, $milestone->action?->box);
                $this->assertFalse($milestone->canBeCompletedByHand());
            }
        }

        // Signed: done, and never reopened.
        $signed = BookingMilestones::for(
            $this->booking(BookingStatus::CONFIRMED),
            new \DateTimeImmutable('2027-01-10 12:00:00'),
            [BookingMilestones::ARRIVAL_INVENTORY => true] + $extras,
            [],
            [BookingMilestones::ARRIVAL_INVENTORY]
        );
        foreach ($signed as $milestone) {
            if ($milestone->key === BookingMilestones::ARRIVAL_INVENTORY) {
                $this->assertTrue($milestone->isDone);
                $this->assertFalse($milestone->canBeReopened());
            }
        }

        // The arrival signed, the departure's step leads to its signing.
        $next = BookingMilestones::for(
            $this->booking(BookingStatus::CONFIRMED),
            new \DateTimeImmutable('2027-01-10 12:00:00'),
            [BookingMilestones::ARRIVAL_INVENTORY => true] + $extras,
            [],
            [BookingMilestones::ARRIVAL_INVENTORY, BookingMilestones::DEPARTURE_INVENTORY]
        );
        foreach ($next as $milestone) {
            if ($milestone->key === BookingMilestones::DEPARTURE_INVENTORY) {
                $this->assertSame('/signer?phase=departure', $milestone->action?->pathSuffix);
                $this->assertSame("Signer l'état des lieux de sortie", $milestone->action->label);
            }
        }
    }

    private function phase(BookingJourney $journey, BookingPhase $wanted): \Modules\Rental\Booking\JourneyPhase
    {
        foreach ($journey->phases() as $phase) {
            if ($phase->phase === $wanted) {
                return $phase;
            }
        }

        $this->fail('no phase ' . $wanted->value);
    }

    // ── « Dates bloquées » is a state, never a task (#708, IT-01) ──────

    private function holdLine(RentalBooking $booking, string $now): BookingMilestone
    {
        foreach (BookingMilestones::for($booking, new \DateTimeImmutable($now)) as $milestone) {
            if ($milestone->key === 'hold') {
                return $milestone;
            }
        }

        self::fail('No hold line.');
    }

    private function automaticallyHeld(?\DateTimeImmutable $until, ?\DateTimeImmutable $lapsedAt = null): RentalBooking
    {
        $base = $this->booking();

        return new RentalBooking(
            ...array_merge(get_object_vars($base), [
                'holdUntil' => $until,
                'holdOrigin' => $until === null ? null : HoldOrigin::AUTOMATIC,
                'holdLapsedAt' => $lapsedAt,
            ])
        );
    }

    public function testARunningHoldIsTickedWithItsDeadline(): void
    {
        $line = $this->holdLine($this->automaticallyHeld(new \DateTimeImmutable('2027-01-29 14:00:00')), '2027-01-10 12:00:00');

        $this->assertTrue($line->isState);
        $this->assertTrue($line->isDone);
        $this->assertSame("jusqu'au 29/01/2027 à 14h00", $line->detail);
        $this->assertNull($line->warning);
    }

    public function testALapsedAutomaticHoldWarnsAndIsNeverTheNextAction(): void
    {
        foreach ([
            'before the task ran' => $this->automaticallyHeld(new \DateTimeImmutable('2027-01-09 14:00:00')),
            'after it ran' => $this->automaticallyHeld(null, new \DateTimeImmutable('2027-01-09 14:00:00')),
        ] as $case => $booking) {
            $now = new \DateTimeImmutable('2027-01-10 12:00:00');
            $milestones = BookingMilestones::for($booking, $now);
            $line = $this->holdLine($booking, '2027-01-10 12:00:00');

            $this->assertTrue($line->isApplicable, $case);
            $this->assertFalse($line->isDone, $case);
            $this->assertStringContainsString('ne sont plus bloquées depuis le 09/01/2027', (string) $line->warning, $case);
            $this->assertFalse($line->isOutstanding(), $case);
            $this->assertNotSame('hold', BookingJourney::of($milestones, BookingStatus::RECEIVED)->next()?->key, $case);
        }
    }

    public function testALapsedManagerOptionSaysTheBookingWillExpire(): void
    {
        $booking = $this->booking(BookingStatus::PROPOSED, new \DateTimeImmutable('2027-01-09 14:00:00'));
        $now = new \DateTimeImmutable('2027-01-10 12:00:00');
        $line = $this->holdLine($booking, '2027-01-10 12:00:00');

        $this->assertNull($booking->holdLapsedSince($now), 'An option is not an automatic hold.');
        $this->assertTrue($line->isApplicable);
        $this->assertStringContainsString("L'option est échue depuis le 09/01/2027", (string) $line->warning);
        $this->assertStringNotContainsString('posez une option', (string) $line->warning);
        $this->assertFalse($line->isOutstanding());
    }

    /** Once the contract is out, a lapsed option frees the dates like any hold (IT-13). */
    public function testALapsedOptionOnAContractSentWarnsTheDatesAreFree(): void
    {
        $booking = $this->booking(BookingStatus::CONTRACT_SENT, new \DateTimeImmutable('2027-01-09 14:00:00'));
        $now = new \DateTimeImmutable('2027-01-10 12:00:00');
        $line = $this->holdLine($booking, '2027-01-10 12:00:00');

        $this->assertFalse($booking->lapseEndsTheBooking());
        $this->assertNull($booking->optionLapsedSince($now));
        $this->assertStringContainsString('ne sont plus bloquées depuis le 09/01/2027', (string) $line->warning);
        $this->assertStringContainsString('la demande reste en attente', (string) $line->explanation);
    }

    public function testTheHoldExplanationDependsOnItsOrigin(): void
    {
        $automatic = $this->holdLine($this->automaticallyHeld(new \DateTimeImmutable('2027-01-29 14:00:00')), '2027-01-10 12:00:00');
        $option = $this->holdLine($this->booking(BookingStatus::RECEIVED, new \DateTimeImmutable('2027-01-29 14:00:00')), '2027-01-10 12:00:00');

        $this->assertStringContainsString('la demande reste en attente', (string) $automatic->explanation);
        $this->assertStringContainsString('la réservation expire', (string) $option->explanation);
    }

    /**
     * A confirmed booking holds its dates firmly, and the line says so
     * (#927, chantier §2.1) — never the warning of a hold that lapsed.
     */
    public function testAConfirmedBookingHasNoHoldWarning(): void
    {
        $base = $this->automaticallyHeld(null, new \DateTimeImmutable('2027-01-09 14:00:00'));
        $confirmed = new RentalBooking(...array_merge(get_object_vars($base), ['status' => BookingStatus::CONFIRMED]));

        $line = $this->holdLine($confirmed, '2027-01-10 12:00:00');

        $this->assertNull($line->warning);
        $this->assertSame('Dates bloquées fermement', $line->label);
        $this->assertTrue($line->isDone);
    }

    // ── A firm hold (#927, chantier §2.1) ───────────────────────────────

    private function withSignedCopy(RentalBooking $booking, string $receivedAt): RentalBooking
    {
        return new RentalBooking(...array_merge(
            get_object_vars($booking),
            ['signedCopyReceivedAt' => new \DateTimeImmutable($receivedAt)]
        ));
    }

    /**
     * A signed copy not refused holds the dates firmly, past the deadline
     * that ran when it arrived: no warning, no lapse, and the line says
     * since when — the wording of the maquette.
     */
    public function testASignedCopyHoldsTheDatesFirmlyPastTheirDeadline(): void
    {
        $sent = new RentalBooking(...array_merge(
            get_object_vars($this->automaticallyHeld(new \DateTimeImmutable('2027-01-09 14:00:00'))),
            ['status' => BookingStatus::CONTRACT_SENT]
        ));
        $signed = $this->withSignedCopy($sent, '2027-01-08 09:30:00');
        $now = new \DateTimeImmutable('2027-01-20 12:00:00');

        $this->assertTrue($signed->holdsFirmly());
        $this->assertTrue($signed->occupiesTheAsset($now), 'The lapsed deadline frees nothing.');
        $this->assertFalse($sent->occupiesTheAsset($now), 'Without the copy, it would.');
        $this->assertNull($signed->holdLapsedSince($now));

        $line = $this->holdLine($signed, '2027-01-20 12:00:00');
        $this->assertSame('Dates bloquées fermement', $line->label);
        $this->assertTrue($line->isDone);
        $this->assertTrue($line->isApplicable);
        $this->assertSame('copie signée reçue le 08/01/2027', $line->detail);
        $this->assertNull($line->warning);
        $this->assertStringContainsString('sans échéance', (string) $line->explanation);
    }

    /** A copy on a booking that was refused, cancelled or expired holds nothing. */
    public function testAnAbandonedBookingHoldsNothingWhateverItReceived(): void
    {
        foreach ([BookingStatus::REFUSED, BookingStatus::CANCELLED, BookingStatus::EXPIRED] as $status) {
            $booking = $this->withSignedCopy(
                new RentalBooking(...array_merge(get_object_vars($this->booking()), ['status' => $status])),
                '2027-01-08 09:30:00'
            );

            $this->assertFalse($booking->holdsFirmly(), $status->value);
            $this->assertFalse($booking->occupiesTheAsset(new \DateTimeImmutable('2027-01-10')), $status->value);
        }
    }

    public function testCancellingIsNoLongerOfferedOnceTheStayIsTooFarAlong(): void
    {
        $milestones = $this->milestones(BookingStatus::CONFIRMED, [], null);
        $decisions = static fn(bool $cancellable): array => array_map(
            static fn($a) => $a->transition,
            BookingJourney::of($milestones, BookingStatus::CONFIRMED, cancellable: $cancellable)->otherDecisions()
        );

        $this->assertContains(BookingStatus::CANCELLED, $decisions(true));
        $this->assertNotContains(BookingStatus::CANCELLED, $decisions(false));
    }
}
