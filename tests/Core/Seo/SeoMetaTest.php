<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Seo;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Seo\SeoMeta;
use Core\Seo\SeoPage;
use Core\Seo\SeoPageLocator;
use Core\Seo\SeoPageProviders;
use Core\Seo\SeoRegistry;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The canonical address and the description of the page being shown
 * (#2191, lot C): from base_url, never from the request; only for a GET
 * of a page the sitemap offers; asked once.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class SeoMetaTest extends TestCase
{
    private SettingService $settings;
    private FakeHomePages $home;

    protected function setUp(): void
    {
        $this->settings = new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()));
        $this->settings->register('base_url', '', 'url', 'URL de base', '');
        $this->home = new FakeHomePages([
            new SeoPage('/', null, 'Accueil', ['@type' => 'Organization', 'url' => '/', 'name' => 'Unité']),
            new SeoPage('/pages/asbl'),
        ]);
    }

    private function meta(string $path, string $method = 'GET'): SeoMeta
    {
        $providers = new SeoPageProviders();
        $providers->register($this->home);
        $registry = new SeoRegistry([
            ['module' => 'core', 'path' => null, 'provider' => FakeHomePages::class, 'prefix' => '/'],
        ]);

        return new SeoMeta(new SeoPageLocator($registry, $providers), $this->settings, $method, $path);
    }

    public function testTheCanonicalIsTheSitemapsAddress(): void
    {
        $this->settings->set('base_url', 'https://unite.example/');

        $this->assertSame(
            [
                'canonical' => 'https://unite.example/',
                'description' => 'Accueil',
                'json_ld' => '{"@context":"https://schema.org","@type":"Organization","url":"https://unite.example/",'
                    . '"name":"Unité"}',
            ],
            $this->meta('/')->current()
        );
        $this->assertSame(
            ['canonical' => 'https://unite.example/pages/asbl', 'description' => null, 'json_ld' => null],
            $this->meta('/pages/asbl')->current()
        );
    }

    public function testNothingWithoutBaseUrl(): void
    {
        $this->assertNull($this->meta('/')->current());
        $this->assertSame([], $this->home->asked, 'nothing is even looked up');
    }

    public function testNothingForAnotherMethodOrAPageNotOffered(): void
    {
        $this->settings->set('base_url', 'https://unite.example');

        $this->assertNull($this->meta('/', 'POST')->current());
        $this->assertNull($this->meta('/pages/autre')->current());
    }

    public function testAskedOnce(): void
    {
        $this->settings->set('base_url', 'https://unite.example');
        $meta = $this->meta('/');

        $meta->current();
        $meta->current();
        $this->assertNull($this->meta('/membres')->current());
        $this->meta('/membres')->current();

        $this->assertSame(['/', '/membres', '/membres'], $this->home->asked, 'once per request, a null included');
    }
}
