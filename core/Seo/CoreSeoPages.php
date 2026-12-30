<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

use Core\Page\TextPageRepository;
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
 */
final class CoreSeoPages implements SeoPageProvider
{
    public function __construct(
        private readonly TextPageRepository $textPages,
        private readonly EditableContentRepository $contents,
    ) {
    }

    public function seoPages(): array
    {
        $pages = [new SeoPage('/')];
        foreach ($this->textPages->findActive() as $page) {
            if ($page->roleMin() !== 'public') {
                continue;
            }
            $content = $this->contents->findByKey($page->contentKey());
            $pages[] = new SeoPage($page->path(), self::date($content['modified_at'] ?? null));
        }

        return $pages;
    }

    private static function date(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);

        return $date === false ? null : $date;
    }
}
