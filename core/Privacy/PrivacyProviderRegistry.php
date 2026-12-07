<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CoreProcessingDeclarations;
use Core\Scheduler\TaskContext;

/**
 * The RGPD providers, built by the core from the manifests (D4).
 *
 * **Two selections, and they differ on purpose** (roadmap IT-02):
 *
 * - {@see declarationProviders()} — the core and the ENABLED modules: the
 *   notice and the register describe what the site does;
 * - {@see dataProviders()} — the core and EVERY module on disk, enabled or
 *   not, shown on this installation or not: a disabled module keeps its
 *   tables (the whole declared schema is migrated, AGENTS.md § Database),
 *   and a person erased must not survive in one.
 *
 * **One list in every composition root, by construction.** The registry is
 * reached through the scheduler's `TaskContext`
 * ({@see TaskContext::privacy()}), which `public/scheduler-bootstrap.php`
 * builds identically for `public/index.php` and `public/cron.php`, handing
 * it the module manager as {@see ModulePrivacySource}. No module block adds
 * a line anywhere, so the purge of IT-04, which runs under cron, cannot miss
 * a provider the page has. `Tests\Core\Privacy\PrivacyCompositionParityTest`
 * pins it.
 *
 * Every provider is instantiated with that `TaskContext` as its sole
 * constructor argument — connection, encryption, settings, storage path —
 * the way a task handler is resolved from its manifest. Instantiation is
 * lazy: nothing is built until a selection is asked for, so the pages that
 * never touch the RGPD pay nothing.
 *
 * Nothing here is silent: a declared class that is missing, does not
 * implement its interface, throws when loaded, built or asked its module id,
 * or answers under another module id, a manifest that cannot be read, and a
 * module source that throws while listing the modules (the module registry
 * table unreadable, say), each become a
 * {@see ProviderFailure}. The core's own providers pass through the same
 * boundary, whether injected or built here.
 *
 * **Both selections are keyed by the module id checked here**, once, inside
 * that boundary: the orchestrator reads the key and never asks a provider
 * its module id again — a `moduleId()` that answered once and throws the
 * next time would otherwise take the whole report down.
 *
 * @internal reached through {@see PrivacyOrchestrator} only — a provider
 *           hands a person's data to the orchestrator and to nobody else
 */
final class PrivacyProviderRegistry
{
    public const CORE_MODULE_ID = 'core';

    public const CORE_MODULE_NAME = 'Cœur du site';

    /** @var array<string, ProcessingDeclarationProvider>|null module id => provider */
    private ?array $declarationProviders = null;

    /** @var list<ProviderFailure> */
    private array $declarationFailures = [];

    /** @var array<string, PersonalDataProvider>|null module id => provider */
    private ?array $dataProviders = null;

    /** @var list<ProviderFailure> */
    private array $dataFailures = [];

    /** @var array<string, string> module id => name */
    private array $moduleNames = [self::CORE_MODULE_ID => self::CORE_MODULE_NAME];

    /** @var list<ModulePrivacyEntry>|null */
    private ?array $entries = null;

    /** Set when the module source threw while listing the modules. */
    private ?ProviderFailure $entriesFailure = null;

    /**
     * @param ModulePrivacySource|null $source null only for a context built
     *        without one (a test double, a fallback context): only the core
     *        answers then, and the report says so
     *        ({@see ProviderFailure::NO_MODULE_SOURCE})
     * @param ProcessingDeclarationProvider|null $coreDeclarations the core's
     *        own, built from the context when omitted (tests replace it)
     * @param PersonalDataProvider|null $coreData likewise
     */
    public function __construct(
        private readonly ?ModulePrivacySource $source,
        private readonly TaskContext $context,
        private readonly ?ProcessingDeclarationProvider $coreDeclarations = null,
        private readonly ?PersonalDataProvider $coreData = null
    ) {
    }

    /**
     * The core's declarations, then each enabled module's, in module id order.
     *
     * @return array<string, ProcessingDeclarationProvider> keyed by the module
     *         id each provider was checked to answer under
     */
    public function declarationProviders(): array
    {
        if ($this->declarationProviders !== null) {
            return $this->declarationProviders;
        }

        $providers = [];
        $failures = $this->sourceFailures();
        $core = $this->checkedCore(
            fn(): ProcessingDeclarationProvider => $this->coreDeclarations ?? new CoreProcessingDeclarations(),
            $failures
        );
        if ($core instanceof ProcessingDeclarationProvider) {
            $providers[self::CORE_MODULE_ID] = $core;
        }
        foreach ($this->entries() as $entry) {
            // Unreadable first: a manifest that cannot be read is never in
            // the loaded set, so asking "enabled?" first would drop it in
            // silence and the register would look complete without it.
            if ($entry->unreadable) {
                $failures[] = self::unreadable($entry);
                continue;
            }
            if (!$entry->enabled) {
                continue;
            }
            if ($entry->declarationsClass === null) {
                continue;
            }
            $provider = $this->instantiate(
                $entry,
                $entry->declarationsClass,
                ProcessingDeclarationProvider::class,
                $failures
            );
            if ($provider instanceof ProcessingDeclarationProvider) {
                $providers[$entry->moduleId] = $provider;
            }
        }

        $this->declarationFailures = $failures;

        return $this->declarationProviders = $providers;
    }

    /**
     * The core's data provider, then every module's on disk, enabled or not.
     *
     * @return array<string, PersonalDataProvider> keyed by the module id each
     *         provider was checked to answer under
     */
    public function dataProviders(): array
    {
        if ($this->dataProviders !== null) {
            return $this->dataProviders;
        }

        $providers = [];
        $failures = $this->sourceFailures();
        $core = $this->checkedCore(
            fn(): PersonalDataProvider => $this->coreData ?? CorePersonalDataProvider::fromContext($this->context),
            $failures
        );
        if ($core instanceof PersonalDataProvider) {
            $providers[self::CORE_MODULE_ID] = $core;
        }
        foreach ($this->entries() as $entry) {
            if ($entry->unreadable) {
                $failures[] = self::unreadable($entry);
                continue;
            }
            if ($entry->dataProviderClass === null) {
                continue;
            }
            $provider = $this->instantiate($entry, $entry->dataProviderClass, PersonalDataProvider::class, $failures);
            if ($provider instanceof PersonalDataProvider) {
                $providers[$entry->moduleId] = $provider;
            }
        }

        $this->dataFailures = $failures;

        return $this->dataProviders = $providers;
    }

    /** @return list<ProviderFailure> what {@see declarationProviders()} could not build */
    public function declarationFailures(): array
    {
        $this->declarationProviders();

        return $this->declarationFailures;
    }

    /** @return list<ProviderFailure> what {@see dataProviders()} could not build */
    public function dataFailures(): array
    {
        $this->dataProviders();

        return $this->dataFailures;
    }

    /** The name a module's manifest gives it, for the screens; its id when unknown. */
    public function moduleName(string $moduleId): string
    {
        $this->entries();

        return $this->moduleNames[$moduleId] ?? $moduleId;
    }

    /**
     * The modules' entries, sorted. A source that throws is a failure of the
     * whole module list ({@see sourceFailures()}), never an exception: the
     * core still answers, and the report says it is the only one that did.
     *
     * @return list<ModulePrivacyEntry>
     */
    private function entries(): array
    {
        if ($this->entries === null) {
            try {
                $this->entries = $this->source?->modulePrivacyEntries() ?? [];
            } catch (\Throwable $e) {
                $this->entries = [];
                $this->entriesFailure = new ProviderFailure(
                    '*',
                    'Modules',
                    ProviderFailure::NO_MODULE_SOURCE,
                    $e::class
                );
            }
            usort(
                $this->entries,
                static fn(ModulePrivacyEntry $a, ModulePrivacyEntry $b): int => $a->moduleId <=> $b->moduleId
            );
            foreach ($this->entries as $entry) {
                $this->moduleNames[$entry->moduleId] = $entry->moduleName;
            }
        }

        return $this->entries;
    }

    private static function unreadable(ModulePrivacyEntry $entry): ProviderFailure
    {
        return new ProviderFailure($entry->moduleId, $entry->moduleName, ProviderFailure::UNREADABLE_MANIFEST);
    }

    /**
     * No source at all, or one that threw while listing the modules: either
     * way, only the core answered.
     *
     * @return list<ProviderFailure>
     */
    private function sourceFailures(): array
    {
        $this->entries();
        if ($this->entriesFailure !== null) {
            return [$this->entriesFailure];
        }

        return $this->source === null
            ? [new ProviderFailure('*', 'Modules', ProviderFailure::NO_MODULE_SOURCE)]
            : [];
    }

    /**
     * The core's provider, through the boundary a module's goes through:
     * building it (the data provider reads the context) and asking its
     * module id are code like any other, and a failure there is the core's
     * {@see ProviderFailure}, not an exception that takes the modules down.
     *
     * @param \Closure(): (ProcessingDeclarationProvider|PersonalDataProvider) $build
     * @param list<ProviderFailure> $failures
     */
    private function checkedCore(
        \Closure $build,
        array &$failures
    ): ProcessingDeclarationProvider|PersonalDataProvider|null {
        try {
            $provider = $build();
            $moduleId = $provider->moduleId();
        } catch (\Throwable $e) {
            $failures[] = new ProviderFailure(
                self::CORE_MODULE_ID,
                self::CORE_MODULE_NAME,
                ProviderFailure::CONSTRUCTION_FAILED,
                $e::class
            );

            return null;
        }
        if ($moduleId !== self::CORE_MODULE_ID) {
            $failures[] = new ProviderFailure(
                self::CORE_MODULE_ID,
                self::CORE_MODULE_NAME,
                ProviderFailure::MODULE_MISMATCH
            );

            return null;
        }

        return $provider;
    }

    /**
     * @param class-string<ProcessingDeclarationProvider>|class-string<PersonalDataProvider> $interface
     * @param list<ProviderFailure> $failures
     */
    private function instantiate(
        ModulePrivacyEntry $entry,
        string $class,
        string $interface,
        array &$failures
    ): ProcessingDeclarationProvider|PersonalDataProvider|null
    {
        // One boundary around everything that runs the module's code:
        // autoloading the class (a parent class that is gone throws there),
        // building it, and asking its module id. Whatever throws in any of
        // them is a failure in the report, never an exception that takes the
        // other modules' answers down with it.
        try {
            if (!class_exists($class)) {
                $failures[] = new ProviderFailure($entry->moduleId, $entry->moduleName, ProviderFailure::MISSING_CLASS);

                return null;
            }
            if (!is_subclass_of($class, $interface)) {
                $failures[] = new ProviderFailure(
                    $entry->moduleId,
                    $entry->moduleName,
                    ProviderFailure::WRONG_INTERFACE
                );

                return null;
            }
            $provider = new $class($this->context);
            $moduleId = $provider->moduleId();
        } catch (\Throwable $e) {
            $failures[] = new ProviderFailure(
                $entry->moduleId,
                $entry->moduleName,
                ProviderFailure::CONSTRUCTION_FAILED,
                $e::class
            );

            return null;
        }
        if ($moduleId !== $entry->moduleId) {
            $failures[] = new ProviderFailure($entry->moduleId, $entry->moduleName, ProviderFailure::MODULE_MISMATCH);

            return null;
        }

        return $provider;
    }
}
