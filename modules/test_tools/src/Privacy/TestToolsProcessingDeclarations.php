<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\TestTools\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the test tools process (docs/privacy/inventory.md, « test_tools »).
 * The sandbox is bounded by a number of messages, not a duration
 * (Service\MailSandboxService::purge(), every day): said as it is.
 */
final class TestToolsProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'test_tools';
    }

    public function privacyDocument(): ?string
    {
        return null;
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'mail_sandbox',
                'Bac à sable des courriels d\'une installation de test',
                'Retenir les courriels qu\'une installation de test enverrait, pour les vérifier sans qu\'ils '
                    . 'partent.',
                [DataSubjectCategory::Member, DataSubjectCategory::AccountHolder, DataSubjectCategory::ThirdParty],
                ['Destinataire et copie, chiffrés ; objet, texte et pièces jointes du courriel, chiffrés'],
                'Les courriels que le site envoie',
                ['Les administrateurs de l\'installation de test'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Seuls les derniers courriels sont gardés, dans la limite du réglage « Messages capturés '
                        . 'conservés » (500 par défaut) ; les plus anciens sont supprimés chaque jour, avec leurs '
                        . 'fichiers.',
                    true
                )
            ),
        ];
    }
}
