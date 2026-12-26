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
use Core\Privacy\RetentionActivity;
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

/** A module whose retention activity check crashes (PR #2107 review). */
final class ThrowingActivityDataProvider implements PersonalDataProvider, RetentionActivity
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
        return new PersonalDataExport([]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        throw new \RuntimeException('never called by these tests');
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        throw new \RuntimeException('never called by these tests');
    }

    public function isActiveSince(PrivacySubject $subject, \DateTimeImmutable $since): bool
    {
        throw new \RuntimeException('secret detail that must not reach the journal');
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

/** Builds fine, then throws when asked which module it belongs to. */
final class ThrowingModuleIdDataProvider extends AbstractSilentDataProvider
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        throw new \RuntimeException('secret detail that must not reach a report');
    }
}

/**
 * Answers its module id once — when the registry checks it — and throws on
 * every later call, as it does when asked anything else: whoever asks its
 * id again outside the registry's boundary, to name its failure, takes the
 * whole report down instead.
 */
final class OnceOnlyModuleIdDataProvider extends AbstractSilentDataProvider
{
    private int $calls = 0;

    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        if (++$this->calls > 1) {
            throw new \RuntimeException('secret detail that must not reach a report');
        }

        return 'fickle';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        throw new \RuntimeException('secret detail that must not reach a report');
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        throw new \RuntimeException('secret detail that must not reach a report');
    }
}

/** The same, for the processing declarations. */
final class OnceOnlyModuleIdDeclarations implements \Core\Privacy\ProcessingDeclarationProvider
{
    private int $calls = 0;

    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        if (++$this->calls > 1) {
            throw new \RuntimeException('secret detail that must not reach a report');
        }

        return 'fickle';
    }

    public function processingDeclarations(): array
    {
        throw new \RuntimeException('secret detail that must not reach a report');
    }

    public function privacyDocument(): ?string
    {
        return null;
    }
}

/**
 * Deletes one more record per round, each found only through the one it
 * deleted the round before — a chain longer than the provider count, which
 * settles all the same.
 */
final class ChainedReferencesDataProvider extends AbstractSilentDataProvider
{
    public const LENGTH = 6;

    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'chained';
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $known = count($context->deletedReferencesOf('chain'));
        $references = [];
        for ($link = 1; $link <= min($known + 1, self::LENGTH); $link++) {
            $references[] = new BusinessReference('chain', (string) $link);
        }

        return new ErasurePreview([], $references);
    }
}

/** Declares an empty list of processings: the interface asks for at least one. */
final class EmptyProcessingDeclarations implements \Core\Privacy\ProcessingDeclarationProvider
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'empty';
    }

    public function processingDeclarations(): array
    {
        return [];
    }

    public function privacyDocument(): ?string
    {
        return null;
    }
}

/** Declares something that is not a ProcessingDeclaration. */
final class InvalidProcessingDeclarations implements \Core\Privacy\ProcessingDeclarationProvider
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'invalid';
    }

    /** The very mistake under test: PHP's `array` return type lets it through. */
    public function processingDeclarations(): array
    {
        return ['invalid'];
    }

    public function privacyDocument(): ?string
    {
        return null;
    }
}

/** A module whose rows cite two versions of the privacy policy (IT-06). */
final class CitingDataProvider extends AbstractSilentDataProvider implements \Core\Privacy\CitesPolicyVersions
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'citing';
    }

    public function citedPolicyVersions(): array
    {
        return ['0123456789ab', 'ba9876543210', '0123456789ab'];
    }
}

/** Builds fine, then throws when asked which versions it cites. */
final class ThrowingCitingDataProvider extends AbstractSilentDataProvider implements \Core\Privacy\CitesPolicyVersions
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'unsure';
    }

    public function citedPolicyVersions(): array
    {
        throw new \RuntimeException('the module could not read its bookings');
    }
}
