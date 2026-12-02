<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Fixtures;

use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;

/**
 * A module whose rows hang off another module's record and hold no key of
 * the person themselves — the role inbound mail plays under a booking.
 * Sorted BEFORE `owner`, so it is asked first and only learns of the
 * booking in a later round.
 */
final class ConsumerDataProvider implements PersonalDataProvider
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'consumer';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return PersonalDataExport::none();
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $bookings = $context->deletedReferencesOf('booking');

        return new ErasurePreview([
            new ErasurePreviewLine('messages', 'Messages des réservations', ErasureAction::Delete, 3 * count($bookings)),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        return ErasureResult::nothing();
    }
}
