<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\News\Seo;

use Core\Seo\SeoPage;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Seo\NewsSeoPages;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\News\NewsTestHelper;

/**
 * The news offered to search engines (#2191, decisions D1 and D8): the
 * list, and only an article that is online, public and effectively
 * indexed — the article page's own rule.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class NewsSeoPagesTest extends TestCase
{
    private ArticleRepository $articles;

    protected function setUp(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        NewsTestHelper::createTables($pdo);
        $this->articles = new ArticleRepository($pdo);
    }

    private function published(
        string $visibility,
        bool $isIndexed,
        ?string $seoStopDate = null,
        string $at = '-1 day'
    ): int
    {
        $id = $this->articles->create('Article', $visibility, $isIndexed, null, $seoStopDate, 1);
        $this->articles->setPublication(
            $id,
            Article::STATUS_PUBLISHED,
            (new \DateTimeImmutable($at))->format('Y-m-d H:i:s')
        );

        return $id;
    }

    /** @return list<string> */
    private function paths(): array
    {
        return array_map(
            static fn (SeoPage $page): string => $page->path,
            (new NewsSeoPages($this->articles))->seoPages()
        );
    }

    public function testOnlyAnOnlinePublicIndexedArticleIsOffered(): void
    {
        $offered = $this->published(Article::VISIBILITY_PUBLIC, true);
        $notIndexed = $this->published(Article::VISIBILITY_PUBLIC, false);
        $members = $this->published(Article::VISIBILITY_IDENTIFIED, true);
        $deadlinePassed = $this->published(Article::VISIBILITY_PUBLIC, true, '2020-01-01');
        $scheduled = $this->published(Article::VISIBILITY_PUBLIC, true, null, '+1 day');
        $draft = $this->articles->create('Brouillon', Article::VISIBILITY_PUBLIC, true, null, null, 1);

        $paths = $this->paths();

        $this->assertSame(['/news', '/news/' . $offered], $paths);
        foreach ([$notIndexed, $members, $deadlinePassed, $scheduled, $draft] as $id) {
            $this->assertNotContains('/news/' . $id, $paths);
        }
    }

    public function testAnArticleUntilItsDeadlineDayIncluded(): void
    {
        $id = $this->published(Article::VISIBILITY_PUBLIC, true, (new \DateTimeImmutable())->format('Y-m-d'));

        $this->assertContains('/news/' . $id, $this->paths());
    }

    public function testTheArticleSaysWhenItLastChanged(): void
    {
        $id = $this->published(Article::VISIBILITY_PUBLIC, true);
        $article = $this->articles->findById($id);
        $this->assertNotNull($article);

        $pages = (new NewsSeoPages($this->articles))->seoPages();

        $this->assertNull($pages[0]->lastModified, 'the list has no date of its own');
        $this->assertSame($article->updatedAt, $pages[1]->lastModified?->format('Y-m-d H:i:s'));
    }
}
