<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;

/**
 * What the registration module processes (docs/privacy/inventory.md,
 * « registration »). A closed request is purged by a task; a request still
 * open is never, and nothing purges re-enrolments or passage notes.
 */
final class RegistrationProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'registration';
    }

    public function privacyDocument(): string
    {
        return 'modules/registration/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'registration_requests',
                'Demandes d\'inscription',
                'Recevoir une demande d\'inscription, y répondre et, si elle est acceptée, '
                    . 'inscrire l\'enfant dans Desk.',
                [DataSubjectCategory::ThirdParty, DataSubjectCategory::Member],
                [
                    'Parent : nom, adresse, adresses e-mail, téléphones',
                    'Enfant : nom, prénom, date de naissance, genre, section souhaitée, frères et sœurs déjà membres',
                    'Remarques de la famille, notes internes du Staff d\'unité, motif d\'un refus',
                ],
                'La famille, par le formulaire d\'inscription',
                [
                    'Le Staff d\'unité',
                    'Le fournisseur d\'IA configuré, pour relire une remarque',
                ],
                [LegalBasis::Contract],
                RetentionRule::fromSetting(
                    'registration_purge_retention_years',
                    2,
                    RetentionUnit::Years,
                    'Supprimée {duration} après sa clôture (encodée dans Desk, refusée ou retirée). Une demande '
                        . 'encore en cours n\'est pas supprimée.'
                ),
                'Les mesures prises à la demande de la famille avant l\'inscription.'
            ),
            new ProcessingDeclaration(
                'reenrollments',
                'Réinscriptions et passages',
                'Savoir qui revient l\'année suivante, dans quelle section, et avec quels amis.',
                [DataSubjectCategory::Member],
                [
                    'Réponse de la famille à la réinscription et son commentaire',
                    'Amis avec qui l\'enfant souhaite être',
                    'Note du Staff sur le passage d\'une section à l\'autre, et la lecture qu\'en fait l\'IA',
                ],
                'La famille ; le Staff d\'unité',
                [
                    'Le Staff d\'unité et les animateurs de la section',
                    'Le fournisseur d\'IA configuré, pour lire une note de passage',
                ],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Tant que le membre est inscrit ; supprimées avec sa fiche.',
                    false
                )
            ),
        ];
    }
}
