<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Finance;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * A finance export as a former site writes it (issue #2074), with invented
 * data: the same columns, a mix of Excel dates and dates written as text,
 * of numbers and amounts written as text — the shapes a real export holds.
 */
final class FinanceExportWorkbook
{
    public const ACCOUNT = 'BE10000000000101';

    /**
     * @return list<list<mixed>>
     */
    public static function export(): array
    {
        return [
            ['Séquence', 'Date', 'Numéro de compte', 'Montant', 'Contrepartie', 'Nom de la contrepartie',
                'Communication', 'Détails', 'Exercice', 'Catégorie', 'Commentaires'],
            [0, 46364, self::ACCOUNT, -4.31, null, 'MAGASIN EXEMPLE', null, 'PAIEMENT CARTE', '2026-2027', null,
                'Mouvement non finalisé, il est encore susceptible de changer lors de la prochaine exportation.'],
            ['2026-01393', 46361, self::ACCOUNT, 82, 'BE20000000000202', 'FAMILLE EXEMPLE', '+++100/0000/00101+++',
                'VIREMENT', '2026-2027', 'Cotisations', 'Cotisations Alix Exemple'],
            ['2026-01391', '4/12/26', self::ACCOUNT, '-1,20', 'FR7600000000000000000000099', 'HÉBERGEUR EXEMPLE',
                'payment for order 26', 'DOMICILIATION', '2026-2027', 'Infrastructure IT', null],
            ['2026-01390', 46360, self::ACCOUNT, 72, 'BE30000000000303', 'MME EXEMPLE', '+++100/0000/00202+++',
                'VIREMENT', '2026-2027', 'Cotisations', 'Cotisations Noa Exemple'],
        ];
    }

    /**
     * @param list<list<mixed>> $rows
     */
    public static function write(array $rows, string $path): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                if ($value !== null) {
                    $sheet->setCellValue([$c + 1, $r + 1], $value);
                }
            }
        }
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }
}
