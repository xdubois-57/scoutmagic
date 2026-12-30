<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Modules\Rental\Payment\InvoiceBalance;
use Modules\Rental\Booking\BookingJourney;
use Modules\Rental\Booking\BookingMilestone;
use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Booking\MilestoneEvidence;
use Modules\Rental\Booking\ModificationProgress;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Booking\RenterNextStep;
use Modules\Rental\Document\ConditionsVersion;
use Modules\Rental\Document\RentalDocument;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalModificationRepository;

/**
 * A booking's checklist, built from its own records (§6.15) — once, for
 * every reader: the manager's dashboard, « À traiter », and since #708
 * (IT-15) the renter's e-mails and tracking page.
 *
 * It used to live in the management controller, which was the only
 * reader. The renter's « Et maintenant ? » must say what the dashboard
 * says, so the derivation moved here rather than being written twice: two
 * readings of the same records are how a page and an e-mail come to
 * contradict each other.
 *
 * Every collaborator but the bookings is optional, as it was in the
 * controller: a site without Finances has no payments to read, and the
 * checklist greys those lines rather than failing.
 */
class RentalJourneyService
{
    /** The payment step each stage of paymentInstructions() asks money for. */
    private const STAGE_STEPS = [
        'deposit' => BookingMilestones::DEPOSIT_RECEIVED,
        'balance' => BookingMilestones::BALANCE_RECEIVED,
        'security_deposit' => BookingMilestones::SECURITY_DEPOSIT_RECEIVED,
    ];

    public function __construct(
        private RentalBookingRepository $bookings,
        private ?RentalStayService $stay = null,
        private ?RentalMilestoneMarkService $marks = null,
        private ?RentalDocumentService $documents = null,
        private ?RentalPaymentService $payments = null,
        /**
         * A modification in progress comes before every step (#927,
         * chantier §2.4): its replacement contract is what the renter has
         * to sign. Null reads the booking without one.
         */
        private ?RentalModificationRepository $modifications = null
    ) {
    }

    /**
     * The booking's modification in progress, with its paperwork — or
     * null when it has none.
     */
    public function modificationProgress(RentalBooking $booking): ?ModificationProgress
    {
        $active = $this->modifications?->findActiveFor($booking->id);
        if ($active === null) {
            return null;
        }

        return ModificationProgress::of($active, $this->documents?->forModification($active->id) ?? []);
    }

    /**
     * The payment status the checklist and the sentences read, or the
     * shape of « no payments here » without Finances.
     *
     * @return array<string, mixed>
     */
    public function payment(RentalBooking $booking, RentalAsset $asset): array
    {
        if ($this->payments === null) {
            return [
                'available' => false,
                'enabled' => false,
                'security_deposit' => ['amount_cents' => null],
            ];
        }

        return $this->payments->statusFor($booking, $this->payments->settingsFor($asset->id));
    }

    /**
     * The transfer the renter is asked for, as plain text lines — amount
     * due at this stage, beneficiary, IBAN, communication — for the
     * « Et maintenant ? » block of an e-mail (issue #1765). The e-mail
     * writes them out and links to the tracking page for the QR: no payment
     * QR travels inside an e-mail. '' when nothing is due now or the
     * account has no IBAN — the sentence and the link still go.
     */
    public function paymentDetails(RentalBooking $booking, RentalAsset $asset): string
    {
        if ($this->payments === null) {
            return '';
        }

        $instructions = $this->payments->paymentInstructions($booking, $this->payments->settingsFor($asset->id));
        if ($instructions === null || $instructions['amount_cents'] <= 0 || $instructions['iban'] === null) {
            return '';
        }

        return implode("\n", [
            'Montant : ' . number_format($instructions['amount_cents'] / 100, 2, ',', ' ') . ' €',
            'Bénéficiaire : ' . ($instructions['beneficiary'] ?? ''),
            // Already grouped for reading by paymentInstructions().
            'IBAN : ' . $instructions['iban'],
            'Communication : ' . $instructions['communication'],
        ]);
    }

    /**
     * @param RentalDocument[]|null $documents read here when not given
     * @param array<string, mixed>|null $payment read here when not given
     * @param array<string, array{at: \DateTimeImmutable, by: ?string}>|null $marks
     *   the steps ticked by hand, with who ticked them — read here, without
     *   names, when not given
     * @return list<BookingMilestone>
     */
    public function milestones(
        RentalBooking $booking,
        RentalAsset $asset,
        \DateTimeImmutable $now,
        ?array $documents = null,
        ?array $payment = null,
        ?array $marks = null,
        ?ConditionsVersion $acceptedConditions = null
    ): array {
        if ($marks === null) {
            $marks = [];
            foreach ($this->marks?->marksFor($booking->id) ?? [] as $key => $mark) {
                $marks[(string) $key] = ['at' => $mark['marked_at'], 'by' => null];
            }
        }

        $evidence = MilestoneEvidence::collect(
            $booking,
            $documents ?? $this->documents?->forBooking($booking->id),
            $payment ?? $this->payment($booking, $asset),
            // Null, not [], when the stay module is unavailable: the
            // checklist reads the difference between "nothing validated
            // yet" and "inventories do not exist here".
            $this->stay?->inventoryValidations($booking->id),
            $this->stay?->latestSettlement($booking->id),
            // An asset with neither items to check nor meters to read has
            // nothing an inventory could walk, so its walk-throughs are
            // minimal inventories, signed from the step (#989, lot G).
            $this->stay === null || $this->stay->keepsInventoryFor($booking),
            $marks,
            $now,
            $acceptedConditions,
            // A damage still assessed holds the settlement and the deposit
            // back (#980): their steps wait, and say why.
            $this->stay?->hasIncidentUnderAssessment($booking->id) ?? false
        );

        return BookingMilestones::for(
            $booking,
            $now,
            $evidence->done,
            $evidence->details,
            $evidence->minimal,
            $evidence->manual,
            $evidence->awaitingAssessment
        );
    }

    /**
     * What the renter has to do next (#708, IT-15), from the booking as it
     * is stored NOW: a caller about to send an e-mail may hold the object
     * it had before the transition it just made.
     */
    public function renterNextStep(RentalBooking $booking, RentalAsset $asset, \DateTimeImmutable $now): RenterNextStep
    {
        $booking = $this->bookings->findById($booking->id) ?? $booking;
        $payment = $this->payment($booking, $asset);

        $journey = BookingJourney::of(
            $this->milestones($booking, $asset, $now, null, $payment),
            $booking->status,
            $this->modificationProgress($booking)
        );
        $step = RenterNextStep::of($booking, $journey, $now, $payment);
        if (!$step->isPayment) {
            return $step;
        }
        // Never ask for money the invoice says is not owed (issue #2140).
        $instructions = $this->payments?->paymentInstructions(
            $booking,
            $this->payments->settingsFor($asset->id),
            $payment
        );
        $balance = $this->invoiceBalance($booking, $asset, $payment, $instructions);
        if ($balance->hasNothingToPay()) {
            return RenterNextStep::nothingToPay($balance);
        }

        // The sentence names the step the amount is for (#2216): a deposit
        // ticked by hand before the price rose has its step done, and the
        // difference is still asked for as the deposit's.
        $next = $journey->next()?->key;
        $stageStep = self::STAGE_STEPS[$instructions['stage'] ?? ''] ?? null;
        if ($stageStep !== null && $stageStep !== $next && in_array($next, self::STAGE_STEPS, true)) {
            return RenterNextStep::forStep($stageStep, $booking, $now, $payment);
        }

        return $step;
    }


    /**
     * What the booking's invoice concludes on, read now.
     *
     * @param array<string, mixed>|null $payment payment()'s answer, when the caller has it
     * @param array<string, mixed>|null $instructions paymentInstructions()'s, when the caller has it
     */
    public function invoiceBalance(
        RentalBooking $booking,
        RentalAsset $asset,
        ?array $payment = null,
        ?array $instructions = null
    ): InvoiceBalance {
        $payment ??= $this->payment($booking, $asset);

        return InvoiceBalance::of(
            $payment,
            $this->stay?->latestValidatedSettlement($booking->id),
            // The same vetted refund figure as the invoice's (#2018).
            $instructions
                ?? $this->payments?->paymentInstructions($booking, $this->payments->settingsFor($asset->id), $payment)
        );
    }
}
