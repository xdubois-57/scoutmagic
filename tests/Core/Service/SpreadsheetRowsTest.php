<?php

declare(strict_types=1);

namespace Tests\Core\Service;

use Core\Service\SpreadsheetRows;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SpreadsheetRowsTest extends TestCase
{
    /** @return iterable<string, array{int|float, string}> */
    public static function unformattedNumbers(): iterable
    {
        yield 'a whole number' => [456789, '456789'];
        yield 'a stored float' => [80.1, '80,1'];
        yield 'zero' => [0, '0'];
        yield 'below one' => [0.05, '0,05'];
        yield 'negative' => [-12.5, '-12,5'];
        yield 'beyond fifteen digits' => [1.23456789012345E+20, '123456789012345000000'];
        yield 'very small' => [-0.0000005, '-0,0000005'];
    }

    #[DataProvider('unformattedNumbers')]
    public function testANumberWithNoFormatIsWrittenAsFrenchExcelShowsIt(int|float $number, string $expected): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->setCellValueExplicit('A1', $number, DataType::TYPE_NUMERIC);

        $this->assertSame([[$expected]], SpreadsheetRows::asDisplayed($spreadsheet->getActiveSheet()));
    }

    /** A corrupted file can hold « 1e999 »: it is left as read, never turned into « 0 ». */
    public function testANumberWithNoDigitsToWriteKeepsItsDisplayedText(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValueExplicit('A1', INF, DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit('B1', -INF, DataType::TYPE_NUMERIC);

        $this->assertSame(
            $sheet->toArray(null, true, true, false),
            SpreadsheetRows::asDisplayed($sheet)
        );
    }

    /** A text and a formatted number keep what the file displays; a formula is computed first. */
    public function testEveryOtherCellKeepsItsDisplayedText(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValueExplicit('A1', '80.10', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('B1', 0.21, DataType::TYPE_NUMERIC);
        $sheet->getStyle('B1')->getNumberFormat()->setFormatCode('0%');
        $sheet->setCellValueExplicit('C1', 80.1, DataType::TYPE_NUMERIC);
        $sheet->setCellValue('D1', '=C1*3');
        // E1 is left empty: a gap inside a row.
        $sheet->setCellValueExplicit('F1', 'fin', DataType::TYPE_STRING);

        $this->assertSame(
            [['80.10', '21%', '80,1', '240,3', null, 'fin']],
            SpreadsheetRows::asDisplayed($sheet)
        );
    }
}
