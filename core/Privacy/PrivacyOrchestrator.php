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
 * the report says it is incomplete.
 */
final class PrivacyOrchestrator
{
    public function __construct(
        private readonly PrivacyProviderRegistry $registry,
        private readonly SettingService $settings
    ) {
    }

    public function processings(): ProcessingOverview
    {
        $modules = [];
        $failures = $this->registry->declarationFailures();
        foreach ($this->registry->declarationProviders() as $provider) {
            $moduleId = $provider->moduleId();
            try {
                $declarations = $provider->processingDeclarations();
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
        $failures = $this->registry->dataFailures();
        foreach ($this->registry->dataProviders() as $provider) {
            $moduleId = $provider->moduleId();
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
     * whether or not the module owning the record is enabled. The rounds
     * are bounded by the number of providers plus one — the references only
     * grow, so a provider set that has not settled by then never will, and
     * the report says so.
     */
    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreviewReport
    {
        self::assertSubject($subject);

        $providers = $this->registry->dataProviders();
        $registryFailures = $this->registry->dataFailures();
        $rounds = count($providers) + 1;
        $modules = [];
        $failures = $registryFailures;

        for ($round = 1; $round <= $rounds; $round++) {
            $modules = [];
            $failures = $registryFailures;
            $references = [];
            foreach ($providers as $provider) {
                $moduleId = $provider->moduleId();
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

    private function failure(string $moduleId, \Throwable $e): ProviderFailure
    {
        return new ProviderFailure(
            $moduleId,
            $this->registry->moduleName($moduleId),
            ProviderFailure::PROVIDER_FAILED,
            $e::class
        );
    }

    private static function assertSubject(PrivacySubject $subject): void
    {
        if ($subject->isEmpty()) {
            throw new \InvalidArgumentException('A privacy subject with no key designates nobody.');
        }
    }
}
