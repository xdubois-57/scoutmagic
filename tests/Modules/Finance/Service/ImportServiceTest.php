<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Modules\Finance\Parser\BankStatementParserFactory;
use Modules\Finance\Parser\BankStatementParserInterface;
use Modules\Finance\Parser\ClosingBalance;
use Modules\Finance\Parser\StatementLine;
use Modules\Finance\Parser\UnimportedLine;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\AiCategorySuggestionRepository;
use Modules\Finance\Repository\Attachment;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\CategoryRuleRepository;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\KnownMovement;
use Modules\Finance\Repository\StatementImportRepository;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AiCategorizationService;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Service\BulkCategorizationService;
use Modules\Finance\Service\CategoryRuleEngine;
use Modules\Finance\Service\FinanceJournal;
use Modules\Finance\Service\ReceivableAllocationService;
use Modules\Finance\Service\StatementImportRefused;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Service\ImportResult;
use Modules\Finance\Service\ImportService;
use Modules\Finance\Service\SkippedAccount;
use Modules\Finance\Service\StatementFormatNotRecognized;
use Modules\Finance\Service\ReceiptMatchingService;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\ReceivableAllocationRepository;
use Tests\Fixtures\ReferenceDataset\CodaRecords;
use Core\Config\ScoutYearService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ImportServiceTest extends TestCase
{
    private \PDO $pdo;
    private ImportService $service;
    private AccountRepository $accountRepository;
    private TransactionRepository $transactionRepository;
    private BalanceCheckpointRepository $checkpointRepository;
    private FiscalYearRepository $fiscalYearRepository;
    private CategoryRepository $categoryRepository;
    private CategoryRuleRepository $categoryRuleRepository;
    private AttachmentRepository $attachmentRepository;
    private TransactionAttachmentRepository $transactionAttachmentRepository;
    private FakeBankStatementParserFactory $parserFactory;
    private BulkCategorizationService $bulkCategorizationService;
    private SettingService $settingService;
    private Account $account;
    private string $bankCode = 'bnp';
    /** @var \Closure(ReceivableAllocationService, ?ReceiptMatchingService=): ImportService */
    private \Closure $makeService;

    /** The day the re-dating bound is judged from, so the fixtures' fixed dates keep their meaning. */
    private const TODAY = '2026-11-15';

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->accountRepository = new AccountRepository($this->pdo, $encryption);
        $this->transactionRepository = new TransactionRepository($this->pdo, $encryption);
        $this->checkpointRepository = new BalanceCheckpointRepository($this->pdo);
        $statementImportRepository = new StatementImportRepository($this->pdo);
        $this->fiscalYearRepository = new FiscalYearRepository($this->pdo, new \Core\Config\ScoutYearService($this->pdo));
        $this->categoryRepository = new CategoryRepository($this->pdo);
        $this->categoryRuleRepository = new CategoryRuleRepository($this->pdo);
        $ruleEngine = new CategoryRuleEngine($this->transactionRepository, $this->categoryRuleRepository);
        $balanceService = new BalanceService($this->checkpointRepository, $this->transactionRepository);
        $this->parserFactory = new FakeBankStatementParserFactory();

        $this->attachmentRepository = new AttachmentRepository($this->pdo, $encryption);
        $this->transactionAttachmentRepository = new TransactionAttachmentRepository($this->pdo);
        $receiptMatchingService = new ReceiptMatchingService(
            $this->attachmentRepository, $this->transactionRepository, $this->transactionAttachmentRepository,
            new JournalService(new JournalRepository($this->pdo))
        );

        $settingService = new SettingService(new SettingRepository($this->pdo));
        // Far beyond the fixtures' fixed dates, whenever the suite runs (issue #2019).
        $settingService->register('finance_retention_years', '100', 'number', 'Durée de conservation', 'Test', 'finance');
        $this->settingService = $settingService;
        $aiService = new AiCategorizationService(
            null, $this->categoryRepository, new AiCategorySuggestionRepository($this->pdo), new JournalService(new JournalRepository($this->pdo))
        );
        $this->bulkCategorizationService = new BulkCategorizationService(
            $this->transactionRepository, $ruleEngine, $aiService, $settingService, new SchedulerService(new SchedulerRepository($this->pdo))
        );

        $this->makeService = fn (ReceivableAllocationService $allocations, ?ReceiptMatchingService $matching = null)
            => new ImportService(
                $this->pdo, $encryption, $this->parserFactory, $this->accountRepository, $this->transactionRepository,
                $this->checkpointRepository, $statementImportRepository, $this->fiscalYearRepository, $ruleEngine,
                $balanceService, $matching ?? $receiptMatchingService, $this->bulkCategorizationService, $allocations,
                $settingService,
                new FinanceJournal(new JournalService(new JournalRepository($this->pdo))),
                new \DateTimeImmutable(self::TODAY)
            );
        $this->service = ($this->makeService)(FinanceTestHelper::allocationService($this->pdo, $encryption));

        $this->account = $this->activeAccount('Compte', 'BE00000000000001');

        FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
    }

    private function tmpCsvFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'finance_test_');
        file_put_contents($path, 'irrelevant, the fake parser ignores this file content');
        return $path;
    }

    private function line(string $ref, string $date, float $amount, string $label, string $iban = 'BE00000000000001'): StatementLine
    {
        return new StatementLine($iban, $ref, new \DateTimeImmutable($date), $amount, $label);
    }

    private function activeAccount(string $name, string $iban, string $roleMinView = 'intendant'): Account
    {
        $id = $this->accountRepository->create($name, Account::TYPE_BANK, null, $iban, 'Titulaire', $roleMinView);
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")->execute([$id]);
        $account = $this->accountRepository->findById($id);
        \assert($account !== null);

        return $account;
    }

    /**
     * @param \Closure(Account): bool|null $mayImportInto
     */
    private function import(?float $balance, string $file = 'a.csv', ?\Closure $mayImportInto = null, ?string $path = null): ImportResult
    {
        return $this->service->import(
            $this->bankCode,
            $path ?? $this->tmpCsvFile(),
            $file,
            $balance,
            1,
            $mayImportInto ?? static fn (): bool => true
        );
    }

    private function countStatementImports(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM finance_statement_imports')->fetchColumn();
    }

    private function createPendingReceipt(?float $suggestedAmount, ?string $suggestedDate, string $uploadedAt): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes) VALUES ('a.pdf', 'a.pdf', 'application/pdf', 100)"
        );
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();

        $attachmentId = $this->attachmentRepository->create(
            $this->account->id, $fileId, 'application/pdf', 'facture.pdf', $suggestedAmount, $suggestedDate, null, 1
        );
        $this->pdo->prepare('UPDATE finance_attachments SET uploaded_at = ? WHERE id = ?')->execute([$uploadedAt, $attachmentId]);

        return $attachmentId;
    }

    // --- The journal (issue #1455) ---------------------------------------

    /**
     * @return list<array{level: string, user_account_id: ?int, description: string, context: array<string, mixed>, raw: string}>
     */
    private function journalLines(string $type): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM event_log WHERE category = 'finance' AND event_type = ? ORDER BY id"
        );
        $stmt->execute([$type]);

        return array_map(static fn (array $row): array => [
            'level' => (string) $row['level'],
            'user_account_id' => $row['user_account_id'] !== null ? (int) $row['user_account_id'] : null,
            'description' => (string) $row['description'],
            'context' => (array) json_decode((string) $row['context'], true),
            'raw' => $row['description'] . ' ' . $row['context'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * What a journal line about a statement may never carry (ARCHITECTURE.md
     * §8.6): an IBAN in any spelling, the file's name, a movement's label or
     * communication, a counterparty's name.
     */
    private function assertCarriesNoBankData(string $raw): void
    {
        foreach ([
            'BE00000000000001', 'BE00 0000 0000 0001', 'BE99999999999999', 'BE99 9999 9999 9999',
            'BE00000000000002', 'releve-dupont-octobre.csv', 'Cotisation Dupont', '123/4567/89012', '123456789012',
            'DUPONT MARIE', 'Compte Dupont',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }
    }

    public function testASuccessfulImportIsJournaledWithItsCountsAndSetAsideAccountsByReason(): void
    {
        $this->pdo->prepare('UPDATE finance_accounts SET name = ? WHERE id = ?')->execute(['Compte Dupont', $this->account->id]);
        $restricted = $this->activeAccount('Réservé', 'BE00000000000002', 'admin');
        $this->checkpointRepository->create($this->account->id, '2026-09-01', 0.0, 'manual');
        $this->parserFactory->ibans = ['BE00000000000001', 'BE99999999999999', 'BE00000000000002'];
        $this->parserFactory->lines = [
            new StatementLine(
                'BE00000000000001', 'R1', new \DateTimeImmutable('2026-10-01'), 45.0,
                'Cotisation Dupont +++123/4567/89012+++', 'BE00000000000009', 'DUPONT MARIE', null, null, '123456789012'
            ),
            $this->line('R2', '2026-10-02', -20.0, 'Inconnu', 'BE99999999999999'),
            $this->line('R3', '2026-10-03', -30.0, 'Réservé', 'BE00000000000002'),
        ];
        $this->import(null, 'releve-dupont-octobre.csv', static fn (Account $a): bool => $a->id !== $restricted->id);
        $result = $this->import(null, 'releve-dupont-octobre.csv', static fn (Account $a): bool => $a->id !== $restricted->id);

        $lines = $this->journalLines(FinanceJournal::STATEMENT_IMPORTED);
        $this->assertCount(2, $lines);
        $line = $lines[1];
        $this->assertSame('info', $line['level']);
        $this->assertSame(1, $line['user_account_id']);
        $this->assertSame([
            'import_id' => $result->accounts[0]->statementImport->uploadId,
            'account_ids' => [$this->account->id],
            'new_lines' => 0,
            'duplicate_lines' => 1,
            'skipped_accounts' => ['unknown' => 1, 'inactive' => 0, 'forbidden' => 1, 'ambiguous' => 0],
            'lines_without_reference' => [],
            'lines_refused_status' => [],
            'lines_redated' => [],
            'redated_lines' => [],
            'labels_repaired' => [],
            'labels_to_check' => [],
            'opening_balance_adjusted' => [],
            'balance_gap_cents' => [],
        ], $line['context']);
        $this->assertSame(1, $lines[0]['context']['new_lines']);
        foreach ($lines as $each) {
            $this->assertCarriesNoBankData($each['raw']);
        }
        $this->assertSame([], $this->journalLines(FinanceJournal::STATEMENT_IMPORT_REFUSED));
    }

    /**
     * Every account of the file set aside: nothing written, no upload id
     * to name — and still a line, since what was set aside is the question.
     */
    public function testAFileWhoseAccountsAreAllSetAsideIsJournaledWithoutAnImportId(): void
    {
        $this->parserFactory->ibans = ['BE99999999999999'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Inconnu', 'BE99999999999999')];

        $this->import(1000.0, 'releve-dupont-octobre.csv');

        $lines = $this->journalLines(FinanceJournal::STATEMENT_IMPORTED);
        $this->assertCount(1, $lines);
        $this->assertNull($lines[0]['context']['import_id']);
        $this->assertSame([], $lines[0]['context']['account_ids']);
        $this->assertSame(1, $lines[0]['context']['skipped_accounts']['unknown']);
        $this->assertCarriesNoBankData($lines[0]['raw']);
    }

    /**
     * @return array<string, array{\Closure(self): void, string}>
     */
    public static function refusalProvider(): array
    {
        return [
            'format not recognized' => [
                static function (self $test): void {
                    $test->parserFactory->detected = null;
                },
                StatementImportRefused::REASON_FORMAT_NOT_RECOGNIZED,
            ],
            'invalid file' => [
                static function (self $test): void {
                    $test->parserFactory->lines = [$test->line('R1', '2026-10-01', -10.0, 'Égarée', 'BE00000000000002')];
                },
                StatementImportRefused::REASON_INVALID_FILE,
            ],
            'date outside every scout year' => [
                static function (self $test): void {
                    $test->checkpointRepository->create($test->account->id, '2026-09-01', 0.0, 'manual');
                    $test->parserFactory->lines = [$test->line('R1', '2099-01-05', -10.0, 'Hors année')];
                },
                StatementImportRefused::REASON_DATE_OUTSIDE_SCOUT_YEAR,
            ],
            'missing opening balance' => [
                static function (self $test): void {
                    $test->parserFactory->lines = [$test->line('R1', '2026-10-01', -10.0, 'Achat')];
                },
                StatementImportRefused::REASON_MISSING_OPENING_BALANCE,
            ],
            'unexpected balance' => [
                static function (self $test): void {
                    $test->parserFactory->lines = [$test->line('R1', '2026-10-01', -10.0, 'Achat')];
                    $test->parserFactory->balances = [
                        $test->account->iban => new ClosingBalance(new \DateTimeImmutable('2026-10-01'), 990.0),
                    ];
                },
                StatementImportRefused::REASON_UNEXPECTED_BALANCE,
            ],
        ];
    }

    /**
     * Issue #1510: the form asks for « Solde après ce relevé », and the code
     * puts the balance point at the day of the file's last line — so a
     * refusal that asked for the « solde de départ » sent the treasurer to
     * type the opening balance, and every balance of the account was then
     * off by the statement's total. The refusal speaks the field's own
     * words, and says which field.
     */
    public function testTheRefusalForAMissingBalanceUsesTheWordsOfTheField(): void
    {
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat')];

        $message = $this->refusalMessage(null);

        $this->assertStringContainsString('Le solde après ce relevé est obligatoire', $message);
        $this->assertStringContainsString('« Solde après ce relevé »', $message);
        $this->assertStringNotContainsStringIgnoringCase('solde de départ', $message);
        $this->assertStringNotContainsStringIgnoringCase("solde d'ouverture", $message);
    }

    /** The other refusals that point at the field name it by its real label too. */
    public function testTheRefusalForABalanceTypedByMistakeNamesTheFieldByItsLabel(): void
    {
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat')];
        $this->parserFactory->balances = [
            'BE00000000000001' => new ClosingBalance(new \DateTimeImmutable('2026-10-01'), 990.0),
        ];

        $message = $this->refusalMessage(10.0);

        $this->assertStringContainsString('« Solde après ce relevé »', $message);
        $this->assertStringNotContainsString('champ « Solde »', $message);
    }

    private function refusalMessage(?float $typed): string
    {
        try {
            $this->service->import(
                'bnp',
                $this->tmpCsvFile(),
                'releve.csv',
                $typed,
                1,
                static fn (): bool => true
            );
        } catch (StatementImportRefused $e) {
            return $e->getMessage();
        }
        $this->fail('the file was not refused');
    }

    /**
     * @param \Closure(self): void $arrange
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusalProvider')]
    public function testARefusedImportIsJournaledWithItsReasonCodeAndNothingElse(\Closure $arrange, string $reason): void
    {
        $this->pdo->prepare('UPDATE finance_accounts SET name = ? WHERE id = ?')->execute(['Compte Dupont', $this->account->id]);
        $this->account = $this->accountRepository->findById($this->account->id) ?? $this->account;
        $this->parserFactory->ibans = ['BE00000000000001'];
        $arrange($this);
        $typed = $reason === StatementImportRefused::REASON_UNEXPECTED_BALANCE ? 10.0 : null;

        // Detection only runs when no format is named.
        $bankCode = $reason === StatementImportRefused::REASON_FORMAT_NOT_RECOGNIZED ? null : 'bnp';

        try {
            $this->service->import(
                $bankCode,
                $this->tmpCsvFile(),
                'releve-dupont-octobre.csv',
                $typed,
                1,
                static fn (): bool => true
            );
            $this->fail('the file was not refused');
        } catch (FinanceException $e) {
            $message = $e->getMessage();
        }

        $lines = $this->journalLines(FinanceJournal::STATEMENT_IMPORT_REFUSED);
        $this->assertCount(1, $lines);
        $this->assertSame('warning', $lines[0]['level']);
        $this->assertSame(1, $lines[0]['user_account_id']);
        $this->assertSame(['reason' => $reason], $lines[0]['context']);
        $this->assertContains($reason, StatementImportRefused::REASONS);
        $this->assertStringNotContainsString($message, $lines[0]['raw']);
        $this->assertCarriesNoBankData($lines[0]['raw']);
        $this->assertSame([], $this->journalLines(FinanceJournal::STATEMENT_IMPORTED));
    }

    /**
     * The statement committed; the step after it broke. The result comes
     * back with the step named, the lines stay, each step is tried on its
     * own — receipt matching still runs after the reconcile pass failed —
     * and the journal says which step, with the class and not the message.
     */
    public function testAFailureAfterTheCommitIsReportedAndJournaledAndTheOtherStepsStillRun(): void
    {
        $service = ($this->makeService)(new FailingAllocationService(
            new \Modules\Finance\Repository\ExpectedReceivableRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))),
            new \Modules\Finance\Repository\ReceivableAllocationRepository($this->pdo),
            $this->transactionRepository,
            $this->accountRepository,
            new \Modules\Finance\Service\AccountVisibility(\Modules\Finance\Service\TreasurerScope::systemCaller())
        ));
        $attachmentId = $this->createPendingReceipt(10.0, '2026-10-01', '2026-10-01 12:00:00');
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];

        $result = $service->import('bnp', $this->tmpCsvFile(), 'releve-dupont-octobre.csv', 1000.0, 1, static fn (): bool => true);

        $this->assertSame([ImportService::STEP_RECONCILE], $result->failedSteps);
        $this->assertSame(1, $result->linesNew());
        $this->assertCount(1, $this->transactionRepository->findByAccountId($this->account->id));
        $this->assertNotSame([], $this->transactionAttachmentRepository->findTransactionIdsForAttachment($attachmentId));

        $lines = $this->journalLines(FinanceJournal::STATEMENT_IMPORT_FOLLOWUP_FAILED);
        $this->assertCount(1, $lines);
        $this->assertSame('error', $lines[0]['level']);
        $this->assertSame(1, $lines[0]['user_account_id']);
        $this->assertSame([
            'import_id' => $result->accounts[0]->statementImport->uploadId,
            'account_id' => $this->account->id,
            'step' => ImportService::STEP_RECONCILE,
            'error_class' => \RuntimeException::class,
        ], $lines[0]['context']);
        $this->assertStringNotContainsString('reconcile pass broke', $lines[0]['raw']);
        $this->assertCarriesNoBankData($lines[0]['raw']);
        $this->assertCount(1, $this->journalLines(FinanceJournal::STATEMENT_IMPORTED));
    }

    public function testAFailingReceiptMatchIsItsOwnStep(): void
    {
        $service = ($this->makeService)(
            FinanceTestHelper::allocationService($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))),
            new FailingReceiptMatchingService(
                $this->attachmentRepository, $this->transactionRepository, $this->transactionAttachmentRepository,
                new JournalService(new JournalRepository($this->pdo))
            )
        );
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];

        $result = $service->import('bnp', $this->tmpCsvFile(), 'a.csv', 1000.0, 1, static fn (): bool => true);

        $this->assertSame([ImportService::STEP_RECEIPT_MATCHING], $result->failedSteps);
        $this->assertSame(
            [ImportService::STEP_RECEIPT_MATCHING],
            array_map(
                static fn (array $l): string => $l['context']['step'],
                $this->journalLines(FinanceJournal::STATEMENT_IMPORT_FOLLOWUP_FAILED)
            )
        );
    }

    /**
     * A journal that cannot be written never turns an import that went
     * through into an error: the line is lost, the statement is not.
     */
    public function testAnImportStandsWhenItsJournalLineCannotBeWritten(): void
    {
        $this->pdo->exec('DROP TABLE event_log');
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];

        $logged = ini_set('error_log', '/dev/null');
        try {
            $result = $this->import(1000.0);
        } finally {
            ini_set('error_log', $logged !== false ? $logged : '');
        }

        $this->assertSame(1, $result->linesNew());
        $this->assertSame([], $result->failedSteps);
    }

    /**
     * « Historique des imports » reads one account's rows, newest first,
     * and none of another account's.
     */
    public function testTheHistoryOfAnAccountIsItsOwnImportsNewestFirst(): void
    {
        $other = $this->activeAccount('Autre', 'BE00000000000002');
        $repository = new StatementImportRepository($this->pdo);
        $old = $repository->create($this->account->id, 'coda', 'a.cod', 3, 3, 0, 1, '2026-10-01 10:00:00');
        $new = $repository->create($this->account->id, 'bnp', 'b.csv', 2, 1, 1, 1, '2026-11-01 10:00:00');
        $repository->create($other->id, 'bnp', 'c.csv', 5, 5, 0, 1, '2026-12-01 10:00:00');

        $this->assertSame(
            [$new, $old],
            array_map(static fn ($i): int => $i->id, $this->service->historyForAccount($this->account->id))
        );
    }

    // --- The file's IBANs decide (issue #511, IT-01) --------------------

    public function testEachLineJoinsTheAccountCarryingItsIban(): void
    {
        $second = $this->activeAccount('Deuxième', 'BE00000000000002');
        $this->parserFactory->ibans = ['BE00000000000001', 'BE00000000000002'];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Premier'),
            $this->line('R2', '2026-10-02', -20.0, 'Deuxième', 'BE00000000000002'),
            $this->line('R3', '2026-10-03', -30.0, 'Deuxième encore', 'BE00000000000002'),
        ];
        $this->checkpointRepository->create($this->account->id, '2026-09-01', 0.0, 'manual');
        $this->checkpointRepository->create($second->id, '2026-09-01', 0.0, 'manual');

        $result = $this->import(null);

        $this->assertSame([$this->account->id, $second->id], array_map(static fn ($o) => $o->account->id, $result->accounts));
        $this->assertSame(['Premier'], array_map(static fn ($t) => $t->label, $this->transactionRepository->findByAccountId($this->account->id)));
        $this->assertCount(2, $this->transactionRepository->findByAccountId($second->id));
        $this->assertSame(3, $result->linesNew());
        $this->assertSame([], $result->skipped);
    }

    /**
     * One file, one upload id — shared by the bookkeeping row of every
     * account it fed, and different from the next file's.
     */
    public function testEveryAccountGetsItsOwnBookkeepingRowTiedToTheSameUpload(): void
    {
        $second = $this->activeAccount('Deuxième', 'BE00000000000002');
        $this->parserFactory->ibans = ['BE00000000000001', 'BE00000000000002'];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Premier'),
            $this->line('R2', '2026-10-02', -20.0, 'Deuxième', 'BE00000000000002'),
        ];
        $this->checkpointRepository->create($this->account->id, '2026-09-01', 0.0, 'manual');
        $this->checkpointRepository->create($second->id, '2026-09-01', 0.0, 'manual');

        $first = $this->import(null);
        $again = $this->import(null, 'b.csv');

        [$a, $b] = [$first->accounts[0]->statementImport, $first->accounts[1]->statementImport];
        $this->assertSame([$this->account->id, $second->id], [$a->accountId, $b->accountId]);
        $this->assertNotNull($a->uploadId);
        $this->assertSame($a->uploadId, $b->uploadId);
        $this->assertNotSame($a->uploadId, $again->accounts[0]->statementImport->uploadId);
        $this->assertSame(4, $this->countStatementImports());
    }

    /**
     * An IBAN no site account carries is set aside and named — never
     * written, and never the occasion to create an account.
     */
    /**
     * A real BNP export naming two accounts, the importer allowed on the
     * first only: the file is refused and nothing is written into either.
     * Before #2038 the parser filed every line under the first account's
     * IBAN, so the right was checked there — and the second account's
     * movements landed in an account they never belonged to.
     */
    public function testABnpFileNamingTwoAccountsIsRefusedWhateverTheImportersRights(): void
    {
        $this->activeAccount('Réservé', 'BE00000000000002', 'admin');
        $path = tempnam(sys_get_temp_dir(), 'finance_bnp_') . '.csv';
        $rows = [
            ['Nº de séquence', "Date d'exécution", 'Date valeur', 'Montant', 'Devise du compte', 'Numéro de compte',
             'Type de transaction', 'Contrepartie', 'Nom de la contrepartie', 'Communication', 'Détails', 'Statut',
             'Motif du refus'],
            ['2026-', '01/10/2026', '01/10/2026', '95,00', 'EUR', 'BE00000000000001', 'Virement', '', '', 'A',
             'REFERENCE BANQUE : 1', 'Accepté', ''],
            ['2026-', '02/10/2026', '02/10/2026', '-420,50', 'EUR', 'BE00000000000002', 'Virement', '', '', 'B',
             'REFERENCE BANQUE : 2', 'Accepté', ''],
        ];
        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ';', '"', '\\');
        }
        fclose($handle);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $statementImports = new StatementImportRepository($this->pdo);
        $ruleEngine = new CategoryRuleEngine($this->transactionRepository, $this->categoryRuleRepository);
        $service = new ImportService(
            $this->pdo, $encryption, new BankStatementParserFactory(), $this->accountRepository,
            $this->transactionRepository, $this->checkpointRepository, $statementImports, $this->fiscalYearRepository,
            $ruleEngine, new BalanceService($this->checkpointRepository, $this->transactionRepository),
            new ReceiptMatchingService(
                $this->attachmentRepository, $this->transactionRepository, $this->transactionAttachmentRepository,
                new JournalService(new JournalRepository($this->pdo))
            ),
            $this->bulkCategorizationService, FinanceTestHelper::allocationService($this->pdo, $encryption),
            new SettingService(new SettingRepository($this->pdo)),
            new FinanceJournal(new JournalService(new JournalRepository($this->pdo)))
        );

        try {
            $service->import(
                'bnp',
                $path,
                'releve.csv',
                1000.0,
                1,
                fn (Account $account): bool => $account->id === $this->account->id
            );
            $this->fail('A BNP file naming two accounts must be refused.');
        } catch (FinanceException $e) {
            $this->assertStringContainsString('plusieurs comptes', $e->getMessage());
        }

        $count = $this->pdo->prepare('SELECT COUNT(*) FROM finance_transactions');
        $count->execute();
        $this->assertSame(0, (int) $count->fetchColumn());
        $this->assertSame(0, $this->countStatementImports());
        $this->assertFileDoesNotExist($path);
    }

    /**
     * The statement the report of issue #2019 fabricated: one line dated
     * years back, which the next monthly purge would delete after it had
     * settled whatever it names. The whole file is refused, in both formats
     * the site reads, before anything is written.
     *
     * @return array<string, array{string}>
     */
    public static function retentionFormats(): array
    {
        return ['BNP' => ['bnp'], 'CODA' => ['coda']];
    }

    #[DataProvider('retentionFormats')]
    public function testALineOutOfRetentionRefusesTheWholeFileInEveryFormat(string $format): void
    {
        $this->settingService->set('finance_retention_years', '5', 'finance');
        FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $this->checkpointRepository->create($this->account->id, '2014-09-01', 1000.0, 'manual');
        $path = $format === 'bnp' ? $this->bnpStatement() : $this->codaStatement();

        try {
            $this->serviceWithRealParsers()->import(
                $format,
                $path,
                'releve.' . ($format === 'bnp' ? 'csv' : 'cod'),
                null,
                1,
                fn (Account $account): bool => true
            );
            $this->fail('A file holding a line out of retention must be refused.');
        } catch (StatementImportRefused $e) {
            $this->assertSame(StatementImportRefused::REASON_DATE_BEYOND_RETENTION, $e->reason);
            $this->assertStringContainsString('15/03/2015', $e->getMessage());
            $floor = substr(ScoutYearService::labelForDate(new \DateTimeImmutable('-5 years')), 0, 4);
            $this->assertStringContainsString('à partir du 01/09/' . $floor, $e->getMessage());
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
        $this->assertSame(0, $this->countStatementImports());
        $lines = $this->journalLines(FinanceJournal::STATEMENT_IMPORT_REFUSED);
        $this->assertCount(1, $lines);
        $this->assertSame(StatementImportRefused::REASON_DATE_BEYOND_RETENTION, $lines[0]['context']['reason']);
    }

    /**
     * The purge deletes whole scout years, so the line's year counts and not
     * its date: the first day of the oldest year still kept is imported.
     */
    public function testALineOlderThanTheRetentionInAYearStillKeptIsImported(): void
    {
        $this->settingService->set('finance_retention_years', '5', 'finance');
        $label = ScoutYearService::labelForDate(new \DateTimeImmutable('-5 years'));
        $start = substr($label, 0, 4) . '-09-01';
        FinanceTestHelper::createScoutYear($this->pdo, $label, $start, substr($label, -4) . '-08-31');
        // Where a purge leaves its reference: the day before the oldest year kept.
        $purged = (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
        $this->checkpointRepository->create($this->account->id, $purged, 1000.0, 'manual');
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('K1', $start, 12.0, 'Cotisation')];

        $this->assertSame(1, $this->import(null)->linesNew());
    }

    /**
     * History still within the retention imports as before, but a line
     * dated more than one scout year before a receivable does not settle it:
     * a treasurer may, by hand. A payment made the year before still does.
     */
    public function testAKeptOldLineDoesNotSettleAReceivableRaisedLongAfterIt(): void
    {
        FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        FinanceTestHelper::createScoutYear($this->pdo, '2024-2025', '2024-09-01', '2025-08-31');
        $this->checkpointRepository->create($this->account->id, '2014-09-01', 1000.0, 'manual');
        $receivables = new ExpectedReceivableRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $old = $receivables->create('finance', 1, $this->account->id, 25000, '+++100/0000/00197+++', null);
        $recent = $receivables->create('finance', 2, $this->account->id, 4500, '+++100/0000/00298+++', null);
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [
            $this->line('R1', '2015-03-15', 250.0, 'Virement +++100/0000/00197+++'),
            $this->line('R2', '2024-09-15', 45.0, 'Virement +++100/0000/00298+++'),
        ];

        $result = $this->import(null);

        $this->assertSame(2, $result->linesNew());
        $allocations = new ReceivableAllocationRepository($this->pdo);
        $this->assertSame([], $allocations->findByReceivableId($old));
        $this->assertCount(1, $allocations->findByReceivableId($recent));
    }

    private function serviceWithRealParsers(): ImportService
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $ruleEngine = new CategoryRuleEngine($this->transactionRepository, $this->categoryRuleRepository);

        return new ImportService(
            $this->pdo, $encryption, new BankStatementParserFactory(), $this->accountRepository,
            $this->transactionRepository, $this->checkpointRepository, new StatementImportRepository($this->pdo),
            $this->fiscalYearRepository, $ruleEngine,
            new BalanceService($this->checkpointRepository, $this->transactionRepository),
            new ReceiptMatchingService(
                $this->attachmentRepository, $this->transactionRepository, $this->transactionAttachmentRepository,
                new JournalService(new JournalRepository($this->pdo))
            ),
            $this->bulkCategorizationService, FinanceTestHelper::allocationService($this->pdo, $encryption),
            $this->settingService,
            new FinanceJournal(new JournalService(new JournalRepository($this->pdo))),
            new \DateTimeImmutable(self::TODAY)
        );
    }

    private function bnpStatement(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'finance_bnp_') . '.csv';
        $rows = [
            ['Nº de séquence', "Date d'exécution", 'Date valeur', 'Montant', 'Devise du compte', 'Numéro de compte',
             'Type de transaction', 'Contrepartie', 'Nom de la contrepartie', 'Communication', 'Détails', 'Statut',
             'Motif du refus'],
            ['2015-', '15/03/2015', '15/03/2015', '250,00', 'EUR', 'BE00000000000001', 'Virement', '', '', 'A',
             'REFERENCE BANQUE : 1', 'Accepté', ''],
            ['2026-', '02/10/2026', '02/10/2026', '-10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', 'B',
             'REFERENCE BANQUE : 2', 'Accepté', ''],
        ];
        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ';', '"', '\\');
        }
        fclose($handle);

        return $path;
    }

    private function codaStatement(): string
    {
        $account = $this->activeAccount('CODA', 'BE71096123456769');
        $this->checkpointRepository->create($account->id, '2014-09-01', 1000.0, 'manual');
        $records = [
            CodaRecords::header(),
            CodaRecords::oldBalance('BE71096123456769', '012', 1_000_000, '140315'),
            CodaRecords::movement('0001', '0000', 'REF-OLD', 250_000, '150315', '150315', 'Virement'),
            CodaRecords::newBalance('BE71096123456769', '012', 1_250_000, '150315'),
            CodaRecords::trailer(),
        ];
        $path = tempnam(sys_get_temp_dir(), 'finance_coda_') . '.cod';
        file_put_contents($path, mb_convert_encoding(implode("\r\n", $records) . "\r\n", 'ISO-8859-1', 'UTF-8'));

        return $path;
    }

    public function testAnUnknownIbanIsSkippedAndReportedWithoutCreatingAnything(): void
    {
        $this->parserFactory->ibans = ['BE00000000000001', 'BE99999999999999'];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Connu'),
            $this->line('R2', '2026-10-02', -20.0, 'Inconnu', 'BE99999999999999'),
            $this->line('R3', '2026-10-03', -30.0, 'Inconnu', 'BE99999999999999'),
        ];
        $accountsBefore = count($this->accountRepository->findAllOrdered());

        $result = $this->import(1000.0);

        $this->assertCount(1, $result->accounts);
        $this->assertCount(1, $this->transactionRepository->findByAccountId($this->account->id));
        $this->assertEquals([new SkippedAccount('BE99999999999999', SkippedAccount::REASON_UNKNOWN, 2)], $result->skipped);
        $this->assertSame($accountsBefore, count($this->accountRepository->findAllOrdered()));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
    }

    public function testAFileWhoseOnlyIbanIsUnknownWritesNothingAtAll(): void
    {
        $this->parserFactory->ibans = ['BE99999999999999'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Inconnu', 'BE99999999999999')];

        $result = $this->import(1000.0);

        $this->assertSame([], $result->accounts);
        $this->assertSame(SkippedAccount::REASON_UNKNOWN, $result->skipped[0]->reason);
        $this->assertSame(0, $this->countStatementImports());
        $this->assertFalse($this->checkpointRepository->hasAnyForAccount($this->account->id));
    }

    /**
     * The RBAC boundary, now that no account is chosen: an account the
     * caller's rule refuses is skipped — no line, no checkpoint, no
     * bookkeeping row — and its neighbour in the same file still imports.
     */
    public function testAnAccountTheCallerMayNotUseIsSkippedAndNothingIsWrittenIntoIt(): void
    {
        $restricted = $this->activeAccount('Réservé', 'BE00000000000002', 'admin');
        $this->parserFactory->ibans = ['BE00000000000001', 'BE00000000000002'];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Permis'),
            $this->line('R2', '2026-10-02', -20.0, 'Refusé', 'BE00000000000002'),
        ];
        $this->checkpointRepository->create($this->account->id, '2026-09-01', 0.0, 'manual');

        $result = $this->import(null, 'a.csv', fn (Account $account): bool => $account->id !== $restricted->id);

        $this->assertSame([$this->account->id], array_map(static fn ($o) => $o->account->id, $result->accounts));
        $this->assertSame(SkippedAccount::REASON_FORBIDDEN, $result->skipped[0]->reason);
        $this->assertCount(0, $this->transactionRepository->findByAccountId($restricted->id));
        $this->assertFalse($this->checkpointRepository->hasAnyForAccount($restricted->id));
    }

    /**
     * Visibility is judged before status: an archived account the caller
     * may not use reads as forbidden, not as archived.
     */
    public function testAnInactiveAccountIsSkippedAndSaysSoOnlyToWhoeverMayUseIt(): void
    {
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'archived' WHERE id = ?")->execute([$this->account->id]);
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Archivé')];

        $visible = $this->import(1000.0);
        $hidden = $this->import(1000.0, 'b.csv', static fn (): bool => false);

        $this->assertSame(SkippedAccount::REASON_INACTIVE, $visible->skipped[0]->reason);
        $this->assertSame(SkippedAccount::REASON_FORBIDDEN, $hidden->skipped[0]->reason);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
    }

    /**
     * Nothing makes an IBAN unique across accounts: the account that
     * replaced an archived one inherits its statements…
     */
    public function testTheActiveAccountWinsOverAnArchivedOneSharingItsIban(): void
    {
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'archived' WHERE id = ?")->execute([$this->account->id]);
        $replacement = $this->activeAccount('Remplaçant', 'BE00000000000001');
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat')];

        $result = $this->import(1000.0);

        $this->assertSame($replacement->id, $result->accounts[0]->account->id);
        $this->assertCount(0, $this->transactionRepository->findByAccountId($this->account->id));
    }

    /**
     * …and two ACTIVE accounts sharing one are not settled by chance.
     */
    public function testTwoActiveAccountsSharingAnIbanAreAmbiguousAndGetNothing(): void
    {
        $twin = $this->activeAccount('Jumeau', 'BE00000000000001');
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat')];

        $result = $this->import(1000.0);

        $this->assertSame([], $result->accounts);
        $this->assertSame(SkippedAccount::REASON_AMBIGUOUS, $result->skipped[0]->reason);
        $this->assertCount(0, $this->transactionRepository->findByAccountId($twin->id));
    }

    public function testATypedBalanceIsRefusedForAFileCoveringSeveralAccounts(): void
    {
        $second = $this->activeAccount('Deuxième', 'BE00000000000002');
        $this->parserFactory->ibans = ['BE00000000000001', 'BE00000000000002'];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Premier'),
            $this->line('R2', '2026-10-02', -20.0, 'Deuxième', 'BE00000000000002'),
        ];

        try {
            $this->import(1000.0);
            $this->fail('A typed balance cannot be attributed to one of several accounts.');
        } catch (FinanceException $e) {
            $this->assertStringContainsString('plusieurs comptes', $e->getMessage());
        }

        $this->assertSame(0, $this->countStatementImports());
        $this->assertFalse($this->checkpointRepository->hasAnyForAccount($second->id));
    }

    public function testAFirstImportOfAnyAccountInTheFileStillNeedsItsBalance(): void
    {
        $second = $this->activeAccount('Deuxième', 'BE00000000000002');
        $this->checkpointRepository->create($this->account->id, '2026-09-01', 0.0, 'manual');
        $this->parserFactory->ibans = ['BE00000000000001', 'BE00000000000002'];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Premier'),
            $this->line('R2', '2026-10-02', -20.0, 'Deuxième', 'BE00000000000002'),
        ];

        try {
            $this->import(null);
            $this->fail('The second account has never been imported: its opening balance is missing.');
        } catch (FinanceException $e) {
            $this->assertStringContainsString('« Deuxième »', $e->getMessage());
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
        $this->assertFalse($this->checkpointRepository->hasAnyForAccount($second->id));
    }

    /**
     * All or nothing across accounts: the second account's bad date takes
     * the first account's perfectly good lines down with it.
     */
    public function testADateNoScoutYearCoversRefusesTheWholeFileAcrossAccounts(): void
    {
        $second = $this->activeAccount('Deuxième', 'BE00000000000002');
        $this->checkpointRepository->create($this->account->id, '2026-09-01', 0.0, 'manual');
        $this->checkpointRepository->create($second->id, '2026-09-01', 0.0, 'manual');
        $this->parserFactory->ibans = ['BE00000000000001', 'BE00000000000002'];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Bon'),
            $this->line('R2', '2099-01-05', -20.0, 'Hors année', 'BE00000000000002'),
            $this->line('R3', '2099-01-02', -30.0, 'Hors année', 'BE00000000000002'),
        ];

        try {
            $this->import(null);
            $this->fail('A date outside every scout year refuses the file.');
        } catch (FinanceException $e) {
            $this->assertStringContainsString('2 dates, du 02/01/2099 au 05/01/2099', $e->getMessage());
            $this->assertStringContainsString('année scoute 2098-2099', $e->getMessage());
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
        $this->assertSame(0, $this->countStatementImports());
    }

    /**
     * The year is never created from a statement date: a one-byte shift in
     * a file makes plausible, wrong dates.
     */
    public function testAMissingScoutYearIsNeverCreated(): void
    {
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('R1', '2099-01-05', -10.0, 'Hors année')];
        $yearsBefore = (int) $this->pdo->query('SELECT COUNT(*) FROM scout_years')->fetchColumn();

        try {
            $this->import(1000.0);
            $this->fail('A date outside every scout year refuses the file.');
        } catch (FinanceException $e) {
            $this->assertStringContainsString('la date du 05/01/2099', $e->getMessage());
        }

        $this->assertSame($yearsBefore, (int) $this->pdo->query('SELECT COUNT(*) FROM scout_years')->fetchColumn());
    }

    /**
     * A date on a line of a SKIPPED account decides nothing: those lines
     * are never written, so they cannot refuse the file.
     */
    public function testADateOnASkippedAccountsLineDoesNotRefuseTheFile(): void
    {
        $this->parserFactory->ibans = ['BE00000000000001', 'BE99999999999999'];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Bon'),
            $this->line('R2', '2099-01-05', -20.0, 'Inconnu', 'BE99999999999999'),
        ];

        $result = $this->import(1000.0);

        $this->assertSame(1, $result->linesNew());
    }

    public function testALineClaimingAnAccountTheFileNeverAnnouncedIsRefused(): void
    {
        $this->parserFactory->ibans = ['BE00000000000001'];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Égarée', 'BE00000000000002')];

        $this->expectException(FinanceException::class);
        $this->import(1000.0);
    }

    public function testRequiresBalanceOnFirstImport(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Test')];

        $this->expectException(FinanceException::class);
        $this->import(null, 'a.csv');
    }

    public function testFirstImportSucceedsWithBalanceAndCreatesCheckpoint(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Achat 1'),
            $this->line('R2', '2026-10-02', -20.0, 'Achat 2'),
        ];

        $result = $this->import(1000.0, 'a.csv');

        $this->assertSame(2, $result->accounts[0]->statementImport->linesTotal);
        $this->assertSame(2, $result->accounts[0]->statementImport->linesNew);
        $this->assertSame(0, $result->accounts[0]->statementImport->linesDuplicate);
        $this->assertTrue($this->checkpointRepository->hasAnyForAccount($this->account->id));
        $this->assertCount(2, $this->transactionRepository->findByAccountId($this->account->id));
    }

    public function testDeduplicatesOnSecondImport(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat 1')];
        $this->import(1000.0, 'a.csv');

        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Achat 1'),
            $this->line('R2', '2026-10-05', -5.0, 'Achat 2'),
        ];
        $result = $this->import(null, 'b.csv');

        $this->assertSame(2, $result->accounts[0]->statementImport->linesTotal);
        $this->assertSame(1, $result->accounts[0]->statementImport->linesNew);
        $this->assertSame(1, $result->accounts[0]->statementImport->linesDuplicate);
        $this->assertCount(2, $this->transactionRepository->findByAccountId($this->account->id));
    }

    public function testNoBalanceIsNeededAfterTheFirstImport(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat 1')];
        $this->import(1000.0, 'a.csv');

        $this->parserFactory->lines = [$this->line('R2', '2026-10-05', -5.0, 'Achat 2')];
        $result = $this->import(null, 'b.csv');

        $this->assertSame(1, $result->accounts[0]->statementImport->linesNew);
        $this->assertCount(1, $this->checkpointRepository->findByAccountId($this->account->id));
    }

    // --- Balances stated by the file (issue #511, IT-02) -----------------

    /**
     * A file that states its balances needs none typed — not even on a
     * first import, which is the case a multi-account file could never
     * have met with one form field.
     */
    public function testAFileStatingItsBalancesRecordsEachAccountsOwnOnItsOwnDate(): void
    {
        $second = $this->activeAccount('Deuxième', 'BE00000000000002');
        $this->parserFactory->ibans = ['BE00000000000001', 'BE00000000000002'];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Premier'),
            $this->line('R2', '2026-10-02', -20.0, 'Deuxième', 'BE00000000000002'),
        ];
        $this->parserFactory->balances = [
            'BE00000000000001' => new ClosingBalance(new \DateTimeImmutable('2026-10-03'), 990.0),
            'BE00000000000002' => new ClosingBalance(new \DateTimeImmutable('2026-10-04'), 480.0),
        ];

        $this->import(null);

        $first = $this->checkpointRepository->findByAccountId($this->account->id);
        $other = $this->checkpointRepository->findByAccountId($second->id);
        $this->assertCount(1, $first);
        $this->assertEqualsWithDelta(990.0, $first[0]->balance, 0.001);
        $this->assertSame('2026-10-03', $first[0]->checkpointDate);
        $this->assertEqualsWithDelta(480.0, $other[0]->balance, 0.001);
        $this->assertSame('2026-10-04', $other[0]->checkpointDate);
    }

    /**
     * The existing check does not change in nature: it compares the
     * ledger to a balance that now comes from the file.
     */
    public function testTheDiscrepancyCheckComparesTheLedgerToTheFilesBalance(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat 1')];
        $this->parserFactory->balances = [$this->account->iban => new ClosingBalance(new \DateTimeImmutable('2026-10-01'), 1000.0)];
        $this->import(null, 'a.csv');

        // The ledger says 1000 − 5 = 995 on the 5th; the file says 900.
        $this->parserFactory->lines = [$this->line('R2', '2026-10-05', -5.0, 'Achat 2')];
        $this->parserFactory->balances = [$this->account->iban => new ClosingBalance(new \DateTimeImmutable('2026-10-05'), 900.0)];
        $result = $this->import(null, 'b.csv');

        $this->assertNotNull($result->accounts[0]->balanceDiscrepancy);
        $this->assertEqualsWithDelta(-95.0, $result->accounts[0]->balanceDiscrepancy, 0.01);
    }

    public function testTheSameFileImportedTwiceWritesItsBalanceOnce(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat 1')];
        $this->parserFactory->balances = [$this->account->iban => new ClosingBalance(new \DateTimeImmutable('2026-10-01'), 1000.0)];

        $this->import(null, 'a.csv');
        $again = $this->import(null, 'a.csv');

        $this->assertCount(1, $this->checkpointRepository->findByAccountId($this->account->id));
        $this->assertNull($again->accounts[0]->balanceDiscrepancy);
        $this->assertSame(1, $again->linesDuplicate());
    }

    /**
     * A typed balance next to one the file states would be one of them
     * silently ignored: refused instead, before anything is written.
     */
    public function testATypedBalanceIsRefusedWhenTheFileStatesItsOwn(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat 1')];
        $this->parserFactory->balances = [$this->account->iban => new ClosingBalance(new \DateTimeImmutable('2026-10-01'), 1000.0)];

        try {
            $this->import(1000.0);
            $this->fail('The file states its own balance.');
        } catch (FinanceException $e) {
            $this->assertStringContainsString('indique lui-même le solde', $e->getMessage());
        }

        $this->assertSame(0, $this->countStatementImports());
    }

    // --- Format detection -------------------------------------------------

    public function testTheFormatIsDetectedWhenNoneIsGiven(): void
    {
        $this->parserFactory->detected = 'bnp';
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat 1')];

        $result = $this->service->import(null, $this->tmpCsvFile(), 'a.csv', 1000.0, 1, static fn (): bool => true);

        $this->assertSame('bnp', $result->accounts[0]->statementImport->bankCode);
    }

    public function testAFileNoFormatRecognizesAsksForTheFormatAndWritesNothing(): void
    {
        $this->parserFactory->detected = null;
        $path = $this->tmpCsvFile();

        try {
            $this->service->import(null, $path, 'a.csv', null, 1, static fn (): bool => true);
            $this->fail('An unrecognized file cannot be imported.');
        } catch (StatementFormatNotRecognized $e) {
            $this->assertStringContainsString('Choisissez le format manuellement', $e->getMessage());
        }

        $this->assertSame(0, $this->countStatementImports());
        $this->assertFileDoesNotExist($path);
    }

    // --- Structured communication ----------------------------------------

    /**
     * The structured communication a format carries apart is stored apart,
     * encrypted like the label, and read back whole.
     */
    public function testAStructuredCommunicationIsStoredInItsOwnEncryptedField(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [
            new StatementLine('BE00000000000001', 'R1', new \DateTimeImmutable('2026-10-01'), 45.0, '+++126/0010/00146+++', structuredCommunication: '126001000146'),
        ];

        $this->import(1000.0);

        $transaction = $this->transactionRepository->findByAccountId($this->account->id)[0];
        $this->assertSame('126001000146', $transaction->structuredCommunication);
        $raw = (string) $this->pdo->query('SELECT structured_communication FROM finance_transactions')->fetchColumn();
        $this->assertStringNotContainsString('126001000146', $raw);
    }

    /**
     * Chantier #927, §2.6: the refund a manager makes from the bank, with
     * the receivable's communication, is reconciled by the import itself —
     * up to the surplus, the rest of the debit left unreconciled — and
     * importing the same statement again writes nothing more.
     */
    public function testADebitCarryingAReceivablesCommunicationIsReconciledAsItsRefundOnImport(): void
    {
        $receivables = new \Modules\Finance\Repository\ExpectedReceivableRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $receivableId = $receivables->create('rental', 7, $this->account->id, 62200, '+++090/9337/55493+++', null);

        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', 818.0, 'Virement +++090/9337/55493+++'),
            $this->line('R2', '2026-10-20', -200.0, 'Remboursement caution +++090/9337/55493+++'),
        ];
        $this->import(1000.0, 'a.csv');
        $this->import(null, 'a.csv');

        $rows = $this->pdo->query(
            'SELECT t.bank_reference, a.amount_cents, a.source FROM finance_receivable_allocations a '
            . 'JOIN finance_transactions t ON t.id = a.transaction_id ORDER BY t.bank_reference'
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame([
            ['bank_reference' => 'R1', 'amount_cents' => 62200, 'source' => 'auto'],
            ['bank_reference' => 'R2', 'amount_cents' => -19600, 'source' => 'auto'],
        ], array_map(static fn (array $row): array => [
            'bank_reference' => $row['bank_reference'],
            'amount_cents' => (int) $row['amount_cents'],
            'source' => $row['source'],
        ], $rows));
        $this->assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM finance_receivable_allocations WHERE receivable_id = {$receivableId} AND amount_cents < 0"
        )->fetchColumn());
    }

    public function testAppliesCategoryRuleEngineDuringImport(): void
    {
        $categoryId = $this->categoryRepository->create('Alimentation');
        $this->categoryRuleRepository->create($categoryId, 0, 'delhaize', null, null);

        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'VIR Delhaize')];

        $this->import(1000.0, 'a.csv');

        $transaction = $this->transactionRepository->findByAccountId($this->account->id)[0];
        $this->assertSame($categoryId, $transaction->categoryId);
    }

    public function testImportSchedulesBackgroundCategorizationRunWhenNewLinesAreInserted(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat 1')];

        $this->import(1000.0, 'a.csv');

        $this->assertTrue($this->bulkCategorizationService->isRunning());
    }

    public function testImportDoesNotScheduleBackgroundRunWhenEverythingWasADuplicate(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat 1')];
        $this->import(1000.0, 'a.csv');
        // Finish the run the first (real) import started, so the second
        // (all-duplicate) import's own behavior can be observed cleanly.
        $this->bulkCategorizationService->runOnUncategorized();

        $this->import(null, 'b.csv');

        $this->assertFalse($this->bulkCategorizationService->isRunning());
    }

    public function testThrowsWhenNoFiscalYearCoversDateAndRollsBackWholeImport(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Dans exercice'),
            $this->line('R2', '2099-01-01', -20.0, 'Hors exercice'),
        ];

        try {
            $this->import(1000.0, 'a.csv');
            $this->fail('Expected a FinanceException');
        } catch (FinanceException) {
        }

        // Neither line should have been persisted — the whole import is one transaction.
        $this->assertCount(0, $this->transactionRepository->findByAccountId($this->account->id));
    }

    /**
     * One file, two accounts, and the database refuses a line of the
     * second: the first account's lines, checkpoint and bookkeeping row
     * go too, so a re-import later finds nothing half-written to skip.
     */
    public function testALineTheDatabaseRefusesRollsBackEveryAccountOfTheFile(): void
    {
        $second = $this->activeAccount('Deuxième', 'BE00000000000002');
        $this->parserFactory->ibans = ['BE00000000000001', 'BE00000000000002'];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Premier'),
            $this->line('R2', '2026-10-02', -20.0, 'Deuxième', 'BE00000000000002'),
        ];
        $this->checkpointRepository->create($this->account->id, '2026-09-01', 0.0, 'manual');
        $this->checkpointRepository->create($second->id, '2026-09-01', 0.0, 'manual');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_second_account BEFORE INSERT ON finance_transactions
             WHEN NEW.bank_reference = 'R2' BEGIN SELECT RAISE(ABORT, 'refused by the test'); END"
        );
        $path = $this->tmpCsvFile();

        try {
            $this->import(null, 'a.csv', null, $path);
            $this->fail('the refusal was swallowed');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('refused by the test', $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertCount(0, $this->transactionRepository->findByAccountId($this->account->id));
        $this->assertSame(0, $this->countStatementImports());
        $this->assertSame(
            2,
            (int) $this->pdo->query('SELECT COUNT(*) FROM finance_balance_checkpoints')->fetchColumn(),
            'only the two checkpoints the test wrote'
        );
        $this->assertFileDoesNotExist($path);
    }

    public function testDeletesTemporaryFileAfterSuccessfulImport(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', -10.0, 'Achat')];

        $path = $this->tmpCsvFile();
        $this->assertFileExists($path);

        $this->import(1000.0, 'a.csv', null, $path);

        $this->assertFileDoesNotExist($path);
    }

    public function testDeletesTemporaryFileEvenOnFailure(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2099-01-01', -10.0, 'Hors année')];

        $path = $this->tmpCsvFile();

        try {
            $this->import(1000.0, 'a.csv', null, $path);
            $this->fail('The import was expected to fail on the missing scout year.');
        } catch (FinanceException) {
            // The failure is this test's premise: without it, the deletion
            // below is only the success path's, which its neighbour above
            // already covers.
        }

        $this->assertFileDoesNotExist($path);
    }

    public function testImportAutoMatchesAPendingReceiptWithAnExactAmount(): void
    {
        $attachmentId = $this->createPendingReceipt(10.0, '2026-10-01', '2026-10-01 12:00:00');

        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];

        $this->import(1000.0, 'a.csv');

        $this->assertNotSame([], $this->transactionAttachmentRepository->findTransactionIdsForAttachment($attachmentId));
    }

    public function testImportPersistsCounterpartyAndExtraDetailsFromStatementLine(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [
            new StatementLine('BE00000000000001', 'R1', new \DateTimeImmutable('2026-10-01'), -10.0, 'Achat', 'BE00000000000009', 'Jean Dupont', 'Type : Virement en euros'),
        ];

        $this->import(1000.0, 'a.csv');

        $transaction = $this->transactionRepository->findByAccountId($this->account->id)[0];
        $this->assertSame('Jean Dupont', $transaction->counterpartyName);
        $this->assertSame('BE00000000000009', $transaction->counterpartyAccount);
        $this->assertSame('Type : Virement en euros', $transaction->extraDetails);
    }

    /**
     * Issue #2073: a line the bank gave no reference is not written, the rest
     * of the file is, and the report names it — again on a re-import.
     */
    public function testALineWithoutReferenceIsNamedAndTheRestIsImported(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];
        $this->parserFactory->unimported = [
            $this->lineWithoutReference(3, '2026-10-05', 95.0),
            $this->lineWithoutReference(4, '2026-10-05', 95.0),
            UnimportedLine::withStatus($this->account->iban, 5, 'Refusé'),
            UnimportedLine::withStatus($this->account->iban, 6, 'En attente'),
            UnimportedLine::withStatus($this->account->iban, 7, 'Refusé'),
        ];

        foreach ([[1000.0, 1, 0], [null, 0, 1]] as [$balance, $new, $duplicate]) {
            $outcome = $this->import($balance)->accounts[0];

            $this->assertSame([3, 4], array_column($outcome->linesWithoutReference(), 'line'));
            $this->assertSame(
                [['status' => 'Refusé', 'lines' => 2], ['status' => 'En attente', 'lines' => 1]],
                $outcome->linesByRefusedStatus()
            );
            $this->assertFalse($outcome->isEntirelyWithoutReference());
            $this->assertSame(6, $outcome->statementImport->linesTotal);
            $this->assertSame($new, $outcome->statementImport->linesNew);
            $this->assertSame($duplicate, $outcome->statementImport->linesDuplicate);
        }
        $this->assertCount(1, $this->transactionRepository->findByAccountId($this->account->id));

        $journal = $this->journalLines('statement_imported');
        $this->assertCount(2, $journal);
        foreach ($journal as $line) {
            $this->assertSame([$this->account->id => 2], $line['context']['lines_without_reference']);
            $this->assertSame([$this->account->id => 3], $line['context']['lines_refused_status']);
            $this->assertStringNotContainsString('2026-10-05', $line['raw']);
            $this->assertStringNotContainsString('95', self::rawWithoutImportId($line));
            $this->assertStringNotContainsString('Refus', $line['raw']);
        }
    }

    public function testAStatementEntirelyWithoutReferenceIsSaidToBe(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->unimported = [$this->lineWithoutReference(2, '2026-10-05', 95.0)];

        $outcome = $this->import(1000.0)->accounts[0];

        $this->assertTrue($outcome->isEntirelyWithoutReference());
        $this->assertSame([], $this->transactionRepository->findByAccountId($this->account->id));

        $this->parserFactory->unimported[] = UnimportedLine::withStatus($this->account->iban, 3, 'Refusé');
        $outcome = $this->import(null)->accounts[0];
        $this->assertTrue($outcome->isEntirelyWithoutReference(), 'a refused line was not to be imported anyway');
    }

    /**
     * The typed balance includes the line left out. Its day is the day the
     * balance holds, or the line would be counted twice once it comes back
     * with its reference.
     */
    public function testTheTypedBalanceIsAnchoredOnALineLeftOut(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];
        $this->parserFactory->unimported = [$this->lineWithoutReference(3, '2026-10-05', 95.0)];
        $this->import(1000.0);

        $this->parserFactory->lines[] = $this->line('R2', '2026-10-05', 95.0, 'Cotisation');
        $this->parserFactory->unimported = [];
        // Back with its reference on the day of the typed balance, the line is
        // new: whether that balance counted it is for whoever typed it (#2147).
        $this->assertLateLinesRefused(1, '05/10/2026');
        $this->assertSame(1, $this->import(1000.0)->linesNew());

        $this->assertSame(1000.0, $this->balanceAt('2026-10-31'));
    }

    // --- A late line needs a balance (issue #2147) -----------------------

    /**
     * A balance is typed on the day of the statement's last line, then the
     * next export carries another operation of that same day: left out of the
     * balance, whichever way, unless the balance is typed again.
     */
    public function testANewLineOnTheDayOfTheTypedBalanceNeedsTheBalanceAgain(): void
    {
        $this->importedThroughFifthOfOctober();
        $this->parserFactory->lines[] = $this->line('R2', '2026-10-05', -30.0, 'Achat tardif');

        $this->assertLateLinesRefused(1, '05/10/2026');
        $this->assertCount(1, $this->transactionRepository->findByAccountId($this->account->id), 'nothing written');
        $this->assertCount(1, $this->checkpointRepository->findByAccountId($this->account->id));
        $this->assertSame(1, $this->countStatementImports());
        $refusal = $this->journalLines('statement_import_refused')[0];
        $this->assertSame('balance_required_for_late_lines', $refusal['context']['reason']);
        $this->assertCarriesNoBankData($refusal['raw']);

        $result = $this->import(970.0);

        $this->assertSame(1, $result->linesNew());
        $this->assertSame(-30.0, $result->accounts[0]->balanceDiscrepancy);
        $this->assertSame(970.0, $this->balanceAt('2026-10-31'));
        $this->assertCount(2, $this->transactionRepository->findByAccountId($this->account->id));
    }

    public function testNewLinesBeforeTheReferenceBalanceAreCountedInTheRefusal(): void
    {
        $this->importedThroughFifthOfOctober();
        $this->parserFactory->lines[] = $this->line('R2', '2026-10-03', -30.0, 'Achat');
        $this->parserFactory->lines[] = $this->line('R3', '2026-10-06', -5.0, 'Timbres');
        $this->parserFactory->lines[] = $this->line('R4', '2026-10-04', 12.0, 'Cotisation');
        // A reference twice in one file is one operation.
        $this->parserFactory->lines[] = $this->line('R4', '2026-10-04', 12.0, 'Cotisation');

        $message = $this->assertLateLinesRefused(2, '05/10/2026');

        $this->assertStringContainsString('2 nouvelles opérations datées du 05/10/2026 ou d\'avant', $message);
        $this->assertStringContainsString('du compte « Compte »', $message);
        $this->assertStringContainsString('si ce solde les comptait déjà', $message);
        $this->import(970.0);
        $this->assertSame(970.0, $this->balanceAt('2026-10-31'));
    }

    /** A reference repeated in one file is written from its first line, so only that line's day counts. */
    public function testARepeatedReferenceIsJudgedOnItsFirstLineOnly(): void
    {
        $this->importedThroughFifthOfOctober();
        $this->parserFactory->lines[] = $this->line('R2', '2026-10-06', -30.0, 'Achat');
        $this->parserFactory->lines[] = $this->line('R2', '2026-10-03', -30.0, 'Achat');

        $this->assertSame(1, $this->import(null)->linesNew());
        $this->assertSame(970.0, $this->balanceAt('2026-10-31'));
    }

    /** The day the file reaches counts the lines it left out, as a typed balance's day does. */
    public function testAFileReachingTheReferenceDayThroughALineLeftOutNeedsTheBalance(): void
    {
        $this->importedThroughFifthOfOctober();
        $this->parserFactory->lines = [$this->line('R2', '2026-10-03', -30.0, 'Achat')];
        $this->parserFactory->unimported = [$this->lineWithoutReference(3, '2026-10-05', 95.0)];

        $this->assertLateLinesRefused(1, '05/10/2026');
    }

    /** An older statement completes the past; lines after the reference day are simply added. */
    public function testAFileThatLeavesTheReferenceBalanceAloneNeedsNone(): void
    {
        $this->importedThroughFifthOfOctober();

        $this->parserFactory->lines = [$this->line('R0', '2026-10-01', -7.0, 'Ancien achat')];
        $this->assertSame(1, $this->import(null)->linesNew(), 'ends before the reference day');
        $this->assertSame(1000.0, $this->balanceAt('2026-10-31'));

        $this->parserFactory->lines = [$this->line('R2', '2026-10-06', -30.0, 'Achat')];
        $this->assertSame(1, $this->import(null)->linesNew(), 'every new line is after the reference day');
        $this->assertSame(970.0, $this->balanceAt('2026-10-31'));

        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-05', -10.0, 'Achat'),
            $this->line('R2', '2026-10-06', -30.0, 'Achat'),
        ];
        $this->assertSame(0, $this->import(null)->linesNew(), 'the same lines again');
    }

    /** The reference balance may come from a file: the rule is the same, and a file stating one is not concerned. */
    public function testAReferenceStatedByAFileRequiresTheBalanceTooAndSuchFilesStayFree(): void
    {
        $closing = new ClosingBalance(new \DateTimeImmutable('2026-10-05'), 1000.0);
        $this->parserFactory->balances = [$this->account->iban => $closing];
        $this->importedThroughFifthOfOctober(null);
        $this->parserFactory->lines = [$this->line('R2', '2026-10-05', -30.0, 'Achat')];
        $this->assertSame(1, $this->import(null)->linesNew(), 'a file stating its balance');

        $this->parserFactory->balances = [];
        $this->parserFactory->lines = [$this->line('R3', '2026-10-05', -5.0, 'Timbres')];

        $this->assertLateLinesRefused(1, '05/10/2026');
    }

    private function importedThroughFifthOfOctober(?float $balance = 1000.0): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-05', -10.0, 'Achat')];
        $this->import($balance);
    }

    private function assertLateLinesRefused(int $count, string $day): string
    {
        try {
            $this->import(null);
        } catch (StatementImportRefused $e) {
            $this->assertSame(StatementImportRefused::REASON_BALANCE_REQUIRED_FOR_LATE_LINES, $e->reason);
            $this->assertStringContainsString(
                "Ce relevé contient {$count} nouvelle" . ($count > 1 ? 's' : ''),
                $e->getMessage()
            );
            $this->assertStringContainsString($day, $e->getMessage());

            return $e->getMessage();
        }
        $this->fail('A late line imported without a balance must refuse the file.');
    }

    /** Its date may be the one the balance is anchored to: it is checked too. */
    public function testALineLeftOutOutsideEveryScoutYearRefusesTheFile(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->unimported = [$this->lineWithoutReference(2, '2062-10-05', 95.0)];

        $this->expectException(StatementImportRefused::class);
        $this->expectExceptionMessage('Aucune année scoute du site ne couvre la date du 05/10/2062');
        $this->import(1000.0);
    }

    /**
     * Its typed balance would be anchored on that day, and the account would
     * then refuse the balance of the next, legitimate file.
     */
    public function testALineLeftOutBeyondTheRetentionRefusesTheFile(): void
    {
        $this->settingService->set('finance_retention_years', '5', 'finance');
        $year = (int) date('Y') - 9;
        $next = $year + 1;
        FinanceTestHelper::createScoutYear($this->pdo, "{$year}-{$next}", "{$year}-09-01", "{$next}-08-31");
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->unimported = [$this->lineWithoutReference(2, $year . '-10-05', 95.0)];

        try {
            $this->import(1000.0);
            $this->fail('A line left out beyond the retention must refuse the file.');
        } catch (StatementImportRefused $e) {
            $this->assertStringContainsString("la date du 05/10/{$year}", $e->getMessage());
        }

        $this->assertFalse($this->checkpointRepository->hasAnyForAccount($this->account->id));
    }

    /**
     * The bank corrects the day of a line already imported (issue #2073):
     * the row takes the file's date and keeps everything else; the same
     * file again changes nothing.
     */
    #[DataProvider('retentionFormats')]
    public function testAKnownLineTakesTheFilesDateAndNothingElse(string $format): void
    {
        $this->bankCode = $format;
        $opening = $format === 'bnp' ? 1000.0 : null;
        if ($opening === null) {
            $closing = new ClosingBalance(new \DateTimeImmutable('2026-10-02'), 1000.0);
            $this->parserFactory->balances = [$this->account->iban => $closing];
        }
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-02', -10.0, 'Achat'),
            $this->line('R2', '2026-10-01', -3.0, 'Timbres'),
        ];
        $this->import($opening);
        $row = function (string $reference): array {
            $stmt = $this->pdo->prepare('SELECT * FROM finance_transactions WHERE bank_reference = ?');
            $stmt->execute([$reference]);

            return $stmt->fetch(\PDO::FETCH_ASSOC);
        };
        $before = $row('R1');
        $untouched = $row('R2');

        $this->parserFactory->lines[0] = $this->line('R1', '2026-10-01', -10.0, 'Autre texte');
        $first = $this->import(null)->accounts[0];
        $second = $this->import(null)->accounts[0];

        $this->assertSame(1, $first->linesRedated);
        $this->assertSame([], $first->typedAdjustments, 'both dates are within the typed balance');
        $this->assertSame(0, $second->linesRedated);
        $this->assertSame(array_replace($before, ['transaction_date' => '2026-10-01']), $row('R1'));
        $this->assertSame($untouched, $row('R2'));
        $contexts = array_column($this->journalLines('statement_imported'), 'context');
        $this->assertSame([[], [$this->account->id => 1], []], array_column($contexts, 'lines_redated'));
    }

    /**
     * Issue #2159 — a movement imported, before such files were refused,
     * with a label a spreadsheet had rounded is repaired by the bank's
     * original: same account, same reference, same amount, digits that round
     * to what was kept. Its id, category, comment and everything else stay;
     * a label that does not round to it, another amount or a label that was
     * never rounded are left alone, and a second import repairs nothing.
     */
    public function testTheBanksOriginalRepairsALabelASpreadsheetRounded(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', 15.0, '1,03195E+11'),
            $this->line('R2', '2026-10-01', 20.0, '1,03195E+11'),
            $this->line('R3', '2026-10-02', 25.0, '1,03195E+11'),
            $this->line('R4', '2026-10-02', 30.0, 'Cotisation Alix'),
        ];
        $this->import(1000.0);
        $id = fn (string $reference): int => (int) $this->pdo
            ->query("SELECT id FROM finance_transactions WHERE bank_reference = '{$reference}'")->fetchColumn();
        $categoryId = $this->categoryRepository->create('Cotisations', '');
        $fiscalYearId = $this->fiscalYearRepository->findForDate('2026-10-01')->id;
        $this->transactionRepository->updateEditableFields($id('R1'), $categoryId, 'Payé par la famille', $fiscalYearId);
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn();

        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', 15.0, '103195123456'),
            $this->line('R2', '2026-10-01', 20.0, '103196000000'),
            $this->line('R3', '2026-10-02', 99.0, '103195123456'),
            $this->line('R4', '2026-10-02', 30.0, 'Cotisation Alix Exemple'),
        ];
        $repairing = $this->import(null)->accounts[0];
        $again = $this->import(null)->accounts[0];

        $this->assertSame(1, $repairing->labelsRepaired);
        $this->assertSame(1, $repairing->labelsToCheck, 'R2: its digits do not round to what was kept');
        $this->assertSame(0, $again->labelsRepaired);
        $this->assertSame(1, $again->labelsToCheck);
        $this->assertSame($count, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
        $repaired = $this->transactionRepository->findById($id('R1'));
        $this->assertSame('103195123456', $repaired->label);
        $this->assertSame($categoryId, $repaired->categoryId);
        $this->assertSame('Payé par la famille', $repaired->comment);
        $this->assertSame(15.0, $repaired->amount);
        $this->assertSame('1,03195E+11', $this->transactionRepository->findById($id('R2'))->label);
        $this->assertSame('1,03195E+11', $this->transactionRepository->findById($id('R3'))->label, 'another amount');
        $this->assertSame('Cotisation Alix', $this->transactionRepository->findById($id('R4'))->label);

        $lines = $this->journalLines('statement_imported');
        $this->assertSame([[], [$this->account->id => 1], []], array_column(array_column($lines, 'context'), 'labels_repaired'));
        foreach ($lines as $line) {
            $this->assertStringNotContainsString('103195', $line['raw']);
        }
    }

    /**
     * Issue #2159 — a payment whose communication a spreadsheet had rounded
     * matched no receivable; once the bank's original repairs it, the import's
     * own reconciliation settles it, once: importing the original again pays
     * nothing twice.
     */
    public function testARepairedCommunicationSettlesItsReceivableOnce(): void
    {
        $receivables = new ExpectedReceivableRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $receivable = $receivables->create('finance', 1, $this->account->id, 4500, '+++103/1951/23450+++', null);
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', 45.0, '1,03195E+11')];
        $this->import(1000.0);
        $allocations = new ReceivableAllocationRepository($this->pdo);
        $this->assertSame([], $allocations->findByReceivableId($receivable), 'the premise: nothing to match');

        $this->parserFactory->lines = [$this->line('R1', '2026-10-01', 45.0, '103195123450')];
        $this->import(null);
        $this->import(null);

        $this->assertCount(1, $allocations->findByReceivableId($receivable));
    }

    /** Its first line answers for it, or each import would swing the date. */
    public function testAReferenceRepeatedInTheFileKeepsItsFirstDate(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-10-01', -10.0, 'Achat'),
            $this->line('R1', '2026-10-02', -10.0, 'Achat'),
        ];

        foreach ([1000.0, null] as $balance) {
            $this->assertSame(0, $this->import($balance)->accounts[0]->linesRedated);
            $movements = $this->transactionRepository->findByAccountId($this->account->id);
            $this->assertSame(['2026-10-01'], array_column($movements, 'transactionDate'));
        }
    }

    /**
     * The real reader: a CODA key contains the entry date, so a corrected
     * one is a new line beside the old one. The rule above is out of its
     * reach, as the help says.
     */
    public function testACorrectedDateInARealCodaFileIsANewLine(): void
    {
        $iban = 'BE71096123456769';
        $account = $this->activeAccount('CODA', $iban);
        $outcomes = [];
        foreach (['021026', '031026'] as $day) {
            $records = [
                CodaRecords::header(),
                CodaRecords::oldBalance($iban, '012', 1_000_000, '011026'),
                CodaRecords::movement('0001', '0000', 'REF-1', 95_000, $day, $day, 'Cotisation'),
                CodaRecords::newBalance($iban, '012', 1_095_000, $day),
                CodaRecords::trailer(),
            ];
            $path = tempnam(sys_get_temp_dir(), 'finance_coda_') . '.cod';
            file_put_contents($path, implode("\r\n", $records) . "\r\n");
            $outcomes[] = $this->serviceWithRealParsers()
                ->import('coda', $path, 'releve.cod', null, 1, fn (Account $account): bool => true)
                ->accounts[0];
        }

        $this->assertSame([1, 1], array_map(static fn ($outcome) => $outcome->statementImport->linesNew, $outcomes));
        $this->assertSame([0, 0], array_column($outcomes, 'linesRedated'));
        $this->assertCount(2, $this->transactionRepository->findByAccountId($account->id));
    }

    /**
     * Older imports took for the bank's a reference the payer had typed:
     * the bank's own line, met later, is another payment.
     */
    public function testAKnownReferenceWithAnotherAmountKeepsItsDate(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];
        $this->import(1000.0);

        $this->parserFactory->lines = [$this->line('R1', '2026-10-05', -99.0, 'Autre paiement')];
        $outcome = $this->import(null)->accounts[0];

        $this->assertSame(0, $outcome->linesRedated);
        $this->assertSame([], $outcome->typedAdjustments);
        $movements = $this->transactionRepository->findByAccountId($this->account->id);
        $this->assertSame(['2026-10-02'], array_column($movements, 'transactionDate'));
    }

    #[DataProvider('retentionFormats')]
    public function testTheScoutYearFollowsTheNewDateUnlessSetByHand(string $format): void
    {
        $this->bankCode = $format;
        $opening = $format === 'bnp' ? 1000.0 : null;
        if ($opening === null) {
            $closing = new ClosingBalance(new \DateTimeImmutable('2026-10-02'), 1000.0);
            $this->parserFactory->balances = [$this->account->iban => $closing];
        }
        $previousYear = FinanceTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [
            $this->line('R1', '2026-09-01', -10.0, 'Achat'),
            $this->line('R2', '2025-10-01', -5.0, 'Camp'),
        ];
        $this->import($opening);
        $byHand = (int) $this->pdo->query("SELECT id FROM finance_transactions WHERE bank_reference = 'R2'")->fetchColumn();
        $currentYear = $this->fiscalYearRepository->findForDate('2026-09-01')->id;
        $this->transactionRepository->updateEditableFields($byHand, null, null, $currentYear);

        $this->parserFactory->lines = [
            $this->line('R1', '2026-08-31', -10.0, 'Achat'),
            $this->line('R2', '2025-09-30', -5.0, 'Camp'),
        ];
        $this->assertSame(2, $this->import(null)->accounts[0]->linesRedated);

        $years = $this->pdo->query(
            'SELECT bank_reference, fiscal_year_id FROM finance_transactions ORDER BY bank_reference'
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame(['R1' => $previousYear, 'R2' => $currentYear], array_map('intval', $years));
    }

    /**
     * After the first correction the date falls in the very year chosen by
     * hand; the second one must not take the choice for an automatic year.
     * $tracked: false for a choice older than the column recording it.
     */
    #[DataProvider('handSetYears')]
    public function testAYearSetByHandSurvivesASecondCorrection(bool $tracked): void
    {
        $previousYear = FinanceTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-09-01', -10.0, 'Camp')];
        $this->import(1000.0);
        $id = $this->transactionRepository->findByAccountId($this->account->id)[0]->id;
        $this->transactionRepository->updateEditableFields($id, null, null, $previousYear);
        if (!$tracked) {
            $this->pdo->exec('UPDATE finance_transactions SET fiscal_year_by_hand = 0');
        }

        foreach (['2026-08-31', '2026-09-01', '2026-08-30', '2026-09-02'] as $date) {
            $this->parserFactory->lines = [$this->line('R1', $date, -10.0, 'Camp')];
            $this->assertSame(1, $this->import(null)->accounts[0]->linesRedated);

            $movement = $this->transactionRepository->findById($id);
            $this->assertSame([$date, $previousYear], [$movement?->transactionDate, $movement?->fiscalYearId]);
        }
    }

    /** @return array<string, array{bool}> */
    public static function handSetYears(): array
    {
        return ['recorded' => [true], 'older than the record' => [false]];
    }

    /**
     * Friday's typed balance, Saturday's payment, corrected to Friday: the
     * payment moves into the typed balance and today's balance holds. And
     * back out of it the other way.
     */
    public function testADateCrossingTheTypedBalanceMovesTheAmountIntoIt(): void
    {
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];
        $this->import(1000.0);
        $this->parserFactory->lines[] = $this->line('R2', '2026-10-03', 95.0, 'Cotisation');
        $this->import(null);
        $this->assertSame(1095.0, $this->balanceAt('2026-10-31'), 'the premise');

        $this->parserFactory->lines[1] = $this->line('R2', '2026-10-02', 95.0, 'Cotisation');
        $this->assertSame(
            [['date' => '2026-10-02', 'amount' => 95.0]],
            $this->import(null)->accounts[0]->typedAdjustments
        );
        $this->assertSame(1095.0, $this->balanceAt('2026-10-31'));
        $this->assertSame(1095.0, $this->balanceAt('2026-10-02'));
        $last = $this->journalLines('statement_imported')[2];
        $this->assertSame([$this->account->id], $last['context']['opening_balance_adjusted']);
        $this->assertStringNotContainsString('95', self::rawWithoutImportId($last));

        $this->assertSame([], $this->import(null)->accounts[0]->typedAdjustments, 'the same file again');

        $this->parserFactory->lines[1] = $this->line('R2', '2026-10-04', 95.0, 'Cotisation');
        $this->assertSame(-95.0, $this->import(null)->accounts[0]->typedAdjustments[0]['amount']);
        $this->assertSame(1000.0, $this->balanceAt('2026-10-03'));
        $this->assertSame(1095.0, $this->balanceAt('2026-10-31'));
    }

    /** What the bank states is the bank's word: it never moves. */
    public function testABalanceAFileStatesIsNeverAdjusted(): void
    {
        $iban = $this->account->iban;
        $this->parserFactory->ibans = [$iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-03', 95.0, 'Cotisation')];
        $this->parserFactory->balances = [$iban => new ClosingBalance(new \DateTimeImmutable('2026-10-02'), 1000.0)];
        $this->import(null);

        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', 95.0, 'Cotisation')];
        $outcome = $this->import(null)->accounts[0];

        $this->assertSame(1, $outcome->linesRedated);
        $this->assertSame([], $outcome->typedAdjustments);
        $this->assertSame(1000.0, $this->checkpointRepository->findByAccountId($this->account->id)[0]->balance);
    }

    /**
     * Issue #2101: a known line given an old date would take its movement,
     * which settled a receivable, into a year the purge deletes. The whole
     * file is refused, its other lines included.
     */
    #[DataProvider('retentionFormats')]
    public function testAKnownLineSentBackBeforeThePreviousYearRefusesTheWholeFile(string $format): void
    {
        $this->bankCode = $format;
        $opening = $format === 'bnp' ? 1000.0 : null;
        if ($opening === null) {
            $closing = new ClosingBalance(new \DateTimeImmutable('2026-10-02'), 1000.0);
            $this->parserFactory->balances = [$this->account->iban => $closing];
        }
        FinanceTestHelper::createScoutYear($this->pdo, '2024-2025', '2024-09-01', '2025-08-31');
        FinanceTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $receivables = new ExpectedReceivableRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $receivable = $receivables->create('finance', 1, $this->account->id, 25000, '+++100/0000/00197+++', null);
        $this->parserFactory->ibans = [$this->account->iban];
        $payment = fn (string $date) => $this->line('R1', $date, 250.0, 'Virement +++100/0000/00197+++');
        $this->parserFactory->lines = [$payment('2026-10-02'), $this->line('R2', '2026-10-01', -3.0, 'Timbres')];
        $this->import($opening);
        $allocations = new ReceivableAllocationRepository($this->pdo);
        $this->assertCount(1, $allocations->findByReceivableId($receivable), 'the premise');
        $before = $this->pdo->query('SELECT * FROM finance_transactions ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);

        $this->parserFactory->lines = [
            $this->line('R2', '2026-09-30', -3.0, 'Timbres'),
            $payment('2025-03-15'),
            $this->line('R3', '2026-10-03', 5.0, 'Nouvelle'),
        ];
        try {
            $this->import(null);
            $this->fail('A movement sent back that far must refuse the file.');
        } catch (StatementImportRefused $e) {
            $this->assertSame(StatementImportRefused::REASON_DATE_MOVED_TOO_FAR_BACK, $e->reason);
            foreach (['250,00', 'R1', '02/10/2026', '15/03/2025'] as $named) {
                $this->assertStringContainsString($named, $e->getMessage());
            }
        }

        $after = $this->pdo->query('SELECT * FROM finance_transactions ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame($before, $after);
        $this->assertSame(1, $this->countStatementImports());
        $refusals = $this->journalLines(FinanceJournal::STATEMENT_IMPORT_REFUSED);
        $this->assertSame('date_moved_too_far_back', $refusals[0]['context']['reason']);
    }

    /**
     * The first reading of a known line is taken without a lock: the bound is
     * judged again on the locked row, and refusing there writes nothing.
     */
    public function testTheBoundIsJudgedAgainOnTheRowUnderItsLock(): void
    {
        FinanceTestHelper::createScoutYear($this->pdo, '2024-2025', '2024-09-01', '2025-08-31');
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];
        $this->import(1000.0);
        $id = $this->transactionRepository->findByAccountId($this->account->id)[0]->id;
        // What another import leaves between the two readings: the first
        // still sees the movement in the old year, the locked one does not.
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $stale = new class ($this->pdo, $encryption) extends TransactionRepository {
            public function findKnown(int $accountId, string $bankReference): ?KnownMovement
            {
                $now = parent::findKnown($accountId, $bankReference);

                if ($now === null) {
                    return null;
                }

                return new KnownMovement($now->id, '2025-03-15', $now->amount, $now->fiscalYearId, false);
            }
        };
        $this->transactionRepository = $stale;
        $this->service = ($this->makeService)(FinanceTestHelper::allocationService($this->pdo, $encryption));

        $this->parserFactory->lines = [
            $this->line('R2', '2026-10-03', 5.0, 'Nouvelle'),
            $this->line('R1', '2025-03-14', -10.0, 'Achat'),
        ];
        try {
            $this->import(null);
            $this->fail('The locked row says the movement would go back too far.');
        } catch (StatementImportRefused $e) {
            $this->assertSame(StatementImportRefused::REASON_DATE_MOVED_TOO_FAR_BACK, $e->reason);
        }

        $movements = $this->transactionRepository->findByAccountId($this->account->id);
        $this->assertSame([$id], array_column($movements, 'id'));
        $this->assertSame(['2026-10-02'], array_column($movements, 'transactionDate'));
    }

    public function testAFileSendingAMovementTooFarBackIsRefusedBeforeAnyWrite(): void
    {
        FinanceTestHelper::createScoutYear($this->pdo, '2024-2025', '2024-09-01', '2025-08-31');
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];
        $this->import(1000.0);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $counting = new class ($this->pdo, $encryption) extends TransactionRepository {
            public int $inserted = 0;

            public function insertOrSkip(
                int $accountId,
                int $fiscalYearId,
                string $bankReference,
                string $transactionDate,
                string $label,
                float $amount,
                ?int $categoryId,
                ?string $counterpartyName = null,
                ?string $counterpartyAccount = null,
                ?string $extraDetails = null,
                ?string $structuredCommunication = null
            ): ?KnownMovement {
                $this->inserted++;

                return parent::insertOrSkip(...func_get_args());
            }
        };
        $this->transactionRepository = $counting;
        $this->service = ($this->makeService)(FinanceTestHelper::allocationService($this->pdo, $encryption));

        $this->parserFactory->lines = [
            $this->line('R2', '2026-10-03', 5.0, 'Nouvelle'),
            $this->line('R1', '2025-03-15', -10.0, 'Achat'),
        ];
        try {
            $this->import(null);
            $this->fail('The file must be refused.');
        } catch (StatementImportRefused $e) {
            $this->assertSame(StatementImportRefused::REASON_DATE_MOVED_TOO_FAR_BACK, $e->reason);
        }

        $this->assertSame(0, $counting->inserted);
    }

    /** The purge goes by fiscal year, and a year chosen by hand does not follow the date. */
    public function testALineWhoseYearWasSetByHandTakesAnOldDateAndKeepsItsYear(): void
    {
        FinanceTestHelper::createScoutYear($this->pdo, '2024-2025', '2024-09-01', '2025-08-31');
        $previousYear = FinanceTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Camp')];
        $this->import(1000.0);
        $id = $this->transactionRepository->findByAccountId($this->account->id)[0]->id;
        $this->transactionRepository->updateEditableFields($id, null, null, $previousYear);

        $this->parserFactory->lines = [$this->line('R1', '2025-03-15', -10.0, 'Camp')];

        $this->assertSame(1, $this->import(null)->accounts[0]->linesRedated);
        $movement = $this->transactionRepository->findById($id);
        $this->assertSame(['2025-03-15', $previousYear], [$movement?->transactionDate, $movement?->fiscalYearId]);
    }

    public function testAKnownLineMovedIntoThePreviousYearIsAcceptedAndJournaledLineByLine(): void
    {
        FinanceTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];
        $this->import(1000.0);
        $id = $this->transactionRepository->findByAccountId($this->account->id)[0]->id;

        $this->parserFactory->lines = [$this->line('R1', '2025-09-01', -10.0, 'Achat')];
        $this->assertSame(1, $this->import(null)->accounts[0]->linesRedated);

        $this->assertSame(
            [['transaction_id' => $id, 'from' => '2026-10-02', 'to' => '2025-09-01']],
            $this->journalLines('statement_imported')[1]['context']['redated_lines']
        );
    }

    /** A movement already in an old year may still be corrected within it, or forward. */
    public function testAnOldMovementCorrectedWithinItsOwnYearIsAccepted(): void
    {
        FinanceTestHelper::createScoutYear($this->pdo, '2024-2025', '2024-09-01', '2025-08-31');
        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2025-03-15', -10.0, 'Achat')];
        $this->import(1000.0);

        $this->parserFactory->lines = [$this->line('R1', '2025-03-14', -10.0, 'Achat')];

        $this->assertSame(1, $this->import(null)->accounts[0]->linesRedated);
    }

    /**
     * The import id is random hexadecimal: it holds any two digits one day.
     *
     * @param array<string, mixed> $line of journalLines()
     */
    private static function rawWithoutImportId(array $line): string
    {
        return str_replace((string) $line['context']['import_id'], '', (string) $line['raw']);
    }

    private function balanceAt(string $date): ?float
    {
        return (new BalanceService($this->checkpointRepository, $this->transactionRepository))
            ->getBalanceAt($this->account, new \DateTimeImmutable($date));
    }

    private function lineWithoutReference(int $line, string $date, float $amount): UnimportedLine
    {
        return UnimportedLine::withoutReference($this->account->iban, $line, new \DateTimeImmutable($date), $amount);
    }

    public function testImportNeverAutoMatchesAReceiptWithNoKnownAmount(): void
    {
        $attachmentId = $this->createPendingReceipt(null, null, '2026-10-01 12:00:00');

        $this->parserFactory->ibans = [$this->account->iban];
        $this->parserFactory->lines = [$this->line('R1', '2026-10-02', -10.0, 'Achat')];

        $this->import(1000.0, 'a.csv');

        $this->assertSame([], $this->transactionAttachmentRepository->findTransactionIdsForAttachment($attachmentId));
    }
}

/**
 * @internal test double
 */
final class FakeStatementParser implements BankStatementParserInterface
{
    /**
     * @param list<string> $ibans
     * @param StatementLine[] $lines
     * @param array<string, ClosingBalance> $balances
     * @param list<UnimportedLine> $unimported
     */
    public function __construct(
        private array $ibans,
        private array $lines,
        private array $balances,
        private array $unimported = []
    ) {
    }

    public function unimportedLines(string $filePath): array
    {
        return $this->unimported;
    }

    public function statesBalances(): bool
    {
        return $this->balances !== [];
    }

    public function recognizes(string $filePath): bool
    {
        return true;
    }

    public function closingBalances(string $filePath): array
    {
        return $this->balances;
    }

    public function extractAccountIbans(string $filePath): array
    {
        return $this->ibans;
    }

    /**
     * @return StatementLine[]
     */
    public function parse(string $filePath): array
    {
        return $this->lines;
    }
}

/**
 * @internal test double — overrides create() so ImportServiceTest never
 * touches a real bank format, only the configured fake lines/IBANs.
 */
final class FakeBankStatementParserFactory extends BankStatementParserFactory
{
    /** @var list<string> */
    public array $ibans = [];

    /** @var StatementLine[] */
    public array $lines = [];

    /** @var array<string, ClosingBalance> */
    public array $balances = [];

    /** @var list<UnimportedLine> */
    public array $unimported = [];

    /** What detect() answers — the format name, or null for "not recognized". */
    public ?string $detected = 'bnp';

    public function create(string $bankCode): BankStatementParserInterface
    {
        return new FakeStatementParser($this->ibans, $this->lines, $this->balances, $this->unimported);
    }

    public function detect(string $filePath): ?string
    {
        return $this->detected;
    }
}
