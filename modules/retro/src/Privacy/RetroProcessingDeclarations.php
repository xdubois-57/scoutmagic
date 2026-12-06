<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Retro\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the retrospectives process (docs/privacy/inventory.md, « retro »).
 * Nothing purges a board; the rate-limit traces are hashes of no person,
 * purged within a day (Task\PurgeRateLimitHandler).
 */
final class RetroProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'retro';
    }

    public function privacyDocument(): string
    {
        return 'modules/retro/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'retrospectives',
                'Rétrospectives anonymes',
                'Recueillir, sans savoir qui l\'écrit, l\'avis des participants sur une activité.',
                [DataSubjectCategory::Staff, DataSubjectCategory::Member],
                [
                    'Créateur de la rétrospective et adresse qui reçoit l\'avis de clôture',
                    'Commentaires et votes anonymes, qui peuvent nommer une personne',
                ],
                'Les participants ; le staff qui crée la rétrospective',
                ['Les participants et le staff'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Tant que l\'unité ne supprime pas la rétrospective ; aucun commentaire n\'est rattaché à une '
                        . 'personne.',
                    false
                )
            ),
        ];
    }
}
