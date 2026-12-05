<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SupportDashboard\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Modules\SupportDashboard\Repository\SupportTicketRepository;

/**
 * What the maintainer's support desk processes (docs/privacy/inventory.md,
 * « support_dashboard »). Both durations are the code's own constants,
 * applied every day by Task\PurgeTicketsHandler.
 */
final class SupportProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'support_dashboard';
    }

    public function privacyDocument(): ?string
    {
        return null;
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'support_tickets',
                'Demandes de support reçues d\'autres installations',
                'Répondre aux demandes de support des responsables d\'autres sites ScoutMagic et retrouver un '
                    . 'problème déjà rencontré.',
                [DataSubjectCategory::ThirdParty],
                [
                    'Adresse de contact, description du problème et réponse, chiffrées',
                    'Archive de diagnostic jointe, chiffrée',
                ],
                'Le responsable de l\'installation qui envoie la demande',
                ['Le mainteneur de ScoutMagic'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fixed(
                    SupportTicketRepository::TICKET_RETENTION_DAYS,
                    RetentionUnit::Days,
                    'Une demande est supprimée {duration} après son envoi ; son archive de diagnostic au plus tard '
                        . 'un an après, ou trois mois après la clôture.'
                )
            ),
        ];
    }
}
