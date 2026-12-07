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
use Core\Privacy\RetentionUnit;

/**
 * What the SOS Staff d'U module processes (docs/privacy/inventory.md,
 * « sos_staff »). The duties older than a year are removed every day by
 * the scheduled task `purge_oncall` (`Task\PurgeOnCallHandler`, issue
 * #1681, which calls `OnCallService::cleanupOlderThanOneYear()`), and
 * again whenever an administrator saves a month. The year is a constant
 * of that method, not a setting: the rule is a fixed, enforced one.
 */
final class SosStaffProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'sos_staff';
    }

    public function privacyDocument(): string
    {
        return 'modules/sos_staff/PRIVACY.md';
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
                RetentionRule::fixed(
                    1,
                    RetentionUnit::Years,
                    'Une garde est supprimée {duration} après sa date, par une tâche quotidienne ; '
                        . 'au plus tard avec la fiche du membre.'
                )
            ),
        ];
    }
}
