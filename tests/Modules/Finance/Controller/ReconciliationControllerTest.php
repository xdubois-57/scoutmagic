<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Request;
use Core\Import\MemberYearRepository;
use Core\Member\AddressNormalizer;
use Core\Member\Household\HouseholdRepository;
use Core\Member\Household\HouseholdService;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\Finance\Controller\ReconciliationController;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\CategoryRuleRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\ReceivableAllocationRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AccountTransferCategoryService;
use Modules\Finance\Service\AccountVisibility;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Service\FinanceJournal;
use Modules\Finance\Service\FinanceService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Modules\Finance\Service\ReceivableAllocationService;
use Modules\Finance\Service\ReceivableSettlement;
use Modules\Finance\Service\ReconciliationService;
use Modules\Finance\Service\SepaQrCodeService;
use Modules\Finance\Service\TreasurerScope;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\TestTwig;
use Twig\Environment;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ReconciliationControllerTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private ReconciliationController $controller;
    private ExpectedReceivableRepository $receivables;
    private TransactionRepository $transactions;
    private ReceivableAllocationService $allocations;
    private int $accountId;
    private int $scoutYearId;
    /** @var array<string, int> */
    private array $memberIds = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accountRepository = new AccountRepository($this->pdo, $this->encryption);
        $this->transactions = new TransactionRepository($this->pdo, $this->encryption);
        $this->receivables = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $this->allocations = FinanceTestHelper::allocationService($this->pdo, $this->encryption, $this->receivables);

        $categoryRepository = new CategoryRepository($this->pdo);
        $categoryRuleRepository = new CategoryRuleRepository($this->pdo);
        $scoutYearService = new ScoutYearService($this->pdo);
        $accountVisibility = new AccountVisibility(TreasurerScope::systemCaller());

        $financeService = new FinanceService(
            $accountRepository,
            $categoryRepository,
            new FiscalYearRepository($this->pdo, $scoutYearService),
            new SectionService(
    new SectionRepository(Connection::withPdo($this->pdo)),
    new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption, new MemberBadgeRepository($this->pdo))
),
            $this->transactions,
            new BalanceService(new BalanceCheckpointRepository($this->pdo), $this->transactions),
            new SettingService(new SettingRepository($this->pdo)),
            $categoryRuleRepository,
            new AccountTransferCategoryService($categoryRepository, $categoryRuleRepository, $this->transactions),
            $accountVisibility
        );

        $memberService = new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
);

        $this->controller = new ReconciliationController(
            $this->twig(),
            new ReconciliationService(
                $this->receivables,
                new ReceivableAllocationRepository($this->pdo),
                $this->transactions,
                $accountRepository,
                $accountVisibility,
                $this->allocations,
                $memberService,
                new HouseholdService(new HouseholdRepository($this->pdo, $this->encryption))
            ),
            $this->allocations,
            $this->receivables,
            $financeService,
            $memberService,
            new \Core\ScoutYear\ScoutYearResolver(
                $scoutYearService,
                new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo)),
                new \Core\Import\MemberYearRepository($this->pdo)
            ),
            new SepaQrCodeService(),
            new \Modules\Finance\Service\ReceivableSearchService(
                $this->receivables,
                new ReceivableAllocationRepository($this->pdo),
                $accountRepository,
                $accountVisibility,
                static fn (array $memberIds): array => $memberService->findNamesForMembers($memberIds)
            ),
            new FinanceJournal(new JournalService(new JournalRepository($this->pdo)))
        );

        $this->accountId = $accountRepository->create('Compte Unité', Account::TYPE_BANK, null, 'BE71096123456769', 'Unité SV025', 'intendant');
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")->execute([$this->accountId]);

        $currentStart = (int) substr(ScoutYearService::labelForDate(new \DateTimeImmutable()), 0, 4);
        $this->scoutYearId = FinanceTestHelper::createScoutYear(
            $this->pdo,
            $currentStart . '-' . ($currentStart + 1),
            $currentStart . '-09-01',
            ($currentStart + 1) . '-08-31',
            true
        );

        foreach (['Lucie', 'Antoine'] as $firstName) {
            $this->memberIds[$firstName] = $this->createMember($firstName, 'Vandenbrande');
        }

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'intendant@test.be', 'intendant');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    // ── the screen ──────────────────────────────────────────────────────

    public function testTheScreenRendersWithNothingToReconcile(): void
    {
        $response = $this->controller->index($this->get(), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Paiements à traiter', $response->getBody());
    }

    public function testTheSplitTabProposesTheHouseholdsOtherReceivables(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->credit('VANDENBRANDE M +++123/4567/89012+++', 90.00);

        $response = $this->controller->index($this->get(['tab' => 'split']), []);

        $body = $response->getBody();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Vandenbrande Antoine', $body);
        $this->assertStringContainsString('Imputer', $body);
    }

    public function testTheCrossAccountTabInsistsOnTheOriginalCommunication(): void
    {
        $this->pdo->exec("INSERT INTO finance_accounts (name, account_type, status) VALUES ('Compte Louveteaux', 'bank', 'active')");
        $otherAccountId = (int) $this->pdo->lastInsertId();
        $this->receivables->create('finance', 99, $otherAccountId, 4500, '+++123/4567/89041+++', null, $this->memberIds['Lucie']);
        $this->credit('Virement +++123/4567/89041+++', 45.00);

        $body = $this->controller->index($this->get(['tab' => 'cross_account']), [])->getBody();

        $this->assertStringContainsString("Reprenez la communication d'origine", $body);
        $this->assertStringContainsString('+++123/4567/89041+++', $body);
        $this->assertStringContainsString('mouvement interne', $body);
    }

    /**
     * The overpaid tab offers the household's other receivables, and each
     * option says what is still owed on it — the figure a treasurer picks
     * on. It is rendered through `|money_cents` like every other displayed
     * amount, so this pins the rendered string rather than the filter:
     * the label read "45,00 €" before that conversion and must still.
     */
    public function testTheOverpaidTabNamesWhatIsStillOwedOnEachOtherReceivable(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->credit('VANDENBRANDE M +++123/4567/89012+++', 45.00);
        $this->credit('VANDENBRANDE M encore +++123/4567/89012+++', 15.00);

        $body = $this->controller->index($this->get(['tab' => 'overpaid']), [])->getBody();

        $this->assertStringContainsString('Imputer sur une autre créance du foyer', $body);
        $this->assertStringContainsString('Vandenbrande Antoine — reste 45,00 €', $body);
    }

    // ── the gestures ────────────────────────────────────────────────────

    public function testConfirmingASplitAllocatesEachShare(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $transactionId = $this->credit('VANDENBRANDE M +++123/4567/89012+++', 90.00);
        $this->allocations->reconcileAccount($this->accountId);

        $response = $this->controller->applySplit(
            new Request('POST', '/x', [], [
                '_csrf_token' => $this->csrfToken(),
                'account_id' => (string) $this->accountId,
                'amount' => [(string) $antoine => '45,00'],
            ], [], []),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $this->settlement($lucie)->status);
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $this->settlement($antoine)->status);
    }

    public function testAttachingAnOrphanCreditSettlesTheReceivable(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('DUPONT J « cotisation »', 45.00);

        $this->controller->attach(
            new Request('POST', '/x', [], [
                '_csrf_token' => $this->csrfToken(),
                'account_id' => (string) $this->accountId,
                'receivable_id' => (string) $lucie,
                'amount' => '45,00',
            ], [], []),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(ReceivableSettlement::STATUS_PAID, $this->settlement($lucie)->status);
    }

    public function testNothingIsAttachedWithoutAValidCsrfToken(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('DUPONT J « cotisation »', 45.00);

        $this->controller->attach(
            new Request('POST', '/x', [], [
                '_csrf_token' => 'wrong',
                'account_id' => (string) $this->accountId,
                'receivable_id' => (string) $lucie,
                'amount' => '45,00',
            ], [], []),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(ReceivableSettlement::STATUS_UNPAID, $this->settlement($lucie)->status);
    }

    /**
     * « Ce paiement ne correspond pas à une créance ScoutMagic » takes the
     * credit off « Non imputés » for good (issue #837).
     */
    public function testDeclaringAnOrphanNoReceivableTakesItOffTheTab(): void
    {
        $transactionId = $this->credit('VIREMENT +++999/8888/77758+++', 45.00);
        $this->assertStringContainsString(
            'Ce paiement ne correspond pas à une créance ScoutMagic',
            $this->controller->index($this->get(['tab' => 'orphans']), [])->getBody()
        );

        $response = $this->controller->declareNotAReceivable(
            new Request('POST', '/x', [], [
                '_csrf_token' => $this->csrfToken(),
                'account_id' => (string) $this->accountId,
            ], [], []),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(
            '/finance/reconciliation?account_id=' . $this->accountId . '&tab=orphans',
            $response->getHeaders()['Location'] ?? null
        );
        $this->assertStringContainsString(
            'Non imputés (0)',
            $this->controller->index($this->get(['tab' => 'orphans']), [])->getBody()
        );
    }

    /**
     * « Rattacher à une créance → » from « Mouvements »: a credit this
     * screen leaves out (no structured communication) opens on « Non
     * imputés » with the attach form, and without the dismiss button —
     * it was never waiting here.
     */
    public function testACreditOpenedFromMovementsShowsItsAttachForm(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('DUPONT J « cotisation Léa »', 45.00);

        $body = $this->controller->index($this->get(['transaction_id' => (string) $transactionId]), [])->getBody();

        $this->assertStringContainsString('/finance/reconciliation/attach/' . $transactionId, $body);
        $this->assertStringContainsString('Choisissez la créance que ce paiement règle.', $body);
        $this->assertStringNotContainsString('/finance/reconciliation/not-a-receivable/' . $transactionId, $body);
        $this->assertStringContainsString('Non imputés (0)', $body, 'it is shown, not counted');
    }

    public function testAListedOrphanOpenedFromMovementsIsShownOnce(): void
    {
        $transactionId = $this->credit('VIREMENT +++999/8888/77758+++', 45.00);

        $body = $this->controller->index($this->get(['transaction_id' => (string) $transactionId]), [])->getBody();

        $this->assertSame(1, substr_count($body, 'action="/finance/reconciliation/attach/' . $transactionId . '"'));
        $this->assertStringContainsString('/finance/reconciliation/not-a-receivable/' . $transactionId, $body);
    }

    /**
     * Every split proposal offers a second way out — « Rembourser
     * plutôt », declared on the receivable the transfer named.
     */
    public function testASplitProposalOffersToRefundInstead(): void
    {
        $lucie = $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $transactionId = $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);

        $body = $this->controller->index($this->get(['tab' => 'split']), [])->getBody();

        $this->assertStringContainsString('form="split-refund-' . $transactionId . '"', $body);
        $this->assertMatchesRegularExpression(
            '#action="/finance/reconciliation/overpaid/' . $lucie . '"\s+id="split-refund-' . $transactionId . '"#',
            $body
        );
        $this->assertStringContainsString('Rembourser plutôt', $body);
    }

    public function testNothingIsDeclaredWithoutAValidCsrfToken(): void
    {
        $transactionId = $this->credit('VIREMENT +++999/8888/77758+++', 45.00);

        $this->controller->declareNotAReceivable(
            new Request('POST', '/x', [], [
                '_csrf_token' => 'wrong',
                'account_id' => (string) $this->accountId,
            ], [], []),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertStringContainsString(
            'Non imputés (1)',
            $this->controller->index($this->get(['tab' => 'orphans']), [])->getBody()
        );
    }

    public function testDeclaringASurplusOwedBackChangesTheStateAndNotTheMoney(): void
    {
        $lucie = $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->allocations->reconcileAccount($this->accountId);

        $this->controller->resolveOverpayment(
            new Request('POST', '/x', [], [
                '_csrf_token' => $this->csrfToken(),
                'account_id' => (string) $this->accountId,
                'action' => 'refund',
            ], [], []),
            ['receivableId' => (string) $lucie]
        );

        $settlement = $this->settlement($lucie);
        $this->assertSame(ReceivableSettlement::REFUND_REQUESTED, $settlement->refundState);
        $this->assertSame(675, $settlement->amountOverpaidCents);
    }

    public function testMovingASurplusOntoASiblingClearsIt(): void
    {
        $lucie = $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->allocations->reconcileAccount($this->accountId);

        $this->controller->resolveOverpayment(
            new Request('POST', '/x', [], [
                '_csrf_token' => $this->csrfToken(),
                'account_id' => (string) $this->accountId,
                'action' => 'transfer',
                'target_receivable_id' => (string) $antoine,
                'amount' => '6,75',
            ], [], []),
            ['receivableId' => (string) $lucie]
        );

        $this->assertSame(0, $this->settlement($lucie)->amountOverpaidCents);
        $this->assertSame(675, $this->settlement($antoine)->amountAllocatedCents);
    }

    // ── the refusals ────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $body
     */
    private function post(array $body): Request
    {
        return new Request('POST', '/x', [], $body + [
            '_csrf_token' => $this->csrfToken(),
            'account_id' => (string) $this->accountId,
        ], [], []);
    }

    private function allocationCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receivable_allocations')->fetchColumn();
    }

    public function testASplitWithNoLineFilledInSaysSoAndAllocatesNothing(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('DUPONT J « cotisation »', 90.00);
        \Core\Http\FlashMessage::get();

        $response = $this->controller->applySplit(
            $this->post(['amount' => ['1' => '0,00']]),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(
            '/finance/reconciliation?account_id=' . $this->accountId . '&tab=split',
            $response->getHeaders()['Location'] ?? null
        );
        $this->assertSame(
            ['type' => 'error', 'message' => 'Indiquez au moins une créance à couvrir.'],
            \Core\Http\FlashMessage::get()
        );
        $this->assertSame(0, $this->allocationCount());
    }

    /**
     * Counted as zero, the unreadable share was dropped while the page
     * announced the payment had been split (#2152).
     */
    public function testOneUnreadableShareStopsTheWholeSplit(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $transactionId = $this->credit('DUPONT J « cotisation »', 90.00);
        \Core\Http\FlashMessage::get();

        $this->controller->applySplit(
            $this->post(['amount' => [(string) $lucie => '45,00', (string) $antoine => '0,005']]),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(
            [
                'type' => 'error',
                'message' => 'Le montant « 0,005 » n\'est pas lisible : écrivez-le comme 1234,56.',
            ],
            \Core\Http\FlashMessage::get()
        );
        $this->assertSame(0, $this->allocationCount());
    }

    public function testANegativeShareStopsTheWholeSplit(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $transactionId = $this->credit('DUPONT J « cotisation »', 90.00);
        \Core\Http\FlashMessage::get();

        $this->controller->applySplit(
            $this->post(['amount' => [(string) $lucie => '45,00', (string) $antoine => '-5']]),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertStringContainsString('négative', (string) (\Core\Http\FlashMessage::get()['message'] ?? ''));
        $this->assertSame(0, $this->allocationCount());
    }

    public function testAnAmbiguousAmountAttachesNothing(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('DUPONT J « cotisation »', 45.00);
        \Core\Http\FlashMessage::get();

        $this->controller->attach(
            $this->post(['receivable_id' => (string) $lucie, 'amount' => '1.045']),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(
            [
                'type' => 'error',
                'message' => 'Le montant « 1.045 » peut se lire de deux façons : écrivez 1045 ou 1,05.',
            ],
            \Core\Http\FlashMessage::get()
        );
        $this->assertSame(0, $this->allocationCount());
    }

    public function testAnUnreadableAmountMovesNoSurplus(): void
    {
        $lucie = $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->allocations->reconcileAccount($this->accountId);
        \Core\Http\FlashMessage::get();

        $this->controller->resolveOverpayment(
            $this->post(['action' => 'transfer', 'target_receivable_id' => (string) $antoine, 'amount' => '6 ou 7']),
            ['receivableId' => (string) $lucie]
        );

        $this->assertStringContainsString(
            '« 6 ou 7 » n\'est pas lisible',
            (string) (\Core\Http\FlashMessage::get()['message'] ?? '')
        );
        $this->assertSame(675, $this->settlement($lucie)->amountOverpaidCents);
        $this->assertSame(0, $this->settlement($antoine)->amountAllocatedCents);
    }

    public function testAttachingMoreThanTheReceivableStillAwaitsIsRefusedAndAttachesNothing(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('DUPONT J « cotisation »', 90.00);
        \Core\Http\FlashMessage::get();

        $response = $this->controller->attach(
            $this->post(['receivable_id' => (string) $lucie, 'amount' => '90,00']),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(
            '/finance/reconciliation?account_id=' . $this->accountId . '&tab=orphans',
            $response->getHeaders()['Location'] ?? null
        );
        $this->assertSame(
            [
                'type' => 'error',
                'message' => 'Cette créance n\'attend plus que 45,00 €. Une créance n\'absorbe jamais plus que ce '
                    . 'qu\'elle doit : le surplus reste non imputé et apparaît en trop-perçu.',
            ],
            \Core\Http\FlashMessage::get()
        );
        $this->assertSame(0, $this->allocationCount());
        $this->assertSame(ReceivableSettlement::STATUS_UNPAID, $this->settlement($lucie)->status);
    }

    public function testADebitCannotBeDeclaredNoReceivable(): void
    {
        $transactionId = $this->credit('Achat Colruyt', -45.00);
        \Core\Http\FlashMessage::get();

        $response = $this->controller->declareNotAReceivable(
            $this->post([]),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(
            '/finance/reconciliation?account_id=' . $this->accountId . '&tab=orphans',
            $response->getHeaders()['Location'] ?? null
        );
        $this->assertSame(
            ['type' => 'error', 'message' => "Ce mouvement est un débit : il n'attend aucune créance."],
            \Core\Http\FlashMessage::get()
        );
        $this->assertNull($this->transactions->findById($transactionId)?->notAReceivableAt);
    }

    public function testARefundCannotBeRequestedOnAReceivableWithNoSurplus(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        \Core\Http\FlashMessage::get();

        $response = $this->controller->resolveOverpayment(
            $this->post(['action' => 'refund']),
            ['receivableId' => (string) $lucie]
        );

        $this->assertSame(
            '/finance/reconciliation?account_id=' . $this->accountId . '&tab=overpaid',
            $response->getHeaders()['Location'] ?? null
        );
        $this->assertSame(
            ['type' => 'error', 'message' => 'Cette créance ne porte aucun trop-perçu à rembourser.'],
            \Core\Http\FlashMessage::get()
        );
        $this->assertNotSame(ReceivableSettlement::REFUND_REQUESTED, $this->settlement($lucie)->refundState);
        $requested = $this->pdo->prepare('SELECT refund_requested_at FROM finance_expected_receivables WHERE id = ?');
        $requested->execute([$lucie]);
        $this->assertNull($requested->fetchColumn());
    }

    // ── the journal (issue #1455) ───────────────────────────────────────

    /**
     * @return list<array{user_account_id: int, context: array<string, mixed>, raw: string}>
     */
    private function allocationLines(): array
    {
        $rows = $this->pdo->query(
            "SELECT level, user_account_id, description, context FROM event_log "
            . "WHERE category = 'finance' AND event_type = 'allocation_changed' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(function (array $row): array {
            $this->assertSame('info', $row['level']);
            $raw = $row['description'] . ' ' . $row['context'];
            // Never a name, a label or a communication (ARCHITECTURE.md §8.6).
            foreach (['Vandenbrande', 'Lucie', 'Antoine', 'DUPONT', 'VANDENBRANDE', '123/4567', 'cotisation'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $raw);
            }

            return [
                'user_account_id' => (int) $row['user_account_id'],
                'context' => (array) json_decode((string) $row['context'], true),
                'raw' => $raw,
            ];
        }, $rows);
    }

    public function testAttachingIsJournaled(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $transactionId = $this->credit('DUPONT J « cotisation »', 45.00);

        $this->controller->attach(
            $this->post(['receivable_id' => (string) $lucie, 'amount' => '45,00']),
            ['transactionId' => (string) $transactionId]
        );

        $lines = $this->allocationLines();
        $this->assertCount(1, $lines);
        $this->assertSame(1, $lines[0]['user_account_id']);
        $this->assertSame(
            ['action' => 'allocate', 'transaction_id' => $transactionId, 'receivable_id' => $lucie, 'amount_cents' => 4500],
            $lines[0]['context']
        );
    }

    public function testASplitIsJournaledOneLinePerShare(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $transactionId = $this->credit('VANDENBRANDE M +++123/4567/89012+++', 90.00);

        $this->controller->applySplit(
            $this->post(['amount' => [(string) $lucie => '45,00', (string) $antoine => '45,00']]),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(
            [
                ['action' => 'split', 'transaction_id' => $transactionId, 'receivable_id' => $lucie, 'amount_cents' => 4500],
                ['action' => 'split', 'transaction_id' => $transactionId, 'receivable_id' => $antoine, 'amount_cents' => 4500],
            ],
            array_column($this->allocationLines(), 'context')
        );
    }

    public function testDeclaringNoReceivableIsJournaled(): void
    {
        $transactionId = $this->credit('VIREMENT +++999/8888/77758+++', 45.00);

        $this->controller->declareNotAReceivable($this->post([]), ['transactionId' => (string) $transactionId]);

        $this->assertSame(
            [['action' => 'not_a_receivable', 'transaction_id' => $transactionId, 'receivable_id' => null, 'amount_cents' => null]],
            array_column($this->allocationLines(), 'context')
        );
    }

    public function testRequestingARefundIsJournaled(): void
    {
        $lucie = $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->allocations->reconcileAccount($this->accountId);

        $this->controller->resolveOverpayment($this->post(['action' => 'refund']), ['receivableId' => (string) $lucie]);

        $this->assertSame(
            [['action' => 'refund', 'transaction_id' => null, 'receivable_id' => $lucie, 'amount_cents' => null]],
            array_column($this->allocationLines(), 'context')
        );
    }

    public function testMovingASurplusIsJournaledWithItsTarget(): void
    {
        $lucie = $this->receivable('Lucie', 3825, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $this->credit('Virement arrondi +++123/4567/89012+++', 45.00);
        $this->allocations->reconcileAccount($this->accountId);

        $this->controller->resolveOverpayment(
            $this->post(['action' => 'transfer', 'target_receivable_id' => (string) $antoine, 'amount' => '6,75']),
            ['receivableId' => (string) $lucie]
        );

        $this->assertSame(
            [[
                'action' => 'transfer',
                'transaction_id' => null,
                'receivable_id' => $lucie,
                'amount_cents' => 675,
                'target_receivable_id' => $antoine,
            ]],
            array_column($this->allocationLines(), 'context')
        );
    }

    /**
     * A refused gesture — and one rolled back half-way, the split whose
     * second line overflows — leaves no line: nothing changed.
     */
    public function testARefusedOrRolledBackGestureIsNotJournaled(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $antoine = $this->receivable('Antoine', 4500, '+++123/4567/89025+++');
        $transactionId = $this->credit('DUPONT J « cotisation »', 90.00);
        $debitId = $this->credit('Achat Colruyt', -45.00);

        $this->controller->attach(
            $this->post(['receivable_id' => (string) $lucie, 'amount' => '90,00']),
            ['transactionId' => (string) $transactionId]
        );
        $this->controller->applySplit(
            $this->post(['amount' => [(string) $lucie => '45,00', (string) $antoine => '60,00']]),
            ['transactionId' => (string) $transactionId]
        );
        $this->controller->declareNotAReceivable($this->post([]), ['transactionId' => (string) $debitId]);
        $this->controller->resolveOverpayment($this->post(['action' => 'refund']), ['receivableId' => (string) $lucie]);
        $this->controller->attach(
            new Request('POST', '/x', [], [
                '_csrf_token' => 'wrong',
                'account_id' => (string) $this->accountId,
                'receivable_id' => (string) $lucie,
                'amount' => '45,00',
            ], [], []),
            ['transactionId' => (string) $transactionId]
        );

        $this->assertSame(0, $this->allocationCount());
        $this->assertSame([], $this->allocationLines());
    }

    // ── the QR ──────────────────────────────────────────────────────────

    /**
     * The QR asks for what is STILL DUE. Asking for the original amount
     * again would manufacture the surplus the rest of this screen exists
     * to clear up.
     */
    public function testTheQrAsksForWhatIsStillDueAndNamesTheMember(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->credit('Acompte +++123/4567/89012+++', 20.00);
        $this->allocations->reconcileAccount($this->accountId);

        $response = $this->controller->qr($this->get(), ['id' => (string) $lucie]);
        $body = $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('25,00', $body, 'the QR page shows the remaining amount');
        $this->assertStringNotContainsString('45,00 €</p>', $body, 'never the original amount as the headline');
        $this->assertStringContainsString('Lucie Vandenbrande', $body);
        $this->assertStringContainsString('data:image/png;base64,', $body);
        // The payment details are repeated in text: a QR that will not
        // scan must never leave somebody without a way to pay.
        $this->assertStringContainsString('+++123/4567/89012+++', $body);
        $this->assertStringContainsString('BE71', $body);
    }

    public function testASettledReceivableHasNoQrToShow(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->credit('Virement +++123/4567/89012+++', 45.00);
        $this->allocations->reconcileAccount($this->accountId);

        $body = $this->controller->qr($this->get(), ['id' => (string) $lucie])->getBody();

        // Twig escapes the apostrophe, so the assertion reads a stretch
        // without one rather than the sentence as written.
        $this->assertStringContainsString('pas de QR à montrer', $body);
    }

    public function testAReceivableOnAnAccountTheViewerCannotSeeIsANotFound(): void
    {
        $lucie = $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->pdo->exec("UPDATE finance_accounts SET role_min_view = 'admin' WHERE id = {$this->accountId}");

        $this->assertSame(404, $this->controller->qr($this->get(), ['id' => (string) $lucie])->getStatusCode());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * @param array<string, string> $query
     */
    private function get(array $query = []): Request
    {
        return new Request('GET', '/finance/reconciliation', $query + ['account_id' => (string) $this->accountId], [], [], []);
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

    private function createMember(string $firstName, string $lastName): int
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

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_addresses (member_year_id, address_type, street_encrypted, number_encrypted, postal_code_encrypted, city_encrypted, address_normalized_blind_index)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberYearId,
            'Domicile',
            $this->encryption->encrypt('Rue du Bois', 'member_addresses.street'),
            $this->encryption->encrypt('12', 'member_addresses.number'),
            $this->encryption->encrypt('1348', 'member_addresses.postal_code'),
            $this->encryption->encrypt('Ottignies', 'member_addresses.city'),
            $this->encryption->blindIndex(AddressNormalizer::normalize('Rue du Bois', '12', null, '1348'), 'address'),
        ]);

        return $memberId;
    }

    private function csrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        return $token;
    }

    private function twig(): Environment
    {
        $twig = TestTwig::create(['finance']);

        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'intendant');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/finance/reconciliation');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        return $twig;
    }
    // ── the four explanations, and the receivable picker ─────────────────

    /**
     * Two of the four rubrics explained themselves in an amber callout
     * and two in small grey text, and the difference said nothing: it
     * followed neither gravity nor urgency, only the order in which the
     * rubrics were written. A reader necessarily sees a hierarchy in it —
     * « celles-ci comptent, celles-là non » — and none of the four is an
     * error: they are four situations to look at.
     *
     * @return array<string, array{string}>
     */
    public static function tabProvider(): array
    {
        return [
            'à répartir' => ['split'],
            'non imputés' => ['orphans'],
            'trop-perçus' => ['overpaid'],
            'mauvais compte' => ['cross_account'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tabProvider')]
    public function testEveryTabExplainsItselfInTheSameCallout(string $tab): void
    {
        $body = $this->controller->index($this->get(['tab' => $tab]), [])->getBody();

        $this->assertStringContainsString('alert alert-warning mt-3', $body);
    }

    /**
     * « Non imputés » asked for the receivable's id, with the help text
     * « L'identifiant de la créance, repris dans l'export de la
     * campagne » — a page telling its reader to leave, open a
     * spreadsheet, find a line and come back with an integer.
     */
    public function testTheOrphansTabOffersASearchableReceivablePickerRatherThanAnIdField(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->credit('VIREMENT +++999/8888/77758+++', 45.00);

        $body = $this->controller->index($this->get(['tab' => 'orphans']), [])->getBody();

        $this->assertStringContainsString('receivable-picker', $body);
        $this->assertStringNotContainsString("L'identifiant de la créance", $body);
    }

    /**
     * A `row align-items-end` aligns the BOTTOMS of its columns, not its
     * controls, so anything under one field lifts that field's input out
     * of line with the amount beside it. That is exactly how the Créance
     * and Montant inputs came to sit on two different lines.
     */
    public function testNothingIsRenderedUnderTheReceivableFieldItself(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');
        $this->credit('VIREMENT +++999/8888/77758+++', 45.00);

        $body = $this->controller->index($this->get(['tab' => 'orphans']), [])->getBody();

        // The suggestions overlay rather than push: absolute, out of the
        // column's height (public/assets/css/components.css).
        $this->assertStringContainsString('receivable-picker__results', $body);

        // And the picker's own block ends at its hidden input — nothing
        // in flow after the control.
        $picker = substr($body, (int) strpos($body, 'receivable-picker" data-account-id'));
        $picker = substr($picker, 0, (int) strpos($picker, '</div>'));
        $this->assertStringNotContainsString('form-text', $picker);
    }

    public function testTheReceivablePickerAnswersWithTheAccountsOpenReceivables(): void
    {
        $this->receivable('Lucie', 4500, '+++123/4567/89012+++');

        $response = $this->controller->searchReceivables($this->get(['q' => 'Lucie']), []);
        $payload = json_decode($response->getBody(), true);

        $this->assertTrue($payload['success']);
        $this->assertCount(1, $payload['receivables']);
        $this->assertSame(4500, $payload['receivables'][0]['remaining_cents']);
    }

}
