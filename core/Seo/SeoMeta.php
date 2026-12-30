<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

use Core\Config\SettingService;

/**
 * The canonical address and the description of the page being shown, when
 * it is one the site offers to search engines (#2191, lot C) — the Twig
 * global `seo_meta`, read by `base.html.twig`.
 *
 * With its JSON-LD block (lot D) when the page has one.
 *
 * Asked lazily: only a page that renders the base layout pays for the one
 * lookup, once per request. Nothing without `base_url` (D3), nothing for a
 * request other than GET, and nothing for a page no entry offers.
 */
final class SeoMeta
{
    /** @var array{canonical: string, description: ?string, json_ld: ?string}|null|false false until asked */
    private array|null|false $answer = false;

    public function __construct(
        private readonly SeoPageLocator $locator,
        private readonly SettingService $settings,
        private readonly string $method,
        private readonly string $path,
    ) {
    }

    /** @return array{canonical: string, description: ?string, json_ld: ?string}|null */
    public function current(): ?array
    {
        if ($this->answer === false) {
            $this->answer = $this->compute();
        }

        return $this->answer;
    }

    /** @return array{canonical: string, description: ?string, json_ld: ?string}|null */
    private function compute(): ?array
    {
        if ($this->method !== 'GET') {
            return null;
        }
        $origin = SitemapService::origin((string) ($this->settings->get('base_url') ?? ''));
        if ($origin === null) {
            return null;
        }
        $page = $this->locator->find($this->path);

        if ($page === null) {
            return null;
        }

        return [
            'canonical' => $origin . $page->path,
            'description' => $page->description,
            'json_ld' => $page->structuredData !== null ? StructuredData::toJson($page->structuredData, $origin) : null,
        ];
    }
}
