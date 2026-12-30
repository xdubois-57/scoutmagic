<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Seo;

use Core\File\FilePublicIds;
use Core\Seo\SeoPage;
use Core\Seo\SeoPageProvider;
use Core\Service\DateInput;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Service\ArticleService;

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
        $articles = $this->articles->findByVisibilities([Article::VISIBILITY_PUBLIC], $now);
        // Every cover's address in one query rather than one per article.
        FilePublicIds::prime(array_map(static fn (Article $article): ?int => $article->imageFileId, $articles));
        foreach ($articles as $article) {
            $page = $this->pageOf($article, $now);
            if ($page !== null) {
                $pages[] = $page;
            }
        }

        return $pages;
    }

    public function seoPage(string $path, ?\DateTimeImmutable $now = null): ?SeoPage
    {
        if ($path === '/news') {
            return new SeoPage('/news');
        }
        if (preg_match('~^/news/([1-9][0-9]{0,9})$~', $path, $m) !== 1) {
            return null;
        }
        $article = $this->articles->findById((int) $m[1]);

        return $article !== null && ArticleService::isOnline($article, $now) ? $this->pageOf($article, $now) : null;
    }

    /**
     * The one rule, for the list and for the page alike. No description:
     * the article's page already renders its summary as one
     * (views/detail.html.twig), and a second tag would say it twice.
     *
     * Described as a schema.org `Article` (#2191, lot D): its title, when
     * it went online and last changed, and its cover — the image its social
     * preview already shows.
     */
    private function pageOf(Article $article, ?\DateTimeImmutable $now): ?SeoPage
    {
        if ($article->visibility !== Article::VISIBILITY_PUBLIC || !$article->isEffectivelyIndexed($now)) {
            return null;
        }

        $path = '/news/' . $article->id;

        return new SeoPage($path, DateInput::fromStorage($article->updatedAt), null, [
            '@type' => 'Article',
            'headline' => $article->title,
            'url' => $path,
            'datePublished' => DateInput::fromStorage($article->publishedAt)?->format(\DateTimeInterface::ATOM),
            'dateModified' => DateInput::fromStorage($article->updatedAt)?->format(\DateTimeInterface::ATOM),
            'image' => $article->imageFileId !== null ? FilePublicIds::urlFor($article->imageFileId) : null,
        ]);
    }
}
