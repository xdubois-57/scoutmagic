<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\LlmConnector\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the AI connector processes (docs/privacy/inventory.md,
 * « llm_connector »; D4 of the chantier): it stores nobody — its tables
 * hold the unit's provider keys — but it hands to the configured provider
 * the text other modules give it. So it declares that transfer, and has no
 * personal data provider: there is nothing of a person here to copy or
 * erase.
 */
final class LlmConnectorProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'llm_connector';
    }

    public function privacyDocument(): string
    {
        return 'modules/llm_connector/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'ai_assistance',
                'Assistance par intelligence artificielle',
                'Confier à un fournisseur d\'intelligence artificielle, choisi par l\'unité, le texte que d\'autres '
                    . 'modules lui soumettent : analyse du courrier reçu, lecture d\'un justificatif, résumé d\'une '
                    . 'rétrospective, aide à la rédaction.',
                [DataSubjectCategory::Member, DataSubjectCategory::Staff, DataSubjectCategory::ThirdParty],
                ['Le texte ou le document soumis, qui peut contenir des noms, des adresses ou des montants'],
                'Les modules qui font appel à l\'assistance',
                [
                    'Le fournisseur d\'intelligence artificielle configuré, '
                        . 'qui peut être situé hors de l\'Union européenne',
                ],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Le site ne garde rien de ce qu\'il transmet ; la conservation chez le fournisseur dépend de son '
                        . 'contrat.',
                    false
                )
            ),
        ];
    }
}
