<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Seo;

use Core\Seo\SeoPage;
use Core\Seo\SeoPageProvider;
use Core\Seo\SeoPageProviders;
use Core\Seo\SeoRegistry;
use Core\Seo\SitemapService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The sitemap (#2191): absolute addresses of THIS site only, built from
 * `base_url`; what each entry offers and nothing beyond it; every page
 * once; valid, escaped XML.
 */
final class SitemapServiceTest extends TestCase
{
    /**
     * A registry whose core entry answers $home, plus one module entry per
     * key of $modules — a test double's class — and the fixed paths given.
     *
     * @param list<SeoPage> $home
     * @param array<class-string<FakeSeoPages>, array{prefix: string, pages: list<SeoPage>}> $modules
     * @param list<string> $paths fixed paths of a module
     */
    private static function sitemap(array $home, array $modules = [], array $paths = []): SitemapService
    {
        $providers = new SeoPageProviders();
        $providers->register(new FakeHomePages($home));
        $registry = new SeoRegistry([
            ['module' => 'core', 'path' => null, 'provider' => FakeHomePages::class, 'prefix' => '/'],
        ]);
        foreach ($modules as $class => $entry) {
            $providers->register(new $class($entry['pages']));
            $registry->registerModuleEntries('m', [
                ['path' => null, 'provider' => $class, 'prefix' => $entry['prefix']],
            ]);
        }
        foreach ($paths as $path) {
            $registry->registerModuleEntries('m', [['path' => $path, 'provider' => null, 'prefix' => null]]);
        }

        return new SitemapService($registry, $providers);
    }

    /** @return list<string> */
    private static function locs(string $xml): array
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml), 'the sitemap is well-formed XML');
        $locs = [];
        foreach ($document->getElementsByTagNameNS('http://www.sitemaps.org/schemas/sitemap/0.9', 'loc') as $loc) {
            $locs[] = $loc->textContent;
        }

        return $locs;
    }

    public function testEveryAddressIsAbsoluteAndBuiltFromBaseUrl(): void
    {
        $xml = (string) self::sitemap([new SeoPage('/')], [FakeNewsPages::class => [
            'prefix' => '/news',
            'pages' => [new SeoPage('/news'), new SeoPage('/news/12')],
        ]], ['/calendar'])->render('https://unite.example.be/');

        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
        $this->assertSame([
            'https://unite.example.be/',
            'https://unite.example.be/news',
            'https://unite.example.be/news/12',
            'https://unite.example.be/calendar',
        ], self::locs($xml));
    }

    /** @return array<string, array{0: ?string}> */
    public static function unusableBaseUrls(): array
    {
        return [
            'not set' => [null],
            'empty' => [''],
            'a path' => ['/scouts'],
            'another scheme' => ['ftp://unite.example.be'],
            'no host' => ['https://'],
            'a query' => ['https://unite.example.be/?x=1'],
            'a user' => ['https://admin@unite.example.be'],
        ];
    }

    /** Decision D3: no `base_url`, no sitemap — never an address taken from the request. */
    #[DataProvider('unusableBaseUrls')]
    public function testWithoutAUsableBaseUrlThereIsNoSitemap(?string $baseUrl): void
    {
        $this->assertNull(SitemapService::origin($baseUrl));
        $this->assertNull(self::sitemap([new SeoPage('/')])->render($baseUrl));
    }

    public function testAnInstallationInASubdirectoryKeepsItsPath(): void
    {
        $this->assertSame(
            ['http://localhost/scouts/', 'http://localhost/scouts/calendar'],
            self::locs((string) self::sitemap([new SeoPage('/')], [], ['/calendar'])->render('http://localhost/scouts'))
        );
    }

    /** A provider can never widen what its entry declares. */
    public function testAPageOutsideItsPrefixOrNotAPlainPathIsDropped(): void
    {
        $pages = self::sitemap([new SeoPage('/')], [FakeNewsPages::class => ['prefix' => '/news', 'pages' => [
            new SeoPage('/news/1'),
            new SeoPage('/newsletter'),
            new SeoPage('/admin/members'),
            new SeoPage('/news/2?page=2'),
            new SeoPage('/news/../admin'),
            new SeoPage('//elsewhere.example/news'),
            new SeoPage('/news/a%2Fb'),
        ]]])->pages();

        $this->assertSame(['/', '/news/1'], array_map(static fn (SeoPage $page): string => $page->path, $pages));
    }

    public function testEveryPageIsListedOnceTheFirstEntryWinning(): void
    {
        $date = new \DateTimeImmutable('2026-11-02 10:00:00');
        $pages = self::sitemap([new SeoPage('/')], [
            FakeNewsPages::class => [
                'prefix' => '/news',
                'pages' => [new SeoPage('/news', $date), new SeoPage('/news')],
            ],
            FakeOtherPages::class => ['prefix' => '/news', 'pages' => [new SeoPage('/news')]],
        ], ['/news'])->pages();

        $this->assertSame(['/', '/news'], array_map(static fn (SeoPage $page): string => $page->path, $pages));
        $this->assertSame($date, $pages[1]->lastModified);
    }

    /** A provider nobody registered contributes nothing rather than failing the document. */
    public function testAnUnregisteredProviderContributesNothing(): void
    {
        $registry = new SeoRegistry();
        $registry->registerModuleEntries('m', [['path' => null, 'provider' => 'Nobody', 'prefix' => '/x']]);

        $this->assertSame([], (new SitemapService($registry, new SeoPageProviders()))->pages());
    }

    public function testTheModificationDateIsGivenOnlyWhenKnown(): void
    {
        $xml = (string) self::sitemap([
            new SeoPage('/'),
            new SeoPage('/pages/camp', new \DateTimeImmutable('2026-10-31 23:59:00')),
        ])->render('https://unite.example.be');

        $this->assertStringContainsString('<url><loc>https://unite.example.be/</loc></url>', $xml);
        $this->assertStringContainsString(
            '<url><loc>https://unite.example.be/pages/camp</loc><lastmod>2026-10-31</lastmod></url>',
            $xml
        );
    }

    public function testTheAddressIsEscaped(): void
    {
        $xml = (string) self::sitemap([new SeoPage('/')])->render('https://unite.example.be/a&b<c>');

        $this->assertStringContainsString('<loc>https://unite.example.be/a&amp;b&lt;c&gt;/</loc>', $xml);
        $this->assertSame(['https://unite.example.be/a&b<c>/'], self::locs($xml));
    }

    /** The protocol allows 50 000 addresses in one file; never one more. */
    public function testNeverMoreAddressesThanOneFileAllows(): void
    {
        $many = [];
        for ($i = 1; $i <= SitemapService::MAX_URLS + 5; $i++) {
            $many[] = new SeoPage('/news/' . $i);
        }

        $pages = self::sitemap(
            [new SeoPage('/')],
            [FakeNewsPages::class => ['prefix' => '/news', 'pages' => $many]]
        )->pages();

        $this->assertCount(SitemapService::MAX_URLS, $pages);
    }

    public function testPrefixesAndPlainPaths(): void
    {
        $this->assertTrue(SeoRegistry::isUnder('/news', '/news'));
        $this->assertTrue(SeoRegistry::isUnder('/news/3', '/news'));
        $this->assertFalse(SeoRegistry::isUnder('/newsletter', '/news'));
        $this->assertTrue(SeoRegistry::isUnder('/anything', '/'));
        $this->assertTrue(SeoRegistry::isPlainPath('/'));
        $this->assertTrue(SeoRegistry::isPlainPath('/locations/chalet-des-bois'));
        foreach (['', 'news', '/news/', '/News', '/a b', '/a/./b', '/é'] as $path) {
            $this->assertFalse(SeoRegistry::isPlainPath($path), $path);
        }
    }
}

/** A provider answering the pages it was given. */
abstract class FakeSeoPages implements SeoPageProvider
{
    /** @param list<SeoPage> $pages */
    public function __construct(private readonly array $pages)
    {
    }

    /** @var list<string> every path asked, in order: Core\Seo\SeoPageLocator asks only the providers it must */
    public array $asked = [];

    public function seoPages(): array
    {
        return $this->pages;
    }

    public function seoPage(string $path): ?SeoPage
    {
        $this->asked[] = $path;
        foreach ($this->pages as $page) {
            if ($page->path === $path) {
                return $page;
            }
        }

        return null;
    }
}

final class FakeHomePages extends FakeSeoPages
{
}

final class FakeNewsPages extends FakeSeoPages
{
}

final class FakeOtherPages extends FakeSeoPages
{
}
