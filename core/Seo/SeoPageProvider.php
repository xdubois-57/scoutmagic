<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

/**
 * Names the pages of one module, or of the core, that search engines are
 * offered (#2191).
 *
 * **The one rule of eligibility for its content.** The sitemap lists what
 * this returns, and the page metadata added later reads the same list, so
 * a page is never in one and missing from the other. Whatever a provider
 * leaves out is not promoted anywhere; the page keeps the `robots`
 * directive its own template already sets.
 *
 * Declared by class name in a `seo` entry (a module's `module.json`, or
 * Core\Seo\SeoRegistry for the core), and registered by instance in
 * Core\Seo\SeoPageProviders from the composition root — the shape of
 * Core\Offline\OfflinePageProvider, for the same reasons.
 *
 * **What it may return**: pages a visitor reaches without signing in,
 * published, meant to be found. Never a page reached through a token or a
 * private link, a form, an action, a tracking page, nor an address with a
 * query string. The answer never depends on who is asking: there is no
 * one asking — a signed-in administrator gets the same sitemap as anybody.
 */
interface SeoPageProvider
{
    /**
     * Every path must start with the entry's declared prefix and be made
     * of plain segments; anything else is dropped, so a provider can never
     * widen the list beyond what its entry declares.
     *
     * @return list<SeoPage>
     */
    public function seoPages(): array;

    /**
     * The one page at this path, exactly as seoPages() would list it, or
     * null when seoPages() would not — the question a page asks about
     * itself when it is shown (its canonical address, its description),
     * without building the whole list. Same rule, never a second one:
     * tests hold the two answers to each other.
     */
    public function seoPage(string $path): ?SeoPage;
}
