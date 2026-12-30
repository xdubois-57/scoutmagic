<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\News\Seo;

use Core\File\FilePublicIds;
use Core\File\FileRepository;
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
            $this->provider()->seoPages()
        );
    }

    private function provider(): NewsSeoPages
    {
        return new NewsSeoPages($this->articles);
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
            $this->assertNull($this->provider()->seoPage('/news/' . $id), 'the page asks the same rule');
        }
    }

    public function testAPageAsksAboutItselfAndGetsWhatTheListSays(): void
    {
        $this->published(Article::VISIBILITY_PUBLIC, true);
        $this->published(Article::VISIBILITY_PUBLIC, true);

        foreach ($this->provider()->seoPages() as $page) {
            $this->assertEquals($page, $this->provider()->seoPage($page->path), $page->path);
            $this->assertNull($page->description, 'the article page renders its summary itself');
        }
        foreach (['/news/0', '/news/999999', '/news/1/form', '/newsletter'] as $path) {
            $this->assertNull($this->provider()->seoPage($path), $path);
        }
    }

    public function testAnEditADeletionOrAVisibilityChangeIsSeenAtOnce(): void
    {
        $edited = $this->published(Article::VISIBILITY_PUBLIC, true);
        $hidden = $this->published(Article::VISIBILITY_PUBLIC, true);
        $deleted = $this->published(Article::VISIBILITY_PUBLIC, true);
        $this->assertEqualsCanonicalizing(
            ['/news', '/news/' . $edited, '/news/' . $hidden, '/news/' . $deleted],
            $this->paths()
        );

        $this->articles->update($edited, 'Nouveau titre', Article::VISIBILITY_PUBLIC, true, null, null);
        $this->articles->update($hidden, 'Article', Article::VISIBILITY_IDENTIFIED, true, null, null);
        $this->articles->delete($deleted);

        $this->assertSame(['/news', '/news/' . $edited], $this->paths());
        $this->assertSame('Nouveau titre', $this->provider()->seoPage('/news/' . $edited)?->structuredData['headline']);
        $this->assertNull($this->provider()->seoPage('/news/' . $hidden));
        $this->assertNull($this->provider()->seoPage('/news/' . $deleted));
    }

    public function testAnArticleUntilItsDeadlineDayIncluded(): void
    {
        $id = $this->published(Article::VISIBILITY_PUBLIC, true, (new \DateTimeImmutable())->format('Y-m-d'));

        $this->assertContains('/news/' . $id, $this->paths());
    }

    public function testTheListLooksUpEveryCoverAtOnce(): void
    {
        $covers = [];
        foreach ([701, 702, 703] as $fileId) {
            $id = $this->articles->create('Article', Article::VISIBILITY_PUBLIC, true, null, null, 1, null, $fileId);
            $this->articles->setPublication($id, Article::STATUS_PUBLISHED, date('Y-m-d H:i:s', strtotime('-1 day')));
            $covers[$id] = $fileId;
        }
        $lookups = [];
        $files = $this->createStub(FileRepository::class);
        $files->method('publicIdsFor')->willReturnCallback(static function (array $ids) use (&$lookups): array {
            $lookups[] = $ids;
            return array_combine($ids, array_map(static fn (int $id): string => sprintf('%022d', $id), $ids));
        });
        $files->method('mintPublicIdsFor')->willReturn([]);
        FilePublicIds::useRepository($files);
        try {
            $images = [];
            foreach ($this->provider()->seoPages() as $page) {
                $images[$page->path] = $page->structuredData['image'] ?? null;
            }
        } finally {
            FilePublicIds::useRepository(null);
        }

        $this->assertCount(1, $lookups, 'one query for every cover, not one per article');
        foreach ($covers as $id => $fileId) {
            $this->assertSame('/files/' . sprintf('%022d', $fileId), $images['/news/' . $id]);
        }
    }

    public function testAnArticleIsDescribedAsAnArticle(): void
    {
        $id = $this->published(Article::VISIBILITY_PUBLIC, true);
        $article = $this->articles->findById($id);
        $this->assertNotNull($article);

        $data = $this->provider()->seoPage('/news/' . $id)?->structuredData;

        $this->assertNotNull($data);
        $this->assertSame('Article', $data['@type']);
        $this->assertSame($article->title, $data['headline']);
        $this->assertSame('/news/' . $id, $data['url']);
        $this->assertSame(
            (new \DateTimeImmutable((string) $article->publishedAt))->format(\DateTimeInterface::ATOM),
            $data['datePublished']
        );
        $this->assertSame(
            (new \DateTimeImmutable($article->updatedAt))->format(\DateTimeInterface::ATOM),
            $data['dateModified']
        );
        $this->assertNull($data['image'], 'no cover, no image');
        $this->assertNull($this->provider()->seoPage('/news')?->structuredData, 'the list is no article');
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
