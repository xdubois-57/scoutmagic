<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Payment;

use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Stay\Settlement;
use Modules\Rental\Support;

/**
 * What an invoice concludes on: what is still due, what has come in, and
 * what is to be given back (issue #2140). Read by the invoice, its e-mail
 * and the tracking page, so the three never contradict each other; the
 * figures are those the supplementary invoice reads (Finance when it
 * follows the booking, the validated settlement otherwise) and nothing is
 * computed a second time.
 */
final class InvoiceBalance
{
    private function __construct(
        /** Null when nothing says it: then nobody claims there is nothing to pay. */
        public readonly ?int $dueCents,
        /** Null without anything recording what was received. */
        public readonly ?int $receivedCents,
        public readonly int $overpaidCents,
        /** The part of the surplus that may be promised back (issue #2018). */
        public readonly int $announcedCents,
        /**
         * What a manager ticked by hand as received (issue #2216): money
         * that came in outside a transfer, on its own line so that the
         * invoice's sum checks out. Never part of `receivedCents`.
         */
        public readonly int $handCents = 0
    ) {
    }

    /**
     * @param array<string, mixed> $status RentalPaymentService::statusFor(), or
     *   the « no payments here » shape without Finance
     * @param array<string, mixed>|null $instructions RentalPaymentService::paymentInstructions()
     */
    public static function of(array $status, ?Settlement $settlement, ?array $instructions = null): self
    {
        // Whether Finance can read the receivable, not whether payments are
        // still switched on for the asset: money received stays received.
        $hand = (int) ($status['hand_ticked_cents'] ?? 0);
        if (($status['tracked'] ?? false) === true && ($status['available'] ?? false) === true) {
            $overpaid = (int) ($status['overpaid_cents'] ?? 0);
            // What is still due deducts the ticks, as the renter's page does.
            $renter = HandTickedPayments::forRenter($status);

            return new self(
                (int) ($renter['remaining_cents'] ?? 0),
                max(0, (int) ($renter['finance_received_cents'] ?? 0) - (int) ($status['refunded_cents'] ?? 0)),
                $overpaid,
                // Unknown means nothing is promised back (#2018).
                (int) ($instructions['announced_overpaid_cents'] ?? 0),
                $hand
            );
        }
        if ($settlement !== null) {
            $overpaid = max(0, -$settlement->balanceCents);

            // Nothing records what was received here: a 0 is « unknown ».
            $received = $settlement->alreadyPaidCents > 0 ? $settlement->alreadyPaidCents : null;
            // The settlement never counts the rental's ticks (its receipts
            // are Finance's): deducted here, once. The security deposit's
            // cash is not: an untracked settlement returns it on its own.
            $rentalHand = self::rentalHandCents($status);

            return new self(
                max(0, $settlement->balanceCents - $rentalHand),
                $received,
                $overpaid,
                $overpaid,
                $rentalHand
            );
        }

        // Nothing records the transfers; what was ticked by hand is known.
        $agreed = self::agreedTotal($status);

        return new self($agreed !== null ? max(0, $agreed - $hand) : null, null, 0, 0, $hand);
    }

    /** @param array<string, mixed> $status */
    private static function rentalHandCents(array $status): int
    {
        $ticked = is_array($status['hand_ticked'] ?? null) ? $status['hand_ticked'] : [];

        return (int) ($ticked[BookingMilestones::DEPOSIT_RECEIVED] ?? 0)
            + (int) ($ticked[BookingMilestones::BALANCE_RECEIVED] ?? 0);
    }

    /**
     * What is owed when nothing records what was received: the agreed total,
     * the security deposit with it. Null when no price says it — an
     * unreadable receivable answers 0, which is never « paid ».
     *
     * @param array<string, mixed> $status
     */
    private static function agreedTotal(array $status): ?int
    {
        $total = (int) ($status['total_cents'] ?? 0);
        if ($total > 0) {
            return $total;
        }
        if (isset($status['rental_cents'])) {
            return (int) $status['rental_cents'] + (int) ($status['security_deposit']['amount_cents'] ?? 0);
        }

        return null;
    }

    /**
     * « Déjà reçu : … » — and, in a sentence of its own, what a manager
     * ticked by hand as received outside a transfer (issue #2216), so that
     * the total, the receipts and the rest to pay add up. One keyword, so
     * that a unit's own invoice template shows it too. Null with neither.
     */
    public function receivedSentence(): ?string
    {
        $lines = [];
        if ($this->receivedCents !== null && ($this->receivedCents > 0 || $this->handCents === 0)) {
            $lines[] = 'Déjà reçu' . ($this->handCents > 0 ? ' par virement' : '') . ' : '
                . Support::euros($this->receivedCents) . '.';
        }
        if ($this->handCents > 0) {
            $lines[] = 'Reçu hors virement : ' . Support::euros($this->handCents) . '.';
        }

        return $lines === [] ? null : implode(' ', $lines);
    }

    /** True only when it is known that nothing is left to pay. */
    public function hasNothingToPay(): bool
    {
        return $this->dueCents === 0;
    }
}
