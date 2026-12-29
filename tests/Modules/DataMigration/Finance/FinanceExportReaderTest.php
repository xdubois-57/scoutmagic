<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Finance;

use Modules\DataMigration\Finance\FinanceExportReader;
use Modules\DataMigration\Importer\SourceRejectedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Excel file a former site exports from its finance page, read into one
 * JSON line per movement (issue #2074) — refused whole when its columns are
 * not there, a line marked unreadable when its date or amount cannot be
 * read for certain, never guessed.
 */
final class FinanceExportReaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/dm_fin_' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testTheFormerSiteExportBecomesOneLinePerMovement(): void
    {
        $lines = $this->convert(FinanceExportWorkbook::export());

        $this->assertCount(4, $lines);
        $this->assertSame([
            'row' => 2,
            'sequence' => '0',
            'account' => 'BE10000000000101',
            'date' => '2026-12-08',
            'cents' => -431,
            'counterparty' => '',
            'communication' => '',
            'category' => '',
            'comment' => 'Mouvement non finalisé, il est encore susceptible de changer lors de la prochaine exportation.',
            'details' => 'PAIEMENT CARTE',
            'unreadable' => null,
        ], $lines[0]);
        $this->assertSame('2026-01393', $lines[1]['sequence']);
        $this->assertSame('2026-12-05', $lines[1]['date']);
        $this->assertSame(8200, $lines[1]['cents']);
        $this->assertSame('BE20000000000202', $lines[1]['counterparty']);
        $this->assertSame('+++100/0000/00101+++', $lines[1]['communication']);
        $this->assertSame('Cotisations', $lines[1]['category']);
        $this->assertSame('Cotisations Alix Exemple', $lines[1]['comment']);
        $this->assertSame(-120, $lines[2]['cents'], 'an amount written as text with a comma');
        $this->assertSame('2026-12-04', $lines[2]['date'], 'a date written as text j/m/aa');
        $this->assertSame('', $lines[2]['comment']);
    }

    /**
     * Issue #2159 — a communication the spreadsheet holds as a number comes
     * back as its digits: never « 1.03195123456E+11 », and no zero the
     * number dropped is guessed back. A communication written as text, rounded or not, is
     * kept exactly as written: digits that are gone are never invented.
     */
    public function testANumericCommunicationCellIsReadAsItsDigits(): void
    {
        $rows = FinanceExportWorkbook::export();
        $rows[2][6] = 103195123456;        // twelve digits stored as a number
        $rows[3][6] = 12345678939;         // « 012345678939 » without its zero
        $rows[4][6] = '1,03195E+11';       // already rounded, as text
        $rows[] = ['2026-01389', 46360, FinanceExportWorkbook::ACCOUNT, 5, null, 'X', 12345678901, 'VIREMENT',
            '2026-2027', 'Cotisations', 'x'];

        $lines = $this->convert($rows);

        $this->assertSame('103195123456', $lines[1]['communication']);
        $this->assertSame('12345678939', $lines[2]['communication'], 'no zero guessed back');
        $this->assertSame('1,03195E+11', $lines[3]['communication']);
        $this->assertSame('12345678901', $lines[4]['communication']);
    }

    /**
     * The example the format document points exporters at
     * (docs/formats/data-migration/finance-movement-notes.md § 6) is this
     * test's workbook, written by FinanceExportWorkbook::write(): it reads
     * the same.
     */
    public function testTheCommittedExampleReadsLikeTheTestWorkbook(): void
    {
        $fixture = dirname(__DIR__, 3) . '/fixtures/data-migration/finance-movement-notes/exemple.xlsx';
        $jsonl = $this->directory . '/fixture.jsonl';
        (new FinanceExportReader())->convert($fixture, $jsonl);

        $this->assertSame(
            json_encode($this->convert(FinanceExportWorkbook::export())),
            json_encode(array_map(
                static fn (string $line): array => (array) json_decode($line, true),
                array_values(array_filter(explode("\n", (string) file_get_contents($jsonl))))
            ))
        );
    }

    public function testColumnsAreFoundByTheirHeaderWhateverTheirOrderAndAccents(): void
    {
        $lines = $this->convert([
            ['COMMENTAIRES', 'montant', 'Numero de compte', 'Date', 'Autre colonne'],
            ['Souper', '12,50', 'BE10 0000 0000 0101', '2026-11-30', 'ignorée'],
        ]);

        $this->assertSame('BE10000000000101', $lines[0]['account']);
        $this->assertSame(1250, $lines[0]['cents']);
        $this->assertSame('Souper', $lines[0]['comment']);
        $this->assertSame('', $lines[0]['category']);
        $this->assertSame('', $lines[0]['details'], 'no « Détails » column: nothing, and nothing refused');
    }

    /**
     * Issue #2222 — « Détails », optional, found by its header with or
     * without its accent, read as the text it is: the bank reference inside
     * keeps every digit, its leading zeros included. The reading of the
     * reference itself is the finance module's (BnpBankReference).
     */
    public function testTheDetailsColumnIsReadAsTextWithEveryDigit(): void
    {
        $details = 'VIREMENT COMMUNICATION : CAMP REFERENCE BANQUE : 0026120100000042 DATE VALEUR : 05/12/2026';
        $lines = $this->convert([
            ['Numéro de compte', 'Date', 'Montant', 'DETAILS', 'Commentaires', 'Communication'],
            ['BE10000000000101', '2026-12-05', 82, '  ' . $details . ' ', 'Camp'],
            ['BE10000000000101', '2026-12-06', 82, 123456789012, 'Camp'],
        ]);

        $this->assertSame($details, $lines[0]['details']);
        $this->assertSame('', $lines[1]['details'], 'a number is no bank text: no reference is read from it');
    }

    /**
     * @return iterable<string, array{0: list<list<mixed>>, 1: string}>
     */
    public static function refusedFiles(): iterable
    {
        yield 'no account column' => [
            [['Date', 'Montant', 'Commentaires'], ['2026-11-30', 5, 'x']],
            'Il y manque « Numéro de compte »',
        ];
        yield 'nothing to take' => [
            [['Numéro de compte', 'Date', 'Montant'], ['BE10000000000101', '2026-11-30', 5]],
            'ni colonne « Catégorie » ni colonne « Commentaires »',
        ];
        yield 'a column twice' => [
            [['Numéro de compte', 'Date', 'Montant', 'Commentaire', 'Commentaires'], ['BE1', '2026-11-30', 5, 'a', 'b']],
            'La colonne « Commentaires » apparaît deux fois',
        ];
        yield 'details without the payer\'s communication' => [
            [['Numéro de compte', 'Date', 'Montant', 'Détails', 'Commentaires'], ['BE1', '2026-11-30', 5, 'REFERENCE BANQUE : 1', 'x']],
            'une colonne « Détails » mais pas de colonne « Communication »',
        ];
        yield 'headers only' => [
            [['Numéro de compte', 'Date', 'Montant', 'Catégorie']],
            'aucune ligne sous la ligne des intitulés',
        ];
    }

    /**
     * @param list<list<mixed>> $rows
     */
    #[DataProvider('refusedFiles')]
    public function testAFileWithoutWhatTheImportNeedsIsRefusedWhole(array $rows, string $why): void
    {
        $this->expectException(SourceRejectedException::class);
        $this->expectExceptionMessage($why);

        $this->convert($rows);
    }

    /**
     * One cell far down a small file must not make the reader build the
     * whole rectangle up to it: the file is refused for its length, and a
     * cell far to the right is simply not read.
     */
    public function testAFarAwayCellIsBoundedWhileReading(): void
    {
        $rows = [['Numéro de compte', 'Date', 'Montant', 'Commentaires'], ['BE10000000000101', '2026-11-30', 5, 'x']];
        $path = FinanceExportWorkbook::write($rows, $this->directory . '/loin.xlsx');
        $spreadsheet = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
        $spreadsheet->getActiveSheet()->setCellValue('XFD2', 'à droite');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);
        (new FinanceExportReader())->convert($path, $this->directory . '/loin.jsonl');
        $this->assertStringContainsString('"comment":"x"', (string) file_get_contents($this->directory . '/loin.jsonl'));

        $spreadsheet->getActiveSheet()->setCellValue('A' . (FinanceExportReader::MAX_SHEET_ROWS + 1), 'trop bas');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);
        $this->expectException(SourceRejectedException::class);
        $this->expectExceptionMessage('vides comprises');
        (new FinanceExportReader())->convert($path, $this->directory . '/loin.jsonl');
    }

    /**
     * One cell at the very edge of what is read, far down and far right,
     * must not make the reader build every coordinate up to it: only the
     * cells the file holds are visited.
     */
    public function testACellAtTheEdgeOfTheBoundsCostsOnlyItself(): void
    {
        $rows = [['Numéro de compte', 'Date', 'Montant', 'Commentaires'], ['BE10000000000101', '2026-11-30', 5, 'x']];
        $path = FinanceExportWorkbook::write($rows, $this->directory . '/bord.xlsx');
        $spreadsheet = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
        $edge = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(FinanceExportReader::MAX_COLUMNS);
        $spreadsheet->getActiveSheet()->setCellValue($edge . FinanceExportReader::MAX_SHEET_ROWS, 'au bord');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $count = (new FinanceExportReader())->convert($path, $this->directory . '/bord.jsonl');

        $this->assertSame(2, $count, 'the far cell makes a line of its own, which the import will find unreadable');
        $peak = memory_get_peak_usage() - $before;
        $this->assertLessThan(16 * 1024 * 1024, $peak, 'no rectangle was built (it took 54 MB)');
    }

    /**
     * The movement limit counts movements, not the row a cell sits on:
     * blank separator rows past row 20 000 refuse nothing, and a far cell
     * on another tab is not read at all.
     */
    public function testBlankRowsAndOtherTabsDoNotCountAgainstTheLimit(): void
    {
        $rows = [['Numéro de compte', 'Date', 'Montant', 'Commentaires'], ['BE10000000000101', '2026-11-30', 5, 'x']];
        $path = FinanceExportWorkbook::write($rows, $this->directory . '/espaces.xlsx');
        $spreadsheet = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
        $far = FinanceExportReader::MAX_ROWS + 10;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['BE10000000000101', '2026-12-01', 7, 'y'], null, 'A' . $far);
        $spreadsheet->createSheet()->setTitle('Référence')->setCellValue('A' . (2 * FinanceExportReader::MAX_SHEET_ROWS), 'loin');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);

        $count = (new FinanceExportReader())->convert($path, $this->directory . '/espaces.jsonl');

        $this->assertSame(2, $count);
        $this->assertStringContainsString('"row":' . $far, (string) file_get_contents($this->directory . '/espaces.jsonl'));
    }

    public function testAFileThatIsNotAWorkbookIsRefused(): void
    {
        $path = $this->directory . '/faux.xlsx';
        file_put_contents($path, "Séquence;Date;Montant\n");

        $this->expectException(SourceRejectedException::class);
        $this->expectExceptionMessage('n\'a pas pu être lu comme un classeur Excel');

        (new FinanceExportReader())->convert($path, $this->directory . '/lines.jsonl');
    }

    public function testALineWhoseDateOrAmountCannotBeReadIsMarkedNotGuessed(): void
    {
        $lines = $this->convert([
            ['Numéro de compte', 'Date', 'Montant', 'Commentaires'],
            ['BE10000000000101', '31/02/26', 5, 'jour inexistant'],
            ['BE10000000000101', '2026-11-30', '1,234.5', 'montant à deux lectures'],
            ['', '2026-11-30', 5, 'sans compte'],
            ['BE10000000000101', '2026-11-30', 5, str_repeat('x', 5001)],
        ]);

        $this->assertSame('Date illisible', $lines[0]['unreadable']);
        $this->assertSame('Montant illisible', $lines[1]['unreadable']);
        $this->assertSame('Numéro de compte absent', $lines[2]['unreadable']);
        $this->assertSame('Commentaire trop long (plus de 5 000 caractères)', $lines[3]['unreadable']);
    }

    /**
     * @return iterable<string, array{0: mixed, 1: ?string}>
     */
    public static function dates(): iterable
    {
        yield 'Excel date' => [46364, '2026-12-08'];
        yield 'j/m/aa' => ['8/12/26', '2026-12-08'];
        yield 'jj/mm/aaaa' => ['08/12/2026', '2026-12-08'];
        yield 'ISO' => ['2026-12-08', '2026-12-08'];
        yield 'no such day' => ['30/02/2026', null];
        yield 'month first' => ['12/31/2026', null];
        yield 'with a time' => [46364.5, null];
        yield 'words' => ['hier', null];
    }

    #[DataProvider('dates')]
    public function testDates(mixed $value, ?string $expected): void
    {
        $this->assertSame($expected, FinanceExportReader::date($value));
    }

    /**
     * @return iterable<string, array{0: mixed, 1: ?int}>
     */
    public static function amounts(): iterable
    {
        yield 'Excel integer' => [82, 8200];
        yield 'Excel decimal' => [-4.31, -431];
        yield 'Belgian text' => ['-4,31', -431];
        yield 'thousands' => ['1.234,50', 123450];
        yield 'decimal point' => ['19.50', 1950];
        yield 'unicode minus and euro' => ["\u{2212}12,00 €", -1200];
        yield 'three decimals' => ['1,234', null];
        yield 'two readings' => ['1,234.50', null];
        yield 'fraction of a cent' => [1.005, null];
        yield 'words' => ['douze', null];
    }

    #[DataProvider('amounts')]
    public function testAmounts(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, FinanceExportReader::cents($value));
    }

    /**
     * @param list<list<mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function convert(array $rows): array
    {
        $xlsx = FinanceExportWorkbook::write($rows, $this->directory . '/export.xlsx');
        $jsonl = $this->directory . '/lines.jsonl';
        (new FinanceExportReader())->convert($xlsx, $jsonl);

        return array_map(
            static fn (string $line): array => (array) json_decode($line, true),
            array_values(array_filter(explode("\n", (string) file_get_contents($jsonl))))
        );
    }
}
