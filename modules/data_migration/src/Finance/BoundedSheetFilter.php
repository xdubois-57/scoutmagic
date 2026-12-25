<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\DataMigration\Finance;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Reads only the cells of the first `$maxRows` rows and `$maxColumns`
 * columns of a worksheet (issue #2074), and remembers whether the file had
 * a cell further down — so that a file too long is refused, not cut short.
 * A cell to the right of the last column read is simply not one the export
 * writes.
 */
final class BoundedSheetFilter implements IReadFilter
{
    private bool $rowsCutOff = false;

    public function __construct(private int $maxRows, private int $maxColumns)
    {
    }

    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
    {
        if ($row > $this->maxRows) {
            $this->rowsCutOff = true;

            return false;
        }

        return Coordinate::columnIndexFromString($columnAddress) <= $this->maxColumns;
    }

    public function rowsCutOff(): bool
    {
        return $this->rowsCutOff;
    }
}
