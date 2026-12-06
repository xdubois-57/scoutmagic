<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Fees\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the fees module processes (docs/privacy/inventory.md, « fees »).
 * The roster snapshots it compares against are the core's (declared with
 * the Desk imports); nothing purges an invoice or a set-aside household.
 */
final class FeesProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'fees';
    }

    public function privacyDocument(): string
    {
        return 'modules/fees/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'fee_check',
                'Vérification des cotisations',
                'Vérifier que la facture de cotisations de la fédération correspond aux membres de l\'unité et que '
                    . 'chaque famille paie le bon tarif.',
                [DataSubjectCategory::Member],
                [
                    'Membres facturés par la fédération, ligne par ligne',
                    'Composition du foyer et tarif appliqué',
                    'Raison pour laquelle le Staff d\'unité met un foyer de côté dans la vérification',
                ],
                'La facture de la fédération Les Scouts ; Desk pour les membres ; le Staff d\'unité',
                ['Le Staff d\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Les factures restent ; ce qui désigne un membre est effacé avec sa fiche.',
                    false
                )
            ),
        ];
    }
}
