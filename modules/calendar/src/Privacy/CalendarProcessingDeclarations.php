<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the calendar processes (docs/privacy/inventory.md, « calendar »).
 * Nothing purges an event; a personal token lives as long as its account.
 */
final class CalendarProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'calendar';
    }

    public function privacyDocument(): string
    {
        return 'modules/calendar/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'unit_agenda',
                'Agenda de l\'unité',
                'Annoncer les activités de l\'unité et des sections, et permettre de s\'y abonner depuis un agenda '
                    . 'personnel.',
                [DataSubjectCategory::Staff, DataSubjectCategory::AccountHolder],
                [
                    'Auteur d\'un évènement ; titre, lieu et description, qui peuvent nommer une personne',
                    'Lien d\'abonnement personnel d\'un compte, et les dates de sa première et de sa dernière '
                        . 'consultation observées, pour présumer qu\'un agenda y est abonné',
                ],
                'Le staff',
                ['Les membres et les familles connectés, selon l\'agenda'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Évènements : tant que l\'unité ne les supprime pas. '
                        . 'Lien d\'abonnement : tant que le compte existe ; ses dates de consultation, '
                        . 'jusqu\'à ce que le lien soit régénéré.',
                    false
                )
            ),
        ];
    }
}
