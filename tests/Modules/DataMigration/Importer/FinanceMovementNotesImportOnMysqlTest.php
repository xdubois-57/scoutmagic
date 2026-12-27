<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Importer;

use Core\Database\AdvisoryLock;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\DataMigration\Importer\FinanceMovementNotesImporter;
use Modules\DataMigration\Importer\FormSourceImporter;
use Modules\DataMigration\Importer\ImportContext;
use Modules\DataMigration\Importer\ImportSource;
use Modules\DataMigration\Importer\ItemVerdict;
use Modules\DataMigration\Importer\SourceItem;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\MovementNoteImportService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\DataMigration\Finance\FinanceExportWorkbook;
use Tests\UsesProductionEngine;

/**
 * « Catégories et commentaires des mouvements » (issue #2074) on the engine
 * production runs, with the real finance schema: the movements of one
 * SIGNED amount are found by comparing the DECIMAL column with the decimal
 * spelling of the cents (a debit included), the date window is inclusive,
 * and the two fields are written — through the finance module's real
 * service — on the movement the line is, and on no other.
 */
#[Group('database')]
final class FinanceMovementNotesImportOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private string $workspace;
    private TransactionRepository $transactions;
    private FinanceMovementNotesImporter $importer;
    private int $accountId;
    private int $yearId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->workspace = sys_get_temp_dir() . '/fin_mysql_' . bin2hex(random_bytes(6));
        mkdir($this->workspace, 0700, true);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new AccountRepository($this->pdo, $encryption);
        $this->transactions = new TransactionRepository($this->pdo, $encryption);
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)')
            ->execute(['2026-2027', '2026-09-01', '2027-08-31']);
        $this->yearId = (int) $this->pdo->lastInsertId();
        $this->accountId = $accounts->create('Compte unité', 'bank', null, FinanceExportWorkbook::ACCOUNT, null, 'intendant');
        $category = $this->pdo->prepare('INSERT INTO finance_categories (name, description) VALUES (?, ?)');
        $category->execute(['Cotisations', 'Cotisations']);
        // « Infrastructure IT » is not here: the import creates it.

        $this->importer = $this->importer($accounts, $encryption);
    }

    private function importer(AccountRepository $accounts, EncryptionService $encryption): FinanceMovementNotesImporter
    {
        return new FinanceMovementNotesImporter(
            new MovementNoteImportService(
                $accounts,
                $this->transactions,
                new CategoryRepository($this->pdo),
                $encryption,
                new JournalService(new JournalRepository($this->pdo))
            ),
            // No real request posts this file.
            isUploadedFile: static fn (): bool => true
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workspace . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->workspace);
    }

    /**
     * Two imports bringing the same new category: the check by name and the
     * insert are one step, so a creation that cannot take it in time is
     * refused — a technical error, retried — rather than run unserialised.
     */
    public function testACategoryCreationWaitsForAnotherAndNeverRunsUnserialised(): void
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $this->assertTrue(AdvisoryLock::acquire($other, CategoryRepository::CREATION_LOCK));
        $service = new MovementNoteImportService(
            new AccountRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))),
            $this->transactions,
            new CategoryRepository($this->pdo),
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );

        try {
            $service->createCategory('Dons', 9);
            $this->fail('A creation must stand down while another one holds the step.');
        } catch (\RuntimeException) {
        } finally {
            AdvisoryLock::release($other, CategoryRepository::CREATION_LOCK);
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM finance_categories WHERE name = ?');
        $count->execute(['Dons']);
        $this->assertSame(0, (int) $count->fetchColumn());

        $this->assertNotNull($service->createCategory('Dons', 9), 'once released, the creation goes through');
    }

    /**
     * The import writes each line inside a transaction: the category it
     * creates there is invisible to another connection until the commit, so
     * the creation step stays held past the call, never released before.
     */
    public function testACategoryCreatedInsideATransactionKeepsTheStepUntilTheConnectionLetsGo(): void
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $writer = self::productionEngineConnection($database)->getPdo();
        $service = new MovementNoteImportService(
            new AccountRepository($writer, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))),
            new TransactionRepository($writer, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))),
            new CategoryRepository($writer),
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );

        $writer->beginTransaction();
        $this->assertNotNull($service->createCategory('Dons', 9));
        $this->assertFalse(
            AdvisoryLock::acquire($other, CategoryRepository::CREATION_LOCK),
            'released before the commit, another import would not see « Dons » and create it again'
        );
        $this->assertNotNull($service->createCategory('Souper', 9), 'the same connection goes on creating');
        $writer->commit();

        AdvisoryLock::release($writer, CategoryRepository::CREATION_LOCK);
        AdvisoryLock::release($writer, CategoryRepository::CREATION_LOCK);
        $this->assertTrue(AdvisoryLock::acquire($other, CategoryRepository::CREATION_LOCK));
        AdvisoryLock::release($other, CategoryRepository::CREATION_LOCK);
    }

    public function testTheExportPutsItsNotesBackOnTheMovementsItNames(): void
    {
        $pending = $this->movement('2026-12-08', -4.31, 'PAIEMENT CARTE');
        $cotisation = $this->movement('2026-12-05', 82.0, 'VIREMENT +++100/0000/00101+++', 'BE20000000000202');
        $hosting = $this->movement('2026-12-03', -1.20, 'DOMICILIATION', 'FR7600000000000000000000099');
        $refund = $this->movement('2026-12-04', 1.20, 'REMBOURSEMENT');
        $elisa = $this->movement('2026-12-04', 72.0, 'VIREMENT +++100/0000/00202+++', 'BE30000000000303');

        $items = $this->items();
        $verdicts = array_map(fn (SourceItem $item): ItemVerdict => $this->importer->inspect($item, $this->context()), $items);

        $this->assertSame(FinanceMovementNotesImporter::REASON_PENDING, $verdicts[0]->reason);
        $this->assertSame(ItemVerdict::IMPORT, $verdicts[1]->outcome);
        $this->assertSame(ItemVerdict::IMPORT, $verdicts[2]->outcome, 'the debit a day apart, not the credit');
        $this->assertContains(FinanceMovementNotesImporter::TAG_DATE_SHIFT, $verdicts[2]->tags);
        $this->assertSame(ItemVerdict::IMPORT, $verdicts[3]->outcome);

        foreach ([1, 2, 3] as $position) {
            $this->importer->write($items[$position], $this->context());
        }

        $this->assertSame('Cotisations Alix Exemple', $this->transactions->findById($cotisation)?->comment);
        $this->assertSame(Transaction::CATEGORY_SOURCE_MANUAL, $this->transactions->findById($cotisation)?->categorySource);
        $created = $this->pdo->prepare('SELECT id FROM finance_categories WHERE name = ? AND is_active = 1');
        $created->execute(['Infrastructure IT']);
        $createdId = $created->fetchColumn();
        $this->assertNotFalse($createdId, 'the unknown category was created, active');
        $this->assertSame((int) $createdId, $this->transactions->findById($hosting)?->categoryId);
        $this->assertNull($this->transactions->findById($hosting)?->comment, 'an empty cell leaves the comment');
        $this->assertSame('Cotisations Noa Exemple', $this->transactions->findById($elisa)?->comment);
        $this->assertNull($this->transactions->findById($refund)?->categoryId);
        $this->assertNull($this->transactions->findById($pending)?->comment);

        foreach ([1, 2, 3] as $position) {
            $this->assertSame(
                ItemVerdict::PRESENT,
                $this->importer->inspect($items[$position], $this->context())->outcome,
                'the same file again finds every movement already as it says'
            );
        }
    }

    /**
     * Issue #2159 — two payments of one day, amount and family that only
     * their communication tells apart, both imported with the label a
     * spreadsheet rounded: the migration leaves them ambiguous, says why, and
     * writes nothing. Once the bank's original repaired the labels, the same
     * file finds each its own movement, and keeps their categories apart.
     */
    public function testRoundedLabelsAreMatchedOnceTheBanksOriginalRepairedThem(): void
    {
        $eden = $this->movement('2026-11-20', 45.0, '1,03195E+11', 'BE40000000000404');
        $robin = $this->movement('2026-11-20', 45.0, '1,03195E+11', 'BE40000000000404');
        $rows = [
            ['Numéro de compte', 'Date', 'Montant', 'Contrepartie', 'Communication', 'Catégorie', 'Commentaires'],
            [FinanceExportWorkbook::ACCOUNT, '2026-11-20', 45, 'BE40000000000404', '103195123450', 'Cotisations', 'Eden'],
            [FinanceExportWorkbook::ACCOUNT, '2026-11-20', 45, 'BE40000000000404', '103195987654', 'Cotisations', 'Robin'],
        ];

        foreach ($this->items($rows) as $item) {
            $verdict = $this->importer->inspect($item, $this->context());
            $this->assertSame(ItemVerdict::AMBIGUOUS, $verdict->outcome);
            $this->assertSame(FinanceMovementNotesImporter::REASON_SEVERAL_ROUNDED_MOVEMENT, $verdict->reason);
        }

        // What an import of the bank's original does (ImportServiceTest).
        $this->transactions->repairLabel($eden, '103195123450');
        $this->transactions->repairLabel($robin, '103195987654');

        // The migration run again: a new request, which matches afresh.
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->importer = $this->importer(new AccountRepository($this->pdo, $encryption), $encryption);
        $items = $this->items($rows);
        foreach ($items as $item) {
            $this->importer->write($item, $this->context());
        }
        $this->assertSame('Eden', $this->transactions->findById($eden)?->comment);
        $this->assertSame('Robin', $this->transactions->findById($robin)?->comment);
        $this->assertSame(45.0, $this->transactions->findById($eden)?->amount);
    }

    /**
     * @param list<list<mixed>>|null $rows
     * @return list<SourceItem>
     */
    private function items(?array $rows = null): array
    {
        $upload = FinanceExportWorkbook::write($rows ?? FinanceExportWorkbook::export(), $this->workspace . '/upload');
        $accepted = $this->importer->acceptSource([FormSourceImporter::FILE_FIELD => [
            'name' => 'finances.xlsx',
            'tmp_name' => $upload,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($upload),
        ]], $this->workspace, 1);

        return array_values(iterator_to_array(
            $this->importer->items(new ImportSource(null, null, [], $accepted->filePath), 0)
        ));
    }

    private function context(): ImportContext
    {
        return new ImportContext(
            1,
            'finance-notes:test',
            FinanceMovementNotesImporter::FORMAT,
            1,
            new ImportSource(null, null),
            static fn (): ?int => null,
            true
        );
    }

    private function movement(string $date, float $amount, string $label, ?string $counterparty = null): int
    {
        return $this->transactions->create(
            $this->accountId,
            $this->yearId,
            'REF-' . bin2hex(random_bytes(4)),
            $date,
            $label,
            $amount,
            null,
            null,
            Transaction::SOURCE_IMPORT,
            '2026-12-20 10:00:00',
            null,
            $counterparty
        );
    }
}
