<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Seo;

use Core\Seo\SeoPage;
use Core\Seo\SeoPageLocator;
use Core\Seo\SeoPageProviders;
use Core\Seo\SeoRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The page being shown, as the sitemap offers it (#2191, lot C): the same
 * entries, the same order, and only the providers that could answer.
 */
final class SeoPageLocatorTest extends TestCase
{
    private FakeHomePages $home;
    private FakeNewsPages $news;
    private FakeOtherPages $other;
    private SeoPageLocator $locator;

    protected function setUp(): void
    {
        $this->home = new FakeHomePages([new SeoPage('/', null, 'Accueil'), new SeoPage('/news/1', null, 'Volé')]);
        $this->news = new FakeNewsPages([new SeoPage('/news/1', null, 'Article'), new SeoPage('/news/2')]);
        $this->other = new FakeOtherPages([new SeoPage('/ailleurs')]);
        $providers = new SeoPageProviders();
        foreach ([$this->home, $this->news, $this->other] as $provider) {
            $providers->register($provider);
        }
        $registry = new SeoRegistry([
            ['module' => 'core', 'path' => null, 'provider' => FakeHomePages::class, 'prefix' => '/'],
        ]);
        $registry->registerModuleEntries('news', [
            ['path' => null, 'provider' => FakeNewsPages::class, 'prefix' => '/news'],
            ['path' => '/calendar', 'provider' => null, 'prefix' => null],
        ]);
        $registry->registerModuleEntries('other', [
            // Declares /other but would answer /ailleurs: never asked about it.
            ['path' => null, 'provider' => FakeOtherPages::class, 'prefix' => '/other'],
        ]);
        $this->locator = new SeoPageLocator($registry, $providers);
    }

    public function testThePageIsFoundWithItsDescription(): void
    {
        $this->assertEquals(new SeoPage('/', null, 'Accueil'), $this->locator->find('/'));
        $this->assertEquals(new SeoPage('/news/2'), $this->locator->find('/news/2'));
        $this->assertEquals(new SeoPage('/calendar'), $this->locator->find('/calendar'));
    }

    public function testTheFirstEntryWinsAsInTheSitemap(): void
    {
        $this->assertSame('Volé', $this->locator->find('/news/1')?->description);
    }

    public function testOnlyAProviderWhosePrefixCoversThePathIsAsked(): void
    {
        $this->assertNull($this->locator->find('/ailleurs'));
        $this->assertSame([], $this->other->asked, 'outside its prefix');
        $this->locator->find('/news/2');
        $this->assertSame(['/ailleurs', '/news/2'], $this->home->asked);
        $this->assertSame(['/news/2'], $this->news->asked);
    }

    public function testNothingForAPageNoEntryOffers(): void
    {
        foreach (['/news/3', '/calendar/2026', '/news/2?x=1', '/News/2', '', '/a b'] as $path) {
            $this->assertNull($this->locator->find($path), $path);
        }
    }

    public function testAProviderAnsweringAnotherPathIsIgnored(): void
    {
        $providers = new SeoPageProviders();
        $providers->register(new FakeHomePages([new SeoPage('/')]));
        $liar = new class extends \Tests\Core\Seo\FakeSeoPages {
            public function __construct()
            {
                parent::__construct([]);
            }

            public function seoPage(string $path): ?SeoPage
            {
                return new SeoPage('/ailleurs');
            }
        };
        $providers->register($liar);
        $registry = new SeoRegistry([
            ['module' => 'core', 'path' => null, 'provider' => $liar::class, 'prefix' => '/'],
        ]);

        $this->assertNull((new SeoPageLocator($registry, $providers))->find('/x'));
    }
}
