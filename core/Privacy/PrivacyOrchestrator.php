<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

use Core\Config\SettingService;

/**
 * The core's side of the RGPD contract: it asks the providers and assembles
 * their answers (roadmap IT-02). The only caller a provider ever answers.
 *
 * - {@see processings()} — what the site does, for the notice and the
 *   register: the core and the ENABLED modules. Carries no person's data,
 *   so the public `/rgpd` page may read it without a session.
 * - {@see export()} — what the site holds on one person: EVERY module on
 *   disk. A `superadmin` route or a task only (IT-11).
 * - {@see erasurePreview()} — what erasing one person would do: every
 *   module on disk, in rounds until the business references settle (D4).
 *   A `superadmin` route or a task only (IT-04, IT-11).
 *
 * Executing an erasure is NOT here: that is the engine of IT-04, which
 * opens the transaction, previews again inside it, calls `erase()` with
 * an {@see ErasurePlan} per module (the core's provider last, since its
 * rows are what the modules' keys point at), journals, and deletes the
 * files once committed.
 *
 * A provider that throws does not stop the others: its module becomes a
 * {@see ProviderFailure} (the exception's class, never its message), and
 * the report says it is incomplete. Every call into a provider is inside
 * that boundary: the module id comes from the registry's key, checked
 * once when the provider was built, never from asking the provider again.
 */
final class PrivacyOrchestrator
{
    /**
     * A safety stop, not a sufficiency argument: far beyond any chain of
     * records the modules hold (a booking, its mail, its attachments), and
     * low enough that a provider looping on new references costs a moment.
     */
    public const MAX_ROUNDS = 64;

    public function __construct(
        private readonly PrivacyProviderRegistry $registry,
        private readonly SettingService $settings
    ) {
    }

    public function processings(): ProcessingOverview
    {
        $modules = [];
        $failures = $this->registry->declarationFailures();
        foreach ($this->registry->declarationProviders() as $key => $provider) {
            $moduleId = self::moduleIdOf($key);
            try {
                $declarations = self::checkedDeclarations($provider->processingDeclarations());
                $document = $provider->privacyDocument();
            } catch (\Throwable $e) {
                $failures[] = $this->failure($moduleId, $e);
                continue;
            }
            $modules[] = new ModuleProcessings(
                $moduleId,
                $this->registry->moduleName($moduleId),
                $document,
                $declarations
            );
        }

        return new ProcessingOverview($modules, $failures);
    }

    /**
     * $declaration's retention sentence with the duration in force: the
     * value of its setting, read in its module's scope, or the declared
     * default when the setting is empty or unreadable.
     */
    public function retentionText(string $moduleId, ProcessingDeclaration $declaration): string
    {
        $rule = $declaration->retention;
        if ($rule->settingKey === null) {
            return $rule->describe();
        }
        $value = $this->settings->get(
            $rule->settingKey,
            $moduleId === PrivacyProviderRegistry::CORE_MODULE_ID ? null : $moduleId
        );

        return $rule->describe(is_scalar($value) ? (string) $value : null);
    }

    public function export(PrivacySubject $subject): PersonalDataReport
    {
        self::assertSubject($subject);

        $modules = [];
        $failures = [...$this->registry->dataFailures(), ...$this->subjectFailures($subject)];
        foreach ($this->registry->dataProviders() as $key => $provider) {
            $moduleId = self::moduleIdOf($key);
            try {
                $export = $provider->export($subject);
            } catch (\Throwable $e) {
                $failures[] = $this->failure($moduleId, $e);
                continue;
            }
            if (!$export->isEmpty()) {
                $modules[] = new ModulePersonalData($moduleId, $this->registry->moduleName($moduleId), $export);
            }
        }

        return new PersonalDataReport($modules, $failures);
    }

    /**
     * Ask every provider what erasing $subject would do, writing nothing.
     *
     * In rounds (D4): the first with the context as given, each next one
     * with the business references the previous round's previews delete,
     * until a round adds none. A module whose rows hang off another module's
     * record (inbound mail's messages under a booking) thus counts them
     * whether or not the module owning the record is enabled.
     *
     * The rounds run until one adds no reference. The number of providers
     * is NOT a bound: each round follows one more link of a chain, and a
     * chain may pass through the same provider several times (a record
     * found through a record found through a record). {@see MAX_ROUNDS} is
     * only a safety stop against a provider that invents a new reference on
     * every round; reaching it while the references still grow makes the
     * report say it is incomplete.
     */
    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreviewReport
    {
        self::assertSubject($subject);

        $providers = $this->registry->dataProviders();
        $registryFailures = [...$this->registry->dataFailures(), ...$this->subjectFailures($subject)];
        $modules = [];
        $failures = $registryFailures;

        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            $modules = [];
            $failures = $registryFailures;
            $references = [];
            foreach ($providers as $key => $provider) {
                $moduleId = self::moduleIdOf($key);
                try {
                    $preview = $provider->erasurePreview($subject, $context);
                } catch (\Throwable $e) {
                    $failures[] = $this->failure($moduleId, $e);
                    continue;
                }
                array_push($references, ...$preview->deletedReferences);
                if (!$preview->isNothing()) {
                    $modules[] = new ModuleErasurePreview($moduleId, $this->registry->moduleName($moduleId), $preview);
                }
            }

            $next = $context->withDeletedReferences($references);
            if (count($next->deletedReferences()) === count($context->deletedReferences())) {
                return new ErasurePreviewReport($modules, $failures, $context);
            }
            $context = $next;
        }

        $failures[] = new ProviderFailure('*', 'Modules', ProviderFailure::REFERENCES_NOT_SETTLED);

        return new ErasurePreviewReport($modules, $failures, $context);
    }

    /**
     * What the subject itself lacks, said like a provider's failure so the
     * report reads as incomplete: a year whose name and birth date did not
     * decrypt, or an account whose address did not, leaves a key no module
     * can look up.
     *
     * @return list<ProviderFailure>
     */
    private function subjectFailures(PrivacySubject $subject): array
    {
        if ($subject->isComplete()) {
            return [];
        }
        $core = PrivacyProviderRegistry::CORE_MODULE_ID;

        return [new ProviderFailure($core, $this->registry->moduleName($core), ProviderFailure::SUBJECT_INCOMPLETE)];
    }

    /**
     * A registry key back to the module id it is: PHP turns a numeric string
     * key into an int, and an id of digits must still read as a string.
     */
    private static function moduleIdOf(int|string $key): string
    {
        return (string) $key;
    }

    private function failure(string $moduleId, \Throwable $e): ProviderFailure
    {
        return new ProviderFailure(
            $moduleId,
            $this->registry->moduleName($moduleId),
            ProviderFailure::PROVIDER_FAILED,
            $e::class
        );
    }

    /**
     * The interface's promise, checked: a non-empty list of
     * {@see ProcessingDeclaration}. PHP's `array` return type lets anything
     * through, and an empty or foreign list would read as a complete
     * overview that describes nothing. Thrown inside the provider's boundary,
     * so it becomes that module's {@see ProviderFailure}.
     *
     * @param array<mixed> $declarations
     * @return list<ProcessingDeclaration>
     */
    private static function checkedDeclarations(array $declarations): array
    {
        if ($declarations === [] || !array_is_list($declarations)) {
            throw new \UnexpectedValueException('A processing declaration provider declares a non-empty list.');
        }
        foreach ($declarations as $declaration) {
            if (!$declaration instanceof ProcessingDeclaration) {
                throw new \UnexpectedValueException('Processing declarations are ProcessingDeclaration values only.');
            }
        }

        return $declarations;
    }

    private static function assertSubject(PrivacySubject $subject): void
    {
        if ($subject->isEmpty()) {
            throw new \InvalidArgumentException('A privacy subject with no key designates nobody.');
        }
    }
}
