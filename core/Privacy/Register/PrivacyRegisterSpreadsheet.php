<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

use Core\Export\TabularSpreadsheet;
use Core\Module\SubProcessorView;
use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\View\DateFilterExtension;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * The register as an Excel workbook — its main export (chantier RGPD,
 * IT-08) — through Core\Export\TabularSpreadsheet, so every cell is an
 * explicit string: a text the unit typed that begins with `=` stays a text
 * when the file is opened (SECURITY.md §23).
 *
 * Three sheets: the controller and the moment of the export, one row per
 * processing (the site's and the unit's, with the unit's complements beside
 * the declaration they complete), and the sub-processors.
 */
final class PrivacyRegisterSpreadsheet
{
    public const PROCESSING_HEADERS = [
        'Origine',
        'Module',
        'Traitement',
        'Finalité',
        'Personnes concernées',
        'Données traitées',
        'Source des données',
        'Base légale',
        'Destinataires',
        'Transferts hors de l\'Espace économique européen',
        'Durée de conservation',
        'Durée appliquée par le site',
        'Support ou outil',
        'Mesures de sécurité et remarques',
        'Données ajoutées par l\'unité',
        'Destinataires ajoutés par l\'unité',
        'Précisions sur la conservation',
        'Documentation',
    ];

    public static function build(PrivacyRegister $register, \DateTimeImmutable $at): Spreadsheet
    {
        $spreadsheet = TabularSpreadsheet::buildSpreadsheet(
            ['Rubrique', 'Valeur'],
            self::controllerRows($register, $at),
            'Responsable'
        );
        TabularSpreadsheet::addSheet(
            $spreadsheet,
            self::PROCESSING_HEADERS,
            self::processingRows($register),
            'Traitements'
        );
        TabularSpreadsheet::addSheet(
            $spreadsheet,
            ['Prestataire', 'Utilisation', 'Précisions', 'Transfert hors de l\'Espace économique européen'],
            array_map(
                static fn (SubProcessorView $processor): array => [
                    $processor->name,
                    $processor->purpose,
                    $processor->details ?? '',
                    $processor->transfersOutsideEea ? 'Possible' : 'Non',
                ],
                $register->subProcessors
            ),
            'Prestataires'
        );
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * @return list<array{string, string}>
     */
    public static function controllerRows(PrivacyRegister $register, \DateTimeImmutable $at): array
    {
        $failures = array_map(
            static fn ($failure): string => $failure->moduleName . ' : ' . $failure->message(),
            $register->failures
        );

        return [
            ['Responsable du traitement', $register->controller()],
            ['Adresse de contact', $register->contactAddress !== '' ? $register->contactAddress : 'Non renseignée'],
            [
                'Délégué à la protection des données',
                $register->dpoContact !== '' ? $register->dpoContact : 'Aucun désigné',
            ],
            ['Exporté le', DateFilterExtension::datetimeFr($at)],
            [
                'État',
                $failures === []
                    ? 'Complet'
                    : 'Incomplet : ' . implode(' ; ', $failures),
            ],
            [
                'Valeur de ce fichier',
                'Copie du registre à la date d\'export. Seul le registre tenu dans le site fait foi.',
            ],
        ];
    }

    /**
     * One row per processing, in the order of PROCESSING_HEADERS: the
     * site's first, module by module, then the unit's own.
     *
     * @return list<list<string>>
     */
    public static function processingRows(PrivacyRegister $register): array
    {
        $rows = [];
        foreach ($register->modules as $module) {
            foreach ($module->processings as $processing) {
                $declaration = $processing->declaration;
                $added = $processing->complement !== null ? $processing->complement->values : [];
                $rows[] = [
                    'Site',
                    $module->moduleName,
                    $declaration->name,
                    $declaration->purpose,
                    implode("\n", array_map(
                        static fn (DataSubjectCategory $subject): string => $subject->label(),
                        $declaration->dataSubjects
                    )),
                    implode("\n", $declaration->dataCategories),
                    $declaration->source,
                    self::legalBases($declaration->legalBases, $declaration->legalBasisNote),
                    implode("\n", $declaration->recipients),
                    $added['transfers'] ?? '',
                    $processing->retention,
                    $declaration->retention->enforced ? 'Oui' : 'Non',
                    '',
                    $added['notes'] ?? '',
                    $added['data_categories'] ?? '',
                    $added['recipients'] ?? '',
                    $added['retention'] ?? '',
                    $module->documentUrl ?? '',
                ];
            }
        }
        foreach ($register->unitProcessings as $processing) {
            $values = $processing->values;
            $rows[] = [
                'Unité',
                '',
                $values['name'],
                $values['purpose'],
                $values['data_subjects'],
                $values['data_categories'],
                '',
                $processing->legalBasis !== null ? self::legalBases([$processing->legalBasis], null) : 'Inconnue',
                $values['recipients'],
                $values['transfers'],
                $values['retention'],
                '',
                $values['medium'],
                $values['security'],
                '',
                '',
                '',
                '',
            ];
        }

        return $rows;
    }

    /**
     * @param list<LegalBasis> $bases
     */
    private static function legalBases(array $bases, ?string $note): string
    {
        $text = implode("\n", array_map(
            static fn (LegalBasis $basis): string => $basis->label() . ' (' . $basis->article() . ')',
            $bases
        ));

        return $note !== null ? $text . "\n" . $note : $text;
    }
}
