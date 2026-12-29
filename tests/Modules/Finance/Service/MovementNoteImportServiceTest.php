<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\MovementNoteImportService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * The finance side of « Catégories et commentaires des mouvements »
 * (issue #2074, Api\MovementNoteImportInterface): the accounts of an IBAN,
 * the movements of one amount between two dates, a category by name, and
 * the two fields written the way the movements page writes them — the
 * comment encrypted, the category a manual choice, one journal line —
 * without anything else changing.
 */
#[Group('database')]
final class MovementNoteImportServiceTest extends TestCase
{
    private const IBAN = 'BE10000000000101';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private TransactionRepository $transactions;
    private MovementNoteImportService $service;
    private AccountRepository $accounts;
    private int $accountId;
    private int $yearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new AccountRepository($this->pdo, $this->encryption);
        $this->accounts = $accounts;
        $this->transactions = new TransactionRepository($this->pdo, $this->encryption);
        $this->accountId = $accounts->create('Compte unité', 'bank', null, self::IBAN, null, 'intendant');
        $this->yearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $this->service = new MovementNoteImportService(
            $accounts,
            $this->transactions,
            new CategoryRepository($this->pdo),
            $this->encryption,
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    public function testTheAccountsOfAnIbanAreFoundWhateverItsSpelling(): void
    {
        $this->assertSame([$this->accountId], $this->service->accountIdsForIban('be10 0000 0000 0101'));
        $this->assertSame([], $this->service->accountIdsForIban('BE00999999999999'));
        $this->assertSame([], $this->service->accountIdsForIban(''));
    }

    public function testOnlyMovementsOfThatSignedAmountBetweenTheDatesComeBack(): void
    {
        $debit = $this->movement('2026-12-04', -1.20, 'DOMICILIATION HEBERGEUR', 'FR76 0000 0000 0000 0000 0000 099');
        $this->movement('2026-12-04', 1.20, 'REMBOURSEMENT');
        $this->movement('2026-12-10', -1.20, 'PLUS TARD');

        $found = $this->service->movementsOf([$this->accountId], -120, '2026-12-01', '2026-12-07');

        $this->assertCount(1, $found);
        $this->assertSame($debit, $found[0]->id);
        $this->assertSame('2026-12-04', $found[0]->date);
        $this->assertSame('FR7600000000000000000000099', $found[0]->counterpartyIban);
        $this->assertStringContainsString('DOMICILIATION', $found[0]->bankText);
    }

    /**
     * Issue #2222 — the bank reference of a former site's « Détails », read
     * as the BNP statement import reads it to key the movement: the bank's
     * last marker, never the payer's, every digit kept; and nothing from
     * digits a spreadsheet rounded.
     */
    public function testTheBankReferenceIsReadAsTheStatementImportReadsIt(): void
    {
        $this->assertSame('0026120100000042', $this->service->bankReferenceIn(
            'VIREMENT COMMUNICATION : REFERENCE BANQUE : 2612010000001 REFERENCE BANQUE : 0026120100000042 DATE VALEUR',
            ''
        ));
        $this->assertSame('2612020000002', $this->service->bankReferenceIn(
            'COMMUNICATION : REFERENCE BANQUE : 2612010000001 REFERENCE BANQUE : 2612020000002',
            'REFERENCE BANQUE : 2612010000001'
        ), 'the payer\'s marker comes first');
        $this->assertNull($this->service->bankReferenceIn(
            'COMMUNICATION : REFERENCE BANQUE : 2612010000001',
            'REFERENCE BANQUE : 2612010000001'
        ), 'only the payer wrote one');
        $this->assertNull($this->service->bankReferenceIn('VIREMENT REFERENCE BANQUE : 2,61201E+12', ''));
        $this->assertNull($this->service->bankReferenceIn('VIREMENT REFERENCE BANQUE : CAMP', ''));
        $this->assertNull($this->service->bankReferenceIn('VIREMENT REFERENCE BANQUE : 0042ABC', ''), 'never a prefix');
        $this->assertSame('2612050000001', $this->service->bankReferenceIn(
            'Virement Reference  Banque : 2612050000001 Date valeur : 05/12/2026',
            ''
        ), 'a spreadsheet\'s copy may change its case and spacing');
        $this->assertSame('2612050000001', $this->service->bankReferenceIn(
            'VIREMENT COMMUNICATION : REFERENCE BANQUE : REFERENCE BANQUE : 2612050000001 DATE VALEUR : 05/12/2026',
            'REFERENCE BANQUE :'
        ), 'a payer\'s bare label right before the bank\'s marker does not hide it');
        $this->assertNull($this->service->bankReferenceIn(
            'COMMUNICATION : REFERENCE BANQUE : 123 REFERENCE BANQUE : CAMP',
            'REFERENCE BANQUE : 123'
        ), 'an unreadable last marker is never replaced by the payer\'s digits');
        $this->assertSame('0042', $this->service->bankReferenceIn(
            'COMMUNICATION : REFERENCE BANQUE : 2,61201E+12 REFERENCE BANQUE : 0042',
            'REFERENCE BANQUE : 2,61201E+12'
        ), 'the payer\'s rounded text is not the bank\'s reference');
        $this->assertNull($this->service->bankReferenceIn('PAIEMENT CARTE', ''));
        $this->assertTrue($this->service->mentionsBankReference('x reference  banque : ?'));
        $this->assertFalse($this->service->mentionsBankReference('PAIEMENT CARTE'));
    }

    /**
     * Every account of the IBAN, an archived one included, any fiscal year,
     * any date; the reference compared as the string it is.
     */
    public function testMovementsAreFoundByTheirBankReferenceAloneOnTheAccountsGiven(): void
    {
        $archived = $this->accounts->create('Ancien compte', 'bank', null, self::IBAN, null, 'intendant');
        $this->accounts->updateStatus($archived, 'archived');
        $other = $this->accounts->create('Autre compte', 'bank', null, 'BE99000000009999', null, 'intendant');
        $oldYear = FinanceTestHelper::createScoutYear($this->pdo, '2018-2019', '2018-09-01', '2019-08-31');
        $old = $this->movement('2019-03-01', -12.34, 'ANCIEN', bankReference: '0042', accountId: $archived, yearId: $oldYear);
        $recent = $this->movement('2026-12-05', 82.0, 'VIREMENT', bankReference: '2612050000001');
        $this->movement('2026-12-05', 82.0, 'VIREMENT', bankReference: '42');
        $this->movement('2026-12-05', 82.0, 'AUTRE', bankReference: '2612050000009', accountId: $other);

        $accounts = $this->service->accountIdsForIban(self::IBAN);
        $this->assertCount(2, $accounts, 'the archived account keeps its movements');
        $found = $this->service->movementsWithBankReferences($accounts, ['0042', '2612050000001', '2612050000009']);

        $this->assertSame([$old, $recent], array_map(static fn ($m): int => $m->id, $found));
        $this->assertSame('0042', $found[0]->bankReference);
        $this->assertSame(-1234, $found[0]->amountCents);
        $this->assertSame('2019-03-01', $found[0]->date);
        $this->assertSame([], $this->service->movementsWithBankReferences($accounts, []));
        $this->assertSame([], $this->service->movementsWithBankReferences([], ['0042']));
    }

    public function testACategoryIsFoundByItsNameWithoutCaseOrAccents(): void
    {
        $cotisations = FinanceTestHelper::createCategory($this->pdo, 'Cotisations');
        FinanceTestHelper::createCategory($this->pdo, 'Équipement');
        $inactive = FinanceTestHelper::createCategory($this->pdo, 'Ancienne');
        $this->pdo->prepare('UPDATE finance_categories SET is_active = 0 WHERE id = ?')->execute([$inactive]);

        $this->assertSame($cotisations, $this->service->categoryIdByName('  COTISATIONS '));
        $this->assertNotNull($this->service->categoryIdByName('equipement'));
        $this->assertNull($this->service->categoryIdByName('Ancienne'), 'an inactive category is not offered');
        $this->assertNull($this->service->categoryIdByName('Souper'));
    }

    public function testAMissingCategoryIsCreatedActiveOnceAndJournaled(): void
    {
        $this->assertTrue($this->service->canCreateCategory('Souper'));
        $id = $this->service->createCategory('  Souper ', 9);

        $this->assertNotNull($id);
        $this->assertSame($id, $this->service->categoryIdByName('souper'), 'active, and found by its name');
        $this->assertSame('Souper', $this->column('SELECT name FROM finance_categories WHERE id = ?', $id));
        $this->assertNotSame('', $this->column('SELECT description FROM finance_categories WHERE id = ?', $id));
        $this->assertFalse($this->service->canCreateCategory('SOUPER'), 'never twice');
        $this->assertSame($id, $this->service->createCategory('SOUPER', 9), 'the one that exists comes back');

        $stmt = $this->pdo->prepare('SELECT context, user_account_id FROM event_log WHERE event_type = ?');
        $stmt->execute(['category_created']);
        $journal = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $journal);
        $this->assertSame(9, (int) $journal[0]['user_account_id']);
        $this->assertStringContainsString('data_migration', (string) $journal[0]['context']);
    }

    public function testACategoryCreatedMeanwhileIsReturnedRatherThanCreatedTwice(): void
    {
        $this->assertTrue($this->service->canCreateCategory('Dons'), 'checked before another import creates it');
        $other = FinanceTestHelper::createCategory($this->pdo, 'dons');

        $this->assertSame($other, $this->service->createCategory('Dons', 9));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_categories')->fetchColumn());
    }

    public function testACategoryIsNotCreatedOverADisabledOneOrWithABadName(): void
    {
        $inactive = FinanceTestHelper::createCategory($this->pdo, 'Ancienne');
        $this->pdo->prepare('UPDATE finance_categories SET is_active = 0 WHERE id = ?')->execute([$inactive]);

        $this->assertFalse($this->service->canCreateCategory('ancienne'));
        $this->assertNull($this->service->createCategory('ancienne', 9));
        $this->assertNull($this->service->createCategory('   ', 9));
        $this->assertNull($this->service->createCategory(str_repeat('a', 101), 9), 'wider than the column');
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_categories')->fetchColumn());
    }

    public function testTheNotesAreWrittenLikeAManualEditAndJournaledWithoutTheirText(): void
    {
        $category = FinanceTestHelper::createCategory($this->pdo, 'Cotisations');
        $id = $this->movement('2026-12-05', 82.0, 'VIREMENT', null, null, Transaction::CATEGORY_SOURCE_AUTO);

        $this->service->applyNotes($id, $category, 'Cotisations Alix Exemple', 9);

        $movement = $this->transactions->findById($id);
        $this->assertSame($category, $movement?->categoryId);
        $this->assertSame(Transaction::CATEGORY_SOURCE_MANUAL, $movement?->categorySource);
        $this->assertSame('Cotisations Alix Exemple', $movement?->comment);
        $stored = $this->column('SELECT comment FROM finance_transactions WHERE id = ?', $id);
        $this->assertStringNotContainsString('Alix', (string) $stored, 'the comment is stored encrypted');

        $stmt = $this->pdo->prepare('SELECT event_type, context, user_account_id FROM event_log WHERE category = ?');
        $stmt->execute(['finance']);
        $journal = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $journal);
        $this->assertSame('movement_updated', $journal[0]['event_type']);
        $this->assertSame(9, (int) $journal[0]['user_account_id']);
        $this->assertStringContainsString('data_migration', (string) $journal[0]['context']);
        $this->assertStringNotContainsString('Alix', (string) $journal[0]['context']);
        $this->assertStringNotContainsString('82', (string) $journal[0]['context']);
    }

    public function testWhatIsNullIsKeptAndNothingChangedWritesNothing(): void
    {
        $category = FinanceTestHelper::createCategory($this->pdo, 'Chocolats');
        $id = $this->movement('2026-12-05', 50.0, 'VIREMENT', null, 'gardé', Transaction::CATEGORY_SOURCE_MANUAL, $category);

        $this->assertTrue($this->service->applyNotes($id, null, 'nouveau', 9));
        $movement = $this->transactions->findById($id);
        $this->assertSame($category, $movement?->categoryId);
        $this->assertSame('nouveau', $movement?->comment);

        $this->assertTrue($this->service->applyNotes($id, $category, 'nouveau', 9));
        $this->assertSame(1, $this->journalLines(), 'the second call changed nothing and journaled nothing');
    }

    /**
     * The same category set by a rule, the AI or a receivable is written
     * again, so that it becomes the manual choice nothing changes afterwards
     * — with a comment that changes, and with one that does not.
     */
    public function testTheSameAutomaticCategoryBecomesAManualChoice(): void
    {
        $category = FinanceTestHelper::createCategory($this->pdo, 'Chocolats');
        $withComment = $this->movement('2026-12-05', 50.0, 'A', null, 'ancien', Transaction::CATEGORY_SOURCE_AUTO, $category);
        $alone = $this->movement('2026-12-06', 50.0, 'B', null, null, Transaction::CATEGORY_SOURCE_RECEIVABLE, $category);

        $this->service->applyNotes($withComment, $category, 'nouveau', 9);
        $this->service->applyNotes($alone, $category, null, 9);

        $this->assertSame(Transaction::CATEGORY_SOURCE_MANUAL, $this->transactions->findById($withComment)?->categorySource);
        $this->assertSame('nouveau', $this->transactions->findById($withComment)?->comment);
        $this->assertSame(Transaction::CATEGORY_SOURCE_MANUAL, $this->transactions->findById($alone)?->categorySource);
        $this->assertTrue($this->service->movementsOf([$this->accountId], 5000, '2026-12-05', '2026-12-06')[0]->categoryIsManual);
        $this->assertSame(2, $this->journalLines());
    }

    public function testNothingElseOfTheMovementChanges(): void
    {
        $category = FinanceTestHelper::createCategory($this->pdo, 'Cotisations');
        $id = $this->movement('2026-12-05', 82.0, 'VIREMENT', 'BE20 0000 0000 0202');
        $bankData = 'SELECT account_id, fiscal_year_id, bank_reference, transaction_date, label, amount, '
            . 'counterparty_account, source FROM finance_transactions WHERE id = ?';
        $before = $this->row($bankData, $id);

        $this->service->applyNotes($id, $category, 'Cotisations', 9);

        $this->assertSame($before, $this->row($bankData, $id));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn());
    }

    public function testAVanishedCategoryIsRefusedAndAVanishedMovementIgnored(): void
    {
        $id = $this->movement('2026-12-05', 82.0, 'VIREMENT');

        $this->assertFalse($this->service->applyNotes(99999, null, 'personne', 9), 'nothing was written');
        $this->assertSame(0, $this->journalLines());
        $this->expectException(FinanceException::class);
        $this->service->applyNotes($id, 99999, null, 9);
    }

    private function column(string $sql, int $id): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id]);

        return $stmt->fetchColumn();
    }

    /** @return array<string, mixed>|false */
    private function row(string $sql, int $id): array|false
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function journalLines(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $stmt->execute(['movement_updated']);

        return (int) $stmt->fetchColumn();
    }

    private function movement(
        string $date,
        float $amount,
        string $label,
        ?string $counterpartyIban = null,
        ?string $comment = null,
        ?string $categorySource = null,
        ?int $categoryId = null,
        ?string $bankReference = null,
        ?int $accountId = null,
        ?int $yearId = null
    ): int {
        return $this->transactions->create(
            $accountId ?? $this->accountId,
            $yearId ?? $this->yearId,
            $bankReference ?? 'REF-' . bin2hex(random_bytes(4)),
            $date,
            $label,
            $amount,
            $categoryId,
            $comment,
            Transaction::SOURCE_IMPORT,
            '2026-12-20 10:00:00',
            null,
            $counterpartyIban,
            null,
            $categorySource
        );
    }
}
