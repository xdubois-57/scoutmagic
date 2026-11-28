<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Task;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\ScoutYear\ScoutYearResolver;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\CampaignRepository;
use Modules\Finance\Repository\CampaignRowRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\StatementImportRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\CampaignService;
use Modules\Finance\Service\FamilyPaymentService;
use Modules\Finance\Service\ReceivableQrTokenService;
use Modules\Finance\Service\ReceivableSettlement;
use Modules\Finance\Service\StructuredCommunicationService;
use Modules\Finance\Task\PurgeOldMovementsHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\UsesProductionEngine;

/**
 * The purge on the engine production runs.
 *
 * The SQLite suite runs without foreign keys; MariaDB enforces
 * `fk_fatt_file`, which has no ON DELETE clause: a `files` row cannot go
 * while a receipt still points at it. So the receipt row has to be deleted
 * first, and the blob only once both rows are gone.
 *
 * It also enforces `fk_fra_transaction … ON DELETE CASCADE`, which is what
 * erased who paid what along with the movements (issue #1442): only here
 * does a purge really take the allocations with it, so only here does a
 * receivable paid years ago prove it stays paid. And the choice of the
 * year to purge is a correlated `EXISTS` subquery, which is the engine's
 * to decide.
 */
#[Group('database')]
final class PurgeOldMovementsHandlerOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private string $storagePath;
    /** @var array<string, int> */
    private array $memberIds = [];

    protected function setUp(): void
    {
        // First: tearDown() reads it, and productionEngine() may skip the test.
        $this->storagePath = sys_get_temp_dir() . '/finance_purge_mysql_test_' . uniqid();
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->storagePath)) {
            return;
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storagePath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->storagePath);
    }

    public function testAnOrphanedReceiptIsPurgedRowsFirstThenTheBlobOnTheEngineThatEnforcesTheForeignKey(): void
    {
        $this->assertContains(
            $this->pdo->query(
                "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_fatt_file'"
            )->fetchColumn(),
            ['RESTRICT', 'NO ACTION'],
            'the premise: this engine refuses to delete a file a receipt points at'
        );
        [$transactionId, $attachmentId, $fileId, $diskPath] = $this->anOrphanedReceipt();

        (new PurgeOldMovementsHandler())->handle([], $this->taskContext());

        $this->assertSame(0, $this->rowCount('finance_transactions', $transactionId), 'the movements are purged');
        $this->assertSame(0, $this->rowCount('finance_attachments', $attachmentId), 'the receipt row is gone');
        $this->assertSame(0, $this->rowCount('files', $fileId), 'its files row is gone');
        $this->assertFileDoesNotExist($diskPath, 'and so is the blob');
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'receipt_purge_failed'")
                ->fetchColumn()
        );
        $this->assertStringContainsString(
            '1 reçu(s) orphelin(s) supprimé(s)',
            (string) $this->pdo->query("SELECT description FROM event_log WHERE event_type = 'movements_purged'")
                ->fetchColumn()
        );
    }

    public function testAReceiptWhoseFileRowCannotBeDeletedKeepsItsBlobAndItsRowsAndIsJournaledAsAWarning(): void
    {
        [, $attachmentId, $fileId, $diskPath] = $this->anOrphanedReceipt();
        // Another table pointing at the same file: the `files` row is refused.
        $this->pdo->exec('CREATE TABLE purge_test_file_holder (
            file_id INT UNSIGNED NOT NULL,
            CONSTRAINT fk_purge_test_holder FOREIGN KEY (file_id) REFERENCES files(id)
        ) ENGINE=InnoDB');
        try {
            $this->pdo->exec("INSERT INTO purge_test_file_holder (file_id) VALUES ({$fileId})");

            (new PurgeOldMovementsHandler())->handle([], $this->taskContext());
        } finally {
            $this->pdo->exec('DROP TABLE purge_test_file_holder');
        }

        $this->assertSame(1, $this->rowCount('finance_attachments', $attachmentId), 'the receipt row is rolled back');
        $this->assertSame(1, $this->rowCount('files', $fileId));
        $this->assertFileExists($diskPath, 'the blob is untouched: nothing was removed that a rollback could not undo');
        $failure = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'receipt_purge_failed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $failure);
        $this->assertSame('warning', $failure[0]['level']);
        // assertEquals: a JSON column does not keep its keys in the order they
        // were written (MariaDB sorts them), and the order is not the point.
        $this->assertEquals(
            ['attachment_id' => $attachmentId, 'error' => \PDOException::class],
            json_decode($failure[0]['context'], true)
        );
        $this->assertStringContainsString(
            '0 reçu(s) orphelin(s) supprimé(s)',
            (string) $this->pdo->query("SELECT description FROM event_log WHERE event_type = 'movements_purged'")
                ->fetchColumn()
        );
    }

    public function testAPurgedPaymentLeavesItsReceivablePaidAndOffTheFamilysOpenPayments(): void
    {
        $this->assertSame(
            'CASCADE',
            $this->pdo->query(
                "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_fra_transaction'"
            )->fetchColumn(),
            'the premise: on this engine, deleting a movement deletes its allocations'
        );
        $oldYearId = $this->scoutYear('2014-2015', '2014-09-01', '2015-08-31');
        $accountId = $this->account();
        $paid = $this->receivable($accountId, $oldYearId, 'Lucie', 4500, 1);
        $partial = $this->receivable($accountId, $oldYearId, 'Antoine', 4500, 2);
        $this->credit($accountId, $oldYearId, $paid, 45.0);
        $this->credit($accountId, $oldYearId, $partial, 20.0);
        $allocations = FinanceTestHelper::allocationService($this->pdo, $this->encryption);
        $allocations->reconcileAccount($accountId);
        $this->assertSame(
            ReceivableSettlement::STATUS_PAID,
            $allocations->settlementFor($this->receivables()->findById($paid))->status,
            'the premise: the payment was allocated before the purge'
        );

        (new PurgeOldMovementsHandler())->handle([], $this->taskContext());

        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn(),
            'the movements are purged'
        );
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receivable_allocations')->fetchColumn(),
            'and so are their allocations'
        );
        $paidReceivable = $this->receivables()->findById($paid);
        $partialReceivable = $this->receivables()->findById($partial);
        $this->assertNotNull($paidReceivable);
        $this->assertNotNull($partialReceivable);
        $this->assertSame(4500, $paidReceivable->purgedAllocatedCents);

        $settlements = $allocations->refreshAndSettle([$paidReceivable, $partialReceivable]);
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $settlements[$paid]->status, 'the receivable stays paid');
        $this->assertSame(0, $settlements[$paid]->amountRemainingCents());
        $this->assertSame(
            ReceivableSettlement::STATUS_PARTIAL,
            $settlements[$partial]->status,
            'a partial payment stays partial, it does not become paid'
        );
        $this->assertSame(2500, $settlements[$partial]->amountRemainingCents());

        $family = $this->familyPayments();
        $this->assertSame([], $family->getOpenPayments($this->memberIds['Lucie']), 'nothing to pay, no QR');
        $antoine = $family->getOpenPayments($this->memberIds['Antoine']);
        $this->assertCount(1, $antoine);
        $this->assertSame(2500, $antoine[0]->amountRemainingCents);

        $movementsPurged = $this->pdo->query(
            "SELECT context FROM event_log WHERE category = 'finance' AND event_type = 'movements_purged'"
        )->fetchColumn();
        $this->assertEquals(
            [
                'fiscal_year_id' => $oldYearId,
                'account_id' => $accountId,
                'transactions' => 2,
                'receivables_settled' => 2,
                'retention_years' => 5,
                'deleted_attachments' => 0,
                'date_range' => ['2014-09-01', '2015-08-31'],
            ],
            json_decode((string) $movementsPurged, true)
        );
    }

    /**
     * Frozen, the settlement still counts what the receivable absorbed: a
     * later credit carrying the same communication is a surplus, never a
     * second payment.
     */
    public function testAReceivablePaidByAPurgedMovementAbsorbsNoLaterCredit(): void
    {
        $oldYearId = $this->scoutYear('2014-2015', '2014-09-01', '2015-08-31');
        $accountId = $this->account();
        $paid = $this->receivable($accountId, $oldYearId, 'Lucie', 4500, 1);
        $this->credit($accountId, $oldYearId, $paid, 45.0);
        $allocations = FinanceTestHelper::allocationService($this->pdo, $this->encryption);
        $allocations->reconcileAccount($accountId);

        (new PurgeOldMovementsHandler())->handle([], $this->taskContext());

        $recentYearId = (int) (new ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $this->credit($accountId, $recentYearId, $paid, 45.0);
        $allocations->reconcileAccount($accountId);

        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receivable_allocations WHERE amount_cents > 0')
                ->fetchColumn(),
            'nothing left to absorb'
        );
        $receivable = $this->receivables()->findById($paid);
        $this->assertNotNull($receivable);
        $settlement = $allocations->settlementFor($receivable);
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $settlement->status);
        $this->assertSame(4500, $settlement->amountOverpaidCents, 'the second transfer reads as a trop-perçu');
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function surpluses(): array
    {
        return ['a surplus refunded in the purged year' => [true], 'a surplus nobody decided about' => [false]];
    }

    /**
     * The review of #1442's first fix: a surplus is not an allocation — it
     * lives on the credit — so freezing the refunds without the surplus
     * they gave back understated every later surplus by those refunds.
     * Due 4500, a 5000 credit and (or not) a 500 refund in the purged year:
     * what the receivable absorbed, what arrived for it, what went back,
     * its surplus and its refund state read the same after the purge as
     * before. Then a new 4500 credit naming it is 4500 of surplus, not
     * 4000.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('surpluses')]
    public function testASettlementReadsTheSameAfterThePurgeAsBeforeSurplusIncluded(bool $refunded): void
    {
        $oldYearId = $this->scoutYear('2014-2015', '2014-09-01', '2015-08-31');
        $accountId = $this->account();
        $receivableId = $this->receivable($accountId, $oldYearId, 'Lucie', 4500, 1);
        $this->credit($accountId, $oldYearId, $receivableId, 50.0);
        if ($refunded) {
            $this->credit($accountId, $oldYearId, $receivableId, -5.0);
        }
        $allocations = FinanceTestHelper::allocationService($this->pdo, $this->encryption);
        $allocations->reconcileAccount($accountId);
        $before = $this->picture($allocations->settlementFor($this->freshReceivable($receivableId)));
        $this->assertSame(
            [
                'allocated' => 4500,
                'designated' => 5000,
                'refunded' => $refunded ? 500 : 0,
                'overpaid' => $refunded ? 0 : 500,
                'status' => ReceivableSettlement::STATUS_PAID,
                'refund_state' => $refunded ? ReceivableSettlement::REFUND_DONE : ReceivableSettlement::REFUND_OPEN,
            ],
            $before,
            'the premise: the automatic pass allocated the payment and, when there is one, the refund'
        );

        (new PurgeOldMovementsHandler())->handle([], $this->taskContext());

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
        $receivable = $this->freshReceivable($receivableId);
        $this->assertSame(500, $receivable->purgedSurplusCents, 'the surplus is frozen with the refund it gave back');
        $this->assertSame($before, $this->picture($allocations->refreshAndSettle([$receivable])[$receivableId]));
        $stored = $allocations->storedSettlementsFor([$receivable])[$receivableId];
        $this->assertSame($before['overpaid'], $stored->amountOverpaidCents, 'the stored reading agrees');
        $this->assertSame($before['refund_state'], $stored->refundState);

        $recentYearId = (int) (new ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $this->credit($accountId, $recentYearId, $receivableId, 45.0);
        $after = $allocations->refreshAndSettle([$this->freshReceivable($receivableId)])[$receivableId];

        $this->assertSame(4500, $after->amountAllocatedCents, 'nothing more to absorb');
        $this->assertSame($refunded ? 4500 : 5000, $after->amountOverpaidCents, 'the true surplus');
        $this->assertSame(ReceivableSettlement::REFUND_OPEN, $after->refundState);
    }

    /**
     * Review of #1592: after a purge, raising the amount due absorbs the
     * frozen surplus — the pass would have absorbed the live credit's
     * remainder — so neither the settlement, the attach search nor the
     * family block shows a balance nobody owes; lowering it gives the
     * surplus back. On the production engine, since the rewrite happens
     * under the receivable's lock.
     */
    public function testRaisingTheAmountAfterThePurgeLeavesNoFalseBalanceAndLoweringItRestoresTheSurplus(): void
    {
        $oldYearId = $this->scoutYear('2014-2015', '2014-09-01', '2015-08-31');
        $accountId = $this->account();
        $receivableId = $this->receivable($accountId, $oldYearId, 'Lucie', 4500, 1);
        $this->credit($accountId, $oldYearId, $receivableId, 50.0);
        $allocations = FinanceTestHelper::allocationService($this->pdo, $this->encryption);
        $allocations->reconcileAccount($accountId);
        $before = $this->picture($allocations->settlementFor($this->freshReceivable($receivableId)));
        (new PurgeOldMovementsHandler())->handle([], $this->taskContext());
        $receivables = FinanceTestHelper::receivableService($this->pdo, $this->encryption);

        $receivables->updateReceivableAmount($receivableId, 5000);

        $settlement = $allocations->settlementFor($this->freshReceivable($receivableId));
        $this->assertSame(ReceivableSettlement::STATUS_PAID, $settlement->status);
        $this->assertSame(0, $settlement->amountRemainingCents());
        $this->assertSame(0, $settlement->amountOverpaidCents);
        $this->assertSame([], $this->familyPayments()->getOpenPayments($this->memberIds['Lucie']), 'no « à payer »');
        $search = new \Modules\Finance\Service\ReceivableSearchService(
            $this->receivables(),
            new \Modules\Finance\Repository\ReceivableAllocationRepository($this->pdo),
            new AccountRepository($this->pdo, $this->encryption),
            new \Modules\Finance\Service\AccountVisibility(\Modules\Finance\Service\TreasurerScope::systemCaller()),
            static fn (array $memberIds): array => []
        );
        $this->assertSame([], $search->search($accountId, \Core\Security\Role::ADMIN, ''), 'nothing left to attach to');

        $receivables->updateReceivableAmount($receivableId, 4500, true);

        $this->assertSame($before, $this->picture($allocations->settlementFor($this->freshReceivable($receivableId))));
    }

    /**
     * Review of #1592, on the production engine: 53 € arrived for 45 €
     * due and 3 € went back, in a purged year — 50 € kept. Raised to 53 €
     * the receivable still asks for 3 €, on the family block and in the
     * attach search; raised to 50 € it is paid; lowered back to 45 € it
     * reads as before the purge.
     */
    public function testARaisedAmountAfterThePurgeStillAsksForWhatTheFrozenRefundsGaveBack(): void
    {
        $oldYearId = $this->scoutYear('2014-2015', '2014-09-01', '2015-08-31');
        $accountId = $this->account();
        $receivableId = $this->receivable($accountId, $oldYearId, 'Lucie', 4500, 1);
        $this->credit($accountId, $oldYearId, $receivableId, 53.0);
        $this->credit($accountId, $oldYearId, $receivableId, -3.0);
        $allocations = FinanceTestHelper::allocationService($this->pdo, $this->encryption);
        $allocations->reconcileAccount($accountId);
        $before = $this->picture($allocations->settlementFor($this->freshReceivable($receivableId)));
        $this->assertSame(300, $before['refunded'], 'the premise: the debit was matched as a refund');
        (new PurgeOldMovementsHandler())->handle([], $this->taskContext());
        $receivables = FinanceTestHelper::receivableService($this->pdo, $this->encryption);

        $receivables->updateReceivableAmount($receivableId, 5300);

        $settlement = $allocations->settlementFor($this->freshReceivable($receivableId));
        $this->assertSame(ReceivableSettlement::STATUS_PARTIAL, $settlement->status);
        $this->assertSame(300, $settlement->amountRemainingCents());
        $this->assertSame(ReceivableSettlement::REFUND_DONE, $settlement->refundState);
        $open = $this->familyPayments()->getOpenPayments($this->memberIds['Lucie']);
        $this->assertCount(1, $open, 'still « à payer »');
        $this->assertSame(300, $open[0]->amountRemainingCents);
        $found = $this->attachSearch()->search($accountId, \Core\Security\Role::ADMIN, '');
        $this->assertSame([[$receivableId, 300]], array_map(
            static fn(array $row): array => [$row['id'], $row['remaining_cents']],
            $found
        ));

        $receivables->updateReceivableAmount($receivableId, 5000, true);
        $this->assertSame(
            ReceivableSettlement::STATUS_PAID,
            $allocations->settlementFor($this->freshReceivable($receivableId))->status
        );
        $this->assertSame([], $this->familyPayments()->getOpenPayments($this->memberIds['Lucie']));

        $receivables->updateReceivableAmount($receivableId, 4500, true);

        $this->assertSame($before, $this->picture($allocations->settlementFor($this->freshReceivable($receivableId))));
    }

    /**
     * Review of #1592: a receivable created on the account after the purge
     * took its locks, and handed an old movement of the purged year. The
     * purge holds the year's movements too, and every allocation gesture
     * locks its movement before writing: the gesture waits for the purge
     * to commit, finds the movement gone, and is refused with a sentence —
     * no foreign key error, and no allocation lost unfrozen.
     *
     * Three processes: this one holds the link between the old credit and
     * its receipt, so the purge — run for real in a second process —
     * stops inside its locked phase after reading the shares and before
     * deleting the movement; the third creates the receivable and
     * allocates while the purge waits there. Without the movements' lock
     * that allocation went straight through, and the delete then took it.
     */
    public function testAnAllocationOntoAMovementBeingPurgedWaitsThenIsRefusedCleanly(): void
    {
        // An old credit with a receipt: the purge deletes the receipt's
        // link to it after reading the shares and before deleting the
        // movement — the window this test needs the purge to stop in.
        [$movementId] = $this->anOrphanedReceipt(45.0);
        $accountId = (int) $this->pdo->query("SELECT account_id FROM finance_transactions WHERE id = {$movementId}")
            ->fetchColumn();
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $holder = self::productionEngineConnection($database)->getPdo();
        $holder->beginTransaction();
        $holder->prepare('SELECT * FROM finance_transaction_attachments WHERE transaction_id = ? FOR UPDATE')
            ->execute([$movementId]);

        $purge = $this->phpProcess(<<<'PHP'
            [, $host, $port, $database, $user, $password, $storage] = $argv;
            $connection = new Core\Database\Connection($host, (int) $port, $database, $user, $password);
            $pdo = $connection->getPdo();
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 30');
            $none = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();
            $context = new Core\Scheduler\TaskContext(
                $connection,
                new Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
                $none(Core\Mail\MailService::class),
                new Core\Journal\JournalService(new Core\Journal\JournalRepository($pdo)),
                new Core\Config\SettingService(new Core\Config\SettingRepository($pdo)),
                $none(Core\Security\UserAccountRepository::class),
                $storage
            );
            (new Modules\Finance\Task\PurgeOldMovementsHandler())->handle([], $context);
            fwrite(STDOUT, "PURGED\n");
            PHP, [$this->storagePath]);
        $this->awaitStatement(
            'DELETE FROM finance_transaction_attachments',
            'the purge did not stop at the receipt, past the shares',
            $purge
        );

        $allocation = $this->phpProcess(<<<'PHP'
            [, $host, $port, $database, $user, $password, $account, $movement] = $argv;
            $pdo = (new Core\Database\Connection($host, (int) $port, $database, $user, $password))->getPdo();
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 30');
            $encryption = new Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
            $receivables = new Modules\Finance\Repository\ExpectedReceivableRepository($pdo, $encryption);
            $receivable = $receivables->create(
                'finance', 99, (int) $account, 4500, Modules\Finance\Service\StructuredCommunicationService::format('2000000001'), null
            );
            try {
                Tests\Modules\Finance\FinanceTestHelper::allocationService($pdo, $encryption, $receivables)
                    ->allocate((int) $movement, $receivable, 4500, Core\Security\Role::INTENDANT, 9);
                fwrite(STDOUT, "ALLOCATED\n");
            } catch (Modules\Finance\Api\FinanceException $e) {
                fwrite(STDOUT, 'REFUSED ' . $e->getMessage() . "\n");
            } catch (Throwable $e) {
                fwrite(STDOUT, 'ERROR ' . $e::class . ' ' . $e->getMessage() . "\n");
            }
            PHP, [(string) $accountId, (string) $movementId]);
        $this->awaitStatement(
            'SELECT id FROM finance_transactions WHERE id = ? FOR UPDATE',
            'the allocation did not wait on the movement',
            $allocation
        );

        $holder->rollBack();
        $purged = stream_get_contents($purge['out']);
        $refusal = stream_get_contents($allocation['out']);
        $purgeErrors = stream_get_contents($purge['err']);
        proc_close($purge['process']);
        proc_close($allocation['process']);

        $this->assertSame("PURGED\n", $purged, $purgeErrors);
        $this->assertStringStartsWith("REFUSED Ce mouvement n'existe plus", $refusal);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receivable_allocations')->fetchColumn());
        $created = (int) $this->pdo->query("SELECT id FROM finance_expected_receivables WHERE source_reference_id = 99")
            ->fetchColumn();
        $this->assertGreaterThan(0, $created, 'the receivable itself was created');
        $this->assertSame(
            ReceivableSettlement::STATUS_UNPAID,
            FinanceTestHelper::allocationService($this->pdo, $this->encryption)
                ->settlementFor($this->freshReceivable($created))->status,
            'never paid by a movement that is gone, so nothing was lost'
        );
    }

    /**
     * A PHP process running $code with the connection's credentials and
     * $arguments after them, from the repository root.
     *
     * @param list<string> $arguments
     * @return array{process: resource, out: resource, err: resource}
     */
    private function phpProcess(string $code, array $arguments): array
    {
        $credentials = self::productionEngineCredentials();
        $process = proc_open(
            [
                PHP_BINARY, '-r', "require 'vendor/autoload.php';\n" . $code, '--',
                $credentials['host'], (string) $credentials['port'],
                (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn(),
                $credentials['user'], $credentials['password'],
                ...$arguments,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 4)
        );
        $this->assertIsResource($process);

        return ['process' => $process, 'out' => $pipes[1], 'err' => $pipes[2]];
    }

    /**
     * Waits (ten seconds at most) until a connection to this database is
     * executing a statement starting with $statement — a process blocked
     * on a lock sits there until the lock is released.
     *
     * @param array{process: resource, out: resource, err: resource} $process the one expected to be waiting
     */
    private function awaitStatement(string $statement, string $failure, array $process): void
    {
        $deadline = microtime(true) + 10;
        $find = $this->pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.PROCESSLIST
             WHERE DB = DATABASE() AND COMMAND = 'Execute' AND INFO LIKE ?"
        );
        while (microtime(true) < $deadline) {
            $find->execute([$statement . '%']);
            if ((int) $find->fetchColumn() > 0) {
                usleep(200000); // settled in its wait rather than passing through

                return;
            }
            if (!proc_get_status($process['process'])['running']) {
                $this->fail($failure . ': ' . stream_get_contents($process['out']) . stream_get_contents($process['err']));
            }
            usleep(50000);
        }
        $this->fail($failure . ' within ten seconds');
    }

    private function attachSearch(): \Modules\Finance\Service\ReceivableSearchService
    {
        return new \Modules\Finance\Service\ReceivableSearchService(
            $this->receivables(),
            new \Modules\Finance\Repository\ReceivableAllocationRepository($this->pdo),
            new AccountRepository($this->pdo, $this->encryption),
            new \Modules\Finance\Service\AccountVisibility(\Modules\Finance\Service\TreasurerScope::systemCaller()),
            static fn (array $memberIds): array => []
        );
    }

    /**
     * Review of #1592: the purge holds every receivable of the account
     * before it reads what the movements paid. The premise, on the engine
     * that locks: while the purge's lock is held, a second connection can
     * take no receivable of that account, and can take another account's.
     */
    public function testThePurgeLockHoldsEveryReceivableOfTheAccountAndNoOther(): void
    {
        $yearId = $this->scoutYear('2014-2015', '2014-09-01', '2015-08-31');
        $accountId = $this->account();
        $first = $this->receivable($accountId, $yearId, 'Lucie', 4500, 1);
        $second = $this->receivable($accountId, $yearId, 'Antoine', 4500, 2);
        $elsewhere = $this->receivable($this->account(), $yearId, 'Timeo', 4500, 3);
        $other = self::productionEngineConnection((string) $this->pdo->query('SELECT DATABASE()')->fetchColumn())
            ->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $tryLock = static function (int $id) use ($other): bool {
            $other->beginTransaction();
            try {
                $statement = $other->prepare('SELECT id FROM finance_expected_receivables WHERE id = ? FOR UPDATE');
                $statement->execute([$id]);
                $statement->fetchAll();

                return true;
            } catch (\PDOException) {
                return false;
            } finally {
                $other->rollBack();
            }
        };

        $repository = $this->receivables();
        $held = $repository->withAccountReceivablesLocked(
            $accountId,
            fn (): array => [
                'first' => $tryLock($first),
                'second' => $tryLock($second),
                'elsewhere' => $tryLock($elsewhere),
                'reads committed' => $repository->seesCommittedWrites(),
            ]
        );

        $this->assertSame(['first' => false, 'second' => false, 'elsewhere' => true, 'reads committed' => true], $held);
        $this->assertFalse($this->pdo->inTransaction(), 'the lock committed its own transaction');
        $this->assertTrue($tryLock($first), 'and released the rows');
    }

    /**
     * The race itself, in two processes: a person detaches the payment of
     * a receivable — holding its lock, as every allocation gesture does —
     * while the purge starts. The purge waits on the lock, then reads the
     * allocations as the person left them: nothing is frozen as settled
     * that was no longer paid.
     */
    public function testAPaymentDetachedWhileThePurgeStartsIsNotFrozenAsSettled(): void
    {
        $oldYearId = $this->scoutYear('2014-2015', '2014-09-01', '2015-08-31');
        $accountId = $this->account();
        $receivableId = $this->receivable($accountId, $oldYearId, 'Lucie', 4500, 1);
        $this->credit($accountId, $oldYearId, $receivableId, 45.0);
        FinanceTestHelper::allocationService($this->pdo, $this->encryption)->reconcileAccount($accountId);
        $allocationId = (int) $this->pdo->query('SELECT id FROM finance_receivable_allocations')->fetchColumn();
        $this->assertGreaterThan(0, $allocationId);

        $detaching = $this->detachingProcess($receivableId, $allocationId);
        try {
            (new PurgeOldMovementsHandler())->handle([], $this->taskContext());
        } finally {
            $this->assertSame("COMMITTED\n", stream_get_contents($detaching['out']));
            proc_close($detaching['process']);
        }

        $receivable = $this->freshReceivable($receivableId);
        $this->assertSame(0, $receivable->purgedAllocatedCents, 'the detached payment is not frozen');
        $this->assertSame(
            ReceivableSettlement::STATUS_UNPAID,
            FinanceTestHelper::allocationService($this->pdo, $this->encryption)->settlementFor($receivable)->status
        );
    }

    /**
     * A second PHP process deleting one allocation under its receivable's
     * lock and keeping the transaction open a second and a half — returned
     * once it holds the lock.
     *
     * @return array{process: resource, out: resource}
     */
    private function detachingProcess(int $receivableId, int $allocationId): array
    {
        $credentials = self::productionEngineCredentials();
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            [, $host, $port, $database, $user, $password, $receivable, $allocation] = $argv;
            $pdo = (new Core\Database\Connection($host, (int) $port, $database, $user, $password))->getPdo();
            $encryption = new Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
            $repository = new Modules\Finance\Repository\ExpectedReceivableRepository($pdo, $encryption);
            $repository->withReceivableLocked((int) $receivable, function () use ($pdo, $allocation): void {
                (new Modules\Finance\Repository\ReceivableAllocationRepository($pdo))->delete((int) $allocation);
                fwrite(STDOUT, "LOCKED\n");
                fflush(STDOUT);
                usleep(1500000);
            });
            fwrite(STDOUT, "COMMITTED\n");
            PHP;

        $process = proc_open(
            [
                PHP_BINARY, '-r', $code, '--',
                $credentials['host'], (string) $credentials['port'],
                (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn(),
                $credentials['user'], $credentials['password'],
                (string) $receivableId, (string) $allocationId,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 4)
        );
        $this->assertIsResource($process);

        $line = fgets($pipes[1]);
        if ($line !== "LOCKED\n") {
            $this->fail('the second process did not take its lock: ' . $line . stream_get_contents($pipes[2]));
        }

        return ['process' => $process, 'out' => $pipes[1]];
    }

    /**
     * @return array{allocated: int, designated: int, refunded: int, overpaid: int, status: string, refund_state: string}
     */
    private function picture(ReceivableSettlement $settlement): array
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

    private function freshReceivable(int $id): \Modules\Finance\Repository\ExpectedReceivable
    {
        $receivable = $this->receivables()->findById($id);
        $this->assertNotNull($receivable);

        return $receivable;
    }

    /**
     * Issue #1442: no scout year is ever deleted, so the oldest one out of
     * retention stayed the oldest one for ever, and the purge stood still
     * on it once it was empty — or from the start, when it never had a
     * movement.
     */
    public function testTwoPassesPurgeTwoFiscalYearsOutOfRetentionOneEach(): void
    {
        $this->scoutYear('2012-2013', '2012-09-01', '2013-08-31');
        $first = $this->scoutYear('2013-2014', '2013-09-01', '2014-08-31');
        $second = $this->scoutYear('2014-2015', '2014-09-01', '2015-08-31');
        $accountId = $this->account();
        $transactions = new TransactionRepository($this->pdo, $this->encryption);
        $transactions->create($accountId, $first, 'ref-1', '2014-01-01', 'x', -10.0, null, null, Transaction::SOURCE_MANUAL, null);
        $transactions->create($accountId, $second, 'ref-2', '2015-01-01', 'x', -20.0, null, null, Transaction::SOURCE_MANUAL, null);

        (new PurgeOldMovementsHandler())->handle([], $this->taskContext());

        $this->assertSame([$second], $this->fiscalYearsWithMovements(), 'the first pass purges the older year with movements');

        (new PurgeOldMovementsHandler())->handle([], $this->taskContext());

        $this->assertSame([], $this->fiscalYearsWithMovements(), 'the second pass moves on to the next one');
    }

    /**
     * @return list<int>
     */
    private function fiscalYearsWithMovements(): array
    {
        return array_map(
            'intval',
            $this->pdo->query('SELECT DISTINCT fiscal_year_id FROM finance_transactions ORDER BY fiscal_year_id')
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    private function scoutYear(string $label, string $start, string $end): int
    {
        $statement = $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)');
        $statement->execute([$label, $start, $end]);

        return (int) $this->pdo->lastInsertId();
    }

    private function account(): int
    {
        $accountId = (new AccountRepository($this->pdo, $this->encryption))
            ->create('Compte', Account::TYPE_BANK, null, 'BE71096123456769', 'Unité', 'intendant');
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")->execute([$accountId]);

        return $accountId;
    }

    /**
     * A campaign line and its receivable, for a member of that year.
     */
    private function receivable(int $accountId, int $scoutYearId, string $firstName, int $amountCents, int $sequence): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute(['D-' . $firstName]);
        $memberId = (int) $this->pdo->lastInsertId();
        $this->memberIds[$firstName] = $memberId;

        $campaigns = new CampaignRepository($this->pdo);
        $campaignId = $campaigns->create('Cotisations 2014-2015', $scoutYearId, $accountId, null, 'c.xlsx', [], null);
        $rowId = (new CampaignRowRepository($this->pdo, $this->encryption))
            ->create($campaignId, $memberId, $amountCents, $sequence, []);

        return $this->receivables()->create(
            CampaignService::SOURCE_MODULE,
            $rowId,
            $accountId,
            $amountCents,
            StructuredCommunicationService::format((string) (1000000000 + $sequence)),
            null,
            $memberId
        );
    }

    private function credit(int $accountId, int $fiscalYearId, int $receivableId, float $amount): void
    {
        $receivable = $this->receivables()->findById($receivableId);
        $this->assertNotNull($receivable);
        $date = $fiscalYearId === (int) (new ScoutYearService($this->pdo))->getCurrentYear()['id']
            ? date('Y-m-d')
            : '2015-01-15';
        (new TransactionRepository($this->pdo, $this->encryption))->create(
            $accountId,
            $fiscalYearId,
            'ref-' . uniqid(),
            $date,
            'Virement ' . $receivable->communication,
            $amount,
            null,
            null,
            'import',
            null
        );
    }

    private function receivables(): ExpectedReceivableRepository
    {
        return new ExpectedReceivableRepository($this->pdo, $this->encryption);
    }

    private function familyPayments(): FamilyPaymentService
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '0', 'number', 'Public', 'desc', null, '^[0-9]+$', null, false);
        $settings->register(ScoutYearResolver::SETTING_STAFF_YEAR, '0', 'number', 'Staff', 'desc', null, '^[0-9]+$', null, false);
        $receivables = $this->receivables();

        return new FamilyPaymentService(
            $receivables,
            FinanceTestHelper::allocationService($this->pdo, $this->encryption, $receivables),
            new AccountRepository($this->pdo, $this->encryption),
            new CampaignRowRepository($this->pdo, $this->encryption),
            new CampaignRepository($this->pdo),
            new StatementImportRepository($this->pdo),
            new ReceivableQrTokenService($this->encryption),
            new MemberService(
                new MemberYearRepository($this->pdo),
                new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
            ),
            new ScoutYearResolver(new ScoutYearService($this->pdo), $settings, new MemberYearRepository($this->pdo)),
            'https://scoutmagic.test'
        );
    }

    /**
     * @return array{int, int, int, string} the movement, its receipt, the receipt's file and the blob's path
     */
    private function anOrphanedReceipt(float $amount = -10.0): array
    {
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date) VALUES ('2014-2015', '2014-09-01', '2015-08-31')"
        );
        $fiscalYearId = (int) $this->pdo->lastInsertId();
        $accountId = (new AccountRepository($this->pdo, $this->encryption))
            ->create('Compte', Account::TYPE_BANK, null, null, null, 'intendant');
        $transactionId = (new TransactionRepository($this->pdo, $this->encryption))->create(
            $accountId, $fiscalYearId, 'ref-1', '2015-01-01', 'x', $amount, null, null, Transaction::SOURCE_MANUAL, null
        );
        $files = new FileRepository($this->pdo);
        $fileId = (new EncryptedFileStorageService($files, $this->encryption, $this->storagePath))
            ->store('receipt content', 'application/pdf', 'r.pdf', 'finance/receipts', 'intendant');
        $diskPath = $this->storagePath . '/' . $files->findById($fileId)?->relativePath;
        $attachmentId = (new AttachmentRepository($this->pdo, $this->encryption))
            ->create($accountId, $fileId, 'application/pdf', 'r.pdf', null, null, null, 1);
        (new TransactionAttachmentRepository($this->pdo))->associate($transactionId, $attachmentId);
        $this->assertFileExists($diskPath);

        return [$transactionId, $attachmentId, $fileId, $diskPath];
    }

    private function rowCount(string $table, int $id): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE id = ?");
        $statement->execute([$id]);

        return (int) $statement->fetchColumn();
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
            $this->storagePath
        );
    }
}
