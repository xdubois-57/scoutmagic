<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use Core\Module\ModuleManifest;
use Core\Seo\SeoPageProvider;
use Core\Seo\SeoRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every provider a `seo` entry names is a real provider, registered in the
 * composition root (#2191) — the twin of OfflinePageProvidersAreWiredTest.
 *
 * A provider declared and never registered contributes nothing to the
 * sitemap (Core\Seo\SitemapService skips it rather than fail the whole
 * document over one module's wiring), so without this test a module's
 * pages could silently never be offered to a search engine.
 */
final class SeoPageProvidersAreWiredTest extends TestCase
{
    public function testEveryDeclaredProviderIsAProviderAndIsRegistered(): void
    {
        $root = dirname(__DIR__, 2);
        $index = (string) file_get_contents($root . '/public/index.php');

        $declared = [];
        foreach ((new SeoRegistry())->entries() as $entry) {
            if ($entry['provider'] !== null) {
                $declared[$entry['provider']] = 'core';
            }
        }
        foreach (glob($root . '/modules/*/module.json') ?: [] as $manifest) {
            // Loading it is the manifest's own check of each entry.
            foreach (ModuleManifest::fromFile($manifest)->seo as $entry) {
                if ($entry['provider'] !== null) {
                    $declared[$entry['provider']] = basename(dirname($manifest));
                }
            }
        }

        $this->assertArrayHasKey(\Modules\News\Seo\NewsSeoPages::class, $declared);
        foreach ($declared as $class => $owner) {
            $this->assertTrue(
                is_subclass_of($class, SeoPageProvider::class),
                "{$owner}: {$class} is no SeoPageProvider"
            );
            $this->assertStringContainsString(
                '$seoPageProviders->register(new \\' . $class . '(',
                $index,
                "{$owner}: {$class} is declared in a seo entry but never registered in public/index.php"
            );
        }
    }
}
