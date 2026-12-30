<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Payment;

use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Payment\HandTickedPayments;
use Modules\Rental\Payment\InvoiceBalance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one place a payment step ticked by hand is counted (issue #2216):
 * 668 € of rental, 150 € of security deposit, 250 € of deposit.
 */
class HandTickedPaymentsTest extends TestCase
{
    private const DEPOSIT = BookingMilestones::DEPOSIT_RECEIVED;
    private const BALANCE = BookingMilestones::BALANCE_RECEIVED;
    private const SECURITY = BookingMilestones::SECURITY_DEPOSIT_RECEIVED;

    /**
     * statusFor()'s shape with nothing in Finance, after ticking $keys in
     * order — each tick storing what amountWhenTicked() says.
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private static function ticked(array $keys, int $receivedCents = 0, int $depositCents = 25000): array
    {
        $ticks = [];
        $status = self::paymentStatus($ticks, $receivedCents, $depositCents);
        foreach ($keys as $key) {
            $ticks[$key] = HandTickedPayments::amountWhenTicked($key, $status);
            $status = self::paymentStatus($ticks, $receivedCents, $depositCents);
        }

        return $status;
    }

    /**
     * @param array<string, ?int> $ticks
     * @return array<string, mixed>
     */
    private static function paymentStatus(array $ticks, int $receivedCents, int $depositCents): array
    {
        $counted = HandTickedPayments::counted($ticks, $receivedCents, $depositCents, 81800, 15000);

        return [
            'available' => true,
            'tracked' => true,
            'total_cents' => 81800,
            'rental_cents' => 66800,
            'received_cents' => $receivedCents,
            'remaining_cents' => max(0, 81800 - $receivedCents),
            'overpaid_cents' => max(0, $receivedCents - 81800),
            'refunded_cents' => 0,
            'deposit_cents' => $depositCents,
            'deposit_received' => $receivedCents >= $depositCents,
            'fully_paid' => $receivedCents >= 81800,
            'hand_ticked' => $counted,
            'hand_ticked_cents' => array_sum($counted),
            'security_deposit' => ['amount_cents' => 15000, 'received_cents' => 0],
        ];
    }

    /** @return iterable<string, array{list<string>, int, bool, bool, bool}> */
    public static function combinations(): iterable
    {
        // ticks => still due, deposit in, balance step done, security deposit in
        yield 'nothing' => [[], 81800, false, false, false];
        yield 'deposit' => [[self::DEPOSIT], 56800, true, false, false];
        // « Solde reçu » is everything but the security deposit.
        yield 'balance' => [[self::BALANCE], 15000, true, true, false];
        yield 'security deposit' => [[self::SECURITY], 66800, false, false, true];
        yield 'deposit, balance' => [[self::DEPOSIT, self::BALANCE], 15000, true, true, false];
        yield 'deposit, security deposit' => [[self::DEPOSIT, self::SECURITY], 41800, true, false, true];
        yield 'balance, security deposit' => [[self::BALANCE, self::SECURITY], 0, true, true, true];
        yield 'security deposit, then balance' => [[self::SECURITY, self::BALANCE], 0, true, true, true];
        yield 'everything' => [[self::DEPOSIT, self::BALANCE, self::SECURITY], 0, true, true, true];
    }

    /** @param list<string> $keys */
    #[DataProvider('combinations')]
    public function testEveryCombinationOfTicksAgreesOnWhatIsDue(
        array $keys,
        int $due,
        bool $depositIn,
        bool $balanceDone,
        bool $securityIn
    ): void {
        $renter = HandTickedPayments::forRenter(self::ticked($keys));

        $this->assertSame($due, $renter['remaining_cents']);
        $this->assertSame($depositIn, $renter['deposit_received']);
        $this->assertSame($balanceDone, $renter['fully_paid']);
        $this->assertSame($securityIn, $renter['security_deposit']['received_cents'] === 15000);
        // Finance's own figure is kept, and nothing ticked is ever a surplus.
        $this->assertSame(0, $renter['finance_received_cents']);
        $this->assertSame(0, $renter['overpaid_cents']);

        $invoice = InvoiceBalance::of(self::ticked($keys), null);
        $this->assertSame($due, $invoice->dueCents);
        $this->assertSame($due === 0, $invoice->hasNothingToPay());
        // On its own line, so that the invoice adds up.
        $this->assertSame(81800 - $due, $invoice->handCents);
    }

    public function testOnlyTheSecurityDepositIsDueOnceTheBalanceWasTicked(): void
    {
        $renter = HandTickedPayments::forRenter(self::ticked([self::DEPOSIT, self::BALANCE]));
        $this->assertTrue(HandTickedPayments::onlySecurityDepositDue($renter));

        // Paid by transfer, the balance step still waits for the whole total.
        $byTransfer = HandTickedPayments::forRenter(self::paymentStatus([], 66800, 25000));
        $this->assertSame(15000, $byTransfer['remaining_cents']);
        $this->assertFalse(HandTickedPayments::onlySecurityDepositDue($byTransfer));
    }

    public function testATickKeepsItsAmountWhenTheDepositRises(): void
    {
        // Ticked at 250 €, then a modification takes the deposit to 300 €.
        $ticks = [self::DEPOSIT => HandTickedPayments::amountWhenTicked(self::DEPOSIT, self::ticked([]))];
        $renter = HandTickedPayments::forRenter(self::paymentStatus($ticks, 0, 30000));

        $this->assertSame(25000, $renter['hand_ticked'][self::DEPOSIT]);
        $this->assertFalse($renter['deposit_received']);
        $this->assertSame(56800, $renter['remaining_cents']);
    }

    public function testATickWithoutAnAmountCountsTheStepAsItReadsToday(): void
    {
        $counted = HandTickedPayments::counted(
            [self::DEPOSIT => null, self::BALANCE => null, self::SECURITY => null],
            0,
            25000,
            81800,
            15000
        );

        $this->assertSame([self::DEPOSIT => 25000, self::BALANCE => 41800, self::SECURITY => 15000], $counted);
    }

    public function testFinanceHoldingExactlyTheDepositIsTheTickedMoney(): void
    {
        $this->assertSame(
            [self::DEPOSIT => 0],
            HandTickedPayments::counted([self::DEPOSIT => 25000], 25000, 25000, 81800, 15000)
        );
        // Anything else adds up.
        $this->assertSame(
            [self::DEPOSIT => 25000],
            HandTickedPayments::counted([self::DEPOSIT => 25000], 56800, 25000, 81800, 15000)
        );
    }

    public function testAStepNothingMeasuresStoresNoAmount(): void
    {
        $this->assertNull(HandTickedPayments::amountWhenTicked(BookingMilestones::CONTRACT_SENT, self::ticked([])));
        $this->assertNull(HandTickedPayments::amountWhenTicked(self::DEPOSIT, ['total_cents' => 81800]));
        $this->assertNull(HandTickedPayments::amountWhenTicked(self::BALANCE, ['total_cents' => null]));
    }

    public function testForRenterIsIdempotent(): void
    {
        $once = HandTickedPayments::forRenter(self::ticked([self::DEPOSIT]));

        $this->assertSame($once, HandTickedPayments::forRenter($once));
    }

    // ── Review of PR #2258 ─────────────────────────────────────────────

    public function testATickMeasuresWhatIsDueNetOfRefunds(): void
    {
        $status = [
            'total_cents' => 70000,
            'received_cents' => 60000,
            'refunded_cents' => 10000,
            'deposit_cents' => 20000,
            'hand_ticked' => [],
            'security_deposit' => null,
        ];

        $this->assertSame(20000, HandTickedPayments::amountWhenTicked(BookingMilestones::BALANCE_RECEIVED, $status));
    }

    public function testASettledTotalHasNoSecurityDepositOnTop(): void
    {
        $status = [
            'total_cents' => 70000,
            'received_cents' => 60000,
            'refunded_cents' => 0,
            'deposit_cents' => 20000,
            'hand_ticked' => [],
            'settled' => true,
            'security_deposit' => ['amount_cents' => 20000, 'received_cents' => 20000],
        ];

        $this->assertSame(10000, HandTickedPayments::amountWhenTicked(BookingMilestones::BALANCE_RECEIVED, $status));
    }

    public function testASecurityDepositTickedNeverPaysTheDeposit(): void
    {
        $sec = BookingMilestones::SECURITY_DEPOSIT_RECEIVED;
        $renter = HandTickedPayments::forRenter(self::paymentStatus([$sec => 15000], 10000, 25000));

        $this->assertFalse($renter['deposit_received']);
        $this->assertSame(10000, $renter['rental_counted_cents']);
        $this->assertSame(56800, $renter['remaining_cents']);
    }

    public function testAStepTickedForNothingIsStillDone(): void
    {
        $bal = BookingMilestones::BALANCE_RECEIVED;
        $status = self::paymentStatus([$bal => 0], 66800, 25000);
        $this->assertSame(0, $status['hand_ticked_cents']);

        $renter = HandTickedPayments::forRenter($status);

        $this->assertTrue($renter['fully_paid'], 'only the security deposit is left, which its own step asks');
        $this->assertTrue(HandTickedPayments::onlySecurityDepositDue($renter));
    }

    public function testALegacyBalanceTickNeverDeductsADepositNobodyPaid(): void
    {
        $bal = BookingMilestones::BALANCE_RECEIVED;
        $dep = BookingMilestones::DEPOSIT_RECEIVED;

        $this->assertSame([$bal => 66800], HandTickedPayments::counted([$bal => null], 0, 25000, 81800, 15000));
        $this->assertSame(
            [$dep => 25000, $bal => 41800],
            HandTickedPayments::counted([$dep => null, $bal => null], 0, 25000, 81800, 15000)
        );
        $this->assertSame([$bal => 41800], HandTickedPayments::counted([$bal => null], 25000, 25000, 81800, 15000));
    }

    public function testThePaidRentalIsComparedWithTheRentalAlone(): void
    {
        $bal = BookingMilestones::BALANCE_RECEIVED;
        $sec = BookingMilestones::SECURITY_DEPOSIT_RECEIVED;
        // Both ticked at 818 €, then the price rose by 100 €.
        $status = [
            'total_cents' => 91800,
            'received_cents' => 0,
            'remaining_cents' => 91800,
            'deposit_cents' => 25000,
            'hand_ticked' => [$bal => 66800, $sec => 15000],
            'hand_ticked_cents' => 81800,
            'security_deposit' => ['amount_cents' => 15000, 'received_cents' => 0],
        ];

        $renter = HandTickedPayments::forRenter($status);

        $this->assertSame(10000, $renter['remaining_cents']);
        $this->assertFalse($renter['fully_paid']);
    }
}
