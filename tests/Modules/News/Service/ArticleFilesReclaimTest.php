<?php

declare(strict_types=1);

namespace Tests\Modules\News\Service;

use Core\File\AttachedFileRemover;
use Core\File\FilePublicIds;
use Core\File\FileRepository;
use Core\Url\ShortUrlRepository;
use Core\Url\ShortUrlService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Repository\FormRepository;
use Modules\News\Repository\FormResponseRepository;
use Modules\News\Service\ArticleService;
use Modules\News\Service\BodyImageAccess;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\News\NewsTestHelper;

/**
 * Issue #1505: deleting an article takes its cover and the text images only
 * it names off the disk and out of `files`, and replacing a cover does the
 * same for the old one. Real files, a real storage directory: what is asked
 * is "do the bytes still exist", not "was a method called".
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class ArticleFilesReclaimTest extends TestCase
{
    private \PDO $pdo;
    private string $storage;
    private FileRepository $files;
    private ArticleRepository $articles;
    private ArticleService $service;
    private int $authorId;
    /** @var array<int, string> absolute path of each stored file, by files.id */
    private array $paths = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        NewsTestHelper::createTables($this->pdo);
        $this->storage = sys_get_temp_dir() . '/news-reclaim-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/news/images', 0777, true);

        $this->files = new FileRepository($this->pdo);
        FilePublicIds::useRepository($this->files);
        $this->articles = new ArticleRepository($this->pdo);

        $receivables = $this->createStub(ExpectedReceivableInterface::class);
        $receivables->method('deleteReceivablesForSource')->willReturn(2);

        $this->service = new ArticleService(
            $this->articles,
            new FormRepository($this->pdo),
            new EditableContentService(new EditableContentRepository($this->pdo)),
            new ShortUrlService(new ShortUrlRepository(
                $this->pdo,
                new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
            )),
            $this->files,
            $receivables,
            new AttachedFileRemover($this->files, $this->storage),
            BodyImageAccess::forPdo($this->pdo),
            new FormResponseRepository(
                $this->pdo,
                new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
            )
        );

        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc', 'idx']);
        $this->authorId = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        FilePublicIds::useRepository(null);
        foreach (glob($this->storage . '/news/images/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->storage . '/news/images');
        @rmdir($this->storage . '/news');
        @rmdir($this->storage);
    }

    public function testDeletingAnArticleRemovesItsCoverAndItsTextImages(): void
    {
        $cover = $this->storedFile();
        $first = $this->storedFile();
        $second = $this->storedFile();
        $id = $this->draft($cover, [$first, $second]);

        $deletion = $this->service->delete($id);

        foreach ([$cover, $first, $second] as $fileId) {
            $this->assertFileGone($fileId);
        }
        $this->assertSame(3, $deletion->filesDeleted);
        $this->assertNull($this->articles->findById($id));
    }

    public function testTheThumbnailOfAnImageGoesWithIt(): void
    {
        $cover = $this->storedFile();
        $thumb = $this->storage . '/' . \Core\Photo\ImageVariantService::derivativeRelativePaths(
            $this->files->findById($cover)->relativePath
        )[0];
        is_dir(dirname($thumb)) || mkdir(dirname($thumb), 0777, true);
        file_put_contents($thumb, 'thumb');
        $id = $this->draft($cover, []);

        $this->service->delete($id);

        $this->assertFileDoesNotExist($thumb, 'a derivative nothing points at would stay for ever');
    }

    public function testAnImageAnotherArticleStillNamesIsKept(): void
    {
        $shared = $this->storedFile();
        $own = $this->storedFile();
        $deleted = $this->draft($this->storedFile(), [$shared, $own]);
        $other = $this->draft($this->storedFile(), [$shared]);

        $deletion = $this->service->delete($deleted);

        $this->assertFileGone($own);
        $this->assertFileKept($shared);
        $this->assertNotNull($this->articles->findById($other));
        $this->assertSame(2, $deletion->filesDeleted, 'the cover and the image only it named');
    }

    public function testACoverAnotherArticleAlsoUsesIsKept(): void
    {
        $shared = $this->storedFile();
        $deleted = $this->draft($shared, []);
        $this->draft($shared, []);

        $this->service->delete($deleted);

        $this->assertFileKept($shared);
    }

    public function testAFileOutsideTheModulesImageDirectoryIsNeverTouched(): void
    {
        $foreign = $this->files->create(
            'gallery/photo.jpg',
            'photo.jpg',
            'image/jpeg',
            10,
            'chief',
            'gallery',
            $this->authorId
        );
        mkdir($this->storage . '/gallery', 0777, true);
        file_put_contents($this->storage . '/gallery/photo.jpg', 'bytes');
        $id = $this->draft($foreign, []);

        $this->service->delete($id);

        $this->assertNotNull($this->files->findById($foreign));
        $this->assertFileExists($this->storage . '/gallery/photo.jpg');
        @unlink($this->storage . '/gallery/photo.jpg');
        @rmdir($this->storage . '/gallery');
    }

    public function testReplacingACoverRemovesTheOldOne(): void
    {
        $old = $this->storedFile();
        $new = $this->storedFile();
        $id = $this->draft($old, []);

        $this->service->update($id, 'Camp', Article::VISIBILITY_PUBLIC, false, null, null, 'Résumé.', $new);

        $this->assertFileGone($old);
        $this->assertFileKept($new);
        $this->assertSame($new, $this->articles->findById($id)?->imageFileId);
    }

    public function testSavingWithoutANewCoverKeepsTheCover(): void
    {
        $cover = $this->storedFile();
        $id = $this->draft($cover, []);

        $this->service->update($id, 'Camp', Article::VISIBILITY_PUBLIC, false, null, null, 'Résumé.', null);

        $this->assertFileKept($cover);
    }

    public function testResavingTheSameCoverKeepsIt(): void
    {
        $cover = $this->storedFile();
        $id = $this->draft($cover, []);

        $this->service->update($id, 'Camp', Article::VISIBILITY_PUBLIC, false, null, null, 'Résumé.', $cover);

        $this->assertFileKept($cover);
    }

    public function testAReplacedCoverTheArticlesOwnTextStillNamesIsKept(): void
    {
        $old = $this->storedFile();
        $id = $this->draft($old, [$old]);
        $replacement = $this->storedFile();

        $this->service->update($id, 'Camp', Article::VISIBILITY_PUBLIC, false, null, null, 'Résumé.', $replacement);

        $this->assertFileKept($old);
    }

    public function testADeletedArticlesOwnCoverNamedInItsTextGoesOnce(): void
    {
        $cover = $this->storedFile();
        $id = $this->draft($cover, [$cover]);

        $deletion = $this->service->delete($id);

        $this->assertFileGone($cover);
        $this->assertSame(1, $deletion->filesDeleted);
    }

    public function testAFileWhoseBytesCannotBeUnlinkedIsNotCountedAsDeleted(): void
    {
        $stuck = $this->files->create(
            'news/images/stuck',
            'photo.jpg',
            'image/jpeg',
            5,
            'chief',
            'news',
            $this->authorId
        );
        mkdir($this->storage . '/news/images/stuck');
        file_put_contents($this->storage . '/news/images/stuck/inside', 'bytes');
        $id = $this->draft($stuck, []);

        $deletion = $this->service->delete($id);

        $this->assertSame(0, $deletion->filesDeleted, 'the bytes are still on the disk');
        unlink($this->storage . '/news/images/stuck/inside');
        rmdir($this->storage . '/news/images/stuck');
    }

    public function testAReplacedCoverAnotherArticleUsesIsKept(): void
    {
        $shared = $this->storedFile();
        $id = $this->draft($shared, []);
        $this->draft($shared, []);

        $replacement = $this->storedFile();

        $this->service->update($id, 'Camp', Article::VISIBILITY_PUBLIC, false, null, null, 'Résumé.', $replacement);

        $this->assertFileKept($shared);
    }

    public function testTheDeletionReportsWhatWentWithTheArticle(): void
    {
        $id = $this->draft($this->storedFile(), []);
        $formId = (int) $this->pdo->query('SELECT id FROM news_forms WHERE news_article_id = ' . $id)->fetchColumn();
        foreach (['a', 'b', 'c'] as $suffix) {
            $this->pdo->prepare(
                'INSERT INTO news_form_responses (form_id, contact_email, contact_email_blind_index) VALUES (?, ?, ?)'
            )->execute([$formId, 'x', 'idx-' . $suffix]);
        }

        // The fixture has no foreign keys: stand in for the production cascade, so the count is only right
        // when it is read BEFORE the article's rows go.
        $this->pdo->exec(
            'CREATE TRIGGER cascade_responses AFTER DELETE ON news_articles BEGIN '
            . 'DELETE FROM news_form_responses WHERE form_id IN '
            . '(SELECT id FROM news_forms WHERE news_article_id = OLD.id); END'
        );

        $deletion = $this->service->delete($id);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM news_form_responses')->fetchColumn());
        $this->assertSame(3, $deletion->responsesDeleted);
        $this->assertSame(2, $deletion->receivablesDeleted);
        $this->assertSame(1, $deletion->filesDeleted);
    }

    public function testAnArticleWithNoFormAndNoImageReportsZeroes(): void
    {
        $id = $this->articles->create('Camp', Article::VISIBILITY_PUBLIC, false, null, null, $this->authorId);

        $deletion = $this->service->delete($id);

        $this->assertSame(0, $deletion->responsesDeleted);
        $this->assertSame(0, $deletion->receivablesDeleted);
        $this->assertSame(0, $deletion->filesDeleted);
    }

    /** A draft with a cover and a form whose text shows $textImageIds. @param list<int> $textImageIds */
    private function draft(int $coverId, array $textImageIds): int
    {
        $id = $this->articles->create(
            'Camp',
            Article::VISIBILITY_PUBLIC,
            false,
            null,
            null,
            $this->authorId,
            'Résumé.',
            $coverId
        );
        $html = '';
        foreach ($textImageIds as $imageId) {
            $html .= '<p><img src="' . FilePublicIds::urlFor($imageId) . '"></p>';
        }
        $this->pdo->prepare('INSERT INTO news_forms (news_article_id) VALUES (?)')->execute([$id]);
        $this->pdo->prepare(
            "INSERT INTO news_form_fields (form_id, sort_order, field_type, confirmation_text) VALUES (?, 0, 'text', ?)"
        )->execute([(int) $this->pdo->lastInsertId(), $html]);

        return $id;
    }

    /** A real file under the storage root, with its `files` row. */
    private function storedFile(): int
    {
        $relative = 'news/images/' . bin2hex(random_bytes(6)) . '.jpg';
        file_put_contents($this->storage . '/' . $relative, 'bytes');

        $fileId = $this->files->create($relative, 'photo.jpg', 'image/jpeg', 5, 'chief', 'news', $this->authorId);
        $this->paths[$fileId] = $this->storage . '/' . $relative;

        return $fileId;
    }

    private function assertFileGone(int $fileId): void
    {
        $this->assertNull($this->files->findById($fileId), 'the files row is gone');
        $this->assertFileDoesNotExist($this->paths[$fileId], 'the bytes are gone');
    }

    private function assertFileKept(int $fileId): void
    {
        $file = $this->files->findById($fileId);
        $this->assertNotNull($file, 'the files row is kept');
        $this->assertFileExists($this->paths[$fileId], 'the bytes are kept');
    }
}
