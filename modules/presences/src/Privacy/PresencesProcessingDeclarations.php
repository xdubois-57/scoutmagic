<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the presences module processes (docs/privacy/inventory.md,
 * « presences »). Static: built by the core with the scheduler's
 * TaskContext, which it does not need. Nothing purges a presence on its own: it goes with its
 * meeting or with the member, so the rule says so (`enforced` false) until
 * the purge of former members (IT-04) applies it.
 */
final class PresencesProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'presences';
    }

    public function privacyDocument(): string
    {
        return 'modules/presences/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'attendance',
                'Feuilles de présence',
                'Savoir qui était présent à chaque réunion, et garder pour le staff une remarque utile.',
                [DataSubjectCategory::Member],
                [
                    'Présence, absence ou excuse à chaque réunion',
                    'Remarque écrite par le staff, par exemple la raison d\'une absence',
                ],
                'Les animateurs de la section',
                ['Les animateurs de la section et le Staff d\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Tant que la réunion reste à l\'agenda, et au plus tard avec la fiche du membre.',
                    false
                ),
                'La remarque n\'est jamais montrée à la famille.'
            ),
            new ProcessingDeclaration(
                'family_absence',
                'Absences signalées par la famille',
                'Permettre à la famille de prévenir le staff qu\'un animé sera absent à une réunion, et de lui '
                    . 'laisser un mot.',
                [DataSubjectCategory::Member, DataSubjectCategory::AccountHolder],
                [
                    'Absence excusée par la famille à une réunion à venir',
                    'Mot écrit par la famille pour le staff',
                    'Compte qui a excusé ou écrit, et à quel moment',
                ],
                'La famille de l\'animé, depuis son compte',
                ['La famille de l\'animé, les animateurs de la section et le Staff d\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Tant que la réunion reste à l\'agenda, et au plus tard avec la fiche du membre.',
                    false
                ),
                'Gardé à part de ce que pointe le staff : le pointage du staff l\'emporte, et sa remarque reste '
                    . 'invisible pour la famille.'
            ),
        ];
    }
}
