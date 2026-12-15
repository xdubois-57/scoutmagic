<?php

declare(strict_types=1);

namespace Tests\Modules\News\Service;

use Core\File\AttachedFileRemover;
use Core\File\FilePublicIds;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Photo\ImageVariantService;
use Core\Security\EncryptionService;
use Core\Url\ShortUrlRepository;
use Core\Url\ShortUrlService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Modules\Finance\Api\FinanceAccountInterface;
use Modules\News\File\NewsCoverOwnershipChecker;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Repository\FormField;
use Modules\News\Repository\FormFieldRepository;
use Modules\News\Repository\FormRepository;
use Modules\News\Repository\FormResponseRepository;
use Modules\News\Repository\NewsForm;
use Modules\News\Service\ArticleDuplicator;
use Modules\News\Service\ArticleService;
use Modules\News\Service\BodyImageAccess;
use Modules\News\Service\FormService;
use Modules\News\Service\NewsException;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\News\NewsTestHelper;

/**
 * « Dupliquer » (issue #1775): what a copy carries over from its source,
 * what it never does, and that a failed copy leaves nothing behind.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class ArticleDuplicatorTest extends TestCase
{
    private const TODAY = '2026-12-15';

    private \PDO $pdo;
    private string $storage;
    private FileRepository $files;
    private ArticleRepository $articleRepository;
    private ArticleService $articles;
    private FormService $forms;
    private FormFieldRepository $fields;
    private FormResponseRepository $responses;
    private int $authorId;
    private int $copierId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        NewsTestHelper::createTables($this->pdo);
        $this->storage = sys_get_temp_dir() . '/news-duplicate-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/news/images', 0777, true);

        $this->files = new FileRepository($this->pdo);
        FilePublicIds::useRepository($this->files);
        $this->articleRepository = new ArticleRepository($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->responses = new FormResponseRepository($this->pdo, $encryption);
        $formRepository = new FormRepository($this->pdo);
        $this->fields = new FormFieldRepository($this->pdo);
        $bodyImages = BodyImageAccess::forPdo($this->pdo);

        $this->articles = new ArticleService(
            $this->articleRepository,
            $formRepository,
            new EditableContentService(new EditableContentRepository($this->pdo)),
            new ShortUrlService(new ShortUrlRepository($this->pdo, $encryption)),
            $this->files,
            null,
            new AttachedFileRemover($this->files, $this->storage),
            $bodyImages,
            $this->responses
        );
        $this->forms = new FormService($formRepository, $this->fields, $this->articles, $this->responses, $bodyImages);

        $insert = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $insert->execute(['enc-author', 'idx-author']);
        $this->authorId = (int) $this->pdo->lastInsertId();
        $insert->execute(['enc-copier', 'idx-copier']);
        $this->copierId = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        FilePublicIds::useRepository(null);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storage, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->storage);
    }

    public function testTheCopyIsANewDraftWithTheSameDefinition(): void
    {
        $source = $this->sourceArticle();

        $copy = $this->duplicator()->duplicate($source, $this->copierId, 'nouveau@example.test', $this->today())->copy;

        $this->assertNotSame($source->id, $copy->id);
        $this->assertSame('Copie de — Camp de Pâques 2026', $copy->title);
        $this->assertSame('Résumé du camp.', $copy->summary);
        $this->assertSame(Article::STATUS_DRAFT, $copy->status);
        $this->assertNull($copy->publishedAt);
        $this->assertSame($source->visibility, $copy->visibility);
        $this->assertSame($this->copierId, $copy->createdBy, 'the copy belongs to whoever made it');
        $this->assertNotNull($copy->shortUrlCode);
        $this->assertNotSame($source->shortUrlCode, $copy->shortUrlCode, 'its own short link');

        $sourceFields = $this->fieldsOf($source->id);
        $copiedFields = $this->fieldsOf($copy->id);
        $this->assertCount(count($sourceFields), $copiedFields);
        foreach ($sourceFields as $i => $field) {
            $copied = $copiedFields[$i];
            $this->assertNotSame($field->id, $copied->id, 'every field is a new row');
            $this->assertSame($field->fieldType, $copied->fieldType);
            $this->assertSame($field->label, $copied->label);
            $this->assertSame($field->isRequired, $copied->isRequired);
            $this->assertSame($field->optionsSource, $copied->optionsSource);
            $this->assertSame($field->optionsManual, $copied->optionsManual);
            $this->assertSame($field->capacityMax, $copied->capacityMax);
            $this->assertSame($field->pricePerUnit, $copied->pricePerUnit);
            $this->assertSame($field->confirmationText, $copied->confirmationText);
            $this->assertSame(0.0, $copied->capacityUsed, 'no place taken yet');
        }

        $form = $this->forms->findByArticleId($copy->id);
        $sourceForm = $this->forms->findByArticleId($source->id);
        $this->assertNotSame($sourceForm->id, $form->id);
        $this->assertSame(NewsForm::ACCESS_IDENTIFIED, $form->access);
        $this->assertSame(NewsForm::RESPONSE_LIMIT_ONE_PER_ACCOUNT, $form->responseLimit);
        $this->assertSame('intendant', $form->responseRoleMin);
        $this->assertTrue($form->issuesTicket);
        $this->assertSame('Local de l\'unité', $form->eventLocation);
    }

    public function testTheDatesAreLeftEmptyAndTheDigestGoesToTheCopier(): void
    {
        $source = $this->sourceArticle();

        $copy = $this->duplicator()->duplicate($source, $this->copierId, 'nouveau@example.test', $this->today())->copy;

        $form = $this->forms->findByArticleId($copy->id);
        $this->assertNull($form->opensAt);
        $this->assertNull($form->closesAt);
        $this->assertNull($form->eventDate);
        $this->assertFalse($form->isForceClosed);
        $this->assertSame('nouveau@example.test', $form->digestEmail, 'never the old form\'s address');
        $this->assertNull($form->lastDigestSentAt);
    }

    public function testNoResponseOrCountIsCarriedOver(): void
    {
        $source = $this->sourceArticle();
        $sourceForm = $this->forms->findByArticleId($source->id);
        $this->responses->create($sourceForm->id, $this->authorId, null, 'parent@example.test', [], null, null);
        $this->pdo->prepare('UPDATE news_form_fields SET capacity_used = ?, capacity_peak = ?')->execute([7, 9]);

        $copy = $this->duplicator()->duplicate($source, $this->copierId, null, $this->today())->copy;

        $form = $this->forms->findByArticleId($copy->id);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM news_form_responses WHERE form_id = ?');
        $count->execute([$form->id]);
        $this->assertSame(0, (int) $count->fetchColumn());
        foreach ($this->fieldsOf($copy->id) as $field) {
            $this->assertSame(0.0, $field->capacityUsed);
        }
        $this->assertSame(1, $this->responses->countByFormId($sourceForm->id), 'the source keeps its own');
    }

    public function testTheCoverIsANewFileOwnedByTheCopy(): void
    {
        $source = $this->sourceArticle();
        $before = $this->files->findById($source->imageFileId);

        $copy = $this->duplicator()->duplicate($source, $this->copierId, null, $this->today())->copy;

        $this->assertNotNull($copy->imageFileId);
        $this->assertNotSame($source->imageFileId, $copy->imageFileId);
        $cover = $this->files->findById($copy->imageFileId);
        $this->assertSame(NewsCoverOwnershipChecker::OWNER_TYPE, $cover->ownerType);
        $this->assertSame($copy->id, $cover->ownerId);
        $this->assertFileEquals(
            $this->storage . '/' . $before->relativePath,
            $this->storage . '/' . $cover->relativePath
        );

        $after = $this->files->findById($source->imageFileId);
        $this->assertSame($source->id, $after->ownerId, 'the source keeps its cover');
        $this->assertSame($before->roleMin, $after->roleMin);
        $this->assertSame($before->relativePath, $after->relativePath);
    }

    public function testTheTextKeepsNamingTheSameImages(): void
    {
        $image = $this->storedImage();
        $source = $this->sourceArticle('<p>Programme</p><p><img src="' . FilePublicIds::urlFor($image) . '"></p>');

        $copy = $this->duplicator()->duplicate($source, $this->copierId, null, $this->today())->copy;

        $text = $this->fieldsOf($copy->id)[0];
        $this->assertSame(FormField::TYPE_TEXT, $text->fieldType);
        $this->assertStringContainsString(FilePublicIds::urlFor($image), (string) $text->confirmationText);
        $this->assertNotNull($this->files->findById($image));
    }

    public function testAnExpiredSearchStopDateIsNotCarriedOver(): void
    {
        $expired = $this->sourceArticle(seoStopDate: '2026-12-14');
        $today = $this->sourceArticle(seoStopDate: self::TODAY);
        $future = $this->sourceArticle(seoStopDate: '2027-06-30');

        $this->assertNull(
            $this->duplicator()->duplicate($expired, $this->copierId, null, $this->today())->copy->seoStopDate
        );
        $this->assertSame(
            self::TODAY,
            $this->duplicator()->duplicate($today, $this->copierId, null, $this->today())->copy->seoStopDate,
            'the stop date still holds all of today'
        );
        $this->assertSame(
            '2027-06-30',
            $this->duplicator()->duplicate($future, $this->copierId, null, $this->today())->copy->seoStopDate
        );
    }

    public function testFinanceStillOfferedIsKept(): void
    {
        $source = $this->sourceArticle(financeAccountId: 4, financeCategoryId: 8);

        $result = $this->duplicator($this->finance([4], [8]))
            ->duplicate($source, $this->copierId, null, $this->today());

        $form = $this->forms->findByArticleId($result->copy->id);
        $this->assertSame(4, $form->financeAccountId);
        $this->assertSame(8, $form->financeCategoryId);
        $this->assertFalse($result->financeLeftOut);
    }

    public function testFinanceNoLongerOfferedIsLeftOutAndSaid(): void
    {
        $source = $this->sourceArticle(financeAccountId: 4, financeCategoryId: 8);

        $result = $this->duplicator($this->finance([4], [9]))
            ->duplicate($source, $this->copierId, null, $this->today());

        $form = $this->forms->findByArticleId($result->copy->id);
        $this->assertNull($form->financeAccountId, 'a category gone takes the account with it');
        $this->assertNull($form->financeCategoryId);
        $this->assertTrue($result->financeLeftOut);
    }

    /** A paying form saved before the category existed: an account, no category. */
    public function testAnAccountWithoutItsCategoryIsLeftOutSoThatTheCopyCanBeSaved(): void
    {
        $source = $this->sourceArticle(financeAccountId: 4, financeCategoryId: 8);
        $this->pdo->prepare('UPDATE news_forms SET finance_category_id = NULL WHERE news_article_id = ?')
            ->execute([$source->id]);

        $result = $this->duplicator($this->finance([4], [8]))
            ->duplicate($source, $this->copierId, null, $this->today());

        $form = $this->forms->findByArticleId($result->copy->id);
        $this->assertNull($form->financeAccountId);
        $this->assertNull($form->financeCategoryId);
        $this->assertTrue($result->financeLeftOut);
    }

    /**
     * An unpriced form keeps the section's default account its hidden picker
     * arrived with, and no category: nothing the person chose, nothing to say.
     */
    public function testAnUnpricedFormWithTheDefaultAccountIsCopiedWithoutAWord(): void
    {
        $source = $this->sourceArticle(financeAccountId: 4, financeCategoryId: 8);
        $this->pdo->prepare('UPDATE news_form_fields SET price_per_unit = NULL')->execute();
        $this->pdo->prepare('UPDATE news_forms SET finance_category_id = NULL WHERE news_article_id = ?')
            ->execute([$source->id]);

        $result = $this->duplicator($this->finance([4], [8]))
            ->duplicate($source, $this->copierId, null, $this->today());

        $form = $this->forms->findByArticleId($result->copy->id);
        $this->assertSame(4, $form->financeAccountId);
        $this->assertNull($form->financeCategoryId);
        $this->assertFalse($result->financeLeftOut);

        $gone = $this->duplicator($this->finance([5], [8]))
            ->duplicate($source, $this->copierId, null, $this->today());
        $this->assertNull($this->forms->findByArticleId($gone->copy->id)->financeAccountId);
        $this->assertFalse($gone->financeLeftOut, 'an account nobody saw is not worth a warning');
    }

    public function testAnImportedArticleIsNeverASource(): void
    {
        $source = $this->sourceArticle();
        $this->pdo->prepare('UPDATE news_articles SET imported_at = ? WHERE id = ?')
            ->execute(['2026-01-01 00:00:00', $source->id]);
        $imported = $this->articleRepository->findById($source->id);
        $filesBefore = $this->countFiles();

        try {
            $this->duplicator()->duplicate($imported, $this->copierId, null, $this->today());
            $this->fail('an imported article was duplicated');
        } catch (NewsException) {
        }

        $this->assertSame(1, $this->countArticles());
        $this->assertSame($filesBefore, $this->countFiles());
    }

    public function testAFailedCopyLeavesNoArticleFormOrFile(): void
    {
        $source = $this->sourceArticle();
        // A label the form refuses — as a rule tightened since the source
        // was saved would be.
        $this->pdo->prepare('UPDATE news_form_fields SET label = ? WHERE field_type = ?')
            ->execute(['Repas <b>', FormField::TYPE_SHORT_TEXT]);
        $filesBefore = $this->countFiles();
        $imagesBefore = glob($this->storage . '/news/images/*') ?: [];

        try {
            $this->duplicator()->duplicate(
                $this->articleRepository->findById($source->id),
                $this->copierId,
                null,
                $this->today()
            );
            $this->fail('the copy went through');
        } catch (NewsException) {
        }

        $this->assertSame(1, $this->countArticles(), 'no orphan article');
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM news_forms'));
        $this->assertSame($filesBefore, $this->countFiles(), 'the copied cover row is gone');
        $this->assertSame($imagesBefore, glob($this->storage . '/news/images/*') ?: [], 'and its bytes');
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testAFailedVariantTakesTheCopiedCoverWithIt(): void
    {
        $source = $this->sourceArticle();
        $variants = $this->createStub(ImageVariantService::class);
        $variants->method('generate')->willThrowException(new \RuntimeException('variants down'));

        $this->assertNothingLeftBehindBy(
            fn () => $this->duplicator(null, $variants)->duplicate($source, $this->copierId, null, $this->today()),
            \RuntimeException::class
        );
    }

    public function testATransactionThatCannotStartTakesTheCopiedCoverWithIt(): void
    {
        $source = $this->sourceArticle();
        // Only the duplicator's own transaction fails to start; the
        // repositories keep writing through the test connection.
        $refusing = new class ('sqlite::memory:') extends \PDO {
            public function beginTransaction(): bool
            {
                throw new \PDOException('connection lost');
            }
        };

        $this->assertNothingLeftBehindBy(
            fn () => $this->duplicator(null, null, $refusing)
                ->duplicate($source, $this->copierId, null, $this->today()),
            \PDOException::class
        );
    }

    public function testACoverWhoseBytesAreGoneIsRefusedBeforeAnythingIsWritten(): void
    {
        $source = $this->sourceArticle();
        unlink($this->storage . '/' . $this->files->findById($source->imageFileId)->relativePath);

        $this->expectException(NewsException::class);
        try {
            $this->duplicator()->duplicate($source, $this->copierId, null, $this->today());
        } finally {
            $this->assertSame(1, $this->countArticles());
        }
    }

    public function testTheSourceIsUnchanged(): void
    {
        $source = $this->sourceArticle();
        $fieldsBefore = $this->fieldsOf($source->id);
        $formBefore = $this->forms->findByArticleId($source->id);

        $this->duplicator()->duplicate($source, $this->copierId, null, $this->today());

        $this->assertEquals($source, $this->articleRepository->findById($source->id));
        $this->assertEquals($fieldsBefore, $this->fieldsOf($source->id));
        $this->assertEquals($formBefore, $this->forms->findByArticleId($source->id));
    }

    public function testTheTitleIsCutToTheColumn(): void
    {
        $title = ArticleDuplicator::copyTitle(str_repeat('é', 255));

        $this->assertSame(255, mb_strlen($title));
        $this->assertStringStartsWith(ArticleDuplicator::TITLE_PREFIX, $title);
    }

    /**
     * @param callable(): mixed $duplicate
     * @param class-string<\Throwable> $expected
     */
    private function assertNothingLeftBehindBy(callable $duplicate, string $expected): void
    {
        $filesBefore = $this->countFiles();
        $imagesBefore = glob($this->storage . '/news/images/*') ?: [];

        try {
            $duplicate();
            $this->fail('the copy went through');
        } catch (\Throwable $e) {
            $this->assertInstanceOf($expected, $e);
        }

        $this->assertSame(1, $this->countArticles(), 'no orphan article');
        $this->assertSame($filesBefore, $this->countFiles(), 'the copied cover row is gone');
        $this->assertSame($imagesBefore, glob($this->storage . '/news/images/*') ?: [], 'and its bytes');
    }

    private function duplicator(
        ?FinanceAccountInterface $finance = null,
        ?ImageVariantService $variants = null,
        ?\PDO $pdo = null
    ): ArticleDuplicator {
        return new ArticleDuplicator(
            $pdo ?? $this->pdo,
            $this->articles,
            $this->forms,
            new UploadHandler($this->files, $this->storage),
            $this->files,
            $this->storage,
            new AttachedFileRemover($this->files, $this->storage),
            $variants,
            $finance
        );
    }

    /**
     * @param list<int> $accounts
     * @param list<int> $categories
     */
    private function finance(array $accounts, array $categories): FinanceAccountInterface
    {
        $finance = $this->createStub(FinanceAccountInterface::class);
        $offered = [];
        foreach ($accounts as $id) {
            $offered[$id] = ['id' => $id, 'name' => 'Compte ' . $id, 'iban' => null, 'holder_name' => null,
                'section_id' => null];
        }
        $finance->method('getConfiguredAccounts')->willReturn($offered);
        $finance->method('getCategories')->willReturn(
            array_map(static fn (int $id): array => ['id' => $id, 'name' => 'Catégorie ' . $id], $categories)
        );

        return $finance;
    }

    private function sourceArticle(
        string $text = '<p>Programme du camp.</p>',
        ?string $seoStopDate = null,
        ?int $financeAccountId = null,
        ?int $financeCategoryId = null
    ): Article {
        $article = $this->articles->create(
            'Camp de Pâques 2026',
            Article::VISIBILITY_IDENTIFIED,
            false,
            null,
            null,
            $this->authorId,
            'Résumé du camp.',
            $this->storedImage()
        );
        if ($seoStopDate !== null) {
            $this->pdo->prepare('UPDATE news_articles SET visibility = ?, is_indexed = 1, seo_stop_date = ? '
                . 'WHERE id = ?')->execute([Article::VISIBILITY_PUBLIC, $seoStopDate, $article->id]);
        }

        $this->forms->save($article->id, [
            'access' => NewsForm::ACCESS_IDENTIFIED,
            'response_limit' => NewsForm::RESPONSE_LIMIT_ONE_PER_ACCOUNT,
            'opens_at' => '2026-02-01 00:00:00',
            'closes_at' => '2026-03-31 23:59:00',
            'is_force_closed' => true,
            'response_role_min' => 'intendant',
            'digest_email' => 'ancien@example.test',
            'finance_account_id' => $financeAccountId,
            'finance_category_id' => $financeCategoryId,
            'issues_ticket' => true,
            'event_date' => '2026-04-10',
            'event_location' => 'Local de l\'unité',
        ], [
            $this->field(FormField::TYPE_TEXT, null, confirmationText: $text),
            $this->field(FormField::TYPE_SHORT_TEXT, 'Nom de l\'enfant', required: true),
            $this->field(
                FormField::TYPE_NUMBER,
                'Repas du samedi',
                capacityMax: 40,
                pricePerUnit: 12.5,
                confirmationText: 'Merci pour votre réservation.'
            ),
        ]);
        $this->pdo->prepare('UPDATE news_forms SET last_digest_sent_at = ? WHERE news_article_id = ?')
            ->execute(['2026-03-01 08:00:00', $article->id]);

        return $this->articleRepository->findById($article->id);
    }

    /** @return array<string, mixed> */
    private function field(
        string $type,
        ?string $label,
        bool $required = false,
        ?int $capacityMax = null,
        ?float $pricePerUnit = null,
        ?string $confirmationText = null
    ): array {
        return [
            'id' => null,
            'field_type' => $type,
            'label' => $label,
            'is_required' => $required,
            'options_source' => null,
            'options_manual' => null,
            'capacity_max' => $capacityMax,
            'price_per_unit' => $pricePerUnit,
            'confirmation_text' => $confirmationText,
        ];
    }

    /** @return list<FormField> */
    private function fieldsOf(int $articleId): array
    {
        return array_values($this->forms->getFields($this->forms->findByArticleId($articleId)->id));
    }

    /** A real PNG under the storage root, with its `files` row. */
    private function storedImage(): int
    {
        $relative = 'news/images/' . bin2hex(random_bytes(6)) . '.png';
        $image = imagecreatetruecolor(4, 4);
        imagepng($image, $this->storage . '/' . $relative);

        return $this->files->create(
            $relative,
            'affiche.png',
            'image/png',
            (int) filesize($this->storage . '/' . $relative),
            'member',
            'news',
            $this->authorId
        );
    }

    private function countArticles(): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM news_articles');
    }

    private function countFiles(): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM files');
    }

    private function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::TODAY);
    }

    private function scalar(string $sql): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }
}
