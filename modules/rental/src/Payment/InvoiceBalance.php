<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Payment;

use Modules\Rental\Stay\Settlement;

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
        public readonly int $announcedCents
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
        if (($status['tracked'] ?? false) === true && ($status['available'] ?? false) === true) {
            $overpaid = (int) ($status['overpaid_cents'] ?? 0);

            return new self(
                (int) ($status['remaining_cents'] ?? 0),
                max(0, (int) ($status['received_cents'] ?? 0) - (int) ($status['refunded_cents'] ?? 0)),
                $overpaid,
                // Unknown means nothing is promised back (#2018).
                (int) ($instructions['announced_overpaid_cents'] ?? 0)
            );
        }
        if ($settlement !== null) {
            $overpaid = max(0, -$settlement->balanceCents);

            // Nothing records what was received here: a 0 is « unknown ».
            $received = $settlement->alreadyPaidCents > 0 ? $settlement->alreadyPaidCents : null;

            return new self(max(0, $settlement->balanceCents), $received, $overpaid, $overpaid);
        }

        return new self(self::agreedTotal($status), null, 0, 0);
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

    /** True only when it is known that nothing is left to pay. */
    public function hasNothingToPay(): bool
    {
        return $this->dueCents === 0;
    }
}
