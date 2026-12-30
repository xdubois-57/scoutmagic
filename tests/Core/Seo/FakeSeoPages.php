<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Seo;

use Core\Seo\SeoPage;
use Core\Seo\SeoPageProvider;

/**
 * A provider answering the pages it was given — shared by the tests of
 * Core\Seo, in its own file so the autoloader finds it whichever part of
 * the suite runs a test alone.
 */
abstract class FakeSeoPages implements SeoPageProvider
{
    /** @var list<string> every path asked, in order: Core\Seo\SeoPageLocator asks only the providers it must */
    public array $asked = [];

    /** @param list<SeoPage> $pages */
    public function __construct(private readonly array $pages)
    {
    }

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
