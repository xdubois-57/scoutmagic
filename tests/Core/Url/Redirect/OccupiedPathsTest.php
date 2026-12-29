<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Url\Redirect;

use Core\Url\Redirect\PathOccupant;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[Group('database')]
final class OccupiedPathsTest extends TestCase
{
    private RedirectSite $site;

    protected function setUp(): void
    {
        $this->site = new RedirectSite(DatabaseTestHelper::createTestDatabase());
    }

    #[DataProvider('occupied')]
    public function testAnAddressOfTheSiteIsOccupied(string $path, string $kind, ?string $module = null): void
    {
        $occupant = $this->site->occupied->occupantOf($path);

        $this->assertNotNull($occupant, $path);
        $this->assertSame($kind, $occupant->kind);
        $this->assertSame($module, $occupant->moduleName);
    }

    /** @return array<string, array{0: string, 1: string, 2?: string}> */
    public static function occupied(): array
    {
        return [
            'a page' => ['/articles', PathOccupant::PAGE],
            'a page for an id nobody has' => ['/articles/999999', PathOccupant::PAGE],
            'an address that only takes a POST' => ['/envoi', PathOccupant::PAGE],
            'spelled with escapes' => ['/%61rticles', PathOccupant::PAGE],
            'a module that is not enabled' => ['/news', PathOccupant::PAGE, 'Actualités'],
            'a dynamic page of such a module' => ['/news/999999', PathOccupant::PAGE, 'Actualités'],
            'a file of the web folder' => ['/sw.js', PathOccupant::FILE],
            'the cron entry point' => ['/cron.php', PathOccupant::FILE],
            'a folder of the web folder' => ['/assets', PathOccupant::TECHNICAL],
            'a style sheet that does not exist' => ['/assets/absent.css', PathOccupant::TECHNICAL],
            'an API call that does not exist' => ['/api/absent', PathOccupant::TECHNICAL],
            'a short link that does not exist' => ['/s/absent', PathOccupant::TECHNICAL],
            'the front controller by its name' => ['/index.php/v4', PathOccupant::TECHNICAL],
            'a hidden file' => ['/.env', PathOccupant::TECHNICAL],
            'a well-known address' => ['/.well-known/security.txt', PathOccupant::TECHNICAL],
        ];
    }

    public function testAnOldAddressIsFree(): void
    {
        foreach (['/v4/nouvelles.php', '/articles/', '/Articles', '/apiculture', '/s2', '/articles/douze'] as $path) {
            $this->assertNull($this->site->occupied->occupantOf($path), $path);
        }
    }

    public function testATextPageIsOccupiedEvenHidden(): void
    {
        $id = $this->site->textPages->insert('charte', 'Charte', 'La charte', 'notre_unite', null, 1);
        $this->assertNotNull($this->site->occupied->occupantOf('/pages/charte'));

        $this->site->textPages->setActive($id, false);
        $this->assertNotNull($this->site->occupied->occupantOf('/pages/charte'));
        $this->assertNull($this->site->occupied->occupantOf('/pages/autre'));
    }

    /** A module kept off this installation altogether still owns its addresses. */
    public function testAModuleHiddenFromThisInstallationCounts(): void
    {
        $directory = dirname(__DIR__, 3) . '/fixtures/modules';
        $site = new RedirectSite($this->site->pdo, $directory);
        $manifest = json_decode((string) file_get_contents($directory . '/visible_when_module/module.json'), true);
        $path = $manifest['routes'][0]['path'] ?? null;
        $this->assertIsString($path);

        $this->assertSame($manifest['name'], $site->occupied->occupantOf($path)?->moduleName);
    }
}
