<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Importer;

use Modules\DataMigration\Importer\AcceptedSource;
use Modules\DataMigration\Importer\AnalysisSummary;
use Modules\DataMigration\Importer\FinanceMovementNotesImporter;
use Modules\DataMigration\Importer\FormSourceImporter;
use Modules\DataMigration\Importer\ImportContext;
use Modules\DataMigration\Importer\ImporterRegistry;
use Modules\DataMigration\Importer\ImportSource;
use Modules\DataMigration\Importer\ItemVerdict;
use Modules\DataMigration\Importer\PreviewNote;
use Modules\DataMigration\Importer\SourceItem;
use Modules\DataMigration\Importer\SourceRejectedException;
use PHPUnit\Framework\TestCase;
use Tests\Modules\DataMigration\Finance\FinanceExportWorkbook;
use Tests\Modules\DataMigration\Support\FakeMovementNoteImport;
use Tests\TestTwig;

/**
 * « Catégories et commentaires des mouvements » (issue #2074): the file it
 * accepts, how a line finds the movement it is, what it replaces and what
 * it leaves, through the finance module's contract alone. The shared path
 * around it — analysis, confirmation, slices — and the finance side are
 * driven against a database in FinanceMovementNotesImportOnMysqlTest.
 */
final class FinanceMovementNotesImporterTest extends TestCase
{
    private const ACCOUNT = FinanceExportWorkbook::ACCOUNT;
    private const COTISATIONS = 11;
    private const CHOCOLATS = 12;

    private string $workspace;
    private FakeMovementNoteImport $finance;
    private FinanceMovementNotesImporter $importer;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/fin_ws_' . bin2hex(random_bytes(6));
        mkdir($this->workspace, 0700, true);
        $this->finance = new FakeMovementNoteImport(
            [self::ACCOUNT => [1]],
            ['Cotisations' => self::COTISATIONS, 'Chocolats' => self::CHOCOLATS]
        );
        $this->importer = self::importer($this->finance);
    }

    private static function importer(FakeMovementNoteImport $finance): FinanceMovementNotesImporter
    {
        // No real request posts these files: every temporary path is « uploaded ».
        return new FinanceMovementNotesImporter($finance, isUploadedFile: static fn (): bool => true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workspace . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->workspace);
    }

    public function testItIsAFormSourceImportOfTheFinanceModule(): void
    {
        $registry = new ImporterRegistry(static fn (string $module): bool => $module === 'finance');
        $registry->add($this->importer);

        $this->assertSame('finances', $this->importer->key());
        $this->assertSame('finance', $this->importer->requiredModule());
        $this->assertNull($this->importer->archiveFormat());
        $this->assertInstanceOf(FormSourceImporter::class, $this->importer);
        $this->assertSame($this->importer, $registry->find('finances'));
        $disabled = new ImporterRegistry(static fn (): bool => false);
        $disabled->add($this->importer);
        $this->assertNull($disabled->find('finances'), 'no import while the finance module is disabled');
    }

    public function testItsFormPostsTheWorkbookUnderTheSharedFileField(): void
    {
        $html = TestTwig::create(['data_migration'])->render(
            $this->importer->sourceFormTemplate(),
            $this->importer->sourceFormContext(7)
        );

        $this->assertStringContainsString('name="' . FormSourceImporter::FILE_FIELD . '"', $html);
        $this->assertStringContainsString('accept=".xlsx', $html);
        $this->assertStringContainsString('Importez d\'abord les extraits bancaires.', $html);
        $this->assertStringContainsString('10 Mo maximum', $html);
        $this->assertStringContainsString('Lire le fichier', $html);
    }

    public function testTheDepositedWorkbookIsAccepted(): void
    {
        $accepted = $this->accept(FinanceExportWorkbook::export());

        $this->assertSame(FinanceMovementNotesImporter::FORMAT, $accepted->format);
        $this->assertStringStartsWith('finance-notes:', $accepted->installationId);
        $this->assertNotSame(
            $accepted->installationId,
            $this->accept(FinanceExportWorkbook::export())->installationId,
            'every deposit is a new source, so a later export is examined again'
        );
        $this->assertSame('finances.xlsx', $accepted->label);
        $this->assertFileExists((string) $accepted->filePath);
        $this->assertFileDoesNotExist($this->workspace . '/source.xlsx', 'the workbook is not kept, only its lines');
    }

    public function testAnythingButAnXlsxFileIsRefused(): void
    {
        $this->assertRefused([], 'Choisissez le fichier Excel');
        $this->assertRefused([FormSourceImporter::FILE_FIELD => ['error' => UPLOAD_ERR_NO_FILE]], 'Choisissez');

        $csv = $this->workspace . '/upload.csv';
        file_put_contents($csv, "a;b\n");
        $this->assertRefused([FormSourceImporter::FILE_FIELD => [
            'name' => 'export.csv', 'tmp_name' => $csv, 'error' => UPLOAD_ERR_OK, 'size' => 4,
        ]], 'classeur Excel (.xlsx)');
    }

    /**
     * Only a file PHP received with this request is read: a path written
     * into the form is not (the controller also drops a form field of that
     * name before the import sees the fields).
     */
    public function testAPathThatIsNotAnUploadIsNeverRead(): void
    {
        $importer = new FinanceMovementNotesImporter(
            $this->finance,
            isUploadedFile: static fn (string $path): bool => false
        );
        $workbook = FinanceExportWorkbook::write(FinanceExportWorkbook::export(), $this->workspace . '/ailleurs.xlsx');

        try {
            $importer->acceptSource([FormSourceImporter::FILE_FIELD => [
                'name' => 'finances.xlsx', 'tmp_name' => $workbook, 'error' => UPLOAD_ERR_OK, 'size' => 1,
            ]], $this->workspace, 7);
            $this->fail('A path that was not uploaded was read.');
        } catch (SourceRejectedException $e) {
            $this->assertStringContainsString('Choisissez le fichier Excel', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->workspace . '/' . FinanceMovementNotesImporter::LINES_FILE);
    }

    public function testALineFindsItsMovementAndReplacesCategoryAndComment(): void
    {
        $this->finance->add(30, '2026-12-05', 8200, 'BE20000000000202', 'VIREMENT', null, 'ancien commentaire');
        $items = $this->items(FinanceExportWorkbook::export());

        $verdict = $this->inspect($items[1]);
        $this->assertSame(ItemVerdict::IMPORT, $verdict->outcome);
        $this->assertSame(
            [FinanceMovementNotesImporter::TAG_CATEGORY, FinanceMovementNotesImporter::TAG_COMMENT],
            $verdict->tags
        );

        $target = $this->importer->write($items[1], $this->context());
        $this->assertSame('30', $target->id);
        $this->assertSame([[30, self::COTISATIONS, 'Cotisations Alix Exemple', 7]], $this->finance->applied);

        $this->assertSame(ItemVerdict::PRESENT, $this->inspect($items[1])->outcome, 'already what the file says');
    }

    public function testTheReferenceNamesTheLineTheDateAndTheAmountNeverAName(): void
    {
        $items = $this->items(FinanceExportWorkbook::export());

        $this->assertSame("ligne 3 · 05/12/2026 · 82,00 €", $items[1]->shownReference());
        foreach ($items as $item) {
            $this->assertStringNotContainsString('Exemple', $item->shownReference());
            $this->assertStringNotContainsString('+++', $item->shownReference());
        }
    }

    public function testAnEmptyCellLeavesTheValueAndAFilledOneReplacesIt(): void
    {
        $this->finance = new FakeMovementNoteImport([self::ACCOUNT => [1]], ['Infrastructure IT' => 13]);
        $this->finance->add(31, '2026-12-04', -120, null, 'DOMICILIATION', self::CHOCOLATS, 'gardé');
        $this->importer = self::importer($this->finance);
        $item = $this->items(FinanceExportWorkbook::export())[2];

        $this->assertSame(ItemVerdict::IMPORT, $this->inspect($item)->outcome);
        $this->importer->write($item, $this->context());

        $this->assertSame([[31, 13, null, 7]], $this->finance->applied, 'no comment in the file: the old one stays');
        $this->assertSame('gardé', $this->finance->movements[31]->comment);
    }

    public function testAnUnknownCategoryIsCreatedOnceByTheFirstLineWrittenAndNamedInThePreview(): void
    {
        $this->finance->add(32, '2026-11-30', 5000, null, '', null, null);
        $this->finance->add(34, '2026-11-29', 5000, null, '', null, null);
        $items = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Catégorie', 'Commentaires'],
            [self::ACCOUNT, '2026-11-30', 50, 'Souper', 'Souper aux spaghettis'],
            [self::ACCOUNT, '2026-11-29', 50, 'Souper', null],
        ]);

        $withComment = $this->inspect($items[0]);
        $this->assertSame(ItemVerdict::IMPORT, $withComment->outcome);
        $this->assertContains(FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Souper', $withComment->tags);
        $this->assertContains(FinanceMovementNotesImporter::TAG_CATEGORY, $withComment->tags);
        $onlyCategory = $this->inspect($items[1]);
        $this->assertSame(ItemVerdict::IMPORT, $onlyCategory->outcome, 'a category to create is something to take');
        $this->assertSame([], $this->finance->created, 'the analysis creates nothing');

        $this->importer->write($items[0], $this->context());
        $this->importer->write($items[1], $this->context());
        $this->assertSame([['Souper', 7]], $this->finance->created, 'created once, by the first line, as the actor');
        $this->assertSame([[32, 1000, 'Souper aux spaghettis', 7], [34, 1000, null, 7]], $this->finance->applied);

        $notes = $this->importer->previewNotes(new AnalysisSummary(2, 2, 0, 0, [], [
            FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Souper' => 2,
            FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Camp' => 1,
        ], []));
        $this->assertSame(PreviewNote::INFO, $notes[0]->level);
        $this->assertStringContainsString('Catégories créées dans ScoutMagic : « Souper » (2 lignes), « Camp » (1 ligne)', $notes[0]->text);

        $one = $this->importer->previewNotes(new AnalysisSummary(1, 1, 0, 0, [], [
            FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Camp' => 1,
        ], []));
        $this->assertStringStartsWith('Catégorie créée dans ScoutMagic : « Camp » (1 ligne)', $one[0]->text);
    }

    public function testACategoryADisabledOneAlreadyNamesIsNotCreatedButTheCommentIsTaken(): void
    {
        $this->finance->disabled['Ancienne'] = true;
        $this->finance->add(32, '2026-11-30', 5000, null, '', null, null);
        $this->finance->add(34, '2026-11-29', 5000, null, '', null, null);
        $items = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Catégorie', 'Commentaires'],
            [self::ACCOUNT, '2026-11-30', 50, 'Ancienne', 'Souper aux spaghettis'],
            [self::ACCOUNT, '2026-11-29', 50, 'Ancienne', null],
        ]);

        $withComment = $this->inspect($items[0]);
        $this->assertSame(ItemVerdict::IMPORT, $withComment->outcome);
        $this->assertContains(FinanceMovementNotesImporter::TAG_UNKNOWN_CATEGORY . 'Ancienne', $withComment->tags);
        $this->importer->write($items[0], $this->context());
        $this->assertSame([[32, null, 'Souper aux spaghettis', 7]], $this->finance->applied);
        $this->assertSame([], $this->finance->created);

        $onlyCategory = $this->inspect($items[1]);
        $this->assertSame(ItemVerdict::IGNORED, $onlyCategory->outcome);
        $this->assertSame(FinanceMovementNotesImporter::REASON_UNKNOWN_CATEGORY_ONLY, $onlyCategory->reason);

        $notes = $this->importer->previewNotes(new AnalysisSummary(2, 1, 0, 0, [], [
            FinanceMovementNotesImporter::TAG_UNKNOWN_CATEGORY . 'Ancienne' => 2,
        ], []));
        $this->assertSame(PreviewNote::WARNING, $notes[0]->level);
        $this->assertStringContainsString('Catégorie « Ancienne » (2 lignes) : ScoutMagic en a une désactivée', $notes[0]->text);
        $this->assertStringContainsString('Configuration › Finances › Catégories', $notes[0]->text);
        $this->assertStringContainsString('de ces mouvements ne change pas, leur commentaire', $notes[0]->text);

        $one = $this->importer->previewNotes(new AnalysisSummary(1, 1, 0, 0, [], [
            FinanceMovementNotesImporter::TAG_UNKNOWN_CATEGORY . 'Ancienne' => 1,
        ], []));
        $this->assertStringContainsString('la catégorie de ce mouvement ne change pas, son', $one[0]->text);
    }

    /**
     * A free-text « Catégorie » column must not make one tag — kept with the
     * run and rewritten at each slice — nor one category per distinct
     * spelling: past the first names of the file, a category is counted,
     * neither named nor created.
     */
    /**
     * Issue #2222 — no category of the file is left aside for its position:
     * past the twentieth, existing ones are matched and missing ones
     * created. Past the MAX_SHOWN_CATEGORIES first names of the file, the
     * preview counts their lines rather than naming each — what is shown
     * is bounded, never what is taken.
     */
    public function testEveryCategoryOfTheFileIsTakenWhateverItsPosition(): void
    {
        $shown = FinanceMovementNotesImporter::MAX_SHOWN_CATEGORIES;
        $this->finance = new FakeMovementNoteImport([self::ACCOUNT => [1]], ['Existante 30' => 500]);
        $this->importer = self::importer($this->finance);
        $rows = [['Numéro de compte', 'Date', 'Montant', 'Catégorie', 'Commentaires']];
        $count = $shown + 5;
        for ($i = 0; $i < $count; $i++) {
            $this->finance->add(200 + $i, '2026-11-01', 100 + $i, null, '', null, null);
            $rows[] = [self::ACCOUNT, '2026-11-01', (100 + $i) / 100, $i === 30 ? 'Existante 30' : 'Nouvelle ' . $i, null];
        }
        $items = $this->items($rows);

        $this->assertContains(FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Nouvelle 0', $this->inspect($items[0])->tags);
        $this->assertContains(FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Nouvelle 21', $this->inspect($items[21])->tags);
        $existing = $this->inspect($items[30]);
        $this->assertSame(ItemVerdict::IMPORT, $existing->outcome);
        $this->assertSame([FinanceMovementNotesImporter::TAG_CATEGORY], $existing->tags, 'an existing one, matched');
        $this->assertContains(
            FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Nouvelle ' . ($shown - 1),
            $this->inspect($items[$shown - 1])->tags
        );
        $this->assertContains(FinanceMovementNotesImporter::TAG_NEW_CATEGORY_OTHER, $this->inspect($items[$shown])->tags);
        $last = $this->inspect($items[$count - 1]);
        $this->assertSame(ItemVerdict::IMPORT, $last->outcome);
        $this->assertContains(FinanceMovementNotesImporter::TAG_NEW_CATEGORY_OTHER, $last->tags);
        $this->assertSame([], $this->finance->created, 'the analysis creates nothing');

        foreach ($items as $item) {
            $this->importer->write($item, $this->context());
        }
        $this->assertCount($count - 1, $this->finance->created, 'every missing category created, once');
        $this->assertSame(500, $this->finance->applied[30][1]);
        $this->assertSame(['Nouvelle ' . ($count - 1), 7], $this->finance->created[$count - 2]);

        $notes = $this->importer->previewNotes(new AnalysisSummary(1, 1, 0, 0, [], [
            FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Camp' => 1,
            FinanceMovementNotesImporter::TAG_NEW_CATEGORY_OTHER => 4,
        ], []));
        $this->assertStringContainsString('« Camp » (1 ligne), et d\'autres, non nommées ici (4 lignes)', $notes[0]->text);
    }

    /**
     * The fifty names shown may all already exist in ScoutMagic: a category
     * created past them is then announced without a dangling « et d'autres ».
     */
    public function testCategoriesCreatedWithNoneNamedAreAnnouncedAsSuch(): void
    {
        $notes = $this->importer->previewNotes(new AnalysisSummary(1, 1, 0, 0, [], [
            FinanceMovementNotesImporter::TAG_NEW_CATEGORY_OTHER => 1,
        ], []));

        $this->assertSame(PreviewNote::INFO, $notes[0]->level);
        $this->assertStringStartsWith(
            'Des catégories seront créées dans ScoutMagic, non nommées ici (1 ligne).',
            $notes[0]->text
        );
        $this->assertStringNotContainsString('et d\'autres', $notes[0]->text);
    }

    public function testACategoryPastTheShownOnesThatCannotBeCreatedIsCountedAndTheCommentTaken(): void
    {
        $notes = $this->importer->previewNotes(new AnalysisSummary(1, 1, 0, 0, [], [
            FinanceMovementNotesImporter::TAG_UNKNOWN_CATEGORY_OTHER => 3,
        ], []));
        $this->assertSame(PreviewNote::WARNING, $notes[0]->level);
        $this->assertStringContainsString('3 lignes portent d\'autres catégories que ScoutMagic ne peut pas créer', $notes[0]->text);
        $this->assertStringContainsString('de ces mouvements ne change pas, leur commentaire', $notes[0]->text);

        $one = $this->importer->previewNotes(new AnalysisSummary(1, 1, 0, 0, [], [
            FinanceMovementNotesImporter::TAG_UNKNOWN_CATEGORY_OTHER => 1,
        ], []));
        $this->assertStringContainsString('1 ligne porte une autre catégorie', $one[0]->text);
        $this->assertStringContainsString('de ce mouvement ne change pas, son commentaire', $one[0]->text);
    }

    public function testALineNeverWrittenTakesNoPlaceAmongTheCategoriesShown(): void
    {
        $rows = [['Numéro de compte', 'Date', 'Montant', 'Catégorie', 'Commentaires', 'Séquence']];
        $limit = FinanceMovementNotesImporter::MAX_SHOWN_CATEGORIES;
        for ($i = 0; $i < $limit; $i++) {
            $rows[] = [self::ACCOUNT, '2026-11-01', 1, 'Brouillon ' . $i, 'note', '0'];
        }
        $this->finance->add(300, '2026-11-02', 700, null, '', null, null);
        $rows[] = [self::ACCOUNT, '2026-11-02', 7, 'Camp', 'note', '12'];
        $items = $this->items($rows);

        $this->assertContains(FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Camp', $this->inspect($items[$limit])->tags);
        $this->importer->write($items[$limit], $this->context());
        $this->assertSame([['Camp', 7]], $this->finance->created, 'nothing for the lines never written');
    }

    public function testSpellingsOfOneCategoryMakeOneCategoryToCreate(): void
    {
        $this->finance->add(32, '2026-11-30', 5000, null, '', null, null);
        $this->finance->add(34, '2026-11-29', 6000, null, '', null, null);
        $items = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Catégorie', 'Commentaires'],
            [self::ACCOUNT, '2026-11-30', 50, 'Dons', null],
            [self::ACCOUNT, '2026-11-29', 60, ' DONS ', null],
        ]);

        $this->assertContains(FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Dons', $this->inspect($items[0])->tags);
        $this->assertContains(
            FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Dons',
            $this->inspect($items[1])->tags,
            'announced under its first spelling, once'
        );
        $this->importer->write($items[0], $this->context());
        $this->importer->write($items[1], $this->context());
        $this->assertSame([['Dons', 7]], $this->finance->created);
        $this->assertSame([[32, 1000, null, 7], [34, 1000, null, 7]], $this->finance->applied);
    }

    public function testLinesWithNothingToTakeOrNotFinalisedAreIgnored(): void
    {
        $this->finance->add(33, '2026-12-08', -431, null, 'PAIEMENT CARTE');
        $items = $this->items([
            ['Séquence', 'Numéro de compte', 'Date', 'Montant', 'Catégorie', 'Commentaires'],
            [0, self::ACCOUNT, '2026-12-08', -4.31, null, 'Mouvement non finalisé'],
            ['2026-01394', self::ACCOUNT, '2026-12-08', -4.31, null, null],
            ['2026-01395', 'BE00999999999999', '2026-12-08', -4.31, 'Cotisations', null],
            ['2026-01396', self::ACCOUNT, 'demain', -4.31, 'Cotisations', null],
        ]);

        $this->assertSame(FinanceMovementNotesImporter::REASON_PENDING, $this->inspect($items[0])->reason);
        $this->assertSame(FinanceMovementNotesImporter::REASON_NOTHING, $this->inspect($items[1])->reason);
        $this->assertSame(FinanceMovementNotesImporter::REASON_ACCOUNT, $this->inspect($items[2])->reason);
        $this->assertTrue($items[3]->isUnreadable());
        $this->assertSame('Ligne illisible : Date illisible', $this->inspect($items[3])->reason);
    }

    public function testNoMovementOrSeveralWritesNothing(): void
    {
        $this->finance->add(40, '2026-11-18', 7700, 'BE40000000000404', 'VIREMENT +++100/0000/00303+++');
        $this->finance->add(41, '2026-11-18', 7700, 'BE40000000000404', 'VIREMENT +++100/0000/00404+++');
        $this->finance->add(42, '2026-11-18', 1950, null, 'VIREMENT');
        $this->finance->add(43, '2026-11-18', 1950, null, 'VIREMENT');
        $items = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Contrepartie', 'Communication', 'Commentaires'],
            [self::ACCOUNT, '2026-11-18', 77, 'BE40000000000404', '+++100/0000/00404+++', 'Cotisations Eden'],
            [self::ACCOUNT, '2026-11-18', 19.5, 'BE70000000000707', null, 'Cotisations Robin'],
            [self::ACCOUNT, '2026-10-01', 19.5, null, null, 'Rien ce jour-là'],
        ]);

        $this->assertSame(ItemVerdict::IMPORT, $this->inspect($items[0])->outcome, 'the communication tells them apart');
        $this->assertSame('41', $this->importer->write($items[0], $this->context())->id);

        $several = $this->inspect($items[1]);
        $this->assertSame(ItemVerdict::AMBIGUOUS, $several->outcome);
        $this->assertSame(FinanceMovementNotesImporter::REASON_SEVERAL, $several->reason);

        $this->assertSame(FinanceMovementNotesImporter::REASON_NO_MATCH, $this->inspect($items[2])->reason);
    }

    /**
     * Issue #2159 — two payments of one day, amount and family, told apart by
     * their communication alone. While a spreadsheet's rounding is all the
     * movement says, the line stays ambiguous and says to import the bank's
     * original again; once that repaired it, the line finds its movement. A
     * line whose own communication is rounded is never matched by a guess.
     * A single candidate needs no communication at all.
     */
    public function testARoundedCommunicationMatchesNothingUntilTheBanksOriginalRepairsIt(): void
    {
        $this->finance->add(60, '2026-11-20', 4500, 'BE40000000000404', '1,03195E+11');
        $this->finance->add(61, '2026-11-20', 4500, 'BE40000000000404', '1,03195E+11');
        $this->finance->add(62, '2026-11-21', 3000, 'BE40000000000404', '1,23457E+10');
        $rows = [
            ['Numéro de compte', 'Date', 'Montant', 'Contrepartie', 'Communication', 'Commentaires'],
            [self::ACCOUNT, '2026-11-20', 45, 'BE40000000000404', '103195123450', 'Cotisations Eden'],
            [self::ACCOUNT, '2026-11-20', 45, 'BE40000000000404', '1,03195E+11', 'Cotisations Robin'],
            [self::ACCOUNT, '2026-11-21', 30, 'BE40000000000404', '1,23457E+10', 'Chocolats'],
        ];
        $items = $this->items($rows);

        $this->assertSame(FinanceMovementNotesImporter::REASON_SEVERAL_ROUNDED_MOVEMENT, $this->inspect($items[0])->reason);
        $this->assertSame(ItemVerdict::AMBIGUOUS, $this->inspect($items[0])->outcome);
        $this->assertSame(FinanceMovementNotesImporter::REASON_SEVERAL_ROUNDED_SOURCE, $this->inspect($items[1])->reason);
        $this->assertSame('62', $this->importer->write($items[2], $this->context())->id, 'one candidate');

        // A structured communication the workbook kept as a number lost its
        // leading zero: its digits are still inside the bank's text.
        $this->finance->add(63, '2026-11-22', 2000, 'BE40000000000404', 'VIREMENT +++012/3456/78939+++');
        $this->finance->add(64, '2026-11-22', 2000, 'BE40000000000404', 'VIREMENT +++100/0000/00101+++');
        $zero = $this->items([$rows[0], [self::ACCOUNT, '2026-11-22', 20, 'BE40000000000404', '12345678939', 'Camp']]);
        $this->assertSame('63', $this->importer->write($zero[0], $this->context())->id);

        // The bank's original imported again: the import repaired both labels.
        $this->finance = new FakeMovementNoteImport(
            [self::ACCOUNT => [1]],
            ['Cotisations' => self::COTISATIONS, 'Chocolats' => self::CHOCOLATS]
        );
        $this->finance->add(60, '2026-11-20', 4500, 'BE40000000000404', '103195123450');
        $this->finance->add(61, '2026-11-20', 4500, 'BE40000000000404', '103195987654');
        $this->importer = self::importer($this->finance);
        $items = $this->items($rows);

        $this->assertSame(ItemVerdict::IMPORT, $this->inspect($items[0])->outcome);
        $this->assertSame('60', $this->importer->write($items[0], $this->context())->id);
        $this->assertSame(FinanceMovementNotesImporter::REASON_SEVERAL_ROUNDED_SOURCE, $this->inspect($items[1])->reason);
    }

    public function testTheCounterpartyTellsTwoMovementsOfTheSameDayApart(): void
    {
        $this->finance->add(50, '2026-11-25', 7700, 'BE50000000000505', 'VIREMENT');
        $this->finance->add(51, '2026-11-25', 7700, 'BE60000000000606', 'VIREMENT');
        $item = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Contrepartie', 'Commentaires'],
            [self::ACCOUNT, '2026-11-25', 77, 'BE60 0000 0000 0606', 'Cotisations Mila'],
        ])[0];

        $this->assertSame('51', $this->importer->write($item, $this->context())->id);
    }

    public function testAMovementAFewDaysApartIsFoundWhenNoneHasTheSameDate(): void
    {
        $this->finance->add(60, '2026-11-20', 8200, null, 'VIREMENT');
        $this->finance->add(61, '2026-11-10', 8200, null, 'VIREMENT');
        $item = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Commentaires'],
            [self::ACCOUNT, '2026-11-18', 82, 'Cotisations Jules'],
        ])[0];

        $verdict = $this->inspect($item);
        $this->assertSame(ItemVerdict::IMPORT, $verdict->outcome);
        $this->assertContains(FinanceMovementNotesImporter::TAG_DATE_SHIFT, $verdict->tags);
        $this->assertSame('60', $this->importer->write($item, $this->context())->id, '61 is eight days away');
    }

    /**
     * Two lines the file tells apart — their communications differ — that
     * the site cannot: both find the one movement of that day and amount.
     * The second would write over the first, so neither is applied.
     */
    public function testTwoLinesLandingOnTheSameMovementAreBothAmbiguous(): void
    {
        $this->finance->add(75, '2026-12-04', 7200, null, 'VIREMENT');
        $items = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Communication', 'Commentaires'],
            [self::ACCOUNT, '2026-12-04', 72, '+++100/0000/00505+++', 'Cotisations Lou'],
            [self::ACCOUNT, '2026-12-05', 72, '+++100/0000/00606+++', 'Cotisations Sacha'],
        ]);

        foreach ($items as $item) {
            $verdict = $this->inspect($item);
            $this->assertSame(ItemVerdict::AMBIGUOUS, $verdict->outcome);
            $this->assertSame(FinanceMovementNotesImporter::REASON_SHARED, $verdict->reason);
        }
        $this->assertSame([], $this->finance->applied);
    }

    /**
     * Across the autumn clock change, 22 and 28 October 2026 are six
     * calendar days apart but six days and an hour in seconds: both lines
     * still reach the movement of the 25th, and are both ambiguous.
     */
    public function testLinesSixCalendarDaysApartAcrossAClockChangeAreStillCompared(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Brussels');
        try {
            $this->finance->add(78, '2026-10-25', 3500, null, 'VIREMENT');
            $items = $this->items([
                ['Numéro de compte', 'Date', 'Montant', 'Commentaires'],
                [self::ACCOUNT, '2026-10-22', 35, 'Souper Lou'],
                [self::ACCOUNT, '2026-10-28', 35, 'Souper Sacha'],
            ]);

            foreach ($items as $item) {
                $this->assertSame(FinanceMovementNotesImporter::REASON_SHARED, $this->inspect($item)->reason);
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }

    /**
     * The same category, set by a rule, the AI or a receivable, is not yet
     * what the file says: it is written again, as the manual choice that
     * keeps it.
     */
    public function testAnAutomaticCategoryOfTheSameIdBecomesManual(): void
    {
        $this->finance->add(76, '2026-12-05', 8200, null, 'VIREMENT', self::COTISATIONS, null, 1, false);
        $item = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Catégorie'],
            [self::ACCOUNT, '2026-12-05', 82, 'Cotisations'],
        ])[0];

        $verdict = $this->inspect($item);
        $this->assertSame(ItemVerdict::IMPORT, $verdict->outcome);
        $this->assertSame([FinanceMovementNotesImporter::TAG_CATEGORY], $verdict->tags);
        $this->importer->write($item, $this->context());
        $this->assertSame(ItemVerdict::PRESENT, $this->inspect($item)->outcome, 'now a manual choice');
    }

    public function testAMovementGoneBeforeTheWriteIsAnErrorNotAnImport(): void
    {
        $this->finance->add(77, '2026-12-05', 8200, null, 'VIREMENT');
        $item = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Commentaires'],
            [self::ACCOUNT, '2026-12-05', 82, 'Cotisations'],
        ])[0];
        $this->assertSame(ItemVerdict::IMPORT, $this->inspect($item)->outcome);

        // Purged by the finance module between the match and the write.
        $this->finance->forgetOnApply(77);

        $this->expectException(\RuntimeException::class);
        $this->importer->write($item, $this->context());
    }

    public function testTwoIndistinguishableLinesOfTheFileAreBothAmbiguous(): void
    {
        $this->finance->add(70, '2026-12-04', 7200, 'BE30000000000303', 'VIREMENT');
        $this->finance->add(71, '2026-12-04', 7200, 'BE30000000000303', 'VIREMENT');
        $items = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Contrepartie', 'Commentaires'],
            [self::ACCOUNT, '2026-12-04', 72, 'BE30000000000303', 'Cotisations Lou'],
            [self::ACCOUNT, '2026-12-04', 72, 'BE30000000000303', 'Cotisations Sacha'],
        ]);

        foreach ($items as $item) {
            $verdict = $this->inspect($item);
            $this->assertSame(ItemVerdict::AMBIGUOUS, $verdict->outcome);
            $this->assertSame(FinanceMovementNotesImporter::REASON_TWIN, $verdict->reason);
        }
    }

    /**
     * Issue #2222 — the reference BNP Paribas Fortis wrote in « Détails »
     * tells apart two movements the account, amount, date and structured
     * communication cannot.
     */
    public function testABankReferenceTellsApartWhatEverythingElseCannot(): void
    {
        $this->finance->add(80, '2026-12-05', 8200, 'BE20000000000202', 'VIREMENT +++100/0000/00101+++', bankReference: '2612050000001');
        $this->finance->add(81, '2026-12-05', 8200, 'BE20000000000202', 'VIREMENT +++100/0000/00101+++', bankReference: '2612050000002');
        $items = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Contrepartie', 'Communication', 'Détails', 'Commentaires'],
            [self::ACCOUNT, '2026-12-05', 82, 'BE20000000000202', '+++100/0000/00101+++', self::details('2612050000002'), 'Robin'],
            [self::ACCOUNT, '2026-12-05', 82, 'BE20000000000202', '+++100/0000/00101+++', self::details('2612050000001'), 'Eden'],
        ]);

        $verdict = $this->inspect($items[0]);
        $this->assertSame(ItemVerdict::IMPORT, $verdict->outcome);
        $this->assertContains(FinanceMovementNotesImporter::TAG_BANK_REFERENCE, $verdict->tags);
        $this->assertSame('81', $this->importer->write($items[0], $this->context())->id);
        $this->assertSame('80', $this->importer->write($items[1], $this->context())->id);
        $this->assertArrayNotHasKey('details', $items[0]->data, 'the bank text goes no further than the reading');
    }

    /**
     * The pair IBAN and reference alone: a movement of another date, amount,
     * counterparty and communication — rounded by a spreadsheet, or short of
     * a leading zero — is still the one; however old it is. The same
     * reference on another account, or without its leading zeros, never is.
     */
    public function testTheReferenceAloneFindsTheMovementWhateverElseTheLineSays(): void
    {
        $this->finance = new FakeMovementNoteImport(
            [self::ACCOUNT => [1], 'BE99000000009999' => [2]],
            ['Cotisations' => self::COTISATIONS]
        );
        $this->importer = self::importer($this->finance);
        $this->finance->add(82, '2019-03-01', 1000, 'BE50000000000505', 'VIREMENT', bankReference: '0026120100000042');
        $this->finance->add(83, '2026-12-05', 8200, null, 'VIREMENT', bankReference: '26120100000042');
        $this->finance->add(84, '2026-12-05', 8200, null, 'VIREMENT', accountId: 2, bankReference: '0026120100000099');
        $items = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Contrepartie', 'Communication', 'Détails', 'Commentaires'],
            [self::ACCOUNT, '2026-12-05', 82, 'BE60000000000606', '1,03195E+11', self::details('0026120100000042'), 'Ancien'],
            [self::ACCOUNT, '2026-12-05', 82, null, 12345678939, self::details('0026120100000099'), 'Autre compte'],
        ]);

        $this->assertSame('82', $this->importer->write($items[0], $this->context())->id);
        $this->assertSame(
            FinanceMovementNotesImporter::REASON_REFERENCE_NO_MATCH,
            $this->inspect($items[1])->reason,
            'the reference of another IBAN\'s movement, and 83 of the same day and amount, are not this line\'s'
        );
        $this->assertSame([[82, null, 'Ancien', 7]], $this->finance->applied);
    }

    /** A rounded number in the payer's own text does not hide the bank's whole reference after it. */
    public function testThePayersRoundedTextDoesNotHideTheBanksReference(): void
    {
        $this->finance->add(97, '2026-12-05', 8200, null, 'VIREMENT', bankReference: '0042');
        $item = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Communication', 'Détails', 'Commentaires'],
            [self::ACCOUNT, '2026-12-05', 82, 'REFERENCE BANQUE : 2,61201E+12',
                'COMMUNICATION : REFERENCE BANQUE : 2,61201E+12 REFERENCE BANQUE : 0042', 'Camp'],
        ])[0];

        $this->assertContains(FinanceMovementNotesImporter::TAG_BANK_REFERENCE, $this->inspect($item)->tags);
        $this->assertSame('97', $this->importer->write($item, $this->context())->id);
    }

    /**
     * The names the preview may show are the file's first, whatever exists:
     * a slice after categories were created names no others, so the run's
     * tags stay bounded.
     */
    public function testTheNamesShownStayTheSameFromOneSliceToTheNext(): void
    {
        $shown = FinanceMovementNotesImporter::MAX_SHOWN_CATEGORIES;
        $rows = [['Numéro de compte', 'Date', 'Montant', 'Catégorie']];
        for ($i = 0; $i <= $shown; $i++) {
            $this->finance->add(400 + $i, '2026-11-01', 100 + $i, null, '', null, null);
            $rows[] = [self::ACCOUNT, '2026-11-01', (100 + $i) / 100, 'Lot ' . $i];
        }
        $accepted = $this->accept($rows);
        $source = new ImportSource(null, null, [], $accepted->filePath);
        foreach (iterator_to_array($this->importer->items($source, 0)) as $position => $item) {
            if ($position < $shown) {
                $this->importer->write($item, $this->context());
            }
        }

        $next = iterator_to_array($this->importer->items($source, $shown));
        $tags = $this->inspect($next[$shown])->tags;
        $this->assertContains(FinanceMovementNotesImporter::TAG_NEW_CATEGORY_OTHER, $tags);
        $this->assertNotContains(FinanceMovementNotesImporter::TAG_NEW_CATEGORY . 'Lot ' . $shown, $tags);
    }

    /**
     * A reference no movement of the account carries never falls back to
     * the amount and the date: the movement found that way could be another.
     */
    public function testAnUnknownReferenceNeverFallsBackToTheAmountAndTheDate(): void
    {
        $this->finance->add(85, '2026-12-05', 8200, null, 'VIREMENT', bankReference: '2612050000001');
        $this->finance->add(86, '2026-12-06', 9900, null, 'VIREMENT');
        $items = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Détails', 'Commentaires', 'Communication'],
            [self::ACCOUNT, '2026-12-05', 82, self::details('2612050000009'), 'Camp'],
            [self::ACCOUNT, '2026-12-06', 99, 'PAIEMENT CARTE', 'Sans référence'],
        ]);

        $verdict = $this->inspect($items[0]);
        $this->assertSame(ItemVerdict::IGNORED, $verdict->outcome);
        $this->assertSame(FinanceMovementNotesImporter::REASON_REFERENCE_NO_MATCH, $verdict->reason);
        $this->assertSame('86', $this->importer->write($items[1], $this->context())->id, 'no reference: the other way');
        $this->assertSame([[86, null, 'Sans référence', 7]], $this->finance->applied);
    }

    /**
     * A marker the bank did not write — the payer's own, a bare label, one
     * followed by a word, digits a spreadsheet rounded — is reported, never
     * read as a reference and never matched the other way (#2038, #2073).
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function unreadableReferences(): iterable
    {
        yield 'the payer\'s own marker' => ['VIREMENT COMMUNICATION : REFERENCE BANQUE : 2612050000001', 'REFERENCE BANQUE : 2612050000001'];
        yield 'a bare label' => ['VIREMENT REFERENCE BANQUE : DATE VALEUR : 05/12/2026', ''];
        yield 'a label and a word' => ['VIREMENT REFERENCE BANQUE : CAMP', ''];
        yield 'rounded digits' => ['VIREMENT REFERENCE BANQUE : 2,61205E+12 DATE VALEUR : 05/12/2026', ''];
        yield 'digits glued to letters' => ['VIREMENT REFERENCE BANQUE : 2612050000001ABC', ''];
        yield 'a last marker without digits after the payer\'s' => [
            'COMMUNICATION : REFERENCE BANQUE : 2612050000001 REFERENCE BANQUE : CAMP',
            'REFERENCE BANQUE : 2612050000001',
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableReferences')]
    public function testAReferenceTheBankDidNotWriteWholeIsReportedNeverGuessed(string $details, string $communication): void
    {
        $this->finance->add(87, '2026-12-05', 8200, null, 'VIREMENT', bankReference: '2612050000001');
        $this->finance->add(88, '2026-12-05', 8200, null, 'VIREMENT', bankReference: '2');
        $item = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Communication', 'Détails', 'Commentaires'],
            [self::ACCOUNT, '2026-12-05', 82, $communication, $details, 'Camp'],
        ])[0];

        $verdict = $this->inspect($item);
        $this->assertSame(ItemVerdict::IGNORED, $verdict->outcome);
        $this->assertSame(FinanceMovementNotesImporter::REASON_REFERENCE_UNREADABLE, $verdict->reason);
    }

    public function testSeveralMovementsOfOneReferenceAreAmbiguous(): void
    {
        $this->finance = new FakeMovementNoteImport([self::ACCOUNT => [1, 2]], []);
        $this->importer = self::importer($this->finance);
        $this->finance->add(89, '2026-12-05', 8200, null, 'VIREMENT', bankReference: '2612050000001');
        $this->finance->add(90, '2025-01-05', 100, null, 'VIREMENT', accountId: 2, bankReference: '2612050000001');
        $item = $this->items([
            ['Numéro de compte', 'Date', 'Montant', 'Détails', 'Commentaires', 'Communication'],
            [self::ACCOUNT, '2026-12-05', 82, self::details('2612050000001'), 'Camp'],
        ])[0];

        $verdict = $this->inspect($item);
        $this->assertSame(ItemVerdict::AMBIGUOUS, $verdict->outcome);
        $this->assertSame(FinanceMovementNotesImporter::REASON_REFERENCE_SEVERAL, $verdict->reason);
    }

    /**
     * Two lines of one IBAN and reference are one movement twice, far apart
     * in the file and whatever their dates and amounts: neither is written.
     */
    public function testTwoLinesOfOneReferenceAreBothAmbiguous(): void
    {
        $this->finance->add(91, '2026-12-05', 8200, null, 'VIREMENT', bankReference: '2612050000001');
        $rows = [['Numéro de compte', 'Date', 'Montant', 'Détails', 'Commentaires', 'Communication']];
        $rows[] = [self::ACCOUNT, '2026-12-05', 82, self::details('2612050000001'), 'Lou'];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = [self::ACCOUNT, '2026-01-01', 1 + $i, 'PAIEMENT CARTE', 'autre'];
        }
        $rows[] = [self::ACCOUNT, '2025-06-30', 13, self::details('2612050000001'), 'Sacha'];
        $items = $this->items($rows);

        foreach ([$items[0], $items[31]] as $item) {
            $verdict = $this->inspect($item);
            $this->assertSame(ItemVerdict::AMBIGUOUS, $verdict->outcome);
            $this->assertSame(FinanceMovementNotesImporter::REASON_SAME_REFERENCE, $verdict->reason);
        }
    }

    /**
     * A line found by its reference and a line found by amount and date,
     * landing on one movement: both ambiguous, from whichever end the file
     * is read — and from a later slice that starts between them.
     */
    public function testALineByReferenceAndALineByAmountOnOneMovementAreBothAmbiguous(): void
    {
        $this->finance->add(92, '2026-12-04', 7200, null, 'VIREMENT', bankReference: '2612040000001');
        $rows = [
            ['Numéro de compte', 'Date', 'Montant', 'Détails', 'Commentaires', 'Communication'],
            [self::ACCOUNT, '2026-01-01', 1, self::details('2612040000001'), 'Par référence'],
            [self::ACCOUNT, '2026-12-06', 72, null, 'Par montant'],
        ];
        $items = $this->items($rows);

        foreach ($items as $item) {
            $this->assertSame(FinanceMovementNotesImporter::REASON_SHARED, $this->inspect($item)->reason);
        }

        $accepted = $this->accept($rows);
        $resumed = iterator_to_array($this->importer->items(new ImportSource(null, null, [], $accepted->filePath), 1));
        $this->assertSame(FinanceMovementNotesImporter::REASON_SHARED, $this->inspect($resumed[1])->reason);
        $this->assertSame([], $this->finance->applied);
    }

    /**
     * Issue #2222 §3 — a movement found once takes what the file fills,
     * whatever it had, a person's own choice included; an empty cell keeps
     * its field; what is already the file's is « déjà présent »; a later
     * export with other values replaces them again.
     */
    public function testWhatTheFileFillsReplacesWhatTheMovementHad(): void
    {
        $this->finance->add(93, '2026-12-01', 100, null, '', self::CHOCOLATS, 'saisi à la main', bankReference: '1');
        $this->finance->add(94, '2026-12-02', 100, null, '', self::CHOCOLATS, 'gardé', bankReference: '2');
        $this->finance->add(95, '2026-12-03', 100, null, '', self::CHOCOLATS, 'remplacé', bankReference: '3');
        $this->finance->add(96, '2026-12-04', 100, null, '', self::CHOCOLATS, 'inchangé', bankReference: '4');
        $header = ['Numéro de compte', 'Date', 'Montant', 'Détails', 'Catégorie', 'Commentaires', 'Communication'];
        $items = $this->items([
            $header,
            [self::ACCOUNT, '2026-12-01', 1, self::details('1'), 'Cotisations', 'du fichier'],
            [self::ACCOUNT, '2026-12-02', 1, self::details('2'), 'Cotisations', '   '],
            [self::ACCOUNT, '2026-12-03', 1, self::details('3'), ' ', 'du fichier'],
            [self::ACCOUNT, '2026-12-04', 1, self::details('4'), 'Chocolats', 'inchangé'],
        ]);

        $this->assertSame(
            [FinanceMovementNotesImporter::TAG_BANK_REFERENCE, FinanceMovementNotesImporter::TAG_CATEGORY, FinanceMovementNotesImporter::TAG_COMMENT],
            $this->inspect($items[0])->tags
        );
        $this->assertSame(ItemVerdict::PRESENT, $this->inspect($items[3])->outcome);
        foreach ([0, 1, 2] as $i) {
            $this->importer->write($items[$i], $this->context());
        }
        $this->assertSame([
            [93, self::COTISATIONS, 'du fichier', 7],
            [94, self::COTISATIONS, null, 7],
            [95, null, 'du fichier', 7],
        ], $this->finance->applied);
        $this->assertSame('gardé', $this->finance->movements[94]->comment);
        $this->assertSame(self::CHOCOLATS, $this->finance->movements[95]->categoryId);

        $again = $this->items([$header, [self::ACCOUNT, '2026-12-01', 1, self::details('1'), 'Chocolats', 'plus récent']]);
        $this->assertSame(ItemVerdict::IMPORT, $this->inspect($again[0])->outcome, 'a later export replaces again');

        $note = $this->importer->previewNotes(new AnalysisSummary(1, 1, 0, 0, [], [
            FinanceMovementNotesImporter::TAG_CATEGORY => 1,
            FinanceMovementNotesImporter::TAG_BANK_REFERENCE => 2,
        ], []));
        $this->assertStringContainsString('même choisie ou saisie à la main', $note[0]->text);
        $this->assertStringContainsString('2 lignes retrouvées par la référence bancaire', $note[1]->text);
    }

    /**
     * Several thousand lines, half found by reference and half by amount:
     * read and inspected in a time that fits the import's slices, and the
     * references the file names looked up once per account, not per line.
     */
    public function testSeveralThousandLinesStayWithinTheSlices(): void
    {
        $rows = [['Numéro de compte', 'Date', 'Montant', 'Détails', 'Catégorie', 'Commentaires', 'Communication']];
        for ($i = 0; $i < 3000; $i++) {
            $date = sprintf('2026-%02d-%02d', 1 + $i % 12, 1 + intdiv($i, 12) % 28);
            $reference = $i % 2 === 0 ? (string) (2600000000000 + $i) : null;
            $this->finance->add(1000 + $i, $date, 100 + $i, null, 'VIREMENT', bankReference: $reference);
            $rows[] = [self::ACCOUNT, $date, (100 + $i) / 100, $reference !== null ? self::details($reference) : 'PAIEMENT', 'Catégorie ' . $i % 70, 'n' . $i];
        }
        $items = $this->items($rows);

        $started = microtime(true);
        $imports = 0;
        foreach ($items as $item) {
            $imports += $this->inspect($item)->outcome === ItemVerdict::IMPORT ? 1 : 0;
        }
        $this->assertSame(3000, $imports);
        $this->assertLessThan(3000 / 2 + 2, $this->finance->referenceLookups);
        $this->assertLessThan(30.0, microtime(true) - $started);
    }

    private static function details(string $reference): string
    {
        return 'VIREMENT COMMUNICATION : +++100/0000/00101+++ REFERENCE BANQUE : ' . $reference . ' DATE VALEUR : 05/12/2026';
    }

    public function testItemsResumeAtAGivenPosition(): void
    {
        $accepted = $this->accept(FinanceExportWorkbook::export());
        $items = iterator_to_array($this->importer->items(
            new ImportSource(null, null, [], $accepted->filePath),
            2
        ));

        $this->assertSame([2, 3], array_keys($items));
    }

    /**
     * @param list<list<mixed>> $rows
     */
    private function accept(array $rows): AcceptedSource
    {
        $upload = FinanceExportWorkbook::write($rows, $this->workspace . '/upload-' . bin2hex(random_bytes(3)));

        return $this->importer->acceptSource([FormSourceImporter::FILE_FIELD => [
            'name' => 'finances.xlsx',
            'tmp_name' => $upload,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($upload),
        ]], $this->workspace, 7);
    }

    /**
     * @param list<list<mixed>> $rows
     * @return list<SourceItem>
     */
    private function items(array $rows): array
    {
        $accepted = $this->accept($rows);

        return array_values(iterator_to_array(
            $this->importer->items(new ImportSource(null, null, [], $accepted->filePath), 0)
        ));
    }

    private function inspect(SourceItem $item): ItemVerdict
    {
        return $this->importer->inspect($item, $this->context());
    }

    private function context(): ImportContext
    {
        return new ImportContext(
            1,
            'finance-notes:test',
            FinanceMovementNotesImporter::FORMAT,
            7,
            new ImportSource(null, null),
            static fn (): ?int => null,
            true
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function assertRefused(array $fields, string $why): void
    {
        try {
            $this->importer->acceptSource($fields, $this->workspace, 7);
            $this->fail('The source was accepted.');
        } catch (SourceRejectedException $e) {
            $this->assertStringContainsString($why, $e->getMessage());
        }
    }
}
