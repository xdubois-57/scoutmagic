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
                    'Courrier échangé à propos de la location, y compris les messages écrits depuis la page de '
                        . 'suivi et ceux écrits au locataire, avec le nom du gestionnaire qui les a écrits',
                    'Empreinte d\'une adresse e-mail remplacée par un gestionnaire, calculée avec la clé du site, '
                        . 'pour qu\'elle ne rattache plus de courrier au dossier',
                ],
                'Le locataire, par le formulaire de réservation, sa page de suivi et par e-mail',
                ['Les gestionnaires du bien loué', 'Le Staff d\'unité', 'Les trésoriers, pour le paiement'],
                [LegalBasis::Contract, LegalBasis::LegalObligation, LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    RentalRetentionService::SETTING_RETENTION_YEARS,
                    RentalRetentionService::DEFAULT_RETENTION_YEARS,
                    RetentionUnit::Years,
                    'Supprimées {duration} après la fin de l\'année scoute de leur dernier mouvement (séjour, '
                        . 'demande, clôture, modification ou paiement), demandes refusées et annulées comprises.'
                ),
                'Le contrat de location ; la facturation relève des obligations comptables de l\'unité ; '
                    . 'l\'empreinte d\'une adresse remplacée, de l\'intérêt légitime de ne pas montrer à un '
                    . 'inconnu ni recevoir de lui le courrier du dossier.'
            ),
            new ProcessingDeclaration(
                'ai_assistance',
                'Aides par intelligence artificielle des gestionnaires',
                'Aider un gestionnaire, à sa demande, à lire l\'index d\'un compteur sur une photo, à repérer ce '
                    . 'qui manque encore à un dossier et à résumer un échange de courrier. L\'IA propose, le '
                    . 'gestionnaire décide.',
                [DataSubjectCategory::ThirdParty],
                [
                    'Photo d\'un compteur (sans le nom ni les coordonnées du locataire)',
                    'Bien et ses horaires, dates, date et statut de la demande, nombre de personnes annoncé, '
                        . 'objet, type d\'organisation et message du locataire, adresses e-mail et numéros de '
                        . 'téléphone masqués',
                    'État du dossier, sans son contenu : coordonnées et facturation renseignées ou non, '
                        . 'conditions acceptées ou non, étapes du contrat et des paiements faites ou à venir, '
                        . 'sans aucun montant',
                    'Fin de l\'échange avec le locataire pour repérer ce qui manque (3 000 caractères au plus), '
                        . 'sans les e-mails automatiques du site ni ceux d\'un tiers, masquée',
                    'Messages échangés avec le locataire (8 000 caractères au plus, les plus récents), '
                        . 'adresses e-mail et numéros de téléphone masqués, sans pièce jointe',
                ],
                'Le dossier de la location, au moment où un gestionnaire le demande',
                ['Le fournisseur d\'IA choisi par l\'unité (sous-traitant)', 'Le gestionnaire qui l\'a demandé'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Rien n\'est gardé par le site : ni la photo envoyée, ni les points repérés, ni le résumé, '
                        . 'écrits à l\'écran seulement.',
                    false
                ),
                'Sans le module « Intelligence artificielle », rien n\'est envoyé. Jamais le nom, l\'adresse '
                    . 'e-mail ni le téléphone du locataire.'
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
