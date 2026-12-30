<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

use Core\Config\SettingService;
use Core\Page\TextPage;
use Core\Photo\UnitLogoService;
use Core\Page\TextPageRepository;
use Core\Service\DateInput;
use Core\View\EditableContentRepository;

/**
 * The core's pages offered to search engines (#2191, decision D1): the
 * home page, and every active free-text page a visitor may read without
 * signing in.
 *
 * The home page has no `lastModified`: it gathers the news, the calendar
 * and the unit's own text, and no single date says when that changed. A
 * free-text page has its text's, which is the date that matters to a
 * reader — moving the page in a menu does not change what it says.
 *
 * Descriptions (D4, D5): the home page's is Core\Seo\HomeDescription's; a
 * free-text page's is the start of its own text (Core\Seo\Excerpt).
 *
 * The home page also describes the unit as a schema.org `Organization`
 * (lot D): its name, its address, its logo when the unit uploaded one (the
 * shipped icon is ScoutMagic's, not the unit's), and the contact address
 * the Contact page already shows. Never a postal address: no public page
 * shows one.
 */
final class CoreSeoPages implements SeoPageProvider
{
    public function __construct(
        private readonly TextPageRepository $textPages,
        private readonly EditableContentRepository $contents,
        private readonly SettingService $settings,
        private readonly UnitLogoService $logo,
    ) {
    }

    public function seoPages(): array
    {
        $pages = [$this->home()];
        foreach ($this->textPages->findActive() as $page) {
            $seoPage = $this->pageOf($page);
            if ($seoPage !== null) {
                $pages[] = $seoPage;
            }
        }

        return $pages;
    }

    public function seoPage(string $path): ?SeoPage
    {
        if ($path === '/') {
            return $this->home();
        }
        if (!str_starts_with($path, TextPage::PATH_PREFIX)) {
            return null;
        }
        $page = $this->textPages->findActiveBySlug(substr($path, strlen(TextPage::PATH_PREFIX)));

        return $page !== null && $page->path() === $path ? $this->pageOf($page) : null;
    }

    private function home(): SeoPage
    {
        return new SeoPage('/', null, HomeDescription::of($this->settings), [
            '@type' => 'Organization',
            'name' => trim((string) ($this->settings->get('site_name') ?? '')),
            'url' => '/',
            'logo' => $this->logo->hasCustomLogo() ? '/pwa/icon-512.png' : null,
            'email' => trim((string) ($this->settings->get('contact_email') ?? '')),
        ]);
    }

    /** The one rule for a free-text page, for the list and for the page alike. */
    private function pageOf(TextPage $page): ?SeoPage
    {
        if ($page->roleMin() !== 'public') {
            return null;
        }
        $content = $this->contents->findByKey($page->contentKey());

        return new SeoPage(
            $page->path(),
            DateInput::fromStorage($content['modified_at'] ?? null),
            Excerpt::of(isset($content['content_value']) ? (string) $content['content_value'] : null)
        );
    }
}
