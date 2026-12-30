<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Module;

use Core\Config\SettingService;
use Core\Cookie\CookieConsentService;
use Core\Exception\UserFacingMessage;
use Core\Http\Router;
use Core\Journal\JournalService;
use Core\Mail\Template\EmailTemplateRegistry;
use Core\Notification\NotificationService;
use Core\Offline\OfflineWhitelist;
use Core\View\MenuBuilder;

class ModuleManager implements \Core\Privacy\ModulePrivacySource
{
    /** Internal setting remembering which modules the journal already said are held back. */
    public const UNMET_STATE_SETTING = 'module_requirements_unmet_state';

    /** @var array<string, string> module_id::task_key => handler class */
    private array $taskHandlers = [];

    /** @var string[] */
    private array $enabledModuleIds = [];

    /**
     * The same modules, with the name their manifest gives them.
     *
     * Core does not know any module's name and must not learn one; this
     * is the manifests' own answer, kept as they are read. It is what
     * lets a page name a module the way its own menu entry does instead
     * of showing `inbound_mail` to somebody who has only ever seen
     * « Courrier entrant ».
     *
     * @var array<string, string> id => name
     */
    private array $enabledModuleNames = [];

    /** @var array<string, array{name: string, stays: string}> see getEnabledMemberMergeStays() */
    private array $enabledMemberMergeStays = [];

    public function __construct(
        private string $modulesDir,
        private SettingService $settingService,
        private CookieConsentService $cookieConsentService,
        private MenuBuilder $menuBuilder,
        private ModuleRegistryRepository $registryRepo,
        private JournalService $journalService,
        private Router $router,
        private ?NotificationService $notificationService = null,
        private OfflineWhitelist $offlineWhitelist = new OfflineWhitelist(),
        // The named flags that hold for THIS installation
        // (ARCHITECTURE.md §8.49). Resolved once by the composition root
        // via InstallationProfile::resolve(base_url,
        // statistics_destination, server-declared installation_profile)
        // and passed in already decided — this
        // class only ever asks the profile whether a flag holds, and
        // deliberately has no business knowing what a statistics
        // destination or a reference host is.
        private InstallationProfile $installationProfile = new InstallationProfile(),
        // Contextual help aggregation (Core\Help\HelpRegistry,
        // ARCHITECTURE.md §8.64) — same optional-trailing-parameter
        // pattern as $offlineWhitelist above; null (tests, callers that
        // predate help) simply registers no module topics.
        private ?\Core\Help\HelpRegistry $helpRegistry = null,
        // Where parsed manifests are cached between requests (same
        // optional-trailing pattern). Without it, every request re-read
        // and re-validated every module.json on disk — ~190 KB of JSON
        // and ~400 route validations per page view. Entries are keyed on
        // each file's mtime+size, so an edited manifest reparses
        // immediately, dev checkouts included.
        private ?string $manifestCacheDirectory = null,
        // Automatic-e-mail aggregation (Core\Mail\Template\
        // EmailTemplateRegistry) — same optional-trailing-parameter
        // pattern as $helpRegistry above; null (tests, callers that
        // predate the registry) simply registers no module e-mails, and
        // every module goes on sending exactly as it did.
        private ?EmailTemplateRegistry $emailTemplateRegistry = null,
        // The pages offered to search engines (Core\Seo\SeoRegistry,
        // #2191) — same optional-trailing-parameter pattern; null (tests,
        // callers that predate the sitemap) registers no module page.
        private ?\Core\Seo\SeoRegistry $seoRegistry = null
    ) {
    }

    /** @var array<string, array{stamp: string, manifest: ModuleManifest}>|null */
    private ?array $manifestFileCache = null;

    private bool $manifestFileCacheDirty = false;

    /**
     * ModuleManifest::fromFile() behind the per-file cache. A miss (new
     * or edited file) parses and marks the cache for persisting; an
     * invalid manifest still throws exactly like the uncached call, and
     * is never cached. stat() costs one syscall against the read + parse
     * + validation it replaces.
     */
    private function manifestFromFileCached(string $manifestPath): ModuleManifest
    {
        if ($this->manifestCacheDirectory === null) {
            return ModuleManifest::fromFile($manifestPath);
        }

        $this->manifestFileCache ??= $this->readManifestCache();

        $stat = @stat($manifestPath);
        if ($stat === false) {
            return ModuleManifest::fromFile($manifestPath);
        }
        $stamp = $stat['mtime'] . ':' . $stat['size'];

        $entry = $this->manifestFileCache[$manifestPath] ?? null;
        if ($entry !== null && $entry['stamp'] === $stamp) {
            return $entry['manifest'];
        }

        $manifest = ModuleManifest::fromFile($manifestPath);
        $this->manifestFileCache[$manifestPath] = ['stamp' => $stamp, 'manifest' => $manifest];
        $this->manifestFileCacheDirty = true;

        return $manifest;
    }

    /**
     * @return array<string, array{stamp: string, manifest: ModuleManifest}>
     */
    private function readManifestCache(): array
    {
        $data = $this->manifestCacheFile()->read(function (mixed $data): bool {
            if (!is_array($data)) {
                return false;
            }
            foreach ($data as $entry) {
                if (!is_array($entry) || !isset(
                    $entry['stamp'],
                    $entry['manifest']
                ) || !$entry['manifest'] instanceof ModuleManifest
                    || !self::isFullyInitialized($entry['manifest'])) {
                    return false;
                }
            }

            return true;
        });

        /** @var array<string, array{stamp: string, manifest: ModuleManifest}> */
        return is_array($data) ? $data : [];
    }

    /**
     * A manifest serialized by an older release lacks the properties added
     * since: unserialize() leaves them uninitialized — a promoted
     * parameter's default only applies to the constructor — and the first
     * read of one is a fatal error at bootstrap. Such a cache is refused
     * whole and rebuilt from the files, which an upgrade does not always
     * touch (same mtime and size).
     */
    private static function isFullyInitialized(ModuleManifest $manifest): bool
    {
        foreach ((new \ReflectionObject($manifest))->getProperties() as $property) {
            if (!$property->isInitialized($manifest)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Persists only the entries the CURRENT scan touched — a deleted or
     * renamed module's entry would otherwise sit in the file forever,
     * unserialized and re-written on every request.
     *
     * @param string[] $seenPaths the manifest paths this scan resolved
     */
    private function persistManifestCache(array $seenPaths): void
    {
        if ($this->manifestCacheDirectory === null || $this->manifestFileCache === null) {
            return;
        }

        $kept = array_intersect_key($this->manifestFileCache, array_flip($seenPaths));
        if (!$this->manifestFileCacheDirty && count($kept) === count($this->manifestFileCache)) {
            return;
        }
        $this->manifestFileCache = $kept;

        $this->manifestCacheFile()->write($kept);
        $this->manifestFileCacheDirty = false;
    }

    private function manifestCacheFile(): \Core\Cache\SerializedFileCache
    {
        return new \Core\Cache\SerializedFileCache(
            $this->manifestCacheFilePath(),
            [ModuleManifest::class]
        );
    }

    private function manifestCacheFilePath(): string
    {
        return $this->manifestCacheDirectory . '/module-manifests.cache';
    }

    /**
     * The manifest-rejection reasons already written to the PHP error log
     * this process, so a broken module.json produces one line rather than
     * one per discoverModules() call. Static because discoverModules() is
     * called several times per request through different ModuleManager
     * consumers (ConfigModulesController, the support package collector,
     * the statistics payload builder).
     *
     * @var array<string, true>
     */
    private static array $loggedManifestRejections = [];

    private static function logRejectedManifestOnce(string $dir, string $reason): void
    {
        $key = $dir . '|' . $reason;
        if (isset(self::$loggedManifestRejections[$key])) {
            return;
        }
        self::$loggedManifestRejections[$key] = true;

        error_log('ScoutMagic module manifest rejected (' . $dir . '): ' . $reason);
    }

    /**
     * Scan modules/ directory, read each module.json, compare with registry.
     *
     * @return ModuleInfo[]
     */
    public function discoverModules(): array
    {
        $modules = [];
        $registryEntries = $this->registryRepo->findAll();
        $registryMap = [];
        foreach ($registryEntries as $entry) {
            $registryMap[$entry['module_id']] = $entry;
        }

        // Scan disk
        $seenManifestPaths = [];
        if (is_dir($this->modulesDir)) {
            $dirs = scandir($this->modulesDir);
            if ($dirs !== false) {
                foreach ($dirs as $dir) {
                    if ($dir === '.' || $dir === '..') {
                        continue;
                    }
                    $fullPath = $this->modulesDir . '/' . $dir;
                    if (!is_dir($fullPath)) {
                        continue;
                    }
                    $manifestPath = $fullPath . '/module.json';
                    $seenManifestPaths[] = $manifestPath;
                    $validationError = null;
                    $manifest = null;

                    try {
                        $manifest = $this->manifestFromFileCached($manifestPath);
                        // Verify id matches directory name
                        if ($manifest->id !== $dir) {
                            throw new ModuleException("Module id '{$manifest->id}' does not match directory name "
                                . "'{$dir}'");
                        }
                    } catch (ModuleException $e) {
                        // Rendered as a title="" tooltip on the module
                        // registry page, which any chef d'unité can open —
                        // so it must not be ModuleManifest's own developer
                        // text ("Module manifest not found: /var/www/…").
                        // The detail goes to the PHP error log rather than
                        // the journal on purpose: discoverModules() runs on
                        // EVERY request (loadEnabledModules()), and a
                        // journal write here would insert a row per request
                        // for as long as the broken module sits on disk.
                        self::logRejectedManifestOnce($dir, $e->getMessage());
                        $validationError = UserFacingMessage::from(
                            $e,
                            'Ce module est invalide et ne peut pas être activé — son fichier module.json est '
                            . 'absent, illisible ou incomplet. Réinstallez le module.'
                        );
                        // Create a dummy manifest for display
                        $manifest = new ModuleManifest($dir, $dir, '0.0.0', [], [], [], [], []);
                    }

                    // A module gated by visible_when is invisible unless ONE
                    // of its flags holds (OR semantics): filtered here, once,
                    // so routes, menus, the module registry page and the
                    // scheduler all follow automatically. This is ergonomic,
                    // not a security boundary — the real protection is that a
                    // module which is not loaded has no routes at all.
                    //
                    // The unset() matters as much as the continue: without it
                    // the hidden module falls through to the "in registry but
                    // missing from disk" loop below and reappears there.
                    if ($manifest->visibleWhen !== [] && !$this->installationProfile->hasAny($manifest->visibleWhen)) {
                        unset($registryMap[$dir]);
                        continue;
                    }

                    $registry = $registryMap[$dir] ?? null;
                    $enabled = $registry !== null && $registry['enabled'];
                    $installedVersion = $registry['installed_version'] ?? null;

                    $modules[$dir] = new ModuleInfo($manifest, $enabled, $installedVersion, true, $validationError);
                    unset($registryMap[$dir]);
                }
            }
        }

        // Modules in registry but missing from disk
        foreach ($registryMap as $moduleId => $entry) {
            $manifest = new ModuleManifest($moduleId, $moduleId, $entry['installed_version'], [], [], [], [], []);
            $modules[$moduleId] = new ModuleInfo(
                $manifest,
                $entry['enabled'],
                $entry['installed_version'],
                false,
                null
            );
        }

        $this->persistManifestCache($seenManifestPaths);

        // **Alphabetical, and nothing else.** A module's position used to
        // come from `module_registry.sort_order`, set by dragging rows on
        // the configuration page, and it decided where that module's pages
        // landed in every menu. It decides nothing now — each menu entry
        // declares its own order — so the only job left is to list
        // modules in a stable, predictable way for the page that lists
        // them.
        ksort($modules);

        return array_values($modules);
    }

    /**
     * Is every hard dependency declared in this module's manifest
     * ("requires") present on disk, free of validation errors, and enabled?
     *
     * The check is transitive: a dependency that is itself missing one of
     * its own dependencies cannot function, so it cannot satisfy anyone
     * either. A dependency cycle makes every module in it unsatisfiable
     * (rather than recursing forever) — a module in a cycle can never be
     * reached from a fully-satisfied root anyway.
     *
     * $modules is the already-discovered set (discoverModules()), so the
     * answer never depends on the order modules are visited in, and
     * resolution costs no database query of its own.
     *
     * @param ModuleInfo[] $modules
     */
    public function areRequirementsSatisfied(string $moduleId, array $modules): bool
    {
        $byId = self::indexById($modules);
        $resolved = [];

        return self::resolveRequirements($moduleId, $byId, [], $resolved);
    }

    /**
     * Which currently-enabled modules declare $moduleId as a hard
     * dependency — i.e. which ones would stop working if it were
     * deactivated. Direct dependents only: an indirect dependent is always
     * held back by its own direct dependency, so there is never anything to
     * cascade.
     *
     * A dependent that is enabled but missing from disk or carrying a
     * validation error is ignored: it is not loaded on any request, so it
     * has nothing to lose here and must not wedge the registry page.
     *
     * @param ModuleInfo[] $modules
     * @return ModuleInfo[]
     */
    public function findEnabledDependents(string $moduleId, array $modules): array
    {
        $dependents = [];
        foreach ($modules as $module) {
            if (!$module->enabled || !$module->presentOnDisk || $module->validationError !== null) {
                continue;
            }
            if (in_array($moduleId, $module->manifest->requires, true)) {
                $dependents[] = $module;
            }
        }

        return $dependents;
    }

    /**
     * Tell the journal when a module STARTS or STOPS being held back by an
     * unmet requirement — not every time somebody asks.
     *
     * loadEnabledModules() runs on every request and on every cron pass; a
     * line written there each time filled the journal (and its retention
     * window) with one identical line per request for as long as a
     * dependency stayed missing, and drowned everything else in it.
     *
     * The set of held-back modules is remembered in an internal setting;
     * only a difference from it is written. The swap is atomic
     * (SettingService::replaceIfUnchanged()), so two simultaneous requests
     * that both see the change cannot both journal it — the one that loses
     * the swap stays quiet.
     *
     * A module that was held back and is now loaded says
     * `module_requirements_restored`; one that was held back and is now
     * deactivated, removed or invalid simply leaves the set — nothing was
     * restored, and the page that disabled it said so already.
     *
     * Never fatal: this runs from public/cron.php, which does not migrate,
     * and the module that is quietly skipped must stay quietly skipped.
     *
     * @param ModuleInfo[] $modules
     */
    private function reportRequirementChanges(array $modules): void
    {
        try {
            $unmet = [];
            $loaded = [];
            foreach ($modules as $module) {
                if (!$module->enabled || !$module->presentOnDisk || $module->validationError !== null) {
                    continue;
                }
                $id = $module->manifest->id;
                if ($this->areRequirementsSatisfied($id, $modules)) {
                    $loaded[$id] = true;
                } else {
                    $unmet[$id] = $module->manifest->requires;
                }
            }

            $this->settingService->register(
                self::UNMET_STATE_SETTING,
                '',
                'text',
                'Modules retenus par un module requis absent',
                'Liste des modules activés mais non chargés faute d\'un module requis, telle que le journal '
                    . 'l\'a déjà dite. Géré automatiquement.',
                null,
                null,
                null,
                false,
                290
            );

            $remembered = (string) $this->settingService->get(self::UNMET_STATE_SETTING, null, '');
            $previous = self::decodeUnmetState($remembered);
            $currentIds = array_keys($unmet);
            sort($currentIds);

            if ($previous === $currentIds) {
                return;
            }

            $encoded = json_encode($currentIds, JSON_THROW_ON_ERROR);
            if (!$this->settingService->replaceIfUnchanged(self::UNMET_STATE_SETTING, $remembered, $encoded)) {
                return;
            }

            foreach (array_diff($currentIds, $previous) as $id) {
                $this->journalService->log(
                    'core',
                    'module_requirements_unmet',
                    // Deliberately 'info' even though event_log.level now
                    // has an 'error' member (ARCHITECTURE.md §8.6). A
                    // value the INSTALLED database does not know yet makes
                    // the INSERT itself throw, and this is the one code
                    // path whose entire purpose is that a module with an
                    // unmet requirement is quietly skipped rather than
                    // fatal — while public/cron.php, which calls
                    // loadEnabledModules(), never migrates. So this stays
                    // on the value every schema has always had.
                    'info',
                    "Module « {$id} » non chargé : un module requis est absent, invalide ou désactivé",
                    ['module_id' => $id, 'requires' => $unmet[$id]]
                );
            }
            foreach (array_diff($previous, $currentIds) as $id) {
                if (!isset($loaded[$id])) {
                    continue;
                }
                $this->journalService->log(
                    'core',
                    'module_requirements_restored',
                    'info',
                    "Module « {$id} » de nouveau chargé : ses modules requis sont présents et activés",
                    ['module_id' => $id]
                );
            }
        } catch (\Throwable $e) {
            // The remembered state is bookkeeping for the journal; failing
            // to keep it must never take a request or a cron pass down.
            error_log('Module requirements journal skipped: ' . $e->getMessage());
        }
    }

    /**
     * @return list<string>
     */
    private static function decodeUnmetState(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $ids = array_values(array_filter($decoded, is_string(...)));
        sort($ids);

        return $ids;
    }

    /**
     * Load all enabled modules: register routes, settings, cookies, menu pages, task handlers.
     */
    public function loadEnabledModules(): void
    {
        $modules = $this->discoverModules();

        // A module declaring "enabled_by_default" is auto-activated the
        // very first time it is discovered (no registry row yet). An
        // admin's later explicit deactivation is always respected — this
        // never re-activates a module that already has a registry row.
        //
        // Done in its own pass, before anything is loaded, so the
        // dependency resolution below sees the final enabled set whatever
        // the admin's sort order is. (Within this pass itself an
        // auto-activated module only satisfies a dependent that is
        // discovered after it; a dependent discovered earlier is simply
        // auto-activated on the next request instead — never a broken load.)
        foreach ($modules as $index => $module) {
            if (!$module->presentOnDisk || $module->validationError !== null) {
                continue;
            }
            if ($module->enabled || !$module->manifest->enabledByDefault) {
                continue;
            }
            if ($this->registryRepo->findByModuleId($module->manifest->id) !== null) {
                continue;
            }
            if (!$this->areRequirementsSatisfied($module->manifest->id, $modules)) {
                continue;
            }

            $this->activate($module->manifest->id, null);
            $modules[$index] = new ModuleInfo($module->manifest, true, $module->manifest->version, true, null);
        }

        $this->reportRequirementChanges($modules);

        foreach ($modules as $module) {
            if (!$module->presentOnDisk || $module->validationError !== null) {
                continue;
            }

            if (!$module->enabled) {
                continue;
            }

            // A module whose hard dependencies are not all present, valid
            // and enabled is simply not loaded — no routes, no settings, no
            // menu entries, no task handlers, and never a fatal error. The
            // check runs against the full discovered set rather than
            // $this->enabledModuleIds, which only fills progressively inside
            // this loop and would report a dependency sorted after its
            // dependent as absent.
            //
            // Said to the journal by reportRequirementChanges() above,
            // once per CHANGE of state — never here, which runs on every
            // request and every cron pass.
            if (!$this->areRequirementsSatisfied($module->manifest->id, $modules)) {
                continue;
            }

            // A newer manifest version no longer means "migrate this
            // module's schema now". It never should have: the schema
            // change took effect only if somebody also remembered to bump
            // the version, nothing enforced that, and a forgotten bump was
            // invisible until a query failed against a column that was
            // never added. The whole declared schema is migrated in one
            // pass at deploy time instead (Core\Database\SchemaFiles).
            //
            // The version comparison stays, because it still marks the one
            // thing that is genuinely per-module and per-version: pruning
            // the settings the new manifest stopped declaring.
            if ($module->installedVersion !== null
                && version_compare($module->manifest->version, $module->installedVersion, '>')
            ) {
                $this->registryRepo->upsert($module->manifest->id, true, $module->manifest->version, null);

                // A module upgrade is also where a setting the new manifest
                // no longer declares stops existing. Nothing did this
                // before, so a removed setting stayed in `settings` forever
                // and kept rendering as an editable — and now inert — row on
                // Configuration > Réglages. Runs here rather than in
                // loadModule() so it costs one DELETE per upgrade instead of
                // one per module per request; only editable rows are ever
                // touched (Core\Config\SettingRepository::
                // deleteUndeclaredEditable()), which is what keeps every
                // runtime-registered internal flag safe.
                $this->pruneUndeclaredSettings($module->manifest);
            }

            $this->enabledModuleIds[] = $module->manifest->id;
            $this->enabledModuleNames[$module->manifest->id] = $module->manifest->name;
            if ($module->manifest->memberMergeStays !== null) {
                $this->enabledMemberMergeStays[$module->manifest->id] = [
                    'name' => $module->manifest->name,
                    'stays' => $module->manifest->memberMergeStays,
                ];
            }
            $this->loadModule($module->manifest);
        }
    }

    private function pruneUndeclaredSettings(ModuleManifest $manifest): void
    {
        $declaredKeys = array_map(static fn(array $setting): string => (string) $setting['key'], $manifest->settings);
        $deleted = $this->settingService->pruneUndeclared($manifest->id, $declaredKeys);
        if ($deleted === 0) {
            return;
        }

        $this->journalService->log(
            'core',
            'module_settings_pruned',
            'info',
            "Module « {$manifest->id} » : {$deleted} réglage(s) obsolète(s) supprimé(s)",
            ['module_id' => $manifest->id, 'deleted' => $deleted]
        );
    }

    /**
     * Activate a module. $activatedBy is null for system-initiated activation
     * (e.g. auto-activation of an "enabled_by_default" module on first
     * discovery — there is no admin user to attribute it to).
     *
     * @throws ModuleException on validation failure or migration error
     */
    public function activate(string $moduleId, ?int $activatedBy): void
    {
        $manifestPath = $this->modulesDir . '/' . $moduleId . '/module.json';
        $manifest = ModuleManifest::fromFile($manifestPath);

        if ($manifest->id !== $moduleId) {
            throw new ModuleException("Module id '{$manifest->id}' does not match directory name '{$moduleId}'");
        }

        // Hard dependencies are checked here, before anything else this
        // method does — the schema migration below is not something to run
        // for a module that is then refused activation.
        $unmet = $this->unmetRequirementNames($manifest, $this->discoverModules());
        if ($unmet !== []) {
            $quoted = implode(', ', array_map(fn(string $name) => "« {$name} »", $unmet));
            throw new ModuleRefusalException(count($unmet) > 1
                ? "Le module « {$manifest->name} » nécessite les modules {$quoted}. Activez-les d'abord."
                : "Le module « {$manifest->name} » nécessite le module {$quoted}. Activez-le d'abord.");
        }

        // No schema migration here any more. Every module's tables — this
        // one's included, enabled or not — are created with the core
        // schema, in one pass, by whatever deployed this code
        // (Core\Database\SchemaFiles). Activating a module is now purely
        // bookkeeping, which is what it should always have been: running
        // DDL at the moment an administrator clicks "activer" meant a
        // schema change on a live request, with a time budget that could
        // run out and turn the click into "réessayez dans un instant".
        // Register default settings
        foreach ($manifest->settings as $setting) {
            $this->settingService->register(
                $setting['key'],
                $setting['default_value'],
                $setting['type'],
                $setting['label'],
                $setting['description'],
                $moduleId,
                $setting['validation_regex'],
                null,
                $setting['editable']
            );
        }

        // Create/update registry entry
        $this->registryRepo->upsert($moduleId, true, $manifest->version, $activatedBy);

        $this->journalService->log(
            'core',
            'module_activated',
            'info',
            "Module « {$moduleId} » activé (v{$manifest->version})",
            ['module_id' => $moduleId, 'version' => $manifest->version],
            $activatedBy
        );
    }

    /**
     * Deactivate a module. Never drops tables or deletes data.
     *
     * @throws ModuleException when another enabled module hard-depends on it
     */
    public function deactivate(string $moduleId, int $deactivatedBy): void
    {
        // Refused rather than cascaded: which of the dependent modules the
        // admin is willing to lose is their decision, never ours.
        $dependents = $this->findEnabledDependents($moduleId, $this->discoverModules());
        if ($dependents !== []) {
            $quoted = implode(', ', array_map(fn(ModuleInfo $m) => "« {$m->manifest->name} »", $dependents));
            throw new ModuleRefusalException(count($dependents) > 1
                ? "Ce module est requis par les modules {$quoted}. Désactivez-les d'abord."
                : "Ce module est requis par le module {$quoted}. Désactivez-le d'abord.");
        }

        $this->registryRepo->setEnabled($moduleId, false);

        $this->journalService->log(
            'core',
            'module_deactivated',
            'info',
            "Module « {$moduleId} » désactivé",
            ['module_id' => $moduleId],
            $deactivatedBy
        );
    }

    /**
     * Get the handler class for a scheduled task.
     */
    public function getTaskHandler(string $moduleId, string $taskKey): ?string
    {
        return $this->taskHandlers[$moduleId . '::' . $taskKey] ?? null;
    }

    /**
     * Every route a module on disk declares, **whether or not the module is
     * enabled** — or even shown on this installation (`visible_when`).
     *
     * The router only holds the enabled ones. This is for the one question
     * the others matter to: an address a module would take the day it is
     * switched on is not free (Core\Url\Redirect\OccupiedPaths). A manifest
     * that does not parse declares nothing — its module cannot be enabled.
     *
     * @return list<array{module: string, path: string}> the module by its name
     */
    public function declaredRoutes(): array
    {
        $routes = [];
        foreach (glob($this->modulesDir . '/*/module.json') ?: [] as $manifestPath) {
            try {
                $manifest = $this->manifestFromFileCached($manifestPath);
            } catch (ModuleException) {
                continue;
            }
            foreach ($manifest->routes as $route) {
                $routes[] = ['module' => $manifest->name, 'path' => $route['path']];
            }
        }

        return $routes;
    }

    /**
     * @return string[]
     */
    public function getEnabledModuleIds(): array
    {
        return $this->enabledModuleIds;
    }

    /**
     * Whether the module was ever installed on this site — enabled now or
     * not. A module's tables are created when it is first enabled and kept
     * when it is disabled (« A disabled module: data and schema remain »),
     * so this is what says whether there is anything of it to erase from.
     */
    public function isInstalled(string $moduleId): bool
    {
        return $this->registryRepo->findByModuleId($moduleId) !== null;
    }

    /**
     * Every module on disk with its RGPD providers (Core\Privacy, chantier
     * #1672 IT-02) — the source the core's PrivacyProviderRegistry reads.
     *
     * Deliberately NOT discoverModules(): that one drops a module hidden by
     * `visible_when` on this installation, and a hidden module may still
     * hold a person's data from the time it was shown — its tables do not
     * go away with its menu. Every directory under modules/ answers, and
     * so does a module the registry knows whose code is gone: its tables
     * may still be there, and nobody can say what they hold, which is
     * reported rather than skipped (`unreadable`).
     *
     * "Enabled" is the loaded set, the same answer TaskCapabilities gives.
     *
     * @return list<\Core\Privacy\ModulePrivacyEntry>
     */
    public function modulePrivacyEntries(): array
    {
        $entries = [];
        $dirs = is_dir($this->modulesDir) ? scandir($this->modulesDir) : false;
        foreach ($dirs === false ? [] : $dirs as $dir) {
            if ($dir === '.' || $dir === '..' || !is_dir($this->modulesDir . '/' . $dir)) {
                continue;
            }
            $enabled = in_array($dir, $this->enabledModuleIds, true);
            try {
                $manifest = $this->manifestFromFileCached($this->modulesDir . '/' . $dir . '/module.json');
                if ($manifest->id !== $dir) {
                    throw new ModuleException("Module id '{$manifest->id}' does not match directory name '{$dir}'");
                }
            } catch (ModuleException) {
                $entries[$dir] = new \Core\Privacy\ModulePrivacyEntry($dir, $dir, $enabled, null, null, true);
                continue;
            }
            $entries[$dir] = new \Core\Privacy\ModulePrivacyEntry(
                $dir,
                $manifest->name,
                $enabled,
                $manifest->privacyDeclarations,
                $manifest->privacyDataProvider
            );
        }

        foreach ($this->registryRepo->findAll() as $registered) {
            $moduleId = $registered['module_id'];
            if (!isset($entries[$moduleId])) {
                $entries[$moduleId] = new \Core\Privacy\ModulePrivacyEntry(
                    $moduleId,
                    $moduleId,
                    false,
                    null,
                    null,
                    true
                );
            }
        }

        ksort($entries);

        return array_values($entries);
    }

    /**
     * The enabled modules, `id => the name their manifest gives them`.
     *
     * @return array<string, string>
     */
    public function getEnabledModuleNames(): array
    {
        return $this->enabledModuleNames;
    }

    /**
     * What each enabled module leaves on the absorbed identity when two
     * member records are merged (module.json's `member_merge_stays`, issue
     * #1462), keyed by module id — two modules may share a display name —
     * with the name the merge screen shows beside the sentence.
     *
     * @return array<string, array{name: string, stays: string}>
     */
    public function getEnabledMemberMergeStays(): array
    {
        return $this->enabledMemberMergeStays;
    }

    /**
     * Every module ON DISK, `id => name`, enabled or not.
     *
     * Wider than getEnabledModuleNames() on purpose: a disabled module's
     * settings rows survive its deactivation, so the Réglages page has
     * sections to label for modules that are not loaded at all.
     *
     * @param ModuleInfo[] $modules already-discovered modules, when the
     *        caller has them — discoverModules() re-scans the directory
     *        and re-reads the registry, which is not free.
     * @return array<string, string>
     */
    public function moduleNames(?array $modules = null): array
    {
        $names = [];
        foreach ($modules ?? $this->discoverModules() as $module) {
            $names[$module->manifest->id] = $module->manifest->name;
        }

        return $names;
    }

    /**
     * Load a single module: register its routes, settings, cookies, menu pages, task handlers.
     */
    private function loadModule(ModuleManifest $manifest): void
    {
        // Register routes
        foreach ($manifest->routes as $route) {
            $this->router->addRoute(
                $route['method'],
                $route['path'],
                $route['controller'],
                $route['action'],
                $route['role_min'],
                $route['breadcrumb'],
                // Which module owns this route. Passed here, on the call
                // this loop already makes, because this loop IS how every
                // module route in the application gets registered — the
                // manifest-shaped Router::registerModuleRoutes() exists
                // but nothing has ever called it, so for as long as
                // ownership was recorded only there, Router::
                // getModuleForPath() answered null for every route on
                // every request.
                $manifest->id
            );

            // Register menu page if route has a label
            if ($route['label'] !== '') {
                // The manifest's own `menu_order`, on the one scale every
                // entry of every menu shares — nothing is added for which
                // module this is, nor for where that module sits in a
                // list somebody once dragged. A route that declares none
                // gets ModuleManifest's default, and
                // Tests\Architecture\MenuEntriesDeclareTheirPlaceTest
                // refuses one that relies on it.
                $this->menuBuilder->addPage(
                    $route['menu'],
                    $route['label'],
                    $route['path'],
                    $route['role_min'],
                    $route['menu_order'],
                    false,
                    null,
                    MenuBuilder::SORT_GROUP_MODULE,
                    // module.json's own `menu_icon` — null when the
                    // module declares none, which renders the neutral
                    // fallback rather than nothing (partials/nav.html.twig).
                    $route['menu_icon'] ?? null,
                    null,
                    // module.json's own `menu_group`, already validated
                    // against the menu's declared columns at manifest load
                    // (ModuleManifest::validateRoute()). Null lands in the
                    // menu's last declared group.
                    $route['menu_group'] ?? null
                );
            }
        }

        // Register settings
        foreach ($manifest->settings as $setting) {
            $this->settingService->register(
                $setting['key'],
                $setting['default_value'],
                $setting['type'],
                $setting['label'],
                $setting['description'],
                $manifest->id,
                $setting['validation_regex'],
                null,
                $setting['editable']
            );
        }

        // Register the automatic e-mails this module declares. Purely an
        // inventory at this point: nothing changes about how the module
        // sends them.
        if (!empty($manifest->emails)) {
            $this->emailTemplateRegistry?->registerModuleTemplates($manifest->id, $manifest->name, $manifest->emails);
        }

        // Register cookies
        if (!empty($manifest->cookies)) {
            $this->cookieConsentService->registerModuleCookies($manifest->id, $manifest->cookies);
        }

        // Register notification types
        if (!empty($manifest->notifications)) {
            $this->notificationService?->registerModuleTypes($manifest->id, $manifest->notifications);
        }

        // Register offline-cacheable pages (Core\Offline\OfflineWhitelist)
        if (!empty($manifest->offline)) {
            $this->offlineWhitelist->registerModuleEntries($manifest->id, $manifest->offline);
        }

        // Register the pages offered to search engines (Core\Seo\SeoRegistry)
        if ($manifest->seo !== []) {
            $this->seoRegistry?->registerModuleEntries($manifest->id, $manifest->seo);
        }

        // Register help topics (Core\Help\HelpRegistry, ARCHITECTURE.md
        // §8.64) — the module's help/ directory (or the manifest's
        // help.dir override) whenever it exists on disk. No manifest
        // section is required for the default name: adding a topic to an
        // existing module is dropping one .md file in help/, never a code
        // or JSON change. A disabled module never reaches this line, so
        // its topics simply don't exist — same aggregation shape as
        // cookies/notifications/offline above.
        if ($this->helpRegistry !== null) {
            $helpDir = $this->modulesDir . '/' . $manifest->id . '/' . ($manifest->helpDirectory ?? 'help');
            if (is_dir($helpDir)) {
                $this->helpRegistry->registerModuleTopics($manifest->id, $helpDir);
            }
            // The tip audiences it answers for (§8.95, #1813) — names only;
            // the answer is the module's own HelpAudienceProvider, which its
            // block of the composition root registers.
            if ($manifest->helpAudiences !== []) {
                $this->helpRegistry->registerModuleAudiences($manifest->id, $manifest->helpAudiences);
            }
        }

        // Register scheduled task handlers
        foreach ($manifest->scheduledTasks as $task) {
            $this->taskHandlers[$manifest->id . '::' . $task['key']] = $task['handler'];
        }
    }

    /**
     * Display names of the hard dependencies this manifest declares that
     * cannot currently satisfy it — used to tell the admin, in French,
     * which module(s) to install or activate first. A dependency missing
     * from disk has no manifest to read a name from, so its id is the only
     * thing left to name it by.
     *
     * @param ModuleInfo[] $modules
     * @return string[]
     */
    private function unmetRequirementNames(ModuleManifest $manifest, array $modules): array
    {
        $byId = self::indexById($modules);
        $resolved = [];
        $names = [];

        foreach ($manifest->requires as $requiredId) {
            $required = $byId[$requiredId] ?? null;
            if (self::canSatisfy($required)
                && self::resolveRequirements($requiredId, $byId, [$manifest->id => true], $resolved)
            ) {
                continue;
            }

            $names[] = $required !== null && $required->presentOnDisk ? $required->manifest->name : $requiredId;
        }

        return $names;
    }

    /**
     * Recursive core of areRequirementsSatisfied(). $visiting carries the
     * current resolution path so a cycle is answered "unsatisfiable"
     * instead of recursing until the stack blows; $resolved memoizes
     * already-answered modules so a diamond-shaped dependency graph stays
     * linear in the number of modules.
     *
     * @param array<string, ModuleInfo> $byId
     * @param array<string, bool> $visiting
     * @param array<string, bool> $resolved
     */
    private static function resolveRequirements(string $moduleId, array $byId, array $visiting, array &$resolved): bool
    {
        if (isset($resolved[$moduleId])) {
            return $resolved[$moduleId];
        }
        if (isset($visiting[$moduleId])) {
            return false;
        }

        $module = $byId[$moduleId] ?? null;
        if ($module === null) {
            return false;
        }

        $visiting[$moduleId] = true;
        foreach ($module->manifest->requires as $requiredId) {
            $required = $byId[$requiredId] ?? null;
            if (!self::canSatisfy($required)
                || !self::resolveRequirements($requiredId, $byId, $visiting, $resolved)
            ) {
                return $resolved[$moduleId] = false;
            }
        }

        return $resolved[$moduleId] = true;
    }

    /**
     * A module can only satisfy someone else's requirement when it is
     * actually usable: on disk, with a manifest that parses and validates,
     * and enabled in the registry.
     */
    private static function canSatisfy(?ModuleInfo $module): bool
    {
        return $module !== null
            && $module->presentOnDisk
            && $module->validationError === null
            && $module->enabled;
    }

    /**
     * @param ModuleInfo[] $modules
     * @return array<string, ModuleInfo>
     */
    private static function indexById(array $modules): array
    {
        $byId = [];
        foreach ($modules as $module) {
            $byId[$module->manifest->id] = $module;
        }

        return $byId;
    }
}
