<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Fixtures;

use Core\Privacy\BusinessReference;
use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;

/**
 * A module that owns a business record (a « booking ») and deletes it with
 * the person — the role rental plays for inbound mail.
 */
final class OwnerDataProvider implements PersonalDataProvider
{
    public function __construct(public readonly TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'owner';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport([new PersonalDataBlock('Réservations', [['Numéro' => '42']])]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        return new ErasurePreview(
            [new ErasurePreviewLine('bookings', 'Réservations', ErasureAction::Delete, 1)],
            [new BusinessReference('booking', '42')]
        );
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        return ErasureResult::nothing();
    }
}
