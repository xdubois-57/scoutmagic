<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

/**
 * One page this site offers to search engines (#2191).
 *
 * A path of this site, never an address: the absolute form is built from
 * `base_url` by whoever renders it (Core\Seo\SitemapService), so no
 * provider can point a search engine anywhere else, and no request's Host
 * header ever reaches it.
 *
 * `lastModified` is only given when the content's own modification date
 * is known: a date renewed on every generation would tell a search engine
 * that everything changed all the time, which is worse than saying nothing.
 *
 * `description` is the page's `<meta name="description">`, rendered by
 * `base.html.twig` with the canonical address (#2191, lot C) — null when
 * the page has none to give, or renders its own (an article's summary).
 *
 * `structuredData` is its schema.org object, without `@context`, its
 * addresses given as paths (#2191, lot D): Core\Seo\StructuredData makes
 * them absolute and renders the JSON-LD block.
 */
final class SeoPage
{
    public function __construct(
        public readonly string $path,
        public readonly ?\DateTimeImmutable $lastModified = null,
        public readonly ?string $description = null,
        /** @var array<string, mixed>|null */
        public readonly ?array $structuredData = null,
    ) {
    }
}
