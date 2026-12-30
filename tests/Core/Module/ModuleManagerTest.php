<?php

declare(strict_types=1);

namespace Tests\Core\Module;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Cookie\CookieConsentService;
use Core\Http\Request;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Module\InstallationProfile;
use Core\Module\ModuleException;
use Core\Module\ModuleInfo;
use Core\Module\ModuleManager;
use Core\Module\ModuleManifest;
use Core\Module\ModuleRegistryRepository;
use Core\Offline\OfflineWhitelist;
use Core\Security\Role;
use Core\View\MenuBuilder;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ModuleManagerTest extends TestCase
{
    private ModuleManager $manager;
    private ModuleRegistryRepository $registryRepo;
    private SettingService $settingService;
    private CookieConsentService $cookieConsentService;
    private OfflineWhitelist $offlineWhitelist;
    private MenuBuilder $menuBuilder;
    private Router $router;
    private string $fixturesDir;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->fixturesDir = dirname(__DIR__, 2) . '/fixtures/modules';

        $settingRepo = new SettingRepository($this->pdo);
        $this->settingService = new SettingService($settingRepo);
        $this->cookieConsentService = new CookieConsentService([]);
        $this->offlineWhitelist = new OfflineWhitelist();
        $this->menuBuilder = new MenuBuilder(Role::fromString('admin'));
        $this->registryRepo = new ModuleRegistryRepository($this->pdo);
        $this->router = new Router();

        $journalRepo = new JournalRepository($this->pdo);
        $journalService = new JournalService($journalRepo);

        $this->manager = new ModuleManager(
            $this->fixturesDir,
            $this->settingService,
            $this->cookieConsentService,
            $this->menuBuilder,
            $this->registryRepo,
            $journalService,
            $this->router,
            null,
            $this->offlineWhitelist
        );
    }

    public function testDiscoverModulesFindsModulesInDirectory(): void
    {
        $modules = $this->manager->discoverModules();

        $this->assertGreaterThanOrEqual(2, count($modules));
        $ids = array_map(fn($m) => $m->manifest->id, $modules);
        $this->assertContains('valid_module', $ids);
    }

    public function testDiscoverModulesDetectsValidationErrors(): void
    {
        $modules = $this->manager->discoverModules();

        $invalid = null;
        foreach ($modules as $m) {
            if ($m->manifest->id === 'invalid_module') {
                $invalid = $m;
                break;
            }
        }

        $this->assertNotNull($invalid);
        $this->assertNotNull($invalid->validationError);
        $this->assertTrue($invalid->presentOnDisk);
    }

    /**
     * ModuleInfo->validationError is rendered as a title="" tooltip on
     * Configuration > Modules (config/modules.html.twig), a page any chef
     * d'unité can open. ModuleManifest's own text names the manifest's
     * absolute path — so the gate substitutes the French sentence
     * discoverModules() wrote, and the path stays in the error log.
     */
    public function testTheValidationErrorShownOnThePageNamesNoFilesystemPath(): void
    {
        $invalid = null;
        foreach ($this->manager->discoverModules() as $m) {
            if ($m->manifest->id === 'invalid_module') {
                $invalid = $m;
                break;
            }
        }

        $this->assertNotNull($invalid);
        $error = (string) $invalid->validationError;

        // "module.json" as a bare filename is fine — it names what the
        // admin has to go and fix. What must never appear is where it
        // lives on the server, nor ModuleManifest's English.
        $this->assertStringNotContainsString($this->fixturesDir, $error);
        $this->assertStringNotContainsString('/', $error, 'No path separator may appear in a displayed message');
        $this->assertStringNotContainsString('missing or invalid', $error);
        $this->assertStringContainsString('Ce module est invalide', $error);
    }

    /**
     * #1806: « installed » is what the registry knows, enabled or not — a
     * disabled module keeps its tables, a module never enabled has none.
     */
    public function testIsInstalledIsWhatTheRegistryKnowsWhetherOrNotTheModuleIsEnabled(): void
    {
        $this->registryRepo->upsert('kept_module', false, '1.0.0', null);
        $this->registryRepo->upsert('running_module', true, '1.0.0', null);

        $this->assertTrue($this->manager->isInstalled('kept_module'), 'disabled, tables kept');
        $this->assertTrue($this->manager->isInstalled('running_module'));
        $this->assertFalse($this->manager->isInstalled('never_enabled_module'));
    }

    public function testDiscoverModulesDetectsModulesMissingFromDisk(): void
    {
        // Add a registry entry for a module not on disk
        $this->registryRepo->upsert('phantom_module', true, '1.0.0', null);

        $modules = $this->manager->discoverModules();

        $phantom = null;
        foreach ($modules as $m) {
            if ($m->manifest->id === 'phantom_module') {
                $phantom = $m;
                break;
            }
        }

        $this->assertNotNull($phantom);
        $this->assertFalse($phantom->presentOnDisk);
        $this->assertTrue($phantom->enabled);
    }

    public function testActivateCreatesRegistryEntryAndRegistersSettings(): void
    {
        $this->manager->activate('valid_module', 1);

        $entry = $this->registryRepo->findByModuleId('valid_module');
        $this->assertNotNull($entry);
        $this->assertTrue($entry['enabled']);
        $this->assertSame('1.0.0', $entry['installed_version']);

        // Settings should be registered
        $this->settingService->clearCache();
        $this->assertSame('default', $this->settingService->get('test_setting', 'valid_module'));
    }

    public function testActivateWithInvalidManifestThrowsException(): void
    {
        $this->expectException(ModuleException::class);
        $this->manager->activate('invalid_module', 1);
    }

    public function testDeactivateSetsEnabledFalse(): void
    {
        $this->manager->activate('valid_module', 1);
        $this->manager->deactivate('valid_module', 1);

        $entry = $this->registryRepo->findByModuleId('valid_module');
        $this->assertFalse($entry['enabled']);
    }

    public function testLoadEnabledModulesRegistersRoutesForEnabledOnly(): void
    {
        // Activate the module
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        // The router should have routes from the valid module
        $request = new \Core\Http\Request('GET', '/test-module', [], [], [], []);
        $resolved = $this->router->resolve($request);
        $this->assertNotNull($resolved);
        $this->assertSame('Modules\\ValidModule\\Controller\\TestController', $resolved->controllerClass);
    }

    /**
     * A module's `help.audiences` (#1813) reach the help registry through
     * the loader, so a topic naming one loads as a tip — and the same topic
     * with the module off is reported, never offered to the whole role.
     */
    public function testLoadEnabledModulesRegistersTheHelpAudiencesOfEnabledModulesOnly(): void
    {
        $topicsDir = sys_get_temp_dir() . '/help_audience_' . bin2hex(random_bytes(4));
        mkdir($topicsDir);
        file_put_contents($topicsDir . '/pour-public.md', implode("\n", [
            '---',
            'id: pour-public',
            'title: Titre',
            'summary: Résumé du sujet.',
            'category: Test',
            'role_min: identified',
            'audience: valid_module.fixture_audience',
            '---',
            '',
            'Corps.',
        ]));
        $load = function (bool $enabled) use ($topicsDir): \Core\Help\HelpRegistry {
            $this->registryRepo->upsert('valid_module', $enabled, '1.0.0', null);
            $registry = new \Core\Help\HelpRegistry($topicsDir);
            (new ModuleManager(
                $this->fixturesDir,
                $this->settingService,
                $this->cookieConsentService,
                new MenuBuilder(Role::fromString('admin')),
                $this->registryRepo,
                new JournalService(new JournalRepository($this->pdo)),
                new Router(),
                null,
                new OfflineWhitelist(),
                new InstallationProfile(),
                $registry
            ))->loadEnabledModules();

            return $registry;
        };

        try {
            $on = $load(true);
            $this->assertSame([], $on->loadErrors());
            $this->assertFalse($on->all()['pour-public']->discovery->isOff());

            $off = $load(false);
            $this->assertCount(1, $off->loadErrors());
            $this->assertTrue($off->all()['pour-public']->discovery->isOff());
        } finally {
            @unlink($topicsDir . '/pour-public.md');
            @rmdir($topicsDir);
        }
    }

    /**
     * A route the loader registered remembers which module registered it.
     *
     * This is the regression the whole `Router::$moduleRoutes` table exists
     * for, and it went unasserted from the day the table was written:
     * ownership used to be recorded only by `registerModuleRoutes()`, a
     * manifest-shaped convenience two Router suites exercise and that this
     * loader — the only thing that registers a module's routes in a running
     * application — has never called. `getModuleForPath()` therefore
     * answered null on every request, for every route, and no test noticed
     * because none of them went through the loader. The first consumer
     * (Modules\UsageStats) filed every module's page views under `core`.
     *
     * Asserting it HERE, past loadEnabledModules(), is the point: the same
     * property tested one layer up passed throughout.
     */
    public function testAnEnabledModulesRoutesRememberWhichModuleRegisteredThem(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $this->assertSame('valid_module', $this->router->getModuleForPath('/test-module'));
        $this->assertSame('valid_module', $this->router->getModuleForPath('/config/test-module'));
        // A path nobody declared, and a core route, both stay null — the
        // consumer turns null into « the application itself », so a route
        // wrongly claimed by a module is as bad as one wrongly disowned.
        $this->assertNull($this->router->getModuleForPath('/nonexistent'));
    }

    public function testLoadEnabledModulesSkipsDisabledModules(): void
    {
        // Module is in registry but disabled
        $this->registryRepo->upsert('valid_module', false, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $request = new \Core\Http\Request('GET', '/test-module', [], [], [], []);
        $resolved = $this->router->resolve($request);
        $this->assertNull($resolved);
    }

    public function testLoadEnabledModulesRegistersSettings(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $this->settingService->clearCache();
        $this->assertSame('default', $this->settingService->get('test_setting', 'valid_module'));
    }

    public function testLoadEnabledModulesRegistersCookies(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $declared = $this->cookieConsentService->getAllDeclaredCookies();
        $functionalNames = array_map(fn($c) => $c['name'], $declared['functional']['cookies']);
        $this->assertContains('test_pref', $functionalNames);
    }

    public function testLoadEnabledModulesRegistersOfflineEntries(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $paths = array_column($this->offlineWhitelist->getAllEntries(), 'path');
        $this->assertContains('/test-module', $paths);
    }

    public function testADisabledModuleNeverRegistersItsOfflineEntry(): void
    {
        // valid_module is discovered on disk but never enabled here — no
        // registry row, so loadEnabledModules() skips it entirely.
        $this->manager->loadEnabledModules();

        $paths = array_column($this->offlineWhitelist->getAllEntries(), 'path');
        $this->assertNotContains('/test-module', $paths);
    }

    /** #2191: an enabled module offers its pages to search engines, a disabled one nothing. */
    public function testOnlyAnEnabledModuleRegistersItsSeoEntries(): void
    {
        $registry = new \Core\Seo\SeoRegistry();
        $manager = new ModuleManager(
            $this->fixturesDir,
            $this->settingService,
            $this->cookieConsentService,
            $this->menuBuilder,
            $this->registryRepo,
            new JournalService(new JournalRepository($this->pdo)),
            $this->router,
            null,
            $this->offlineWhitelist,
            seoRegistry: $registry
        );

        $manager->loadEnabledModules();
        $this->assertNotContains('/test-module', array_column($registry->entries(), 'path'));

        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);
        $manager->loadEnabledModules();
        $this->assertContains(
            ['module' => 'valid_module', 'path' => '/test-module', 'provider' => null, 'prefix' => null],
            $registry->entries()
        );
    }

    public function testLoadEnabledModulesRegistersMenuPages(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);

        // Add a minimum core page so the menu has something
        $this->menuBuilder->addPage('espace_animes', 'Placeholder', '/placeholder', 'identified', 10);

        $this->manager->loadEnabledModules();

        $menus = $this->menuBuilder->build();

        // Find 'espace_animes' menu
        $espaceAnimes = null;
        foreach ($menus as $menu) {
            if ($menu['id'] === 'espace_animes') {
                $espaceAnimes = $menu;
                break;
            }
        }
        $this->assertNotNull($espaceAnimes);

        $labels = array_map(fn($p) => $p['label'] ?? '', $espaceAnimes['pages']);
        $this->assertContains('Test Module', $labels);
    }

    public function testGetTaskHandlerReturnsCorrectClass(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);
        $this->manager->loadEnabledModules();

        $handler = $this->manager->getTaskHandler('valid_module', 'test_task');
        $this->assertSame('Modules\\ValidModule\\Task\\TestHandler', $handler);
    }

    public function testGetTaskHandlerReturnsNullForUnknownTask(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);
        $this->manager->loadEnabledModules();

        $handler = $this->manager->getTaskHandler('valid_module', 'nonexistent');
        $this->assertNull($handler);
    }

    public function testLoadEnabledModulesAutoActivatesEnabledByDefaultOnFirstDiscovery(): void
    {
        // No registry row at all for auto_enabled_module — first discovery ever.
        $this->manager->loadEnabledModules();

        $entry = $this->registryRepo->findByModuleId('auto_enabled_module');
        $this->assertNotNull($entry);
        $this->assertTrue($entry['enabled']);
        $this->assertContains('auto_enabled_module', $this->manager->getEnabledModuleIds());

        $request = new \Core\Http\Request('GET', '/auto-enabled', [], [], [], []);
        $resolved = $this->router->resolve($request);
        $this->assertNotNull($resolved);
    }

    public function testLoadEnabledModulesRespectsExplicitDeactivation(): void
    {
        // Admin already deactivated it once — a registry row exists with enabled=false.
        $this->registryRepo->upsert('auto_enabled_module', false, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $this->assertNotContains('auto_enabled_module', $this->manager->getEnabledModuleIds());
        $entry = $this->registryRepo->findByModuleId('auto_enabled_module');
        $this->assertFalse($entry['enabled']);
    }
    public function testGetEnabledModuleIds(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);
        $this->manager->loadEnabledModules();

        $ids = $this->manager->getEnabledModuleIds();
        $this->assertContains('valid_module', $ids);
    }
    public function testDiscoverModulesSortsUntouchedModulesLastAlphabetically(): void
    {
        // No registry rows for either — neither has ever been toggled.
        $ids = array_map(fn($m) => $m->manifest->id, $this->manager->discoverModules());
        $known = array_values(array_intersect($ids, ['second_module', 'valid_module']));

        $this->assertSame(['second_module', 'valid_module'], $known);
    }
    public function testLoadEnabledModulesLoadsAModuleWhoseHardDependencyIsEnabled(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $this->assertContains('dependent_module', $this->manager->getEnabledModuleIds());
        $this->assertNotNull($this->router->resolve(new \Core\Http\Request('GET', '/dependent-module', [], [], [], [])));
    }

    public function testLoadEnabledModulesSkipsAModuleWhoseHardDependencyIsDisabled(): void
    {
        $this->registryRepo->upsert('valid_module', false, '1.0.0', null);
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $this->assertNotContains('dependent_module', $this->manager->getEnabledModuleIds());
        $this->assertNull($this->router->resolve(new \Core\Http\Request('GET', '/dependent-module', [], [], [], [])));
    }

    public function testLoadEnabledModulesSkipsAModuleWhoseHardDependencyIsAbsentFromDisk(): void
    {
        // missing_dep_module requires a module id that no directory in the
        // fixtures provides — the registry entry stays enabled, the module
        // simply degrades to "not loaded" and the site keeps working.
        $this->registryRepo->upsert('missing_dep_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $this->assertNotContains('missing_dep_module', $this->manager->getEnabledModuleIds());
        $this->assertNull($this->router->resolve(new \Core\Http\Request('GET', '/missing-dep-module', [], [], [], [])));
        $this->assertTrue($this->registryRepo->findByModuleId('missing_dep_module')['enabled']);
    }

    public function testLoadEnabledModulesLoadsADependentSortedBeforeItsDependency(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);

        // Modules load in alphabetical order, so « dependent_module »
        // comes first — before the module it requires. Dependency
        // resolution must therefore look at the whole discovered set, not
        // at whatever the loop has loaded by this point.
        $this->manager->loadEnabledModules();

        $this->assertSame(
            ['dependent_module', 'valid_module'],
            array_values(array_intersect($this->manager->getEnabledModuleIds(), ['dependent_module', 'valid_module']))
        );
    }

    public function testLoadEnabledModulesSkipsEveryModuleInADependencyCycle(): void
    {
        $this->registryRepo->upsert('cycle_a_module', true, '1.0.0', null);
        $this->registryRepo->upsert('cycle_b_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $enabled = $this->manager->getEnabledModuleIds();
        $this->assertNotContains('cycle_a_module', $enabled);
        $this->assertNotContains('cycle_b_module', $enabled);
        $this->assertNull($this->router->resolve(new \Core\Http\Request('GET', '/cycle-a', [], [], [], [])));
        $this->assertNull($this->router->resolve(new \Core\Http\Request('GET', '/cycle-b', [], [], [], [])));
    }

    public function testLoadEnabledModulesSkipsAModuleWhoseDependencyIsItselfUnsatisfied(): void
    {
        // A dependency that cannot function itself satisfies nobody:
        // dependent_module requires valid_module, which is disabled here.
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $this->assertNotContains('dependent_module', $this->manager->getEnabledModuleIds());
    }

    public function testLoadEnabledModulesDoesNotAutoActivateAModuleWithUnmetRequirements(): void
    {
        // auto_dependent_module is enabled_by_default but requires
        // valid_module, which has no registry row here.
        $this->manager->loadEnabledModules();

        $this->assertNull($this->registryRepo->findByModuleId('auto_dependent_module'));
        $this->assertNotContains('auto_dependent_module', $this->manager->getEnabledModuleIds());
    }

    public function testLoadEnabledModulesAutoActivatesADefaultModuleOnceItsRequirementIsMet(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $entry = $this->registryRepo->findByModuleId('auto_dependent_module');
        $this->assertNotNull($entry);
        $this->assertTrue($entry['enabled']);
        $this->assertContains('auto_dependent_module', $this->manager->getEnabledModuleIds());
    }

    public function testActivateRefusesAnUnmetRequirement(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('nécessite le module « Module de test valide »');

        $this->manager->activate('dependent_module', 1);
    }

    /**
     * Activation is bookkeeping, and nothing else.
     *
     * It used to run the module's schema migration, which meant DDL on a
     * live request at the moment an administrator clicked "activer" — with
     * a time budget that could run out and turn the click into "réessayez
     * dans un instant". Every module's tables now come from the one pass
     * over the whole declared schema that runs at deploy time
     * (Core\Database\SchemaFiles), whether the module is enabled or not.
     *
     * dependent_module ships a schema.sql declaring a table, so the
     * absence of that table after a successful activation is the
     * observable form of "activate() ran no DDL".
     */
    public function testActivatingAModuleCreatesNoTableOfItsOwn(): void
    {
        $this->manager->activate('valid_module', 1);
        $this->manager->activate('dependent_module', 1);

        $this->assertNotNull(
            $this->registryRepo->findByModuleId('dependent_module'),
            'the activation itself must have succeeded'
        );
        $tables = $this->existingTables();
        // Without this the assertion below would pass on an empty list,
        // which is the shape a broken harness takes.
        $this->assertContains('settings', $tables, 'the test database must actually have tables');
        $this->assertNotContains(
            'dependent_module_items',
            $tables,
            'activate() must not run the module schema: the deploy migration owns every table'
        );
    }

    /**
     * @return array<string>
     */
    private function existingTables(): array
    {
        $rows = $this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")
            ->fetchAll(\PDO::FETCH_COLUMN);

        return array_map(strval(...), $rows === false ? [] : $rows);
    }

    public function testActivateRefusalLeavesNoRegistryRow(): void
    {
        try {
            $this->manager->activate('dependent_module', 1);
            $this->fail('activate() should have refused an unmet requirement');
        } catch (ModuleException) {
            // expected
        }

        $this->assertNull($this->registryRepo->findByModuleId('dependent_module'));
    }

    public function testActivateSucceedsOnceTheRequirementIsEnabled(): void
    {
        $this->manager->activate('valid_module', 1);

        $this->manager->activate('dependent_module', 1);

        $entry = $this->registryRepo->findByModuleId('dependent_module');
        $this->assertNotNull($entry);
        $this->assertTrue($entry['enabled']);
    }

    public function testDeactivateRefusesWhileAnEnabledModuleRequiresIt(): void
    {
        $this->manager->activate('valid_module', 1);
        $this->manager->activate('dependent_module', 1);

        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('requis par le module « Module dépendant »');

        $this->manager->deactivate('valid_module', 1);
    }

    public function testDeactivateSucceedsOnceTheDependentIsDisabled(): void
    {
        $this->manager->activate('valid_module', 1);
        $this->manager->activate('dependent_module', 1);

        $this->manager->deactivate('dependent_module', 1);
        $this->manager->deactivate('valid_module', 1);

        $this->assertFalse($this->registryRepo->findByModuleId('valid_module')['enabled']);
    }

    public function testFindEnabledDependentsIgnoresDisabledModules(): void
    {
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);
        $this->registryRepo->upsert('dependent_module', false, '1.0.0', null);

        $dependents = $this->manager->findEnabledDependents('valid_module', $this->manager->discoverModules());

        $this->assertSame([], array_map(fn($m) => $m->manifest->id, $dependents));
    }

    public function testAreRequirementsSatisfiedIsTrueForAModuleDeclaringNone(): void
    {
        $this->assertTrue(
            $this->manager->areRequirementsSatisfied('valid_module', $this->manager->discoverModules())
        );
    }

    /**
     * @return string[]
     */
    private function configurationMenuLabels(): array
    {
        $menuBuilder = new MenuBuilder(Role::fromString('superadmin'));
        $manager = new ModuleManager(
            $this->fixturesDir,
            $this->settingService,
            $this->cookieConsentService,
            $menuBuilder,
            $this->registryRepo,
            new JournalService(new JournalRepository($this->pdo)),
            new Router()
        );
        $manager->loadEnabledModules();

        foreach ($menuBuilder->build() as $menu) {
            if ($menu['id'] === 'configuration') {
                return array_map(fn($p) => $p['label'] ?? '', $menu['pages']);
            }
        }

        return [];
    }

    /**
     * @param array<int, string> $flags
     */
    private function managerWithProfile(array $flags): ModuleManager
    {
        return new ModuleManager(
            $this->fixturesDir,
            $this->settingService,
            $this->cookieConsentService,
            $this->menuBuilder,
            $this->registryRepo,
            new JournalService(new JournalRepository($this->pdo)),
            $this->router,
            null,
            $this->offlineWhitelist,
            new InstallationProfile($flags)
        );
    }

    /**
     * @param ModuleInfo[] $modules
     * @return string[]
     */
    private static function moduleIdsOf(array $modules): array
    {
        return array_map(static fn(ModuleInfo $module): string => $module->manifest->id, $modules);
    }

    public function testAGatedModuleIsInvisibleWhenNoneOfItsFlagsHolds(): void
    {
        $ids = self::moduleIdsOf($this->managerWithProfile([])->discoverModules());

        $this->assertNotContains('visible_when_module', $ids);
        $this->assertContains('valid_module', $ids);
    }

    public function testAGatedModuleIsInvisibleWhenOnlyAnUnlistedFlagHolds(): void
    {
        $ids = self::moduleIdsOf($this->managerWithProfile([
            InstallationProfile::FLAG_LOCAL_INSTALLATION,
        ])->discoverModules());

        $this->assertNotContains('visible_when_module', $ids);
    }

    public function testAGatedModuleIsVisibleWhenItsFlagHolds(): void
    {
        $ids = self::moduleIdsOf($this->managerWithProfile([
            InstallationProfile::FLAG_STATISTICS_RECEIVER,
        ])->discoverModules());

        $this->assertContains('visible_when_module', $ids);
    }

    /**
     * OR semantics: one flag out of several listed ones is enough.
     */
    public function testAModuleListingSeveralFlagsIsVisibleWhenOneHolds(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'toolbox',
            'name' => 'Toolbox',
            'version' => '1.0.0',
            'visible_when' => ['reference_installation', 'local_installation'],
        ]);
        $profile = new InstallationProfile([InstallationProfile::FLAG_LOCAL_INSTALLATION]);

        $this->assertTrue($profile->hasAny($manifest->visibleWhen));
    }

    /**
     * The unset() in discoverModules() is load-bearing: without it a hidden
     * module reappears through the "in registry but missing from disk"
     * branch, which is exactly what the filter exists to prevent.
     */
    public function testAGatedModuleIsAbsentEvenWithARegistryRow(): void
    {
        $this->registryRepo->upsert('visible_when_module', true, '1.0.0', null);

        $ids = self::moduleIdsOf($this->managerWithProfile([])->discoverModules());

        $this->assertNotContains('visible_when_module', $ids);
    }

    public function testAGatedModuleRegistersNoRouteWhenNoFlagHolds(): void
    {
        $this->registryRepo->upsert('visible_when_module', true, '1.0.0', null);

        $router = new Router();
        $manager = new ModuleManager(
            $this->fixturesDir,
            $this->settingService,
            $this->cookieConsentService,
            new MenuBuilder(Role::fromString('admin')),
            $this->registryRepo,
            new JournalService(new JournalRepository($this->pdo)),
            $router,
            null,
            $this->offlineWhitelist,
            new InstallationProfile([])
        );
        $manager->loadEnabledModules();

        $this->assertNull($router->resolve(new Request('GET', '/visible-when', [], [], [], [])));
        $this->assertNotContains('visible_when_module', $manager->getEnabledModuleIds());
    }

    public function testAGatedModuleRegistersItsRouteWhenItsFlagHolds(): void
    {
        $this->registryRepo->upsert('visible_when_module', true, '1.0.0', null);

        $router = new Router();
        $manager = new ModuleManager(
            $this->fixturesDir,
            $this->settingService,
            $this->cookieConsentService,
            new MenuBuilder(Role::fromString('admin')),
            $this->registryRepo,
            new JournalService(new JournalRepository($this->pdo)),
            $router,
            null,
            $this->offlineWhitelist,
            new InstallationProfile([InstallationProfile::FLAG_STATISTICS_RECEIVER])
        );
        $manager->loadEnabledModules();

        $this->assertNotNull($router->resolve(new Request('GET', '/visible-when', [], [], [], [])));
        $this->assertContains('visible_when_module', $manager->getEnabledModuleIds());
    }

    // ── the persisted manifest cache ────────────────────────────────────

    private function managerWithManifestCache(string $cacheDir): ModuleManager
    {
        return new ModuleManager(
            $this->fixturesDir,
            $this->settingService,
            $this->cookieConsentService,
            new MenuBuilder(Role::fromString('admin')),
            $this->registryRepo,
            new JournalService(new JournalRepository($this->pdo)),
            new Router(),
            null,
            $this->offlineWhitelist,
            new InstallationProfile(),
            null,
            $cacheDir
        );
    }

    /**
     * The persisted cache answers exactly like the plain scan — same
     * modules, same versions — and a second manager (a second request)
     * reuses it. Entries are keyed on each file's mtime+size, so an
     * edited manifest reparses immediately.
     */
    public function testManifestCachePersistsAndMatchesThePlainScan(): void
    {
        $cacheDir = sys_get_temp_dir() . '/scoutmagic-manifest-cache-' . bin2hex(random_bytes(4));

        $uncached = array_map(
            fn($info) => [$info->manifest->id, $info->manifest->version, count($info->manifest->routes)],
            $this->manager->discoverModules()
        );
        $cachedFirst = array_map(
            fn($info) => [$info->manifest->id, $info->manifest->version, count($info->manifest->routes)],
            $this->managerWithManifestCache($cacheDir)->discoverModules()
        );
        $this->assertSame($uncached, $cachedFirst);
        $this->assertFileExists($cacheDir . '/module-manifests.cache');

        $cachedSecond = array_map(
            fn($info) => [$info->manifest->id, $info->manifest->version, count($info->manifest->routes)],
            $this->managerWithManifestCache($cacheDir)->discoverModules()
        );
        $this->assertSame($uncached, $cachedSecond);

        foreach (glob($cacheDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($cacheDir);
    }

    /**
     * A cache written by an older release holds manifests serialized
     * without the properties added since (here `memberMergeStays`, issue
     * #1462): they come back uninitialized, and reading one was a fatal
     * error at bootstrap. Such a cache is refused and rebuilt.
     */
    public function testACacheFromAnOlderReleaseIsRebuiltRatherThanRead(): void
    {
        $cacheDir = sys_get_temp_dir() . '/scoutmagic-manifest-cache-' . bin2hex(random_bytes(4));
        $this->managerWithManifestCache($cacheDir)->discoverModules();
        $file = $cacheDir . '/module-manifests.cache';
        $property = 's:16:"memberMergeStays";';
        $withoutProperty = (string) preg_replace(
            '/' . preg_quote($property, '/') . '(?:N;|s:\\d+:"[^"]*";)/',
            '',
            (string) file_get_contents($file)
        );
        $old = (string) preg_replace_callback(
            '/O:26:"Core\\\\Module\\\\ModuleManifest":(\\d+):\\{/',
            static fn(array $m): string => 'O:26:"Core\\Module\\ModuleManifest":' . ((int) $m[1] - 1) . ':{',
            $withoutProperty
        );
        file_put_contents($file, $old);
        $this->assertStringNotContainsString($property, $old, 'the older cache was not reproduced');

        $manager = $this->managerWithManifestCache($cacheDir);
        $manager->activate('second_module', null);
        $manager->loadEnabledModules();

        $this->assertSame(
            ['second_module' => ['name' => 'Second Module', 'stays' => 'ses lignes restent sur la fiche recréée.']],
            $manager->getEnabledMemberMergeStays()
        );

        foreach (glob($cacheDir . '/*') ?: [] as $leftover) {
            @unlink($leftover);
        }
        @rmdir($cacheDir);
    }

    public function testAGarbageManifestCacheFallsBackToTheScan(): void
    {
        $cacheDir = sys_get_temp_dir() . '/scoutmagic-manifest-cache-' . bin2hex(random_bytes(4));
        mkdir($cacheDir, 0777, true);
        file_put_contents($cacheDir . '/module-manifests.cache', 'not-a-serialized-cache');

        $modules = $this->managerWithManifestCache($cacheDir)->discoverModules();

        $this->assertNotEmpty($modules);

        foreach (glob($cacheDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($cacheDir);
    }
    /**
     * Core never knows any module's name, so every page that shows one
     * asks the manifests. Without this the Réglages page fell back to
     * `ucfirst(module_id)` and offered « Valid_module » to somebody who
     * has only ever read the module's real name in the menu.
     */
    public function testModuleNamesAreTheOnesTheManifestsGive(): void
    {
        $names = $this->manager->moduleNames();

        $this->assertSame('Module de test valide', $names['valid_module']);
        $this->assertSame('Second Module', $names['second_module']);
    }

    /**
     * Wider than the enabled set on purpose: a disabled module's settings
     * rows survive its deactivation, so there are sections to label for
     * modules that are not loaded at all.
     */
    public function testModuleNamesCoversModulesThatAreNotEnabled(): void
    {
        $this->manager->loadEnabledModules();

        $this->assertArrayNotHasKey('second_module', $this->manager->getEnabledModuleNames());
        $this->assertArrayHasKey('second_module', $this->manager->moduleNames());
    }

    public function testEnabledModuleNamesAreTheEnabledOnesOnly(): void
    {
        $this->manager->activate('valid_module', null);
        $this->manager->loadEnabledModules();

        $this->assertSame('Module de test valide', $this->manager->getEnabledModuleNames()['valid_module']);
        $this->assertSame(
            $this->manager->getEnabledModuleIds(),
            array_keys($this->manager->getEnabledModuleNames())
        );
    }

    /**
     * Issue #1462: what an enabled module leaves on the absorbed identity of
     * a merge, keyed by its name for the merge screen — a disabled one says
     * nothing, and a module that declares nothing is absent.
     */
    public function testWhatStaysAfterAMergeIsSaidByTheEnabledModulesThatDeclareIt(): void
    {
        $this->manager->activate('valid_module', null);
        $this->manager->activate('second_module', null);
        $this->manager->loadEnabledModules();

        $this->assertSame(
            ['second_module' => ['name' => 'Second Module', 'stays' => 'ses lignes restent sur la fiche recréée.']],
            $this->manager->getEnabledMemberMergeStays(),
            'valid_module declares nothing; no disabled module is listed'
        );
    }

    /**
     * Issue #1494: loadEnabledModules() runs on every request and every
     * cron pass. The journal says a module is held back once, when it
     * starts being, not once per call.
     */
    public function testAHeldBackModuleIsJournaledOnceWhateverTheNumberOfRequests(): void
    {
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);

        for ($i = 0; $i < 10; $i++) {
            $this->manager->loadEnabledModules();
        }

        $this->assertSame(1, $this->journalLinesFor('module_requirements_unmet', 'dependent_module'));
        $this->assertSame(0, $this->journalLinesFor('module_requirements_restored', 'dependent_module'));
    }

    public function testTheRememberedStateSurvivesANewRequest(): void
    {
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);
        $this->manager->loadEnabledModules();

        // A fresh manager over the same database is what the next request is.
        $this->newManager()->loadEnabledModules();

        $this->assertSame(1, $this->journalLinesFor('module_requirements_unmet', 'dependent_module'));
    }

    public function testTheJournalLineKeepsTheModuleAndItsRequirementsInItsContext(): void
    {
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);

        $this->manager->loadEnabledModules();

        $context = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'module_requirements_unmet' "
                . "AND context LIKE '%dependent_module%'"
        )->fetchColumn();
        $this->assertSame(
            ['module_id' => 'dependent_module', 'requires' => ['valid_module']],
            json_decode((string) $context, true)
        );
    }

    public function testARestoredRequirementIsJournaledOnceAndThenQuiet(): void
    {
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);
        $this->manager->loadEnabledModules();

        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);
        for ($i = 0; $i < 5; $i++) {
            $this->newManager()->loadEnabledModules();
        }

        $this->assertSame(1, $this->journalLinesFor('module_requirements_unmet', 'dependent_module'));
        $this->assertSame(1, $this->journalLinesFor('module_requirements_restored', 'dependent_module'));
    }

    public function testAModuleHeldBackAgainIsJournaledAgain(): void
    {
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);
        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);
        $this->manager->loadEnabledModules();
        $this->assertSame(0, $this->journalLinesFor('module_requirements_unmet', 'dependent_module'));

        $this->registryRepo->upsert('valid_module', false, '1.0.0', null);
        $this->newManager()->loadEnabledModules();
        $this->newManager()->loadEnabledModules();

        $this->assertSame(1, $this->journalLinesFor('module_requirements_unmet', 'dependent_module'));

        $this->registryRepo->upsert('valid_module', true, '1.0.0', null);
        $this->newManager()->loadEnabledModules();
        $this->registryRepo->upsert('valid_module', false, '1.0.0', null);
        $this->newManager()->loadEnabledModules();

        $this->assertSame(2, $this->journalLinesFor('module_requirements_unmet', 'dependent_module'));
        $this->assertSame(1, $this->journalLinesFor('module_requirements_restored', 'dependent_module'));
    }

    public function testAHeldBackModuleThatIsDeactivatedIsNotReportedAsRestored(): void
    {
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);
        $this->manager->loadEnabledModules();

        $this->registryRepo->upsert('dependent_module', false, '1.0.0', null);
        $this->newManager()->loadEnabledModules();

        $this->assertSame(0, $this->journalLinesFor('module_requirements_restored', 'dependent_module'));
    }

    public function testAFailureToRememberTheStateNeverBreaksTheLoad(): void
    {
        $this->registryRepo->upsert('dependent_module', true, '1.0.0', null);
        // The settings table is what cron.php can find in a half-restored site.
        $this->pdo->exec('DROP TABLE settings');

        $this->manager->loadEnabledModules();

        $this->assertNotContains('dependent_module', $this->manager->getEnabledModuleIds());
    }

    private function newManager(): ModuleManager
    {
        $settingService = new SettingService(new SettingRepository($this->pdo));

        return new ModuleManager(
            $this->fixturesDir,
            $settingService,
            $this->cookieConsentService,
            $this->menuBuilder,
            $this->registryRepo,
            new JournalService(new JournalRepository($this->pdo)),
            new Router(),
            null,
            $this->offlineWhitelist
        );
    }

    private function journalLinesFor(string $eventType, string $moduleId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ? AND description LIKE ?');
        $stmt->execute([$eventType, '%« ' . $moduleId . ' »%']);

        return (int) $stmt->fetchColumn();
    }
}
