<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Stay;

use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Pricing\PriceLine;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Pricing\PricingRequest;
use Modules\Rental\Pricing\PricingSettings;
use Modules\Rental\Pricing\QuoteEditor;
use Modules\Rental\Pricing\RentalFee;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Stay\Incident;
use Modules\Rental\Stay\IncidentDecision;
use Modules\Rental\Stay\MeterConsumption;
use Modules\Rental\Stay\MeterKind;
use Modules\Rental\Stay\MeterReading;
use Modules\Rental\Stay\ReadingPhase;
use Modules\Rental\Stay\RentalMeter;
use Modules\Rental\Stay\SettlementCalculator;
use Modules\Rental\Stay\SettlementLine;
use PHPUnit\Framework\TestCase;

/**
 * What a stay comes to once it has happened (§6.21).
 *
 * Two rules dominate this file. The settlement **never modifies the agreed
 * price** — it takes it as an input and returns new lines, so there is no
 * path by which it could write back. And **nothing decides anything about a
 * damage**: an incident enters the total only if a human already decided it
 * should.
 */
class SettlementCalculatorTest extends TestCase
{
    private SettlementCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new SettlementCalculator();
    }

    public function testAPerPersonLineIsRescaledAgainstItsOwnQuantityNotTheBillableMinimum(): void
    {
        // A per-person fee is billed on the head count the renter ANNOUNCED;
        // `$quote->persons` is that count already raised to the billable
        // minimum. Dividing by the raised one cut a 20,00 € tax to 16,00 €
        // — and captioned it "20 participants au lieu de 25" — when nobody
        // had dropped out at all.
        $agreed = new PriceQuote(
            lines: [
                new PriceLine('25 pers. (minimum) × 3 nuits', 75, 800, 60000, PriceLine::RULE_BASE),
                new PriceLine('Taxe de séjour', 20, 100, 2000, PriceLine::RULE_FEE_PER_PERSON),
            ],
            totalCents: 62000,
            nights: 3,
            persons: 25,
            quantity: 75,
            billingUnit: BillingUnit::PER_PERSON_NIGHT
        );

        $settlement = $this->calculator->compute($agreed, 20, [], [], [], 0, null);

        $tax = $this->lineLabelled($settlement, 'Taxe de séjour');
        $this->assertSame(2000, $tax->amountCents, 'Exactly the announced head count: nothing to re-scale.');
        $this->assertSame(SettlementLine::ORIGIN_AGREED, $tax->origin);
        $this->assertNull($tax->detail, 'No "au lieu de" note when nothing changed.');
    }

    public function testAPerPersonLineIsRescaledWhenTheHeadCountActuallyChanges(): void
    {
        $agreed = new PriceQuote(
            lines: [
                new PriceLine('25 pers. (minimum) × 3 nuits', 75, 800, 60000, PriceLine::RULE_BASE),
                new PriceLine('Taxe de séjour', 20, 100, 2000, PriceLine::RULE_FEE_PER_PERSON),
            ],
            totalCents: 62000,
            nights: 3,
            persons: 25,
            quantity: 75,
            billingUnit: BillingUnit::PER_PERSON_NIGHT
        );

        $settlement = $this->calculator->compute($agreed, 28, [], [], [], 0, null);

        $tax = $this->lineLabelled($settlement, 'Taxe de séjour');
        $this->assertSame(2800, $tax->amountCents, '28 people at 1,00 € each.');
        $this->assertSame('28 participants au lieu de 20', $tax->detail);
    }

    /**
     * The one settlement line carrying $label, so a test can assert on the
     * amount without depending on where the calculator put it.
     *
     * @param array{lines: SettlementLine[], total_cents: int, balance_cents: int, security_deposit_withheld_cents: int, security_deposit_return_cents: int} $settlement
     */
    private function lineLabelled(array $settlement, string $label): SettlementLine
    {
        foreach ($settlement['lines'] as $line) {
            if ($line->label === $label) {
                return $line;
            }
        }

        $this->fail('No settlement line labelled ' . $label . '.');
    }

    /**
     * A 3-night stay for 40 people: 360,00 € for the hall plus a 1,00 €
     * per-person tourist tax.
     */
    private function agreedQuote(int $persons = 40): PriceQuote
    {
        return new PriceQuote(
            lines: [
                new PriceLine('3 nuits', 3, 12000, 36000, PriceLine::RULE_BASE),
                new PriceLine('Taxe de séjour', $persons, 100, $persons * 100, PriceLine::RULE_FEE_PER_PERSON),
            ],
            totalCents: 36000 + $persons * 100,
            nights: 3,
            persons: $persons,
            quantity: 3,
            billingUnit: BillingUnit::PER_NIGHT
        );
    }

    private function consumption(int $amountCents = 8563): MeterConsumption
    {
        return MeterConsumption::of(
            new RentalMeter(1, 1, 'Électricité', MeterKind::ELECTRICITY, 'kWh', 7),
            new MeterReading(1, 1, 1, ReadingPhase::ARRIVAL, 1000000, new \DateTimeImmutable(), null, null, null),
            new MeterReading(2, 1, 1, ReadingPhase::DEPARTURE, 1342500, new \DateTimeImmutable(), null, null, null),
            new RentalFee(7, 'Électricité', RentalFee::NATURE_METER, (int) round($amountCents / 342.5), 'kWh')
        );
    }

    private function incident(
        IncidentDecision $decision,
        int $proposed = 5000,
        ?int $decided = null
    ): Incident {
        return new Incident(
            1,
            1,
            'Vitre cassée dans le réfectoire',
            $proposed,
            $decision,
            $decided,
            $decision === IncidentDecision::PENDING ? null : new \DateTimeImmutable(),
            null,
            null,
            new \DateTimeImmutable()
        );
    }

    // ── The agreed price is carried, never rewritten ────────────────────

    public function testWithNothingToAddTheSettlementIsTheAgreedPrice(): void
    {
        $result = $this->calculator->compute($this->agreedQuote(), null, [], [], [], 0, null);

        $this->assertSame(40000, $result['total_cents']);
        $this->assertCount(2, $result['lines']);
    }

    public function testTheAgreedQuoteObjectIsNotMutated(): void
    {
        // Structural, not incidental: the calculator returns new lines and
        // has no reference through which it could write back.
        $agreed = $this->agreedQuote();
        $before = $agreed->totalCents;

        $this->calculator->compute($agreed, 28, [$this->consumption()], [$this->incident(IncidentDecision::CHARGE)], [], 0, null);

        $this->assertSame($before, $agreed->totalCents);
        $this->assertSame(40, $agreed->persons);
    }

    // ── The final head count (§6.21) ────────────────────────────────────

    public function testAPerPersonLineIsRescaledToWhoActuallyTurnedUp(): void
    {
        // Announced 40, came 28: the tax follows, the hall does not.
        $result = $this->calculator->compute($this->agreedQuote(40), 28, [], [], [], 0, null);

        $lines = $result['lines'];
        $this->assertSame(36000, $lines[0]->amountCents);
        $this->assertSame(2800, $lines[1]->amountCents);
        $this->assertSame(SettlementLine::ORIGIN_PER_PERSON, $lines[1]->origin);
        $this->assertStringContainsString('28 participants', (string) $lines[1]->detail);
        $this->assertSame(38800, $result['total_cents']);
    }

    public function testMorePeopleThanAnnouncedRaisesThePerPersonLine(): void
    {
        $result = $this->calculator->compute($this->agreedQuote(40), 45, [], [], [], 0, null);

        $this->assertSame(4500, $result['lines'][1]->amountCents);
    }

    public function testWithNoFinalCountTheAgreedLinesAreCarriedAsTheyAre(): void
    {
        $result = $this->calculator->compute($this->agreedQuote(40), null, [], [], [], 0, null);

        $this->assertSame(4000, $result['lines'][1]->amountCents);
        $this->assertSame(SettlementLine::ORIGIN_AGREED, $result['lines'][1]->origin);
    }

    public function testAHandEditedLineIsNeverRescaledBehindTheManagersBack(): void
    {
        // Same rule as §6.12's re-quoting: a manager who typed an amount has
        // already decided what it is.
        $agreed = new PriceQuote(
            lines: [new PriceLine('Taxe négociée', 40, null, 3000, PriceLine::RULE_FEE_PER_PERSON, isManual: true)],
            totalCents: 3000,
            nights: 3,
            persons: 40,
            quantity: 3,
            billingUnit: BillingUnit::PER_NIGHT
        );

        $result = $this->calculator->compute($agreed, 10, [], [], [], 0, null);

        $this->assertSame(3000, $result['lines'][0]->amountCents);
    }

    public function testAQuoteWithNoHeadCountCannotBeRescaledAndIsCarriedAcross(): void
    {
        $agreed = new PriceQuote(
            lines: [new PriceLine('Taxe', 0, 100, 0, PriceLine::RULE_FEE_PER_PERSON)],
            totalCents: 0,
            nights: 3,
            persons: 0,
            quantity: 3,
            billingUnit: BillingUnit::PER_NIGHT
        );

        $result = $this->calculator->compute($agreed, 28, [], [], [], 0, null);

        $this->assertSame(0, $result['lines'][0]->amountCents);
    }

    // ── Meters (§6.22) ──────────────────────────────────────────────────

    public function testARealReadingBecomesItsOwnLine(): void
    {
        $result = $this->calculator->compute($this->agreedQuote(), null, [$this->consumption()], [], [], 0, null);

        $meterLines = array_values(array_filter(
            $result['lines'],
            static fn(SettlementLine $l) => $l->origin === SettlementLine::ORIGIN_METER
        ));
        $this->assertCount(1, $meterLines);
        $this->assertStringContainsString('342,500 kWh', (string) $meterLines[0]->detail);
    }

    public function testAnInformationalQuoteLineIsNotCarriedAcross(): void
    {
        // A meter fee was never in the quote's total; carrying its zero
        // across would put the same thing on the settlement twice.
        $agreed = new PriceQuote(
            lines: [
                new PriceLine('3 nuits', 3, 12000, 36000, PriceLine::RULE_BASE),
                new PriceLine('Électricité', 1, 25, 0, PriceLine::RULE_FEE_METER, isInformational: true),
            ],
            totalCents: 36000,
            nights: 3,
            persons: 40,
            quantity: 3,
            billingUnit: BillingUnit::PER_NIGHT
        );

        $result = $this->calculator->compute($agreed, null, [$this->consumption()], [], [], 0, null);

        $labels = array_map(static fn(SettlementLine $l) => $l->label, $result['lines']);
        $this->assertSame(['3 nuits', 'Électricité'], $labels);
        $this->assertSame(SettlementLine::ORIGIN_METER, $result['lines'][1]->origin);
    }

    public function testAnUnusableReadingContributesNothing(): void
    {
        // Billing a guess is worse than billing nothing.
        $backwards = MeterConsumption::of(
            new RentalMeter(1, 1, 'Électricité', MeterKind::ELECTRICITY, 'kWh', 7),
            new MeterReading(1, 1, 1, ReadingPhase::ARRIVAL, 1342500, new \DateTimeImmutable(), null, null, null),
            new MeterReading(2, 1, 1, ReadingPhase::DEPARTURE, 1000000, new \DateTimeImmutable(), null, null, null),
            new RentalFee(7, 'Électricité', RentalFee::NATURE_METER, 25, 'kWh')
        );

        $result = $this->calculator->compute($this->agreedQuote(), null, [$backwards], [], [], 0, null);

        $this->assertSame(40000, $result['total_cents']);
    }

    // ── Incidents: the decision stays human (§6.23) ─────────────────────

    public function testAPendingIncidentIsNeverCharged(): void
    {
        $result = $this->calculator->compute(
            $this->agreedQuote(),
            null,
            [],
            [$this->incident(IncidentDecision::PENDING)],
            [],
            0,
            50000
        );

        $this->assertSame(40000, $result['total_cents']);
        $this->assertSame(0, $result['security_deposit_withheld_cents']);
    }

    public function testAWaivedIncidentIsNeverCharged(): void
    {
        $result = $this->calculator->compute(
            $this->agreedQuote(),
            null,
            [],
            [$this->incident(IncidentDecision::WAIVE)],
            [],
            0,
            50000
        );

        $this->assertSame(40000, $result['total_cents']);
        $this->assertSame(50000, $result['security_deposit_return_cents']);
    }

    public function testAChargedIncidentEntersTheTotalAndNotTheDeposit(): void
    {
        $result = $this->calculator->compute(
            $this->agreedQuote(),
            null,
            [],
            [$this->incident(IncidentDecision::CHARGE)],
            [],
            0,
            50000
        );

        $this->assertSame(45000, $result['total_cents']);
        $this->assertSame(0, $result['security_deposit_withheld_cents']);
        $this->assertSame(50000, $result['security_deposit_return_cents']);
    }

    public function testADecidedAmountOverridesTheProposedOne(): void
    {
        $result = $this->calculator->compute(
            $this->agreedQuote(),
            null,
            [],
            [$this->incident(IncidentDecision::CHARGE, 5000, 3000)],
            [],
            0,
            null
        );

        $this->assertSame(43000, $result['total_cents']);
    }

    public function testPickingADecisionWithoutRetypingTheFigureMeansTheProposedOne(): void
    {
        // Making a manager type it twice is how the two end up different.
        $result = $this->calculator->compute(
            $this->agreedQuote(),
            null,
            [],
            [$this->incident(IncidentDecision::CHARGE, 5000, null)],
            [],
            0,
            null
        );

        $this->assertSame(45000, $result['total_cents']);
    }

    public function testADamageDearerThanTheDepositIsChargedInFullNeverCapped(): void
    {
        // 380 € rental and a 150 € deposit, all paid on one receivable
        // (530 €), then 800 € of damage charged (#980). The retired
        // « withhold » stopped at the deposit and the other 650 € vanished;
        // a charge keeps all of it: the deposit covers 150 € and 650 € are
        // still due.
        $result = $this->calculator->compute(
            $this->agreedQuote(20),
            null,
            [],
            [$this->incident(IncidentDecision::CHARGE, 80000)],
            [],
            53000,
            15000,
            true
        );

        $this->assertSame(118000, $result['total_cents']);
        $this->assertSame(118000, $result['kept_cents']);
        $this->assertSame(65000, $result['balance_cents']);
        $this->assertSame(15000, $result['security_deposit_withheld_cents']);
        $this->assertSame(0, $result['security_deposit_return_cents']);
    }

    public function testWithNoSecurityDepositNothingCanBeWithheld(): void
    {
        foreach ([false, true] as $onReceivable) {
            $result = $this->calculator->compute(
                $this->agreedQuote(),
                null,
                [],
                [$this->incident(IncidentDecision::CHARGE)],
                [],
                0,
                null,
                $onReceivable
            );

            $this->assertSame(0, $result['security_deposit_withheld_cents']);
            $this->assertSame(0, $result['security_deposit_return_cents']);
        }
    }

    public function testTheDepositsShareComesFromTheMoneyTheRefundFirstOutOfTheDeposit(): void
    {
        // withheld = D − min(D, max(0, received − kept)) (chantier §2.3).
        $share = static fn(?int $deposit, int $received, int $kept): array
            => SettlementCalculator::securityDepositAtSettlement($deposit, $received, $kept);

        // Everything paid, nothing charged: the whole deposit goes back.
        $this->assertSame(['withheld_cents' => 0, 'return_cents' => 15000], $share(15000, 53000, 38000));
        // 30 € charged: 120 € go back, all of them deposit.
        $this->assertSame(['withheld_cents' => 3000, 'return_cents' => 12000], $share(15000, 53000, 41000));
        // Overpaid rent on top: what goes back beyond the deposit is not
        // the deposit, which goes back whole.
        $this->assertSame(['withheld_cents' => 0, 'return_cents' => 15000], $share(15000, 60000, 38000));
        // A damage dearer than the deposit: all of it kept, nothing back.
        $this->assertSame(['withheld_cents' => 15000, 'return_cents' => 0], $share(15000, 53000, 118000));
        // No deposit at all, or a negative figure: nothing to share.
        $this->assertSame(['withheld_cents' => 0, 'return_cents' => 0], $share(null, 53000, 38000));
        $this->assertSame(['withheld_cents' => 0, 'return_cents' => 0], $share(-500, 53000, 38000));
    }

    public function testNoDamageAtAllReturnsTheWholeDeposit(): void
    {
        $result = $this->calculator->compute($this->agreedQuote(), null, [], [], [], 0, 50000);

        $this->assertSame(0, $result['security_deposit_withheld_cents']);
        $this->assertSame(50000, $result['security_deposit_return_cents']);
    }

    // ── The balance ─────────────────────────────────────────────────────

    public function testTheBalanceIsWhatIsStillOwed(): void
    {
        $result = $this->calculator->compute($this->agreedQuote(), null, [], [], [], 10000, null);

        $this->assertSame(30000, $result['balance_cents']);
    }

    public function testAnOverpaymentComesOutNegativeRatherThanFlooredAtZero(): void
    {
        // Flooring it is how a refund nobody knows about happens.
        $result = $this->calculator->compute($this->agreedQuote(), 10, [], [], [], 50000, null);

        $this->assertSame(37000, $result['total_cents']);
        $this->assertSame(-13000, $result['balance_cents']);
    }

    // ── Manual lines ────────────────────────────────────────────────────

    public function testAManualLineIsAddedAsTyped(): void
    {
        $result = $this->calculator->compute(
            $this->agreedQuote(),
            null,
            [],
            [],
            [new SettlementLine('Geste commercial', -2000, SettlementLine::ORIGIN_MANUAL)],
            0,
            null
        );

        $this->assertSame(38000, $result['total_cents']);
    }

    public function testEverythingAtOnce(): void
    {
        // 360,00 hall + 28 × 1,00 tax + 85,63 electricity + 50,00 and
        // 30,00 charged damage, minus 200,00 already paid. No receivable:
        // the 500,00 deposit is held by hand and goes back whole, the
        // damage being on the balance already.
        $result = $this->calculator->compute(
            $this->agreedQuote(40),
            28,
            [$this->consumption()],
            [
                $this->incident(IncidentDecision::CHARGE, 5000),
                $this->incident(IncidentDecision::CHARGE, 3000),
                $this->incident(IncidentDecision::PENDING, 99999),
            ],
            [new SettlementLine('Geste commercial', -1000, SettlementLine::ORIGIN_MANUAL)],
            20000,
            50000
        );

        $this->assertSame(36000 + 2800 + 8563 + 5000 + 3000 - 1000, $result['total_cents']);
        $this->assertSame($result['total_cents'] - 20000, $result['balance_cents']);
        $this->assertSame(0, $result['security_deposit_withheld_cents']);
        $this->assertSame(50000, $result['security_deposit_return_cents']);
    }

    // ── One receivable, rental and security deposit (issue #927) ────────

    public function testWithASingleReceivableTheBalanceIsMeasuredAgainstTheKeptAmount(): void
    {
        // 380 € rental (3 nights + 20,00 € tax) and a 150 € deposit, all paid
        // on one receivable: 530 € in. 30 € of damage charged, so the unit
        // keeps 410 € and owes 120 € back, out of the deposit.
        $result = $this->calculator->compute(
            $this->agreedQuote(20),
            null,
            [],
            [$this->incident(IncidentDecision::CHARGE, 3000)],
            [],
            53000,
            15000,
            true
        );

        $this->assertSame(41000, $result['total_cents']);
        $this->assertSame(41000, $result['kept_cents']);
        $this->assertSame(-12000, $result['balance_cents']);
        $this->assertSame(3000, $result['security_deposit_withheld_cents']);
        $this->assertSame(12000, $result['security_deposit_return_cents']);
        // The same 120 € — the screen must not add one to the other.
        $this->assertTrue($result['paid_includes_security_deposit']);
    }

    public function testWithASingleReceivableAndNoWithholdingTheWholeDepositIsOwedBack(): void
    {
        $result = $this->calculator->compute($this->agreedQuote(20), null, [], [], [], 53000, 15000, true);

        $this->assertSame(38000, $result['kept_cents']);
        $this->assertSame(-15000, $result['balance_cents']);
    }

    public function testAGoodwillGestureLowersWhatIsKeptNeverTheAgreedPrice(): void
    {
        $agreed = $this->agreedQuote(20);
        $gesture = SettlementLine::gesture(null, 5000);
        $this->assertNotNull($gesture);

        $result = $this->calculator->compute($agreed, null, [], [], [$gesture], 53000, 15000, true);

        $this->assertSame(33000, $result['kept_cents']);
        $this->assertSame(-20000, $result['balance_cents']);
        $this->assertSame(38000, $agreed->totalCents);
        $this->assertSame('Geste commercial', $result['lines'][2]->label);
        $this->assertSame(SettlementLine::ORIGIN_GESTURE, $result['lines'][2]->origin);
    }

    public function testAGestureLargerThanTheStayIsCappedAtTheTotal(): void
    {
        // A 500 € gesture on a 380 € stay cannot make the unit owe more than
        // everything back: the total stops at 0, and what the screen shows
        // is what the receivable is brought to.
        $gesture = SettlementLine::gesture(null, 50000);
        $this->assertNotNull($gesture);

        $result = $this->calculator->compute($this->agreedQuote(20), null, [], [], [$gesture], 53000, 15000, true);

        $this->assertSame(0, $result['total_cents']);
        $this->assertSame(0, $result['kept_cents']);
        $this->assertSame(-53000, $result['balance_cents']);
        $this->assertSame(-38000, $result['lines'][2]->amountCents);
    }

    public function testAGestureOnAStayAlreadyAtNothingLeavesNoLine(): void
    {
        $gesture = SettlementLine::gesture(null, 5000);
        $this->assertNotNull($gesture);

        $result = $this->calculator->compute(null, null, [], [], [$gesture], 0, null);

        $this->assertSame([], $result['lines']);
        $this->assertSame(0, $result['total_cents']);
    }

    public function testAGestureIsAlwaysADiscountAndNoneWithoutAnAmount(): void
    {
        $this->assertSame(-2500, SettlementLine::gesture('Remise fidélité', 2500)?->amountCents);
        $this->assertSame(-2500, SettlementLine::gesture('Remise fidélité', -2500)?->amountCents);
        $this->assertSame('Remise fidélité', SettlementLine::gesture('  Remise fidélité ', 2500)?->label);
        $this->assertSame('Geste commercial', SettlementLine::gesture('   ', 2500)?->label);
        $this->assertNull(SettlementLine::gesture('Remise', 0));
        $this->assertNull(SettlementLine::gesture('Remise', null));
    }

    public function testWithoutAReceivableTheDepositStaysBesideTheBalance(): void
    {
        // No Finance: the deposit is held by hand, nothing was paid on
        // the site, and the balance is the total as it always was — the
        // charged damage in it, so the deposit goes back whole.
        $result = $this->calculator->compute(
            $this->agreedQuote(20),
            null,
            [],
            [$this->incident(IncidentDecision::CHARGE, 3000)],
            [],
            0,
            15000
        );

        $this->assertSame(41000, $result['balance_cents']);
        $this->assertSame(41000, $result['kept_cents']);
        $this->assertSame(0, $result['security_deposit_withheld_cents']);
        $this->assertSame(15000, $result['security_deposit_return_cents']);
    }

    // ── Line snapshots ──────────────────────────────────────────────────

    public function testALineSurvivesASnapshotRoundTrip(): void
    {
        $line = new SettlementLine('Électricité', 8563, SettlementLine::ORIGIN_METER, '342,500 kWh');
        $restored = SettlementLine::fromArray($line->toArray());

        $this->assertSame('Électricité', $restored->label);
        $this->assertSame(8563, $restored->amountCents);
        $this->assertSame(SettlementLine::ORIGIN_METER, $restored->origin);
        $this->assertSame('342,500 kWh', $restored->detail);
    }

    // ── The base line of an asset billed per person (issue #2218) ───────

    /**
     * 12 people, 2 nights at 5,00 € each — the ticket's own booking, priced
     * by the engine so the quote is the one a real booking records.
     */
    private function personSettings(
        ?int $minimumPersons = null,
        ?int $minimumAmountCents = null,
        BillingUnit $unit = BillingUnit::PER_PERSON_NIGHT
    ): PricingSettings {
        return new PricingSettings(
            $unit,
            defaultUnitPriceCents: 500,
            minimumAmountCents: $minimumAmountCents,
            minimumPersons: $minimumPersons
        );
    }

    private function quoteFor(PricingSettings $settings, int $persons = 12): PriceQuote
    {
        return (new RentalPricingEngine())->quote(
            $settings,
            new PricingRequest('2027-07-01', '2027-07-03', $persons)
        );
    }

    /**
     * @return array{0: array<int, array{0: string, 1: int, 2: ?string}>, 1: int} Lines as [label, cents, detail], then
     *     the total.
     */
    private function settledLines(PriceQuote $quote, ?int $finalPersons, ?int $announced = null): array
    {
        $settlement = $this->calculator->compute($quote, $finalPersons, [], [], [], 0, null, false, $announced);

        return [
            array_map(
                static fn(SettlementLine $l): array => [$l->label, $l->amountCents, $l->detail],
                $settlement['lines']
            ),
            $settlement['total_cents'],
        ];
    }

    public function testThePerPersonBaseFollowsMorePeople(): void
    {
        [$lines, $total] = $this->settledLines($this->quoteFor($this->personSettings()), 15);

        $this->assertSame([['15 pers. × 2 nuits', 15000, '15 participants au lieu de 12']], $lines);
        $this->assertSame(15000, $total);
    }

    public function testThePerPersonBaseFollowsFewerPeople(): void
    {
        [$lines] = $this->settledLines($this->quoteFor($this->personSettings()), 8);

        $this->assertSame([['8 pers. × 2 nuits', 8000, '8 participants au lieu de 12']], $lines);
    }

    public function testTheSameOrAnEmptyHeadCountLeavesTheBaseAsAgreed(): void
    {
        foreach ([12, null] as $finalPersons) {
            [$lines] = $this->settledLines($this->quoteFor($this->personSettings()), $finalPersons);

            $this->assertSame([['12 pers. × 2 nuits', 12000, null]], $lines);
        }
    }

    public function testNobodyTurningUpBillsNothingWithoutAMinimum(): void
    {
        [$lines] = $this->settledLines($this->quoteFor($this->personSettings()), 0);

        $this->assertSame([['0 pers. × 2 nuits', 0, '0 participant au lieu de 12']], $lines);
    }

    public function testThePerPersonBaseNeverGoesBelowTheMinimumInPeople(): void
    {
        [$lines] = $this->settledLines($this->quoteFor($this->personSettings(minimumPersons: 10)), 8);

        $this->assertSame(
            [['10 pers. (minimum) × 2 nuits', 10000, '8 participants au lieu de 12']],
            $lines
        );
    }

    public function testAQuoteAlreadyRaisedToTheMinimumStandsBelowItAndRisesAboveIt(): void
    {
        $quote = $this->quoteFor($this->personSettings(minimumPersons: 10), 8);

        [$lines] = $this->settledLines($quote, 9);
        $this->assertSame([['10 pers. (minimum) × 2 nuits', 10000, null]], $lines);

        [$lines] = $this->settledLines($quote, 15);
        $this->assertSame([['15 pers. × 2 nuits', 15000, '15 participants au lieu de 10']], $lines);

        // Told how many were announced, it says that figure, as a per-person
        // fee does.
        [$lines] = $this->settledLines($quote, 15, 8);
        $this->assertSame([['15 pers. × 2 nuits', 15000, '15 participants au lieu de 8']], $lines);
    }

    public function testAnAnnouncedCountAboveWhatWasBilledIsNotQuoted(): void
    {
        [$lines] = $this->settledLines($this->quoteFor($this->personSettings()), 15, 40);

        $this->assertSame('15 participants au lieu de 12', $lines[0][2]);
    }

    public function testTheTopUpToTheMinimumAmountAppearsWhenTheNewBaseFallsShort(): void
    {
        $quote = $this->quoteFor($this->personSettings(minimumAmountCents: 10000));

        [$lines, $total] = $this->settledLines($quote, 8);

        $this->assertSame(
            [
                ['8 pers. × 2 nuits', 8000, '8 participants au lieu de 12'],
                ['Complément jusqu\'au minimum de 100,00 €', 2000, null],
            ],
            $lines
        );
        $this->assertSame(10000, $total);
    }

    public function testTheTopUpDisappearsWhenTheNewBaseReachesTheMinimumAmount(): void
    {
        $quote = $this->quoteFor($this->personSettings(minimumAmountCents: 15000));
        $this->assertSame(15000, $quote->totalCents);

        [$lines, $total] = $this->settledLines($quote, 15);

        $this->assertSame([['15 pers. × 2 nuits', 15000, '15 participants au lieu de 12']], $lines);
        $this->assertSame(15000, $total);
    }

    public function testAPerDayPriceCountsDays(): void
    {
        $quote = $this->quoteFor($this->personSettings(unit: BillingUnit::PER_PERSON_DAY));

        [$lines] = $this->settledLines($quote, 15);

        $this->assertSame([['15 pers. × 3 jours', 22500, '15 participants au lieu de 12']], $lines);
    }

    public function testEveryOtherBillingUnitKeepsItsAgreedPrice(): void
    {
        foreach ([
            BillingUnit::FLAT_STAY,
            BillingUnit::PER_NIGHT,
            BillingUnit::PER_DAY,
            BillingUnit::PER_ITEM_DAY,
        ] as $unit) {
            $quote = $this->quoteFor($this->personSettings(unit: $unit));

            [$lines, $total] = $this->settledLines($quote, 100);

            $this->assertSame($quote->totalCents, $total, $unit->value);
            $this->assertNull($lines[0][2], $unit->value);
        }
    }

    public function testTheAgreedUnitPriceAndDiscountStand(): void
    {
        $quote = (new QuoteEditor())->withDiscount(
            $this->quoteFor($this->personSettings()),
            'Remise',
            -2000
        );

        [$lines, $total] = $this->settledLines($quote, 15);

        // The settlement is given the quote, never the asset's tariff: a rate
        // changed since cannot reach it.
        $this->assertSame(
            [
                ['15 pers. × 2 nuits', 15000, '15 participants au lieu de 12'],
                ['Remise', -2000, null],
            ],
            $lines
        );
        $this->assertSame(13000, $total);
    }

    public function testADiscountNeverTakesTheStayBelowNothing(): void
    {
        $quote = (new QuoteEditor())->withDiscount($this->quoteFor($this->personSettings()), 'Remise', -2000);

        [$lines, $total] = $this->settledLines($quote, 1);

        $this->assertSame(['Remise', -1000, null], $lines[1]);
        $this->assertSame(0, $total);
    }

    public function testAHandEditedBaseLineIsLeftAlone(): void
    {
        $quote = new PriceQuote(
            lines: [new PriceLine('Prix négocié', 24, 500, 9000, PriceLine::RULE_BASE, isManual: true)],
            totalCents: 9000,
            nights: 2,
            persons: 12,
            quantity: 24,
            billingUnit: BillingUnit::PER_PERSON_NIGHT
        );

        [$lines] = $this->settledLines($quote, 15);

        $this->assertSame([['Prix négocié', 9000, null]], $lines);
    }

    // ── Quotes taken before the minimum was recorded ────────────────────

    private function asRecordedBefore(PriceQuote $quote): PriceQuote
    {
        $data = $quote->toArray();
        unset($data['minimum_persons'], $data['minimum_amount_cents']);

        return PriceQuote::fromArray($data);
    }

    public function testTheMinimumSurvivesTheSnapshot(): void
    {
        $restored = PriceQuote::fromArray(
            $this->quoteFor($this->personSettings(minimumPersons: 10))->toArray()
        );

        $this->assertSame(10, $restored->minimumPersons);
        $this->assertSame(0, $restored->minimumAmountCents);

        $old = $this->asRecordedBefore($restored);
        $this->assertNull($old->minimumPersons);
        $this->assertNull($old->minimumAmountCents);
    }

    public function testAnOldQuoteRaisedToTheMinimumKeepsWhatItBilled(): void
    {
        $old = $this->asRecordedBefore($this->quoteFor($this->personSettings(minimumPersons: 10), 8));

        // The asset's minimum has moved since: the quote's own figure wins.
        $quote = $old->withMinimumsFrom($this->personSettings(minimumPersons: 30));

        $this->assertSame(10, $quote->minimumPersons);
    }

    public function testAnOldQuoteNotRaisedTakesTheAssetsCurrentMinimumNeverAboveWhatItBilled(): void
    {
        $old = $this->asRecordedBefore($this->quoteFor($this->personSettings()));

        $this->assertSame(10, $old->withMinimumsFrom($this->personSettings(minimumPersons: 10))->minimumPersons);
        // Raised above the 12 agreed since: it cannot have been the minimum
        // then, and fewer people never cost more.
        $this->assertSame(12, $old->withMinimumsFrom($this->personSettings(minimumPersons: 20))->minimumPersons);
        $this->assertSame(0, $old->withMinimumsFrom($this->personSettings())->minimumPersons);
    }

    public function testAnOldQuoteToppedUpKeepsItsMinimumAmount(): void
    {
        $old = $this->asRecordedBefore($this->quoteFor($this->personSettings(minimumAmountCents: 15000)));

        $quote = $old->withMinimumsFrom($this->personSettings(minimumAmountCents: 50000));
        $this->assertSame(15000, $quote->minimumAmountCents);

        [$lines] = $this->settledLines($quote, 8);
        $this->assertSame(['Complément jusqu\'au minimum de 150,00 €', 7000, null], $lines[1]);
    }

    public function testAnOldQuoteNotToppedUpTakesTheCurrentMinimumAmountNeverAboveItsBase(): void
    {
        $old = $this->asRecordedBefore($this->quoteFor($this->personSettings()));

        $this->assertSame(
            10000,
            $old->withMinimumsFrom($this->personSettings(minimumAmountCents: 10000))->minimumAmountCents
        );
        $this->assertSame(
            12000,
            $old->withMinimumsFrom($this->personSettings(minimumAmountCents: 50000))->minimumAmountCents
        );
    }
}
