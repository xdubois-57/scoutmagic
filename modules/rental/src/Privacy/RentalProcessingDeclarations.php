<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Modules\Rental\Service\RentalRetentionService;

/**
 * What the rental module processes (docs/privacy/inventory.md, « rental »).
 * The bookings' duration is the purge's ({@see RentalRetentionService}).
 */
final class RentalProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'rental';
    }

    public function privacyDocument(): string
    {
        return 'modules/rental/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'bookings',
                'Locations des locaux',
                'Louer les locaux et le matériel de l\'unité, et suivre chaque location de la demande au '
                    . 'remboursement de la caution.',
                [DataSubjectCategory::ThirdParty],
                [
                    'Nom, adresse e-mail, téléphone et organisation du locataire',
                    'Données de facturation et contact sur place',
                    'Objet de la location, commentaires, contrat, factures, états des lieux et photos',
                    'Documents du dossier (contrat, factures, copie signée, pièces reçues), chiffrés ; photos en clair',
                    'Courrier échangé à propos de la location',
                ],
                'Le locataire, par le formulaire de réservation et par e-mail',
                ['Les gestionnaires du bien loué', 'Le Staff d\'unité', 'Les trésoriers, pour le paiement'],
                [LegalBasis::Contract, LegalBasis::LegalObligation],
                RetentionRule::fromSetting(
                    RentalRetentionService::SETTING_RETENTION_YEARS,
                    RentalRetentionService::DEFAULT_RETENTION_YEARS,
                    RetentionUnit::Years,
                    'Supprimées {duration} après la fin de l\'année scoute de leur dernier mouvement (séjour, '
                        . 'demande, clôture, modification ou paiement), demandes refusées et annulées comprises.'
                ),
                'Le contrat de location ; la facturation relève des obligations comptables de l\'unité.'
            ),
            new ProcessingDeclaration(
                'asset_managers',
                'Gestionnaires des locations',
                'Savoir qui gère chaque bien loué et qui a fait quoi dans le suivi d\'une location.',
                [DataSubjectCategory::Member, DataSubjectCategory::Staff],
                ['Gestionnaires désignés de chaque bien', 'Auteur des actions enregistrées sur une location'],
                'Le Staff d\'unité',
                ['Le Staff d\'unité et les autres gestionnaires', 'Le locataire, pour le contact choisi'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Tant que le membre gère le bien ; son nom est retiré des actions enregistrées quand sa fiche est '
                        . 'effacée.',
                    false
                )
            ),
        ];
    }
}
