<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\OfficialDocuments\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Modules\OfficialDocuments\Task\PurgeHealthSheetsHandler;

/**
 * What the official documents module processes (docs/privacy/inventory.md,
 * « official_documents »): the health sheet, kept under an explicit
 * consent (#1671) for as long as the purge's setting says; the parental
 * authorisation is filled in and printed, and nothing of it is stored.
 */
final class OfficialDocumentsProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'official_documents';
    }

    public function privacyDocument(): string
    {
        return 'modules/official_documents/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'health_sheets',
                'Fiche santé',
                'Préparer la fiche santé de la fédération et permettre aux animateurs de réagir en cas de besoin '
                    . 'pendant les activités et les camps.',
                [DataSubjectCategory::Member],
                [
                    'Données de santé : maladies, allergies, traitements, régime, vaccination contre le tétanos',
                    'Personnes à contacter en cas d\'urgence et médecin traitant',
                    'Taille, poids, aptitude à nager et à participer aux activités',
                    'La date de votre accord et qui l\'a donné',
                ],
                'Vous-même, depuis la page du membre',
                [
                    'Aucun chef ni administrateur au titre de son rôle : la famille imprime la fiche, la signe '
                        . 'et la remet à l\'animateur de la section ou au Staff d\'unité. Une adresse ajoutée à la '
                        . 'fiche du membre par un chef d\'unité l\'ouvre aussi une fois confirmée '
                        . '(la famille est avertie par e-mail, quatre alertes au plus en 24 heures, '
                        . 'sans garantie de livraison). '
                        . 'Une copie est remise en réponse à une demande d\'accès RGPD, par un superadministrateur',
                ],
                [LegalBasis::ExplicitConsent],
                RetentionRule::fromSetting(
                    PurgeHealthSheetsHandler::RETENTION_SETTING,
                    PurgeHealthSheetsHandler::DEFAULT_RETENTION_MONTHS,
                    RetentionUnit::Months,
                    'Supprimée {duration} après sa dernière utilisation, ou dès que vous l\'effacez.'
                ),
                'Vous pouvez effacer la fiche à tout moment depuis la page du membre.'
            ),
            new ProcessingDeclaration(
                'parental_authorization',
                'Autorisation parentale',
                'Remplir l\'autorisation parentale de la fédération pour l\'imprimer.',
                [DataSubjectCategory::Member, DataSubjectCategory::AccountHolder],
                ['Identité du membre et du parent qui signe'],
                'Vous-même, depuis la page du membre',
                ['Vous-même : le document est produit pour vous'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described('Rien n\'est conservé : le document est produit puis oublié.', true)
            ),
        ];
    }
}
