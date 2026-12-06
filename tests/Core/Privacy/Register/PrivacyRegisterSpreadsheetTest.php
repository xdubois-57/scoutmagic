<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Register;

use Core\Module\SubProcessorView;
use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProviderFailure;
use Core\Privacy\Register\PrivacyRegister;
use Core\Privacy\Register\PrivacyRegisterSpreadsheet;
use Core\Privacy\Register\RegisterComplement;
use Core\Privacy\Register\RegisterModule;
use Core\Privacy\Register\RegisterProcessing;
use Core\Privacy\Register\UnitProcessing;
use Core\Privacy\RetentionRule;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PHPUnit\Framework\TestCase;

/**
 * The register's Excel export (chantier RGPD, IT-08): three sheets read
 * from the one register object, every cell text — a unit's field opening
 * on `=` stays a text (SECURITY.md §23) —, the unit's complement beside
 * the declaration it completes, and a file that says it is a copy.
 */
final class PrivacyRegisterSpreadsheetTest extends TestCase
{
    public function testThreeSheetsAndEveryCellIsText(): void
    {
        $spreadsheet = PrivacyRegisterSpreadsheet::build(self::register(), new \DateTimeImmutable('2026-12-06 14:05:00'));

        $this->assertSame(
            ['Responsable', 'Traitements', 'Prestataires'],
            array_map(static fn ($sheet) => $sheet->getTitle(), $spreadsheet->getAllSheets())
        );
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                foreach ($row->getCellIterator() as $cell) {
                    $this->assertSame(DataType::TYPE_STRING, $cell->getDataType(), $sheet->getTitle() . ' ' . $cell->getCoordinate());
                }
            }
        }
        $this->assertSame(0, $spreadsheet->getActiveSheetIndex(), 'The file opens on the controller.');
    }

    public function testTheControllerSheetSaysWhoWhenAndThatTheSiteIsTheReference(): void
    {
        $rows = PrivacyRegisterSpreadsheet::controllerRows(self::register(), new \DateTimeImmutable('2026-12-06 14:05:00'));
        $byLabel = array_column($rows, 1, 0);

        $this->assertStringContainsString('Unité Saint-Test', $byLabel['Responsable du traitement']);
        $this->assertSame('contact@example.test', $byLabel['Adresse de contact']);
        $this->assertSame('Aucun désigné', $byLabel['Délégué à la protection des données']);
        $this->assertSame('06/12/2026 à 14:05', $byLabel['Exporté le']);
        $this->assertSame('Incomplet : Location : Ce module a rencontré une erreur en répondant.', $byLabel['État']);
        $this->assertStringContainsString('Seul le registre tenu dans le site fait foi', $byLabel['Valeur de ce fichier']);
    }

    public function testTheSiteRowCarriesItsComplementAndTheUnitRowItsOwnFields(): void
    {
        $rows = PrivacyRegisterSpreadsheet::processingRows(self::register());
        $headers = PrivacyRegisterSpreadsheet::PROCESSING_HEADERS;
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertCount(count($headers), $row);
        }
        $site = array_combine($headers, $rows[0]);
        $unit = array_combine($headers, $rows[1]);

        $this->assertSame('Site', $site['Origine']);
        $this->assertSame('Cœur du site', $site['Module']);
        $this->assertSame('Fiches des membres', $site['Traitement']);
        $this->assertSame('Membres (animés et animateurs)', $site['Personnes concernées']);
        $this->assertSame("Identité\nCoordonnées", $site['Données traitées']);
        $this->assertSame('Intérêt légitime de l\'unité (article 6.1.f)', $site['Base légale']);
        $this->assertSame('5 ans après le départ.', $site['Durée de conservation']);
        $this->assertSame('Non', $site['Durée appliquée par le site']);
        $this->assertSame('Copie papier au local', $site['Données ajoutées par l\'unité']);
        $this->assertSame('Aucun', $site['Transferts hors de l\'Espace économique européen']);
        $this->assertSame('https://example.test/core.md', $site['Documentation']);

        $this->assertSame('Unité', $unit['Origine']);
        $this->assertSame('=SOMME(A1)', $unit['Traitement']);
        $this->assertSame('Votre consentement explicite (article 9.2.a)', $unit['Base légale']);
        $this->assertSame('Armoire fermée', $unit['Mesures de sécurité et remarques']);
        $this->assertSame('Classeur', $unit['Support ou outil']);
    }

    public function testAnUnknownLegalBasisIsSaidUnknown(): void
    {
        $register = new PrivacyRegister('U', '', '', [], [new UnitProcessing(1, null, ['name' => 'N', 'purpose' => 'P'])], [], []);

        $this->assertSame('Inconnue', array_combine(
            PrivacyRegisterSpreadsheet::PROCESSING_HEADERS,
            PrivacyRegisterSpreadsheet::processingRows($register)[0]
        )['Base légale']);
    }

    private static function register(): PrivacyRegister
    {
        $declaration = new ProcessingDeclaration(
            'member_records',
            'Fiches des membres',
            'Gérer l\'unité.',
            [DataSubjectCategory::Member],
            ['Identité', 'Coordonnées'],
            'Desk',
            ['Le Staff d\'unité'],
            [LegalBasis::LegitimateInterest],
            RetentionRule::described('5 ans après le départ.', false)
        );

        return new PrivacyRegister(
            'Unité Saint-Test',
            'contact@example.test',
            '',
            [new RegisterModule('core', 'Cœur du site', 'https://example.test/core.md', [
                new RegisterProcessing(
                    'core',
                    $declaration,
                    '5 ans après le départ.',
                    new RegisterComplement('core', 'member_records', [
                        'data_categories' => 'Copie papier au local',
                        'transfers' => 'Aucun',
                    ])
                ),
            ])],
            [new UnitProcessing(3, LegalBasis::ExplicitConsent, [
                'name' => '=SOMME(A1)',
                'purpose' => 'Camp',
                'medium' => 'Classeur',
                'security' => 'Armoire fermée',
            ])],
            [new SubProcessorView(SubProcessorView::CATEGORY_HOSTING, 'Hébergeur', 'Hébergement', null, false)],
            [new ProviderFailure('owner', 'Location', ProviderFailure::PROVIDER_FAILED, \RuntimeException::class)]
        );
    }
}
