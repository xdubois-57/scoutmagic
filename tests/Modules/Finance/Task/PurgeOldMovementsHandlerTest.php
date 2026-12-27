<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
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
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Task\PurgeOldMovementsHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnremovableFiles;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class PurgeOldMovementsHandlerTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private AccountRepository $accountRepository;
    private FiscalYearRepository $fiscalYearRepository;
    private TransactionRepository $transactionRepository;
    private TransactionAttachmentRepository $transactionAttachmentRepository;
    private AttachmentRepository $attachmentRepository;
    private BalanceCheckpointRepository $checkpointRepository;
    private BalanceService $balanceService;
    private EncryptedFileStorageService $fileStorage;
    private string $storagePath;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->accountRepository = new AccountRepository($this->pdo, $this->encryption);
        $this->fiscalYearRepository = new FiscalYearRepository($this->pdo, new \Core\Config\ScoutYearService($this->pdo));
        $this->transactionRepository = new TransactionRepository($this->pdo, $this->encryption);
        $this->transactionAttachmentRepository = new TransactionAttachmentRepository($this->pdo);
        $this->attachmentRepository = new AttachmentRepository($this->pdo, $this->encryption);
        $this->checkpointRepository = new BalanceCheckpointRepository($this->pdo);
        $this->balanceService = new BalanceService($this->checkpointRepository, $this->transactionRepository);
        $this->storagePath = sys_get_temp_dir() . '/finance_purge_test_' . uniqid();
        $this->fileStorage = new EncryptedFileStorageService(new FileRepository($this->pdo), $this->encryption, $this->storagePath);

        $this->accountId = $this->accountRepository->create('Compte', Account::TYPE_BANK, null, 'BE00000000000001', 'Titulaire', 'intendant');
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")->execute([$this->accountId]);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->storagePath)) {
            $this->removeDirectory($this->storagePath);
        }
    }

    private function removeDirectory(string $dir): void
    {
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function createTaskContext(): TaskContext
    {
        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            $this->createStub(UserAccountRepository::class),
            $this->storagePath
        );
    }

    private function createTransaction(int $fiscalYearId, string $date, float $amount, ?string $ref = null): int
    {
        return $this->transactionRepository->create(
            $this->accountId, $fiscalYearId, $ref ?? 'ref-' . uniqid(), $date, 'x', $amount, null, null, Transaction::SOURCE_MANUAL, null
        );
    }

    public function testHandleIsNoOpWhenNoFiscalYearIsOldEnough(): void
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2026-2027', '2026-09-01', '2027-08-31');
        $this->createTransaction($fiscalYearId, '2026-10-01', -20.0);

        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $this->assertCount(1, $this->transactionRepository->findByAccountId($this->accountId));
    }

    public function testHandlePurgesOldestQualifyingFiscalYearOnly(): void
    {
        $oldest = FinanceTestHelper::createScoutYear($this->pdo,'2014-2015', '2014-09-01', '2015-08-31');
        $middle = FinanceTestHelper::createScoutYear($this->pdo,'2015-2016', '2015-09-01', '2016-08-31');
        $this->createTransaction($oldest, '2015-01-01', -10.0);
        $this->createTransaction($middle, '2016-01-01', -20.0);

        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $remaining = $this->transactionRepository->findByAccountId($this->accountId);
        $this->assertCount(1, $remaining);
        $this->assertSame($middle, $remaining[0]->fiscalYearId);
    }

    /**
     * Issue #2122, the ticket's own figures: 1000 € stated on 01/09/2014, a
     * 100 € debit dated 01/10/2015 and attached by hand to 2014-2015. The
     * balance the purge writes stops on 31/08/2015, so deleting that debit
     * with its year turned 900 € back into 1000 €.
     */
    public function testAMovementDatedAfterItsYearsEndWaitsForTheYearOfItsDate(): void
    {
        [$attachedTo, $dated] = $this->twoOldYears();
        $this->checkpointRepository->create($this->accountId, '2014-09-01', 1000.0, BalanceCheckpoint::SOURCE_MANUAL);
        $this->createTransaction($attachedTo, '2015-01-10', -50.0);
        $late = $this->createTransaction($attachedTo, '2015-10-01', -100.0);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertSame([$late], $this->transactionIds());
        $this->assertSame(850.0, $this->todaysBalance());

        // Its date's year next: it goes then, and is counted in the balance.
        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertSame([], $this->transactionIds());
        $this->assertSame(850.0, $this->todaysBalance());
        $this->assertSame(
            $this->fiscalYearRepository->findById($dated)?->endDate,
            $this->checkpointRepository->findByAccountId($this->accountId)[0]->checkpointDate
        );
    }

    /** It is kept with its receipt as long as the year of its date is. */
    public function testALateMovementKeepsItsReceiptWhileTheYearOfItsDateIsKept(): void
    {
        $attachedTo = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $late = $this->createTransaction($attachedTo, date('Y-m-d', strtotime('-1 month')), -100.0);
        $fileId = $this->fileStorage->store('receipt', 'application/pdf', 'r.pdf', 'finance/receipts', 'intendant');
        $attachmentId = $this->attachmentRepository->create(null, $fileId, 'application/pdf', 'r.pdf', null, null, null, 1);
        $this->transactionAttachmentRepository->associate($late, $attachmentId);
        $this->checkpointRepository->create($this->accountId, '2014-09-01', 1000.0, BalanceCheckpoint::SOURCE_MANUAL);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertSame([$late], $this->transactionIds());
        $this->assertNotNull($this->attachmentRepository->findById($attachmentId));
        $this->assertSame(900.0, $this->todaysBalance());
        // Nothing to purge: nothing written, and nothing said.
        $this->assertCount(1, $this->checkpointRepository->findByAccountId($this->accountId));
        $this->assertSame(0, $this->countEvents('movements_purged'));
    }

    /**
     * A year left with only such movements is not the one to purge: the
     * purge would stand on it every month (issue #1442).
     */
    public function testAYearHoldingOnlyLaterDatedMovementsDoesNotStallThePurge(): void
    {
        $emptied = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $next = FinanceTestHelper::createScoutYear($this->pdo, '2015-2016', '2015-09-01', '2016-08-31');
        $late = $this->createTransaction($emptied, date('Y-m-d', strtotime('-1 month')), -100.0);
        $old = $this->createTransaction($next, '2016-01-01', -20.0);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertSame([$late], $this->transactionIds());
        $this->assertNotContains($old, $this->transactionIds());
    }

    /** The other direction is unchanged: the later year keeps it. */
    public function testAMovementAttachedToALaterYearThanItsDateStaysWithThatYear(): void
    {
        [$older, $later] = $this->twoOldYears();
        $this->checkpointRepository->create($this->accountId, '2014-09-01', 1000.0, BalanceCheckpoint::SOURCE_MANUAL);
        $this->createTransaction($older, '2015-01-10', -50.0);
        $early = $this->createTransaction($later, '2015-08-01', -100.0);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertSame([$early], $this->transactionIds());
        $this->assertSame(850.0, $this->todaysBalance());
    }

    /**
     * @return array{int, int} 2014-2015 and 2015-2016, both out of retention
     */
    private function twoOldYears(): array
    {
        return [
            FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31'),
            FinanceTestHelper::createScoutYear($this->pdo, '2015-2016', '2015-09-01', '2016-08-31'),
        ];
    }

    /** @return list<int> */
    private function transactionIds(): array
    {
        return array_values(array_map(
            static fn(Transaction $transaction): int => $transaction->id,
            $this->transactionRepository->findByAccountId($this->accountId)
        ));
    }

    private function todaysBalance(): ?float
    {
        $this->balanceService->forgetAccount($this->accountId);
        $account = $this->accountRepository->findById($this->accountId);
        \assert($account !== null);

        return $this->balanceService->getBalanceAt($account, new \DateTimeImmutable());
    }

    public function testHandleDeletesTransactionsInPurgedFiscalYear(): void
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2014-2015', '2014-09-01', '2015-08-31');
        $this->createTransaction($fiscalYearId, '2015-01-01', -10.0);
        $this->createTransaction($fiscalYearId, '2015-02-01', -20.0);

        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $this->assertCount(0, $this->transactionRepository->findByAccountId($this->accountId));
    }

    public function testHandlePhysicallyDeletesOrphanedAttachment(): void
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2014-2015', '2014-09-01', '2015-08-31');
        $transactionId = $this->createTransaction($fiscalYearId, '2015-01-01', -10.0);

        $fileId = $this->fileStorage->store('receipt content', 'application/pdf', 'r.pdf', 'finance/receipts', 'intendant');
        $attachmentId = $this->attachmentRepository->create(null, $fileId, 'application/pdf', 'r.pdf', null, null, null, 1);
        $this->transactionAttachmentRepository->associate($transactionId, $attachmentId);

        $file = $this->attachmentRepository->findById($attachmentId);
        $diskPath = $this->storagePath . '/' . (new FileRepository($this->pdo))->findById($file->fileId)->relativePath;
        $this->assertFileExists($diskPath);

        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $this->assertNull($this->attachmentRepository->findById($attachmentId));
        $this->assertFileDoesNotExist($diskPath);
    }

    /**
     * A file the disk will not release rolls the whole receipt back (issue
     * #1705): the receipt row and the `files` record stay, findable and
     * journaled — where the old order deleted both rows and left bytes
     * nothing referenced. The receipt is stamped so a later run tries again
     * (issue #1875, tests below).
     */
    public function testAReceiptWhoseFileCannotBeRemovedIsKeptWhole(): void
    {
        $this->storagePath = UnremovableFiles::root();
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $transactionId = $this->createTransaction($fiscalYearId, '2015-01-01', -10.0);
        $files = new FileRepository($this->pdo);
        $fileId = $files->create(
            'finance/receipts/stuck.pdf.enc', 'r.pdf', 'application/pdf', 7, 'intendant', null, null, true
        );
        $attachmentId = $this->attachmentRepository->create(
            null, $fileId, 'application/pdf', 'r.pdf', null, null, null, 1
        );
        $this->transactionAttachmentRepository->associate($transactionId, $attachmentId);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertNotNull($this->attachmentRepository->findById($attachmentId));
        $this->assertNotNull($files->findById($fileId));
        $this->assertSame(
            1,
            (int) $this->pdo
                ->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'receipt_purge_failed'")
                ->fetchColumn()
        );
    }

    /**
     * A receipt the first purge could not delete (#1875): its row, its
     * `files` record and its blob on a disk that refuses the removal.
     *
     * @return array{attachmentId: int, fileId: int, diskPath: string, realStorage: string}
     */
    private function receiptWhoseFirstPurgeFails(): array
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $transactionId = $this->createTransaction($fiscalYearId, '2015-01-01', -10.0);
        $fileId = $this->fileStorage->store('receipt content', 'application/pdf', 'r.pdf', 'finance/receipts', 'intendant');
        $attachmentId = $this->attachmentRepository->create(null, $fileId, 'application/pdf', 'r.pdf', null, null, null, 1);
        $this->transactionAttachmentRepository->associate($transactionId, $attachmentId);
        $diskPath = $this->storagePath . '/' . (new FileRepository($this->pdo))->findById($fileId)->relativePath;
        $this->assertFileExists($diskPath);

        $realStorage = $this->storagePath;
        $this->storagePath = UnremovableFiles::root();
        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());
        $this->storagePath = $realStorage;

        return ['attachmentId' => $attachmentId, 'fileId' => $fileId, 'diskPath' => $diskPath, 'realStorage' => $realStorage];
    }

    private function purgeFailedAt(int $attachmentId): ?string
    {
        $value = $this->pdo->query("SELECT purge_failed_at FROM finance_attachments WHERE id = $attachmentId")
            ->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    private function countEvents(string $type): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = '$type'")->fetchColumn();
    }

    public function testAReceiptTheDiskRefusedIsDeletedByALaterRun(): void
    {
        $failed = $this->receiptWhoseFirstPurgeFails();
        $this->assertNotNull($this->attachmentRepository->findById($failed['attachmentId']));
        $this->assertNotNull($this->purgeFailedAt($failed['attachmentId']));

        // The disk is back, and no fiscal year is left to purge.
        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertNull($this->attachmentRepository->findById($failed['attachmentId']));
        $this->assertNull((new FileRepository($this->pdo))->findById($failed['fileId']));
        $this->assertFileDoesNotExist($failed['diskPath']);
        $this->assertSame(1, $this->countEvents('receipt_purge_failed'));
        $this->assertSame(1, $this->countEvents('receipt_purge_retried'));
    }

    public function testAnUnlinkedReceiptWithoutTheMarkerSurvivesEveryRun(): void
    {
        // Filed, never linked: the purge never deletes a receipt nobody linked yet.
        $fileId = $this->fileStorage->store('waiting', 'application/pdf', 'w.pdf', 'finance/receipts', 'intendant');
        $waitingId = $this->attachmentRepository->create(null, $fileId, 'application/pdf', 'w.pdf', null, null, null, 1);
        $waitingPath = $this->storagePath . '/' . (new FileRepository($this->pdo))->findById($fileId)->relativePath;

        $failed = $this->receiptWhoseFirstPurgeFails();
        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertNull($this->attachmentRepository->findById($failed['attachmentId']));
        $this->assertNotNull($this->attachmentRepository->findById($waitingId));
        $this->assertNull($this->purgeFailedAt($waitingId));
        $this->assertFileExists($waitingPath);
    }

    public function testAMarkedReceiptAMovementHoldsAgainIsKeptAndUnmarked(): void
    {
        $failed = $this->receiptWhoseFirstPurgeFails();
        $recent = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $transactionId = $this->createTransaction($recent, '2026-10-01', -5.0);
        $this->transactionAttachmentRepository->associate($transactionId, $failed['attachmentId']);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertNotNull($this->attachmentRepository->findById($failed['attachmentId']));
        $this->assertNull($this->purgeFailedAt($failed['attachmentId']));
        $this->assertFileExists($failed['diskPath']);
        $this->assertSame(0, $this->countEvents('receipt_purge_retried'));
    }

    public function testAFailedRetryKeepsTheMarkerAndJournalsAgain(): void
    {
        $failed = $this->receiptWhoseFirstPurgeFails();
        $firstStamp = $this->purgeFailedAt($failed['attachmentId']);
        $this->assertNotNull($firstStamp);

        $this->storagePath = UnremovableFiles::root();
        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());
        $this->storagePath = $failed['realStorage'];

        $this->assertNotNull($this->attachmentRepository->findById($failed['attachmentId']));
        $this->assertSame($firstStamp, $this->purgeFailedAt($failed['attachmentId']));
        $this->assertSame(2, $this->countEvents('receipt_purge_failed'));
        $this->assertFileExists($failed['diskPath']);

        // And the run after that, with the disk back, finishes the job.
        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());
        $this->assertNull($this->attachmentRepository->findById($failed['attachmentId']));
        $this->assertFileDoesNotExist($failed['diskPath']);
    }

    public function testHandleKeepsAttachmentStillAssociatedWithSurvivingTransaction(): void
    {
        $oldFiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2014-2015', '2014-09-01', '2015-08-31');
        $recentFiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2026-2027', '2026-09-01', '2027-08-31');
        $oldTransactionId = $this->createTransaction($oldFiscalYearId, '2015-01-01', -10.0);
        $recentTransactionId = $this->createTransaction($recentFiscalYearId, '2026-10-01', -5.0);

        $fileId = $this->fileStorage->store('receipt content', 'application/pdf', 'r.pdf', 'finance/receipts', 'intendant');
        $attachmentId = $this->attachmentRepository->create(null, $fileId, 'application/pdf', 'r.pdf', null, null, null, 1);
        $this->transactionAttachmentRepository->associate($oldTransactionId, $attachmentId);
        $this->transactionAttachmentRepository->associate($recentTransactionId, $attachmentId);

        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $this->assertNotNull($this->attachmentRepository->findById($attachmentId));
        $this->assertSame([$recentTransactionId], $this->transactionAttachmentRepository->findTransactionIdsForAttachment($attachmentId));
    }

    public function testHandleKeepsArchivedOrphanedAttachmentEligibleForDeletion(): void
    {
        // An archived (not active) attachment with zero remaining
        // associations is still purged — "actifs ou archivés" per spec.
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2014-2015', '2014-09-01', '2015-08-31');
        $transactionId = $this->createTransaction($fiscalYearId, '2015-01-01', -10.0);

        $fileId = $this->fileStorage->store('receipt content', 'application/pdf', 'r.pdf', 'finance/receipts', 'intendant');
        $attachmentId = $this->attachmentRepository->create(null, $fileId, 'application/pdf', 'r.pdf', null, null, null, 1);
        $this->transactionAttachmentRepository->associate($transactionId, $attachmentId);
        $this->attachmentRepository->archive($attachmentId);

        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $this->assertNull($this->attachmentRepository->findById($attachmentId));
    }

    public function testHandleCreatesConsolidatedCheckpointAndRemovesOldOnes(): void
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2014-2015', '2014-09-01', '2015-08-31');
        $this->checkpointRepository->create($this->accountId, '2014-09-01', 1000.0, BalanceCheckpoint::SOURCE_MANUAL);
        $this->createTransaction($fiscalYearId, '2015-01-01', -100.0);

        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $checkpoints = $this->checkpointRepository->findByAccountId($this->accountId);
        $this->assertCount(1, $checkpoints);
        $this->assertSame('2015-08-31', $checkpoints[0]->checkpointDate);
        $this->assertSame(900.0, $checkpoints[0]->balance);
    }

    /**
     * Issue #2113: a year older than the first balance has a figure on
     * screen, counted backwards; the purge does not make a reference of it,
     * which a later correction of that balance would not reach.
     */
    public function testAYearBeforeTheFirstBalanceLeavesNoCheckpoint(): void
    {
        $old = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $this->createTransaction($old, '2015-01-01', -100.0);
        $this->checkpointRepository->create($this->accountId, '2015-10-01', 1000.0, BalanceCheckpoint::SOURCE_TYPED);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $dates = array_column($this->checkpointRepository->findByAccountId($this->accountId), 'checkpointDate');
        $this->assertSame(['2015-10-01'], $dates);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
    }

    public function testHandlePreservesBalanceContinuityAfterPurge(): void
    {
        $oldFiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2014-2015', '2014-09-01', '2015-08-31');
        $recentFiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2026-2027', '2026-09-01', '2027-08-31');
        $this->checkpointRepository->create($this->accountId, '2014-09-01', 1000.0, BalanceCheckpoint::SOURCE_MANUAL);
        $this->createTransaction($oldFiscalYearId, '2015-01-01', -100.0);
        $this->createTransaction($recentFiscalYearId, '2026-10-01', -50.0);

        $account = $this->accountRepository->findById($this->accountId);
        $balanceBefore = $this->balanceService->getBalanceAt($account, new \DateTimeImmutable('2026-10-01'));

        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $balanceAfter = $this->balanceService->getBalanceAt($account, new \DateTimeImmutable('2026-10-01'));

        $this->assertSame($balanceBefore, $balanceAfter);
        $this->assertSame(850.0, $balanceAfter);
    }

    /**
     * The consolidated checkpoint is the last write of the purge's
     * transaction; refused, the movements, their receipt links and the
     * receipt itself are all still there, and nothing claims a purge.
     */
    public function testACheckpointTheDatabaseRefusesRollsBackThePurgeAndKeepsTheReceipt(): void
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $transactionId = $this->createTransaction($fiscalYearId, '2015-01-01', -10.0);
        $this->checkpointRepository->create($this->accountId, '2014-09-01', 100.0, BalanceCheckpoint::SOURCE_MANUAL);
        $fileId = $this->fileStorage->store(
            'receipt content', 'application/pdf', 'r.pdf', 'finance/receipts', 'intendant'
        );
        $attachmentId = $this->attachmentRepository->create(
            null, $fileId, 'application/pdf', 'r.pdf', null, null, null, 1
        );
        $this->transactionAttachmentRepository->associate($transactionId, $attachmentId);
        $this->pdo->exec(
            "CREATE TRIGGER refuse_checkpoint BEFORE INSERT ON finance_balance_checkpoints
             BEGIN SELECT RAISE(ABORT, 'refused by the test'); END"
        );

        try {
            (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());
            $this->fail('the refusal was swallowed');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('refused by the test', $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertCount(1, $this->transactionRepository->findByAccountId($this->accountId));
        $this->assertSame(
            [$transactionId],
            $this->transactionAttachmentRepository->findTransactionIdsForAttachment($attachmentId)
        );
        $this->assertNotNull($this->attachmentRepository->findById($attachmentId));
        $stored = (new FileRepository($this->pdo))->findById($fileId);
        $this->assertNotNull($stored, 'the receipt\'s file row is gone');
        $this->assertFileExists($this->storagePath . '/' . $stored->relativePath, 'the receipt\'s bytes are gone');
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM finance_balance_checkpoints')->fetchColumn(),
            'the opening checkpoint the purge deleted is back'
        );
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'movements_purged'")
                ->fetchColumn()
        );
    }

    public function testHandleJournalsThePurge(): void
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2014-2015', '2014-09-01', '2015-08-31');
        $this->createTransaction($fiscalYearId, '2015-01-01', -10.0);

        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $stmt = $this->pdo->prepare("SELECT * FROM event_log WHERE category = 'finance' AND event_type = 'movements_purged'");
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertStringNotContainsString('BE00000000000001', $row['description'] ?? '');
    }

    /**
     * Issue #1442, on the suite's own engine (no foreign keys, so no
     * cascade): the purge itself deletes the allocations it froze, and a
     * receivable never counts a share twice.
     */
    public function testHandleFreezesTheSettlementOfAReceivableItsMovementsPaid(): void
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $receivables = new \Modules\Finance\Repository\ExpectedReceivableRepository($this->pdo, $this->encryption);
        $allocations = new \Modules\Finance\Repository\ReceivableAllocationRepository($this->pdo);
        $receivableId = $receivables->create('finance', 1, $this->accountId, 4500, '+++100/0000/00197+++', null);
        $credit = $this->createTransaction($fiscalYearId, '2015-01-01', 45.0);
        $refund = $this->createTransaction($fiscalYearId, '2015-02-01', -5.0);
        $allocations->create($credit, $receivableId, 4500, 'auto', null);
        $allocations->create($refund, $receivableId, -500, 'manual', 7);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertSame([], $allocations->findByReceivableId($receivableId), 'deleted with their movements');
        $receivable = $receivables->findById($receivableId);
        $this->assertNotNull($receivable);
        $this->assertSame(4500, $receivable->purgedAllocatedCents);
        $this->assertSame(500, $receivable->purgedRefundedCents);
        $this->assertSame(0, $receivable->purgedSurplusCents, 'a credit exactly absorbed leaves no surplus');
        $settlement = FinanceTestHelper::allocationService($this->pdo, $this->encryption, $receivables)
            ->settlementFor($receivable);
        $this->assertSame(\Modules\Finance\Service\ReceivableSettlement::STATUS_PAID, $settlement->status);
        $this->assertSame(4500, $settlement->amountAllocatedCents);
        $this->assertSame(500, $settlement->amountRefundedCents);

        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'movements_purged'"
        )->fetchColumn(), true);
        $this->assertSame(2, $context['transactions']);
        $this->assertSame(1, $context['receivables_settled']);
        $this->assertSame(5, $context['retention_years']);
        $this->assertSame($fiscalYearId, $context['fiscal_year_id']);
        $this->assertSame($this->accountId, $context['account_id']);
    }

    /**
     * Review of #1592: a movement of the year that pays a receivable the
     * purge does not hold (on the production engine, one created between
     * its two locks) is never deleted unfrozen, and that receivable is
     * never written. Here the allocation names another account's
     * receivable — the one way to stage it in a single process. The
     * account is left for next month, untouched, and the journal says so.
     */
    public function testAnAllocationOutsideTheHeldReceivablesPostponesTheAccount(): void
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $otherAccountId = $this->accountRepository->create('Autre', Account::TYPE_BANK, null, null, null, 'intendant');
        $receivables = new \Modules\Finance\Repository\ExpectedReceivableRepository($this->pdo, $this->encryption);
        $outside = $receivables->create('finance', 1, $otherAccountId, 4500, '+++100/0000/00197+++', null);
        $credit = $this->createTransaction($fiscalYearId, '2015-01-01', 45.0);
        (new \Modules\Finance\Repository\ReceivableAllocationRepository($this->pdo))
            ->create($credit, $outside, 4500, 'manual', 7);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertCount(1, $this->transactionRepository->findByAccountId($this->accountId), 'nothing deleted');
        $receivable = $receivables->findById($outside);
        $this->assertNotNull($receivable);
        $this->assertSame(0, $receivable->purgedAllocatedCents, 'and nothing written outside the held set');
        $logged = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE category = 'finance' AND event_type = 'movements_purge_postponed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $logged);
        $this->assertSame('warning', $logged[0]['level']);
        $this->assertSame(
            ['fiscal_year_id' => $fiscalYearId, 'account_id' => $this->accountId],
            json_decode($logged[0]['context'], true)
        );
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'movements_purged'"
        )->fetchColumn());
    }

    /**
     * Review of #1592: a treasurer attached 30 € of a 100 € credit to a
     * receivable of 80 € by hand. The live pass never revises a person's
     * row, so the receivable stays partly paid, 50 € still due, with 20 €
     * reading as surplus. The purge freezes exactly that — and a raised
     * amount does not absorb the rest of the credit either.
     */
    public function testAPersonsPartialAttachmentIsFrozenAsItReadsAndNeverAbsorbed(): void
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $receivables = new \Modules\Finance\Repository\ExpectedReceivableRepository($this->pdo, $this->encryption);
        $communication = \Modules\Finance\Service\StructuredCommunicationService::format('1000000005');
        $receivableId = $receivables->create('finance', 1, $this->accountId, 8000, $communication, null);
        $credit = $this->transactionRepository->create(
            $this->accountId, $fiscalYearId, 'ref-m', '2015-01-01', 'Virement ' . $communication, 100.0, null, null,
            Transaction::SOURCE_MANUAL, null
        );
        $allocations = FinanceTestHelper::allocationService($this->pdo, $this->encryption, $receivables);
        $allocations->allocate($credit, $receivableId, 3000, \Core\Security\Role::INTENDANT, 7);
        $allocations->reconcileAccount($this->accountId);
        $before = $this->picture($allocations->settlementFor($this->fresh($receivables, $receivableId)));
        $this->assertSame(
            ['allocated' => 3000, 'designated' => 10000, 'refunded' => 0, 'overpaid' => 2000,
                'status' => 'partial', 'refund_state' => 'open'],
            $before,
            'the premise: the pass left the person\'s row alone'
        );

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $frozen = $this->fresh($receivables, $receivableId);
        $this->assertSame([3000, 7000, 7000], [
            $frozen->purgedAllocatedCents, $frozen->purgedSurplusCents, $frozen->purgedHeldSurplusCents,
        ]);
        $this->assertSame($before, $this->picture($allocations->refreshAndSettle([$frozen])[$receivableId]));

        FinanceTestHelper::receivableService($this->pdo, $this->encryption, $receivables)
            ->updateReceivableAmount($receivableId, 10000);

        $raised = $allocations->settlementFor($this->fresh($receivables, $receivableId));
        $this->assertSame('partial', $raised->status, 'the rest of the credit is not absorbed');
        $this->assertSame(7000, $raised->amountRemainingCents());
    }

    /**
     * Issue #2018: once the movements are gone, only the frozen total says
     * that a manager attached the money by hand. It must still say it.
     */
    public function testAPurgedManagersAttachmentStillWaitsForATreasurer(): void
    {
        $fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $receivables = new \Modules\Finance\Repository\ExpectedReceivableRepository($this->pdo, $this->encryption);
        $receivableId = $receivables->create('finance', 1, $this->accountId, 4500, '+++100/0000/00197+++', null);
        $credit = $this->createTransaction($fiscalYearId, '2015-01-01', 45.0);
        $api = FinanceTestHelper::receivableService($this->pdo, $this->encryption, $receivables);
        // No role: the consuming module's manager, not a treasurer.
        $api->reconcilePayment('finance', $receivableId, $credit, 4500, new \DateTimeImmutable('2014-09-01'), 7, announcedCents: 100000);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertSame([], $this->transactionRepository->findByAccountId($this->accountId), 'the premise');
        $api->updateReceivableAmount($receivableId, 0, true);
        $this->assertSame(4500, $api->treasurerOnlyRefundCents('finance', $receivableId));
        $this->assertSame(
            0,
            $api->treasurerOnlyRefundCents('finance', $receivableId, \Core\Security\Role::ADMIN)
        );
    }

    /**
     * @return array{allocated: int, designated: int, refunded: int, overpaid: int, status: string, refund_state: string}
     */
    private function picture(\Modules\Finance\Service\ReceivableSettlement $settlement): array
    {
        return [
            'allocated' => $settlement->amountAllocatedCents,
            'designated' => $settlement->amountDesignatedCents,
            'refunded' => $settlement->amountRefundedCents,
            'overpaid' => $settlement->amountOverpaidCents,
            'status' => $settlement->status,
            'refund_state' => $settlement->refundState,
        ];
    }

    private function fresh(
        \Modules\Finance\Repository\ExpectedReceivableRepository $receivables,
        int $id
    ): \Modules\Finance\Repository\ExpectedReceivable {
        $receivable = $receivables->findById($id);
        $this->assertNotNull($receivable);

        return $receivable;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function discardedRetentions(): array
    {
        return [
            'empty' => [''],
            'zero' => ['0'],
            'text' => ['cinq'],
            'negative' => ['-2'],
        ];
    }

    /**
     * Issue #1442: `(int)` read each of these as 0 years — a cutoff of
     * today, which purged every closed fiscal year, one a month.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('discardedRetentions')]
    public function testAnUnusableRetentionFallsBackToFiveYearsAndSaysSo(string $configured): void
    {
        $this->configureRetention($configured);
        $old = FinanceTestHelper::createScoutYear($this->pdo, '2014-2015', '2014-09-01', '2015-08-31');
        $recent = $this->closedYearEndingTwoYearsAgo();
        $this->createTransaction($old, '2015-01-01', -10.0);
        $this->createTransaction($recent, date('Y-m-d', strtotime('-2 years -2 months')), -20.0);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $remaining = $this->transactionRepository->findByAccountId($this->accountId);
        $this->assertCount(1, $remaining, 'the default still purges what five years allows');
        $this->assertSame($recent, $remaining[0]->fiscalYearId, 'and nothing recent');

        $warnings = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE category = 'finance' "
            . "AND event_type = 'movements_purge_setting_invalid'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $warnings);
        $this->assertSame('warning', $warnings[0]['level']);
        $this->assertSame(['fallback_years' => 5], json_decode($warnings[0]['context'], true));
        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'movements_purged'"
        )->fetchColumn(), true);
        $this->assertSame(5, $context['retention_years']);
    }

    public function testAValidRetentionIsAppliedWithoutAWarning(): void
    {
        $this->configureRetention('2');
        // Three years closed: kept by the five-year default, not by two.
        $old = $this->closedYearEndingThreeYearsAgo();
        $this->createTransaction($old, date('Y-m-d', strtotime('-3 years -2 months')), -10.0);

        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $this->assertSame([], $this->transactionRepository->findByAccountId($this->accountId));
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'movements_purge_setting_invalid'"
        )->fetchColumn());
    }

    private function configureRetention(string $value): void
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register('finance_retention_years', '5', 'number', 'Durée de conservation', 'desc', 'finance');
        $this->pdo->prepare(
            "UPDATE settings SET setting_value = ? WHERE module_id = 'finance' AND setting_key = 'finance_retention_years'"
        )->execute([$value]);
    }

    /**
     * Two years at least (issue #2019): a « 1 » saved before the minimum
     * existed keeps a year closed eighteen months ago.
     */
    public function testARetentionOfOneYearIsReadAsTwo(): void
    {
        $this->configureRetention('1');
        $end = date('Y-m-d', strtotime('-18 months'));
        $year = FinanceTestHelper::createScoutYear(
            $this->pdo,
            'dix-huit mois',
            date('Y-m-d', strtotime('-30 months')),
            $end
        );
        $this->createTransaction($year, date('Y-m-d', strtotime('-20 months')), -20.0);
        $old = $this->closedYearEndingThreeYearsAgo();
        $this->createTransaction($old, date('Y-m-d', strtotime('-3 years -2 months')), -10.0);

        // One fiscal year per run: the first takes the older one (so « 1 » is
        // not read as the default), and the second would take the other if
        // « 1 » were applied as written.
        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());
        (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());

        $remaining = $this->transactionRepository->findByAccountId($this->accountId);
        $this->assertCount(1, $remaining);
        $this->assertSame($year, $remaining[0]->fiscalYearId);
    }

    private function closedYearEndingThreeYearsAgo(): int
    {
        $end = date('Y-m-d', strtotime('-3 years'));
        $start = date('Y-m-d', strtotime('-4 years +1 day'));

        return FinanceTestHelper::createScoutYear($this->pdo, 'trois ans', $start, $end);
    }

    /** A fiscal year closed about two years ago: within five years. */
    private function closedYearEndingTwoYearsAgo(): int
    {
        $endYear = (int) date('Y', strtotime('-2 years'));
        $start = ($endYear - 1) . '-09-01';
        $end = date('Y-m-d', strtotime('-2 years'));

        return FinanceTestHelper::createScoutYear($this->pdo, ($endYear - 1) . '-' . $endYear, $start, $end);
    }

    public function testHandleSchedulesNextMonthlyRun(): void
    {
        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $schedulerService = new SchedulerService(new SchedulerRepository($this->pdo));
        $scheduled = $schedulerService->find('finance', 'purge_old_movements', 'monthly');

        $this->assertNotNull($scheduled);
        $this->assertSame('pending', $scheduled['status']);
    }

    public function testHandleDoesNotDuplicateScheduledRunOnRepeatedCalls(): void
    {
        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());
        $handler->handle([], $this->createTaskContext());

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM scheduled_actions WHERE module_id = 'finance' AND task_key = 'purge_old_movements'");
        $stmt->execute();
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    /**
     * A run that throws still arms next month's: re-arming was the last
     * statement of handle(), so one failed run ended the retention until
     * somebody opened « Configuration > Finances » (issue #1445).
     */
    public function testARunThatThrowsStillArmsTheNextOne(): void
    {
        // A fiscal year is a scout year: with no table to read them from,
        // the run fails before it reaches any account.
        $this->pdo->exec('DROP TABLE scout_years');

        try {
            (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());
            $this->fail('the failure is not swallowed: the runner records it');
        } catch (\PDOException) {
            // expected
        }

        $scheduled = (new SchedulerService(new SchedulerRepository($this->pdo)))
            ->find('finance', 'purge_old_movements', 'monthly');
        $this->assertNotNull($scheduled);
        $this->assertSame('pending', $scheduled['status']);
    }

    /**
     * A failed run whose re-arm fails too still reports its own error, and
     * the lost re-arm is journaled on its own line (RecurringRun).
     */
    public function testARunThatThrowsKeepsItsOwnErrorWhenTheRearmFailsToo(): void
    {
        $this->pdo->exec('DROP TABLE scout_years');
        $this->pdo->exec('DROP TABLE scheduled_actions');

        try {
            (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());
            $this->fail('the run\'s failure propagates');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('scout_years', $e->getMessage(), 'the run\'s error, not the re-arm\'s');
        }

        $count = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE category = 'finance' AND event_type = 'task_rearm_failed'"
            . " AND level = 'error'"
        )->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testASuccessfulRunWhoseRearmFailsReportsTheRearmFailure(): void
    {
        $this->pdo->exec('DROP TABLE scheduled_actions');

        try {
            (new PurgeOldMovementsHandler())->handle([], $this->createTaskContext());
            $this->fail('the re-arm\'s failure propagates');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('scheduled_actions', $e->getMessage());
        }
    }

    /**
     * End-to-end: several years of data older than the retention period,
     * across two accounts, purged in one run (module spec §4 test list).
     */
    public function testEndToEndPurgeOfDataOlderThanFiveYears(): void
    {
        $secondAccountId = $this->accountRepository->create('Deuxième compte', Account::TYPE_BANK, null, 'BE00000000000002', 'Titulaire', 'intendant');
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")->execute([$secondAccountId]);

        $oldFiscalYearId = FinanceTestHelper::createScoutYear($this->pdo,'2014-2015', '2014-09-01', '2015-08-31');
        $this->checkpointRepository->create($this->accountId, '2014-09-01', 500.0, BalanceCheckpoint::SOURCE_MANUAL);
        $this->checkpointRepository->create($secondAccountId, '2014-09-01', 200.0, BalanceCheckpoint::SOURCE_MANUAL);
        $this->createTransaction($oldFiscalYearId, '2015-01-01', -50.0);
        $this->transactionRepository->create($secondAccountId, $oldFiscalYearId, 'ref-x', '2015-02-01', 'x', -30.0, null, null, Transaction::SOURCE_MANUAL, null);

        $handler = new PurgeOldMovementsHandler();
        $handler->handle([], $this->createTaskContext());

        $this->assertCount(0, $this->transactionRepository->findByAccountId($this->accountId));
        $this->assertCount(0, $this->transactionRepository->findByAccountId($secondAccountId));

        $accountA = $this->accountRepository->findById($this->accountId);
        $accountB = $this->accountRepository->findById($secondAccountId);
        $this->assertSame(450.0, $this->balanceService->getBalanceAt($accountA, new \DateTimeImmutable('2020-01-01')));
        $this->assertSame(170.0, $this->balanceService->getBalanceAt($accountB, new \DateTimeImmutable('2020-01-01')));
    }
}
