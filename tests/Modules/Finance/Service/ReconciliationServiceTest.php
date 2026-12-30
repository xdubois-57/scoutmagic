<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Member\AddressNormalizer;
use Core\Member\Household\HouseholdRepository;
use Core\Member\Household\HouseholdService;
use Core\Member\MemberService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\ReceivableAllocationRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AccountVisibility;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Service\ReceivableSettlement;
use Modules\Finance\Service\ReconciliationService;
use Modules\Finance\Service\TreasurerScope;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Core\Member\Repository\MemberProfileRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ReconciliationServiceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private ReconciliationService $service;
    private ExpectedReceivableRepository $receivables;
    private TransactionRepository $transactions;
    private \Modules\Finance\Service\ReceivableAllocationService $allocations;
    private int $accountId;
    private int $otherAccountId;
    private int $scoutYearId;
    /** @var array<string, int> first name => members.id */
    private array $memberIds = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->receivables = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $this->transactions = new TransactionRepository($this->pdo, $this->encryption);
        $this->allocations = FinanceTestHelper::allocationService($this->pdo, $this->encryption, $this->receivables);

        $this->service = new ReconciliationService(
            $this->receivables,
            new ReceivableAllocationRepository($this->pdo),
            $this->transactions,
            new AccountRepository($this->pdo, $this->encryption),
            new AccountVisibility(TreasurerScope::systemCaller()),
            $this->allocations,
            new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
),
            new HouseholdService(new HouseholdRepository($this->pdo, $this->encryption))
        );

        $this->pdo->exec("INSERT INTO finance_accounts (name, account_type, status) VALUES ('Compte Unité', 'bank', 'active')");
        $this->accountId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO finance_accounts (name, account_type, status) VALUES ('Compte Louveteaux', 'bank', 'active')");
        $this->otherAccountId = (int) $this->pdo->lastInsertId();

        $this->scoutYearId = FinanceTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31', true);

        // One household of three, so the split proposal has something to
        // propose. The address is what makes them a household.
        foreach (['Lucie', 'Antoine', 'Margaux'] as $firstName) {
            $this->memberIds[$firstName] = $this->createMember($firstName, 'Vandenbrande', 'Rue du Bois', '12');
        }
        $this->memberIds['Solo'] = $this->createMember('Timéo', 'Roskam', 'Rue Haute', '3');
    }

    // ── à répartir ──────────────────────────────────────────────────────

    /**
     * The most frequent real case: the site asks for one transfer per
     * receivable, and the household pays the three in one go, quoting the
     * communication of whichever child's letter was on top.
     */
    public function testOneTransferForAWholeHouseholdIsProposedAsASplit(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->receivable('Margaux', 3825, '+++123/4567/89038+++');

        $this->credit('VANDENBRANDE M +++123/4567/89012+++', 128.25);

        $view = $this->build();

        $this->assertCount(1, $view['split']);
        $proposal = $view['split'][0];
        $this->assertSame($lucie, $proposal['named_receivable_id']);
        $this->assertSame(8325, $proposal['remainder_cents']);
        $this->assertSame([4500, 3825], array_map(static fn(array $l): int => $l['amount_cents'], $proposal['lines']));
        $this->assertSame(0, $proposal['unassigned_cents']);
    }

    /** Issue #2211: the split follows each « Domicile »; a second address joins nobody and removes nobody. */
    public function testTheSplitFollowsTheDomicileAndNotASecondAddress(): void
    {
        $this->memberIds['Noé'] = $this->createMember('Noé', 'Vandenbrande', 'Rue du Bois', '12');
        $this->addSecondaryAddress($this->memberIds['Noé'], 'Rue des Écoles', '7');
        $this->memberIds['Zoé'] = $this->createMember('Zoé', 'Lambert', 'Rue des Écoles', '7');
        $this->addSecondaryAddress($this->memberIds['Zoé'], 'Rue du Bois', '12');
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->receivable('Noé', 4500, '+++123/4567/89025+++');
        $this->receivable('Zoé', 3825, '+++123/4567/89038+++');

        $this->credit('VANDENBRANDE M +++123/4567/89012+++', 128.25);

        $proposal = $this->build()['split'][0];

        $this->assertSame([4500], array_map(static fn(array $l): int => $l['amount_cents'], $proposal['lines']));
        $this->assertSame(3825, $proposal['unassigned_cents']);
    }

    private function addSecondaryAddress(int $memberId, string $street, string $number): void
    {
        $this->pdo->prepare(
            'INSERT INTO member_addresses (member_year_id, address_type, address_normalized_blind_index)
             SELECT id, ?, ? FROM member_years WHERE member_id = ?'
        )->execute([
            'Adresse secondaire',
            $this->encryption->blindIndex(AddressNormalizer::normalize($street, $number, null, '1348'), 'address'),
            $memberId,
        ]);
    }

    public function testASurplusWithNoHouseholdSiblingIsNotASplitButATropPercu(): void
    {
        $this->receivable('Solo', 3825, '+++123/4567/89012+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);

        $view = $this->build();

        $this->assertSame([], $view['split']);
        $this->assertCount(1, $view['overpaid']);
        $this->assertSame(675, $view['overpaid'][0]['amount_overpaid']);
    }

    public function testApplyingTheProposedSplitSettlesTheWholeHousehold(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $margaux = $this->receivable('Margaux', 3825, '+++123/4567/89038+++');
        $transactionId = $this->credit('VANDENBRANDE M +++123/4567/89012+++', 128.25);

        $proposal = $this->build()['split'][0];
        $amounts = [];
        foreach ($proposal['lines'] as $line) {
            $amounts[$line['receivable_id']] = $line['amount_cents'];
        }
        $this->allocations->split($transactionId, $amounts, Role::INTENDANT, 7);

        foreach ([$lucie, $antoine, $margaux] as $receivableId) {
            $this->assertSame(
                ReceivableSettlement::STATUS_PAID,
                $this->settlement($receivableId)->status,
                'receivable ' . $receivableId
            );
        }
        // And nothing is left over, so nobody carries a trop-perçu — least
        // of all Lucie, whose communication the transfer happened to name.
        $this->assertSame([], $this->build()['overpaid']);
    }

    // ── non imputés ─────────────────────────────────────────────────────

    /**
     * An ordinary income with no structured communication is a movement,
     * not a payment waiting for a decision (issue #837): it stays on
     * « Mouvements » and is in no tab here.
     */
    public function testACreditWithoutAStructuredCommunicationIsNotOnThisScreen(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->credit('DUPONT J « cotisation Léa »', 45.00);

        $this->assertSame(['split' => 0, 'orphans' => 0, 'overpaid' => 0, 'cross_account' => 0], $this->build()['counts']);
    }

    /**
     * Twelve digits whose check digits do not hold are free text — an
     * invoice number, an order reference — not a structured communication.
     */
    public function testTwelveDigitsThatAreNoValidCommunicationAreNotAnOrphan(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->credit('Facture 999/8888/77766', 45.00);

        $this->assertSame([], $this->build()['orphans']);
    }

    public function testAValidCommunicationThatNamesNoReceivableIsAnOrphan(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->credit('Virement +++999/8888/77758+++', 45.00);

        $view = $this->build();

        $this->assertCount(1, $view['orphans']);
        $this->assertSame(4500, $view['orphans'][0]['amount_cents']);
        $this->assertStringContainsString('ne correspond à aucune créance', $view['orphans'][0]['reason']);
    }

    /**
     * The same reading when the communication came in its own field (CODA,
     * issue #511) rather than inside the label.
     */
    public function testACommunicationCarriedInItsOwnFieldIsReadToo(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->transactions->create(
            $this->accountId, $this->scoutYearId, 'coda-1', '2026-02-18', 'Famille Martin', 45.00,
            null, null, 'import', null, structuredCommunication: '999888877758'
        );

        $this->assertCount(1, $this->build()['orphans']);
    }

    /**
     * Left off this screen is not left without a way out: from
     * « Mouvements », the treasurer can still attach the credit by hand
     * (review of #857).
     */
    public function testACreditWithoutACommunicationCanStillBeOpenedForAttaching(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('DUPONT J « cotisation Léa »', 45.00);

        $row = $this->service->attachableCredit($this->accountId, $transactionId, Role::INTENDANT);

        $this->assertNotNull($row);
        $this->assertSame($transactionId, $row['transaction_id']);
        $this->assertSame(4500, $row['amount_cents']);
        $this->assertTrue($row['requested']);
    }

    public function testOnlyWhatIsLeftOfAPartlyAttachedCreditIsOffered(): void
    {
        $solo = $this->receivable('Solo', 3000, '+++123/4567/89012+++');
        $transactionId = $this->credit('Paiement sans code', 45.00);
        $this->allocations->allocate($transactionId, $solo, 3000, Role::INTENDANT, 7);

        $this->assertSame(
            1500,
            $this->service->attachableCredit($this->accountId, $transactionId, Role::INTENDANT)['amount_cents']
        );
    }

    public function testNothingIsOfferedForADebitAFullyAttachedCreditOrAnotherAccountsMovement(): void
    {
        $solo = $this->receivable('Solo', 4500, '+++123/4567/89012+++');
        $debit = $this->credit('Achat', -20.00);
        $settled = $this->credit('Paiement sans code', 45.00);
        $this->allocations->allocate($settled, $solo, 4500, Role::INTENDANT, 7);
        $elsewhere = $this->transactions->create(
            $this->otherAccountId, $this->scoutYearId, null, '2026-02-18', 'Ailleurs', 45.00, null, null, 'import', null
        );

        foreach ([$debit, $settled, $elsewhere, 999999] as $transactionId) {
            $this->assertNull($this->service->attachableCredit($this->accountId, $transactionId, Role::INTENDANT));
        }
    }

    public function testAnAccountOutOfReachOffersNothingToAttach(): void
    {
        $this->pdo->exec("UPDATE finance_accounts SET role_min_view = 'chief' WHERE id = " . $this->accountId);
        $transactionId = $this->credit('Paiement sans code', 45.00);

        $this->expectException(FinanceException::class);
        $this->service->attachableCredit($this->accountId, $transactionId, Role::INTENDANT);
    }

    /**
     * The second way out of « Non imputés », and a lasting one: the next
     * pass (an import, the nightly reconciliation) does not bring it back.
     */
    public function testAnOrphanDeclaredNoReceivableDoesNotComeBack(): void
    {
        $transactionId = $this->credit('Virement +++999/8888/77758+++', 45.00);
        $this->assertCount(1, $this->build()['orphans']);

        $this->service->declareNotAReceivable($transactionId, Role::INTENDANT, 7);

        $this->assertSame([], $this->build()['orphans']);
        $this->assertSame([], $this->build()['orphans']);
        $stored = $this->pdo->query(
            'SELECT not_a_receivable_at, not_a_receivable_by FROM finance_transactions WHERE id = ' . $transactionId
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotNull($stored['not_a_receivable_at']);
        $this->assertSame(7, (int) $stored['not_a_receivable_by']);
    }

    public function testASecondDeclarationKeepsTheFirstAuthor(): void
    {
        $transactionId = $this->credit('Virement +++999/8888/77758+++', 45.00);

        $this->service->declareNotAReceivable($transactionId, Role::INTENDANT, 7);
        $this->service->declareNotAReceivable($transactionId, Role::INTENDANT, 8);

        $this->assertSame(7, (int) $this->pdo->query(
            'SELECT not_a_receivable_by FROM finance_transactions WHERE id = ' . $transactionId
        )->fetchColumn());
    }

    public function testADebitCannotBeDeclaredNoReceivable(): void
    {
        $transactionId = $this->credit('Remboursement +++999/8888/77758+++', -45.00);

        $this->expectException(FinanceException::class);
        $this->service->declareNotAReceivable($transactionId, Role::INTENDANT, 7);
    }

    public function testAnUnknownMovementCannotBeDeclaredNoReceivable(): void
    {
        $this->expectException(FinanceException::class);
        $this->service->declareNotAReceivable(999999, Role::INTENDANT, 7);
    }

    public function testAMovementOfAnAccountOutOfReachCannotBeDeclaredNoReceivable(): void
    {
        $this->pdo->exec("UPDATE finance_accounts SET role_min_view = 'chief' WHERE id = " . $this->accountId);
        $transactionId = $this->credit('Virement +++999/8888/77758+++', 45.00);

        $this->expectException(FinanceException::class);
        $this->service->declareNotAReceivable($transactionId, Role::INTENDANT, 7);
    }

    public function testAFullySettledCreditIsInNoTabAtAll(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->credit('Virement +++123/4567/89012+++', 45.00);

        $view = $this->build();

        $this->assertSame(0, $view['counts']['split']);
        $this->assertSame(0, $view['counts']['orphans']);
        $this->assertSame(0, $view['counts']['overpaid']);
        $this->assertSame(0, $view['counts']['cross_account']);
    }

    // ── one situation, one tab (issue #837) ─────────────────────────────

    /**
     * The surplus a split proposal is about to place is not a trop-perçu
     * as well: confirming the split is the answer.
     */
    public function testASurplusProposedForASplitIsNotAlsoATropPercu(): void
    {
        $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);

        $view = $this->build();

        $this->assertCount(1, $view['split']);
        $this->assertSame([], $view['overpaid']);
        $this->assertSame(1, array_sum($view['counts']));
    }

    /**
     * The way out of a split the household did not mean: refunding the
     * surplus instead. The proposal is not made again, and the row is a
     * trop-perçu « à rembourser » waiting for its debit (review of #857).
     */
    public function testRefundingInsteadOfSplittingMovesTheRowToTropPercus(): void
    {
        $lucie = $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->assertCount(1, $this->build()['split']);

        $this->allocations->requestRefund($lucie, Role::INTENDANT, 7);

        $view = $this->build();
        $this->assertSame([], $view['split']);
        $this->assertCount(1, $view['overpaid']);
        $this->assertSame($lucie, $view['overpaid'][0]['receivable_id']);
        $this->assertSame(ReceivableSettlement::REFUND_REQUESTED, $view['overpaid'][0]['refund_state']);
        $this->assertSame(1, array_sum($view['counts']));
    }

    /**
     * A payment for another account's receivable is « Mauvais compte »
     * and never « Non imputé » as well.
     */
    public function testAPaymentForAnotherAccountIsNotAlsoAnOrphan(): void
    {
        $this->receivables->create('finance', 1, $this->otherAccountId, 4500, '+++123/4567/89002+++', null, $this->memberIds['Solo']);
        $this->credit('Virement +++123/4567/89002+++', 45.00);

        $view = $this->build();

        $this->assertCount(1, $view['cross_account']['received_here']);
        $this->assertSame([], $view['orphans']);
        $this->assertSame(1, array_sum($view['counts']));
    }

    /**
     * A credit naming a receivable of this account that is already paid is
     * that receivable's trop-perçu — not an orphan beside it.
     */
    public function testASecondPaymentOfAPaidReceivableIsATropPercuOnly(): void
    {
        $this->receivable('Solo', 4500, '+++123/4567/89002+++');
        $this->credit('Cotisation +++123/4567/89002+++', 45.00);
        $this->credit('Cotisation, encore +++123/4567/89002+++', 45.00);

        $view = $this->build();

        $this->assertCount(1, $view['overpaid']);
        $this->assertSame([], $view['orphans']);
        $this->assertSame(1, array_sum($view['counts']));
    }

    /**
     * When a credit names both a receivable here and one elsewhere, the
     * one here wins: the money did arrive on an account that expected it.
     */
    public function testACreditNamingAReceivableHereIsNotSentToAnotherAccount(): void
    {
        $this->receivable('Solo', 4500, '+++123/4567/89002+++');
        $this->credit('Cotisation +++123/4567/89002+++', 45.00);
        $this->receivables->create('finance', 1, $this->otherAccountId, 4500, '+++123/4567/89103+++', null, $this->memberIds['Lucie']);
        $this->credit('Deux enfants +++123/4567/89002+++ +++123/4567/89103+++', 45.00);

        $view = $this->build();

        $this->assertSame([], $view['cross_account']['received_here']);
        $this->assertSame([], $view['orphans']);
    }

    // ── trop-perçus ─────────────────────────────────────────────────────

    /**
     * The surplus belongs to the receivable: two instalments of 30 € for
     * a receivable of 45 € show an excess on neither one alone.
     */
    public function testATropPercuIsCentredOnTheReceivableAndListsItsInstalments(): void
    {
        $id = $this->receivable('Solo', 4500, '+++123/4567/89012+++');
        $this->credit('Premier versement +++123/4567/89012+++', 30.00);
        $this->credit('Second versement +++123/4567/89012+++', 30.00);

        $view = $this->build();

        $this->assertCount(1, $view['overpaid']);
        $row = $view['overpaid'][0];
        $this->assertSame($id, $row['receivable_id']);
        $this->assertSame(6000, $row['amount_received']);
        $this->assertSame(4500, $row['amount_due']);
        $this->assertSame(1500, $row['amount_overpaid']);
        $this->assertCount(2, $row['instalments']);
    }

    /**
     * Often the right answer: a parent who rounds up means to pay, not to
     * be sent 6,75 € back.
     */
    public function testATropPercuOffersTheHouseholdsOtherOpenReceivables(): void
    {
        $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->credit('Cotisation +++123/4567/89012+++', 38.25);
        $this->credit('Payé deux fois +++123/4567/89012+++', 38.25);

        $row = $this->build()['overpaid'][0];

        $this->assertCount(1, $row['siblings']);
        $this->assertSame($antoine, $row['siblings'][0]['receivable_id']);
    }

    public function testTransferringTheSurplusMovesItOntoTheSibling(): void
    {
        $lucie = $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->allocations->reconcileAccount($this->accountId);

        $this->allocations->transferOverpayment($lucie, $antoine, 675, Role::INTENDANT, 7);

        $this->assertSame(0, $this->settlement($lucie)->amountOverpaidCents);
        $this->assertSame(675, $this->settlement($antoine)->amountAllocatedCents);
        $this->assertSame([], $this->build()['overpaid']);
    }

    public function testTransferringMoreThanTheSurplusIsRefused(): void
    {
        $lucie = $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->allocations->reconcileAccount($this->accountId);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessageMatches('/trop-perçu/');
        $this->allocations->transferOverpayment($lucie, $antoine, 4500, Role::INTENDANT, 7);
    }

    // ── mauvais compte ──────────────────────────────────────────────────

    /**
     * A payment landed here that belongs to another account's receivable.
     * The signal names the account and repeats the communication —
     * without it, the regularising transfer would arrive attached to
     * nothing and both signals would persist.
     */
    public function testAPaymentForAnotherAccountIsReportedHereWithItsCommunication(): void
    {
        $this->receivables->create('finance', 1, $this->otherAccountId, 4500, '+++123/4567/89041+++', null, $this->memberIds['Solo']);
        $this->credit('Virement +++123/4567/89041+++', 45.00);

        $view = $this->build();

        $this->assertCount(1, $view['cross_account']['received_here']);
        $signal = $view['cross_account']['received_here'][0];
        $this->assertSame('Compte Louveteaux', $signal['target_account']);
        $this->assertSame('+++123/4567/89041+++', $signal['communication']);
    }

    // ── the money left again (issue #2185) ──────────────────────────────

    public function testTheSignalsClearOnBothAccountsOnceTheTransferIsImportedOnBoth(): void
    {
        $communication = '+++123/4567/89041+++';
        $this->receivables->create('finance', 1, $this->otherAccountId, 4500, $communication, null, $this->memberIds['Solo']);
        $this->credit('Virement ' . $communication, 45.00);
        $this->assertSame(1, $this->service->pendingCounts($this->accountId, $this->scoutYearId, Role::INTENDANT)['cross_account']);

        $this->movement($this->accountId, '2026-02-20', -45.00, 'Transfert ' . $communication);
        $this->movement($this->otherAccountId, '2026-02-20', 45.00, 'Transfert ' . $communication);

        $here = $this->build();
        $this->assertSame([], $here['cross_account']['received_here']);
        $this->assertSame([], $here['orphans']);
        $this->assertSame(0, $this->service->pendingCounts($this->accountId, $this->scoutYearId, Role::INTENDANT)['cross_account']);
        $there = $this->service->build($this->otherAccountId, $this->scoutYearId, Role::INTENDANT);
        $this->assertSame([], $there['cross_account']['paid_elsewhere']);
        $this->assertSame([], $there['cross_account']['received_here']);
    }

    /** The other account stops being asked about as soon as the money has left this one. */
    public function testAReceivableIsNoLongerReportedPaidElsewhereOnceThatMoneyLeft(): void
    {
        $communication = '+++123/4567/89012+++';
        $this->receivable('Solo', 4500, $communication);
        $this->movement($this->otherAccountId, '2026-02-18', 45.00, 'Virement ' . $communication);
        $this->assertCount(1, $this->build()['cross_account']['paid_elsewhere']);

        $this->movement($this->otherAccountId, '2026-02-18', -45.00, 'Transfert ' . $communication);

        $this->assertSame([], $this->build()['cross_account']['paid_elsewhere']);
    }

    /**
     * @return iterable<string, array{string, float, string}>
     */
    public static function debitsThatAnswerNothing(): iterable
    {
        yield 'a partial transfer' => ['2026-02-20', -44.99, 'Transfert +++123/4567/89041+++'];
        yield 'a debit dated before the payment' => ['2026-02-17', -45.00, 'Transfert +++123/4567/89041+++'];
        yield 'a debit without the communication' => ['2026-02-20', -45.00, 'Transfert interne'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('debitsThatAnswerNothing')]
    public function testTheSignalStaysWhenTheDebitDoesNotAnswerIt(string $date, float $amount, string $label): void
    {
        $this->receivables->create('finance', 1, $this->otherAccountId, 4500, '+++123/4567/89041+++', null, $this->memberIds['Solo']);
        $this->movement($this->accountId, '2026-02-18', 45.00, 'Virement +++123/4567/89041+++');

        $this->movement($this->accountId, $date, $amount, $label);

        $this->assertCount(1, $this->build()['cross_account']['received_here']);
    }

    public function testTheSignalStaysWhenTheReceivableWasPaidAnotherWay(): void
    {
        $communication = '+++123/4567/89041+++';
        $this->receivables->create('finance', 1, $this->otherAccountId, 4500, $communication, null, $this->memberIds['Solo']);
        $this->credit('Virement ' . $communication, 45.00);
        $this->movement($this->otherAccountId, '2026-02-19', 45.00, 'En main propre ' . $communication);

        $this->assertCount(1, $this->build()['cross_account']['received_here']);
    }

    public function testOneDebitAnswersOnlyOneOfTwoPayments(): void
    {
        $communication = '+++123/4567/89041+++';
        $this->receivables->create('finance', 1, $this->otherAccountId, 4500, $communication, null, $this->memberIds['Solo']);
        $first = $this->movement($this->accountId, '2026-02-18', 45.00, 'Virement ' . $communication);
        $second = $this->movement($this->accountId, '2026-02-19', 45.00, 'Encore ' . $communication);

        $this->movement($this->accountId, '2026-02-20', -45.00, 'Transfert ' . $communication);

        $left = $this->build()['cross_account']['received_here'];
        $this->assertSame([$second], array_column($left, 'transaction_id'), "the older one ({$first}) is answered");
    }

    /** A large debit is kept for the large payment, whatever their order. */
    public function testEachPaymentTakesTheSmallestDebitThatCoversIt(): void
    {
        $communication = '+++123/4567/89041+++';
        $this->receivables->create('finance', 1, $this->otherAccountId, 4500, $communication, null, $this->memberIds['Solo']);
        $this->movement($this->accountId, '2026-02-18', 20.00, 'Acompte ' . $communication);
        $this->movement($this->accountId, '2026-02-19', 50.00, 'Solde ' . $communication);
        $this->movement($this->accountId, '2026-02-20', -50.00, 'Transfert ' . $communication);
        $this->movement($this->accountId, '2026-02-21', -20.00, 'Transfert ' . $communication);

        $this->assertSame([], $this->build()['cross_account']['received_here']);
    }

    public function testADepartedMemberIsStillNamedHere(): void
    {
        $this->receivable('Solo', 4500, '+++123/4567/89012+++');
        $this->pdo->exec('UPDATE member_years SET is_active = 0');
        $this->movement($this->otherAccountId, '2026-02-18', 45.00, 'Virement +++123/4567/89012+++');

        $this->assertSame('Roskam Timéo', $this->build()['cross_account']['paid_elsewhere'][0]['name']);
    }

    private function movement(int $accountId, string $date, float $amount, string $label): int
    {
        return $this->transactions->create(
            $accountId,
            $this->scoutYearId,
            'REF-' . uniqid('', true),
            $date,
            $label,
            $amount,
            null,
            null,
            'import',
            null
        );
    }

    /**
     * The symmetric signal, and the deliberate exception to the account
     * partition: date, amount, account name — and nothing else. Without
     * it, this treasurer would chase a family that has already paid.
     */
    public function testAReceivableOfThisAccountPaidElsewhereIsReportedToo(): void
    {
        $this->receivable('Solo', 4500, '+++123/4567/89012+++');
        $this->transactions->create(
            $this->otherAccountId, $this->scoutYearId, 'REF-X', '2026-02-18',
            'Virement +++123/4567/89012+++', 45.00, null, null, 'import', null
        );

        $view = $this->build();

        $this->assertCount(1, $view['cross_account']['paid_elsewhere']);
        $signal = $view['cross_account']['paid_elsewhere'][0];
        $this->assertSame('Compte Louveteaux', $signal['other_account']);
        $this->assertSame(4500, $signal['amount_cents']);
        $this->assertSame('2026-02-18', $signal['date']);
        // Nothing about the other account's own movement beyond that.
        $this->assertSame(
            ['receivable_id', 'name', 'amount_cents', 'date', 'other_account'],
            array_keys($signal)
        );
    }

    /**
     * Nothing is imputed across accounts, ever: the receivable stays
     * unpaid until the money physically arrives here.
     */
    public function testNothingIsAllocatedAcrossTheTwoAccounts(): void
    {
        $id = $this->receivable('Solo', 4500, '+++123/4567/89012+++');
        $this->transactions->create(
            $this->otherAccountId, $this->scoutYearId, 'REF-X', '2026-02-18',
            'Virement +++123/4567/89012+++', 45.00, null, null, 'import', null
        );

        $this->build();

        $this->assertSame(ReceivableSettlement::STATUS_UNPAID, $this->settlement($id)->status);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receivable_allocations')->fetchColumn());
    }

    // ── the account partition ───────────────────────────────────────────

    public function testAnAccountTheViewerCannotSeeIsRefused(): void
    {
        $this->pdo->exec("UPDATE finance_accounts SET role_min_view = 'admin' WHERE id = {$this->accountId}");

        $this->expectException(FinanceException::class);
        $this->service->build($this->accountId, $this->scoutYearId, Role::INTENDANT);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    /**
     * Issue #1442: a surplus that arrived on a purged movement still
     * shows, and is still refundable, but no transfer is offered for it —
     * a transfer draws on movements and would be refused.
     */
    public function testASurplusFrozenByThePurgeIsShownButNotOfferedForATransfer(): void
    {
        $solo = $this->receivable('Solo', 3825, '+++123/4567/89012+++');
        $this->receivables->addPurgedAllocations($solo, 3825, 675, 0);

        $view = $this->build();

        $this->assertCount(1, $view['overpaid']);
        $this->assertSame(675, $view['overpaid'][0]['amount_overpaid']);
        $this->assertSame(0, $view['overpaid'][0]['amount_transferable']);
        $this->assertSame(
            [['transaction_id' => null, 'date' => null, 'amount_cents' => 4500, 'is_refund' => false, 'is_purged' => true]],
            $view['overpaid'][0]['instalments'],
            'the instalments still account for the 45 € received'
        );
    }

    /**
     * A credit naming a receivable raised more than a scout year after it is
     * left to a treasurer (issue #2019), so it must be on the screen.
     */
    public function testACreditTooOldForTheReceivableItNamesWaitsForATreasurer(): void
    {
        $this->receivable('Lucie', 4500, '+++100/0000/00197+++');
        $movement = $this->transactions->create(
            $this->accountId,
            $this->scoutYearId,
            null,
            '2015-03-15',
            'Virement +++100/0000/00197+++',
            45.0,
            null,
            null,
            'import',
            null
        );

        $view = $this->build();

        $this->assertSame([$movement], array_column($view['orphans'], 'transaction_id'));
        $this->assertStringContainsString('plus d\'un an scout', $view['orphans'][0]['reason']);
        $this->assertSame([], $view['overpaid']);
    }

    /**
     * Issue #2060: two communications on one credit that can settle neither
     * receivable — nothing to split, nobody's trop-perçu, so it waits under
     * « Non imputés » instead of showing nowhere.
     */
    public function testACreditNamingTwoReceivablesAtZeroWaitsForATreasurer(): void
    {
        $this->receivable('Lucie', 0, '+++100/0000/00197+++');
        $this->receivable('Solo', 0, '+++100/0000/00288+++');
        $movement = $this->credit('Virement +++100/0000/00197+++ +++100/0000/00288+++', 45.00);

        $view = $this->build();

        $this->assertSame([$movement], array_column($view['orphans'], 'transaction_id'));
        $this->assertStringContainsString('plusieurs créances', $view['orphans'][0]['reason']);
        $this->assertSame([], $view['overpaid']);
        $this->assertSame([], $view['split']);
    }

    public function testACreditNamingTwoReceivablesAlreadySettledWaitsOnceAndSettledCreditsStayOut(): void
    {
        $this->receivable('Lucie', 4500, '+++100/0000/00197+++');
        $this->receivable('Solo', 4500, '+++100/0000/00288+++');
        $this->credit('Virement +++100/0000/00197+++', 45.00);
        $this->credit('Virement +++100/0000/00288+++', 45.00);
        $this->assertSame([], $this->build()['orphans']);

        $again = $this->credit('Virement +++100/0000/00197+++ +++100/0000/00288+++', 45.00);

        $this->assertSame([$again], array_column($this->build()['orphans'], 'transaction_id'));
    }

    private function build(): array
    {
        return $this->service->build($this->accountId, $this->scoutYearId, Role::INTENDANT);
    }

    private function receivable(string $firstName, int $amountCents, string $communication): int
    {
        return $this->receivables->create(
            'finance',
            count($this->receivables->findByAccountId($this->accountId)) + 1,
            $this->accountId,
            $amountCents,
            $communication,
            null,
            $this->memberIds[$firstName]
        );
    }

    private function credit(string $label, float $amount): int
    {
        return $this->transactions->create(
            $this->accountId,
            $this->scoutYearId,
            null,
            '2026-02-18',
            $label,
            $amount,
            null,
            null,
            'import',
            null
        );
    }

    private function settlement(int $receivableId): ReceivableSettlement
    {
        $receivable = $this->receivables->findById($receivableId);
        self::assertNotNull($receivable);

        return $this->allocations->settlementFor($receivable);
    }

    private function createMember(string $firstName, string $lastName, string $street, string $number): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
        $stmt->execute(['D-' . $firstName]);
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, is_active)
             VALUES (?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $memberId,
            $this->scoutYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'),
            $this->encryption->encrypt($lastName, 'member_years.last_name'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        // The household is the ADDRESS: written through the application's
        // own normalizer and blind index, so a fixture cannot quietly
        // group people the running site would not.
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_addresses (member_year_id, address_type, street_encrypted, number_encrypted, postal_code_encrypted, city_encrypted, address_normalized_blind_index)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberYearId,
            'Domicile',
            $this->encryption->encrypt($street, 'member_addresses.street'),
            $this->encryption->encrypt($number, 'member_addresses.number'),
            $this->encryption->encrypt('1348', 'member_addresses.postal_code'),
            $this->encryption->encrypt('Ottignies', 'member_addresses.city'),
            $this->encryption->blindIndex(AddressNormalizer::normalize($street, $number, null, '1348'), 'address'),
        ]);

        return $memberId;
    }
}
