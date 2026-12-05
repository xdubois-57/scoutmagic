<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Module;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Cookie\CookieConsentService;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Module\ModuleException;
use Core\Module\ModuleManager;
use Core\Module\ModuleManifest;
use Core\Module\ModuleRegistryRepository;
use Core\Security\Role;
use Core\View\MenuBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The `privacy` section of module.json (chantier #1672 IT-02) and the list
 * the module manager hands Core\Privacy from it: every module on disk,
 * shown on this installation or not, enabled or not.
 */
#[Group('database')]
final class ModulePrivacyManifestTest extends TestCase
{
    private string $modulesDir = '';

    protected function tearDown(): void
    {
        if ($this->modulesDir !== '' && is_dir($this->modulesDir)) {
            foreach (glob($this->modulesDir . '/*/module.json') ?: [] as $file) {
                unlink($file);
                rmdir(dirname($file));
            }
            foreach (glob($this->modulesDir . '/*') ?: [] as $dir) {
                rmdir($dir);
            }
            rmdir($this->modulesDir);
        }
    }

    public function testAManifestNamesItsTwoProviders(): void
    {
        $manifest = ModuleManifest::fromArray(self::manifest('mass_mail', [
            'declarations' => 'Modules\\MassMail\\Privacy\\MassMailProcessingDeclarations',
            'data_provider' => 'Modules\\MassMail\\Privacy\\MassMailPersonalDataProvider',
        ]));

        $this->assertSame('Modules\\MassMail\\Privacy\\MassMailProcessingDeclarations', $manifest->privacyDeclarations);
        $this->assertSame('Modules\\MassMail\\Privacy\\MassMailPersonalDataProvider', $manifest->privacyDataProvider);
    }

    public function testEitherProviderMayBeLeftOutAndAManifestWithoutTheSectionHasNone(): void
    {
        $onlyData = ModuleManifest::fromArray(self::manifest('rental', [
            'data_provider' => 'Modules\\Rental\\Privacy\\RentalPersonalDataProvider',
        ]));
        $this->assertNull($onlyData->privacyDeclarations);

        $none = ModuleManifest::fromArray(self::manifest('rental', null));
        $this->assertNull($none->privacyDeclarations);
        $this->assertNull($none->privacyDataProvider);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidSections(): iterable
    {
        yield 'a list' => [['Modules\\Rental\\Privacy\\X']];
        yield 'a string' => ['Modules\\Rental\\Privacy\\X'];
        yield 'an empty object' => [[]];
        yield 'an unknown key' => [['provider' => 'Modules\\Rental\\Privacy\\X']];
        yield 'a class of another module' => [['data_provider' => 'Modules\\Finance\\Privacy\\X']];
        yield 'a class of the core' => [['data_provider' => 'Core\\Privacy\\CoreProvider\\CorePersonalDataProvider']];
        yield 'not a class name' => [['data_provider' => 'Modules\\Rental\\Privacy\\X; drop']];
        yield 'not a string' => [['declarations' => 42]];
        yield 'an explicit null' => [['declarations' => null]];
        yield 'an explicit null beside a provider' => [[
            'declarations' => null,
            'data_provider' => 'Modules\\Rental\\Privacy\\RentalPersonalDataProvider',
        ]];
    }

    #[DataProvider('invalidSections')]
    public function testAMalformedSectionRejectsTheManifest(mixed $privacy): void
    {
        $this->expectException(ModuleException::class);

        ModuleManifest::fromArray(self::manifest('rental', $privacy));
    }

    public function testEveryModuleOnDiskAnswersShownOrNotEnabledOrNot(): void
    {
        $this->modulesDir = sys_get_temp_dir() . '/privacy-modules-' . bin2hex(random_bytes(4));
        mkdir($this->modulesDir);
        $this->writeManifest('rental', self::manifest('rental', [
            'data_provider' => 'Modules\\Rental\\Privacy\\RentalPersonalDataProvider',
        ]));
        $this->writeManifest('hidden', self::manifest('hidden', [
            'data_provider' => 'Modules\\Hidden\\Privacy\\HiddenPersonalDataProvider',
        ]) + ['visible_when' => ['statistics_receiver']]);
        $this->writeManifest('broken', ['id' => 'broken']);
        $this->writeManifest('plain', self::manifest('plain', null));

        $pdo = DatabaseTestHelper::createTestDatabase();
        $registry = new ModuleRegistryRepository($pdo);
        $registry->upsert('rental', true, '1.0.0', null);
        $registry->upsert('gone', true, '1.0.0', null);
        $manager = new ModuleManager(
            $this->modulesDir,
            new SettingService(new SettingRepository($pdo)),
            new CookieConsentService([]),
            new MenuBuilder(Role::fromString('admin')),
            $registry,
            new JournalService(new JournalRepository($pdo)),
            new Router()
        );
        // The broken manifest is logged once, as on a real request: kept
        // out of the test output.
        $log = $this->modulesDir . '.log';
        $previous = ini_set('error_log', $log);
        try {
            $manager->loadEnabledModules();
            $entries = [];
            foreach ($manager->modulePrivacyEntries() as $entry) {
                $entries[$entry->moduleId] = $entry;
            }
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertSame(['broken', 'gone', 'hidden', 'plain', 'rental'], array_keys($entries));
        $this->assertTrue($entries['rental']->enabled);
        $this->assertSame('Module rental', $entries['rental']->moduleName);
        $this->assertSame('Modules\\Rental\\Privacy\\RentalPersonalDataProvider', $entries['rental']->dataProviderClass);
        $this->assertFalse($entries['hidden']->enabled);
        $this->assertSame(
            'Modules\\Hidden\\Privacy\\HiddenPersonalDataProvider',
            $entries['hidden']->dataProviderClass,
            'A module hidden on this installation may still hold data from when it was shown.'
        );
        $this->assertTrue($entries['broken']->unreadable);
        $this->assertTrue($entries['gone']->unreadable, 'Its code is gone; its tables may not be.');
        $this->assertFalse($entries['plain']->unreadable);
        $this->assertNull($entries['plain']->dataProviderClass);
    }

    /**
     * @param array<string, mixed>|null|mixed $privacy
     * @return array<string, mixed>
     */
    private static function manifest(string $id, mixed $privacy): array
    {
        $manifest = ['id' => $id, 'name' => 'Module ' . $id, 'version' => '1.0.0'];
        if ($privacy !== null) {
            $manifest['privacy'] = $privacy;
        }

        return $manifest;
    }

    /** @param array<string, mixed> $manifest */
    private function writeManifest(string $dir, array $manifest): void
    {
        mkdir($this->modulesDir . '/' . $dir);
        file_put_contents($this->modulesDir . '/' . $dir . '/module.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    }
}
