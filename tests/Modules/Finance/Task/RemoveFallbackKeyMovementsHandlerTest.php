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
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\BalanceCheckpoint;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Task\RemoveFallbackKeyMovementsHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\UsesProductionEngine;

/**
 * The one-off removal of issue #2073, on the engine production runs: what
 * hangs on a movement goes with it by foreign key, which SQLite's suite
 * does not enforce.
 */
#[Group('database')]
final class RemoveFallbackKeyMovementsHandlerTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private TransactionRepository $transactions;
    private int $yearId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->transactions = new TransactionRepository($this->pdo, $this->encryption);
        $this->yearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        // As the manifest declares it: undeclared, the marker is never
        // written and the task comes back every hour for ever.
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/modules/finance/module.json'), true);
        $declared = array_column($manifest['settings'], null, 'key')[RemoveFallbackKeyMovementsHandler::DONE_SETTING];
        $this->settings()->register(
            $declared['key'],
            $declared['default_value'],
            $declared['type'],
            $declared['label'],
            $declared['description'],
            'finance',
            null,
            null,
            $declared['editable']
        );
    }

    public function testTheMovementsUnderAMadeUpKeyGoAndTheRestStays(): void
    {
        $camps = $this->account('Camps', 'BE00000000000001');
        $unit = $this->account('Unité', 'BE00000000000002');
        $madeUp = $this->movement($camps, 'bnp-0123456789abcdef01234567', 95.0);
        $this->movement($camps, 'bnp-76543210fedcba9876543210', 5.0);
        $kept = $this->movement($camps, '2612010000000042', 40.0);
        $coda = $this->movement($camps, 'coda-0123456789abcdef', 7.0);
        $byHand = $this->movement($camps, 'bnp-note', 3.0, Transaction::SOURCE_MANUAL);
        $onUnit = $this->movement($unit, 'bnp-0123456789abcdef01234567', 12.0);

        $this->pdo->exec("INSERT INTO files (relative_path, original_name, mime_type, size_bytes)
            VALUES ('a.pdf', 'a.pdf', 'application/pdf', 100)");
        $fileId = (int) $this->pdo->lastInsertId();
        $attachments = new AttachmentRepository($this->pdo, $this->encryption);
        $receipt = $attachments->create($camps, $fileId, 'application/pdf', 'a.pdf', null, null, null, null);
        (new TransactionAttachmentRepository($this->pdo))->associate($madeUp, $receipt);

        $receivables = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $receivable = $receivables->create('finance', 1, $camps, 9500, '+++100/0000/00197+++', null);
        $api = FinanceTestHelper::receivableService($this->pdo, $this->encryption, $receivables);
        $since = new \DateTimeImmutable('2026-09-01');
        $api->reconcilePayment('finance', $receivable, $madeUp, 9500, $since, 7, announcedCents: 9500);
        $this->assertSame('paid', $api->getReceivableStatus($receivable)['status'], 'the premise');
        $checkpoints = new BalanceCheckpointRepository($this->pdo);
        $checkpoints->create($camps, '2026-09-01', 1000.0, BalanceCheckpoint::SOURCE_IMPORT);
        $this->assertSame(1150.0, $this->balanceOf($camps), 'the premise');

        $this->handle();

        $left = $this->pdo->query('SELECT id FROM finance_transactions ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([$kept, $coda, $byHand], array_map('intval', $left));
        $this->assertNotContains($onUnit, $left);
        $this->assertSame(
            1,
            $attachments->countFilteredForAccount($camps, true, null),
            'its receipt is pending again'
        );
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM files WHERE id = {$fileId}")->fetchColumn());
        $this->assertSame('unpaid', $api->getReceivableStatus($receivable)['status']);
        $this->assertSame(1050.0, $this->balanceOf($camps));

        $this->assertSame(
            [['account_id' => $camps, 'movements' => 2], ['account_id' => $unit, 'movements' => 1]],
            $this->journaled()
        );
        $this->assertDone();
    }

    public function testNothingHappensWithoutSuchAMovement(): void
    {
        $camps = $this->account('Camps', 'BE00000000000001');
        $this->movement($camps, '2612010000000042', 40.0);

        $this->handle();

        $this->assertCount(1, $this->transactions->findByAccountId($camps));
        $this->assertSame([], $this->journaled());
        $this->assertDone();
    }

    /** The count exists nowhere else: without its line, nothing goes. */
    public function testAJournalFailureKeepsTheMovementsForTheNextRun(): void
    {
        $camps = $this->account('Camps', 'BE00000000000001');
        $this->movement($camps, 'bnp-0123456789abcdef01234567', 95.0);
        $broken = $this->createStub(JournalService::class);
        $broken->method('log')->willThrowException(new \RuntimeException('journal indisponible'));

        try {
            $this->handle($broken);
        } catch (\RuntimeException) {
            // The run's own error, reported by the scheduler.
        }

        $this->assertCount(1, $this->transactions->findByAccountId($camps));
        $this->assertSame(1, $this->pending(), 'it comes back');

        $this->handle();

        $this->assertCount(0, $this->transactions->findByAccountId($camps));
        $this->assertSame([['account_id' => $camps, 'movements' => 1]], $this->journaled());
    }

    /** The marker cannot be written yet: the chain goes on until it can. */
    public function testItComesBackWhileItsMarkerIsNotDeclared(): void
    {
        $this->pdo->exec("DELETE FROM settings WHERE setting_key = '"
            . RemoveFallbackKeyMovementsHandler::DONE_SETTING . "'");

        $this->handle();

        $this->assertSame(1, $this->pending());
    }

    private function assertDone(): void
    {
        $scheduler = new SchedulerService(new SchedulerRepository($this->pdo));
        RemoveFallbackKeyMovementsHandler::bootstrap($scheduler, $this->settings());
        $this->assertSame(0, $this->pending(), 'done once: never seeded again');
    }

    private function pending(): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = ? AND status = 'pending'");
        $stmt->execute([RemoveFallbackKeyMovementsHandler::TASK_KEY]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return list<array<string, int>>
     */
    private function journaled(): array
    {
        $contexts = $this->pdo->query(
            "SELECT context FROM event_log WHERE category = 'finance'"
            . " AND event_type = 'fallback_key_movements_removed' ORDER BY id"
        )->fetchAll(\PDO::FETCH_COLUMN);

        // MySQL's JSON type orders the keys its own way, MariaDB's keeps them.
        return array_map(static function ($context): array {
            $decoded = json_decode((string) $context, true);
            ksort($decoded);

            return $decoded;
        }, $contexts);
    }

    private function balanceOf(int $accountId): ?float
    {
        $account = (new AccountRepository($this->pdo, $this->encryption))->findById($accountId);
        \assert($account !== null);

        return (new BalanceService(new BalanceCheckpointRepository($this->pdo), $this->transactions))
            ->getBalanceAt($account, new \DateTimeImmutable('2026-12-31'));
    }

    private function account(string $name, string $iban): int
    {
        $accounts = new AccountRepository($this->pdo, $this->encryption);
        $id = $accounts->create($name, Account::TYPE_BANK, null, $iban, 'Titulaire', 'intendant');
        $accounts->updateStatus($id, Account::STATUS_ACTIVE);

        return $id;
    }

    private function movement(
        int $accountId,
        string $reference,
        float $amount,
        string $source = Transaction::SOURCE_IMPORT
    ): int {
        return $this->transactions->create(
            $accountId,
            $this->yearId,
            $reference,
            '2026-10-01',
            'x',
            $amount,
            null,
            null,
            $source,
            null
        );
    }

    private function settings(): SettingService
    {
        return new SettingService(new SettingRepository($this->pdo));
    }

    private function handle(?JournalService $journal = null): void
    {
        (new RemoveFallbackKeyMovementsHandler())->handle([], new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            $journal ?? new JournalService(new JournalRepository($this->pdo)),
            $this->settings(),
            $this->createStub(UserAccountRepository::class),
            sys_get_temp_dir()
        ));
    }
}
