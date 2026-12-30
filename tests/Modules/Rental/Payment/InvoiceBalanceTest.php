<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Payment;

use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Booking\RenterNextStep;
use Modules\Rental\Payment\InvoiceBalance;
use Modules\Rental\Stay\Settlement;
use PHPUnit\Framework\TestCase;

/** What an invoice concludes on, and what the e-mail then asks (issue #2140). */
class InvoiceBalanceTest extends TestCase
{
    public function testFinanceDecidesWhenItFollowsTheBooking(): void
    {
        $balance = InvoiceBalance::of(
            $this->tracked(['remaining_cents' => 0, 'received_cents' => 90000, 'refunded_cents' => 10000,
                'overpaid_cents' => 20000]),
            $this->settlement(5000),
            ['announced_overpaid_cents' => 15000]
        );

        $this->assertSame(0, $balance->dueCents);
        $this->assertSame(80000, $balance->receivedCents);
        $this->assertSame(20000, $balance->overpaidCents);
        $this->assertSame(15000, $balance->announcedCents);
        $this->assertStringStartsWith(
            'Rien à payer : le bailleur vous remboursera',
            RenterNextStep::payInvoice($balance)->sentence
        );
    }

    public function testAnUnvouchedSurplusIsNeverAnnouncedBack(): void
    {
        $status = $this->tracked(['remaining_cents' => 0, 'received_cents' => 56000, 'overpaid_cents' => 20000]);

        foreach ([['announced_overpaid_cents' => 0], null] as $instructions) {
            $balance = InvoiceBalance::of($status, null, $instructions);

            $this->assertSame(0, $balance->announcedCents);
            $this->assertSame(
                'Rien à faire de votre côté : rien ne reste à payer.',
                RenterNextStep::payInvoice($balance)->sentence
            );
        }
    }

    public function testMoneyReceivedStaysReceivedOncePaymentsAreSwitchedOff(): void
    {
        $status = ['enabled' => false] + $this->tracked(['remaining_cents' => 0, 'received_cents' => 36000]);

        $this->assertTrue(InvoiceBalance::of($status, $this->settlement(36000))->hasNothingToPay());
    }

    public function testAnUnreadableReceivableIsNotAPaidOne(): void
    {
        $balance = InvoiceBalance::of(
            ['total_cents' => 0, 'remaining_cents' => 0, 'rental_cents' => 36000,
                'security_deposit' => ['amount_cents' => 50000]],
            null
        );

        $this->assertSame(86000, $balance->dueCents);
    }

    public function testAnUnpricedBookingIsNotAPaidOne(): void
    {
        $balance = InvoiceBalance::of(['total_cents' => null, 'remaining_cents' => 0, 'rental_cents' => null], null);

        $this->assertNull($balance->dueCents);
    }

    public function testAnUntrackedSettlementNeverSaysZeroWasReceived(): void
    {
        $this->assertNull(InvoiceBalance::of(['rental_cents' => 36000], $this->settlement(36000))->receivedCents);
    }

    public function testWithoutFinanceTheValidatedSettlementDecides(): void
    {
        $balance = InvoiceBalance::of(['available' => false], $this->settlement(-4000));

        $this->assertSame(0, $balance->dueCents);
        $this->assertSame(4000, $balance->announcedCents);
        $this->assertFalse(RenterNextStep::payInvoice($balance)->isPayment);
    }

    public function testWithNothingPaidAndNoSettlementItIsStillAsked(): void
    {
        $balance = InvoiceBalance::of(['total_cents' => 36000], null);

        $this->assertSame(36000, $balance->dueCents);
        $this->assertNull($balance->receivedCents);
        $this->assertStringStartsWith('À vous : réglez la facture', RenterNextStep::payInvoice($balance)->sentence);
    }

    public function testAnUnknownAmountNeverSaysNothingIsOwed(): void
    {
        $balance = InvoiceBalance::of([], null);

        $this->assertFalse($balance->hasNothingToPay());
        $this->assertTrue(RenterNextStep::payInvoice($balance)->isPayment);
    }

    public function testEverythingReceivedSaysThereIsNothingToDo(): void
    {
        $balance = InvoiceBalance::of($this->tracked(['remaining_cents' => 0, 'received_cents' => 36000]), null);

        $this->assertSame(
            'Rien à faire de votre côté : rien ne reste à payer.',
            RenterNextStep::payInvoice($balance)->sentence
        );
    }

    /**
     * @param array<string, int> $figures
     * @return array<string, mixed>
     */
    private function tracked(array $figures): array
    {
        return ['tracked' => true, 'available' => true, 'enabled' => true] + $figures;
    }

    private function settlement(int $balanceCents): Settlement
    {
        return new Settlement(
            id: 1,
            bookingId: 9,
            version: 1,
            finalPersons: 20,
            lines: [],
            totalCents: 36000,
            alreadyPaidCents: 36000 - $balanceCents,
            balanceCents: $balanceCents,
            securityDepositWithheldCents: 0,
            securityDepositReturnCents: 0,
            isValidated: true,
            validatedAt: new \DateTimeImmutable('2027-07-20 10:00:00'),
            validatedByMemberId: 1,
            createdByMemberId: 1,
            createdAt: new \DateTimeImmutable('2027-07-20 09:00:00'),
            recordedKeptCents: 36000
        );
    }
    public function testMoneyTickedByHandHasItsOwnSentenceAndIsDeducted(): void
    {
        $status = [
            'tracked' => true,
            'available' => true,
            'total_cents' => 81800,
            'received_cents' => 10000,
            'remaining_cents' => 71800,
            'refunded_cents' => 0,
            'hand_ticked' => [BookingMilestones::SECURITY_DEPOSIT_RECEIVED => 15000],
            'hand_ticked_cents' => 15000,
        ];
        $balance = InvoiceBalance::of($status, null);

        // 818 = 100 by transfer + 150 by hand + 568 still due.
        $this->assertSame(56800, $balance->dueCents);
        $this->assertSame(10000, $balance->receivedCents);
        $this->assertSame(15000, $balance->handCents);
        $this->assertSame(
            'Déjà reçu par virement : 100,00 €. Reçu hors virement : 150,00 €.',
            $balance->receivedSentence()
        );

        $byHandOnly = InvoiceBalance::of(['received_cents' => 0, 'hand_ticked_cents' => 15000] + $status, null);
        $this->assertSame('Reçu hors virement : 150,00 €.', $byHandOnly->receivedSentence());
    }

    /**
     * Untracked, a settlement never counts the rental's ticks (#2216,
     * review): deducted once here; the security deposit's cash is not,
     * the settlement returns it on its own.
     */
    public function testAnUntrackedSettlementDeductsTheRentalTicksOnce(): void
    {
        $status = [
            'tracked' => false,
            'hand_ticked' => [
                BookingMilestones::DEPOSIT_RECEIVED => 10000,
                BookingMilestones::BALANCE_RECEIVED => 20000,
                BookingMilestones::SECURITY_DEPOSIT_RECEIVED => 15000,
            ],
            'hand_ticked_cents' => 45000,
        ];
        $settlement = new Settlement(
            id: 1,
            bookingId: 9,
            version: 1,
            finalPersons: 20,
            lines: [],
            totalCents: 36000,
            alreadyPaidCents: 0,
            balanceCents: 36000,
            securityDepositWithheldCents: 0,
            securityDepositReturnCents: 0,
            isValidated: true,
            validatedAt: new \DateTimeImmutable('2027-07-20 10:00:00'),
            validatedByMemberId: 1,
            createdByMemberId: 1,
            createdAt: new \DateTimeImmutable('2027-07-20 09:00:00'),
            recordedKeptCents: 36000
        );

        $balance = InvoiceBalance::of($status, $settlement);

        $this->assertSame(6000, $balance->dueCents);
        $this->assertSame(30000, $balance->handCents);
        $this->assertSame('Reçu hors virement : 300,00 €.', $balance->receivedSentence());
    }

    public function testWithoutATickTheReceivedSentenceIsUnchanged(): void
    {
        $balance = InvoiceBalance::of([
            'tracked' => true,
            'available' => true,
            'received_cents' => 15000,
            'remaining_cents' => 0,
        ], null);

        $this->assertSame('Déjà reçu : 150,00 €.', $balance->receivedSentence());
        $this->assertNull(InvoiceBalance::of(['rental_cents' => 50000], null)->receivedSentence());
    }

    public function testUntrackedTheTicksAreDeductedFromTheAgreedTotal(): void
    {
        $balance = InvoiceBalance::of(['total_cents' => 81800, 'hand_ticked_cents' => 81800], null);

        $this->assertTrue($balance->hasNothingToPay());
        $this->assertSame('Reçu hors virement : 818,00 €.', $balance->receivedSentence());
    }
}
