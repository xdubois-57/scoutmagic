<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Booking;

use Modules\Rental\Payment\InvoiceBalance;
use Core\Service\DateInput;
use Modules\Rental\Payment\SecurityDepositStatus;

/**
 * What the renter has to do next — or that they have nothing to do — in
 * their own words (#708, IT-15): the « Et maintenant ? » block of every
 * e-mail they receive, and the sentence under the status on their
 * tracking page.
 *
 * **One source.** Read off the booking's next step (`BookingJourney::next()`)
 * and the status, the derivation the manager's dashboard and « À traiter »
 * already read — never written by hand in each e-mail, so the page, the
 * list and the e-mails cannot say three different things. A step ticked by
 * hand is done (IT-14), so the sentence moves on to the next one by itself.
 *
 * No « jalon », no « statut », no table name: every sentence is the
 * renter's, and says what, where and by when when there is a date.
 * `RenterNextStepTest` walks every step key and every status.
 *
 * Pure: the booking, the journey, the payment status and the clock are
 * handed in.
 */
final class RenterNextStep
{
    /** While a damage is assessed: the one thing the renter is told of it (#980). */
    public const DAMAGE_UNDER_ASSESSMENT = "Rien à faire de votre côté pour l'instant : un dégât est en cours "
        . "d'évaluation ; la caution reste retenue jusqu'à son règlement.";

    /**
     * The same, on a booking that holds no deposit — none asked, or asked
     * and never received: saying it stays held would be false.
     */
    public const DAMAGE_UNDER_ASSESSMENT_NO_DEPOSIT = "Rien à faire de votre côté pour l'instant : un dégât "
        . "constaté pendant votre séjour est en cours d'évaluation.";

    public function __construct(
        public readonly string $sentence,
        /** Whether what the renter has to do is done on their tracking page. */
        public readonly bool $onTrackingPage = false,
        /**
         * Whether the thing to do is a transfer (issue #1765): an e-mail then
         * gives the transfer details in text under the sentence and links to
         * the tracking page, which shows the QR — never a QR in the e-mail.
         */
        public readonly bool $isPayment = false,
        /**
         * The transfer details as plain text, one per line — amount,
         * beneficiary, IBAN, communication — or '' when they are not known.
         * Filled by the e-mail through RentalJourneyService::paymentDetails(),
         * which can read the payment instructions; this class stays pure.
         */
        public readonly string $paymentDetails = ''
    ) {
    }

    /** The same step, carrying the transfer details the e-mail writes out. */
    public function withPaymentDetails(string $details): self
    {
        return new self($this->sentence, $this->onTrackingPage, $this->isPayment, $details);
    }

    /**
     * @param array<string, mixed> $payment `RentalPaymentService::statusFor()`
     */
    public static function of(
        RentalBooking $booking,
        BookingJourney $journey,
        \DateTimeImmutable $now,
        array $payment = []
    ): self {
        $byStatus = self::forStatus($booking, $now);
        if ($byStatus !== null) {
            return $byStatus;
        }

        // A replacement contract out for signature comes first (#927,
        // chantier §2.4), exactly as the manager's « Prochaine action »
        // reads it. A project still in preparation is the unit's business:
        // the renter has heard nothing of it, and nothing changes for them.
        $modification = $journey->modification();
        // Its e-mail failed (#1966, C5): the renter holds no new contract
        // to sign, and the page's contract box says the same.
        if ($modification !== null && $modification->stage === ModificationStage::NOT_RECEIVED) {
            return new self("Rien à faire de votre côté pour l'instant : un nouveau contrat va vous être envoyé.");
        }
        if ($modification !== null && $modification->awaitsACopy()) {
            return new self(
                'À vous : signez le nouveau contrat et déposez votre copie signée sur votre page de suivi.',
                true
            );
        }
        if ($modification !== null && $modification->stage === ModificationStage::COPY_RECEIVED) {
            return new self(
                "Rien à faire de votre côté pour l'instant : nous vérifions votre copie signée du nouveau contrat."
            );
        }

        $next = $journey->next();
        if ($next === null) {
            return new self('Rien à faire de votre côté : tout est en ordre.');
        }

        // A damage still assessed holds the settlement and the security
        // deposit (#980, chantier §2.7): the renter reads that sentence and
        // nothing more — never what the damage is nor what it may cost.
        if ($next->awaitsAssessment) {
            $status = is_array($payment['security_deposit'] ?? null)
                ? ($payment['security_deposit']['status'] ?? null)
                : null;

            return new self(
                $status instanceof SecurityDepositStatus && $status->isHeld()
                    ? self::DAMAGE_UNDER_ASSESSMENT
                    : self::DAMAGE_UNDER_ASSESSMENT_NO_DEPOSIT
            );
        }

        return self::forStep($next->key, $booking, $now, $payment);
    }

    /**
     * The statuses that say it themselves, whatever the next step is: an
     * answer the renter owes, or a file that will not move again. Null for
     * the others, whose next step speaks.
     */
    public static function forStatus(RentalBooking $booking, \DateTimeImmutable $now): ?self
    {
        return match ($booking->status) {
            BookingStatus::REFUSED => new self("Rien à faire de votre côté : votre demande n'a pas pu être acceptée."),
            BookingStatus::CANCELLED => new self('Rien à faire de votre côté : cette réservation est annulée.'),
            BookingStatus::EXPIRED => new self(
                "Rien à faire de votre côté : cette demande a expiré. Vous pouvez en faire une nouvelle à tout moment."
            ),
            BookingStatus::CLOSED => new self('Rien à faire de votre côté : votre location est terminée. Merci !'),
            // A proposal is not answered from the renter's page any more
            // (#927, chantier §2.2): a row still `proposed` reads like a
            // request waiting on the unit.
            // Nor is a question (#1966, D2): no booking is left
            // « Informations demandées », and an old row reads like a
            // request waiting on the unit.
            BookingStatus::RECEIVED, BookingStatus::INFO_REQUESTED, BookingStatus::PROPOSED,
            BookingStatus::CONTRACT_SENT, BookingStatus::CONFIRMED => null,
        };
    }

    /**
     * One sentence per step, for the step that is next.
     *
     * @param array<string, mixed> $payment
     * @throws \LogicException for a step nobody wrote a sentence for —
     *   `RenterNextStepTest` fails first
     */
    public static function forStep(
        string $key,
        RentalBooking $booking,
        \DateTimeImmutable $now,
        array $payment = []
    ): self {
        $waiting = "Rien à faire de votre côté pour l'instant : ";
        $securityDeposit = is_array($payment['security_deposit'] ?? null) ? $payment['security_deposit'] : [];

        // The contract's step says the hold itself, with the date its own
        // e-mail is about to set; every other step gets it appended below.
        if ($key === BookingMilestones::SIGNED_COPY_RECEIVED) {
            return self::signContract($booking, $now);
        }

        $step = match ($key) {
            'request_received', 'hold', BookingMilestones::CONTRACT_GENERATED, BookingMilestones::CONTRACT_SENT
                => new self(
                    $waiting . ($booking->status === BookingStatus::RECEIVED
                        ? 'nous étudions votre demande et vous enverrons le contrat.'
                        : 'nous préparons votre contrat et vous l\'enverrons.')
                ),
            BookingMilestones::CONTRACT_COUNTERSIGNED => new self($waiting . 'nous vérifions votre copie signée.'),
            BookingMilestones::DEPOSIT_RECEIVED => self::pay(
                $booking,
                "l'acompte",
                $payment['deposit_due_date'] ?? null,
                $payment
            ),
            'confirmed' => new self(
                $waiting . ($booking->status === BookingStatus::RECEIVED
                    ? 'nous étudions votre demande et vous écrirons dès qu\'elle est confirmée.'
                    : 'nous confirmons votre réservation et vous écrirons dès que c\'est fait.')
            ),
            BookingMilestones::BALANCE_RECEIVED => self::pay(
                $booking,
                'le solde',
                $payment['balance_due_date'] ?? null,
                $payment
            ),
            // The booking's one communication: the security deposit is part
            // of the same receivable and has none of its own (issue #927).
            BookingMilestones::SECURITY_DEPOSIT_RECEIVED => self::pay(
                $booking,
                'la caution',
                $securityDeposit['due_date'] ?? null,
                $payment
            ),
            BookingMilestones::ARRIVAL_INVENTORY => new self(
                "Rien à faire de votre côté avant votre arrivée : "
                . "l'état des lieux d'entrée se fera avec vous sur place."
            ),
            BookingMilestones::DEPARTURE_INVENTORY => new self(
                "Rien à faire de votre côté : l'état des lieux de sortie se fera avec vous à votre départ."
            ),
            BookingMilestones::FINAL_SETTLEMENT => new self(
                $waiting . 'nous établissons le décompte final et vous enverrons la facture.'
            ),
            BookingMilestones::SECURITY_DEPOSIT_RETURNED => new self(
                $waiting . 'nous vous restituons la caution.'
            ),
            'closed' => new self($waiting . 'nous clôturons votre dossier.'),
            default => throw new \LogicException("No renter sentence for the step '{$key}'."),
        };

        // Whatever the step, a hold still running is said: the tracking
        // page shows no other line for it once this sentence is there.
        return new self($step->sentence . self::hold($booking, $now), $step->onTrackingPage, $step->isPayment);
    }

    /**
     * The contract on its way, or waiting for their copy: sign it, send
     * the copy back from the tracking page, before the dates are released.
     * The contract's own e-mail passes the hold it is about to set: the
     * booking still carries the one before.
     */
    public static function signContract(
        RentalBooking $booking,
        \DateTimeImmutable $now,
        ?\DateTimeImmutable $holdUntil = null
    ): self
    {
        $hold = $holdUntil !== null
            ? " Les dates vous sont réservées jusqu'au " . $holdUntil->format('d/m/Y') . '.'
            : self::hold($booking, $now);

        return new self(
            'À vous : signez le contrat et déposez votre copie signée sur votre page de suivi.' . $hold,
            true
        );
    }

    /**
     * An invoice calls for its payment, whatever the journey says next —
     * unless nothing is left to pay, when it says what the invoice says
     * (issue #2140).
     */
    public static function payInvoice(?InvoiceBalance $balance = null): self
    {
        if ($balance !== null && $balance->hasNothingToPay()) {
            return self::nothingToPay($balance);
        }

        return new self('À vous : réglez la facture selon les modalités qu\'elle indique.', isPayment: true);
    }

    /** The one sentence for a booking whose money is settled, or owed back. */
    public static function nothingToPay(InvoiceBalance $balance): self
    {
        return new self($balance->announcedCents > 0
            ? 'Rien à payer : le montant à vous rembourser figure sur votre facture.'
            : 'Rien à faire de votre côté : rien ne reste à payer.');
    }

    /**
     * Which booking the transfer is for comes first (issue #1765): a
     * request for money that does not say what it pays reads like a fake
     * invoice, to a filter and to a renter alike.
     *
     * @param array<string, mixed> $payment the part carrying `communication`
     */
    private static function pay(RentalBooking $booking, string $what, mixed $dueDate, array $payment): self
    {
        $due = is_string($dueDate) ? DateInput::iso($dueDate) : null;
        $communication = is_string($payment['communication'] ?? null) && $payment['communication'] !== ''
            ? ' en indiquant la communication ' . $payment['communication']
            : '';

        return new self(
            'À vous : pour votre réservation ' . $booking->reference . ', versez ' . $what . $communication
            . ($due !== null ? ' avant le ' . $due->format('d/m/Y') : '') . '.',
            isPayment: true
        );
    }

    /**
     * « Les dates vous sont réservées jusqu'au … » while they are held, and
     * not a day longer: a lapsed hold must not be promised to the renter
     * while the manager's « Cycle de vie » says the dates are free (IT-01),
     * nor a deadline for dates a signed copy holds firmly (#1966, C4) —
     * `RentalBooking::heldUntil()`, the one source of that date.
     */
    private static function hold(RentalBooking $booking, \DateTimeImmutable $now): string
    {
        $until = $booking->heldUntil($now);

        return $until !== null ? " Les dates vous sont réservées jusqu'au " . $until->format('d/m/Y') . '.' : '';
    }
}
