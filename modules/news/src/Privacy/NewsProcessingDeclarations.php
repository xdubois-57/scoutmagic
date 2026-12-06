<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the news module processes (docs/privacy/inventory.md, « news »).
 * Nothing purges an article; a response goes with its article.
 */
final class NewsProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'news';
    }

    public function privacyDocument(): string
    {
        return 'modules/news/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'articles',
                'Actualités',
                'Informer les familles et le public de la vie de l\'unité.',
                [DataSubjectCategory::Staff],
                ['Auteur de l\'actualité', 'Texte et photo de l\'actualité, qui peuvent nommer une personne'],
                'Le staff',
                ['Les visiteurs du site, selon la visibilité choisie pour l\'actualité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Tant que l\'unité ne supprime pas l\'actualité ; le nom de l\'auteur est retiré quand son compte '
                        . 'est effacé.',
                    false
                )
            ),
            new ProcessingDeclaration(
                'event_forms',
                'Inscriptions à un évènement et billets',
                'Recevoir les inscriptions à un évènement annoncé par une actualité, en suivre le paiement et '
                    . 'contrôler les billets à l\'entrée.',
                [DataSubjectCategory::AccountHolder, DataSubjectCategory::Member, DataSubjectCategory::ThirdParty],
                [
                    'Adresse e-mail de contact',
                    'Réponses aux questions du formulaire',
                    'Référence du billet et passage à l\'entrée',
                ],
                'La personne qui remplit le formulaire',
                ['Le staff qui gère l\'évènement', 'L\'adresse choisie pour recevoir le résumé quotidien des réponses'],
                [LegalBasis::Contract],
                RetentionRule::described(
                    'Avec l\'actualité : les réponses sont supprimées quand l\'unité supprime l\'actualité.',
                    false
                )
            ),
        ];
    }
}
