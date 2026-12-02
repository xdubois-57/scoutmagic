<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the SOS Staff d'U module processes (docs/privacy/inventory.md,
 * « sos_staff »). The year-old duties are removed only when an
 * administrator saves a month (`OnCallService::cleanupOlderThanOneYear()`,
 * called by the admin controller, no task): the rule says « not enforced »
 * rather than promise a purge that may never run.
 */
final class SosStaffProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'sos_staff';
    }

    public function privacyDocument(): ?string
    {
        return null;
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'on_call',
                'Garde du numéro d\'urgence du Staff d\'unité',
                'Renvoyer le numéro d\'urgence de l\'unité vers l\'animateur de garde.',
                [DataSubjectCategory::Staff],
                [
                    'Jours de garde et d\'indisponibilité de chaque animateur',
                    'Numéro de GSM de l\'animateur de garde, vers lequel les appels sont renvoyés',
                ],
                'Le Staff d\'unité, qui planifie les gardes ; Desk pour le numéro de GSM',
                ['Le Staff d\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Les gardes de plus d\'un an sont supprimées quand le Staff d\'unité enregistre un nouveau mois ; '
                        . 'au plus tard avec la fiche du membre.',
                    false
                )
            ),
        ];
    }
}
