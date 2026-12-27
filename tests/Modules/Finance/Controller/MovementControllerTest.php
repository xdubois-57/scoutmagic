<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\SectionService;
use Core\Config\ScoutYearService;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\Finance\Controller\MovementController;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\FinanceService;
use Modules\Finance\Service\ReceiptService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Tests\TestTwig;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MovementControllerTest extends TestCase
{
    private \PDO $pdo;
    private MovementController $controller;
    private TransactionRepository $transactionRepository;
    private AccountRepository $accountRepository;
    private FiscalYearRepository $fiscalYearRepository;
    private CategoryRepository $categoryRepository;
    private TransactionAttachmentRepository $transactionAttachmentRepository;
    private int $accountId;
    private int $fiscalYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
);

        $this->accountRepository = new AccountRepository($this->pdo, $encryption);
        $this->transactionRepository = new TransactionRepository($this->pdo, $encryption);
        $this->fiscalYearRepository = new FiscalYearRepository($this->pdo, new \Core\Config\ScoutYearService($this->pdo));
        $this->categoryRepository = new CategoryRepository($this->pdo);
        $attachmentRepository = new AttachmentRepository($this->pdo, $encryption);
        $transactionAttachmentRepository = new TransactionAttachmentRepository($this->pdo);
        $this->transactionAttachmentRepository = $transactionAttachmentRepository;
        $journalService = new JournalService(new JournalRepository($this->pdo));

        $checkpointRepository = new \Modules\Finance\Repository\BalanceCheckpointRepository($this->pdo);
        $balanceService = new \Modules\Finance\Service\BalanceService($checkpointRepository, $this->transactionRepository);
        $categoryRuleRepository = new \Modules\Finance\Repository\CategoryRuleRepository($this->pdo);
        $settingService = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $accountTransferCategoryService = new \Modules\Finance\Service\AccountTransferCategoryService(
            $this->categoryRepository, $categoryRuleRepository, $this->transactionRepository
        );
        $financeService = new FinanceService(
            $this->accountRepository, $this->categoryRepository, $this->fiscalYearRepository, $sectionService, $this->transactionRepository, $balanceService,
            $settingService, $categoryRuleRepository, $accountTransferCategoryService,
            new \Modules\Finance\Service\AccountVisibility(
                // No badge assigned in these fixtures, so the treasurer
                // rule is off and the module behaves exactly as it did
                // before it existed — which is what these tests assert.
                \Modules\Finance\Service\TreasurerScope::systemCaller()
            )
        );
        $fileStorage = new EncryptedFileStorageService(new FileRepository($this->pdo), $encryption, sys_get_temp_dir() . '/finance_movement_test_' . uniqid());
        $receiptService = new ReceiptService($attachmentRepository, $this->accountRepository, $transactionAttachmentRepository, $fileStorage, $this->transactionRepository);
        $receiptExtractionService = new \Modules\Finance\Service\ReceiptExtractionService(
            new \Core\Scheduler\SchedulerService(new \Core\Scheduler\SchedulerRepository($this->pdo)), null
        );

        $moduleViews = dirname(__DIR__, 4) . '/modules/finance/views';
        $twig = TestTwig::create(['finance' => $moduleViews]);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'intendant');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/finance/movements');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        $this->controller = new MovementController(
            $twig, $financeService, $this->transactionRepository, $this->categoryRepository, $this->fiscalYearRepository,
            $attachmentRepository, $transactionAttachmentRepository, $receiptService,
            FinanceTestHelper::movementDescriptions($this->pdo, $encryption), $journalService
        );

        $accountId = $this->accountRepository->create('Compte', Account::TYPE_BANK, null, 'BE00000000000001', 'Titulaire', 'intendant');
        $this->accountRepository->update($accountId, 'Compte', Account::TYPE_BANK, null, 'BE00000000000001', 'Titulaire', 'intendant');
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")->execute([$accountId]);
        $this->accountId = $accountId;

        $this->fiscalYearId = $this->fiscalYearRepository->findCurrent()->id;

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'intendant@test.be', 'intendant');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    private function createTransaction(string $date, float $amount, string $label, ?int $categoryId = null): int
    {
        return $this->transactionRepository->create(
            $this->accountId, $this->fiscalYearId, 'ref-' . uniqid(), $date, $label, $amount, $categoryId, null, Transaction::SOURCE_MANUAL, null
        );
    }

    public function testListDefaultsToCurrentFiscalYear(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Achat A');
        $otherYearId = FinanceTestHelper::createScoutYear($this->pdo, '2020-2021', '2020-09-01', '2021-08-31');
        $this->transactionRepository->create($this->accountId, $otherYearId, 'ref-old', '2025-10-01', 'Achat ancien exercice', -5.0, null, null, Transaction::SOURCE_MANUAL, null);

        $response = $this->controller->list(new Request('GET', '/finance/movements', [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Achat A', $response->getBody());
        $this->assertStringNotContainsString('Achat ancien exercice', $response->getBody());
    }

    /**
     * Regression: the pagination and XLSX-export links omitted
     * fiscal_year_id when the filter was "Tous les exercices", but list()
     * reads a *missing* parameter as "the current exercice" and only the
     * literal 'all' as "every exercice" — so page 2 (and the export)
     * silently dropped back to the current year.
     */
    public function testPaginationLinksKeepTheAllFiscalYearsFilter(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Achat A');
        $otherYearId = FinanceTestHelper::createScoutYear($this->pdo, '2020-2021', '2020-09-01', '2021-08-31');
        $this->transactionRepository->create($this->accountId, $otherYearId, 'ref-old', '2025-10-01', 'Achat ancien exercice', -5.0, null, null, Transaction::SOURCE_MANUAL, null);

        $response = $this->controller->list(
            new Request('GET', '/finance/movements', ['fiscal_year_id' => 'all'], [], [], []),
            []
        );

        $this->assertStringContainsString('fiscal_year_id=all', $response->getBody());
    }

    /**
     * Regression: the search term was concatenated into the query string
     * unencoded, so an '&' (or '#', '+') in it truncated every pagination
     * and export link.
     */
    public function testPaginationLinksUrlEncodeTheSearchTerm(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Foo & Bar');

        $response = $this->controller->list(
            new Request('GET', '/finance/movements', ['q' => 'Foo & Bar'], [], [], []),
            []
        );

        $body = $response->getBody();
        $this->assertStringContainsString('q=Foo%20%26%20Bar', $body);
        $this->assertStringNotContainsString('q=Foo & Bar', $body);
    }

    public function testExportXlsxReturnsAValidSpreadsheetForTheFilteredMovements(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Achat A');
        $this->createTransaction('2026-10-02', -15.0, 'Achat B');

        $response = $this->controller->exportXlsx(new Request('GET', '/finance/movements/export', ['account_id' => (string) $this->accountId], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->getHeaders()['Content-Type']);
        // XLSX files are zip containers — the magic bytes are a cheap,
        // reliable structural check without needing a full reader.
        $this->assertStringStartsWith("PK\x03\x04", $response->getBody());
    }

    /**
     * A bank-statement label is free text an outsider controls (the
     * communication of an incoming transfer), so a leading '=' must be
     * exported as text, never a live formula in the treasurer's XLSX.
     */
    public function testExportedMovementLabelsAreTextNotFormulas(): void
    {
        $this->createTransaction('2026-10-01', -20.0, '=HYPERLINK("https://evil.example","x")');

        $response = $this->controller->exportXlsx(
            new Request('GET', '/finance/movements/export', ['account_id' => (string) $this->accountId], [], [], []),
            []
        );

        $tmp = tempnam(sys_get_temp_dir(), 'fin_export_') . '.xlsx';
        file_put_contents($tmp, $response->getBody());
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet();
        @unlink($tmp);

        // Column 2 = Description (built from that label), column 3 = Libellé.
        foreach ([2, 3] as $column) {
            $cell = $sheet->getCell([$column, 2]);
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $cell->getDataType());
            $this->assertSame('=HYPERLINK("https://evil.example","x")', $cell->getValue());
        }
    }

    /**
     * The export carries the same human description as the list (issue
     * #838) beside the bank's own label, kept for audit.
     */
    public function testTheExportCarriesTheHumanDescriptionBesideTheBankLabel(): void
    {
        $categoryId = $this->categoryRepository->create('Camps');
        $this->createTransaction('2026-10-01', 45.0, '+++123/4567/89002+++', $categoryId);

        $response = $this->controller->exportXlsx(
            new Request('GET', '/finance/movements/export', ['account_id' => (string) $this->accountId], [], [], []),
            []
        );
        $tmp = tempnam(sys_get_temp_dir(), 'fin_export_') . '.xlsx';
        file_put_contents($tmp, $response->getBody());
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet();
        @unlink($tmp);

        $this->assertSame(['Date', 'Description', 'Libellé'], [
            $sheet->getCell([1, 1])->getValue(), $sheet->getCell([2, 1])->getValue(), $sheet->getCell([3, 1])->getValue(),
        ]);
        $this->assertSame('Paiement non imputé — Camps', $sheet->getCell([2, 2])->getValue());
        $this->assertSame('+++123/4567/89002+++', $sheet->getCell([3, 2])->getValue());
    }

    public function testListAllFiscalYearsWhenRequested(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Achat A');
        $otherYearId = FinanceTestHelper::createScoutYear($this->pdo, '2020-2021', '2020-09-01', '2021-08-31');
        $this->transactionRepository->create($this->accountId, $otherYearId, 'ref-old', '2025-10-01', 'Achat ancien exercice', -5.0, null, null, Transaction::SOURCE_MANUAL, null);

        $response = $this->controller->list(new Request('GET', '/finance/movements', ['fiscal_year_id' => 'all'], [], [], []), []);

        $this->assertStringContainsString('Achat A', $response->getBody());
        $this->assertStringContainsString('Achat ancien exercice', $response->getBody());
    }

    public function testListFiltersByCategory(): void
    {
        $categoryId = $this->categoryRepository->create('Alimentation');
        $this->createTransaction('2026-10-01', -20.0, 'Delhaize', $categoryId);
        $this->createTransaction('2026-10-02', -10.0, 'Colruyt', null);

        $response = $this->controller->list(new Request('GET', '/finance/movements', ['category_id' => (string) $categoryId], [], [], []), []);

        $this->assertStringContainsString('Delhaize', $response->getBody());
        $this->assertStringNotContainsString('Colruyt', $response->getBody());
    }

    public function testListFiltersBySearchText(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Delhaize Bruxelles');
        $this->createTransaction('2026-10-02', -10.0, 'Colruyt Ottignies');

        $response = $this->controller->list(new Request('GET', '/finance/movements', ['q' => 'delhaize'], [], [], []), []);

        $this->assertStringContainsString('Delhaize Bruxelles', $response->getBody());
        $this->assertStringNotContainsString('Colruyt Ottignies', $response->getBody());
    }

    public function testListMarksUncategorizedMovements(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Achat sans catégorie', null);

        $response = $this->controller->list(new Request('GET', '/finance/movements', [], [], [], []), []);

        $body = $response->getBody();
        $this->assertMatchesRegularExpression('/<span class="badge [^"]*">\s*À catégoriser\s*<\/span>/u', $body);
        $this->assertStringNotContainsString('table-warning', $body);
        $this->assertStringNotContainsString('bg-warning-subtle', $body);
    }

    public function testListCategoryFilterNoneShowsOnlyUncategorizedMovements(): void
    {
        $categoryId = $this->categoryRepository->create('Alimentation');
        $this->createTransaction('2026-10-01', -20.0, 'Delhaize', $categoryId);
        $this->createTransaction('2026-10-02', -10.0, 'Colruyt', null);

        $response = $this->controller->list(new Request('GET', '/finance/movements', ['category_id' => 'none'], [], [], []), []);

        $this->assertStringContainsString('Colruyt', $response->getBody());
        $this->assertStringNotContainsString('Delhaize', $response->getBody());
    }

    public function testListDoesNotRenderExerciceColumn(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Achat A');

        $response = $this->controller->list(new Request('GET', '/finance/movements', [], [], [], []), []);

        $this->assertStringNotContainsString('<th>Exercice</th>', $response->getBody());
    }

    public function testListRowsCarryMovementDetailsAsDataAttributes(): void
    {
        $categoryId = $this->categoryRepository->create('Alimentation');
        $id = $this->createTransaction('2026-10-01', -20.0, 'Achat détaillé', $categoryId);
        $this->transactionRepository->updateEditableFields($id, $categoryId, 'Un commentaire', $this->fiscalYearId);

        $response = $this->controller->list(new Request('GET', '/finance/movements', [], [], [], []), []);
        $body = $response->getBody();

        $this->assertStringContainsString('data-id="' . $id . '"', $body);
        $this->assertStringContainsString('data-category-id="' . $categoryId . '"', $body);
        $this->assertStringContainsString('data-comment="Un commentaire"', $body);
        $this->assertStringContainsString('data-fiscal-year-id="' . $this->fiscalYearId . '"', $body);
    }

    public function testListShowsAutoBadgeForAutomaticallyCategorizedMovement(): void
    {
        $categoryId = $this->categoryRepository->create('Alimentation');
        $id = $this->transactionRepository->create(
            $this->accountId, $this->fiscalYearId, 'ref-auto', '2026-10-01', 'Achat auto', -20.0, $categoryId, null,
            Transaction::SOURCE_MANUAL, null, null, null, null, Transaction::CATEGORY_SOURCE_AUTO
        );

        $response = $this->controller->list(new Request('GET', '/finance/movements', [], [], [], []), []);
        $body = $response->getBody();

        $this->assertStringContainsString('data-category-source="auto"', $body);
        $this->assertStringContainsString('>Auto<', $body);
        $this->assertStringContainsString('data-id="' . $id . '"', $body);
    }

    public function testListDoesNotShowAutoBadgeForManuallyCategorizedMovement(): void
    {
        $categoryId = $this->categoryRepository->create('Alimentation');
        $this->createTransaction('2026-10-01', -20.0, 'Achat manuel', $categoryId);

        $response = $this->controller->list(new Request('GET', '/finance/movements', [], [], [], []), []);
        $body = $response->getBody();

        $this->assertStringNotContainsString('>Auto<', $body);
    }

    public function testListRendersAccountFilterDropdown(): void
    {
        $response = $this->controller->list(new Request('GET', '/finance/movements', [], [], [], []), []);

        $this->assertStringContainsString('id="filter-account"', $response->getBody());
        $this->assertStringContainsString('name="account_id"', $response->getBody());
    }

    /**
     * Issue #2159 — the « Compte » filter and the page title show a section's
     * default account by the section's current name; the option still
     * carries the account id, so the same movements come back.
     */
    public function testTheAccountFilterShowsTheSectionsNameForItsDefaultAccount(): void
    {
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('BAL', 'Baladins', 10)");
        $this->pdo->prepare("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('SV025B1', ?, 'Dauphins')")
            ->execute([(int) $this->pdo->lastInsertId()]);
        $sectionAccount = $this->accountRepository->create(
            'SV025B1', Account::TYPE_BANK, (int) $this->pdo->lastInsertId(), null, null, 'intendant', isDefault: true
        );
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")->execute([$sectionAccount]);
        $this->transactionRepository->create(
            $sectionAccount, $this->fiscalYearId, 'ref-dauphins', '2026-10-01', 'Achat des Dauphins', -12.0, null, null,
            Transaction::SOURCE_MANUAL, null
        );

        $body = $this->controller->list(
            new Request('GET', '/finance/movements', ['account_id' => (string) $sectionAccount], [], [], []),
            []
        )->getBody();

        $this->assertMatchesRegularExpression('#<option value="' . $sectionAccount . '"[^>]*>\s*Dauphins\s*</option>#', $body);
        $this->assertStringContainsString('<h2 class="h5 mb-3">Dauphins</h2>', $body);
        $this->assertStringNotContainsString('SV025B1', $body);
        $this->assertStringContainsString('Achat des Dauphins', $body);
    }

    public function testListRowsCarryCounterpartyAndExtraDetailsAsDataAttributes(): void
    {
        $id = $this->transactionRepository->create(
            $this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'Achat', -20.0, null, null,
            Transaction::SOURCE_IMPORT, null, 'Jean Dupont', 'BE00000000000009', 'Type : Virement en euros'
        );

        $response = $this->controller->list(new Request('GET', '/finance/movements', [], [], [], []), []);
        $body = $response->getBody();

        $this->assertStringContainsString('data-counterparty-name="Jean Dupont"', $body);
        $this->assertStringContainsString('data-counterparty-account="BE00000000000009"', $body);
        $this->assertStringContainsString('data-extra-details="Type : Virement en euros"', $body);
    }

    public function testSearchOrdersByMostRecentWhenQueryGiven(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Delhaize Bruxelles');
        $this->createTransaction('2026-10-10', -5.0, 'Delhaize Ottignies');

        $response = $this->controller->search(new Request('GET', '/finance/movements/search', ['q' => 'Delhaize'], [], [], []), []);
        $data = json_decode($response->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertCount(2, $data['movements']);
        $this->assertSame('Delhaize Ottignies', $data['movements'][0]['label']);
        $this->assertSame('Delhaize Bruxelles', $data['movements'][1]['label']);
    }

    public function testSearchWithoutQueryButNearDateReturnsClosestMovementsFirst(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Loin');
        $this->createTransaction('2026-10-14', -5.0, 'Proche');
        $this->createTransaction('2026-10-31', -5.0, 'Très loin');

        $response = $this->controller->search(new Request('GET', '/finance/movements/search', ['near_date' => '2026-10-15'], [], [], []), []);
        $data = json_decode($response->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertSame('Proche', $data['movements'][0]['label']);
    }

    public function testSearchWithMalformedNearDateFallsBackGracefully(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Achat');

        $response = $this->controller->search(new Request('GET', '/finance/movements/search', ['near_date' => 'not-a-date'], [], [], []), []);
        $data = json_decode($response->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertCount(1, $data['movements']);
    }

    public function testSearchExcludesIncomeMovements(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Achat Delhaize');
        $this->createTransaction('2026-10-02', 50.0, 'Cotisation Delhaize');

        $response = $this->controller->search(new Request('GET', '/finance/movements/search', ['q' => 'Delhaize'], [], [], []), []);
        $data = json_decode($response->getBody(), true);

        $this->assertCount(1, $data['movements']);
        $this->assertSame('Achat Delhaize', $data['movements'][0]['label']);
    }

    public function testSearchWithoutQueryOrNearDateReturnsUpToTwenty(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->createTransaction('2026-10-' . str_pad((string) (($i % 28) + 1), 2, '0', STR_PAD_LEFT), -1.0, "Achat {$i}");
        }

        $response = $this->controller->search(new Request('GET', '/finance/movements/search', [], [], [], []), []);
        $data = json_decode($response->getBody(), true);

        $this->assertCount(20, $data['movements']);
    }

    private function jsonRequest(string $method, array $data): Request
    {
        $request = new RequestWithInput($method, '/finance/movements/1', [], [], [], [], json_encode($data));
        return $request;
    }

    private function csrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        return $token;
    }

    public function testUpdateChangesCategoryCommentAndFiscalYear(): void
    {
        $categoryId = $this->categoryRepository->create('Alimentation');
        $newFiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2027-2028', '2027-09-01', '2028-08-31');
        $id = $this->createTransaction('2026-10-01', -20.0, 'Achat', null);

        $token = $this->csrfToken();
        $response = $this->controller->update(
            $this->jsonRequest('PATCH', ['category_id' => $categoryId, 'comment' => 'Remboursé', 'fiscal_year_id' => $newFiscalYearId, '_csrf_token' => $token]),
            ['id' => (string) $id]
        );

        $this->assertSame(200, $response->getStatusCode());
        $transaction = $this->transactionRepository->findById($id);
        $this->assertSame($categoryId, $transaction->categoryId);
        $this->assertSame('Remboursé', $transaction->comment);
        $this->assertSame($newFiscalYearId, $transaction->fiscalYearId);
    }

    public function testUpdateNeverTouchesAmountDateLabelOrBankReference(): void
    {
        $id = $this->createTransaction('2026-10-01', -20.0, 'Libellé original');
        $before = $this->transactionRepository->findById($id);

        $token = $this->csrfToken();
        $this->controller->update(
            $this->jsonRequest('PATCH', ['amount' => -999.0, 'transaction_date' => '2020-01-01', 'label' => 'Hacked', 'bank_reference' => 'HACKED', '_csrf_token' => $token]),
            ['id' => (string) $id]
        );

        $after = $this->transactionRepository->findById($id);
        $this->assertSame($before->amount, $after->amount);
        $this->assertSame($before->transactionDate, $after->transactionDate);
        $this->assertSame($before->label, $after->label);
        $this->assertSame($before->bankReference, $after->bankReference);
    }

    public function testUpdateRejectsInvalidCategory(): void
    {
        $id = $this->createTransaction('2026-10-01', -20.0, 'Achat');

        $token = $this->csrfToken();
        $response = $this->controller->update(
            $this->jsonRequest('PATCH', ['category_id' => 9999, '_csrf_token' => $token]),
            ['id' => (string) $id]
        );

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testUpdateRejectsInvalidFiscalYear(): void
    {
        $id = $this->createTransaction('2026-10-01', -20.0, 'Achat');

        $token = $this->csrfToken();
        $response = $this->controller->update(
            $this->jsonRequest('PATCH', ['fiscal_year_id' => 9999, '_csrf_token' => $token]),
            ['id' => (string) $id]
        );

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * A movement moved into a long-closed fiscal year went at the next
     * monthly purge, its receipts with it (#1533): further back than the
     * previous year is refused, and a change of year is journaled.
     */
    public function testUpdateRefusesAFiscalYearBeforeThePreviousOne(): void
    {
        $id = $this->createTransaction('2026-10-01', -20.0, 'Achat');
        $oldYearId = FinanceTestHelper::createScoutYear($this->pdo, '2010-2011', '2010-09-01', '2011-08-31');

        $response = $this->controller->update(
            $this->jsonRequest('PATCH', ['fiscal_year_id' => $oldYearId, '_csrf_token' => $this->csrfToken()]),
            ['id' => (string) $id]
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame($this->fiscalYearId, $this->transactionRepository->findById($id)?->fiscalYearId);
    }

    public function testTheEditDialogOffersNoFiscalYearUpdateWouldRefuse(): void
    {
        $this->createTransaction('2026-10-01', -20.0, 'Achat');
        $previous = ScoutYearService::previousLabel(ScoutYearService::labelForDate(new \DateTimeImmutable()));
        $beforeThat = ScoutYearService::previousLabel($previous);
        $yearIds = [];
        foreach ([$beforeThat, $previous] as $label) {
            $start = substr($label, 0, 4) . '-09-01';
            $end = substr($label, 5, 4) . '-08-31';
            $yearIds[$label] = $this->pdo->query("SELECT id FROM scout_years WHERE label = '{$label}'")->fetchColumn()
                ?: FinanceTestHelper::createScoutYear($this->pdo, $label, $start, $end);
        }

        $body = $this->controller->list(new Request('GET', '/finance/movements', [], [], [], []), [])->getBody();

        $this->assertMatchesRegularExpression(
            '/<option value="' . $yearIds[$beforeThat] . '"[^>]* disabled[^>]*>' . $beforeThat . '</',
            $body,
            'Listed, so a movement already there shows its year, but not selectable.'
        );
        $this->assertMatchesRegularExpression(
            '/<option value="' . $yearIds[$previous] . '">' . $previous . '</',
            $body
        );
    }

    public function testUpdateMovesAMovementToThePreviousFiscalYearAndJournalsIt(): void
    {
        $id = $this->createTransaction('2026-10-01', -20.0, 'Achat');
        $previousLabel = \Core\Config\ScoutYearService::previousLabel(
            \Core\Config\ScoutYearService::labelForDate(new \DateTimeImmutable())
        );
        $previousId = (new \Core\Config\ScoutYearService($this->pdo))->ensureYear($previousLabel);

        $response = $this->controller->update(
            $this->jsonRequest('PATCH', ['fiscal_year_id' => $previousId, '_csrf_token' => $this->csrfToken()]),
            ['id' => (string) $id]
        );

        $this->assertSame(200, $response->getStatusCode());
        $context = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'movement_updated'")
            ->fetchColumn();
        $this->assertSame(
            ['transaction_id' => $id, 'from_fiscal_year_id' => $this->fiscalYearId, 'to_fiscal_year_id' => $previousId],
            json_decode((string) $context, true)
        );
    }

    public function testUpdateKeepsAnOlderMovementInTheYearItAlreadyHas(): void
    {
        $oldYearId = FinanceTestHelper::createScoutYear($this->pdo, '2010-2011', '2010-09-01', '2011-08-31');
        $id = $this->transactionRepository->create(
            $this->accountId,
            $oldYearId,
            'ref-old',
            '2010-10-01',
            'Ancien',
            -5.0,
            null,
            null,
            Transaction::SOURCE_MANUAL,
            null
        );

        $response = $this->controller->update(
            $this->jsonRequest('PATCH', [
                'comment' => 'Vérifié',
                'fiscal_year_id' => $oldYearId,
                '_csrf_token' => $this->csrfToken(),
            ]),
            ['id' => (string) $id]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Vérifié', $this->transactionRepository->findById($id)?->comment);
    }

    public function testUpdateRejectsInvalidCsrfToken(): void
    {
        $this->csrfToken();
        $id = $this->createTransaction('2026-10-01', -20.0, 'Achat');

        $response = $this->controller->update(
            $this->jsonRequest('PATCH', ['comment' => 'x', '_csrf_token' => 'bad-token']),
            ['id' => (string) $id]
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testUpdateReturns404ForUnknownMovement(): void
    {
        $token = $this->csrfToken();
        $response = $this->controller->update(
            $this->jsonRequest('PATCH', ['comment' => 'x', '_csrf_token' => $token]),
            ['id' => '9999']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testUpdateRejectsAccessBelowAccountRoleFloor(): void
    {
        $restrictedAccountId = $this->accountRepository->create('Compte restreint', Account::TYPE_BANK, null, 'BE00000000000002', 'Titulaire', 'admin');
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")->execute([$restrictedAccountId]);
        $id = $this->transactionRepository->create($restrictedAccountId, $this->fiscalYearId, 'ref-x', '2026-10-01', 'Achat', -20.0, null, null, Transaction::SOURCE_MANUAL, null);

        $token = $this->csrfToken();
        $response = $this->controller->update(
            $this->jsonRequest('PATCH', ['comment' => 'x', '_csrf_token' => $token]),
            ['id' => (string) $id]
        );

        // 404 rather than 403 (#219): an account this session may not open
        // answers exactly as a movement that does not exist, so walking the
        // ids tells nobody which ones are real.
        $this->assertSame(404, $response->getStatusCode());
    }

    public function testAttachmentsIncludesReceiptSuggestedAmountLabelAndDescription(): void
    {
        $transactionId = $this->createTransaction('2026-10-01', -12.5, 'Achat');

        $stmt = $this->pdo->prepare(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes) VALUES ('a.pdf', 'a.pdf', 'application/pdf', 100)"
        );
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();

        $attachmentRepository = new AttachmentRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $attachmentId = $attachmentRepository->create($this->accountId, $fileId, 'application/pdf', 'facture.pdf', 12.5, '2026-10-01', null, 1);
        $attachmentRepository->updateSuggestedLabel($attachmentId, 'Delhaize');
        $attachmentRepository->updateSuggestedDescription($attachmentId, 'Achat de fournitures de bureau');
        (new TransactionAttachmentRepository($this->pdo))->associate($transactionId, $attachmentId);

        $response = $this->controller->attachments(new Request('GET', '/finance/movements/' . $transactionId . '/attachments', [], [], [], []), ['id' => (string) $transactionId]);
        $data = json_decode($response->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertCount(1, $data['attachments']);
        $this->assertSame(12.5, $data['attachments'][0]['suggested_amount']);
        $this->assertSame('Delhaize', $data['attachments'][0]['suggested_label']);
        $this->assertSame('Achat de fournitures de bureau', $data['attachments'][0]['suggested_description']);
    }

    private function tmpPdfFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'movement_receipt_test_');
        file_put_contents($path, '%PDF-1.4 fake receipt content');
        return $path;
    }

    private function fileUploadRequest(int $transactionId, string $tmpPath, string $csrf): Request
    {
        $request = new RequestWithInput('POST', '/finance/movements/' . $transactionId . '/attachments', [], ['_csrf_token' => $csrf], [], [], files: [[
            'name' => basename($tmpPath),
            'tmp_name' => $tmpPath,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tmpPath),
            'type' => 'application/pdf',
        ]]);
        return $request;
    }

    public function testUploadAttachmentCreatesAndAssociatesReceipt(): void
    {
        $transactionId = $this->createTransaction('2026-10-01', -12.5, 'Achat');
        $token = $this->csrfToken();

        $response = $this->controller->uploadAttachment(
            $this->fileUploadRequest($transactionId, $this->tmpPdfFile(), $token),
            ['id' => (string) $transactionId]
        );
        $data = json_decode($response->getBody(), true);

        $this->assertTrue($data['success']);
        $attachments = $this->transactionAttachmentRepository->findAttachmentIdsForTransaction($transactionId);
        $this->assertCount(1, $attachments);
        $this->assertSame($data['attachment_id'], $attachments[0]);
    }

    public function testUploadAttachmentRejectsInvalidCsrfToken(): void
    {
        $transactionId = $this->createTransaction('2026-10-01', -12.5, 'Achat');
        $this->csrfToken();

        $response = $this->controller->uploadAttachment(
            $this->fileUploadRequest($transactionId, $this->tmpPdfFile(), 'bad-token'),
            ['id' => (string) $transactionId]
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertCount(0, $this->transactionAttachmentRepository->findAttachmentIdsForTransaction($transactionId));
    }

    public function testUploadAttachmentRejectsUnknownMovement(): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->uploadAttachment(
            $this->fileUploadRequest(9999, $this->tmpPdfFile(), $token),
            ['id' => '9999']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testUploadAttachmentRefusesAFileThatIsNotAReceiptAndWritesNothing(): void
    {
        $transactionId = $this->createTransaction('2026-10-01', -12.5, 'Achat');
        $token = $this->csrfToken();
        // Declared as a PDF by the browser, detected as plain text: the
        // detection is what the allowlist judges.
        $path = tempnam(sys_get_temp_dir(), 'movement_receipt_test_');
        file_put_contents($path, "Ceci n'est pas un reçu.\n");

        $response = $this->controller->uploadAttachment(
            $this->fileUploadRequest($transactionId, $path, $token),
            ['id' => (string) $transactionId]
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['success' => false, 'error' => 'Type de fichier non autorisé : text/plain.'],
            json_decode($response->getBody(), true)
        );
        $this->assertCount(0, $this->transactionAttachmentRepository->findAttachmentIdsForTransaction($transactionId));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_attachments')->fetchColumn());
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'receipt_uploaded'")
                ->fetchColumn()
        );
        @unlink($path);
    }
}
