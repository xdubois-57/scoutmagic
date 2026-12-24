<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\StatementImportRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\FinanceAccountService;
use Modules\Finance\Service\SepaQrCodeService;
use Modules\Finance\Service\StatementImportStatusService;
use Modules\Finance\Service\StructuredCommunicationService;
use Modules\Finance\Task\PurgeOldMovementsHandler;
use Modules\Rental\Booking\BookingPage;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Payment\DepositMode;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Pricing\PriceLine;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalPaymentRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Repository\RentalStayRepository;
use Modules\Rental\Service\RentalPaymentService;
use Modules\Rental\Service\RentalPricingService;
use Modules\Rental\Service\RentalStayService;
use Modules\Rental\Stay\SettlementCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\Modules\Rental\RentalTestHelper;
use Tests\TestTwig;

/**
 * « Mouvements du compte » once Finance has purged the fiscal year the
 * renter paid in (issue #1442, review of #1592), against the real Finance
 * services on SQLite and the real template.
 *
 * The panel adds up the movements' shares and shows what arrived beyond
 * them as « Reçu au-delà du montant attendu ». The purge deletes the
 * movements while the standing still counts what they brought, so with
 * nothing standing for them a booking paid in full grew a false surplus
 * line of its whole amount. The purged movements now come back as one
 * line, and the panel reads the same before the purge and after.
 */
#[Group('database')]
final class RentalPurgedMovementsTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalBookingRepository $bookingRepository;
    private TransactionRepository $transactionRepository;
    private StatementImportRepository $imports;
    private RentalPaymentService $payments;
    private RentalStayService $stay;
    private int $assetId;
    private int $accountId;
    private int $fiscalYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        FinanceTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->encryption = $encryption;
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->bookingRepository = new RentalBookingRepository($this->pdo, $encryption);
        $bookingAudit = RentalTestHelper::bookingAudit($this->pdo, $encryption);

        $accountRepository = new AccountRepository($this->pdo, $encryption);
        $this->accountId = $accountRepository->create(
            'Compte unité',
            'bank',
            null,
            'BE68539007547034',
            'Unité Saint-Georges',
            'intendant'
        );
        $this->pdo->exec("UPDATE finance_accounts SET status = 'active'");
        $categoryId = FinanceTestHelper::createCategory($this->pdo, 'Locations');
        // The year the renter paid in, long out of retention: the purge
        // takes it, whatever the booking's own dates.
        $this->fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $receivableRepository = new ExpectedReceivableRepository($this->pdo, $encryption);
        $this->transactionRepository = new TransactionRepository($this->pdo, $encryption);
        $this->imports = new StatementImportRepository($this->pdo);

        $this->payments = new RentalPaymentService(
            new RentalPaymentRepository($this->pdo, $encryption),
            $bookingAudit,
            $journal,
            FinanceTestHelper::receivableService($this->pdo, $encryption, $receivableRepository),
            new StructuredCommunicationService($receivableRepository),
            new SepaQrCodeService(),
            new FinanceAccountService($accountRepository),
            new StatementImportStatusService($this->imports)
        );
        $this->stay = new RentalStayService(
            new RentalStayRepository($this->pdo, $encryption),
            $bookingAudit,
            new RentalPricingService(new RentalPricingRepository($this->pdo), new RentalPricingEngine(), $journal),
            new SettlementCalculator(),
            $journal,
            $this->payments
        );

        $this->assetId = (new RentalAssetRepository($this->pdo, $encryption))->create(
            'Local',
            'Local Saint-Georges',
            'local-saint-georges',
            60,
            1,
            null,
            null,
            null,
            true
        );
        $this->payments->saveSettings($this->assetId, new PaymentSettings(
            enabled: true,
            financeAccountId: $this->accountId,
            depositMode: DepositMode::FIXED,
            depositAmountCents: 25000,
            depositDueDays: 15,
            balanceDueDays: 14,
            securityDepositEnabled: true,
            securityDepositAmountCents: 15000,
            financeCategoryId: $categoryId
        ));
    }

    /** 668 € of rental and a 150 € deposit on one receivable, its communication returned. */
    private function bookingWithReceivable(): array
    {
        $created = $this->bookingRepository->create(
            $this->assetId,
            'LOC-A2B3C4',
            '2027-03-12',
            '2027-03-15',
            1,
            32,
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
                lines: [new PriceLine('Séjour', 1, null, 66800, PriceLine::RULE_BASE)],
                totalCents: 66800,
                nights: 3,
                persons: 32,
                quantity: 1,
                billingUnit: BillingUnit::FLAT_STAY
            ),
            null,
            null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-10 10:00:00')
        );
        $booking = $this->reload($created['id']);
        $communication = $this->payments->communicationForContract($booking, $this->settings());
        $this->assertNotNull($communication);
        // Raised in the year of the movements that pay it: a receivable born
        // later is not settled by them (issue #2019).
        $this->pdo->exec("UPDATE finance_expected_receivables SET created_at = '2014-09-01 08:00:00'");

        return [$booking, $communication];
    }

    private function reload(int $bookingId): RentalBooking
    {
        $booking = $this->bookingRepository->findById($bookingId);
        $this->assertNotNull($booking);

        return $booking;
    }

    private function settings(): PaymentSettings
    {
        return $this->payments->settingsFor($this->assetId);
    }

    /**
     * @return array<string, array{float, int}> what the renter paid, the surplus expected
     */
    public static function payments(): array
    {
        return [
            'paid in full' => [818.00, 0],
            'paid 50 € too much' => [868.00, 5000],
        ];
    }

    #[DataProvider('payments')]
    public function testThePanelReadsTheSameAfterThePurgeAsBefore(float $paid, int $surplusCents): void
    {
        [$booking, $communication] = $this->bookingWithReceivable();
        $this->transactionRepository->create(
            $this->accountId, $this->fiscalYearId, null, '2015-02-01', 'Virement ' . $communication, $paid,
            null, null, 'import', null, 'Jeanne Martin'
        );
        $before = $this->panel($booking);
        $this->assertSame($surplusCents, $before['overpaid_cents'], 'the premise: what the standing owes back');
        $this->assertSame($surplusCents, $before['beyond_cents'], 'the panel\'s surplus line agrees with it');
        $this->assertSame(81800, $before['shares_cents'], 'the shares add up to what is due');

        $this->purge();

        $after = $this->panel($booking);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
        $this->assertSame($before['received_cents'], $after['received_cents']);
        $this->assertSame($before['overpaid_cents'], $after['overpaid_cents']);
        $this->assertSame($before['beyond_cents'], $after['beyond_cents'], 'no false « reçu au-delà »');
        $this->assertSame($before['shares_cents'], $after['shares_cents'], 'the column still adds up');
        $this->assertStringContainsString("Paiements d'exercices purgés", $after['html']);
        $this->assertStringContainsString('+818,00 €', $after['html']);
        $this->assertStringNotContainsString('Jeanne Martin', $after['html'], 'nothing of the purged movement itself');
    }

    /**
     * What the screen is given and what it renders, read the way the
     * controller reads it: the standing first, then the movements.
     *
     * @return array{received_cents: int, overpaid_cents: int, beyond_cents: int, shares_cents: int, html: string}
     */
    private function panel(RentalBooking $booking): array
    {
        $booking = $this->reload($booking->id);
        $payment = $this->payments->statusFor($booking, $this->settings());
        $movements = $this->payments->movementsFor($booking);
        $html = (string) preg_replace('/\s+/', ' ', TestTwig::create(['rental'], ['csrf_field' => static fn(): string => ''])
            ->render('@rental/management/_finance_movements.html.twig', [
                'movements' => $movements,
                'payment' => $payment,
                'asset' => ['id' => $this->assetId],
                'booking' => ['id' => $booking->id, 'reference' => $booking->reference],
                'booking_page' => BookingPage::FINANCES,
                'transfer_available' => false,
                'movement_authors' => [],
                'detachable_transactions' => [],
            ]));

        $beyond = 0;
        if (preg_match('/data-finance-movement-beyond>.*?\+([\d  ]+,\d{2}) €/u', $html, $match) === 1) {
            $beyond = (int) round((float) str_replace([' ', ' ', ','], ['', '', '.'], $match[1]) * 100);
        }
        $shares = 0;
        foreach ($movements as $movement) {
            if ($movement->amountCents > 0) {
                $shares += $movement->amountCents;
            }
        }

        return [
            'received_cents' => (int) $payment['received_cents'],
            'overpaid_cents' => (int) $payment['overpaid_cents'],
            'beyond_cents' => $beyond,
            'shares_cents' => $shares,
            'html' => $html,
        ];
    }

    private function purge(): void
    {
        (new PurgeOldMovementsHandler())->handle([], new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            $this->createStub(UserAccountRepository::class),
            sys_get_temp_dir() . '/rental_purged_movements_' . uniqid()
        ));
    }
}
