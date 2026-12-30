<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Modules\Finance\Repository\MemberLookupRepository;
use Modules\Finance\Service\CampaignImportException;
use Modules\Finance\Service\CampaignImportService;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class CampaignImportServiceTest extends TestCase
{
    private \PDO $pdo;
    private CampaignImportService $service;
    /** @var array<string, int> desk id => members.id */
    private array $memberIds = [];
    /** @var string[] absolute paths to clean up */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->service = new CampaignImportService(new MemberLookupRepository($this->pdo));

        foreach (['D-100', 'D-200', 'D-300'] as $deskId) {
            $stmt = $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
            $stmt->execute([$deskId]);
            $this->memberIds[$deskId] = (int) $this->pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    // ── the happy path ──────────────────────────────────────────────────

    public function testItReadsAnExportWithAnAmountColumnAdded(): void
    {
        $result = $this->service->read($this->spreadsheet(
            ['ID interne', 'Nom', 'Prénom', 'Section', 'Montant'],
            [
                [$this->memberIds['D-100'], 'Vandenbrande', 'Lucie', 'Baladins 1', '45,00'],
                [$this->memberIds['D-200'], 'Vandenbrande', 'Antoine', 'Louveteaux 2', '45,00'],
                [$this->memberIds['D-300'], 'Roskam', 'Timéo', 'Baladins 2', '38,25'],
            ]
        ));

        $this->assertSame(3, $result->count());
        $this->assertSame(12825, $result->totalCents());
        $this->assertSame($this->memberIds['D-100'], $result->rows[0]['member_id']);
        $this->assertSame(4500, $result->rows[0]['amount_cents']);
    }

    /**
     * Everything that is not the identifier or the amount is kept, and
     * becomes a merge variable of the reminder.
     */
    public function testTheOtherColumnsAreKeptAsMergeData(): void
    {
        $result = $this->service->read($this->spreadsheet(
            ['ID interne', 'Nom', 'Section', 'Montant'],
            [[$this->memberIds['D-100'], 'Vandenbrande', 'Baladins 1', '45,00']]
        ));

        $this->assertSame(['Nom', 'Section'], array_values(array_diff($result->mergeColumns, ['ID interne'])));
        $this->assertSame('Vandenbrande', $result->rows[0]['merge_data']['Nom']);
        $this->assertArrayNotHasKey('Montant', $result->rows[0]['merge_data']);
    }

    public function testAnEmptyLineIsSkippedRatherThanRefused(): void
    {
        $result = $this->service->read($this->spreadsheet(
            ['ID interne', 'Montant'],
            [
                [$this->memberIds['D-100'], '45,00'],
                ['', ''],
                [$this->memberIds['D-200'], '45,00'],
            ]
        ));

        $this->assertSame(2, $result->count());
    }

    /**
     * A treasurer who trimmed the export down to the columns they thought
     * they needed still has an exact key to work from. This is a lookup,
     * not a guess.
     */
    public function testTheDeskIdentifierIsAcceptedWhenTheInternalOneIsGone(): void
    {
        $result = $this->service->read($this->spreadsheet(
            ['Identifiant Desk', 'Montant'],
            [['D-200', '45,00']]
        ));

        $this->assertSame($this->memberIds['D-200'], $result->rows[0]['member_id']);
    }

    /**
     * A member re-created in Desk and later merged back resolves to the
     * identity they were merged into — otherwise a treasurer working from
     * an older export would be told the line designates nobody.
     */
    public function testAMergedIdentityResolvesToTheOneItWasMergedInto(): void
    {
        $this->pdo->exec("INSERT INTO members (desk_id, merged_into_member_id) VALUES ('D-999', {$this->memberIds['D-100']})");
        $abandonedId = (int) $this->pdo->lastInsertId();

        $result = $this->service->read($this->spreadsheet(
            ['ID interne', 'Montant'],
            [[$abandonedId, '45,00']]
        ));

        $this->assertSame($this->memberIds['D-100'], $result->rows[0]['member_id']);
    }

    /**
     * Issue #2228: a free column becomes a variable of the reminder, so an
     * unformatted number arrives as French Excel shows it. The identifier
     * and the amount are read exactly as before.
     */
    public function testAFreeColumnNumberArrivesAsExcelShowsIt(): void
    {
        // Excel stores all seventeen digits of a float (« 80.099999999999994 »);
        // PHP writes the short form unless told otherwise, which would hide the defect.
        $precision = ini_set('serialize_precision', '17');
        $written = ini_set('precision', '17');
        $path = $this->spreadsheet(
            ['ID interne', 'Solde', 'Montant'],
            [[$this->memberIds['D-100'], 80.1, 80.1]]
        );
        ini_set('serialize_precision', (string) $precision);
        ini_set('precision', (string) $written);

        $result = $this->service->read($path);

        $this->assertSame($this->memberIds['D-100'], $result->rows[0]['member_id']);
        $this->assertSame(8010, $result->rows[0]['amount_cents']);
        $this->assertSame('80,1', $result->rows[0]['merge_data']['Solde']);
        $this->assertSame(
            (string) $this->memberIds['D-100'],
            $result->rows[0]['merge_data']['ID interne']
        );
    }

    // ── the refusals ────────────────────────────────────────────────────

    /**
     * The design decision this whole class exists to enforce: no
     * approximate matching on a name. A file with no identifier column is
     * refused, and the refusal says on the spot what to do — sending
     * somebody to a help page without explaining anything is a refusal
     * done badly.
     */
    public function testAFileWithoutAnIdentifierColumnIsRefusedWithAnExplanation(): void
    {
        try {
            $this->service->read($this->spreadsheet(
                ['Nom', 'Prénom', 'Montant'],
                [['Vandenbrande', 'Lucie', '45,00']]
            ));
            $this->fail('A file with no identifier column must be refused.');
        } catch (CampaignImportException $e) {
            $this->assertStringContainsString('ID interne', $e->getMessage());
            $this->assertStringContainsString('export des membres', $e->getMessage());
        }
    }

    public function testAFileWithoutAnAmountColumnIsRefused(): void
    {
        $this->expectException(CampaignImportException::class);
        $this->expectExceptionMessageMatches('/Montant/');

        $this->service->read($this->spreadsheet(['ID interne', 'Nom'], [[1, 'Vandenbrande']]));
    }

    public function testOneUnknownIdentifierRefusesTheWholeFileAndNamesEveryBadLine(): void
    {
        try {
            $this->service->read($this->spreadsheet(
                ['ID interne', 'Nom', 'Montant'],
                [
                    [$this->memberIds['D-100'], 'Vandenbrande', '45,00'],
                    ['4821', 'Inconnu', '45,00'],
                    ['', 'Sans identifiant', '45,00'],
                ]
            ));
            $this->fail('An unknown identifier must refuse the whole file.');
        } catch (CampaignImportException $e) {
            $this->assertCount(2, $e->lines);
            $this->assertSame(3, $e->lines[0]['line']);
            $this->assertStringContainsString('inconnu', $e->lines[0]['problem']);
            $this->assertSame(4, $e->lines[1]['line']);
            $this->assertStringContainsString('vide', $e->lines[1]['problem']);
            // What the line actually says, so the treasurer recognises it
            // without going back to the file.
            $this->assertStringContainsString('Inconnu', $e->lines[0]['content']);
        }
    }

    public function testAnUnreadableAmountRefusesTheFile(): void
    {
        try {
            $this->service->read($this->spreadsheet(
                ['ID interne', 'Montant'],
                [[$this->memberIds['D-100'], 'à définir']]
            ));
            $this->fail('An unreadable amount must refuse the file.');
        } catch (CampaignImportException $e) {
            $this->assertStringContainsString('« à définir » n\'est pas lisible', $e->lines[0]['problem']);
        }
    }

    public function testAZeroAmountRefusesTheFile(): void
    {
        try {
            $this->service->read($this->spreadsheet(
                ['ID interne', 'Montant'],
                [[$this->memberIds['D-100'], '0']]
            ));
            $this->fail('A zero amount must refuse the file.');
        } catch (CampaignImportException $e) {
            $this->assertStringContainsString('supérieur à zéro', $e->lines[0]['problem']);
        }
    }

    /**
     * One receivable per member: the same member twice in one campaign
     * would mint two communications for one person and make the second
     * payment ambiguous.
     */
    public function testTheSameMemberTwiceRefusesTheFile(): void
    {
        try {
            $this->service->read($this->spreadsheet(
                ['ID interne', 'Montant'],
                [
                    [$this->memberIds['D-100'], '45,00'],
                    [$this->memberIds['D-100'], '38,25'],
                ]
            ));
            $this->fail('A duplicate member must refuse the file.');
        } catch (CampaignImportException $e) {
            $this->assertStringContainsString('apparaît déjà à la ligne 2', $e->lines[0]['problem']);
        }
    }

    public function testTwoColumnsWithTheSameHeaderRefuseTheFile(): void
    {
        $this->expectException(CampaignImportException::class);
        $this->expectExceptionMessageMatches('/même en-tête/');

        $this->service->read($this->spreadsheet(['ID interne', 'Montant', 'montant'], [[1, '45,00', '45,00']]));
    }

    public function testAFileWithNoDataRowIsRefused(): void
    {
        $this->expectException(CampaignImportException::class);
        $this->expectExceptionMessageMatches('/aucune ligne/');

        $this->service->read($this->spreadsheet(['ID interne', 'Montant'], []));
    }

    public function testSomethingThatIsNotASpreadsheetIsRefused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'campaign_') ?: '';
        $this->tempFiles[] = $path;
        file_put_contents($path, 'nom;montant');

        $this->expectException(CampaignImportException::class);
        $this->expectExceptionMessageMatches('/Excel/');

        $this->service->read($path);
    }

    // ── numeric cells and text cells (issue #1472) ─────────────────────

    /**
     * The bug: a cell the workbook holds as the number 31,875 was read
     * through its display, and the thousands rule made 31 875,00 € of it.
     * A number is read as a number, rounded half up to the cent — and
     * 31.875 * 100 sits exactly on the half, so this is the case a
     * float rounding gets wrong.
     */
    public function testANumericCellIsReadAsItsValueRoundedToTheCent(): void
    {
        $result = $this->service->read($this->workbook(function (Worksheet $sheet): void {
            $sheet->setCellValue('A1', 'ID interne');
            $sheet->setCellValue('B1', 'Montant');
            $sheet->setCellValue('A2', $this->memberIds['D-100']);
            $sheet->setCellValueExplicit('B2', 31.875, DataType::TYPE_NUMERIC);
            // Displayed with three decimals, the shape that went through
            // the thousands rule before.
            $sheet->getStyle('B2')->getNumberFormat()->setFormatCode('#,##0.000');
            $sheet->setCellValue('A3', $this->memberIds['D-200']);
            $sheet->setCellValueExplicit('B3', 45.0, DataType::TYPE_NUMERIC);
            $sheet->getStyle('B3')->getNumberFormat()->setFormatCode('0.000');
            $sheet->setCellValue('A4', $this->memberIds['D-300']);
            $sheet->setCellValueExplicit('B4', 37.125, DataType::TYPE_NUMERIC);
        }));

        $this->assertSame(3188, $result->rows[0]['amount_cents']);
        $this->assertSame(4500, $result->rows[1]['amount_cents']);
        $this->assertSame(3713, $result->rows[2]['amount_cents']);
    }

    /**
     * A number displayed with a thousands separator is the number, too:
     * fifteen hundred stored and shown « 1,500 » is 1 500,00 €.
     */
    public function testANumericThousandIsReadAsItsValue(): void
    {
        $result = $this->service->read($this->workbook(function (Worksheet $sheet): void {
            $sheet->setCellValue('A1', 'ID interne');
            $sheet->setCellValue('B1', 'Montant');
            $sheet->setCellValue('A2', $this->memberIds['D-100']);
            $sheet->setCellValueExplicit('B2', 1500, DataType::TYPE_NUMERIC);
            $sheet->getStyle('B2')->getNumberFormat()->setFormatCode('#,##0');
        }));

        $this->assertSame(150000, $result->rows[0]['amount_cents']);
    }

    /** The ceiling refuses the line and names it, whether the cell holds a text or a number. */
    public function testAnAmountAboveTheCeilingIsRefusedWithItsLineNumber(): void
    {
        try {
            $this->service->read($this->workbook(function (Worksheet $sheet): void {
                $sheet->setCellValue('A1', 'ID interne');
                $sheet->setCellValue('B1', 'Montant');
                $sheet->setCellValue('A2', $this->memberIds['D-100']);
                $sheet->setCellValueExplicit('B2', '45,00', DataType::TYPE_STRING);
                $sheet->setCellValue('A3', $this->memberIds['D-200']);
                $sheet->setCellValueExplicit('B3', '31 875', DataType::TYPE_STRING);
                $sheet->setCellValue('A4', $this->memberIds['D-300']);
                $sheet->setCellValueExplicit('B4', 5000.01, DataType::TYPE_NUMERIC);
            }));
            $this->fail('An amount above the ceiling must refuse the file.');
        } catch (CampaignImportException $e) {
            $this->assertCount(2, $e->lines);
            $this->assertSame(3, $e->lines[0]['line']);
            $this->assertStringContainsString('31 875,00 €', $e->lines[0]['problem']);
            $this->assertStringContainsString('plafond de 5 000,00 €', $e->lines[0]['problem']);
            $this->assertSame(4, $e->lines[1]['line']);
            $this->assertSame(3, $e->rowsRead);
        }
    }

    public function testAnAmountExactlyAtTheCeilingIsAccepted(): void
    {
        $result = $this->service->read($this->spreadsheet(
            ['ID interne', 'Montant'],
            [[$this->memberIds['D-100'], '5 000,00']]
        ));

        $this->assertSame(CampaignImportService::MAX_AMOUNT_CENTS, $result->rows[0]['amount_cents']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cellProvider')]
    public function testACellIsReadByWhatItStores(mixed $raw, string $formatted, ?int $expected): void
    {
        $this->assertSame($expected, CampaignImportService::cellAmountCents($raw, $formatted));
    }

    /**
     * @return array<string, array{mixed, string, ?int}>
     */
    public static function cellProvider(): array
    {
        return [
            'on the half' => [31.875, '31,875', 3188],
            'a half a float misses' => [1.005, '1,005', 101],
            'below the half' => [31.874, '31,874', 3187],
            'a formula result off by a float' => [31.874999999999996, '31,875', 3188],
            'a sum of floats' => [0.1 + 0.2, '0,3', 30],
            'an integer' => [45, '45', 4500],
            'negative' => [-5.0, '-5', -500],
            'a tiny number' => [0.0001, '0,0001', 0],
            'infinity' => [INF, '', null],
            'absurdly large' => [1.0E20, '1E+20', null],
            'a boolean' => [true, 'VRAI', null],
            'a text read two ways' => ['1.500', '1.500', null],
            'a text amount' => ['1 500,00', '1 500,00', 150000],
            'empty' => [null, '', null],
        ];
    }

    // ── numbers and texts in one file (#2152) ───────────────────────────

    public function testAFileMixingNumbersAndTextsReadsEachForWhatItIs(): void
    {
        $result = $this->service->read($this->amounts([
            'D-100' => [2.45, DataType::TYPE_NUMERIC],
            'D-200' => ['1 234,50 €', DataType::TYPE_STRING],
            'D-300' => [31.875, DataType::TYPE_NUMERIC],
        ]));

        $this->assertSame([245, 123450, 3188], array_column($result->rows, 'amount_cents'));
    }

    public function testTextsThatAreNotOneAmountAreRefusedByLineWithTheirContent(): void
    {
        try {
            $this->service->read($this->amounts([
                'D-100' => [45, DataType::TYPE_NUMERIC],
                'D-200' => ['45 (payé 20)', DataType::TYPE_STRING],
                'D-300' => ['2.450', DataType::TYPE_STRING],
            ]));
            $this->fail('A text that is not one amount must refuse the file.');
        } catch (CampaignImportException $e) {
            $this->assertSame([3, 4], array_column($e->lines, 'line'));
            $this->assertSame([
                'Le montant « 45 (payé 20) » n\'est pas lisible : écrivez-le comme 1234,56.',
                'Le montant « 2.450 » peut se lire de deux façons : écrivez 2450 ou 2,45.',
            ], array_column($e->lines, 'problem'));
        }
    }

    /** @param array<string, array{int|float|string, string}> $cells by desk id: a value and its cell type */
    private function amounts(array $cells): string
    {
        return $this->workbook(function (Worksheet $sheet) use ($cells): void {
            $sheet->setCellValue('A1', 'ID interne');
            $sheet->setCellValue('B1', 'Montant');
            $line = 2;
            foreach ($cells as $deskId => [$value, $type]) {
                $sheet->setCellValue('A' . $line, $this->memberIds[$deskId]);
                $sheet->setCellValueExplicit('B' . $line, $value, $type);
                $line++;
            }
        });
    }

    // ── helper ──────────────────────────────────────────────────────────

    /**
     * A workbook built cell by cell, for what {@see spreadsheet()} cannot
     * say: a cell's stored type and its display format.
     *
     * @param callable(Worksheet): void $fill
     */
    private function workbook(callable $fill): string
    {
        $spreadsheet = new Spreadsheet();
        $fill($spreadsheet->getActiveSheet());

        $path = (tempnam(sys_get_temp_dir(), 'campaign_') ?: '') . '.xlsx';
        $this->tempFiles[] = $path;
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    /**
     * @param string[] $headers
     * @param array<int, array<int, string|int>> $rows
     */
    private function spreadsheet(array $headers, array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($headers as $index => $header) {
            $sheet->setCellValue([$index + 1, 1], $header);
        }
        foreach ($rows as $rowIndex => $cells) {
            foreach ($cells as $cellIndex => $value) {
                $sheet->setCellValue([$cellIndex + 1, $rowIndex + 2], $value);
            }
        }

        $path = (tempnam(sys_get_temp_dir(), 'campaign_') ?: '') . '.xlsx';
        $this->tempFiles[] = $path;
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }
}
