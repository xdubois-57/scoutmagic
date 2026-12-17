<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\MassMail\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;

/**
 * What the mailing module processes (docs/privacy/inventory.md,
 * « mass_mail »). The merge files are the one thing a task purges; the
 * unsubscribe list is kept forever on purpose.
 */
final class MassMailProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'mass_mail';
    }

    public function privacyDocument(): string
    {
        return 'modules/mass_mail/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'mailings',
                'Mails groupés',
                'Envoyer aux membres, aux familles et aux contacts d\'une liste les mails de l\'unité, et garder '
                    . 'la trace de ce qui a été envoyé à qui.',
                [DataSubjectCategory::Member, DataSubjectCategory::AccountHolder, DataSubjectCategory::ThirdParty],
                [
                    'Adresse e-mail à laquelle chaque mail est parti, et ce qu\'il en est advenu',
                    'Mails reçus, dans l\'historique du membre',
                    'Nom et adresse e-mail des contacts d\'une liste personnalisée',
                    'Pièces jointes d\'un mail, chiffrées',
                ],
                'Les adresses des membres (Desk et celles que vous ajoutez) ; le Staff pour les contacts d\'une liste',
                ['Les animateurs qui envoient les mails', 'Le service d\'envoi de mails configuré'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Les mails restent dans l\'historique tant qu\'ils servent ; un contact reste dans sa liste tant '
                        . 'que la liste existe. Vous pouvez vous désinscrire depuis chaque mail.',
                    false
                )
            ),
            new ProcessingDeclaration(
                'mail_merge',
                'Publipostage',
                'Personnaliser un mail avec les colonnes d\'un fichier Excel (montant, communication, prénom…).',
                [DataSubjectCategory::Member, DataSubjectCategory::ThirdParty],
                ['Les colonnes du fichier importé pour chaque destinataire'],
                'Le fichier importé par un animateur, ou un module qui prépare un rappel',
                ['Les animateurs qui envoient le mail'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    'merge_retention_months',
                    18,
                    RetentionUnit::Months,
                    'Supprimées {duration} après l\'envoi du mail ; 7 jours plus tard pour un fichier jamais envoyé.'
                )
            ),
            new ProcessingDeclaration(
                'unsubscribes',
                'Désinscriptions',
                'Ne plus jamais écrire à une adresse qui s\'est désinscrite.',
                [DataSubjectCategory::ThirdParty],
                ['Empreinte de l\'adresse désinscrite (pas l\'adresse elle-même)'],
                'Le lien de désinscription d\'un mail',
                ['Personne : l\'empreinte sert seulement à écarter l\'adresse d\'un envoi'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Jamais supprimée, exprès : l\'effacer ferait réécrire à quelqu\'un qui a dit non. '
                        . 'Seule une réactivation de l\'adresse la retire.',
                    false
                )
            ),
        ];
    }
}
