<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Finance\File\FinanceAccountOwnershipChecker;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\ReceiptMatchProposalRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\ReceiptMatchingService;
use Modules\Finance\Service\ReceiptMatchProposalService;
use Modules\Finance\Service\ReceiptService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * A treasurer confirms or refuses a match finance only proposed (#1526).
 * Confirming produces the state the automatic path would have produced;
 * refusing is remembered for that pair; neither reaches past what the
 * treasurer may see.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class ReceiptMatchProposalServiceTest extends TestCase
{
    private \PDO $pdo;
    private AttachmentRepository $attachments;
    private TransactionRepository $transactions;
    private TransactionAttachmentRepository $links;
    private ReceiptMatchProposalRepository $proposals;
    private JournalService $journal;
    private ReceiptService $receiptService;
    private int $accountId;
    private int $otherAccountId;
    private int $fiscalYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new AccountRepository($this->pdo, $encryption);
        $this->attachments = new AttachmentRepository($this->pdo, $encryption);
        $this->transactions = new TransactionRepository($this->pdo, $encryption);
        $this->links = new TransactionAttachmentRepository($this->pdo);
        $this->proposals = new ReceiptMatchProposalRepository($this->pdo);
        $this->journal = new JournalService(new JournalRepository($this->pdo));
        $this->receiptService = new ReceiptService(
            $this->attachments,
            $accounts,
            $this->links,
            new EncryptedFileStorageService(new FileRepository($this->pdo), $encryption, sys_get_temp_dir()),
            $this->transactions
        );

        $this->accountId = $accounts->create('Louveteaux', Account::TYPE_BANK, null, null, null, 'intendant');
        $this->otherAccountId = $accounts->create('Pionniers', Account::TYPE_BANK, null, null, null, 'intendant');
        $this->fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
    }

    /**
     * Confirmed, the receipt of the pile ends exactly where the automatic
     * path leaves a receipt somebody vouched for: on the movement's
     * account, its file owned by that account, associated with the
     * movement. Only the journal tells them apart.
     */
    public function testAConfirmedProposalIsTheStateAnAutomaticMatchWouldHaveLeft(): void
    {
        $proposed = $this->pileReceipt(nobodyVouched: true);
        $automatic = $this->pileReceipt(nobodyVouched: false);
        $movement = $this->movement($this->accountId, -42.0);
        $movementForAutomatic = $this->movement($this->accountId, -43.0);
        $this->pdo->prepare('UPDATE finance_attachments SET suggested_amount = ? WHERE id = ?')->execute([43.0, $automatic]);
        $this->matcher()->matchReceipt($this->attachments->findById($automatic));

        $this->proposals->propose($proposed, $movement->id, 'rules');
        $this->assertTrue($this->service()->confirm($this->onlyProposal(), [$this->accountId], true, 7));

        foreach ([[$proposed, $movement], [$automatic, $movementForAutomatic]] as [$receiptId, $expected]) {
            $receipt = $this->attachments->findById($receiptId);
            $this->assertSame($this->accountId, $receipt->accountId);
            $this->assertSame([$expected->id], $this->links->findTransactionIdsForAttachment($receiptId));
            $this->assertSame([FinanceAccountOwnershipChecker::OWNER_TYPE, $this->accountId], $this->fileOwner($receipt->fileId));
        }
        $this->assertSame(['status' => 'confirmed', 'decided_by' => 7], $this->proposals->decisionOf($this->onlyProposal()));

        $confirmed = $this->journalRows('receipt_match_confirmed');
        $this->assertCount(1, $confirmed);
        $this->assertSame(7, (int) $confirmed[0]['user_account_id']);
        $this->assertSame([], $this->journalRows('receipt_auto_filed', $proposed));
        $this->assertSame([], $this->journalRows('receipt_auto_matched', $proposed));
    }

    public function testConfirmingTwiceDoesNothingTheSecondTime(): void
    {
        $receipt = $this->pileReceipt(nobodyVouched: true);
        $this->proposals->propose($receipt, $this->movement($this->accountId, -42.0)->id, 'rules');
        $id = $this->onlyProposal();

        $this->assertTrue($this->service()->confirm($id, [$this->accountId], true, 7));
        $this->assertFalse($this->service()->confirm($id, [$this->accountId], true, 8));
        $this->assertFalse($this->service()->refuse($id, [$this->accountId], true, 8));
        $this->assertCount(1, $this->journalRows('receipt_match_confirmed'));
    }

    /** Refused: nothing moves, and the matcher never proposes that movement to that receipt again. */
    public function testARefusedProposalChangesNothingAndIsNotMadeAgain(): void
    {
        $receipt = $this->pileReceipt(nobodyVouched: true);
        $movement = $this->movement($this->accountId, -42.0);
        $this->matcher()->matchReceipt($this->attachments->findById($receipt));
        $id = $this->onlyProposal();

        $this->assertTrue($this->service()->refuse($id, [$this->accountId], true, 7));

        $this->assertNull($this->attachments->findById($receipt)->accountId);
        $this->assertSame([], $this->links->findTransactionIdsForAttachment($receipt));
        $this->assertSame(['status' => 'refused', 'decided_by' => 7], $this->proposals->decisionOf($id));
        $this->assertCount(1, $this->journalRows('receipt_match_refused'));

        $this->matcher()->matchReceipt($this->attachments->findById($receipt));
        $this->matcher()->matchPendingReceiptsForAccount($this->accountId);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_receipt_match_proposals')->fetchColumn());
        $this->assertSame([], $this->service()->pendingFor([$this->accountId], true));
        $this->assertNotNull($movement);
    }

    /**
     * Both ends are this treasurer's or nothing is: a pile receipt for a
     * treasurer who may not sort the pile, a movement on an account they do
     * not see. Refused as if the proposal did not exist, and left open.
     */
    public function testAProposalOutsideWhatTheTreasurerSeesCannotBeAnswered(): void
    {
        $receipt = $this->pileReceipt(nobodyVouched: true);
        $this->proposals->propose($receipt, $this->movement($this->otherAccountId, -42.0)->id, 'rules');
        $id = $this->onlyProposal();

        $this->assertSame([], $this->service()->pendingFor([$this->accountId], true));
        $this->assertFalse($this->service()->confirm($id, [$this->accountId], true, 7));
        $this->assertFalse($this->service()->refuse($id, [$this->accountId], true, 7));
        $this->assertSame([], $this->service()->pendingFor([$this->otherAccountId], false), 'may not sort the pile');
        $this->assertFalse($this->service()->confirm($id, [$this->otherAccountId], false, 7));

        $this->assertSame(['status' => 'proposed', 'decided_by' => null], $this->proposals->decisionOf($id));
        $this->assertCount(1, $this->service()->pendingFor([$this->otherAccountId], true));
    }

    /** Moved by hand onto another account since, the receipt's proposal is moot and stops showing. */
    public function testAProposalForAReceiptMovedElsewhereIsNoLongerLive(): void
    {
        $receipt = $this->pileReceipt(nobodyVouched: true);
        $this->proposals->propose($receipt, $this->movement($this->accountId, -42.0)->id, 'rules');
        $this->receiptService->reassign($receipt, $this->otherAccountId);

        $this->assertSame([], $this->service()->pendingFor([$this->accountId, $this->otherAccountId], true));
        $this->assertFalse($this->service()->confirm($this->onlyProposal(), [$this->accountId, $this->otherAccountId], true, 7));
    }

    /** The database refusing the filing: nothing associated, the proposal open again, and it is said. */
    public function testAConfirmationThatCannotBeCarriedOutLeavesTheProposalOpen(): void
    {
        $receipt = $this->pileReceipt(nobodyVouched: true);
        $this->proposals->propose($receipt, $this->movement($this->accountId, -42.0)->id, 'rules');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_file_owner BEFORE UPDATE OF owner_id ON files
             BEGIN SELECT RAISE(ABORT, 'refused by the test'); END"
        );

        $this->assertFalse($this->service()->confirm($this->onlyProposal(), [$this->accountId], true, 7));

        $this->assertSame([], $this->links->findTransactionIdsForAttachment($receipt));
        $this->assertSame(['status' => 'proposed', 'decided_by' => null], $this->proposals->decisionOf($this->onlyProposal()));
        $failed = $this->journalRows('receipt_match_confirmation_failed');
        $this->assertCount(1, $failed);
        $this->assertSame('warning', $failed[0]['level']);
        $this->assertStringNotContainsString('refused by the test', (string) $failed[0]['context']);
    }

    public function testThePendingListCarriesTheReceiptAndTheMovement(): void
    {
        $receipt = $this->pileReceipt(nobodyVouched: true);
        $movement = $this->movement($this->accountId, -42.0);
        $this->proposals->propose($receipt, $movement->id, 'ai');

        $pending = $this->service()->pendingFor([$this->accountId], true);

        $this->assertCount(1, $pending);
        $this->assertSame('ai', $pending[0]['method']);
        $this->assertSame($receipt, $pending[0]['receipt']->id);
        $this->assertSame($movement->id, $pending[0]['movement']->id);
        $this->assertSame([$receipt => true], $this->service()->withLiveProposal([$receipt, 999]));
    }

    private function service(): ReceiptMatchProposalService
    {
        return new ReceiptMatchProposalService(
            $this->proposals,
            $this->attachments,
            $this->transactions,
            $this->receiptService,
            $this->journal
        );
    }

    private function matcher(): ReceiptMatchingService
    {
        return new ReceiptMatchingService(
            $this->attachments,
            $this->transactions,
            $this->links,
            $this->journal,
            null,
            $this->receiptService,
            $this->proposals
        );
    }

    private function pileReceipt(bool $nobodyVouched): int
    {
        $this->pdo->prepare(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min)
             VALUES (?, 'facture.pdf', 'application/pdf', 100, 'intendant')"
        )->execute(['finance/receipts/' . uniqid('', true) . '.pdf']);

        return $this->attachments->create(
            null,
            (int) $this->pdo->lastInsertId(),
            'application/pdf',
            'facture.pdf',
            42.0,
            '2026-10-01',
            null,
            null,
            matchRequiresConfirmation: $nobodyVouched
        );
    }

    private function movement(int $accountId, float $amount): Transaction
    {
        $id = $this->transactions->create(
            $accountId, $this->fiscalYearId, 'ref-' . uniqid(), '2026-10-02', 'Fournitures', $amount, null, null,
            Transaction::SOURCE_IMPORT, null
        );
        $movement = $this->transactions->findById($id);
        \assert($movement !== null);

        return $movement;
    }

    private function onlyProposal(): int
    {
        return (int) $this->pdo->query('SELECT id FROM finance_receipt_match_proposals ORDER BY id LIMIT 1')->fetchColumn();
    }

    /** @return array{0: ?string, 1: ?int} */
    private function fileOwner(int $fileId): array
    {
        $stmt = $this->pdo->prepare('SELECT owner_type, owner_id FROM files WHERE id = ?');
        $stmt->execute([$fileId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return [$row['owner_type'], $row['owner_id'] === null ? null : (int) $row['owner_id']];
    }

    /** @return list<array<string, mixed>> */
    private function journalRows(string $type, ?int $attachmentId = null): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM event_log WHERE event_type = ? ORDER BY id');
        $stmt->execute([$type]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($attachmentId === null) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => (json_decode((string) $row['context'], true)['attachment_id'] ?? null) === $attachmentId
        ));
    }
}
