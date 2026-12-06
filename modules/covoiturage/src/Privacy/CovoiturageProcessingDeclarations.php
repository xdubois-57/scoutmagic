<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Modules\Covoiturage\Service\CarpoolBoard;

/**
 * What the carpools process (docs/privacy/inventory.md, « covoiturage »).
 * The duration is the purge's (Task\PurgeCarpoolsHandler).
 */
final class CovoiturageProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'covoiturage';
    }

    public function privacyDocument(): string
    {
        return 'modules/covoiturage/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'carpools',
                'Covoiturage',
                'Permettre aux familles de proposer et de demander des places pour se rendre à une activité.',
                [DataSubjectCategory::AccountHolder, DataSubjectCategory::Member],
                [
                    'Nom et téléphone du conducteur ou du demandeur',
                    'Noms des passagers, souvent des enfants',
                    'Note du conducteur, lieu de départ ou d\'arrivée',
                ],
                'Les familles',
                ['Les familles connectées qui consultent le covoiturage de l\'activité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    CarpoolBoard::RETENTION_SETTING,
                    CarpoolBoard::DEFAULT_RETENTION_DAYS,
                    RetentionUnit::Days,
                    'Supprimé {duration} après la dernière date du covoiturage.'
                )
            ),
        ];
    }
}
