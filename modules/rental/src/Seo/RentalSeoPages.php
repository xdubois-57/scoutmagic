<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Seo;

use Core\Seo\Excerpt;
use Core\Seo\SeoPage;
use Core\Seo\SeoPageProvider;
use Core\View\EditableContentService;
use Modules\Rental\Document\AssetPresentation;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;

/**
 * The rentals offered to search engines (#2191, decision D1): the list,
 * and every asset the public site shows — public and not archived, the
 * very test Controller\RentalPublicController applies before answering
 * anything but a 404. An asset taken off the public site leaves the
 * sitemap with it.
 *
 * Only the asset's own page: its gallery, conditions and request form are
 * reachable from it, and a form is never a page to promote.
 *
 * **No `lastmod`.** The asset's `updated_at` also moves when a manager
 * changes its landlord, VAT note or calendar publication — nothing a
 * visitor reads on the page — and a date that does not say when the page
 * changed is worse than none (sitemaps.org; #2191).
 */
final class RentalSeoPages implements SeoPageProvider
{
    public function __construct(
        private readonly RentalAssetRepository $assets,
        private readonly EditableContentService $contents,
    ) {
    }

    public function seoPages(): array
    {
        $pages = [new SeoPage('/locations')];
        foreach ($this->assets->findAllPublic() as $asset) {
            $pages[] = $this->pageOf($asset);
        }

        return $pages;
    }

    public function seoPage(string $path): ?SeoPage
    {
        if ($path === '/locations') {
            return new SeoPage('/locations');
        }
        if (preg_match('~^/locations/([a-z0-9-]+)$~', $path, $m) !== 1) {
            return null;
        }
        $asset = $this->assets->findBySlug($m[1]);

        return $asset !== null && $asset->isPubliclyVisible() ? $this->pageOf($asset) : null;
    }

    /**
     * Described by the start of its « Présentation du bien » (D5) — the
     * text the unit wrote, never the placeholder shown while it has not.
     */
    private function pageOf(RentalAsset $asset): SeoPage
    {
        return new SeoPage(
            '/locations/' . $asset->slug,
            null,
            Excerpt::of($this->contents->get(AssetPresentation::key($asset->id, 'intro')))
        );
    }
}
