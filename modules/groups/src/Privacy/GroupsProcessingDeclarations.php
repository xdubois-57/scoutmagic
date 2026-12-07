<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Modules\Groups\Service\GroupLifecycleService;

/**
 * What the discussion groups process (docs/privacy/inventory.md,
 * « groups »). Two purges apply: a message after its last activity, a
 * group after it was archived.
 */
final class GroupsProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'groups';
    }

    public function privacyDocument(): string
    {
        return 'modules/groups/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'group_messages',
                'Messages des groupes',
                'Permettre aux membres, aux familles et aux animateurs d\'échanger dans les groupes de l\'unité.',
                [DataSubjectCategory::Member, DataSubjectCategory::AccountHolder],
                [
                    'Messages, réponses, liens et sondages, avec leur auteur',
                    'Réactions, votes et signalements',
                    'Groupes dont la personne est membre et ce qu\'elle y a lu',
                ],
                'Les membres et les familles, en écrivant',
                [
                    'Les membres du groupe et ses modérateurs',
                    'Le fournisseur d\'IA configuré, quand la modération automatique est activée',
                ],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    GroupLifecycleService::SETTING_POST_RETENTION_MONTHS,
                    24,
                    RetentionUnit::Months,
                    'Un message est supprimé {duration} après sa dernière activité, sauf s\'il est épinglé.'
                )
            ),
            new ProcessingDeclaration(
                'closed_groups',
                'Groupes archivés',
                'Garder un groupe archivé consultable un temps, puis le supprimer.',
                [DataSubjectCategory::Member, DataSubjectCategory::AccountHolder],
                ['Le groupe, ses membres et tous ses messages'],
                'Les membres et les familles, en écrivant',
                ['Les membres du groupe'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    GroupLifecycleService::SETTING_ARCHIVED_PURGE_MONTHS,
                    12,
                    RetentionUnit::Months,
                    'Un groupe inactif est archivé, puis supprimé {duration} après son archivage, '
                        . 'avec tout son contenu. '
                        . 'Un groupe de l\'année en cours ou suivante n\'est jamais supprimé.'
                )
            ),
        ];
    }
}
