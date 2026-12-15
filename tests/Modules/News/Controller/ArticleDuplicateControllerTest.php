<?php

declare(strict_types=1);

namespace Tests\Modules\News\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\AttachedFileRemover;
use Core\File\FilePublicIds;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Pdf\PosterPdfService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Core\Url\ShortUrlRepository;
use Core\Url\ShortUrlService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Modules\News\Controller\NewsController;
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
use Modules\News\Service\ResponseService;
use Modules\News\Service\SeoKeywordService;
use Modules\News\Service\TicketService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\Modules\News\NewsTestHelper;
use Tests\TestTwig;

/**
 * « Dupliquer » on the editor (issue #1775): offered on a saved article,
 * refused by the server to whoever may not edit the source or for an
 * imported one, and one copy per click however often it is sent.
 */
#[Group('database')]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class ArticleDuplicateControllerTest extends TestCase
{
    private \PDO $pdo;
    private string $storage;
    private FileRepository $files;
    private ArticleRepository $articles;
    private ArticleService $articleService;
    private FormService $formService;
    private NewsController $controller;
    private int $authorId;
    private int $otherChiefId;
    private int $sourceId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        NewsTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->storage = sys_get_temp_dir() . '/news-duplicate-ctl-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/news/images', 0777, true);

        $account = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $account->execute([
            $encryption->encrypt('auteur@test.com', 'user_accounts.email'),
            $encryption->blindIndex('auteur@test.com', 'email'),
        ]);
        $this->authorId = (int) $this->pdo->lastInsertId();
        $account->execute([
            $encryption->encrypt('autre@test.com', 'user_accounts.email'),
            $encryption->blindIndex('autre@test.com', 'email'),
        ]);
        $this->otherChiefId = (int) $this->pdo->lastInsertId();

        $this->files = new FileRepository($this->pdo);
        FilePublicIds::useRepository($this->files);
        $this->articles = new ArticleRepository($this->pdo);
        $forms = new FormRepository($this->pdo);
        $responses = new FormResponseRepository($this->pdo, $encryption);
        $shortUrls = new ShortUrlService(new ShortUrlRepository($this->pdo, $encryption));
        $bodyImages = BodyImageAccess::forPdo($this->pdo);
        $this->articleService = new ArticleService(
            $this->articles,
            $forms,
            new EditableContentService(new EditableContentRepository($this->pdo)),
            $shortUrls,
            $this->files,
            null,
            new AttachedFileRemover($this->files, $this->storage),
            $bodyImages,
            $responses
        );
        $this->formService = new FormService(
            $forms,
            new FormFieldRepository($this->pdo),
            $this->articleService,
            $responses,
            $bodyImages
        );

        $connection = Connection::withPdo($this->pdo);
        $sections = new SectionService(
            new SectionRepository($connection),
            new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
        );
        $twig = TestTwig::create(['news']);
        $twig->addGlobal('site_name', 'Test Unit');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'chief');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/news');

        $uploads = new UploadHandler($this->files, $this->storage);
        $this->controller = new NewsController(
            $twig,
            $this->articleService,
            $this->formService,
            new ResponseService(
                $responses,
                new RoleResolver(new MemberYearRepository($this->pdo), $encryption, $this->pdo),
                $sections,
                $this->createStub(MailService::class),
                EmailTemplateRendererFactory::shippedOnlyForModule($twig, 'news'),
                $shortUrls,
                'https://example.com',
                'Test Unit'
            ),
            new SeoKeywordService(null),
            new PosterPdfService(),
            new ScoutYearService($this->pdo),
            new SettingService(new SettingRepository($this->pdo)),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption),
            new MemberService(
                new MemberYearRepository($this->pdo),
                new MemberProfileRepository($connection, $encryption)
            ),
            $sections,
            $uploads,
            $this->files,
            $this->storage,
            $this->createStub(JournalService::class),
            new TicketService($responses),
            null,
            null,
            null,
            null,
            new ArticleDuplicator(
                $this->pdo,
                $this->articleService,
                $this->formService,
                $uploads,
                $this->files,
                $this->storage,
                new AttachedFileRemover($this->files, $this->storage)
            )
        );

        $this->sourceId = $this->sourceArticle();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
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

    public function testTheEditorOffersDuplicationThroughItsOwnForm(): void
    {
        AuthSession::login($this->authorId, 'auteur@test.com', 'chief');

        $html = $this->editorHtml($this->sourceId);

        $this->assertStringContainsString('action="/news/' . $this->sourceId . '/dupliquer"', $html);
        $this->assertStringContainsString('form="news-duplicate-form"', $html);
        $this->assertNotSame('', $this->tokenIn($html));
    }

    public function testDuplicatingLeadsToTheCopysEditorWithWhatToReview(): void
    {
        AuthSession::login($this->authorId, 'auteur@test.com', 'chief');
        $token = $this->tokenIn($this->editorHtml($this->sourceId));

        $response = $this->post($this->sourceId, $token);

        $copyId = $this->newestArticleId();
        $this->assertNotSame($this->sourceId, $copyId);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/news/' . $copyId . '/gerer', $response->getHeaders()['Location']);
        $flash = FlashMessage::get();
        $this->assertSame('warning', $flash['type']);
        $this->assertStringContainsString('brouillon', $flash['message']);
        $this->assertStringContainsString('dates', $flash['message']);
        $this->assertSame(Article::STATUS_DRAFT, $this->articles->findById($copyId)->status);
        $this->assertSame('auteur@test.com', $this->formService->findByArticleId($copyId)->digestEmail);
    }

    public function testTheSameClickSentTwiceMakesOneCopy(): void
    {
        AuthSession::login($this->authorId, 'auteur@test.com', 'chief');
        $token = $this->tokenIn($this->editorHtml($this->sourceId));

        $first = $this->post($this->sourceId, $token);
        $second = $this->post($this->sourceId, $token);

        $this->assertSame(2, $this->countArticles());
        $this->assertSame($first->getHeaders()['Location'], $second->getHeaders()['Location']);
    }

    public function testAnUnknownTokenMakesNothing(): void
    {
        AuthSession::login($this->authorId, 'auteur@test.com', 'chief');
        $this->editorHtml($this->sourceId);

        $response = $this->post($this->sourceId, 'not-a-token');

        $this->assertSame('/news/' . $this->sourceId . '/gerer', $response->getHeaders()['Location']);
        $this->assertSame('error', FlashMessage::get()['type']);
        $this->assertSame(1, $this->countArticles());
    }

    public function testATokenIssuedForAnotherArticleMakesNothing(): void
    {
        AuthSession::login($this->authorId, 'auteur@test.com', 'chief');
        $otherId = $this->sourceArticle();
        $token = $this->tokenIn($this->editorHtml($otherId));

        $this->post($this->sourceId, $token);

        $this->assertSame(2, $this->countArticles());
    }

    public function testAnInvalidCsrfTokenMakesNothing(): void
    {
        AuthSession::login($this->authorId, 'auteur@test.com', 'chief');
        $token = $this->tokenIn($this->editorHtml($this->sourceId));

        $this->controller->duplicate(
            new Request('POST', '/news/' . $this->sourceId . '/dupliquer', [], [
                '_csrf_token' => 'forged',
                'duplicate_token' => $token,
            ], [], []),
            ['id' => (string) $this->sourceId]
        );

        $this->assertSame(1, $this->countArticles());
    }

    public function testAChiefWhoIsNotTheAuthorIsRefused(): void
    {
        AuthSession::login($this->authorId, 'auteur@test.com', 'chief');
        $token = $this->tokenIn($this->editorHtml($this->sourceId));
        AuthSession::logout();
        AuthSession::login($this->otherChiefId, 'autre@test.com', 'chief');

        $response = $this->post($this->sourceId, $token);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(1, $this->countArticles());
    }

    public function testAnImportedArticleIsNeverDuplicated(): void
    {
        AuthSession::login($this->authorId, 'auteur@test.com', 'chief');
        $token = $this->tokenIn($this->editorHtml($this->sourceId));
        $this->articles->markImported($this->sourceId, '2026-11-10 09:00:00', 'scoutmagic-news-history:ancien-site');

        $response = $this->post($this->sourceId, $token);

        $this->assertSame('/news/' . $this->sourceId, $response->getHeaders()['Location']);
        $this->assertSame(1, $this->countArticles());
    }

    /** The editor's today / +6 months defaults are for a new form only. */
    public function testTheCopysEditorShowsItsDatesEmpty(): void
    {
        AuthSession::login($this->authorId, 'auteur@test.com', 'chief');
        $this->post($this->sourceId, $this->tokenIn($this->editorHtml($this->sourceId)));

        $html = $this->editorHtml($this->newestArticleId());

        $this->assertMatchesRegularExpression('/id="form_opens_at" name="form_opens_at" value=""/', $html);
        $this->assertMatchesRegularExpression('/id="form_closes_at" name="form_closes_at" value=""/', $html);
    }

    private function editorHtml(int $articleId): string
    {
        $response = $this->controller->edit(
            new Request('GET', '/news/' . $articleId . '/gerer', [], [], [], []),
            ['id' => (string) $articleId]
        );
        $this->assertSame(200, $response->getStatusCode());

        return $response->getBody();
    }

    private function tokenIn(string $html): string
    {
        $this->assertSame(1, preg_match('/name="duplicate_token" value="([0-9a-f]+)"/', $html, $match));

        return $match[1];
    }

    private function post(int $articleId, string $token): \Core\Http\Response
    {
        return $this->controller->duplicate(
            new Request('POST', '/news/' . $articleId . '/dupliquer', [], [
                '_csrf_token' => CsrfGuard::generateToken(),
                'duplicate_token' => $token,
            ], [], []),
            ['id' => (string) $articleId]
        );
    }

    private function sourceArticle(): int
    {
        $relative = 'news/images/' . bin2hex(random_bytes(6)) . '.png';
        $image = imagecreatetruecolor(4, 4);
        imagepng($image, $this->storage . '/' . $relative);
        $coverId = $this->files->create(
            $relative,
            'affiche.png',
            'image/png',
            (int) filesize($this->storage . '/' . $relative),
            'chief',
            'news',
            $this->authorId
        );

        $article = $this->articleService->create(
            'Souper 2026',
            Article::VISIBILITY_PUBLIC,
            false,
            null,
            null,
            $this->authorId,
            'Le souper de l\'unité.',
            $coverId
        );
        $this->formService->save($article->id, [
            'access' => NewsForm::ACCESS_PUBLIC,
            'response_limit' => NewsForm::RESPONSE_LIMIT_UNLIMITED,
            'opens_at' => '2026-01-10',
            'closes_at' => '2026-02-10',
            'is_force_closed' => false,
            'response_role_min' => 'chief',
            'digest_email' => 'ancien@test.com',
            'finance_account_id' => null,
        ], [[
            'id' => null,
            'field_type' => FormField::TYPE_SHORT_TEXT,
            'label' => 'Nom',
            'is_required' => true,
            'options_source' => null,
            'options_manual' => null,
            'capacity_max' => null,
            'price_per_unit' => null,
            'confirmation_text' => null,
        ]]);

        return $article->id;
    }

    private function newestArticleId(): int
    {
        return (int) $this->scalar('SELECT MAX(id) FROM news_articles');
    }

    private function countArticles(): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM news_articles');
    }

    private function scalar(string $sql): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }
}
