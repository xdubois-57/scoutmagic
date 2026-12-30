<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

/**
 * « Is the page being shown one the site offers to search engines? » —
 * asked by `base.html.twig` for its canonical address and its description
 * (#2191, lot C), with the very entries the sitemap is built from.
 *
 * The entries are read in the sitemap's own order, and the first that
 * offers the path answers — the sitemap keeps the first of two pages at
 * one path too (Core\Seo\SitemapService) — but only a provider whose
 * prefix covers the path is asked at all, about that one path. A page no
 * entry offers gets nothing: no canonical, no promoted description — its
 * own template still decides its `robots`.
 */
final class SeoPageLocator
{
    public function __construct(
        private readonly SeoRegistry $registry,
        private readonly SeoPageProviders $providers,
    ) {
    }

    public function find(string $path): ?SeoPage
    {
        if (!SeoRegistry::isPlainPath($path)) {
            return null;
        }

        foreach ($this->registry->entries() as $entry) {
            if ($entry['path'] !== null) {
                if ($entry['path'] === $path) {
                    return new SeoPage($path);
                }
                continue;
            }
            if ($entry['provider'] === null || $entry['prefix'] === null
                || !SeoRegistry::isUnder($path, $entry['prefix'])
            ) {
                continue;
            }
            $page = $this->providers->get($entry['provider'])?->seoPage($path);
            if ($page !== null && $page->path === $path) {
                return $page;
            }
        }

        return null;
    }
}
