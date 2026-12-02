<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Fixtures;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Core\Scheduler\TaskContext;

final class OwnerProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'owner';
    }

    public function privacyDocument(): ?string
    {
        return 'docs/privacy/owner.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'bookings',
                'Réservations',
                'Louer le local.',
                [DataSubjectCategory::ThirdParty],
                ['Nom', 'Adresse e-mail'],
                'Le locataire',
                ['Le Staff d\'unité'],
                [LegalBasis::Contract],
                RetentionRule::fromSetting('booking_retention_months', 18, RetentionUnit::Months, '{duration} après la location.')
            ),
        ];
    }
}
