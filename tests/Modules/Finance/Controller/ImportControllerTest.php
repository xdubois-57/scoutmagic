<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\SectionService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\Finance\Controller\ImportController;
use Modules\Finance\Parser\BankStatementParserFactory;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\AiCategorySuggestionRepository;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\StatementImportRepository;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AiCategorizationService;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Service\BulkCategorizationService;
use Modules\Finance\Service\CategoryRuleEngine;
use Modules\Finance\Repository\CategoryRuleRepository;
use Modules\Finance\Service\FinanceJournal;
use Modules\Finance\Service\FinanceService;
use Modules\Finance\Service\ReceivableAllocationService;
use Tests\Modules\Finance\Service\FailingAllocationService;
use Modules\Finance\Service\ImportService;
use Modules\Finance\Service\ReceiptMatchingService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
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
class ImportControllerTest extends TestCase
{
    private \PDO $pdo;
    private ImportController $controller;
    private AccountRepository $accountRepository;
    private BalanceCheckpointRepository $checkpointRepository;
    private int $accountId;
    private string $fixturePath;
    /** @var \Closure(): ImportController */
    private \Closure $controllerWithFailingReconcile;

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
        $transactionRepository = new TransactionRepository($this->pdo, $encryption);
        $this->checkpointRepository = new BalanceCheckpointRepository($this->pdo);
        $statementImportRepository = new StatementImportRepository($this->pdo);
        $fiscalYearRepository = new FiscalYearRepository($this->pdo, new \Core\Config\ScoutYearService($this->pdo));
        $categoryRepository = new CategoryRepository($this->pdo);
        $categoryRuleRepository = new CategoryRuleRepository($this->pdo);
        $ruleEngine = new CategoryRuleEngine($transactionRepository, $categoryRuleRepository);
        $balanceService = new BalanceService($this->checkpointRepository, $transactionRepository);
        $parserFactory = new BankStatementParserFactory();

        $settingService = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        // Far beyond the fixtures' fixed dates, whenever the suite runs (issue #2019).
        $settingService->register('finance_retention_years', '100', 'number', 'Durée de conservation', 'Test', 'finance');
        $accountTransferCategoryService = new \Modules\Finance\Service\AccountTransferCategoryService(
            $categoryRepository, $categoryRuleRepository, $transactionRepository
        );
        $financeService = new FinanceService(
            $this->accountRepository, $categoryRepository, $fiscalYearRepository, $sectionService, $transactionRepository, $balanceService,
            $settingService, $categoryRuleRepository, $accountTransferCategoryService,
            new \Modules\Finance\Service\AccountVisibility(
                // No badge assigned in these fixtures, so the treasurer
                // rule is off and the module behaves exactly as it did
                // before it existed — which is what these tests assert.
                \Modules\Finance\Service\TreasurerScope::systemCaller()
            )
        );
        $receiptMatchingService = new ReceiptMatchingService(
            new AttachmentRepository($this->pdo, $encryption), $transactionRepository, new TransactionAttachmentRepository($this->pdo),
            new JournalService(new JournalRepository($this->pdo))
        );
        $aiService = new AiCategorizationService(
            null, $categoryRepository, new AiCategorySuggestionRepository($this->pdo), new JournalService(new JournalRepository($this->pdo))
        );
        $bulkCategorizationService = new BulkCategorizationService(
            $transactionRepository, $ruleEngine, $aiService, $settingService, new SchedulerService(new SchedulerRepository($this->pdo))
        );
        $importServiceWith = fn (ReceivableAllocationService $allocations): ImportService => new ImportService(
            $this->pdo, $encryption, $parserFactory, $this->accountRepository, $transactionRepository,
            $this->checkpointRepository, $statementImportRepository, $fiscalYearRepository, $ruleEngine, $balanceService,
            $receiptMatchingService, $bulkCategorizationService, $allocations, $settingService,
            new FinanceJournal(new JournalService(new JournalRepository($this->pdo)))
        );
        $importService = $importServiceWith(FinanceTestHelper::allocationService($this->pdo, $encryption));

        $moduleViews = dirname(__DIR__, 4) . '/modules/finance/views';
        $twig = TestTwig::create(['finance' => $moduleViews]);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'intendant');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/finance/import');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        $this->controller = new ImportController($twig, $financeService, $importService, $parserFactory);
        $this->controllerWithFailingReconcile = fn (): ImportController => new ImportController(
            $twig,
            $financeService,
            $importServiceWith(new FailingAllocationService(
                new \Modules\Finance\Repository\ExpectedReceivableRepository($this->pdo, $encryption),
                new \Modules\Finance\Repository\ReceivableAllocationRepository($this->pdo),
                $transactionRepository,
                $this->accountRepository,
                new \Modules\Finance\Service\AccountVisibility(\Modules\Finance\Service\TreasurerScope::systemCaller())
            )),
            $parserFactory
        );

        $accountId = $this->accountRepository->create('Compte', Account::TYPE_BANK, null, 'BE00000000000001', 'Titulaire', 'intendant');
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")->execute([$accountId]);
        $this->accountId = $accountId;

        FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');

        $this->fixturePath = dirname(__DIR__, 3) . '/fixtures/finance/bnp_statement_sample.csv';

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'intendant@test.be', 'intendant');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    /**
     * Neither an account nor a format to choose: the file's own IBANs
     * decide where its lines go, and its structure what it is.
     */
    public function testTheFormOffersNeitherAnAccountNorAFormatToChoose(): void
    {
        $response = $this->controller->form(new Request('GET', '/finance/import', [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('name="account_id"', $response->getBody());
        $this->assertStringNotContainsString('name="bank_code"', $response->getBody());
        $this->assertStringContainsString('name="statement"', $response->getBody());
    }

    /**
     * The list of formats appears after a failed detection, and only then.
     */
    public function testAFileNoFormatRecognizesBringsTheFormBackWithTheFormatList(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'finance_upload_');
        file_put_contents($path, "Date;Montant\n01/10/2026;10,00\n");

        $response = $this->controller->upload($this->uploadRequest(null, $path, bankCode: ''), []);

        $this->assertStringContainsString('Nous n&#039;avons pas reconnu ce fichier', $response->getBody());
        $this->assertStringContainsString('name="bank_code"', $response->getBody());
        $this->assertStringContainsString('CODA (toutes les banques belges)', $response->getBody());
        $this->assertSame(0, $this->countTransactions());
    }

    public function testAFileIsImportedWithoutItsFormatBeingNamed(): void
    {
        $response = $this->controller->upload($this->uploadRequest(1000.0, $this->tmpCopyOfFixture(), bankCode: ''), []);

        $this->assertStringContainsString('/finance/movements?account_id=' . $this->accountId, $response->getBody());
        $this->assertGreaterThan(0, $this->countTransactions());
    }

    private function tmpCopyOfFixture(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'finance_upload_');
        copy($this->fixturePath, $path);
        return $path;
    }

    /**
     * A valid CSRF token in the session, matching what the form now sends
     * ({{ csrf_field() }} in @finance/import/form.html.twig).
     */
    private function csrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        return $token;
    }

    private function uploadRequest(?float $balance, string $tmpFilePath, ?string $csrfToken = null, string $bankCode = 'bnp'): Request
    {
        return new RequestWithInput('POST', '/finance/import', [], [
            '_csrf_token' => $csrfToken ?? $this->csrfToken(),
            'bank_code' => $bankCode,
            'balance' => $balance !== null ? (string) $balance : '',
        ], [], [], file: [
            'tmp_name' => $tmpFilePath,
            'name' => 'releve.csv',
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tmpFilePath),
        ]);
    }

    public function testUploadSucceedsAndDeletesTemporaryFile(): void
    {
        $tmp = $this->tmpCopyOfFixture();

        $response = $this->controller->upload($this->uploadRequest(1000.0, $tmp), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('nouvelle', $response->getBody());
        $this->assertFileDoesNotExist($tmp);
    }

    /** Issue #2073: each line without a reference is named, in French. */
    public function testTheResultNamesTheLinesLeftOut(): void
    {
        $body = $this->controller->upload($this->uploadRequest(1000.0, $this->csv([
            ['01/10/2026', '10,00', 'REFERENCE BANQUE : 1', 'Accepté'],
            ['02/10/2026', '1.095,50', 'VIREMENT', 'Accepté'],
            ['03/10/2026', '5,00', 'VIREMENT', 'Refusé'],
            ['03/10/2026', '6,00', 'VIREMENT', 'Refusé'],
            ['03/10/2026', '7,00', 'VIREMENT', '<b>Annulé</b>'],
        ])), [])->getBody();
        $text = (string) preg_replace('/\s+/u', ' ', $body);

        $this->assertStringContainsString('1 ligne(s) sans « REFERENCE BANQUE » n\'ont pas été importées', $text);
        $this->assertMatchesRegularExpression('/ligne 3 du fichier — 02\/10\/2026 — 1.095,50/u', $text);
        $this->assertStringContainsString('Exportez à nouveau le fichier', $text);
        $this->assertStringContainsString('2 lignes au statut « Refusé » n\'ont pas été importées', $text);
        $this->assertStringContainsString('&lt;b&gt;Annulé&lt;/b&gt; » n\'a pas été importée', $text);
        $this->assertSame(1, $this->countTransactions());
    }

    /** Issue #2159: the result names a section's account as every finance page does. */
    public function testTheResultNamesASectionsAccountByTheSectionsCurrentName(): void
    {
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('BAL', 'Baladins', 10)");
        $this->pdo->prepare("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('SV025B1', ?, 'Dauphins')")
            ->execute([(int) $this->pdo->lastInsertId()]);
        $this->pdo->prepare("UPDATE finance_accounts SET name = 'SV025B1', section_id = ?, is_default = 1 WHERE id = ?")
            ->execute([(int) $this->pdo->lastInsertId(), $this->accountId]);

        $body = $this->controller->upload($this->uploadRequest(1000.0, $this->csv([
            ['01/10/2026', '10,00', 'REFERENCE BANQUE : 1', 'Accepté'],
        ])), [])->getBody();

        $this->assertStringContainsString('<h2 class="h6 mb-2">Dauphins</h2>', $body);
        $this->assertStringNotContainsString('SV025B1', $body);
    }

    public function testTheResultSaysHowManyKnownLinesChangedDate(): void
    {
        $line = static fn (string $date): array => [$date, '95,00', 'REFERENCE BANQUE : 2', 'Accepté'];
        $first = ['02/10/2026', '-10,00', 'REFERENCE BANQUE : 1', 'Accepté'];
        $this->controller->upload($this->uploadRequest(1000.0, $this->csv([$first])), []);
        $this->controller->upload($this->uploadRequest(null, $this->csv([$line('03/10/2026')])), []);

        $body = $this->controller->upload($this->uploadRequest(null, $this->csv([$line('02/10/2026')])), [])->getBody();
        $text = (string) preg_replace('/\s+/u', ' ', $body);

        $this->assertStringContainsString('1 ligne déjà présente a changé de date', $text);
        $this->assertStringContainsString('Le solde saisi pour le 02/10/2026 a été ajusté de +95,00 €', $text);
    }

    public function testAStatementWithoutAnyReferenceIsSaidToBe(): void
    {
        $body = $this->controller->upload($this->uploadRequest(1000.0, $this->csv([
            ['02/10/2026', '95,00', 'VIREMENT', 'Accepté'],
        ])), [])->getBody();

        $this->assertStringContainsString('Aucune ligne de ce relevé ne porte de « REFERENCE BANQUE »', $body);
        $this->assertStringContainsString('ligne 2 du fichier', $body);
        $this->assertSame(0, $this->countTransactions());
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $rows date, amount, « Détails », « Statut »
     */
    private function csv(array $rows): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'finance_upload_');
        $lines = [strtok((string) file_get_contents($this->fixturePath), "\r\n")];
        foreach ($rows as [$date, $amount, $details, $status]) {
            $lines[] = implode(';', ['2026-', $date, $date, $amount, 'EUR', 'BE00000000000001', 'Virement', '', '',
                'Test', $details, $status, '']);
        }
        file_put_contents($path, implode("\r\n", $lines) . "\r\n");

        return $path;
    }

    /**
     * The file's IBAN (the fixture's BE00000000000001) belongs to no site
     * account: its lines are set aside and named, nothing is written.
     */
    public function testUploadReportsAnIbanNoAccountCarries(): void
    {
        $this->pdo->prepare('UPDATE finance_accounts SET iban_blind_index = NULL WHERE id = ?')->execute([$this->accountId]);

        $response = $this->controller->upload($this->uploadRequest(1000.0, $this->tmpCopyOfFixture()), []);

        $this->assertStringContainsString('BE00 0000 0000 0001', $response->getBody());
        $this->assertStringContainsString('aucun compte du site ne porte cet IBAN', $response->getBody());
        $this->assertStringContainsString("Aucun mouvement n'a été importé", $response->getBody());
        $this->assertSame(0, $this->countTransactions());
    }

    /**
     * The statement committed and the reconcile pass after it broke (issue
     * #1455): the result page renders, with its counts and a warning that
     * names the step — never an error page claiming the import failed —
     * and the journal says so at `error`.
     */
    public function testAFailureAfterTheCommitStillRendersTheResultWithAWarning(): void
    {
        $response = ($this->controllerWithFailingReconcile)()->upload(
            $this->uploadRequest(1000.0, $this->tmpCopyOfFixture()),
            []
        );

        $body = $response->getBody();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Les mouvements de ce relevé sont bien importés', $body);
        $this->assertStringContainsString('le rapprochement des paiements avec les créances', $body);
        $this->assertStringContainsString('/finance/movements?account_id=' . $this->accountId, $body);
        $this->assertGreaterThan(0, $this->countTransactions());

        $step = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'statement_import_followup_failed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $step);
        $this->assertSame('error', $step[0]['level']);
        $this->assertSame('reconcile', json_decode((string) $step[0]['context'], true)['step']);
    }

    public function testASuccessfulUploadIsJournaledWithoutTheFilesName(): void
    {
        $this->controller->upload($this->uploadRequest(1000.0, $this->tmpCopyOfFixture()), []);

        $line = $this->pdo->query(
            "SELECT level, user_account_id, description, context FROM event_log WHERE event_type = 'statement_imported'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $line);
        $this->assertSame(1, (int) $line[0]['user_account_id']);
        $this->assertStringNotContainsString('releve.csv', $line[0]['description'] . $line[0]['context']);
        $this->assertStringNotContainsString('BE00000000000001', $line[0]['description'] . $line[0]['context']);
    }

    public function testTheFormAndTheResultLeadToTheImportHistory(): void
    {
        $form = $this->controller->form(new Request('GET', '/finance/import', [], [], [], []), [])->getBody();
        $result = $this->controller->upload($this->uploadRequest(1000.0, $this->tmpCopyOfFixture()), [])->getBody();

        $this->assertStringContainsString('href="/finance/import/history"', $form);
        $this->assertStringContainsString('href="/finance/import/history"', $result);
    }

    /**
     * The history lists what an upload wrote, on the account it wrote to.
     */
    public function testTheHistoryListsTheAccountsImports(): void
    {
        $this->controller->upload($this->uploadRequest(1000.0, $this->tmpCopyOfFixture()), []);

        $response = $this->controller->history(
            new Request('GET', '/finance/import/history', ['account_id' => (string) $this->accountId], [], [], []),
            []
        );

        $body = $response->getBody();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Historique des imports', $body);
        $this->assertStringContainsString('releve.csv', $body);
        $this->assertStringContainsString('BNP Paribas Fortis', $body);
        $this->assertStringNotContainsString('Aucun relevé importé', $body);
    }

    public function testTheHistoryOfAnAccountWithNoImportSaysSo(): void
    {
        $body = $this->controller->history(new Request('GET', '/finance/import/history', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Aucun relevé importé sur ce compte pour le moment.', $body);
    }

    /** Issue #2113: typed again on the same file, the balance is corrected and the gap shown as for a CODA. */
    public function testALaterBalanceIsAcceptedAndItsGapShown(): void
    {
        $file = [['02/10/2026', '95,00', 'REFERENCE BANQUE : 2', 'Accepté']];
        $this->controller->upload($this->uploadRequest(1000.0, $this->csv($file)), []);

        $body = $this->controller->upload($this->uploadRequest(1234.5, $this->csv($file)), [])->getBody();

        $text = (string) preg_replace('/\s+/u', ' ', $body);
        $this->assertStringContainsString('Écart détecté entre le solde fourni et le solde calculé', $text);
        $this->assertStringContainsString('+234,50 €', $text);
    }

    /** « 1.234 » was read 1,23 €, and « 3.060,12 » 3,06 €: a reference is never a guess. */
    public function testAnUnreadableBalanceImportsNothing(): void
    {
        $file = $this->tmpCopyOfFixture();
        $request = new RequestWithInput('POST', '/finance/import', [], [
            '_csrf_token' => $this->csrfToken(), 'balance' => '1.234',
        ], [], [], file: [
            'tmp_name' => $file, 'name' => 'releve.csv', 'error' => UPLOAD_ERR_OK, 'size' => filesize($file),
        ]);

        $this->assertStringContainsString('n\'est pas lisible', html_entity_decode(
            $this->controller->upload($request, [])->getBody(),
            ENT_QUOTES
        ));
        $this->assertSame(0, $this->countTransactions());
    }

    public function testUploadRejectsMissingBalanceOnFirstImport(): void
    {
        $tmp = $this->tmpCopyOfFixture();
        $response = $this->controller->upload($this->uploadRequest(null, $tmp), []);

        $this->assertStringContainsString('obligatoire', $response->getBody());
    }

    /**
     * Regression: POST /finance/import used to accept a request with no
     * CSRF token at all — the only mutation endpoint in the module that
     * did (AGENTS.md security checklist #7).
     */
    public function testUploadRejectsAMissingCsrfToken(): void
    {
        $tmp = $this->tmpCopyOfFixture();
        $request = $this->uploadRequest(1000.0, $tmp, '');

        $response = $this->controller->upload($request, []);

        $this->assertStringContainsString('Votre session a expiré', $response->getBody());
        $this->assertSame(0, $this->countTransactions(), 'no movement may be imported without a valid token');
    }

    public function testUploadRejectsAForgedCsrfToken(): void
    {
        $tmp = $this->tmpCopyOfFixture();
        $this->csrfToken();
        $request = $this->uploadRequest(1000.0, $tmp, str_repeat('f', 64));

        $response = $this->controller->upload($request, []);

        $this->assertStringContainsString('Votre session a expiré', $response->getBody());
        $this->assertSame(0, $this->countTransactions());
    }

    /**
     * The route's role_min is 'intendant', but each account carries its own
     * role_min_view on top of it. With no account chosen any more, the
     * boundary moves into the import itself: a file whose IBAN belongs to an
     * admin-only account imports nothing — no movement, no checkpoint — and
     * says the account is out of reach, without naming it.
     */
    public function testUploadWritesNothingIntoAnAccountAboveTheCallersRole(): void
    {
        $this->pdo->prepare("UPDATE finance_accounts SET role_min_view = 'admin' WHERE id = ?")->execute([$this->accountId]);

        $response = $this->controller->upload($this->uploadRequest(1000.0, $this->tmpCopyOfFixture()), []);

        $this->assertStringContainsString("vous n'avez pas accès au compte", $response->getBody());
        $this->assertStringNotContainsString('Voir les mouvements', $response->getBody());
        $this->assertSame(0, $this->countTransactions());
        $this->assertFalse(
            $this->checkpointRepository->hasAnyForAccount($this->accountId),
            'no balance checkpoint may be written into an account the caller cannot see'
        );
    }

    /**
     * The boundary's other side: at the account's own floor the import
     * goes through, so the guard above rejects on role, not by accident.
     */
    public function testUploadImportsIntoAnAccountAtTheCallersOwnRole(): void
    {
        $response = $this->controller->upload($this->uploadRequest(1000.0, $this->tmpCopyOfFixture()), []);

        $this->assertStringContainsString('Compte', $response->getBody());
        $this->assertStringContainsString('/finance/movements?account_id=' . $this->accountId, $response->getBody());
        $this->assertGreaterThan(0, $this->countTransactions());
    }

    private function countTransactions(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn();
    }
}
