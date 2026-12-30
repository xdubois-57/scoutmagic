<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

/**
 * GET /sitemap.xml (Core\Http\Controller\SitemapController) — the pages
 * the entries of Core\Seo\SeoRegistry offer, as absolute addresses of
 * THIS site (#2191).
 *
 * **Computed on every request**, from the same rule each page applies to
 * itself: an article whose indexing deadline has just passed leaves the
 * sitemap with no task to run, and a module switched off takes its pages
 * with it, because it no longer registers its entries.
 *
 * **The address is `base_url`'s, never the request's.** A Host header is
 * whatever the client sent; a sitemap built from it would hand a search
 * engine somebody else's domain. No `base_url`, no sitemap (decision D3).
 *
 * **Nobody is asking.** No provider is given a role, an e-mail or a
 * session, so a signed-in administrator reads the very same document as
 * an anonymous visitor — there is no other document to read.
 */
final class SitemapService
{
    /** The protocol's own limit for one file; a unit stays far below it. */
    public const MAX_URLS = 50000;

    public function __construct(
        private readonly SeoRegistry $registry,
        private readonly SeoPageProviders $providers,
    ) {
    }

    /**
     * The site's address without its trailing slash, or null when
     * `base_url` is not a usable absolute http(s) address.
     */
    public static function origin(?string $baseUrl): ?string
    {
        $baseUrl = rtrim(trim((string) $baseUrl), '/');
        $parts = parse_url($baseUrl);
        if (
            $baseUrl === '' || !is_array($parts)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])
        ) {
            return null;
        }

        return $baseUrl;
    }

    /**
     * Every page offered, once each, the first entry naming a path winning.
     *
     * @return list<SeoPage>
     */
    public function pages(): array
    {
        $pages = [];
        foreach ($this->registry->entries() as $entry) {
            foreach ($this->pagesOf($entry) as $page) {
                $pages[$page->path] ??= $page;
                if (count($pages) >= self::MAX_URLS) {
                    break 2;
                }
            }
        }

        return array_values($pages);
    }

    /** The XML document, or null when there is no `base_url` to build it from. */
    public function render(?string $baseUrl): ?string
    {
        $origin = self::origin($baseUrl);
        if ($origin === null) {
            return null;
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($this->pages() as $page) {
            $xml .= '  <url><loc>' . self::escape($origin . $page->path) . '</loc>';
            if ($page->lastModified !== null) {
                $xml .= '<lastmod>' . $page->lastModified->format('Y-m-d') . '</lastmod>';
            }
            $xml .= "</url>\n";
        }

        return $xml . "</urlset>\n";
    }

    /**
     * @param array{module: string, path: ?string, provider: ?string, prefix: ?string} $entry
     * @return list<SeoPage>
     */
    private function pagesOf(array $entry): array
    {
        if ($entry['path'] !== null) {
            return SeoRegistry::isPlainPath($entry['path']) ? [new SeoPage($entry['path'])] : [];
        }
        $provider = $entry['provider'] !== null ? $this->providers->get($entry['provider']) : null;
        if ($provider === null || $entry['prefix'] === null) {
            return [];
        }

        // A provider never widens its entry: a page outside the declared
        // prefix — or anything that is not a plain path — is dropped.
        $prefix = $entry['prefix'];

        return array_values(array_filter(
            $provider->seoPages(),
            static fn (SeoPage $page): bool => SeoRegistry::isPlainPath($page->path)
                && SeoRegistry::isUnder($page->path, $prefix)
        ));
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
