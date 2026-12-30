<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\SettingService;
use Core\Http\Controller\SitemapController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Seo\CoreSeoPages;
use Core\Seo\SeoPageProviders;
use Core\Seo\SeoRegistry;
use Core\Seo\SitemapService;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;

/**
 * GET /sitemap.xml (#2191): XML when `base_url` is set, a 404 otherwise;
 * cached for five minutes at most, and revalidated by its ETag.
 */
final class SitemapControllerTest extends TestCase
{
    private static function settings(?string $baseUrl): SettingService
    {
        return new class ($baseUrl) extends SettingService {
            public function __construct(private readonly ?string $baseUrl)
            {
            }

            public function get(string $key, ?string $moduleId = null, mixed $default = null): mixed
            {
                return $key === 'base_url' ? $this->baseUrl : $default;
            }
        };
    }

    /** @param array<string, string> $server */
    private static function answer(?string $baseUrl, array $server = []): Response
    {
        // Only fixed paths, so no provider and no database is needed.
        $registry = new SeoRegistry([]);
        $registry->registerModuleEntries('calendar', [['path' => '/calendar', 'provider' => null, 'prefix' => null]]);
        $controller = new SitemapController(
            TestTwig::create(),
            self::settings($baseUrl),
            new SitemapService($registry, new SeoPageProviders())
        );

        return $controller->index(new Request('GET', '/sitemap.xml', [], [], [], $server), []);
    }

    public function testItIsAnXmlDocumentOfThisSitesAddresses(): void
    {
        $response = self::answer('https://unite.example.be');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/xml; charset=UTF-8', $response->getHeaders()['Content-Type']);
        $this->assertSame('public, max-age=300', $response->getHeaders()['Cache-Control']);
        $this->assertStringContainsString('<loc>https://unite.example.be/calendar</loc>', $response->getBody());
    }

    /** Decision D3: without `base_url` there is no address to give, whatever the request's Host. */
    public function testWithoutBaseUrlItIsNotFound(): void
    {
        $response = self::answer('', ['HTTP_HOST' => 'unite.example.be']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString('unite.example.be', $response->getBody());
    }

    public function testTheHostHeaderNeverMakesTheAddress(): void
    {
        $body = self::answer('https://unite.example.be', ['HTTP_HOST' => 'attacker.example'])->getBody();

        $this->assertStringNotContainsString('attacker.example', $body);
    }

    public function testAnUnchangedDocumentIsRevalidatedByItsEtag(): void
    {
        $etag = self::answer('https://unite.example.be')->getHeaders()['ETag'];

        // As sent back by the browser, and as mod_deflate rewrites it.
        foreach ([$etag, substr($etag, 0, -1) . '-gzip"'] as $sent) {
            $response = self::answer('https://unite.example.be', ['HTTP_IF_NONE_MATCH' => $sent]);
            $this->assertSame(304, $response->getStatusCode(), $sent);
            $this->assertSame('', $response->getBody());
            $this->assertSame($etag, $response->getHeaders()['ETag']);
        }
        $stale = self::answer('https://unite.example.be', ['HTTP_IF_NONE_MATCH' => '"old"']);
        $this->assertSame(200, $stale->getStatusCode());
        $this->assertNotSame($etag, self::answer('https://autre.example.be')->getHeaders()['ETag']);
    }

    public function testTheCoreOffersItsOwnPages(): void
    {
        $entries = (new SeoRegistry())->entries();

        $this->assertSame(
            [['module' => 'core', 'path' => null, 'provider' => CoreSeoPages::class, 'prefix' => '/']],
            $entries
        );
    }
}
