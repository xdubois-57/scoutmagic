<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Seo;

use Core\Seo\SeoPage;
use Core\Seo\SeoPageProvider;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;

/**
 * The news offered to search engines (#2191, decision D1): the list, and
 * every article that is online, public and effectively indexed.
 *
 * The rule is the article's own — Repository\Article::isEffectivelyIndexed(),
 * the same test the article's page asks before it says `noindex` — so an
 * article cannot be in the sitemap and tell engines to leave it alone, nor
 * the other way round. Nothing about it changes here (decision D8): an
 * article is offered only when somebody explicitly allowed it, and leaves
 * the day after its indexing deadline with no task to run.
 */
final class NewsSeoPages implements SeoPageProvider
{
    public function __construct(private readonly ArticleRepository $articles)
    {
    }

    public function seoPages(?\DateTimeImmutable $now = null): array
    {
        $pages = [new SeoPage('/news')];
        foreach ($this->articles->findByVisibilities([Article::VISIBILITY_PUBLIC], $now) as $article) {
            if ($article->isEffectivelyIndexed($now)) {
                $pages[] = new SeoPage('/news/' . $article->id, self::date($article->updatedAt));
            }
        }

        return $pages;
    }

    private static function date(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);

        return $date === false ? null : $date;
    }
}
