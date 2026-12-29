<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\DataMigration\Finance;

use Core\Service\TextNormalizerService;
use Modules\DataMigration\Importer\SourceRejectedException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Reads the Excel file a former site exports from its finance page
 * (issue #2074, docs/formats/data-migration/finance-movement-notes.md) and
 * writes one JSON line per movement line, in the run's workspace, for
 * Importer\FinanceMovementNotesImporter to read slice by slice.
 *
 * **It refuses rather than guesses** (the same rule as
 * Modules\Finance\Parser\BnpParser, issue #2038). The whole file is refused
 * when it cannot be opened, when a required column is missing or named
 * twice, when it holds no line or too many. One line whose date or amount
 * cannot be read for certain is kept, marked unreadable with its reason,
 * and the import ignores it: nothing is written from a guessed date or a
 * guessed amount.
 *
 * Columns are found by their header, whatever their order, with case,
 * accents and spacing not counting; the others are ignored.
 */
final class FinanceExportReader
{
    public const MAX_ROWS = 20000;
    public const MAX_COMMENT_LENGTH = 5000;
    public const MAX_CATEGORY_LENGTH = 100;
    /** Columns read from the left; an export has about fifteen. */
    public const MAX_COLUMNS = 60;

    /**
     * How far down the first sheet is read at all, blank rows included: a
     * bound on memory, generous enough that blank separator rows never
     * make a file of fewer than MAX_ROWS movements refused. MAX_ROWS,
     * counted on the rows that are not blank, stays the movement limit.
     */
    public const MAX_SHEET_ROWS = 2 * self::MAX_ROWS + 1;

    public const COLUMN_SEQUENCE = 'sequence';
    public const COLUMN_DATE = 'date';
    public const COLUMN_ACCOUNT = 'account';
    public const COLUMN_AMOUNT = 'amount';
    public const COLUMN_COUNTERPARTY = 'counterparty';
    public const COLUMN_COMMUNICATION = 'communication';
    public const COLUMN_CATEGORY = 'category';
    public const COLUMN_COMMENT = 'comment';
    /** What the bank wrote of the movement, its `REFERENCE BANQUE` among it (issue #2222). */
    public const COLUMN_DETAILS = 'details';

    /** The header of each column, folded (TextNormalizerService::fold()), and the names a person reads. */
    private const HEADERS = [
        self::COLUMN_SEQUENCE => [
            ['sequence', 'n de sequence', 'no de sequence', 'numero de sequence'],
            'Séquence',
        ],
        self::COLUMN_DATE => [['date', 'date d execution'], 'Date'],
        self::COLUMN_ACCOUNT => [['numero de compte', 'compte'], 'Numéro de compte'],
        self::COLUMN_AMOUNT => [['montant'], 'Montant'],
        self::COLUMN_COUNTERPARTY => [['contrepartie', 'compte de la contrepartie'], 'Contrepartie'],
        self::COLUMN_COMMUNICATION => [['communication'], 'Communication'],
        self::COLUMN_CATEGORY => [['categorie'], 'Catégorie'],
        self::COLUMN_COMMENT => [['commentaires', 'commentaire'], 'Commentaires'],
        self::COLUMN_DETAILS => [['details'], 'Détails'],
    ];

    private const REQUIRED = [self::COLUMN_ACCOUNT, self::COLUMN_DATE, self::COLUMN_AMOUNT];

    /**
     * Reads `$xlsxPath` and writes `$jsonlPath`. Returns the number of
     * movement lines written.
     *
     * @throws SourceRejectedException with a French sentence for the page
     */
    public function convert(string $xlsxPath, string $jsonlPath): int
    {
        $rows = $this->readFirstSheet($xlsxPath);
        $headerRow = array_key_first($rows);
        if ($headerRow === null) {
            throw new SourceRejectedException('Le fichier est vide : sa première feuille ne contient aucune ligne.');
        }
        $columns = $this->columns($rows[$headerRow]);
        unset($rows[$headerRow]);

        $lines = [];
        foreach ($rows as $rowNumber => $cells) {
            if (self::isBlank($cells)) {
                continue;
            }
            if (count($lines) >= self::MAX_ROWS) {
                throw new SourceRejectedException(sprintf(
                    'Le fichier contient plus de %s lignes de mouvements : découpez-le, par exemple par exercice.',
                    number_format(self::MAX_ROWS, 0, ',', "\u{202F}")
                ));
            }
            $lines[] = $this->line((int) $rowNumber, $cells, $columns);
        }
        if ($lines === []) {
            throw new SourceRejectedException('Le fichier ne contient aucune ligne sous la ligne des intitulés.');
        }

        $out = @fopen($jsonlPath, 'wb');
        if ($out === false) {
            throw new \RuntimeException('Cannot write the converted finance export.');
        }
        try {
            foreach ($lines as $line) {
                // A short write — a full disk — must fail the deposit, never
                // leave a truncated file the import would then read as whole.
                $text = json_encode($line, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($out, $text) !== strlen($text)) {
                    throw new \RuntimeException('Cannot write the converted finance export completely.');
                }
            }
        } finally {
            fclose($out);
        }

        return count($lines);
    }

    /**
     * A date as the export writes it: an Excel date (a number of days), or
     * text `j/m/aa`, `j/m/aaaa` or `aaaa-mm-jj`. Null when it is anything
     * else, or a day that does not exist. A two-digit year is in the 2000s.
     */
    public static function date(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            if ($value < 1 || $value > 2958465) {
                return null;
            }
            $serial = (float) $value;
            if (floor($serial) !== $serial) {
                // A time of day on a movement date is not one the export
                // writes: refused rather than rounded to a day.
                return null;
            }

            return ExcelDate::excelToDateTimeObject($serial, new \DateTimeZone('UTC'))->format('Y-m-d');
        }
        if (!is_string($value)) {
            return null;
        }

        $text = trim($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/.](\d{1,2})[/.](\d{2}|\d{4})$#', $text, $m) === 1) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            if (strlen($m[3]) === 2) {
                $year += 2000;
            }
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /**
     * An amount in signed cents: an Excel number, or text written the
     * Belgian way (`-4,31`, `1.234,50`, `82`) or with a decimal point and no
     * thousands separator (`-4.31`). Null when it has more than two
     * decimals, or could be read two ways (`1,234.5`).
     */
    public static function cents(mixed $value): ?int
    {
        if (is_int($value)) {
            return abs($value) <= 99999999 ? $value * 100 : null;
        }
        if (is_float($value)) {
            $cents = round($value * 100);
            if (abs($cents - $value * 100) > 0.0001 || abs($cents) > 9999999999) {
                return null;
            }

            return (int) $cents;
        }
        if (!is_string($value)) {
            return null;
        }

        $text = str_replace(["\u{00A0}", "\u{202F}", ' ', '€'], '', trim($value));
        $text = str_replace(["\u{2212}", "\u{2013}"], '-', $text);
        if (preg_match('/^([+-]?)(\d{1,3}(?:\.\d{3})+|\d+)(?:,(\d{1,2}))?$/', $text, $m) === 1) {
            $whole = str_replace('.', '', $m[2]);
            $fraction = $m[3] ?? '';
        } elseif (preg_match('/^([+-]?)(\d+)\.(\d{1,2})$/', $text, $m) === 1) {
            $whole = $m[2];
            $fraction = $m[3];
        } else {
            return null;
        }
        if (strlen($whole) > 10) {
            return null;
        }

        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        return $m[1] === '-' ? -$cents : $cents;
    }

    /**
     * @return array<int, array<int, mixed>> by row number in the file, then by column index
     *         (0 for A); a cell the file does not hold is absent
     *
     * @throws SourceRejectedException
     */
    private function readFirstSheet(string $path): array
    {
        // Bounded while reading, not after: a small file with one cell far
        // away (`XFD100000`) would otherwise make the whole rectangle up to
        // it, in memory, before any limit was checked.
        $filter = new BoundedSheetFilter(self::MAX_SHEET_ROWS, self::MAX_COLUMNS);
        try {
            $reader = new XlsxReader();
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);
            // The first sheet only: another tab is neither read nor bounded.
            $reader->setLoadSheetsOnly([$reader->listWorksheetNames($path)[0] ?? '']);
            $reader->setReadFilter($filter);
            $sheet = $reader->load($path)->getSheet(0);
        } catch (\Throwable) {
            throw new SourceRejectedException(
                'Ce fichier n\'a pas pu être lu comme un classeur Excel (.xlsx). '
                . 'Déposez le fichier tel que l\'ancien site l\'exporte, sans le convertir.'
            );
        }

        if ($filter->rowsCutOff()) {
            throw new SourceRejectedException(sprintf(
                'La première feuille du fichier compte plus de %s lignes, vides comprises : '
                . 'découpez-le, par exemple par exercice.',
                number_format(self::MAX_SHEET_ROWS - 1, 0, ',', "\u{202F}")
            ));
        }

        // Cell by cell, never by range: a range builds an entry for every
        // coordinate up to the farthest cell, filled or not (`BH40001` alone
        // would make 2.4 million of them). Only the cells the file holds are
        // visited, each at its column's index.
        $rows = [];
        $cells = $sheet->getCellCollection();
        foreach ($cells->getCoordinates() as $coordinate) {
            $cell = $cells->get($coordinate);
            if ($cell === null) {
                continue;
            }
            $value = $cell->getValue();
            if ($value instanceof RichText) {
                $value = $value->getPlainText();
            }
            $rows[$cell->getRow()][Coordinate::columnIndexFromString($cell->getColumn()) - 1] = $value;
        }
        ksort($rows);
        foreach ($rows as &$row) {
            ksort($row);
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<int, mixed> $header
     * @return array<string, int> column => index
     *
     * @throws SourceRejectedException
     */
    private function columns(array $header): array
    {
        $columns = [];
        foreach ($header as $index => $title) {
            $folded = TextNormalizerService::fold(is_scalar($title) ? (string) $title : '');
            foreach (self::HEADERS as $column => [$aliases, $shown]) {
                if (!in_array($folded, $aliases, true)) {
                    continue;
                }
                if (isset($columns[$column])) {
                    throw new SourceRejectedException(sprintf(
                        'La colonne « %s » apparaît deux fois dans la ligne des intitulés : gardez-en une seule.',
                        $shown
                    ));
                }
                $columns[$column] = $index;
            }
        }

        $missing = [];
        foreach (self::REQUIRED as $column) {
            if (!isset($columns[$column])) {
                $missing[] = '« ' . self::HEADERS[$column][1] . ' »';
            }
        }
        if ($missing !== []) {
            throw new SourceRejectedException(sprintf(
                'La première ligne du fichier doit nommer ses colonnes. Il y manque %s.',
                implode(', ', $missing)
            ));
        }
        if (isset($columns[self::COLUMN_DETAILS]) && !isset($columns[self::COLUMN_COMMUNICATION])) {
            // The bank's REFERENCE BANQUE is told from one the payer wrote
            // only by comparing « Détails » with the payer's own
            // « Communication » (issue #2073): without that column, a
            // payer's copied reference would pass for the bank's and
            // designate another movement (issue #2222).
            throw new SourceRejectedException(
                'Le fichier a une colonne « Détails » mais pas de colonne « Communication » : '
                . 'déposez l\'export avec ses deux colonnes, ou sans la colonne « Détails ».'
            );
        }
        if (!isset($columns[self::COLUMN_CATEGORY]) && !isset($columns[self::COLUMN_COMMENT])) {
            throw new SourceRejectedException(
                'Le fichier n\'a ni colonne « Catégorie » ni colonne « Commentaires » : '
                . 'il n\'y a rien à reprendre.'
            );
        }

        return $columns;
    }

    /**
     * A communication the spreadsheet stored as a number (issue #2159): its
     * digits, never a float's « 1.03195123456E+11 ». A leading zero the
     * number dropped is not put back — a free communication of digits is
     * as likely as a structured one — and it needs no putting back: the
     * movements are told apart by the bank text containing these digits.
     * Anything else, a text cell included, is kept exactly as written.
     */
    private static function communication(mixed $value, string $text): string
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 1e15) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 0) {
            return $text;
        }

        return (string) $value;
    }

    /**
     * @param array<int, mixed> $cells
     * @param array<string, int> $columns
     * @return array<string, mixed>
     */
    private function line(int $rowNumber, array $cells, array $columns): array
    {
        $cell = static fn (string $column): mixed => isset($columns[$column])
            ? ($cells[$columns[$column]] ?? null)
            : null;
        $text = static fn (string $column): string => is_scalar($cell($column))
            ? trim((string) $cell($column))
            : '';
        $iban = static fn (string $column): string => strtoupper(
            (string) preg_replace('/[^A-Za-z0-9]/', '', $text($column))
        );

        $line = [
            'row' => $rowNumber,
            'sequence' => $text(self::COLUMN_SEQUENCE),
            'account' => $iban(self::COLUMN_ACCOUNT),
            'date' => self::date($cell(self::COLUMN_DATE)),
            'cents' => self::cents($cell(self::COLUMN_AMOUNT)),
            'counterparty' => $iban(self::COLUMN_COUNTERPARTY),
            'communication' => self::communication(
                $cell(self::COLUMN_COMMUNICATION),
                $text(self::COLUMN_COMMUNICATION)
            ),
            'category' => $text(self::COLUMN_CATEGORY),
            'comment' => $text(self::COLUMN_COMMENT),
            // Read as text, never as a number: the reference's digits are
            // the bank's, leading zeros included.
            'details' => is_string($cell(self::COLUMN_DETAILS)) ? trim($cell(self::COLUMN_DETAILS)) : '',
            'unreadable' => null,
        ];

        if ($line['account'] === '') {
            $line['unreadable'] = 'Numéro de compte absent';
        } elseif ($line['date'] === null) {
            $line['unreadable'] = 'Date illisible';
        } elseif ($line['cents'] === null) {
            $line['unreadable'] = 'Montant illisible';
        } elseif (mb_strlen($line['comment']) > self::MAX_COMMENT_LENGTH) {
            $line['unreadable'] = 'Commentaire trop long (plus de 5 000 caractères)';
        } elseif (mb_strlen($line['category']) > self::MAX_CATEGORY_LENGTH) {
            $line['unreadable'] = 'Nom de catégorie trop long';
        }

        return $line;
    }

    /** @param array<int, mixed> $cells */
    private static function isBlank(array $cells): bool
    {
        foreach ($cells as $value) {
            if ($value !== null && (!is_string($value) || trim($value) !== '')) {
                return false;
            }
        }

        return true;
    }
}
