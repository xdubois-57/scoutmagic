<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;

/**
 * What the gallery processes (docs/privacy/inventory.md, « gallery »).
 * Nothing purges a photo; the download traces go after two hours, at the
 * daily pass of Task\PurgeZipDownloadsHandler.
 */
final class GalleryProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'gallery';
    }

    public function privacyDocument(): string
    {
        return 'modules/gallery/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'activity_photos',
                'Photos et vidéos des activités',
                'Partager avec les membres et les familles les photos et vidéos des activités, dans des albums dont '
                    . 'l\'unité choisit la visibilité.',
                [DataSubjectCategory::Member, DataSubjectCategory::Staff],
                ['Photos et vidéos où l\'on peut reconnaître une personne', 'Compte qui a créé l\'album'],
                'Le staff, qui dépose les photos',
                ['Les personnes à qui l\'album est visible'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Conservées tant que l\'unité ne les supprime pas ; une photo est retirée sur demande.',
                    false
                ),
                'Le partage dans les espaces réservés aux membres ; toute publication publique demande l\'accord '
                    . 'des personnes concernées. Chacun peut s\'opposer au partage d\'une photo.'
            ),
            new ProcessingDeclaration(
                'album_downloads',
                'Limite des téléchargements d\'albums',
                'Limiter le nombre d\'albums qu\'un compte télécharge en une heure.',
                [DataSubjectCategory::AccountHolder],
                ['Compte qui télécharge un album et heure du téléchargement'],
                'Le site',
                ['Personne : la trace ne sert qu\'au calcul de la limite'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fixed(2, RetentionUnit::Hours, 'Supprimée {duration} après le téléchargement, au plus '
                    . 'tard à la passe quotidienne suivante.')
            ),
        ];
    }
}
