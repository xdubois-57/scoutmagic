<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\UsageStats\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Modules\UsageStats\Retention;

/**
 * What the usage statistics process (docs/privacy/inventory.md,
 * « usage_stats »): a counter per month, route pattern and audience —
 * never a visitor, never an identifier (schema.sql). Declared so the
 * register says it; no personal data provider, there being nobody to find.
 */
final class UsageStatsProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'usage_stats';
    }

    public function privacyDocument(): string
    {
        return 'modules/usage_stats/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'page_counters',
                'Mesure de fréquentation',
                'Savoir quelles pages du site sont utilisées, mois par mois, sans savoir par qui.',
                [DataSubjectCategory::Member, DataSubjectCategory::AccountHolder],
                ['Un compteur par mois, par page et par type de visiteur (anonyme, connecté, staff) ; aucun '
                    . 'identifiant'],
                'Les visites du site',
                ['Le staff de l\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fixed(
                    Retention::SCOUT_YEARS_KEPT,
                    RetentionUnit::ScoutYears,
                    'Les compteurs sont gardés {duration}, l\'année en cours comprise.'
                )
            ),
        ];
    }
}
