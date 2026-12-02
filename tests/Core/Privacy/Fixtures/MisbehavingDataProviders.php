<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Fixtures;

use Core\Privacy\BusinessReference;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;

/**
 * Every way a module's provider can let the core down, one class each —
 * declared in this one file and loaded with require_once by the tests,
 * since PSR-4 cannot find more than one class per file.
 */
final class ThrowingDataProvider implements PersonalDataProvider
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'broken';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        throw new \RuntimeException('secret detail that must not reach a report');
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        throw new \RuntimeException('secret detail that must not reach a report');
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        throw new \RuntimeException('never called by these tests');
    }
}

final class MisnamedDataProvider implements PersonalDataProvider
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'someone_else';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return PersonalDataExport::none();
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        return ErasurePreview::none();
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        return ErasureResult::nothing();
    }
}

final class ExplodingConstructorDataProvider implements PersonalDataProvider
{
    public function __construct(TaskContext $context)
    {
        throw new \LogicException('cannot be built');
    }

    public function moduleId(): string
    {
        return 'exploding';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return PersonalDataExport::none();
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        return ErasurePreview::none();
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        return ErasureResult::nothing();
    }
}

final class NotAProvider
{
    public function __construct(TaskContext $context)
    {
    }
}

/** Names a new business reference on every round: the rounds never settle. */
final class EndlessReferencesDataProvider implements PersonalDataProvider
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'endless';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return PersonalDataExport::none();
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        return new ErasurePreview([], [
            new BusinessReference('loop', (string) (count($context->deletedReferences()) + 1)),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        return ErasureResult::nothing();
    }
}
