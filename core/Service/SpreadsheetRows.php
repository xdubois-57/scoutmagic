<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Service;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The one reading of an uploaded sheet whose cells end up as words in an
 * e-mail: a mail-merge list and a payment campaign's free columns.
 */
final class SpreadsheetRows
{
    /**
     * Every row of the sheet, each cell as the spreadsheet displays it: a
     * "Tiers" cell shown as 456789 arrives as the string "456789", a date
     * cell as its displayed text.
     *
     * @return array<int, array<int, mixed>> rows and columns counted from 0
     */
    public static function asDisplayed(Worksheet $sheet): array
    {
        /** @var array<int, array<int, mixed>> $rows */
        $rows = $sheet->toArray(null, true, true, false);
        foreach ($rows as $rowIndex => $row) {
            foreach (array_keys($row) as $columnIndex) {
                $coordinate = [$columnIndex + 1, $rowIndex + 1];
                if (!$sheet->cellExists($coordinate)) {
                    continue;
                }
                $rows[$rowIndex][$columnIndex] = self::unformattedNumber($sheet->getCell($coordinate))
                    ?? $rows[$rowIndex][$columnIndex];
            }
        }

        return $rows;
    }

    /**
     * A number with no format of its own, written as a French Excel shows
     * it (issue #2189): the stored float of « 80,1 » is otherwise written
     * « 80.099999999999994 ». Fifteen significant digits, a decimal comma,
     * no added zero, no thousands separator and never an exponent.
     *
     * Null for every other cell — a text, a number the file formats
     * (currency, percentage, date), or an infinite one — which keeps the
     * text already read.
     */
    private static function unformattedNumber(Cell $cell): ?string
    {
        $type = $cell->getDataType();
        if ($type !== DataType::TYPE_NUMERIC && $type !== DataType::TYPE_FORMULA) {
            return null;
        }
        $value = $type === DataType::TYPE_FORMULA ? $cell->getCalculatedValue() : $cell->getValue();
        if (
            (!is_int($value) && !is_float($value))
            || !is_finite($value) // « 1e999 » in a corrupted file: no digits to lay out
            || $cell->getStyle()->getNumberFormat()->getFormatCode() !== NumberFormat::FORMAT_GENERAL
        ) {
            return null;
        }

        // Laid out from the fifteen digits themselves: number_format() on a
        // large number writes the float's binary tail (« …344995840 »).
        [$mantissa, $exponent] = explode('e', sprintf('%.14e', abs($value)));
        $digits = (string) preg_replace('/\D/', '', $mantissa);
        $point = (int) $exponent + 1;
        if ($point <= 0) {
            $digits = str_repeat('0', 1 - $point) . $digits;
            $point = 1;
        }
        $digits = str_pad($digits, $point, '0');
        $fraction = rtrim(substr($digits, $point), '0');

        return ($value < 0 ? '-' : '') . substr($digits, 0, $point) . ($fraction === '' ? '' : ',' . $fraction);
    }
}
