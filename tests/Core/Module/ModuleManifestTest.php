<?php

declare(strict_types=1);

namespace Tests\Core\Module;

use Core\Module\InstallationProfile;
use Core\Module\ModuleException;
use Core\Module\ModuleManifest;
use Core\View\MenuBuilder;
use PHPUnit\Framework\TestCase;

class ModuleManifestTest extends TestCase
{
    private string $fixturesDir;

    protected function setUp(): void
    {
        $this->fixturesDir = dirname(__DIR__, 2) . '/fixtures/modules';
    }

    public function testFromFileParsesValidManifest(): void
    {
        $manifest = ModuleManifest::fromFile($this->fixturesDir . '/valid_module/module.json');

        $this->assertSame('valid_module', $manifest->id);
        $this->assertSame('Module de test valide', $manifest->name);
        $this->assertSame('1.0.0', $manifest->version);
        $this->assertCount(2, $manifest->routes);
        $this->assertCount(1, $manifest->settings);
        $this->assertCount(1, $manifest->cookies);
        $this->assertCount(1, $manifest->scheduledTasks);
        $this->assertCount(1, $manifest->storage);
    }

    public function testFromFileValidatesRouteStructure(): void
    {
        $manifest = ModuleManifest::fromFile($this->fixturesDir . '/valid_module/module.json');

        $route = $manifest->routes[0];
        $this->assertSame('/test-module', $route['path']);
        $this->assertSame('GET', $route['method']);
        $this->assertSame('Modules\\ValidModule\\Controller\\TestController', $route['controller']);
        $this->assertSame('index', $route['action']);
        $this->assertSame('espace_animes', $route['menu']);
        $this->assertSame('identified', $route['role_min']);
        $this->assertSame('Test Module', $route['label']);
    }

    public function testValidationRejectsMissingId(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("missing or invalid 'id'");

        ModuleManifest::fromArray(['name' => 'Test', 'version' => '1.0.0']);
    }

    public function testValidationRejectsMissingName(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("missing or invalid 'name'");

        ModuleManifest::fromArray(['id' => 'test', 'version' => '1.0.0']);
    }

    public function testValidationRejectsInvalidVersion(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('version must be semver');

        ModuleManifest::fromArray(['id' => 'test', 'name' => 'Test', 'version' => 'abc']);
    }

    public function testValidationRejectsRouteWithoutRoleMin(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("missing or invalid 'role_min'");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_animes'],
            ],
        ]);
    }

    public function testValidationRejectsInvalidMenuValue(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("invalid menu value");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'invalid_menu', 'role_min' => 'public'],
            ],
        ]);
    }

    public function testValidationRejectsRoleMinMorePermissiveThanMenuMinimum(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("more permissive than menu");

        // Configuration menu requires admin, but route has role_min: public
        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'configuration', 'role_min' => 'public'],
            ],
        ]);
    }

    public function testValidationAcceptsAbsentOptionalSections(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'minimal',
            'name' => 'Minimal Module',
            'version' => '1.0.0',
        ]);

        $this->assertSame('minimal', $manifest->id);
        $this->assertEmpty($manifest->routes);
        $this->assertEmpty($manifest->settings);
        $this->assertEmpty($manifest->cookies);
        $this->assertEmpty($manifest->scheduledTasks);
        $this->assertEmpty($manifest->storage);
    }

    public function testValidationRejectsInvalidCookieCategory(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("invalid category");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'cookies' => [
                ['name' => 'c', 'category' => 'marketing', 'purpose' => 'p', 'duration' => 'd'],
            ],
        ]);
    }

    public function testValidationRejectsInvalidRoleMinValue(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("invalid role_min");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'notre_unite', 'role_min' => 'wizard'],
            ],
        ]);
    }

    public function testValidationRejectsScheduledTaskWithoutHandler(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("missing or invalid 'handler'");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'scheduled_tasks' => [
                ['key' => 'my_task'],
            ],
        ]);
    }

    public function testValidationRejectsSettingWithoutDescription(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("missing or invalid 'description'");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'settings' => [
                ['key' => 'k', 'type' => 'text', 'label' => 'L'],
            ],
        ]);
    }

    /** Issue #1462: what a module leaves on the absorbed identity of a merge, for the merge screen. */
    public function testMemberMergeStaysIsReadTrimmedAndAbsentMeansNull(): void
    {
        $base = ['id' => 'test', 'name' => 'Test', 'version' => '1.0.0'];

        $this->assertNull(ModuleManifest::fromArray($base)->memberMergeStays);
        $this->assertSame(
            'les envois déjà partis gardent leur destinataire.',
            ModuleManifest::fromArray(
                $base + ['member_merge_stays' => ' les envois déjà partis gardent leur destinataire. ']
            )->memberMergeStays
        );
    }

    public function testABlankMemberMergeStaysIsRefused(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('member_merge_stays must be a non-empty string');

        ModuleManifest::fromArray(
            ['id' => 'test', 'name' => 'Test', 'version' => '1.0.0', 'member_merge_stays' => ' ']
        );
    }

    public function testRouteMenuOrderDefaultsTo100(): void
    {
        $manifest = ModuleManifest::fromFile($this->fixturesDir . '/valid_module/module.json');

        $this->assertSame(100, $manifest->routes[0]['menu_order']);
    }

    public function testRouteMenuOrderCanBeSetExplicitly(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_animes', 'role_min' => 'identified', 'menu_order' => 5],
            ],
        ]);

        $this->assertSame(5, $manifest->routes[0]['menu_order']);
    }

    public function testRouteMenuOrderRejectsNonInteger(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("'menu_order' must be an integer");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_animes', 'role_min' => 'identified', 'menu_order' => 'first'],
            ],
        ]);
    }

    // --- menu_icon ------------------------------------------------------

    public function testRouteMenuIconIsNullWhenNotDeclared(): void
    {
        $manifest = ModuleManifest::fromFile($this->fixturesDir . '/valid_module/module.json');

        $this->assertNull($manifest->routes[0]['menu_icon']);
    }

    public function testRouteMenuIconIsKeptWhenDeclared(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_animes', 'role_min' => 'identified', 'menu_icon' => 'bi-calendar3'],
            ],
        ]);

        $this->assertSame('bi-calendar3', $manifest->routes[0]['menu_icon']);
    }

    /**
     * The value is interpolated into a class attribute, so anything
     * outside the Bootstrap Icons vocabulary's own shape is refused at
     * load time rather than escaped at render time.
     */
    public function testRouteMenuIconRejectsAnythingThatIsNotABootstrapIconsClass(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("'menu_icon' must be a Bootstrap Icons class");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_animes', 'role_min' => 'identified', 'menu_icon' => '" onload="alert(1)'],
            ],
        ]);
    }

    public function testRouteMenuIconRejectsNonString(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("'menu_icon' must be a string");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_animes', 'role_min' => 'identified', 'menu_icon' => 42],
            ],
        ]);
    }

    // --- menu_group -----------------------------------------------------

    public function testRouteMenuGroupIsNullWhenNotDeclared(): void
    {
        $manifest = ModuleManifest::fromFile($this->fixturesDir . '/valid_module/module.json');

        $this->assertNull($manifest->routes[0]['menu_group']);
    }

    public function testRouteMenuGroupIsKeptWhenDeclaredForThatMenu(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_animes', 'role_min' => 'identified', 'menu_group' => 'unite'],
            ],
        ]);

        $this->assertSame('unite', $manifest->routes[0]['menu_group']);
    }

    /**
     * The vocabulary is closed per menu (Core\View\MenuBuilder::MENU_GROUPS)
     * exactly as `menu` itself is: a group that exists, but not in *this*
     * menu, is still refused — otherwise two modules writing "gestion" and
     * "Gestion" would draw two columns meaning the same thing.
     */
    public function testRouteMenuGroupRejectsAGroupNotDeclaredForThatMenu(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("invalid menu_group value 'gestion' for menu 'espace_animes'");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_animes', 'role_min' => 'identified', 'menu_group' => 'gestion'],
            ],
        ]);
    }

    /**
     * "Notre unité" declares no group at all, so no value can be valid
     * there — a module naming one is stating something the menu cannot
     * honour, and finds out at load time rather than never.
     */
    public function testRouteMenuGroupRejectsAnyValueOnAnUngroupedMenu(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("invalid menu_group value 'unite' for menu 'notre_unite'");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'notre_unite', 'role_min' => 'public', 'menu_group' => 'unite'],
            ],
        ]);
    }

    public function testRouteMenuGroupRejectsNonString(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("'menu_group' must be a string");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/test', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_animes', 'role_min' => 'identified', 'menu_group' => 42],
            ],
        ]);
    }

    /**
     * Every shipped module.json is loaded for real: a `menu_group` typo in
     * any of them is a fatal boot, so it has to be caught here rather than
     * on the first request after a deploy.
     */
    public function testEveryShippedModuleManifestDeclaresValidMenuGroups(): void
    {
        $manifests = glob(dirname(__DIR__, 3) . '/modules/*/module.json');
        $this->assertNotEmpty($manifests);

        foreach ($manifests as $path) {
            $manifest = ModuleManifest::fromFile($path);

            foreach ($manifest->routes as $route) {
                if ($route['menu_group'] === null) {
                    continue;
                }

                $this->assertContains(
                    $route['menu_group'],
                    MenuBuilder::groupIdsFor($route['menu']),
                    "{$manifest->id}: '{$route['menu_group']}' is not a group of '{$route['menu']}'"
                );
            }
        }
    }

    public function testEnabledByDefaultDefaultsToFalse(): void
    {
        $manifest = ModuleManifest::fromFile($this->fixturesDir . '/valid_module/module.json');

        $this->assertFalse($manifest->enabledByDefault);
    }

    public function testEnabledByDefaultCanBeSetTrue(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'enabled_by_default' => true,
        ]);

        $this->assertTrue($manifest->enabledByDefault);
    }

    public function testDescriptionDefaultsToEmptyString(): void
    {
        $manifest = ModuleManifest::fromFile($this->fixturesDir . '/valid_module/module.json');

        $this->assertSame('', $manifest->description);
    }

    public function testDescriptionCanBeSet(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'description' => 'Un module de test.',
        ]);

        $this->assertSame('Un module de test.', $manifest->description);
    }

    public function testRouteBreadcrumbDefaultsToNullWhenAbsent(): void
    {
        $manifest = ModuleManifest::fromFile($this->fixturesDir . '/valid_module/module.json');

        $this->assertNull($manifest->routes[0]['breadcrumb']);
    }

    public function testRouteBreadcrumbIsParsedWithLabelAndParents(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                [
                    'path' => '/test',
                    'controller' => 'C',
                    'action' => 'a',
                    'menu' => 'espace_chefs',
                    'role_min' => 'intendant',
                    'breadcrumb' => ['label' => 'Staffs', 'parents' => ['Espace animateurs']],
                ],
            ],
        ]);

        $this->assertSame(
            ['label' => 'Staffs', 'parents' => ['Espace animateurs'], 'ancestors' => []],
            $manifest->routes[0]['breadcrumb']
        );
    }

    public function testRouteBreadcrumbParentsDefaultsToEmptyArray(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                [
                    'path' => '/test',
                    'controller' => 'C',
                    'action' => 'a',
                    'menu' => 'espace_chefs',
                    'role_min' => 'intendant',
                    'breadcrumb' => ['label' => 'Staffs'],
                ],
            ],
        ]);

        $this->assertSame(['label' => 'Staffs', 'parents' => [], 'ancestors' => []], $manifest->routes[0]['breadcrumb']);
    }

    /**
     * `ancestors` is the second nature of breadcrumb step: real ancestor
     * PAGES, named by their own route path, which render as actual links
     * — unlike `parents`, which names a menu and opens it.
     */
    public function testRouteBreadcrumbParsesAncestorPages(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                [
                    'path' => '/test/{id}',
                    'controller' => 'C',
                    'action' => 'a',
                    'menu' => 'espace_chefs',
                    'role_min' => 'intendant',
                    'breadcrumb' => [
                        'label' => 'Détail',
                        'parents' => ['Espace animateurs'],
                        'ancestors' => [['label' => 'Tests', 'path' => '/test']],
                    ],
                ],
            ],
        ]);

        $this->assertSame(
            [['label' => 'Tests', 'path' => '/test']],
            $manifest->routes[0]['breadcrumb']['ancestors']
        );
    }

    public function testRouteBreadcrumbRejectsAnAncestorPathThatIsAPattern(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("must be a concrete page, not a pattern");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                [
                    'path' => '/test/{id}/sub',
                    'controller' => 'C',
                    'action' => 'a',
                    'menu' => 'espace_chefs',
                    'role_min' => 'intendant',
                    'breadcrumb' => [
                        'label' => 'Détail',
                        'ancestors' => [['label' => 'Test', 'path' => '/test/{id}']],
                    ],
                ],
            ],
        ]);
    }

    public function testRouteBreadcrumbRejectsARelativeAncestorPath(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("must be an absolute path");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                [
                    'path' => '/test/{id}',
                    'controller' => 'C',
                    'action' => 'a',
                    'menu' => 'espace_chefs',
                    'role_min' => 'intendant',
                    'breadcrumb' => ['label' => 'Détail', 'ancestors' => [['label' => 'Tests', 'path' => 'test']]],
                ],
            ],
        ]);
    }

    public function testRouteBreadcrumbRejectsAnAncestorMissingItsLabel(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("must be objects with 'label' and 'path'");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                [
                    'path' => '/test/{id}',
                    'controller' => 'C',
                    'action' => 'a',
                    'menu' => 'espace_chefs',
                    'role_min' => 'intendant',
                    'breadcrumb' => ['label' => 'Détail', 'ancestors' => [['path' => '/test']]],
                ],
            ],
        ]);
    }

    public function testRouteBreadcrumbRejectsMissingLabel(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("breadcrumb missing or invalid 'label'");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                [
                    'path' => '/test',
                    'controller' => 'C',
                    'action' => 'a',
                    'menu' => 'espace_chefs',
                    'role_min' => 'intendant',
                    'breadcrumb' => ['parents' => ['Espace animateurs']],
                ],
            ],
        ]);
    }

    public function testRouteBreadcrumbRejectsNonArrayParents(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("breadcrumb 'parents' must be an array");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                [
                    'path' => '/test',
                    'controller' => 'C',
                    'action' => 'a',
                    'menu' => 'espace_chefs',
                    'role_min' => 'intendant',
                    'breadcrumb' => ['label' => 'Staffs', 'parents' => 'Espace animateurs'],
                ],
            ],
        ]);
    }

    public function testRouteBreadcrumbRejectsNonStringBreadcrumbValue(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("'breadcrumb' must be an object");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                [
                    'path' => '/test',
                    'controller' => 'C',
                    'action' => 'a',
                    'menu' => 'espace_chefs',
                    'role_min' => 'intendant',
                    'breadcrumb' => 'Staffs',
                ],
            ],
        ]);
    }

    public function testValidationRejectsAnEarlierWildcardRouteShadowingALaterLiteralRoute(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("shadows");

        // Real incident: '/x/{id}/{token}' declared before '/x/demande/{id}'
        // swallows every request meant for the second route — id="demande"
        // casts to 0, the visitor gets a plain 404 with no clue why.
        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/x/{id}/{token}', 'method' => 'GET', 'controller' => 'C', 'action' => 'a', 'menu' => 'notre_unite', 'role_min' => 'public'],
                ['path' => '/x/demande/{id}', 'method' => 'GET', 'controller' => 'C', 'action' => 'b', 'menu' => 'espace_animes', 'role_min' => 'identified'],
            ],
        ]);
    }

    public function testValidationAllowsALiteralRouteDeclaredBeforeAWildcardRoute(): void
    {
        // The safe, common direction: a literal action segment placed
        // before a generic '{id}' catch-all so the literal isn't itself
        // swallowed as an id — must never be rejected.
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/news/manage', 'method' => 'GET', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_admin', 'role_min' => 'admin'],
                ['path' => '/news/{id}', 'method' => 'GET', 'controller' => 'C', 'action' => 'b', 'menu' => 'notre_unite', 'role_min' => 'public'],
            ],
        ]);

        $this->assertCount(2, $manifest->routes);
    }

    public function testValidationAllowsDifferentLiteralsAtTheSamePosition(): void
    {
        // '/a/edit/{id}' and '/a/view/{id}' can never both match the same
        // request path — not a shadowing risk regardless of order.
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/a/edit/{id}', 'method' => 'GET', 'controller' => 'C', 'action' => 'a', 'menu' => 'espace_admin', 'role_min' => 'admin'],
                ['path' => '/a/view/{id}', 'method' => 'GET', 'controller' => 'C', 'action' => 'b', 'menu' => 'espace_admin', 'role_min' => 'admin'],
            ],
        ]);

        $this->assertCount(2, $manifest->routes);
    }

    public function testValidationAllowsSameShapeRoutesOnDifferentHttpMethods(): void
    {
        // GET '/x/{id}/{token}' and POST '/x/demande/{id}' never actually
        // compete for the same request — Core\Http\Router::resolve()
        // filters by method first.
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'routes' => [
                ['path' => '/x/{id}/{token}', 'method' => 'GET', 'controller' => 'C', 'action' => 'a', 'menu' => 'notre_unite', 'role_min' => 'public'],
                ['path' => '/x/demande/{id}', 'method' => 'POST', 'controller' => 'C', 'action' => 'b', 'menu' => 'espace_animes', 'role_min' => 'identified'],
            ],
        ]);

        $this->assertCount(2, $manifest->routes);
    }

    /**
     * Every real module.json in the repo, parsed for real — not just the
     * fixtures above. Guards against the exact incident that motivated
     * validateNoShadowedRoutes(): registration's own '/inscriptions/suivi/
     * {id}/{token}' once shadowed '/inscriptions/suivi/demande/{id}',
     * silently 404ing every "Espace membres" link to a family's own
     * registration request. ModuleManifest::fromFile() already runs this
     * check on every real request (Core\Module\ModuleManager::load()), so
     * this test doesn't add new enforcement — it just fails fast, with a
     * clear message, instead of only surfacing at boot or in production.
     */
    public function testEveryRealModuleManifestParsesWithoutShadowedRoutes(): void
    {
        $manifestPaths = glob(dirname(__DIR__, 3) . '/modules/*/module.json');
        $this->assertNotEmpty($manifestPaths, 'Expected to find at least one real module.json');

        foreach ($manifestPaths as $path) {
            ModuleManifest::fromFile($path);
        }

        $this->addToAssertionCount(1);
    }

    public function testFromFileThrowsForMissingFile(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('not found');

        ModuleManifest::fromFile('/nonexistent/module.json');
    }

    public function testFromFileRejectsInvalidModuleJson(): void
    {
        $this->expectException(ModuleException::class);

        // The invalid_module fixture is missing the 'id' field
        ModuleManifest::fromFile($this->fixturesDir . '/invalid_module/module.json');
    }

    // --- offline (Core\Offline\OfflineWhitelist aggregation) ---

    /** @param array<mixed> $seo */
    private static function seoManifest(array $seo): array
    {
        return ['id' => 'test', 'name' => 'Test', 'version' => '1.0.0', 'seo' => $seo];
    }

    /** #2191: a fixed page, and a provider with the prefix its pages live under. */
    public function testASeoEntryIsAFixedPathOrAProviderWithItsPrefix(): void
    {
        $manifest = ModuleManifest::fromArray(self::seoManifest([
            ['path' => '/calendar'],
            ['provider' => \Modules\News\Seo\NewsSeoPages::class, 'prefix' => '/news'],
        ]));

        $this->assertSame([
            ['path' => '/calendar', 'provider' => null, 'prefix' => null],
            ['path' => null, 'provider' => \Modules\News\Seo\NewsSeoPages::class, 'prefix' => '/news'],
        ], $manifest->seo);
        $this->assertSame([], ModuleManifest::fromArray(['id' => 't', 'name' => 'T', 'version' => '1.0.0'])->seo);
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function badSeoEntries(): array
    {
        $news = \Modules\News\Seo\NewsSeoPages::class;

        return [
            'not a list' => [['path' => '/a'], 'seo must be an array'],
            'not an object' => [['/a'], 'must be an object'],
            'neither' => [[[]], "either a 'path' or a 'provider'"],
            'both' => [[['path' => '/a', 'provider' => $news, 'prefix' => '/a']], "either a 'path' or a 'provider'"],
            'an unknown field' => [[['path' => '/a', 'label' => 'A']], "unknown field 'label'"],
            'the home page' => [[['path' => '/']], 'plain segments'],
            'a query' => [[['path' => '/news?page=2']], 'plain segments'],
            'a parent segment' => [[['path' => '/a/../b']], 'plain segments'],
            'a trailing slash' => [[['path' => '/news/']], 'plain segments'],
            'an address' => [[['path' => '//elsewhere.example/a']], 'plain segments'],
            'a path with a prefix' => [[['path' => '/a', 'prefix' => '/a']], "takes no 'prefix'"],
            'no such class' => [[['provider' => 'Modules\\Nope\\Pages', 'prefix' => '/a']], 'existing class'],
            'not a provider' => [[['provider' => \stdClass::class, 'prefix' => '/a']], 'does not implement'],
            'no prefix' => [[['provider' => $news]], "needs a 'prefix'"],
            'the whole site as prefix' => [[['provider' => $news, 'prefix' => '/']], "needs a 'prefix'"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badSeoEntries')]
    public function testAWrongSeoEntryIsRefusedAtLoad(mixed $seo, string $message): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage($message);

        ModuleManifest::fromArray(['id' => 'test', 'name' => 'Test', 'version' => '1.0.0', 'seo' => $seo]);
    }

    private function baseManifestData(array $offline): array
    {
        return [
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'offline' => $offline,
        ];
    }

    public function testAFixedOfflinePageParses(): void
    {
        $manifest = ModuleManifest::fromArray($this->baseManifestData([
            ['path' => '/my-module', 'label' => 'Mon module', 'role_min' => 'public'],
        ]));

        $this->assertSame([[
            'path' => '/my-module',
            'provider' => null,
            'prefix' => null,
            'label' => 'Mon module',
            'role_min' => 'public',
            'last' => false,
        ]], $manifest->offline);
    }

    /** #883: the pages of a provider, under the prefix it declares. */
    public function testAProviderOfOfflinePagesParsesWithItsPrefix(): void
    {
        $manifest = ModuleManifest::fromArray($this->baseManifestData([
            ['provider' => 'Modules\\Test\\Pages', 'prefix' => '/my-module/items', 'label' => 'Items', 'role_min' => 'identified', 'last' => true],
        ]));

        $this->assertSame('Modules\\Test\\Pages', $manifest->offline[0]['provider']);
        $this->assertSame('/my-module/items', $manifest->offline[0]['prefix']);
        $this->assertNull($manifest->offline[0]['path']);
        $this->assertTrue($manifest->offline[0]['last']);
    }

    public function testAnOfflineEntryDeclaresAPathOrAProviderAndNotBoth(): void
    {
        foreach ([
            ['label' => 'Mon module', 'role_min' => 'public'],
            ['path' => '/a', 'provider' => 'X', 'prefix' => '/a', 'label' => 'Mon module', 'role_min' => 'public'],
        ] as $entry) {
            try {
                ModuleManifest::fromArray($this->baseManifestData([$entry]));
                $this->fail('accepted: ' . json_encode($entry));
            } catch (ModuleException $e) {
                $this->assertStringContainsString("either a 'path' or a 'provider'", $e->getMessage());
            }
        }
    }

    public function testOfflineEntryRejectsPathNotStartingWithSlash(): void
    {
        foreach ([
            'my-module', '//elsewhere.example/page',
            // Not an exact address of plain segments.
            '/a/../b', '/a/%2e%2e/b', '/news?page=2', '/news#top', '/news/', '/',
        ] as $path) {
            try {
                ModuleManifest::fromArray($this->baseManifestData([
                    ['path' => $path, 'label' => 'Mon module', 'role_min' => 'public'],
                ]));
                $this->fail('accepted ' . $path);
            } catch (ModuleException $e) {
                $this->assertStringContainsString("starting with a single '/'", $e->getMessage());
            }
        }
    }

    public function testAProviderNeedsAPrefixOfPlainSegments(): void
    {
        foreach ([null, '/news/', 'news', '/news/*', '/'] as $prefix) {
            $entry = ['provider' => 'X', 'label' => 'Actus', 'role_min' => 'public'];
            if ($prefix !== null) {
                $entry['prefix'] = $prefix;
            }
            try {
                ModuleManifest::fromArray($this->baseManifestData([$entry]));
                $this->fail('accepted prefix ' . var_export($prefix, true));
            } catch (ModuleException $e) {
                $this->assertStringContainsString("needs a 'prefix'", $e->getMessage());
            }
        }
    }

    /**
     * The pattern list #883 replaced: a module still declaring `match` or
     * `prefetch` fails loudly instead of being read as something else.
     */
    public function testTheRetiredMatchAndPrefetchKeysAreRefusedByName(): void
    {
        foreach (['match' => 'exact', 'prefetch' => false] as $key => $value) {
            try {
                ModuleManifest::fromArray($this->baseManifestData([
                    ['path' => '/my-module', 'label' => 'Mon module', 'role_min' => 'public', $key => $value],
                ]));
                $this->fail("accepted '{$key}'");
            } catch (ModuleException $e) {
                $this->assertStringContainsString("'{$key}' no longer exists", $e->getMessage());
            }
        }
    }

    public function testOfflineEntryLastMustBeABoolean(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('offline[0] last must be a boolean');

        ModuleManifest::fromArray($this->baseManifestData([
            ['path' => '/aide', 'label' => 'Aide', 'role_min' => 'public', 'last' => 'oui'],
        ]));
    }

    public function testOfflineEntryRejectsMissingLabel(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("missing or invalid 'label'");

        ModuleManifest::fromArray($this->baseManifestData([
            ['path' => '/my-module', 'role_min' => 'public'],
        ]));
    }

    public function testOfflineEntryRejectsMissingRoleMin(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("missing or invalid 'role_min'");

        ModuleManifest::fromArray($this->baseManifestData([
            ['path' => '/my-module', 'label' => 'Mon module'],
        ]));
    }

    public function testOfflineEntryRejectsInvalidRoleMin(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("invalid role_min");

        ModuleManifest::fromArray($this->baseManifestData([
            ['path' => '/my-module', 'label' => 'Mon module', 'role_min' => 'not-a-role'],
        ]));
    }

    public function testManifestWithNoOfflineSectionDefaultsToEmptyArray(): void
    {
        $manifest = ModuleManifest::fromArray(['id' => 'test', 'name' => 'Test', 'version' => '1.0.0']);

        $this->assertSame([], $manifest->offline);
    }

    public function testFromFileParsesHardDependencies(): void
    {
        $manifest = ModuleManifest::fromFile($this->fixturesDir . '/dependent_module/module.json');

        $this->assertSame(['valid_module'], $manifest->requires);
    }

    public function testManifestWithNoRequiresSectionDefaultsToEmptyArray(): void
    {
        $manifest = ModuleManifest::fromArray(['id' => 'test', 'name' => 'Test', 'version' => '1.0.0']);

        $this->assertSame([], $manifest->requires);
    }

    public function testRequiresRejectsNonArray(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('requires must be an array');

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'requires' => 'other_module',
        ]);
    }

    public function testRequiresRejectsEmptyStringElement(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('requires[1] must be a non-empty string');

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'requires' => ['other_module', ''],
        ]);
    }

    public function testRequiresRejectsNonStringElement(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('requires[0] must be a non-empty string');

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'requires' => [42],
        ]);
    }

    public function testRequiresRejectsDuplicate(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("duplicates module 'other_module'");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'requires' => ['other_module', 'other_module'],
        ]);
    }

    public function testRequiresRejectsSelfReference(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("Module 'test' requires itself");

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'requires' => ['test'],
        ]);
    }

    public function testPositionalConstructionWithoutRequiresStillWorks(): void
    {
        // Core\Module\ModuleManager::discoverModules() builds placeholder
        // manifests exactly like this, positionally, in two places — a new
        // constructor parameter inserted anywhere but last would silently
        // land in the wrong slot there.
        $manifest = new ModuleManifest('ghost', 'ghost', '0.0.0', [], [], [], [], []);

        $this->assertSame('ghost', $manifest->id);
        $this->assertSame('0.0.0', $manifest->version);
        $this->assertSame([], $manifest->storage);
        $this->assertFalse($manifest->enabledByDefault);
        $this->assertSame([], $manifest->requires);
    }

    public function testASettingIsEditableByDefault(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'plain',
            'name' => 'Plain',
            'version' => '1.0.0',
            'settings' => [[
                'key' => 'k',
                'type' => 'text',
                'label' => 'Label',
                'description' => 'Description',
            ]],
        ]);

        $this->assertTrue($manifest->settings[0]['editable']);
    }

    public function testASettingCanDeclareItselfNonEditable(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'plain',
            'name' => 'Plain',
            'version' => '1.0.0',
            'settings' => [[
                'key' => 'k',
                'type' => 'boolean',
                'editable' => false,
                'label' => 'Label',
                'description' => 'Description',
            ]],
        ]);

        $this->assertFalse($manifest->settings[0]['editable']);
    }

    public function testANonBooleanSettingEditableIsRejected(): void
    {
        $this->expectException(ModuleException::class);

        ModuleManifest::fromArray([
            'id' => 'plain',
            'name' => 'Plain',
            'version' => '1.0.0',
            'settings' => [[
                'key' => 'k',
                'type' => 'boolean',
                'editable' => 'false',
                'label' => 'Label',
                'description' => 'Description',
            ]],
        ]);
    }

    public function testVisibleWhenDefaultsToEmpty(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'plain',
            'name' => 'Plain',
            'version' => '1.0.0',
        ]);

        $this->assertSame([], $manifest->visibleWhen);
    }

    public function testVisibleWhenAcceptsASingleFlag(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'receiver',
            'name' => 'Receiver',
            'version' => '1.0.0',
            'visible_when' => ['statistics_receiver'],
        ]);

        $this->assertSame(['statistics_receiver'], $manifest->visibleWhen);
    }

    public function testVisibleWhenAcceptsSeveralFlags(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'toolbox',
            'name' => 'Toolbox',
            'version' => '1.0.0',
            'visible_when' => ['reference_installation', 'local_installation'],
        ]);

        $this->assertSame(['reference_installation', 'local_installation'], $manifest->visibleWhen);
    }

    public function testAnEmptyVisibleWhenMeansAlwaysVisible(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'plain',
            'name' => 'Plain',
            'version' => '1.0.0',
            'visible_when' => [],
        ]);

        $this->assertSame([], $manifest->visibleWhen);
    }

    /**
     * The whole reason visible_when replaced a plain boolean: a typo used
     * to produce a module that silently existed nowhere.
     */
    public function testAnUnknownVisibleWhenFlagIsRejected(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('reference_instalation');

        ModuleManifest::fromArray([
            'id' => 'toolbox',
            'name' => 'Toolbox',
            'version' => '1.0.0',
            'visible_when' => ['reference_instalation'],
        ]);
    }

    public function testAnUnknownVisibleWhenFlagNamesTheKnownSet(): void
    {
        try {
            ModuleManifest::fromArray([
                'id' => 'toolbox',
                'name' => 'Toolbox',
                'version' => '1.0.0',
                'visible_when' => ['nope'],
            ]);
            $this->fail('Expected ModuleException');
        } catch (ModuleException $e) {
            foreach (InstallationProfile::KNOWN_FLAGS as $flag) {
                $this->assertStringContainsString($flag, $e->getMessage());
            }
        }
    }

    public function testANonListVisibleWhenIsRejected(): void
    {
        $this->expectException(ModuleException::class);

        ModuleManifest::fromArray([
            'id' => 'toolbox',
            'name' => 'Toolbox',
            'version' => '1.0.0',
            'visible_when' => ['flag' => 'statistics_receiver'],
        ]);
    }

    public function testAScalarVisibleWhenIsRejected(): void
    {
        $this->expectException(ModuleException::class);

        ModuleManifest::fromArray([
            'id' => 'toolbox',
            'name' => 'Toolbox',
            'version' => '1.0.0',
            'visible_when' => 'statistics_receiver',
        ]);
    }

    public function testANonStringVisibleWhenElementIsRejected(): void
    {
        $this->expectException(ModuleException::class);

        ModuleManifest::fromArray([
            'id' => 'toolbox',
            'name' => 'Toolbox',
            'version' => '1.0.0',
            'visible_when' => [true],
        ]);
    }

    public function testADuplicatedVisibleWhenFlagIsRejected(): void
    {
        $this->expectException(ModuleException::class);

        ModuleManifest::fromArray([
            'id' => 'toolbox',
            'name' => 'Toolbox',
            'version' => '1.0.0',
            'visible_when' => ['local_installation', 'local_installation'],
        ]);
    }

    /**
     * `enabled_by_default` decides whether a module switches itself on the
     * very first time it is discovered, so the shapes that used to be
     * accepted were all the wrong way round: `(bool) "non"` is TRUE.
     * A manifest saying no in any spelling but a JSON boolean said yes.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function refusedEnabledByDefault(): array
    {
        return [
            'the French for no' => ['non'],
            'the word false' => ['false'],
            'a truthy-looking zero string' => ['0'],
            'a float' => [0.1],
            'an int' => [1],
            'a list holding zero' => [[0]],
            'an empty list' => [[]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedEnabledByDefault')]
    public function testANonBooleanEnabledByDefaultIsRejected(mixed $value): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("Module 'toolbox' enabled_by_default must be a boolean");

        ModuleManifest::fromArray([
            'id' => 'toolbox',
            'name' => 'Toolbox',
            'version' => '1.0.0',
            'enabled_by_default' => $value,
        ]);
    }

    public function testEnabledByDefaultAcceptsBothBooleansAndDefaultsToFalse(): void
    {
        $base = ['id' => 'toolbox', 'name' => 'Toolbox', 'version' => '1.0.0'];

        $this->assertFalse(ModuleManifest::fromArray($base)->enabledByDefault);
        $this->assertFalse(ModuleManifest::fromArray($base + ['enabled_by_default' => false])->enabledByDefault);
        $this->assertTrue(ModuleManifest::fromArray($base + ['enabled_by_default' => true])->enabledByDefault);
    }

    /**
     * `description` is rendered on the Modules page, so a cast put
     * literally the word « Array » in front of an administrator — with a
     * PHP warning behind it, and nothing saying which manifest to fix.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function refusedDescription(): array
    {
        return [
            'a list' => [['Une description']],
            'an object' => [['fr' => 'Une description']],
            'an int' => [42],
            'a boolean' => [true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedDescription')]
    public function testANonStringDescriptionIsRejected(mixed $value): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("Module 'toolbox' description must be a string");

        ModuleManifest::fromArray([
            'id' => 'toolbox',
            'name' => 'Toolbox',
            'version' => '1.0.0',
            'description' => $value,
        ]);
    }

    public function testDescriptionAcceptsAStringAndDefaultsToEmpty(): void
    {
        $base = ['id' => 'toolbox', 'name' => 'Toolbox', 'version' => '1.0.0'];

        $this->assertSame('', ModuleManifest::fromArray($base)->description);
        $this->assertSame('', ModuleManifest::fromArray($base + ['description' => ''])->description);
        $this->assertSame(
            "L'atelier",
            ModuleManifest::fromArray($base + ['description' => "L'atelier"])->description
        );
    }

    /**
     * And every manifest this repository ships still loads.
     *
     * The two fields above were read by cast, so no manifest could ever
     * have been refused for them — which means this is the first run where
     * the seventeen that declare `enabled_by_default` have actually been
     * held to declaring a boolean.
     */
    public function testEveryManifestOfThisRepositoryStillLoads(): void
    {
        $manifests = glob(dirname(__DIR__, 3) . '/modules/*/module.json') ?: [];
        $this->assertNotEmpty($manifests);

        foreach ($manifests as $path) {
            $data = json_decode((string) file_get_contents($path), true);
            $this->assertIsArray($data, basename(dirname($path)));

            ModuleManifest::fromArray($data);
        }
    }

    /**
     * `default_on_role_min` is the module-manifest half of Core\
     * Notification\NotificationType::defaultsOnForRole() — optional, and
     * absent on every type that shipped before it, which must keep
     * validating exactly as it did.
     */
    public function testNotificationDefaultOnRoleMinIsOptionalAndDefaultsToNull(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'notifications' => [[
                'id' => 'test.thing',
                'label' => 'L',
                'description' => 'D',
                'group' => 'G',
                'role_min' => 'chief',
                'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
            ]],
        ]);

        $this->assertNull($manifest->notifications[0]['default_on_role_min']);
    }

    public function testNotificationAcceptsADefaultOnRoleMinAboveItsRoleMin(): void
    {
        $manifest = ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'notifications' => [[
                'id' => 'test.thing',
                'label' => 'L',
                'description' => 'D',
                'group' => 'G',
                'role_min' => 'chief',
                'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
                'default_on_role_min' => 'admin',
            ]],
        ]);

        $this->assertSame('admin', $manifest->notifications[0]['default_on_role_min']);
    }

    public function testValidationRejectsAnUnknownDefaultOnRoleMin(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('invalid default_on_role_min');

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'notifications' => [[
                'id' => 'test.thing',
                'label' => 'L',
                'description' => 'D',
                'group' => 'G',
                'role_min' => 'chief',
                'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
                'default_on_role_min' => 'wizard',
            ]],
        ]);
    }

    /**
     * Below role_min it would describe nobody: the type is never offered
     * to that role in the first place, so a default for it is a typo, not
     * a decision.
     */
    public function testValidationRejectsADefaultOnRoleMinBelowRoleMin(): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('must be at or above role_min');

        ModuleManifest::fromArray([
            'id' => 'test',
            'name' => 'Test',
            'version' => '1.0.0',
            'notifications' => [[
                'id' => 'test.thing',
                'label' => 'L',
                'description' => 'D',
                'group' => 'G',
                'role_min' => 'admin',
                'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
                'default_on_role_min' => 'chief',
            ]],
        ]);
    }

    /**
     * Every optional section is read the same way: absent means « none »,
     * present means « validated ». An explicit `null` is present, so it is
     * validated — and refused — instead of passing for an absent key the
     * way `isset()` let it. `"category": null` used to land a module under
     * « Technique » with no word said; `"visible_when": null` used to lift
     * a restriction its author had meant to write.
     *
     * The sections are read from `fromArray()` itself, so one added later
     * is covered without anyone remembering this list.
     *
     * @return array<string, array{string}>
     */
    public static function optionalSections(): array
    {
        preg_match_all(
            "/array_key_exists\\('([a-z_]+)', \\\$data\\)/",
            (string) file_get_contents(dirname(__DIR__, 3) . '/core/Module/ModuleManifest.php'),
            $matches
        );
        $cases = [];
        foreach ($matches[1] as $key) {
            $cases[$key] = [$key];
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('optionalSections')]
    public function testAnExplicitNullSectionIsRefusedRatherThanTakenForAbsent(string $key): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage("Module 'demo'");

        ModuleManifest::fromArray(['id' => 'demo', 'name' => 'Démo', 'version' => '1.0.0', $key => null]);
    }

    /**
     * The provider above only sees sections guarded by
     * `array_key_exists()`. A new one written with `isset($data[…])` would
     * escape it — and bring the silent `null` back — so that spelling is
     * refused outright, and the provider must find the twelve known ones.
     */
    public function testNoOptionalSectionIsGuardedByIsset(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/core/Module/ModuleManifest.php');

        $this->assertStringNotContainsString('isset($data[', $source);
        $this->assertGreaterThanOrEqual(12, count(self::optionalSections()));
    }

    public function testRestoreKeepsNamesTheModulesOwnTables(): void
    {
        $base = ['id' => 'demo', 'name' => 'Demo', 'version' => '1.0.0'];

        $this->assertSame([], $this->restoreKeeps($base));
        $this->assertSame(['demo_promises'], $this->restoreKeeps($base + ['restore_keeps' => ['demo_promises']]));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badRestoreKeeps')]
    public function testRestoreKeepsRefusesAnythingElse(mixed $value): void
    {
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('restore_keeps');

        $this->restoreKeeps(['id' => 'demo', 'name' => 'Demo', 'version' => '1.0.0', 'restore_keeps' => $value]);
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function badRestoreKeeps(): iterable
    {
        yield 'not a list' => ['demo_promises'];
        yield 'a map' => [['table' => 'demo_promises']];
        yield 'another module' => [['finance_accounts']];
        yield 'a core table' => [['members']];
        yield 'not an identifier' => [['demo_a`; DROP TABLE x']];
        yield 'a trailing newline' => [["demo_promises\n"]];
        yield 'not a string' => [[12]];
        yield 'twice' => [['demo_promises', 'demo_promises']];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function restoreKeeps(array $data): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'manifest_');
        file_put_contents($path, (string) json_encode($data));
        try {
            return ModuleManifest::fromFile($path)->restoreKeeps;
        } finally {
            unlink($path);
        }
    }
}
