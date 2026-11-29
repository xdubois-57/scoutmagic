<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\ReceivableAllocationRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Task\ReconcileReceivablesHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ReconcileReceivablesHandlerTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private int $accountId;
    private int $fiscalYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accountRepository = new AccountRepository($this->pdo, $this->encryption);
        $this->accountId = $accountRepository->create('Compte', Account::TYPE_BANK, null, null, null, 'intendant');
        $this->fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
    }

    /**
     * The case the task exists for: movements and receivables that both
     * predate the allocation model, with nothing written down between
     * them. One nightly run matches the whole history.
     */
    public function testItMatchesAHistoryThatPredatesTheAllocationModel(): void
    {
        $receivableId = (new ExpectedReceivableRepository($this->pdo, $this->encryption))
            ->create('finance', 1, $this->accountId, 4500, '+++123/4567/89012+++', null);
        (new TransactionRepository($this->pdo, $this->encryption))->create(
            $this->accountId, $this->fiscalYearId, 'REF-1', '2026-02-18',
            'Virement +++123/4567/89012+++', 45.00, null, null, Transaction::SOURCE_IMPORT, null
        );

        (new ReconcileReceivablesHandler())->handle([], $this->taskContext());

        $allocations = (new ReceivableAllocationRepository($this->pdo))->findByReceivableId($receivableId);
        $this->assertCount(1, $allocations);
        $this->assertSame(4500, $allocations[0]->amountCents);
    }

    /**
     * An imputation that appears overnight, with nobody having touched
     * anything, is exactly what a treasurer comes asking about — and the
     * pass used to leave no trace of having done it.
     */
    public function testAPassThatChangedSomethingSaysSo(): void
    {
        (new ExpectedReceivableRepository($this->pdo, $this->encryption))
            ->create('finance', 1, $this->accountId, 4500, '+++123/4567/89012+++', null);
        (new TransactionRepository($this->pdo, $this->encryption))->create(
            $this->accountId, $this->fiscalYearId, 'REF-1', '2026-02-18',
            'Virement +++123/4567/89012+++', 45.00, null, null, Transaction::SOURCE_IMPORT, null
        );

        (new ReconcileReceivablesHandler())->handle([], $this->taskContext());

        $entry = (new JournalRepository($this->pdo))->search()[0];
        $this->assertSame('receivable_allocations_reconciled', $entry['event_type']);
        $this->assertSame(1, json_decode((string) $entry['context'], true)['allocations']);
    }

    /**
     * A settled installation writes nothing on this pass by design, and a
     * nightly line saying so would be the flood rather than the answer.
     */
    public function testASettledInstallationLeavesNothingInTheJournal(): void
    {
        (new ReconcileReceivablesHandler())->handle([], $this->taskContext());

        $this->assertSame([], (new JournalRepository($this->pdo))->search());
    }

    public function testASecondRunWritesNothingMore(): void
    {
        (new ExpectedReceivableRepository($this->pdo, $this->encryption))
            ->create('finance', 1, $this->accountId, 4500, '+++123/4567/89012+++', null);
        (new TransactionRepository($this->pdo, $this->encryption))->create(
            $this->accountId, $this->fiscalYearId, 'REF-1', '2026-02-18',
            'Virement +++123/4567/89012+++', 45.00, null, null, Transaction::SOURCE_IMPORT, null
        );

        (new ReconcileReceivablesHandler())->handle([], $this->taskContext());
        (new ReconcileReceivablesHandler())->handle([], $this->taskContext());

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receivable_allocations')->fetchColumn());
    }

    public function testItSchedulesItsNextRun(): void
    {
        (new ReconcileReceivablesHandler())->handle([], $this->taskContext());

        $scheduled = (new SchedulerService(new SchedulerRepository($this->pdo)))
            ->find('finance', 'reconcile_receivables', 'nightly');

        $this->assertNotNull($scheduled);
        $this->assertSame('pending', $scheduled['status']);
    }

    public function testItDoesNotPileUpASecondPendingRun(): void
    {
        (new ReconcileReceivablesHandler())->handle([], $this->taskContext());
        (new ReconcileReceivablesHandler())->handle([], $this->taskContext());

        $count = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'reconcile_receivables' AND status = 'pending'"
        )->fetchColumn();

        $this->assertSame(1, $count);
    }

    /**
     * One account whose receivables cannot be read — here a label that no
     * longer decrypts — used to throw out of the whole pass: every account
     * after it went unreconciled, that night and every night after (issue
     * #1445). It is said in the journal, by account, and the others are
     * reconciled all the same.
     */
    public function testAnAccountThatFailsDoesNotStopTheOthers(): void
    {
        $accounts = new AccountRepository($this->pdo, $this->encryption);
        // Named to sort first: findAllOrdered() goes by name, so the
        // failing account is reached before the healthy one.
        $brokenId = $accounts->create('A — compte illisible', Account::TYPE_BANK, null, null, null, 'intendant');
        $receivables = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $brokenReceivable = $receivables->create('finance', 1, $brokenId, 1000, '+++111/1111/11111+++', 'Cotisation');
        $this->pdo->prepare('UPDATE finance_expected_receivables SET label_encrypted = ? WHERE id = ?')
            ->execute(['not-a-ciphertext', $brokenReceivable]);

        $healthyReceivable = $receivables->create('finance', 1, $this->accountId, 4500, '+++123/4567/89012+++', null);
        (new TransactionRepository($this->pdo, $this->encryption))->create(
            $this->accountId, $this->fiscalYearId, 'REF-1', '2026-02-18',
            'Virement +++123/4567/89012+++', 45.00, null, null, Transaction::SOURCE_IMPORT, null
        );

        (new ReconcileReceivablesHandler())->handle([], $this->taskContext());

        $this->assertCount(
            1,
            (new ReceivableAllocationRepository($this->pdo))->findByReceivableId($healthyReceivable),
            'the account after the failing one is reconciled'
        );

        $failures = array_values(array_filter(
            (new JournalRepository($this->pdo))->search(),
            static fn(array $entry): bool => $entry['event_type'] === 'receivable_reconciliation_failed'
        ));
        $this->assertCount(1, $failures);
        $this->assertSame('finance', $failures[0]['category']);
        $this->assertSame('error', $failures[0]['level']);
        $context = json_decode((string) $failures[0]['context'], true);
        $this->assertSame($brokenId, $context['account_id']);
        $this->assertIsString($context['error_class']);
        $this->assertTrue(class_exists($context['error_class']), 'the class of the exception, nothing it says');

        $this->assertSame(1, $this->pendingRuns(), 'and the next night is on the clock');
    }

    /**
     * The journal line about a failing account cannot itself stop the pass:
     * when writing it throws too, the accounts after are still reconciled.
     */
    public function testAJournalThatCannotRecordTheFailureDoesNotStopTheOthers(): void
    {
        $accounts = new AccountRepository($this->pdo, $this->encryption);
        $brokenId = $accounts->create('A — compte illisible', Account::TYPE_BANK, null, null, null, 'intendant');
        $receivables = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $brokenReceivable = $receivables->create('finance', 1, $brokenId, 1000, '+++111/1111/11111+++', 'Cotisation');
        $this->pdo->prepare('UPDATE finance_expected_receivables SET label_encrypted = ? WHERE id = ?')
            ->execute(['not-a-ciphertext', $brokenReceivable]);
        $healthyReceivable = $receivables->create('finance', 1, $this->accountId, 4500, '+++123/4567/89012+++', null);
        (new TransactionRepository($this->pdo, $this->encryption))->create(
            $this->accountId, $this->fiscalYearId, 'REF-1', '2026-02-18',
            'Virement +++123/4567/89012+++', 45.00, null, null, Transaction::SOURCE_IMPORT, null
        );
        $journal = new class (new JournalRepository($this->pdo)) extends JournalService {
            public function log(
                string $category,
                string $type,
                string $level,
                string $description,
                array $context = [],
                ?int $userId = null
            ): void {
                if ($type === 'receivable_reconciliation_failed') {
                    throw new \PDOException('journal unavailable');
                }
                parent::log($category, $type, $level, $description, $context, $userId);
            }
        };
        $base = $this->taskContext();
        $context = new TaskContext(
            $base->connection,
            $this->encryption,
            $this->createStub(MailService::class),
            $journal,
            new SettingService(new SettingRepository($this->pdo)),
            $this->createStub(UserAccountRepository::class),
            sys_get_temp_dir()
        );

        $previous = ini_set('error_log', '/dev/null');
        try {
            (new ReconcileReceivablesHandler())->handle([], $context);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        $this->assertCount(
            1,
            (new ReceivableAllocationRepository($this->pdo))->findByReceivableId($healthyReceivable),
            'the account after the failing one is reconciled although the journal refused the failure line'
        );
        $this->assertSame(1, $this->pendingRuns());
    }

    /**
     * A run that throws before it reaches any account — the accounts
     * themselves cannot be read — still arms the next night. Re-arming was
     * the last statement of handle(), so one bad night ended the chain
     * until somebody opened « Configuration > Finances » (issue #1445).
     */
    public function testARunThatThrowsStillArmsTheNextOne(): void
    {
        $this->pdo->exec('DROP TABLE finance_accounts');

        try {
            (new ReconcileReceivablesHandler())->handle([], $this->taskContext());
            $this->fail('the failure is not swallowed: the runner records it');
        } catch (\PDOException) {
            // expected
        }

        $this->assertSame(1, $this->pendingRuns());
    }

    /**
     * The re-arm shares the run's connection, so a run that failed for a
     * database reason is a run whose re-arm fails too. The scheduler must
     * still record WHY the run failed — the re-arm's error, thrown from a
     * bare `finally`, used to replace it — and the lost re-arm is said on
     * its own line.
     */
    public function testARunThatThrowsKeepsItsOwnErrorWhenTheRearmFailsToo(): void
    {
        $this->pdo->exec('DROP TABLE finance_accounts');
        $this->pdo->exec('DROP TABLE scheduled_actions');

        try {
            (new ReconcileReceivablesHandler())->handle([], $this->taskContext());
            $this->fail('the run\'s failure propagates');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('finance_accounts', $e->getMessage(), 'the run\'s error, not the re-arm\'s');
        }

        $failures = array_values(array_filter(
            (new JournalRepository($this->pdo))->search(),
            static fn(array $entry): bool => $entry['event_type'] === 'task_rearm_failed'
        ));
        $this->assertCount(1, $failures);
        $this->assertSame('error', $failures[0]['level']);
        $this->assertSame(
            ['task_key' => 'reconcile_receivables', 'error_class' => \PDOException::class],
            json_decode((string) $failures[0]['context'], true)
        );
    }

    /** A run that succeeded and only failed to re-arm: that failure is the task's, and the scheduler records it. */
    public function testASuccessfulRunWhoseRearmFailsReportsTheRearmFailure(): void
    {
        $this->pdo->exec('DROP TABLE scheduled_actions');

        try {
            (new ReconcileReceivablesHandler())->handle([], $this->taskContext());
            $this->fail('the re-arm\'s failure propagates');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('scheduled_actions', $e->getMessage());
        }
    }

    public function testBootstrapSeedsTheChainOnceUnderTheReferenceTheHandlerRearms(): void
    {
        $scheduler = new SchedulerService(new SchedulerRepository($this->pdo));
        ReconcileReceivablesHandler::bootstrap($scheduler);
        ReconcileReceivablesHandler::bootstrap($scheduler);
        (new ReconcileReceivablesHandler())->handle([], $this->taskContext());

        $this->assertSame(1, $this->pendingRuns());
        $this->assertNotNull($scheduler->find('finance', ReconcileReceivablesHandler::TASK_KEY, 'nightly'));
    }

    private function pendingRuns(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'reconcile_receivables' AND status = 'pending'"
        )->fetchColumn();
    }

    private function taskContext(): TaskContext
    {
        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            $this->createStub(UserAccountRepository::class),
            sys_get_temp_dir()
        );
    }
}
