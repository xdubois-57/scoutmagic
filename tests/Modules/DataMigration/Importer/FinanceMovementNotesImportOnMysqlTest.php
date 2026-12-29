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
     * Issue #2222 on the production engine: two movements of one day,
     * amount and structured communication, found each by the bank
     * reference of its « Détails » — as a string, its leading zeros kept —
     * and an old one found whatever its date and amount; a movement
     * annotated by hand takes the file's values; a reference no movement
     * carries writes nothing, though a movement of that day and amount
     * exists. Past twenty categories, every missing one is created.
     */
    public function testBankReferencesFindTheirMovementsAndNothingElse(): void
    {
        $first = $this->movement('2026-12-05', 82.0, 'VIREMENT +++100/0000/00101+++', null, '0026120500000001');
        $second = $this->movement('2026-12-05', 82.0, 'VIREMENT +++100/0000/00101+++', null, '0026120500000002');
        $unrelated = $this->movement('2026-12-06', 15.0, 'VIREMENT', null, '2612060000003');
        // Annotated by hand on this site before the migration.
        $this->pdo->prepare('INSERT INTO finance_categories (name, description) VALUES (?, ?)')
            ->execute(['Chocolats', 'Chocolats']);
        $this->transactions->applyImportedNotes($second, (int) $this->pdo->lastInsertId(), 'saisi à la main');
        $details = static fn (string $reference): string =>
            'VIREMENT COMMUNICATION : +++100/0000/00101+++ REFERENCE BANQUE : ' . $reference . ' DATE VALEUR : 05/12/2026';
        $rows = [['Numéro de compte', 'Date', 'Montant', 'Communication', 'Détails', 'Catégorie', 'Commentaires']];
        $rows[] = [FinanceExportWorkbook::ACCOUNT, '2026-12-05', 82, '+++100/0000/00101+++', $details('0026120500000002'), 'Cotisations', 'Robin'];
        $rows[] = [FinanceExportWorkbook::ACCOUNT, '2020-01-01', 1, null, $details('0026120500000001'), 'Nouvelle 0', 'Eden'];
        $rows[] = [FinanceExportWorkbook::ACCOUNT, '2026-12-06', 15, null, $details('26120600000039'), 'Nouvelle 1', 'Personne'];
        for ($i = 2; $i < 25; $i++) {
            $this->movement('2026-11-01', 1.0 + $i, 'VIREMENT', null, 'R' . $i);
            $rows[] = [FinanceExportWorkbook::ACCOUNT, '2026-11-01', 1 + $i, null, $details((string) (9000 + $i)), 'Nouvelle ' . $i, null];
        }
        $items = $this->items($rows);

        $this->assertSame(
            FinanceMovementNotesImporter::REASON_REFERENCE_NO_MATCH,
            $this->importer->inspect($items[2], $this->context())->reason,
            'no fallback to the movement of that day and amount'
        );
        foreach ([0, 1] as $position) {
            $this->assertSame(ItemVerdict::IMPORT, $this->importer->inspect($items[$position], $this->context())->outcome);
            $this->importer->write($items[$position], $this->context());
        }

        $this->assertSame('Robin', $this->transactions->findById($second)?->comment);
        $lookup = $this->pdo->prepare('SELECT id FROM finance_categories WHERE name = ?');
        $lookup->execute(['Cotisations']);
        $cotisations = (int) $lookup->fetchColumn();
        $this->assertSame($cotisations, $this->transactions->findById($second)?->categoryId, 'the file\'s category replaces the hand\'s');
        $this->assertSame('Eden', $this->transactions->findById($first)?->comment);
        $this->assertSame(82.0, $this->transactions->findById($first)?->amount, 'nothing else changes');
        $this->assertSame('0026120500000001', $this->transactions->findById($first)?->bankReference);
        $this->assertNull($this->transactions->findById($unrelated)?->comment);

        // The lines by amount and date (references 9002…) find nothing by
        // reference: no category of theirs is created.
        foreach (array_slice($items, 3) as $item) {
            $this->assertSame(
                FinanceMovementNotesImporter::REASON_REFERENCE_NO_MATCH,
                $this->importer->inspect($item, $this->context())->reason
            );
        }
        $count = $this->createdNouvelles();
        $this->assertSame(1, $count, 'only the category of the line written');
    }

    /** Past the twentieth name of the file, a missing category is created like the first. */
    public function testEveryMissingCategoryIsCreatedPastTheTwentieth(): void
    {
        $rows = [['Numéro de compte', 'Date', 'Montant', 'Catégorie']];
        for ($i = 0; $i < 25; $i++) {
            $this->movement('2026-11-01', 1.0 + $i, 'VIREMENT');
            $rows[] = [FinanceExportWorkbook::ACCOUNT, '2026-11-01', 1 + $i, $i === 22 ? 'Cotisations' : 'Nouvelle ' . $i];
        }
        foreach ($this->items($rows) as $item) {
            $this->assertSame(ItemVerdict::IMPORT, $this->importer->inspect($item, $this->context())->outcome);
            $this->importer->write($item, $this->context());
        }

        $count = $this->createdNouvelles();
        $this->assertSame(24, $count);
        $created = $this->pdo->prepare('SELECT COUNT(*) FROM finance_categories WHERE name = ?');
        $created->execute(['Nouvelle 24']);
        $this->assertSame(1, (int) $created->fetchColumn());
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

    private function createdNouvelles(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM finance_categories WHERE name LIKE ?');
        $stmt->execute(['Nouvelle %']);

        return (int) $stmt->fetchColumn();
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

    private function movement(
        string $date,
        float $amount,
        string $label,
        ?string $counterparty = null,
        ?string $bankReference = null
    ): int {
        return $this->transactions->create(
            $this->accountId,
            $this->yearId,
            $bankReference ?? 'REF-' . bin2hex(random_bytes(4)),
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
