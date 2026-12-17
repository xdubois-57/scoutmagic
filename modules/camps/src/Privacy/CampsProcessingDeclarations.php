<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Camps\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the camps module processes (docs/privacy/inventory.md, « camps »).
 * Nothing purges the directory: a place, its contacts and the unit's
 * stays there are the memory the module exists to keep.
 */
final class CampsProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'camps';
    }

    public function privacyDocument(): string
    {
        return 'modules/camps/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'camp_directory',
                'Répertoire des lieux de camp',
                'Garder la mémoire des lieux où l\'unité a campé ou pourrait camper : qui contacter, qui a réservé, '
                    . 'ce que l\'unité en a pensé.',
                [DataSubjectCategory::ThirdParty, DataSubjectCategory::Staff],
                [
                    'Nom, rôle, adresse e-mail et téléphone des contacts d\'un lieu (propriétaire, gestionnaire)',
                    'Nom et adresse d\'un lieu, qui peuvent désigner le domicile et la famille d\'un particulier',
                    'Animateur qui a réservé un séjour',
                    'Avis laissé sur un séjour et son auteur',
                    'Historique des changements d\'un séjour',
                    'Documents joints à un séjour (contrat, devis, courrier), chiffrés',
                ],
                'Le Staff, et le courrier reçu du lieu',
                ['Le Staff d\'unité et les animateurs'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Tant que le lieu reste au répertoire. Une personne qui le demande est anonymisée partout, '
                        . 'et un animateur n\'y est plus nommé quand sa fiche est effacée.',
                    false
                )
            ),
        ];
    }
}
