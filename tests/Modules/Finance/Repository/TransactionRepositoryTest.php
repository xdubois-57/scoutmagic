<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Repository;

use Core\Security\EncryptionService;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class TransactionRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private TransactionRepository $repository;
    private int $accountId;
    private int $fiscalYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new TransactionRepository($this->pdo, $encryption);

        $stmt = $this->pdo->prepare("INSERT INTO finance_accounts (name, account_type) VALUES ('Compte', 'bank')");
        $stmt->execute();
        $this->accountId = (int) $this->pdo->lastInsertId();

        $this->fiscalYearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
    }

    public function testCreateAndFindByIdRoundTripsEncryptedLabel(): void
    {
        $id = $this->repository->create(
            $this->accountId, $this->fiscalYearId, 'REF001', '2026-10-01',
            'VIR/456 Jean Dupont', -35.98, null, null, Transaction::SOURCE_MANUAL, null
        );

        $transaction = $this->repository->findById($id);
        $this->assertNotNull($transaction);
        $this->assertSame('VIR/456 Jean Dupont', $transaction->label);
        $this->assertSame(-35.98, $transaction->amount);
    }

    public function testLabelIsStoredEncryptedNotInPlaintext(): void
    {
        $id = $this->repository->create(
            $this->accountId, $this->fiscalYearId, null, '2026-10-01',
            'Communication confidentielle', -10.0, null, null, Transaction::SOURCE_MANUAL, null
        );

        $stmt = $this->pdo->prepare('SELECT label FROM finance_transactions WHERE id = ?');
        $stmt->execute([$id]);
        $rawLabel = $stmt->fetchColumn();

        $this->assertStringNotContainsString('Communication confidentielle', (string) $rawLabel);
    }

    public function testUniqueAccountBankReferenceConstraint(): void
    {
        $this->repository->create($this->accountId, $this->fiscalYearId, 'REF001', '2026-10-01', 'A', -1.0, null, null, Transaction::SOURCE_IMPORT, null);

        $this->expectException(\PDOException::class);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'REF001', '2026-10-02', 'B', -2.0, null, null, Transaction::SOURCE_IMPORT, null);
    }

    public function testInsertOrSkipInsertsNewAndSkipsDuplicate(): void
    {
        $inserted = $this->repository->insertOrSkip($this->accountId, $this->fiscalYearId, 'REF002', '2026-10-01', 'A', -5.0, null);
        $this->assertNull($inserted);

        $insertedAgain = $this->repository->insertOrSkip($this->accountId, $this->fiscalYearId, 'REF002', '2026-10-01', 'A', -5.0, null);
        $this->assertSame('2026-10-01', $insertedAgain?->transactionDate);
        $this->assertSame(-5.0, $insertedAgain->amount);

        $this->assertCount(1, $this->repository->findByAccountId($this->accountId));
    }

    public function testUpdateEditableFieldsOnlyTouchesCategoryCommentFiscalYear(): void
    {
        $id = $this->repository->create($this->accountId, $this->fiscalYearId, 'REF003', '2026-10-01', 'Label original', -20.0, null, null, Transaction::SOURCE_IMPORT, null);

        $this->repository->updateEditableFields($id, 42, 'Remboursement matériel', $this->fiscalYearId);

        $transaction = $this->repository->findById($id);
        $this->assertSame(42, $transaction->categoryId);
        $this->assertSame('Remboursement matériel', $transaction->comment);
        $this->assertSame('Label original', $transaction->label);
        $this->assertSame(-20.0, $transaction->amount);
    }

    public function testFindByAccountAfterDateExcludesEarlierAndSameDate(): void
    {
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-05', 'B', -2.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R3', '2026-10-10', 'C', -3.0, null, null, Transaction::SOURCE_MANUAL, null);

        $after = $this->repository->findByAccountAfterDate($this->accountId, '2026-10-05');
        $this->assertCount(1, $after);
        $this->assertSame('2026-10-10', $after[0]->transactionDate);
    }

    public function testFindDebitsSinceKeepsTheDebitsOfThatAccountFromThatDateOn(): void
    {
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-04', 'Avant', -1.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-06', 'Plus tard', -2.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R3', '2026-10-05', 'Le jour même', -3.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R4', '2026-10-07', 'Un crédit', 4.0, null, null, Transaction::SOURCE_MANUAL, null);

        $debits = $this->repository->findDebitsSince($this->accountId, '2026-10-05');

        $this->assertSame(['Le jour même', 'Plus tard'], array_map(static fn (Transaction $t): string => $t->label, $debits));
        $this->assertSame([], $this->repository->findDebitsSince($this->accountId + 1, '2026-01-01'));
    }

    public function testFindCreditsOfAmountSinceKeepsTheCreditsOfExactlyThatAmountFromThatDateOn(): void
    {
        $rows = [
            ['2026-10-04', 'Avant', 300.10],
            ['2026-10-06', 'Plus tard', 300.10],
            ['2026-10-05', 'Le jour même', 300.10],
            ['2026-10-07', 'Un centime de plus', 300.11],
            ['2026-10-07', 'Un débit', -300.10],
        ];
        foreach ($rows as $i => [$date, $label, $amount]) {
            $this->repository->create(
                $this->accountId,
                $this->fiscalYearId,
                'R' . $i,
                $date,
                $label,
                $amount,
                null,
                null,
                Transaction::SOURCE_MANUAL,
                null
            );
        }

        $credits = $this->repository->findCreditsOfAmountSince($this->accountId, 30010, '2026-10-05');

        $this->assertSame(
            ['Le jour même', 'Plus tard'],
            array_map(static fn (Transaction $t): string => $t->label, $credits)
        );
        $this->assertSame([], $this->repository->findCreditsOfAmountSince($this->accountId + 1, 30010, '2026-01-01'));
        $this->assertSame([], $this->repository->findCreditsOfAmountSince($this->accountId, -30010, '2026-01-01'));
    }

    /** SQLite has no FOR UPDATE: the lock is a no-op there (ReceivableRefundOnMysqlTest takes the real one). */
    public function testLockForUpdateIsHarmlessOnSqlite(): void
    {
        $id = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-04', 'A', -1.0, null, null, Transaction::SOURCE_MANUAL, null);

        $this->repository->lockForUpdate($id);

        $this->assertNotNull($this->repository->findById($id));
    }

    public function testDeleteAllForAccountReturnsCountAndClearsTable(): void
    {
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-05', 'B', -2.0, null, null, Transaction::SOURCE_MANUAL, null);

        $deleted = $this->repository->deleteAllForAccount($this->accountId);
        $this->assertSame(2, $deleted);
        $this->assertCount(0, $this->repository->findByAccountId($this->accountId));
    }

    public function testFindByIdsReturnsMatchingTransactionsWithDecryptedLabels(): void
    {
        $id1 = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'Achat A', -1.0, null, null, Transaction::SOURCE_MANUAL, null);
        $id2 = $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-02', 'Achat B', -2.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R3', '2026-10-03', 'Achat C', -3.0, null, null, Transaction::SOURCE_MANUAL, null);

        $results = $this->repository->findByIds([$id1, $id2]);

        $this->assertCount(2, $results);
        $labels = array_map(fn(Transaction $t) => $t->label, $results);
        $this->assertContains('Achat A', $labels);
        $this->assertContains('Achat B', $labels);
    }

    public function testFindByIdsReturnsEmptyArrayForEmptyInput(): void
    {
        $this->assertSame([], $this->repository->findByIds([]));
    }

    /**
     * What the purge of a year takes (issue #2122): dated on or before its
     * end and attached to it or to an earlier year. Both halves are needed:
     * the later-dated movement of the year and the early-dated movement of
     * a later year each stay.
     */
    public function testPurgeableMovementsAreThoseDatedByTheEndAndAttachedNoLater(): void
    {
        $earlier = FinanceTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $later = FinanceTestHelper::createScoutYear($this->pdo, '2027-2028', '2027-09-01', '2028-08-31');
        $ofTheYear = $this->movement($this->fiscalYearId, 'IN', '2027-08-31');
        $ofAnEarlierYear = $this->movement($earlier, 'EARLIER', '2026-10-01');
        $this->movement($this->fiscalYearId, 'DATED-LATER', '2027-09-01');
        $this->movement($later, 'ATTACHED-LATER', '2027-08-01');

        $ids = $this->repository->findPurgeableIds($this->accountId, '2027-08-31');
        sort($ids);
        self::assertSame([$ofTheYear, $ofAnEarlierYear], $ids);

        self::assertSame(2, $this->repository->deletePurgeable($this->accountId, '2027-08-31'));
        $labels = array_map(
            static fn(Transaction $transaction): string => $transaction->label,
            $this->repository->findByAccountId($this->accountId)
        );
        sort($labels);
        self::assertSame(['ATTACHED-LATER', 'DATED-LATER'], $labels);
    }

    private function movement(int $fiscalYearId, string $label, string $date): int
    {
        return $this->repository->create(
            $this->accountId, $fiscalYearId, $label, $date, $label, -1.0, null, null, Transaction::SOURCE_MANUAL, null
        );
    }

    public function testCommentIsStoredEncryptedNotInPlaintext(): void
    {
        $id = $this->repository->create(
            $this->accountId, $this->fiscalYearId, null, '2026-10-01',
            'A', -10.0, null, 'Commentaire confidentiel', Transaction::SOURCE_MANUAL, null
        );

        $stmt = $this->pdo->prepare('SELECT comment FROM finance_transactions WHERE id = ?');
        $stmt->execute([$id]);
        $rawComment = $stmt->fetchColumn();

        $this->assertStringNotContainsString('Commentaire confidentiel', (string) $rawComment);

        $transaction = $this->repository->findById($id);
        $this->assertSame('Commentaire confidentiel', $transaction->comment);
    }

    public function testDecryptOrLegacyPlaintextFallsBackForPreEncryptionComment(): void
    {
        $id = $this->repository->create($this->accountId, $this->fiscalYearId, null, '2026-10-01', 'A', -10.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->pdo->prepare('UPDATE finance_transactions SET comment = ? WHERE id = ?')->execute(['Commentaire en clair (legacy)', $id]);

        $transaction = $this->repository->findById($id);

        $this->assertSame('Commentaire en clair (legacy)', $transaction->comment);
    }

    public function testFindFilteredSearchMatchesLabelOrComment(): void
    {
        $id1 = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'Achat piscine', -1.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-02', 'Achat autre', -2.0, null, null, Transaction::SOURCE_MANUAL, null);
        $id3 = $this->repository->create($this->accountId, $this->fiscalYearId, 'R3', '2026-10-03', 'Achat divers', -3.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->updateEditableFields($id3, null, 'Facture piscine communale', $this->fiscalYearId);

        $results = $this->repository->findFiltered([$this->accountId], $this->fiscalYearId, null, 'piscine');

        $this->assertCount(2, $results);
        $ids = array_map(fn(Transaction $t) => $t->id, $results);
        $this->assertContains($id1, $ids);
        $this->assertContains($id3, $ids);
    }

    public function testFindFilteredUncategorizedOnly(): void
    {
        $categorized = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, 5, null, Transaction::SOURCE_MANUAL, null);
        $uncategorized = $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-02', 'B', -2.0, null, null, Transaction::SOURCE_MANUAL, null);

        $results = $this->repository->findFiltered([$this->accountId], $this->fiscalYearId, null, null, true);

        $this->assertCount(1, $results);
        $this->assertSame($uncategorized, $results[0]->id);
    }

    public function testCounterpartyAndExtraDetailsRoundTripEncrypted(): void
    {
        $id = $this->repository->create(
            $this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'Achat', -20.0, null, null,
            Transaction::SOURCE_IMPORT, null, 'Jean Dupont', 'BE00000000000009', 'Type : Virement en euros'
        );

        $stmt = $this->pdo->prepare('SELECT counterparty_name, counterparty_account, extra_details FROM finance_transactions WHERE id = ?');
        $stmt->execute([$id]);
        $raw = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertStringNotContainsString('Jean Dupont', (string) $raw['counterparty_name']);
        $this->assertStringNotContainsString('BE00000000000009', (string) $raw['counterparty_account']);
        $this->assertStringNotContainsString('Virement', (string) $raw['extra_details']);

        $transaction = $this->repository->findById($id);
        $this->assertSame('Jean Dupont', $transaction->counterpartyName);
        $this->assertSame('BE00000000000009', $transaction->counterpartyAccount);
        $this->assertSame('Type : Virement en euros', $transaction->extraDetails);
    }

    public function testInsertOrSkipPersistsCounterpartyAndExtraDetails(): void
    {
        $this->repository->insertOrSkip(
            $this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'Achat', -20.0, null,
            'Jean Dupont', 'BE00000000000009', 'Type : Virement en euros'
        );

        $transaction = $this->repository->findByAccountId($this->accountId)[0];
        $this->assertSame('Jean Dupont', $transaction->counterpartyName);
        $this->assertSame('BE00000000000009', $transaction->counterpartyAccount);
        $this->assertSame('Type : Virement en euros', $transaction->extraDetails);
    }

    public function testFindFilteredSearchMatchesCounterpartyNameAccountAndAmount(): void
    {
        $byName = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, null, null, Transaction::SOURCE_MANUAL, null, 'Jean Dupont');
        $byAccount = $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-02', 'B', -2.0, null, null, Transaction::SOURCE_MANUAL, null, null, 'BE00000000009999');
        $byExtra = $this->repository->create($this->accountId, $this->fiscalYearId, 'R3', '2026-10-03', 'C', -3.0, null, null, Transaction::SOURCE_MANUAL, null, null, null, 'Type : Virement instantané');
        $byAmount = $this->repository->create($this->accountId, $this->fiscalYearId, 'R4', '2026-10-04', 'D', -42.17, null, null, Transaction::SOURCE_MANUAL, null);

        $this->assertSame([$byName], array_map(fn(Transaction $t) => $t->id, $this->repository->findFiltered([$this->accountId], null, null, 'Dupont')));
        $this->assertSame([$byAccount], array_map(fn(Transaction $t) => $t->id, $this->repository->findFiltered([$this->accountId], null, null, '9999')));
        $this->assertSame([$byExtra], array_map(fn(Transaction $t) => $t->id, $this->repository->findFiltered([$this->accountId], null, null, 'instantané')));
        $this->assertSame([$byAmount], array_map(fn(Transaction $t) => $t->id, $this->repository->findFiltered([$this->accountId], null, null, '42.17')));
    }

    public function testCountByAccountId(): void
    {
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-02', 'B', -2.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->pdo->prepare("INSERT INTO finance_accounts (name, account_type) VALUES ('Autre', 'bank')")->execute();
        $otherAccountId = (int) $this->pdo->lastInsertId();
        $this->repository->create($otherAccountId, $this->fiscalYearId, 'R3', '2026-10-03', 'C', -3.0, null, null, Transaction::SOURCE_MANUAL, null);

        $this->assertSame(2, $this->repository->countByAccountId($this->accountId));
    }

    public function testCountByCategoryId(): void
    {
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, 5, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-02', 'B', -2.0, 5, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R3', '2026-10-03', 'C', -3.0, 9, null, Transaction::SOURCE_MANUAL, null);

        $this->assertSame(2, $this->repository->countByCategoryId(5));
        $this->assertSame(0, $this->repository->countByCategoryId(999));
    }

    public function testCountGroupedByCategory(): void
    {
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, 5, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-02', 'B', -2.0, 5, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R3', '2026-10-03', 'C', -3.0, 9, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R4', '2026-10-04', 'D', -4.0, null, null, Transaction::SOURCE_MANUAL, null);

        $counts = $this->repository->countGroupedByCategory();

        $this->assertSame(['5' => 2, '9' => 1], array_combine(array_map('strval', array_keys($counts)), $counts));
    }

    public function testSetCategoryId(): void
    {
        $id = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, null, null, Transaction::SOURCE_MANUAL, null);

        $this->repository->setCategoryId($id, 42);
        $this->assertSame(42, $this->repository->findById($id)->categoryId);

        $this->repository->setCategoryId($id, null);
        $this->assertNull($this->repository->findById($id)->categoryId);
    }

    public function testSetCategoryIdRecordsAutoSource(): void
    {
        $id = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, null, null, Transaction::SOURCE_MANUAL, null);

        $this->repository->setCategoryId($id, 42);
        $transaction = $this->repository->findById($id);
        $this->assertSame(Transaction::CATEGORY_SOURCE_AUTO, $transaction->categorySource);
        $this->assertTrue($transaction->isCategoryAutoAssigned());

        $this->repository->setCategoryId($id, null);
        $this->assertNull($this->repository->findById($id)->categorySource);
    }

    public function testInsertOrSkipRecordsAutoSourceWhenCategorized(): void
    {
        $this->repository->insertOrSkip($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, 5);

        $transaction = $this->repository->findByAccountId($this->accountId)[0];
        $this->assertSame(Transaction::CATEGORY_SOURCE_AUTO, $transaction->categorySource);
    }

    public function testInsertOrSkipLeavesCategorySourceNullWhenUncategorized(): void
    {
        $this->repository->insertOrSkip($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, null);

        $transaction = $this->repository->findByAccountId($this->accountId)[0];
        $this->assertNull($transaction->categorySource);
    }

    public function testUpdateEditableFieldsRecordsManualSource(): void
    {
        $id = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, null, null, Transaction::SOURCE_IMPORT, null);

        $this->repository->updateEditableFields($id, 42, null, $this->fiscalYearId);
        $transaction = $this->repository->findById($id);
        $this->assertSame(Transaction::CATEGORY_SOURCE_MANUAL, $transaction->categorySource);
        $this->assertFalse($transaction->isCategoryAutoAssigned());

        $this->repository->updateEditableFields($id, null, null, $this->fiscalYearId);
        $this->assertNull($this->repository->findById($id)->categorySource);
    }

    public function testClearCategoryAlsoClearsCategorySource(): void
    {
        $id = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->setCategoryId($id, 42);

        $this->repository->clearCategory(42);

        $transaction = $this->repository->findById($id);
        $this->assertNull($transaction->categoryId);
        $this->assertNull($transaction->categorySource);
    }

    public function testFindUncategorizedAfterWalksByIdWithinTheBound(): void
    {
        $first = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-03', 'A', -1.0, null, null, Transaction::SOURCE_MANUAL, null);
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-02', 'B', -2.0, 5, null, Transaction::SOURCE_MANUAL, null);
        $second = $this->repository->create($this->accountId, $this->fiscalYearId, 'R3', '2026-10-01', 'C', -3.0, null, null, Transaction::SOURCE_MANUAL, null);
        $beyond = $this->repository->create($this->accountId, $this->fiscalYearId, 'R4', '2026-09-01', 'D', -4.0, null, null, Transaction::SOURCE_MANUAL, null);

        // By id, not by date: R3 is older than R1 and still comes after it.
        $this->assertSame([$first, $second], array_map(
            static fn(Transaction $t): int => $t->id,
            $this->repository->findUncategorizedAfter(0, $second, 10)
        ));
        $this->assertSame([$second], array_map(
            static fn(Transaction $t): int => $t->id,
            $this->repository->findUncategorizedAfter($first, $second, 10)
        ));
        $this->assertCount(1, $this->repository->findUncategorizedAfter(0, $beyond, 1));
        $this->assertSame($beyond, $this->repository->findMaxUncategorizedId());
        $this->assertSame(2, $this->repository->countUncategorizedUpTo($second));
    }

    public function testFindMaxUncategorizedIdIsZeroWhenEverythingIsCategorized(): void
    {
        $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, 5, null, Transaction::SOURCE_MANUAL, null);

        $this->assertSame(0, $this->repository->findMaxUncategorizedId());
    }

    public function testFindFilteredUncategorizedOnlyTakesPriorityOverCategoryId(): void
    {
        $categorized = $this->repository->create($this->accountId, $this->fiscalYearId, 'R1', '2026-10-01', 'A', -1.0, 5, null, Transaction::SOURCE_MANUAL, null);
        $uncategorized = $this->repository->create($this->accountId, $this->fiscalYearId, 'R2', '2026-10-02', 'B', -2.0, null, null, Transaction::SOURCE_MANUAL, null);

        $results = $this->repository->findFiltered([$this->accountId], $this->fiscalYearId, 5, null, true);

        $this->assertCount(1, $results);
        $this->assertSame($uncategorized, $results[0]->id);
    }

    /**
     * The SQL page must answer exactly like findFiltered() + array_slice
     * did — same WHERE, same ordering — and the count like count(all).
     */
    public function testFindFilteredPageMatchesTheFullReadSliced(): void
    {
        $this->pdo->exec("INSERT INTO finance_categories (name) VALUES ('Divers')");
        $categoryId = (int) $this->pdo->lastInsertId();

        foreach (['2026-10-01', '2026-10-02', '2026-10-03', '2026-10-04'] as $i => $date) {
            $this->repository->create($this->accountId, $this->fiscalYearId, 'P' . $i, $date, 'Mvt', -1.0, $i < 2 ? $categoryId : null, null, Transaction::SOURCE_MANUAL, null);
        }

        $all = $this->repository->findFiltered([$this->accountId], $this->fiscalYearId, null, null, false);
        $page = $this->repository->findFilteredPage($this->accountId, $this->fiscalYearId, null, false, 2, 2);

        $this->assertCount(4, $all);
        $this->assertSame(
            array_map(fn(Transaction $t) => $t->id, array_slice($all, 2, 2)),
            array_map(fn(Transaction $t) => $t->id, $page)
        );
        $this->assertSame(4, $this->repository->countFiltered($this->accountId, $this->fiscalYearId, null, false));
        $this->assertSame(2, $this->repository->countFiltered($this->accountId, $this->fiscalYearId, null, true));
        $this->assertSame(2, $this->repository->countFiltered($this->accountId, $this->fiscalYearId, $categoryId, false));
    }
}
