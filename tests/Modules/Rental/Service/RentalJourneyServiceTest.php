<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Security\EncryptionService;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Pricing\PriceLine;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalModificationRepository;
use Modules\Rental\Service\RentalJourneyService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * The checklist every reader shares (#708, IT-15), and the renter's
 * sentence read off it.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class RentalJourneyServiceTest extends TestCase
{
    private RentalBookingRepository $bookings;
    private RentalAsset $asset;
    private RentalJourneyService $service;
    private RentalModificationRepository $modifications;
    private \PDO $pdo;
    private EncryptionService $encryption;

    protected function setUp(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $this->pdo = $pdo;
        RentalTestHelper::createTables($pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->encryption = $encryption;
        $assets = new RentalAssetRepository($pdo, $encryption);
        $assetId = $assets->create('Local', 'Local Saint-Georges', 'local-saint-georges', 60, 1, null, null, null, true);
        $asset = $assets->findById($assetId);
        $this->assertNotNull($asset);
        $this->asset = $asset;
        $this->bookings = new RentalBookingRepository($pdo, $encryption);
        $this->modifications = new RentalModificationRepository($pdo);
        $this->service = new RentalJourneyService($this->bookings, modifications: $this->modifications);
    }

    private function booking(): RentalBooking
    {
        $created = $this->bookings->create(
            $this->asset->id,
            'LOC-A2B3C4',
            '2027-07-01',
            '2027-07-04',
            1,
            20,
            null,
            [
                'name' => 'Jeanne Martin',
                'email' => 'jeanne@example.be',
                'phone' => null,
                'organisation' => null,
                'purpose' => null,
                'comment' => null,
            ],
            new PriceQuote(
                lines: [new PriceLine('3 nuits', 3, 12000, 36000, PriceLine::RULE_BASE)],
                totalCents: 36000,
                nights: 3,
                persons: 20,
                quantity: 3,
                billingUnit: BillingUnit::PER_NIGHT
            ),
            null,
            null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-01 10:00:00')
        );
        $booking = $this->bookings->findById($created['id']);
        $this->assertNotNull($booking);

        return $booking;
    }

    public function testANewRequestTellsTheRenterTheyHaveNothingToDo(): void
    {
        $step = $this->service->renterNextStep($this->booking(), $this->asset, new \DateTimeImmutable('2027-01-02'));

        $this->assertStringStartsWith("Rien à faire de votre côté pour l'instant : nous étudions votre demande", $step->sentence);
    }

    /**
     * The decision e-mail is sent right after the transition, by a caller
     * that may still hold the booking as it was: the sentence reads the
     * booking as it is stored.
     */
    public function testTheSentenceReadsTheBookingAsStoredNotAsHandedIn(): void
    {
        $stale = $this->booking();
        $this->bookings->setStatus($stale->id, BookingStatus::CANCELLED, new \DateTimeImmutable('2027-01-02'));

        $step = $this->service->renterNextStep($stale, $this->asset, new \DateTimeImmutable('2027-01-02'));

        $this->assertSame('Rien à faire de votre côté : cette réservation est annulée.', $step->sentence);
    }

    /**
     * A replacement contract out for signature is the renter's to sign
     * (#927, chantier §2.4); a modification still in preparation is the
     * unit's business, and tells them nothing.
     */
    public function testAReplacementContractOutForSignatureIsTheirs(): void
    {
        $booking = $this->booking();
        $now = new \DateTimeImmutable('2027-01-02');
        $id = $this->modifications->createDraft(
            $booking,
            new \Modules\Rental\Booking\ModificationTerms(
                '2027-07-01',
                '2027-07-05',
                1,
                20,
                new PriceQuote([], 48000, 4, 20, 1, BillingUnit::PER_NIGHT)
            ),
            null,
            $now
        );

        // The project's documents, read as RentalDocumentService reads them.
        $documentRepository = new \Modules\Rental\Repository\RentalDocumentRepository($this->pdo);
        $documents = $this->createStub(\Modules\Rental\Service\RentalDocumentService::class);
        $documents->method('forModification')->willReturnCallback(
            static fn(int $modificationId): array => $documentRepository->findForModification($modificationId)
        );
        $service = new RentalJourneyService($this->bookings, documents: $documents, modifications: $this->modifications);

        $draft = $service->renterNextStep($booking, $this->asset, $now);
        $this->assertStringNotContainsString('nouveau contrat', $draft->sentence);

        // Generated and frozen, its e-mail failed (#1966, C5): nothing to
        // sign yet, as the contract box of the same page says.
        $contractId = $documentRepository->create(
            $booking->id,
            1,
            \Modules\Rental\Document\DocumentType::CONTRACT,
            2,
            true,
            null,
            null,
            modificationId: $id
        );
        $this->modifications->markSent($id, $contractId, null, $now);
        $notReceived = $service->renterNextStep($booking, $this->asset, $now);
        $this->assertSame(
            "Rien à faire de votre côté pour l'instant : un nouveau contrat va vous être envoyé.",
            $notReceived->sentence
        );
        $this->assertFalse($notReceived->onTrackingPage);

        // Sent again, and this time it left: the renter signs it.
        $documentRepository->markSent($contractId, $now);
        $sent = $service->renterNextStep($booking, $this->asset, $now);
        $this->assertSame(
            'À vous : signez le nouveau contrat et déposez votre copie signée sur votre page de suivi.',
            $sent->sentence
        );
        $this->assertTrue($sent->onTrackingPage);
    }

    /** Without Finances, the payment lines are « sans objet » rather than owed. */
    public function testWithoutPaymentsNoPaymentIsOwed(): void
    {
        $payment = $this->service->payment($this->booking(), $this->asset);

        $this->assertFalse($payment['enabled']);
    }

    /**
     * The checklist may still read a payment as owed while the invoice's
     * balance says nothing is (#2140): the renter is never asked for money.
     */
    public function testNoPaymentIsAskedForWhenTheInvoiceOwesNothing(): void
    {
        $booking = $this->booking();
        $this->bookings->setStatus($booking->id, BookingStatus::CONFIRMED, new \DateTimeImmutable('2027-01-02'));
        $now = new \DateTimeImmutable('2027-07-10');

        $owing = $this->serviceWithRemaining(36000)->renterNextStep($booking, $this->asset, $now);
        $this->assertTrue($owing->isPayment);

        $settled = $this->serviceWithRemaining(0)->renterNextStep($booking, $this->asset, $now);
        $this->assertFalse($settled->isPayment);
        $this->assertSame('Rien à faire de votre côté : rien ne reste à payer.', $settled->sentence);
    }

    private function serviceWithRemaining(int $remainingCents): RentalJourneyService
    {
        $payments = $this->createStub(\Modules\Rental\Service\RentalPaymentService::class);
        $payments->method('settingsFor')->willReturn(new \Modules\Rental\Payment\PaymentSettings(enabled: true));
        $payments->method('statusFor')->willReturn([
            'tracked' => true,
            'available' => true,
            'enabled' => true,
            'total_cents' => 36000,
            'received_cents' => 0,
            'remaining_cents' => $remainingCents,
            'fully_paid' => false,
            'security_deposit' => ['amount_cents' => null],
        ]);

        return new RentalJourneyService($this->bookings, payments: $payments);
    }

    /**
     * A damage still assessed holds the settlement back (#980): the shared
     * checklist says so on the step, and the renter reads the one sentence.
     */
    public function testADamageUnderAssessmentHoldsTheSettlementStepForEveryReader(): void
    {
        $journal = new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo));
        $stayRepository = new \Modules\Rental\Repository\RentalStayRepository($this->pdo, $this->encryption);
        $stay = new \Modules\Rental\Service\RentalStayService(
            $stayRepository,
            RentalTestHelper::bookingAudit($this->pdo, $this->encryption),
            new \Modules\Rental\Service\RentalPricingService(
                new \Modules\Rental\Repository\RentalPricingRepository($this->pdo),
                new \Modules\Rental\Pricing\RentalPricingEngine(),
                $journal
            ),
            new \Modules\Rental\Stay\SettlementCalculator(),
            $journal
        );
        $service = new RentalJourneyService($this->bookings, $stay, modifications: $this->modifications);
        $booking = $this->booking();
        $now = new \DateTimeImmutable('2027-07-10');

        $before = $this->settlementStep($service->milestones($booking, $this->asset, $now));
        $this->assertFalse($before->awaitsAssessment);

        $stay->reportIncident($booking, 'Porte fendue', 30000, [], 1);
        $after = $this->settlementStep($service->milestones($booking, $this->asset, $now));

        $this->assertTrue($after->awaitsAssessment);
        $this->assertStringContainsString("dégât est en cours d'évaluation", (string) $after->explanation);
    }

    /**
     * @param list<\Modules\Rental\Booking\BookingMilestone> $milestones
     */
    private function settlementStep(array $milestones): \Modules\Rental\Booking\BookingMilestone
    {
        foreach ($milestones as $milestone) {
            if ($milestone->key === \Modules\Rental\Booking\BookingMilestones::FINAL_SETTLEMENT) {
                return $milestone;
            }
        }
        $this->fail('No settlement step.');
    }
}
