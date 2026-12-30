<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Seo;

use Core\Seo\SeoPage;
use Core\Seo\SeoPageProvider;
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
    public function __construct(private readonly RentalAssetRepository $assets)
    {
    }

    public function seoPages(): array
    {
        $pages = [new SeoPage('/locations')];
        foreach ($this->assets->findAllPublic() as $asset) {
            $pages[] = new SeoPage('/locations/' . $asset->slug);
        }

        return $pages;
    }
}
