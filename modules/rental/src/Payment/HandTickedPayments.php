<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Payment;

use Modules\Rental\Booking\BookingMilestones;

/**
 * The money a manager ticked by hand — « Acompte reçu », « Solde reçu »,
 * « Caution reçue » — counted beside what Finance received (issue #2216).
 *
 * A tick stands for money that came in outside a transfer (cash, most
 * often): what the step still lacked when it was ticked, stored with the
 * tick. Everything the RENTER reads — the next step, the amount and its
 * QR, the e-mail's transfer details, the invoice — deducts it, through
 * {@see forRenter()} and nowhere else. Finance's own figures never change:
 * a tick creates no operation, and `received_cents` stays the account's.
 *
 * Pure: RentalPaymentService::statusFor() hands it the ticks it read.
 */
final class HandTickedPayments
{
    /** The steps a tick of which stands for money. */
    public const KEYS = [
        BookingMilestones::DEPOSIT_RECEIVED,
        BookingMilestones::BALANCE_RECEIVED,
        BookingMilestones::SECURITY_DEPOSIT_RECEIVED,
    ];

    /** The steps whose money is the rental's, before the security deposit. */
    private const RENTAL_KEYS = [BookingMilestones::DEPOSIT_RECEIVED, BookingMilestones::BALANCE_RECEIVED];

    /**
     * What each ticked step counts for now, from the amounts stored with
     * the ticks. A tick stored without one (ticked before #2216) counts the
     * step's amount as it reads today. The deposit's tick counts nothing
     * when Finance received exactly the deposit: that is the same money,
     * which the renter paid after the manager ticked it (maintainer's rule).
     *
     * @param array<string, ?int> $ticks milestone key => amount stored, for
     *   the ticked steps only
     * @return array<string, int> milestone key => cents counted
     */
    public static function counted(
        array $ticks,
        int $receivedCents,
        ?int $depositCents,
        ?int $totalCents,
        ?int $securityCents
    ): array {
        $counted = [];
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $ticks)) {
                continue;
            }
            $amount = $ticks[$key] ?? self::stepAmount(
                $key,
                $depositCents,
                $totalCents,
                $securityCents,
                $receivedCents + ($counted[BookingMilestones::DEPOSIT_RECEIVED] ?? 0)
            );
            if ($key === BookingMilestones::DEPOSIT_RECEIVED && $depositCents !== null && $depositCents > 0
                && $receivedCents === $depositCents
            ) {
                $amount = 0;
            }
            $counted[$key] = max(0, $amount);
        }

        return $counted;
    }

    /**
     * What a step lacks at the moment it is ticked — the amount to store
     * with the tick. The deposit
     * and the balance are the rental's money, the security deposit is on
     * top of it: a security deposit ticked first does not shorten the
     * balance, and a balance ticked after the deposit counts the rest.
     * Null for a step that stands for no money, or that nothing measures.
     *
     * @param array<string, mixed> $status RentalPaymentService::statusFor()
     */
    public static function amountWhenTicked(string $key, array $status): ?int
    {
        // Nothing to measure the step against yet — no price, no deposit
        // fixed: stored without an amount, the tick counts the step's
        // amount as it reads when somebody next looks (see counted()).
        if (!in_array($key, self::KEYS, true) || !is_int($status['total_cents'] ?? null)
            || ($key === BookingMilestones::DEPOSIT_RECEIVED && !is_int($status['deposit_cents'] ?? null))
        ) {
            return null;
        }

        // Net of what went back, as Finance counts what is still due.
        $received = (int) ($status['received_cents'] ?? 0) - (int) ($status['refunded_cents'] ?? 0);
        $hand = is_array($status['hand_ticked'] ?? null) ? $status['hand_ticked'] : [];
        unset($hand[$key]);
        $rentalCounted = $received;
        foreach (self::RENTAL_KEYS as $rentalKey) {
            $rentalCounted += (int) ($hand[$rentalKey] ?? 0);
        }
        $allCounted = $received + array_sum(array_map('intval', $hand));

        $security = self::securityCents($status);
        $total = (int) $status['total_cents'];

        return match ($key) {
            BookingMilestones::DEPOSIT_RECEIVED => max(0, (int) $status['deposit_cents'] - $rentalCounted),
            BookingMilestones::BALANCE_RECEIVED => max(0, $total - $security - $rentalCounted),
            default => max(0, min($security, $total - $allCounted)),
        };
    }

    /**
     * statusFor()'s answer as the renter reads it: what was ticked by hand
     * counts as received, so what is still due, whether the deposit is in,
     * whether everything is paid and whether the security deposit is in
     * follow from Finance's receipts AND the ticks. `finance_received_cents`
     * keeps the account's own figure. Never a surplus: money ticked by hand
     * is never promised back, `overpaid_cents` stays Finance's. Idempotent.
     *
     * @param array<string, mixed> $status
     * @return array<string, mixed>
     */
    public static function forRenter(array $status): array
    {
        if (($status['hand_counted'] ?? false) === true) {
            return $status;
        }
        $status['hand_counted'] = true;

        $hand = (int) ($status['hand_ticked_cents'] ?? 0);
        $received = (int) ($status['received_cents'] ?? 0);
        $ticked = is_array($status['hand_ticked'] ?? null) ? $status['hand_ticked'] : [];
        $status['finance_received_cents'] = $received;
        $status['rental_counted_cents'] = $received;
        // A step ticked for nothing — the money was already in — still
        // says the step is done: only no tick at all leaves Finance's answer.
        if ($ticked === []) {
            return $status;
        }

        $counted = $received + $hand;
        // The rental's money: a security deposit ticked by hand never
        // makes up the deposit's or the rental's threshold.
        $rentalCounted = $received;
        foreach (self::RENTAL_KEYS as $rentalKey) {
            $rentalCounted += (int) ($ticked[$rentalKey] ?? 0);
        }
        $status['received_cents'] = $counted;
        $status['rental_counted_cents'] = $rentalCounted;
        $status['remaining_cents'] = max(0, (int) ($status['remaining_cents'] ?? 0) - $hand);

        $deposit = $status['deposit_cents'] ?? null;
        $status['deposit_received'] = is_int($deposit) && $rentalCounted >= $deposit;
        $total = $status['total_cents'] ?? null;
        // The balance step is done once everything counted covers the total
        // — or the rental, when the balance was ticked by hand: what is left
        // then is the security deposit's, which its own step asks for.
        $status['fully_paid'] = is_int($total) && $total > 0 && ($counted >= $total
            || (array_key_exists(BookingMilestones::BALANCE_RECEIVED, $ticked)
                && $rentalCounted >= $total - self::securityCents($status)));

        $security = is_array($status['security_deposit'] ?? null) ? $status['security_deposit'] : null;
        $securityTicked = array_key_exists(BookingMilestones::SECURITY_DEPOSIT_RECEIVED, $ticked);
        if ($security !== null && ((is_int($total) && $counted >= $total) || $securityTicked)) {
            $security['received_cents'] = max((int) ($security['received_cents'] ?? 0), self::securityCents($status));
            $status['security_deposit'] = $security;
        }

        return $status;
    }

    /**
     * Whether what is still due is the security deposit alone because the
     * balance was ticked by hand: the journey then waits on « Caution
     * reçue », and the amount asked for says it is the security deposit's.
     * Through Finance alone the balance step waits for the whole total,
     * security deposit included, and the amount stays « solde ».
     *
     * @param array<string, mixed> $status forRenter()'s answer
     */
    public static function onlySecurityDepositDue(array $status): bool
    {
        $ticked = is_array($status['hand_ticked'] ?? null) ? $status['hand_ticked'] : [];
        $remaining = (int) ($status['remaining_cents'] ?? 0);

        return array_key_exists(BookingMilestones::BALANCE_RECEIVED, $ticked)
            && !array_key_exists(BookingMilestones::SECURITY_DEPOSIT_RECEIVED, $ticked)
            && $remaining > 0 && $remaining <= self::securityCents($status);
    }

    /**
     * The step's amount as it reads today, for a tick stored without one.
     */
    /**
     * The step's amount as it reads today, for a tick stored without one:
     * the balance is the rental less what was counted for it — Finance's
     * receipts and the deposit's tick — never less a deposit nobody paid.
     */
    private static function stepAmount(
        string $key,
        ?int $depositCents,
        ?int $totalCents,
        ?int $securityCents,
        int $rentalCountedCents
    ): int {
        $security = max(0, (int) $securityCents);
        $rental = $totalCents !== null ? $totalCents - $security : 0;

        return match ($key) {
            BookingMilestones::DEPOSIT_RECEIVED => (int) $depositCents,
            BookingMilestones::BALANCE_RECEIVED => max(0, $rental - $rentalCountedCents),
            default => $security,
        };
    }

    /**
     * The security deposit on top of the rental. Nothing once a settlement
     * is validated: the total is then what the unit keeps, the security
     * deposit's share of it included (`settled`, statusFor()).
     *
     * @param array<string, mixed> $status
     */
    private static function securityCents(array $status): int
    {
        if (($status['settled'] ?? false) === true) {
            return 0;
        }
        $security = is_array($status['security_deposit'] ?? null) ? $status['security_deposit'] : [];

        return max(0, (int) ($security['amount_cents'] ?? 0));
    }
}
