<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Social\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the social sharing processes (docs/privacy/inventory.md, « social »).
 * The history of publications is never purged; the ephemeral card images
 * are, at their expiry (Task\PurgeCardsHandler).
 */
final class SocialProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'social';
    }

    public function privacyDocument(): string
    {
        return 'modules/social/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'social_publications',
                'Publication sur les réseaux sociaux de l\'unité',
                'Partager sur la page Facebook ou Instagram de l\'unité un album, un article ou une communication, '
                    . 'et garder la trace de ce qui est parti.',
                [DataSubjectCategory::Staff, DataSubjectCategory::Member],
                [
                    'Compte qui publie, titre et légende de la publication',
                    'Photos d\'un album partagé, floutées ou non selon le choix fait à la publication',
                ],
                'Le staff qui publie ; les albums et articles du site',
                ['Meta Platforms Ireland Limited (Facebook, Instagram)', 'Le public de la page de l\'unité'],
                // Inventory: consent for a public publication (roadmap decision).
                [LegalBasis::Consent],
                RetentionRule::described(
                    'L\'historique des publications est gardé tant que l\'unité ne le supprime pas ; ce qui est '
                        . 'paru chez Meta y reste jusqu\'à ce que l\'unité le retire de sa page.',
                    false
                )
            ),
        ];
    }
}
