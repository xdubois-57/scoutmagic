<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Trombinoscope\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Modules\Trombinoscope\Service\TrombinoscopePdfService;

/**
 * What the staff wall processes (docs/privacy/inventory.md,
 * « trombinoscope »). It reads the members' records and keeps only the
 * printable sheet, at most seven days (Service\TrombinoscopePdfService).
 */
final class TrombinoscopeProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'trombinoscope';
    }

    public function privacyDocument(): string
    {
        return 'modules/trombinoscope/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'staff_wall',
                'Trombinoscope du staff',
                'Montrer aux familles et au staff qui encadre chaque section, avec sa photo.',
                [DataSubjectCategory::Staff],
                [
                    'Nom, totem, fonction et photo des animateurs',
                    'Téléphone et adresse e-mail des cadres, si l\'unité l\'a choisi',
                ],
                'Les fiches des membres',
                ['Les membres connectés de l\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fixed(
                    TrombinoscopePdfService::CACHE_TTL_DAYS,
                    RetentionUnit::Days,
                    'Rien n\'est gardé en propre, sauf la version imprimable, conservée {duration} au plus sur le '
                        . 'serveur.'
                )
            ),
        ];
    }
}
